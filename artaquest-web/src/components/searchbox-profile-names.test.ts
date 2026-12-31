import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";
import { profileNameDir, resolveProfileName } from "../lib/profile-names.ts";
import { apply, collect, skipEl } from "../lib/i18n.ts";

type MockNode = MockEl | MockText;
type MockText = {
  nodeType: 3;
  nodeValue: string;
  parentNode: MockEl | null;
  ownerDocument: MockDoc;
};
type MockEl = {
  nodeType: 1;
  tagName: string;
  attrs: Record<string, string>;
  children: MockNode[];
  parentNode: MockEl | null;
  ownerDocument: MockDoc;
  classList: { contains: (c: string) => boolean };
  getAttribute: (k: string) => string | null;
  setAttribute: (k: string, v: string) => void;
  querySelectorAll: (sel: string) => MockEl[];
};
type MockDoc = {
  createTreeWalker: (root: MockNode) => { nextNode: () => MockText | null };
};

function makeDoc(): MockDoc {
  return {
    createTreeWalker(root: MockNode) {
      const texts: MockText[] = [];
      const walk = (n: MockNode) => {
        if (n.nodeType === 3) {
          texts.push(n);
          return;
        }
        for (const c of n.children) walk(c);
      };
      walk(root);
      let idx = 0;
      return {
        nextNode() {
          return idx < texts.length ? texts[idx++] : null;
        },
      };
    },
  };
}

function makeEl(
  doc: MockDoc,
  tagName: string,
  attrs: Record<string, string> = {},
  children: Array<MockEl | string> = [],
): MockEl {
  const el: MockEl = {
    nodeType: 1,
    tagName: tagName.toUpperCase(),
    attrs: { ...attrs },
    children: [],
    parentNode: null,
    ownerDocument: doc,
    classList: { contains: () => false },
    getAttribute(k: string) {
      return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null;
    },
    setAttribute(k: string, v: string) {
      this.attrs[k] = v;
    },
    querySelectorAll() {
      const out: MockEl[] = [];
      const walk = (cur: MockEl) => {
        for (const c of cur.children) {
          if (c.nodeType === 1) {
            if (
              c.getAttribute("placeholder") !== null ||
              c.getAttribute("aria-label") !== null ||
              c.getAttribute("title") !== null ||
              c.getAttribute("alt") !== null
            ) {
              out.push(c);
            }
            walk(c);
          }
        }
      };
      walk(this);
      return out;
    },
  };
  for (const child of children) {
    if (typeof child === "string") {
      el.children.push({
        nodeType: 3,
        nodeValue: child,
        parentNode: el,
        ownerDocument: doc,
      });
    } else {
      child.parentNode = el;
      el.children.push(child);
    }
  }
  return el;
}

