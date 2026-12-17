import { MILESTONES } from "../lib/cast-frame";
import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from "react";
import { RailPortal } from "../components/RightRail";
import {
  ApiError, bookSlots, castAccept, castConfirm, castFinal, castFinalYoutube, castFinish, castHostOpen, castInbox, castInvite, castPage, castPhoto, castSave,
  castSchedule, castVolunteer, castWithdraw,
  type BookRule, type CastLive, type CastPage, type CastRequest, type CastSide, type CastRow,
} from "../lib/api";
import { isLoggedIn, localePath } from "../lib/wp";
import {
  Avatar, Button, ConfirmDialog, EmptyState, ErrorNote, Field, IconButton, Input, LinkButton, PageHero,
  Segmented, Select, Textarea, cx,
} from "../components/ui";
import { CastFrame, CastThumb, type PreviewData } from "../components/cast/CastPreview";
import { LifePathChart, LifePathEditor } from "../components/cast/LifePathChart";
import { SavedTranscriptViewer } from "../components/cast/TranscriptPanel";
import {
  ARASH_WORKED_EXAMPLE,
  type LifePathPayload,
  type LifePathPoint,
  type LifePathVisibility,
} from "../lib/life-path";
import { getLifePath, saveLifePath } from "../lib/life-path-api";
import { sendForFinishing, sendIso, sendState, storedEpisodes, subscribeSend, type SendState, type Sidecar } from "../lib/episode-upload";
import { deleteRecording } from "../lib/episode-store";
import { CheckGlyph, ChevronGlyph, DayGrid, GlobeGlyph, GridSkeleton, WeekdayStrip } from "../components/cast/grid";
import {
  VIEWER_TZ, addMonths, clockOnly, dayHeading, dayHeadingLong, dayKey, longInstant, minKey, monthLabel, monthOf, zoneName,
} from "../lib/booking-time";
import { confirmDialogCopy, hostLayout, hostRowActions, isLegacyRow } from "./artacast-host";

/**
 * ArtaCast — "come on the show".
 *
 * SINCE 2026-12 THE SHOW IS ACADEMIC: the host interviews successful people in academia — first,
 * Bilkent University's Honor and High Honor students. A student applies (photo, name, university,
 * department, honour standing, topic, short bio), the host confirms, the student books a time, and
 * the booking schedules a live stream on the ArtaFather YouTube channel with an audience room
 * (/artacast/live/<key>) where viewers ask and vote on questions. That path is AcademicApplication
 * below. The couples format that follows is kept for the rows created before the change.
 *
 * The host talks with couples about how they stayed together. This page is the whole of a couple's
 * side of that: ONE of them asks, enters the few facts the episode frame airs for BOTH of them,
 * invites the other with a single-use link, watches the thumbnail and the frame take shape as they
 * type, and takes a recording slot out of the host's published hours. The slot is an ordinary
 * ArtaMeet with the host and both of them on it.
 *
 * FOUR READERS, ONE FILE:
 *   · a stranger — the show, a demo frame, and "sign in to ask"
 *   · the one who asked (role 'a') — both forms, the invitation, the preview, the calendar
 *   · their partner (role 'b') — their own form, the preview, the booked time
 *   · the host — recording hours and the inbox of requests, each with its frame
 *
 * ⚠️ AUTOSAVE, NEVER A SAVE BUTTON. Every field is written 700ms after the last keystroke, and the
 * server merges only the keys sent — so the two of them can fill the form from two devices at once
 * without one blanking the other. The preview reads the LOCAL form, so it moves on every keystroke,
 * not on every save.
 *
 * ⚠️ `data-ay-skip="1"` on every member-authored word and every formatted date or clock.
 */

const AUTOSAVE_MS = 700;
const PHOTO_EDGE = 1600;
const ROWS_MAX = MILESTONES;
const LINK_HIT = "inline-flex min-h-[40px] items-center";

type CastRequestWithLifePath = CastRequest & {
  birth_date?: string;
  life_path?: LifePathPayload | null;
};

const EMPTY_SIDE: CastSide = { name: "", subtitle: "", born: "", place: "", photo: "", rows: [] };

/** The demo couple a stranger sees — fictional, the kit's own sample names. */
const DEMO: PreviewData = {
  a: { name: "Mohammadreza Hosseinzadeh", subtitle: "Master baker", born: "1951-05-09", place: "Tabriz", photo: "", rows: [{ y: 1975, l: "Opened the bakery" }, { y: 1998, l: "First grandchild" }] },
  b: { name: "Ana Costa", subtitle: "Head nurse", born: "1953-02-14", place: "Porto", photo: "", rows: [{ y: 1984, l: "Head nurse, São João" }] },
  married_y: 1979,
  hostPhoto: "",
};

function errText(e: unknown, fallback: string): string {
  return e instanceof ApiError && e.message ? e.message : fallback;
}
function signInTo(path: string) {
  window.location.assign(`${localePath("/login/")}?redirect_to=${encodeURIComponent(path)}`);
}

/** A picked file → a JPEG data URL no longer than PHOTO_EDGE on its long side. A phone photograph
 *  is 12 MB and 4000px; the frame needs 912. Shrinking here keeps the upload under the server's
 *  cap and makes the preview appear at once. */
async function fileToDataUrl(file: File): Promise<string> {
  const url = URL.createObjectURL(file);
  try {
    const img = await new Promise<HTMLImageElement>((resolve, reject) => {
      const i = new Image();
      i.onload = () => resolve(i);
      i.onerror = () => reject(new Error("unreadable"));
      i.src = url;
    });
    const s = Math.min(1, PHOTO_EDGE / Math.max(img.naturalWidth, img.naturalHeight));
    const w = Math.max(1, Math.round(img.naturalWidth * s)), h = Math.max(1, Math.round(img.naturalHeight * s));
    const c = document.createElement("canvas");
    c.width = w; c.height = h;
    const ctx = c.getContext("2d");
    if (!ctx) throw new Error("no canvas");
    ctx.drawImage(img, 0, 0, w, h);
    return c.toDataURL("image/jpeg", 0.88);
  } finally {
    URL.revokeObjectURL(url);
  }
}

/** The side fields the server merges — never the photo, which has its own call. */
function sideFields(s: CastSide) {
  return { name: s.name, subtitle: s.subtitle, born: s.born, place: s.place, rows: s.rows };
}

/* ───────────────────────── the form pieces ───────────────────────── */

function PhotoField({ side, value, busy, onFile }: { side: "a" | "b"; value: string; busy: boolean; onFile: (f: File) => void }) {
  const ref = useRef<HTMLInputElement | null>(null);
  return (
    <div className="flex items-center gap-3">
      {value
        ? <img src={value} alt="" className="h-16 w-24 shrink-0 rounded-card object-cover" />
        : <span aria-hidden className="grid h-16 w-24 shrink-0 place-items-center rounded-card border border-dashed border-line text-[12px] text-ink-3">No photo</span>}
      <div className="min-w-0">
        <Button variant="outline" size="sm" disabled={busy} onClick={() => ref.current?.click()}>
          {busy ? "Uploading…" : value ? "Change photo" : "Choose a photo"}
        </Button>
        <p className="mt-1 text-[12px] leading-snug text-ink-3">{value ? "Your profile picture, unless you choose another." : "A clear picture of the face."}</p>
      </div>
      <input ref={ref} type="file" accept="image/jpeg,image/png,image/webp" className="hidden" aria-label={`Photo for ${side === "a" ? "you" : "your partner"}`}
        onChange={(e) => { const f = e.target.files?.[0]; if (f) onFile(f); e.target.value = ""; }} />
    </div>
  );
}

/** EXACTLY three milestones, always shown: the two rails must run in step, so nobody adds or
 *  removes a row — they fill the three. A blank row is simply not finished yet. */
function RowsEditor({ rows, onChange }: { rows: CastRow[]; onChange: (r: CastRow[]) => void }) {
  const fixed = Array.from({ length: ROWS_MAX }, (_, i) => rows[i] || { y: 0, l: "" });
  const set = (i: number, patch: Partial<CastRow>) => onChange(fixed.map((r, j) => (j === i ? { ...r, ...patch } : r)));
  return (
    <div className="flex flex-col gap-2">
      {fixed.map((r, i) => (
        <div key={i} className="flex items-center gap-2">
          <span className="w-4 shrink-0 text-center text-[12px] text-ink-3" aria-hidden data-ay-skip="1">{i + 1}</span>
          <Input inputMode="numeric" value={r.y || ""} placeholder="Year" aria-label={`Milestone ${i + 1} year`} className="w-24 shrink-0 tabular-nums"
            onChange={(e) => set(i, { y: Number(e.target.value.replace(/\D/g, "").slice(0, 4)) || 0 })} />
          <Input value={r.l} placeholder="What happened" aria-label={`Milestone ${i + 1}`} maxLength={40} className="min-w-0 flex-1"
            onChange={(e) => set(i, { l: e.target.value })} />
        </div>
      ))}
    </div>
  );
}

function SideForm({ who, side, photoBusy, onChange, onFile, sideKey }: {
  who: string; side: CastSide; photoBusy: boolean; sideKey: "a" | "b";
  onChange: (s: CastSide) => void; onFile: (f: File) => void;
}) {
  return (
    <div className="flex flex-col gap-4">
      <Field label="Photo" required>
        <PhotoField side={sideKey} value={side.photo} busy={photoBusy} onFile={onFile} />
      </Field>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Name" required>
          <Input value={side.name} maxLength={60} placeholder={who === "you" ? "Your full name" : "Their full name"} onChange={(e) => onChange({ ...side, name: e.target.value })} />
        </Field>
        <Field label="One line" required hint="Airs under the name — “Master baker”.">
          <Input value={side.subtitle} maxLength={40} placeholder="Master baker" onChange={(e) => onChange({ ...side, subtitle: e.target.value })} />
        </Field>
      </div>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Date of birth" required>
          <Input type="date" value={side.born} max={new Date().toISOString().slice(0, 10)} onChange={(e) => onChange({ ...side, born: e.target.value })} />
        </Field>
        <Field label="Place of birth" optional>
          <Input value={side.place} maxLength={40} placeholder="Tabriz" onChange={(e) => onChange({ ...side, place: e.target.value })} />
        </Field>
      </div>
      <Field label="Three milestones" required hint="A year and a few words each — the story is told in these, his turn, then hers.">
        <RowsEditor rows={side.rows} onChange={(rows) => onChange({ ...side, rows })} />
      </Field>
    </div>
  );
}

/* ───────────────────────── the calendar ───────────────────────── */

/** ArtaCast episodes are booked at least 60 min ahead (Booking::SHOW_MIN_LEAD_S): the relay VM
 *  starts 35 min before, and a cold VM can need ~2× longer. */
const ARTACAST_MIN_LEAD_S = 3600;

