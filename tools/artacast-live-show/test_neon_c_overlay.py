import io
import json
import sys
import tempfile
import time
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from live_model import live_model
from neon_c_overlay import (
    CombinedWpmMeter,
    DualSpeakerOverlayController,
    JsonlEventIngestor,
    OverlaySidecarLoop,
    ROLLING_WINDOW_MS,
    SpeakerRollingMeter,
    SpeakerWordEvent,
    WPM_CONSTANTS,
    _escape_drawtext,
    build_ffmpeg_overlay_filtergraph,
    build_rtmps_relay_command,
    classify_steadiness,
    is_overlay_enabled,
    load_stream_key_from_env_or_file,
    redact_secret,
)

SAMPLE_FONT = str(Path(__file__).with_name("test_neon_c_overlay.py"))


class TestSharedWpmParity(unittest.TestCase):
    def test_constants_match_shared_json(self) -> None:
        repo_root = Path(__file__).resolve().parents[2]
        canonical = json.loads((repo_root / "shared" / "wpm-constants.json").read_text(encoding="utf-8"))
        self.assertEqual(WPM_CONSTANTS, canonical)
        self.assertEqual(ROLLING_WINDOW_MS, 60_000.0)

    def test_golden_vectors_match_shared_json(self) -> None:
        repo_root = Path(__file__).resolve().parents[2]
        vectors = json.loads((repo_root / "shared" / "wpm-vectors.json").read_text(encoding="utf-8"))
        for vec in vectors:
            meter = CombinedWpmMeter()
            for ev in vec["events"]:
                meter.add_words(ev["words"], ev["at"])
            snap = meter.snapshot(vec["now"])
            exp = vec["expected"]
            self.assertEqual(snap["mean"], exp["mean"], vec["name"])
            self.assertEqual(snap["std"], exp["std"], vec["name"])
            self.assertEqual(snap["meanZone"], exp["meanZone"], vec["name"])
            self.assertEqual(snap["stdZone"], exp["stdZone"], vec["name"])
            self.assertEqual(snap["bins"], exp["bins"], vec["name"])


