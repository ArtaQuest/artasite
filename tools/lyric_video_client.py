#!/usr/bin/env python3
"""
Programmatic Lyric Video Producer client & headless renderer for Kaggle/Jupyter notebooks (#323).

Drives the public ArtaQuest Lyric Video Producer API end-to-end without any bundled unreleased
lyrics (lyrics and audio are always supplied at runtime):
  1. Fetch canonical 9-track metadata, Axis Color System, and 64-point lightning traces.
  2. Run Gemini Speech-to-Text auto-timestamping via the public rate/size-limited proxy
     (or deterministic even-spaced timing / caller-supplied timestamps / optional BYOK).
  3. Build a deterministic render spec (SRT, LRC, chapters, 8-platform release kit).
  4. Render 16:9 (or 9:16 / 1:1) lyric videos headlessly via ffmpeg using the exact track
     palette and 88% lower-third lyric positioning, or batch-render a full 9-track album.
"""

from __future__ import annotations

import argparse
import base64
import json
import mimetypes
import subprocess
import tempfile
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path
from typing import Any, Callable, Dict, List, Optional, Sequence

DEFAULT_BASE_URL = "https://artaquest.com/wp-json/aq/v1"


def _validate_http_url(url: str) -> str:
    """Ensure a URL uses http:// or https:// with a non-empty host before network I/O."""
    parsed = urllib.parse.urlparse(str(url).strip())
    if parsed.scheme.lower() not in ("http", "https") or not parsed.netloc:
        raise ValueError(f"URL must use an http:// or https:// scheme with a host: {url!r}")
    return str(url).strip()


def _default_request(
    url: str,
    method: str = "GET",
    payload: Optional[Dict[str, Any]] = None,
    timeout: int = 60,
) -> Dict[str, Any]:
    safe_url = _validate_http_url(url)
    data = json.dumps(payload).encode("utf-8") if payload is not None else None
    headers = {"Accept": "application/json"}
    if data is not None:
        headers["Content-Type"] = "application/json"
    req = urllib.request.Request(safe_url, data=data, headers=headers, method=method)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            raw = resp.read().decode("utf-8")
            return json.loads(raw) if raw else {}
    except urllib.error.HTTPError as exc:
        body = exc.read().decode("utf-8", errors="replace")
        raise RuntimeError(f"HTTP {exc.code} from {safe_url}: {body[:200]}") from exc


class LyricVideoClient:
    """Notebook-callable client for the public ArtaQuest Lyric Video Producer API."""

    def __init__(
        self,
        base_url: str = DEFAULT_BASE_URL,
        requester: Callable[..., Dict[str, Any]] = _default_request,
    ) -> None:
        self.base_url = _validate_http_url(base_url).rstrip("/")
        self._req = requester

    def fetch_config(self) -> Dict[str, Any]:
        return self._req(f"{self.base_url}/studio/lyric-video/config", method="GET")

    def fetch_track(self, track_id: int) -> Dict[str, Any]:
        if not 1 <= int(track_id) <= 9:
            raise ValueError("track_id must be between 1 and 9")
        return self._req(f"{self.base_url}/studio/lyric-video/tracks/{int(track_id)}", method="GET")

    def auto_timestamp(
        self,
        lyrics: str,
        duration: float = 36.0,
        audio_path: Optional[str | Path] = None,
        mode: str = "gemini",
        model: str = "gemini-3.5-flash-lite",
        api_key: Optional[str] = None,
    ) -> Dict[str, Any]:
        payload: Dict[str, Any] = {
            "mode": mode,
            "lyrics": lyrics,
            "duration": float(duration),
            "model": model,
        }
        if api_key:
            payload["api_key"] = api_key
        if audio_path is not None and mode == "gemini":
            p = Path(audio_path)
            mime, _ = mimetypes.guess_type(str(p))
            payload["audio_mime"] = mime or "audio/mpeg"
            payload["audio_base64"] = base64.b64encode(p.read_bytes()).decode("ascii")
        return self._req(f"{self.base_url}/studio/lyric-video/stt", method="POST", payload=payload)

    def build_render_spec(
        self,
        track_id: int,
        lyrics: str | Sequence[Dict[str, Any]],
        duration: float = 36.0,
        title: str = "",
        artist: str = "ArtaQuest",
        aspect_ratio: str = "16:9",
        resolution: int = 1080,
        fps: int = 60,
        lyric_y: int = 88,
    ) -> Dict[str, Any]:
        payload: Dict[str, Any] = {
            "track_id": int(track_id),
            "lyrics": lyrics if isinstance(lyrics, str) else list(lyrics),
            "duration": float(duration),
            "title": title,
            "artist": artist,
            "aspect_ratio": aspect_ratio,
            "resolution": int(resolution),
            "fps": int(fps),
            "lyric_y": int(lyric_y),
        }
        return self._req(f"{self.base_url}/studio/lyric-video/render-spec", method="POST", payload=payload)


