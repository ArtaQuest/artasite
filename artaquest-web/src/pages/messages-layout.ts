/**
 * Pure responsive pane layout helper for ArtaChat (/messages/).
 *
 * On phone viewports (< 768px / below Tailwind `md`), ArtaChat is a single-pane
 * surface:
 * - An open conversation thread (DM `hasPeer` or Room `roomId > 0`, when not on
 *   the Meetings tab) hides `PageHero`, applies `max-md:-my-7` to remove the
 *   vertical page-padding seams, and hides `<aside>` so the thread + composer
 *   fill the viewport.
 * - On the Meetings tab (`side === "meetings"`), `<Meetings />` renders in the
 *   main pane while `<aside>` stays visible for its tab strip so mobile users
 *   can switch back to Chats/Requests/Rooms/People, and the sidebar body below
 *   the tab strip (search input, Chats list, Archived/Blocked, email toggle,
 *   "How this works", NewsCards) is hidden on `< md` (`hidden md:flex`) so it
 *   does not stack above `<Meetings />`.
 */
export type MessagesSide =
  | "chats"
  | "requests"
  | "archived"
  | "blocked"
  | "people"
  | "rooms"
  | "meetings";

export interface MessagesPaneLayout {
  /** True when a DM or Room thread is active in the main pane (takes over mobile viewport). */
  threadOpen: boolean;
  /** Extra classes for the PageHero wrapper (`hidden md:block` while a thread is open). */
  heroClass: string;
  /** Extra classes for the two-pane flex row (`max-md:-my-7` while a thread is open). */
  rowClass: string;
  /** Visibility class for `<aside>` on `< md` (`hidden` while a thread is open, `flex` otherwise). */
  asideVisibilityClass: "hidden" | "flex";
  /** Classes for the sidebar body below the tab strip (`hidden ... md:flex` on Meetings so it never stacks above Meetings on mobile). */
  sidebarBodyClass: string;
}

export function getMessagesPaneLayout(params: {
  side: MessagesSide;
  hasPeer: boolean;
  roomId: number;
}): MessagesPaneLayout {
  const { side, hasPeer, roomId } = params;
  const isMeetings = side === "meetings";
  const threadOpen = !isMeetings && (hasPeer || roomId > 0);

  return {
    threadOpen,
    heroClass: threadOpen ? "hidden md:block" : "",
    rowClass: threadOpen ? "max-md:-my-7" : "",
    asideVisibilityClass: threadOpen ? "hidden" : "flex",
    sidebarBodyClass: isMeetings
      ? "hidden shrink-0 flex-col gap-3 md:flex"
      : "flex shrink-0 flex-col gap-3",
  };
}
