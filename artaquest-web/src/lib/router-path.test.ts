import { describe, it } from "node:test";
import assert from "node:assert/strict";
import { readdirSync, readFileSync, statSync } from "node:fs";
import { join } from "node:path";
import { fileURLToPath } from "node:url";
import { routerPath } from "./router-path.ts";

function walkTsx(dir: string): string[] {
  const out: string[] = [];
  for (const name of readdirSync(dir)) {
    const full = join(dir, name);
    const st = statSync(full);
    if (st.isDirectory()) {
      out.push(...walkTsx(full));
    } else if (name.endsWith(".tsx")) {
      out.push(full);
    }
  }
  return out;
}

describe("routerPath (#525)", () => {
  it("strips the active non-English locale prefix without touching unprefixed routes", () => {
    assert.equal(routerPath("/meet/123", "fa"), "/meet/123");
    assert.equal(routerPath("/fa/meet/123", "fa"), "/meet/123");
    assert.equal(routerPath("/FA/u/alice/?tab=1#bio", "fa-IR"), "/u/alice/?tab=1#bio");
    assert.equal(routerPath("/fa/", "fa"), "/");
    assert.equal(routerPath("/fa", "fa"), "/");
    assert.equal(routerPath("/fa?box=meetings", "fa"), "/?box=meetings");
    assert.equal(routerPath("/fa#top", "fa"), "/#top");
  });

  it("does not strip partial segment matches like /faq-contact/ on /fa/", () => {
    assert.equal(routerPath("/faq-contact/", "fa"), "/faq-contact/");
    assert.equal(routerPath("/artasound/", "ar"), "/artasound/");
  });

  it("strips same-origin URLs and leaves external, protocol-relative, or empty values intact", () => {
    assert.equal(
      routerPath("https://artaquest.com/fa/meet/42?open=1", "fa", "https://artaquest.com"),
      "/meet/42?open=1",
    );
    assert.equal(
      routerPath("https://artaquest.com/meet/42", "en", "https://artaquest.com"),
      "/meet/42",
    );
    assert.equal(
      routerPath("https://external.example/fa/meet/42", "fa", "https://artaquest.com"),
      "https://external.example/fa/meet/42",
    );
    assert.equal(routerPath("//external.example/fa/x", "fa"), "//external.example/fa/x");
    assert.equal(routerPath("", "fa"), "");
  });

  it("does not strip locale segments when active language is English", () => {
    assert.equal(routerPath("/fa/meet/123", "en"), "/fa/meet/123");
    assert.equal(routerPath("/ar/u/alice/", "en-US"), "/ar/u/alice/");
  });
});

describe("React Router double-prefix source guard (#525)", () => {
  it("never passes localePath() into <Link to>, <Card as={Link} to>, nav(), or navigate()", () => {
    const srcRoot = fileURLToPath(new URL("..", import.meta.url));
    const files = walkTsx(srcRoot);
    assert.ok(files.length > 20, "expected to scan artaquest-web/src/**/*.tsx");

    const badPatterns: [string, RegExp][] = [
      ["<Link to={localePath(...)}>", /<Link\b[^>]*\bto=\{localePath\(/],
      ["as={Link} to={localePath(...)}", /as=\{Link\}[^>]*\bto=\{localePath\(/],
      ["nav(localePath(...)) / navigate(localePath(...))", /\b(?:nav|navigate)\(\s*localePath\(/],
    ];

    const hits: string[] = [];
    for (const file of files) {
      const content = readFileSync(file, "utf8");
      for (const [label, re] of badPatterns) {
        if (re.test(content)) {
          hits.push(`${file.slice(srcRoot.length)}: ${label}`);
        }
      }
    }
    assert.deepEqual(hits, [], `Found double-prefixed React Router calls:\n${hits.join("\n")}`);
  });
});
