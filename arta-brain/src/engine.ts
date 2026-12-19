import type { OutFile } from "./types";

/**
 * What answers Arta's prompts. Production uses `GeminiEngine` (Google AI Studio Gemini API with
 * rotating keys via `GeminiKeyPool`); tests use a fake.
 */
export type EngineAnswer = { text: string; files: OutFile[]; mode?: string };

/**
 * Asked with the first answer's text; a non-empty string is sent as a second message in the SAME
 * conversation and the files come from that answer. Used for pictures: the model does not generate an
 * image while it is writing a JSON answer, only when asked for one in a turn of its own.
 */
export type FollowUp = (firstText: string) => string | null;

export interface Engine {
  /**
   * One prompt in (plus local files to attach), the assistant's full text out — and any files it
   * produced. A plain string means text only. Throws EngineBusy / EngineDown / Error.
   */
  ask(prompt: string, timeoutMs: number, files?: string[], followUp?: FollowUp): Promise<string | EngineAnswer>;
  close(): Promise<void>;
}

/** The API pool is in cooldown (all keys rate-limited). Nothing is wrong; wait until `until` (ms epoch). */
export class EngineBusy extends Error {
  constructor(public until: number, message = "all Gemini API keys in cooldown") { super(message); }
}

/** The engine cannot work at all (missing keys or all keys rejected). Needs configuration or a restart. */
export class EngineDown extends Error {
  constructor(public reason: string) { super(`chat engine unavailable: ${reason}`); }
}
