/**
 * The Feed (social-feed pivot, 2026-07-13) — the whole platform's front surface.
 *
 * ArtaQuest reads like X: one fast, calm timeline of recent posts, newest first — except every
 * post carries work anyone can run again: a public Kaggle notebook that has been run, whose
 * reproducibility checklist is public on the work. Posts may also carry Library attachments —
 * published files from ANY member's work, re-used with their provenance attached.
 * Hearts pick the podium that wins a challenge pool when it closes. UX priorities: instant optimistic hearts, infinite scroll with
 * no pagination buttons, a sticky filter bar, skeletons that hold layout, whole-card tap targets.
 */
import { Fragment, useCallback, useEffect, useLayoutEffect, useRef, useState } from "react";
import { watchMath } from "../lib/math";
import { Link, useLocation, useNavigate } from "react-router-dom";
import {
  createPost, deletePost, editPost, getPost, heartNotebook, heartPost, isOperator, listPosts, listReplies, replyToPost,
  myNotebooks, liteRunUrl,
  type Challenge, type FeedPostT, type LibraryItem,
  type NbKind, type NotebookCard,
  normalizeNbKind } from "../lib/api";
import { applyHiddenState, canTogglePostHidden, nextHiddenState } from "../lib/feed-hide";
import { isPostHidden, setPostHidden } from "../lib/feed-hide-api";
import { HiddenPostBanner, PostCornerMenu } from "../components/FeedHideControl";
import { isArta, mentionsArta, pillState, useArtaWatch } from "../lib/arta";
import { ArtaAvatar, ArtaHint, ArtaStatusPill, MentionText, MentionTextarea } from "../components/arta";
import { assetItem, NB_KIND_META, teaserSrc, TeaserVideo, useAqTheme, useCalmFlag } from "../components/nbview";
import { AutoLoopVideo, FeedPlayer, LibraryMedia, LibraryPicker } from "../components/library";
import { SharePanel } from "../components/SharePanel";
import { stripLinks } from "../lib/nolinks";
import { EmojiPicker } from "../components/EmojiPicker";

import { PostThread } from "./NotebookPage";
import { ConfirmDialog, Avatar, Button, cx, EmptyState, HeartGlyph } from "../components/ui";
import { happyProps } from "../components/happy-ring";
import { BlueCheck } from "../components/BlueCheck";
import { RailPortal } from "../components/RightRail";
import { ChallengesCard, HappeningCard, NewsCard, TodaysNewsCard, WhoToFollowCard } from "../components/RailCards";
import { useRail } from "../lib/rail";
import { nameClass, closesIn, fmtCount, timeAgo } from "../lib/fmt";
import { isLoggedIn } from "../lib/auth";
// localePath: a programmatic redirect is NOT intercepted by AppShell's locale safety net (that only
// rewrites clicks on real <a> elements), so a signed-out reader on /fa/ was dropped on the English
// login and lost their language mid-flow.
import { currentUser, localePath } from "../lib/wp";
import { displayMentions } from "../lib/mentions";
import { createSubmitGuard } from "../lib/submit-guard";
import { profileNameDir, resolveProfileName } from "../lib/profile-names";

// ── little helpers ───────────────────────────────────────────────────────────



// ── one post ─────────────────────────────────────────────────────────────────


/**
 * A post's replies, oldest first, with a reply box. Arta's answers arrive as replies too; the parent
 * FeedPost watches its own @arta mention and bumps `reloadKey` when the answer lands, so this list
 * refreshes itself without a page reload.
 */
function PostReplies({ postId, onCount, reloadKey = 0, pill }: { postId: number; onCount: (n: number) => void; reloadKey?: number; pill?: React.ReactNode }) {
  const [items, setItems] = useState<FeedPostT[] | null>(null);
  const [mine, setMine] = useState<Set<number>>(new Set());
  const [next, setNext] = useState<number | null>(null);
  const [text, setText] = useState("");
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState("");
  const [fresh, setFresh] = useState<Set<number>>(new Set());
  const sendLock = useRef(createSubmitGuard());
  const me = currentUser();
  const meName = resolveProfileName(me, undefined, "You") || "You";
  // Replies that arrive after the first load (yours, or Arta's answer replacing its "replying…" row)
  // fade in rather than pop, so the pending status hands over to the real reply smoothly.
  const seen = useRef<Set<number> | null>(null);
  const load = useCallback(() => listReplies(postId).then((r) => {
    setItems(r.items); setNext(r.next); setMine(new Set(r.mine || []));
    if (!seen.current) seen.current = new Set(r.items.map((x) => x.id));
    return r.items;
  }), [postId]);
  useEffect(() => { load().catch(() => setItems([])); }, [load, reloadKey]);
  const left = CHAR_LIMIT - text.length;
  const canSend = !!text.trim() && left >= 0 && !busy;
  const send = () => {
    const body = text.trim();
    if (!canSend || !sendLock.current.tryAcquire()) return;
    setBusy(true); setErr("");
    replyToPost(postId, body)
      .then((p) => {
        setText("");
        setItems((cur) => [...(cur || []), p]);
        setFresh((cur) => new Set([...cur, p.id]));
        onCount(1);
      })
      .catch((e: unknown) => setErr((e as { message?: string })?.message || "That reply could not be sent."))
      .finally(() => { sendLock.current.release(); setBusy(false); });
  };
  return (
    <div onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()} className="mt-2.5 flex cursor-default flex-col gap-2.5">
      {items === null ? (
        <div className="overflow-hidden rounded-2xl border border-line" aria-label="Loading replies" role="status">
          <ReplySkeleton /><ReplySkeleton short />
        </div>
      ) : null}
      {items && items.length ? (
        <div className="overflow-hidden rounded-2xl border border-line bg-space-2/40">
          <div className="divide-y divide-line">
            {items.map((r) => <div key={r.id} className={seen.current && !seen.current.has(r.id) ? "aq-fade-in" : undefined}><FeedPost post={r} nested hearted={mine.has(r.id)} watchArta={fresh.has(r.id) && mentionsArta(r.body)}
              onDeleted={(id) => { setItems((cur) => (cur || []).filter((x) => x.id !== id)); onCount(-1); }} /></div>)}
          </div>
          {next != null ? (
            <button type="button" className="w-full border-t border-line px-4 py-2.5 text-start text-[13px] font-semibold text-yin-ink transition-colors hover:bg-veil/[0.04]"
              onClick={() => listReplies(postId, next).then((r) => { setItems((cur) => [...(cur || []), ...r.items]); setNext(r.next); }).catch(() => {})}>
              Show more replies
            </button>
          ) : null}
        </div>
      ) : null}
      {pill ? <div>{pill}</div> : null}
      {isLoggedIn() ? (
        <div className="group/compose flex flex-col gap-1">
          {/* X's inline composer: your avatar, an auto-growing field, Reply sitting on its baseline. */}
          <div className="flex items-start gap-2.5">
            <span data-ay-skip="1" className="inline-flex shrink-0">
              <Avatar name={meName} src={me?.avatar} {...happyProps(me)} className="mt-0.5 h-8 w-8 shrink-0 text-[12px]" />
            </span>
            <div className="flex min-w-0 flex-1 items-end gap-2 rounded-2xl border border-line bg-space-1 py-1 pe-1 ps-3 transition-colors focus-within:border-yin-ink focus-within:ring-2 focus-within:ring-yin/15">
              <MentionTextarea value={text} onValue={setText} onSubmit={send} rows={1} maxLength={CHAR_LIMIT + 60} maxGrow={160}
                readOnly={busy} placeholder="Post your reply" aria-label="Write a reply" wrapClassName="min-w-0 flex-1"
                className={cx("block min-h-9 w-full resize-none bg-transparent py-[7px] text-[15px] leading-snug text-ink outline-none placeholder:text-ink-3", busy && "opacity-70")} />
              <button type="button" onClick={send} disabled={!canSend} aria-disabled={!canSend} aria-busy={busy}
                className={cx("inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-pill px-4 text-[14px] font-bold outline-none transition-colors focus-visible:ring-2 focus-visible:ring-focus",
                  canSend ? "bg-yang text-on-accent hover:bg-yang-light active:bg-yang" : "cursor-not-allowed bg-veil/[0.07] text-ink-3")}>
                {busy ? <span aria-hidden className="inline-block h-3.5 w-3.5 animate-spin rounded-full border-2 border-current border-t-transparent motion-reduce:animate-none" /> : null}
                <span>{busy ? "Sending…" : "Reply"}</span>
              </button>
            </div>
          </div>
          <div className="flex min-h-4 min-w-0 items-start gap-3 ps-[42px] pe-1">
            <ArtaHint text={text} className="min-w-0 flex-1" />
            <span aria-hidden className="ms-auto hidden shrink-0 text-[11.5px] text-ink-3 sm:group-focus-within/compose:inline">⌘/Ctrl + Enter</span>
            {left <= 40 ? (
              <span aria-live="polite" className={cx("shrink-0 text-[12px] font-semibold tabular-nums", left < 0 ? "text-rose-400" : left <= 20 ? "text-yang-ink" : "text-ink-3")}>{left}</span>
            ) : null}
          </div>
        </div>
      ) : null}
      {err ? <p role="alert" className="rounded-xl border border-rose-400/30 bg-rose-400/10 px-3 py-1.5 text-[12.5px] text-rose-300">{err}</p> : null}
    </div>
  );
}