function TimePicker({ hostSlug, hostName, rule, onBook, guests = "both" }: {
  hostSlug: string; hostName: string; rule: BookRule; onBook: (start: number) => Promise<void>; guests?: "both" | "you";
}) {
  const [starts, setStarts] = useState<number[] | null>(null);
  const [failed, setFailed] = useState(false);
  const [answered, setAnswered] = useState(0);
  const [now, setNow] = useState(() => Math.round(Date.now() / 1000));
  // Server clock minus browser clock, from the `now` every book/slots answer carries, so the live
  // 60-minute filter below follows the clock the server will judge the booking by.
  const [skew, setSkew] = useState(0);
  const [month, setMonth] = useState(() => monthOf(dayKey(Math.round(Date.now() / 1000), VIEWER_TZ)));
  const [day, setDay] = useState("");
  const [picked, setPicked] = useState(0);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState("");
  const seq = useRef(0);
  const tz = VIEWER_TZ;
  const hostTz = rule.tz || "";

  useEffect(() => {
    const t = window.setInterval(() => setNow(Math.round(Date.now() / 1000)), 60000);
    return () => window.clearInterval(t);
  }, []);

  /** Follow `next` to the end of the window: one answer is 400 OFFERED instants, not the horizon. */
  const load = useCallback((quiet = false) => {
    const mine = ++seq.current;
    const from = Math.round(Date.now() / 1000);
    const to = from + Math.max(1, Math.min(90, Number(rule.horizon_d) || 21)) * 86400;
    if (!quiet) { setStarts(null); setAnswered(0); }
    setFailed(false);
    const all: number[] = [];
    const walk = (cursor: number, page: number): Promise<number> =>
      bookSlots({ user: hostSlug, type: rule.slug, from: cursor, to }).then((r) => {
        if (mine !== seq.current) return 0;
        all.push(...r.starts);
        if (r.now > 0) setSkew(r.now - Math.round(Date.now() / 1000));
        return r.next && r.next > cursor && page + 1 < 12 ? walk(r.next, page + 1) : r.to;
      });
    walk(from, 0)
      .then((reached) => { if (mine !== seq.current) return; setStarts(all.slice().sort((a, b) => a - b)); setAnswered(reached); })
      .catch(() => { if (mine !== seq.current || quiet) return; setStarts(null); setFailed(true); });
  }, [hostSlug, rule.slug, rule.horizon_d]);

  useEffect(() => { load(); }, [load]);

  // THE 60-MINUTE FLOOR, kept live. The server (Booking::bounds) already leaves out ArtaCast starts
  // less than an hour ahead, but a page left open ages: a start that was fine when it loaded can
  // slide inside the floor. Drop those here as the minute clock ticks, so none is ever offered.
  const leadFloor = now + skew + ARTACAST_MIN_LEAD_S;
  const groups = useMemo(() => {
    const out: { key: string; starts: number[] }[] = [];
    for (const ts of starts || []) {
      if (ts < leadFloor) continue;
      const key = dayKey(ts, tz);
      const last = out[out.length - 1];
      if (last && last.key === key) { last.starts.push(ts); continue; }
      out.push({ key, starts: [ts] });
    }
    return out;
  }, [starts, tz, leadFloor]);
  const dayMap = useMemo(() => new Map(groups.map((g) => [g.key, g.starts])), [groups]);
  const monthsWithSlots = useMemo(() => new Set(groups.map((g) => monthOf(g.key))), [groups]);

  const todayKey = dayKey(now, tz);
  const horizonD = Math.max(1, Math.min(90, Number(rule.horizon_d) || 21));
  const ruleHorizonKey = dayKey(now + horizonD * 86400, tz);
  const horizonKey = answered > 0 ? minKey(ruleHorizonKey, dayKey(answered, tz)) : ruleHorizonKey;
  const activeKey = (picked ? dayKey(picked, tz) : day) || groups[0]?.key || "";
  const active = dayMap.get(activeKey) || [];
  useEffect(() => { if (activeKey) setMonth(monthOf(activeKey)); }, [activeKey]);

  const nextMonth = addMonths(month, 1);
  const laterMonth = Array.from(monthsWithSlots).sort().find((m) => m > month) || "";
  const prevBlocked = month <= monthOf(todayKey);
  const nextBlocked = `${nextMonth}-01` > horizonKey;
  const empty = starts !== null && !failed && groups.length === 0;

  // A time picked earlier can slide inside the floor while the page sits open; it is no longer on offer.
  const pickedLive = picked > 0 && picked >= leadFloor ? picked : 0;
  useEffect(() => { if (picked > 0 && picked < leadFloor) setPicked(0); }, [picked, leadFloor]);

  async function book() {
    if (!pickedLive) return;
    setBusy(true); setErr("");
    try {
      await onBook(pickedLive);
    } catch (e) {
      // too_soon carries the server's own reason — for ArtaCast, the 60-minute floor — so show it
      // rather than the generic "may have just gone", which would send the guest looking for a clash.
      setErr(e instanceof ApiError && e.code === "too_soon" && e.message
        ? e.message
        : errText(e, "That time couldn’t be booked — it may have just gone. Here is what is still free."));
      setPicked(0);
      load(true);
    } finally { setBusy(false); }
  }

  return (
    <div>
      <div className="mb-3 rounded-card border border-yang/30 bg-yang/[0.07] px-3 py-2 text-center">
        <p className="flex flex-wrap items-center justify-center gap-x-2 text-[13.5px] font-semibold text-ink">
          <span className="text-yang"><GlobeGlyph /></span>
          <span>Times shown in</span>
          <span data-ay-skip="1">{tz}</span>
          <span className="font-normal text-ink-2" data-ay-skip="1">({zoneName(now, tz)} · {clockOnly(now, tz)} now)</span>
        </p>
        <p className="mt-0.5 text-[12.5px] text-ink-2">
          That is your own zone{hostTz && hostTz !== tz && <> · <span data-ay-skip="1">{hostName}</span> is on <span data-ay-skip="1">{clockOnly(now, hostTz)}</span></>}
        </p>
      </div>

      {failed && (
        <ErrorNote>Couldn’t load the free times. <button type="button" className="font-semibold underline" onClick={() => load()}>Try again</button></ErrorNote>
      )}
      {empty ? (
        <EmptyState title={<>No free times in the next <span data-ay-skip="1">{horizonD}</span> days</>}
          body="Nothing is open that far ahead. Your request is saved — look again in a day or two; a slot frees the moment something moves."
          action={<Button variant="outline" onClick={() => load()}>Look again</Button>} />
      ) : (
        <div className="md:flex md:items-start md:gap-5">
          <div className="md:min-w-0 md:flex-1">
            <div className="flex h-10 items-center justify-between">
              <h3 className="text-[18px] font-bold text-ink"><time dateTime={month} data-ay-skip="1">{monthLabel(month)}</time></h3>
              <div className="flex items-center gap-1">
                <IconButton label="Previous month" className="h-10 w-10" disabled={prevBlocked} onClick={() => setMonth(addMonths(month, -1))}><ChevronGlyph back /></IconButton>
                <IconButton label="Next month" className="h-10 w-10" disabled={nextBlocked} onClick={() => setMonth(nextMonth)}><ChevronGlyph /></IconButton>
              </div>
            </div>
            <WeekdayStrip />
            {starts === null && !failed ? (
              <><GridSkeleton /><p className="mt-3 text-[13px] text-ink-2">Finding the host’s free times…</p></>
            ) : (
              <div className="relative">
                <DayGrid month={month} dayMap={dayMap} todayKey={todayKey} horizonKey={horizonKey} selected={activeKey}
                  onChoose={(k) => { setDay(k); setErr(""); if (picked && dayKey(picked, tz) !== k) setPicked(0); }} onMonth={setMonth} />
                {!failed && !monthsWithSlots.has(month) && (
                  <div className="pointer-events-none absolute inset-0 grid place-items-center">
                    <div className="pointer-events-auto rounded-card border border-line bg-space-2/95 px-4 py-3 text-center backdrop-blur">
                      <p className="text-[13px] text-ink-2">Nothing free in <span data-ay-skip="1">{monthLabel(month, false)}</span></p>
                      {laterMonth && <LinkButton className={LINK_HIT} onClick={() => setMonth(laterMonth)}>See <span data-ay-skip="1">{monthLabel(laterMonth, false)}</span></LinkButton>}
                    </div>
                  </div>
                )}
              </div>
            )}
          </div>
          <div className="mt-4 border-t border-line pt-4 md:mt-0 md:w-[210px] md:shrink-0 md:border-l md:border-t-0 md:ps-5 md:pt-0">
            <h3 className="text-[14px] font-semibold text-ink">
              {activeKey ? <><span className="md:hidden" data-ay-skip="1">{dayHeading(activeKey, false)}</span><span className="hidden md:inline" data-ay-skip="1">{dayHeadingLong(activeKey)}</span></> : "Pick a day"}
            </h3>
            {err && <div className="mt-3" role="status"><ErrorNote>{err}</ErrorNote></div>}
            <div className="mt-3">
              {active.length > 0 ? (
                <div className="grid grid-cols-3 gap-2 md:max-h-[444px] md:grid-cols-1 md:gap-1.5 md:overflow-y-auto md:pe-1">
                  {active.map((ts) => {
                    const on = ts === picked;
                    return (
                      <button key={ts} type="button" aria-pressed={on} onClick={() => { setPicked(ts); setErr(""); }}
                        className={cx("h-12 rounded-field border text-[15px] font-semibold tabular-nums transition-colors duration-150 md:h-11 md:text-[14.5px]",
                          on ? "border-yang bg-yang text-on-accent" : "border-line text-ink-2 hover:border-yin-ink hover:text-ink")}>
                        <span data-ay-skip="1">{clockOnly(ts, tz)}</span>
                      </button>
                    );
                  })}
                </div>
              ) : starts === null ? null : (
                <p className="text-[13px] text-ink-2">Choose a day with a gold circle.</p>
              )}
            </div>
          </div>
        </div>
      )}

      {pickedLive > 0 && (
        <section aria-label="The time you pick" className="mt-4 rounded-card border border-yang/40 bg-yang/[0.06] p-4">
          <p className="text-[15px] font-semibold text-ink" data-ay-skip="1">{longInstant(picked, tz)}</p>
          {hostTz && hostTz !== tz && (
            <p className="mt-1 text-[12.5px] text-ink-2">which is <span data-ay-skip="1">{clockOnly(picked, hostTz)}</span> for <span data-ay-skip="1">{hostName}</span> in <span data-ay-skip="1">{hostTz}</span></p>
          )}
          <p className="mt-1 text-[12.5px] text-ink-2">
            {guests === "you"
              ? <>The interview runs about <span data-ay-skip="1">{rule.minutes}</span> minutes, as an ArtaMeet call with the host, streamed live to YouTube when the host starts it.</>
              : <>The recording runs about <span data-ay-skip="1">{rule.minutes}</span> minutes, as an ArtaMeet call with the host and both of you.</>}
          </p>
          <div className="mt-3 flex flex-wrap items-center gap-3">
            <Button onClick={() => void book()} disabled={busy}>{busy ? "Booking…" : guests === "you" ? "Book this interview" : "Book this recording"}</Button>
            <LinkButton className={LINK_HIT} onClick={() => { setPicked(0); setErr(""); }}>Choose another time</LinkButton>
          </div>
        </section>
      )}
    </div>
  );
}

/* ───────────────────────── the host ───────────────────────── */

/** What the finishing run is doing for one request, and the downloads when it is done. Links are
 *  minted on click (Kaggle's are signed and short-lived), never stored. */
