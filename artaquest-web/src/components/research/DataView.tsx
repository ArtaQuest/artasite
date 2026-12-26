import { useEffect, useMemo, useState } from "react";
import { Card, cx } from "../ui";
import type { DatasetManifest, ResearchPublication } from "../../data/research-publications";
import { viewerInfo, viewerRows, viewerSplits, viewerStats, type HfRows, type HfStats } from "../../lib/hf-research";

const PAGE = 25;

function PendingDataset({ ds }: { ds: DatasetManifest }) {
  return (
    <div className="space-y-4">
      <Card className="p-4">
        <p className="text-[13px] font-semibold" style={{ color: "#A642FF" }}>Pending publication (TBD)</p>
        <p className="mt-1 text-[13.5px] leading-relaxed text-ink-2">{ds.pendingNote}</p>
        {ds.filterNote && <p className="mt-2 text-[13.5px] leading-relaxed text-ink-2">{ds.filterNote}</p>}
        <p className="mt-2 text-[13px] text-ink-3">Hugging Face URL: TBD · commit SHA: TBD · licence: {ds.license}</p>
      </Card>
      <FileTable ds={ds} />
      <Card className="p-4">
        <h3 className="text-[14px] font-bold">Sample rows</h3>
        <p className="mt-1 text-[13.5px] text-ink-2">No sample rows are shown. This subset is not public yet, and this page does not invent rows.</p>
      </Card>
    </div>
  );
}

function FileTable({ ds }: { ds: DatasetManifest }) {
  if (!ds.files.length) return null;
  return (
    <div className="overflow-x-auto rounded-card border border-line">
      <table className="w-full text-left text-[12.5px]">
        <thead className="bg-space-1 text-ink-3">
          <tr>
            <th className="px-3 py-2 font-semibold">File</th>
            <th className="px-3 py-2 font-semibold">Bytes</th>
            <th className="px-3 py-2 font-semibold">Rows</th>
            <th className="px-3 py-2 font-semibold">SHA-256</th>
          </tr>
        </thead>
        <tbody>
          {ds.files.map((f) => (
            <tr key={f.name} className="border-t border-line">
              <td className="px-3 py-2 font-mono">{f.name}</td>
              <td className="px-3 py-2">{f.bytes?.toLocaleString() ?? "—"}</td>
              <td className="px-3 py-2">{f.rows?.toLocaleString() ?? "—"}</td>
              <td className="px-3 py-2 font-mono text-[11px] break-all">{f.sha256}</td>
            </tr>
          ))}
        </tbody>
      </table>
      {ds.files.some((f) => f.note) && (
        <ul className="border-t border-line px-3 py-2 text-[12px] text-ink-3">
          {ds.files.filter((f) => f.note).map((f) => <li key={f.name}>{f.name}: {f.note}</li>)}
        </ul>
      )}
    </div>
  );
}

export function DataView({ pub }: { pub: ResearchPublication }) {
  const [id, setId] = useState(pub.datasets[0]?.id || "");
  const ds = pub.datasets.find((d) => d.id === id) || pub.datasets[0];
  if (!ds) return <p className="text-[13px] text-ink-3">This publication has no dataset listed.</p>;
  return (
    <div className="space-y-4">
      <section>
        <h2 className="text-[16px] font-bold">Data explorer</h2>
        <p className="mt-1 text-[13px] leading-relaxed text-ink-3">
          Read public dataset metadata and sample rows from Hugging Face. Pending files show checksums only.
        </p>
      </section>
      <label className="block text-[13px] text-ink-2">
        Dataset
        <select
          className="mt-1 block w-full rounded-field border border-line bg-space-1 px-2 py-1.5 text-[13px] text-ink"
          value={ds.id}
          onChange={(e) => setId(e.target.value)}
        >
          {pub.datasets.map((d) => (
            <option key={d.id} value={d.id}>{d.title}{d.status !== "live" ? " — Pending publication (TBD)" : ""}</option>
          ))}
        </select>
      </label>
      {ds.status === "live" && ds.hfId ? <LiveExplorer ds={ds} /> : <PendingDataset ds={ds} />}
    </div>
  );
}

