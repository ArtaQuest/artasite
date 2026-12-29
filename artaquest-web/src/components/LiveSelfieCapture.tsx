import { useCallback, useEffect, useRef, useState } from "react";
import { Button, ErrorNote } from "./ui";
import {
  computeEyeNoseYawRatio,
  createLivenessState,
  evaluateLivenessStep,
  loadFaceDetector,
  type DetectFacesFn,
  type LivenessState,
} from "../lib/id-verify-edge";

export type LiveSelfieResult = {
  dataUrl: string;
  livenessPassed: boolean;
};

/**
 * Optional live camera selfie capture with a quick 1-step pose/liveness check
 * (look straight -> slight head turn detected via YuNet eye/nose yaw ratio).
 * Gracefully falls back to manual capture or file upload if camera permission
 * or the on-device detector is unavailable.
 */
export function LiveSelfieCapture({
  onCapture,
  onClose,
}: {
  onCapture: (res: LiveSelfieResult) => void;
  onClose: () => void;
}) {
  const videoRef = useRef<HTMLVideoElement | null>(null);
  const streamRef = useRef<MediaStream | null>(null);
  const detectorRef = useRef<DetectFacesFn | null>(null);
  const stateRef = useRef<LivenessState>(createLivenessState());
  const busyFrameRef = useRef(false);
  const capturedRef = useRef(false);

  const [camErr, setCamErr] = useState("");
  const [camReady, setCamReady] = useState(false);
  const [detectorReady, setDetectorReady] = useState<boolean | null>(null);
  const [liveness, setLiveness] = useState<LivenessState>(createLivenessState);

  const stopStream = useCallback(() => {
    const s = streamRef.current;
    if (s) {
      for (const track of s.getTracks()) track.stop();
      streamRef.current = null;
    }
  }, []);

  const captureFrame = useCallback(
    (livenessPassed: boolean) => {
      if (capturedRef.current) return;
      const video = videoRef.current;
      if (!video || !video.videoWidth || !video.videoHeight) return;
      capturedRef.current = true;

      const maxDim = 1280;
      let w = video.videoWidth;
      let h = video.videoHeight;
      if (Math.max(w, h) > maxDim) {
        const s = maxDim / Math.max(w, h);
        w = Math.round(w * s);
        h = Math.round(h * s);
      }
      const canvas = document.createElement("canvas");
      canvas.width = w;
      canvas.height = h;
      const ctx = canvas.getContext("2d");
      if (!ctx) {
        capturedRef.current = false;
        return;
      }
      ctx.drawImage(video, 0, 0, w, h);
      const dataUrl = canvas.toDataURL("image/jpeg", 0.88);
      stopStream();
      onCapture({ dataUrl, livenessPassed });
    },
    [onCapture, stopStream],
  );

  useEffect(() => {
    let active = true;
    async function start() {
      if (typeof navigator === "undefined" || !navigator.mediaDevices?.getUserMedia) {
        setCamErr("Live camera isn't available in this browser — use file upload instead.");
        return;
      }
      try {
        const stream = await navigator.mediaDevices.getUserMedia({
          video: { facingMode: "user", width: { ideal: 720 }, height: { ideal: 720 } },
          audio: false,
        });
        if (!active) {
          for (const t of stream.getTracks()) t.stop();
          return;
        }
        streamRef.current = stream;
        if (videoRef.current) {
          videoRef.current.srcObject = stream;
          await videoRef.current.play().catch(() => {});
        }
        setCamReady(true);

        const det = await loadFaceDetector();
        if (!active) return;
        detectorRef.current = det;
        setDetectorReady(det !== null);
      } catch {
        if (active) {
          setCamErr("Camera permission was denied or no camera was found — use file upload instead.");
        }
      }
    }
    void start();
    return () => {
      active = false;
      stopStream();
    };
  }, [stopStream]);

  useEffect(() => {
    if (!camReady || !detectorReady) return;
    let active = true;
    const probeCanvas = document.createElement("canvas");
    const timer = window.setInterval(() => {
      if (!active || busyFrameRef.current || capturedRef.current) return;
      const video = videoRef.current;
      const detect = detectorRef.current;
      if (!video || !detect || !video.videoWidth || !video.videoHeight) return;

      busyFrameRef.current = true;
      probeCanvas.width = Math.min(480, video.videoWidth);
      probeCanvas.height = Math.round(
        (probeCanvas.width / video.videoWidth) * video.videoHeight,
      );
      const ctx = probeCanvas.getContext("2d");
      if (!ctx) {
        busyFrameRef.current = false;
        return;
      }
      ctx.drawImage(video, 0, 0, probeCanvas.width, probeCanvas.height);

      probeCanvas.toBlob(
        (blob) => {
          if (!active || !blob) {
            busyFrameRef.current = false;
            return;
          }
          detect(blob, { refine: false })
            .then((faces) => {
              if (!active || capturedRef.current) return;
              const best =
                faces.length > 0
                  ? faces.reduce((a, b) => (a.w * a.h >= b.w * b.h ? a : b))
                  : null;
              const yaw = best ? computeEyeNoseYawRatio(best.landmarks) : null;
              const next = evaluateLivenessStep(stateRef.current, yaw, !!best);
              stateRef.current = next;
              setLiveness(next);
              if (next.phase === "passed") {
                captureFrame(true);
              }
            })
            .catch(() => {
              // Ignore transient frame inference errors.
            })
            .finally(() => {
              busyFrameRef.current = false;
            });
        },
        "image/jpeg",
        0.75,
      );
    }, 300);

    return () => {
      active = false;
      window.clearInterval(timer);
    };
  }, [camReady, detectorReady, captureFrame]);

  return (
    <div className="flex flex-col gap-3 rounded-card border border-line bg-space-1 p-4">
      <div className="flex items-center justify-between gap-2">
        <span className="text-[14px] font-semibold text-ink">Live camera selfie check</span>
        <Button
          type="button"
          variant="ghost"
          onClick={() => {
            stopStream();
            onClose();
          }}
          className="h-8 px-3 text-[12.5px]"
        >
          Cancel
        </Button>
      </div>

      {camErr ? (
        <ErrorNote>{camErr}</ErrorNote>
      ) : (
        <>
          <div className="relative mx-auto w-full max-w-[20rem] overflow-hidden rounded-card border border-line bg-space-2">
            <video
              ref={videoRef}
              autoPlay
              playsInline
              muted
              className="aspect-square w-full object-cover"
            />
          </div>
          <p role="status" className="text-center text-[13px] font-medium text-ink-2">
            {!camReady
              ? "Starting camera…"
              : detectorReady === false
                ? "Camera ready — center your face and tap Capture selfie."
                : liveness.prompt}
          </p>
          <div className="flex flex-wrap items-center justify-center gap-2">
            <Button
              type="button"
              onClick={() => captureFrame(liveness.phase === "passed")}
              disabled={!camReady}
              className="h-9 px-4 text-[13px]"
            >
              Capture selfie
            </Button>
          </div>
        </>
      )}
    </div>
  );
}
