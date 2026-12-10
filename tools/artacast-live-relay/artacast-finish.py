#!/usr/bin/env python3
"""
ArtaCast CPU-Only Audio-First Post-Production Pipeline (No Kaggle, No GPU, Gemini API Only).

Stages:
  1. Recording ingest & probe (relay audio-plus-CPU-visual recording or pure audio file)
  2. Audio extraction (48 kHz mono PCM) + CPU FFmpeg afftdn cleanup (-18 LUFS guard)
  3. Diarized word-timestamp transcript via Google AI Studio / Gemini API (config model, default gemini-3.5-flash-lite)
  4. TEDx speaking-pace analysis (mean 148 ± 27.6 WPM; engaging 10 s SD 29–39 WPM; Welford + EMA)
  5. Speech-protected dead-air tightening (FFmpeg silencedetect, never cuts speech)
  6. Zero-drift overlap-add audio EDL (+20 ms margins, 40 ms equal-power crossfade) + two-pass -14 LUFS loudnorm
  7. Audio master (.m4a) + YouTube-ready master (.mp4/.webm: relay CPU-visual trimmed CFR 30 fps BT.709, or CPU audiogram cover for pure audio) + post-mux true-peak recheck (<= -1.0 dBTP)
  8. Post-cut WebVTT (complete-cue 480 KB guard), pace_report.json & Orbit v2 pace_chart.png
  9. Gemini post-cut editorial: chapters, show notes, thumbnail text, YouTube description w/ AI disclosure, highlights
 10. Optional CPU FFmpeg audio-driven highlight audiograms (or audio-only .m4a highlights; zero camera cropping)
 11. Optional direct YouTube resumable upload (single-video session URI)
"""
import argparse
import base64
import glob
import json
import math
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
import unicodedata
import urllib.error
import urllib.request
import wave

import numpy as np

# ── Defaults (overridable via finish-config.json, env, context JSON, or CLI) ───────────────────
DEFAULT_CONFIG_PATH = os.path.join(os.path.dirname(os.path.abspath(__file__)), "finish-config.json")
DEFAULT_GEMINI_MODEL = "gemini-3.5-flash-lite"

EPISODE_TARGET_S = 900.0
PACE_BIN_S = 10.0
PACE_MIN_PARTIAL_BIN_S = 3.0
PACE_TARGET_MEAN_WPM = 148.0
PACE_TARGET_MEAN_SD = 27.6
PACE_TARGET_MEAN_BAND = (
    round(PACE_TARGET_MEAN_WPM - PACE_TARGET_MEAN_SD, 1),
    round(PACE_TARGET_MEAN_WPM + PACE_TARGET_MEAN_SD, 1),
)
PACE_TARGET_ENGAGING_SD_BAND = (29.0, 39.0)
PACE_DEFAULT_EMA_ALPHA = 0.25

GEMINI_API_BASE = "https://generativelanguage.googleapis.com"
ASR_CHUNK_S = 300.0
ASR_CHUNK_TIMEOUT_S = 120
ASR_TOTAL_BUDGET_S = 300.0

AI_DISCLOSURE_TEXT = (
    "AI Disclosure: Automated audio cleanup and dead-air tightening (FFmpeg) and AI assistance "
    "(Google Gemini) were used to generate the transcript, chapters, show notes, thumbnail headline "
    "suggestions, and highlight selections. All spoken words are unedited and unscripted."
)

FF = shutil.which("ffmpeg") or "ffmpeg"
FFPROBE = shutil.which("ffprobe") or ""


def sh(cmd, check=True, timeout=None):
    r = subprocess.run(cmd, shell=isinstance(cmd, str), capture_output=True, text=True, timeout=timeout)
    if check and r.returncode != 0:
        raise RuntimeError(f"{cmd if isinstance(cmd, str) else ' '.join(cmd)}\n{r.stderr[-2000:]}")
    return r


def probe(path):
    if FFPROBE:
        r = sh([FFPROBE, "-v", "error", "-print_format", "json", "-show_streams", "-show_format", path], check=False)
        try:
            j = json.loads(r.stdout or "{}")
            streams = j.get("streams", [])
            return {
                "duration": float(j.get("format", {}).get("duration", 0) or 0),
                "video": next((s for s in streams if s.get("codec_type") == "video"), None),
                "audio": next((s for s in streams if s.get("codec_type") == "audio"), None),
            }
        except Exception:
            pass
    r = sh([FF, "-i", path], check=False)
    m = re.search(r"Duration: (\d+):(\d+):([\d.]+)", r.stderr)
    dur = (int(m[1]) * 3600 + int(m[2]) * 60 + float(m[3])) if m else 0.0
    return {
        "duration": dur,
        "video": {"codec_name": "?"} if "Video:" in r.stderr else None,
        "audio": {} if "Audio:" in r.stderr else None,
    }


def download(url, dest, tries=5):
    have = os.path.getsize(dest) if os.path.exists(dest) else 0
    for i in range(tries):
        try:
            headers = {"User-Agent": "ArtaCast-finish/4"}
            if have:
                headers["Range"] = f"bytes={have}-"
            req = urllib.request.Request(url, headers=headers)
            with urllib.request.urlopen(req, timeout=120) as r, open(dest, "ab" if have else "wb") as f:
                if have and r.status != 206:
                    f.close()
                    have = 0
                    f = open(dest, "wb")
                while True:
                    b = r.read(1 << 22)
                    if not b:
                        break
                    f.write(b)
                    have += len(b)
            return dest
        except Exception:
            have = os.path.getsize(dest) if os.path.exists(dest) else 0
            if i == tries - 1:
                raise
            time.sleep(3 * (i + 1))
    raise RuntimeError("download failed")


def loudness(path):
    r = sh([FF, "-i", path, "-map", "0:a:0", "-af", "ebur128=peak=true", "-f", "null", "-"], check=False)
    i = re.findall(r"I:\s+(-?[\d.]+) LUFS", r.stderr)
    tp = re.findall(r"True peak:\s+Peak:\s+(-?[\d.]+|-inf) dBFS", r.stderr)
    tpv = float(tp[-1]) if tp and tp[-1] != "-inf" else None
    return (float(i[-1]) if i else None), tpv


def lufs(path):
    return loudness(path)[0]


def read_pcm16_mono(path):
    with wave.open(path, "rb") as w:
        sr = w.getframerate()
        ch = w.getnchannels()
        raw = w.readframes(w.getnframes())
    arr = np.frombuffer(raw, dtype=np.int16).astype(np.float32) / 32768.0
    if ch > 1:
        arr = arr.reshape(-1, ch).mean(axis=1)
    return arr, sr


def write_pcm16_mono(path, samples, sr):
    pcm = (np.clip(samples, -1.0, 1.0) * 32767.0).astype(np.int16)
    with wave.open(path, "wb") as w:
        w.setnchannels(1)
        w.setsampwidth(2)
        w.setframerate(int(sr))
        w.writeframes(pcm.tobytes())


def sanitize_slug(raw, fallback="clip", max_len=40):
    s = unicodedata.normalize("NFKD", str(raw or "")).encode("ascii", "ignore").decode("ascii").lower()
    s = re.sub(r"[^a-z0-9]+", "-", s).strip("-")
    s = re.sub(r"-{2,}", "-", s)[:max_len].strip("-")
    return s if re.fullmatch(r"[a-z0-9-]{1,40}", s) else fallback


def yt_clean(s, max_chars):
    s = re.sub(r"[ \t]+", " ", str(s or "").replace("<", "‹").replace(">", "›")).strip()
    return s[:max_chars]


# Public channel link. Context wins, then YOUTUBE_CHANNEL_URL. The last resort is the handle
# already published by CastLive::CHANNEL_URL and the relay README — never a vault placeholder.
PUBLIC_CHANNEL_URL = "https://www.youtube.com/@artafather"


def youtube_channel_url(ctx):
    explicit = str((ctx or {}).get("channel_url") or "").strip()
    if explicit:
        return explicit
    env = os.environ.get("YOUTUBE_CHANNEL_URL", "").strip()
    return env or PUBLIC_CHANNEL_URL


def load_config(config_path=""):
    """Load finish-config.json with safe defaults (model defaults to gemini-3.5-flash-lite)."""
    path = config_path or os.environ.get("ARTACAST_FINISH_CONFIG", "").strip() or DEFAULT_CONFIG_PATH
    cfg = {
        "gemini_model": DEFAULT_GEMINI_MODEL,
        "asr_model": DEFAULT_GEMINI_MODEL,
        "editorial_model": DEFAULT_GEMINI_MODEL,
        "audio_only": True,
        "render_audiograms": True,
        "episode_target_s": EPISODE_TARGET_S,
        "pace": {
            "bin_s": PACE_BIN_S,
            "min_partial_bin_s": PACE_MIN_PARTIAL_BIN_S,
            "target_mean_wpm": PACE_TARGET_MEAN_WPM,
            "target_mean_sd": PACE_TARGET_MEAN_SD,
            "engaging_sd_band": list(PACE_TARGET_ENGAGING_SD_BAND),
            "ema_alpha": PACE_DEFAULT_EMA_ALPHA,
        },
        "trim": {},
        "default_personas": {
            "host_name": "Emre Karahan",
            "host_department": "Bilkent EEE",
            "host_honor": "High Honor",
            "guest_name": "Selin Demirsoy",
            "guest_department": "IAED",
            "guest_honor": "Honor",
            "university": "Bilkent University",
        },
    }
    if path and os.path.isfile(path):
        with open(path, encoding="utf-8") as f:
            loaded = json.load(f)
        if isinstance(loaded, dict):
            for k, v in loaded.items():
                if isinstance(v, dict) and isinstance(cfg.get(k), dict):
                    cfg[k].update(v)
                else:
                    cfg[k] = v
    return cfg


def resolve_model(kind, cli_val, ctx, cfg):
    """Resolve Gemini model via CLI > context > env > config > gemini-3.5-flash-lite."""
    if str(cli_val or "").strip():
        return str(cli_val).strip()
    for key in (f"{kind}_model", "gemini_model"):
        if str(ctx.get(key) or "").strip():
            return str(ctx[key]).strip()
    for env_key in (f"GEMINI_{kind.upper()}_MODEL", "GEMINI_MODEL"):
        if os.environ.get(env_key, "").strip():
            return os.environ[env_key].strip()
    for key in (f"{kind}_model", "gemini_model"):
        if str(cfg.get(key) or "").strip():
            return str(cfg[key]).strip()
    return DEFAULT_GEMINI_MODEL


def load_context(path="", b64=""):
    if b64:
        return json.loads(base64.b64decode(b64).decode("utf-8"))
    if path and os.path.isfile(path):
        with open(path, encoding="utf-8") as f:
            data = json.load(f)
            return data if isinstance(data, dict) else {}
    return {}