function LiveExplorer({ ds }: { ds: DatasetManifest }) {
  const [configs, setConfigs] = useState<{ config: string; split: string }[]>([]);
  const [config, setConfig] = useState(ds.viewer?.config || "");
  const [split, setSplit] = useState(ds.viewer?.split || "train");
  const [offset, setOffset] = useState(0);
  const [rows, setRows] = useState<HfRows | null>(null);
  const [stats, setStats] = useState<HfStats | null>(null);
  const [schema, setSchema] = useState(ds.schema || []);
  const [err, setErr] = useState("");
  const [q, setQ] = useState("");
  const [sortCol, setSortCol] = useState("");
  const [sortDir, setSortDir] = useState<"asc" | "desc">("asc");
  const [partial, setPartial] = useState(false);

  useEffect(() => {
    if (!ds.hfId) return;
    let ok = true;
    viewerSplits(ds.hfId).then((r) => {
      if (!ok) return;
      if (!r.ok) { setErr(r.message); return; }
      const list = r.data.splits.map((s) => ({ config: s.config, split: s.split }));
      setConfigs(list);
      if (list.length && !list.some((s) => s.config === config && s.split === split)) {
        setConfig(list[0].config);
        setSplit(list[0].split);
      }
    });
    viewerInfo(ds.hfId).then((r) => {
      if (!ok || !r.ok) return;
      setPartial(!!r.data.partial);
    });
    return () => { ok = false; };
  }, [ds.hfId, config, split]);

  useEffect(() => {
    if (!ds.hfId || !config || !split) return;
    let ok = true;
    setRows(null);
    setErr("");
    viewerRows(ds.hfId, config, split, offset, PAGE).then((r) => {
      if (!ok) return;
      if (!r.ok) { setErr(r.message); setRows({ features: [], rows: [], num_rows_total: 0 }); return; }
      setRows(r.data);
      setPartial(!!r.data.partial);
      setSchema(r.data.features.map((f) => ({
        name: f.name,
        type: f.type?.dtype || "unknown",
        description: ds.schema?.find((c) => c.name === f.name)?.description || "Column from the public dataset viewer.",
      })));
    });
    viewerStats(ds.hfId, config, split).then((r) => {
      if (!ok) return;
      setStats(r.ok ? r.data : null);
    });
    viewerInfo(ds.hfId).then((r) => {
      if (!ok || !r.ok) return;
      const feats = r.data.dataset_info[config]?.features;
      if (feats) {
        setSchema(Object.entries(feats).map(([name, spec]) => ({
          name,
          type: spec.dtype || "unknown",
          description: ds.schema?.find((c) => c.name === name)?.description || "Column from the public dataset viewer.",
        })));
      }
    });
    return () => { ok = false; };
  }, [ds, config, split, offset]);

  const cols = schema.map((c) => c.name);
  const visible = useMemo(() => {
    let list = rows?.rows || [];
    const needle = q.trim().toLowerCase();
    if (needle) {
      list = list.filter((r) => cols.some((c) => String(r.row[c] ?? "").toLowerCase().includes(needle)));
    }
    if (sortCol) {
      list = [...list].sort((a, b) => {
        const av = a.row[sortCol];
        const bv = b.row[sortCol];
        const an = typeof av === "number" ? av : Number(av);
        const bn = typeof bv === "number" ? bv : Number(bv);
        const cmp = Number.isFinite(an) && Number.isFinite(bn) ? an - bn : String(av ?? "").localeCompare(String(bv ?? ""));
        return sortDir === "asc" ? cmp : -cmp;
      });
    }
    return list;
  }, [rows, q, cols, sortCol, sortDir]);

  return (
    <div className="space-y-4">
      <Card className="p-4">
        <p className="text-[13.5px] text-ink-2">
          Live public dataset.{" "}
          {ds.hfUrl && <a className="font-semibold text-yin-ink hover:underline" href={ds.hfUrl} target="_blank" rel="noopener noreferrer">{ds.hfUrl}</a>}
        </p>
        <p className="mt-1 font-mono text-[12px] text-ink-3">commit {ds.commit} · {ds.license}</p>
        {partial && (
          <p className="mt-2 text-[12.5px] text-ink-3">
            The public viewer currently exposes a prefix of this large table, not every row of the full crawl.
          </p>
        )}
      </Card>

      {configs.length > 0 && (
        <div className="flex flex-wrap gap-3">
          <label className="text-[13px] text-ink-2">
            Split / table
            <select
              className="mt-1 block rounded-field border border-line bg-space-1 px-2 py-1.5 text-[13px] text-ink"
              value={`${config}::${split}`}
              onChange={(e) => {
                const [c, s] = e.target.value.split("::");
                setConfig(c);
                setSplit(s);
                setOffset(0);
              }}
            >
              {configs.map((s) => <option key={`${s.config}::${s.split}`} value={`${s.config}::${s.split}`}>{s.config} / {s.split}</option>)}
            </select>
          </label>
        </div>
      )}

      {err && <Card className="p-4"><p className="text-[13.5px] text-ink-2">{err}</p></Card>}

      <section>
        <h3 className="text-[14px] font-bold">Column schema</h3>
        <div className="mt-2 overflow-x-auto rounded-card border border-line">
          <table className="w-full text-left text-[12.5px]">
            <thead className="bg-space-1 text-ink-3">
              <tr>
                <th className="px-3 py-2 font-semibold">Name</th>
                <th className="px-3 py-2 font-semibold">Type</th>
                <th className="px-3 py-2 font-semibold">Description</th>
              </tr>
            </thead>
            <tbody>
              {schema.map((c) => (
                <tr key={c.name} className="border-t border-line">
                  <td className="px-3 py-2 font-mono">{c.name}</td>
                  <td className="px-3 py-2">{c.type}</td>
                  <td className="px-3 py-2 text-ink-2">{c.description}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>

      {stats?.statistics && (
        <section>
          <h3 className="text-[14px] font-bold">Column summary</h3>
          <div className="mt-2 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
            {stats.statistics.map((s) => (
              <Card key={s.column_name} className="p-3">
                <p className="font-mono text-[12.5px] font-semibold">{s.column_name}</p>
                <p className="mt-1 text-[12px] text-ink-3">{s.column_type}</p>
                <p className="mt-1 text-[12px] text-ink-2">Rows: {(stats.num_examples ?? rows?.num_rows_total ?? 0).toLocaleString()}</p>
                <p className="text-[12px] text-ink-2">Nulls: {s.column_statistics?.nan_count ?? "—"}</p>
                <p className="text-[12px] text-ink-2">{/str|string/i.test(s.column_type) ? "Min length" : "Min"}: {s.column_statistics?.min ?? "—"}</p>
                <p className="text-[12px] text-ink-2">{/str|string/i.test(s.column_type) ? "Max length" : "Max"}: {s.column_statistics?.max ?? "—"}</p>
                {s.column_statistics?.n_unique != null && <p className="text-[12px] text-ink-2">Distinct: {s.column_statistics.n_unique}</p>}
              </Card>
            ))}
          </div>
        </section>
      )}

      <section>
        <h3 className="text-[14px] font-bold">Sample rows</h3>
        <div className="mt-2 flex flex-wrap gap-2">
          <input
            className="min-w-[200px] flex-1 rounded-field border border-line bg-space-1 px-2 py-1.5 text-[13px] text-ink"
            placeholder="Search this page of rows"
            value={q}
            onChange={(e) => setQ(e.target.value)}
            aria-label="Search this page of rows"
          />
          <select
            className="rounded-field border border-line bg-space-1 px-2 py-1.5 text-[13px] text-ink"
            value={sortCol}
            onChange={(e) => setSortCol(e.target.value)}
            aria-label="Sort column"
          >
            <option value="">Sort by…</option>
            {cols.map((c) => <option key={c} value={c}>{c}</option>)}
          </select>
          <button type="button" className="rounded-field border border-line px-2 py-1.5 text-[12px] font-semibold" onClick={() => setSortDir((d) => d === "asc" ? "desc" : "asc")}>
            {sortDir === "asc" ? "Ascending" : "Descending"}
          </button>
        </div>
        <p className="mt-1 text-[12px] text-ink-3">Search, filter, and sort apply to the rows loaded on this page.</p>
        {!rows ? (
          <p className="mt-3 text-[13px] text-ink-3" role="status">Loading rows…</p>
        ) : (
          <div className="mt-2 overflow-x-auto rounded-card border border-line">
            <table className="w-full text-left text-[12.5px]">
              <thead className="bg-space-1 text-ink-3">
                <tr>
                  <th className="px-3 py-2 font-semibold">#</th>
                  {cols.map((c) => <th key={c} className="px-3 py-2 font-semibold">{c}</th>)}
                </tr>
              </thead>
              <tbody>
                {visible.map((r) => (
                  <tr key={r.row_idx} className="border-t border-line">
                    <td className="px-3 py-1.5 text-ink-3">{r.row_idx}</td>
                    {cols.map((c) => <td key={c} className="px-3 py-1.5 font-mono">{String(r.row[c] ?? "")}</td>)}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        <div className="mt-2 flex items-center gap-2 text-[12.5px]">
          <button type="button" className={cx("rounded-field border border-line px-2 py-1 font-semibold", offset === 0 && "opacity-40")} disabled={offset === 0} onClick={() => setOffset(Math.max(0, offset - PAGE))}>Previous</button>
          <button type="button" className="rounded-field border border-line px-2 py-1 font-semibold" disabled={!rows || offset + PAGE >= (rows.num_rows_total || 0)} onClick={() => setOffset(offset + PAGE)}>Next</button>
          <span className="text-ink-3">
            {rows ? `${offset + 1}–${Math.min(offset + PAGE, rows.num_rows_total)} of ${rows.num_rows_total.toLocaleString()}` : ""}
          </span>
        </div>
      </section>
    </div>
  );
}
