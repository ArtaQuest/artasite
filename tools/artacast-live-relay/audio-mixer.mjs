/**
 * Channel 2 audio DSP & framing helpers for artacast-relay:
 *   - Binary frame parser matching src/lib/raw-audio-sender.ts packAudioFrame
 *   - Minimal RFC 3533 / RFC 7845 OggOpus muxer for raw WebCodecs Opus packets -> ffmpeg
 *   - Per-speaker jitter buffer (seq/sampleOffset ordering, duplicate drop, PLC gap concealment)
 *   - Per-speaker -50 dBFS gate, slow -18 LUFS leveler (max +12 dB), >2-speaker -3 dB ducking, bus mixer
 *   - Host raw-leg vs host WebM A/V sync offset estimator (clamped +-2000 ms, EMA, confidence gate)
 */

export const SAMPLE_RATE = 48000;
export const FRAME_MS = 20;
export const FRAME_SAMPLES = (SAMPLE_RATE * FRAME_MS) / 1000; // 960
export const FRAME_BYTES = FRAME_SAMPLES * 2; // 1920 bytes s16le mono
export const AUDIO_HEADER_BYTES = 12;

/**
 * Parse a Channel 2 binary frame: [seq u32 LE][sampleOffset u32 LE][payloadLen u32 LE][payload].
 * Returns null if truncated or payloadLen mismatches the remaining bytes.
 */
export function parseAudioFrame(data) {
  const buf = Buffer.isBuffer(data) ? data : Buffer.from(data);
  if (buf.length < AUDIO_HEADER_BYTES) return null;
  const seq = buf.readUInt32LE(0);
  const sampleOffset = buf.readUInt32LE(4);
  const payloadLen = buf.readUInt32LE(8);
  if (AUDIO_HEADER_BYTES + payloadLen !== buf.length) return null;
  return {
    seq,
    sampleOffset,
    payloadLen,
    payload: buf.subarray(AUDIO_HEADER_BYTES),
  };
}

// ── RFC 3533 Ogg CRC-32 (polynomial 0x04C11DB7, MSB-first, no reflect/xorout) ──
const OGG_CRC_TABLE = new Uint32Array(256);
for (let i = 0; i < 256; i++) {
  let r = i << 24;
  for (let j = 0; j < 8; j++) {
    r = (r & 0x80000000) ? ((r << 1) ^ 0x04c11db7) : (r << 1);
  }
  OGG_CRC_TABLE[i] = r >>> 0;
}

function oggCrc32(buf) {
  let crc = 0;
  for (let i = 0; i < buf.length; i++) {
    crc = ((crc << 8) ^ OGG_CRC_TABLE[((crc >>> 24) ^ buf[i]) & 0xff]) >>> 0;
  }
  return crc >>> 0;
}

function buildOggPage({ headerType, granulePos, serial, pageSeq, payload }) {
  const segments = [];
  let rem = payload.length;
  while (rem >= 255) {
    segments.push(255);
    rem -= 255;
  }
  segments.push(rem);
  const headerLen = 27 + segments.length;
  const page = Buffer.alloc(headerLen + payload.length);
  page.write("OggS", 0, 4, "ascii");
  page[4] = 0; // version
  page[5] = headerType & 0xff;
  page.writeBigUInt64LE(BigInt(Math.max(0, Math.floor(granulePos))), 6);
  page.writeUInt32LE(serial >>> 0, 14);
  page.writeUInt32LE(pageSeq >>> 0, 18);
  page.writeUInt32LE(0, 22); // CRC placeholder
  page[26] = segments.length;
  for (let i = 0; i < segments.length; i++) page[27 + i] = segments[i];
  payload.copy(page, headerLen);
  page.writeUInt32LE(oggCrc32(page), 22);
  return page;
}

/**
 * Wraps raw 48 kHz mono Opus packets (WebCodecs AudioEncoder output) into valid OggOpus pages
 * so ffmpeg (`-f ogg -i pipe:0`) can decode them continuously with zero native npm addons.
 */
export class OggOpusMuxer {
  constructor({ sampleRate = SAMPLE_RATE, channels = 1, serial = 0x41525441 } = {}) {
    this.sampleRate = sampleRate;
    this.channels = channels;
    this.serial = serial >>> 0;
    this.pageSeq = 0;
    this.granulePos = 0;
    this.headerSent = false;
  }

