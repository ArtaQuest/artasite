/**
 * Pure unread-indicator helpers for ArtaChat (`chat-store.ts` and `Messages.tsx`).
 *
 * Kept dependency-free so the unread rules are shared across every store mutation
 * (`refresh`, `applyRelation`, `markSeen`) and directly testable under `node --test`.
 */

export interface UnreadChatItem {
  id: number;
  unread?: number;
  muted?: boolean;
}

export interface UnreadRoomItem {
  unread: number;
  muted?: boolean;
}

/**
 * Compute the global inbox unread count from a conversation list.
 *
 * Only the inbox (`box === "chats"`) drives the global badge, and muted
 * conversations are excluded; non-inbox tabs preserve `prevUnread`.
 */
export function computeInboxUnread(
  box: string,
  items: readonly UnreadChatItem[],
  prevUnread: number,
): number {
  return box === "chats"
    ? items.reduce((n, c) => n + (c.muted ? 0 : c.unread || 0), 0)
    : prevUnread;
}

/**
 * Pure state transition for `markSeen(chatId)`: zeroes `unread` on the matching
 * conversation and recomputes the global inbox unread count without leaking
 * muted chats or clobbering the inbox badge from non-inbox tabs.
 */
export function applyMarkSeen<T extends UnreadChatItem>(
  box: string,
  items: readonly T[],
  prevUnread: number,
  chatId: number,
): { items: T[]; unread: number; changed: boolean } {
  let changed = false;
  const nextItems = items.map((c) => {
    if (c.id !== chatId) return c;
    changed = true;
    return { ...c, unread: 0 };
  });
  if (!changed) {
    return { items: [...items], unread: prevUnread, changed: false };
  }
  return {
    items: nextItems,
    unread: computeInboxUnread(box, nextItems, prevUnread),
    changed: true,
  };
}

/**
 * Whether the Rooms tab should show its unread indicator dot.
 * Mirrors the per-row badge rule (`r.unread > 0 && !r.muted`).
 */
export function hasUnreadRoom(
  rooms: readonly UnreadRoomItem[] | null | undefined,
): boolean {
  return !!rooms && rooms.some((r) => r.unread > 0 && !r.muted);
}
