import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { LiveTranscriptEngine } from "./live-transcript-engine.ts";

const TEN_WORDS = "one two three four five six seven eight nine ten";

describe("LiveTranscriptEngine relay + browser deduplication", () => {
  it("keeps a single caption and single WPM count when relay and browser speak the same words", () => {
    const callStartedAt = 1_700_000_000_000;
    let now = callStartedAt;
    const engine = new LiveTranscriptEngine(callStartedAt, () => now);

    // 40 s of steady 150 WPM (10 words per 4 s utterance = 2.5 words/s).
    // Browser (uid 7) emits interims during each 4 s utterance and a final at its end.
    // Simultaneously, Azure relay (uid 0) emits interims and finals for the exact same words.
    let lastTick = null;
    for (let sec = 1; sec <= 40; sec += 1) {
      now = callStartedAt + sec * 1000;
      const uttIdx = Math.floor((sec - 1) / 4);
      const uttStartMs = uttIdx * 4000;
      const offsetInUtt = sec - uttIdx * 4; // 1, 2, 3, or 4

      if (offsetInUtt < 4) {
        const partialCount = Math.round(offsetInUtt * 2.5);
        const partialText = TEN_WORDS.split(" ").slice(0, partialCount).join(" ");
        engine.ingestCaption(
          7,
          "Host",
          {
            id: "7-interim",
            text: partialText,
            final: false,
            startMs: uttStartMs,
            endMs: sec * 1000,
          },
          now,
        );
        // Relay emits an interim for the same ongoing speech — must be suppressed
        const relayAccepted = engine.ingestRelay(
          { text: partialText, final: false, start_s: uttStartMs / 1000, end_s: sec },
          now,
        );
        assert.equal(relayAccepted, false, `relay interim at sec=${sec} should be deduplicated`);
        assert.equal(engine.interims[0], undefined, `uid 0 interim must not appear at sec=${sec}`);
      } else {
        engine.ingestCaption(
          7,
          "Host",
          {
            id: `7-final-${uttIdx}`,
            text: TEN_WORDS,
            final: true,
            startMs: uttStartMs,
            endMs: sec * 1000,
          },
          now,
        );
        // Relay emits a final for the same utterance — must be suppressed
        const relayAccepted = engine.ingestRelay(
          { text: TEN_WORDS, final: true, start_s: uttStartMs / 1000, end_s: sec },
          now,
        );
        assert.equal(relayAccepted, false, `relay final at sec=${sec} should be deduplicated`);
      }

      lastTick = engine.tick(now, 7);
    }

    assert.ok(lastTick !== null && lastTick.meterTicked);
    // Exactly 10 utterances from uid 7, zero duplicates from uid 0
    assert.equal(engine.lines.length, 10);
    assert.ok(engine.lines.every((l) => l.uid === 7));
    assert.equal(lastTick.totalWords, 100);

    // Single WPM count (~150 WPM, definitely not double-counted ~300 WPM)
    assert.ok(
      lastTick.wpm >= 140 && lastTick.wpm <= 160,
      `expected ~150 WPM without double-counting, got ${lastTick.wpm}`,
    );
    assert.equal(lastTick.speakerWpm[0], undefined);
    assert.ok(
      (lastTick.speakerWpm[7] ?? 0) >= 140 && (lastTick.speakerWpm[7] ?? 0) <= 160,
      `expected speaker 7 ~150 WPM, got ${lastTick.speakerWpm[7]}`,
    );
  });

  it("blocks both relay uid-0 interims and finals while a browser interim is active (even before any browser final)", () => {
    const callStartedAt = 1_700_000_000_000;
    let now = callStartedAt + 5_000;
    const engine = new LiveTranscriptEngine(callStartedAt, () => now);

    // Browser uid 7 starts a long utterance (only interims so far, zero finalized lines)
    engine.ingestCaption(
      7,
      "Host",
      { id: "7-interim", text: "we are speaking live", final: false, startMs: 3000, endMs: 5000 },
      now,
    );
    assert.equal(engine.lines.length, 0);

    // 4 s later, browser interim is still active (< 6 s), and relay emits both an interim and a final
    now = callStartedAt + 9_000;
    assert.equal(
      engine.ingestRelay({ text: "we are speaking live now", final: false, start_s: 3, end_s: 8 }, now),
      false,
    );
    assert.equal(
      engine.ingestRelay({ text: "we are speaking live now", final: true, start_s: 3, end_s: 8.5 }, now),
      false,
    );
    // Direct uid 0 ingestion also obeys the duplicate guard
    assert.equal(
      engine.ingestCaption(
        0,
        "Live mix",
        { id: "relay-direct-f", text: "we are speaking live now", final: true, startMs: 3000, endMs: 8500 },
        now,
      ),
      false,
    );

    assert.equal(engine.lines.length, 0);
    assert.equal(engine.interims[0], undefined);
    assert.equal(engine.interims[7]?.text, "we are speaking live");
  });

  it("evicts an existing uid-0 interim when browser speech starts and never leaks uid-0 into other speakers' meters", () => {
    const callStartedAt = 1_700_000_000_000;
    let now = callStartedAt + 2_000;
    const engine = new LiveTranscriptEngine(callStartedAt, () => now);

    // Relay runs first while no browser ASR has reported yet
    assert.equal(
      engine.ingestRelay({ text: "hello from relay", final: false, start_s: 0, end_s: 1.5 }, now),
      true,
    );
    assert.ok(engine.interims[0] !== undefined);

    // Browser speaker 7 starts speaking: uid 0 interim is immediately cleared
    now = callStartedAt + 3_000;
    engine.ingestCaption(
      7,
      "Host",
      { id: "7-interim", text: "hello from browser", final: false, startMs: 2000, endMs: 3000 },
      now,
    );
    assert.equal(engine.interims[0], undefined);
    assert.equal(engine.interims[7]?.text, "hello from browser");

    // Feed 36 s of steady 120 WPM (2 words/s) ONLY on uid 7; uid 0 must never contribute to uid 7 or total WPM
    let lastTick = null;
    for (let sec = 4; sec <= 40; sec += 1) {
      now = callStartedAt + sec * 1000;
      if (sec % 2 === 0) {
        engine.ingestCaption(
          7,
          "Host",
          { id: `7-f-${sec}`, text: "one two three four", final: true, startMs: (sec - 2) * 1000, endMs: sec * 1000 },
          now,
        );
      }
      lastTick = engine.tick(now, 7);
    }

    assert.ok(lastTick !== null && lastTick.meterTicked);
    assert.equal(lastTick.speakerWpm[0], undefined);
    assert.ok(
      lastTick.wpm >= 115 && lastTick.wpm <= 125,
      `expected ~120 WPM from speaker 7 alone, got ${lastTick.wpm}`,
    );
  });

  it("falls back to relay uid-0 when browser ASR is unavailable", () => {
    const callStartedAt = 1_700_000_000_000;
    let now = callStartedAt;
    const engine = new LiveTranscriptEngine(callStartedAt, () => now);

    let lastTick = null;
    for (let sec = 1; sec <= 40; sec += 1) {
      now = callStartedAt + sec * 1000;
      if (sec % 4 === 0) {
        const accepted = engine.ingestRelay(
          { text: TEN_WORDS, final: true, start_s: sec - 4, end_s: sec },
          now,
        );
        assert.equal(accepted, true);
      }
      lastTick = engine.tick(now, 7);
    }

    assert.ok(lastTick !== null && lastTick.meterTicked);
    assert.equal(engine.lines.length, 10);
    assert.ok(engine.lines.every((l) => l.uid === 0));
    assert.ok(
      lastTick.wpm >= 140 && lastTick.wpm <= 160,
      `expected ~150 WPM from relay fallback, got ${lastTick.wpm}`,
    );
  });
});