  buildHeaders() {
    this.headerSent = true;
    const head = Buffer.alloc(19);
    head.write("OpusHead", 0, 8, "ascii");
    head[8] = 1; // version
    head[9] = this.channels;
    head.writeUInt16LE(0, 10); // pre-skip
    head.writeUInt32LE(this.sampleRate, 12);
    head.writeInt16LE(0, 16); // output gain
    head[18] = 0; // channel mapping family

    const vendor = Buffer.from("artacast-relay", "utf8");
    const tags = Buffer.alloc(8 + 4 + vendor.length + 4);
    tags.write("OpusTags", 0, 8, "ascii");
    tags.writeUInt32LE(vendor.length, 8);
    vendor.copy(tags, 12);
    tags.writeUInt32LE(0, 12 + vendor.length);

    const p0 = buildOggPage({ headerType: 0x02, granulePos: 0, serial: this.serial, pageSeq: this.pageSeq++, payload: head });
    const p1 = buildOggPage({ headerType: 0x00, granulePos: 0, serial: this.serial, pageSeq: this.pageSeq++, payload: tags });
    return Buffer.concat([p0, p1]);
  }

  wrapPacket(opusPayload, sampleStep = FRAME_SAMPLES) {
    const chunks = [];
    if (!this.headerSent) chunks.push(this.buildHeaders());
    this.granulePos += Math.max(1, sampleStep);
    chunks.push(buildOggPage({
      headerType: 0x00,
      granulePos: this.granulePos,
      serial: this.serial,
      pageSeq: this.pageSeq++,
      payload: opusPayload,
    }));
    return chunks.length === 1 ? chunks[0] : Buffer.concat(chunks);
  }
}

/**
 * Per-speaker jitter buffer keyed by 20 ms frame slots (derived from sampleOffset or seq).
 * Handles out-of-order arrival, duplicate suppression, bounded depth, and smooth PLC fade-out.
 */
export class SpeakerJitterBuffer {
  constructor({ targetDepthMs = 60, maxDepthMs = 200, frameSamples = FRAME_SAMPLES } = {}) {
    this.frameSamples = frameSamples;
    this.frameBytes = frameSamples * 2;
    this.targetFrames = Math.max(1, Math.round(targetDepthMs / FRAME_MS));
    this.maxFrames = Math.max(this.targetFrames + 2, Math.round(maxDepthMs / FRAME_MS));
    this.slots = new Map(); // slotIndex -> Buffer (FRAME_BYTES)
    this.nextSlot = null;
    this.primed = false;
    this.lastPcm = Buffer.alloc(this.frameBytes);
    this.plcStreak = 0;
    this.underruns = 0;
    this.droppedLate = 0;
    this.droppedOverflow = 0;
    this.lastPushAt = 0;
  }

  _slotOf(seq, sampleOffset) {
    if (Number.isFinite(sampleOffset) && sampleOffset >= 0) {
      return Math.round(sampleOffset / this.frameSamples);
    }
    return seq;
  }

  push({ seq, sampleOffset, pcm, now = Date.now() }) {
    const buf = Buffer.isBuffer(pcm) ? pcm : Buffer.from(pcm);
    const aligned = buf.length === this.frameBytes
      ? buf
      : buf.length > this.frameBytes
        ? buf.subarray(0, this.frameBytes)
        : Buffer.concat([buf, Buffer.alloc(this.frameBytes - buf.length)]);
    const slot = this._slotOf(seq, sampleOffset);
    this.lastPushAt = now;

    if (this.nextSlot === null) {
      this.nextSlot = slot;
    } else if (!this.primed && slot < this.nextSlot) {
      this.nextSlot = slot;
    } else if (slot < this.nextSlot) {
      this.droppedLate++;
      return false;
    }
    if (this.slots.has(slot)) return false; // duplicate

    this.slots.set(slot, aligned);
    if (!this.primed && this.slots.size >= this.targetFrames) {
      this.primed = true;
    }
    while (this.slots.size > this.maxFrames) {
      const oldest = Math.min(...this.slots.keys());
      this.slots.delete(oldest);
      if (this.nextSlot !== null && oldest >= this.nextSlot) {
        this.nextSlot = oldest + 1;
      }
      this.droppedOverflow++;
    }
    return true;
  }