# ── Gemini REST Client (Google AI Studio, stdlib HTTP) ─────────────────────────────────────────
def _gemini_req(method, url, api_key, body=None, headers=None, timeout=120, retries=3):
    hdrs = {"x-goog-api-key": api_key, **(headers or {})}
    for attempt in range(retries):
        req = urllib.request.Request(url, data=body, method=method, headers=hdrs)
        try:
            with urllib.request.urlopen(req, timeout=timeout) as resp:
                raw = resp.read()
                resp_hdrs = {k.lower(): v for k, v in resp.headers.items()}
                return resp.status, raw, resp_hdrs
        except urllib.error.HTTPError as e:
            err_body = e.read().decode("utf-8", "replace")[:600]
            if attempt < retries - 1 and e.code in (429, 500, 502, 503, 504):
                time.sleep(2.0 * (2 ** attempt))
                continue
            raise RuntimeError(f"Gemini HTTP {e.code}: {err_body}")
        except Exception:
            if attempt < retries - 1:
                time.sleep(2.0 * (2 ** attempt))
                continue
            raise
    raise RuntimeError("Gemini request exhausted retries")


def gemini_upload_file(path, mime_type, api_key, display_name="", timeout=60):
    size = os.path.getsize(path)
    meta = json.dumps({"file": {"display_name": display_name or os.path.basename(path)}}).encode("utf-8")
    _, _, hdrs = _gemini_req(
        "POST",
        f"{GEMINI_API_BASE}/upload/v1beta/files",
        api_key,
        body=meta,
        headers={
            "X-Goog-Upload-Protocol": "resumable",
            "X-Goog-Upload-Command": "start",
            "X-Goog-Upload-Header-Content-Length": str(size),
            "X-Goog-Upload-Header-Content-Type": mime_type,
            "Content-Type": "application/json",
        },
        timeout=timeout,
    )
    upload_url = hdrs.get("x-goog-upload-url")
    if not upload_url:
        raise RuntimeError("Gemini Files API missing x-goog-upload-url")
    with open(path, "rb") as f:
        data = f.read()
    _, raw, _ = _gemini_req(
        "POST",
        upload_url,
        api_key,
        body=data,
        headers={
            "Content-Length": str(size),
            "X-Goog-Upload-Offset": "0",
            "X-Goog-Upload-Command": "upload, finalize",
        },
        timeout=max(timeout, 90),
    )
    info = json.loads(raw.decode("utf-8")).get("file") or {}
    name, uri, state = info.get("name", ""), info.get("uri", ""), info.get("state", "ACTIVE")
    deadline = time.time() + 90
    while state == "PROCESSING" and time.time() < deadline:
        time.sleep(1.5)
        _, praw, _ = _gemini_req("GET", f"{GEMINI_API_BASE}/v1beta/{name}", api_key, timeout=30)
        info = json.loads(praw.decode("utf-8"))
        state, uri = info.get("state", ""), info.get("uri", uri)
    if state != "ACTIVE" or not uri:
        raise RuntimeError(f"Gemini file {name} state={state}")
    return name, uri


def gemini_delete_file(file_name, api_key):
    if not file_name:
        return
    try:
        _gemini_req("DELETE", f"{GEMINI_API_BASE}/v1beta/{file_name}", api_key, timeout=20, retries=1)
    except Exception:
        pass


def gemini_generate_json(model, parts, schema, api_key, temperature=0.1, max_output_tokens=32768, timeout=120):
    payload = {
        "contents": [{"role": "user", "parts": parts}],
        "generationConfig": {
            "temperature": temperature,
            "maxOutputTokens": max_output_tokens,
            "responseMimeType": "application/json",
            "responseSchema": schema,
        },
    }
    _, raw, _ = _gemini_req(
        "POST",
        f"{GEMINI_API_BASE}/v1beta/models/{model}:generateContent",
        api_key,
        body=json.dumps(payload).encode("utf-8"),
        headers={"Content-Type": "application/json"},
        timeout=timeout,
    )
    resp = json.loads(raw.decode("utf-8"))
    cands = resp.get("candidates") or []
    if not cands:
        raise RuntimeError(f"Gemini returned no candidates: {str(resp)[:300]}")
    text = "".join(p.get("text", "") for p in (cands[0].get("content", {}).get("parts") or []))
    text = re.sub(r"^```(?:json)?\s*|\s*```$", "", text.strip())
    return json.loads(text)


# ── Stage 3: Gemini Word-Timestamp Transcription + Hallucination Filter ────────────────────────
ASR_SCHEMA = {
    "type": "OBJECT",
    "properties": {
        "language": {"type": "STRING"},
        "segments": {
            "type": "ARRAY",
            "items": {
                "type": "OBJECT",
                "properties": {
                    "speaker": {"type": "STRING", "enum": ["host", "guest"]},
                    "start_s": {"type": "NUMBER"},
                    "end_s": {"type": "NUMBER"},
                    "text": {"type": "STRING"},
                    "words": {
                        "type": "ARRAY",
                        "items": {
                            "type": "OBJECT",
                            "properties": {
                                "w": {"type": "STRING"},
                                "s": {"type": "NUMBER"},
                                "e": {"type": "NUMBER"},
                            },
                            "required": ["w", "s", "e"],
                        },
                    },
                },
                "required": ["speaker", "start_s", "end_s", "text", "words"],
            },
        },
    },
    "required": ["language", "segments"],
}


def dedupe_hallucinations(words, max_repeat_run=4):
    if not words:
        return []
    out = []
    for w in words:
        tok = re.sub(r"[^\w']", "", str(w.get("word") or "").lower())
        if not tok:
            out.append(w)
            continue
        if len(out) >= max_repeat_run:
            tail = [re.sub(r"[^\w']", "", str(x["word"]).lower()) for x in out[-max_repeat_run:]]
            if all(t == tok for t in tail):
                continue
        out.append(w)
    for n in (2, 3):
        cleaned, i = [], 0
        while i < len(out):
            if i + n * 3 <= len(out):
                pat = [re.sub(r"[^\w']", "", str(x["word"]).lower()) for x in out[i : i + n]]
                reps = 1
                while i + n * (reps + 1) <= len(out):
                    nxt = [re.sub(r"[^\w']", "", str(x["word"]).lower()) for x in out[i + n * reps : i + n * (reps + 1)]]
                    if nxt == pat:
                        reps += 1
                    else:
                        break
                if reps >= 3 and any(pat):
                    cleaned.extend(out[i : i + n])
                    i += n * reps
                    continue
            cleaned.append(out[i])
            i += 1
        out = cleaned
    return out


def normalize_chunk_words(asr_json, chunk_offset_s, chunk_dur_s):
    words = []
    for seg in (asr_json.get("segments") or []):
        spk = "guest" if str(seg.get("speaker", "")).lower() == "guest" else "host"
        s0 = max(0.0, min(chunk_dur_s, float(seg.get("start_s", 0.0))))
        s1 = max(s0 + 0.05, min(chunk_dur_s, float(seg.get("end_s", s0 + 0.5))))
        raw_w = seg.get("words") or []
        if raw_w:
            prev = s0
            for item in raw_w:
                tok = str(item.get("w") or "").strip()
                if not tok:
                    continue
                ws = max(prev, min(chunk_dur_s, float(item.get("s", prev))))
                we = max(ws + 0.03, min(chunk_dur_s, float(item.get("e", ws + 0.12))))
                if we - ws > 4.0:
                    we = min(chunk_dur_s, ws + 0.45)
                prev = ws
                words.append({
                    "start": round(chunk_offset_s + ws, 3),
                    "end": round(chunk_offset_s + we, 3),
                    "word": tok,
                    "speaker": spk,
                })
        else:
            toks = [t for t in str(seg.get("text") or "").split() if t]
            if not toks:
                continue
            weights = [max(1, len(t)) for t in toks]
            total_w = float(sum(weights))
            cur, span = s0, max(0.05, s1 - s0)
            for tok, wt in zip(toks, weights):
                dur = span * (wt / total_w)
                words.append({
                    "start": round(chunk_offset_s + cur, 3),
                    "end": round(chunk_offset_s + cur + max(0.03, dur), 3),
                    "word": tok,
                    "speaker": spk,
                })
                cur += dur
    words.sort(key=lambda x: (x["start"], x["end"]))
    return dedupe_hallucinations(words)


def transcribe_with_gemini(wav_path, duration, ctx, api_key, tmp_dir, model):
    host_name = str(ctx.get("host_name") or "Emre Karahan")
    host_dept = str(ctx.get("host_department") or "Bilkent EEE")
    guest_name = str(ctx.get("guest_name") or "Selin Demirsoy")
    guest_dept = str(ctx.get("guest_department") or "IAED")
    topic = str(ctx.get("topic") or "")
    all_words, lang = [], "en"
    n_chunks = max(1, int(math.ceil(duration / ASR_CHUNK_S)))
    deadline = time.time() + ASR_TOTAL_BUDGET_S
    for idx in range(n_chunks):
        if time.time() >= deadline:
            raise TimeoutError(f"ASR total budget ({ASR_TOTAL_BUDGET_S:.0f}s) exceeded at chunk {idx + 1}/{n_chunks}")
        c_start = idx * ASR_CHUNK_S
        c_dur = min(ASR_CHUNK_S, max(0.0, duration - c_start))
        if c_dur < 0.5:
            continue
        mp3_path = os.path.join(tmp_dir, f"asr_chunk_{idx:02d}.mp3")
        sh([
            FF, "-y", "-loglevel", "error",
            "-ss", f"{c_start:.3f}", "-t", f"{c_dur:.3f}", "-i", wav_path,
            "-ac", "1", "-ar", "16000", "-c:a", "libmp3lame", "-b:a", "64k", mp3_path,
        ], timeout=60)
        prompt = (
            f"Transcribe this ArtaCast 15-minute audio interview verbatim (chunk {idx + 1}/{n_chunks}, duration {c_dur:.1f}s).\n"
            f"Host ('host'): {host_name} ({host_dept}). Guest ('guest'): {guest_name} ({guest_dept}).\n"
            f"{('Topic: ' + topic + '. ') if topic else ''}"
            f"Timestamps MUST be in seconds from 0.0 to {c_dur:.1f} relative to this clip's start. "
            "Include every spoken word in 'words' with exact start 's' and end 'e'. "
            "Never hallucinate text during silence and never repeat phrases."
        )
        fname = ""
        try:
            rem_timeout = max(30, min(ASR_CHUNK_TIMEOUT_S, int(deadline - time.time())))
            fname, furi = gemini_upload_file(mp3_path, "audio/mpeg", api_key, display_name=f"artacast-asr-{idx}", timeout=min(60, rem_timeout))
            res = gemini_generate_json(
                model,
                [{"file_data": {"mime_type": "audio/mpeg", "file_uri": furi}}, {"text": prompt}],
                ASR_SCHEMA,
                api_key,
                temperature=0.05,
                max_output_tokens=32768,
                timeout=rem_timeout,
            )
            if idx == 0 and res.get("language"):
                lang = str(res["language"])[:12]
            all_words.extend(normalize_chunk_words(res, c_start, c_dur))
        finally:
            gemini_delete_file(fname, api_key)
    return lang, dedupe_hallucinations(all_words)


