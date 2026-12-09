import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Link, useNavigate, useParams } from "react-router-dom";
import {
  ApiError,
  meetCalRotate, meetEmailPrefs, meetCancel, meetCreate, meetGet, meetInvite, meetList, meetLobby,
  meetRetime, meetRecording, meetFinal, meetFinish, meetRetimeRespond, castEpisode,
  meetEnd, meetLeave, meetNow, meetOpen, meetRsvp, meetSeat, meetUninvite, meetUpdate, roomsCall,
  type Meet as MeetRow, type MeetCal, type MeetGuest, type MeetLobby, type MeetRsvp,
} from "../lib/api";
import { isLoggedIn, localePath } from "../lib/wp";
import { nameClass } from "../lib/fmt";
import { bootChat, getChatState, subscribeChat } from "../lib/chat-store";
import { distributeRoomKey, roomKey } from "../lib/rooms";
import { shouldAnchor } from "../lib/anchor";
import { RoomThread } from "../components/chat/RoomThread";
import { RoomCall } from "../components/chat/RoomCall";
import { SavedTranscriptViewer } from "../components/cast/TranscriptPanel";
import type { EpisodeSpec } from "../lib/episode-frame";
import type { MeetRecording } from "../lib/api";
import { CallModeChoice } from "../components/chat/CallPanel";
import { CALL_MODES, callModePref, deviceSuggestedMode, rememberCallMode } from "../components/chat/callmode";
import { PreJoin } from "../components/chat/PreJoin";
import { NewsCards } from "../components/RightRail";
import type { CallMode } from "../lib/webrtc";
import {
  Avatar, Button, cx, EmptyState, ErrorNote, Field, Input, LoadMoreButton, PageHero,
  Pill, Segmented, Select, SignInGate, StatusNote, Textarea, Toolbar,
} from "../components/ui";

/**
 * ArtaMeet — meetings you can actually put in a calendar, held in a room nobody can listen to.
 *
 * A meeting is a PROMISE about a future time (aq_meets). The end-to-end encrypted ArtaRooms room
 * that carries it is bound fifteen minutes before it starts and thrown away afterwards, which is
 * why an invitation issued a week ago still works on a laptop bought yesterday: the room is never
 * older than the meeting, so there is always a live key-holder to hand the key on.
 *
 * ⚠️ THIS PAGE RUNS THE KEY-DISTRIBUTION LOOP, and that is not a duplicate of anything RoomThread
 * does. RoomThread calls distributeRoomKey exactly ONCE per tab, inside its "I have no key yet"
 * branch, and once more only for an invite issued from that same tab. Neither is a continuing loop.
 * A guest who arrives ten minutes late, or who clears their site data and registers a fresh device
 * key mid-meeting, is sealed to by THIS page's lobby tick — every tick, from every present
 * key-holder. Delete the repeat calls below and late arrivals silently never get in.
 *
 * ⚠️ `data-ay-skip="1"` on the wrappers around the title, the agenda and every member name. Not for
 * secrecy — those are public rows at /data/ — but because the i18n mesh walks document.body and
 * PERSISTS what it finds into aq_translations, republishing a host's wording onto a second public
 * surface they never chose. Mark wrappers, never leaves.
 */

/** Before the join window there is nothing to race for; inside it, five seconds is the difference
 *  between "we're all here" and everyone reloading the page. */
const CALM_POLL_MS = 30000;
const LIVE_POLL_MS = 5000;
const DURATIONS = [15, 30, 45, 60, 90, 120, 180, 240, 360, 480];

const VIEWER_TZ = (() => {
  try { return Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC"; } catch { return "UTC"; }
})();

/** Every IANA zone the browser knows, for the host who is scheduling into somebody else's morning.
 *  Falls back to the two zones we can always name when the engine has no list. */
const ZONES: string[] = (() => {
  try {
    const f = (Intl as unknown as { supportedValuesOf?: (k: string) => string[] }).supportedValuesOf;
    const list = f ? f("timeZone") : [];
    if (list.length) return list.includes(VIEWER_TZ) ? list : [VIEWER_TZ, ...list];
  } catch { /* an engine without the list is not a reason to refuse to schedule */ }
  return Array.from(new Set([VIEWER_TZ, "UTC"]));
})();

/* ───────────────────────── time ─────────────────────────
   start_ts is a UTC instant and is the only thing that decides when a meeting is. It is ALWAYS
   rendered in the viewer's own zone with the zone named, because a time shown in the wrong zone is
   worse than no time at all — and the zone is named because "16:00" with no zone is exactly that
   mistake wearing a disguise. `dateStyle`/`timeStyle` cannot be combined with `timeZoneName` (it
   throws), so these spell the components out. */

function fmt(ts: number, opts: Intl.DateTimeFormatOptions, tz?: string): string {
  const d = new Date(Number(ts) * 1000);
  if (!Number.isFinite(d.getTime())) return "";
  return new Intl.DateTimeFormat(undefined, { ...opts, ...(tz ? { timeZone: tz } : {}) }).format(d);
}

const longWhen = (ts: number, tz?: string) => fmt(ts, {
  weekday: "long", day: "numeric", month: "long", year: "numeric",
  hour: "2-digit", minute: "2-digit", timeZoneName: "short",
}, tz);


const clockOnly = (ts: number, tz?: string) => fmt(ts, { hour: "2-digit", minute: "2-digit" }, tz);

/* A control a thumb has to find needs 40px, and three of the ones on this page were built at 32
   and 36 — the size a dense toolbar wants and a phone cannot use. Raised HERE, per surface, rather
   than in the shared primitives, where the same change would move every toolbar on the site. */
const SEG_HIT = "[&>button]:h-10";
const BTN_HIT = "h-10 px-4 text-[13.5px]";

/** The day a meeting falls on, in the READER's zone — the key the agenda groups by. */
const dayKeyOf = (ts: number) => fmt(ts, { year: "numeric", month: "2-digit", day: "2-digit" });
const dayHeading = (ts: number) => fmt(ts, { weekday: "long", day: "numeric", month: "long" });

function fmtRelative(ts: number, now: number): string {
  const d = Number(ts) - now;
  const abs = Math.abs(d);
  const rtf = new Intl.RelativeTimeFormat(undefined, { numeric: "auto" });
  if (abs < 60) return rtf.format(Math.round(d), "second");
  if (abs < 3600) return rtf.format(Math.round(d / 60), "minute");
  if (abs < 172800) return rtf.format(Math.round(d / 3600), "hour");
  return rtf.format(Math.round(d / 86400), "day");
}

/** The zone's offset, in seconds, at one instant — read back out of the formatter rather than
 *  guessed, because that is the only source that knows about DST. */
function zoneOffsetSec(utcMs: number, tz: string): number {
  const parts = new Intl.DateTimeFormat("en-US", {
    timeZone: tz, hour12: false,
    year: "numeric", month: "2-digit", day: "2-digit",
    hour: "2-digit", minute: "2-digit", second: "2-digit",
  }).formatToParts(new Date(utcMs));
  const p: Record<string, number> = {};
  for (const x of parts) if (x.type !== "literal") p[x.type] = Number(x.value);
  const asIfUtc = Date.UTC(p.year, (p.month || 1) - 1, p.day || 1, (p.hour || 0) % 24, p.minute || 0, p.second || 0);
  return (asIfUtc - utcMs) / 1000;
}

/** A wall-clock date + time IN `tz` → the UTC instant it names. Two passes: the offset near a DST
 *  step is not the offset at the first guess, and an hour's error there is a meeting nobody attends. */
function zonedToTs(date: string, time: string, tz: string): number {
  const [y, mo, d] = date.split("-").map(Number);
  const [h, mi] = time.split(":").map(Number);
  if (!y || !mo || !d) return 0;
  const guess = Date.UTC(y, mo - 1, d, h || 0, mi || 0);
  let ms = guess - zoneOffsetSec(guess, tz) * 1000;
  ms = guess - zoneOffsetSec(ms, tz) * 1000;
  return Math.round(ms / 1000);
}

/** The reverse, for filling the retime form with what the host originally chose. */
function tsToZoned(ts: number, tz: string): { date: string; time: string } {
  const parts = new Intl.DateTimeFormat("en-CA", {
    timeZone: tz, hour12: false,
    year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit",
  }).formatToParts(new Date(Number(ts) * 1000));
  const p: Record<string, string> = {};
  for (const x of parts) if (x.type !== "literal") p[x.type] = x.value;
  const hour = p.hour === "24" ? "00" : p.hour;
  return { date: `${p.year}-${p.month}-${p.day}`, time: `${hour}:${p.minute}` };
}

const minutesOf = (m: MeetRow) => Math.max(15, Math.round((Number(m.end_ts) - Number(m.start_ts)) / 60));

function durationLabel(m: number): string {
  if (m < 60) return `${m} minutes`;
  if (m === 60) return "1 hour";
  const h = Math.round(m / 6) / 10;
  return `${h} hours`;
}

function errText(e: unknown, fallback: string): string {
  return e instanceof ApiError && e.message ? e.message : fallback;
}

/** The one-event download. The signature in a calendar URL covers the MEMBER, not the meeting, so
 *  naming a meeting inside their own subscription URL is the same authorisation narrowed — not a
 *  second secret, and not something the page has to be trusted with. */
function oneEventIcs(subscription: string, id: number): string {
  if (!subscription) return "";
  return subscription + (subscription.includes("?") ? "&" : "?") + "m=" + id;
}

/* ───────────────────────── shared bits ───────────────────────── */

/** The server derives `phase` from the timestamps on every read; trust that over anything computed
 *  here, so one meeting never reads as two different things on two surfaces. */
function StatusPill({ meet, quiet = false }: { meet: MeetRow; quiet?: boolean }) {
  if (meet.phase === "cancelled") return <Pill className="bg-veil/10 text-ink">Cancelled</Pill>;
  if (meet.phase === "ended") return <Pill className="bg-veil/10 text-ink">Ended</Pill>;
  if (meet.phase === "live") return <Pill>Happening now</Pill>;
  if (meet.phase === "open") return <Pill>Open now</Pill>;
  // "Scheduled" on every row of a list of scheduled meetings is the same word five times, telling
  // the reader nothing that the list they are looking at has not already told them. In a list it
  // is suppressed; on the meeting's own page, where there is no surrounding context, it stays.
  return quiet ? null : <Pill className="bg-veil/10 text-ink">Scheduled</Pill>;
}

/** The host chose the time somewhere; say where, but only when it is somewhere else. */
function HostZoneLine({ meet }: { meet: MeetRow }) {
  if (!meet.tz || meet.tz === VIEWER_TZ) return null;
  return (
    <p className="text-[12.5px] text-ink-2">
      {clockOnly(meet.start_ts, meet.tz)} in the host’s time {/* data-ay-skip: a formatted date is machine output, and the i18n mesh persists every
            reachable string into the PUBLIC aq_translations table — one new row per meeting,
            forever, and the date itself machine-translated in place. */}
            <span data-ay-skip="1">({meet.tz})</span>
    </p>
  );
}

const RSVP_LABEL: Record<Exclude<MeetRsvp, "none">, string> = { yes: "Going", maybe: "Maybe", no: "Can’t make it" };

function RsvpControl({ mine, busy, onPick }: { mine: MeetRsvp; busy: boolean; onPick: (r: "yes" | "no" | "maybe") => void }) {
  return (
    <div className="flex flex-col gap-2">
      <span className="text-[13px] font-semibold text-ink-2">Are you coming?</span>
      <div className="flex flex-wrap gap-1.5">
        {(["yes", "maybe", "no"] as const).map((r) => (
          <button key={r} type="button" disabled={busy} onClick={() => onPick(r)} aria-pressed={mine === r}
            className={`h-10 rounded-pill border px-3.5 text-[13px] font-semibold transition-colors disabled:opacity-50 ${
              mine === r ? "border-yin-ink bg-yin/15 text-yang" : "border-line text-ink-2 hover:border-yin-ink hover:text-ink"}`}>
            {RSVP_LABEL[r]}
          </button>
        ))}
      </div>
    </div>
  );
}

function GuestList({ guests, seats, hostId, isHost, bound, busy, onRemove }: {
  guests: MeetGuest[]; seats: number; hostId: number; isHost: boolean; bound: boolean; busy: boolean;
  onRemove?: (uid: number) => void;
}) {
  /** Once a room is bound, "who replied yes" stops being the interesting fact and "who can open
   *  the room" starts being it — including the one state that looks like nothing at all from the
   *  outside: invited, willing, and with no device key for anyone to seal to. */
  const standing = (g: MeetGuest): string => {
    if (g.id === hostId) return "Host";
    if (bound && g.holds_key) return "In the room";
    if (bound && !g.has_device) return "No device key yet";
    return g.rsvp === "none" ? "No reply yet" : RSVP_LABEL[g.rsvp];
  };
  return (
    <section className="rounded-card border border-line bg-space-2 p-4" aria-label="Who is invited">
      <h2 className="text-[14px] font-semibold text-ink">
        Invited <span className="font-normal text-ink-2">· {guests.length} of {seats}</span>
      </h2>
      <ul className="mt-3 flex flex-col gap-2">
        {guests.map((g) => (
          <li key={g.id} className="flex items-center gap-2.5">
            {/* A name in a guest list is a person you may not know yet, and it went nowhere. It is
                a link to their profile now — the only route this page offered to anyone in it. */}
            <Link to={localePath(`/u/${g.slug}`)}
              className="group flex min-h-[40px] min-w-0 flex-1 items-center gap-2.5 outline-none">
              <Avatar src={g.avatar} name={g.name} className="h-8 w-8 shrink-0" />
              <span className="min-w-0 flex-1">
                {/* The NAME is skipped; the standing beneath it is our own words and stays translatable. */}
                <span className={cx("block text-ink group-hover:text-yang", nameClass(g.name, 14))} data-ay-skip="1">{g.name}</span>
                <span className="block truncate text-[12px] text-ink-2">{standing(g)}</span>
              </span>
            </Link>
            {isHost && g.id !== hostId && onRemove && (
              <button type="button" disabled={busy} onClick={() => onRemove(g.id)}
                className="inline-flex h-10 shrink-0 items-center rounded-pill border border-line px-3.5 text-[12.5px] font-semibold text-ink-2 hover:border-yin-ink hover:text-ink disabled:opacity-50">
                Remove
              </button>
            )}
          </li>
        ))}
      </ul>
      {isHost && (
        <p className="mt-3 text-[12px] leading-relaxed text-ink-2">
          Removing someone takes them out of the room. It is not a new lock: anyone handed this room’s key
          keeps it, and the key is good for this call only
        </p>
      )}
    </section>
  );
}

function PrivacyNote() {
  return (
    <p className="rounded-card border border-line bg-space-2 p-4 text-[12.5px] leading-relaxed text-ink-2">
      Five people to a call, peer to peer. Nothing is recorded, and nobody — us included — can listen in.
    </p>
  );
}

/** The subscription panel. The URL is a signature over the member, not a stored token — resetting it
 *  is the only revocation there is, so the control says exactly what it costs. */
function CalendarPanel({ cal, failed, onRotate }: { cal: MeetCal | null; failed?: boolean; onRotate: (c: MeetCal) => void }) {
  const [copied, setCopied] = useState(false);
  const [busy, setBusy] = useState(false);
  const [note, setNote] = useState<string | null>(null);
  const [confirming, setConfirming] = useState(false);

  async function copy() {
    if (!cal) return;
    try {
      await navigator.clipboard.writeText(cal.ics);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 2000);
    } catch {
      setNote("This browser wouldn’t let the page copy — select the address and copy it by hand.");
    }
  }

  async function rotate() {
    setBusy(true);
    try {
      const r = await meetCalRotate();
      onRotate({ ics: r.ics, webcal: r.webcal, rev: r.rev });
      setConfirming(false);
      setNote("Done — add the new address anywhere you still want these meetings.");
    } catch (e) {
      setNote(errText(e, "Couldn’t reset the address — try again."));
    }
    setBusy(false);
  }

  return (
    <section className="rounded-card border border-line bg-space-2 p-4" aria-label="Calendar subscription">
      <h2 className="text-[14px] font-semibold text-ink">Add Meet to your calendar</h2>
      <p className="mt-1.5 text-[12.5px] leading-relaxed text-ink-2">
        Every meeting you’re invited to, kept up to date
      </p>
      {!cal ? (
        failed
          ? <ErrorNote>Couldn’t fetch your calendar address — reload to try again.</ErrorNote>
          : <StatusNote className="py-6">Fetching your calendar address…</StatusNote>
      ) : (
        <>
          <div className="mt-3 flex flex-wrap gap-2">
            <a href={cal.webcal} className="inline-flex h-10 items-center rounded-pill bg-yang px-4 text-[13px] font-bold text-on-accent transition-colors hover:bg-yin hover:text-white">
              Subscribe
            </a>
            <button type="button" onClick={() => void copy()}
              className="inline-flex h-10 items-center rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2 hover:border-yin-ink hover:text-ink">
              {copied ? "Copied" : "Copy the address"}
            </button>
          </div>
          <p className="mt-2 break-all font-mono text-[12px] leading-relaxed text-ink-2" data-ay-skip="1">{cal.ics}</p>
          <p className="mt-2 text-[12px] leading-relaxed text-ink-2">
            Apple and Outlook take the button. Google wants the address: Other calendars → From URL
          </p>
          <div className="mt-3 border-t border-line pt-3">
            {confirming ? (
              <div className="flex flex-wrap items-center gap-2">
                <span className="text-[12.5px] text-ink-2">Every calendar you’ve added this to stops updating.</span>
                <button type="button" disabled={busy} onClick={() => void rotate()}
                  className="h-10 rounded-pill bg-yang px-4 text-[13px] font-bold text-on-accent disabled:opacity-50">
                  Reset it
                </button>
                <button type="button" onClick={() => setConfirming(false)}
                  className="h-10 rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2">Keep it</button>
              </div>
            ) : (
              <button type="button" onClick={() => setConfirming(true)}
                className="inline-flex min-h-[40px] items-center text-[12.5px] font-semibold text-ink-2 hover:text-ink">Reset this link</button>
            )}
          </div>
        </>
      )}
      {note && <p className="mt-2 text-[12.5px] text-ink-2">{note}</p>}
      <MeetEmailToggle />
    </section>
  );
}

