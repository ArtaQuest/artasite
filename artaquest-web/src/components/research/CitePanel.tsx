import { useEffect, useState } from "react";
import { Card, cx } from "../ui";
import type { ResearchPublication } from "../../data/research-publications";
import { getSubmission } from "../../lib/api";
import {
  authorLabel,
  citationBundle,
  dateLabel,
  doiLabel,
  paperDoiLink,
} from "../../lib/research-cite";

function download(name: string, text: string, type: string) {
  const blob = new Blob([text], { type });
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = name;
  a.click();
  URL.revokeObjectURL(url);
}

/** Live views/downloads from the existing archive record API. Silent on any error. */
function ArchiveMetrics({ doi }: { doi: string }) {
  const [s, setS] = useState<{ views: number; downloads: number } | null>(null);
  useEffect(() => {
    const id = doi.match(/zenodo\.(\d+)/)?.[1];
    if (!id) return;
    let ok = true;
    fetch(`https://zenodo.org/api/records/${id}`)
      .then((r) => (r.ok ? r.json() : null))
      .then((d) => {
        if (ok && d?.stats) {
          setS({
            views: Math.round(d.stats.views ?? d.stats.unique_views ?? 0),
            downloads: Math.round(d.stats.downloads ?? d.stats.unique_downloads ?? 0),
          });
        }
      })
      .catch(() => {});
    return () => { ok = false; };
  }, [doi]);
  if (!s) return null;
  return <span className="text-ink-3"> · {s.views.toLocaleString()} views · {s.downloads.toLocaleString()} downloads</span>;
}

export function CitePanel({ pub }: { pub: ResearchPublication }) {
  const [liveDoi, setLiveDoi] = useState(pub.citation.doi);
  const c = { ...pub.citation, doi: liveDoi };
  const livePub = { ...pub, citation: c };
  const bundle = citationBundle(livePub);
  const short = paperDoiLink(c.submissionId);
  const tabs = [
    ["apa", "APA / plain text"],
    ["bibtex", "BibTeX"],
    ["ris", "RIS"],
    ["cff", "CITATION.cff"],
  ] as const;
  const [k, setK] = useState<(typeof tabs)[number][0]>("apa");
  const [copied, setCopied] = useState(false);
  const text = bundle[k];

  useEffect(() => {
    const id = pub.citation.submissionId;
    if (!id) return;
    let ok = true;
    getSubmission(id).then((s) => {
      if (ok && s.doi) setLiveDoi(s.doi);
    }).catch(() => {});
    return () => { ok = false; };
  }, [pub.citation.submissionId]);

  return (
    <section id="cite" className="scroll-mt-24">
      <h2 className="text-[16px] font-bold">Citation and identifier</h2>
      <p className="mt-1 text-[13px] leading-relaxed text-ink-3">
        Cite this draft with the local identifier until a DOI is registered. After registration, the citation of record is the same ArtaQuest short link used elsewhere on this site.
      </p>
      <Card className="mt-3 p-4">
        <dl className="grid gap-2 text-[13.5px] sm:grid-cols-2">
          <div>
            <dt className="text-ink-3">Title</dt>
            <dd className="font-semibold text-ink">{c.citationTitle}</dd>
          </div>
          <div>
            <dt className="text-ink-3">Authors</dt>
            <dd className="font-semibold text-ink">{authorLabel(c)}</dd>
          </div>
          <div>
            <dt className="text-ink-3">Published date</dt>
            <dd className="font-semibold text-ink">{dateLabel(c)}</dd>
          </div>
          <div>
            <dt className="text-ink-3">Version</dt>
            <dd className="font-semibold text-ink">{c.version}</dd>
          </div>
          <div>
            <dt className="text-ink-3">Licence</dt>
            <dd className="font-semibold text-ink">{c.license}</dd>
          </div>
          <div>
            <dt className="text-ink-3">arXiv id</dt>
            <dd className="font-semibold text-ink">{c.arxivId || "Pending (TBD)"}</dd>
          </div>
          <div className="sm:col-span-2">
            <dt className="text-ink-3">Local identifier</dt>
            <dd className="font-mono text-[12.5px] text-ink">{c.identifier}</dd>
            <p className="mt-0.5 text-[12px] text-ink-3">{c.identifierNote}</p>
          </div>
          <div className="sm:col-span-2">
            <dt className="text-ink-3">DOI</dt>
            <dd className="font-semibold text-ink">
              {c.doi && short ? (
                <>
                  <a className="text-yin-ink hover:underline" href={short} target="_blank" rel="noopener noreferrer">
                    {short.replace("https://", "")}
                  </a>
                  <ArchiveMetrics doi={c.doi} />
                </>
              ) : (
                doiLabel(c)
              )}
            </dd>
            {!c.doi && (
              <p className="mt-1 text-[12px] text-ink-3">
                Pending registration (TBD). A DOI is minted only after this study is accepted, through the existing deposit path. This page does not invent an identifier.
              </p>
            )}
          </div>
        </dl>
      </Card>

      <div className="mt-4">
        <div role="group" aria-label="Citation format" className="flex flex-wrap items-center gap-1.5">
          {tabs.map(([key, lbl]) => (
            <button
              key={key}
              type="button"
              aria-pressed={k === key}
              onClick={() => setK(key)}
              className={cx(
                "rounded-pill px-2.5 py-1 text-[12px] font-semibold",
                k === key ? "bg-yang text-on-accent" : "bg-space-3 text-ink-2 hover:text-ink",
              )}
            >
              {lbl}
            </button>
          ))}
          <button
            type="button"
            onClick={() => {
              navigator.clipboard?.writeText(text).then(() => {
                setCopied(true);
                setTimeout(() => setCopied(false), 1600);
              }).catch(() => {});
            }}
            className="ml-auto rounded-pill bg-space-3 px-2.5 py-1 text-[12px] font-semibold text-yin-ink hover:text-ink"
          >
            {copied ? "copied" : "Copy"}
          </button>
        </div>
        <pre className="mt-2 select-all whitespace-pre-wrap rounded-field border border-line bg-space-1 p-3 font-mono text-[12px] leading-relaxed text-ink-2">{text}</pre>
        <p className="mt-2 flex flex-wrap gap-3 text-[12px]">
          <button type="button" className="font-semibold text-yin-ink hover:underline" onClick={() => download("citation.bib", bundle.bibtex, "application/x-bibtex")}>Download .bib</button>
          <button type="button" className="font-semibold text-yin-ink hover:underline" onClick={() => download("citation.ris", bundle.ris, "application/x-research-info-systems")}>Download .ris</button>
          <button type="button" className="font-semibold text-yin-ink hover:underline" onClick={() => download("CITATION.cff", bundle.cff, "text/yaml")}>Download CITATION.cff</button>
        </p>
      </div>
    </section>
  );
}
