/**
 * Browser reads of public Hugging Face dataset metadata and files.
 * Failures stay visible: we never invent rows, schemas, or file contents.
 */

const VIEWER = "https://datasets-server.huggingface.co";
const HUB = "https://huggingface.co";

export type HfError = { ok: false; status: number; message: string };
export type HfOk<T> = { ok: true; data: T };
export type HfResult<T> = HfOk<T> | HfError;

async function getJson<T>(url: string): Promise<HfResult<T>> {
  try {
    const r = await fetch(url, { credentials: "omit" });
    if (r.status === 429) {
      return { ok: false, status: 429, message: "Hugging Face asked us to wait (rate limit). Try again in a minute." };
    }
    if (!r.ok) {
      return { ok: false, status: r.status, message: `Hugging Face returned ${r.status} for this request.` };
    }
    return { ok: true, data: (await r.json()) as T };
  } catch {
    return { ok: false, status: 0, message: "Could not reach Hugging Face from this browser." };
  }
}

async function getText(url: string): Promise<HfResult<string>> {
  try {
    const r = await fetch(url, { credentials: "omit" });
    if (r.status === 429) {
      return { ok: false, status: 429, message: "Hugging Face asked us to wait (rate limit). Try again in a minute." };
    }
    if (!r.ok) {
      return { ok: false, status: r.status, message: `Hugging Face returned ${r.status} for this file.` };
    }
    return { ok: true, data: await r.text() };
  } catch {
    return { ok: false, status: 0, message: "Could not reach Hugging Face from this browser." };
  }
}

export type HfSplit = { dataset: string; config: string; split: string };
export type HfFeature = { name: string; type?: { dtype?: string; _type?: string } };
export type HfRows = {
  features: { name: string; type?: { dtype?: string } }[];
  rows: { row_idx: number; row: Record<string, unknown> }[];
  num_rows_total: number;
  partial?: boolean;
};
export type HfInfo = {
  dataset_info: Record<
    string,
    {
      features?: Record<string, { dtype?: string }>;
      splits?: Record<string, { num_examples?: number; num_bytes?: number }>;
    }
  >;
  partial?: boolean;
};
export type HfStats = {
  num_examples?: number;
  statistics?: {
    column_name: string;
    column_type: string;
    column_statistics?: {
      nan_count?: number;
      min?: number | string;
      max?: number | string;
      mean?: number;
      n_unique?: number;
    };
  }[];
};
export type HfTreeEntry = { type: string; path: string; size: number };

export function viewerSplits(dataset: string) {
  return getJson<{ splits: HfSplit[] }>(`${VIEWER}/splits?dataset=${encodeURIComponent(dataset)}`);
}

export function viewerInfo(dataset: string) {
  return getJson<HfInfo>(`${VIEWER}/info?dataset=${encodeURIComponent(dataset)}`);
}

export function viewerRows(dataset: string, config: string, split: string, offset: number, length: number) {
  const q = new URLSearchParams({
    dataset,
    config,
    split,
    offset: String(offset),
    length: String(length),
  });
  return getJson<HfRows>(`${VIEWER}/rows?${q}`);
}

export function viewerStats(dataset: string, config: string, split: string) {
  const q = new URLSearchParams({ dataset, config, split });
  return getJson<HfStats>(`${VIEWER}/statistics?${q}`);
}

export function hubTree(kind: "dataset" | "model", id: string, revision: string, path = "") {
  const root = kind === "dataset" ? "datasets" : "models";
  const suffix = path ? `/${path.split("/").map(encodeURIComponent).join("/")}` : "";
  return getJson<HfTreeEntry[]>(
    `${HUB}/api/${root}/${id}/tree/${encodeURIComponent(revision)}${suffix}`,
  );
}

export function hubFileUrl(kind: "dataset" | "model", id: string, revision: string, path: string) {
  const prefix = kind === "dataset" ? "datasets/" : "";
  return `${HUB}/${prefix}${id}/resolve/${encodeURIComponent(revision)}/${path.split("/").map(encodeURIComponent).join("/")}`;
}

export function hubFileText(kind: "dataset" | "model", id: string, revision: string, path: string) {
  return getText(hubFileUrl(kind, id, revision, path));
}

export const TEXT_EXT = /\.(md|txt|py|json|csv|tsv|yml|yaml|cff|html|css|js|ts|tsx|sh)$/i;
export const MAX_INLINE_BYTES = 1_000_000;
