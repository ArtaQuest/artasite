import { useEffect } from "react";
import { useParams } from "react-router-dom";
import { Card, PageHero, cx } from "../components/ui";
import { CitePanel } from "../components/research/CitePanel";
import { CodeView } from "../components/research/CodeView";
import { DataView } from "../components/research/DataView";
import { VideoView } from "../components/research/VideoView";
import {
  HF_ORG_URL,
  RESEARCH_PUBLICATIONS,
  parseResearchView,
  publicationBySlug,
  type ResearchPublication,
  type ResearchView,
} from "../data/research-publications";
import { localePath } from "../lib/wp";
import NotFound from "./NotFound";

const TABS: { id: ResearchView; label: string; path: string }[] = [
  { id: "overview", label: "Overview", path: "" },
  { id: "code", label: "Code", path: "/code" },
  { id: "data", label: "Data", path: "/data" },
  { id: "presentation", label: "Presentation", path: "/presentation" },
  { id: "cite", label: "Cite", path: "/cite" },
];

function StatusChip({ children }: { children: string }) {
  return (
    <span className="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[11px] font-semibold" style={{ borderColor: "#A642FF66", color: "#A642FF", background: "#A642FF14" }}>
      {children}
    </span>
  );
}

export default function ResearchHub() {
  const { slug, view } = useParams();
  useEffect(() => {
    document.title = slug ? `${publicationBySlug(slug)?.title || "Research"} – ArtaQuest` : "Research – ArtaQuest";
  }, [slug]);

  if (!slug) return <Hub />;
  const pub = publicationBySlug(slug);
  const parsed = parseResearchView(view);
  if (!pub || !parsed) return <NotFound />;
  return <PublicationPage pub={pub} view={parsed} />;
}

function Hub() {
  return (
    <div className="mx-auto max-w-5xl px-4 py-8 sm:py-10">
      <PageHero
        eyebrow="Research"
        title="Open studies"
        lede="Each publication has an overview, a code viewer, a data explorer, a presentation player, and a citation panel. Files live on Hugging Face. Items still in review stay marked pending."
      />
      <p className="mt-4 text-[13.5px] text-ink-2">
        Organisation:{" "}
        <a className="font-semibold text-yin-ink hover:underline" href={HF_ORG_URL} target="_blank" rel="noopener noreferrer">{HF_ORG_URL}</a>
      </p>
      <div className="mt-6 space-y-3">
        {RESEARCH_PUBLICATIONS.map((p) => (
          <Card key={p.slug} className="p-5">
            <div className="flex flex-wrap items-center gap-2">
              <StatusChip>{p.status === "live" ? "Published" : "Pending final review"}</StatusChip>
              <span className="text-[12px] text-ink-3">{p.citation.license}</span>
            </div>
            <h2 className="mt-2 text-[20px] font-bold leading-snug">
              <a className="hover:text-yin-ink hover:underline" href={localePath(`/research/${p.slug}/`)}>{p.title}</a>
            </h2>
            <p className="mt-1.5 text-[14px] leading-relaxed text-ink-2">{p.summary}</p>
            <p className="mt-3 flex flex-wrap gap-3 text-[13px] font-semibold text-yin-ink">
              <a className="hover:underline" href={localePath(`/research/${p.slug}/`)}>Overview</a>
              <a className="hover:underline" href={localePath(`/research/${p.slug}/code/`)}>Code</a>
              <a className="hover:underline" href={localePath(`/research/${p.slug}/data/`)}>Data</a>
              <a className="hover:underline" href={localePath(`/research/${p.slug}/presentation/`)}>Presentation</a>
              <a className="hover:underline" href={localePath(`/research/${p.slug}/cite/`)}>Cite</a>
            </p>
          </Card>
        ))}
      </div>
    </div>
  );
}

function PublicationPage({ pub, view }: { pub: ResearchPublication; view: ResearchView }) {
  const base = `/research/${pub.slug}`;
  return (
    <div className="mx-auto max-w-5xl px-4 py-8 sm:py-10">
      <p className="text-[13px]">
        <a className="font-semibold text-yin-ink hover:underline" href={localePath("/research/")}>Research</a>
      </p>
      <header className="mt-3">
        <div className="flex flex-wrap items-center gap-2">
          <StatusChip>Pending final review</StatusChip>
          <span className="text-[12px] text-ink-3">{pub.citation.license}</span>
        </div>
        <h1 className="mt-2 text-[clamp(1.7rem,4vw,2.4rem)] font-extrabold leading-tight">{pub.title}</h1>
        <p className="mt-2 text-[14px] text-ink-2">{pub.summary}</p>
        <p className="mt-2 text-[13px] text-ink-3">
          Authors: TBD · Published date: Pending · DOI: Pending registration (TBD)
        </p>
      </header>

      <nav aria-label="Publication sections" className="mt-5 flex flex-wrap gap-1.5">
        {TABS.map((t) => (
          <a
            key={t.id}
            href={localePath(`${base}${t.path}/`)}
            className={cx(
              "rounded-pill px-3 py-1.5 text-[13px] font-semibold",
              view === t.id ? "bg-yang text-on-accent" : "bg-space-3 text-ink-2 hover:text-ink",
            )}
            aria-current={view === t.id ? "page" : undefined}
          >
            {t.label}
          </a>
        ))}
      </nav>

      <div className="mt-6">
        {view === "overview" && <Overview pub={pub} />}
        {view === "code" && <CodeView pub={pub} />}
        {view === "data" && <DataView pub={pub} />}
        {view === "presentation" && <VideoView pub={pub} />}
        {view === "cite" && <CitePanel pub={pub} />}
      </div>
    </div>
  );
}