# ── Stage 4 & 5: Pace Analysis (148 ± 27.6 WPM, SD 29–39) & Speech-Protected EDL ──────────────
def merge_intervals(intervals):
    pts = sorted((float(a), float(b)) for a, b in intervals if float(b) > float(a))
    if not pts:
        return []
    out = [list(pts[0])]
    for a, b in pts[1:]:
        if a <= out[-1][1]:
            out[-1][1] = max(out[-1][1], b)
        else:
            out.append([a, b])
    return [(a, b) for a, b in out]


def subtract_intervals(base_intervals, cut_intervals):
    cuts = merge_intervals(cut_intervals)
    out = []
    for a, b in merge_intervals(base_intervals):
        cur = a
        for ca, cb in cuts:
            if cb <= cur:
                continue
            if ca >= b:
                break
            if ca > cur:
                out.append((cur, min(ca, b)))
            cur = max(cur, cb)
            if cur >= b:
                break
        if cur < b:
            out.append((cur, b))
    return out


def detect_silence_intervals(wav_path, noise_db=-45.0, min_dur=1.8):
    r = sh([FF, "-i", wav_path, "-af", f"silencedetect=noise={noise_db}dB:d={min_dur}", "-f", "null", "-"], check=False)
    out, cur_start = [], None
    for line in (r.stderr or "").splitlines():
        ms = re.search(r"silence_start:\s*([\d.]+)", line)
        if ms:
            cur_start = float(ms.group(1))
            continue
        me = re.search(r"silence_end:\s*([\d.]+)", line)
        if me and cur_start is not None:
            end = float(me.group(1))
            if end > cur_start:
                out.append((cur_start, end))
            cur_start = None
    if cur_start is not None:
        dur = probe(wav_path)["duration"]
        if dur > cur_start:
            out.append((cur_start, dur))
    return merge_intervals(out)


def welford_ema_series(bins, alpha=PACE_DEFAULT_EMA_ALPHA, active_only=False):
    alpha = max(0.01, min(1.0, float(alpha)))
    n, mean, m2 = 0, 0.0, 0.0
    ema_mean, ema_var = 0.0, 0.0
    trace = []
    for b in bins:
        dur = float(b["t_end"]) - float(b["t_start"])
        words = int(b["words"])
        wpm = (words / dur) * 60.0 if dur > 0 else 0.0
        included = (dur >= PACE_MIN_PARTIAL_BIN_S or len(bins) == 1) and (not active_only or words > 0)
        if included:
            n += 1
            delta = wpm - mean
            mean += delta / n
            m2 += delta * (wpm - mean)
            if n == 1:
                ema_mean, ema_var = wpm, 0.0
            else:
                diff = wpm - ema_mean
                ema_mean = ema_mean + alpha * diff
                ema_var = (1.0 - alpha) * (ema_var + alpha * diff * diff)
        sd = math.sqrt(m2 / (n - 1)) if n > 1 else 0.0
        ema_sd = math.sqrt(max(0.0, ema_var)) if n > 1 else 0.0
        trace.append({
            "bin": int(b["bin"]),
            "t_start": round(float(b["t_start"]), 2),
            "t_end": round(float(b["t_end"]), 2),
            "words": words,
            "wpm": round(wpm, 1),
            "included": bool(included),
            "running_mean": round(mean, 1) if n > 0 else 0.0,
            "running_sd": round(sd, 1) if n > 1 else 0.0,
            "ema_wpm": round(ema_mean, 1) if n > 0 else 0.0,
            "ema_sd": round(ema_sd, 1) if n > 1 else 0.0,
        })
    final_sd = math.sqrt(m2 / (n - 1)) if n > 1 else 0.0
    final_ema_sd = math.sqrt(max(0.0, ema_var)) if n > 1 else 0.0
    z_mean = (mean - PACE_TARGET_MEAN_WPM) / PACE_TARGET_MEAN_SD if n > 0 else 0.0
    if n == 0:
        pace_status, steadiness_status = "no_speech", "no_speech"
    else:
        pace_status = (
            "in_band" if PACE_TARGET_MEAN_BAND[0] <= mean <= PACE_TARGET_MEAN_BAND[1]
            else ("slow" if mean < PACE_TARGET_MEAN_BAND[0] else "fast")
        )
        steadiness_status = (
            "engaging" if PACE_TARGET_ENGAGING_SD_BAND[0] <= final_sd <= PACE_TARGET_ENGAGING_SD_BAND[1]
            else ("flat" if final_sd < PACE_TARGET_ENGAGING_SD_BAND[0] else "variable")
        )
    return {
        "bins_counted": n,
        "words_total": sum(int(b["words"]) for b in bins),
        "mean_wpm": round(mean, 1),
        "sd_wpm": round(final_sd, 1),
        "ema_wpm": round(ema_mean, 1),
        "ema_sd": round(final_ema_sd, 1),
        "z_mean": round(z_mean, 3),
        "pace_status": pace_status,
        "steadiness_status": steadiness_status,
        "bins": trace,
    }