function ReplySkeleton({ short }: { short?: boolean }) {
  return (
    <div className="flex gap-3 border-b border-line px-4 py-3 last:border-b-0" aria-hidden>
      <div className="h-8 w-8 shrink-0 animate-pulse rounded-full bg-veil/[0.08]" />
      <div className="flex-1">
        <div className="h-3 w-28 animate-pulse rounded bg-veil/[0.08]" />
        <div className={cx("mt-2 h-3.5 animate-pulse rounded bg-veil/[0.06]", short ? "w-2/5" : "w-4/5")} />
      </div>
    </div>
  );
}

/** Height-limits a post's content: anything taller than CAP collapses behind a fade + Show more. */
const CAP = 560;
function Collapse({ children }: { children: React.ReactNode }) {
  const box = useRef<HTMLDivElement>(null);
  const [over, setOver] = useState(false);
  const [open, setOpen] = useState(false);
  useLayoutEffect(() => {
    const el = box.current;
    if (!el) return;
    const check = () => setOver(el.scrollHeight > CAP + 60);
    check();
    const ro = new ResizeObserver(check);
    ro.observe(el);
    return () => ro.disconnect();
  }, []);
  return (
    <div className="relative">
      <div ref={box} style={!open && over ? { maxHeight: CAP, overflow: "hidden" } : undefined}>{children}</div>
      {over && !open ? (
        <div className="pointer-events-none absolute inset-x-0 bottom-0 h-24 bg-gradient-to-t from-space-1 to-transparent" aria-hidden />
      ) : null}
      {over ? (
        <button type="button" onClick={(e) => { e.stopPropagation(); setOpen(!open); }} aria-expanded={open}
          className="relative mt-1 text-[13px] font-semibold text-yin-ink hover:underline">
          {open ? "Show less" : "Show more"}
        </button>
      ) : null}
    </div>
  );
}

/* Library attachments (2026-07-28). Any member may attach any published Library item to their own
   post — ownership is deliberately not required, so provenance has to travel WITH the item: every
   attachment names the work it came from and who made it. Sliced defensively: the server caps
   attachments at MEDIA_MAX, and the layouts below only describe 1-4. */
const MEDIA_MAX = 4;
/** A post's words as a share caption: markdown links → their label, folded, ≤ 200 chars. */
function shareText(body: string): string {
  const t = stripLinks(body || "").replace(/\[([^\]\n]{1,200})\]\((https?:\/\/[^)\s]+)\)/g, "$1").replace(/(^|[^A-Za-z0-9_@./+-])@artabot(?![A-Za-z0-9_-])/gi, "$1@arta").replace(/\s+/g, " ").trim();
  return t.length > 200 ? `${t.slice(0, 199).trimEnd()}…` : t || "A post on ArtaQuest";
}
function mediaOf(p: FeedPostT | null | undefined): LibraryItem[] {
  return Array.isArray(p?.media) ? p.media.slice(0, MEDIA_MAX) : [];
}

/** 1–4 attachments under a post body, then one quiet provenance line each. Calm on purpose: no
 *  prices, no "use this", no counts — just the work, its author, and a way back to both. */
export function PostMedia({ items }: { items: LibraryItem[] }) {
  if (!items.length) return null;
  const one = items.length === 1;
  return (
    <div className="mt-2.5">
      <ul className={cx("grid gap-1.5", one ? "grid-cols-1" : "grid-cols-2")}>
        {items.map((it, i) => {
          const wide = one || (items.length === 3 && i === 2); // the odd third tile runs the full width
          // AUDIO IS NOT A PICTURE. A track is a transport bar a few rems tall, so an aspect box
          // either stranded it in the middle of a square of empty space or squashed it — now that it
          // renders a real player with a spectrum, it takes the full width and its own height.
          const audio = it.class === "audio";
          return (
            <li key={it.id} className={cx("overflow-hidden rounded-2xl border border-line bg-space-2", audio ? "col-span-full" : wide && !one && "col-span-2")}>
              {audio ? (
                <LibraryMedia item={it} className="w-full" />
              ) : (
                it.source && /^https:\/\//i.test(it.source) ? (
                  <a href={it.source} target="_blank" rel="noopener noreferrer" onClick={(e) => e.stopPropagation()} title={`Source: ${it.source.replace(/^https:\/\/(www\.)?/, "")}`}
                    className={cx("block w-full", wide ? "aspect-[16/9]" : "aspect-square")}>
                    <LibraryMedia item={it} className="h-full w-full" />
                  </a>
                ) : (
                  <span className={cx("block w-full", wide ? "aspect-[16/9]" : "aspect-square")}>
                    <LibraryMedia item={it} className="h-full w-full" />
                  </span>
                )
              )}
            </li>
          );
        })}
      </ul>
      <ul className="mt-1.5 flex flex-col gap-0.5">
        {items.map((it) => {
          if (!it.work) return null;
          const workAuthor = resolveProfileName(it.work.author);
          const workAuthorDir = profileNameDir(it.work.author);
          return (
            <li key={it.id} className="flex min-w-0 flex-wrap items-baseline gap-x-1.5 text-[12px] text-ink-3">
              {one ? null : <span data-ay-skip="1" className="max-w-[9rem] shrink-0 truncate">{it.label}</span>}
              <Link to={`/nb/${it.work.id}/${it.work.slug}`} onClick={(e) => e.stopPropagation()}
                className="min-w-0 max-w-full truncate font-semibold text-ink-2 hover:underline">
                <span data-ay-skip="1">{it.work.title}</span>
              </Link>
              <span>from</span>
              <Link to={`/u/${it.work.author.slug}`} onClick={(e) => e.stopPropagation()} className="min-w-0 max-w-full break-words hover:underline">
                <span data-ay-skip="1" dir={workAuthorDir}>{workAuthor}</span>
              </Link>
            </li>
          );
        })}
      </ul>
    </div>
  );
}

function NbBlock({ nb, compact }: { nb: NotebookCard; compact?: boolean }) {
  const nav = useNavigate();
  const meta = NB_KIND_META[normalizeNbKind(nb.kind)];
  const theme = useAqTheme();
  const flagged = useCalmFlag(nb); // Motion-calm gate: flagged videos never autoplay
  const teaser = teaserSrc(nb, theme);
  const [teaserOk, setTeaserOk] = useState(true); // VP9-alpha unsupported / file gone → legacy thumb

  // Any work with a MOVING face gets the focused treatment (X/TikTok/Instagram): the media IS the
  // card — no bordered tile, no chips, no abstract, no continue pill — one quiet title line under
  // it. All of them share FeedPlayer's 16:9 frame, so a song, a video and a silent scene are the
  // same window; only a work with sound carries the resting band and the play control. Taps on a
  // player play; taps on a silent scene, and the title line everywhere, go to the work.
  const audioAsset = !compact ? nb.assets?.find((a) => a.mime.startsWith("audio/")) : undefined;
  const heroCls = nb.hero?.class;
  if (!compact && (audioAsset || heroCls === "video" || heroCls === "scene")) {
    return (
      <div className="mt-2">
        {audioAsset ? (
          /* MUSIC alone gets the player — play button, band, seek. */
          <div onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
            <FeedPlayer
              item={assetItem(nb, audioAsset)}
              files={(nb.assets || []).map((a) => assetItem(nb, a))}
              title={nb.title}
              art={nb.thumb || (nb.assets || []).find((a) => a.mime.startsWith("image/"))?.url}
            />
          </div>
        ) : (
          /* A silent work — scene or video animation — plays itself, no chrome; the frame is
             the way to the work. */
          <div
            role="link" tabIndex={0} aria-label={nb.title}
            onClick={(e) => { e.stopPropagation(); nav(`/nb/${nb.id}/${nb.slug}`); }}
            onKeyDown={(e) => { if (e.key === "Enter") nav(`/nb/${nb.id}/${nb.slug}`); }}
            className="aspect-video w-full cursor-pointer overflow-hidden rounded-xl border border-line bg-space-2"
          >
            {heroCls === "video" ? (
              <AutoLoopVideo src={nb.hero!.url} className="h-full w-full object-cover" />
            ) : (
              <LibraryMedia item={nb.hero!} files={(nb.assets || []).map((a) => assetItem(nb, a))} className="h-full w-full" />
            )}
          </div>
        )}
        {/* Share is NOT here: it belongs with reply/repost/heart/run in the one action row below,
            where every other verb on this post already lives. */}
        <p
          role="link" tabIndex={0} aria-label={nb.title}
          onClick={(e) => { e.stopPropagation(); nav(`/nb/${nb.id}/${nb.slug}`); }}
          onKeyDown={(e) => { if (e.key === "Enter") nav(`/nb/${nb.id}/${nb.slug}`); }}
          className="mt-1 flex cursor-pointer items-baseline gap-2 px-0.5"
        >
          <span className="truncate text-[14px] font-semibold text-ink hover:underline">{nb.title}</span>
          <span className="shrink-0 text-[11px] uppercase tracking-wider text-ink-3">{meta?.label || nb.kind}</span>
        </p>
      </div>
    );
  }
  return (
    <div
      role="link" tabIndex={0} aria-label={nb.title}
      onClick={(e) => { e.stopPropagation(); nav(`/nb/${nb.id}/${nb.slug}`); }}
      onKeyDown={(e) => { if (e.key === "Enter") nav(`/nb/${nb.id}/${nb.slug}`); }}
      className="mt-2.5 cursor-pointer rounded-2xl border border-line bg-space-2/40 p-3.5 transition-colors hover:border-yin-ink/60 hover:bg-space-2/70"
    >
      <div className="flex items-center gap-2 text-[11px] font-semibold uppercase tracking-wider text-ink-3">
        <span>{meta?.label || nb.kind}</span>
        {nb.calm < 100 ? <span className="rounded-pill border border-line px-1.5 font-medium" title="Measured change rate — higher is calmer">Calm {nb.calm}/100</span> : null}
      </div>
      <h2 className="mt-1 text-[15px] font-semibold leading-snug text-ink">{nb.title}</h2>

      {!compact && nb.abstract ? <p className="mt-1 line-clamp-3 text-[14px] leading-relaxed text-ink-2">{nb.abstract}</p> : null}
      {/* THE uniform feed hero: the standard teaser pair (alpha, transparent background — blends
          with the adaptive global background), the active theme's variant. Same element for every
          kind; the interactive deliverable lives on the notebook page. Legacy thumb only as
          fallback. Keyed on src so a theme flip swaps the variant cleanly. */}
      {!compact && teaser && teaserOk ? (
        <span className="mt-2.5 block aspect-[16/9] w-full">
          <TeaserVideo src={teaser} poster={nb.thumb || undefined} flagged={flagged} onError={() => setTeaserOk(false)}
            className={"h-full w-full object-contain" + (flagged ? "" : " pointer-events-none")} />
        </span>
      ) : !compact && nb.thumb ? (
        <img src={nb.thumb} alt="" loading="lazy" className="mt-2.5 aspect-[16/9] w-full rounded-xl border border-line object-cover" />
      ) : !compact && nb.hero ? (
        /* THE WORK ITSELF. teaser/thumb were written by the retired execution relay, so without
           this every Kaggle-era publication landed in the timeline as a grey box bearing its own
           kind's name — a member's first work looking broken while its artifact sat on our CDN. */
        nb.hero.class === "audio" ? (
          /* A track brings its own surface (the player) — no outer panel to nest it in. */
          <div className="mt-2.5"><LibraryMedia item={nb.hero} className="w-full" /></div>
        ) : (
          <div className="mt-2.5 aspect-[16/9] overflow-hidden rounded-xl border border-line bg-space-2">
            <LibraryMedia item={nb.hero} className="h-full w-full" />
          </div>
        )
      ) : !compact ? (
        /* Last resort — a work with no serveable file still keeps a visual, not a bare text card. */
        <div className="mt-2.5 grid aspect-[16/9] w-full place-items-center rounded-xl border border-line bg-space-2 text-xs uppercase tracking-widest text-ink-3">
          {meta?.label || nb.kind}
        </div>
      ) : null}
      {!compact ? <NbContinue /> : null}
    </div>
  );
}

