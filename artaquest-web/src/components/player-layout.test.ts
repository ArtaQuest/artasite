import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { playerBarClassName } from "./player-layout.ts";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const indexCss = fs.readFileSync(path.resolve(__dirname, "../index.css"), "utf8");
const playerTsx = fs.readFileSync(path.resolve(__dirname, "./player.tsx"), "utf8");

test("playerBarClassName adds aq-pl-above-tabs only when signed-in tabs are present (#531)", () => {
  assert.equal(playerBarClassName(true), "aq-pl-bar aq-pl-above-tabs");
  assert.equal(playerBarClassName(false), "aq-pl-bar");
});

test("PlayerBar wires isLoggedIn() into playerBarClassName (#531)", () => {
  assert.match(playerTsx, /import\s*\{[^}]*\bisLoggedIn\b[^}]*\}\s*from\s*"\.\.\/lib\/wp"/);
  assert.match(playerTsx, /const\s+aboveTabs\s*=\s*isLoggedIn\(\)/);
  assert.match(playerTsx, /className=\{playerBarClassName\(aboveTabs\)\}/);
});

test("index.css offsets .aq-pl-bar.aq-pl-above-tabs above BottomTabs on < 768px (#531)", () => {
  assert.match(
    indexCss,
    /@media\s*\(max-width:\s*767px\)\s*\{[^}]*:root\s*\{\s*--aq-bottom-bar:\s*calc\(3rem\s*\+\s*env\(safe-area-inset-bottom,\s*0px\)\);/,
  );
  assert.match(
    indexCss,
    /@media\s*\(max-width:\s*767px\)\s*\{[\s\S]*?\.aq-pl-bar\.aq-pl-above-tabs\s*\{\s*bottom:\s*var\(--aq-bottom-bar\);\s*padding-bottom:\s*0\.5rem;\s*\}/,
  );
});

test("index.css lifts ArtaChat dock clear of both BottomTabs and mini-player on phones (#531)", () => {
  assert.match(
    indexCss,
    /@media\s*\(max-width:\s*767px\)\s*\{[\s\S]*?html\[data-aq-player="1"\]\s+\.aq-bot-panel\.aq-bot-above-tabs\s*\{\s*bottom:\s*calc\(4\.25rem\s*\+\s*var\(--aq-bottom-bar\)\);\s*\}/,
  );
  assert.match(
    indexCss,
    /@media\s*\(max-width:\s*767px\)\s*\{[\s\S]*?html\[data-aq-player="1"\]\s+\.aq-bot-panel\.aq-bot-above-tabs\s+\.aq-bot-body\[data-collapsed="1"\]\s*\{\s*height:\s*0;\s*\}/,
  );
  assert.match(
    indexCss,
    /@media\s*\(max-width:\s*560px\)\s*\{[\s\S]*?html\[data-aq-player="1"\]\s+\.aq-bot-panel\.aq-bot-above-tabs\s*\{\s*bottom:\s*calc\(4\.75rem\s*\+\s*var\(--aq-bottom-bar\)\);\s*\}/,
  );
});
