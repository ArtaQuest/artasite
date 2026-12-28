import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  roomsCall, roomsInvite, roomsLeave, roomsMessages, roomsMute, roomsSend,
  type Room, type RoomMsg,
} from "../../lib/api";
import { decodePayload, encodePayload, type ChatPayload } from "../../lib/chatpayload";
import { Avatar, ErrorNote, Input } from "../ui";
import { watchMath } from "../../lib/math";
import { nameClass } from "../../lib/fmt";
import { MessageBody } from "./MessageBody";
import { insideFence } from "./fence";
import {
  classifyRoomError,
  isRoomReadOnly,
  shouldStopRoomPolling,
  type RoomLoadError,
  type RoomWithAccess,
} from "./room-thread-state";

/**
 * A ROOM — a conversation with N people in it, and the place a call lives.
 *
 * Rooms are plain text, like DMs (ArtaChat is not encrypted — ArtaQuest is radically transparent).
 * The pair thread (pages/Messages DmThread) is built around exactly two people ("the other one"),
 * so a room has its own, narrower thread: fetch, draw, send. Rows from before encryption was
 * removed arrive flagged `legacy` and are drawn as "Older encrypted message".
 *
 * A ROOM WITH ONE MEMBER IS NOT A DEGENERATE CASE. It is a member's own space: somewhere to open a
 * camera and sit, and then invite people into. Everything below therefore has to read sensibly at
 * count = 1, which is why the empty state invites rather than apologising.
 *
 * ⚠️ `data-ay-skip="1"` MATTERS here exactly as in the DM thread: the i18n mesh walks the DOM and
 * PERSISTS what it finds into the public aq_translations table, so every element that can hold
 * message text or a member's name carries the marker, on wrappers rather than leaves.
 */

type Row = { id: number; sender: number; at: number; payload: ChatPayload | null; pending?: boolean };

const POLL_MS = 4000;
const CALL_POLL_MS = 1500;

function fmtTime(ts: number) {
  return new Date(ts * 1000).toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" });
}

/** Payload kinds that are call machinery rather than something a member said. */
// Machinery, not conversation. "link" joins this list for the reason the others are on it: a call
// publishes a link score into the room, and RoomThread loads the newest 50 rows and never pages
// back — so a minute into a four-way call every one of those 50 rows was a beacon, all filtered
// here, and the transcript beside the call rendered EMPTY. A message stream is for what people said.
const SIGNAL_ONLY = new Set([
  "rtc", "draw", "point", "hand", "timer", "link",
  "mic", "rec", "live", "cheer", "share", "hush", "end",
]);