/**
 * The way in. The block has always navigated on click, but nothing SAID so — a hover border is
 * not an invitation, and on a phone there is no hover at all, so the whole affordance simply did
 * not exist for most readers.
 *
 * Deliberately NOT a button or a link: the block around it is already `role="link"`, and nesting
 * an interactive element inside one is invalid and gives a screen reader two targets for one
 * destination. This is a painted affordance — `aria-hidden`, because the block's own aria-label
 * already names where it goes — and the click it appears to invite is handled by the block.
 *
 * Gold, and not by default: gold is the platform's *why*, and "why does this work" is exactly what
 * is on the other side of it. Blue stays the hover accent, as everywhere else.
 *
 * The breathing is a BREATH, not a flash — one slow cycle every 2.6s, opacity only, over a few per
 * cent of the card. It stops on hover (you have arrived; stop asking), and it stops entirely under
 * `prefers-reduced-motion` or the reader's Motion-calm setting. A feed is meant to be calm, so this
 * is the smallest cue that reads as "there is more here" without nagging.
 */
function NbContinue() {
  return (
    <span aria-hidden className="mt-2.5 flex items-center">
      <span className="aq-continue inline-flex items-center gap-1.5 rounded-pill border border-yang/40 bg-yang/[0.10] px-3 py-1.5
                       text-[13px] font-semibold text-yang transition-colors">
        See how it works
        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" strokeWidth="2.2"
          strokeLinecap="round" strokeLinejoin="round" className="aq-continue-arrow">
          <path d="M5 12h13M12.5 6l6 6-6 6" />
        </svg>
      </span>
    </span>
  );
}

/** One verb in a post's action row: a round icon that tints on hover/focus and darkens while pressed,
 *  its count beside it in tabular figures (0 included, so every row reads the same), with a touch-safe hit target. */
function Act({ label, count, onClick, active, tone = "yin", pressed, expanded, title, children }: {
  label: string; count?: number; onClick: (e: React.MouseEvent) => void; active?: boolean; tone?: "yin" | "yang";
  pressed?: boolean; expanded?: boolean; title?: string; children: React.ReactNode;
}) {
  const yin = tone === "yin";
  return (
    <button type="button" onClick={onClick} aria-label={label} aria-pressed={pressed} aria-expanded={expanded} title={title || label}
      className={cx("group -my-1 inline-flex min-h-10 min-w-9 items-center gap-1 rounded-pill pe-1.5 text-[12.5px] font-medium tabular-nums outline-none transition-colors sm:min-h-11 sm:min-w-10 sm:text-[13px]",
        active ? (yin ? "text-yin-ink" : "text-yang-ink") : cx("text-ink-3", yin ? "hover:text-yin-ink focus-visible:text-yin-ink" : "hover:text-yang-ink focus-visible:text-yang-ink"))}>
      <span className={cx("grid h-8 w-8 shrink-0 place-items-center rounded-full transition-colors group-focus-visible:ring-2 group-focus-visible:ring-focus",
        active && (yin ? "bg-yin/[0.10]" : "bg-yang/[0.12]"),
        yin ? "group-hover:bg-yin/[0.12] group-active:bg-yin/[0.22]" : "group-hover:bg-yang/[0.14] group-active:bg-yang/[0.24]")}>
        {children}
      </span>
      {count != null ? <span className="min-w-[1.5ch] text-start">{fmtCount(count)}</span> : null}
    </button>
  );
}

const ICO = { viewBox: "0 0 24 24", width: 17, height: 17, fill: "none", stroke: "currentColor", strokeWidth: 1.9, strokeLinecap: "round", strokeLinejoin: "round", "aria-hidden": true } as const;

