import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const myLibraryTsx = fs.readFileSync(path.resolve(__dirname, "./MyLibrary.tsx"), "utf8");
const indexCss = fs.readFileSync(path.resolve(__dirname, "../index.css"), "utf8");

test("MyLibrary desktop hover overlay behaviour is preserved (#565)", () => {
  assert.match(
    indexCss,
    /\.aq-lib-acts\s*\{\s*position:\s*absolute;[\s\S]*?opacity:\s*0;/,
  );
  assert.match(
    indexCss,
    /@media\s*\(hover:\s*hover\)\s*\{[\s\S]*?\.aq-lib-item:hover\s+\.aq-lib-acts[\s\S]*?\.aq-lib-item:focus-within\s+\.aq-lib-acts[\s\S]*?\.aq-lib-item\[data-menu-open="1"\]\s+\.aq-lib-acts\s*\{\s*opacity:\s*1;\s*\}/,
  );
  assert.match(
    indexCss,
    /\.aq-lib-act\s*\{[^}]*width:\s*28px;\s*height:\s*28px;/,
  );
});

test("MyLibrary touch and small viewports use >= 44px targets in a dedicated action row (#565)", () => {
  const touchBlock = indexCss.match(
    /@media\s*\(hover:\s*none\),\s*\(max-width:\s*767px\)\s*\{([\s\S]*?)\n\}/,
  );
  assert.ok(touchBlock, "expected @media (hover: none), (max-width: 767px) rule block");
  const css = touchBlock[1];

  assert.match(css, /\.aq-lib-acts\s*\{[^}]*position:\s*relative;[^}]*gap:\s*0\.5rem;[^}]*opacity:\s*1;/);
  assert.match(css, /\.aq-lib-act\s*\{[^}]*width:\s*44px;\s*height:\s*44px;/);
  assert.match(css, /\.aq-lib-act-more\s*\{[^}]*margin-inline-start:\s*auto;/);
  assert.match(css, /\.aq-lib-menu-item\s*\{[^}]*min-height:\s*44px;/);
});

test("MyLibrary unpublish is reachable without a keyboard modifier and delete is isolated in overflow menu (#565)", () => {
  // Overflow trigger has menu semantics.
  assert.match(myLibraryTsx, /className="aq-lib-act aq-lib-act-more"/);
  assert.match(myLibraryTsx, /aria-haspopup="menu"/);
  assert.match(myLibraryTsx, /aria-expanded=\{menuOpen\}/);

  // Explicit menu contains both Unpublish (when published) and Remove from device.
  const menuBlock = myLibraryTsx.match(
    /<div className="aq-lib-menu" role="menu"[\s\S]*?<\/div>/,
  );
  assert.ok(menuBlock, "expected .aq-lib-menu dropdown with role=\"menu\"");
  const menu = menuBlock[0];

  assert.match(menu, /role="menuitem"[\s\S]*?aria-label="Remove from your cloud shelf"[\s\S]*?unpublish\(cloudItem\)/);
  assert.match(menu, /role="menuitem"[\s\S]*?aria-label="Remove from this device"[\s\S]*?del\(item\)/);

  // Destructive remove button must not sit as a bare .aq-lib-act button next to Share.
  assert.doesNotMatch(
    myLibraryTsx,
    /<button[^>]*className="aq-lib-act"[^>]*onClick=\{\(\)\s*=>\s*(?:void\s+)?del\(item\)\}/,
  );

  // Escape key closes the overflow menu.
  assert.match(myLibraryTsx, /e\.key\s*===\s*"Escape"/);
});
