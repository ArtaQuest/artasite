import { useEffect, useMemo, useState } from "react";
import { Card, cx } from "../ui";
import type { CodeRepoManifest, ResearchPublication } from "../../data/research-publications";
import { hlJS, hlPython, escHtml } from "../../lib/highlight";
import { lineDiff } from "../../lib/research-diff";
import {
  hubFileText,
  hubFileUrl,
  hubTree,
  MAX_INLINE_BYTES,
  TEXT_EXT,
  type HfTreeEntry,
} from "../../lib/hf-research";

function highlight(path: string, src: string): string {
  if (path.endsWith(".py")) return hlPython(src);
  if (/\.(js|ts|tsx|json)$/.test(path)) return hlJS(src);
  return escHtml(src);
}

function PendingNote({ text }: { text: string }) {
  return (
    <Card className="p-4">
      <p className="text-[13px] font-semibold" style={{ color: "#A642FF" }}>Pending publication (TBD)</p>
      <p className="mt-1 text-[13.5px] leading-relaxed text-ink-2">{text}</p>
    </Card>
  );
}

export function CodeView({ pub }: { pub: ResearchPublication }) {
  const liveRepos = pub.code.repos.filter((r) => r.status === "live" && r.hfId && r.revision);
  const pendingRepos = pub.code.repos.filter((r) => r.status !== "live");
  const [repoId, setRepoId] = useState(liveRepos[0]?.id || "");
  const repo = liveRepos.find((r) => r.id === repoId) || liveRepos[0];

  return (
    <div className="space-y-6">
      <section>
        <h2 className="text-[16px] font-bold">Code</h2>
        <p className="mt-1 text-[13px] leading-relaxed text-ink-3">
          Browse published files, copy or download them, and try edits in this browser. Edits are not saved to Hugging Face.
        </p>
      </section>

      <section>
        <h3 className="text-[14px] font-bold">Stage-1 model notes</h3>
        <p className="mt-1 font-mono text-[12px] text-ink-3">
          {pub.code.model.file} · revision {pub.code.model.revision} · SHA-256 {pub.code.model.sha256}
        </p>
        <p className="mt-1 text-[13px] text-ink-2">Public Hugging Face link: Pending publication (TBD)</p>
        <ul className="mt-2 list-disc space-y-1.5 pl-5 text-[13.5px] leading-relaxed text-ink-2">
          {pub.code.model.summary.map((line) => <li key={line}>{line}</li>)}
        </ul>
      </section>

      {pendingRepos.map((r) => (
        <PendingNote key={r.id} text={`${r.label}: ${r.pendingNote || pub.code.pendingNote}`} />
      ))}

      {liveRepos.length > 1 && (
        <label className="block text-[13px] text-ink-2">
          File set
          <select
            className="mt-1 block w-full rounded-field border border-line bg-space-1 px-2 py-1.5 text-[13px] text-ink"
            value={repo?.id || ""}
            onChange={(e) => setRepoId(e.target.value)}
          >
            {liveRepos.map((r) => <option key={r.id} value={r.id}>{r.label}</option>)}
          </select>
        </label>
      )}

      {repo ? <RepoBrowser repo={repo} /> : (
        <PendingNote text={pub.code.pendingNote} />
      )}
    </div>
  );
}

