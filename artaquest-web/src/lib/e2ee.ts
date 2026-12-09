/**
 * End-to-end encryption for ArtaChat — WebCrypto only, no dependencies.
 *
 * Threat model: the ENTIRE ArtaQuest database is public (the /data/ explorer serves every row),
 * so the server must never be able to read a message — and neither can anyone who downloads the
 * whole dataset. The construction:
 *
 *   identity   ECDH keypair on NIST P-256, generated in THIS browser with the private key
 *              non-extractable and stored only in this device's IndexedDB. It cannot be
 *              exported by script — the private key never exists outside the device, so the
 *              public DB physically cannot contain what's needed to decrypt (~2^128 EC work).
 *   direction  the public key (65-byte uncompressed point) is registered with the server;
 *              rotation appends (the registry is append-only, like every ArtaQuest ledger).
 *   session    conversation key = ECDH(myPriv, peerPub) → HKDF-SHA-256 (salt "ArtaQuest-DM-v1",
 *              info binds the ordered uid pair + BOTH key ids) → AES-256-GCM, non-extractable.
 *   message    fresh random 96-bit IV per message; the GCM additional-data binds the ciphertext
 *              to the conversation and sender, so a row cannot be replayed into another chat
 *              or attributed to the other party without failing authentication.
 *
 * Like X's encrypted DMs, keys are device-bound: clear the browser (or move device) and a new
 * key is registered — old ciphertext stays sealed to the old key ids (rendered as "sealed to a
 * previous device") because the server has nothing to re-encrypt with. That is the honest cost
 * of a public database.
 */

const DB_NAME = "aq-e2ee";
const STORE = "keys";
const IDENTITY = "identity";
const SALT = new TextEncoder().encode("ArtaQuest-DM-v1");

export type Identity = { priv: CryptoKey; pub: CryptoKey; pubB64: string; fp: string };

// ── small codecs ─────────────────────────────────────────────────────────────

export function b64encode(buf: ArrayBuffer): string {
  const bytes = new Uint8Array(buf);
  let s = "";
  for (let i = 0; i < bytes.length; i++) s += String.fromCharCode(bytes[i]);
  return btoa(s);
}

export function b64decode(b64: string): Uint8Array {
  const s = atob(b64);
  const out = new Uint8Array(s.length);
  for (let i = 0; i < s.length; i++) out[i] = s.charCodeAt(i);
  return out;
}

async function sha256hex(data: ArrayBuffer): Promise<string> {
  const h = await crypto.subtle.digest("SHA-256", data);
  return [...new Uint8Array(h)].map((b) => b.toString(16).padStart(2, "0")).join("");
}

// ── device identity (IndexedDB-persisted CryptoKeyPair) ─────────────────────

function openDb(): Promise<IDBDatabase> {
  return new Promise((resolve, reject) => {
    const req = indexedDB.open(DB_NAME, 1);
    req.onupgradeneeded = () => req.result.createObjectStore(STORE);
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error);
  });
}

function idbGet<T>(db: IDBDatabase, key: string): Promise<T | undefined> {
  return new Promise((resolve, reject) => {
    const req = db.transaction(STORE, "readonly").objectStore(STORE).get(key);
    req.onsuccess = () => resolve(req.result as T | undefined);
    req.onerror = () => reject(req.error);
  });
}

function idbPut(db: IDBDatabase, key: string, val: unknown): Promise<void> {
  return new Promise((resolve, reject) => {
    const tx = db.transaction(STORE, "readwrite");
    tx.objectStore(STORE).put(val, key);
    tx.oncomplete = () => resolve();
    tx.onerror = () => reject(tx.error);
  });
}

/** True when this browser can run the chat crypto at all (secure context + WebCrypto). */
export function e2eeSupported(): boolean {
  return typeof crypto !== "undefined" && !!crypto.subtle && typeof indexedDB !== "undefined";
}

