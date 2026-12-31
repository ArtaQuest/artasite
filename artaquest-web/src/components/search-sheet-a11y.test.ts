import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const rightRailTsx = fs.readFileSync(path.resolve(__dirname, "./RightRail.tsx"), "utf8");

function extractFunction(src: string, name: string): string {
  const exportNeedle = `export function ${name}(`;
  const plainNeedle = `function ${name}(`;
  let start = src.indexOf(exportNeedle);
  if (start === -1) start = src.indexOf(plainNeedle);
  assert.ok(start !== -1, `expected function ${name} in RightRail.tsx`);
  const nextFn = src.indexOf("\nfunction ", start + 1);
  const nextExport = src.indexOf("\nexport function ", start + 1);
  const candidates = [nextFn, nextExport].filter((i) => i !== -1);
  const end = candidates.length ? Math.min(...candidates) : src.length;
  return src.slice(start, end);
}

test("SearchSheet attaches dialogRef, modal ARIA attributes, and tabIndex=-1 (#595)", () => {
  const searchSheet = extractFunction(rightRailTsx, "SearchSheet");

  assert.match(searchSheet, /const dialogRef = useRef<HTMLDivElement>\(null\)/);
  assert.match(
    searchSheet,
    /<div[\s\S]*?ref=\{dialogRef\}[\s\S]*?role="dialog"[\s\S]*?aria-modal="true"[\s\S]*?aria-label="Search"[\s\S]*?tabIndex=\{-1\}/,
  );
});

test("SearchSheet captures triggering activeElement on aq:search before autoFocus and restores focus on close (#595)", () => {
  const searchSheet = extractFunction(rightRailTsx, "SearchSheet");

  assert.match(searchSheet, /const openerRef = useRef<HTMLElement \| null>\(null\)/);
  assert.match(
    searchSheet,
    /const onOpen = \(\) => \{[\s\S]*?const active = document\.activeElement;[\s\S]*?active instanceof HTMLElement && active !== document\.body && !dialogRef\.current\?\.contains\(active\)[\s\S]*?openerRef\.current = active;[\s\S]*?setOpen\(true\);/,
  );
  assert.match(
    searchSheet,
    /const opener = openerRef\.current;\s*openerRef\.current = null;\s*if \(opener && opener\.isConnected\) opener\.focus\(\);/,
  );
});

test("SearchSheet traps Tab and Shift+Tab inside dialogRef and handles Escape in capture phase (#595)", () => {
  const searchSheet = extractFunction(rightRailTsx, "SearchSheet");
  const focusablesHelper = extractFunction(rightRailTsx, "getDialogFocusables");

  // Focusable selector covers standard interactive controls and excludes disabled / tabindex=-1.
  assert.match(rightRailTsx, /a\[href\]/);
  assert.match(rightRailTsx, /button:not\(\[disabled\]\)/);
  assert.match(rightRailTsx, /input:not\(\[disabled\]\)/);
  assert.match(rightRailTsx, /\[tabindex\]:not\(\[tabindex="-1"\]\)/);
  assert.match(focusablesHelper, /!el\.hidden/);
  assert.match(focusablesHelper, /!el\.closest\("\[hidden\], \[inert\]"\)/);
  assert.match(focusablesHelper, /el\.getAttribute\("aria-hidden"\) !== "true"/);
  assert.match(focusablesHelper, /el\.offsetParent !== null/);

  // Ensures focus enters the dialog on open if not already inside.
  assert.match(
    searchSheet,
    /if \(dialog && !dialog\.contains\(document\.activeElement\)\) \{[\s\S]*?\(focusables\[0\] \?\? dialog\)\.focus\(\);/,
  );

  // Escape closes with preventDefault; Tab wraps forward and backward within dialog focusables.
  assert.match(searchSheet, /if \(e\.key === "Escape"\) \{\s*e\.preventDefault\(\);\s*close\(\);\s*return;\s*\}/);
  assert.match(searchSheet, /if \(e\.key !== "Tab"\) return;/);
  assert.match(
    searchSheet,
    /if \(e\.shiftKey\) \{\s*if \(active === first \|\| active === container \|\| !active \|\| !container\.contains\(active\)\) \{\s*e\.preventDefault\(\);\s*last\.focus\(\);\s*\}\s*\} else if \(active === last \|\| active === container \|\| !active \|\| !container\.contains\(active\)\) \{\s*e\.preventDefault\(\);\s*first\.focus\(\);\s*\}/,
  );

  // Capture-phase keydown listener is registered and symmetrically removed.
  assert.match(searchSheet, /document\.addEventListener\("keydown", onKey, true\)/);
  assert.match(searchSheet, /document\.removeEventListener\("keydown", onKey, true\)/);
});