export function RoomThread({
  roomId, me: meProp, onLeave, compact = false, managed = false, renderCall,
}: {
  roomId: number;
  /** A hint only — see `me` below. */
  me: number;
  onLeave: () => void;
  compact?: boolean;
  /** True when something ELSE owns this room's membership — ArtaMeet, whose guest list is the only
   *  door into a meeting. Hides the room-management controls, because there they are not merely
   *  redundant but destructive: "Leave room" locks the member out of a
   *  meeting they were invited to, with no way back in, and "Invite someone" walks straight past the
   *  guest list, the host-only invite rule and the seat cap. */
  managed?: boolean;
  /** The call surface, supplied by the page so this component owns no WebRTC. `me` is handed OUT
   *  rather than read by the page: the page's own copy comes from the chat store's conversation
   *  list, which on the Rooms tab may never have loaded — it was 0, so the call never rendered. */
  renderCall?: (room: Room, me: number, leaveCall: () => void) => React.ReactNode;
}) {
  /**
   * WHO I AM, from the room API rather than the prop.
   *
   * The page derives its `me` from the chat store's conversation list, which on the Rooms tab may
   * not have loaded at all — so it was 0. Every room response carries `me`, and that is always right.
   */
  const [me, setMe] = useState(meProp);
  const [roomState, setRoomState] = useState<RoomWithAccess | null>(null);
  const [loadErrorState, setLoadErrorState] = useState<{ roomId: number; error: RoomLoadError } | null>(null);
  const [retrySeq, setRetrySeq] = useState(0);
  const [rows, setRows] = useState<Row[]>([]);
  const [draft, setDraft] = useState("");
  const [busy, setBusy] = useState(false);
  const [note, setNote] = useState<string | null>(null);
  /* WHOSE NOTE IS IT? The poll ends every successful tick by clearing this slot, and every refusal a
     member needs to read is written to the same slot: "This call is full — 5 people is the limit for
     a call with no server in the middle", the room-full answer from adding a
     member, and "That didn't send". At a 4s tick — 1.5s during a call — the explanation was gone
     before it could be read, leaving a button that looked simply broken. The poll may now clear only
     what the POLL wrote; a refusal stays until the member does something else. */
  const pollNote = useRef(false);
  const say = (m: string) => { pollNote.current = false; setNote(m); };
  /** The condition is gone — so is the sentence about it. Called on the success side of every
   *  action that can `say`, because nothing else clears a refusal now that the poll may not. */
  const said = () => { if (!pollNote.current) setNote(null); };
  const [panel, setPanel] = useState<"" | "people" | "invite">("");
  const [invite, setInvite] = useState("");
  const lastId = useRef(0);
  /** Whether a call is up, for the POLL SCHEDULER, which reads it outside React's render cycle.
   *  Read from the closure it was always the value at effect creation — false — so the fast
   *  signalling cadence never actually engaged and a three-way handshake crawled at 4s a hop. */
  const inCallRef = useRef(false);
  const scroller = useRef<HTMLDivElement | null>(null);
  // WATCH THE STREAM ONCE, AND DISCONNECT IT. This used to hang off an INLINE REF CALLBACK,
  // which React re-invokes on every render because the arrow is a new function each time — so
  // a busy conversation built one MutationObserver per render on the same node and threw away
  // every cleanup function watchMath returned. An effect runs it once per mount and hands the
  // disconnect back to React, which is the only arrangement where the teardown actually runs.
  useEffect(() => watchMath(scroller.current, "auto"), []);
  const room = roomState && roomState.id === roomId ? roomState : null;
  const loadError = loadErrorState && loadErrorState.roomId === roomId ? loadErrorState.error : null;
  const readOnly = isRoomReadOnly(room);
  const inCall = !!room?.in_call.includes(me);

  /** Server rows → display rows. A legacy row has no readable body and gets a null payload. */
  const open = useCallback((items: RoomMsg[]): Row[] => items.map((m) => ({
    id: m.id, sender: m.sender, at: m.at, payload: m.legacy ? null : decodePayload(m.body),
  })), []);

  // Load + poll. Faster while a call is up, for the same reason the DM does it: the handshake
  // travels as room messages, so the poll IS the signalling channel.
  useEffect(() => {
    let stop = false;
    let loaded = false;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let inFlight = false;
    async function tick(first: boolean) {
      if (stop || inFlight) return;
      inFlight = true;
      timer = undefined;
      try {
        const page = await roomsMessages(roomId, first ? {} : { after: lastId.current });
        if (stop) return;
        loaded = true;
        setLoadErrorState(null);
        setRoomState(page.room as RoomWithAccess);
        if (page.me) setMe(page.me);
        if (page.items.length) {
          const ordered = first ? [...page.items].reverse() : page.items;
          lastId.current = Math.max(lastId.current, ...ordered.map((m) => m.id));
          const opened = open(ordered);
          setRows((cur) => {
            if (first) return opened;
            const seen = new Set(cur.map((r) => r.id));
            const fresh = opened.filter((r) => !seen.has(r.id));
            return fresh.length ? [...cur.filter((r) => r.id > 0), ...fresh] : cur;
          });
        } else if (first) {
          setRows([]);
        }
        if (pollNote.current) { pollNote.current = false; setNote(null); }
      } catch (err) {
        if (!stop) {
          const classified = classifyRoomError(err);
          const fatal = shouldStopRoomPolling(err);
          if (!loaded) {
            setLoadErrorState({ roomId, error: classified });
            stop = true;
          } else if (fatal) {
            stop = true;
            pollNote.current = false;
            setNote(classified.detail);
          } else {
            pollNote.current = true;
            setNote("Couldn’t reach the room — retrying.");
          }
        }
      }
      inFlight = false;
      if (!stop && !timer && !document.hidden) {
        timer = setTimeout(() => tick(false), inCallRef.current ? CALL_POLL_MS : POLL_MS);
      }
    }
    lastId.current = 0;
    void tick(true);
    const onVis = () => { if (!stop && !document.hidden && !timer && !inFlight) void tick(false); };
    document.addEventListener("visibilitychange", onVis);
    return () => {
      stop = true;
      clearTimeout(timer);
      document.removeEventListener("visibilitychange", onVis);
    };
    // `inCall` is read through a ref deliberately: re-creating this effect on it would restart the
    // poll (and the load) mid-conversation.
  }, [roomId, open, retrySeq]);

  useEffect(() => { inCallRef.current = inCall; }, [inCall]);

  // Stick to the bottom.
  useEffect(() => {
    const el = scroller.current;
    if (el) el.scrollTop = el.scrollHeight;
  }, [rows.length]);

  const nameOf = useMemo(() => {
    const m = new Map<number, { name: string; avatar: string }>();
    for (const p of room?.members || []) m.set(p.id, { name: p.name, avatar: p.avatar });
    return m;
  }, [room]);

  async function send() {
    const text = draft.trim();
    if (!text || busy || !room || readOnly) return;
    setBusy(true);
    try {
      const payload: ChatPayload = { v: 2, t: "text", body: text };
      const r = await roomsSend(roomId, { body: encodePayload(payload), notify: 1 });
      lastId.current = Math.max(lastId.current, r.id);
      setRows((cur) => [...cur, { id: r.id, sender: me, at: r.at, payload }]);
      setDraft("");
      said();
    } catch {
      say("That didn’t send — try again.");
    }
    setBusy(false);
  }

  async function addMember() {
    const handle = invite.trim().replace(/^@/, "");
    if (!handle || !room || readOnly) return;
    setBusy(true);
    try {
      const r = await roomsInvite(roomId, handle);
      setRoomState(r.room as RoomWithAccess);
      said();
      setInvite("");
      setPanel("people");
    } catch (e) {
      say(e instanceof Error && e.message ? e.message : "Couldn’t add that member.");
    }
    setBusy(false);
  }

  /** Leave the call. The call surface unmounts when the roster no longer names me, and ITS cleanup
   *  is what stops the camera — so this has to update the roster, not just hide something. */
  async function leaveCall() {
    const r = await roomsCall(roomId, "leave").catch(() => null);
    setRoomState((cur) => (cur ? { ...cur, in_call: r?.in_call ?? cur.in_call.filter((u) => u !== me) } : cur));
  }

  async function toggleCall() {
    if (!room || readOnly) return;
    try {
      const r = await roomsCall(roomId, inCall ? "leave" : "join");
      setRoomState((cur) => (cur ? { ...cur, in_call: r.in_call } : cur));
      said();
    } catch (e) {
      say(e instanceof Error && e.message ? e.message : "Couldn’t join the call.");
    }
  }

  if (!room) {
    if (loadError) {
      return (
        <section
          className={`flex min-h-0 flex-col items-center justify-center gap-3 bg-space-2 p-8 text-center ${
            compact ? "flex-1" : "h-[calc(100dvh-10.5rem)] min-h-[380px] md:h-auto md:min-h-0 md:flex-1 rounded-card border border-line shadow-card"
          }`}
          aria-label="Room error"
          role="alert"
        >
          <p className="text-[15px] font-semibold text-ink">{loadError.title}</p>
          <p className="max-w-sm text-[13px] leading-relaxed text-ink-3">{loadError.detail}</p>
          <div className="mt-1 flex flex-wrap items-center justify-center gap-2">
            <button
              type="button"
              onClick={onLeave}
              className="rounded-pill border border-line px-4 py-1.5 text-[12.5px] font-semibold text-ink-2 hover:text-ink"
            >
              Back
            </button>
            {loadError.retryable && (
              <button
                type="button"
                onClick={() => {
                  setLoadErrorState(null);
                  setRetrySeq((n) => n + 1);
                }}
                className="rounded-pill bg-yang px-4 py-1.5 text-[12.5px] font-bold text-on-accent hover:opacity-90"
              >
                Try again
              </button>
            )}
          </div>
        </section>
      );
    }
    return <div className="grid flex-1 place-items-center p-8 text-[13px] text-ink-3">Opening the room…</div>;
  }

  const alone = room.count === 1;
  return (
    <section className={`flex min-h-0 flex-col overflow-hidden bg-space-2 ${
      compact ? "flex-1" : "h-[calc(100dvh-10.5rem)] min-h-[380px] md:h-auto md:min-h-0 md:flex-1 rounded-card border border-line shadow-card"}`}
      aria-label="Room">

      <header className="flex shrink-0 items-center gap-2.5 border-b border-line px-3 py-2.5">
        <button type="button" onClick={onLeave} aria-label="Back"
          className={`grid h-11 w-11 shrink-0 place-items-center rounded-full text-ink-2 hover:bg-veil/[0.07] sm:h-9 sm:w-9 ${compact ? "hidden" : "md:hidden"}`}>‹</button>
        <span className="min-w-0 flex-1" data-ay-skip="1">
          <span className={`block font-semibold text-ink ${nameClass(room.title, 15)}`}>{room.title}</span>
          <span className="block truncate text-[11.5px] text-ink-3">
            {room.count} {room.count === 1 ? "member" : "members"}
            {room.in_call.length > 0 ? ` · ${room.in_call.length} in the call` : ""}
            {readOnly ? " · Read-only admin view" : ""}
          </span>
        </span>
        {!readOnly && (
          <button type="button" onClick={() => void toggleCall()}
            className={`inline-flex min-h-[44px] items-center rounded-pill px-3.5 py-1.5 text-[12px] font-bold transition-opacity hover:opacity-90 sm:min-h-0 sm:px-3 ${
              inCall ? "border border-line text-ink-2" : "bg-yang text-on-accent"}`}>
            {inCall ? "Leave call" : room.in_call.length ? "Join call" : "Start a call"}
          </button>
        )}
        <button type="button" aria-label="People in this room" aria-expanded={panel === "people"}
          onClick={() => setPanel((p) => (p === "people" ? "" : "people"))}
          className="grid h-11 w-11 shrink-0 place-items-center rounded-full text-ink-3 hover:bg-veil/[0.07] hover:text-ink sm:h-9 sm:w-9">⋯</button>
      </header>

      {panel === "people" && (
        <div className="border-b border-line px-3 py-2.5" data-ay-skip="1">
          <ul className="flex flex-wrap gap-2">
            {room.members.map((p) => (
              <li key={p.id} className="flex items-center gap-1.5 rounded-pill border border-line px-2 py-1">
                <Avatar src={p.avatar} name={p.name} className="h-5 w-5" />
                <span className="text-[12px] text-ink-2">{p.name}</span>
                {p.role === "owner" && <span className="text-[10px] uppercase tracking-wide text-ink-3">owner</span>}
              </li>
            ))}
          </ul>
          {!readOnly && (
            <div className="mt-2.5 flex flex-wrap gap-2">
              {!managed && (
                <button type="button" onClick={() => setPanel("invite")}
                  className="rounded-pill bg-yang px-3 py-1 text-[12px] font-bold text-on-accent hover:opacity-90">Invite someone</button>
              )}
              <button type="button" onClick={() => void roomsMute(roomId, !room.muted).then(() => setRoomState({ ...room, muted: !room.muted }))}
                className="rounded-pill border border-line px-3 py-1 text-[12px] font-semibold text-ink-2 hover:text-ink">
                {room.muted ? "Unmute" : "Mute"}
              </button>
              {!managed && (
                <button type="button"
                  onClick={() => void roomsLeave(roomId).then(() => { onLeave(); })}
                  className="rounded-pill border border-line px-3 py-1 text-[12px] font-semibold text-yang hover:opacity-90">Leave room</button>
              )}
            </div>
          )}
        </div>
      )}

      {!readOnly && panel === "invite" && (
        <div className="flex items-center gap-2 border-b border-line px-3 py-2.5">
          <Input value={invite} onChange={(e) => setInvite(e.target.value)} placeholder="@username"
            aria-label="Invite a member by username"
            onKeyDown={(e) => { if (e.key === "Enter") void addMember(); }} />
          <button type="button" onClick={() => void addMember()} disabled={busy || !invite.trim()}
            className="shrink-0 rounded-pill bg-yang px-3.5 py-1.5 text-[12.5px] font-bold text-on-accent disabled:opacity-40">Add</button>
        </div>
      )}

      {!readOnly && renderCall?.(room, me, leaveCall)}

      {/* watchMath typesets LaTeX as it arrives and re-typesets if React re-renders over it — the
          same watcher the DM thread uses, so there is one maths implementation, not two. */}
      <div ref={scroller}
        className="min-h-0 flex-1 overflow-y-auto px-3 py-3">
        {rows.length === 0 ? (
          <p className="py-10 text-center text-[13px] leading-relaxed text-ink-3">
            {alone && !readOnly
              ? "This room is yours. Sit here with the camera on, or invite someone in — it works the same with one person or five."
              : "Nothing said yet. Rooms are not encrypted — the server can read what is sent here."}
          </p>
        ) : (
          <ol className="flex flex-col gap-1.5" data-ay-skip="1">
            {rows.map((r, i) => {
              // MACHINERY IS NOT CONVERSATION. Every WebRTC offer, whiteboard stroke, raised hand and
              // timer travels as an ordinary room message, and this list drew each one as an
              // empty "…" bubble — so a call filled its own transcript with hundreds of them.
              // pages/Messages.tsx has always skipped these in DMs; rooms simply never did.
              if (r.payload && SIGNAL_ONLY.has(r.payload.t)) return null;
              const mine = r.sender === me;
              const who = nameOf.get(r.sender);
              const grouped = i > 0 && rows[i - 1].sender === r.sender && r.at - rows[i - 1].at < 300;
              const body = r.payload && r.payload.t === "text" ? r.payload.body : null;
              return (
                <li key={r.id} className={`flex items-end gap-2 ${mine ? "justify-end" : "justify-start"}`}>
                  {!mine && (
                    <span className="w-7 shrink-0">
                      {!grouped && <Avatar src={who?.avatar} name={who?.name} className="h-7 w-7" />}
                    </span>
                  )}
                  <span className={`max-w-[76%] rounded-card px-3 py-2 text-[14.5px] leading-relaxed ${
                    mine ? "bg-yin/20 text-ink" : "bg-veil/[0.07] text-ink"} ${r.pending ? "opacity-70" : ""}`}>
                    {!mine && !grouped && (
                      <span className="mb-0.5 block text-[11.5px] font-semibold text-ink-3">{who?.name || "Member"}</span>
                    )}
                    {r.payload === null
                      ? <span className="italic text-ink-3">Older encrypted message</span>
                      : <span className="aq-msg block">{body ? <MessageBody text={body} /> : "…"}</span>}
                    <span className="mt-0.5 block text-end text-[10.5px] text-ink-3">{fmtTime(r.at)}</span>
                  </span>
                </li>
              );
            })}
          </ol>
        )}
      </div>

      <footer className="shrink-0 border-t border-line p-2.5 pb-[max(0.625rem,env(safe-area-inset-bottom))]">
        {note && <ErrorNote className="mb-2">{note}</ErrorNote>}
        {readOnly ? (
          <p className="py-1.5 text-center text-[12.5px] text-ink-3">
            Viewing this room in read-only admin mode.
          </p>
        ) : (
          <div className="flex items-end gap-1.5">
            <textarea value={draft} onChange={(e) => setDraft(e.target.value)} rows={1} maxLength={4000}
              placeholder={alone ? "Leave yourself a note…" : "Message the room…"}
              aria-label="Room message" data-aq-room-composer="1" dir="auto"
              onFocus={(e) => { e.currentTarget.scrollIntoView({ block: "nearest" }); }}
              onKeyDown={(e) => { if (e.key === "Enter" && !e.shiftKey && !insideFence(draft)) { e.preventDefault(); void send(); } }}
              className="max-h-[120px] min-h-[44px] flex-1 resize-none rounded-field border border-line bg-space-1 px-3.5 py-2.5 text-[14.5px] leading-snug text-ink outline-none placeholder:text-ink-2 focus:border-yin-ink" />
            <button type="button" onClick={() => void send()} disabled={busy || !draft.trim()} aria-label="Send"
              className="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-yang text-on-accent disabled:opacity-40 sm:h-10 sm:w-10">→</button>
          </div>
        )}
      </footer>
    </section>
  );
}
