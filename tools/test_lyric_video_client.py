#!/usr/bin/env python3
"""Stdlib unit tests for tools/lyric_video_client.py (#323)."""

import tempfile
import unittest
from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parent))
import lyric_video_client as lvc


class TestLyricVideoClient(unittest.TestCase):
    def test_fetch_config_and_track(self):
        calls = []

        def fake_req(url, method="GET", payload=None, timeout=60):
            calls.append((method, url, payload))
            if url.endswith("/config"):
                return {"ok": True, "song_sequence": [7, 8, 9, 1, 2, 3, 4, 5, 6]}
            return {"ok": True, "track": {"id": 6, "archetype": "War Breaker", "trackNumber": "09"}}

        client = lvc.LyricVideoClient("https://example.test/wp-json/aq/v1", requester=fake_req)
        cfg = client.fetch_config()
        self.assertEqual(cfg["song_sequence"], [7, 8, 9, 1, 2, 3, 4, 5, 6])
        trk = client.fetch_track(6)
        self.assertEqual(trk["track"]["archetype"], "War Breaker")
        with self.assertRaises(ValueError):
            client.fetch_track(0)

    def test_rejects_non_http_base_url(self):
        for bad_url in (
            "file:///etc/passwd",
            "ftp://example.test/api",
            "javascript:alert(1)",
            "https:///missing-host",
            "/relative/path",
        ):
            with self.assertRaises(ValueError):
                lvc.LyricVideoClient(bad_url)
            with self.assertRaises(ValueError):
                lvc._default_request(bad_url)

    def test_auto_timestamp_and_render_spec(self):
        captured = []

        def fake_req(url, method="GET", payload=None, timeout=60):
            captured.append((method, url, payload))
            if url.endswith("/stt"):
                return {"ok": True, "mode": payload["mode"], "lyrics": [{"id": 1, "time": 1.5, "text": "Hello"}]}
            return {
                "ok": True,
                "track": {"id": payload["track_id"], "trackNumber": "09", "palette": {"centerColor": "#ffa642"}},
                "video": {"width": 1920, "height": 1080, "fps": 60, "duration": 30.0, "lyric_y": 88},
                "srt": "1\n00:00:01,500 --> 00:00:05,500\nHello\n",
            }

        client = lvc.LyricVideoClient("https://example.test/wp-json/aq/v1", requester=fake_req)
        with tempfile.TemporaryDirectory() as td:
            audio = Path(td) / "demo.mp3"
            audio.write_bytes(b"ID3fake")
            res = client.auto_timestamp("Hello", duration=30.0, audio_path=audio, mode="gemini")
            self.assertTrue(res["ok"])
            self.assertIn("audio_base64", captured[0][2])

            out_dir = Path(td) / "out"
            album = lvc.produce_album(
                client,
                [{"track_id": 6, "lyrics": "Hello\nWorld", "duration": 30.0}],
                out_dir,
                render=False,
            )
            self.assertEqual(len(album), 1)
            self.assertTrue(Path(album[0]["spec_path"]).is_file())
            self.assertTrue(Path(album[0]["srt_path"]).is_file())

    def test_build_ffmpeg_command_uses_88_percent_lower_third(self):
        spec = {
            "track": {"palette": {"centerColor": "#ffa642"}},
            "video": {"width": 1920, "height": 1080, "fps": 60, "duration": 36.0, "lyric_y": 88},
        }
        cmd = lvc.build_ffmpeg_command(spec, "song.mp3", "out.mp4", "captions.srt")
        self.assertEqual(cmd[0], "ffmpeg")
        self.assertIn("out.mp4", cmd)
        vf = cmd[cmd.index("-vf") + 1]
        self.assertIn("MarginV=129", vf)
        self.assertIn("scale=1920:1080", vf)

    def test_build_ffmpeg_command_escapes_srt_and_guards_leading_dash_paths(self):
        spec = {
            "track": {"palette": {"centerColor": "#ffa642"}},
            "video": {"width": 1920, "height": 1080, "fps": 60, "duration": 36.0, "lyric_y": 88},
        }
        cmd = lvc.build_ffmpeg_command(
            spec,
            "-audio.mp3",
            "-out.mp4",
            "sub,semi;br[0]'q':c.srt",
            artwork_path="-art.png",
        )
        self.assertIn("./-art.png", cmd)
        self.assertIn("./-audio.mp3", cmd)
        self.assertEqual(cmd[-1], "./-out.mp4")
        vf = cmd[cmd.index("-vf") + 1]
        self.assertIn(r"sub\,semi\;br\[0\]\'q\'\:c.srt", vf)


if __name__ == "__main__":
    unittest.main()