describe("SearchBox untranslated profile and author names (#618)", () => {
  it("resolves member and notebook author names with script-matched dir across LTR and RTL locales", () => {
    const member = {
      id: 7,
      name: "Arash",
      name_ltr: "Arash Ashrafnejad",
      name_rtl: "آرش اشرف‌نژاد",
      slug: "artaceo",
    };

    for (const lang of ["en", "fr", "de", "tr", "zh-tw"]) {
      assert.equal(resolveProfileName(member, lang), "Arash Ashrafnejad");
      assert.equal(profileNameDir(member, lang), "ltr");
    }
    for (const lang of ["fa", "ar", "he", "ur"]) {
      assert.equal(resolveProfileName(member, lang), "آرش اشرف‌نژاد");
      assert.equal(profileNameDir(member, lang), "rtl");
    }

    const ltrOnlyAuthor = {
      id: 8,
      name: "Ada",
      name_ltr: "Ada Lovelace",
      name_rtl: "",
      slug: "ada",
    };
    assert.equal(resolveProfileName(ltrOnlyAuthor, "fa"), "Ada Lovelace");
    assert.equal(profileNameDir(ltrOnlyAuthor, "fa"), "ltr");
  });

  it("keeps People names and Posts author names out of i18n collection while still translating kind labels", () => {
    const doc = makeDoc();
    const personAvatarWrap = makeEl(doc, "span", { "data-ay-skip": "1" }, [
      makeEl(doc, "img", { alt: "Arash Ashrafnejad" }),
    ]);
    const personNameEl = makeEl(doc, "span", { "data-ay-skip": "1", dir: "ltr" }, [
      "Arash Ashrafnejad",
    ]);
    const personHandleEl = makeEl(doc, "span", { "data-ay-skip": "1", dir: "ltr" }, [
      "@artaceo",
    ]);
    const personFollowersEl = makeEl(doc, "span", {}, ["42 followers"]);
    const personSubEl = makeEl(doc, "span", {}, [personHandleEl, " · ", personFollowersEl]);
    const postKindEl = makeEl(doc, "span", {}, ["Article"]);
    const postAuthorEl = makeEl(doc, "span", { "data-ay-skip": "1", dir: "rtl" }, [
      "آرش اشرف‌نژاد",
    ]);
    const postSubEl = makeEl(doc, "span", {}, [postKindEl, " · ", postAuthorEl]);
    const root = makeEl(doc, "ul", { role: "listbox" }, [personAvatarWrap, personNameEl, personSubEl, postSubEl]);

    assert.equal(skipEl(personAvatarWrap as unknown as Element), true);
    assert.equal(skipEl(personNameEl as unknown as Element), true);
    assert.equal(skipEl(personHandleEl as unknown as Element), true);
    assert.equal(skipEl(personFollowersEl as unknown as Element), false);
    assert.equal(skipEl(postAuthorEl as unknown as Element), true);
    assert.equal(skipEl(postKindEl as unknown as Element), false);

    const collected = new Set<string>();
    collect(root as unknown as Node, collected);
    assert.equal(collected.has("Article"), true, "notebook kind label should remain translatable");
    assert.equal(collected.has("42 followers"), true, "follower count should remain translatable");
    assert.equal(collected.has("Arash Ashrafnejad"), false, "People hit name must never be collected");
    assert.equal(collected.has("@artaceo"), false, "People hit @slug handle must never be collected");
    assert.equal(collected.has("آرش اشرف‌نژاد"), false, "Posts hit author name must never be collected");

    const dict = new Map<string, string>([
      ["Article", "مقاله"],
      ["42 followers", "42 دنبال‌کننده"],
      ["Arash Ashrafnejad", "TRANSLATED_NAME"],
      ["@artaceo", "TRANSLATED_HANDLE"],
      ["آرش اشرف‌نژاد", "TRANSLATED_AUTHOR"],
    ]);
    apply(root as unknown as Node, dict, (s) => s);

    assert.equal((postKindEl.children[0] as MockText).nodeValue, "مقاله");
    assert.equal((personFollowersEl.children[0] as MockText).nodeValue, "42 دنبال‌کننده");
    assert.equal((personNameEl.children[0] as MockText).nodeValue, "Arash Ashrafnejad");
    assert.equal((personHandleEl.children[0] as MockText).nodeValue, "@artaceo");
    assert.equal((personAvatarWrap.children[0] as MockEl).getAttribute("alt"), "Arash Ashrafnejad");
    assert.equal((postAuthorEl.children[0] as MockText).nodeValue, "آرش اشرف‌نژاد");
  });

  it("wires SearchBox.tsx and api.ts for resolveProfileName, dir, and data-ay-skip", () => {
    const src = readFileSync(new URL("./SearchBox.tsx", import.meta.url), "utf8");
    assert.match(src, /import\s*\{[^}]*\bresolveProfileName\b[^}]*\}\s*from\s*"\.\.\/lib\/profile-names"/);
    assert.match(src, /import\s*\{[^}]*\bprofileNameDir\b[^}]*\}\s*from\s*"\.\.\/lib\/profile-names"/);

    // People hits resolve profile name, wrap Avatar in data-ay-skip, and render dir + data-ay-skip.
    assert.equal(src.includes("resolveProfileName(h.person)"), true);
    assert.equal(src.includes("profileNameDir(h.person)"), true);
    assert.match(src, /<span\s+data-ay-skip="1"[^>]*>\s*<Avatar[^>]*name=\{personName\}/);
    assert.match(src, /<span\s+data-ay-skip="1"\s+dir=\{personDir\}>\{personName\}<\/span>/);
    assert.match(src, /<span\s+data-ay-skip="1"\s+dir="ltr">@\{h\.person\.slug\}<\/span>/);

    // Posts hits keep author structured, resolve profile name, and render dir + data-ay-skip.
    assert.equal(src.includes("author: nb.author"), true);
    assert.equal(src.includes("resolveProfileName(h.author)"), true);
    assert.equal(src.includes("profileNameDir(h.author)"), true);
    assert.match(src, /<span\s+data-ay-skip="1"\s+dir=\{authorDir\}>\{authorName\}<\/span>/);

    // Guard against regressions back to raw untranslated name fields.
    assert.equal(src.includes("title: m.name"), false);
    assert.equal(src.includes("h.person.name"), false);
    assert.equal(src.includes("nb.author.name"), false);

    // MemberCard and NotebookCard['author'] carry optional name_ltr / name_rtl.
    const apiSrc = readFileSync(new URL("../lib/api.ts", import.meta.url), "utf8");
    assert.match(apiSrc, /export type MemberCard = \{[^}]*name_ltr\?: string; name_rtl\?: string;/);
    assert.match(apiSrc, /author: \{ id: number; name: string; name_ltr\?: string; name_rtl\?: string;/);
  });
});