def compute_pace_metrics(words, duration, bin_s=PACE_BIN_S, alpha=PACE_DEFAULT_EMA_ALPHA):
    duration = max(0.0, float(duration))
    n_bins = max(1, int(math.ceil(duration / bin_s))) if duration > 0 else 0
    speakers = sorted({str(w.get("speaker") or "speaker") for w in words}) or ["speaker"]

    def empty_bins():
        return [
            {"bin": k, "t_start": k * bin_s, "t_end": min(duration, (k + 1) * bin_s), "words": 0}
            for k in range(n_bins)
        ]

    overall_bins = empty_bins()
    spk_bins = {s: empty_bins() for s in speakers}
    for w in words:
        if n_bins == 0:
            break
        mid = 0.5 * (float(w["start"]) + float(w["end"]))
        idx = min(n_bins - 1, max(0, int(mid // bin_s)))
        spk = str(w.get("speaker") or "speaker")
        overall_bins[idx]["words"] += 1
        if spk in spk_bins:
            spk_bins[spk][idx]["words"] += 1
    return {
        "duration_s": round(duration, 2),
        "bin_s": bin_s,
        "ema_alpha": alpha,
        "overall": welford_ema_series(overall_bins, alpha=alpha, active_only=False),
        "speakers": {
            s: welford_ema_series(spk_bins[s], alpha=alpha, active_only=(len(speakers) > 1))
            for s in speakers
        },
    }


def build_pace_edl(duration, words, silences, cfg=None):
    cfg = cfg or {}
    duration = float(duration)
    if duration <= 10.0 or not words:
        return {
            "segments": [(0.0, duration)], "cuts": [],
            "duration_before": round(duration, 3), "duration_after": round(duration, 3),
            "trimmed_s": 0.0, "internal_cuts": 0, "status": "skipped",
        }
    pad_pre = float(cfg.get("word_pad_pre_s", 0.25))
    pad_post = float(cfg.get("word_pad_post_s", 0.30))
    lead_in = float(cfg.get("lead_in_s", 0.50))
    tail_out = float(cfg.get("tail_out_s", 1.00))
    trig_gap = float(cfg.get("trigger_gap_s", 2.00))
    min_gap = float(cfg.get("min_gap_s", 0.85))
    fast_trig_gap = float(cfg.get("fast_trigger_gap_s", 3.50))
    fast_min_gap = float(cfg.get("fast_min_gap_s", 1.40))
    max_internal_frac = float(cfg.get("max_internal_cut_frac", 0.12))
    max_internal_s = float(cfg.get("max_internal_cut_s", 90.0))
    target_wpm = float(cfg.get("target_mean_wpm", PACE_TARGET_MEAN_WPM))

    protected = merge_intervals(
        (max(0.0, float(w["start"]) - pad_pre), min(duration, float(w["end"]) + pad_post))
        for w in words
    )
    trim_start = max(0.0, protected[0][0] - max(0.0, lead_in - pad_pre))
    trim_end = min(duration, protected[-1][1] + max(0.0, tail_out - pad_post))
    if trim_end - trim_start < 10.0:
        return {
            "segments": [(0.0, duration)], "cuts": [],
            "duration_before": round(duration, 3), "duration_after": round(duration, 3),
            "trimmed_s": 0.0, "internal_cuts": 0, "status": "skipped",
        }

    pure_silences = subtract_intervals(silences, protected)
    if trim_start > 0.25:
        if not any(s[0] <= 0.1 and s[1] >= trim_start for s in pure_silences):
            trim_start = 0.0
    else:
        trim_start = 0.0
    if duration - trim_end > 0.25:
        if not any(s[0] <= trim_end and s[1] >= duration - 0.1 for s in pure_silences):
            trim_end = duration
    else:
        trim_end = duration

    post_edge_dur = trim_end - trim_start
    cur_wpm = (len(words) / post_edge_dur) * 60.0 if post_edge_dur > 0 else target_wpm
    max_internal_cut = min(post_edge_dur * max_internal_frac, max_internal_s)

    if cur_wpm < target_wpm:
        desired_dur = (len(words) * 60.0) / target_wpm
        need_cut = min(max_internal_cut, max(0.0, post_edge_dur - desired_dur))
        use_trig, use_floor = trig_gap, min_gap
    else:
        need_cut = max_internal_cut
        use_trig, use_floor = fast_trig_gap, fast_min_gap

    cands = []
    for sa, sb in pure_silences:
        a, b = max(sa, trim_start), min(sb, trim_end)
        gap = b - a
        if gap > use_trig and gap - use_floor >= 0.30:
            cands.append((gap, a, b))
    cands.sort(reverse=True)

    chosen, cut_internal = [], 0.0
    for gap, a, b in cands:
        if cut_internal >= need_cut - 0.05:
            break
        take = min(gap - use_floor, need_cut - cut_internal)
        if take < 0.25:
            continue
        mid = 0.5 * (a + b)
        chosen.append((round(mid - 0.5 * take, 3), round(mid + 0.5 * take, 3)))
        cut_internal += take

    all_cuts = []
    if trim_start > 0.0:
        all_cuts.append((0.0, round(trim_start, 3)))
    all_cuts.extend(sorted(chosen))
    if trim_end < duration:
        all_cuts.append((round(trim_end, 3), round(duration, 3)))

    segments = subtract_intervals([(0.0, duration)], all_cuts)
    for w in words:
        ws, we = float(w["start"]), float(w["end"])
        if not any(s0 - 1e-3 <= ws and we <= s1 + 1e-3 for s0, s1 in segments):
            return {
                "segments": [(0.0, duration)], "cuts": [],
                "duration_before": round(duration, 3), "duration_after": round(duration, 3),
                "trimmed_s": 0.0, "internal_cuts": 0, "status": "aborted_speech_guard",
            }
    dur_after = sum(b - a for a, b in segments)
    trimmed_s = max(0.0, duration - dur_after)
    return {
        "segments": [(round(a, 3), round(b, 3)) for a, b in segments],
        "cuts": [(round(a, 3), round(b, 3)) for a, b in all_cuts],
        "duration_before": round(duration, 3),
        "duration_after": round(dur_after, 3),
        "trimmed_s": round(trimmed_s, 3),
        "internal_cuts": len(chosen),
        "status": "ok" if trimmed_s >= 0.25 else "no_trim_needed",
    }


def remap_time(t, segments):
    offset = 0.0
    for a, b in segments:
        if t <= b + 1e-3:
            return offset + max(0.0, min(b - a, t - a))
        offset += (b - a)
    return offset


def remap_words(words, segments):
    out = []
    for w in words:
        ns = remap_time(float(w["start"]), segments)
        ne = max(ns + 0.02, remap_time(float(w["end"]), segments))
        out.append({**w, "start": round(ns, 3), "end": round(ne, 3)})
    return out


# ── Stage 6 & 7: Zero-Drift Audio EDL & Audio-Plus-CPU-Visual YouTube Master ───────────────────
def apply_audio_edl(in_wav, out_wav, segments, xfade_s=0.04):
    """Exact-duration overlap-add equal-power crossfade (+20 ms per side -> 0 ms cumulative drift)."""
    x, sr = read_pcm16_mono(in_wav)
    n_x = len(x)
    idx_segs = []
    for a, b in segments:
        i0 = max(0, min(n_x, int(round(float(a) * sr))))
        i1 = max(i0, min(n_x, int(round(float(b) * sr))))
        if i1 > i0:
            idx_segs.append((i0, i1))
    if not idx_segs:
        write_pcm16_mono(out_wav, x, sr)
        return n_x / float(sr)

    total_len = sum(i1 - i0 for i0, i1 in idx_segs)
    out = np.zeros(total_len, dtype=np.float32)
    half_target = max(1, int(round(0.5 * xfade_s * sr)))

    cursor = 0
    splices = []
    for idx, (i0, i1) in enumerate(idx_segs):
        seg_len = i1 - i0
        out[cursor : cursor + seg_len] = x[i0:i1]
        if idx > 0:
            prev_i0, prev_i1 = idx_segs[idx - 1]
            splices.append((cursor, prev_i1, i0, prev_i1 - prev_i0, seg_len))
        cursor += seg_len

    for splice_pos, prev_i1, next_i0, prev_len, next_len in splices:
        half = min(
            half_target,
            prev_len // 2,
            next_len // 2,
            prev_i1,
            n_x - prev_i1,
            next_i0,
            n_x - next_i0,
            splice_pos,
            total_len - splice_pos,
        )
        if half < 2:
            continue
        win = 2 * half
        theta = np.linspace(0.0, math.pi / 2.0, win, dtype=np.float32)
        fade_out = x[prev_i1 - half : prev_i1 + half] * np.cos(theta)
        fade_in = x[next_i0 - half : next_i0 + half] * np.sin(theta)
        out[splice_pos - half : splice_pos + half] = fade_out + fade_in

    edge_n = min(int(0.25 * sr), total_len // 8)
    if idx_segs[0][0] > 0 and edge_n > 1:
        out[:edge_n] *= np.linspace(0.0, 1.0, edge_n, dtype=np.float32)
    if idx_segs[-1][1] < n_x and edge_n > 1:
        out[-edge_n:] *= np.linspace(1.0, 0.0, edge_n, dtype=np.float32)

    write_pcm16_mono(out_wav, out, sr)
    return total_len / float(sr)


def render_trimmed_relay_visual_cpu(raw_path, norm_wav, out_path, segments, tmp_dir):
    """Trim & concat the relay's CPU-visual recording normalized to CFR 30 fps BT.709 limited."""
    flt, vlabels = [], []
    for i, (a, b) in enumerate(segments):
        flt.append(f"[0:v]trim=start={a:.3f}:end={b:.3f},setpts=PTS-STARTPTS,fps=30[v{i}]")
        vlabels.append(f"[v{i}]")
    flt.append("".join(vlabels) + f"concat=n={len(segments)}:v=1:a=0[vout]")
    filter_script = os.path.join(tmp_dir, "edl_video.filter")
    with open(filter_script, "w", encoding="utf-8") as f:
        f.write(";\n".join(flt))
    sh([
        FF, "-y", "-i", raw_path, "-i", norm_wav,
        "-filter_complex_script", filter_script,
        "-map", "[vout]", "-map", "1:a:0",
        "-c:v", "libx264", "-preset", "veryfast", "-crf", "19",
        "-vsync", "cfr", "-r", "30",
        "-color_primaries", "bt709", "-color_trc", "bt709", "-colorspace", "bt709", "-color_range", "tv",
        "-pix_fmt", "yuv420p",
        "-c:a", "aac", "-b:a", "256k", "-ar", "48000",
        "-movflags", "+faststart", "-shortest", out_path,
    ])


def render_youtube_audiogram_master_cpu(norm_wav, out_path, thumb_path=""):
    """Synthesize a 1920x1080 CFR 30 fps BT.709 YouTube master on CPU when the input is audio-only."""
    if thumb_path and os.path.isfile(thumb_path):
        vfilt = (
            "[0:v]scale=1920:1080:force_original_aspect_ratio=decrease,"
            "pad=1920:1080:(ow-iw)/2:(oh-ih)/2:color=0x0D0D0F,setsar=1[bg];"
            "[1:a]showwaves=s=1720x96:mode=cline:rate=30:colors=0xFFA642[sw];"
            "[bg][sw]overlay=(W-w)/2:H-128:shortest=1,format=yuv420p[vout]"
        )
        sh([
            FF, "-y", "-loop", "1", "-framerate", "30", "-i", thumb_path, "-i", norm_wav,
            "-filter_complex", vfilt,
            "-map", "[vout]", "-map", "1:a:0",
            "-c:v", "libx264", "-preset", "veryfast", "-crf", "20", "-vsync", "cfr", "-r", "30",
            "-color_primaries", "bt709", "-color_trc", "bt709", "-colorspace", "bt709", "-color_range", "tv",
            "-pix_fmt", "yuv420p", "-c:a", "aac", "-b:a", "256k", "-ar", "48000",
            "-movflags", "+faststart", "-shortest", out_path,
        ])
    else:
        vfilt = (
            "color=c=0x0D0D0F:s=1920x1080:r=30[bg];"
            "[bg]drawbox=x=120:y=360:w=1680:h=360:color=0x161619:t=fill,"
            "drawbox=x=120:y=360:w=1680:h=3:color=0x42A6FF:t=fill,"
            "drawbox=x=120:y=717:w=1680:h=3:color=0x42A6FF:t=fill[panel];"
            "[0:a]showwaves=s=1620x260:mode=cline:rate=30:colors=0xFFA642[sw];"
            "[panel][sw]overlay=(W-w)/2:(H-h)/2:shortest=1,format=yuv420p[vout]"
        )
        sh([
            FF, "-y", "-i", norm_wav,
            "-filter_complex", vfilt,
            "-map", "[vout]", "-map", "0:a:0",
            "-c:v", "libx264", "-preset", "veryfast", "-crf", "20", "-vsync", "cfr", "-r", "30",
            "-color_primaries", "bt709", "-color_trc", "bt709", "-colorspace", "bt709", "-color_range", "tv",
            "-pix_fmt", "yuv420p", "-c:a", "aac", "-b:a", "256k", "-ar", "48000",
            "-movflags", "+faststart", "-shortest", out_path,
        ])


def enforce_true_peak(out_path, norm_wav, tmp_dir, video_src=None):
    """Measure true peak on encoded output; trim gain and re-mux audio only (video copied) if > -1.0 dBTP."""
    fi, ftp = loudness(out_path)
    if ftp is not None and ftp > -1.0:
        cut = round(ftp + 1.2, 2)
        fixed = os.path.join(tmp_dir, "norm-tp.wav")
        sh([FF, "-y", "-i", norm_wav, "-af", f"volume=-{cut}dB", "-ar", "48000", "-c:a", "pcm_s16le", fixed])
        shutil.move(fixed, norm_wav)
        tmp_out = out_path + ".tp" + os.path.splitext(out_path)[1]
        if video_src:
            cmd = [FF, "-y", "-i", video_src, "-i", norm_wav, "-map", "0:v:0", "-map", "1:a:0", "-c:v", "copy"]
            cmd += ["-c:a", "libopus", "-b:a", "192k"] if out_path.endswith(".webm") else ["-c:a", "aac", "-b:a", "256k", "-ar", "48000", "-movflags", "+faststart"]
            sh(cmd + ["-shortest", tmp_out])
        else:
            sh([FF, "-y", "-i", norm_wav, "-c:a", "aac", "-b:a", "256k", "-ar", "48000", "-movflags", "+faststart", tmp_out])
        shutil.move(tmp_out, out_path)
        fi, ftp = loudness(out_path)
        return fi, ftp, cut
    return fi, ftp, 0.0


# ── Stage 8: Post-Cut WebVTT (Complete-Cue Guard) & Orbit v2 Pace Chart ───────────────────────
def format_vtt_ts(sec):
    ms = max(0, int(round(float(sec) * 1000)))
    h, rem = divmod(ms, 3600000)
    m, rem = divmod(rem, 60000)
    s, ms = divmod(rem, 1000)
    return f"{h:02d}:{m:02d}:{s:02d}.{ms:03d}"


def format_vtt(words, max_bytes=480000):
    if not words:
        return "", False
    cues, cur = [], []
    for w in words:
        txt = str(w.get("word") or "").strip()
        if not txt:
            continue
        if cur:
            gap = float(w["start"]) - float(cur[-1]["end"])
            span = float(w["end"]) - float(cur[0]["start"])
            spk_chg = w.get("speaker") != cur[0].get("speaker")
            chars = sum(len(x["word"]) + 1 for x in cur) + len(txt)
            if gap > 1.0 or span > 5.0 or spk_chg or chars > 80:
                cues.append(cur)
                cur = []
        cur.append({"start": float(w["start"]), "end": float(w["end"]), "word": txt, "speaker": str(w.get("speaker") or "")})
    if cur:
        cues.append(cur)

    header = "WEBVTT\n\n"
    buf = header
    used_bytes = len(header.encode("utf-8"))
    prev_end = 0.0
    truncated = False
    for cue in cues:
        st = max(prev_end, cue[0]["start"])
        en = max(st + 0.25, cue[-1]["end"])
        prev_end = en
        text = " ".join(x["word"] for x in cue).replace("-->", "→").replace("<", "‹").replace(">", "›")
        spk = cue[0]["speaker"]
        voice = f"<v {spk.replace('<', '').replace('>', '')}>" if spk and spk != "speaker" else ""
        block = f"{format_vtt_ts(st)} --> {format_vtt_ts(en)}\n{voice}{text}\n\n"
        block_bytes = len(block.encode("utf-8"))
        if used_bytes + block_bytes > max_bytes:
            truncated = True
            break
        buf += block
        used_bytes += block_bytes
    return buf, truncated


def render_pace_chart(pace_report, out_png):
    import matplotlib
    matplotlib.use("Agg")
    import matplotlib.pyplot as plt
    from matplotlib.ticker import MultipleLocator

    BG, PANEL, GRID = "#0D0D0F", "#161619", "#202024"
    ORANGE, BLUE = "#FFA642", "#42A6FF"
    TEXT, MUTED = "#E6E6EC", "#B8B8C2"

    after = pace_report.get("after") or {}
    overall = after.get("overall") or {}
    bins = overall.get("bins") or []
    if not bins:
        return False
    xs = [(b["t_start"] + b["t_end"]) / 120.0 for b in bins]
    raw_wpm = [b["wpm"] for b in bins]
    ema_wpm = [b["ema_wpm"] for b in bins]
    run_sd = [b["running_sd"] for b in bins]
    ema_sd = [b["ema_sd"] for b in bins]

    fig, (ax1, ax2) = plt.subplots(
        2, 1, figsize=(9.6, 4.8), dpi=100, sharex=True,
        gridspec_kw={"height_ratios": [1.15, 1.0], "hspace": 0.26},
    )
    fig.patch.set_facecolor(BG)
    for ax in (ax1, ax2):
        ax.set_facecolor(PANEL)
        ax.grid(True, color=GRID, linewidth=0.8, alpha=0.9)
        ax.tick_params(colors=MUTED, labelsize=8.5)
        for sp in ax.spines.values():
            sp.set_color(GRID)

    ax1.axhspan(PACE_TARGET_MEAN_BAND[0], PACE_TARGET_MEAN_BAND[1], color=ORANGE, alpha=0.13, label="TEDx mean band (120.4–175.6)")
    ax1.axhline(PACE_TARGET_MEAN_WPM, color=ORANGE, linestyle="--", linewidth=1.0, alpha=0.65)
    ax1.plot(xs, raw_wpm, color=ORANGE, alpha=0.28, linewidth=1.0, label="10 s bin WPM")
    ax1.plot(xs, ema_wpm, color=ORANGE, linewidth=2.2, label="Pace (EMA)")
    ax1.set_ylabel("WPM", color=TEXT, fontsize=9.5, fontweight="bold")
    trimmed_s = float((pace_report.get("edl") or {}).get("trimmed_s", 0.0))
    ax1.set_title(
        f"ArtaCast Pace — Mean {overall.get('mean_wpm', 0):.1f} WPM (TEDx 148 ± 27.6) · Trimmed {trimmed_s:.1f}s",
        color=TEXT, fontsize=10.2, fontweight="bold", loc="left", pad=8,
    )
    ax1.legend(loc="upper right", frameon=True, facecolor=BG, edgecolor=GRID, labelcolor=MUTED, fontsize=7.6, ncol=3)

    ax2.axhspan(PACE_TARGET_ENGAGING_SD_BAND[0], PACE_TARGET_ENGAGING_SD_BAND[1], color=BLUE, alpha=0.18, label="Engaging SD zone (29–39)")
    ax2.plot(xs, run_sd, color=BLUE, linewidth=2.0, label="Running SD (Welford)")
    ax2.plot(xs, ema_sd, color=BLUE, linestyle=":", linewidth=1.5, alpha=0.85, label="Steadiness (EMA SD)")
    ax2.set_ylabel("10 s SD", color=TEXT, fontsize=9.5, fontweight="bold")
    speakers = after.get("speakers") or {}
    spk_bits = [f"{k}: {v.get('mean_wpm', 0):.0f} WPM (SD {v.get('sd_wpm', 0):.1f})" for k, v in speakers.items() if k != "speaker"]
    ax2.set_xlabel("Episode time (minutes, post-cut)" + ("   |   " + " · ".join(spk_bits) if spk_bits else ""), color=MUTED, fontsize=8.6)
    dur_min = max(1.0, float(after.get("duration_s", 0.0)) / 60.0)
    ax2.xaxis.set_major_locator(MultipleLocator(2.0 if dur_min <= 20.0 else 5.0))
    ax2.set_xlim(0.0, dur_min)
    ax2.set_title(
        f"Steadiness — Within-Talk 10 s SD {overall.get('sd_wpm', 0):.1f} WPM (Engaging 29–39 · {overall.get('steadiness_status', '')})",
        color=TEXT, fontsize=9.4, fontweight="bold", loc="left", pad=6,
    )
    ax2.legend(loc="upper right", frameon=True, facecolor=BG, edgecolor=GRID, labelcolor=MUTED, fontsize=7.6, ncol=3)

    fig.subplots_adjust(left=0.08, right=0.97, top=0.90, bottom=0.13)
    fig.savefig(out_png, dpi=100, facecolor=BG)
    plt.close(fig)
    return os.path.isfile(out_png) and os.path.getsize(out_png) > 512


# ── Stage 9: Gemini Editorial (Chapters, Show Notes, Thumbnail Text, Description + AI Disclosure, Highlights)
EDITORIAL_SCHEMA = {
    "type": "OBJECT",
    "properties": {
        "title": {"type": "STRING"},
        "hook": {"type": "STRING"},
        "summary": {"type": "STRING"},
        "takeaways": {"type": "ARRAY", "items": {"type": "STRING"}},
        "quotes": {
            "type": "ARRAY",
            "items": {
                "type": "OBJECT",
                "properties": {
                    "speaker": {"type": "STRING"},
                    "t_s": {"type": "NUMBER"},
                    "text": {"type": "STRING"},
                },
                "required": ["speaker", "t_s", "text"],
            },
        },
        "thumbnail_text": {
            "type": "OBJECT",
            "properties": {
                "headline": {"type": "STRING"},
                "alt_headlines": {"type": "ARRAY", "items": {"type": "STRING"}},
                "honor_badge": {"type": "STRING"},
            },
            "required": ["headline", "alt_headlines", "honor_badge"],
        },
        "chapters": {
            "type": "ARRAY",
            "items": {
                "type": "OBJECT",
                "properties": {
                    "t_s": {"type": "NUMBER"},
                    "title": {"type": "STRING"},
                },
                "required": ["t_s", "title"],
            },
        },
        "highlights": {
            "type": "ARRAY",
            "items": {
                "type": "OBJECT",
                "properties": {
                    "slug": {"type": "STRING"},
                    "title": {"type": "STRING"},
                    "hook": {"type": "STRING"},
                    "beat": {"type": "STRING"},
                    "start_s": {"type": "NUMBER"},
                    "end_s": {"type": "NUMBER"},
                    "reason": {"type": "STRING"},
                },
                "required": ["slug", "title", "hook", "beat", "start_s", "end_s", "reason"],
            },
        },
    },
    "required": ["title", "hook", "summary", "takeaways", "quotes", "thumbnail_text", "chapters", "highlights"],
}


def transcript_lines_for_editorial(words):
    lines, cur = [], []
    for w in words:
        if cur and (w.get("speaker") != cur[0].get("speaker") or w["start"] - cur[-1]["end"] > 1.2 or len(cur) >= 30):
            t = int(cur[0]["start"])
            lines.append(f"[{t // 60:02d}:{t % 60:02d}] {cur[0].get('speaker', 'speaker')}: " + " ".join(x["word"] for x in cur))
            cur = []
        cur.append(w)
    if cur:
        t = int(cur[0]["start"])
        lines.append(f"[{t // 60:02d}:{t % 60:02d}] {cur[0].get('speaker', 'speaker')}: " + " ".join(x["word"] for x in cur))
    return "\n".join(lines)


def fmt_chapter_ts(sec, use_hours=False):
    sec = max(0, int(round(float(sec))))
    h, rem = divmod(sec, 3600)
    m, s = divmod(rem, 60)
    return f"{h}:{m:02d}:{s:02d}" if use_hours else f"{m:02d}:{s:02d}"


def validate_chapters(raw_chapters, duration):
    use_hours = duration >= 3600.0
    pts = []
    for c in (raw_chapters or []):
        t = max(0, min(int(max(0, duration - 10)), int(round(float(c.get("t_s", 0))))))
        title = yt_clean(str(c.get("title") or "").replace(":", " —"), 60)
        if title:
            pts.append((t, title))
    pts.sort(key=lambda x: x[0])
    if not pts:
        return []
    if pts[0][0] > 0:
        pts[0] = (0, pts[0][1])
    clean = [pts[0]]
    for t, title in pts[1:]:
        if t - clean[-1][0] >= 10:
            clean.append((t, title))
    if len(clean) < 3:
        return []
    return [{"t_s": t, "ts": fmt_chapter_ts(t, use_hours), "title": title} for t, title in clean]


def assemble_youtube_description(editorial, chapters, ctx):
    host = str(ctx.get("host_name") or "Emre Karahan")
    host_cred = ", ".join(p for p in [ctx.get("host_department", "Bilkent EEE"), ctx.get("host_honor", "High Honor")] if p)
    guest = str(ctx.get("guest_name") or "Selin Demirsoy")
    guest_cred = ", ".join(p for p in [
        ctx.get("guest_department", "IAED"),
        f"{ctx.get('guest_honor', 'Honor')} student" if ctx.get("guest_honor", "Honor") else "",
        ctx.get("university", "Bilkent University"),
    ] if p)
    ep_url = str(ctx.get("episode_url") or "https://artaquest.com/artacast/")
    apply_url = str(ctx.get("apply_url") or "https://artaquest.com/artacast/")
    channel_url = youtube_channel_url(ctx)

    hook = yt_clean(editorial.get("hook") or f"ArtaCast with {guest} ({guest_cred}).", 140)
    head = [
        hook,
        ep_url,
        "",
        f"Guest: {guest}" + (f" ({guest_cred})" if guest_cred else ""),
        f"Host: {host}" + (f" ({host_cred})" if host_cred else ""),
    ]
    chap_block = ["", "Chapters:"] + [f"{c['ts']} {c['title']}" for c in chapters] if chapters else []
    tail = [
        "",
        f"Apply to be a guest: {apply_url}",
        f"Channel: {channel_url}",
        "",
        AI_DISCLOSURE_TEXT,
    ]

    summary = yt_clean(editorial.get("summary") or "", 900)
    takeaways = [f"• {yt_clean(t, 160)}" for t in (editorial.get("takeaways") or [])[:6] if str(t).strip()]
    mid_lines = []
    if summary:
        mid_lines.extend(["", summary])
    if takeaways:
        mid_lines.extend(["", "Key takeaways:", *takeaways])

    while mid_lines:
        cand = "\n".join(head + mid_lines + chap_block + tail)
        if len(cand) <= 4900 and len(cand.encode("utf-8")) <= 4900:
            return cand
        mid_lines.pop()
    out = "\n".join(head + chap_block + tail)
    while len(out) > 4900 or len(out.encode("utf-8")) > 4900:
        out = out[:-1]
    return out


def snap_highlights(raw_highlights, words, duration):
    if not words:
        return []
    out = []
    for idx, h in enumerate(raw_highlights or []):
        s = max(0.0, min(max(0.0, duration - 20.0), float(h.get("start_s", 0.0))))
        e = max(s + 20.0, min(duration, float(h.get("end_s", s + 35.0))))
        if e - s > 60.0:
            e = s + 55.0
        starts = [w["start"] for w in words if abs(w["start"] - s) <= 2.0]
        ends = [w["end"] for w in words if abs(w["end"] - e) <= 2.0]
        if starts:
            s = max(0.0, min(starts, key=lambda x: abs(x - s)) - 0.15)
        if ends:
            e = min(duration, min(ends, key=lambda x: abs(x - e)) + 0.20)
        if e - s < 20.0 or e - s > 60.0:
            continue
        if any(not (e + 25.0 <= prev["start_s"] or s >= prev["end_s"] + 25.0) for prev in out):
            continue
        slug = sanitize_slug(h.get("slug") or h.get("title"), fallback=f"clip-{len(out)+1}", max_len=40)
        out.append({
            "index": len(out) + 1,
            "slug": slug,
            "title": yt_clean(h.get("title") or f"ArtaCast Highlight {len(out)+1}", 88),
            "hook": yt_clean(h.get("hook") or "", 140),
            "beat": yt_clean(h.get("beat") or "", 40),
            "start_s": round(s, 3),
            "end_s": round(e, 3),
            "duration_s": round(e - s, 2),
            "reason": yt_clean(h.get("reason") or "", 200),
        })
        if len(out) >= 5:
            break
    return out


def generate_editorial_with_gemini(words, duration, ctx, api_key, model):
    transcript = transcript_lines_for_editorial(words)
    host = str(ctx.get("host_name") or "Emre Karahan")
    host_dept = str(ctx.get("host_department") or "Bilkent EEE")
    host_honor = str(ctx.get("host_honor") or "High Honor")
    guest = str(ctx.get("guest_name") or "Selin Demirsoy")
    guest_dept = str(ctx.get("guest_department") or "IAED")
    guest_honor = str(ctx.get("guest_honor") or "Honor")
    topic = str(ctx.get("topic") or "")
    bio = str(ctx.get("bio") or "")
    beats = ", ".join(ctx.get("segments_hint") or ["Intro", "Background", "Studies", "Plans after graduation", "Audience Q&A", "Outro"])

    prompt = (
        "You are the producer for ArtaCast, a 15-minute audio-first academic interview podcast with Bilkent Honor & High Honor students.\n"
        f"Host: {host} ({host_dept}, {host_honor}).\n"
        f"Guest: {guest} ({guest_dept}, {guest_honor}, {ctx.get('university', 'Bilkent University')}).\n"
        f"Topic: {topic}. Bio: {bio[:500]}\n"
        f"Post-cut duration: {duration:.1f}s. Expected beats: {beats}.\n"
        "Return strict JSON matching the schema:\n"
        "1. title: crisp YouTube title <= 95 chars (e.g. 'ArtaCast · Selin Demirsoy — <hook>'), no < or >.\n"
        "2. hook: <= 140 char above-the-fold summary.\n"
        "3. summary: 2–3 concrete sentences.\n"
        "4. takeaways: 4–6 actionable bullets.\n"
        "5. quotes: 2–3 verbatim quotes with speaker and post-cut timestamp t_s.\n"
        "6. thumbnail_text: Orbit v2 thumbnail overlay copy — 'headline' MUST be 2–5 punchy words (<= 34 chars, no guest name, no URL, readable at 168x94), "
        "'alt_headlines' = 2 alternative hooks (<= 34 chars), 'honor_badge' = concise pill (e.g. 'IAED · Honor').\n"
        "7. chapters: 5–6 YouTube chapters aligned to real beat transitions, starting at t_s=0.\n"
        "8. highlights: 3–5 standalone audio/audiogram highlights (25–50 s, max 60 s, >= 25 s apart), avoiding first 60s intro and last 60s outro, "
        "including at least one Studies insight and one Audience Q&A payoff; 'slug' must be lowercase ASCII a-z0-9-.\n\n"
        f"POST-CUT TRANSCRIPT:\n{transcript}"
    )
    raw = gemini_generate_json(model, [{"text": prompt}], EDITORIAL_SCHEMA, api_key, temperature=0.2, max_output_tokens=8192, timeout=120)
    chapters = validate_chapters(raw.get("chapters"), duration)
    highlights = snap_highlights(raw.get("highlights"), words, duration)
    title = yt_clean(raw.get("title") or f"ArtaCast · {guest}" + (f" — {topic}" if topic else ""), 100)
    tt = raw.get("thumbnail_text") or {}
    default_badge = " · ".join(p for p in [guest_dept, guest_honor] if p) or "Honor"
    thumb_text = {
        "headline": yt_clean(tt.get("headline") or topic or "Inside Bilkent Studios", 36),
        "alt_headlines": [yt_clean(x, 36) for x in (tt.get("alt_headlines") or [])[:2] if str(x).strip()],
        "honor_badge": yt_clean(tt.get("honor_badge") or default_badge, 28),
    }
    description = assemble_youtube_description(raw, chapters, ctx)
    return {
        "title": title,
        "hook": yt_clean(raw.get("hook") or "", 140),
        "summary": yt_clean(raw.get("summary") or "", 900),
        "takeaways": [yt_clean(t, 200) for t in (raw.get("takeaways") or [])[:6]],
        "quotes": [
            {"speaker": yt_clean(q.get("speaker") or "", 24), "t_s": round(float(q.get("t_s", 0)), 1), "text": yt_clean(q.get("text") or "", 280)}
            for q in (raw.get("quotes") or [])[:3]
        ],
        "thumbnail_text": thumb_text,
        "chapters": chapters,
        "description": description,
        "ai_disclosure": AI_DISCLOSURE_TEXT,
        "highlights": highlights,
    }


# ── Stage 10: Audio-Only Highlights / CPU FFmpeg Audiograms (Zero Camera Cropping) ─────────────
def write_audiogram_ass(words, start_s, end_s, ass_path):
    """Shorts-safe Orbit v2 ASS captions (#E6E6EC text, #FFA642 active highlight, clear of bottom 22% / right 15%)."""
    clip_w = [w for w in words if w["end"] > start_s and w["start"] < end_s]
    header = (
        "[Script Info]\nScriptType: v4.00+\nPlayResX: 1080\nPlayResY: 1920\nWrapStyle: 2\n\n"
        "[V4+ Styles]\n"
        "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, "
        "Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
        "Style: Orbit,Montserrat,54,&H00ECE6E6,&H0042A6FF,&H00191616,&H55191616,1,0,0,0,100,100,0,0,1,4,0,2,72,180,440,1\n\n"
        "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
    )

    def ass_t(s):
        cs = max(0, int(round(s * 100)))
        h, rem = divmod(cs, 360000)
        m, rem = divmod(rem, 6000)
        sec, cs = divmod(rem, 100)
        return f"{h}:{m:02d}:{sec:02d}.{cs:02d}"

    events, group = [], []
    for w in clip_w:
        group.append(w)
        if len(group) >= 4 or (group[-1]["end"] - group[0]["start"]) >= 1.6:
            st = max(0.0, group[0]["start"] - start_s)
            en = max(st + 0.2, min(end_s - start_s, group[-1]["end"] - start_s))
            parts = []
            for gw in group:
                dur_cs = max(5, int(round((gw["end"] - gw["start"]) * 100)))
                txt = str(gw["word"]).replace("{", "(").replace("}", ")").replace("\\", "")
                parts.append(f"{{\\kf{dur_cs}}}{txt}")
            events.append(f"Dialogue: 0,{ass_t(st)},{ass_t(en)},Orbit,,0,0,0,,{' '.join(parts)}")
            group = []
    if group:
        st = max(0.0, group[0]["start"] - start_s)
        en = max(st + 0.2, min(end_s - start_s, group[-1]["end"] - start_s))
        txt = " ".join(str(g["word"]).replace("{", "(").replace("}", ")") for g in group)
        events.append(f"Dialogue: 0,{ass_t(st)},{ass_t(en)},Orbit,,0,0,0,,{txt}")
    with open(ass_path, "w", encoding="utf-8") as f:
        f.write(header + "\n".join(events) + "\n")


def render_highlight_audiograms_cpu(norm_wav, words, highlights, out_dir, tmp_dir, render_audiograms=True):
    """Render CPU-only Orbit v2 audiogram MP4s (or audio-only .m4a extracts) strictly from norm_wav."""
    rendered = []
    for h in highlights:
        slug = sanitize_slug(h.get("slug"), fallback=f"clip-{h['index']:02d}", max_len=40)
        stem = f"CLIP-{h['index']:02d}-{slug}"
        if render_audiograms:
            out_file = os.path.join(out_dir, stem + ".mp4")
            out_jpg = os.path.join(out_dir, stem + ".jpg")
            ass_path = os.path.join(tmp_dir, stem + ".ass")
            write_audiogram_ass(words, h["start_s"], h["end_s"], ass_path)
            esc_ass = ass_path.replace("\\", "/").replace(":", "\\:").replace("'", "\\'")
            vfilt = (
                "color=c=0x0D0D0F:s=1080x1920:r=30[bg];"
                "[bg]drawbox=x=72:y=560:w=936:h=420:color=0x161619:t=fill,"
                "drawbox=x=72:y=560:w=936:h=4:color=0x42A6FF:t=fill,"
                "drawbox=x=72:y=976:w=936:h=4:color=0x42A6FF:t=fill[panel];"
                "[0:a]showwaves=s=880x260:mode=cline:rate=30:colors=0xFFA642[sw];"
                f"[panel][sw]overlay=(W-w)/2:640:shortest=1,ass='{esc_ass}',format=yuv420p[vout]"
            )
            sh([
                FF, "-y", "-ss", f"{h['start_s']:.3f}", "-to", f"{h['end_s']:.3f}", "-i", norm_wav,
                "-filter_complex", vfilt,
                "-map", "[vout]", "-map", "0:a:0",
                "-af", "highpass=f=60,loudnorm=I=-14:TP=-1.0:LRA=11",
                "-c:v", "libx264", "-preset", "veryfast", "-crf", "20", "-vsync", "cfr", "-r", "30",
                "-color_primaries", "bt709", "-color_trc", "bt709", "-colorspace", "bt709", "-color_range", "tv",
                "-pix_fmt", "yuv420p", "-c:a", "aac", "-b:a", "192k", "-ar", "48000",
                "-movflags", "+faststart", "-shortest", out_file,
            ])
            sh([FF, "-y", "-ss", "2.0", "-i", out_file, "-vframes", "1", "-q:v", "3", out_jpg], check=False)
            rendered.append({
                **h,
                "slug": slug,
                "kind": "audiogram",
                "file": os.path.basename(out_file),
                "thumb": os.path.basename(out_jpg) if os.path.isfile(out_jpg) else "",
                "bytes": os.path.getsize(out_file),
            })
        else:
            out_file = os.path.join(out_dir, stem + ".m4a")
            sh([
                FF, "-y", "-ss", f"{h['start_s']:.3f}", "-to", f"{h['end_s']:.3f}", "-i", norm_wav,
                "-af", "highpass=f=60,loudnorm=I=-14:TP=-1.0:LRA=11",
                "-c:a", "aac", "-b:a", "192k", "-ar", "48000", "-movflags", "+faststart", out_file,
            ])
            rendered.append({
                **h,
                "slug": slug,
                "kind": "audio",
                "file": os.path.basename(out_file),
                "thumb": "",
                "bytes": os.path.getsize(out_file),
            })
    return rendered


# ── Stage 11: Optional Direct YouTube Resumable Upload ────────────────────────────────────────
def upload_to_youtube_resumable(out_path, upload_url, expected_mime=""):
    total_b = os.path.getsize(out_path)
    mime_t = "video/webm" if out_path.lower().endswith(".webm") else "video/mp4"
    if expected_mime and expected_mime != mime_t:
        raise RuntimeError(f"mime mismatch ({mime_t} != {expected_mime}); delegating to pump")
    chunk_b, off_b, yt_vid = 16 * 1024 * 1024, 0, ""
    with open(out_path, "rb") as vf:
        while off_b < total_b:
            vf.seek(off_b)
            data_b = vf.read(min(chunk_b, total_b - off_b))
            end_b = off_b + len(data_b) - 1
            for attempt in range(4):
                req = urllib.request.Request(
                    upload_url,
                    data=data_b,
                    method="PUT",
                    headers={
                        "Content-Type": mime_t,
                        "Content-Length": str(len(data_b)),
                        "Content-Range": f"bytes {off_b}-{end_b}/{total_b}",
                    },
                )
                try:
                    with urllib.request.urlopen(req, timeout=180) as resp:
                        body_j = json.loads(resp.read().decode("utf-8", "replace") or "{}")
                        yt_vid = str(body_j.get("id") or "")
                        off_b = total_b
                        break
                except urllib.error.HTTPError as he:
                    if he.code == 308:
                        rng = he.headers.get("Range") or ""
                        m_rng = re.search(r"bytes=0-(\d+)", rng)
                        off_b = (int(m_rng.group(1)) + 1) if m_rng else (end_b + 1)
                        break
                    if attempt < 3 and he.code >= 500:
                        time.sleep(3 * (attempt + 1))
                        continue
                    raise
                except Exception:
                    if attempt < 3:
                        time.sleep(3 * (attempt + 1))
                        continue
                    raise
    if not yt_vid:
        raise RuntimeError("upload completed without video id")
    return yt_vid


# ── Main Orchestrator ──────────────────────────────────────────────────────────────────────────
def run_pipeline(args):
    t0 = time.time()
    out_dir = os.path.abspath(args.out_dir)
    os.makedirs(out_dir, exist_ok=True)
    tmp_dir = tempfile.mkdtemp(prefix="artacast-finish-")
    cfg = load_config(args.config)
    ctx = load_context(args.context, args.context_b64)
    for k, v in (cfg.get("default_personas") or {}).items():
        ctx.setdefault(k, v)

    api_key = os.environ.get("GEMINI_API_KEY", "").strip()
    asr_model = resolve_model("asr", args.asr_model, ctx, cfg)
    editorial_model = resolve_model("editorial", args.editorial_model, ctx, cfg)

    out_base = sanitize_slug(args.out_base or ctx.get("out_base") or f"artacast-{ctx.get('request_id', 'ep')}", fallback="artacast-ep", max_len=64)
    req_id = str(ctx.get("request_id") or args.request_id or "")
    trim_cfg = {**(cfg.get("trim") or {}), **(ctx.get("trim_cfg") or {})}
    trim_enabled = (not args.no_trim) and bool(ctx.get("trim_enabled", trim_cfg.get("enabled", True)))
    clips_enabled = (not args.no_clips) and bool(ctx.get("render_clips", True))
    audiograms_enabled = (not args.audio_only_clips) and bool(ctx.get("render_audiograms", cfg.get("render_audiograms", True)))
    ema_alpha = float(ctx.get("pace_ema_alpha", (cfg.get("pace") or {}).get("ema_alpha", PACE_DEFAULT_EMA_ALPHA)))

    report = {
        "request": req_id,
        "audio_only": True,
        "models": {"audio_cleanup": "ffmpeg afftdn", "asr": asr_model, "editorial": editorial_model},
        "model": "ffmpeg afftdn",
        "steps": [],
        "warnings": [],
        "lufs_before": None,
        "lufs_after": None,
        "outputs": [],
    }

    def step(name, ok, **kw):
        report["steps"].append({"step": name, "ok": bool(ok), "t": round(time.time() - t0, 1), **kw})
        print(f"[{time.time()-t0:7.1f}s] {name}: {'ok' if ok else 'FAIL'} {json.dumps(kw, default=str)[:400]}", flush=True)

    try:
        # 1. Raw recording (relay audio-plus-CPU-visual recording or pure audio)
        try:
            if args.raw.startswith("http"):
                ext = os.path.splitext(args.raw.split("?")[0])[1].lower() or ".mp4"
                raw = download(args.raw, os.path.join(tmp_dir, "raw" + ext))
            else:
                raw = os.path.abspath(args.raw)
                if not os.path.isfile(raw):
                    raise RuntimeError(f"missing raw file: {raw}")
            info = probe(raw)
            step("raw", True, path=os.path.basename(raw), bytes=os.path.getsize(raw), duration=round(info["duration"], 1), has_visual=bool(info["video"]))
        except Exception as e:
            step("raw", False, error=str(e)[:500])
            json.dump(report, open(os.path.join(out_dir, out_base + "-report.json"), "w"), indent=1)
            print("ARTACAST_FAILED raw", flush=True)
            return 1

        raw_ext, has_visual, duration = os.path.splitext(raw)[1].lower(), bool(info["video"]), info["duration"]

        # Optional thumbnail fetched early so audio-only YouTube renders can use it as the cover
        thumb_path = ""
        thumb_url = args.thumb_url or str(ctx.get("thumb_url") or "")
        if thumb_url.startswith("http"):
            try:
                thumb_path = os.path.join(out_dir, out_base + "-thumbnail.png")
                download(thumb_url, thumb_path)
                step("thumbnail", True)
            except Exception as e:
                thumb_path = ""
                step("thumbnail", False, error=str(e)[:200])

        # 2. Extract 48 kHz mono PCM + FFmpeg afftdn cleanup
        in_wav = os.path.join(tmp_dir, "in.wav")
        sh([FF, "-y", "-i", raw, "-vn", "-ac", "1", "-ar", "48000", "-c:a", "pcm_s16le", in_wav])
        report["lufs_before"] = lufs(in_wav)
        step("extract", True, seconds=round(probe(in_wav)["duration"], 1), lufs_before=report["lufs_before"])

        enh_wav = os.path.join(tmp_dir, "enh.wav")
        try:
            sh([FF, "-y", "-i", in_wav, "-af", "highpass=f=60,afftdn=nf=-25:tn=1", "-ar", "48000", "-c:a", "pcm_s16le", enh_wav])
            after_l = lufs(enh_wav)
            if report["lufs_before"] is not None and after_l is not None and after_l < report["lufs_before"] - 18:
                raise RuntimeError(f"afftdn suppressed signal: {report['lufs_before']} -> {after_l} LUFS")
            step("enhance", True, model="ffmpeg afftdn", lufs_after=after_l)
        except Exception as e:
            step("enhance", False, error=str(e)[:300])
            shutil.copy(in_wav, enh_wav)
            report["model"] = "none"

        # 3. Gemini API word-timestamp transcript
        raw_words, lang = [], "en"
        if api_key:
            try:
                lang, raw_words = transcribe_with_gemini(enh_wav, duration, ctx, api_key, tmp_dir, model=asr_model)
                step("transcribe", True, provider="gemini", model=asr_model, lang=lang, words=len(raw_words))
            except Exception as e:
                report["warnings"].append(f"ASR degraded: {str(e)[:200]}")
                step("transcribe", False, error=str(e)[:400])
        else:
            report["warnings"].append("GEMINI_API_KEY not set")
            step("transcribe", False, error="GEMINI_API_KEY not set")

        # 4. Pace analysis (before) + speech-protected FFmpeg dead-air tightening
        pace_before = compute_pace_metrics(raw_words, duration, alpha=ema_alpha) if raw_words else None
        edl = {
            "segments": [(0.0, duration)], "cuts": [],
            "duration_before": round(duration, 3), "duration_after": round(duration, 3),
            "trimmed_s": 0.0, "internal_cuts": 0, "status": "disabled",
        }
        enh_for_norm = enh_wav
        if trim_enabled and raw_words:
            try:
                silences = detect_silence_intervals(
                    enh_wav,
                    noise_db=float(trim_cfg.get("noise_db", -45.0)),
                    min_dur=float(trim_cfg.get("min_silence_s", 1.8)),
                )
                edl = build_pace_edl(duration, raw_words, silences, trim_cfg)
                if edl["status"] == "ok" and edl["trimmed_s"] >= 0.25:
                    enh_cut = os.path.join(tmp_dir, "enh_cut.wav")
                    cut_dur = apply_audio_edl(enh_wav, enh_cut, edl["segments"], xfade_s=float(trim_cfg.get("xfade_s", 0.04)))
                    if abs(cut_dur - edl["duration_after"]) <= 0.15:
                        enh_for_norm = enh_cut
                        step("pace-trim", True, trimmed_s=edl["trimmed_s"], internal_cuts=edl["internal_cuts"])
                    else:
                        edl.update({"status": "audio_length_mismatch", "segments": [(0.0, duration)], "trimmed_s": 0.0})
                        step("pace-trim", False, error=f"cut dur {cut_dur:.3f}s != {edl['duration_after']:.3f}s")
                else:
                    step("pace-trim", True, trimmed_s=0.0, status=edl["status"])
            except Exception as e:
                edl.update({"status": "failed", "segments": [(0.0, duration)], "trimmed_s": 0.0})
                step("pace-trim", False, error=str(e)[:300])

        # 5. Two-pass -14 LUFS / -1.0 dBTP / LRA 11 loudnorm
        norm_wav = os.path.join(tmp_dir, "norm.wav")
        target = "loudnorm=I=-14:TP=-1.0:LRA=11"
        try:
            r = sh([FF, "-i", enh_for_norm, "-af", f"highpass=f=60,{target}:print_format=json", "-f", "null", "-"], check=False)
            m = re.search(r"\{[^{}]*\"input_i\"[^{}]*\}", r.stderr, re.S)
            meas = json.loads(m.group(0)) if m else {}
            if meas:
                second = (
                    f"highpass=f=60,{target}:measured_I={meas['input_i']}:measured_TP={meas['input_tp']}"
                    f":measured_LRA={meas['input_lra']}:measured_thresh={meas['input_thresh']}"
                    f":offset={meas['target_offset']}:linear=true:print_format=summary"
                )
            else:
                second = f"highpass=f=60,{target}"
            sh([FF, "-y", "-i", enh_for_norm, "-af", second, "-ar", "48000", "-c:a", "pcm_s16le", norm_wav])
            report["lufs_after"] = lufs(norm_wav)
            step("loudnorm", True, lufs_after=report["lufs_after"])
        except Exception as e:
            step("loudnorm", False, error=str(e)[:400])
            shutil.copy(enh_for_norm, norm_wav)

        # 6. Audio master (.m4a) + YouTube-ready master (.mp4/.webm from relay CPU-visual or CPU audiogram)
        did_trim = enh_for_norm != enh_wav
        expected_dur = edl["duration_after"] if did_trim else duration

        audio_master = os.path.join(out_dir, out_base + "-audio.m4a")
        sh([FF, "-y", "-i", norm_wav, "-c:a", "aac", "-b:a", "256k", "-ar", "48000", "-movflags", "+faststart", audio_master])
        afi, aftp, acut = enforce_true_peak(audio_master, norm_wav, tmp_dir, video_src=None)
        if acut > 0:
            step("audio-true-peak", True, cut_db=acut, lufs=afi, tp=aftp)
        step("audio-master", True, out=os.path.basename(audio_master), lufs=afi, tp=aftp)

        out_path = ""
        try:
            if has_visual and did_trim:
                out_path = os.path.join(out_dir, out_base + ".mp4")
                render_trimmed_relay_visual_cpu(raw, norm_wav, out_path, edl["segments"], tmp_dir)
                v_src = out_path
            elif has_visual:
                if raw_ext == ".webm":
                    out_path = os.path.join(out_dir, out_base + ".webm")
                    sh([FF, "-y", "-i", raw, "-i", norm_wav, "-map", "0:v:0", "-map", "1:a:0", "-c:v", "copy", "-c:a", "libopus", "-b:a", "192k", "-shortest", out_path])
                else:
                    out_path = os.path.join(out_dir, out_base + ".mp4")
                    sh([FF, "-y", "-i", raw, "-i", norm_wav, "-map", "0:v:0", "-map", "1:a:0", "-c:v", "copy", "-c:a", "aac", "-b:a", "256k", "-ar", "48000", "-movflags", "+faststart", "-shortest", out_path])
                v_src = raw
            else:
                out_path = os.path.join(out_dir, out_base + ".mp4")
                render_youtube_audiogram_master_cpu(norm_wav, out_path, thumb_path=thumb_path)
                v_src = out_path
            o = probe(out_path)
            if not (os.path.getsize(out_path) > 0 and o["video"] and o["audio"] and abs(o["duration"] - expected_dur) < max(2.0, 0.02 * expected_dur)):
                raise RuntimeError(f"mux duration check failed ({o['duration']:.1f}s vs {expected_dur:.1f}s)")
            fi, ftp, cut = enforce_true_peak(out_path, norm_wav, tmp_dir, video_src=v_src)
            if cut > 0:
                step("true-peak", True, cut_db=cut)
            report["lufs_final"], report["tp_final"] = fi, ftp
            step("mux", True, out=os.path.basename(out_path), duration=round(o["duration"], 1), lufs=fi, tp=ftp, trimmed=did_trim, visual_source=("relay" if has_visual else "cpu_audiogram"))
        except Exception as e:
            step("mux", False, error=str(e)[:400])
            did_trim = False
            edl.update({"status": "mux_fallback", "segments": [(0.0, duration)], "trimmed_s": 0.0})
            if enh_for_norm != enh_wav:
                sh([FF, "-y", "-i", enh_wav, "-af", f"highpass=f=60,{target}", "-ar", "48000", "-c:a", "pcm_s16le", norm_wav])
            out_path = os.path.join(out_dir, out_base + "-fallback.mp4")
            if has_visual:
                sh([FF, "-y", "-i", raw, "-i", norm_wav, "-map", "0:v:0", "-map", "1:a:0", "-c:v", "libx264", "-preset", "veryfast", "-crf", "20", "-vsync", "cfr", "-r", "30", "-c:a", "aac", "-b:a", "256k", "-movflags", "+faststart", "-shortest", out_path])
            else:
                render_youtube_audiogram_master_cpu(norm_wav, out_path, thumb_path="")
            report["lufs_final"], report["tp_final"] = loudness(out_path)
            step("mux-fallback", True, out=os.path.basename(out_path))

        # 7. Post-cut transcript, WebVTT, pace report/chart, Gemini editorial & CPU audiogram highlights
        transcript_file = vtt_file = pace_report_file = pace_chart_file = editorial_file = ""
        pace_summary, clips_out = {}, []
        if raw_words:
            final_dur = probe(out_path)["duration"] if os.path.isfile(out_path) else duration
            final_words = remap_words(raw_words, edl["segments"]) if did_trim else raw_words

            transcript_file = out_base + "-transcript.json"
            json.dump(
                {"language": lang, "duration_s": round(final_dur, 2), "words": final_words},
                open(os.path.join(out_dir, transcript_file), "w", encoding="utf-8"),
                indent=1,
                ensure_ascii=False,
            )

            try:
                vtt_text, vtt_trunc = format_vtt(final_words, max_bytes=480000)
                if vtt_text:
                    vtt_file = out_base + "-captions.vtt"
                    open(os.path.join(out_dir, vtt_file), "w", encoding="utf-8").write(vtt_text)
                    if vtt_trunc:
                        report["warnings"].append("captions.vtt truncated at complete cue boundary (480 KB limit)")
                    step("captions-vtt", True, file=vtt_file, bytes=len(vtt_text.encode("utf-8")), truncated=vtt_trunc)
            except Exception as e:
                step("captions-vtt", False, error=str(e)[:200])

            try:
                pace_after = compute_pace_metrics(final_words, final_dur, alpha=ema_alpha)
                pace_report = {
                    "version": 2,
                    "request": req_id,
                    "diarization": "gemini",
                    "target": {
                        "dataset": "TEDx",
                        "bin_s": PACE_BIN_S,
                        "mean_wpm": PACE_TARGET_MEAN_WPM,
                        "mean_sd": PACE_TARGET_MEAN_SD,
                        "mean_band_wpm": list(PACE_TARGET_MEAN_BAND),
                        "engaging_sd_band": list(PACE_TARGET_ENGAGING_SD_BAND),
                    },
                    "edl": edl,
                    "before": pace_before,
                    "after": pace_after,
                }
                pace_report_file = out_base + "-pace_report.json"
                json.dump(pace_report, open(os.path.join(out_dir, pace_report_file), "w", encoding="utf-8"), indent=1)
                ov = pace_after["overall"]
                pace_summary = {
                    "mean_wpm": ov["mean_wpm"],
                    "sd_wpm": ov["sd_wpm"],
                    "ema_wpm": ov["ema_wpm"],
                    "ema_sd": ov["ema_sd"],
                    "pace_status": ov["pace_status"],
                    "steadiness_status": ov["steadiness_status"],
                    "trimmed_s": edl["trimmed_s"],
                }
                step("pace-report", True, **pace_summary)
                chart_name = out_base + "-pace_chart.png"
                if render_pace_chart(pace_report, os.path.join(out_dir, chart_name)):
                    pace_chart_file = chart_name
                    step("pace-chart", True, file=pace_chart_file)
            except Exception as e:
                step("pace-report", False, error=str(e)[:300])

            if api_key:
                try:
                    editorial = generate_editorial_with_gemini(final_words, final_dur, ctx, api_key, model=editorial_model)
                    if clips_enabled and editorial.get("highlights"):
                        try:
                            clips_out = render_highlight_audiograms_cpu(
                                norm_wav,
                                final_words,
                                editorial["highlights"],
                                out_dir,
                                tmp_dir,
                                render_audiograms=audiograms_enabled,
                            )
                            editorial["highlights"] = clips_out
                            step("highlights", True, count=len(clips_out), mode=("audiogram" if audiograms_enabled else "audio"))
                        except Exception as ce:
                            step("highlights", False, error=str(ce)[:300])
                    editorial_file = out_base + "-editorial.json"
                    json.dump(editorial, open(os.path.join(out_dir, editorial_file), "w", encoding="utf-8"), indent=1, ensure_ascii=False)
                    step(
                        "editorial",
                        True,
                        model=editorial_model,
                        chapters=len(editorial["chapters"]),
                        highlights=len(editorial["highlights"]),
                        thumb_headline=editorial["thumbnail_text"]["headline"],
                    )
                except Exception as e:
                    step("editorial", False, error=str(e)[:300])

        # 8. Optional direct YouTube resumable upload (audio-plus-CPU-visual master)
        yt_url = args.yt_upload_url or str(ctx.get("yt_upload_url") or "")
        yt_mime = args.yt_upload_mime or str(ctx.get("yt_upload_mime") or "")
        if yt_url.startswith("https://www.googleapis.com/upload/youtube/v3/videos") and os.path.isfile(out_path):
            try:
                yt_vid = upload_to_youtube_resumable(out_path, yt_url, expected_mime=yt_mime)
                report["yt_video_id"] = yt_vid
                step("youtube-upload", True, video_id=yt_vid)
            except Exception as e:
                step("youtube-upload", False, error=str(e)[:300])

        report["outputs"] = sorted(os.path.basename(p) for p in glob.glob(os.path.join(out_dir, "*")) if os.path.isfile(p))
        report["seconds"] = round(time.time() - t0, 1)
        report["pace"] = pace_summary
        json.dump(report, open(os.path.join(out_dir, out_base + "-report.json"), "w", encoding="utf-8"), indent=1)
        done_payload = {
            "model": report["model"],
            "models": report["models"],
            "lufs_before": report["lufs_before"],
            "lufs_after": report["lufs_after"],
            "lufs_final": report.get("lufs_final"),
            "tp_final": report.get("tp_final"),
            "yt_video_id": report.get("yt_video_id", ""),
            "master_file": os.path.basename(out_path) if out_path else "",
            "audio_master_file": os.path.basename(audio_master),
            "transcript_file": transcript_file,
            "vtt_file": vtt_file,
            "pace_report": pace_report_file,
            "pace_chart": pace_chart_file,
            "editorial": editorial_file,
            "clips": clips_out,
            "pace": pace_summary,
            "outputs": report["outputs"],
        }
        print("ARTACAST_DONE " + json.dumps(done_payload, ensure_ascii=False), flush=True)
        return 0
    finally:
        shutil.rmtree(tmp_dir, ignore_errors=True)


def main():
    ap = argparse.ArgumentParser(description="ArtaCast CPU-only audio-first finishing pipeline (FFmpeg + Gemini API)")
    ap.add_argument("--raw", required=True, help="Local path or HTTP(S) URL to 15-min recording")
    ap.add_argument("--out-dir", required=True, help="Output directory")
    ap.add_argument("--out-base", default="", help="Filename stem")
    ap.add_argument("--config", default="", help="Path to finish-config.json")
    ap.add_argument("--context", default="", help="Path to public-only context JSON file")
    ap.add_argument("--context-b64", default="", help="Base64-encoded public-only context JSON")
    ap.add_argument("--request-id", default="")
    ap.add_argument("--thumb-url", default="")
    ap.add_argument("--yt-upload-url", default="")
    ap.add_argument("--yt-upload-mime", default="")
    ap.add_argument("--asr-model", default="", help="Override Gemini ASR model (default from config: gemini-3.5-flash-lite)")
    ap.add_argument("--editorial-model", default="", help="Override Gemini editorial model (default from config: gemini-3.5-flash-lite)")
    ap.add_argument("--no-trim", action="store_true", help="Disable dead-air tightening")
    ap.add_argument("--no-clips", action="store_true", help="Skip highlight rendering")
    ap.add_argument("--audio-only-clips", action="store_true", help="Emit .m4a audio highlights instead of CPU FFmpeg audiograms")
    sys.exit(run_pipeline(ap.parse_args()))


if __name__ == "__main__":
    main()
