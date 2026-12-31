import assert from "node:assert/strict";
import { afterEach, describe, it } from "node:test";
import {
  langBasename,
  localePath,
  normalizeLocaleCode,
  routerPath,
  stripLang,
  uiLang,
  uiLocale,
} from "./locale-routing.ts";

type MockWindow = {
  location: { pathname: string; origin: string };
  AQ_I18N?: { current?: string; langs?: Array<{ code: string }> };
};

type MockDocument = {
  documentElement: { lang: string };
};

const g = globalThis as typeof globalThis & {
  window?: MockWindow;
  document?: MockDocument;
};

const origWindow = g.window;
const origDocument = g.document;

function setEnv(opts: {
  pathname?: string;
  origin?: string;
  current?: string;
  langs?: string[];
  htmlLang?: string;
}) {
  g.window = {
    location: {
      pathname: opts.pathname ?? "/",
      origin: opts.origin ?? "https://artaquest.com",
    },
    ...(opts.current !== undefined || opts.langs !== undefined
      ? {
          AQ_I18N: {
            ...(opts.current !== undefined ? { current: opts.current } : {}),
            ...(opts.langs !== undefined
              ? { langs: opts.langs.map((code) => ({ code })) }
              : {}),
          },
        }
      : {}),
  };
  g.document = {
    documentElement: {
      lang: opts.htmlLang ?? "en-US",
    },
  };
}

afterEach(() => {
  if (origWindow === undefined) delete g.window;
  else g.window = origWindow;
  if (origDocument === undefined) delete g.document;
  else g.document = origDocument;
});