  pop() {
    if (!this.primed || this.nextSlot === null) {
      return { pcm: Buffer.alloc(this.frameBytes), concealed: false, primed: false };
    }
    const slot = this.nextSlot;
    const hit = this.slots.get(slot);
    if (hit) {
      this.slots.delete(slot);
      this.nextSlot = slot + 1;
      this.lastPcm = hit;
      this.plcStreak = 0;
      return { pcm: hit, concealed: false, primed: true };
    }

    // Gap concealment: advance cursor if future frames exist, or decay smoothly to silence.
    this.nextSlot = slot + 1;
    this.underruns++;
    this.plcStreak++;
    if (this.plcStreak <= 3) {
      // Smooth attenuation decay over 3 frames (60 ms) to avoid hard clicks.
      const gain = Math.pow(0.45, this.plcStreak);
      const out = Buffer.alloc(this.frameBytes);
      for (let i = 0; i < this.frameSamples; i++) {
        const s = this.lastPcm.readInt16LE(i * 2);
        out.writeInt16LE(Math.max(-32768, Math.min(32767, Math.round(s * gain))), i * 2);
      }
      return { pcm: out, concealed: true, primed: true };
    }
    if (this.slots.size === 0) {
      // Network stall or client encoder restart: reset priming so resumed audio is not droppedLate.
      this.primed = false;
      this.nextSlot = null;
    }
    return { pcm: Buffer.alloc(this.frameBytes), concealed: true, primed: true };
  }

  getQueueMs() {
    return this.slots.size * FRAME_MS;
  }
}

function rmsDb(pcm) {
  const n = pcm.length >> 1;
  if (n <= 0) return -120;
  let sumSq = 0;
  for (let i = 0; i < n; i++) {
    const v = pcm.readInt16LE(i * 2) / 32768;
    sumSq += v * v;
  }
  const rms = Math.sqrt(sumSq / n);
  return rms <= 1e-6 ? -120 : 20 * Math.log10(rms);
}

/**
 * Per-speaker leveler and multi-speaker broadcast bus mixer (docs/ARTACAST-AUDIO.md section 8):
 *   - -50 dBFS noise gate (smooth attack/release)
 *   - Slow RMS leveler targeting -18 LUFS (approximated as -18 dBFS speech RMS, max +12 dB boost)
 *   - Gentle -3 dB overlap ducking when > 2 speakers are actively speaking simultaneously
 */
export class AudioBusMixer {
  constructor({
    gateDb = -50,
    targetLufs = -18,
    maxBoostDb = 12,
    maxCutDb = -18,
    overlapDuckDb = -3,
    overlapSpeakerThreshold = 2,
  } = {}) {
    this.gateDb = gateDb;
    this.targetLufs = targetLufs;
    this.maxBoostDb = maxBoostDb;
    this.maxCutDb = maxCutDb;
    this.overlapDuckDb = overlapDuckDb;
    this.overlapSpeakerThreshold = overlapSpeakerThreshold;
    this.speakerState = new Map(); // uid -> { envDb, gainLin, gateLin }
    this.duckLin = 1.0;
  }

  _getState(uid) {
    let st = this.speakerState.get(uid);
    if (!st) {
      st = { envDb: this.targetLufs, gainLin: 1.0, gateLin: 0.0 };
      this.speakerState.set(uid, st);
    }
    return st;
  }

  removeSpeaker(uid) {
    this.speakerState.delete(uid);
  }

  /**
   * Mix an array of `{ uid, pcm }` 20 ms s16le mono buffers into one 20 ms s16le mono bus frame.
   * Returns `{ pcm: Buffer, activeSpeakers: number, ducked: boolean }`.
   */
  mixFrame(speakerFrames) {
    const out = Buffer.alloc(FRAME_BYTES);
    if (!speakerFrames || speakerFrames.length === 0) {
      return { pcm: out, activeSpeakers: 0, ducked: false };
    }

    const prepared = [];
    let activeSpeakers = 0;
    for (const { uid, pcm } of speakerFrames) {
      const db = rmsDb(pcm);
      const st = this._getState(uid);
      const aboveGate = db > this.gateDb;
      if (aboveGate) activeSpeakers++;

      // Smooth gate envelope (fast open, gentler close)
      const targetGate = aboveGate ? 1.0 : 0.0;
      const gateAlpha = aboveGate ? 0.65 : 0.25;
      st.gateLin += (targetGate - st.gateLin) * gateAlpha;

      // Update slow RMS leveler only when speech is above the gate so silence does not pump gain
      if (aboveGate) {
        st.envDb += (db - st.envDb) * 0.08; // ~250-400 ms time constant at 20 ms frames
        const desiredGainDb = Math.max(this.maxCutDb, Math.min(this.maxBoostDb, this.targetLufs - st.envDb));
        const targetLin = Math.pow(10, desiredGainDb / 20);
        st.gainLin += (targetLin - st.gainLin) * 0.15;
      }

      prepared.push({ pcm, scale: st.gainLin * st.gateLin });
    }

    const ducked = activeSpeakers > this.overlapSpeakerThreshold;
    const targetDuck = ducked ? Math.pow(10, this.overlapDuckDb / 20) : 1.0;
    this.duckLin += (targetDuck - this.duckLin) * (ducked ? 0.35 : 0.12);

    const acc = new Float32Array(FRAME_SAMPLES);
    for (const { pcm, scale } of prepared) {
      const eff = scale * this.duckLin;
      if (eff <= 1e-4) continue;
      const n = Math.min(FRAME_SAMPLES, pcm.length >> 1);
      for (let i = 0; i < n; i++) {
        acc[i] += (pcm.readInt16LE(i * 2) / 32768) * eff;
      }
    }

    for (let i = 0; i < FRAME_SAMPLES; i++) {
      let v = acc[i];
      // Continuous C1 soft knee above 0.92 asymptotically approaching +-1.0
      if (Math.abs(v) > 0.92) {
        const s = Math.sign(v);
        v = s * (0.92 + 0.08 * Math.tanh((Math.abs(v) - 0.92) / 0.08));
      }
      out.writeInt16LE(Math.max(-32768, Math.min(32767, Math.round(v * 32767))), i * 2);
    }

    return { pcm: out, activeSpeakers, ducked };
  }
}