function FeedPost({ post, onDeleted, onHiddenChange, hearted, watchArta, openReplies, nested }: { post: FeedPostT; onDeleted?: (id: number) => void; onHiddenChange?: (id: number, hidden: boolean) => void; hearted?: boolean; watchArta?: boolean; openReplies?: boolean; nested?: boolean }) {
  const nb = post.nb;
  const bot = isArta(post.author);
  const authorName = resolveProfileName(post.author);
  const authorDir = profileNameDir(post.author);
  const repostAuthorName = post.repost ? resolveProfileName(post.repost.author) : "";
  const repostAuthorDir = post.repost ? profileNameDir(post.repost.author) : "ltr";
  // Text posts carry their own conversation (replies are posts with a parent); a work keeps its
  // notebook comment thread below.
  const [replyOpen, setReplyOpen] = useState(!!watchArta || !!openReplies || (!post.nb && (post.replies || 0) > 0 && mentionsArta(post.body)));
  const [replyCount, setReplyCount] = useState(post.replies || 0);
  // ARTA'S ANSWER, LIVE. A post that asks @arta (and is young enough to still be answered — the
  // server expires a mention after 48h) watches its own mention: a pill says where it is, and when
  // the answer lands the thread refreshes (or opens, for the member who just asked).
  const [mountedAt] = useState(() => Date.now() / 1000);
  const asks = !nb && !bot && mentionsArta(post.body) && mountedAt - post.created < 172800;
  const [reloadKey, setReloadKey] = useState(0);
  const { data: watch } = useArtaWatch(post.id, asks, () => {
    setReplyCount((n) => n + 1);
    if (replyOpen) setReloadKey((k) => k + 1);
    else setReplyOpen(true); // the answer shows inline, like any reply
  });
  const pst = asks ? pillState(watch, (m) => m.post_id === post.id) : null;
  const pill = pst && pst.kind !== "replied" ? <ArtaStatusPill state={pst} /> : null;
  const me = currentUser();
  const own = !!me?.slug && me.slug === post.author.slug;
  const canHide = canTogglePostHidden(isOperator(), !!nested);
  const [hidden, setHidden] = useState(() => isPostHidden(post));
  useEffect(() => { setHidden(isPostHidden(post)); }, [post]);
  const [hideBusy, setHideBusy] = useState(false);
  const hideLock = useRef(createSubmitGuard());
  const [body, setBody] = useState(post.body);
  const [editing, setEditing] = useState(false);
  const [savingEdit, setSavingEdit] = useState(false);
  const editLock = useRef(createSubmitGuard());
  // The post's own confirmation, in our surface rather than the browser's (ui.tsx ConfirmDialog).
  // No typed word here: a post is one sentence and deleting it is not a DOI-bearing act — the guard
  // is the second deliberate click, not a spelling test.
  const [askDelete, setAskDelete] = useState(false);
  const [draft, setDraft] = useState(post.body);
  // Save and Delete used to have no .catch at all: a stale nonce, a rate limit or an offline moment
  // rejected silently, the button looked like it had done nothing, and a member retyping the same
  // edit hit the same wall. A write that fails has to say so.
  const [writeErr, setWriteErr] = useState("");
  const [hearts, setHearts] = useState(nb ? nb.hearts : post.hearts);
  const [mine, setMine] = useState(!!hearted);
  useEffect(() => { setMine(!!hearted); }, [hearted]);
  const [pop, setPop] = useState(false);
  const [talk, setTalk] = useState(false);
  const [reposts, setReposts] = useState(post.reposts);
  const [reposted, setReposted] = useState(false);

  const toggleHide = () => {
    if (!canHide || hideBusy || !hideLock.current.tryAcquire()) return;
    const nextHidden = nextHiddenState(hidden);
    setHideBusy(true);
    setWriteErr("");
    setPostHidden(post.id, nextHidden)
      .then((r) => {
        setHidden(r.hidden);
        onHiddenChange?.(post.id, r.hidden);
      })
      .catch((e) => setWriteErr(e instanceof Error && e.message ? e.message : "Couldn't update feed visibility."))
      .finally(() => { hideLock.current.release(); setHideBusy(false); });
  };

  const toggleHeart = (e: React.MouseEvent) => {
    e.stopPropagation();
    if (!isLoggedIn()) { window.location.href = localePath("/login/"); return; }
    const v = mine ? 0 : 1;
    setMine(!mine); setHearts((h) => h + (v ? 1 : -1));
    if (v) { setPop(true); setTimeout(() => setPop(false), 350); }
    (nb ? heartNotebook(nb.id, v as 0 | 1) : heartPost(post.id, v as 0 | 1))
      .then((r) => setHearts(r.hearts)).catch(() => { setMine(mine); setHearts(nb ? nb.hearts : post.hearts); });
  };
  const doRepost = (e: React.MouseEvent) => {
    e.stopPropagation();
    if (!isLoggedIn()) { window.location.href = localePath("/login/"); return; }
    if (reposted) return;
    setReposted(true); setReposts((n) => n + 1);
    createPost("", undefined, post.id).catch(() => { setReposted(false); setReposts((n) => n - 1); });
  };

  // KaTeX, attached ONCE. This was an inline `ref={(el) => watchMath(el)}`, which React re-runs on
  // every render and which discarded watchMath's returned disconnect — so every heart tap, edit and
  // repost left ANOTHER MutationObserver watching that post's subtree, in a timeline that never
  // stops growing. Every other caller on the platform already did it this way; the feed, the one
  // surface where it compounds, was the exception.
  const bodyRef = useRef<HTMLDivElement | null>(null);
  useEffect(() => watchMath(bodyRef.current, "auto"), []);

  const [burst, setBurst] = useState(false);
  const doubleTap = () => {                       // Instagram muscle memory: double-tap hearts
    if (!mine) toggleHeart({ stopPropagation: () => {} } as React.MouseEvent);
    setBurst(true); setTimeout(() => setBurst(false), 650);
    navigator.vibrate?.(12);
  };
  return (
    <article onDoubleClick={doubleTap}
      className={cx("relative transition-colors hover:bg-veil/[0.025]", nested ? "px-3.5 py-3" : "px-4 py-4 sm:px-5")}>
      {burst ? (
        <span aria-hidden className="pointer-events-none absolute inset-0 z-10 grid place-items-center">
          <span className="animate-ping text-5xl">❤️</span>
        </span>
      ) : null}
      <div className={cx("flex", nested ? "gap-2.5 sm:gap-3" : "gap-3")}>
        <Link to={`/u/${post.author.slug}`} className="shrink-0 self-start" aria-label={authorName} data-ay-skip="1" tabIndex={-1}>
          {bot
            ? <ArtaAvatar className={nested ? "h-8 w-8 sm:h-9 sm:w-9" : "h-10 w-10"} />
            : <Avatar name={authorName} src={post.author.avatar} {...happyProps(post.author)} className={nested ? "h-8 w-8 sm:h-9 sm:w-9" : "h-10 w-10"} />}
        </Link>
        <div className="min-w-0 flex-1" ref={bodyRef}>
          {/* X's byline: bold name, muted @handle, dot, relative time — then the ⋯ corner menu on
              your own posts (and for operators on top-level posts). The handle doubles as the profile link's visible address. */}
          <div className="flex items-center gap-1.5 text-[14px] leading-snug">
            <Link to={`/u/${post.author.slug}`} data-ay-skip="1" dir={authorDir} className={`min-w-0 truncate font-bold text-ink hover:underline ${nameClass(authorName)}`}>{authorName}</Link>
            {post.author.verified ? <BlueCheck size={16} className="-ms-0.5 shrink-0" /> : null}
            <Link to={`/u/${post.author.slug}`} tabIndex={-1} className="hidden min-w-0 shrink-[2] truncate text-[13px] text-ink-3 sm:block"><bdi dir="ltr" data-ay-skip="1">@{post.author.slug}</bdi></Link>
            <span className="text-ink-3">·</span>
            <time className="shrink-0 text-[13px] tabular-nums text-ink-3" dateTime={new Date(post.created * 1000).toISOString()}>{timeAgo(post.created)}</time>
            {own || canHide ? (
              <PostCornerMenu
                own={own}
                canHide={canHide}
                hidden={hidden}
                hideBusy={hideBusy}
                onEdit={() => setEditing(true)}
                onDelete={() => setAskDelete(true)}
                onToggleHide={toggleHide}
              />
            ) : null}
          </div>
          {canHide && hidden ? <HiddenPostBanner busy={hideBusy} onShow={toggleHide} /> : null}
          <ConfirmDialog
            open={askDelete}
            danger
            title="Delete this post?"
            confirmLabel="Delete"
            onCancel={() => setAskDelete(false)}
            onConfirm={() => {
              setAskDelete(false);
              setWriteErr("");
              deletePost(post.id)
                .then(() => onDeleted?.(post.id))
                .catch((e) => setWriteErr(e instanceof Error && e.message ? e.message : "Couldn't delete that post."));
            }}
            body={<p>It goes for good, with its attachments, its hearts and any bare reposts of it. Quotes of it stay, and will show the post as unavailable.</p>}
          />
          <Collapse>
            {editing ? (
              <div onClick={(e) => e.stopPropagation()} className="mt-1.5">
                <textarea value={draft} onChange={(e) => setDraft(e.currentTarget.value)} maxLength={340} rows={3} readOnly={savingEdit}
                  className={cx("w-full resize-none rounded-xl border border-line bg-space-1 p-2.5 text-[15px] leading-relaxed text-ink outline-none focus:border-yin-ink focus:ring-2 focus:ring-yin/15", savingEdit && "opacity-70")} />
                <div className="mt-1.5 flex items-center gap-3 text-[12px]">
                  <span className={cx("tabular-nums", 280 - draft.length < 0 ? "font-bold text-rose-400" : "text-ink-3")}>{280 - draft.length}</span>
                  <button type="button" disabled={savingEdit} className="ms-auto rounded-pill px-2.5 py-1 text-ink-3 transition-colors hover:bg-veil/[0.06] hover:text-ink disabled:opacity-40"
                    onClick={() => { setEditing(false); setDraft(body); }}>Cancel</button>
                  <button type="button" aria-busy={savingEdit} className="inline-flex items-center gap-1.5 rounded-pill bg-yang px-3.5 py-1 font-bold text-on-accent transition-colors hover:bg-yang-light disabled:cursor-not-allowed disabled:opacity-40"
                    disabled={draft.length > 280 || savingEdit}
                    onClick={() => {
                      if (draft.length > 280 || savingEdit || !editLock.current.tryAcquire()) return;
                      setSavingEdit(true);
                      setWriteErr("");
                      editPost(post.id, draft.trim())
                        .then((r) => { setBody(r.body); setEditing(false); })
                        .catch((e) => setWriteErr(e instanceof Error && e.message ? e.message : "Couldn't save your edit."))
                        .finally(() => { editLock.current.release(); setSavingEdit(false); });
                    }}>
                    {savingEdit ? <span aria-hidden className="inline-block h-3 w-3 animate-spin rounded-full border-2 border-current border-t-transparent motion-reduce:animate-none" /> : null}
                    <span>{savingEdit ? "Saving…" : "Save"}</span>
                  </button>
                </div>
              </div>
            ) : body ? (
              <p className="mt-1 whitespace-pre-wrap text-[15px] leading-[1.55] text-ink [overflow-wrap:anywhere]"><LinkedText text={body} /></p>
            ) : null}
            {writeErr ? (
              <p role="alert" className="mt-2 rounded-xl border border-rose-400/30 bg-rose-400/10 px-3 py-1.5 text-[12.5px] text-rose-300" onClick={(e) => e.stopPropagation()}>{writeErr}</p>
            ) : null}
            {/* Arta's photo renders exactly like any member's image; text files never show on its replies. */}
            <PostMedia items={mediaOf(post)} />
            {post.repost ? (
              <div className="mt-2.5 rounded-2xl border border-line bg-space-2/50 px-3.5 py-3">
                <p className="flex items-center gap-1.5 text-[13px]">
                  <span data-ay-skip="1" className="inline-flex shrink-0">
                    <Avatar name={repostAuthorName} src={post.repost.author.avatar} {...happyProps(post.repost.author)} className="h-5 w-5 text-[9px]" />
                  </span>
                  <span data-ay-skip="1" dir={repostAuthorDir} className="truncate font-bold text-ink">{repostAuthorName}</span>
                  {post.repost.author.verified ? <BlueCheck size={14} className="-ms-0.5 shrink-0" /> : null}
                  <span className="shrink-0 tabular-nums text-ink-3">· {timeAgo(post.repost.created)}</span>
                </p>
                {post.repost.body ? <p className="mt-1.5 whitespace-pre-wrap text-[14px] leading-relaxed text-ink-2 [overflow-wrap:anywhere]"><MentionText text={stripLinks(post.repost.body)} /></p> : null}
                <PostMedia items={mediaOf(post.repost)} />
                {post.repost.nb ? <NbBlock nb={post.repost.nb} compact /> : null}
              </div>
            ) : null}
          </Collapse>
          {/* The attached work stands OUTSIDE the height clamp: a player half-hidden behind a
              Show more fade is a broken control, and the lean card is short by construction. */}
          {nb ? <NbBlock nb={nb} /> : null}
          {/* Action row: responsive flex wrap prevents horizontal overflow on narrow phones while
              keeping balanced spacing across desktop viewports. */}
          <div className="-ms-2 mt-2 flex max-w-[500px] flex-wrap items-center justify-between gap-x-1 gap-y-0.5 text-[13px] text-ink-3 sm:gap-x-2">
            {nb ? (
              <Act label={nb.comments > 0 ? `Reply, ${nb.comments} comments` : "Reply"} count={nb.comments} expanded={talk} active={talk}
                onClick={(e) => { e.stopPropagation(); setTalk((v) => !v); }}>
                <svg {...ICO}><path d="M21 11.5a8.4 8.4 0 0 1-9.4 8.3L3 21l1.2-3.6A8.4 8.4 0 1 1 21 11.5Z" /></svg>
              </Act>
            ) : !post.repost || post.body ? (
              <Act label={replyCount > 0 ? `Reply, ${replyCount} ${replyCount === 1 ? "reply" : "replies"}` : "Reply"} count={replyCount} expanded={replyOpen} active={replyOpen}
                onClick={(e) => { e.stopPropagation(); setReplyOpen((v) => !v); }}>
                <svg {...ICO}><path d="M21 11.5a8.4 8.4 0 0 1-9.4 8.3L3 21l1.2-3.6A8.4 8.4 0 1 1 21 11.5Z" /></svg>
              </Act>
            ) : null}
            <Act label={reposted ? "Reposted" : "Repost"} count={reposts} tone="yang" pressed={reposted} active={reposted} onClick={doRepost}>
              <svg {...ICO}><path d="M17 2l4 4-4 4" /><path d="M3 11V9a4 4 0 0 1 4-4h14" /><path d="M7 22l-4-4 4-4" /><path d="M21 13v2a4 4 0 0 1-4 4H3" /></svg>
            </Act>
            <Act label="Quote" tone="yang" title="Quote — repost with your own words"
              onClick={(e) => { e.stopPropagation(); quoteIntent?.(post); window.scrollTo({ top: 0, behavior: "smooth" }); }}>
              <svg {...ICO}><path d="M9 7H6a2 2 0 0 0-2 2v3a2 2 0 0 0 2 2h2v2a2 2 0 0 1-2 2" /><path d="M19 7h-3a2 2 0 0 0-2 2v3a2 2 0 0 0 2 2h2v2a2 2 0 0 1-2 2" /></svg>
            </Act>
            <Act label={mine ? "Remove heart" : "Heart"} count={hearts} tone="yang" pressed={mine} active={mine} onClick={toggleHeart}>
              <span className={cx("inline-flex transition-transform duration-300", pop && "scale-[1.35]", mine && "text-yang")}><HeartGlyph size={17} filled={mine} /></span>
            </Act>
            {/* Always rendered for a work, zero included: a count that disappears at 0 made two
                cards in the same timeline look like different kinds of card. */}
            {nb ? (
              <span className="inline-flex min-h-10 items-center gap-0.5 pe-1 text-[12.5px] font-medium tabular-nums sm:min-h-11 sm:text-[13px]" title="Views" aria-label={`${nb.views} views`}>
                <span className="grid h-8 w-8 place-items-center"><svg {...ICO} width={16} height={16}><path d="M4 20V10M12 20V4M20 20v-7" /></svg></span>
                {fmtCount(nb.views)}
              </span>
            ) : null}
            {/* External share — the WORK's link with its OG unfurl, a different act from Quote
                (which reposts the POST here). Same row, same touch-safe target as its neighbours. */}
            {!nb ? (
              /* A post's own permalink (/works/?post=<id>) — the server renders its card (title, text,
                 first image) into the page head, so X, LinkedIn and Facebook unfurl it. */
              <span onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()} className="inline-flex items-center">
                <SharePanel
                  compact
                  title={`${authorName} on ArtaQuest`}
                  url={`${location.origin}/works/?post=${post.id}`}
                  message={shareText(body)}
                  cardId={post.id}
                  image={mediaOf(post).find((m) => m.mime.startsWith("image/") && m.mime !== "image/svg+xml")?.url}
                />
              </span>
            ) : null}
            {nb ? (
              <span onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()} className="inline-flex items-center">
                <SharePanel
                  compact
                  title={nb.title}
                  url={`${location.origin}/nb/${nb.id}/${nb.slug}`}
                  message={`${nb.assets?.some((a) => a.mime.startsWith("audio/")) ? "Listen to" : "Watch"} “${nb.title}” on ArtaQuest`}
                  image={nb.thumb || (nb.assets || []).find((a) => a.mime.startsWith("image/"))?.url}
                />
              </span>
            ) : null}
            {nb ? <a href={liteRunUrl(nb.id, nb.slug)} onClick={(e) => e.stopPropagation()} target="_blank" rel="noopener"
              className="inline-flex min-h-9 shrink-0 items-center rounded-pill border border-line/80 bg-space-2/60 px-2.5 text-[12px] font-semibold text-ink-2 transition-colors hover:border-yin-ink/50 hover:text-yin-ink"
              title="Runs in your browser — nothing leaves your device">
              <span className="hidden min-[400px]:inline">Run it&nbsp;↗</span><span className="min-[400px]:hidden">Run&nbsp;↗</span>
            </a> : null}
          </div>
          {!replyOpen && pill ? <div className="mt-2">{pill}</div> : null}
          {replyOpen && !nb ? (
            // On a phone the thread breaks out of the avatar gutter so nested replies keep a readable measure.
            <div className={nested ? "" : "-ms-[52px] sm:ms-0"}>
              <PostReplies postId={post.id} reloadKey={reloadKey} pill={pill} onCount={(d) => setReplyCount((n) => Math.max(0, n + d))} />
            </div>
          ) : null}
          {talk && nb ? (
            <div onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()} className="mt-3 cursor-default rounded-2xl border border-line bg-space-2/40 p-3.5">
              <PostThread id={nb.id} count={nb.comments} />
            </div>
          ) : null}
        </div>
      </div>
    </article>
  );
}