/**
 * The switch the meeting emails tell people about.
 *
 * Four templates end with "turn off Email me about meetings in your account", and until this existed
 * that sentence pointed at nothing — an instruction a member could follow only by guessing at a REST
 * route. An email that tells you how to stop it, and then cannot, is worse than one that says nothing.
 *
 * It lives beside the calendar subscription because that is the one place on this page already about
 * how meetings reach you when you are not looking at ArtaQuest. On unless turned off: the person who
 * has never opened a settings panel is exactly the one who needs telling that their week just changed.
 */
function MeetEmailToggle() {
  const [on, setOn] = useState<boolean | null>(null);
  useEffect(() => { meetEmailPrefs().then((r) => setOn(!!r.email_on)).catch(() => setOn(null)); }, []);
  if (on === null) return null;
  return (
    <label className="mt-3 flex min-h-[40px] cursor-pointer items-center gap-2.5 border-t border-line pt-3 text-[12.5px] leading-relaxed text-ink-2">
      <input type="checkbox" checked={on} className="h-[18px] w-[18px] shrink-0 accent-yang"
        onChange={(e) => {
          const next = e.target.checked;
          setOn(next);
          meetEmailPrefs(next).catch(() => setOn(!next)); // put it back if the server disagrees
        }} />
      <span>Email me about my meetings</span>
    </label>
  );
}

/* ───────────────────────── /meet — my meetings ───────────────────────── */

