/**
 * Normalize an internal route path for React Router (`<Link to>` / `useNavigate()`).
 *
 * `App.tsx` mounts `<BrowserRouter basename={langBasename()}>`, which already prepends
 * `/${lang}` on non-English routes. Passing `localePath(p)` — or a server-supplied URL that
 * already carries a `/${lang}/` prefix — into `<Link to>` or `useNavigate()` double-prefixes
 * the route (`/fa/fa/...`), breaking client-side route matching and open-in-new-tab (#525).
 *
 * `routerPath(href, currentLang?, origin?)` strips a same-origin prefix and a leading
 * `/${lang}` segment when it matches the active non-English locale, returning an unprefixed
 * path (`pathname + search + hash`) safe for `<Link to>` and `useNavigate()`.
 */
export function routerPath(href: string, currentLang?: string, origin?: string): string {
  if (!href) return href;
  let rest = href;
  const activeOrigin =
    origin ?? (typeof window !== "undefined" ? window.location.origin : "");
  if (/^https?:\/\//i.test(href)) {
    try {
      const u = new URL(href);
      if (activeOrigin && u.origin !== activeOrigin) return href;
      rest = u.pathname + u.search + u.hash;
    } catch {
      return href;
    }
  } else if (!href.startsWith("/") || href.startsWith("//")) {
    return href;
  }

  const rawLang =
    currentLang ??
    (typeof window !== "undefined"
      ? (window as unknown as { AQ_I18N?: { current?: string } }).AQ_I18N?.current ||
        (typeof document !== "undefined" ? document.documentElement.lang : "") ||
        "en"
      : "en");
  const cur = rawLang.toLowerCase().split("-")[0];
  if (!cur || cur === "en") return rest;

  const prefix = `/${cur}`;
  const lower = rest.toLowerCase();
  if (lower === prefix) return "/";
  if (
    lower.startsWith(`${prefix}/`) ||
    lower.startsWith(`${prefix}?`) ||
    lower.startsWith(`${prefix}#`)
  ) {
    const stripped = rest.slice(prefix.length);
    return stripped.startsWith("/") ? stripped : `/${stripped}`;
  }
  return rest;
}
