import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";
import { useParams } from "react-router-dom";
import {
  ApiError, castAsk, castChat, castFeed, castRoom, castVote,
  type CastChatLine, type CastFeed, type CastQuestion, type CastRoomInfo,
} from "../lib/api";
import { isLoggedIn, localePath } from "../lib/wp";
import { Avatar, Button, EmptyState, ErrorNote, Input, PageHero, Segmented, cx } from "../components/ui";
import { LifePathChart } from "../components/cast/LifePathChart";
import type { LifePathPayload } from "../lib/life-path";
import { VIEWER_TZ, longInstant } from "../lib/booking-time";

/**
 * ArtaCast Live — one episode's audience room (/artacast/live/<key>/), linked from the YouTube
 * description and from the show page.
 *
 * The stream itself is on YouTube (embedded here when it exists). Beside it: a chat, and the
 * questions the audience wants the guest to answer. Everyone reads; members write — asking and
 * voting are signed-in acts because "one vote per person" needs a person (src/CastQA.php). The
 * questions are ranked by votes, the top ones are the host's queue, and the one the host is asking
 * now is shown ON AIR at the top.
 *
 * REALTIME = POLLING every POLL_MS while the tab is visible (slower when hidden), chat by
 * ?after=<last id> so a poll carries only what is new.
 *
 * ⚠️ `data-ay-skip="1"` on every member-authored word: chat and questions are not translated.
 */

const POLL_MS = 3000;
const POLL_HIDDEN_MS = 15000;
const CHAT_KEEP = 300;

function errText(e: unknown, fallback: string): string {
  return e instanceof ApiError && e.message ? e.message : fallback;
}

function signIn(path: string) {
  window.location.assign(`${localePath("/login/")}?redirect_to=${encodeURIComponent(path)}`);
}