function NewMeetingForm({ seatsMax, onDone, onClose }: {
  seatsMax: number; onDone: (m: MeetRow, warnings: string[]) => void; onClose: () => void;
}) {
  // The next half hour at least an hour out — "13:47" is not a time anybody schedules a meeting for.
  const [initial] = useState(() => tsToZoned(Math.ceil((Math.round(Date.now() / 1000) + 3600) / 1800) * 1800, VIEWER_TZ));
  const [openedAt] = useState(() => Math.round(Date.now() / 1000));
  const [title, setTitle] = useState("");
  const [agenda, setAgenda] = useState("");
  const [date, setDate] = useState(initial.date);
  const [time, setTime] = useState(initial.time);
  const [minutes, setMinutes] = useState(60);
  const [tz, setTz] = useState(VIEWER_TZ);
  const [seats, setSeats] = useState(seatsMax);
  const [guest, setGuest] = useState("");
  const [guests, setGuests] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);

  const start = date && time ? zonedToTs(date, time, tz) : 0;
  const seatOptions = Array.from({ length: Math.max(1, seatsMax - 1) }, (_, i) => String(i + 2));

  function addGuest() {
    const h = guest.trim().replace(/^@/, "");
    if (!h) return;
    setGuests((cur) => (cur.includes(h) || cur.length >= seats - 1 ? cur : [...cur, h]));
    setGuest("");
  }

  async function submit() {
    if (busy) return;
    if (!title.trim()) { setErr("Give the meeting a title."); return; }
    if (!start) { setErr("Pick a date and a time."); return; }
    setBusy(true); setErr(null);
    try {
      const r = await meetCreate({
        title: title.trim(), agenda: agenda.trim(), start, minutes, tz, seats,
        ...(guests.length ? { guests } : {}),
      });
      onDone(r.meet, r.warnings || []);
    } catch (e) {
      setErr(errText(e, "Couldn’t schedule that — try again."));
    }
    setBusy(false);
  }

  return (
    <form className="flex flex-col gap-3.5 rounded-card border border-line bg-space-2 p-4"
      onSubmit={(e) => { e.preventDefault(); void submit(); }}>
      <h2 className="text-[15px] font-semibold text-ink">New meeting</h2>
      {err && <ErrorNote>{err}</ErrorNote>}

      <Field label="Title" required>
        <Input value={title} onChange={(e) => setTitle(e.target.value)} maxLength={60}
          placeholder="What is this meeting for?" />
      </Field>

      <Field label="Agenda" optional
        hint="The call is encrypted end to end; the agenda is not — we can read it, and it travels in calendar invitations">
        <Textarea value={agenda} onChange={(e) => setAgenda(e.target.value)} rows={3} maxLength={500}
          placeholder="What you want to get through" />
      </Field>
      {/* NOT a policy page. title, agenda, time and the whole guest list are plaintext rows served
          in full at /data/ — so the sentence belongs where the host is typing them. */}
      <p className="-mt-2 text-[12px] leading-relaxed text-ink-2">
        Anyone can see that this meeting exists, when it is, and who is invited. Its title and agenda are
        withheld from the public data explorer, but they are not encrypted the way the call is: we can read
        them, and they travel in calendar invitations. Nobody but the people in it can see or hear what
        happens — the call itself is encrypted end to end
      </p>

      <div className="flex flex-col gap-3 sm:flex-row">
        <Field label="Date" className="flex-1">
          <Input type="date" value={date} min={tsToZoned(openedAt, tz).date} onChange={(e) => setDate(e.target.value)} />
        </Field>
        <Field label="Time" className="flex-1">
          <Input type="time" value={time} onChange={(e) => setTime(e.target.value)} />
        </Field>
      </div>

      <div className="flex flex-col gap-3 sm:flex-row">
        <Field label="Length" className="flex-1">
          <Select value={String(minutes)} onChange={(v) => setMinutes(Number(v))} label="Length"
            options={DURATIONS.map((m) => ({ value: String(m), label: durationLabel(m) }))} />
        </Field>
        <Field label="People" className="flex-1"
          hint="A call with no server in the middle tops out at five">
          <Select value={String(seats)} onChange={(v) => { const n = Number(v); setSeats(n); setGuests((cur) => cur.slice(0, Math.max(0, n - 1))); }} label="People"
            options={seatOptions} />
        </Field>
      </div>

      {/* JSX, not a template literal. This was written as a backtick string containing JSX SOURCE, so
          the form rendered the characters `$<span data-ay-skip="1">{longWhen(start)}</span>` at a
          member scheduling a meeting. Field takes a ReactNode, and the skip wrapper is load-bearing:
          a formatted date is a live value the i18n mesh would otherwise persist into the PUBLIC
          translations table. */}
      <Field label="Time zone" hint={start ? <>That is <span data-ay-skip="1">{longWhen(start)}</span> where you are</> : undefined}>
        <Select value={tz} onChange={setTz} label="Time zone" options={ZONES} skipOptions />
      </Field>

      <Field label="Guests" optional hint="Members, by their @username">
        <div className="flex gap-2">
          <Input value={guest} onChange={(e) => setGuest(e.target.value)} placeholder="@username" className="flex-1"
            onKeyDown={(e) => { if (e.key === "Enter") { e.preventDefault(); addGuest(); } }} />
          <button type="button" onClick={addGuest} disabled={!guest.trim() || guests.length >= seats - 1}
            className="h-11 shrink-0 rounded-pill border border-line px-4 text-[13.5px] font-semibold text-ink-2 hover:border-yin-ink hover:text-ink disabled:opacity-50">
            Add
          </button>
        </div>
      </Field>
      {guests.length > 0 && (
        <ul className="-mt-1 flex flex-wrap gap-1.5" data-ay-skip="1">
          {guests.map((h) => (
            <li key={h}>
              <button type="button" onClick={() => setGuests((cur) => cur.filter((x) => x !== h))}
                className="inline-flex h-8 items-center gap-1.5 rounded-pill border border-line px-3 text-[12.5px] text-ink-2 hover:border-yin-ink hover:text-ink">
                @{h}<span aria-hidden>×</span><span className="sr-only">Remove</span>
              </button>
            </li>
          ))}
        </ul>
      )}

      <div className="flex flex-wrap gap-2 pt-1">
        <Button type="submit" disabled={busy}>{busy ? "Scheduling…" : "Schedule it"}</Button>
        <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
      </div>
    </form>
  );
}

/**
 * One line of the agenda.
 *
 * It was a card built the way a search result is built: title, then the full date, then a gold
 * button, on every row. Seven meetings on one afternoon therefore restated the same Wednesday seven
 * times, said "Scheduled" five times, and offered seven identical gold buttons — including one on a
 * meeting that had been cancelled. Nothing in it answered the question a diary is opened to answer,
 * which is *what is next*.
 *
 * The day is now said ONCE, by the heading above the group. What is left on the row is the part
 * that differs: the time, big and tabular so a column of them scans; the title; who is in it. The
 * whole row is the link, which is also what fixes the tap target — the old one was a 24px line of
 * text inside a 100px card, so most of what looked pressable was not.
 *
 * Only the NEXT meeting carries the gold. Gold is the accent that means "this one" and repeating it
 * down a list spends it on nothing; the rest are quiet until their turn comes, and a live meeting
 * takes it back with a ring.
 */
function MeetingRow({ meet, calIcs, lead }: { meet: MeetRow; calIcs: string; lead: boolean }) {
  const ics = oneEventIcs(calIcs, Number(meet.id));
  const dead = meet.phase === "cancelled" || meet.phase === "ended";
  const hot = meet.phase === "live" || meet.phase === "open";
  const action = hot ? "Join" : lead && !dead ? "Open" : "";
  return (
    <article className={cx("group relative flex min-h-[76px] items-center gap-3 rounded-card border p-3 transition-colors sm:gap-4 sm:p-4",
      hot ? "border-yang/50 bg-yang/[0.06]" : dead ? "border-line bg-space-2/60" : "border-line bg-space-2 hover:border-yang/40")}>
      {/* A STRETCHED link rather than a wrapping one: the calendar button is a second destination on
          the same row, and nesting it inside the row's own <a> is invalid HTML. The overlay sits at
          z-0 so everything paints above it, and the content ignores the pointer so clicks fall
          through to it — the calendar button takes its own back. Absolutely positioning that button
          over the row instead is what put it on top of the Open pill. */}
      <Link to={localePath(`/meet/${meet.id}`)} className="absolute inset-0 z-0 rounded-card outline-none"
        aria-label={meet.title} />
      <span aria-hidden
        className={cx("pointer-events-none relative z-[1] flex w-[84px] shrink-0 flex-col items-center justify-center rounded-card px-1 py-1.5 text-center sm:w-[94px]",
          hot ? "bg-yang text-on-accent" : dead ? "bg-veil/5 text-ink-2" : "bg-veil/[0.06] text-ink")}>
        <span className="whitespace-nowrap text-[14.5px] font-bold leading-tight tabular-nums sm:text-[16px]" data-ay-skip="1">
          {clockOnly(meet.start_ts)}
        </span>
        <span className={cx("whitespace-nowrap text-[12px] leading-tight tabular-nums", hot ? "text-on-accent/80" : "text-ink-2")} data-ay-skip="1">
          {clockOnly(meet.end_ts)}
        </span>
      </span>
      <span className="pointer-events-none relative z-[1] min-w-0 flex-1">
        <span className={cx("block truncate text-[15px] font-semibold sm:text-[16px]",
          dead ? "text-ink-2 line-through" : "text-ink group-hover:text-yang")} data-ay-skip="1">
          {meet.title}
        </span>
        <span className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[12.5px] text-ink-2">
          <span data-ay-skip="1">{durationLabel(minutesOf(meet))}</span>
          <StatusPill meet={meet} quiet />
        </span>
        <HostZoneLine meet={meet} />
      </span>
      {action && (
        <span className={cx("pointer-events-none relative z-[1] hidden shrink-0 items-center rounded-pill px-4 text-[13px] font-bold sm:inline-flex sm:h-10",
          hot ? "bg-yang text-on-accent shadow-card" : "border border-yang/50 text-yang")}>
          {action}
        </span>
      )}
      {ics && !dead && (
        <a href={ics} aria-label="Add this meeting to your calendar" title="Add this one to your calendar"
          className="relative z-[1] grid h-10 w-10 shrink-0 place-items-center rounded-card text-ink-3 transition-colors hover:bg-veil/10 hover:text-ink">
          <CalPlusGlyph />
        </a>
      )}
    </article>
  );
}

const CalPlusGlyph = ({ size = 17 }: { size?: number }) => (
  <svg viewBox="0 0 24 24" width={size} height={size} aria-hidden
    fill="none" stroke="currentColor" strokeWidth={1.7} strokeLinecap="round" strokeLinejoin="round">
    <rect x="3.5" y="5.5" width="17" height="15" rx="3" /><path d="M8 3.5v4M16 3.5v4M3.5 10.5h17M12 13.5v4.5M9.75 15.75h4.5" />
  </svg>
);

