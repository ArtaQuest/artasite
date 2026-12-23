/**
 * Admin-only REST helper for hiding/unhiding a post from the main feed (issue #335).
 *
 * Mirrors `api.ts`'s `post()` nonce handling (single refresh-and-retry on
 * `rest_cookie_invalid_nonce`) against `POST /wp-json/aq/v1/posts/{id}/hide`.
 */
import { aqFetch } from "./offline/fetch";
import { ApiError, refreshNonce, restNonce, type FeedPostT } from "./api";
import { buildHidePayload, FEED_HIDE_ENDPOINT } from "./feed-hide";

const BASE = "/wp-json/aq/v1";

export type FeedPostWithHidden = FeedPostT & { hidden?: boolean };

export type PostHideResult = Partial<FeedPostWithHidden> & {
  ok: boolean;
  id: number;
  hidden: boolean;
};

export function isPostHidden(post: FeedPostT | null | undefined): boolean {
  return Boolean((post as FeedPostWithHidden | null | undefined)?.hidden);
}

export async function setPostHidden(id: number, hidden: boolean): Promise<PostHideResult> {
  const path = FEED_HIDE_ENDPOINT(id);
  const body = JSON.stringify(buildHidePayload(hidden));
  const attempt = (n: string) =>
    aqFetch(`${BASE}${path}`, {
      method: "POST",
      credentials: "include",
      headers: {
        "Content-Type": "application/json",
        ...(n ? { "X-WP-Nonce": n } : {}),
      },
      body,
    });

  let r = await attempt(restNonce());
  if (r.status === 403 && restNonce()) {
    const probe = (await r.clone().json().catch(() => null)) as { code?: string } | null;
    if (probe?.code === "rest_cookie_invalid_nonce") {
      const fresh = await refreshNonce();
      if (fresh) r = await attempt(fresh);
    }
  }
  const j = (await r.json().catch(() => ({}))) as { message?: string } & Partial<PostHideResult>;
  if (!r.ok) {
    throw new ApiError(path, r.status, j.message || "Couldn't update feed visibility.");
  }
  return {
    ...j,
    ok: Boolean(j.ok ?? true),
    id: typeof j.id === "number" ? j.id : id,
    hidden: Boolean(j.hidden),
  };
}
