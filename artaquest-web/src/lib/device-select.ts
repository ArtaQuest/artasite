/**
 * Pure microphone selection helpers shared by RoomCall's in-call Devices panel.
 *
 * Kept DOM-free at import time so `node --test` can exercise it directly. When
 * the edge noise enhancer is active the stream holds a Web Audio destination
 * track whose `getSettings().deviceId` is synthetic or empty; `physicalMicId`
 * unwraps the registered handle to read the underlying physical capture track.
 */

export interface TrackSettingsLike {
  deviceId?: string;
}

export interface EdgeHandleLike {
  readonly sourceTrack: object;
}

export interface ListedDeviceLike {
  deviceId: string;
}

function readDeviceId(track: unknown): string {
  if (!track || typeof track !== "object") return "";
  const fn = (track as { getSettings?: unknown }).getSettings;
  if (typeof fn !== "function") return "";
  try {
    const settings = (fn as () => TrackSettingsLike | undefined).call(track);
    return typeof settings?.deviceId === "string" ? settings.deviceId : "";
  } catch {
    return "";
  }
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