def _hex_to_ass_bgr(hex_color: str) -> str:
    h = hex_color.lstrip("#")
    if len(h) != 6:
        return "&H00FFFFFF"
    r, g, b = h[0:2], h[2:4], h[4:6]
    return f"&H00{b.upper()}{g.upper()}{r.upper()}"


def _safe_ffmpeg_path(path: str | Path) -> str:
    """Guard filesystem paths against leading '-' option injection when passed to ffmpeg."""
    s = str(path)
    if s.startswith("-"):
        return f"./{s}"
    return s


def _escape_ffmpeg_filter_path(path: str | Path) -> str:
    """Escape ffmpeg filtergraph metacharacters in a subtitle file path."""
    s = str(path)
    for ch in ("\\", ":", "'", ",", ";", "[", "]"):
        s = s.replace(ch, f"\\{ch}")
    return s


def build_ffmpeg_command(
    spec: Dict[str, Any],
    audio_path: str | Path,
    output_path: str | Path,
    srt_path: str | Path,
    artwork_path: Optional[str | Path] = None,
) -> List[str]:
    """Build a deterministic ffmpeg command matching the Studio visual spec (88% lower-third lyrics)."""
    video = spec.get("video", {})
    width = int(video.get("width", 1920))
    height = int(video.get("height", 1080))
    fps = int(video.get("fps", 60))
    duration = float(video.get("duration", 36.0))
    lyric_y = int(video.get("lyric_y", 88))
    margin_v = max(16, int(height * (100 - lyric_y) / 100.0))

    palette = spec.get("track", {}).get("palette", {})
    accent = palette.get("centerColor", "#ffa642")
    ass_accent = _hex_to_ass_bgr(accent)
    srt_escaped = _escape_ffmpeg_filter_path(srt_path)
    style = (
        f"Alignment=2,MarginV={margin_v},Fontsize=42,PrimaryColour=&H00FFFFFF,"
        f"OutlineColour=&H00101014,Outline=2,Shadow=1,BackColour={ass_accent}"
    )

    cmd = ["ffmpeg", "-y"]
    if artwork_path is not None:
        cmd.extend(["-loop", "1", "-i", _safe_ffmpeg_path(artwork_path)])
    else:
        cmd.extend(["-f", "lavfi", "-i", f"color=c=#0d0d0f:s={width}x{height}:r={fps}:d={duration}"])
    cmd.extend(["-i", _safe_ffmpeg_path(audio_path)])

    vf = f"scale={width}:{height}:force_original_aspect_ratio=increase,crop={width}:{height},subtitles='{srt_escaped}':force_style='{style}'"
    cmd.extend([
        "-vf", vf,
        "-c:v", "libx264",
        "-pix_fmt", "yuv420p",
        "-r", str(fps),
        "-c:a", "aac",
        "-b:a", "192k",
        "-shortest",
        _safe_ffmpeg_path(output_path),
    ])
    return cmd