function MeetList({ embedded = false }: { embedded?: boolean }) {
  const nav = useNavigate();
  const [scope, setScope] = useState<"upcoming" | "past">("upcoming");
  const [items, setItems] = useState<MeetRow[] | null>(null);
  const [next, setNext] = useState<number | null>(null);
  const [more, setMore] = useState(false);
  const [failed, setFailed] = useState(false);
  const [cal, setCal] = useState<MeetCal | null>(null);
  const [seatsMax, setSeatsMax] = useState(5);
  const [composing, setComposing] = useState(false);
  /** The confirmation carries the host's own title and the server's per-guest warnings, so it is
   *  held apart from the sentence around it — those two pieces get the skip marker, the copy does not. */
  const [note, setNote] = useState<{ title: string; warnings: string[] } | null>(null);
  const [starting, setStarting] = useState(false);
  const [startErr, setStartErr] = useState<string | null>(null);
  const [now, setNow] = useState(() => Math.round(Date.now() / 1000));
  const seq = useRef(0);

  // The relative line ("in 12 minutes") is the only thing on this page that has to keep moving.
  useEffect(() => {
    const t = window.setInterval(() => setNow(Math.round(Date.now() / 1000)), 30000);
    return () => window.clearInterval(t);
  }, []);

  const load = useCallback((cursor?: number) => {
    const mine = ++seq.current;
    if (cursor) setMore(true);
    meetList({ scope, ...(cursor ? { cursor } : {}) })
      .then((p) => {
        if (mine !== seq.current) return;
        setFailed(false);
        setItems((prev) => (cursor && prev ? [...prev, ...p.items] : p.items));
        setNext(p.next);
        setCal(p.cal);
        if (p.seats_max) setSeatsMax(p.seats_max);
      })
      // A FAILED request is not an empty diary. Falling through to the empty state would tell a
      // member with six meetings this week that they have none, on precisely the request that
      // did not come back.
      .catch(() => { if (mine === seq.current && !cursor) { setItems(null); setNext(null); setFailed(true); } })
      .finally(() => { if (mine === seq.current) setMore(false); });
  }, [scope]);

  useEffect(() => { setItems(null); load(); }, [load]);

  /** THE LIST KEEPS UP. `phase` is computed by the server at fetch time, so a page left open through
   *  T-15m used to keep saying "Scheduled" about the meeting the member was about to join, with no
   *  Join on the row until a reload. Re-read once a minute while the tab is visible, and on return. */
  useEffect(() => {
    const again = () => { if (!document.hidden && scope === "upcoming") load(); };
    const t = window.setInterval(again, 60000);
    document.addEventListener("visibilitychange", again);
    return () => { window.clearInterval(t); document.removeEventListener("visibilitychange", again); };
  }, [load, scope]);

  /** The list, cut into days. The server already returns them in order, so this is a fold rather
   *  than a sort — and it stays a fold, because re-sorting here would silently disagree with the
   *  cursor the "load more" button pages on. */
  const groupedByDay = useMemo(() => {
    const out: { key: string; heading: string; items: MeetRow[] }[] = [];
    for (const m of items || []) {
      const key = dayKeyOf(m.start_ts);
      const last = out[out.length - 1];
      if (last && last.key === key) { last.items.push(m); continue; }
      out.push({ key, heading: dayHeading(m.start_ts), items: [m] });
    }
    return out;
  }, [items]);

  /** The one meeting worth pointing at: the soonest that has not been cancelled or finished. In the
   *  past scope there is no such thing, and nothing is accented — a diary of what already happened
   *  has no next. */
  const leadId = useMemo(() => {
    if (scope !== "upcoming") return -1;
    const m = (items || []).find((x) => x.phase !== "cancelled" && x.phase !== "ended");
    return m ? m.id : -1;
  }, [items, scope]);

  /** One press: a meeting that has already started, and straight into it. `starting` is NOT cleared
   *  on the way out — the navigation is the success, and re-enabling the button during it is how a
   *  second press books a second meeting nobody asked for. */
  async function startNow() {
    if (starting) return;
    setStarting(true); setStartErr(null);
    try {
      const r = await meetNow({ tz: VIEWER_TZ });
      nav(localePath(`/meet/${r.meet.id}`));
    } catch (e) {
      setStarting(false);
      setStartErr(errText(e, "Couldn’t start a meeting just now — try again."));
    }
  }

  if (!isLoggedIn()) {
    // PageHero owns the page's one <h1>, so the gate here is an EmptyState rather than SignInGate —
    // two <h1>s is what ClientNav's route-change focus lands on, and it has to land on one thing.
    return (
      <div className="flex flex-col gap-6 pb-12">
        <div className="mx-auto w-full max-w-[1076px]">
          <PageHero eyebrow="Community" title="Meet"
            lede="In your calendar, in a room nobody else can listen to." />
        </div>
        <EmptyState className="mx-auto w-full max-w-[1076px]" title="Sign in to see your meetings"
          body="Your meetings, the people in them and the key that opens the room all belong to your account — there is no link that lets anybody else in."
          action={<Button href="/login/">Sign in</Button>} />
      </div>
    );
  }

  /* The list WITHOUT a page around it, so ArtaChat can hold it beside the conversations. A meeting
     is a call with a time on it and the room it opens is an ArtaChat room, so the two were never
     separate things — only separate pages. `rail` is the calendar-subscription column, which the
     host page owns when this is embedded. */
  const body = (
    <>
          <Toolbar
            filters={
              <Segmented className={SEG_HIT} label="Which meetings" value={scope} onChange={(v) => setScope(v as "upcoming" | "past")}
                options={[{ value: "upcoming", label: "Upcoming" }, { value: "past", label: "Past" }]} />
            }
            trailing={!composing && (
              <>
                {/* The loudest control on the page, because it is the shortest path in the product:
                    nothing → a room you are already in. Scheduling is the considered thing next to it. */}
                <Button className={BTN_HIT} disabled={starting} onClick={() => void startNow()}>
                  {starting ? "Starting…" : "Meet now"}
                </Button>
                <Button className={BTN_HIT} variant="outline" onClick={() => setComposing(true)}>New meeting</Button>
              </>
            )}
          />

          {startErr && <ErrorNote>{startErr}</ErrorNote>}

          {note && (
            <StatusNote className="py-3">
              <span data-ay-skip="1">“{note.title}”</span>{" "}
              {note.warnings.length ? "is scheduled" : "is scheduled — it’s in the list below"}
              {note.warnings.length > 0 && <span data-ay-skip="1">. {note.warnings.join(" ")}</span>}
            </StatusNote>
          )}

          {composing && (
            <NewMeetingForm seatsMax={seatsMax}
              onClose={() => setComposing(false)}
              onDone={(m, warnings) => {
                setComposing(false);
                setNote({ title: m.title, warnings });
                setScope("upcoming");
                load();
              }} />
          )}

          {failed ? (
            <ErrorNote>Couldn’t load your meetings. <button type="button" className="-my-1 inline-block py-1 font-semibold underline" onClick={() => load()}>Try again</button></ErrorNote>
          ) : items === null ? (
            <StatusNote>Loading your meetings…</StatusNote>
          ) : items.length === 0 ? (
            <EmptyState
              title={scope === "upcoming" ? "Nothing scheduled" : "Nothing behind you yet"}
              body={scope === "upcoming"
                ? "Schedule a meeting and everyone invited gets it in their own calendar, in their own time zone."
                : "Meetings you have been part of appear here once they are over."}
              action={scope === "upcoming" && !composing
                ? <Button onClick={() => setComposing(true)}>New meeting</Button>
                : undefined} />
          ) : (
            <>
              {/* Grouped by the day it falls on, in the READER's zone. The day was previously
                  repeated in full on every row, so an afternoon of seven meetings said the same
                  Wednesday seven times and the eye had nothing to hold on to. The lead meeting —
                  the first one still ahead — is the only row that carries the accent. */}
              <div className="flex flex-col gap-5">
                {groupedByDay.map((g) => (
                  <section key={g.key} aria-label={g.heading}>
                    <h2 className="mb-2 flex flex-wrap items-baseline gap-x-2 px-0.5 text-[13px] font-bold uppercase tracking-[0.07em] text-ink-2">
                      <span data-ay-skip="1">{g.heading}</span>
                      <span className="text-[12px] font-semibold normal-case tracking-normal text-ink-2" data-ay-skip="1">
                        {fmtRelative(g.items[0].start_ts, now)}
                      </span>
                    </h2>
                    <ul className="flex flex-col gap-2">
                      {g.items.map((m) => (
                        <li key={m.id}>
                          <MeetingRow meet={m} calIcs={cal?.ics || ""} lead={m.id === leadId} />
                        </li>
                      ))}
                    </ul>
                  </section>
                ))}
              </div>
              {next != null && <LoadMoreButton onClick={() => load(next)} loading={more} />}
            </>
          )}
    </>
  );

  /* Embedded in ArtaChat, the calendar subscription and the email switch still need a home — the
     meeting letters point at them ("turn off Email me about my meetings"), and this is now the
     only page the list lives on. */
  if (embedded) return <>{body}<CalendarPanel cal={cal} failed={failed} onRotate={setCal} /></>;

  return (
    <div className="flex flex-col gap-5 pb-12">
      <div className="mx-auto w-full max-w-[1076px]">
        <PageHero eyebrow="Community" title="Meet"
          lede="In your calendar, in a room nobody else can listen to — not even us." />
      </div>

      <div className="mx-auto flex w-full max-w-[1076px] flex-col gap-4 md:flex-row md:items-start lg:gap-7">
        <main className="flex w-full min-w-0 flex-col gap-4 md:max-w-2xl md:flex-1">{body}</main>

        <aside className="flex w-full flex-col gap-3 md:order-2 md:w-[300px] md:shrink-0 lg:w-[330px]"
          aria-label="Search, calendar and what Meet is">
          <CalendarPanel cal={cal} failed={failed} onRotate={setCal} />
          <PrivacyNote />
        </aside>
      </div>
    </div>
  );
}

/** The meetings list, mounted inside ArtaChat. */
export function MeetingsPanel() { return <MeetList embedded />; }

/* ───────────────────────── /meet/:id — one meeting ───────────────────────── */

