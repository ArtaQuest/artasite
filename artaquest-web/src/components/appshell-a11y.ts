export const SIDEBAR_ID = "aq-sidebar-nav";
export const MENU_TOGGLE_ID = "aq-menu-toggle";

/** On mobile (< 768px) while the off-canvas drawer is closed, mark the aside inert
 *  so its off-screen navigation links are excluded from keyboard Tab order and the a11y tree. */
export function isMobileSidebarInert(desktop: boolean, expanded: boolean): boolean {
  return !desktop && !expanded;
}

/** Modal dialog semantics apply only when the sidebar is acting as an open phone drawer. */
export function isMobileDrawerDialog(desktop: boolean, expanded: boolean): boolean {
  return !desktop && expanded;
}
