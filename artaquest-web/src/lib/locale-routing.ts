/**
 * Locale-aware routing and formatting helpers shared by App.tsx, wp.ts, and auth.ts.
 *
 * Kept in a pure .ts module (no React/JSX/Vite dependencies) so `node --test` can execute
 * regression tests directly against the production implementation.
 *
 * Preserves registered hyphenated locale codes such as `zh-tw` and `mni-mtei` instead of
 * truncating at the first hyphen (issue #616).
 */

type I18nWindow = {
  AQ_I18N?: {
    current?: string;
    langs?: ReadonlyArray<{ code?: string }>;
  };
  location?: {
    pathname?: string;
    origin?: string;
  };
};

// Matches a leading locale path segment: 2-3 letters plus optional 2-4 letter region/script subtag
// (e.g. /fa, /bho, /zh-tw, /mni-mtei), mirroring AQ\I18n::strip_prefix() and lib/geo.ts.
const LOCALE_SEGMENT_RE = /^\/([a-z]{2,3}(?:-[a-z]{2,4})?)(?=\/|$|\?|#)(.*)$/i;

// Registered hyphenated locale codes that must survive `<html lang>` fallback even if AQ_I18N is absent.
const KNOWN_HYPHENATED_LOCALES = new Set(["zh-tw", "mni-mtei"]);

/**
 * Normalize a raw locale string into the site's canonical lowercase locale code.
 *
 * - `fromServer = true` (`window.AQ_I18N.current`): preserves the full server-registered code
 *   (e.g. `"zh-tw"`, `"mni-mtei"`, `"fa"`, `"bho"`), collapsing any `"en-*"` variant to `"en"`.
 * - `fromServer = false` (`document.documentElement.lang` fallback): preserves registered
 *   hyphenated locales (from `AQ_I18N.langs` or `KNOWN_HYPHENATED_LOCALES`), collapses `"en-*"`
 *   to `"en"`, and otherwise reduces browser-style region tags (e.g. `"fr-FR"` → `"fr"`) to the
 *   primary subtag.
 */
export function normalizeLocaleCode(
  raw: string | null | undefined,
  fromServer = true,
  knownLangs?: ReadonlyArray<string>,
): string {
  const norm = (raw || "").trim().toLowerCase().replace(/_/g, "-");
  if (!norm || norm === "en" || norm.startsWith("en-")) return "en";
  if (fromServer) return norm;
  if (knownLangs && knownLangs.length > 0) {
    const known = new Set(knownLangs.map((c) => c.trim().toLowerCase()));
    if (known.has(norm)) return norm;
    const base = norm.split("-")[0];
    if (base && known.has(base)) return base;
  }
  if (KNOWN_HYPHENATED_LOCALES.has(norm)) return norm;
  return norm.split("-")[0] || "en";
}

/** Active UI language code from `window.AQ_I18N.current`, falling back to `<html lang>` then `"en"`. */
export function uiLang(): string {
  const w = typeof window !== "undefined" ? (window as unknown as I18nWindow) : undefined;
  const serverLang = w?.AQ_I18N?.current;
  if (serverLang && serverLang.trim()) {
    return normalizeLocaleCode(serverLang, true);
  }
  const htmlLang = typeof document !== "undefined" ? document.documentElement?.lang : undefined;
  const known = w?.AQ_I18N?.langs
    ?.map((l) => l.code)
    .filter((c): c is string => typeof c === "string" && c.length > 0);
  return normalizeLocaleCode(htmlLang, false, known);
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

/**
 * Derive `<BrowserRouter basename>` from the first path segment when it equals the active
 * non-English language (e.g. `"/zh-tw"`, `"/mni-mtei"`, `"/fa"`), or `undefined` otherwise.
 */
export function langBasename(): string | undefined {
  if (typeof window === "undefined") return undefined;
  const seg = ((window.location?.pathname || "").split("/")[1] || "").toLowerCase();
  const lang = uiLang();
  return seg && lang !== "en" && seg === lang ? "/" + seg : undefined;
}

/**
 * Strip the active non-English language path prefix (`/fa`, `/zh-tw`, `/mni-mtei`, …) so
 * `navigate()` — which re-adds `<BrowserRouter basename>` — targets the right route.
 */
export function stripLang(pathname: string): string {
  const seg = (pathname.split("/")[1] || "").toLowerCase();
  const lang = uiLang();
  return seg && lang !== "en" && seg === lang ? "/" + pathname.split("/").slice(2).join("/") : pathname;
}

/** Prefix an internal link with the visitor's current language (English un-prefixed). */
export function localePath(href: string): string {
  if (typeof window === "undefined" || !href) return href;
  let origin = "";
  let rest = href;
  if (/^https?:\/\//i.test(href)) {
    try {
      const u = new URL(href);
      if (u.origin !== window.location.origin) return href;
      origin = u.origin;
      rest = u.pathname + u.search + u.hash;
    } catch {
      return href;
    }
  } else if (!href.startsWith("/") || href.startsWith("//")) {
    return href;
  }
  const serverLang = (window as unknown as I18nWindow).AQ_I18N?.current;
  const cur = normalizeLocaleCode(serverLang, true);
  if (!cur || cur === "en") return href;
  const m = rest.match(LOCALE_SEGMENT_RE);
  if (m && m[1].toLowerCase() === cur) return href;
  return origin + "/" + cur + rest;
}

/**
 * Strip the active locale prefix (or same-origin locale URL) for React Router
 * `<Link to>` / `useNavigate()`, which already apply `<BrowserRouter basename>`.
 */
export function routerPath(href: string): string {
  if (!href) return href;
  let rest = href;
  if (/^https?:\/\//i.test(href)) {
    if (typeof window === "undefined") return href;
    try {
      const u = new URL(href);
      if (u.origin !== window.location.origin) return href;
      rest = u.pathname + u.search + u.hash;
    } catch {
      return href;
    }
  } else if (!rest.startsWith("/") || rest.startsWith("//")) {
    return href;
  }
  const serverLang =
    typeof window !== "undefined"
      ? (window as unknown as I18nWindow).AQ_I18N?.current
      : undefined;
  const cur = serverLang ? normalizeLocaleCode(serverLang, true) : "";
  if (cur && cur !== "en") {
    const m = rest.match(LOCALE_SEGMENT_RE);
    if (m && m[1].toLowerCase() === cur) {
      const tail = m[2] || "/";
      return tail.startsWith("/") ? tail : "/" + tail;
    }
  }
  return rest;
}