/**
 * ── THE MEMBER'S KEY, NOT THE DEVICE'S ──────────────────────────────────────────────────────
 *
 * This used to mint a fresh keypair per browser, and `Chat::active_key` treats the NEWEST
 * registered key as the only live one. So a second device did not merely fail to read old
 * messages — it took the conversation with it. Peers sealed to the new key, the first device could
 * no longer read anything new, and going back to it registered again and flipped the epoch a third
 * time. One account in the dev database had 147 registered keys. Every rotation orphaned a slice of
 * history permanently, because the server holds only ciphertext and cannot re-encrypt anything.
 *
 * The identity now belongs to the MEMBER. A device that has never seen it asks the server for the
 * member's escrowed copy and unwraps it with their recovery code, so every device holds the SAME
 * private key: history opens everywhere, two devices work at once, and nothing rotates.
 *
 * WHY A GENERATED CODE AND NOT A PASSWORD. The escrowed blob lives in a database PUBLISHED IN FULL
 * at /data/ — anyone may download it. A member-chosen password would be attacked offline, at
 * leisure, by anybody who felt like it, and most passwords lose that fight. A 160-bit random code
 * cannot be brute-forced whether the blob is public or not, and that is the only property which
 * makes escrow safe HERE. So the code is generated, shown once, and never chosen. PBKDF2 on top is
 * belt-and-braces; the entropy is doing the work.
 *
 * WHAT THIS DOES NOT DO: it does not let us read anything. The server stores a blob it has no key
 * for, exactly as it already stores message ciphertext it has no key for. A member who loses the
 * code loses that history — the cost of nobody, us included, being able to recover it for them.
 * It is now a warned choice rather than something that happens by accident on a new laptop.
 *
 * OLD DEVICE KEYS KEEP WORKING. Keys are kept as a map of kid -> keypair rather than one
 * "identity", so a browser holding pre-escrow device keys still decrypts the messages sealed to
 * them instead of showing the member a wall of "can't be opened".
 */

/** Shape version of the wrapped blob. Bumping it is how a future KDF change stays readable. */
const VAULT_V = 1;
/** OWASP's floor for PBKDF2-SHA256. The code carries the real entropy; this is defence in depth. */
const KDF_ITER = 600000;
/** 160 bits -> 32 Crockford base32 characters, shown in 8 groups of 4. */
const CODE_BYTES = 20;
const CODE_ALPHABET = "0123456789ABCDEFGHJKMNPQRSTVWXYZ"; // no I, L, O, U: unambiguous written down

export type WrappedIdentity = { v: number; iter: number; salt: string; iv: string; ct: string };

/** A fresh recovery code, grouped for transcription. The ONLY secret a member has to keep. */
export function newRecoveryCode(): string {
  const b = crypto.getRandomValues(new Uint8Array(CODE_BYTES));
  let bits = 0, acc = 0, out = "";
  for (const byte of b) {
    acc = (acc << 8) | byte; bits += 8;
    while (bits >= 5) { out += CODE_ALPHABET[(acc >>> (bits - 5)) & 31]; bits -= 5; }
  }
  return (out.match(/.{1,4}/g) || []).join("-");
}

/** Accept what a member actually types: any case or spacing, and the O/0 and I/1 confusions. */
export function normaliseRecoveryCode(input: string): string {
  return input.toUpperCase().replace(/[^0-9A-Z]/g, "")
    .replace(/O/g, "0").replace(/I/g, "1").replace(/L/g, "1").replace(/U/g, "V");
}

async function codeKey(code: string, salt: Uint8Array, iter: number): Promise<CryptoKey> {
  const base = await crypto.subtle.importKey(
    "raw", new TextEncoder().encode(normaliseRecoveryCode(code)), "PBKDF2", false, ["deriveKey"],
  );
  return crypto.subtle.deriveKey(
    { name: "PBKDF2", hash: "SHA-256", salt: salt as unknown as ArrayBuffer, iterations: iter },
    base, { name: "AES-GCM", length: 256 }, false, ["encrypt", "decrypt"],
  );
}