function QuestionItem({ q, rank, canVote, onVote }: { q: CastQuestion; rank: number; canVote: boolean; onVote: (q: CastQuestion) => void }) {
  const onair = q.state === "onair";
  const answered = q.state === "answered";
  return (
    <li className={cx("flex items-start gap-3 rounded-card border px-3 py-2.5", onair ? "border-yang bg-yang/[0.08]" : "border-line bg-space-2", answered && "opacity-70")}>
      <button type="button" aria-pressed={q.voted} disabled={!canVote || q.mine || answered} onClick={() => onVote(q)}
        aria-label={q.voted ? "Take back your vote" : "Vote for this question"}
        className={cx("flex h-12 w-12 shrink-0 flex-col items-center justify-center rounded-field border text-[12px] font-bold tabular-nums transition-colors",
          q.voted || q.mine ? "border-yang bg-yang/15 text-yang" : "border-line text-ink-2 hover:border-yang hover:text-ink",
          (!canVote || answered) && "cursor-default")}>
        <span aria-hidden>▲</span>
        <span data-ay-skip="1">{q.votes}</span>
      </button>
      <div className="min-w-0 flex-1">
        <p className="text-[14px] leading-snug text-ink" data-ay-skip="1">{q.body}</p>
        <p className="mt-0.5 text-[12px] text-ink-3">
          {onair ? <span className="font-bold uppercase tracking-wide text-yang">On air now</span>
            : answered ? <span className="font-semibold">Answered</span>
            : <span data-ay-skip="1">#{rank}</span>}
          {" · "}<span data-ay-skip="1">{q.name}</span>{q.mine && " (you)"}
        </p>
      </div>
    </li>
  );
}

export default function ArtaCastLive() {
  const { key = "" } = useParams();
  const [room, setRoom] = useState<CastRoomInfo | null>(null);
  const [roomErr, setRoomErr] = useState("");
  const [chat, setChat] = useState<CastChatLine[]>([]);
  const [questions, setQuestions] = useState<CastQuestion[]>([]);
  const [onair, setOnair] = useState<CastQuestion | null>(null);
  const [live, setLive] = useState<CastFeed["live"] | null>(null);
  const [tab, setTab] = useState<"questions" | "chat">("questions");
  const [ask, setAsk] = useState("");
  const [line, setLine] = useState("");
  const [busy, setBusy] = useState<"" | "ask" | "chat">("");
  const [err, setErr] = useState("");
  const [stale, setStale] = useState(false);
  const last = useRef(0);
  const chatBox = useRef<HTMLDivElement | null>(null);
  const signedIn = isLoggedIn();
  const here = `/artacast/live/${encodeURIComponent(key)}/`;

  useEffect(() => {
    let stop = false;
    castRoom(key).then((r) => { if (!stop) { setRoom(r); setLive(r.live); document.title = `ArtaCast Live · ${r.guest.name} – ArtaQuest`; } })
      .catch((e) => { if (!stop) setRoomErr(e instanceof ApiError && e.status === 404 ? "There is no ArtaCast room at this address." : "The room couldn’t be loaded — try again in a moment."); });
    return () => { stop = true; };
  }, [key]);

  const poll = useCallback(async () => {
    try {
      const f = await castFeed({ key, after: last.current });
      setQuestions(f.questions);
      setOnair(f.onair);
      setLive(f.live);
      if (f.chat.length) {
        setChat((cur) => {
          const seen = new Set(cur.map((c) => c.id));
          return [...cur, ...f.chat.filter((c) => !seen.has(c.id))].slice(-CHAT_KEEP);
        });
      }
      last.current = Math.max(last.current, f.last || 0);
      setStale(false);
    } catch { setStale(true); }
  }, [key]);

  useEffect(() => {
    if (!room) return;
    let t = 0;
    let stop = false;
    const loop = async () => {
      await poll();
      if (stop) return;
      t = window.setTimeout(loop, document.visibilityState === "visible" ? POLL_MS : POLL_HIDDEN_MS);
    };
    void loop();
    const wake = () => { if (document.visibilityState === "visible") { window.clearTimeout(t); void loop(); } };
    document.addEventListener("visibilitychange", wake);
    return () => { stop = true; window.clearTimeout(t); document.removeEventListener("visibilitychange", wake); };
  }, [room, poll]);

  // Keep the chat pinned to the newest line unless the reader has scrolled up.
  useEffect(() => {
    const el = chatBox.current;
    if (!el) return;
    if (el.scrollHeight - el.scrollTop - el.clientHeight < 120) el.scrollTop = el.scrollHeight;
  }, [chat, tab]);

  async function submitAsk(e: FormEvent) {
    e.preventDefault();
    if (!ask.trim()) return;
    setBusy("ask"); setErr("");
    try { await castAsk(key, ask); setAsk(""); await poll(); }
    catch (e2) { setErr(errText(e2, "Your question couldn’t be sent.")); }
    finally { setBusy(""); }
  }
  async function submitChat(e: FormEvent) {
    e.preventDefault();
    if (!line.trim()) return;
    setBusy("chat"); setErr("");
    try { await castChat(key, line); setLine(""); await poll(); }
    catch (e2) { setErr(errText(e2, "That couldn’t be sent.")); }
    finally { setBusy(""); }
  }
  async function vote(q: CastQuestion) {
    const on = !q.voted;
    // Optimistic: the arrow lights at once; the next poll settles the count.
    setQuestions((cur) => cur.map((x) => (x.id === q.id ? { ...x, voted: on, votes: x.votes + (on ? 1 : -1) } : x)));
    try { const r = await castVote(key, q.id, on); setQuestions((cur) => cur.map((x) => (x.id === q.id ? { ...x, voted: r.voted, votes: r.votes } : x))); }
    catch (e2) { setErr(errText(e2, "Your vote couldn’t be counted.")); void poll(); }
  }

  if (roomErr) {
    return (
      <div className="mx-auto w-full max-w-[1076px] pb-12">
        <PageHero eyebrow="ArtaCast Live" title="Audience room" />
        <EmptyState title="Not found" body={roomErr} action={<Button href={localePath("/artacast/")}>About ArtaCast</Button>} />
      </div>
    );
  }
  if (!room) {
    return <div className="mx-auto w-full max-w-[1076px] p-5 text-[13px] text-ink-2" role="status">Loading the room…</div>;
  }

  const g = room.guest as CastRoomInfo["guest"] & { life_path?: LifePathPayload | null };
  const st = live?.state || "";
  const vid = live?.video_id || "";
  const showEmbed = !!vid && ["ready", "starting", "live", "complete"].includes(st);
  const canWrite = signedIn && room.writable;
  const open = questions.filter((q) => q.state === "open" || q.state === "onair");
  const done = questions.filter((q) => q.state === "answered");
  const stateWords: Record<string, string> = {
    live: "Live now", starting: "Starting…", ready: "Scheduled", complete: "Aired", off: "Scheduled", pending: "Scheduled", failed: "Scheduled",
  };

  return (
    <div className="flex flex-col gap-5 pb-12">
      <div className="mx-auto w-full max-w-[1076px]">
        <PageHero eyebrow="ArtaCast Live" title={<span data-ay-skip="1">{g.name}</span>}
          lede={<>
            <span data-ay-skip="1">{[g.department, g.honor ? `${g.honor} student` : "", g.university].filter(Boolean).join(" · ")}</span>
            {g.topic && <> — <span data-ay-skip="1">“{g.topic}”</span></>}
          </>} />
      </div>
      <div className="mx-auto flex w-full max-w-[1076px] flex-col gap-4 lg:flex-row lg:items-start">
        <main className="flex min-w-0 flex-col gap-4 lg:flex-[3]">
          <section className="overflow-hidden rounded-card border border-line bg-space-2" aria-label="The stream">
            {showEmbed ? (
              <div className="relative aspect-video w-full bg-black">
                <iframe className="absolute inset-0 h-full w-full" src={`https://www.youtube.com/embed/${encodeURIComponent(vid)}?autoplay=0&rel=0`}
                  title={`ArtaCast with ${g.name}`} allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowFullScreen />
              </div>
            ) : (
              <div className="grid aspect-video w-full place-items-center bg-space p-6 text-center">
                <div>
                  {g.photo ? <img src={g.photo} alt="" className="mx-auto h-24 w-24 rounded-full object-cover ring-2 ring-yang/60" /> : <Avatar name={g.name} className="mx-auto h-24 w-24 text-[28px]" />}
                  <p className="mt-3 text-[15px] font-semibold text-ink">The live stream appears here when it is scheduled.</p>
                  <p className="mt-1 text-[13px] text-ink-2">Meanwhile, send your questions — the most-voted ones go to the host.</p>
                </div>
              </div>
            )}
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3 text-[13px]">
              <span className={cx("inline-flex h-6 items-center rounded-pill px-2 text-[11.5px] font-bold uppercase tracking-wide", st === "live" ? "bg-yang text-on-accent" : "bg-yang/15 text-yang")}>{stateWords[st] || "Coming up"}</span>
              {room.start_ts > 0 && <span className="text-ink-2" data-ay-skip="1">{longInstant(room.start_ts, VIEWER_TZ)}</span>}
              {live?.watch_url && <a className="font-semibold underline" href={live.watch_url} target="_blank" rel="noreferrer">Watch on YouTube</a>}
              <a className="underline" href={live?.channel || "https://www.youtube.com/@artafather"} target="_blank" rel="noreferrer">@artafather</a>
              {room.moderator && <span className="text-ink-3">· you moderate this room from the meeting</span>}
            </div>
          </section>

          {onair && (
            <section className="rounded-card border border-yang bg-yang/[0.08] p-4" aria-live="polite" aria-label="On air">
              <p className="text-[11.5px] font-bold uppercase tracking-wide text-yang">The host is asking</p>
              <p className="mt-1 text-[17px] font-semibold leading-snug text-ink" data-ay-skip="1">{onair.body}</p>
              <p className="mt-1 text-[12px] text-ink-3"><span data-ay-skip="1">{onair.name}</span> · <span data-ay-skip="1">{onair.votes}</span> votes</p>
            </section>
          )}

          {g.life_path && g.life_path.points.length > 0 && (
            <LifePathChart
              birthDate={g.life_path.birth_date}
              points={g.life_path.points}
              knots={g.life_path.knots}
              currentYear={g.life_path.current_year}
              visibility={g.life_path.visibility}
              guestName={g.name}
            />
          )}

          {(g.bio || room.host) && (
            <section className="rounded-card border border-line bg-space-2 p-4" aria-label="About the guest">
              <h2 className="text-[14px] font-semibold text-ink">About <span data-ay-skip="1">{g.name}</span></h2>
              {g.bio && <p className="mt-2 whitespace-pre-line text-[13.5px] leading-relaxed text-ink-2" data-ay-skip="1">{g.bio}</p>}
              {room.host && <p className="mt-2 text-[12.5px] text-ink-3">Hosted by <span data-ay-skip="1">{room.host.name}</span> · <a className="underline" href={localePath("/artacast/")}>Apply to be a guest</a></p>}
            </section>
          )}
        </main>

        <aside className="flex min-w-0 flex-col gap-3 lg:sticky lg:top-4 lg:flex-[2]" aria-label="Audience">
          <div className="flex items-center justify-between gap-2">
            <Segmented label="Show" value={tab} onChange={(v) => setTab(v === "chat" ? "chat" : "questions")}
              options={[{ value: "questions", label: `Questions${open.length ? ` · ${open.length}` : ""}` }, { value: "chat", label: "Chat" }]} />
            {stale && <span className="text-[12px] text-ink-3" role="status">Reconnecting…</span>}
          </div>
          {err && <ErrorNote>{err}</ErrorNote>}
          {!room.writable && room.closed_note && <p className="rounded-card border border-line bg-space-2 px-3 py-2 text-[13px] text-ink-2">{room.closed_note}</p>}
          {!signedIn && room.writable && (
            <div className="rounded-card border border-line bg-space-2 p-3 text-[13px] text-ink-2">
              Sign in to ask a question, vote and chat — one vote per person, so every vote counts.
              <div className="mt-2"><Button size="sm" onClick={() => signIn(here)}>Sign in</Button></div>
            </div>
          )}

          {tab === "questions" ? (
            <>
              {canWrite && (
                <form onSubmit={(e) => void submitAsk(e)} className="flex gap-2">
                  <Input value={ask} maxLength={280} placeholder="Ask the guest something…" aria-label="Your question" className="min-w-0 flex-1" onChange={(e) => setAsk(e.target.value)} />
                  <Button type="submit" disabled={busy === "ask" || ask.trim().length < 8}>{busy === "ask" ? "…" : "Ask"}</Button>
                </form>
              )}
              {open.length === 0 && done.length === 0 ? (
                <p className="rounded-card border border-dashed border-line px-3 py-4 text-center text-[13px] text-ink-2">No questions yet — be the first.</p>
              ) : (
                <ol className="flex flex-col gap-2">
                  {open.map((q, i) => <QuestionItem key={q.id} q={q} rank={i + 1} canVote={canWrite} onVote={(x) => void vote(x)} />)}
                </ol>
              )}
              {done.length > 0 && (
                <details className="text-[13px]">
                  <summary className="cursor-pointer text-ink-2">Answered · <span data-ay-skip="1">{done.length}</span></summary>
                  <ol className="mt-2 flex flex-col gap-2">{done.map((q, i) => <QuestionItem key={q.id} q={q} rank={i + 1} canVote={false} onVote={() => undefined} />)}</ol>
                </details>
              )}
            </>
          ) : (
            <section className="flex flex-col rounded-card border border-line bg-space-2" aria-label="Chat">
              <div ref={chatBox} className="flex h-[420px] flex-col gap-1.5 overflow-y-auto p-3" aria-live="polite">
                {chat.length === 0 ? <p className="m-auto text-[13px] text-ink-3">Say hello.</p> : chat.map((c) => (
                  <p key={c.id} className="text-[13.5px] leading-snug">
                    <span className={cx("font-semibold", c.mine ? "text-yang" : "text-ink")} data-ay-skip="1">{c.name}</span>{" "}
                    <span className="text-ink-2" data-ay-skip="1">{c.body}</span>
                  </p>
                ))}
              </div>
              {canWrite && (
                <form onSubmit={(e) => void submitChat(e)} className="flex gap-2 border-t border-line p-2">
                  <Input value={line} maxLength={300} placeholder="Write to the room…" aria-label="Chat message" className="min-w-0 flex-1" onChange={(e) => setLine(e.target.value)} />
                  <Button type="submit" disabled={busy === "chat" || !line.trim()}>{busy === "chat" ? "…" : "Send"}</Button>
                </form>
              )}
            </section>
          )}
        </aside>
      </div>
    </div>
  );
}