/** Holds a post's layout while the timeline loads: byline, two text lines, the action row — and a
 *  media box only on some, because most posts are text and a column of grey 16:9 slabs promised
 *  a timeline that was not coming. */
function PostSkeleton({ media = false }: { media?: boolean }) {
  return (
    <div className="flex gap-3 px-4 py-4 sm:px-5" aria-hidden>
      <div className="h-10 w-10 shrink-0 animate-pulse rounded-full bg-veil/[0.08]" />
      <div className="min-w-0 flex-1">
        <div className="flex items-center gap-2">
          <div className="h-3.5 w-24 animate-pulse rounded bg-veil/[0.09]" />
          <div className="h-3 w-16 animate-pulse rounded bg-veil/[0.06]" />
        </div>
        <div className="mt-2.5 h-3.5 w-11/12 animate-pulse rounded bg-veil/[0.07]" />
        <div className="mt-2 h-3.5 w-3/5 animate-pulse rounded bg-veil/[0.07]" />
        {media ? <div className="mt-3 aspect-[16/9] animate-pulse rounded-2xl bg-veil/[0.05]" /> : null}
        <div className="mt-3.5 flex max-w-[460px] justify-between pe-6">
          {[0, 1, 2, 3].map((k) => <div key={k} className="h-4 w-8 animate-pulse rounded-pill bg-veil/[0.05]" />)}
        </div>
      </div>
    </div>
  );
}

/** The rail's tiny footer, X-style — the page footer sits far below an infinite timeline, so the
 *  essential destinations get a quiet second home that's always on screen. */
/** Phones only: open challenges as a swipeable strip under the composer (the rail is lg+). */
function ChallengesStrip({ items }: { items: Challenge[] | null }) {
  if (!items || !items.length) return null;
  return (
    <div className="border-b border-line px-4 py-3 lg:hidden">
      <div className="flex items-baseline justify-between">
        <h2 className="text-[15px] font-extrabold tracking-tight">🏆 Challenges</h2>
        <Link to="/challenges" className="text-[13px] font-semibold text-yin-ink hover:underline">Show all</Link>
      </div>
      <div className="[scrollbar-width:none] [&::-webkit-scrollbar]:hidden -mx-4 mt-2 flex snap-x snap-mandatory gap-2.5 overflow-x-auto px-4">
        {items.slice(0, 6).map((c) => (
          <Link key={c.id} to="/challenges" className="min-w-[220px] max-w-[240px] shrink-0 snap-start rounded-2xl border border-line bg-space-2 p-3 transition-colors hover:border-yin-ink">
            <div className="flex items-baseline justify-between gap-2">
              <p className={`min-w-0 font-bold text-ink ${nameClass(c.title, 13)}`}>{c.title}</p>
              <span className="shrink-0 text-[14px] font-extrabold text-yang">₳{c.pool}</span>
            </div>
            <p className="mt-0.5 truncate text-[11.5px] text-ink-3">{NB_KIND_META[c.kind]?.label} · closes {closesIn(c.deadline)}</p>
          </Link>
        ))}
      </div>
    </div>
  );
}

// ── the feed ─────────────────────────────────────────────────────────────────