function Overview({ pub }: { pub: ResearchPublication }) {
  const live = pub.datasets.find((d) => d.status === "live");
  const pending = pub.datasets.find((d) => d.status !== "live");
  return (
    <div className="space-y-8">
      <section>
        <h2 className="text-[16px] font-bold">Hosting and reproducibility</h2>
        <p className="mt-1 text-[13.5px] leading-relaxed text-ink-2">
          Data and later code releases are hosted on Hugging Face at{" "}
          <a className="font-semibold text-yin-ink hover:underline" href={HF_ORG_URL} target="_blank" rel="noopener noreferrer">{HF_ORG_URL}</a>.
          Fetch a file, check its SHA-256 digest, then run locally.
        </p>
      </section>

      {live && (
        <section>
          <h2 className="text-[16px] font-bold">Upstream dataset</h2>
          <p className="mt-1 text-[13.5px] leading-relaxed text-ink-2">{live.title}</p>
          <p className="mt-1 text-[13.5px]">
            <a className="font-semibold text-yin-ink hover:underline" href={live.hfUrl} target="_blank" rel="noopener noreferrer">{live.hfUrl}</a>
          </p>
          <p className="mt-1 font-mono text-[12px] text-ink-3">commit {live.commit} · {live.license}</p>
        </section>
      )}

      {pending && (
        <section>
          <h2 className="text-[16px] font-bold">{pending.title}</h2>
          <p className="mt-1 text-[13.5px] leading-relaxed text-ink-2">{pending.filterNote}</p>
          <p className="mt-1 text-[13.5px] text-ink-2">{pending.pendingNote}</p>
          <div className="mt-3 overflow-x-auto rounded-card border border-line">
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
                {pending.files.map((f) => (
                  <tr key={f.name} className="border-t border-line">
                    <td className="px-3 py-2 font-mono">{f.name}</td>
                    <td className="px-3 py-2">{f.bytes?.toLocaleString() ?? "—"}</td>
                    <td className="px-3 py-2">{f.rows?.toLocaleString() ?? "—"}</td>
                    <td className="px-3 py-2 font-mono text-[11px] break-all">{f.sha256}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {pending.files.filter((f) => f.note).map((f) => (
            <p key={f.name} className="mt-2 text-[12.5px] text-ink-3">{f.name}: {f.note}</p>
          ))}
        </section>
      )}

      <section>
        <h2 className="text-[16px] font-bold">Stage-1 model</h2>
        <p className="mt-1 font-mono text-[12px] text-ink-3">
          {pub.code.model.file} · {pub.code.model.revision} · SHA-256 {pub.code.model.sha256}
        </p>
        <ul className="mt-2 list-disc space-y-1.5 pl-5 text-[13.5px] leading-relaxed text-ink-2">
          {pub.code.model.summary.map((line) => <li key={line}>{line}</li>)}
        </ul>
      </section>

      <section>
        <h2 className="text-[16px] font-bold">Stage-2, paper, and videos</h2>
        <p className="mt-1 text-[13.5px] leading-relaxed text-ink-2">{pub.code.stage2.note}</p>
        <p className="mt-1 text-[13.5px] leading-relaxed text-ink-2">{pub.paper.note}</p>
      </section>

      <section>
        <h2 className="text-[16px] font-bold">Check SHA-256 locally</h2>
        <p className="mt-1 text-[13.5px] leading-relaxed text-ink-2">
          After the filtered files are published, download them and compare the digests. Until then, these commands show the expected values for the verified local files.
        </p>
        <pre className="mt-2 overflow-x-auto rounded-field border border-line bg-space-1 p-3 font-mono text-[12px] leading-relaxed text-ink-2">{`sha256sum head_v4.csv
# 7dd28877db3a0af86e1acaf301fbf998d9d2c7a8e3f3a8cb4c2189f1c6092cf0  head_v4.csv

sha256sum convert_dt.py
# 2efda01ebf4f0c593b237c564de04beb278aa516ecf83cc50bc73889df760a93  convert_dt.py

sha256sum meta.json
# 15264dcb0b553415f9d4d7f6b1260b01a064d92571429cdca668799198cd57d7  meta.json

sha256sum model_body.md
# cbc78a8d2d7e13a32b2aaecdd412f56be640a23a32db867f16be24099fdf12b6  model_body.md`}</pre>
      </section>

      <section>
        <h2 className="text-[16px] font-bold">Reproduce</h2>
        <ol className="mt-2 list-decimal space-y-1.5 pl-5 text-[13.5px] leading-relaxed text-ink-2">
          <li>Open the live upstream dataset on Hugging Face and note commit {live?.commit}.</li>
          <li>When the filtered Jan–Apr 2023 subset is published, download head_v4.csv, convert_dt.py, and meta.json from that Hugging Face record.</li>
          <li>Run the sha256sum commands above and confirm each digest matches.</li>
          <li>When the Stage-1 model notes and later code are published, fetch those files from Hugging Face and check their checksums before running anything locally.</li>
          <li>Do not treat a pending URL or checksum as final.</li>
        </ol>
      </section>

      <CitePanel pub={pub} />
    </div>
  );
}
