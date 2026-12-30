/**
 * Pure request/error helpers for `lib/api.ts` (#526).
 *
 * Kept free of browser/offline-fetch imports so `node --test src/lib/api-helpers.test.ts`
 * exercises the exact query-string builder and JSON error payload parser used in production.
 */

export type QueryParams = Record<string, string | number | boolean | null | undefined>;

/**
 * Serialize optional query parameters into `""` or `"?k=v&..."`.
 * Drops `undefined` and `null` entries so optional caller fields never turn into
 * literal `?cursor=undefined` and empty objects (`{}`) never emit a trailing `"?"`.
 */
export function buildQueryString(params?: QueryParams): string {
  if (!params) return "";
  const entries: [string, string][] = [];
  for (const [k, v] of Object.entries(params)) {
    if (v === undefined || v === null) continue;
    entries.push([k, String(v)]);
  }
  if (!entries.length) return "";
  return "?" + new URLSearchParams(entries).toString();
}

export type ParsedApiError = {
  message?: string;
  code: string;
  data: Record<string, unknown>;
};

/**
 * Extract `{ message, code, data }` from a failed API JSON body.
 * Prefers our machine-readable `error` code (`Rest::err`) and falls back to WP core's `code`
 * (e.g. `rest_cookie_invalid_nonce`, `rest_no_route`). Safely handles non-object payloads.
 */
export function parseApiErrorBody(j: unknown): ParsedApiError {
  const data =
    j && typeof j === "object" && !Array.isArray(j)
      ? (j as Record<string, unknown>)
      : {};
  const errCode = typeof data.error === "string" && data.error ? data.error : "";
  const wpCode = typeof data.code === "string" && data.code ? data.code : "";
  const message = typeof data.message === "string" && data.message ? data.message : undefined;
  return {
    message,
    code: errCode || wpCode,
    data,
  };
}
