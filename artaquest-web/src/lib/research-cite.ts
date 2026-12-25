/**
 * Citation strings generated from a publication manifest.
 * Never emit a DOI, author list, or date that the manifest does not actually hold.
 */
import type { CitationManifest, ResearchPublication } from "../data/research-publications";

const bibSafe = (v: string) => v.replace(/[{}\\]/g, "").replace(/\s+/g, " ").trim();
const oneLine = (v: string) => v.replace(/[\r\n]+/g, " ").trim();

export function authorLabel(c: CitationManifest): string {
  return c.authors.length ? c.authors.join(", ") : "Authors: TBD";
}

export function dateLabel(c: CitationManifest): string {
  return c.publishedDate || "Published date: Pending";
}

/** Same member-facing short link as Research.tsx / AQ\Doi::paper_link. */
export function paperDoiLink(submissionId: number | null | undefined): string | null {
  return submissionId && submissionId > 0 ? `https://artaquest.com/d/p${submissionId}` : null;
}

export function doiLabel(c: CitationManifest): string {
  const link = paperDoiLink(c.submissionId);
  if (c.doi && link) return link.replace("https://", "");
  return "DOI: Pending registration (TBD)";
}

export function yearLabel(c: CitationManifest): string {
  if (!c.publishedDate) return "n.d.";
  const y = c.publishedDate.slice(0, 4);
  return /^\d{4}$/.test(y) ? y : "n.d.";
}

export function citeKey(c: CitationManifest): string {
  const last = (c.authors[0] || "anon").trim().split(/\s+/).pop() || "anon";
  const slug = last.toLowerCase().replace(/[^a-z0-9]/g, "") || "anon";
  return `${slug}${yearLabel(c).replace(/\./g, "")}-${c.identifier.split(":")[1] || "research"}`;
}

export function apaCitation(p: ResearchPublication): string {
  const c = p.citation;
  const short = paperDoiLink(c.submissionId);
  const doiBit = c.doi && short ? ` ${short}` : "";
  return `${authorLabel(c)} (${yearLabel(c)}). ${c.citationTitle}. ArtaQuest Research. Version ${c.version}. ${c.identifier}. ${c.publicUrl}${doiBit}`;
}

export function bibtexCitation(p: ResearchPublication): string {
  const c = p.citation;
  const lines = [
    `@misc{${citeKey(c)},`,
    `  title   = {${bibSafe(c.citationTitle)}},`,
    `  author  = {${bibSafe(c.authors.length ? c.authors.join(" and ") : "Authors TBD")}},`,
    `  year    = {${bibSafe(yearLabel(c))}},`,
    `  howpublished = {ArtaQuest Research},`,
    `  version = {${bibSafe(c.version)}},`,
    `  url     = {${bibSafe(paperDoiLink(c.submissionId) && c.doi ? paperDoiLink(c.submissionId)! : c.publicUrl)}},`,
    `  note    = {${bibSafe(c.identifierNote + " Identifier: " + c.identifier)}}`,
  ];
  if (c.doi) lines.splice(lines.length - 1, 0, `  doi     = {${bibSafe(c.doi)}},`);
  lines.push("}");
  return lines.join("\n");
}

export function risCitation(p: ResearchPublication): string {
  const c = p.citation;
  const rows = [
    "TY  - GEN",
    ...(c.authors.length ? c.authors.map((a) => `AU  - ${oneLine(a)}`) : ["AU  - Authors TBD"]),
    `TI  - ${oneLine(c.citationTitle)}`,
    `PY  - ${oneLine(yearLabel(c))}`,
    "PB  - ArtaQuest Research",
    `ET  - ${oneLine(c.version)}`,
    `UR  - ${oneLine(paperDoiLink(c.submissionId) && c.doi ? paperDoiLink(c.submissionId)! : c.publicUrl)}`,
    `N1  - ${oneLine(c.identifier + " — " + c.identifierNote)}`,
  ];
  if (c.doi) rows.push(`DO  - ${oneLine(c.doi)}`);
  rows.push("ER  - ");
  return rows.join("\n");
}

export function cffCitation(p: ResearchPublication): string {
  const c = p.citation;
  const authors = c.authors.length
    ? c.authors.map((a) => `  - name: "${a.replace(/"/g, '\\"')}"`).join("\n")
    : '  - name: "Authors TBD"';
  const lines = [
    "cff-version: 1.2.0",
    `title: "${c.citationTitle.replace(/"/g, '\\"')}"`,
    "message: If you use this work, please cite it using these metadata.",
    "authors:",
    authors,
    `version: "${c.version}"`,
    `license: ${c.license.replace(/\s+/g, "-")}`,
    `url: "${c.publicUrl}"`,
    `identifiers:`,
    `  - type: other`,
    `    value: "${c.identifier}"`,
    `    description: "${c.identifierNote}"`,
  ];
  if (c.publishedDate) lines.push(`date-released: "${c.publishedDate}"`);
  if (c.doi) {
    lines.push("  - type: doi");
    lines.push(`    value: "${c.doi}"`);
  }
  return lines.join("\n") + "\n";
}

export function citationBundle(p: ResearchPublication) {
  return {
    apa: apaCitation(p),
    bibtex: bibtexCitation(p),
    ris: risCitation(p),
    cff: cffCitation(p),
  };
}