describe("Hyphenated locale routing & formatting (#616)", () => {
  it("normalizeLocaleCode preserves registered hyphenated locales and normalizes English variants", () => {
    assert.equal(normalizeLocaleCode("zh-tw", true), "zh-tw");
    assert.equal(normalizeLocaleCode("ZH-TW", true), "zh-tw");
    assert.equal(normalizeLocaleCode("mni-mtei", true), "mni-mtei");
    assert.equal(normalizeLocaleCode("Mni_Mtei", true), "mni-mtei");
    assert.equal(normalizeLocaleCode("fa", true), "fa");
    assert.equal(normalizeLocaleCode("bho", true), "bho");
    assert.equal(normalizeLocaleCode("en", true), "en");
    assert.equal(normalizeLocaleCode("en-US", false), "en");
    assert.equal(normalizeLocaleCode("en-GB", false), "en");
    assert.equal(normalizeLocaleCode("zh-TW", false), "zh-tw");
    assert.equal(normalizeLocaleCode("mni-Mtei", false), "mni-mtei");
    assert.equal(normalizeLocaleCode("fr-FR", false), "fr");
    assert.equal(normalizeLocaleCode("pt-BR", false, ["en", "pt", "pt-br"]), "pt-br");
    assert.equal(normalizeLocaleCode("fr-CA", false, ["en", "fr"]), "fr");
  });

  it("langBasename returns full hyphenated basename for zh-tw and mni-mtei", () => {
    setEnv({ pathname: "/zh-tw/about/", current: "zh-tw" });
    assert.equal(langBasename(), "/zh-tw");

    setEnv({ pathname: "/mni-mtei/about/", current: "mni-mtei" });
    assert.equal(langBasename(), "/mni-mtei");

    setEnv({ pathname: "/ZH-TW/about/", current: "zh-tw" });
    assert.equal(langBasename(), "/zh-tw");

    setEnv({ pathname: "/fa/about/", current: "fa" });
    assert.equal(langBasename(), "/fa");

    setEnv({ pathname: "/about/", current: "en" });
    assert.equal(langBasename(), undefined);

    setEnv({ pathname: "/en-us/about/", htmlLang: "en-US" });
    assert.equal(langBasename(), undefined);

    setEnv({ pathname: "/zh-tw/about/", htmlLang: "zh-TW" });
    assert.equal(langBasename(), "/zh-tw");
  });

  it("stripLang strips full hyphenated prefixes without truncating", () => {
    setEnv({ pathname: "/zh-tw/about/", current: "zh-tw" });
    assert.equal(stripLang("/zh-tw/about/"), "/about/");
    assert.equal(stripLang("/zh-tw"), "/");
    assert.equal(stripLang("/zh-tw/"), "/");
    assert.equal(stripLang("/about/"), "/about/");

    setEnv({ pathname: "/mni-mtei/about/", current: "mni-mtei" });
    assert.equal(stripLang("/mni-mtei/about/"), "/about/");
    assert.equal(stripLang("/mni-mtei"), "/");
    assert.equal(stripLang("/mni/about/"), "/mni/about/");
  });

  it("localePath prefixes with full hyphenated locale and stays idempotent", () => {
    setEnv({ current: "zh-tw" });
    assert.equal(localePath("/about"), "/zh-tw/about");
    assert.equal(localePath("/zh-tw/about"), "/zh-tw/about");
    assert.equal(localePath("/zh-tw"), "/zh-tw");
    assert.equal(localePath("/zh-tw/"), "/zh-tw/");
    assert.equal(localePath("/zh-tw?tab=1"), "/zh-tw?tab=1");
    assert.equal(localePath("/zh-tw#top"), "/zh-tw#top");
    assert.equal(localePath("/zh-tw-extra/about"), "/zh-tw/zh-tw-extra/about");
    assert.equal(localePath("https://artaquest.com/about"), "https://artaquest.com/zh-tw/about");
    assert.equal(localePath("https://artaquest.com/zh-tw/about"), "https://artaquest.com/zh-tw/about");
    assert.equal(localePath("https://example.com/about"), "https://example.com/about");
    assert.equal(localePath("//cdn.example.com/a.js"), "//cdn.example.com/a.js");

    setEnv({ current: "mni-mtei" });
    assert.equal(localePath("/about"), "/mni-mtei/about");
    assert.equal(localePath("/mni-mtei/about"), "/mni-mtei/about");
    assert.equal(localePath("/mni-mtei?x=1"), "/mni-mtei?x=1");

    setEnv({ current: "en" });
    assert.equal(localePath("/about"), "/about");
  });

  it("routerPath strips hyphenated locale prefixes and preserves query/hash and external URLs", () => {
    setEnv({ current: "zh-tw" });
    assert.equal(routerPath("/zh-tw/about"), "/about");
    assert.equal(routerPath("/zh-tw/about/"), "/about/");
    assert.equal(routerPath("/zh-tw"), "/");
    assert.equal(routerPath("/zh-tw/"), "/");
    assert.equal(routerPath("/zh-tw?box=meetings"), "/?box=meetings");
    assert.equal(routerPath("/zh-tw#top"), "/#top");
    assert.equal(routerPath("/about"), "/about");
    assert.equal(routerPath("/zh/about"), "/zh/about");
    assert.equal(routerPath("https://artaquest.com/zh-tw/meet/123"), "/meet/123");
    assert.equal(routerPath("https://example.com/zh-tw/foo"), "https://example.com/zh-tw/foo");

    setEnv({ current: "mni-mtei" });
    assert.equal(routerPath("/mni-mtei/about"), "/about");
    assert.equal(routerPath("/mni-mtei/"), "/");
    assert.equal(routerPath("/mni-mtei"), "/");
    assert.equal(routerPath("/mni-mtei?q=1"), "/?q=1");
    assert.equal(routerPath("https://artaquest.com/mni-mtei/u/artafather/"), "/u/artafather/");
  });

  it("uiLang and uiLocale preserve hyphenated locales and produce valid Intl locales", () => {
    setEnv({ current: "zh-tw" });
    assert.equal(uiLang(), "zh-tw");
    assert.equal(uiLocale(), "zh-tw-u-ca-gregory-nu-latn");
    assert.doesNotThrow(() => new Intl.DateTimeFormat(uiLocale()).format(new Date("2026-08-14T00:00:00Z")));

    setEnv({ current: "mni-mtei" });
    assert.equal(uiLang(), "mni-mtei");
    assert.equal(uiLocale(), "mni-mtei-u-ca-gregory-nu-latn");
    assert.doesNotThrow(() => new Intl.DateTimeFormat(uiLocale()).format(new Date("2026-08-14T00:00:00Z")));

    setEnv({ current: "fa" });
    assert.equal(uiLang(), "fa");
    assert.equal(uiLocale(), "fa-u-ca-gregory-nu-latn");

    setEnv({ current: "en" });
    assert.equal(uiLang(), "en");
    assert.equal(uiLocale(), "en");

    setEnv({ htmlLang: "en-US" });
    assert.equal(uiLang(), "en");
    assert.equal(uiLocale(), "en");
  });
});