/**
 * A/V sync offset estimator (docs/ARTACAST-AUDIO.md section 6):
 * Cross-correlates 10 ms RMS envelopes of the host's Channel 2 raw leg against the decoded host
 * WebM audio on a shared time axis, clamped to +-2000 ms, EMA-smoothed, with a 0.35 confidence gate.
 *
 * Sign convention: positive offsetMs means Channel 2 raw audio arrives EARLIER than host WebM
 * audio by `offsetMs`, so delaying the Channel 2 mix by `offsetMs` aligns it with the WebM video.
 */
export class AvSyncEstimator {
  constructor({
    binMs = 10,
    windowMs = 3000,
    maxLagMs = 2000,
    emaAlpha = 0.25,
    minConfidence = 0.35,
  } = {}) {
    this.binMs = binMs;
    this.binSamples = Math.round((SAMPLE_RATE * binMs) / 1000); // 480 samples
    this.maxBins = Math.round(windowMs / binMs);
    this.maxLagBins = Math.round(maxLagMs / binMs);
    this.emaAlpha = emaAlpha;
    this.minConfidence = minConfidence;
    this.rawEnv = new Map(); // binIdx -> rms
    this.webmEnv = new Map(); // binIdx -> rms
    this._rawSeqBin = 0;
    this._webmSeqBin = 0;
    this._rawMaxBin = -Infinity;
    this._webmMaxBin = -Infinity;
    this.offsetMs = 0;
    this.confidence = 0;
    this.locked = false;
    this.initialized = false;
  }

  _appendEnv(map, pcm, endMs, isRaw) {
    const nSamples = pcm.length >> 1;
    const binCount = Math.floor(nSamples / this.binSamples);
    if (binCount <= 0) return;

    let startBin;
    if (Number.isFinite(endMs)) {
      const endBin = Math.round(endMs / this.binMs);
      startBin = endBin - binCount + 1;
    } else if (isRaw) {
      startBin = this._rawSeqBin;
      this._rawSeqBin += binCount;
    } else {
      startBin = this._webmSeqBin;
      this._webmSeqBin += binCount;
    }

    for (let b = 0; b < binCount; b++) {
      const off = b * this.binSamples;
      let sumSq = 0;
      for (let i = 0; i < this.binSamples; i++) {
        const s = pcm.readInt16LE((off + i) * 2) / 32768;
        sumSq += s * s;
      }
      const binIdx = startBin + b;
      map.set(binIdx, Math.sqrt(sumSq / this.binSamples));
      if (isRaw && binIdx > this._rawMaxBin) this._rawMaxBin = binIdx;
      if (!isRaw && binIdx > this._webmMaxBin) this._webmMaxBin = binIdx;
    }

    const maxBin = isRaw ? this._rawMaxBin : this._webmMaxBin;
    const cutoff = maxBin - this.maxBins;
    if (map.size > this.maxBins + 16) {
      for (const k of map.keys()) {
        if (k <= cutoff) map.delete(k);
      }
    }
  }

  pushRawPcm(pcm, endMs = null) {
    this._appendEnv(this.rawEnv, pcm, endMs, true);
  }

  pushHostWebmPcm(pcm, endMs = null) {
    this._appendEnv(this.webmEnv, pcm, endMs, false);
  }