/** Seal the member's private key under their recovery code. The result is safe to publish. */
export async function wrapIdentity(priv: CryptoKey, code: string): Promise<WrappedIdentity> {
  const pkcs8 = await crypto.subtle.exportKey("pkcs8", priv);
  const salt = crypto.getRandomValues(new Uint8Array(16));
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const key = await codeKey(code, salt, KDF_ITER);
  const ct = await crypto.subtle.encrypt({ name: "AES-GCM", iv }, key, pkcs8);
  return { v: VAULT_V, iter: KDF_ITER, salt: b64encode(salt.buffer), iv: b64encode(iv.buffer), ct: b64encode(ct) };
}

/** Open it on another device. Null when the code is wrong — AES-GCM tells us that for free. */
export async function unwrapIdentity(blob: WrappedIdentity, code: string): Promise<CryptoKeyPair | null> {
  try {
    const key = await codeKey(code, b64decode(blob.salt), blob.iter || KDF_ITER);
    const pkcs8 = await crypto.subtle.decrypt(
      { name: "AES-GCM", iv: b64decode(blob.iv) as unknown as ArrayBuffer },
      key, b64decode(blob.ct) as unknown as ArrayBuffer,
    );
    return await pairFromPkcs8(pkcs8);
  } catch { return null; }
}

/**
 * Rebuild a usable keypair from a PKCS8 private key.
 *
 * WebCrypto will not hand back the public half, and it is not optional: the public key is what gets
 * registered and what peers seal to, so a restore that could not produce it would restore nothing
 * usable. A P-256 PKCS8 carries the public point inline, so the JWK round-trip reads it back —
 * export as JWK, keep the curve point (x, y), import that as the public key.
 */
async function pairFromPkcs8(pkcs8: ArrayBuffer): Promise<CryptoKeyPair> {
  const priv = await crypto.subtle.importKey(
    "pkcs8", pkcs8, { name: "ECDH", namedCurve: "P-256" }, true, ["deriveKey", "deriveBits"],
  );
  const jwk = await crypto.subtle.exportKey("jwk", priv);
  const pub = await crypto.subtle.importKey(
    "jwk", { kty: "EC", crv: "P-256", x: jwk.x, y: jwk.y, ext: true },
    { name: "ECDH", namedCurve: "P-256" }, true, [],
  );
  return { privateKey: priv, publicKey: pub };
}

/** Describe a keypair the way the rest of the app wants it. */
export async function identityFromPair(pair: CryptoKeyPair): Promise<Identity> {
  const raw = await crypto.subtle.exportKey("raw", pair.publicKey);
  return { priv: pair.privateKey, pub: pair.publicKey, pubB64: b64encode(raw), fp: await sha256hex(raw) };
}

/**
 * Mint a NEW extractable identity, replacing whatever this device holds.
 *
 * Only for members whose key predates recovery: those were generated non-extractable, so they
 * cannot be escrowed — not by us, not by anyone, which is the property they were given on purpose.
 * The old key is not discarded; boot has already filed it under the id it registered as, so this
 * device keeps reading everything sealed to it. What changes is that from here on there is a key
 * that CAN follow the member to their next device.
 */
export async function newIdentity(): Promise<Identity> {
  const pair = (await crypto.subtle.generateKey(
    { name: "ECDH", namedCurve: "P-256" }, true, ["deriveKey", "deriveBits"],
  )) as CryptoKeyPair;
  return adoptIdentity(pair);
}

/** Adopt a restored keypair as this device's identity, replacing whatever it had. */
export async function adoptIdentity(pair: CryptoKeyPair): Promise<Identity> {
  const db = await openDb();
  await idbPut(db, IDENTITY, pair);
  db.close();
  const id = await identityFromPair(pair);
  identityPromise = Promise.resolve(id);
  return id;
}

/** Does this browser already hold an identity? Asked BEFORE creating one, so a device that ought to
 *  restore never mints a throwaway key that would rotate the member's epoch out from under them. */
export async function hasIdentity(): Promise<boolean> {
  const db = await openDb();
  const pair = await idbGet<CryptoKeyPair>(db, IDENTITY);
  db.close();
  return !!pair?.privateKey;
}

/** Keep a private key under the kid it was registered as, so old ciphertext stays readable here. */
export async function rememberKid(kid: number, pair: CryptoKeyPair): Promise<void> {
  if (!kid) return;
  const db = await openDb();
  await idbPut(db, "kid:" + kid, pair);
  db.close();
}

