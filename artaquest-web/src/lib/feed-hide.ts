/**
 * Pure UI state helpers for admin feed hide/unhide controls (issue #335).
 *
 * Kept free of browser/fetch imports so Node unit tests (`node --test`) can exercise
 * the visibility, labelling, and optimistic state transitions directly.
 */

export const FEED_HIDE_ENDPOINT = (id: number): string => `/posts/${id}/hide`;

/** Only signed-in operators (`manage_options`) on top-level feed posts see the hide toggle. */
export function canTogglePostHidden(isOp: boolean, nested = false): boolean {
  return Boolean(isOp) && !nested;
}

/** Reversible action label shown in the post menu and inline hidden-status banner. */
export function feedHideLabel(hidden: boolean): "Show in feed" | "Hide from feed" {
  return hidden ? "Show in feed" : "Hide from feed";
}

/** Next hidden state when toggling a post's main-feed visibility. */
export function nextHiddenState(hidden: boolean): boolean {
  return !hidden;
}

/** Request body sent to `POST /wp-json/aq/v1/posts/{id}/hide`. */
export function buildHidePayload(hidden: boolean): { hidden: 0 | 1 } {
  return { hidden: hidden ? 1 : 0 };
}

/** Immutably update a post's `hidden` flag in a local feed array. */
export function applyHiddenState<T extends { id: number; hidden?: boolean }>(
  items: readonly T[],
  id: number,
  hidden: boolean,
): T[] {
  return items.map((item) => (item.id === id ? { ...item, hidden } : item));
}
