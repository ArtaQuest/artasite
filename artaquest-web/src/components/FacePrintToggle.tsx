import { useEffect, useState } from "react";
import { Card } from "./ui";
import { VerifyApi } from "../lib/verify";
import { triggerOwnFacePrintSync } from "../lib/id-verify-edge";

const STORAGE_KEY = "aq_face_print_opt_out";

function readInitialOptOut(): boolean {
  try {
    return typeof window !== "undefined" && window.localStorage.getItem(STORAGE_KEY) === "1";
  } catch {
    return false;
  }
}

function saveLocalOptOut(optOut: boolean): void {
  try {
    if (typeof window !== "undefined") {
      if (optOut) window.localStorage.setItem(STORAGE_KEY, "1");
      else window.localStorage.removeItem(STORAGE_KEY);
    }
  } catch {
    // Ignore storage quota / private mode restrictions.
  }
}

/**
 * Opt-out / opt-in control for facial fingerprinting of the member's public profile picture
 * (powers "Similar profile pics" on public profiles). Never touches government ID or selfie photos.
 */
export function FacePrintToggle({ initialOptOut }: { initialOptOut?: boolean } = {}) {
  const [optedOut, setOptedOut] = useState<boolean>(() =>
    typeof initialOptOut === "boolean" ? initialOptOut : readInitialOptOut(),
  );
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);

  useEffect(() => {
    if (typeof initialOptOut === "boolean") {
      setOptedOut(initialOptOut);
      saveLocalOptOut(initialOptOut);
    }
  }, [initialOptOut]);

  async function toggle() {
    if (busy) return;
    const nextOptOut = !optedOut;
    setBusy(true);
    setMsg(null);
    try {
      let res = nextOptOut
        ? await VerifyApi.optOutFacePrint()
        : await VerifyApi.setFacePrintOptOut(false);

      // Fallback to POST { opt_out: true } only when DELETE isn't supported yet (skip on auth/server errors).
      const canFallback =
        !!res?.error && !/^(auth|rest_forbidden|rest_cookie_invalid_nonce|401|403|429|5\d\d)$/i.test(String(res.error));
      if (nextOptOut && canFallback) {
        res = await VerifyApi.setFacePrintOptOut(true);
      }

      if (res?.error) {
        setMsg({
          ok: false,
          text: res.message || "Couldn't update your preference — please try again.",
        });
        return;
      }

      setOptedOut(nextOptOut);
      saveLocalOptOut(nextOptOut);

      if (nextOptOut) {
        setMsg({
          ok: true,
          text: "Facial fingerprint removed — you are excluded from similar profile matches.",
        });
      } else {
        setMsg({
          ok: true,
          text: "Facial fingerprinting enabled for your public profile picture.",
        });
        void triggerOwnFacePrintSync();
      }
    } catch {
      setMsg({
        ok: false,
        text: "Couldn't update your preference — please try again.",
      });
    } finally {
      setBusy(false);
    }
  }

  const enabled = !optedOut;

  return (
    <section aria-labelledby="aq-face-print-heading">
      <Card className="p-5 sm:p-6">
        <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
          <div className="min-w-0 flex-1">
            <h2 id="aq-face-print-heading" className="text-[18px] font-bold tracking-tight">
              Facial fingerprint &amp; similar profiles
            </h2>
            <p className="mt-1 text-[13.5px] leading-relaxed text-ink-3">
              Fingerprinting runs on-device in your browser on your public profile picture to power
              the “Similar profile pics” strip. Government ID photos and selfies are never
              fingerprinted or stored. You can turn this off anytime to delete your stored
              fingerprint immediately.
            </p>
          </div>
          <div className="flex shrink-0 items-center gap-3">
            <span className="text-[13px] font-semibold text-ink-2">
              {enabled ? "Enabled" : "Off"}
            </span>
            <button
              type="button"
              role="switch"
              aria-checked={enabled}
              aria-labelledby="aq-face-print-heading"
              disabled={busy}
              onClick={() => void toggle()}
              className={`relative inline-flex h-7 w-12 shrink-0 cursor-pointer items-center rounded-full border transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-yang disabled:cursor-not-allowed disabled:opacity-50 ${
                enabled ? "border-yang bg-yang" : "border-line bg-space-1"
              }`}
            >
              <span
                aria-hidden="true"
                className={`inline-block h-5 w-5 rounded-full bg-space-2 shadow transition-transform ${
                  enabled ? "translate-x-5 rtl:-translate-x-5" : "translate-x-1 rtl:-translate-x-1"
                }`}
              />
            </button>
          </div>
        </div>
        {msg && (
          <p
            role="status"
            className={`mt-3 text-[13px] ${msg.ok ? "text-yang" : "text-rose-300"}`}
          >
            {msg.text}
          </p>
        )}
      </Card>
    </section>
  );
}