/** The private key this device holds for a given kid, if any. Used to open pre-escrow messages. */
export async function privForKid(kid: number): Promise<CryptoKey | null> {
  if (!kid) return null;
  const db = await openDb();
  const pair = await idbGet<CryptoKeyPair>(db, "kid:" + kid);
  db.close();
  return pair?.privateKey ?? null;
}

/**
 * Load (or create on first use) this member's identity keypair. Generated EXTRACTABLE, because a
 * key that cannot be exported cannot be escrowed — see the block above for why that trades the
 * right way here.
 *
 * MEMOISED, and that memo is load-bearing rather than an optimisation. The body is a
 * read-then-write with an `await` between the read and the write, so two concurrent callers both
 * see an empty store and both generate a keypair — the second overwrites the first in IndexedDB
 * and registers an extra public key, which the server records as a ROTATION (Chat::set_key
 * appends). Every message sealed to the losing epoch is then unopenable forever, by anyone.
 *
 * That race is not hypothetical: React StrictMode double-invokes effects in development, and the
 * messaging surface is now mounted in two places (the dock and the /messages page). Sharing one
 * promise means every caller gets the same keypair, whatever the mount order.
 */
let identityPromise: Promise<Identity> | null = null;

export function ensureIdentity(): Promise<Identity> {
  if (!identityPromise) {
    identityPromise = createIdentity().catch((e) => {
      identityPromise = null; // a failed boot must be retryable, not cached forever
      throw e;
    });
  }
  return identityPromise;
}

async function createIdentity(): Promise<Identity> {
  const db = await openDb();
  let pair = await idbGet<CryptoKeyPair>(db, IDENTITY);
  if (!pair?.privateKey) {
    pair = (await crypto.subtle.generateKey(
      { name: "ECDH", namedCurve: "P-256" },
      true, // EXTRACTABLE: a key that cannot be exported cannot be escrowed or restored
      ["deriveKey", "deriveBits"],
    )) as CryptoKeyPair;
    await idbPut(db, IDENTITY, pair);
  }
  const raw = await crypto.subtle.exportKey("raw", pair.publicKey); // public half is always exportable
  db.close();
  return { priv: pair.privateKey, pub: pair.publicKey, pubB64: b64encode(raw), fp: await sha256hex(raw) };
}

// ── conversation keys + message sealing ──────────────────────────────────────

export async function importPeerPub(pubB64: string): Promise<CryptoKey> {
  return crypto.subtle.importKey("raw", b64decode(pubB64).buffer as ArrayBuffer, { name: "ECDH", namedCurve: "P-256" }, false, []);
}

/**
 * Derive the AES-256-GCM conversation key for one (key-pair epoch of a) chat. `info` binds the
 * ordered uid pair AND both registered key ids, so a key derived for one conversation/epoch can
 * never be confused with another's even if a party reuses their keypair across chats.
 */
export async function deriveChatKey(
  myPriv: CryptoKey,
  peerPub: CryptoKey,
  lowUid: number,
  highUid: number,
  akid: number,
  bkid: number,
): Promise<CryptoKey> {
  const shared = await crypto.subtle.deriveBits({ name: "ECDH", public: peerPub }, myPriv, 256);
  const hkdfKey = await crypto.subtle.importKey("raw", shared, "HKDF", false, ["deriveKey"]);
  const info = new TextEncoder().encode(`aq-dm|${lowUid}|${highUid}|${akid}|${bkid}`);
  return crypto.subtle.deriveKey(
    { name: "HKDF", hash: "SHA-256", salt: SALT, info },
    hkdfKey,
    { name: "AES-GCM", length: 256 },
    false,
    ["encrypt", "decrypt"],
  );
}

/** The GCM additional-data for one message: chat pair + who sealed it (authenticated, not secret). */
function aad(lowUid: number, highUid: number, sender: number): Uint8Array {
  return new TextEncoder().encode(`aq-dm|${lowUid}|${highUid}|from:${sender}`);
}

