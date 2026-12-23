import { useEffect, useRef, useState } from "react";
import { devicePrefs, listDevices, mediaErrorMessage, rememberDevices, type CallMode } from "../../lib/webrtc";
import { dress } from "../../lib/look";
import { Appearance } from "./Appearance";
import {
  isPermissionDeniedError,
  shouldMirrorVideo,
  toggleCameraFacing,
  type CameraFacing,
} from "./call-toolbar";

/**
 * THE MIRROR BEFORE THE DOOR.
 *
 * Every call product worth the name shows you your own picture before anybody else sees it, with
 * the camera and microphone you are about to use named beside it. This is that: opened on request
 * (never on page load — a camera light that comes on because a page was visited is a breach of
 * trust), showing the picture, a level meter that proves the microphone hears you, a front/back
 * camera flip on mobile, and the device pickers. The choice is stored per browser (lib/webrtc
 * devicePrefs) and honoured by the call.
 *
 * Nothing here touches the call: the preview stream is stopped the moment the panel closes or the
 * page moves on, and the call opens its own with the same preferences.
 */
export function PreJoin({ mode }: { mode: CallMode }) {
  const [open, setOpen] = useState(false);
  const [stream, setStream] = useState<MediaStream | null>(null);
  const [err, setErr] = useState("");
  const [permDenied, setPermDenied] = useState(false);
  const [retrySeq, setRetrySeq] = useState(0);
  const [level, setLevel] = useState(0);
  const [audioSuspended, setAudioSuspended] = useState(false);
  const [facing, setFacing] = useState<CameraFacing>("user");
  const [useFacing, setUseFacing] = useState(false);
  const [list, setList] = useState<{ cams: MediaDeviceInfo[]; mics: MediaDeviceInfo[]; outs: MediaDeviceInfo[] } | null>(null);
  const [prefs, setPrefs] = useState(devicePrefs);
  const vid = useRef<HTMLVideoElement | null>(null);
  const audioCtxRef = useRef<AudioContext | null>(null);
  const wantVideo = mode !== "audio";
  const camPref = useFacing ? "" : prefs.cam;

  // Open (and re-open on a device change or front/back flip) while the panel is up; stop everything when it closes.
  useEffect(() => {
    if (!open) return;
    let dead = false;
    let s: MediaStream | null = null;
    (async () => {
      setErr("");
      setPermDenied(false);
      const videoConstraint: boolean | MediaTrackConstraints = wantVideo
        ? (camPref
            ? { width: { ideal: 640 }, height: { ideal: 360 }, deviceId: { ideal: camPref } }
            : { width: { ideal: 640 }, height: { ideal: 360 }, facingMode: { ideal: facing } })
        : false;
      try {
        s = await navigator.mediaDevices.getUserMedia({
          audio: prefs.mic ? { deviceId: { ideal: prefs.mic } } : true,
          video: videoConstraint,
        });
      } catch (e) {
        if (!dead) {
          setErr(mediaErrorMessage(e));
          setPermDenied(isPermissionDeniedError(e));
        }
        return;
      }
      if (dead) { s.getTracks().forEach((t) => t.stop()); return; }
      // The mirror shows the DRESSED picture — the same lib/look pass the call will send — so the
      // appearance switches below can be judged here, before anybody else sees it. Stopping the
      // dressed track stops the camera behind it.
      const cam = s.getVideoTracks()[0];
      if (cam) {
        const activeId = cam.getSettings?.().deviceId;
        if (useFacing && activeId) {
          rememberDevices({ cam: activeId });
          setPrefs(devicePrefs());
        }
        const d = dress(cam);
        if (d !== cam) { s.removeTrack(cam); s.addTrack(d); }
      }
      setStream(s);
      setList(await listDevices());
    })();
    return () => {
      dead = true;
      s?.getTracks().forEach((t) => t.stop());
      setStream(null);
    };
  }, [open, camPref, prefs.mic, wantVideo, facing, useFacing, retrySeq]);

  // Attach preview stream and resume playback after mobile backgrounding, screen lock, or rotation.
  useEffect(() => {
    const el = vid.current;
    if (!el) return;
    el.srcObject = stream;
    const play = () => {
      if (el.srcObject) el.play().catch(() => undefined);
    };
    if (stream) play();
    const onResume = () => {
      if (document.visibilityState === "visible") play();
    };
    document.addEventListener("visibilitychange", onResume);
    window.addEventListener("pageshow", play);
    window.addEventListener("orientationchange", play);
    return () => {
      document.removeEventListener("visibilitychange", onResume);
      window.removeEventListener("pageshow", play);
      window.removeEventListener("orientationchange", play);
    };
  }, [stream]);

  // The level meter: the same Web Audio tap the call uses to find who is talking.
  // On iOS Safari, AudioContext may start suspended until a direct user gesture resumes it.
  useEffect(() => {
    if (!stream || stream.getAudioTracks().length === 0) {
      setLevel(0);
      setAudioSuspended(false);
      return;
    }
    const Ctor = window.AudioContext || (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
    if (!Ctor) return;
    let ctx: AudioContext;
    try { ctx = new Ctor(); } catch { return; }
    audioCtxRef.current = ctx;
    const syncState = () => setAudioSuspended(ctx.state === "suspended");
    syncState();
    ctx.onstatechange = syncState;
    void ctx.resume?.().then(syncState).catch(syncState);
    let an: AnalyserNode;
    try {
      const src = ctx.createMediaStreamSource(stream);
      an = ctx.createAnalyser(); an.fftSize = 256; src.connect(an);
    } catch {
      audioCtxRef.current = null;
      void ctx.close().catch(() => undefined);
      return;
    }
    const buf = new Uint8Array(an.fftSize);
    const iv = window.setInterval(() => {
      if (ctx.state === "suspended") return;
      an.getByteTimeDomainData(buf);
      let sum = 0;
      for (let i = 0; i < buf.length; i++) { const v = (buf[i] - 128) / 128; sum += v * v; }
      setLevel(Math.min(1, Math.sqrt(sum / buf.length) * 4));
    }, 100);
    return () => {
      window.clearInterval(iv);
      ctx.onstatechange = null;
      if (audioCtxRef.current === ctx) audioCtxRef.current = null;
      void ctx.close().catch(() => undefined);
    };
  }, [stream]);

  const camTrackSettings = stream?.getVideoTracks()[0]?.getSettings?.();
  const trackFacing = camTrackSettings?.facingMode;
  const effectiveFacing: CameraFacing =
    trackFacing === "environment" ? "environment"
    : trackFacing === "user" ? "user"
    : useFacing ? facing : "user";

  const pick = (k: "cam" | "mic" | "out", id: string) => {
    if (k === "cam") setUseFacing(false);
    rememberDevices({ [k]: id });
    setPrefs(devicePrefs());
  };

  const flipCamera = () => {
    setUseFacing(true);
    setFacing(toggleCameraFacing(effectiveFacing));
  };

  const unlockAudio = () => {
    const ctx = audioCtxRef.current;
    if (!ctx) return;
    void ctx.resume().then(() => setAudioSuspended(ctx.state === "suspended")).catch(() => undefined);
  };

  const sel = "mt-1 min-h-[44px] w-full rounded-field border border-line bg-space-1 px-2.5 text-[13px] text-ink sm:min-h-[40px]";
  const canSink = typeof HTMLMediaElement !== "undefined" && "setSinkId" in HTMLMediaElement.prototype;

  if (!open) {
    return (
      <button type="button" onClick={() => setOpen(true)}
        className="mb-3 inline-flex min-h-[44px] items-center rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2 transition-colors hover:border-yin-ink hover:text-ink sm:h-10 sm:min-h-0">
        {wantVideo ? "Check my camera and microphone" : "Check my microphone"}
      </button>
    );
  }
  const camId = camTrackSettings?.deviceId || prefs.cam || "";
  const micId = stream?.getAudioTracks()[0]?.getSettings?.().deviceId || prefs.mic || "";
  const mirrorPreview = shouldMirrorVideo(false, effectiveFacing);

  return (
    <div className="mb-3 rounded-card border border-line bg-veil/[0.04] p-3" aria-label="Camera and microphone check">
      {wantVideo && (
        <div className="relative aspect-video overflow-hidden rounded-card bg-black/70">
          <video
            ref={vid}
            autoPlay
            playsInline
            muted
            className={`h-full w-full object-cover ${mirrorPreview ? "-scale-x-100" : ""}`}
            aria-label="Your camera"
          />
          {!stream && !err && (
            <p className="absolute inset-0 grid place-items-center text-[12px] text-white/85">Opening your camera…</p>
          )}
          <button
            type="button"
            onClick={flipCamera}
            aria-label={effectiveFacing === "user" ? "Switch to back camera" : "Switch to front camera"}
            className="absolute bottom-2 end-2 inline-flex min-h-[44px] items-center gap-1.5 rounded-full bg-black/70 px-3 text-[12px] font-semibold text-white backdrop-blur-sm transition-colors hover:bg-black/85 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus"
          >
            <span aria-hidden="true">🔄</span>
            <span>{effectiveFacing === "user" ? "Flip camera" : "Front camera"}</span>
          </button>
        </div>
      )}
      {err && (
        <div role="alert" className="mt-2 rounded-card border border-yang/40 bg-yang/10 p-3 text-[12.5px] leading-relaxed text-ink">
          <p className="font-semibold text-yang">{err}</p>
          {permDenied && (
            <p className="mt-1 text-[12px] text-ink-2">
              {wantVideo ? "Camera or microphone" : "Microphone"} access was blocked. On iPhone Safari, tap{" "}
              <span className="font-semibold text-ink">aA</span> → Website Settings and set Camera &amp; Microphone to Allow.
              On Android Chrome, tap the lock/tune icon in the address bar → Permissions → Allow.
            </p>
          )}
          <button
            type="button"
            onClick={() => setRetrySeq((n) => n + 1)}
            className="mt-2 inline-flex min-h-[44px] items-center rounded-pill border border-yang/50 px-4 text-[12.5px] font-semibold text-yang hover:bg-yang/15 sm:h-9 sm:min-h-0"
          >
            Try again
          </button>
        </div>
      )}
      {stream && (
        <div className="mt-2 flex flex-wrap items-center gap-2" aria-label="Microphone level">
          <span className="text-[12px] text-ink-3">Mic</span>
          <span className="h-2 flex-1 overflow-hidden rounded-pill bg-veil/15">
            <span className="block h-full rounded-pill bg-yang transition-[width] duration-100" style={{ width: `${Math.round(level * 100)}%` }} />
          </span>
          <span className="text-[12px] text-ink-3">{level > 0.05 ? "hearing you" : "say something"}</span>
          {audioSuspended && (
            <button
              type="button"
              onClick={unlockAudio}
              className="inline-flex min-h-[44px] items-center rounded-pill border border-yin-ink px-3 text-[12px] font-semibold text-yin-ink hover:bg-yin/10 sm:h-8 sm:min-h-0"
            >
              Tap to test audio
            </button>
          )}
        </div>
      )}
      {list && (
        <div className="mt-2 grid gap-2 sm:grid-cols-3" data-ay-skip="1">
          {list.mics.length > 0 && (
            <label className="block text-[12px] text-ink-3">Microphone
              <select className={sel} value={micId} onChange={(e) => pick("mic", e.target.value)}>
                {list.mics.map((d, i) => <option key={d.deviceId || i} value={d.deviceId}>{d.label || `Microphone ${i + 1}`}</option>)}
              </select>
            </label>
          )}
          {wantVideo && list.cams.length > 0 && (
            <label className="block text-[12px] text-ink-3">Camera
              <select className={sel} value={camId} onChange={(e) => pick("cam", e.target.value)}>
                {list.cams.map((d, i) => <option key={d.deviceId || i} value={d.deviceId}>{d.label || `Camera ${i + 1}`}</option>)}
              </select>
            </label>
          )}
          {canSink && list.outs.length > 0 && (
            <label className="block text-[12px] text-ink-3">Speaker
              <select className={sel} value={prefs.out || ""} onChange={(e) => pick("out", e.target.value)}>
                <option value="">Default</option>
                {list.outs.filter((d) => d.deviceId !== "default").map((d, i) => <option key={d.deviceId || i} value={d.deviceId}>{d.label || `Speaker ${i + 1}`}</option>)}
              </select>
            </label>
          )}
        </div>
      )}
      {wantVideo && stream && (
        <details className="mt-2 rounded-card border border-line px-3 py-1.5">
          <summary className="flex min-h-[44px] cursor-pointer items-center text-[13px] font-semibold text-ink-2 sm:min-h-0">Appearance</summary>
          <Appearance track={stream.getVideoTracks()[0]} />
        </details>
      )}
      <div className="mt-2 flex items-center justify-between gap-2">
        <p className="text-[12px] leading-relaxed text-ink-3">Only you can see this. The camera closes when you press Done.</p>
        <button type="button" onClick={() => setOpen(false)}
          className="inline-flex min-h-[44px] shrink-0 items-center rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2 hover:border-yin-ink hover:text-ink sm:h-10 sm:min-h-0">Done</button>
      </div>
    </div>
  );
}
