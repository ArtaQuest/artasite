import type { Room } from "../../lib/api";

export type RoomWithAccess = Room & {
  is_member?: boolean;
  read_only?: boolean;
};

export type RoomLoadError = {
  status: number | null;
  title: string;
  detail: string;
  retryable: boolean;
};

function readStatus(err: unknown): number | null {
  if (!err || typeof err !== "object") return null;
  const s = (err as { status?: unknown }).status;
  return typeof s === "number" && Number.isFinite(s) ? s : null;
}

/** True when the server returned a room for read-only viewing (e.g. a site admin who is not a member). */
export function isRoomReadOnly(
  room: Pick<RoomWithAccess, "is_member" | "read_only"> | null | undefined,
): boolean {
  return Boolean(room && (room.read_only === true || room.is_member === false));
}

/** True when polling should stop immediately rather than looping forever on a permanent auth/access failure. */
export function shouldStopRoomPolling(err: unknown): boolean {
  const status = readStatus(err);
  return status === 401 || status === 403 || status === 404;
}

/** Map a failed room load into a clear, user-facing error state instead of an infinite loading spinner. */
export function classifyRoomError(err: unknown): RoomLoadError {
  const status = readStatus(err);
  if (status === 401) {
    return {
      status,
      title: "Sign in required",
      detail: "Please sign in to open this room.",
      retryable: false,
    };
  }
  if (status === 403) {
    return {
      status,
      title: "Access denied",
      detail: "You don’t have access to this room.",
      retryable: false,
    };
  }
  if (status === 404) {
    return {
      status,
      title: "Room unavailable",
      detail: "This room wasn’t found or you don’t have access to it.",
      retryable: false,
    };
  }
  if (status === 429) {
    return {
      status,
      title: "Too many requests",
      detail: "Please wait a moment and try again.",
      retryable: true,
    };
  }
  if (status !== null && status >= 400) {
    return {
      status,
      title: "Couldn’t open the room",
      detail: "The server couldn’t load this room right now. Try again in a moment.",
      retryable: true,
    };
  }
  return {
    status: null,
    title: "Couldn’t reach the room",
    detail: "Check your connection and try again.",
    retryable: true,
  };
}