export async function sealMessage(
  key: CryptoKey,
  text: string,
  lowUid: number,
  highUid: number,
  sender: number,
): Promise<{ iv: string; ct: string }> {
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const ct = await crypto.subtle.encrypt(
    { name: "AES-GCM", iv, additionalData: aad(lowUid, highUid, sender) as unknown as ArrayBuffer },
    key,
    new TextEncoder().encode(text),
  );
  return { iv: b64encode(iv.buffer), ct: b64encode(ct) };
}

/** Open one sealed message, or null when it fails to authenticate (wrong key epoch / tampered row). */
export async function openMessage(
  key: CryptoKey,
  ivB64: string,
  ctB64: string,
  lowUid: number,
  highUid: number,
  sender: number,
): Promise<string | null> {
  try {
    const pt = await crypto.subtle.decrypt(
      {
        name: "AES-GCM",
        iv: b64decode(ivB64) as unknown as ArrayBuffer,
        additionalData: aad(lowUid, highUid, sender) as unknown as ArrayBuffer,
      },
      key,
      b64decode(ctB64) as unknown as ArrayBuffer,
    );
    return new TextDecoder().decode(pt);
  } catch {
    return null;
  }
}

/**
 * The conversation's safety code — the same 12 groups on both devices exactly when nobody is in
 * the middle: SHA-256 over both public keys in uid order, shown as digit groups (Signal-style).
 */
export async function safetyCode(pubLowB64: string, pubHighB64: string): Promise<string> {
  const a = b64decode(pubLowB64);
  const b = b64decode(pubHighB64);
  const joint = new Uint8Array(a.length + b.length);
  joint.set(a, 0);
  joint.set(b, a.length);
  const hex = await sha256hex(joint.buffer as ArrayBuffer);
  // 12 groups of 5 decimal digits from the leading hash bytes — readable over a phone call.
  const groups: string[] = [];
  for (let i = 0; i < 12; i++) {
    const chunk = parseInt(hex.slice(i * 5, i * 5 + 5), 16) % 100000;
    groups.push(String(chunk).padStart(5, "0"));
  }
  return groups.join(" ");
}

