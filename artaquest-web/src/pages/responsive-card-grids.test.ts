import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));

function readStripped(filename: string): string {
  const raw = fs.readFileSync(path.resolve(__dirname, filename), "utf8");
  return raw.replace(/\/\*[\s\S]*?\*\//g, "").replace(/^\s*\/\/.*$/gm, "");
}

function autoFitTrackWidth(containerPx: number, minRem: number, gapPx: number): { cols: number; trackPx: number } {
  const minPx = Math.min(containerPx, minRem * 16);
  const cols = Math.max(1, Math.floor((containerPx + gapPx) / (minPx + gapPx)));
  const trackPx = (containerPx - gapPx * (cols - 1)) / cols;
  return { cols, trackPx };
}

const PAGES = [
  "ArtaSound.tsx",
  "ArtaScience.tsx",
  "ArtaIllustrationStudio.tsx",
  "Fearometer.tsx",
] as const;

test("None of the four #aq-content-col pages use viewport-breakpoint 3+ column grids (#570)", () => {
  for (const file of PAGES) {
    const code = readStripped(file);
    const bad = code.match(/\b(?:sm|md|lg):grid-cols-(?:[3-9]|1[0-2])\b/g);
    assert.equal(bad, null, `${file} still has crushing viewport grid classes: ${bad?.join(", ")}`);
  }
});

test("ArtaSound StudioPulse, LIFECYCLE, summary, and ENGINES use intrinsic auto-fit tracks (#570)", () => {
  const code = readStripped("ArtaSound.tsx");
  assert.match(code, /grid-cols-\[repeat\(auto-fit,minmax\(min\(100%,9\.5rem\),1fr\)\)\]/);
  const thirteenRem = code.match(/grid-cols-\[repeat\(auto-fit,minmax\(min\(100%,13rem\),1fr\)\)\]/g) ?? [];
  assert.ok(thirteenRem.length >= 3, `expected >= 3 13rem auto-fit grids in ArtaSound.tsx, found ${thirteenRem.length}`);
  assert.match(code, /<Card key=\{k\} className="min-w-0 p-3\.5">/);
  assert.match(code, /<li key=\{s\.n\} className="min-w-0 rounded-card/);
});

test("ArtaScience LIFECYCLE and summary cards use intrinsic auto-fit tracks (#570)", () => {
  const code = readStripped("ArtaScience.tsx");
  const thirteenRem = code.match(/grid-cols-\[repeat\(auto-fit,minmax\(min\(100%,13rem\),1fr\)\)\]/g) ?? [];
  assert.ok(thirteenRem.length >= 2, `expected >= 2 13rem auto-fit grids in ArtaScience.tsx, found ${thirteenRem.length}`);
  assert.match(code, /<li key=\{s\.n\} className="min-w-0 rounded-card/);
});

test("ArtaIllustrationStudio LiveActivity (80px thumb) and LIFECYCLE use intrinsic auto-fit tracks (#570)", () => {
  const code = readStripped("ArtaIllustrationStudio.tsx");
  assert.match(code, /grid-cols-\[repeat\(auto-fit,minmax\(min\(100%,17rem\),1fr\)\)\]/);
  assert.match(code, /className="group flex min-w-0 gap-3 rounded-card/);
  const thirteenRem = code.match(/grid-cols-\[repeat\(auto-fit,minmax\(min\(100%,13rem\),1fr\)\)\]/g) ?? [];
  assert.ok(thirteenRem.length >= 3, `expected >= 3 13rem auto-fit grids in ArtaIllustrationStudio.tsx, found ${thirteenRem.length}`);
  assert.match(code, /<li key=\{s\.n\} className="min-w-0 rounded-card/);
});

test("Fearometer live moderation and study-set stats use intrinsic auto-fit tracks (#570)", () => {
  const code = readStripped("Fearometer.tsx");
  assert.match(code, /grid-cols-\[repeat\(auto-fit,minmax\(min\(100%,9\.5rem\),1fr\)\)\]/);
  assert.match(code, /grid-cols-\[repeat\(auto-fit,minmax\(min\(100%,10rem\),1fr\)\)\]/);
  assert.match(code, /<div key=\{s\.l\} className="min-w-0 rounded-card/);
});

test("Intrinsic auto-fit tracks keep cards uncrushed inside #aq-content-col at 1024px-1279px (#570)", () => {
  // #aq-content-col is ~366px at 1024px viewport and ~410px at 1100px viewport.
  for (const colWidth of [366, 410, 570]) {
    const stat = autoFitTrackWidth(colWidth, 9.5, 12);
    assert.ok(stat.trackPx >= 152, `stat card crushed to ${stat.trackPx}px at ${colWidth}px`);

    const lifecycle = autoFitTrackWidth(colWidth, 13, 12);
    assert.ok(lifecycle.trackPx >= 208, `lifecycle card crushed to ${lifecycle.trackPx}px at ${colWidth}px`);

    // LiveActivity spends 80px thumb + 12px gap + 24px horizontal padding = 116px chrome.
    const liveActivity = autoFitTrackWidth(colWidth, 17, 12);
    assert.ok(liveActivity.trackPx - 116 >= 150, `LiveActivity text crushed to ${liveActivity.trackPx - 116}px at ${colWidth}px`);
  }
});
