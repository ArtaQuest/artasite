import type { OutFile } from "./types";

/**
 * What answers Arta's prompts. Production uses GeminiEngine (Google AI Studio HTTPS API with
 * rotating keys via GeminiKeyPool); tests use a fake or a local fake Gemini HTTP endpoint.
 */
export type EngineAnswer = { text: string; files: OutFile[]; mode?: string };

/**
 * Asked with the first answer's text; a non-empty string is sent as a second message in the SAME
 * conversation and the files come from that answer. Used for pictures: the model does not generate
 * an image while writing a JSON answer, only when asked for one in a follow-up turn.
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

/** Every API key is in cooldown (rate / quota limit). Nothing is broken; wait until `until` (ms epoch). */
export class EngineBusy extends Error {
  constructor(public until: number, message = "API quota limit reached") { super(message); }
}

/** The engine cannot work at all (missing keys, auth failure). Needs operator configuration. */
export class EngineDown extends Error {
  constructor(public reason: string) { super(`engine unavailable: ${reason}`); }
}