const CHAR_LIMIT = 280; // old-Twitter discipline
let quoteIntent: ((p: FeedPostT) => void) | null = null; // FeedPost → Composer quote channel

function Composer({ onPosted, initialText = "" }: { onPosted: (p: FeedPostT) => void; initialText?: string }) {
  const nav = useNavigate();
  const me = currentUser();
  const meName = resolveProfileName(me);
  const [text, setText] = useState(initialText);
  const [busy, setBusy] = useState(false);
  const [open, setOpen] = useState(!!initialText);
  const [mine, setMine] = useState<NotebookCard[] | null>(null);
  const [attach, setAttach] = useState<NotebookCard | null>(null);
  const [quote, setQuote] = useState<FeedPostT | null>(null);
  // Library attachments: up to four published files, anyone's, carried with their provenance.
  const [media, setMedia] = useState<LibraryItem[]>([]);
  const [picking, setPicking] = useState(false);
  const [nbOpen, setNbOpen] = useState(false);   // "attach your own work" popover
  const [nbUp, setNbUp] = useState(true);       // ...opening up, unless the window has no room
  const [err, setErr] = useState("");
  const box = useRef<HTMLTextAreaElement>(null);
  const nbBox = useRef<HTMLDivElement>(null);
  const postLock = useRef(createSubmitGuard());
  useEffect(() => {
    if (!nbOpen) return;
    const down = (e: MouseEvent) => { if (nbBox.current && !nbBox.current.contains(e.target as Node)) setNbOpen(false); };
    const key = (e: KeyboardEvent) => { if (e.key === "Escape") setNbOpen(false); };
    document.addEventListener("mousedown", down);
    document.addEventListener("keydown", key);
    return () => { document.removeEventListener("mousedown", down); document.removeEventListener("keydown", key); };
  }, [nbOpen]);
  useEffect(() => { quoteIntent = (p) => { setQuote(p); setOpen(true); box.current?.focus(); }; return () => { quoteIntent = null; }; }, []);
  // "Ask @arta" links land here with the handle already typed: focus with the caret at the end.
  useEffect(() => {
    if (!initialText) return;
    setText(initialText); setOpen(true);
    requestAnimationFrame(() => { const ta = box.current; if (ta) { ta.focus(); ta.selectionStart = ta.selectionEnd = ta.value.length; } });
  }, [initialText]);
  const left = CHAR_LIMIT - text.length;
  // Insert AT THE CARET, not at the end: the old strip appended, so picking an emoji after
  // going back to fix a word dropped it at the tail of the sentence.
  const insert = (e: string) => {
    if (busy) return;
    const ta = box.current;
    if (!ta) { setText((t) => t + e); return; }
    const a = ta.selectionStart ?? text.length, b = ta.selectionEnd ?? a;
    setText(text.slice(0, a) + e + text.slice(b));
    requestAnimationFrame(() => { ta.focus(); ta.selectionStart = ta.selectionEnd = a + e.length; });
  };
  // Published works only. The old filter was `score >= 90`; nothing writes a score any more,
  // so it matched nothing and the whole attach-your-own-work feature was silently dead.
  const loadMine = () => { if (mine === null) myNotebooks().then((r) => setMine(r.items.filter((n) => n.status === "published"))).catch(() => setMine([])); };
  // A post with attachments and no words is a real post now — the files are the content.
  const empty = !text.trim() && !attach && !quote && !media.length;
  const post = () => {
    if (empty || left < 0 || busy || !postLock.current.tryAcquire()) return;
    setBusy(true);
    setErr("");
    createPost(text.trim(), attach?.id, quote?.id, media.map((m) => m.id))
      .then((p) => { setText(""); setAttach(null); setQuote(null); setMedia([]); setOpen(false); onPosted(p); })
      // Without this a rejected post simply disappeared: the box emptied, nothing appeared in the
      // timeline, and the member was never told why.
      .catch((e: unknown) => setErr((e as { message?: string })?.message || "That post could not be sent."))
      .finally(() => { postLock.current.release(); setBusy(false); });
  };
  const addMedia = (picked: LibraryItem[]) => {
    setPicking(false);
    setErr("");
    setMedia((cur) => {
      const out = [...cur];
      let added = 0;
      for (const m of picked) if (!out.some((x) => x.id === m.id)) { out.push(m); added++; }
      // Silence on a no-op reads as a broken picker. Say what happened.
      if (picked.length && added === 0) setErr("Already attached.");
      else if (out.length > MEDIA_MAX) setErr(`Only ${MEDIA_MAX} files can ride on one post.`);
      return out.slice(0, MEDIA_MAX);
    });
  };
  return (
    <div className="border-b border-line bg-space-2/30 px-4 py-3.5 transition-colors focus-within:bg-space-2/50 sm:px-5">
      <div className="flex gap-3">
        <span data-ay-skip="1" className="inline-flex shrink-0">
          <Avatar name={meName} src={me?.avatar} {...happyProps(me)} className="h-10 w-10 shrink-0" />
        </span>
        <div className="min-w-0 flex-1">
          <MentionTextarea textareaRef={box} value={text} onValue={setText} onSubmit={() => post()} onFocus={() => setOpen(true)}
            readOnly={busy} rows={open ? 3 : 1} maxLength={CHAR_LIMIT + 60} placeholder={quote ? "Say something about this…" : "What's happening?"}
            aria-label="Compose a post"
            className={cx("block w-full resize-none bg-transparent pt-1.5 text-[16px] leading-relaxed text-ink outline-none placeholder:text-ink-2 sm:text-[17px]", busy && "opacity-70")} />
          {quote ? (
            <div className="mb-2.5 flex items-start justify-between gap-2 rounded-xl border border-line bg-space-2/80 px-3 py-2 text-[13px] text-ink-3">
              <p className="min-w-0 line-clamp-2">
                Quoting <span data-ay-skip="1" dir={profileNameDir(quote.author)} className="font-semibold text-ink-2">{resolveProfileName(quote.author)}</span>: {displayMentions(quote.body) || quote.nb?.title}
              </p>
              <button type="button" disabled={busy} onClick={() => setQuote(null)}
                className="shrink-0 rounded-pill px-2 py-0.5 text-[12px] font-semibold text-ink-3 transition-colors hover:bg-veil/[0.07] hover:text-ink disabled:opacity-40">
                Remove
              </button>
            </div>
          ) : null}
          {attach ? (
            <div className="mb-2.5 flex items-center justify-between gap-2 rounded-xl border border-yin-ink/40 bg-yin/10 px-3 py-2 text-[13px]">
              <span className="min-w-0 truncate font-medium text-ink">📓 {attach.title}</span>
              <button type="button" disabled={busy} onClick={() => setAttach(null)}
                className="shrink-0 rounded-pill px-2 py-0.5 text-[12px] font-semibold text-yin-ink transition-colors hover:bg-yin/15 disabled:opacity-40">
                Remove
              </button>
            </div>
          ) : null}
          {/* Chosen Library files — small square thumbs, each removable, above the action row. */}
          {media.length ? (
            <ul className="mb-2.5 flex flex-wrap gap-2 pt-1">
              {media.map((it) => (
                <li key={it.id} className="relative w-16">
                  <span className="block aspect-square w-16 overflow-hidden rounded-xl border border-line bg-space-2">
                    {/* INERT at 64px: a chip is a receipt for a tick, not a place to run a member's
                        game, mount a PDF viewer or start a ranged fetch — four at a time. */}
                    <LibraryMedia item={it} className="h-full w-full" still />
                  </span>
                  <button type="button" disabled={busy} onClick={() => setMedia((cur) => cur.filter((m) => m.id !== it.id))}
                    aria-label="Remove attachment" title="Remove attachment"
                    className="absolute -top-1 end-[-4px] grid h-8 w-8 place-items-center rounded-full border border-line bg-space-1 text-ink-2 transition-colors hover:text-ink disabled:opacity-40">
                    <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" aria-hidden><path d="M6 6l12 12M18 6L6 18" /></svg>
                  </button>
                  <span data-ay-skip="1" className="mt-0.5 block w-16 truncate text-[10px] leading-tight text-ink-3">{it.label}</span>
                </li>
              ))}
            </ul>
          ) : null}
          {open ? (
            <>
              {err !== "" && (
                <p role="alert" className="mb-2.5 rounded-xl border border-rose-400/30 bg-rose-400/10 px-3 py-2 text-[13px] text-rose-300">
                  {err}
                </p>
              )}
              {busy ? (
                <p role="status" aria-live="polite" className="mb-2 flex items-center gap-2 text-[12.5px] font-medium text-yin-ink">
                  <span aria-hidden className="inline-block h-3.5 w-3.5 animate-spin rounded-full border-2 border-current border-t-transparent motion-reduce:animate-none" />
                  <span>Publishing your post…</span>
                </p>
              ) : null}
              <div className="flex flex-wrap items-center gap-1.5 border-t border-line/80 pt-2.5">
                <button type="button" onClick={() => setPicking(true)} disabled={busy || media.length >= MEDIA_MAX}
                  aria-label="Attach from Library" title="Attach from Library"
                  className="grid h-9 w-9 shrink-0 place-items-center rounded-full text-yin-ink transition-colors hover:bg-veil/[0.06] disabled:cursor-not-allowed disabled:opacity-40">
                  <svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden>
                    <path d="M21.4 11.1 12.2 20.3a5 5 0 0 1-7.1-7.1l9.2-9.2a3.5 3.5 0 0 1 5 5l-9.2 9.2a2 2 0 0 1-2.8-2.9l8.5-8.4" />
                  </svg>
                </button>
                {/* Attaching your OWN work lives here with the other two "add something" controls,
                    not as a disclosure link stranded in the middle of the box — that line was the
                    one piece of chrome inside the writing area, and it read as part of the post. */}
                {!attach && !quote ? (
                  <div ref={nbBox} className="relative">
                    <button type="button" disabled={busy}
                      onClick={(e) => { setNbUp(e.currentTarget.getBoundingClientRect().top > 272); setNbOpen((o) => !o); loadMine(); }}
                      aria-haspopup="dialog" aria-expanded={nbOpen} aria-label="Attach one of your works" title="Attach one of your works"
                      className="grid h-9 w-9 shrink-0 place-items-center rounded-full text-yin-ink transition-colors hover:bg-veil/[0.06] disabled:cursor-not-allowed disabled:opacity-40">
                      <svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden>
                        <path d="M5 4.5A1.5 1.5 0 0 1 6.5 3H18a1 1 0 0 1 1 1v16a1 1 0 0 1-1 1H6.5A1.5 1.5 0 0 1 5 19.5Z" />
                        <path d="M5 17.5h14M9 3v18" />
                      </svg>
                    </button>
                    {nbOpen ? (
                      <div role="dialog" aria-label="Your published work"
                        className={cx("absolute z-30 max-h-64 w-72 max-w-[calc(100vw-2rem)] overflow-y-auto rounded-card border border-line bg-space-2 p-2 shadow-card",
                          nbUp ? "bottom-full mb-2" : "top-full mt-2")}>
                        {mine === null ? <span className="block px-1 py-1.5 text-[12px] text-ink-3">Loading…</span>
                          : mine.length ? (
                            <div className="flex flex-col gap-1">
                              {mine.map((n) => (
                                <button key={n.id} type="button" onClick={() => { setAttach(n); setNbOpen(false); }}
                                  className="truncate rounded-lg px-2 py-1.5 text-start text-[13px] text-ink-2 transition-colors hover:bg-veil/[0.08] hover:text-ink">
                                  <span className="text-ink-3">{NB_KIND_META[n.kind]?.label}</span> · {n.title}
                                </button>
                              ))}
                            </div>
                          ) : (
                            <span className="block px-1 py-1.5 text-[12px] leading-relaxed text-ink-3">
                              No published work yet — <button type="button" className="text-yin-ink hover:underline" onClick={() => nav("/studio")}>publish one in the Studio</button>. A post needs no attachment.
                            </span>
                          )}
                      </div>
                    ) : null}
                  </div>
                ) : null}
                {/* One trigger, so nothing has to be dropped on a phone — the old six-glyph strip
                    could not share the row with the counter and Post below 400px. */}
                <EmojiPicker onPick={insert} />
                {!busy ? <span aria-hidden className="ms-auto hidden shrink-0 text-[11.5px] text-ink-3 sm:inline">⌘/Ctrl + Enter</span> : null}
                <span aria-live="polite" className={cx(busy ? "ms-auto" : "ms-auto sm:ms-2", "shrink-0 text-[12px] tabular-nums",
                  left < 0 ? "font-bold text-rose-400" : left <= 20 ? "font-semibold text-yang-ink" : "text-ink-3")}>{left}</span>
                <svg viewBox="0 0 24 24" width="20" height="20" className="hidden shrink-0 -rotate-90 min-[400px]:block" aria-hidden>
                  <circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" strokeWidth="2" className="text-veil/15" />
                  <circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" strokeWidth="2"
                    strokeDasharray={`${Math.max(0, Math.min(1, text.length / CHAR_LIMIT)) * 56.5} 56.5`}
                    className={left < 0 ? "text-rose-400" : left <= 20 ? "text-yang-ink" : "text-yin-ink"} />
                </svg>
                <button type="button" onClick={post} disabled={empty || left < 0 || busy} aria-busy={busy}
                  className={cx("inline-flex h-9 shrink-0 items-center gap-1.5 rounded-pill px-4 text-sm font-bold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus",
                    empty || left < 0 || busy ? "cursor-not-allowed bg-veil/[0.07] text-ink-3" : "bg-yang text-on-accent shadow-sm hover:bg-yang-light")}>
                  {busy ? <span aria-hidden className="inline-block h-3.5 w-3.5 animate-spin rounded-full border-2 border-current border-t-transparent motion-reduce:animate-none" /> : null}
                  <span>{busy ? "Posting…" : "Post"}</span>
                </button>
              </div>
              <ArtaHint text={text} className="pt-2" />
            </>
          ) : null}
        </div>
      </div>
      <LibraryPicker open={picking} onClose={() => setPicking(false)} onConfirm={addMedia} max={MEDIA_MAX - media.length} />
    </div>
  );
}

