/**
 * Admin feed-visibility controls for top-level feed posts (issue #335).
 *
 * - `PostCornerMenu`: corner "⋯" menu combining author Edit/Delete with the
 *   operator-only (`manage_options`) "Hide from feed" / "Show in feed" toggle.
 * - `HiddenPostBanner`: inline status strip shown to operators on a hidden post
 *   (both in-place after hiding and on `/works/?post={id}`) with a one-click
 *   reversible "Show in feed" action.
 */
import { useState } from "react";
import { feedHideLabel } from "../lib/feed-hide";

export function PostCornerMenu({
  own,
  canHide,
  hidden,
  hideBusy,
  onEdit,
  onDelete,
  onToggleHide,
}: {
  own: boolean;
  canHide: boolean;
  hidden: boolean;
  hideBusy: boolean;
  onEdit: () => void;
  onDelete: () => void;
  onToggleHide: () => void;
}) {
  const [open, setOpen] = useState(false);
  if (!own && !canHide) return null;
  const item =
    "px-4 py-2.5 text-start text-[14px] font-semibold text-ink transition-colors hover:bg-veil/[0.06] disabled:cursor-not-allowed disabled:opacity-50";
  return (
    <span className="relative ms-auto shrink-0">
      <button
        type="button"
        aria-label="More options"
        aria-haspopup="menu"
        aria-expanded={open}
        onClick={(e) => {
          e.stopPropagation();
          setOpen((v) => !v);
        }}
        className="-my-1.5 grid h-8 w-8 place-items-center rounded-full text-ink-3 transition-colors hover:bg-veil/[0.06] hover:text-ink"
      >
        <svg viewBox="0 0 24 24" width="17" height="17" fill="currentColor" aria-hidden>
          <circle cx="5" cy="12" r="1.7" />
          <circle cx="12" cy="12" r="1.7" />
          <circle cx="19" cy="12" r="1.7" />
        </svg>
      </button>
      {open ? (
        <>
          <span
            className="fixed inset-0 z-10"
            onClick={(e) => {
              e.stopPropagation();
              setOpen(false);
            }}
            aria-hidden
          />
          <span
            role="menu"
            className="absolute end-0 top-8 z-20 flex w-44 flex-col overflow-hidden rounded-xl border border-line bg-space-1 py-1 shadow-lg shadow-black/40"
          >
            {own ? (
              <>
                <button
                  type="button"
                  role="menuitem"
                  className={item}
                  onClick={(e) => {
                    e.stopPropagation();
                    setOpen(false);
                    onEdit();
                  }}
                >
                  Edit
                </button>
                <button
                  type="button"
                  role="menuitem"
                  className={item}
                  onClick={(e) => {
                    e.stopPropagation();
                    setOpen(false);
                    onDelete();
                  }}
                >
                  Delete
                </button>
              </>
            ) : null}
            {canHide ? (
              <button
                type="button"
                role="menuitem"
                disabled={hideBusy}
                aria-busy={hideBusy}
                className={item}
                onClick={(e) => {
                  e.stopPropagation();
                  setOpen(false);
                  onToggleHide();
                }}
              >
                {hideBusy ? (hidden ? "Showing…" : "Hiding…") : feedHideLabel(hidden)}
              </button>
            ) : null}
          </span>
        </>
      ) : null}
    </span>
  );
}

export function HiddenPostBanner({
  busy,
  onShow,
}: {
  busy: boolean;
  onShow: () => void;
}) {
  return (
    <div
      role="status"
      aria-live="polite"
      onClick={(e) => e.stopPropagation()}
      className="mt-1.5 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-yang/30 bg-yang/[0.08] px-3 py-1.5 text-[12.5px] text-yang-ink"
    >
      <span>Hidden from main feed · direct link still works</span>
      <button
        type="button"
        disabled={busy}
        aria-busy={busy}
        onClick={(e) => {
          e.stopPropagation();
          onShow();
        }}
        className="shrink-0 rounded-pill border border-yang/40 px-2.5 py-0.5 text-[12px] font-semibold text-yang transition-colors hover:bg-yang/15 disabled:cursor-not-allowed disabled:opacity-50"
      >
        {busy ? "Showing…" : feedHideLabel(true)}
      </button>
    </div>
  );
}
