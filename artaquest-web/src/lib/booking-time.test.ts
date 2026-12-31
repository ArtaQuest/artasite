import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { uiLang, uiLocale } from "./ui-locale.ts";
import {
  dayHeading,
  dayHeadingLong,
  fmt,
  monthLabel,
  weekdayNames,
  zoneName,
} from "./booking-time.ts";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const srcRoot = path.resolve(__dirname, "..");

function withDomLocale(opts: { aqLang?: string; docLang?: string }, fn: () => void): void {
  const g = globalThis as Record<string, unknown>;
  const hadWindow = "window" in g;
  const hadDocument = "document" in g;
  const prevWindow = g.window;
  const prevDocument = g.document;
  try {
    g.window = opts.aqLang !== undefined ? { AQ_I18N: { current: opts.aqLang } } : {};
    g.document = { documentElement: { lang: opts.docLang ?? "" } };
    fn();
  } finally {
    if (hadWindow) g.window = prevWindow;
    else delete g.window;
    if (hadDocument) g.document = prevDocument;
    else delete g.document;
  }
}

test("uiLang and uiLocale resolve active site language with Gregorian calendar and Latin digits (#619)", () => {
  assert.equal(uiLang(), "en");
  assert.equal(uiLocale(), "en");

  withDomLocale({ aqLang: "fa" }, () => {
    assert.equal(uiLang(), "fa");
    assert.equal(uiLocale(), "fa-u-ca-gregory-nu-latn");
  });

  withDomLocale({ aqLang: "ar-SA" }, () => {
    assert.equal(uiLang(), "ar");
    assert.equal(uiLocale(), "ar-u-ca-gregory-nu-latn");
  });

  withDomLocale({ docLang: "tr-TR" }, () => {
    assert.equal(uiLang(), "tr");
    assert.equal(uiLocale(), "tr-u-ca-gregory-nu-latn");
  });

  withDomLocale({ aqLang: "en-US" }, () => {
    assert.equal(uiLang(), "en");
    assert.equal(uiLocale(), "en");
  });
});

test("booking-time formatters localize to Persian Gregorian + Latin digits when site lang is fa (#619)", () => {
  const ts = Math.round(Date.UTC(2026, 7, 14, 12, 0, 0) / 1000); // 2026-08-14 12:00 UTC

  withDomLocale({ aqLang: "fa" }, () => {
    const faLocale = "fa-u-ca-gregory-nu-latn";

    // Month label uses Persian Gregorian month and Western digits (never Jalali or Persian digits).
    const m = monthLabel("2026-08");
    const expectedMonth = new Intl.DateTimeFormat(faLocale, {
      month: "long",
      year: "numeric",
      timeZone: "UTC",
    }).format(new Date(Date.UTC(2026, 7, 1, 12)));
    assert.equal(m, expectedMonth);
    assert.doesNotMatch(m, /August/i, "must not fall back to English month on /fa/");
    assert.doesNotMatch(m, /[۰-۹]/, "must keep Western digits (nu-latn), not Persian digits");
    assert.match(m, /2026/, "must use Gregorian year 2026 (ca-gregory), not Jalali 1405");

    // Day headings and fmt() match fa-u-ca-gregory-nu-latn.
    const heading = dayHeading("2026-08-14", true);
    const expectedHeading = new Intl.DateTimeFormat(faLocale, {
      weekday: "short",
      day: "numeric",
      month: "short",
      year: "numeric",
      timeZone: "UTC",
    }).format(new Date(Date.UTC(2026, 7, 14, 12)));
    assert.equal(heading, expectedHeading);
    assert.doesNotMatch(heading, /[۰-۹]/);

    const headingLong = dayHeadingLong("2026-08-14");
    const expectedHeadingLong = new Intl.DateTimeFormat(faLocale, {
      weekday: "long",
      day: "numeric",
      month: "long",
      timeZone: "UTC",
    }).format(new Date(Date.UTC(2026, 7, 14, 12)));
    assert.equal(headingLong, expectedHeadingLong);

    // Weekday names are localized Monday-first.
    const days = weekdayNames();
    assert.equal(days.length, 7);
    const expectedMon = new Intl.DateTimeFormat(faLocale, {
      weekday: "short",
      timeZone: "UTC",
    }).format(new Date(Date.UTC(2024, 0, 1)));
    assert.equal(days[0], expectedMon);
    assert.notEqual(days[0], "Mon");

    // zoneName uses uiLocale().
    const expectedZone =
      new Intl.DateTimeFormat(faLocale, {
        timeZone: "UTC",
        hour: "2-digit",
        minute: "2-digit",
        timeZoneName: "short",
      })
        .formatToParts(new Date(ts * 1000))
        .find((p) => p.type === "timeZoneName")?.value || "";
    assert.equal(zoneName(ts, "UTC"), expectedZone);

    // Direct fmt() matches uiLocale().
    assert.equal(
      fmt(ts, { day: "numeric", month: "long", year: "numeric" }, "UTC"),
      new Intl.DateTimeFormat(faLocale, {
        day: "numeric",
        month: "long",
        year: "numeric",
        timeZone: "UTC",
      }).format(new Date(ts * 1000)),
    );
  });
});

