/**
 * Active site language and date/time formatting locale (`uiLang`, `uiLocale`).
 *
 * Kept in a zero-dependency module (safe in both browser and Node unit tests) so pure
 * formatting helpers like `lib/booking-time.ts` can import `uiLocale` directly without
 * pulling in the browser-only WP/fetch adapter (`lib/wp.ts`, which re-exports both).
 */
export function uiLang(): string {
  if (typeof window === "undefined") return "en";
  const w = window as unknown as { AQ_I18N?: { current?: string } };
  const docLang = typeof document !== "undefined" ? document.documentElement?.lang : "";
  return (w.AQ_I18N?.current || docLang || "en").toLowerCase().split("-")[0];
}

/**
 * The locale to format DATES in — the SITE's language, not the browser's.
 *
 * Every date on the platform used `toLocaleDateString(undefined, …)`, which reads the BROWSER's
 * locale. A Persian reader on `/fa/` whose browser is en-US therefore saw "August 14, 2026" on an
 * otherwise Persian page. The page's language is the right answer, and it is the one thing
 * `undefined` can never be.
 *
 * TWO extensions are pinned, and both are load-bearing:
 *
 *  - `ca-gregory` — bare "fa" formats in the JALALI calendar: 14 August 2026 becomes ۲۳ مرداد ۱۴۰۵.
 *    For a DOI-bearing, citable record that is a change to the PUBLICATION DATE, not to its
 *    presentation, so it must never happen implicitly. A reader-facing Jalali option is a real
 *    feature, but it belongs behind an explicit preference, decided separately.
 *  - `nu-latn` — keeps Western digits. Numerals are a separate, uniform decision (the server still
 *    sends `digits: null`, leaving the localiser in lib/i18n.ts dormant); pinning them here means
 *    dates cannot drift into Persian digits while every other number on the page stays Latin.
 *
 * Net effect for Persian: "August 14, 2026" → "14 اوت 2026" — the language localises, the calendar
 * and the numerals do not.
 */
export function uiLocale(): string {
  const l = uiLang();
  return l === "en" ? "en" : `${l}-u-ca-gregory-nu-latn`;
}