function PipelineLine({ r }: { r: CastRequest }) {
  const p = r.pipeline;
  const [links, setLinks] = useState<{ name: string; url: string }[] | null>(null);
  const [busy, setBusy] = useState(false);
  const [ytBusy, setYtBusy] = useState(false);
  const [ytPct, setYtPct] = useState<number | null>(null);
  const [ytLive, setYtLive] = useState<CastLive | null>(r.live || null);
  const [ytPriv, setYtPriv] = useState<"public" | "unlisted" | "private">(r.live?.privacy || "public");
  const [err, setErr] = useState("");
  if (!p || !p.state) return null;
  const liveInfo = ytLive || r.live || null;
  const finalUrl = liveInfo?.final_url || "";
  const finalStudioUrl = liveInfo?.final_studio_url || "";
  const finalState = liveInfo?.final_state || "";
  const finalNote = liveInfo?.final_note || "";
  async function fetchLinks() {
    setBusy(true); setErr("");
    try { const f = await castFinal(r.id); setLinks(f.files); }
    catch (e) { setErr(errText(e, "Kaggle did not answer — try again in a moment.")); }
    finally { setBusy(false); }
  }
  async function uploadToYoutube(reset = false) {
    setYtBusy(true); setErr(""); setYtPct(0);
    try {
      for (let guard = 0; guard < 1024; guard++) {
        const res = await castFinalYoutube(r.id, { privacy: ytPriv, ...(reset && guard === 0 ? { reset: 1 } : {}) });
        setYtLive(res.live);
        setYtPct(Math.round((res.frac || 0) * 100));
        if (res.state === "uploaded" || res.live?.final_url) break;
      }
    } catch (e) {
      setErr(errText(e, "Could not upload the final episode to YouTube."));
    } finally {
      setYtBusy(false);
    }
  }
  async function retry() {
    if (!r.meet) return;
    setBusy(true); setErr("");
    try { await castFinish(r.meet.id, p?.raw || 0); window.location.reload(); }
    catch (e) { setErr(errText(e, "Couldn’t restart the finishing run.")); setBusy(false); }
  }
  const label = (n: string) => /-report\.json$/.test(n) ? "Report" : /thumbnail/.test(n) ? "Thumbnail" : /\.(mp4|webm|m4a)$/.test(n) ? "Final episode" : n;
  return (
    <div className="mt-1 text-[12.5px]">
      {p.state === "running" && (
        <p className="text-ink-2">
          Finishing on Kaggle GPU — cleaning the voices, setting the loudness{finalState === "uploading" ? ", and uploading the final master straight to YouTube" : ""} — since <span data-ay-skip="1">{longInstant(p.started, VIEWER_TZ)}</span>. Usually under an hour; you will be emailed.
        </p>
      )}
      {p.state === "failed" && p.retrying && (
        <p className="text-ink-2">Kaggle refused the run (<span data-ay-skip="1">{p.note.replace(/^Kaggle refused the kernel: /, "")}</span>) — it is retried automatically every ten minutes, up to four times.</p>
      )}
      {p.state === "failed" && !p.retrying && (
        <p className="text-yang">Finishing failed: <span data-ay-skip="1">{p.note}</span>{" "}
          <button type="button" className="underline" disabled={busy} onClick={() => void retry()}>Try again</button>
          {p.kernel && <> · <a className="underline" href={p.kernel} target="_blank" rel="noreferrer">kernel log</a></>}
        </p>
      )}
      {(r.iso?.length || 0) > 0 && (
        <p className="text-ink-2">Isolated tracks: {r.iso!.map((t) => <a key={t.name} className="me-2 underline" href={t.url} download data-ay-skip="1">{t.name} · {t.bytes < 1e9 ? `${(t.bytes / 1e6).toFixed(0)} MB` : `${(t.bytes / 1e9).toFixed(2)} GB`}</a>)}</p>
      )}
      {p.state === "done" && (
        <div>
          <p className="text-ink"><span className="font-semibold text-yang">Release ready</span> · <span data-ay-skip="1">{p.note}</span></p>
          <div className="mt-1.5 flex flex-wrap items-center gap-2">
            {finalUrl ? (
              <>
                <a href={finalUrl} target="_blank" rel="noreferrer" className="inline-flex h-9 items-center rounded-pill bg-red-600 px-3 text-[12.5px] font-bold text-white">
                  Final on YouTube ↗
                </a>
                {finalStudioUrl && (
                  <a href={finalStudioUrl} target="_blank" rel="noreferrer" className="inline-flex h-9 items-center rounded-pill border border-line px-3 text-[12.5px] font-semibold text-ink-2">
                    YouTube Studio ↗
                  </a>
                )}
              </>
            ) : r.role === "host" && (
              <>
                <select
                  aria-label="YouTube final upload visibility"
                  value={ytPriv}
                  disabled={ytBusy}
                  onChange={(e) => setYtPriv(e.target.value as "public" | "unlisted" | "private")}
                  className="h-9 rounded-pill border border-line bg-space-1 px-2.5 text-[12px] font-semibold text-ink">
                  <option value="public">Public</option>
                  <option value="unlisted">Unlisted</option>
                  <option value="private">Private</option>
                </select>
                <button
                  type="button"
                  className="inline-flex h-9 items-center rounded-pill bg-red-600 px-3 text-[12.5px] font-bold text-white disabled:opacity-50"
                  disabled={ytBusy}
                  onClick={() => void uploadToYoutube(finalState === "failed")}>
                  {ytBusy ? `Uploading to YouTube (${ytPct ?? 0}%)…` : finalState === "uploading" ? "Resume YouTube upload" : "Upload final to YouTube"}
                </button>
              </>
            )}
            {links ? (
              <>
                {links.map((f) => <a key={f.name} href={f.url} className="inline-flex h-9 items-center rounded-pill bg-yang px-3 text-[12.5px] font-bold text-on-accent" download={f.name}>{label(f.name)}</a>)}
                {p.thumb && !links.some((f) => /thumbnail/.test(f.name)) && <a href={p.thumb} className="inline-flex h-9 items-center rounded-pill border border-line px-3 text-[12.5px] font-semibold text-ink-2" download>Thumbnail</a>}
              </>
            ) : (
              <button type="button" className="inline-flex h-9 items-center rounded-pill border border-line px-3 text-[12.5px] font-semibold text-ink" disabled={busy} onClick={() => void fetchLinks()}>{busy ? "Fetching…" : "Get the downloads"}</button>
            )}
          </div>
          {finalNote && <p className="mt-1 text-ink-2" data-ay-skip="1">{finalNote}</p>}
          <p className="mt-1 text-ink-3">
            {finalUrl
              ? "The mastered −14 LUFS release, custom Orbit v2 thumbnail, and WebVTT captions are published on YouTube."
              : "Final episodes upload automatically to YouTube (with thumbnail and WebVTT captions) when Kaggle finishes, or with one click above."}
          </p>
        </div>
      )}
      {err && <p className="text-yang">{err}</p>}
    </div>
  );
}

/** Episodes still in this browser's store — the way back when a send was interrupted. */
function StoredEpisodes({ iso = false }: { iso?: boolean }) {
  const [items, setItems] = useState<{ name: string; bytes: number; modified: number; side: Sidecar | null }[]>([]);
  const [, bump] = useState(0);
  const refresh = useCallback(() => { storedEpisodes().then((all) => setItems(all.filter((it) => !!it.side?.iso === iso))).catch(() => undefined); }, [iso]);
  useEffect(() => { refresh(); return subscribeSend(() => bump((n) => n + 1)); }, [refresh]);
  if (!items.length) return null;
  const fmtBytes = (n: number) => n < 1e9 ? `${(n / 1e6).toFixed(0)} MB` : `${(n / 1e9).toFixed(2)} GB`;
  return (
    <section className="rounded-card border border-line bg-space-2 p-4 md:p-5" aria-label="Recordings on this computer">
      <h2 className="text-[16px] font-bold text-ink">{iso ? "Your camera recordings on this computer" : "Recordings on this computer"}</h2>
      {iso && <p className="mt-1 text-[12.5px] text-ink-3">Recorded beside the episode at full quality, for the editor. They are sent to the show on their own; if a send was interrupted, send it again here.</p>}
      <ul className="mt-2 flex flex-col gap-2">
        {items.map((it) => {
          const st: SendState | undefined = sendState(it.name);
          const sending = st && (st.phase === "uploading" || st.phase === "thumb" || st.phase === "starting");
          return (
            <li key={it.name} className="flex flex-wrap items-center gap-2 text-[13px]">
              <span className="min-w-0 flex-1 break-all text-ink" data-ay-skip="1">{it.name} · {fmtBytes(it.bytes)}</span>
              {st?.phase === "uploading" && <span className="text-ink-2">Sending · <span data-ay-skip="1">{Math.round(st.frac * 100)}%</span></span>}
              {(st?.phase === "thumb" || st?.phase === "starting") && <span className="text-ink-2">Starting the finishing run…</span>}
              {st?.phase === "done" && <span className="text-yang">Sent — finishing on Kaggle</span>}
              {st?.phase === "error" && <span className="text-yang">{st.note}</span>}
              {it.side && !sending && st?.phase !== "done" && (
                <Button size="sm" onClick={() => { (iso ? sendIso(it.name, it.side!.meet_id) : sendForFinishing(it.name, it.side!.meet_id)).catch(() => undefined); }}>{st?.phase === "error" ? "Send again" : iso ? "Send to the show" : "Send for finishing"}</Button>
              )}
              {!it.side && <span className="text-ink-3">Not an episode file</span>}
              {!sending && <button type="button" className="text-[12.5px] text-ink-3 underline" onClick={() => { deleteRecording(it.name).then(() => { deleteRecording(`${it.name}.json`); deleteRecording(`${it.name}.thumb.png`); refresh(); }); }}>Delete</button>}
            </li>
          );
        })}
      </ul>
      <p className="mt-2 text-[12px] text-ink-3">A send that was interrupted resumes where it stopped. Keep this tab open while it runs.</p>
    </section>
  );
}

/** Minutes from midnight → the clock face the reader's locale writes, on a fixed UTC day. */
function minuteClock(min: number): string {
  // 1440 is a rule's "until midnight" — wrap it to 12:00 AM rather than clamping to 11:59 PM.
  const m = Math.max(0, Math.round(min)) % 1440;
  return new Intl.DateTimeFormat(undefined, { hour: "2-digit", minute: "2-digit", hour12: true, timeZone: "UTC" }).format(new Date(Date.UTC(1970, 0, 1, 0, m)));
}
function DaysWords({ days }: { days: string }) {
  if (/^1{7}$/.test(days)) return <>any day</>;
  if (days === "1111100") return <>weekdays</>;
  if (days === "0000011") return <>weekends</>;
  const names = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];
  return <span data-ay-skip="1">{names.filter((_, i) => days[i] === "1").join(", ")}</span>;
}