test("booking-time formatters localize to Arabic Gregorian + Latin digits when site lang is ar (#619)", () => {
  withDomLocale({ aqLang: "ar" }, () => {
    const arLocale = "ar-u-ca-gregory-nu-latn";
    const m = monthLabel("2026-12");
    const expected = new Intl.DateTimeFormat(arLocale, {
      month: "long",
      year: "numeric",
      timeZone: "UTC",
    }).format(new Date(Date.UTC(2026, 11, 1, 12)));
    assert.equal(m, expected);
    assert.doesNotMatch(m, /[٠-٩]/, "must keep Western digits (nu-latn), not Arabic-Indic digits");
    assert.match(m, /2026/);
  });
});

test("booking, calendar, meet, and artacast formatters pass uiLocale() and never undefined (#619)", () => {
  const targets = [
    "lib/booking-time.ts",
    "pages/Book.tsx",
    "pages/Calendar.tsx",
    "pages/Meet.tsx",
    "pages/ArtaCast.tsx",
  ];

  for (const rel of targets) {
    const src = fs.readFileSync(path.join(srcRoot, rel), "utf8");
    assert.doesNotMatch(
      src,
      /Intl\.DateTimeFormat\(\s*undefined\b/,
      `${rel} must not pass undefined to Intl.DateTimeFormat`,
    );
    assert.doesNotMatch(
      src,
      /Intl\.RelativeTimeFormat\(\s*undefined\b/,
      `${rel} must not pass undefined to Intl.RelativeTimeFormat`,
    );
    assert.match(
      src,
      /Intl\.DateTimeFormat\(\s*(?:uiLocale\(\)|locale)\b/,
      `${rel} must pass uiLocale() to Intl.DateTimeFormat`,
    );
  }

  for (const rel of ["pages/Calendar.tsx", "pages/Meet.tsx"]) {
    const src = fs.readFileSync(path.join(srcRoot, rel), "utf8");
    assert.match(
      src,
      /Intl\.RelativeTimeFormat\(\s*uiLocale\(\)/,
      `${rel} must pass uiLocale() to Intl.RelativeTimeFormat`,
    );
  }

  const castSrc = fs.readFileSync(path.join(srcRoot, "pages/ArtaCast.tsx"), "utf8");
  assert.doesNotMatch(
    castSrc,
    /\["Mon",\s*"Tue",\s*"Wed"/,
    "ArtaCast.tsx DaysWords must use localized weekdayNames() instead of hardcoded English names",
  );

  const gridSrc = fs.readFileSync(path.join(srcRoot, "components/cast/grid.tsx"), "utf8");
  assert.match(gridSrc, /weekdayNames\(\)/, "WeekdayStrip should read localized weekdayNames()");
});
