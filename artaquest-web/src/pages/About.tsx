import { useEffect, useState, type ReactNode } from "react";
import { Button, Card } from "../components/ui";
import { localePath } from "../lib/wp";
import founderPhoto from "../assets/founder.webp"; // WebP q82: 30 KB vs the 90 KB JPEG, same 540×938
import founderAvatar from "../assets/founder-avatar.jpg";
import { ABOUT_HERO_ASSETS, resolveAboutHero } from "./about-hero";
import {
  fetchFounderByline,
  resolveFounderByline,
  type FounderBylinePayload,
} from "./about-founder";
import { profileNameDir } from "../lib/profile-names";

/**
 * /about — what ArtaQuest is, who runs it, and the argument it is built on.
 *
 * Four audiences land here and want different things: a prospective member deciding whether to trust
 * the place, a journalist after the entity, a donor, and a CEO candidate deep-linked to `#founder`.
 *
 * Every factual claim here was checked against shipped code, because the page's whole argument is
 * that its claims are checkable. These were DELETED for failing that check and must not come back
 * without a code path behind them:
 * • "the small spread on buying and selling coins" — `Economy::sell` returns 503 while
 * `cashout_enabled()` is false, so the sell leg is not a live revenue source.
 * • "held in full reserve" — `Economy::reserve()` deliberately publishes the TRUE, possibly
 * under-collateralised ratio (Economy.php:791-794), and /reserve renders it live. Say the RATIO
 * is published; never say the coins are fully backed.
 * • "donations accepted only from independent individuals — never from governments, corporations…"
 * — implemented nowhere: no donor-class field, no screening, no refusal path in Funds.php.
 * • "No autoplay" — components/nbview.tsx:471 renders every unflagged teaser `autoPlay={!flagged}
 * muted loop`; only videos over the viewer's Motion-calm threshold render paused.
 * • "the only fee anywhere is a challenge entry" — Shop.php:73 prices goods in `price_coins` and
 * orders carry `coins_total`, so a printed book costs coins. The true form is "the only fee to
 * take part".
 * • "The full record on his profile →" — Profile.tsx renders a bio, counts and a post grid. There
 * is no career record there to link to.
 * • "Only the person who wrote the notebook can publish it here" — DELETED 2026-08-03, RESTORED in a
 * NARROWER form 2026-08-04. `Kernel::inspect` blocks on `owner_proven` (`KaggleId::verified_handle()`),
 * which proves control of the Kaggle account for works submitted since 2026-08-04 (earlier rows 9318,
 * 9319, 9321 carry no such item). Publishing is still the member's own emailed, passkey-signed decision.
 * • "it is checked" (the hate/fear line, read as happening at post time) — `Social::comment` and
 * `Notebook::comment` store comments with `modq = 1` and return; `Fearometer::process_queue` drains
 * the queue asynchronously. Say it is QUEUED and read, never already checked inline.
 * • "No scores, rankings, or hidden algorithms" — Games (`Games.php`) ships Elo leaderboards,
 * Competitions (`Competitions.php`) ships `competition/leaderboard`, and Economy (`Economy.php`)
 * ships standing/creator-ladder tiers. Keep claims scoped to what shipped code actually guarantees.
 */

/** A section heading + its anchor. `scroll-mt-24` clears the 60px sticky topbar plus air, so a jump
 *  lands the heading visible instead of tucked underneath it. */
function H2({ id, children, className = "" }: { id: string; children: ReactNode; className?: string }) {
  return (
    <h2 id={id} className={`scroll-mt-24 text-[clamp(1.5rem,3vw,2.05rem)] font-extrabold leading-tight tracking-tight ${className}`}>
      {children}
    </h2>
  );
}

/**
 * The founder's note — his own words, not one of them changed. Its English is hashed to the
 * hand-written Persian and Arabic (tools/about-i18n-gate.php).
 */
