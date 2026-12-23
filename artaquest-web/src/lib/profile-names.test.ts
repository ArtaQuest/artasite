import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";
import {
  PROFILE_NAME_MAX,
  RTL_LANGS,
  isRtlLang,
  profileNameDir,
  profileNamesPatch,
  resolveProfileName,
} from "./profile-names.ts";
import { apply, collect, skipEl, skipTitle } from "./i18n.ts";

// Minimal DOM tree stub to exercise the real i18n.ts collect()/apply()/skipEl() walkers in Node.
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

describe("Profile LTR/RTL name resolution (#338, #343)", () => {
  it("matches the exact 10-language I18n::RTL set and handles BCP-47 tags", () => {
    assert.deepEqual([...RTL_LANGS], ["ar", "he", "fa", "ur", "ps", "sd", "ckb", "dv", "ug", "yi"]);
    for (const rtl of ["ar", "he", "fa", "ur", "ps", "sd", "ckb", "dv", "ug", "yi", "fa-IR", "ar_EG", "HE"]) {
      assert.equal(isRtlLang(rtl), true, `expected RTL: ${rtl}`);
    }
    for (const ltr of ["en", "fr", "es", "de", "tr", "zh", "zh-CN", "ja", "ru", "", null, undefined]) {
      assert.equal(isRtlLang(ltr), false, `expected LTR: ${String(ltr)}`);
    }
  });

  it("shows the identical LTR name on every LTR language and identical RTL name on every RTL language", () => {
    const profile = {
      nameLtr: "Arash Ashrafnejad",
      nameRtl: "آرش اشرف‌نژاد",
      fullName: "Arash A.",
      name: "Arash",
      slug: "artaceo",
    };
    for (const lang of ["en", "fr", "es", "de", "tr", "zh", "ja", "pt-BR"]) {
      assert.equal(resolveProfileName(profile, lang), "Arash Ashrafnejad", `LTR lang ${lang}`);
      assert.equal(profileNameDir(profile, lang), "ltr", `LTR dir ${lang}`);
    }
    for (const lang of [...RTL_LANGS, "fa-IR", "ar_SA"]) {
      assert.equal(resolveProfileName(profile, lang), "آرش اشرف‌نژاد", `RTL lang ${lang}`);
      assert.equal(profileNameDir(profile, lang), "rtl", `RTL dir ${lang}`);
    }
  });

  it("falls back to LTR name unchanged on RTL languages when RTL name is empty", () => {
    const owner = {
      name_ltr: "Arash Ashrafnejad",
      name_rtl: "",
      name: "Arash",
      slug: "artaceo",
    };
    for (const lang of ["en", "fr", "es", "fa", "ar", "he", "ur"]) {
      assert.equal(resolveProfileName(owner, lang), "Arash Ashrafnejad", `lang ${lang}`);
      assert.equal(profileNameDir(owner, lang), "ltr", `dir ${lang}`);
    }
  });

  it("falls back through legacy fullName -> name -> slug -> fallback when nameLtr is unset", () => {
    assert.equal(resolveProfileName({ fullName: "Ada Lovelace", name: "Ada", slug: "ada" }, "fr"), "Ada Lovelace");
    assert.equal(resolveProfileName({ fullName: "", name: "Ada Display", slug: "ada" }, "fr"), "Ada Display");
    assert.equal(resolveProfileName({ name: "", slug: "ada-lovelace" }, "fa"), "ada-lovelace");
    assert.equal(resolveProfileName({}, "en", "Member"), "Member");
    assert.equal(PROFILE_NAME_MAX, 80);
  });

  it("tracks LTR and RTL name edits independently in profileNamesPatch (#345)", () => {
    // Unchanged (including surrounding whitespace) -> neither field is dirty or sent.
    assert.deepEqual(profileNamesPatch("  Arash Ashrafnejad  ", "  ", "Arash Ashrafnejad", ""), {
      ltrDirty: false,
      rtlDirty: false,
      namesDirty: false,
      nameLtr: undefined,
      nameRtl: undefined,
    });

    // Editing only RTL leaves nameLtr undefined so the fallback LTR value is not persisted into aq_name_ltr.
    assert.deepEqual(profileNamesPatch("Arash Ashrafnejad", "  آرش اشرف‌نژاد  ", "Arash Ashrafnejad", ""), {
      ltrDirty: false,
      rtlDirty: true,
      namesDirty: true,
      nameLtr: undefined,
      nameRtl: "آرش اشرف‌نژاد",
    });

    // Clearing only RTL sends empty string for RTL and omits LTR.
    assert.deepEqual(profileNamesPatch("Arash Ashrafnejad", "   ", "Arash Ashrafnejad", "آرش اشرف‌نژاد"), {
      ltrDirty: false,
      rtlDirty: true,
      namesDirty: true,
      nameLtr: undefined,
      nameRtl: "",
    });

    // Editing only LTR omits RTL.
    assert.deepEqual(profileNamesPatch("  Ada Lovelace ", "آدا", "Ada", "آدا"), {
      ltrDirty: true,
      rtlDirty: false,
      namesDirty: true,
      nameLtr: "Ada Lovelace",
      nameRtl: undefined,
    });

    // Clearing only LTR sends empty string for LTR and omits RTL.
    assert.deepEqual(profileNamesPatch("", "آدا", "Ada", "آدا"), {
      ltrDirty: true,
      rtlDirty: false,
      namesDirty: true,
      nameLtr: "",
      nameRtl: undefined,
    });

    // Editing both sends both trimmed values.
    assert.deepEqual(profileNamesPatch(" Ada Byron ", " آدا بایرون ", "Ada", ""), {
      ltrDirty: true,
      rtlDirty: true,
      namesDirty: true,
      nameLtr: "Ada Byron",
      nameRtl: "آدا بایرون",
    });
  });

  it("skips translation for text, title, aria-label, and alt marked with data-ay-skip='1'", () => {
    const doc = makeDoc();
    const nameSpan = makeEl(doc, "span", { "data-ay-skip": "1" }, ["Arash Ashrafnejad"]);
    const avatarLink = makeEl(
      doc,
      "a",
      { "data-ay-skip": "1", "aria-label": "Arash Ashrafnejad", title: "Arash Ashrafnejad" },
      [makeEl(doc, "img", { alt: "Arash Ashrafnejad" })],
    );
    const followBtn = makeEl(doc, "button", { title: "Follow" }, ["Follow"]);
    const root = makeEl(doc, "div", {}, [nameSpan, avatarLink, followBtn]);

    assert.equal(skipEl(nameSpan as unknown as Element), true);
    assert.equal(skipEl(avatarLink as unknown as Element), true);
    assert.equal(skipEl(avatarLink.children[0] as unknown as Element), true);
    assert.equal(skipEl(followBtn as unknown as Element), false);

    const collected = new Set<string>();
    collect(root as unknown as Node, collected);
    assert.equal(collected.has("Follow"), true, "translatable UI text should be collected");
    assert.equal(collected.has("Arash Ashrafnejad"), false, "data-ay-skip name must never be collected from text or attributes");

    const dict = new Map<string, string>([
      ["Follow", "Suivre"],
      ["Arash Ashrafnejad", "Arach Achrafnejad"],
    ]);
    apply(root as unknown as Node, dict, (s) => s);

    assert.equal((followBtn.children[0] as MockText).nodeValue, "Suivre");
    assert.equal(followBtn.getAttribute("title"), "Suivre");
    assert.equal((nameSpan.children[0] as MockText).nodeValue, "Arash Ashrafnejad");
    assert.equal(avatarLink.getAttribute("aria-label"), "Arash Ashrafnejad");
    assert.equal(avatarLink.getAttribute("title"), "Arash Ashrafnejad");
    assert.equal((avatarLink.children[0] as MockEl).getAttribute("alt"), "Arash Ashrafnejad");
  });

  it("honours data-ay-skip-title='1' so profile <title> is never machine-translated", () => {
    const origDoc = globalThis.document;
    try {
      let attr: string | null = "1";
      (globalThis as unknown as { document: unknown }).document = {
        documentElement: { getAttribute: (k: string) => (k === "data-ay-skip-title" ? attr : null) },
        querySelector: () => null,
      };
      assert.equal(skipTitle(), true);
      attr = null;
      assert.equal(skipTitle(), false);
    } finally {
      (globalThis as unknown as { document: unknown }).document = origDoc;
    }
  });

  it("wires Profile.tsx, Account.tsx, About.tsx, CommentThread.tsx, FollowFeed.tsx, Feed.tsx, nbview.tsx, NotebookPage.tsx, Rankings.tsx, CourseDetail.tsx, RailCards.tsx, and i18n.ts", () => {
    const profileSrc = readFileSync(new URL("../pages/Profile.tsx", import.meta.url), "utf8");
    assert.equal(profileSrc.includes("resolveProfileName"), true);
    assert.equal(profileSrc.includes("profileNameDir"), true);
    assert.equal(profileSrc.includes('data-ay-skip="1"'), true);
    assert.equal(profileSrc.includes("data-ay-skip-title"), true);
    assert.match(profileSrc, /<h1[\s\S]{0,260}data-ay-skip="1"[\s\S]{0,60}\{displayName\}/);
    // Ensure PR #337 ad button remains intact alongside #338/#343.
    assert.equal(profileSrc.includes("resolveProfileAd"), true);

    const accountSrc = readFileSync(new URL("../pages/Account.tsx", import.meta.url), "utf8");
    assert.equal(accountSrc.includes("PROFILE_NAME_MAX"), true);
    assert.equal(accountSrc.includes("nameLtr"), true);
    assert.equal(accountSrc.includes("nameRtl"), true);
    // #345: independent LTR/RTL dirty tracking via profileNamesPatch().
    assert.equal(accountSrc.includes("profileNamesPatch(nameLtr, nameRtl, savedNameLtr, savedNameRtl)"), true);
    assert.equal(accountSrc.includes("namePatch.nameLtr"), true);
    assert.equal(accountSrc.includes("namePatch.nameRtl"), true);
    assert.equal(accountSrc.includes("namesDirty ? nameLtr.trim()"), false);

    const aboutSrc = readFileSync(new URL("../pages/About.tsx", import.meta.url), "utf8");
    assert.match(aboutSrc, /<h1\s+data-ay-skip="1"/);
    assert.equal(aboutSrc.includes("profileNameDir"), true);
    assert.match(aboutSrc, /data-ay-skip="1"[^>]*>\{byline\.name\}/);

    const commentSrc = readFileSync(new URL("../components/discussion/CommentThread.tsx", import.meta.url), "utf8");
    assert.equal(commentSrc.includes("resolveProfileName"), true);
    assert.equal(commentSrc.includes('data-ay-skip="1"'), true);

    const followFeedSrc = readFileSync(new URL("../components/FollowFeed.tsx", import.meta.url), "utf8");
    assert.equal(followFeedSrc.includes("resolveProfileName"), true);
    assert.equal(followFeedSrc.includes('data-ay-skip="1"'), true);

    const feedSrc = readFileSync(new URL("../pages/Feed.tsx", import.meta.url), "utf8");
    assert.equal(feedSrc.includes("resolveProfileName"), true);
    assert.equal(feedSrc.includes("profileNameDir"), true);
    assert.equal(feedSrc.includes("authorName"), true);
    assert.equal(feedSrc.includes("repostAuthorName"), true);
    assert.equal(feedSrc.includes("PostCornerMenu"), true);
    assert.equal(feedSrc.includes("HiddenPostBanner"), true);

    const nbviewSrc = readFileSync(new URL("../components/nbview.tsx", import.meta.url), "utf8");
    assert.equal(nbviewSrc.includes("resolveProfileName"), true);
    assert.equal(nbviewSrc.includes("profileNameDir"), true);

    const nbPageSrc = readFileSync(new URL("../pages/NotebookPage.tsx", import.meta.url), "utf8");
    assert.equal(nbPageSrc.includes("resolveProfileName"), true);
    assert.equal(nbPageSrc.includes("profileNameDir"), true);

    const rankingsSrc = readFileSync(new URL("../pages/Rankings.tsx", import.meta.url), "utf8");
    assert.equal(rankingsSrc.includes("resolveProfileName"), true);
    assert.equal(rankingsSrc.includes("profileNameDir"), true);

    const courseDetailSrc = readFileSync(new URL("../pages/CourseDetail.tsx", import.meta.url), "utf8");
    assert.equal(courseDetailSrc.includes("resolveProfileName"), true);
    assert.equal(courseDetailSrc.includes("profileNameDir"), true);
    assert.equal(courseDetailSrc.includes('data-ay-skip="1"'), true);

    const railSrc = readFileSync(new URL("../components/RailCards.tsx", import.meta.url), "utf8");
    assert.equal(railSrc.includes("resolveProfileName"), true);
    assert.equal(railSrc.includes("profileNameDir"), true);

    const i18nSrc = readFileSync(new URL("./i18n.ts", import.meta.url), "utf8");
    assert.match(i18nSrc, /if\s*\(\s*!skipEl\(\s*m\.target as Element\s*\)\s*\)\s*swapAttrs/);
  });
});
