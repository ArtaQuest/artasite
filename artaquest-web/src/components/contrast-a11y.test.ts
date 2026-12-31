import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const indexCss = fs.readFileSync(path.resolve(__dirname, "../index.css"), "utf8");
const uiTsx = fs.readFileSync(path.resolve(__dirname, "./ui.tsx"), "utf8");

function relativeLuminance(hex: string): number {
  const clean = hex.replace(/^#/, "");
  assert.equal(clean.length, 6, `expected 6-digit hex color, got ${hex}`);
  const channels = [0, 2, 4].map((offset) => {
    const srgb = parseInt(clean.slice(offset, offset + 2), 16) / 255;
    return srgb <= 0.03928 ? srgb / 12.92 : ((srgb + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
}

function contrastRatio(hexA: string, hexB: string): number {
  const lumA = relativeLuminance(hexA);
  const lumB = relativeLuminance(hexB);
  const lighter = Math.max(lumA, lumB);
  const darker = Math.min(lumA, lumB);
  return (lighter + 0.05) / (darker + 0.05);
}

function stripCssComments(css: string): string {
  return css.replace(/\/\*[\s\S]*?\*\//g, "");
}

function extractCssBlock(css: string, header: string): string {
  const uncommented = stripCssComments(css);
  const escaped = header.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
  const match = uncommented.match(new RegExp(`${escaped}\\s*\\{`));
  assert.ok(match && match.index !== undefined, `expected CSS block "${header} {" in index.css`);
  const open = match.index + match[0].length - 1;
  let depth = 0;
  for (let i = open; i < uncommented.length; i += 1) {
    if (uncommented[i] === "{") depth += 1;
    else if (uncommented[i] === "}") {
      depth -= 1;
      if (depth === 0) return uncommented.slice(open + 1, i);
    }
  }
  assert.fail(`unterminated CSS block "${header}"`);
}

function readToken(block: string, token: string): string {
  const escaped = token.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
  const match = block.match(new RegExp(`${escaped}\\s*:\\s*(#[0-9a-fA-F]{6})\\b`));
  assert.ok(match, `expected hex token ${token} in CSS block`);
  return match[1].toLowerCase();
}

test(".aq-prose a uses --color-yang-ink and passes WCAG AA contrast in both light and dark themes (#593)", () => {
  const ruleMatch = stripCssComments(indexCss).match(/\.aq-prose\s+a\s*\{([^}]+)\}/);
  assert.ok(ruleMatch, "expected .aq-prose a rule in index.css");
  const ruleBody = ruleMatch[1];

  assert.match(
    ruleBody,
    /\bcolor\s*:\s*var\(--color-yang-ink\)/,
    ".aq-prose a must use var(--color-yang-ink) for WCAG AA contrast",
  );
  assert.doesNotMatch(
    ruleBody,
    /\bcolor\s*:\s*var\(--color-yang\)/,
    ".aq-prose a must not use raw var(--color-yang) (#ffa642 fails light-mode contrast)",
  );

  const darkBlock = extractCssBlock(indexCss, "@theme");
  const lightBlock = extractCssBlock(indexCss, 'html[data-theme="light"]');

  const darkLink = readToken(darkBlock, "--color-yang-ink");
  const lightLink = readToken(lightBlock, "--color-yang-ink");

  for (const surface of ["--color-space-1", "--color-space-2", "--color-space-3"]) {
    const darkBg = readToken(darkBlock, surface);
    const darkRatio = contrastRatio(darkLink, darkBg);
    assert.ok(
      darkRatio >= 4.5,
      `dark .aq-prose a (${darkLink}) on ${surface} (${darkBg}) contrast ${darkRatio.toFixed(2)}:1 must be >= 4.5:1`,
    );

    const lightBg = readToken(lightBlock, surface);
    const lightRatio = contrastRatio(lightLink, lightBg);
    assert.ok(
      lightRatio >= 4.5,
      `light .aq-prose a (${lightLink}) on ${surface} (${lightBg}) contrast ${lightRatio.toFixed(2)}:1 must be >= 4.5:1`,
    );
  }
});

test("primary and primaryYin Button variants keep text-on-accent on hover:bg-yin and pass WCAG AA contrast (#593)", () => {
  const variantMatch = uiTsx.match(/const\s+BTN_VARIANT\s*:\s*Record<ButtonVariant,\s*string>\s*=\s*\{([\s\S]*?)\};/);
  assert.ok(variantMatch, "expected BTN_VARIANT declaration in ui.tsx");
  const variantBlock = variantMatch[1];

  for (const key of ["primary", "primaryYin"] as const) {
    const lineMatch = variantBlock.match(new RegExp(`\\b${key}\\s*:\\s*\`([^\`]+)\``));
    assert.ok(lineMatch, `expected ${key} template literal in BTN_VARIANT`);
    const classes = lineMatch[1];

    assert.match(classes, /\btext-on-accent\b/, `BTN_VARIANT.${key} must use text-on-accent`);
    assert.match(classes, /\bbg-yang\b/, `BTN_VARIANT.${key} must rest on bg-yang`);
    assert.match(classes, /\bhover:bg-yin\b/, `BTN_VARIANT.${key} must hover to bg-yin`);
    assert.doesNotMatch(
      classes,
      /\bhover:text-white\b/,
      `BTN_VARIANT.${key} must not flip to hover:text-white (#ffffff on #42a6ff fails WCAG AA at 2.58:1)`,
    );
  }

  const themeBlock = extractCssBlock(indexCss, "@theme");
  const onAccent = readToken(themeBlock, "--color-on-accent");
  const yang = readToken(themeBlock, "--color-yang");
  const yin = readToken(themeBlock, "--color-yin");

  const restRatio = contrastRatio(onAccent, yang);
  const hoverRatio = contrastRatio(onAccent, yin);
  assert.ok(
    restRatio >= 4.5,
    `primary button rest (${onAccent} on ${yang}) contrast ${restRatio.toFixed(2)}:1 must be >= 4.5:1`,
  );
  assert.ok(
    hoverRatio >= 4.5,
    `primary button hover (${onAccent} on ${yin}) contrast ${hoverRatio.toFixed(2)}:1 must be >= 4.5:1`,
  );
});