// ── Sealed payloads (v2) ──────────────────────────────────────────────────────
// Every message row carries an identical-looking ciphertext whatever it means; the TYPE lives
// inside the sealed JSON, so the public DB cannot tell a reaction from an essay from a photo.
//   text  { v:2, t:"text",  body, ref? }            ref = replied-to message id
//   img   { v:2, t:"img",   att, body? }            att = sealed-attachment pointer
//   voice { v:2, t:"voice", att }                   att.dur = seconds
//   file  { v:2, t:"file",  att, body? }            any other media (video/audio/document);
//                                                   att.name/mime pick the inline renderer
//   react { v:2, t:"react", ref, emoji }            toggles: odd count of (sender,ref,emoji) = on
//   edit  { v:2, t:"edit",  ref, body }             latest edit by the original sender wins
//   del   { v:2, t:"del",   ref }                   live tombstone (chat/unsend removes the row)
//   stick { v:2, t:"stick", id }                    one of OUR OWN hosted animated stickers
//   call  { v:2, t:"call",  act }                   the VISIBLE record of a call in the history
//   rtc   { v:2, t:"rtc",   kind, sid, sdp? }       the call handshake itself — never rendered
//   draw  { v:2, t:"draw",  stroke|clear }          one whiteboard stroke — sealed like a sentence
// A payload that fails to parse as JSON is treated as v1 plain text.
//
// STICKERS carry an id, not bytes. They are ours, they are already on every device that has the
// app, and sealing 40 KB of the same SVG into the database on every wave would be theatre: the
// public row still says only "a message happened", which is exactly what it says for text. GIFs
// are NOT stickers — an uploaded or linked GIF is somebody's own file, so it goes through the
// ordinary sealed-attachment path as an `img` with `gif: true`.
//
// CALLS ARE TWO PAYLOADS, and the split matters.
//
//   `call` is the VISIBLE one: the bubble that says a call happened, and how it ended. It is what a
//   person reads back in the history months later.
//
//   `rtc` is the HANDSHAKE, and it is never rendered. WebRTC needs the two browsers to exchange an
//   SDP offer and answer before media can flow directly between them, and that exchange has to go
//   over some channel. Using THIS one — the sealed message pipe — is what makes a call as private
//   as a message: the offer carries the DTLS fingerprints that key the media, and the server holds
//   it as the same opaque ciphertext it holds everything else. There is no signalling server, and
//   no bridge; the two participants are the only parties to the call in the literal sense.
//
//   `sid` names the call, so an answer belonging to a call that already ended is discarded instead
//   of half-reviving it.
export type SealedAttachment = {
  blob: string;   // server reference name (….bin)
  url: string;    // public URL of the sealed bytes
  k: string;      // base64 raw AES-256-GCM key — travels ONLY inside the sealed message
  iv: string;     // base64 96-bit IV
  mime: string;
  size: number;
  name?: string;  // original filename (file attachments), sealed with the key
  w?: number;     // image pixel size (pre-seal), for layout
  h?: number;
  dur?: number;   // voice length (s)
  gif?: boolean;  // render as a GIF: never cropped, never a still, labelled as one
};
export type ChatPayload =
  | { v: 2; t: "text"; body: string; ref?: number }
  | { v: 2; t: "img"; att: SealedAttachment; body?: string; ref?: number }
  | { v: 2; t: "voice"; att: SealedAttachment; ref?: number }
  | { v: 2; t: "file"; att: SealedAttachment; body?: string; ref?: number }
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
   * THE TEACHING TOOLS. Each is a tiny sealed payload rather than a server feature, which is what
   * makes the set EXTENSIBLE: another tool is another variant here plus a button, and it inherits
   * the room's encryption for free. Nothing about a raised hand or a running timer is ever legible
   * to the server.
   */
  | { v: 2; t: "hand"; up: boolean }
  /** A shared countdown. `ends` is a wall-clock ms timestamp so every screen agrees without anybody
   *  having to be the clock; null stops it. */
  | { v: 2; t: "timer"; ends: number | null; label?: string }
  /** "Look here" — a pulse on the board at a normalised point. Sent on TAP, never on move: a
   *  continuous pointer would be a message per frame per person. */
  | { v: 2; t: "point"; x: number; y: number }
  // Each participant's own view of its own link, so everyone can work out who should carry the
  // shared work. SEALED like everything else here: the server never learns who has the good line,
  // and could not act on it if it did — the election is a function every peer computes for itself.
  | { v: 2; t: "link"; score: number }
  /** The host of an ArtaCast recording has started (or stopped) recording the episode on THEIR
   *  device. Everybody in the room is told, on screen, for as long as it is on. Sealed like every
   *  other payload: the server never learns that a recording exists. */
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

// ── Sealed attachments — Signal's attachment-pointer pattern ─────────────────
// Each file gets its own fresh AES-256-GCM key; the server stores only the sealed bytes, and
// the key+IV ride inside the (already end-to-end sealed) message that references them.

export async function sealAttachment(bytes: ArrayBuffer): Promise<{ sealed: Blob; k: string; iv: string }> {
  const key = await crypto.subtle.generateKey({ name: "AES-GCM", length: 256 }, true, ["encrypt"]);
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const ct = await crypto.subtle.encrypt({ name: "AES-GCM", iv }, key, bytes);
  const raw = await crypto.subtle.exportKey("raw", key);
  return { sealed: new Blob([ct]), k: b64encode(raw), iv: b64encode(iv.buffer) };
}

/** Fetch + open a sealed attachment → an object URL for <img>/<audio>. Null when it fails.
 *  The URL travels inside a peer-sealed payload, so treat it as hostile: only our own blob
 *  store is ever fetched — a malicious peer must not be able to use this client as a tracking
 *  pixel against an external host. */
