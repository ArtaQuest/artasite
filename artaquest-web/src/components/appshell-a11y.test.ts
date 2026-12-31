import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const appShellTsx = fs.readFileSync(path.resolve(__dirname, "./AppShell.tsx"), "utf8");

function extractFunction(src: string, name: string): string {
  const start = src.indexOf(`function ${name}(`);
  assert.ok(start !== -1, `expected function ${name} in AppShell.tsx`);
  const nextFn = src.indexOf("\nfunction ", start + 1);
  const nextExport = src.indexOf("\nexport function ", start + 1);
  const candidates = [nextFn, nextExport].filter((i) => i !== -1);
  const end = candidates.length ? Math.min(...candidates) : src.length;
  return src.slice(start, end);
}

test("AccountRow renders profile link and Account options button as siblings and restores focus on Escape (#592)", () => {
  const accountRow = extractFunction(appShellTsx, "AccountRow");

  // Profile link must not wrap a nested <button>.
  const profileLinkMatch = accountRow.match(
    /<a\s+href=\{href\}[\s\S]*?aria-label=\{\`\$\{me\.name\} — your profile\`\}[\s\S]*?<\/a>/,
  );
  assert.ok(profileLinkMatch, "expected profile <a href={href}> in AccountRow");
  assert.doesNotMatch(
    profileLinkMatch[0],
    /<button\b/,
    "AccountRow profile <a> must not contain a nested <button>",
  );

  // Account options trigger button sits as a sibling with ref + menu ARIA attributes.
  assert.match(
    accountRow,
    /<\/a>\s*<button\s+ref=\{triggerRef\}\s+type="button"\s+aria-haspopup="menu"\s+aria-expanded=\{open\}\s+aria-label="Account options"/,
  );

  // Pressing Escape closes the menu, prevents outer drawer dismissal, and restores focus to triggerRef.
  assert.match(
    accountRow,
    /if\s*\(e\.key\s*===\s*"Escape"\)\s*\{\s*e\.preventDefault\(\);\s*setOpen\(false\);\s*triggerRef\.current\?\.focus\(\);\s*\}/,
  );
  assert.match(accountRow, /document\.addEventListener\("keydown",\s*onKey,\s*true\)/);
  assert.match(accountRow, /document\.removeEventListener\("keydown",\s*onKey,\s*true\)/);
});

test("Sidebar sets aria-current=\"page\" on active external <a> nav links as well as <Link> (#592)", () => {
  const sidebar = extractFunction(appShellTsx, "Sidebar");

  assert.match(
    sidebar,
    /<a\s+href=\{localePath\(n\.href\)\}\s+onClick=\{onNavigate\}\s+aria-label=\{n\.label\}\s+aria-current=\{on\s*\?\s*"page"\s*:\s*undefined\}/,
    "expected aria-current={on ? \"page\" : undefined} on Sidebar external <a> branch",
  );
  assert.match(
    sidebar,
    /<Link\s+to=\{n\.href\}\s+onClick=\{onNavigate\}\s+aria-label=\{n\.label\}\s+aria-current=\{on\s*\?\s*"page"\s*:\s*undefined\}/,
    "expected aria-current={on ? \"page\" : undefined} on Sidebar <Link> branch",
  );
});

test("Mobile off-canvas drawer wires id, aria-expanded, aria-controls, inert, Escape close, and focus management (#592)", () => {
  const sidebar = extractFunction(appShellTsx, "Sidebar");
  const topbar = extractFunction(appShellTsx, "Topbar");
  const appShell = extractFunction(appShellTsx, "AppShell");

  // <aside> carries id="aq-sidebar-nav", ref, and mobile-only inert when closed.
  assert.match(sidebar, /<aside[\s\S]*?ref=\{asideRef\}/);
  assert.match(sidebar, /<aside[\s\S]*?id="aq-sidebar-nav"/);
  assert.match(sidebar, /<aside[\s\S]*?inert=\{!desktop && !expanded\}/);

  // Mobile hamburger trigger carries ref, aria-expanded, and aria-controls="aq-sidebar-nav".
  assert.match(
    topbar,
    /<button[\s\S]*?ref=\{menuBtnRef\}[\s\S]*?aria-label="Toggle menu"[\s\S]*?aria-expanded=\{expanded\}[\s\S]*?aria-controls="aq-sidebar-nav"/,
  );

  // Responsive desktop breakpoint hook tracks (min-width: 768px).
  const isDesktopFn = extractFunction(appShellTsx, "useIsDesktop");
  assert.match(isDesktopFn, /matchMedia\("\(min-width: 768px\)"\)/);

  // Drawer open focuses first focusable inside asideRef; Escape closes; close restores focus to menuBtnRef.
  assert.match(appShell, /asideRef\.current\?\.querySelector<HTMLElement>/);
  assert.match(appShell, /if\s*\(e\.key\s*===\s*"Escape"\s*&&\s*!e\.defaultPrevented\)\s*\{\s*e\.preventDefault\(\);\s*setExpanded\(false\);\s*\}/);
  assert.match(appShell, /if\s*\(!desktop\)\s*menuBtnRef\.current\?\.focus\(\);/);
});