def render_video_ffmpeg(
    spec: Dict[str, Any],
    audio_path: str | Path,
    output_path: str | Path,
    artwork_path: Optional[str | Path] = None,
) -> Path:
    """Render a lyric video to disk using ffmpeg and the render spec's SRT + visual parameters."""
    out = Path(output_path)
    out.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory() as td:
        srt_file = Path(td) / "captions.srt"
        srt_file.write_text(spec.get("srt", ""), encoding="utf-8")
        cmd = build_ffmpeg_command(spec, audio_path, out, srt_file, artwork_path=artwork_path)
        subprocess.run(cmd, check=True)
    return out


def produce_album(
    client: LyricVideoClient,
    manifest: Sequence[Dict[str, Any]],
    output_dir: str | Path,
    render: bool = False,
) -> List[Dict[str, Any]]:
    """
    Reproducibly produce specs (and optionally MP4s) for a full 9-track album from runtime inputs.

    Each manifest entry supplies:
      - track_id (1..9)
      - lyrics (str or timed list — supplied at runtime, never committed)
      - audio_path (optional path to audio file)
      - artwork_path (optional path to 16:9 artwork)
      - duration (float seconds)
      - title (optional override)
    """
    out_root = Path(output_dir)
    out_root.mkdir(parents=True, exist_ok=True)
    results: List[Dict[str, Any]] = []
    for item in manifest:
        tid = int(item["track_id"])
        lyrics = item["lyrics"]
        duration = float(item.get("duration", 36.0))
        spec = client.build_render_spec(
            track_id=tid,
            lyrics=lyrics,
            duration=duration,
            title=str(item.get("title", "")),
            artist=str(item.get("artist", "ArtaQuest")),
            aspect_ratio=str(item.get("aspect_ratio", "16:9")),
            resolution=int(item.get("resolution", 1080)),
            fps=int(item.get("fps", 60)),
            lyric_y=int(item.get("lyric_y", 88)),
        )
        slug = f"track-{spec['track']['trackNumber']}-id-{tid}"
        spec_path = out_root / f"{slug}.spec.json"
        srt_path = out_root / f"{slug}.srt"
        spec_path.write_text(json.dumps(spec, indent=2), encoding="utf-8")
        srt_path.write_text(spec.get("srt", ""), encoding="utf-8")
        entry: Dict[str, Any] = {
            "track_id": tid,
            "spec_path": str(spec_path),
            "srt_path": str(srt_path),
        }
        if render and item.get("audio_path"):
            mp4 = render_video_ffmpeg(
                spec,
                item["audio_path"],
                out_root / f"{slug}.mp4",
                artwork_path=item.get("artwork_path"),
            )
            entry["video_path"] = str(mp4)
        results.append(entry)
    return results


def main(argv: Optional[Sequence[str]] = None) -> int:
    parser = argparse.ArgumentParser(description="ArtaQuest Lyric Video Producer programmatic CLI")
    parser.add_argument("--base-url", default=DEFAULT_BASE_URL)
    parser.add_argument("--track", type=int, default=6)
    parser.add_argument("--lyrics-file", type=str, required=True)
    parser.add_argument("--duration", type=float, default=36.0)
    parser.add_argument("--audio", type=str, default=None)
    parser.add_argument("--artwork", type=str, default=None)
    parser.add_argument("--out-dir", type=str, default="lyric-video-out")
    parser.add_argument("--render", action="store_true")
    args = parser.parse_args(argv)

    lyrics = Path(args.lyrics_file).read_text(encoding="utf-8")
    client = LyricVideoClient(base_url=args.base_url)
    res = produce_album(
        client,
        [{
            "track_id": args.track,
            "lyrics": lyrics,
            "duration": args.duration,
            "audio_path": args.audio,
            "artwork_path": args.artwork,
        }],
        args.out_dir,
        render=args.render,
    )
    print(json.dumps(res, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