function HostControls({ meet, busy, now, onInvite, onRetime, onEdit, onEnd, onCancel }: {
  meet: MeetRow; busy: boolean; now: number;
  onInvite: (handle: string) => void;
  onRetime: (start: number, minutes: number, tz: string) => void;
  onEdit: (title: string, agenda: string) => void;
  onEnd: () => void;
  onCancel: () => void;
}) {
  const [handle, setHandle] = useState("");
  const [open, setOpen] = useState(false);
  const [editing, setEditing] = useState(false);
  const [title, setTitle] = useState(String(meet.title || ""));
  const [agenda, setAgenda] = useState(String(meet.agenda || ""));
  const [confirming, setConfirming] = useState(false);
  const [confirmEnd, setConfirmEnd] = useState(false);
  const started = Number(meet.start_ts) <= now;
  const from = useMemo(() => tsToZoned(Number(meet.start_ts), meet.tz || VIEWER_TZ), [meet.start_ts, meet.tz]);
  const [date, setDate] = useState(from.date);
  const [time, setTime] = useState(from.time);
  const [minutes, setMinutes] = useState(minutesOf(meet));
  const tz = meet.tz || VIEWER_TZ;

  return (
    <section className="rounded-card border border-line bg-space-2 p-4" aria-label="Host controls">
      <h2 className="text-[14px] font-semibold text-ink">You’re hosting</h2>

      <div className="mt-3 flex gap-2">
        <Input value={handle} onChange={(e) => setHandle(e.target.value)} placeholder="@username" className="flex-1"
          aria-label="Invite a member by username"
          onKeyDown={(e) => { if (e.key === "Enter") { e.preventDefault(); if (!busy && handle.trim()) { onInvite(handle); setHandle(""); } } }} />
        <button type="button" disabled={busy || !handle.trim()} onClick={() => { onInvite(handle); setHandle(""); }}
          className="h-11 shrink-0 rounded-pill bg-yang px-4 text-[13.5px] font-bold text-on-accent disabled:opacity-50">
          Invite
        </button>
      </div>

      {/* THE WORDS. A typo in a title used to be permanent from the page, though the server took
          a new one all along. */}
      <div className="mt-3 border-t border-line pt-3">
        <button type="button" aria-expanded={editing}
          onClick={() => setEditing((o) => { if (!o) { setTitle(String(meet.title || "")); setAgenda(String(meet.agenda || "")); } return !o; })}
          className="inline-flex h-10 items-center rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2 transition-colors hover:border-yin-ink hover:text-ink">
          {editing ? "Keep the words" : "Title and agenda"}
        </button>
        {editing && (
          <div className="mt-2.5 flex flex-col gap-2.5">
            <Field label="Title" required><Input value={title} onChange={(e) => setTitle(e.target.value)} maxLength={60} /></Field>
            <Field label="Agenda" optional><Textarea value={agenda} onChange={(e) => setAgenda(e.target.value)} rows={3} maxLength={500} /></Field>
            <div>
              <button type="button" disabled={busy || !title.trim()} onClick={() => { onEdit(title.trim(), agenda.trim()); setEditing(false); }}
                className="h-10 rounded-pill bg-yang px-4 text-[13px] font-bold text-on-accent disabled:opacity-50">Save</button>
            </div>
          </div>
        )}
      </div>

      {/* Not while it is happening. Moving a meeting that has already started is not a thing a
          host does — they invite the missing person, or they end it — and the server would refuse
          the new start as being in the past anyway. */}
      {meet.status === "scheduled" && !started && (
      <div className="mt-3 border-t border-line pt-3">
        {/* Refill from the meeting each time the panel opens. Initialising the fields once meant
            that after a successful retime the form still showed the OLD time, and a second edit
            would quietly move the meeting back to it. */}
        {/* A REAL control. The host's two levers — move it, call it off — were 19px runs of text
            stacked between hairlines, which reads as a list of headings and sits well under any
            reasonable thumb. They are buttons now, at the height every other control here uses. */}
        <button type="button" aria-expanded={open}
          onClick={() => setOpen((o) => {
            if (!o) { setDate(from.date); setTime(from.time); setMinutes(minutesOf(meet)); }
            return !o;
          })}
          className="inline-flex h-10 items-center rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2 transition-colors hover:border-yin-ink hover:text-ink">
          {open ? "Keep the time" : "Change the time"}
        </button>
        {open && (
          <div className="mt-2.5 flex flex-col gap-2.5">
            <div className="flex flex-col gap-2.5 sm:flex-row">
              <Field label="Date" className="flex-1"><Input type="date" value={date} min={tsToZoned(now, tz).date} onChange={(e) => setDate(e.target.value)} /></Field>
              <Field label="Time" className="flex-1"><Input type="time" value={time} onChange={(e) => setTime(e.target.value)} /></Field>
            </div>
            <Field label="Length"
              hint={`Chosen in ${tz}. Everyone sees it in their own time zone`}>
              <Select value={String(minutes)} onChange={(v) => setMinutes(Number(v))} label="Length"
                options={DURATIONS.map((m) => ({ value: String(m), label: durationLabel(m) }))} />
            </Field>
            <div>
              <button type="button" disabled={busy || !date || !time}
                onClick={() => onRetime(zonedToTs(date, time, tz), minutes, tz)}
                className="h-10 rounded-pill bg-yang px-4 text-[13px] font-bold text-on-accent disabled:opacity-50">
                Move the meeting
              </button>
              <p className="mt-1.5 text-[12px] leading-relaxed text-ink-2">
                Everyone invited is told, and every subscribed calendar updates itself
              </p>
            </div>
          </div>
        )}
      </div>
      )}

      {/* ENDING is not cancelling. A meeting that ran and finished early used to have only "Cancel",
          which emails every guest that it was called off. */}
      {started && Number(meet.end_ts) > now && (
        <div className="mt-3 border-t border-line pt-3">
          {confirmEnd ? (
            <div className="flex flex-wrap items-center gap-2">
              <span className="text-[12.5px] text-ink-2">The room closes for everyone and the entry keeps its time.</span>
              <button type="button" disabled={busy} onClick={() => { setConfirmEnd(false); onEnd(); }}
                className="h-10 rounded-pill bg-yang px-4 text-[13px] font-bold text-on-accent disabled:opacity-50">End it</button>
              <button type="button" onClick={() => setConfirmEnd(false)}
                className="h-10 rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2">Keep going</button>
            </div>
          ) : (
            <button type="button" onClick={() => setConfirmEnd(true)}
              className="inline-flex h-10 items-center rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2 transition-colors hover:border-yin-ink hover:text-ink">End the meeting</button>
          )}
        </div>
      )}

      <div className="mt-3 border-t border-line pt-3">
        {confirming ? (
          <div className="flex flex-wrap items-center gap-2">
            <span className="text-[12.5px] text-ink-2">Everyone invited is told, and it shows as cancelled in their calendar.</span>
            <button type="button" disabled={busy} onClick={onCancel}
              className="h-10 rounded-pill bg-yang px-4 text-[13px] font-bold text-on-accent disabled:opacity-50">Cancel it</button>
            <button type="button" onClick={() => setConfirming(false)}
              className="h-10 rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2">Keep it</button>
          </div>
        ) : (
          <button type="button" onClick={() => setConfirming(true)}
            className="inline-flex h-10 items-center rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2 transition-colors hover:border-yin-ink hover:text-ink">Cancel this meeting</button>
        )}
      </div>
    </section>
  );
}

/**
 * HOW YOU WILL JOIN — the choice, before the door.
 *
 * Somebody on a train who knows their connection is poor should be able to say so DELIBERATELY,
 * and arrive with sound only; somebody who has never thought about it should never be asked. So
 * this is one sentence and a link, not a form: the default comes from the device and the link
 * itself (lib/webrtc's suggestedMode, via callModePref), and the choice is remembered per device
 * because it is a fact about someone's morning rather than about this meeting.
 *
 * It writes the preference rather than passing it down: the call surface is mounted later, by
 * RoomThread, from a completely different branch of this page, and RoomCall reads the same
 * preference on the way in. One value, two surfaces, no prop threaded through a component that
 * has nothing to do with cameras.
 */
function JoinAs() {
  const [mode, setMode] = useState<CallMode>(callModePref);
  const [suggested] = useState(deviceSuggestedMode);
  const [open, setOpen] = useState(false);
  const chosen = CALL_MODES.find((m) => m.value === mode);
  return (
    <div className="mt-4 border-t border-line pt-3 text-start">
      {/* SEE YOURSELF BEFORE ANYONE ELSE DOES. The preview opens the camera and microphone on
          request, shows the picture and the level, and lets the member pick which device — the
          choice is remembered for the call and for the next one. */}
      <PreJoin mode={mode} />
      <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
        <p className="text-[12.5px] text-ink-2">
          You’ll join with <span className="font-semibold text-ink">{chosen?.label}</span>
        </p>
        {/* 40px of height even though it reads as a link: it is the one control on this panel a
            member on a phone actually has to hit. */}
        <button type="button" onClick={() => setOpen((o) => !o)} aria-expanded={open}
          className="inline-flex h-10 items-center text-[12.5px] font-semibold text-ink-2 underline underline-offset-2 hover:text-ink">
          {open ? "Keep it" : "Change"}
        </button>
      </div>
      {!open && chosen && <p className="mt-1 text-[12px] leading-relaxed text-ink-2">{chosen.blurb}</p>}
      {open && (
        <div className="mt-2.5">
          <CallModeChoice value={mode} suggested={suggested}
            onChange={(m) => { setMode(m); rememberCallMode(m); setOpen(false); }} />
          <p className="mt-2 text-[12px] leading-relaxed text-ink-2">
            A call with no server in it means everyone sends their own camera to everyone else, so on a
            small connection the picture is what has to give — never the voice. You can change this during
            the meeting
          </p>
        </div>
      )}
    </div>
  );
}

/**
 * The join panel — the whole point of the page.
 *
 * It never mounts the call surface without a key. A member who joins the roster with no key opens
 * their camera and is invisible to everyone else, because every signalling send returns early
 * without one: the failure looks exactly like a broken meeting and says nothing. So each keyless
 * state below names what is actually happening and who can fix it.
 */
function JoinPanel({ lobby, busy, now, opening, onOpen, guests }: {
  lobby: MeetLobby; guests: MeetGuest[]; busy: boolean; now: number; opening: boolean; onOpen: () => void;
}) {
  // WHAT bootChat MADE OF THIS BROWSER. It has three outcomes that publish NO device key — one
  // needs the member's recovery code, two are hard failures — and all three are reported only on
  // /messages/. Ignoring them left a member reading "Handing your device the key…" for the length of
  // the meeting, about a key that was never coming, while this page advertised them to everyone else
  // as somebody to seal to.
  const [chatState, setChatState] = useState(getChatState);
  useEffect(() => subscribeChat(() => setChatState(getChatState())), []);
  const { meet, phase } = lobby;
  // Never name MYSELF as the person I am waiting for. The server computes holders from the seals it
  // can see; this device's own view of whether it holds the key is the one that decided we are here.
  const holders = lobby.holders.filter((u) => u !== lobby.me);
  const present = lobby.present_holders.filter((u) => u !== lobby.me);
  const nameOf = (uid: number) => guests.find((g) => g.id === uid)?.name || "Another guest";

  if (phase === "cancelled") {
    return (
      <div className="rounded-card border border-line bg-space-2 p-5">
        <p className="text-[15px] font-semibold text-ink">This meeting was cancelled</p>
        <p className="mt-1.5 text-[13.5px] leading-relaxed text-ink-2">
          It stays here, and in the calendars subscribed to it, so nobody turns up to it by mistake
        </p>
      </div>
    );
  }

  if (phase === "ended") {
    return (
      <div className="rounded-card border border-line bg-space-2 p-5">
        <p className="text-[15px] font-semibold text-ink">This meeting is over</p>
        {/* This says the room is gone, and Meetings::tick() now genuinely empties it — Rooms deletes a
            room when its last member leaves. It did NOT, for a while: the sweep unbound the room and
            left it standing, so this paragraph was false. A promise about what happens to people's
            words is not a thing to be approximately right about; the code was changed to match the
            sentence rather than the sentence softened to match the code. */}
        <p className="mt-1.5 text-[13.5px] leading-relaxed text-ink-2">
          The room it was held in was disposable and is gone. Nothing of what was said survives on our side —
          there was never a copy here to keep
        </p>
      </div>
    );
  }

  if (phase === "waiting") {
    return (
      <div className="rounded-card border border-line bg-space-2 p-5">
        <p className="text-[15px] font-semibold text-ink">Opens <span data-ay-skip="1">{fmtRelative(Number(meet.start_ts) - 900, now)}</span></p>
        <p className="mt-1.5 text-[13.5px] leading-relaxed text-ink-2">
          The room is made fifteen minutes before and thrown away after, so an old invitation still
          works on a new laptop
        </p>
        <JoinAs />
      </div>
    );
  }

  // phase is open or live from here down.
  if (!lobby.room_id) {
    return (
      <div className="rounded-card border border-line bg-space-2 p-5 text-center">
        <p className="text-[15px] font-semibold text-ink">Ready when you are</p>
        <p className="mx-auto mt-1.5 max-w-sm text-[13.5px] leading-relaxed text-ink-2">
          Whoever opens it first makes the room and its key. Everyone else is handed the key as they arrive
        </p>
        <Button className="mt-4 h-12 px-7 text-[15px]" disabled={busy || opening || !lobby.can_open} onClick={onOpen}>
          {opening ? "Opening…" : "Open the meeting"}
        </Button>
        <JoinAs />
      </div>
    );
  }

  // Nothing below can happen without a device key, and these two states mean this browser has none.
  // Say so where the member is, rather than letting them wait for something that is not coming.
  if (chatState.fatal) {
    return (
      <div className="rounded-card border border-line bg-space-2 p-5">
        <p className="text-[15px] font-semibold text-ink">This browser can’t hold the key</p>
        <p className="mt-1.5 text-[13.5px] leading-relaxed text-ink-2" data-ay-skip="1">{chatState.fatal}</p>
      </div>
    );
  }
  if (chatState.recovery === "restore") {
    return (
      <div className="rounded-card border border-line bg-space-2 p-5">
        <p className="text-[15px] font-semibold text-ink">Enter your recovery code first</p>
        <p className="mt-1.5 text-[13.5px] leading-relaxed text-ink-2">
          Your conversations are sealed to a key this browser doesn’t have yet, so nobody can hand it this
          meeting’s key either. Restore it once and both work here.
        </p>
        <a href={localePath("/messages/")}
          className="mt-3 inline-flex h-10 items-center rounded-pill bg-yang px-4 text-[13px] font-bold text-on-accent hover:opacity-90">
          Restore this device
        </a>
      </div>
    );
  }

  if (present.length) {
    return (
      <div className="rounded-card border border-line bg-space-2 p-5">
        <p className="text-[15px] font-semibold text-ink">Handing your device the key…</p>
        <p className="mt-1.5 text-[13.5px] leading-relaxed text-ink-2">
          <span data-ay-skip="1">{nameOf(present[0])}</span> is in the room and their browser is sealing the key to
          this device. It takes a few seconds, and it is the only way in — we don’t hold a copy to give you
        </p>
        <JoinAs />
      </div>
    );
  }

  if (holders.length) {
    return (
      <div className="rounded-card border border-line bg-space-2 p-5">
        <p className="text-[15px] font-semibold text-ink">Waiting for someone who can open the room</p>
        <p className="mt-1.5 text-[13.5px] leading-relaxed text-ink-2">
          <span data-ay-skip="1">{nameOf(holders[0])}</span> holds this room’s key but isn’t here right now. The
          moment they open this page, your device is sealed in — nothing here can hand it over on their behalf
        </p>
        <JoinAs />
      </div>
    );
  }

  return (
    <div className="rounded-card border border-line bg-space-2 p-5">
      <p className="text-[15px] font-semibold text-ink">Nobody here holds this room’s key yet</p>
      <p className="mt-1.5 text-[13.5px] leading-relaxed text-ink-2">
        The room is open but its key hasn’t reached anyone who is here. Stay on this page — the first key-holder
        to arrive seals it to you automatically
      </p>
      <JoinAs />
    </div>
  );
}