export async function openAttachment(att: SealedAttachment): Promise<string | null> {
  try {
    const u = new URL(att.url, window.location.origin);
    if (!/\/aq-chat\/[a-f0-9]{32}\.bin$/.test(u.pathname)) return null;
    const res = await fetch(window.location.origin + u.pathname); // never the sender's host
    if (!res.ok) return null;
    const ct = await res.arrayBuffer();
    const key = await crypto.subtle.importKey("raw", b64decode(att.k).buffer as ArrayBuffer, "AES-GCM", false, ["decrypt"]);
    const pt = await crypto.subtle.decrypt({ name: "AES-GCM", iv: b64decode(att.iv) as unknown as ArrayBuffer }, key, ct);
    return URL.createObjectURL(new Blob([pt], { type: att.mime }));
  } catch {
    return null;
  }
}

// ── Group rooms ──────────────────────────────────────────────────────────────
//
// A room has ONE symmetric key. Messages are encrypted with it once, rather than once per member,
// and the key itself is handed out by SEALING IT WITH THE PAIRWISE KEY that already exists between
// two members — the same ECDH+HKDF above, unchanged. So a group needs no new key exchange and no new
// trust: if you can DM somebody, you can hand them a room key, and the server sees an opaque blob
// either way.
//
// The honest limits, which the UI states rather than hides:
//  • Removing somebody does not un-know the key they already hold. Excluding them from FUTURE
//    messages means rotating to a new epoch and re-sealing to everyone who remains.
//  • No forward secrecy within an epoch: whoever holds the key can read that epoch's history. A DM
//    has the same property per device-key epoch, so this is not a step down — but it is not a
//    double ratchet either.

/** A fresh room key. EXTRACTABLE on purpose: a member has to be able to re-seal it to somebody they
 *  invite, which means their browser must be able to export the raw bytes. It never leaves the
 *  device unsealed. */
export async function newRoomKey(): Promise<CryptoKey> {
  return crypto.subtle.generateKey({ name: "AES-GCM", length: 256 }, true, ["encrypt", "decrypt"]);
}

/** Wrap a room key for one member, using the pairwise key derived with them. */
export async function sealRoomKey(roomKey: CryptoKey, pairKey: CryptoKey): Promise<{ iv: string; ct: string }> {
  const raw = await crypto.subtle.exportKey("raw", roomKey);
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const ct = await crypto.subtle.encrypt({ name: "AES-GCM", iv }, pairKey, raw);
  return { iv: b64encode(iv.buffer), ct: b64encode(ct) };
}

/** …and unwrap it. Null when the pairwise key is the wrong epoch (their device key rotated). */
export async function openRoomKey(ivB64: string, ctB64: string, pairKey: CryptoKey): Promise<CryptoKey | null> {
  try {
    const raw = await crypto.subtle.decrypt(
      { name: "AES-GCM", iv: b64decode(ivB64) as unknown as ArrayBuffer },
      pairKey,
      b64decode(ctB64) as unknown as ArrayBuffer,
    );
    return await crypto.subtle.importKey("raw", raw, "AES-GCM", true, ["encrypt", "decrypt"]);
  } catch {
    return null;
  }
}

/** Room messages bind to the ROOM and the SENDER, so a row cannot be replayed into another room or
 *  re-attributed to somebody else without failing authentication. */
function roomAad(roomId: number, sender: number): Uint8Array {
  return new TextEncoder().encode(`aq-room|${roomId}|from:${sender}`);
}

export async function sealRoomMessage(key: CryptoKey, text: string, roomId: number, sender: number): Promise<{ iv: string; ct: string }> {
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const ct = await crypto.subtle.encrypt(
    { name: "AES-GCM", iv, additionalData: roomAad(roomId, sender) as unknown as ArrayBuffer },
    key,
    new TextEncoder().encode(text),
  );
  return { iv: b64encode(iv.buffer), ct: b64encode(ct) };
}

export async function openRoomMessage(key: CryptoKey, ivB64: string, ctB64: string, roomId: number, sender: number): Promise<string | null> {
  try {
    const pt = await crypto.subtle.decrypt(
      {
        name: "AES-GCM",
        iv: b64decode(ivB64) as unknown as ArrayBuffer,
        additionalData: roomAad(roomId, sender) as unknown as ArrayBuffer,
      },
      key,
      b64decode(ctB64) as unknown as ArrayBuffer,
    );
    return new TextDecoder().decode(pt);
  } catch {
    return null;
  }
}
