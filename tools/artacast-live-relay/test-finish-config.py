#!/usr/bin/env python3
"""Config loading for artacast-finish.py: finish-config.json, defaults, and model precedence."""
import importlib.util
import json
import os
import sys
import tempfile
import unittest
from pathlib import Path

HERE = Path(__file__).resolve().parent
SRC = HERE / "artacast-finish.py"


def load_module():
    spec = importlib.util.spec_from_file_location("artacast_finish", SRC)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


MOD = load_module()


class ConfigLoadingTest(unittest.TestCase):
    def test_shipped_config_uses_verified_model(self):
        cfg = MOD.load_config(str(HERE / "finish-config.json"))
        self.assertEqual(cfg["gemini_model"], "gemini-3.5-flash-lite")
        self.assertEqual(cfg["asr_model"], "gemini-3.5-flash-lite")
        self.assertEqual(cfg["editorial_model"], "gemini-3.5-flash-lite")
        self.assertIs(cfg["audio_only"], True)
        self.assertIs(cfg["render_audiograms"], True)
        self.assertEqual(cfg["pace"]["target_mean_wpm"], 150.0)
        self.assertEqual(cfg["pace"]["target_mean_sd"], 27.0)
        self.assertEqual(cfg["pace"]["engaging_sd_band"], [24.0, 32.0])
        self.assertEqual(cfg["pace"]["ema_alpha"], 0.25)
        self.assertEqual(cfg["trim"]["noise_db"], -45.0)
        self.assertEqual(cfg["default_personas"]["host_name"], "Emre Karahan")
        self.assertEqual(cfg["default_personas"]["guest_name"], "Selin Demirsoy")

    def test_missing_file_keeps_defaults(self):
        cfg = MOD.load_config(str(HERE / "no-such-finish-config.json"))
        self.assertEqual(cfg["gemini_model"], MOD.DEFAULT_GEMINI_MODEL)
        self.assertEqual(cfg["asr_model"], "gemini-3.5-flash-lite")
        self.assertEqual(cfg["editorial_model"], "gemini-3.5-flash-lite")
        self.assertEqual(cfg["pace"]["bin_s"], 10.0)
        self.assertEqual(cfg["pace"]["target_mean_wpm"], 150.0)
        self.assertEqual(cfg["pace"]["target_mean_sd"], 27.0)
        self.assertEqual(cfg["pace"]["engaging_sd_band"], [24.0, 32.0])
        self.assertIn("host_honor", cfg["default_personas"])

    def test_partial_file_merges_nested_objects(self):
        with tempfile.TemporaryDirectory() as td:
            path = Path(td) / "finish-config.json"
            path.write_text(json.dumps({
                "gemini_model": "gemini-3.5-flash-lite",
                "asr_model": "from-file-asr",
                "audio_only": True,
                "pace": {"ema_alpha": 0.5},
                "default_personas": {"guest_name": "From File"},
            }), encoding="utf-8")
            cfg = MOD.load_config(str(path))
        self.assertEqual(cfg["asr_model"], "from-file-asr")
        self.assertEqual(cfg["editorial_model"], "gemini-3.5-flash-lite")
        self.assertEqual(cfg["pace"]["ema_alpha"], 0.5)
        self.assertEqual(cfg["pace"]["bin_s"], 10.0)
        self.assertEqual(cfg["default_personas"]["guest_name"], "From File")
        self.assertEqual(cfg["default_personas"]["host_name"], "Emre Karahan")

    def test_resolve_model_precedence(self):
        cfg = {"asr_model": "from-cfg", "gemini_model": "from-gemini", "editorial_model": "from-editorial"}
        saved = {k: os.environ.get(k) for k in ("GEMINI_ASR_MODEL", "GEMINI_MODEL", "GEMINI_EDITORIAL_MODEL")}
        try:
            for k in saved:
                os.environ.pop(k, None)
            self.assertEqual(MOD.resolve_model("asr", "from-cli", {"asr_model": "from-ctx"}, cfg), "from-cli")
            self.assertEqual(MOD.resolve_model("asr", "", {"asr_model": "from-ctx"}, cfg), "from-ctx")
            self.assertEqual(MOD.resolve_model("asr", "", {"gemini_model": "from-ctx-gemini"}, cfg), "from-ctx-gemini")
            os.environ["GEMINI_ASR_MODEL"] = "from-env"
            self.assertEqual(MOD.resolve_model("asr", "  ", {}, cfg), "from-env")
            os.environ.pop("GEMINI_ASR_MODEL")
            os.environ["GEMINI_MODEL"] = "from-env-generic"
            self.assertEqual(MOD.resolve_model("editorial", "", {}, cfg), "from-env-generic")
            os.environ.pop("GEMINI_MODEL")
            self.assertEqual(MOD.resolve_model("asr", "", {}, cfg), "from-cfg")
            self.assertEqual(MOD.resolve_model("editorial", "", {}, {}), "gemini-3.5-flash-lite")
        finally:
            for k, v in saved.items():
                if v is None:
                    os.environ.pop(k, None)
                else:
                    os.environ[k] = v

    def test_channel_url_comes_from_env_not_a_vault_placeholder(self):
        text = SRC.read_text(encoding="utf-8")
        self.assertNotIn("vault_", text)
        self.assertNotIn("secure value", text)
        saved = os.environ.get("YOUTUBE_CHANNEL_URL")
        try:
            os.environ["YOUTUBE_CHANNEL_URL"] = "https://www.youtube.com/@from-env"
            self.assertEqual(MOD.youtube_channel_url({}), "https://www.youtube.com/@from-env")
            self.assertEqual(
                MOD.youtube_channel_url({"channel_url": "https://www.youtube.com/@from-context"}),
                "https://www.youtube.com/@from-context",
            )
            os.environ["YOUTUBE_CHANNEL_URL"] = "  "
            self.assertEqual(MOD.youtube_channel_url({}), MOD.PUBLIC_CHANNEL_URL)
        finally:
            if saved is None:
                os.environ.pop("YOUTUBE_CHANNEL_URL", None)
            else:
                os.environ["YOUTUBE_CHANNEL_URL"] = saved

    def test_env_config_path(self):
        saved = os.environ.get("ARTACAST_FINISH_CONFIG")
        try:
            with tempfile.TemporaryDirectory() as td:
                path = Path(td) / "alt.json"
                path.write_text(json.dumps({"gemini_model": "gemini-3.5-flash-lite", "render_audiograms": False}), encoding="utf-8")
                os.environ["ARTACAST_FINISH_CONFIG"] = str(path)
                cfg = MOD.load_config("")
            self.assertIs(cfg["render_audiograms"], False)
            self.assertEqual(cfg["gemini_model"], "gemini-3.5-flash-lite")
        finally:
            if saved is None:
                os.environ.pop("ARTACAST_FINISH_CONFIG", None)
            else:
                os.environ["ARTACAST_FINISH_CONFIG"] = saved


if __name__ == "__main__":
    suite = unittest.defaultTestLoader.loadTestsFromTestCase(ConfigLoadingTest)
    result = unittest.TextTestRunner(verbosity=1).run(suite)
    sys.exit(0 if result.wasSuccessful() else 1)