function MeetingPage({ id }: { id: number }) {
  const nav = useNavigate();
  const [meet, setMeet] = useState<MeetRow | null>(null);
  /** Set when this meeting is an ArtaCast recording — the host then gets the episode recorder in
   *  the call, and everyone's camera opens on the studio profile. */
  const [episode, setEpisode] = useState<EpisodeSpec | null>(null);
  const [guests, setGuests] = useState<MeetGuest[]>([]);
  const [cal, setCal] = useState<MeetCal | null>(null);
  const [me, setMe] = useState(0);
  const [lobby, setLobby] = useState<MeetLobby | null>(null);
  const [hasKey, setHasKey] = useState(false);
  const [gone, setGone] = useState(false);
  const [loading, setLoading] = useState(true);
  const [note, setNote] = useState<string | null>(null);
  const [err, setErr] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [opening, setOpening] = useState(false);
  const [now, setNow] = useState(() => Math.round(Date.now() / 1000));
  const joinedRoom = useRef(0);
  /** Poll ticks, so a non-anchor still seals occasionally — see the distribution loop. */
  const ticks = useRef(0);
  /** The poll's own tick, so an action can pull the next one forward instead of waiting out the
   *  interval — opening a meeting and then watching a spinner for five seconds reads as broken. */
  const tickNow = useRef<() => void>(() => {});

  /**
   * REGISTER THIS DEVICE'S KEY FIRST.
   *
   * lib/rooms only ever loads an identity; it is bootChat that PUBLISHES the public half into
   * aq_chat_keys. Without that row the server cannot list this device as needing the room key,
   * nobody can seal to it, and the meeting fails silently for exactly one person. It is also the
   * onboarding path: a member who has never opened ArtaChat gets a device key by opening a meeting.
   */
  useEffect(() => { void bootChat(); }, []);

  // "Starts in 12 minutes" has to keep counting, and the join window opens on a clock rather than
  // on a response — so the page's idea of now cannot come only from the poll.
  useEffect(() => {
    const t = window.setInterval(() => setNow(Math.round(Date.now() / 1000)), 15000);
    return () => window.clearInterval(t);
  }, []);

  useEffect(() => {
    let stop = false;
    setLoading(true); setGone(false); setMeet(null); setLobby(null); setHasKey(false);
    joinedRoom.current = 0;
    meetGet(id)
      .then((r) => {
        if (stop) return;
        setMeet(r.meet); setGuests(r.guests); setMe(r.me); setCal(r.cal);
        // Only a meeting that SAYS it is an episode is asked about — the title is what Cast writes,
        // and a 404 here is an ordinary meeting, not an error.
        if (/^ArtaCast/.test(String(r.meet.title || "")) || String(r.meet.context_type) === "book") {
          castEpisode(id).then((e) => { if (!stop && e?.ok) setEpisode(e); }).catch(() => undefined);
        }
      })
      .catch((e) => {
        if (stop) return;
        if (e instanceof ApiError && (e.status === 404 || e.status === 403)) setGone(true);
        else setErr("Couldn’t load this meeting.");
      })
      .finally(() => { if (!stop) setLoading(false); });
    return () => { stop = true; };
  }, [id]);

  useEffect(() => {
    let stop = false, dead = false;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let inFlight = false;

    async function tick() {
      ticks.current += 1;
      if (inFlight || dead) return;
      inFlight = true;
      // A tick pulled forward by an action must RETIRE the one that was pending, or the two chains
      // both keep scheduling successors and every button press doubles the poll rate for good.
      if (timer) { clearTimeout(timer); timer = undefined; }
      let wait = CALM_POLL_MS;
      try {
        const L = await meetLobby(id);
        if (stop) return;
        setLobby(L);
        setMeet(L.meet);
        setGuests(L.guests);
        if (L.me) setMe(L.me);
        setNote(null);
        // The window opens on a clock, not on a response — so the last couple of minutes before it
        // poll at the live cadence too, or a member sits on "Opens in a moment" for half a minute
        // after it already has.
        const toOpen = Number(L.meet.start_ts) - 900 - Math.round(Date.now() / 1000);
        wait = L.phase === "open" || L.phase === "live" || (L.phase === "waiting" && toOpen < 120)
          ? LIVE_POLL_MS : CALM_POLL_MS;

        /* ── THE DISTRIBUTION LOOP ──────────────────────────────────────────────────────────
           Every tick, from every present key-holder, in this order. roomKey() caches per room for
           the tab's lifetime and distributeRoomKey() reads that same module cache, so the repeat
           calls cost one request and no crypto — and they are what seals the key to a guest who
           arrives late, or who cleared their site data and registered a new device key ten minutes
           into the meeting. RoomThread fires distributeRoomKey ONCE per tab; that is not a loop and
           this does not rely on it. Do not "de-duplicate" these away. */
        if (!L.room) {
          setHasKey(false);
        } else {
          const k = await roomKey(L.room, L.me);
          if (stop) return;
          setHasKey(!!k);
          if (k) {
            if (L.unseated.length) await meetSeat(id).catch(() => undefined);
            // PREFER THE ANCHOR, NEVER DEPEND ON IT. Every key-holder used to seal on every tick,
            // which is what heals a guest who arrives late or re-registers mid-meeting — so this
            // does not gate on the election, it DEFERS to it: the steadiest link keeps doing it
            // every tick, everyone else drops to roughly one in four. The healing property is
            // untouched (a newcomer still waits at most a few ticks even if the anchor has gone
            // silent), and the redundant sealing that used to scale with the size of the room does
            // not. Do not turn this into a hard gate — an election that has not resolved must never
            // mean nobody lets anybody in.
            if (shouldAnchor(L.room.id, L.me) || ticks.current % 4 === 0) {
              await distributeRoomKey(L.room, L.me);
            }
          }
        }
      } catch (e) {
        if (stop) return;
        if (e instanceof ApiError && (e.status === 404 || e.status === 403)) { dead = true; setGone(true); }
        else setNote("Couldn’t reach the meeting — retrying.");
      } finally {
        inFlight = false;
      }
      if (!stop && !dead && !timer && !document.hidden) timer = setTimeout(() => void tick(), wait);
    }

    tickNow.current = () => { if (!inFlight) void tick(); };
    void tick();
    const onVis = () => { if (!document.hidden && !timer && !inFlight) void tick(); };
    document.addEventListener("visibilitychange", onVis);
    return () => {
      stop = true;
      clearTimeout(timer);
      tickNow.current = () => {};
      document.removeEventListener("visibilitychange", onVis);
    };
  }, [id]);

  // Being in the room and being on the call are two different rosters. Join once per bound room —
  // once only, so leaving the call does not immediately put you back in it.
  const roomId = Number(lobby?.room_id || 0);
  const [joinTry, setJoinTry] = useState(0);
  useEffect(() => {
    if (!roomId || !hasKey || joinedRoom.current === roomId) return;
    joinedRoom.current = roomId;
    // A failed join is retried, and said. Marking the room joined BEFORE the answer meant one lost
    // request left the member looking at the chat with no call and no explanation.
    void roomsCall(roomId, "join").catch(() => {
      joinedRoom.current = 0;
      setNote("Couldn’t join the call — trying again.");
      window.setTimeout(() => setJoinTry((t) => t + 1), 3000);
    });
  }, [roomId, hasKey, joinTry]);

  const isHost = !!meet && Number(meet.host_id) === me && me > 0;
  const myRsvp: MeetRsvp = guests.find((g) => g.id === me)?.rsvp || "none";
  const live = roomId > 0 && hasKey && me > 0;

  async function act(job: () => Promise<void>, fallback: string) {
    if (busy) return;
    setBusy(true); setErr(null);
    try { await job(); } catch (e) { setErr(errText(e, fallback)); }
    setBusy(false);
  }

  const doRsvp = (reply: "yes" | "no" | "maybe") => act(async () => {
    const r = await meetRsvp(id, reply);
    setMeet(r.meet); setGuests(r.guests);
  }, "Couldn’t save that reply — try again.");

  const doInvite = (handle: string) => {
    const h = handle.trim().replace(/^@/, "");
    if (!h) return;
    void act(async () => {
      // invite answers with the uid it resolved, not a guest list — the poll is what redraws the
      // list, and pulling its next tick forward is cheaper than a second round trip here.
      await meetInvite(id, h);
      tickNow.current();
    }, "Couldn’t invite that member.");
  };

  const doUninvite = (uid: number) => act(async () => {
    const r = await meetUninvite(id, uid);
    if (r.guests) setGuests(r.guests); else setGuests((cur) => cur.filter((g) => g.id !== uid));
  }, "Couldn’t remove that guest.");

  const doRetime = (start: number, minutes: number, tz: string) => act(async () => {
    if (!start) throw new Error("Pick a date and a time.");
    const r = await meetUpdate({ id, start, minutes, tz });
    setMeet(r.meet);
    tickNow.current();
  }, "Couldn’t move the meeting.");

  const [confirmDrop, setConfirmDrop] = useState(false);
  const [askOpen, setAskOpen] = useState(false);
  const [askAt, setAskAt] = useState("");
  const doAsk = () => act(async () => {
    const t = Math.round(new Date(askAt).getTime() / 1000);
    if (!t || Number.isNaN(t)) throw new Error("Pick a date and a time.");
    const r = await meetRetime(id, t);
    setMeet(r.meet); setAskOpen(false); setAskAt("");
    tickNow.current();
  }, "Couldn’t send that suggestion.");
  const doAnswerAsk = (accept: boolean) => act(async () => {
    const r = await meetRetimeRespond(id, accept);
    setMeet(r.meet);
    tickNow.current();
  }, "Couldn’t answer that suggestion.");

  const doCancel = () => act(async () => {
    const r = await meetCancel(id);
    setMeet(r.meet);
    tickNow.current();
  }, "Couldn’t cancel the meeting.");
  const doEdit = (title: string, agenda: string) => act(async () => {
    const r = await meetUpdate({ id, title, agenda });
    setMeet(r.meet);
  }, "Couldn’t save that.");
  const doEnd = () => act(async () => {
    const r = await meetEnd(id);
    setMeet(r.meet);
    tickNow.current();
  }, "Couldn’t end the meeting.");
  const doLeave = () => act(async () => {
    await meetLeave(id);
    nav(localePath("/messages/?box=meetings"));
  }, "Couldn’t leave the meeting.");
  const [confirmLeave, setConfirmLeave] = useState(false);
  const [copied, setCopied] = useState(false);
  const copyLink = () => {
    const url = window.location.origin + localePath(`/meet/${id}`);
    navigator.clipboard?.writeText(url).then(() => { setCopied(true); window.setTimeout(() => setCopied(false), 2000); }).catch(() => setNote("Couldn’t copy — the address bar has the link."));
  };

  async function doOpen() {
    if (opening) return;
    setOpening(true); setErr(null);
    try {
      await meetOpen(id);
      // mint or not, the next tick is what calls roomKey() — pull it forward rather than making the
      // member watch a button they already pressed.
      tickNow.current();
    } catch (e) {
      setErr(errText(e, "Couldn’t open the meeting — try again."));
    }
    setOpening(false);
  }

  if (!isLoggedIn()) {
    return (
      <div className="mx-auto w-full max-w-[1076px] pb-12">
        <SignInGate title="Sign in to open this meeting"
          body="A meeting is opened by your account and your device — there is no link that lets anybody else in." />
      </div>
    );
  }

  // Before the meeting itself is on screen, the page still needs its one <h1> — that is what the
  // shell focuses on every route change, and what a screen reader is told it has arrived at.
  if (gone || (!meet && !loading) || (loading && !meet)) {
    return (
      <div className="mx-auto flex w-full max-w-[1076px] flex-col gap-6 pb-12">
        <PageHero eyebrow="Community" title="Meet" />
        {gone ? (
          <EmptyState title="This meeting isn’t open to you"
            body="Either it doesn’t exist or you’re not on its guest list. Ask the host to invite you."
            action={<Button href="/messages/?box=meetings">Your meetings</Button>} />
        ) : loading ? (
          <StatusNote>Opening the meeting…</StatusNote>
        ) : (
          <ErrorNote>{err || "Couldn’t load this meeting."}</ErrorNote>
        )}
      </div>
    );
  }
  if (!meet) return null;

  const minutes = minutesOf(meet);

  return (
    <div className="flex flex-col gap-4 pb-12">
      {/* THE ROW OWNS THE HEIGHT while a call is up: `flex-1` on the thread sets flex-basis 0, which
          beats a height set on the thread itself, so the cap has to live on the container or the
          conversation grows the page instead of scrolling inside it. `items-start` and
          `items-stretch` must never both be in the class list — Tailwind decides which wins by
          stylesheet order, not by the order they are written here. */}
      <div className={`mx-auto flex w-full max-w-[1076px] flex-col gap-4 md:flex-row lg:gap-7 ${
        live ? "md:h-[calc(100dvh-13rem)] md:max-h-[820px] md:min-h-[420px] md:items-stretch" : "md:items-start"}`}>

        <main className="flex w-full min-w-0 flex-col gap-4 md:max-w-2xl md:min-h-0 md:flex-1">
          <header className="flex shrink-0 flex-col gap-2">
            <div className="flex items-start gap-3">
              <span data-ay-skip="1" className="min-w-0 flex-1">
                <h1 className={`text-[clamp(1.35rem,3vw,1.9rem)] font-extrabold leading-tight tracking-tight ${
                  meet.status === "cancelled" ? "line-through" : ""}`}>{meet.title}</h1>
              </span>
              <span className="mt-1 shrink-0"><StatusPill meet={meet} /></span>
            </div>
            <p className="text-[14px] text-ink-2">
              <span data-ay-skip="1">{longWhen(meet.start_ts)}</span> – {clockOnly(meet.end_ts)}
              <span className="text-ink-2"> · {durationLabel(minutes)}</span>
            </p>
            <HostZoneLine meet={meet} />
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
              {/* Only while it is still ahead — "Starts 56 seconds ago" under a "Happening now" pill
                  is two surfaces disagreeing about one clock. */}
              {meet.status !== "cancelled" && now < Number(meet.start_ts) && (
                <p className="text-[12.5px] text-ink-2">Starts <span data-ay-skip="1">{fmtRelative(meet.start_ts, now)}</span></p>
              )}
              {meet.status !== "cancelled" && (
                <button type="button" onClick={copyLink}
                  className="inline-flex min-h-[40px] items-center text-[12.5px] font-semibold text-ink-2 underline underline-offset-2 hover:text-ink">
                  {copied ? "Link copied" : "Copy the link"}
                </button>
              )}
            </div>
          </header>

          {note && <StatusNote className="py-2">{note}</StatusNote>}

          {live ? (
            /* Not `compact`: the full form is the one that caps its own height on a phone
               (100dvh − chrome) and hands the sizing to the row on desktop. Compact has neither,
               so the transcript would push the composer off the bottom of a phone screen. */
            <RoomThread managed roomId={roomId} me={me} onLeave={() => nav(localePath("/messages/?box=meetings"))}
              /* NEVER the call surface without a key: without one every offer and answer is dropped
                 before it is sent, so the camera opens and nobody can see or hear you. */
              renderCall={(room, key, meId, leaveCall) => (key && room.in_call.includes(meId)
                ? <RoomCall room={room} roomKey={key} me={meId} onLeft={leaveCall} episode={episode}
                    meeting={{ id: Number(meet.id), title: meet.title || "Meeting", hostId: Number(meet.host_id) }} />
                : null)} />
          ) : lobby ? (
            <JoinPanel lobby={lobby} guests={guests} busy={busy} now={now} opening={opening} onOpen={() => void doOpen()} />
          ) : (
            <StatusNote>Checking the room…</StatusNote>
          )}

          {episode && !live && meet.status !== "cancelled" && (
            <section className="rounded-card border border-yang/40 bg-yang/[0.06] p-4" aria-label="ArtaCast recording">
              <h2 className="text-[14px] font-semibold text-ink">This is an ArtaCast recording</h2>
              <p className="mt-2 text-[13.5px] leading-relaxed text-ink-2">
                {Number(meet.host_id) === me
                  ? "Once all three of you are in, press Record in the call. The episode is composited on this computer — the couple side by side, you below, names and timelines — written to disk as it records, and saved to your Downloads as a YouTube-ready MP4 when you press Stop. Use a laptop, with the best camera and light you have."
                  : "The host records the episode on their own computer. Nothing is recorded on yours. Use a laptop with a good camera if you can — the recording asks your camera for 720p — sit facing a window or a lamp, and keep your face in the middle of the picture."}
              </p>
            </section>
          )}

          {/* THE RECORDING, after the room. What the host's device wrote is on their computer already;
              this is where the cleaned, levelled release file arrives a few minutes later. */}
          {!episode && Number(meet.host_id) === me && meet.status !== "cancelled" && (
            <MeetingRecordingPanel meetId={Number(meet.id)} live={live} />
          )}

          {/* The agenda is for the meeting it belongs to — so it stays reachable DURING the call,
              folded under a heading rather than gone. */}
          {meet.agenda && (
            <details open={!live} className="rounded-card border border-line bg-space-2 p-4">
              <summary className="cursor-pointer text-[14px] font-semibold text-ink">Agenda</summary>
              <p data-ay-skip="1" className="mt-2 whitespace-pre-wrap text-[14px] leading-relaxed text-ink-2">{meet.agenda}</p>
            </details>
          )}
        </main>

        <aside className={`flex w-full flex-col gap-3 md:order-2 md:w-[300px] md:shrink-0 lg:w-[330px] ${
          live ? "md:min-h-0 md:overflow-y-auto" : ""}`} aria-label="Search, guests and calendar">
          {/* WHERE THE CONTROLS ARE. Every action that can fail lives in this column, and on a phone
              this column is a screen below the header — an error rendered up there was an error
              nobody saw. */}
          {err && <ErrorNote>{err}</ErrorNote>}
          {meet.status !== "cancelled" && me > 0 && !isHost && (
            <div className="rounded-card border border-line bg-space-2 p-4">
              <RsvpControl mine={myRsvp} busy={busy} onPick={(r) => void doRsvp(r)} />
              {/* THE PERSON WHO TOOK THE HOUR CAN GIVE IT BACK. On a booking the OWNER is the host,
                  so the booker had no cancel — and saying "not coming" releases nothing: free/busy
                  filters on status, never on RSVP, so the slot stayed shut for everybody. Only shown
                  for a two-party booking, which is exactly what the server now permits; a booking the
                  owner has invited others into stays theirs to end. */}
              {/* ASK FOR A DIFFERENT TIME. Before this a guest whose week had moved could only keep a
                  slot they could not make or cancel it outright and start again — and on a booking
                  that means giving the hour back to a stranger's queue. Asking is the middle one a
                  person would actually take. It writes a PROPOSAL: the meeting keeps its time and
                  its calendar entry until the host says yes. */}
              {meet.status === "scheduled" && Number(meet.start_ts) > now && (
                <div className="mt-3 border-t border-line pt-3">
                  {/* WHOSE ask, in the READER's zone. This said "You asked" to every guest, about a
                      time somebody else proposed, and echoed it in the host's zone — so a Londoner
                      who typed 15:00 was told they had asked for 17:00. */}
                  {Number(meet.retime_ts) > 0 ? (
                    <p className="text-[12.5px] leading-relaxed text-ink-2">
                      {Number(meet.retime_by) === me
                        ? <>You asked for </>
                        : <><span data-ay-skip="1">{guests.find((g) => g.id === Number(meet.retime_by))?.name || "Another guest"}</span> asked for </>}
                      <span className="font-semibold text-ink" data-ay-skip="1">{longWhen(Number(meet.retime_ts))}</span>.
                      {" "}Waiting for <span data-ay-skip="1">{guests.find((g) => g.id === Number(meet.host_id))?.name || "the host"}</span> to answer — until then it stays as it is.
                    </p>
                  ) : askOpen ? (
                    <div className="flex flex-col gap-2">
                      <label htmlFor="aq-ask-when" className="text-[12.5px] font-semibold text-ink">Suggest a time</label>
                      <input id="aq-ask-when" type="datetime-local" value={askAt} min={tsToZoned(now + 600, VIEWER_TZ).date + "T" + tsToZoned(now + 600, VIEWER_TZ).time}
                        onChange={(e) => setAskAt(e.target.value)}
                        className="h-11 rounded-field border border-line bg-space-2 px-3 text-[14px] text-ink outline-none focus:border-yin-ink" />
                      <p className="text-[12px] text-ink-2">In your own time zone. Nothing moves until the host agrees.</p>
                      <div className="flex flex-wrap gap-2">
                        <button type="button" disabled={busy || !askAt} onClick={() => void doAsk()}
                          className="h-10 rounded-pill bg-yang px-4 text-[13px] font-bold text-on-accent disabled:opacity-50">Ask</button>
                        <button type="button" onClick={() => { setAskOpen(false); setAskAt(""); }}
                          className="h-10 rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2">Never mind</button>
                      </div>
                    </div>
                  ) : (
                    <button type="button" onClick={() => setAskOpen(true)}
                      className="inline-flex h-10 items-center rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2 transition-colors hover:border-yin-ink hover:text-ink">Ask for a different time</button>
                  )}
                </div>
              )}

              {String(meet.context_type) === "book" && guests.length === 2
                && meet.status === "scheduled" && Number(meet.start_ts) > now && (
                <div className="mt-3 border-t border-line pt-3">
                  {confirmDrop ? (
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="text-[12.5px] text-ink-2">The hour goes back on offer.</span>
                      <button type="button" disabled={busy} onClick={() => { setConfirmDrop(false); void doCancel(); }}
                        className="h-10 rounded-pill bg-yang px-4 text-[13px] font-bold text-on-accent disabled:opacity-50">Cancel it</button>
                      <button type="button" onClick={() => setConfirmDrop(false)}
                        className="h-10 rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2">Keep it</button>
                    </div>
                  ) : (
                    <button type="button" onClick={() => setConfirmDrop(true)}
                      className="inline-flex h-10 items-center rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2 transition-colors hover:border-yin-ink hover:text-ink">Cancel this booking</button>
                  )}
                </div>
              )}
              {/* A WAY OUT. "Can't make it" keeps the row, the calendar entry and the seat; this gives
                  all three back — and, unlike a declined RSVP, leaves nothing that blocks a later
                  change of heart. */}
              {!(String(meet.context_type) === "book" && guests.length === 2) && Number(meet.end_ts) > now && (
                <div className="mt-3 border-t border-line pt-3">
                  {confirmLeave ? (
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="text-[12.5px] text-ink-2">It leaves your calendar, and the host is told.</span>
                      <button type="button" disabled={busy} onClick={() => { setConfirmLeave(false); void doLeave(); }}
                        className="h-10 rounded-pill bg-yang px-4 text-[13px] font-bold text-on-accent disabled:opacity-50">Leave it</button>
                      <button type="button" onClick={() => setConfirmLeave(false)}
                        className="h-10 rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2">Stay</button>
                    </div>
                  ) : (
                    <button type="button" onClick={() => setConfirmLeave(true)}
                      className="inline-flex min-h-[40px] items-center text-[12.5px] font-semibold text-ink-2 underline underline-offset-2 hover:text-ink">Leave this meeting</button>
                  )}
                </div>
              )}
            </div>
          )}

          <GuestList guests={guests} seats={Number(meet.seats) || 5} hostId={Number(meet.host_id)}
            isHost={isHost} bound={roomId > 0} busy={busy} onRemove={(uid) => void doUninvite(uid)} />

          {/* A PROPOSAL IS A QUESTION, and it belongs where the host already looks. Accepting goes
              through the ordinary retime — same seq bump, same guest emails, same calendar update —
              so there is only ever one way a meeting moves. */}
          {isHost && meet.status === "scheduled" && Number(meet.retime_ts) > 0 && (
            <section className="rounded-card border border-yang/40 bg-yang/[0.07] p-4" aria-label="A suggested time">
              <h2 className="text-[14px] font-semibold text-ink">
                <span data-ay-skip="1">{guests.find((g) => g.id === Number(meet.retime_by))?.name || "A guest"}</span>
                {" "}asked for a different time
              </h2>
              <p className="mt-1.5 text-[13px] leading-relaxed text-ink-2">
                They suggested <span className="font-semibold text-ink" data-ay-skip="1">{longWhen(Number(meet.retime_ts))}</span>.
                {" "}It is <span data-ay-skip="1">{longWhen(meet.start_ts)}</span> now, and nothing moves until you decide.
              </p>
              <div className="mt-3 flex flex-wrap gap-2">
                <button type="button" disabled={busy} onClick={() => void doAnswerAsk(true)}
                  className="h-10 rounded-pill bg-yang px-4 text-[13px] font-bold text-on-accent disabled:opacity-50">Move it</button>
                <button type="button" disabled={busy} onClick={() => void doAnswerAsk(false)}
                  className="h-10 rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2 disabled:opacity-50">Keep the time</button>
              </div>
            </section>
          )}

          {/* LIVE COUNTS. A "Meet now" meeting is live from the moment it exists, and a scheduled
              one goes live at T-15 — and this gate was `status === "scheduled"`, so the host of a
              meeting that had actually started lost every control: no way to invite the person
              they were waiting for, no way to call it off. The server accepts both (Meetings::invite,
              ::cancel); only the page said no. */}
          {isHost && (meet.status === "scheduled" || meet.status === "live") && (
            <HostControls meet={meet} busy={busy} now={now}
              onInvite={doInvite}
              onRetime={(s, m, tz) => void doRetime(s, m, tz)}
              onEdit={(t, a) => void doEdit(t, a)}
              onEnd={() => void doEnd()}
              onCancel={() => void doCancel()} />
          )}

          {cal && meet.status !== "cancelled" && (
            <a href={oneEventIcs(cal.ics, id)}
              className="inline-flex h-10 items-center justify-center rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2 hover:border-yin-ink hover:text-ink">
              Add this one to your calendar
            </a>
          )}

          {/* Google takes a template URL rather than a file, and the SERVER composes it — the title,
              both instants and the join link are its to state, and a URL built here would be a
              second place for this meeting's wording to drift out of step with the .ics above. */}
          {meet.gcal_url && meet.status !== "cancelled" && (
            <a href={meet.gcal_url} target="_blank" rel="noopener noreferrer"
              className="inline-flex h-10 items-center justify-center rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2 hover:border-yin-ink hover:text-ink">
              Add to Google Calendar
            </a>
          )}

          <PrivacyNote />
          <Link to={localePath("/messages/?box=meetings")} className="inline-flex min-h-[40px] items-center text-[13px] font-semibold text-ink-2 hover:text-ink">
            ← All your meetings
          </Link>
          {/* THE NEWS, HERE TOO: the meeting page carries its own column instead of the shell's. */}
          <NewsCards className="flex flex-col gap-3" />
        </aside>
      </div>
    </div>
  );
}

