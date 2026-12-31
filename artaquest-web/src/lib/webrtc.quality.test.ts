import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  MAX_CONSECUTIVE_RESTARTS,
  STATS_SLEEP_GAP_MS,
  canTriggerRestart,
  createRestartGate,
  detectIcePathType,
  normalizeIceServers,
  rankIceUrl,
  recordRestart,
  resetRestartGate,
  shouldResetStatsAfterSleep,
} from "./webrtc-quality.ts";
import { emitRelayTranscript, subscribeRelayTranscript } from "./relay-transcript-bus.ts";

const FALLBACK_STUN: RTCIceServer[] = [
  { urls: ["stun:stun.l.google.com:19302"] },
];

describe("normalizeIceServers & rankIceUrl", () => {
  it("ranks UDP before TCP and TURNS (443) last", () => {
    assert.equal(rankIceUrl("turn:relay.example:3478?transport=udp"), 0);
    assert.equal(rankIceUrl("turn:relay.example:443?transport=tcp"), 1);
    assert.equal(rankIceUrl("turns:relay.example:443?transport=tcp"), 2);
  });

  it("sorts relay URLs by transport preference and deduplicates entries", () => {
    const res = normalizeIceServers([
      { urls: ["stun:stun.cloudflare.com:3478"] },
      {
        urls: [
          "turns:turn.example:443?transport=tcp",
          "turn:turn.example:443?transport=tcp",
          "turn:turn.example:3478?transport=udp",
          "turn:turn.example:3478?transport=udp",
        ],
        username: "u",
        credential: "p",
      },
    ], FALLBACK_STUN);
    assert.ok(res);
    assert.equal(res.length, 2);
    assert.deepEqual(res[1].urls, [
      "turn:turn.example:3478?transport=udp",
      "turn:turn.example:443?transport=tcp",
      "turns:turn.example:443?transport=tcp",
    ]);
  });

  it("prepends fallback STUN when server list contains only TURN servers", () => {
    const res = normalizeIceServers([
      { urls: ["turns:turn.example:443?transport=tcp"], username: "u", credential: "p" },
    ], FALLBACK_STUN);
    assert.ok(res);
    assert.equal(res.length, 2);
    assert.deepEqual(res[0], FALLBACK_STUN[0]);
  });

  it("trims single-string urls consistently with array urls", () => {
    const res = normalizeIceServers([
      { urls: "  stun:stun.cloudflare.com:3478  " },
      { urls: "   " },
    ], FALLBACK_STUN);
    assert.ok(res);
    assert.equal(res.length, 1);
    assert.equal(res[0].urls, "stun:stun.cloudflare.com:3478");
  });

  it("returns null on empty or malformed inputs so existing STUN stays intact", () => {
    assert.equal(normalizeIceServers(null, FALLBACK_STUN), null);
    assert.equal(normalizeIceServers([], FALLBACK_STUN), null);
    assert.equal(normalizeIceServers([{ urls: [] }, "bad"], FALLBACK_STUN), null);
  });
});

describe("detectIcePathType (non-PII candidate classification)", () => {
  it("detects direct path from host/srflx nominated candidate pair", () => {
    const stats = [
      { type: "local-candidate", id: "lc1", candidateType: "srflx", ip: "203.0.113.1" },
      { type: "remote-candidate", id: "rc1", candidateType: "host", ip: "198.51.100.2" },
      { type: "candidate-pair", nominated: true, state: "succeeded", localCandidateId: "lc1", remoteCandidateId: "rc1" },
    ];
    assert.equal(detectIcePathType(stats), "direct");
  });

  it("detects relay path when either local or remote candidate is relay", () => {
    const stats = [
      { type: "local-candidate", id: "lc1", candidateType: "relay" },
      { type: "remote-candidate", id: "rc1", candidateType: "srflx" },
      { type: "candidate-pair", nominated: true, state: "succeeded", localCandidateId: "lc1", remoteCandidateId: "rc1" },
    ];
    assert.equal(detectIcePathType(stats), "relay");
  });

  it("returns unknown when no nominated/succeeded candidate pair exists", () => {
    assert.equal(detectIcePathType([]), "unknown");
    assert.equal(detectIcePathType(null), "unknown");
  });
});

describe("RestartGate coalescing & storm suppression", () => {
  it("suppresses duplicate restarts inside cooldown and caps consecutive restarts", () => {
    let gate = createRestartGate(4000, MAX_CONSECUTIVE_RESTARTS);
    assert.equal(canTriggerRestart(gate, 10_000), true);

    gate = recordRestart(gate, 10_000);
    assert.equal(canTriggerRestart(gate, 11_000), false);
    assert.equal(canTriggerRestart(gate, 13_999), false);
    assert.equal(canTriggerRestart(gate, 14_000), true);

    for (let i = 1; i < MAX_CONSECUTIVE_RESTARTS; i++) {
      gate = recordRestart(gate, 10_000 + i * 5000);
    }
    assert.equal(gate.consecutive, MAX_CONSECUTIVE_RESTARTS);
    assert.equal(canTriggerRestart(gate, 100_000), false);
    // Explicit network/visibility recovery may bypass consecutive cap once outside cooldown.
    assert.equal(canTriggerRestart(gate, 100_000, true), true);

    // Reaching connected resets consecutive counter while retaining totalRestarts telemetry.
    gate = resetRestartGate(gate);
    assert.equal(gate.consecutive, 0);
    assert.equal(gate.totalRestarts, MAX_CONSECUTIVE_RESTARTS);
    assert.equal(canTriggerRestart(gate, 100_000), true);
  });
});

describe("shouldResetStatsAfterSleep", () => {
  it("detects sleep/background timer gaps while ignoring normal 2s ticks", () => {
    assert.equal(shouldResetStatsAfterSleep(10_000, 12_000), false);
    assert.equal(shouldResetStatsAfterSleep(10_000, 10_000 + STATS_SLEEP_GAP_MS - 1), false);
    assert.equal(shouldResetStatsAfterSleep(10_000, 10_000 + STATS_SLEEP_GAP_MS), true);
    assert.equal(shouldResetStatsAfterSleep(0, 50_000), false);
  });
});

describe("relay-transcript-bus subscriber fault isolation", () => {
  it("delivers transcript events to remaining listeners even if one throws", () => {
    const received: string[] = [];
    const unsub1 = subscribeRelayTranscript(() => {
      throw new Error("subscriber boom");
    });
    const unsub2 = subscribeRelayTranscript((ev) => {
      received.push(ev.text);
    });
    try {
      emitRelayTranscript({ t: "transcript", text: "hello world", final: true });
      assert.deepEqual(received, ["hello world"]);
    } finally {
      unsub1();
      unsub2();
    }
  });
});