  estimate() {
    if (this.rawEnv.size < 50 || this.webmEnv.size < 50) {
      return { offsetMs: this.offsetMs, confidence: 0, locked: false };
    }

    const tEnd = Math.min(this._rawMaxBin, this._webmMaxBin);
    const tStart = tEnd - this.maxBins + 1;

    // Build dense aligned arrays on the shared 10 ms time axis over the overlapping window.
    let firstOverlap = null;
    let lastOverlap = null;
    for (let t = tStart; t <= tEnd; t++) {
      if (this.rawEnv.has(t) && this.webmEnv.has(t)) {
        if (firstOverlap === null) firstOverlap = t;
        lastOverlap = t;
      }
    }
    if (firstOverlap === null || lastOverlap - firstOverlap + 1 < 50) {
      return { offsetMs: this.offsetMs, confidence: 0, locked: false };
    }

    const n = lastOverlap - firstOverlap + 1;
    const raw = new Float64Array(n);
    const webm = new Float64Array(n);
    for (let i = 0; i < n; i++) {
      const t = firstOverlap + i;
      raw[i] = this.rawEnv.get(t) ?? 0;
      webm[i] = this.webmEnv.get(t) ?? 0;
    }

    // Zero-mean both envelopes so DC noise floor does not inflate correlation
    let meanR = 0, meanW = 0;
    for (let i = 0; i < n; i++) { meanR += raw[i]; meanW += webm[i]; }
    meanR /= n; meanW /= n;

    let bestLag = 0;
    let bestCorr = -1;
    const maxLag = Math.min(this.maxLagBins, Math.floor(n / 2));

    for (let lag = -maxLag; lag <= maxLag; lag++) {
      let num = 0, denR = 0, denW = 0;
      const start = Math.max(0, -lag);
      const end = Math.min(n, n - lag);
      if (end - start < 20) continue;
      for (let i = start; i < end; i++) {
        const r = raw[i] - meanR;
        const w = webm[i + lag] - meanW;
        num += r * w;
        denR += r * r;
        denW += w * w;
      }
      const denom = Math.sqrt(denR * denW);
      if (denom <= 1e-9) continue;
      const corr = num / denom;
      if (corr > bestCorr) {
        bestCorr = corr;
        bestLag = lag;
      }
    }

    const confidence = Math.max(0, Math.min(1, bestCorr));
    const rawOffsetMs = Math.max(-2000, Math.min(2000, bestLag * this.binMs));
    this.confidence = Number(confidence.toFixed(3));
    if (confidence >= this.minConfidence) {
      this.offsetMs = this.initialized
        ? Math.round(this.offsetMs + (rawOffsetMs - this.offsetMs) * this.emaAlpha)
        : rawOffsetMs;
      this.initialized = true;
      this.locked = true;
    } else {
      this.locked = false;
    }
    return { offsetMs: this.offsetMs, confidence: this.confidence, locked: this.locked };
  }
}

/**
 * Simple ring delay line (in 20 ms frames, clamped to [0, 2000 ms]) to align enhanced Channel 2
 * audio with the host WebM video stream.
 */
export class FrameDelayLine {
  constructor(maxDelayMs = 2000) {
    this.maxFrames = Math.ceil(maxDelayMs / FRAME_MS);
    this.queue = [];
    this.targetFrames = 0;
  }

  setDelayMs(ms) {
    const clamped = Math.max(0, Math.min(this.maxFrames * FRAME_MS, Number(ms) || 0));
    this.targetFrames = Math.round(clamped / FRAME_MS);
  }

  pushAndPop(pcm) {
    this.queue.push(pcm);
    while (this.queue.length > this.targetFrames + 1) {
      this.queue.shift();
    }
    if (this.queue.length <= this.targetFrames) {
      return Buffer.alloc(FRAME_BYTES);
    }
    return this.queue.shift();
  }
}

/**
 * 20 ms linear cross-fade between two s16le mono frames for clickless fallback/recovery switching.
 */
export function crossfadePcm(fromBuf, toBuf) {
  const n = Math.min(fromBuf.length, toBuf.length) >> 1;
  const out = Buffer.alloc(n * 2);
  const denom = Math.max(1, n - 1);
  for (let i = 0; i < n; i++) {
    const t = i / denom;
    const a = fromBuf.readInt16LE(i * 2);
    const b = toBuf.readInt16LE(i * 2);
    out.writeInt16LE(Math.max(-32768, Math.min(32767, Math.round(a * (1 - t) + b * t))), i * 2);
  }
  return out;
}