function HostPanel({ page, onPreview, previewing, onRemoved }: { page: CastPage; onPreview: (r: CastRequest | null) => void; previewing: number; onRemoved?: (id: number) => void }) {
  const [items, setItems] = useState<CastRequest[] | null>(null);
  const [rule, setRule] = useState<BookRule | null>(page.rule);
  const [err, setErr] = useState("");
  const [opening, setOpening] = useState(false);

  const [opened, setOpened] = useState(false);
  useEffect(() => {
    let stop = false;
    castInbox().then(async (r) => {
      if (stop) return;
      setItems(r.items); setRule(r.rule);
      // NO STEP FOR THE HOST. The first time the host looks at their show, the hours open themselves
      // with the show's defaults in the host's own zone; the sentence below says what they are and
      // where to change them. A show whose hours a couple cannot book is a show nobody is on.
      // ONLY FOR A HOST: an operator sees the requests but has no calendar here to open, and asking
      // the server to open one was answered "Only a host has recording hours" on every visit.
      if (!r.rule && page.hosting) {
        try { const o = await castHostOpen(VIEWER_TZ); if (!stop) { setRule(o.rule); setOpened(true); } }
        catch (e) { if (!stop) setErr(errText(e, "Couldn’t open the hours.")); }
      }
    }).catch((e) => { if (!stop) setErr(errText(e, "Couldn’t load the requests.")); });
    return () => { stop = true; };
  }, [page.hosting]);

  async function open() {
    setOpening(true); setErr("");
    try { const r = await castHostOpen(VIEWER_TZ); setRule(r.rule); }
    catch (e) { setErr(errText(e, "Couldn’t open the hours.")); }
    finally { setOpening(false); }
  }

  const label = (r: CastRequest) => (isAcademic(r) ? r.a.name : [r.a.name, r.b.name].filter(Boolean).join(" & ")) || `Request #${r.id}`;
  const [busyId, setBusyId] = useState(0);
  const [confirmAct, setConfirmAct] = useState<{ r: CastRequest; silent: boolean } | null>(null);
  async function decide(r: CastRequest, ok: boolean, silent = false) {
    setBusyId(r.id); setErr("");
    try {
      const res = await castConfirm(r.id, ok, undefined, silent ? { silent: true } : undefined);
      if (res.request) setItems((cur) => (cur || []).map((x) => (x.id === r.id ? res.request! : x)));
      else if (res.declined) {
        setItems((cur) => (cur || []).filter((x) => x.id !== r.id));
        if (previewing === r.id) onPreview(null);
        onRemoved?.(r.id);
      }
    } catch (e) { setErr(errText(e, ok ? "Couldn’t confirm that." : silent ? "Couldn’t archive that." : "Couldn’t decline that.")); }
    finally { setBusyId(0); }
  }
  return (
    <>
      {!page.hosting && (
        <section className="rounded-card border border-line bg-space-2 p-4 md:p-5" aria-label="Operator view">
          <h2 className="text-[16px] font-bold text-ink">You’re looking after the show</h2>
          <p className="mt-2 text-[13.5px] leading-relaxed text-ink-2">
            As an operator you see every request and where each episode stands. The recordings are booked in
            {" "}<span data-ay-skip="1">{page.host?.name || "the host"}</span>’s calendar
            {page.host?.slug && <> (<a className="underline" href={localePath(`/u/${encodeURIComponent(page.host.slug)}/`)} data-ay-skip="1">@{page.host.slug}</a>)</>}.
            To take episodes yourself, volunteer to host below and your own calendar opens.
          </p>
          <div className="mt-3"><Button variant="outline" onClick={() => { castVolunteer(true, VIEWER_TZ).then(() => window.location.reload()).catch((e) => setErr(errText(e, "Couldn’t sign you up to host."))); }}>Volunteer to host</Button></div>
        </section>
      )}
      {page.hosting && (
      <section className="rounded-card border border-line bg-space-2 p-4 md:p-5" aria-label="Recording hours">
        <h2 className="text-[16px] font-bold text-ink">Recording hours</h2>
        {rule ? (
          <p className="mt-2 text-[13.5px] leading-relaxed text-ink-2">
            {opened ? "Your calendar is now open to guests: " : "Your calendar is open to guests: "}
            any free <span data-ay-skip="1">{rule.minutes}</span>-minute slot, <DaysWords days={rule.days} /> <span data-ay-skip="1">{minuteClock(rule.from_min)}–{minuteClock(rule.to_min)}</span> in <span data-ay-skip="1">{rule.tz}</span>, up to <span data-ay-skip="1">{rule.horizon_d}</span> days ahead.
            Every meeting already in your calendar blocks its time automatically — there are no show hours to keep. <a className="font-semibold underline" href={localePath("/book/")}>Adjust</a>
          </p>
        ) : (
          <>
            <p className="mt-2 text-[13.5px] leading-relaxed text-ink-2">
              No guest can book an interview until you open hours. This writes an ordinary booking rule called “ArtaCast interview” — any free slot, any day 9 AM to 9 PM in your own zone, up to 60 days ahead — which you can then shape at /book like any other. Every meeting already in your calendar blocks its time on its own.
            </p>
            <div className="mt-3"><Button onClick={() => void open()} disabled={opening}>{opening ? "Opening…" : "Open recording hours"}</Button></div>
          </>
        )}
        {err && <div className="mt-3"><ErrorNote>{err}</ErrorNote></div>}
      </section>
      )}
      {!page.hosting && err && <ErrorNote>{err}</ErrorNote>}
      {page.hosting && <StoredEpisodes />}
      <section className="rounded-card border border-line bg-space-2 p-4 md:p-5" aria-label="Requests">
        <h2 className="text-[16px] font-bold text-ink">Requests</h2>
        {items === null ? <p className="mt-2 text-[13px] text-ink-2">Loading…</p>
          : items.length === 0 ? <p className="mt-2 text-[13px] text-ink-2">No applications yet. Share <span data-ay-skip="1">artaquest.com/artacast</span> with Bilkent’s honour students.</p>
          : (
            <ul className="mt-3 flex flex-col divide-y divide-line">
              {items.map((r) => (
                (() => {
                  const actions = hostRowActions(r);
                  return (
                <li key={r.id} className="flex flex-wrap items-center gap-3 py-3">
                  <div className="flex -space-x-2">
                    {r.a.photo ? <img src={r.a.photo} alt="" className="h-10 w-10 rounded-full object-cover ring-2 ring-space-2" /> : <Avatar name={r.a.name || "?"} className="h-10 w-10 text-[14px] ring-2 ring-space-2" />}
                    {!isAcademic(r) && (r.b.photo ? <img src={r.b.photo} alt="" className="h-10 w-10 rounded-full object-cover ring-2 ring-space-2" /> : <Avatar name={r.b.name || "?"} className="h-10 w-10 text-[14px] ring-2 ring-space-2" />)}
                  </div>
                  <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                      <p className="text-[14px] font-semibold text-ink" data-ay-skip="1">{label(r)}</p>
                      {actions.showLegacyBadge && <span className="inline-flex h-5 items-center rounded-pill border border-line bg-space px-2 text-[11px] font-semibold text-ink-3">Legacy (couples)</span>}
                    </div>
                    <p className="text-[12.5px] text-ink-2">
                      {r.meet ? <>{isAcademic(r) ? "Interview" : "Recording"} <span data-ay-skip="1">{longInstant(r.meet.start_ts, VIEWER_TZ)}</span></>
                        : r.complete.a && r.complete.b ? (r.confirmed ? "Confirmed — no time booked yet" : "Application complete — waiting for your word") : "Still filling in details"}
                      {isAcademic(r)
                        ? <span data-ay-skip="1">{[r.guest?.department, r.guest?.honor === "high_honor" ? "High Honor" : r.guest?.honor === "honor" ? "Honor" : "", r.guest?.topic].filter(Boolean).map((x) => ` · ${x}`).join("")}</span>
                        : r.partner ? " · partner joined" : r.invite.pending ? " · partner invited" : " · partner not invited yet"}
                      {(r.recorded?.at || 0) > 0 && <> · <span className="text-yang">recorded</span> <span data-ay-skip="1">{r.recorded?.note}</span></>}
                    </p>
                    {isAcademic(r) && r.meet && <LiveLine live={r.live} compact />}
                    <PipelineLine r={r} />
                  </div>
                  <div className="flex flex-wrap items-center gap-2">
                    {/* THE HOST'S WORD. A request is confirmed before the couple can take an hour
                        of the host's calendar; declining closes it with a letter to both. */}
                    {actions.showArchive && (
                      <Button size="sm" variant="outline" onClick={() => setConfirmAct({ r, silent: true })} disabled={busyId === r.id}>{busyId === r.id ? "…" : "Archive"}</Button>
                    )}
                    {actions.showConfirm && (
                      <Button size="sm" onClick={() => void decide(r, true)} disabled={busyId === r.id || actions.confirmDisabled} title={actions.confirmReason || undefined}>
                        {busyId === r.id ? "…" : "Confirm"}
                      </Button>
                    )}
                    {actions.showDecline && (
                      <Button size="sm" variant="outline" onClick={() => setConfirmAct({ r, silent: false })} disabled={busyId === r.id}>Decline</Button>
                    )}
                    {actions.showConfirm && actions.confirmReason && (
                      <span className="text-[12px] text-ink-3">{actions.confirmReason}</span>
                    )}
                    {actions.showConfirmedBadge && (
                      <span className="inline-flex h-8 items-center rounded-pill bg-yang/15 px-2.5 text-[12px] font-semibold text-yang">Confirmed</span>
                    )}
                    {r.meet && <Button size="sm" variant="outline" href={r.meet.url}>Open the meeting</Button>}
                    <Button size="sm" variant={previewing === r.id ? "primary" : "outline"} onClick={() => onPreview(previewing === r.id ? null : r)}>{previewing === r.id ? (isAcademic(r) ? "Hide application" : "Hide frame") : (isAcademic(r) ? "Application" : "Frame")}</Button>
                  </div>
                </li>
                  );
                })()
              ))}
            </ul>
          )}
      </section>
      <ConfirmDialog
        open={!!confirmAct}
        title={confirmAct ? confirmDialogCopy(label(confirmAct.r), confirmAct.silent).title : ""}
        body={confirmAct ? confirmDialogCopy(label(confirmAct.r), confirmAct.silent).body : ""}
        confirmLabel={confirmAct ? confirmDialogCopy(label(confirmAct.r), confirmAct.silent).confirmLabel : "Decline"}
        busy={!!confirmAct && busyId === confirmAct.r.id}
        onConfirm={() => {
          if (!confirmAct) return;
          const { r, silent } = confirmAct;
          void decide(r, false, silent).finally(() => setConfirmAct(null));
        }}
        onCancel={() => { if (!confirmAct || busyId !== confirmAct.r.id) setConfirmAct(null); }}
      />
    </>
  );
}

/** In-viewport drawer for inspecting a host-inbox application or legacy frame. */
const DRAWER_FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), textarea:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])';

function ApplicationDrawer({ request, legacyPreview, onClose }: {
  request: CastRequest | null;
  legacyPreview: ReactNode;
  onClose: () => void;
}) {
  const panelRef = useRef<HTMLDivElement | null>(null);
  const restoreRef = useRef<HTMLElement | null>(null);
  const onCloseRef = useRef(onClose);
  useEffect(() => { onCloseRef.current = onClose; }, [onClose]);

  useEffect(() => {
    if (!request) return;
    restoreRef.current = document.activeElement as HTMLElement | null;
    const prevOverflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    panelRef.current?.querySelector<HTMLElement>(DRAWER_FOCUSABLE)?.focus();
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") { e.preventDefault(); onCloseRef.current(); return; }
      if (e.key !== "Tab" || !panelRef.current) return;
      const focusables = [...panelRef.current.querySelectorAll<HTMLElement>(DRAWER_FOCUSABLE)];
      if (!focusables.length) return;
      const first = focusables[0], last = focusables[focusables.length - 1];
      const inside = panelRef.current.contains(document.activeElement);
      if (e.shiftKey && (!inside || document.activeElement === first)) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && (!inside || document.activeElement === last)) { e.preventDefault(); first.focus(); }
    };
    window.addEventListener("keydown", onKey);
    return () => {
      window.removeEventListener("keydown", onKey);
      document.body.style.overflow = prevOverflow;
      restoreRef.current?.focus();
    };
  }, [request]);

  if (!request) return null;
  const academic = isAcademic(request);
  const lp = (request as CastRequestWithLifePath).life_path;
  return (
    <div className="fixed inset-0 z-50 flex justify-end bg-black/60" onClick={(e) => { if (e.target === e.currentTarget) onClose(); }}>
      <div
        ref={panelRef}
        role="dialog"
        aria-modal="true"
        aria-label={academic ? "The application" : "The frame"}
        className="flex h-full w-full max-w-lg flex-col gap-4 overflow-y-auto border-l border-line bg-space-2 p-4 shadow-2xl md:p-5"
      >
        <div className="flex items-center justify-between gap-3 border-b border-line pb-3">
          <h2 className="text-[16px] font-bold text-ink">{academic ? "The application" : "The record"}</h2>
          <Button size="sm" variant="outline" onClick={onClose}>Close</Button>
        </div>
        {academic ? (
          <>
            <GuestCard name={request.a.name} photo={request.a.photo} university={request.guest?.university || ""} department={request.guest?.department || ""}
              honor={request.guest?.honor || ""} level={request.guest?.level || ""} topic={request.guest?.topic || ""} />
            {lp && lp.points.length > 0 && (
              <LifePathChart
                birthDate={lp.birth_date || (request as CastRequestWithLifePath).birth_date || ""}
                points={lp.points}
                knots={lp.knots}
                currentYear={lp.current_year}
                visibility={lp.visibility}
                guestName={request.a.name}
                compact
              />
            )}
            {request.story && <p className="whitespace-pre-line text-[13.5px] leading-relaxed text-ink-2" data-ay-skip="1">{request.story}</p>}
            <LiveLine live={request.live} requestId={request.id} />
          </>
        ) : (
          <>
            {legacyPreview}
            <dl className="grid gap-x-6 gap-y-2 text-[13.5px] sm:grid-cols-2">
              {(["a", "b"] as const).map((s) => (
                <div key={s}>
                  <dt className="font-semibold text-ink" data-ay-skip="1">{request[s].name || (s === "a" ? "Unnamed" : "Unnamed partner")}</dt>
                  <dd className="text-ink-2" data-ay-skip="1">{[request[s].subtitle, request[s].born, request[s].place].filter(Boolean).join(" · ")}</dd>
                  {request[s].rows.length > 0 && <dd className="mt-1 text-ink-2" data-ay-skip="1">{request[s].rows.map((r) => `${r.y} ${r.l}`).join(" · ")}</dd>}
                </div>
              ))}
              {request.married_y > 0 && <div><dt className="font-semibold text-ink">Married</dt><dd className="text-ink-2" data-ay-skip="1">{request.married_y}</dd></div>}
              {request.story && <div className="sm:col-span-2"><dt className="font-semibold text-ink">What they wrote</dt><dd className="whitespace-pre-line text-ink-2" data-ay-skip="1">{request.story}</dd></div>}
            </dl>
          </>
        )}
      </div>
    </div>
  );
}

/* ───────────────────────── the academic show ───────────────────────── */

type AForm = { name: string; university: string; department: string; honor: string; level: string; topic: string; bio: string };
const aformOf = (r: CastRequest, uni: string): AForm => ({
  name: r.a.name || "", university: r.guest?.university || uni, department: r.guest?.department || "",
  honor: r.guest?.honor || "", level: r.guest?.level || "", topic: r.guest?.topic || "", bio: r.story || "",
});
const HONOR_HINT: Record<string, string> = { honor: "GPA 3.00–3.49", high_honor: "GPA 3.50 and above" };
const isAcademic = (r: CastRequest | null | undefined) => !!r && r.format === "academic";

