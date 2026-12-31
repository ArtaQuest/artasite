import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const studioTsx = fs.readFileSync(path.resolve(__dirname, "./LyricVideoStudio.tsx"), "utf8");
const studioCode = studioTsx.replace(/\/\*[\s\S]*?\*\//g, "");

test("LyricVideoStudio workspace uses @container split instead of viewport lg:grid-cols-12 (#533)", () => {
  assert.doesNotMatch(studioCode, /\blg:grid-cols-12\b/);
  assert.doesNotMatch(studioCode, /\blg:col-span-7\b/);
  assert.doesNotMatch(studioCode, /\blg:col-span-5\b/);

  assert.match(studioCode, /className="@container"/);
  assert.match(studioCode, /className="grid grid-cols-1 gap-5 @\[48rem\]:grid-cols-12"/);
  assert.match(studioCode, /min-w-0[^"]*@\[48rem\]:col-span-7/);
  assert.match(studioCode, /min-w-0[^"]*@\[48rem\]:col-span-5/);
});

test("Step 1 track picker uses intrinsic auto-fit tracks instead of fixed grid-cols-3 (#533)", () => {
  assert.doesNotMatch(studioCode, /\bgrid-cols-3\b/);
  assert.match(
    studioCode,
    /grid-cols-\[repeat\(auto-fit,minmax\(min\(100%,7\.5rem\),1fr\)\)\]/,
  );
});

test("Step 3 title/artist inputs and official publish checkboxes use intrinsic auto-fit tracks instead of fixed grid-cols-2 (#533)", () => {
  assert.doesNotMatch(studioCode, /\bgrid-cols-2\b/);
  assert.match(
    studioCode,
    /grid-cols-\[repeat\(auto-fit,minmax\(min\(100%,10rem\),1fr\)\)\]/,
  );
  assert.match(
    studioCode,
    /grid-cols-\[repeat\(auto-fit,minmax\(min\(100%,9\.5rem\),1fr\)\)\]/,
  );
});

test("LyricVideoStudio contains no unguarded viewport-breakpoint or fixed multi-column grids (#533)", () => {
  // Only grid-cols-1, container-prefixed @[...]:grid-cols-12, or intrinsic auto-fit grids are allowed.
  const fixedMultiCol = studioCode.match(/(?<![@\]]:)\bgrid-cols-(?:[2-9]|1[0-2])\b/g);
  assert.equal(fixedMultiCol, null);
});
