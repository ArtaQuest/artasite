// ── Message payloads (v2) ─────────────────────────────────────────────────────
// ArtaChat is NOT encrypted: ArtaQuest is radically transparent, and the server (and its admins)
// can read every message. Each message row carries a small JSON payload whose TYPE says what it is:
//   text  { v:2, t:"text",  body, ref? }            ref = replied-to message id
//   img   { v:2, t:"img",   att, body? }            att = attachment pointer
//   voice { v:2, t:"voice", att }                   att.dur = seconds
//   file  { v:2, t:"file",  att, body? }            any other media (video/audio/document);
//                                                   att.name/mime pick the inline renderer
//   react { v:2, t:"react", ref, emoji }            toggles: odd count of (sender,ref,emoji) = on
//   edit  { v:2, t:"edit",  ref, body }             latest edit by the original sender wins
//   del   { v:2, t:"del",   ref }                   live tombstone (chat/unsend removes the row)
//   stick { v:2, t:"stick", id }                    one of OUR OWN hosted animated stickers
//   call  { v:2, t:"call",  act }                   the VISIBLE record of a call in the history
//   rtc   { v:2, t:"rtc",   kind, sid, sdp? }       the call handshake itself — never rendered
//   draw  { v:2, t:"draw",  stroke|clear }          one whiteboard stroke
// The server validates and normalises every payload (Chat::clean_payload) and stores it as text.
// A payload that fails to parse as JSON is treated as plain text.
//
// STICKERS carry an id, not bytes: they are ours and already on every device that has the app.
//
// CALLS ARE TWO PAYLOADS. `call` is the VISIBLE one: the bubble that says a call happened and how
// it ended. `rtc` is the HANDSHAKE and is never rendered: WebRTC needs the two browsers to exchange
// an SDP offer and answer before media can flow directly between them, and this message pipe is the
// channel. There is no signalling server and no bridge. (The SDP, with its ICE candidates and
// therefore IP addresses, is stored as a row like any other message.) `sid` names the call, so an
// answer belonging to a call that already ended is discarded.
export type Attachment = {
  blob: string;   // server reference name (….bin)
  url: string;    // URL of the stored bytes
  mime: string;
  size: number;
  name?: string;  // original filename (file attachments)
  w?: number;     // image pixel size, for layout
  h?: number;
  dur?: number;   // voice length (s)
  gif?: boolean;  // render as a GIF: never cropped, never a still, labelled as one
};
export type ChatPayload =
  | { v: 2; t: "text"; body: string; ref?: number }
  | { v: 2; t: "img"; att: Attachment; body?: string; ref?: number }
  | { v: 2; t: "voice"; att: Attachment; ref?: number }
  | { v: 2; t: "file"; att: Attachment; body?: string; ref?: number }
  | { v: 2; t: "react"; ref: number; emoji: string }
  | { v: 2; t: "edit"; ref: number; body: string }
  | { v: 2; t: "del"; ref: number }
  | { v: 2; t: "stick"; id: string; ref?: number }
  /** The visible record of a call. `why` distinguishes a normal hangup from one nobody answered. */
  | { v: 2; t: "call"; act: "start" | "end"; sid?: string; dur?: number; why?: "declined" | "missed" | "failed" }
  /** The handshake. Never rendered; see the note above. */
  | { v: 2; t: "rtc"; kind: "offer" | "answer" | "bye"; sid: string; sdp?: string; to?: number;
      /** An ICE restart on an EXISTING connection (same sid): the answerer renegotiates rather
       *  than building a second peer connection for the same person. */
      restart?: boolean;
      /** On a `bye`: "and offer to me again" — the answering side gave up on a dead connection and
       *  wants a fresh one, rather than leaving the call. */
      retry?: boolean }
  /** This member's microphone is on or off — so the others can show it, as every call surface does. */
  | { v: 2; t: "mic"; on: boolean }
  /** A reaction in a CALL — an emoji that floats over the sender's tile for a moment. Distinct
   *  from the message reaction above, which references a row. */
  | { v: 2; t: "cheer"; emoji: string }
  /** The host asks ONE member to mute (`to`), or everyone (`to` absent). The member's own device
   *  does the muting and says who asked; nothing here can reach into somebody else's microphone. */
  | { v: 2; t: "hush"; to?: number }
  /** The host ends the call for everyone. Each device leaves on its own; the room stays. */
  | { v: 2; t: "end" }
  /** Somebody started or stopped sharing a screen — so every device can put it on the stage. */
  | { v: 2; t: "share"; on: boolean }
  /** One whiteboard stroke, a clear, or an undo of the sender's own last stroke. Points are
   *  normalised 0..1 so the drawing is the same shape on a phone and a laptop — see
   *  components/chat/Whiteboard. */
  | { v: 2; t: "draw"; stroke?: { pts: [number, number][]; color: string; w: number }; clear?: boolean; undo?: boolean }
  /**
   * THE TEACHING TOOLS. Each is a tiny payload rather than a server feature, which is what
   * makes the set EXTENSIBLE: another tool is another variant here plus a button. (Like everything
   * else in a room, the server can read them.)
   */
  | { v: 2; t: "hand"; up: boolean }
  /** A shared countdown. `ends` is a wall-clock ms timestamp so every screen agrees without anybody
   *  having to be the clock; null stops it. */
  | { v: 2; t: "timer"; ends: number | null; label?: string }
  /** "Look here" — a pulse on the board at a normalised point. Sent on TAP, never on move: a
   *  continuous pointer would be a message per frame per person. */
  | { v: 2; t: "point"; x: number; y: number }
  // Each participant's own view of its own link, so everyone can work out who should carry the
  // shared work. The server does nothing with it — the election is a function every peer
  // computes for itself.
  | { v: 2; t: "link"; score: number }
  /** The host of an ArtaCast recording has started (or stopped) recording the episode on THEIR
   *  device. Everybody in the room is told, on screen, for as long as it is on.
   *  The recording itself never reaches the server. */
  | { v: 2; t: "rec"; on: boolean }
  /** The host has started (or stopped) streaming this episode or meeting live on YouTube. */
  | { v: 2; t: "live"; on: boolean; url?: string };