/** The card the audience and the host read about a guest — the academic show's "frame" preview. */
function GuestCard({ name, photo, university, department, honor, level, topic, bio, demo = false }: {
  name: string; photo: string; university: string; department: string; honor: string; level: string; topic: string; bio?: string; demo?: boolean;
}) {
  const honorLabel = honor === "high_honor" ? "High Honor" : honor === "honor" ? "Honor" : honor;
  return (
    <div className="overflow-hidden rounded-card border border-line bg-space">
      <div className="flex items-center gap-4 p-4">
        {photo
          ? <img src={photo} alt="" className="h-20 w-20 shrink-0 rounded-full object-cover ring-2 ring-yang/60" />
          : <span aria-hidden className="grid h-20 w-20 shrink-0 place-items-center rounded-full border border-dashed border-line text-[12px] text-ink-3">Photo</span>}
        <div className="min-w-0">
          <p className="text-[18px] font-bold leading-tight text-ink" data-ay-skip={demo ? undefined : "1"}>{name || "Your name"}</p>
          <p className="mt-0.5 text-[13px] text-ink-2" data-ay-skip={demo ? undefined : "1"}>{[department, level].filter(Boolean).join(" · ") || "Department"}</p>
          <p className="text-[13px] text-ink-2" data-ay-skip={demo ? undefined : "1"}>{university}</p>
          {honorLabel && <span className="mt-1 inline-flex h-6 items-center rounded-pill bg-yang/15 px-2 text-[11.5px] font-bold uppercase tracking-wide text-yang">{honorLabel}</span>}
        </div>
      </div>
      {(topic || bio) && (
        <div className="border-t border-line px-4 py-3">
          {topic && <p className="text-[14px] font-semibold text-ink" data-ay-skip={demo ? undefined : "1"}>“{topic}”</p>}
          {bio && <p className="mt-1 line-clamp-4 whitespace-pre-line text-[12.5px] leading-relaxed text-ink-2" data-ay-skip={demo ? undefined : "1"}>{bio}</p>}
        </div>
      )}
    </div>
  );
}

/** Where the episode's YouTube broadcast stands, in words — for the guest and the host. */
function LiveLine({ live, requestId, compact = false }: { live?: CastLive | null; requestId?: number; compact?: boolean }) {
  if (!live) return null;
  const st = live.state;
  const watch = live.watch_url;
  const room = live.audience ? localePath(live.audience) : "";
  const tone = st === "live" ? "text-yang" : st === "failed" || st === "off" ? "text-ink-2" : "text-ink-2";
  const words: Record<string, string> = {
    "": "", off: "YouTube live event not created yet", pending: "Creating the YouTube live event…", ready: "Scheduled live on YouTube",
    failed: "YouTube live event could not be created yet", starting: "Going live…", live: "LIVE on YouTube now", complete: "Aired on YouTube", deleted: "YouTube event removed",
  };
  if (!st && !room) return null;
  return (
    <div>
      <p className={cx("text-[12.5px]", compact ? "" : "mt-1", tone)}>
        {words[st] && <span className="font-semibold">{words[st]}</span>}
        {live.note && (st === "off" || st === "failed" || !compact) && <> — <span data-ay-skip="1">{live.note}</span></>}
        {watch && st !== "deleted" && <> · <a className="underline" href={watch} target="_blank" rel="noreferrer">YouTube</a></>}
        {room && st !== "deleted" && <> · <a className="underline" href={room}>Audience room</a></>}
      </p>
      {!compact && requestId && (live.has_transcript || (live.wpm_avg && live.wpm_avg > 0)) ? (
        <SavedTranscriptViewer requestId={requestId} wpmAvg={live.wpm_avg} hasTranscript={live.has_transcript} />
      ) : null}
    </div>
  );
}

