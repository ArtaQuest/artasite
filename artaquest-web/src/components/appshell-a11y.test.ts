import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import {
  MENU_TOGGLE_ID,
  SIDEBAR_ID,
  isMobileDrawerDialog,
  isMobileSidebarInert,
} from "./appshell-a11y.ts";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const appShellTsx = fs.readFileSync(path.resolve(__dirname, "./AppShell.tsx"), "utf8");

test("isMobileSidebarInert hides off-canvas sidebar only on closed mobile viewports (#592)", () => {
  assert.equal(isMobileSidebarInert(false, false), true);
  assert.equal(isMobileSidebarInert(false, true), false);
  assert.equal(isMobileSidebarInert(true, false), false);
  assert.equal(isMobileSidebarInert(true, true), false);
});

test("isMobileDrawerDialog activates modal dialog role only for open mobile drawer (#592)", () => {
  assert.equal(isMobileDrawerDialog(false, true), true);
  assert.equal(isMobileDrawerDialog(false, false), false);
  assert.equal(isMobileDrawerDialog(true, false), false);
  assert.equal(isMobileDrawerDialog(true, true), false);
});

test("AccountRow does not nest Account options button inside profile link and restores focus on Escape (#592)", () => {
  const start = appShellTsx.indexOf("function AccountRow(");
  const end = appShellTsx.indexOf("function Sidebar(");
  assert.ok(start >= 0 && end > start, "AccountRow block found");
  const block = appShellTsx.slice(start, end);

  const profileLinkStart = block.indexOf('aria-label={`${me.name} — your profile`}');
  const profileLinkClose = block.indexOf("</a>", profileLinkStart);
  const optionsBtnStart = block.indexOf('aria-label="Account options"');
  assert.ok(profileLinkStart > 0 && profileLinkClose > profileLinkStart, "profile link closes cleanly");
  assert.ok(
    optionsBtnStart > profileLinkClose,
    "Account options <button> must be a sibling after profile </a>, not nested inside <a>",
  );
  assert.match(block, /if\s*\(e\.key\s*===\s*"Escape"\)\s*\{\s*setOpen\(false\);\s*btnRef\.current\?\.focus\(\);\s*\}/);
});

test("Sidebar sets aria-current='page' on external NAV links (#592)", () => {
  assert.match(
    appShellTsx,
    /<a\s+href=\{localePath\(n\.href\)\}\s+onClick=\{onNavigate\}\s+aria-label=\{n\.label\}\s+aria-current=\{on\s*\?\s*"page"\s*:\s*undefined\}\s+className=\{cls\}>/,
  );
});

test("Topbar hamburger wires aria-expanded and aria-controls to Sidebar, and Sidebar wires mobile inert + Escape/Tab trap (#592)", () => {
  assert.equal(SIDEBAR_ID, "aq-sidebar-nav");
  assert.equal(MENU_TOGGLE_ID, "aq-menu-toggle");
  assert.match(appShellTsx, /id=\{MENU_TOGGLE_ID\}/);
  assert.match(appShellTsx, /aria-expanded=\{menuOpen\}/);
  assert.match(appShellTsx, /aria-controls=\{SIDEBAR_ID\}/);
  assert.match(appShellTsx, /id=\{SIDEBAR_ID\}/);
  assert.match(appShellTsx, /inert=\{isMobileSidebarInert\(desktop,\s*expanded\)\}/);
  assert.match(appShellTsx, /const\s+drawerOpen\s*=\s*isMobileDrawerDialog\(desktop,\s*expanded\)/);
  assert.match(appShellTsx, /e\.key\s*===\s*"Escape"/);
  assert.match(appShellTsx, /e\.key\s*!==\s*"Tab"/);
});
