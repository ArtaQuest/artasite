/**
 * Pure microphone & camera selection helpers shared by RoomCall's in-call Devices panel
 * and mobile camera-facing switcher.
 *
 * Kept DOM-free at import time so `node --test` can exercise it directly. When
 * the edge noise enhancer is active the stream holds a Web Audio destination
 * track whose `getSettings().deviceId` is synthetic or empty; `physicalMicId`
 * unwraps the registered handle to read the underlying physical capture track.
 */

export interface TrackSettingsLike {
  deviceId?: string;
  facingMode?: string;
}

export interface EdgeHandleLike {
  readonly sourceTrack: object;
}

export interface ListedDeviceLike {
  deviceId: string;
  label?: string;
}

export type CameraFacing = "user" | "environment";

function readSettings(track: unknown): TrackSettingsLike | undefined {
  if (!track || typeof track !== "object") return undefined;
  const fn = (track as { getSettings?: unknown }).getSettings;
  if (typeof fn !== "function") return undefined;
  try {
    return (fn as () => TrackSettingsLike | undefined).call(track);
  } catch {
    return undefined;
  }
}

function readDeviceId(track: unknown): string {
  const settings = readSettings(track);
  return typeof settings?.deviceId === "string" ? settings.deviceId : "";
}

/**
 * Return the physical capture `deviceId` for the active call audio track.
 *
 * When `lookupHandle` finds an edge enhancer handle, always read from its
 * `sourceTrack` and never fall back to the enhancer output track's id.
 */
export function physicalMicId<T extends object>(
  track: T | null | undefined,
  lookupHandle?: (track: T) => EdgeHandleLike | undefined,
): string {
  if (!track) return "";
  const handle = lookupHandle?.(track);
  if (handle) {
    return readDeviceId(handle.sourceTrack);
  }
  return readDeviceId(track);
}

/**
 * Resolve which `<option>` value the microphone `<select>` should display.
 *
 * Precedence: the device the user explicitly chose (`chosenId`), then the live
 * physical track id (`liveId`), then the saved preference (`prefId`). Only an
 * id actually present in `mics` (including Chrome's `"default"` pseudo-device)
 * is returned; otherwise `""` so the caller renders the "Default" option.
 */
export function selectedMicValue({
  liveId,
  chosenId,
  prefId,
  mics,
}: {
  liveId?: string | null;
  chosenId?: string | null;
  prefId?: string | null;
  mics: readonly ListedDeviceLike[];
}): string {
  const available = new Set<string>();
  for (const m of mics) {
    if (m.deviceId) available.add(m.deviceId);
  }
  for (const candidate of [chosenId, liveId, prefId]) {
    if (candidate && available.has(candidate)) return candidate;
  }
  return "";
}

/** Toggle between front (`"user"`) and rear (`"environment"`) camera facing modes. */
export function nextCameraFacing(current: CameraFacing): CameraFacing {
  return current === "environment" ? "user" : "environment";
}

/** Read a video track's current `facingMode` setting, defaulting to `"user"` when absent. */
export function inferCameraFacing(track: unknown): CameraFacing {
  const mode = readSettings(track)?.facingMode;
  return mode === "environment" ? "environment" : "user";
}

/**
 * Pick a camera `deviceId` matching `facing` when `facingMode` constraint alone didn't flip
 * the sensor (common on Android WebViews and some iOS builds). Matches label hints first, then
 * falls back to any camera other than `currentDeviceId`.
 */
export function pickCameraForFacing(
  cams: readonly ListedDeviceLike[],
  facing: CameraFacing,
  currentDeviceId?: string,
): string {
  const usable = cams.filter((c) => typeof c.deviceId === "string" && c.deviceId.length > 0);
  if (usable.length === 0) return "";
  const pattern = facing === "environment"
    ? /\b(back|rear|environment|world)\b/i
    : /\b(front|user|selfie|facetime)\b/i;
  const byLabel = usable.find((c) => c.deviceId !== currentDeviceId && pattern.test(c.label || ""));
  if (byLabel) return byLabel.deviceId;
  const other = usable.find((c) => c.deviceId !== currentDeviceId);
  return other ? other.deviceId : "";
}