function AcademicApplication({ page, request, setRequest, onWithdrawn }: {
  page: CastPage; request: CastRequest; setRequest: (r: CastRequest) => void; onWithdrawn: (note: string) => void;
}) {
  const reqLp = request as CastRequestWithLifePath;
  const uni = page.university || "Bilkent University";
  const [form, setForm] = useState<AForm>(() => aformOf(request, uni));
  const [birthDate, setBirthDate] = useState(() => reqLp.birth_date || reqLp.life_path?.birth_date || "");
  const [lpPoints, setLpPoints] = useState<LifePathPoint[]>(() => reqLp.life_path?.points || []);
  const [lpVis, setLpVis] = useState<LifePathVisibility>(() => reqLp.life_path?.visibility || "public");
  const [lpErr, setLpErr] = useState("");
  const [saveState, setSaveState] = useState<"idle" | "saving" | "saved" | "error">("idle");
  const [saveErr, setSaveErr] = useState("");
  const [photoBusy, setPhotoBusy] = useState(false);
  const [photoErr, setPhotoErr] = useState("");
  const [withdrawOpen, setWithdrawOpen] = useState(false);
  const [withdrawing, setWithdrawing] = useState(false);
  const saveTimer = useRef(0);
  const lpTimer = useRef(0);
  const lpDirty = useRef(false);
  const first = useRef(true);
  const doneHead = useRef<HTMLHeadingElement | null>(null);
  const reqRef = useRef(request);
  reqRef.current = request;

  useEffect(() => () => window.clearTimeout(lpTimer.current), []);

  useEffect(() => {
    if (birthDate && lpPoints.length > 0) return;
    let live = true;
    getLifePath().then((res) => {
      if (!live || !res) return;
      if (res.birth_date) setBirthDate(res.birth_date);
      if (!lpDirty.current && res.life_path) {
        setLpPoints(res.life_path.points);
        setLpVis(res.life_path.visibility);
      }
    });
    return () => { live = false; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    if (first.current) { first.current = false; return; }
    window.clearTimeout(saveTimer.current);
    setSaveState("saving");
    saveTimer.current = window.setTimeout(async () => {
      try {
        const r = await castSave({
          a: { name: form.name },
          guest: { university: form.university, department: form.department, honor: form.honor, level: form.level, topic: form.topic },
          bio: form.bio,
        });
        const photo = reqRef.current.a.photo;
        setRequest({ ...r.request, a: { ...r.request.a, photo: photo || r.request.a.photo } });
        setSaveState("saved"); setSaveErr("");
      } catch (e) {
        setSaveState("error"); setSaveErr(errText(e, "Couldn’t save — check the connection."));
      }
    }, AUTOSAVE_MS);
    return () => window.clearTimeout(saveTimer.current);
  }, [form, setRequest]);

  function onLifePathChange(next: { points: LifePathPoint[]; visibility: LifePathVisibility }) {
    lpDirty.current = true;
    setLpPoints(next.points);
    setLpVis(next.visibility);
    setLpErr("");
    window.clearTimeout(lpTimer.current);
    setSaveState("saving");
    lpTimer.current = window.setTimeout(async () => {
      const r = await saveLifePath(next);
      if (r.ok) {
        setSaveState("saved");
        setLpErr("");
      } else {
        setSaveState("error");
        setLpErr(r.message || "Couldn’t save your life path.");
      }
    }, AUTOSAVE_MS);
  }

  async function onFile(f: File) {
    setPhotoErr(""); setPhotoBusy(true);
    try {
      const data = await fileToDataUrl(f);
      const r = await castPhoto("a", data);
      setRequest(r.request);
    } catch (e) {
      setPhotoErr(errText(e, "That picture couldn’t be used — try a JPG or PNG."));
    } finally { setPhotoBusy(false); }
  }

  async function chooseHost(id: number) {
    try { const r = await castSave({ host: id }); setRequest(r.request); }
    catch (e) { setSaveErr(errText(e, "Couldn’t choose that host.")); }
  }

  async function book(start: number) {
    const r = await castSchedule(start);
    setRequest(r.request);
    window.requestAnimationFrame(() => doneHead.current?.focus());
  }

  async function withdraw() {
    setWithdrawing(true);
    try {
      const r = await castWithdraw();
      setWithdrawOpen(false);
      onWithdrawn(r.note ? `Your application is withdrawn. ${r.note}` : "Your application is withdrawn. You can apply again whenever you like.");
    } catch (e) {
      setSaveErr(errText(e, "Couldn’t withdraw."));
    } finally { setWithdrawing(false); }
  }

  const host = request.host || page.host || null;
  const hostName = host?.name || "the host";
  const hosts = page.hosts || [];
  const confirmed = (request.confirmed || 0) > 0;
  const complete = request.complete.a;
  const booked = request.meet && request.meet.status !== "cancelled" ? request.meet : null;
  const canBook = confirmed && complete && page.open && !!host && !!page.rule;
  const honors = page.honors || { honor: "Honor", high_honor: "High Honor" };

  return (
    <>
      {booked ? (
        <section className="rounded-card border border-yang/40 bg-yang/[0.06] p-4 md:p-5" aria-label="Your interview">
          <h2 ref={doneHead} tabIndex={-1} className="text-[16px] font-bold text-ink outline-none">Your interview is booked</h2>
          <p className="mt-1 text-[15px] font-semibold text-ink" data-ay-skip="1">{longInstant(booked.start_ts, VIEWER_TZ)}</p>
          <p className="mt-2 text-[13.5px] leading-relaxed text-ink-2">
            An ArtaMeet video call with <span data-ay-skip="1">{hostName}</span>. The room opens fifteen minutes before; join from the meeting page.
            The interview streams live on the ArtaFather YouTube channel when the host presses Go live, and viewers send their questions in the audience room — the most-voted ones reach the host.
          </p>
          <LiveLine live={request.live} requestId={request.id} />
          <div className="mt-3 flex flex-wrap gap-2">
            <Button href={booked.url}>Open the meeting</Button>
            {request.live?.audience && <Button variant="outline" href={localePath(request.live.audience)}>Audience room</Button>}
          </div>
        </section>
      ) : null}

      <section className="rounded-card border border-line bg-space-2 p-4 md:p-5" aria-label="Your application">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <h2 className="text-[16px] font-bold text-ink">Your application</h2>
          <span className="text-[12px] text-ink-3" role="status">
            {saveState === "saving" ? "Saving…" : saveState === "saved" ? "Saved" : saveState === "error" ? "Not saved" : ""}
          </span>
        </div>
        {saveErr && <div className="mt-2"><ErrorNote>{saveErr}</ErrorNote></div>}
        <div className="mt-4 flex flex-col gap-4">
          <Field label="Photo" required hint={request.a.photo ? "Your profile picture, unless you choose another." : "A clear picture of your face — it is shown with the live stream."}>
            <PhotoField side="a" value={request.a.photo} busy={photoBusy} onFile={(f) => void onFile(f)} />
          </Field>
          {photoErr && <ErrorNote>{photoErr}</ErrorNote>}
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Full name" required>
              <Input value={form.name} maxLength={60} placeholder="Your full name" onChange={(e) => setForm({ ...form, name: e.target.value })} />
            </Field>
            <Field label="University" required>
              <Input value={form.university} maxLength={80} placeholder="Bilkent University" onChange={(e) => setForm({ ...form, university: e.target.value })} />
            </Field>
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Department" required>
              <Input value={form.department} maxLength={80} placeholder="Computer Engineering" onChange={(e) => setForm({ ...form, department: e.target.value })} />
            </Field>
            <Field label="Year or degree" optional hint="“3rd year”, “MSc”, “Graduated 2025”.">
              <Input value={form.level} maxLength={40} placeholder="3rd year" onChange={(e) => setForm({ ...form, level: e.target.value })} />
            </Field>
          </div>
          <Field label="Honour standing" required hint={form.honor ? HONOR_HINT[form.honor] : "Bilkent: Honor is a GPA of 3.00–3.49, High Honor 3.50 and above."}>
            <Select value={form.honor} onChange={(v) => setForm({ ...form, honor: v })} label="Honour standing"
              options={[{ value: "", label: "Choose…" }, ...Object.entries(honors).map(([value, label]) => ({ value, label }))]} />
          </Field>
          <Field label="Topic" required hint="What the conversation is about, in a line — it titles the live stream.">
            <Input value={form.topic} maxLength={120} placeholder="How I learned to study smart, not long" onChange={(e) => setForm({ ...form, topic: e.target.value })} />
          </Field>
          <Field label="Short bio" required hint="A few sentences: your path, what you are proud of, what you would tell a first-year. It appears in the YouTube description.">
            <Textarea rows={5} maxLength={600} value={form.bio} placeholder="I came to Bilkent from…" onChange={(e) => setForm({ ...form, bio: e.target.value })} />
          </Field>
          <Field label="Life path (degrees of freedom)" optional hint="Only your low years are needed — birth comes from your account and highs rise automatically between lows.">
            <LifePathEditor birthDate={birthDate} points={lpPoints} visibility={lpVis} onChange={onLifePathChange} />
            {lpErr && <div className="mt-2"><ErrorNote>{lpErr}</ErrorNote></div>}
          </Field>
          {hosts.length > 1 && !booked && (
            <Field label="Host">
              <div className="flex flex-col gap-1.5">
                {hosts.filter((h) => h.id !== page.me).map((h) => {
                  const on = host?.id === h.id;
                  return (
                    <button key={h.id} type="button" aria-pressed={on} onClick={() => void chooseHost(h.id)}
                      className={cx("flex items-center gap-3 rounded-field border px-3 py-2 text-start", on ? "border-yang bg-yang/10" : "border-line hover:border-yin-ink")}>
                      <Avatar src={h.avatar} name={h.name} className="h-9 w-9 text-[13px]" />
                      <span className="min-w-0 flex-1 text-[14px] font-semibold text-ink" data-ay-skip="1">{h.name}</span>
                      <span className="shrink-0 text-[12px] text-ink-2">{h.open ? "calendar open" : "not open yet"}</span>
                    </button>
                  );
                })}
              </div>
            </Field>
          )}
        </div>
      </section>

      <section className="rounded-card border border-line bg-space-2 p-4 md:p-5" aria-label="How you will appear">
        <h2 className="text-[16px] font-bold text-ink">How you will appear</h2>
        <div className="mt-3 flex flex-col gap-3">
          <GuestCard name={form.name} photo={request.a.photo} university={form.university} department={form.department} honor={form.honor} level={form.level} topic={form.topic} bio={form.bio} />
          {lpPoints.length > 0 && (
            <LifePathChart birthDate={birthDate} points={lpPoints} visibility={lpVis} guestName={form.name} compact />
          )}
        </div>
      </section>

      {!booked && (
        <section className="rounded-card border border-line bg-space-2 p-4 md:p-5" aria-label="Pick an interview time">
          <h2 className="text-[16px] font-bold text-ink">Pick an interview time</h2>
          {!complete ? (
            <p className="mt-2 text-[13.5px] text-ink-2">Once your photo, name, department, honour standing, topic and bio are in, <span data-ay-skip="1">{hostName}</span> reads your application.</p>
          ) : !confirmed ? (
            <p className="mt-2 text-[13.5px] leading-relaxed text-ink-2" role="status">Everything is in. <span data-ay-skip="1">{hostName}</span> reads your application and confirms the interview — you get an email the moment they do, and the times open here then.</p>
          ) : !page.open ? (
            <p className="mt-2 text-[13.5px] text-ink-2"><span data-ay-skip="1">{hostName}</span>’s calendar isn’t open yet. Your application is confirmed — the times appear here the moment it opens.</p>
          ) : canBook && host && page.rule ? (
            <div className="mt-3"><TimePicker hostSlug={host.slug} hostName={host.name} rule={page.rule} onBook={book} guests="you" /></div>
          ) : null}
        </section>
      )}

      <div className="flex items-center justify-end">
        <LinkButton className={cx(LINK_HIT, "text-[12.5px]")} onClick={() => setWithdrawOpen(true)}>Withdraw this application</LinkButton>
        <ConfirmDialog open={withdrawOpen} title="Withdraw your application?" confirmLabel="Withdraw" busy={withdrawing}
          body={booked ? "The interview is cancelled, its YouTube live event is removed, and your photograph is deleted. You can apply again later." : "Your details and photograph are deleted. You can apply again later."}
          onConfirm={() => void withdraw()} onCancel={() => setWithdrawOpen(false)} />
      </div>
    </>
  );
}

/* ───────────────────────── the page ───────────────────────── */

type Form = { a: CastSide; b: CastSide; married_y: number; story: string; b_email: string };
const formOf = (r: CastRequest): Form => ({ a: { ...EMPTY_SIDE, ...r.a }, b: { ...EMPTY_SIDE, ...r.b }, married_y: r.married_y, story: r.story, b_email: r.b_email });

function StepRow({ done, children }: { done: boolean; children: ReactNode }) {
  return (
    <li className="flex items-start gap-2.5 text-[13px]">
      <span aria-hidden className={cx("mt-0.5 grid h-4 w-4 shrink-0 place-items-center rounded-full text-[10px]", done ? "bg-yang text-on-accent" : "border border-line text-ink-3")}>{done ? "✓" : ""}</span>
      <span className={done ? "text-ink-2" : "text-ink"}>{children}</span>
    </li>
  );
}

export default function ArtaCast() {
  const [entry] = useState(() => {
    const sp = new URLSearchParams(typeof window === "undefined" ? "" : window.location.search);
    let invite = (sp.get("invite") || "").toLowerCase();
    // A partner who is NEW here meets the identity step (name, date of birth) before any POST is
    // allowed, and that step ends in a full navigation to the front page — the link in the address
    // bar would be gone. So the secret is stashed the moment it is seen and picked up again on the
    // next visit to this page, whether that visit comes from the bell, the email or the nav.
    try {
      if (invite) window.localStorage.setItem("aq_cast_invite", invite);
      else invite = (window.localStorage.getItem("aq_cast_invite") || "").toLowerCase();
    } catch { /* storage refused — the link in the letter still works */ }
    return { invite: /^[0-9a-f]{40}$/.test(invite) ? invite : "" };
  });
  const [page, setPage] = useState<CastPage | null>(null);
  const [pageErr, setPageErr] = useState("");
  const [loadTry, setLoadTry] = useState(0);
  const [request, setRequest] = useState<CastRequest | null>(null);
  const [form, setForm] = useState<Form | null>(null);
  const [saveState, setSaveState] = useState<"idle" | "saving" | "saved" | "error">("idle");
  const [saveErr, setSaveErr] = useState("");
  const [photoBusy, setPhotoBusy] = useState<{ a: boolean; b: boolean }>({ a: false, b: false });
  const [photoErr, setPhotoErr] = useState("");
  const [inviteUrl, setInviteUrl] = useState("");
  const [inviteSent, setInviteSent] = useState<boolean | null>(null);
  const [inviteBusy, setInviteBusy] = useState(false);
  const [inviteErr, setInviteErr] = useState("");
  const [copied, setCopied] = useState(false);
  const [joinedNote, setJoinedNote] = useState("");
  const [inviteFail, setInviteFail] = useState("");
  const [tab, setTab] = useState<"thumb" | "frame">("thumb");
  const [starting, setStarting] = useState(false);
  const [withdrawOpen, setWithdrawOpen] = useState(false);
  const [withdrawing, setWithdrawing] = useState(false);
  const [withdrawNote, setWithdrawNote] = useState("");
  const [hostPreview, setHostPreview] = useState<CastRequest | null>(null);
  const saveTimer = useRef(0);
  const formLoaded = useRef(false);
  // The secret is SPENT by the first accept, and React's dev StrictMode runs a mount effect twice —
  // the second run would report the link as used to the very person who just used it.
  const acceptedKey = useRef("");
  const acceptNote = useRef("");
  const doneHead = useRef<HTMLHeadingElement | null>(null);
  const signedIn = isLoggedIn();

  // Load: an invitation in the address bar is accepted FIRST (signed in), so the page that follows
  // already shows the joined request. The parameter is then dropped from the URL — it is spent.
  useEffect(() => {
    let stop = false;
    (async () => {
      if (entry.invite && signedIn && acceptedKey.current !== entry.invite) {
        acceptedKey.current = entry.invite;
        try {
          const r = await castAccept(entry.invite);
          acceptNote.current = r.already ? "" : `You have joined ${r.request.requester?.name || "your partner"}’s request.`;
          try { window.localStorage.removeItem("aq_cast_invite"); } catch { /* fine */ }
        } catch (e) {
          // A DEFINITIVE refusal (used, expired, wrong person) retires the stash; anything else — the
          // identity gate, a dropped connection — keeps it, so the next visit tries again.
          const code = e instanceof ApiError ? String(e.code || "") : "";
          if (["bad_invite", "expired", "own_invite", "own_show", "busy"].includes(code)) {
            try { window.localStorage.removeItem("aq_cast_invite"); } catch { /* fine */ }
          }
          if (code !== "birthday_required") setInviteFail(errText(e, "That invitation could not be used."));
        }
        window.history.replaceState(null, "", window.location.pathname);
      }
      try {
        const p = await castPage();
        if (stop) return;
        setPage(p);
        if (p.request) { setRequest(p.request); setForm(formOf(p.request)); }
        if (acceptNote.current) setJoinedNote(acceptNote.current);
      } catch (e) {
        // A rate limit is a moment, not a closed show: say so, and offer the retry the button below
        // provides. Everything else keeps the server's own sentence.
        if (!stop) setPageErr(e instanceof ApiError && e.status === 429 ? "Busy for a moment — try again in a few seconds." : errText(e, "ArtaCast couldn’t be loaded."));
      }
    })();
    return () => { stop = true; };
  }, [entry.invite, signedIn, loadTry]);

  const role = request?.role || "";

  // Autosave, debounced, only the keys this reader may write.
  useEffect(() => {
    if (!form || !request) return;
    if (!formLoaded.current) { formLoaded.current = true; return; }
    window.clearTimeout(saveTimer.current);
    setSaveState("saving");
    saveTimer.current = window.setTimeout(async () => {
      try {
        const body = role === "b"
          ? { b: sideFields(form.b) }
          : { a: sideFields(form.a), b: sideFields(form.b), married_y: form.married_y, story: form.story, b_email: form.b_email };
        const r = await castSave(body);
        setRequest((cur) => (cur ? { ...r.request, a: { ...r.request.a, photo: cur.a.photo || r.request.a.photo }, b: { ...r.request.b, photo: cur.b.photo || r.request.b.photo } } : r.request));
        setSaveState("saved"); setSaveErr("");
      } catch (e) {
        setSaveState("error"); setSaveErr(errText(e, "Couldn’t save — check the connection."));
      }
    }, AUTOSAVE_MS);
    return () => window.clearTimeout(saveTimer.current);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [form]);

  async function start() {
    setStarting(true);
    try {
      const r = await castSave({});
      setRequest(r.request);
      formLoaded.current = false;
      setForm(formOf(r.request));
    } catch (e) {
      setPageErr(errText(e, "Couldn’t start your request."));
    } finally { setStarting(false); }
  }

  async function onFile(side: "a" | "b", f: File) {
    setPhotoErr("");
    setPhotoBusy((b) => ({ ...b, [side]: true }));
    try {
      const data = await fileToDataUrl(f);
      const r = await castPhoto(side, data);
      setRequest(r.request);
      setForm((cur) => (cur ? { ...cur, [side]: { ...cur[side], photo: r.url } } : cur));
    } catch (e) {
      setPhotoErr(errText(e, "That picture couldn’t be used — try a JPG or PNG."));
    } finally { setPhotoBusy((b) => ({ ...b, [side]: false })); }
  }

  async function sendInvite() {
    // Flush a pending email edit first: the server sends to what it HOLDS.
    if (form && form.b_email !== request?.b_email) {
      window.clearTimeout(saveTimer.current);
      try { const r = await castSave({ b_email: form.b_email, b: sideFields(form.b) }); setRequest(r.request); setSaveState("saved"); }
      catch (e) { setInviteErr(errText(e, "That address couldn’t be saved.")); return; }
    }
    setInviteBusy(true); setInviteErr(""); setCopied(false);
    try {
      const r = await castInvite();
      setInviteUrl(r.url); setInviteSent(r.sent); setRequest(r.request);
    } catch (e) {
      setInviteErr(errText(e, "The invitation couldn’t be sent."));
    } finally { setInviteBusy(false); }
  }

  async function copyLink() {
    try { await navigator.clipboard.writeText(inviteUrl); setCopied(true); window.setTimeout(() => setCopied(false), 2500); }
    catch { setCopied(false); }
  }

  async function book(start: number) {
    const r = await castSchedule(start);
    setRequest(r.request);
    window.requestAnimationFrame(() => doneHead.current?.focus());
  }

  async function withdraw() {
    setWithdrawing(true);
    try {
      const r = await castWithdraw();
      setWithdrawOpen(false);
      setRequest(null); setForm(null); formLoaded.current = false;
      setWithdrawNote(r.note ? `Your request is withdrawn. ${r.note}` : "Your request is withdrawn. You can ask again whenever you like.");
    } catch (e) {
      setSaveErr(errText(e, "Couldn’t withdraw."));
    } finally { setWithdrawing(false); }
  }

  const host = request?.host || page?.host || null;
  const hostName = host?.name || "the host";
  const hosts = page?.hosts || [];
  // The host's window shows a PHOTOGRAPH or the bust — never the season sigil the platform draws
  // for a member with no picture, which would air as a logo on the interview frame.
  const hostAvatar = host?.avatar || "";
  const hostPhoto = hostAvatar && !/\/seasons\//.test(hostAvatar) ? hostAvatar : "";
  const preview: PreviewData = useMemo(() => {
    if (hostPreview) return { a: hostPreview.a, b: hostPreview.b, married_y: hostPreview.married_y, hostPhoto };
    if (form) return { a: form.a, b: form.b, married_y: form.married_y, hostPhoto };
    return { ...DEMO, hostPhoto };
  }, [form, hostPreview, hostPhoto]);

  const frame = (hero: ReactNode, main: ReactNode, rail: ReactNode) => (
    <div className="flex flex-col gap-5 pb-12">
      <div className="mx-auto w-full max-w-[1076px]">{hero}</div>
      <div className="mx-auto flex w-full max-w-[1076px] flex-col gap-4 md:flex-row md:items-start lg:gap-7">
        <main className="flex w-full min-w-0 flex-col gap-4 md:max-w-2xl md:flex-1">{main}</main>
        <RailPortal>{rail}</RailPortal>
      </div>
    </div>
  );

  const previewCard = (
    <section className="rounded-card border border-line bg-space-2 p-4 md:p-5" aria-label="Your thumbnail and episode frame">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="text-[16px] font-bold text-ink">{hostPreview ? "Their frame" : form ? "Your frame, live" : "What an episode looks like"}</h2>
        <Segmented label="Show" value={tab} onChange={(v) => setTab(v === "frame" ? "frame" : "thumb")}
          options={[{ value: "thumb", label: "Thumbnail" }, { value: "frame", label: "Episode frame" }]} />
      </div>
      <div className="mt-3">
        {tab === "thumb" ? <CastThumb data={preview} /> : <CastFrame data={preview} />}
      </div>
      <p className="mt-2 text-[12.5px] leading-snug text-ink-3">
        {tab === "thumb"
          ? "The two portraits either side, desaturated, with the years you have been married as the hook. YouTube shows this at a thumbnail’s size, so the faces and the number carry it."
          : "Both of you side by side, the host below, and one timeline each: your birth, the wedding, your milestones. Nothing is drawn on the host’s feed; no mark airs during the interview."}
      </p>
    </section>
  );

  const hostCard = host && (
    <section className="rounded-card border border-line bg-space-2 p-4" aria-label="Your host">
      <h2 className="text-[14px] font-semibold text-ink">Your host</h2>
      <div className="mt-3 flex items-center gap-3">
        <Avatar src={host.avatar} name={host.name} className="h-12 w-12" />
        <div className="min-w-0">
          <p className="text-[15px] font-semibold text-ink" data-ay-skip="1">{host.name}</p>
          {host.slug && <a className="text-[12.5px] text-ink-2 underline" href={localePath(`/u/${encodeURIComponent(host.slug)}/`)} data-ay-skip="1">@{host.slug}</a>}
        </div>
      </div>
      <p className="mt-3 text-[12.5px] leading-relaxed text-ink-2">The recording is an ArtaMeet video call — the room opens fifteen minutes before it starts, from the meeting page.</p>
    </section>
  );

  const academicShow = page?.format === "academic" || isAcademic(request);
  const hero = academicShow
    ? <PageHero eyebrow="ArtaCast" title="Conversations with academia’s best"
        lede={<>The ArtaQuest podcast where <span data-ay-skip="1">{hostName}</span> interviews successful people in academia — starting with Bilkent University’s Honor and High Honor students. Every interview streams live on <a className="underline" href={page?.channel?.url || "https://www.youtube.com/@artafather"} target="_blank" rel="noreferrer" data-ay-skip="1">YouTube @artafather</a>, and the audience sends the questions.</>} />
    : <PageHero eyebrow="ArtaCast" title="Come on the show"
    lede={<>The ArtaQuest show where <span data-ay-skip="1">{hostName}</span> talks with couples about how they stayed together. Tell us who you are, invite your other half, see your episode take shape, and pick a time.</>} />;

  if (pageErr) {
    return frame(hero, <EmptyState title={/Busy for a moment/.test(pageErr) ? "One moment" : "ArtaCast isn’t open right now"} body={pageErr}
      action={<Button onClick={() => { setPageErr(""); setPage(null); setLoadTry((t) => t + 1); }}>Try again</Button>} />, null);
  }
  if (!page) {
    return frame(hero, <section role="status" className="rounded-card border border-line bg-space-2 p-5 text-[13px] text-ink-2">Loading…</section>, null);
  }

  // ── the host (or an operator): their panel sits ABOVE whatever else they are here for. A host
  //    may also ask to appear — on another host's episode — so the request form follows below,
  //    exactly as for any member. ──
  const hostHero = page.is_host ? (
    <PageHero eyebrow="ArtaCast" title={page.hosting ? "Your show" : "The show"}
        lede={page.hosting ? "Guests book any free slot in your calendar once you confirm them. Here is who has applied, and where each interview — and its YouTube live stream — stands." : "Here is who has applied, and where each interview stands."} />
  ) : null;
  const hostBlock = page.is_host ? (
    <>
        <HostPanel page={page} onPreview={setHostPreview} previewing={hostPreview?.id || 0} onRemoved={(id) => { if (request?.id === id) { setRequest(null); setForm(null); formLoaded.current = false; } }} />
        <ApplicationDrawer request={hostPreview} legacyPreview={previewCard} onClose={() => setHostPreview(null)} />
    </>
  ) : null;

  const layout = hostLayout(page, request);
  if (layout.mode === "host") {
    return frame(
      hostHero,
      <>
        {hostBlock}
        {withdrawNote && <p role="status" className="rounded-card border border-line bg-space-2 px-4 py-3 text-[13.5px] text-ink-2">{withdrawNote}</p>}
        {inviteFail && <ErrorNote>{inviteFail}</ErrorNote>}
        {layout.showCollapsedOwnApplication && request && (
          <details className="rounded-card border border-line bg-space-2 p-4 md:p-5">
            <summary className="cursor-pointer text-[14px] font-semibold text-ink">
              Your own application {isLegacyRow(request) ? "(legacy couples format)" : ""}
            </summary>
            <div className="mt-4 flex flex-col gap-4">
              {isAcademic(request) ? (
                <AcademicApplication page={page} request={request} setRequest={setRequest}
                  onWithdrawn={(note) => { setRequest(null); setForm(null); formLoaded.current = false; setWithdrawNote(note); }} />
              ) : (
                <p className="text-[13.5px] leading-relaxed text-ink-2">
                  You have an earlier couples-format application (<span data-ay-skip="1">{[request.a.name, request.b.name].filter(Boolean).join(" & ") || `Request #${request.id}`}</span>). Use Archive in the Requests list above if you want to close it.
                </p>
              )}
            </div>
          </details>
        )}
      </>,
      null,
    );
  }

  // ── a stranger, or a member who has not asked yet ──
  if (!request || !form) {
    const back = `/artacast/${entry.invite ? `?invite=${encodeURIComponent(entry.invite)}` : ""}`;
    return frame(
      hostHero || hero,
      <>
        {hostBlock}
        {withdrawNote && <p role="status" className="rounded-card border border-line bg-space-2 px-4 py-3 text-[13.5px] text-ink-2">{withdrawNote}</p>}
        {inviteFail && <ErrorNote>{inviteFail}</ErrorNote>}
        <section className="rounded-card border border-line bg-space-2 p-4 md:p-5">
          <h2 className="text-[16px] font-bold text-ink">{page.is_host ? "Appear on an episode yourself" : "How it works"}</h2>
          {page.is_host && <p className="mt-2 text-[13.5px] leading-relaxed text-ink-2">Nobody hosts their own episode: your application goes to another host{host ? <> — <span data-ay-skip="1">{host.name}</span></> : null}.</p>}
          {academicShow ? (
            <ol className="mt-3 flex flex-col gap-2 text-[14px] leading-relaxed text-ink-2">
              <li><b className="text-ink">1 · Apply.</b> A photo, your department, your honour standing (Honor or High Honor), a topic and a short bio.</li>
              <li><b className="text-ink">2 · The host confirms,</b> and you pick a time in their calendar.</li>
              <li><b className="text-ink">3 · A live stream is scheduled</b> on the ArtaFather YouTube channel, with an audience room where viewers ask questions and vote for the best ones.</li>
              <li><b className="text-ink">4 · The interview</b> is a video call; the host goes live with one click and asks the audience’s most popular questions.</li>
            </ol>
          ) : (
          <ol className="mt-3 flex flex-col gap-2 text-[14px] leading-relaxed text-ink-2">
            <li><b className="text-ink">1 · The two of you.</b> A photo, a name, a line, a birth date and three milestones each.</li>
            <li><b className="text-ink">2 · Your partner joins</b> from a link you send them.</li>
            <li><b className="text-ink">3 · The host confirms,</b> and you pick a time in their calendar.</li>
            <li><b className="text-ink">4 · The recording</b> is a video call; the episode is finished for YouTube on its own.</li>
          </ol>
          )}
          <div className="mt-4">
            {page.taking === false && !page.operator
              ? <p className="text-[13.5px] text-ink-2">Applications are closed for now — follow <a className="underline" href={page.channel?.url || "https://www.youtube.com/@artafather"} target="_blank" rel="noreferrer">the channel</a> to hear when they reopen.</p>
              : signedIn
              ? <Button onClick={() => void start()} disabled={starting}>{starting ? "One moment…" : academicShow ? "Apply to be a guest" : "Ask to appear"}</Button>
              : <Button onClick={() => signInTo(back)}>{entry.invite ? "Sign in to join your partner" : academicShow ? "Sign in to apply" : "Sign in to ask"}</Button>}
            {!signedIn && <p className="mt-2 text-[12.5px] text-ink-2">Signing in creates a free account in one step — an email code, nothing else.</p>}
            {!page.open && <p className="mt-2 text-[12.5px] text-ink-2">The host’s calendar isn’t open yet. You can still fill everything in; it appears the moment it is.</p>}
          </div>
        </section>
        {academicShow ? (
          <section className="rounded-card border border-line bg-space-2 p-4 md:p-5" aria-label="What a guest looks like">
            <h2 className="text-[16px] font-bold text-ink">What a guest looks like</h2>
            <div className="mt-3 flex flex-col gap-3">
              <GuestCard demo name="Ayşe Yılmaz" photo="" university="Bilkent University" department="Mathematics" honor="high_honor" level="4th year"
                topic="Why proofs made me a better student" bio="Came to Bilkent on a scholarship, found topology in the second year, and has kept a 3.9 since." />
              <LifePathChart
                birthDate={ARASH_WORKED_EXAMPLE.birthDate}
                points={ARASH_WORKED_EXAMPLE.points}
                currentYear={ARASH_WORKED_EXAMPLE.currentYear}
                isExample
                compact
              />
            </div>
            <p className="mt-2 text-[12.5px] leading-snug text-ink-3">A fictional example. Your card and life path are shown with the live stream and in the audience room.</p>
          </section>
        ) : previewCard}
        {signedIn && !page.is_host && !academicShow && (
          <section className="rounded-card border border-line bg-space-2 p-4 md:p-5" aria-label="Host the show">
            <h2 className="text-[16px] font-bold text-ink">Would you host?</h2>
            <p className="mt-2 text-[13.5px] leading-relaxed text-ink-2">Anyone can volunteer to host episodes. Couples then choose between hosts, book any free slot in your calendar, and the episode is recorded on your computer and finished automatically.</p>
            <div className="mt-3"><Button variant="outline" onClick={() => { castVolunteer(true, VIEWER_TZ).then(() => window.location.reload()).catch((e) => setPageErr(errText(e, "Couldn’t sign you up to host."))); }}>Volunteer to host</Button></div>
          </section>
        )}
      </>,
      hostCard,
    );
  }

  // ── the academic guest ──
  if (isAcademic(request)) {
    const confirmedA = (request.confirmed || 0) > 0;
    const bookedA = !!(request.meet && request.meet.status !== "cancelled");
    return frame(
      hostHero || hero,
      <>
        {hostBlock}
        <AcademicApplication page={page} request={request} setRequest={setRequest}
          onWithdrawn={(note) => { setRequest(null); setForm(null); formLoaded.current = false; setWithdrawNote(note); }} />
      </>,
      <>
        <section className="rounded-card border border-line bg-space-2 p-4" aria-label="Where you are">
          <h2 className="text-[14px] font-semibold text-ink">Where you are</h2>
          <ul className="mt-3 flex flex-col gap-2">
            <StepRow done={request.complete.a}>Your application</StepRow>
            <StepRow done={confirmedA}><span data-ay-skip="1">{hostName}</span> confirms</StepRow>
            <StepRow done={bookedA}>A time is booked</StepRow>
            <StepRow done={["ready", "starting", "live", "complete"].includes(request.live?.state || "")}>Live stream scheduled on YouTube</StepRow>
          </ul>
        </section>
        {hostCard}
      </>,
    );
  }

  // ── the couple ──
  const isA = role === "a";
  const confirmed = (request.confirmed || 0) > 0;
  const canBook = isA && confirmed && request.complete.a && request.complete.b && page.open && !!host && !!page.rule;
  const booked = request.meet && request.meet.status !== "cancelled" ? request.meet : null;
  const steps = (
    <section className="rounded-card border border-line bg-space-2 p-4" aria-label="Where you are">
      <h2 className="text-[14px] font-semibold text-ink">Where you are</h2>
      <ul className="mt-3 flex flex-col gap-2">
        <StepRow done={request.complete.a}>{isA ? "Your" : <><span data-ay-skip="1">{request.requester?.name || "Their"}</span>’s</>} details</StepRow>
        <StepRow done={request.complete.b}>{isA ? "Your partner’s" : "Your"} details</StepRow>
        <StepRow done={!!request.partner || request.invite.pending}>{request.partner ? "Partner joined" : request.invite.pending ? "Partner invited — waiting for them" : "Invite your partner"}</StepRow>
        <StepRow done={confirmed}>{confirmed ? <>Confirmed by <span data-ay-skip="1">{hostName}</span></> : <><span data-ay-skip="1">{hostName}</span> confirms the episode</>}</StepRow>
        <StepRow done={!!booked}>{booked ? "Recording booked" : "A recording time"}</StepRow>
      </ul>
      <p className="mt-3 text-[12px] text-ink-3" role="status">
        {saveState === "saving" ? "Saving…" : saveState === "error" ? saveErr : saveState === "saved" ? "Saved" : ""}
      </p>
    </section>
  );
  const miniThumb = (
    <section className="hidden rounded-card border border-line bg-space-2 p-3 lg:block" aria-label="Your thumbnail, live">
      <CastThumb data={preview} />
      <p className="mt-2 text-[12px] text-ink-3">Your thumbnail — it follows every keystroke.</p>
    </section>
  );

  return frame(
    <PageHero eyebrow="ArtaCast" title={booked ? "You’re on the show" : "Come on the show"}
      lede={booked
        ? <>Your recording with <span data-ay-skip="1">{hostName}</span> is booked. You can still polish the frame until then — everything saves as you type.</>
        : isA
        ? <>Fill in the two of you, invite your partner, and pick a time with <span data-ay-skip="1">{hostName}</span>. Everything saves as you type.</>
        : <><span data-ay-skip="1">{request.requester?.name || "Your partner"}</span> asked for you both to appear. Check your own details, add a photo, and see your frame.</>} />,
    <>
      {hostBlock}
      {joinedNote && <p role="status" className="rounded-card border border-yang/30 bg-yang/[0.07] px-4 py-3 text-[13.5px] text-ink">{joinedNote}</p>}
      {inviteFail && <ErrorNote>{inviteFail}</ErrorNote>}
      {booked && (
        <section role="status" className="rounded-card border border-yang/40 bg-yang/[0.06] p-5">
          <CheckGlyph />
          <h2 ref={doneHead} tabIndex={-1} className="mt-3 text-[18px] font-bold text-ink outline-none">Recording booked</h2>
          <p className="mt-2 text-[15px] font-semibold text-ink" data-ay-skip="1">{longInstant(booked.start_ts, VIEWER_TZ)}</p>
          {booked.tz && booked.tz !== VIEWER_TZ && <p className="mt-1 text-[13px] text-ink-2"><span data-ay-skip="1">{clockOnly(booked.start_ts, booked.tz)}</span> for <span data-ay-skip="1">{hostName}</span> in <span data-ay-skip="1">{booked.tz}</span></p>}
          <p className="mt-2 text-[13px] leading-relaxed text-ink-2">
            In all three calendars. The room opens fifteen minutes before. On the day: a laptop, a good camera, light on your face.
          </p>
          {request.stage && (
            <p className="mt-2 text-[13px] font-semibold text-ink" role="status">
              {request.stage === "recorded" && "The episode has been recorded."}
              {request.stage === "finishing" && "The episode has been recorded and is being finished for release."}
              {request.stage === "finished" && "The episode is finished and ready for release."}
            </p>
          )}
          <div className="mt-4 flex flex-wrap gap-2">
            <Button href={booked.url}>Open the meeting</Button>
            <Button href="/calendar/" variant="outline">See it in your calendar</Button>
          </div>
        </section>
      )}

      {previewCard}
      <StoredEpisodes iso />

      {isA && (
        <section className="rounded-card border border-line bg-space-2 p-4 md:p-5" aria-label="You">
          <h2 className="text-[16px] font-bold text-ink">You</h2>
          <p className="mt-1 text-[12.5px] text-ink-3">Left window.</p>
          <div className="mt-4">
            <SideForm who="you" sideKey="a" side={form.a} photoBusy={photoBusy.a} onChange={(a) => setForm({ ...form, a })} onFile={(f) => void onFile("a", f)} />
          </div>
        </section>
      )}

      <section className="rounded-card border border-line bg-space-2 p-4 md:p-5" aria-label={isA ? "Your partner" : "You"}>
        <h2 className="text-[16px] font-bold text-ink">{isA ? "Your partner" : "You"}</h2>
        <p className="mt-1 text-[12.5px] text-ink-3">Right window.{isA && !request.partner && " They correct it when they join."}</p>
        <div className="mt-4">
          <SideForm who={isA ? "them" : "you"} sideKey="b" side={form.b} photoBusy={photoBusy.b} onChange={(b) => setForm({ ...form, b })} onFile={(f) => void onFile("b", f)} />
        </div>
        {photoErr && <div className="mt-3"><ErrorNote>{photoErr}</ErrorNote></div>}

        {isA && (
          <div className="mt-5 border-t border-line pt-4">
            <h3 className="text-[14px] font-semibold text-ink">Invite them</h3>
            {request.partner ? (
              <p className="mt-2 flex items-center gap-2 text-[13.5px] text-ink-2">
                <Avatar src={request.partner.avatar} name={request.partner.name} className="h-6 w-6 text-[11px]" />
                <span><span data-ay-skip="1">{request.partner.name}</span> has joined — they can edit their own side from here on.</span>
              </p>
            ) : (
              <>
                <p className="mt-1 text-[12.5px] leading-snug text-ink-3">A single-use link. They sign in as themselves and check their side.</p>
                <div className="mt-3 flex flex-col gap-2 sm:flex-row sm:items-end">
                  <Field label="Their email" className="min-w-0 flex-1">
                    <Input type="email" inputMode="email" autoComplete="off" value={form.b_email} placeholder="partner@example.com" onChange={(e) => setForm({ ...form, b_email: e.target.value })} />
                  </Field>
                  <Button onClick={() => void sendInvite()} disabled={inviteBusy || !form.b_email.trim()} className="shrink-0">
                    {inviteBusy ? "Sending…" : request.invite.pending || inviteUrl ? "Send again" : "Send the invitation"}
                  </Button>
                </div>
                {inviteErr && <div className="mt-2"><ErrorNote>{inviteErr}</ErrorNote></div>}
                {inviteUrl ? (
                  <div className="mt-3 rounded-card border border-line bg-space-1/40 p-3">
                    <p className="text-[13px] text-ink">
                      {inviteSent ? <>Emailed to <span data-ay-skip="1">{request.b_email}</span>. You can also send them the link yourself:</> : "We couldn’t email it from here. Send them the link yourself:"}
                    </p>
                    <div className="mt-2 flex items-center gap-2">
                      <Input readOnly value={inviteUrl} className="min-w-0 flex-1 text-[13px]" onFocus={(e) => e.currentTarget.select()} aria-label="Invitation link" />
                      <Button size="sm" variant="outline" onClick={() => void copyLink()}>{copied ? "Copied" : "Copy"}</Button>
                    </div>
                    <p className="mt-2 text-[12px] text-ink-3">Works once, for 14 days. Sending again replaces it.</p>
                  </div>
                ) : request.invite.pending ? (
                  <p className="mt-2 text-[13px] text-ink-2">Invitation sent <span data-ay-skip="1">{dayHeading(dayKey(request.invite.sent, VIEWER_TZ), false)}</span> to <span data-ay-skip="1">{request.b_email}</span> — waiting for them to click.</p>
                ) : null}
              </>
            )}
          </div>
        )}
      </section>

      {isA && (
        <section className="rounded-card border border-line bg-space-2 p-4 md:p-5" aria-label="The two of you">
          <h2 className="text-[16px] font-bold text-ink">The two of you</h2>
          <div className="mt-4 grid gap-4">
            {hosts.length > 1 && (
              <Field label="Your host" hint={booked ? "The recording is booked with this host." : "Who you would like to talk with. You book a slot in their calendar."}>
                <div role="radiogroup" aria-label="Your host" className="flex flex-col gap-2">
                  {hosts.map((h) => {
                    const on = (request.host?.id || 0) === h.id;
                    return (
                      <button key={h.id} type="button" role="radio" aria-checked={on} disabled={!!booked}
                        onClick={() => { castSave({ host: h.id }).then((r) => setRequest(r.request)).catch((e) => setSaveErr(errText(e, "Couldn’t change the host."))); }}
                        className={cx("flex min-h-[56px] w-full items-center gap-3 rounded-field border p-3 text-start transition-colors duration-150 disabled:opacity-60",
                          on ? "border-yang bg-yang/12" : "border-line hover:border-yin-ink")}>
                        <Avatar src={h.avatar} name={h.name} className="h-9 w-9 text-[13px]" />
                        <span className="min-w-0 flex-1 text-[14px] font-semibold text-ink" data-ay-skip="1">{h.name}</span>
                        <span className="shrink-0 text-[12px] text-ink-2">{h.open ? "calendar open" : "not open yet"}</span>
                      </button>
                    );
                  })}
                </div>
              </Field>
            )}
            <Field label="The year you married" required hint="The thumbnail’s number.">
              <Input inputMode="numeric" value={form.married_y || ""} placeholder="1979" className="w-32 tabular-nums"
                onChange={(e) => setForm({ ...form, married_y: Number(e.target.value.replace(/\D/g, "").slice(0, 4)) || 0 })} />
            </Field>
            <Field label="For the host" optional hint="How you met, what to talk about. Only the host reads it.">
              <Textarea rows={4} maxLength={800} value={form.story} placeholder="We met in 1978 at…" onChange={(e) => setForm({ ...form, story: e.target.value })} />
            </Field>
          </div>
        </section>
      )}

      {!booked && (
        <section className="rounded-card border border-line bg-space-2 p-4 md:p-5" aria-label="Pick a recording time">
          <h2 className="text-[16px] font-bold text-ink">Pick a recording time</h2>
          {!isA ? (
            <p className="mt-2 text-[13.5px] text-ink-2"><span data-ay-skip="1">{request.requester?.name || "Your partner"}</span> picks the time; you will be told the moment it is booked, and it lands in your calendar.</p>
          ) : !page.open ? (
            <p className="mt-2 text-[13.5px] text-ink-2"><span data-ay-skip="1">{hostName}</span>’s calendar isn’t open yet. Your request is saved — it appears here the moment it is{hosts.length > 1 ? ", or choose another host above" : ""}.</p>
          ) : request.complete.a && request.complete.b && !confirmed ? (
            <p className="mt-2 text-[13.5px] leading-relaxed text-ink-2" role="status">
              Everything is in. <span data-ay-skip="1">{hostName}</span> looks at your frame and confirms the episode — you get an email the moment they do, and the times open here then.
            </p>
          ) : !(request.complete.a && request.complete.b) ? (
            <p className="mt-2 text-[13.5px] text-ink-2">Once both of you have a name, a line and a photograph, <span data-ay-skip="1">{hostName}</span>’s free times appear here.</p>
          ) : canBook && host && page.rule ? (
            <div className="mt-3"><TimePicker hostSlug={host.slug} hostName={host.name} rule={page.rule} onBook={book} /></div>
          ) : null}
        </section>
      )}

      {isA && (
        <div className="flex items-center justify-end">
          <LinkButton className={cx(LINK_HIT, "text-[12.5px]")} onClick={() => setWithdrawOpen(true)}>Withdraw this request</LinkButton>
          <ConfirmDialog open={withdrawOpen} title="Withdraw your request?" confirmLabel="Withdraw" busy={withdrawing}
            body={booked ? "The recording is cancelled where it can be, your partner is told, and the photographs are deleted. You can ask again later." : "Your details and photographs are deleted. You can ask again later."}
            onConfirm={() => void withdraw()} onCancel={() => setWithdrawOpen(false)} />
        </div>
      )}
    </>,
    <>
      {miniThumb}
      {steps}
      {hostCard}
    </>,
  );
}
