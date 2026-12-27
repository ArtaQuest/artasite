import { Button, Card } from "./ui";

export type AvatarCropPreviewProps = {
  cropped: string;
  original: string;
  useCropped: boolean;
  onToggle: (useCropped: boolean) => void;
  /** When provided, renders primary Save + Cancel actions (used for direct avatar upload). */
  onConfirm?: () => void;
  onCancel?: () => void;
  busy?: boolean;
  compact?: boolean;
};

/**
 * Compact preview of the reference-aligned auto-cropped portrait with a one-click toggle
 * between the auto-cropped framing (default) and the original uncropped photo (issue #369).
 * Mobile-friendly, RTL-safe (logical padding/alignment), and accessible.
 */
export function AvatarCropPreview({
  cropped,
  original,
  useCropped,
  onToggle,
  onConfirm,
  onCancel,
  busy = false,
  compact = false,
}: AvatarCropPreviewProps) {
  const activeSrc = useCropped ? cropped : original;

  const content = (
    <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
      <div className="flex min-w-0 items-center gap-3.5">
        <img
          src={activeSrc}
          alt={useCropped ? "Auto-cropped profile photo preview" : "Original profile photo preview"}
          className={
            compact
              ? "h-14 w-14 shrink-0 rounded-full object-cover ring-2 ring-line"
              : "h-20 w-20 shrink-0 rounded-full object-cover ring-2 ring-line"
          }
        />
        <div className="min-w-0 text-start">
          <div className="text-[14px] font-semibold text-ink">
            {compact ? "Profile photo framing" : "Preview your profile photo"}
          </div>
          <p className="mt-0.5 text-[12.5px] leading-snug text-ink-3">
            {useCropped
              ? "Auto-aligned and leveled for a consistent portrait. Switch to keep the original."
              : "Showing your original photo without auto-crop."}
          </p>
          <div
            role="group"
            aria-label="Portrait framing"
            className="mt-2 flex flex-wrap items-center gap-2"
          >
            <Button
              type="button"
              variant={useCropped ? "primary" : "outline"}
              size="sm"
              aria-pressed={useCropped}
              disabled={busy}
              onClick={() => onToggle(true)}
              className="h-8 px-3 text-[12.5px]"
            >
              Auto-cropped
            </Button>
            <Button
              type="button"
              variant={!useCropped ? "primary" : "outline"}
              size="sm"
              aria-pressed={!useCropped}
              disabled={busy}
              onClick={() => onToggle(false)}
              className="h-8 px-3 text-[12.5px]"
            >
              Original
            </Button>
          </div>
        </div>
      </div>

      {onConfirm && (
        <div className="flex shrink-0 flex-wrap items-center gap-2">
          <Button
            type="button"
            size="sm"
            disabled={busy}
            onClick={onConfirm}
            className="h-9 px-4 text-[13px]"
          >
            {busy ? "Uploading…" : "Save photo"}
          </Button>
          {onCancel && (
            <Button
              type="button"
              variant="ghost"
              size="sm"
              disabled={busy}
              onClick={onCancel}
              className="h-9 px-3 text-[13px]"
            >
              Cancel
            </Button>
          )}
        </div>
      )}
    </div>
  );

  if (compact) {
    return (
      <div
        role="region"
        aria-label="Verification profile photo framing"
        className="rounded-card border border-line bg-space-1/70 p-3"
      >
        {content}
      </div>
    );
  }

  return (
    <Card
      as="section"
      role="region"
      aria-label="Profile photo preview"
      className="border-yang/30 p-4 sm:p-5"
    >
      {content}
    </Card>
  );
}
