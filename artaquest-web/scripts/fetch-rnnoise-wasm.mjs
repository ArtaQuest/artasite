#!/usr/bin/env node
/**
 * Reproducible fetch script for same-origin `artaquest-web/public/audio/rnnoise.wasm`.
 *
 * Provenance & License:
 *   - Package: @jitsi/rnnoise-wasm@0.2.1 (Apache-2.0 wrapper around Xiph.Org RNNoise, BSD-3-Clause)
 *   - Source tarball (immutable npm release):
 *       https://registry.npmjs.org/@jitsi/rnnoise-wasm/-/rnnoise-wasm-0.2.1.tgz
 *   - Extracted file: package/dist/rnnoise.wasm -> artaquest-web/public/audio/rnnoise.wasm
 *   - Served same-origin by Vite build at:
 *       /wp-content/themes/artaquest-theme/app/audio/rnnoise.wasm
 *
 * Usage:
 *   RNNOISE_WASM_SHA256=<64-hex-sha256> node artaquest-web/scripts/fetch-rnnoise-wasm.mjs
 *
 * Exits non-zero if the checksum is missing/unpinned, does not match, or the extracted binary
 * does not start with the WebAssembly magic header (\0asm).
 */

import { createHash } from "node:crypto";
import { execFileSync } from "node:child_process";
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const PINNED_URL = "https://registry.npmjs.org/@jitsi/rnnoise-wasm/-/rnnoise-wasm-0.2.1.tgz";
const TAR_MEMBER = "package/dist/rnnoise.wasm";
// Pin the verified SHA-256 of `package/dist/rnnoise.wasm` from `@jitsi/rnnoise-wasm@0.2.1`
// (or pass via RNNOISE_WASM_SHA256 in CI). Fails closed if empty or mismatched.
const PINNED_SHA256 = (process.env.RNNOISE_WASM_SHA256 || "").trim().toLowerCase();

const HERE = dirname(fileURLToPath(import.meta.url));
const OUT_PATH = resolve(HERE, "../public/audio/rnnoise.wasm");

function sha256Hex(buf) {
  return createHash("sha256").update(buf).digest("hex");
}

async function main() {
  if (!/^[0-9a-f]{64}$/.test(PINNED_SHA256)) {
    console.error("ERROR: RNNOISE_WASM_SHA256 must be set to a pinned 64-character hex SHA-256 digest.");
    process.exit(1);
  }
  const res = await fetch(PINNED_URL);
  if (!res.ok) {
    console.error(`ERROR: Failed to download ${PINNED_URL}: HTTP ${res.status}`);
    process.exit(1);
  }
  const tgz = Buffer.from(await res.arrayBuffer());
  const work = mkdtempSync(join(tmpdir(), "arta-rnnoise-"));
  try {
    const tgzPath = join(work, "pkg.tgz");
    writeFileSync(tgzPath, tgz);
    execFileSync("tar", ["-xzf", tgzPath, "-C", work, TAR_MEMBER], { stdio: "inherit" });
    const wasm = readFileSync(join(work, TAR_MEMBER));
    if (wasm.length < 8 || wasm[0] !== 0x00 || wasm[1] !== 0x61 || wasm[2] !== 0x73 || wasm[3] !== 0x6d) {
      console.error("ERROR: Extracted file is not a valid WebAssembly binary (bad magic header).");
      process.exit(1);
    }
    const actual = sha256Hex(wasm);
    if (actual !== PINNED_SHA256) {
      console.error(`ERROR: SHA-256 mismatch for ${TAR_MEMBER}: expected ${PINNED_SHA256}, got ${actual}`);
      process.exit(1);
    }
    mkdirSync(dirname(OUT_PATH), { recursive: true });
    writeFileSync(OUT_PATH, wasm);
    console.log(`OK: wrote ${OUT_PATH} (${wasm.length} bytes, sha256=${actual})`);
  } finally {
    rmSync(work, { recursive: true, force: true });
  }
}

main().catch((err) => {
  console.error(err instanceof Error ? err.message : String(err));
  process.exit(1);
});