export function encodePayload(p: ChatPayload): string {
  return JSON.stringify(p);
}

export function decodePayload(plain: string): ChatPayload {
  try {
    const j = JSON.parse(plain);
    if (j && j.v === 2 && typeof j.t === "string") return j as ChatPayload;
  } catch { /* v1 plain text */ }
  return { v: 2, t: "text", body: plain };
}

// ── Attachments ──────────────────────────────────────────────────────────────
// The bytes are stored as an opaque .bin on our own origin (chat/blob) and the message names them.
// Nothing is encrypted; the file name is unguessable but the file is not access-controlled.

/** Object-URL MIME types we will hand to the browser as-is. Anything else (html, svg, xml…) is
 *  forced to application/octet-stream, so a hostile attachment can never be rendered as a document. */
const SAFE_MIME = /^(image\/(png|jpe?g|gif|webp|avif|bmp)|video\/(mp4|webm|quicktime|ogg)|audio\/(mpeg|mp4|aac|ogg|opus|webm|wav|x-wav|flac|x-m4a|3gpp))$/;

/** Fetch an attachment → an object URL for <img>/<video>/<audio>/download. Null when it fails.
 *  The URL travels inside a peer-written payload, so treat it as hostile: only our own blob store
 *  is ever fetched — a malicious peer must not be able to use this client as a tracking pixel
 *  against an external host — and the MIME type is whitelisted. */
export async function openAttachment(att: Attachment): Promise<string | null> {
  try {
    const u = new URL(att.url, window.location.origin);
    if (!/\/aq-chat\/[a-f0-9]{32}\.bin$/.test(u.pathname)) return null;
    const res = await fetch(window.location.origin + u.pathname); // never the sender's host
    if (!res.ok) return null;
    const bytes = await res.arrayBuffer();
    const mime = String(att.mime || "").toLowerCase();
    return URL.createObjectURL(new Blob([bytes], { type: SAFE_MIME.test(mime) ? mime : "application/octet-stream" }));
  } catch {
    return null;
  }
}