/**
 * `embedded` — the landing page shows the real feed as its own proof. That instance must not act
 * like a page: a second `<h1>` and a nested `<main>` inside the shell's own `<main>` are both
 * document-structure errors that screen readers and search engines read literally, and the rail's
 * five backend calls are pure cost on a marketing page.
 */
/**
 * One post in focus (/works/?post=<id>) — where notifications and Arta's replies link. Shows the
 * post it answers above it, then the post with its replies open.
 */
function PostFocus({ id }: { id: number }) {
  const [data, setData] = useState<(FeedPostT & { parent: FeedPostT | null; mine?: number[]; hidden?: boolean }) | null>(null);
  const [gone, setGone] = useState(false);
  useEffect(() => {
    setData(null); setGone(false);
    getPost(id).then(setData).catch(() => setGone(true));
  }, [id]);
  if (gone) return <p className="border-b border-line px-4 py-4 text-[14px] text-ink-3">That post is no longer available. <Link to="/works/" className="text-yin-ink hover:underline">Back to the feed</Link></p>;
  if (!data) return <div className="border-b border-line"><PostSkeleton /></div>;
  const mine = new Set(data.mine || []);
  return (
    <section aria-label="Post" className="border-b-4 border-line">
      <div className="flex items-center justify-between border-b border-line/60 bg-space-2/40 px-4 py-2.5 text-[13px] font-medium text-ink-3">
        <span>Post</span>
        <Link to="/works/" className="font-semibold text-yin-ink hover:underline">Close</Link>
      </div>
      {data.parent ? (
        <div className="opacity-85">
          <FeedPost post={data.parent} hearted={mine.has(data.parent.id)} />
          <p className="px-4 pb-1.5 text-[12.5px] text-ink-3 sm:px-5">Replying to <Link to={`/u/${data.parent.author.slug}`} data-ay-skip="1" className="text-yin-ink hover:underline">@{data.parent.author.slug}</Link></p>
        </div>
      ) : null}
      <FeedPost
        key={data.id}
        post={data}
        hearted={mine.has(data.id)}
        openReplies
        onHiddenChange={(_id, nextHidden) => setData((cur) => (cur ? { ...cur, hidden: nextHidden } : cur))}
      />
    </section>
  );
}