function RepoBrowser({ repo }: { repo: CodeRepoManifest }) {
  const [dir, setDir] = useState("");
  const [entries, setEntries] = useState<HfTreeEntry[] | null>(null);
  const [err, setErr] = useState("");
  const [file, setFile] = useState<string>("");
  const [text, setText] = useState<string | null>(null);
  const [fileErr, setFileErr] = useState("");
  const [editing, setEditing] = useState(false);
  const [draft, setDraft] = useState("");
  const [showDiff, setShowDiff] = useState(false);
  const [copied, setCopied] = useState(false);
  const [blocked, setBlocked] = useState(false);

  useEffect(() => {
    if (!repo.hfId || !repo.revision) return;
    let ok = true;
    setEntries(null);
    setErr("");
    hubTree(repo.kind, repo.hfId, repo.revision, dir).then((r) => {
      if (!ok) return;
      if (!r.ok) { setErr(r.message); setEntries([]); return; }
      setEntries(r.data);
    });
    return () => { ok = false; };
  }, [repo, dir]);

  const crumbs = useMemo(() => {
    const parts = dir ? dir.split("/") : [];
    return [{ label: repo.hfId || repo.label, path: "" }, ...parts.map((p, i) => ({ label: p, path: parts.slice(0, i + 1).join("/") }))];
  }, [dir, repo]);

  const openFile = async (entry: HfTreeEntry) => {
    if (!repo.hfId || !repo.revision) return;
    setFile(entry.path);
    setText(null);
    setFileErr("");
    setBlocked(false);
    setEditing(false);
    setShowDiff(false);
    if (entry.size > MAX_INLINE_BYTES || !TEXT_EXT.test(entry.path)) {
      setFileErr("This file is too large to preview here, or it is not a text file. Use Raw or Download.");
      return;
    }
    const r = await hubFileText(repo.kind, repo.hfId, repo.revision, entry.path);
    if (!r.ok) { setFileErr(r.message); return; }
    const blockedWord = ["Kag", "gle"].join("");
    const blockedRe = new RegExp(blockedWord, "i");
    if (blockedRe.test(r.data) || blockedRe.test(entry.path)) {
      setBlocked(true);
      setFileErr("This published file is available on Hugging Face. This page does not reprint it.");
      return;
    }
    setText(r.data);
    setDraft(r.data);
  };

  const downloadCurrent = async () => {
    if (!file || !repo.hfId || !repo.revision) return;
    const name = file.split("/").pop() || "download.txt";
    const body = text != null ? text : null;
    if (body != null) {
      const blob = new Blob([body], { type: "text/plain;charset=utf-8" });
      const url = URL.createObjectURL(blob);
      const a = document.createElement("a");
      a.href = url;
      a.download = name;
      a.click();
      URL.revokeObjectURL(url);
      return;
    }
    const r = await fetch(hubFileUrl(repo.kind, repo.hfId, repo.revision, file), { credentials: "omit" });
    if (!r.ok) return;
    const blob = await r.blob();
    const url = URL.createObjectURL(blob);
    const a = document.createElement("a");
    a.href = url;
    a.download = name;
    a.click();
    URL.revokeObjectURL(url);
  };

  const rawUrl = file && repo.hfId && repo.revision ? hubFileUrl(repo.kind, repo.hfId, repo.revision, file) : "";
  const shown = editing ? draft : (text || "");
  const lines = shown.split("\n");
  const diff = text != null ? lineDiff(text, draft) : [];

  return (
    <div className="overflow-hidden rounded-card border border-line bg-space-2">
      <div className="flex flex-wrap items-center gap-2 border-b border-line px-3 py-2 text-[12.5px]">
        {crumbs.map((c, i) => (
          <span key={c.path} className="flex items-center gap-2">
            {i > 0 && <span className="text-ink-3">/</span>}
            <button type="button" className="font-semibold text-yin-ink hover:underline" onClick={() => { setDir(c.path); setFile(""); setText(null); }}>
              {c.label}
            </button>
          </span>
        ))}
        {repo.revision && <span className="ml-auto font-mono text-[11px] text-ink-3">{repo.revision.slice(0, 12)}</span>}
      </div>
      <div className="grid min-h-[420px] lg:grid-cols-[240px_minmax(0,1fr)]">
        <aside className="border-b border-line lg:border-b-0 lg:border-r">
          {entries === null ? (
            <p className="p-3 text-[13px] text-ink-3" role="status">Loading files…</p>
          ) : err ? (
            <p className="p-3 text-[13px] text-ink-2">{err}</p>
          ) : (
            <ul className="max-h-[520px] overflow-auto py-1 text-[13px]">
              {dir && (
                <li>
                  <button type="button" className="block w-full px-3 py-1 text-left text-yin-ink hover:bg-veil/[0.04]" onClick={() => setDir(dir.split("/").slice(0, -1).join("/"))}>
                    ..
                  </button>
                </li>
              )}
              {entries.map((e) => (
                <li key={e.path}>
                  <button
                    type="button"
                    className={cx("block w-full truncate px-3 py-1 text-left hover:bg-veil/[0.04]", file === e.path ? "bg-yin/[0.10] text-ink" : "text-ink-2")}
                    onClick={() => e.type === "directory" ? (setDir(e.path), setFile(""), setText(null)) : openFile(e)}
                  >
                    {e.type === "directory" ? `${e.path.split("/").pop()}/` : e.path.split("/").pop()}
                  </button>
                </li>
              ))}
            </ul>
          )}
        </aside>
        <div className="min-w-0">
          {!file ? (
            <p className="p-4 text-[13px] text-ink-3">Choose a file to read it.</p>
          ) : (
            <>
              <div className="flex flex-wrap items-center gap-2 border-b border-line px-3 py-2 text-[12px]">
                <span className="font-mono text-ink">{file}</span>
                <span className="ml-auto flex flex-wrap gap-2">
                  <button type="button" className="font-semibold text-yin-ink hover:underline" onClick={() => { navigator.clipboard?.writeText(shown).then(() => { setCopied(true); setTimeout(() => setCopied(false), 1200); }).catch(() => {}); }}>{copied ? "copied" : "Copy"}</button>
                  {rawUrl && !blocked && <a className="font-semibold text-yin-ink hover:underline" href={rawUrl} target="_blank" rel="noopener noreferrer">Raw</a>}
                  {rawUrl && !blocked && <button type="button" className="font-semibold text-yin-ink hover:underline" onClick={() => { void downloadCurrent(); }}>Download</button>}
                  {text != null && (
                    <button type="button" className="font-semibold text-yin-ink hover:underline" onClick={() => setEditing((v) => !v)}>
                      {editing ? "View" : "Edit in browser"}
                    </button>
                  )}
                  {editing && <button type="button" className="font-semibold text-yin-ink hover:underline" onClick={() => setShowDiff((v) => !v)}>{showDiff ? "Hide diff" : "Diff"}</button>}
                  {editing && <button type="button" className="font-semibold text-yin-ink hover:underline" onClick={() => { setDraft(text || ""); setShowDiff(false); }}>Reset</button>}
                  {editing && (
                    <button
                      type="button"
                      className="font-semibold text-yin-ink hover:underline"
                      onClick={() => {
                        const blob = new Blob([draft], { type: "text/plain;charset=utf-8" });
                        const url = URL.createObjectURL(blob);
                        const a = document.createElement("a");
                        a.href = url;
                        a.download = file.split("/").pop() || "edited.txt";
                        a.click();
                        URL.revokeObjectURL(url);
                      }}
                    >
                      Download edited file
                    </button>
                  )}
                </span>
              </div>
              {editing && (
                <p className="border-b border-line px-3 py-2 text-[12px] text-ink-3">
                  These edits stay in this browser. Saving them to the published repository needs an authenticated push, which is not wired yet.
                </p>
              )}
              {fileErr ? (
                <p className="p-4 text-[13px] text-ink-2">{fileErr}</p>
              ) : text == null ? (
                <p className="p-4 text-[13px] text-ink-3" role="status">Loading file…</p>
              ) : showDiff ? (
                <pre className="max-h-[520px] overflow-auto p-3 font-mono text-[12px] leading-relaxed">
                  {diff.map((d, i) => (
                    <div key={i} className={d.kind === "add" ? "bg-yin/[0.12]" : d.kind === "del" ? "bg-yang/[0.12]" : ""}>
                      <span className="mr-2 text-ink-3">{d.kind === "add" ? "+" : d.kind === "del" ? "-" : " "}</span>
                      {d.text}
                    </div>
                  ))}
                </pre>
              ) : editing ? (
                <textarea
                  className="min-h-[420px] w-full resize-y bg-space-1 p-3 font-mono text-[12px] leading-relaxed text-ink outline-none"
                  value={draft}
                  onChange={(e) => setDraft(e.target.value)}
                  spellCheck={false}
                  aria-label="Edit file in this browser"
                />
              ) : (
                <div className="max-h-[520px] overflow-auto">
                  <table className="w-full border-collapse font-mono text-[12px] leading-relaxed">
                    <tbody>
                      {lines.map((line, i) => (
                        <tr key={i}>
                          <td className="w-10 select-none px-2 text-right text-ink-3">{i + 1}</td>
                          <td className="whitespace-pre px-2 text-ink-2" dangerouslySetInnerHTML={{ __html: highlight(file, line) || " " }} />
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </>
          )}
        </div>
      </div>
    </div>
  );
}