const FOUNDER: { label: string; body: string }[] = [
  {
    label: "Tehran, 1994",
    body: "I was born in Tehran on 15 February 1994. I have two sisters, and we were raised by a single mom who taught French and English. I love physics, and as a teenager I competed in Iran's national olympiads. I have lived most of my life abroad — across Malaysia, Turkey and Canada. I started teaching very young, and I learned that teaching something is the best way to understand it deeply.",
  },
  {
    label: "The climb",
    body: "I had one goal — to figure out how the universe works, and why — and I followed it upward. From gases to galaxies, then to circuits and information systems, then to machine intelligence, and finally to biological intelligence: the universe's masterpiece, the matter with the most degrees of freedom, the most conscious entity. That climb led me to artificial intelligence, and I moved to Montréal to study it for a PhD.",
  },
  {
    label: "Why I left the PhD",
    body: "I passed the qualifying exam, but the more I saw of how these systems are trained, the more they worried me. An AI is trained to minimise entropy — to collapse a world of possibilities into its single most likely answer. That makes it confident, often overconfident: it hands you that answer before you have even finished your question, and points everyone towards the same one. Slowly, this can weaken our ability to think for ourselves — and, by narrowing the variety that change depends on, it could even harm our evolution over time. The danger looked less like the science-fiction fear of machines taking over, and more like people quietly choosing to let the machine think for them. As a researcher, I had no answer to this. As a teacher, I thought I might. So I left the PhD and returned to education.",
  },
  {
    label: "What science cannot ask",
    body: "I helped found Neuromatch Academy, an online school for science. My most recent work was at the Center for Rigor, on how to make science itself more honest. Both taught me the same lesson. Science explains how the world works, but on its own it does not ask why — why we use what we learn, or who it serves. That question belongs to philosophy. Without it, science becomes only a tool — and that is how it earns its bad reputation: not because it is wrong, but because, without the why, it is so easily turned to domination and the suppression of people.",
  },
  {
    label: "Why ArtaQuest",
    body: "ArtaQuest grew from that: take the best free knowledge the world has already produced — on whatever people most need to learn — and give it an honest, focused home, free of propaganda, where anyone can learn it and think for themselves. I run it alone, on purpose: no employer, no funder, no organisation telling me what to teach. That keeps it honest, and keeps it on the mission I have set for my life — to expand everyone's creativity.",
  },
];

const HIGHLIGHTS: { title: string; body: string }[] = [
  {
    title: "Reproducible public notebooks",
    body: "Every post on the feed is a public Kaggle notebook that has been run, with its public record checked in the open and permanent citation links.",
  },
  {
    title: "Independent not-for-profit",
    body: "Run by the ArtaQuest Foundation with no employer, funder, or organisation dictating what is taught, and open public ledgers.",
  },
  {
    title: "Built to think for yourself",
    body: "Reading and publishing stay free — submit from a Kaggle account you proved you control, sign with your own device, and check every claim in the open.",
  },
];

