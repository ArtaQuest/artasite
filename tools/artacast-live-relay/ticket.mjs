// The relay ticket — the inverse of AQ\CastLive::seal (wp-content/plugins/aquest/src/CastLive.php).
// base64url( iv[12] | tag[16] | ciphertext ), AES-256-GCM, key = sha256(secret), plaintext JSON
// { u: "<rtmp(s) url incl. stream key>", r: <request id>, e: <unix expiry> }.
import { createDecipheriv, createCipheriv, createHash, randomBytes } from "node:crypto";

const keyOf = (secret) => createHash("sha256").update(String(secret), "utf8").digest();
const unb64u = (s) => Buffer.from(String(s).replace(/-/g, "+").replace(/_/g, "/"), "base64");
const b64u = (b) => b.toString("base64").replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");

export function openTicket(ticket, secret) {
  try {
    const raw = unb64u(ticket);
    if (raw.length < 29) return null;
    const d = createDecipheriv("aes-256-gcm", keyOf(secret), raw.subarray(0, 12));
    d.setAuthTag(raw.subarray(12, 28));
    const pt = Buffer.concat([d.update(raw.subarray(28)), d.final()]).toString("utf8");
    const j = JSON.parse(pt);
    return j && typeof j === "object" ? j : null;
  } catch {
    return null;
  }
}

/** For tests only — production tickets are sealed by the WordPress side. */
export function sealTicket(payload, secret) {
  const iv = randomBytes(12);
  const c = createCipheriv("aes-256-gcm", keyOf(secret), iv);
  const ct = Buffer.concat([c.update(JSON.stringify(payload), "utf8"), c.final()]);
  return b64u(Buffer.concat([iv, c.getAuthTag(), ct]));
}

/** Is this ingest target one we forward to? YouTube's RTMP(S) ingest by default. */
export function targetAllowed(url, hosts) {
  let u;
  try { u = new URL(url); } catch { return false; }
  if (u.protocol !== "rtmps:" && u.protocol !== "rtmp:") return false;
  const h = u.hostname.toLowerCase();
  return hosts.some((a) => h === a || h.endsWith("." + a));
}
