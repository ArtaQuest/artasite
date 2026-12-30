/**
 * Layout helpers for the persistent My Library mini-player bar (.aq-pl-bar).
 * Signed-in phones (< 768px) render AppShell's fixed BottomTabs at bottom: 0,
 * so the mini-player adds aq-pl-above-tabs to sit above var(--aq-bottom-bar).
 */
export function playerBarClassName(aboveTabs: boolean): string {
  return aboveTabs ? "aq-pl-bar aq-pl-above-tabs" : "aq-pl-bar";
}