class TestNeonCOverlayV2(unittest.TestCase):
    def test_one_hertz_clock_matches_word_timestamps(self) -> None:
        """A system-uptime tick drops every later episode-relative word."""
        with tempfile.TemporaryDirectory() as tmpdir:
            tmp = Path(tmpdir)
            ctrl = DualSpeakerOverlayController(tmp, episode_id="ep-clock", nonce="n-clock")
            ctrl.reset_episode("ep-clock", nonce="n-clock")
            loop = OverlaySidecarLoop(ctrl)
            self.assertIs(loop.clock_fn.__func__, ctrl.episode_clock_ms.__func__)
            self.assertLess(loop.clock_fn(), 2_000.0)
            for i in range(6):
                self.assertTrue(
                    ctrl.ingest_event(
                        SpeakerWordEvent("host", f"w{i}", i * 400.0, "ep-clock", "n-clock", i + 1)
                    )
                )
            host, _guest = ctrl.render_and_write(2_500.0)
            self.assertGreater(host.window_words, 0)

            poisoned = DualSpeakerOverlayController(tmp / "poison", episode_id="ep2", nonce="n2")
            poisoned.reset_episode("ep2", nonce="n2")
            poisoned.render_and_write(time.monotonic() * 1000.0 + 50_000_000.0)
            self.assertFalse(
                poisoned.ingest_event(SpeakerWordEvent("host", "late", 500.0, "ep2", "n2", 1))
            )

    def test_bad_seq_does_not_raise(self) -> None:
        with tempfile.TemporaryDirectory() as tmpdir:
            ctrl = DualSpeakerOverlayController(Path(tmpdir), episode_id="ep", nonce="n")

            class Loose:
                speaker = "host"
                word = "hello"
                ts_ms = 100.0
                episode_id = "ep"
                nonce = "n"
                seq = "not-a-number"
            self.assertTrue(ctrl.ingest_event(Loose()))  # type: ignore[arg-type]

    def test_enabled_by_default_and_can_be_disabled(self) -> None:
        self.assertTrue(is_overlay_enabled({}))
        self.assertTrue(is_overlay_enabled({"NEON_C_OVERLAY": "1"}))
        self.assertFalse(is_overlay_enabled({"NEON_C_OVERLAY": "0"}))
        self.assertFalse(is_overlay_enabled({"NEON_C_OVERLAY": "false"}))
        self.assertTrue(live_model())
        self.assertNotIn("3.8", live_model())

    def test_steadiness_zone_classification(self) -> None:
        self.assertEqual(classify_steadiness(18.0), "Monotone")
        self.assertEqual(classify_steadiness(25.9), "Monotone")
        self.assertEqual(classify_steadiness(27.0), "Acceptable")
        self.assertEqual(classify_steadiness(29.0), "Engaging")
        self.assertEqual(classify_steadiness(34.0), "Engaging")
        self.assertEqual(classify_steadiness(39.0), "Engaging")
        self.assertEqual(classify_steadiness(43.5), "Acceptable")
        self.assertEqual(classify_steadiness(47.1), "Erratic")
        self.assertEqual(classify_steadiness(62.0), "Erratic")

    def test_mid_bin_snapshot_no_sawtooth_inflation(self) -> None:
        meter = SpeakerRollingMeter("host")
        # Speak steadily at 150 WPM (1 word every 400 ms) from t=0 to t=39,600 ms
        for idx in range(100):
            meter.push_word(f"w{idx}", idx * 400.0)
        # Query at t=39,800 ms (mid-4th-bin): must stay ~150 WPM, NEVER spike to 200 WPM
        snap = meter.snapshot(39_800.0)
        self.assertGreaterEqual(snap.rolling_mean_wpm, 145.0)
        self.assertLessEqual(snap.rolling_mean_wpm, 155.0)
        self.assertTrue(snap.pace_in_zone)

    def test_turn_taking_silence_holds_listening_speaker_cadence(self) -> None:
        host = SpeakerRollingMeter("host")
        guest = SpeakerRollingMeter("guest")
        # Host speaks 0..20s at 150 WPM (25 words/bin)
        for b in range(2):
            for i in range(25):
                host.push_word(f"h{b}_{i}", b * 10_000.0 + i * 380.0)
        # Guest speaks 20..50s at 150 WPM while Host listens
        for b in range(2, 5):
            for i in range(25):
                guest.push_word(f"g{b}_{i}", b * 10_000.0 + i * 380.0)

        h_snap = host.snapshot(50_000.0)
        self.assertTrue(h_snap.is_listening)
        self.assertIn("[LISTENING]", h_snap.drawtext_line)
        self.assertGreaterEqual(h_snap.rolling_mean_wpm, 140.0)

    def test_episode_reset_and_nonce_enforcement(self) -> None:
        with tempfile.TemporaryDirectory() as tmpdir:
            ctrl = DualSpeakerOverlayController(Path(tmpdir), episode_id="ep-1", nonce="n-1")
            for i in range(25):
                self.assertTrue(
                    ctrl.ingest_event(SpeakerWordEvent("host", f"w{i}", 850_000.0 + i * 300.0, "ep-1", "n-1", i + 1))
                )

            # Start Episode 2 at t=0: stale Ep 1 event must be rejected, Ep 2 t=0 must be accepted
            new_nonce = ctrl.reset_episode("ep-2", nonce="n-2")
            self.assertEqual(new_nonce, "n-2")
            self.assertFalse(ctrl.ingest_event(SpeakerWordEvent("host", "stale", 860_000.0, "ep-1", "n-1", 1)))
            self.assertTrue(ctrl.ingest_event(SpeakerWordEvent("host", "fresh", 500.0, "ep-2", "n-2", 1)))
            h_snap, _ = ctrl.render_and_write(3_000.0)
            self.assertEqual(h_snap.window_words, 1)

    def test_engaging_zone_jsonl_ingest_export_and_bt709_1080p_command(self) -> None:
        with tempfile.TemporaryDirectory() as tmpdir:
            tmp = Path(tmpdir)
            ctrl = DualSpeakerOverlayController(tmp, episode_id="ep-ok", nonce="nonce-ok")
            ingestor = JsonlEventIngestor(ctrl)

            # 3 bins with [20, 25, 30] words -> [120, 150, 180] WPM -> mean = 150.0, std = 30.0 (Engaging 29-39)
            lines = []
            seq = 1
            for b_idx, count in enumerate([20, 25, 30]):
                t0 = b_idx * 10_000.0 + 100.0
                for k in range(count):
                    for spk in ("host", "guest"):
                        lines.append(
                            json.dumps(
                                {
                                    "episode_id": "ep-ok",
                                    "nonce": "nonce-ok",
                                    "seq": seq,
                                    "speaker": spk,
                                    "word": f"tok_{seq}",
                                    "ts_ms": t0 + k * 250.0,
                                }
                            )
                        )
                        seq += 1

            accepted = ingestor.consume_stream(io.StringIO("\n".join(lines) + "\n"))
            self.assertEqual(accepted, len(lines))

            h_read, g_read = ctrl.render_and_write(30_000.0)
            self.assertAlmostEqual(h_read.rolling_mean_wpm, 150.0, delta=1.0)
            self.assertAlmostEqual(h_read.rolling_std_wpm, 30.0, places=1)
            self.assertTrue(h_read.both_in_zone)
            self.assertTrue(g_read.both_in_zone)
            self.assertIn("[SYNC]", ctrl.host_inzone_path.read_text(encoding="utf-8"))
            self.assertEqual(ctrl.host_outzone_path.read_text(encoding="utf-8"), "")

            summary = ctrl.export_episode_summary(tmp / "summary.json")
            self.assertEqual(summary["model"], live_model())
            self.assertAlmostEqual(float(summary["host"]["mean_wpm"]), 150.0, places=1)
            self.assertAlmostEqual(float(summary["host"]["sd_wpm"]), 30.0, places=1)

            escaped = _escape_drawtext("a,b;c[d]e:f'g\\h")
            self.assertEqual(escaped, "a\\,b\\;c\\[d\\]e\\:f\\'g\\\\h")

            fg = build_ffmpeg_overlay_filtergraph(tmp, font_file=SAMPLE_FONT)
            self.assertIn("1920x1080", fg)
            self.assertIn("reload=1", fg)
            self.assertIn("expansion=none", fg)

            cmd = build_rtmps_relay_command(
                sidecar_dir=tmp,
                flv_out=str(tmp / "program.flv"),
                font_file=SAMPLE_FONT,
                rtmps_target="rtmps://example.invalid/live2/secret-xyz",
            )
            joined = " ".join(cmd)
            self.assertNotIn("secret-xyz", joined)
            self.assertNotIn("rtmps://", joined)
            self.assertIn("bt709", cmd)
            self.assertIn("tv", cmd)
            self.assertIn("pipe:0", cmd)
            self.assertNotIn("anullsrc", cmd)
            self.assertEqual(cmd[-1], str(tmp / "program.flv"))
            self.assertEqual(
                redact_secret("err rtmps://example.invalid/live2/secret-xyz", "secret-xyz"),
                "err rtmps://example.invalid/live2/[REDACTED]",
            )

            sec_file = tmp / "youtube.env"
            sec_file.write_text("YT_STREAM_KEY=abc123secret\n", encoding="utf-8")
            sec_file.chmod(0o644)
            with self.assertRaises(PermissionError):
                load_stream_key_from_env_or_file({"YT_STREAM_KEY_FILE": str(sec_file)})
            sec_file.chmod(0o600)
            self.assertEqual(load_stream_key_from_env_or_file({"YT_STREAM_KEY_FILE": str(sec_file)}), "abc123secret")


if __name__ == "__main__":
    unittest.main()

