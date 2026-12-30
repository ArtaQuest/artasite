"""Smoke tests for the video/poster renderer and the default CLI (video enabled)."""

from __future__ import annotations

import shutil
import subprocess
import sys
from pathlib import Path

import pytest
from PIL import Image

_MODEL_DIR = Path(__file__).resolve().parent
if str(_MODEL_DIR) not in sys.path:
    sys.path.insert(0, str(_MODEL_DIR))

import chrono_phasor_ennead as cpe  # noqa: E402

pytestmark = pytest.mark.skipif(shutil.which("ffmpeg") is None, reason="ffmpeg not installed")


def _decode_frame_count(path: Path) -> int:
    proc = subprocess.run(
        [
            "ffmpeg", "-v", "error", "-i", str(path),
            "-vf", "scale=16:16", "-f", "rawvideo", "-pix_fmt", "gray", "-",
        ],
        capture_output=True,
        check=True,
    )
    assert len(proc.stdout) % 256 == 0
    return len(proc.stdout) // 256


def test_video_renderer_smoke_few_frames(tmp_path):
    """Render a few frames with the unchanged production constants, including the poster frame."""
    assert (cpe.W, cpe.H) == (1280, 720)
    assert cpe.FPS == 24 and cpe.DAYS == 365
    assert cpe.TOTAL_FRAMES == 365 * 24

    video = tmp_path / "segment.mp4"
    poster = tmp_path / "poster.png"
    poster_frame = cpe.TOTAL_FRAMES - 12
    start, end = poster_frame - 1, poster_frame + 2
    result = cpe.render_chunk((0, start, end, str(video), cpe.R6_EQUAL_AREA, str(poster)))
    assert result == 0
    assert video.is_file() and video.stat().st_size > 0
    assert _decode_frame_count(video) == 3
    with Image.open(poster) as img:
        assert img.format == "PNG"
        assert img.size == (1280, 720)


_SHORT_CLI = """
import sys
sys.path.insert(0, sys.argv[1])
import chrono_phasor_ennead as cpe
out_dir = sys.argv[2]
expected = out_dir + "/chrono_phasor_explorer.html"
assert cpe.export_interactive_html(out_dir) == expected
cpe.TOTAL_FRAMES = 96  # last of 8 workers must include the poster frame (TOTAL_FRAMES - 12)
sys.argv = [cpe.__file__, "--out-dir", out_dir]  # default CLI: video enabled
cpe.main()
"""


def test_default_cli_smoke_renders_video_and_exports(tmp_path):
    proc = subprocess.run(
        [sys.executable, "-c", _SHORT_CLI, str(_MODEL_DIR), str(tmp_path)],
        capture_output=True,
        text=True,
        timeout=300,
    )
    assert proc.returncode == 0, proc.stdout[-3000:] + "\n" + proc.stderr[-3000:]
    for name in (
        "model_parameters.json",
        "chrono_phasor_explorer.html",
        "chrono_phasor_summary.png",
        "phasor_simulation_365d.mp4",
    ):
        p = tmp_path / name
        assert p.is_file() and p.stat().st_size > 0, name
    assert _decode_frame_count(tmp_path / "phasor_simulation_365d.mp4") == 96
    with Image.open(tmp_path / "chrono_phasor_summary.png") as img:
        assert img.size == (1280, 720)