/**
 * WHERE A MEETING'S RECORDING ENDS UP. The host pressed Record in the call; the file went to their
 * Downloads and then, on its own, to their shelf and to Kaggle. This is the only place they have to
 * look for the finished one: the same cleaned, −14 LUFS, YouTube-ready file an episode gets.
 */
function MeetingRecordingPanel({ meetId, live }: { meetId: number; live: boolean }) {
  const [rec, setRec] = useState<MeetRecording | null>(null);
  const [files, setFiles] = useState<{ name: string; url: string }[] | null>(null);
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    let stop = false;
    const read = () => { meetRecording(meetId).then((r) => { if (!stop) setRec(r.recording); }).catch(() => undefined); };
    read();
    // While a run is going, ask again; once it is done or absent, leave it alone.
    const iv = window.setInterval(read, 60000);
    return () => { stop = true; window.clearInterval(iv); };
  }, [meetId]);
  if (!rec || (!rec.recorded.at && !rec.state)) return null;
  const done = rec.state === "done";
  return (
    <section className="rounded-card border border-line bg-space-2 p-4" aria-label="The recording">
      <h2 className="text-[14px] font-semibold text-ink">The recording</h2>
      <p className="mt-2 text-[13.5px] leading-relaxed text-ink-2">
        {rec.recorded.at > 0 && <>Recorded <span data-ay-skip="1">{rec.recorded.note}</span>. </>}
        {rec.state === "running" ? "Being cleaned and levelled for release — a few minutes."
          : done ? "Cleaned, levelled and ready to upload."
          : rec.state === "failed" ? (rec.retrying ? "The finishing run was refused — it is being tried again." : `Finishing failed: ${rec.note}`)
          : live ? "Press Record in the call to record this meeting." : "It is on your computer already."}
      </p>
      {done && (
        <div className="mt-3 flex flex-wrap items-center gap-2">
          {files
            ? files.map((f) => <Button key={f.name} size="sm" variant="outline" href={f.url}>{/\.mp4$|\.webm$/.test(f.name) ? "Final video" : /thumbnail/.test(f.name) ? "Thumbnail" : /report/.test(f.name) ? "Report" : f.name}</Button>)
            : <Button size="sm" disabled={busy} onClick={() => { setBusy(true); meetFinal(meetId).then((r) => setFiles(r.files)).catch(() => undefined).finally(() => setBusy(false)); }}>{busy ? "One moment…" : "Get the file"}</Button>}
        </div>
      )}
      {rec.state === "failed" && !rec.retrying && rec.raw > 0 && (
        <div className="mt-3"><Button size="sm" variant="outline" disabled={busy}
          onClick={() => { setBusy(true); meetFinish(meetId, rec.raw).then(() => meetRecording(meetId)).then((r) => setRec(r.recording)).catch(() => undefined).finally(() => setBusy(false)); }}>Try again</Button></div>
      )}
      <SavedTranscriptViewer meetId={meetId} wpmAvg={rec.wpm_avg} hasTranscript={rec.has_transcript} />
    </section>
  );
}

export default function Meet() {
  const { id } = useParams();
  const numeric = Number(id);
  return id && Number.isFinite(numeric) && numeric > 0 ? <MeetingPage key={numeric} id={numeric} /> : <MeetList />;
}