export default function Feed({ initialKind, embedded = false }: { initialKind?: NbKind; embedded?: boolean }) {
  const nav = useNavigate();
  const loc = useLocation();
  const qs = new URLSearchParams(loc.search);
  const focusId = embedded ? 0 : Number(qs.get("post") || 0) || 0;
  const composeText = embedded ? "" : (qs.get("compose") || "").slice(0, 280);
  const [watching, setWatching] = useState<Set<number>>(new Set());
  const [kind, setKind] = useState<NbKind | "">(initialKind || "");
  // ALWAYS fetch the rail, embedded included. `useRail(!embedded)` handed the landing's embedded
  // feed EMPTY data while the portal below still CLAIMED the shell's right column — so the one page
  // where a visitor decides whether to stay showed a void between the header and the footer, and
  // the phone's interleaved copies vanished too. The old objection ("five extra calls on a
  // marketing page") is obsolete: fetchRail() is module-cached with a TTL and shares one in-flight
  // promise, so this and the shell's own RailDefaults cost ONE round of requests between them.
  const rail = useRail();
  const [items, setItems] = useState<FeedPostT[]>([]);
  const [hearted, setHearted] = useState<Set<number>>(new Set());
  const [next, setNext] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);
  const [more, setMore] = useState(false);
  // A failed request and an empty feed are different facts and must never render as the same screen —
  // see the load() catch below.
  const [failed, setFailed] = useState(false);
  const seq = useRef(0);
  const sentinel = useRef<HTMLDivElement>(null);


  // A kind shelf has no For-you/Following tabs (its header is ← + title), so entering one drops
  // any lingering "following" filter — otherwise it would keep filtering with no visible control.
  useEffect(() => { setKind(initialKind || ""); }, [initialKind]);

  const load = useCallback((cursor?: number) => {
    const mine = ++seq.current;
    if (!cursor) setLoading(true); else setMore(true);
    if (!cursor) setFailed(false);
    listPosts({ ...(kind ? { kind } : {}), sort: "new", ...(cursor ? { cursor } : {}) })
      .then((p) => {
        if (mine !== seq.current) return;
        setFailed(false);
        setItems((prev) => (cursor ? [...prev, ...p.items] : p.items));
        setNext(p.next);
        setHearted((prev) => {
          const ids = p.mine || [];
          return cursor ? new Set([...prev, ...ids]) : new Set(ids);
        });
      })
      // A FAILED request is not an empty feed. Clearing items and falling through to the empty state
      // told a member "Nothing here yet — publish the first work" when the truth was that the request
      // did not come back: the one screen that makes a reader think the platform is deserted, shown
      // precisely when it is unreachable. Record the failure and let the render say so, with a retry.
      .catch(() => { if (mine === seq.current && !cursor) { setItems([]); setNext(null); setFailed(true); } })
      .finally(() => { if (mine === seq.current) { setLoading(false); setMore(false); } });
  }, [kind]);

  useEffect(() => { load(); }, [load]);

  // Infinite scroll — no buttons, the timeline just continues.
  useEffect(() => {
    const el = sentinel.current;
    if (!el || next == null) return;
    const io = new IntersectionObserver((entries) => {
      if (entries.some((e) => e.isIntersecting) && !more) load(next);
    }, { rootMargin: "800px 0px" });
    io.observe(el);
    return () => io.disconnect();
  }, [next, more, load]);

  const meta = kind ? NB_KIND_META[kind] : null;
  // Where the phone timeline interleaves the rail modules (X puts "What's happening" a few posts
  // down). Clamped so short feeds still get them after the last post (they may stack there).
  const trendsIdx = Math.min(2, items.length - 1);
  const whoIdx = Math.min(12, items.length - 1);

  // Embedded (on the landing page) the column is a labelled region inside the shell's <main>, and
  // "Home" is an ordinary heading — the page above it already owns the document's one <h1>.
  const Col = embedded ? "section" : "main";
  const Title = embedded ? "h2" : "h1";

  return (
    <div className="mx-auto flex w-full max-w-[1076px] justify-center px-0 sm:px-4 lg:gap-7">
      {/* No side rules when embedded: the landing page already draws a card around this, and two
          borders 30px apart read as a rendering fault rather than as a column. */}
      <Col className={cx("w-full min-w-0 max-w-2xl border-line", !embedded && "sm:border-x", !isLoggedIn() ? "pb-28" : "pb-16 md:pb-0")}>
        {/* ONE TIMELINE (operator 2026-07-28). The For-you/Following tabs and the eleven-kind chip
            shelf are gone: a feed with almost no posts cannot fill two timelines, and a chip row
            that filters a near-empty list only ever shows a member an empty state they chose. A
            kind shelf still exists as its own route (/music, /datasets…), which is where a filter
            belongs — a destination, not a permanent control eating the top of every phone screen.
            What is left is X's secondary-column header: a title, and a back arrow on a shelf. */}
        {/* Under the bar, not behind it: the full-bleed header is 60px of fixed chrome, so a
            timeline header pinned at top-0 spends its whole life hidden by it (measured: 61px of it,
            i.e. all of it). */}
        {/* NOT on the landing page (operator 2026-08-21): that page already titles this section
            "Happening right now", so the embedded copy printed a second heading ("Home") — and a
            sticky one, pinned inside a bordered card it does not own. `embedded` renders the feed
            as proof, not as a destination; the header belongs to the destination. */}
        {embedded ? null : (
        <div className="sticky top-topbar z-10 border-b border-line bg-space-1/90 backdrop-blur-md">
          <div className="flex min-h-[52px] items-center">
            {meta ? (
              <div className="flex min-w-0 flex-1 items-center gap-1 px-2">
                <button type="button" onClick={() => { setKind(""); nav("/works"); }} aria-label="Back to the whole feed"
                  className="grid h-10 w-10 shrink-0 place-items-center rounded-full text-ink transition-colors hover:bg-veil/[0.06]">
                  <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden><path d="M19 12H5m7-7-7 7 7 7" /></svg>
                </button>
                <h1 className="truncate px-1 font-display text-[17px] font-bold tracking-tight text-ink">{meta.plural}</h1>
              </div>
            ) : (
              <Title className="flex min-w-0 flex-1 items-center px-4 font-display text-[17px] font-bold tracking-tight text-ink sm:px-5">Home</Title>
            )}
          </div>
        </div>
        )}

        {focusId > 0 ? <PostFocus id={focusId} /> : null}

        {/* Composer teaser */}
        {isLoggedIn() ? (
          <Composer initialText={composeText} onPosted={(p) => { setItems((cur) => [p, ...cur]); if (mentionsArta(p.body)) setWatching((cur) => new Set([...cur, p.id])); }} />
        ) : (
          <div className="flex items-center gap-3 border-b border-line bg-space-2/30 px-4 py-3.5 sm:px-5">
            <p className="text-[14px] text-ink-2">Every post is a notebook that ran. Run it again yourself.</p>
            <Button href="/login/" size="sm" className="ms-auto shrink-0">Join</Button>
          </div>
        )}

        {/* Phones: the open challenges ride as a swipe strip up top (the rail carries them on lg+) */}
        <ChallengesStrip items={rail.challenges} />

        {/* The timeline. On phones the rail modules interleave a few posts down, X-style. */}
        {loading ? (
          <div className="divide-y divide-line" role="status" aria-label="Loading the feed">{Array.from({ length: 5 }, (_, i) => <PostSkeleton key={i} media={i === 1 || i === 4} />)}</div>
        ) : items.length ? (
          <>
            <div className="divide-y divide-line">
              {items.map((p, i) => (
                <Fragment key={p.id}>
                  <FeedPost
                    post={p}
                    hearted={hearted.has(p.id)}
                    watchArta={watching.has(p.id)}
                    onDeleted={(id) => setItems((cur) => cur.filter((x) => x.id !== id))}
                    onHiddenChange={(id, nextHidden) => setItems((cur) => applyHiddenState(cur, id, nextHidden))}
                  />
                  {/* Phones get the same modules the rail carries on lg+, injected inline — and in the
                      SAME ORDER, which is why the instruments card rides with Who-to-follow down here
                      rather than with the trends block above. "The bottom card" has to mean the same
                      thing on a phone as it does on a desktop. */}
                  {i === trendsIdx ? <div className="flex flex-col gap-3 px-3 py-3 lg:hidden"><TodaysNewsCard items={rail.headlines} /><HappeningCard items={rail.topics} /></div> : null}
                  {i === whoIdx ? <div className="flex flex-col gap-3 px-3 py-3 lg:hidden"><WhoToFollowCard items={rail.who} /><NewsCard items={rail.news} /></div> : null}
                </Fragment>
              ))}
            </div>
            {next != null ? (
              <div ref={sentinel} className="py-6 text-center text-[13px] text-ink-3" aria-hidden>
                {more ? "Loading more…" : ""}
              </div>
            ) : (
              <div className="flex flex-col items-center gap-1.5 border-t border-line px-4 py-10 text-center">
                <span aria-hidden className="grid h-10 w-10 place-items-center rounded-full bg-yang/[0.12] text-yang-ink">
                  <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round"><path d="m5 12.5 4.5 4.5L19 7.5" /></svg>
                </span>
                <p className="text-[14px] font-semibold text-ink">You're all caught up</p>
                {isLoggedIn() ? <p className="text-[13px] text-ink-3">Got a question? <Link to="/works/?compose=%40arta%20" className="font-semibold text-yang-ink hover:underline">Ask Arta in public</Link></p> : null}
              </div>
            )}
          </>
        ) : (
          <div className="px-4 py-10">
            {failed ? (
              <EmptyState
                title="Couldn't load the feed"
                body="The request didn't come back. This is a connection problem, not an empty feed — nothing has been lost."
                action={<Button onClick={() => load()}>Try again</Button>}
              />
            ) : (
              <EmptyState
                title="Nothing here yet"
                body={meta ? `No ${meta.plural.toLowerCase()} have been published yet — the pool is waiting for the first entry.` : "The feed is brand new. Publish the first work."}
                action={isLoggedIn() ? <Button onClick={() => nav("/studio")}>Publish the first one</Button> : <Button href="/login/">Join to publish</Button>}
              />
            )}
            {/* Phones: an empty timeline still gets the discovery modules (the rail carries them on lg+) */}
            <div className="mt-6 flex flex-col gap-4 lg:hidden">
              <TodaysNewsCard items={rail.headlines} />
              <HappeningCard items={rail.topics} />
              <ChallengesCard items={rail.challenges} />
              <WhoToFollowCard items={rail.who} />
              <NewsCard items={rail.news} />
            </div>
          </div>
        )}
      </Col>

      {/* The right rail (lg+), X-style and deliberately short: challenges · what's happening ·
          who to follow · quick links. The price-of-energy card was pulled from the feed (operator
          2026-07-28) — commodity prices are an economy surface, so they belong with the challenges
          they fund, not beside somebody's post. Sticky, and it SCROLLS (each card is shrink-0 so an
          overflowing column scrolls instead of squashing cards). Phones get the same modules
          inline (above). */}
      {/* The feed's cards, in THE right column (RightRail.tsx). `mobile="none"` because a phone
          already gets these same modules interleaved between posts, a few posts down, X-style. */}
      {/* NOT when embedded: the landing is the page, this feed is just its proof. RailPortal's
          mount marks the shell column as filled even when every card inside resolves to null — so
          the embedded copy claiming it produced an EMPTY right column on the landing page. Skipping
          the portal lets the shell's own RailDefaults fill the column with these same cards, from
          the same cached fetch. */}
      {embedded ? null : (
        <RailPortal mobile="none">
          <TodaysNewsCard items={rail.headlines} />
          <HappeningCard items={rail.topics} />
          <ChallengesCard items={rail.challenges} />
          <WhoToFollowCard items={rail.who} />
          <NewsCard items={rail.news} />
        </RailPortal>
      )}
    </div>
  );
}


/** A post's text: @handles linked (MentionText) and bare https links clickable — the same for everyone. */
function LinkedText({ text }: { text: string }) {
  // No visible URLs in the feed (the user's rule): links are hidden at display, the stored text is untouched.
  return <MentionText text={stripLinks(text)} />;
}