export default function About() {
  const [heroFailed, setHeroFailed] = useState(false);
  const [founderPayload, setFounderPayload] = useState<FounderBylinePayload | null>(null);
  const [failedAvatarUrl, setFailedAvatarUrl] = useState<string | null>(null);

  useEffect(() => {
    const ctrl = new AbortController();
    let active = true;
    fetchFounderByline(ctrl.signal).then((data) => {
      if (active && data) setFounderPayload(data);
    });
    return () => {
      active = false;
      ctrl.abort();
    };
  }, []);

  const hero = resolveAboutHero(ABOUT_HERO_ASSETS, founderPhoto, heroFailed);
  const liveAvatar = typeof founderPayload?.avatar === "string" ? founderPayload.avatar.trim() : "";
  const byline = resolveFounderByline(
    founderPayload,
    founderAvatar,
    Boolean(liveAvatar && failedAvatarUrl === liveAvatar),
  );
  const bylineDir = profileNameDir({ nameLtr: byline.nameLtr, nameRtl: byline.nameRtl });

  return (
    <div className="@container flex flex-col gap-10 pb-12 @xl:gap-14">
      <section className="@container overflow-hidden rounded-card border border-line bg-space-2 p-6 @md:p-8 @xl:p-10">
        <div className="grid grid-cols-1 items-center gap-8 @md:grid-cols-12">
          <div className="flex flex-col gap-4 @md:col-span-7">
            <p className="text-[12px] font-semibold uppercase tracking-[0.14em] text-ink-2">
              About ArtaQuest
            </p>
            <h1 data-ay-skip="1" dir={bylineDir} className="text-[clamp(1.85rem,3.4vw+1rem,3rem)] font-extrabold leading-[1.1] tracking-tight text-ink">
              {byline.name}
            </h1>
            <p className="max-w-xl text-[17px] font-medium leading-relaxed text-ink-2">
              An open, independent notebook platform for science and education built so anyone can check work and think for themselves.
            </p>
            <p className="max-w-xl text-[15px] leading-relaxed text-ink-2">
              Founded as a not-for-profit home for reproducible research and learning, shaped by work across physics, machine intelligence, Neuromatch Academy, and the Center for Rigor.
            </p>
            <div className="mt-2 flex flex-col items-start gap-3">
              <div className="flex flex-wrap items-center gap-3">
                <Button href="/works/" size="lg">Open the feed</Button>
                <Button href="/donate/" variant="outline" size="lg">Support this work</Button>
              </div>
              <a
                href={localePath(byline.url)}
                className="inline-flex items-center gap-1.5 py-0.5 text-[14px] font-semibold text-ink-2 transition-colors hover:text-yin-ink hover:underline"
              >
                <span>Founder profile</span>
                <span aria-hidden="true" className="rtl:rotate-180">→</span>
              </a>
            </div>
          </div>

          <div className="@md:col-span-5">
            <figure className="mx-auto w-full max-w-sm overflow-hidden rounded-card border border-line bg-space-3 shadow-card @md:max-w-none">
              {hero.mode === "picture" ? (
                <picture>
                  <source type="image/webp" srcSet={hero.srcSet} sizes={hero.sizes} />
                  <img
                    src={hero.src}
                    width={hero.width}
                    height={hero.height}
                    loading="eager"
                    fetchPriority="high"
                    decoding="async"
                    alt={hero.alt}
                    onError={() => setHeroFailed(true)}
                    className={`block w-full object-cover ${hero.aspectClass}`}
                  />
                </picture>
              ) : (
                <img
                  src={hero.src}
                  width={hero.width}
                  height={hero.height}
                  loading="eager"
                  fetchPriority="high"
                  decoding="async"
                  alt={hero.alt}
                  className={`block w-full object-cover ${hero.aspectClass}`}
                />
              )}
              <figcaption className="border-t border-line px-4 py-2.5 text-[12px] leading-snug text-ink-2">
                {hero.caption}
              </figcaption>
            </figure>
          </div>
        </div>
      </section>

      <section aria-label="How ArtaQuest works" className="grid grid-cols-1 gap-4 @md:grid-cols-3 @xl:gap-6">
        {HIGHLIGHTS.map((item) => (
          <Card key={item.title} className="flex flex-col gap-2 p-5 @xl:p-6">
            <h2 className="text-[16px] font-bold leading-snug text-ink">{item.title}</h2>
            <p className="text-[14.5px] leading-relaxed text-ink-2">{item.body}</p>
          </Card>
        ))}
      </section>

      <section>
        <div className="flex items-center gap-4">
          <a
            href={localePath(byline.url)}
            aria-label={byline.name}
            data-ay-skip="1"
            className="block shrink-0 rounded-full border-2 border-yang/70 p-0.5 transition-colors hover:border-yang focus-visible:border-yang focus-visible:outline-none"
          >
            <img
              src={byline.avatar}
              width={48}
              height={48}
              loading="lazy"
              decoding="async"
              alt=""
              onError={() => {
                if (byline.avatar !== founderAvatar) setFailedAvatarUrl(byline.avatar);
              }}
              className="block h-12 w-12 rounded-full object-cover"
            />
          </a>
          <div>
            <H2 id="founder">From the founder</H2>
            <p className="text-[13px] text-ink-2">
              <a href={localePath(byline.url)} data-ay-skip="1" dir={bylineDir} className="hover:text-yin-ink hover:underline">{byline.name}</a> · Founder, ArtaQuest Foundation
            </p>
          </div>
        </div>

        <Card className="@container mt-6 border-s-2 border-s-yang p-6 @xl:p-9">
          <div data-aq-vocab-exempt="founder-note" className="space-y-6 text-[15.5px] leading-relaxed text-ink [text-wrap:pretty] @xl:space-y-7">
            {FOUNDER.map((p) => (
              <div key={p.label} className="@5xl:grid @5xl:grid-cols-[8rem_1fr] @5xl:gap-x-8">
                <p className="mb-1.5 text-[12px] font-semibold uppercase tracking-[0.14em] text-ink-2 @5xl:mb-0 @5xl:mt-1 @5xl:text-[12.5px]">{p.label}</p>
                <p className="max-w-[36rem]">{p.body}</p>
              </div>
            ))}
          </div>
          <p className="mt-6 font-display text-[21px] font-medium italic text-yang">— Arash</p>
        </Card>
      </section>

      <section className="@container rounded-card border border-line bg-gradient-to-br from-space-2 to-space-3 px-6 py-10 text-center @xl:px-10">
        <h2 className="mx-auto max-w-2xl text-[clamp(1.4rem,3vw,1.9rem)] font-bold leading-snug">
          We do not need to keep you happy — we need to keep you thinking
        </h2>
        <div className="mt-6 flex flex-col items-center gap-3">
          <Button href="/donate/" size="xl">Support this work</Button>
          <a href={localePath("/faq-contact/")} className="inline-block py-1.5 text-[14px] font-semibold text-ink-2 hover:text-yin-ink hover:underline">
            FAQ &amp; contact
          </a>
        </div>
      </section>
    </div>
  );
}
