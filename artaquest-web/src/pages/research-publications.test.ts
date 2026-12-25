import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";
import { RESEARCH_PUBLICATIONS, parseResearchView, publicationBySlug } from "../data/research-publications.ts";
import { apaCitation, bibtexCitation, cffCitation, citeKey, doiLabel, paperDoiLink, risCitation } from "../lib/research-cite.ts";
import { lineDiff, srtToVtt } from "../lib/research-diff.ts";

const PUB = publicationBySlug("entropy-conservation-laws");

describe("research publication manifest", () => {
  it("exposes the entropy study at the public slug", () => {
    assert.ok(PUB);
    assert.equal(PUB?.title, "Entropy Conservation Laws on Social Follow Graphs");
    assert.equal(PUB?.citation.doi, null);
    assert.equal(PUB?.citation.submissionId, null);
    assert.equal(PUB?.citation.arxivId, null);
    assert.deepEqual(PUB?.citation.authors, []);
    assert.equal(PUB?.citation.publishedDate, null);
    assert.equal(PUB?.citation.pdfUrl, null);
  });

  it("keeps verified checksums and pending placeholders", () => {
    const pending = PUB!.datasets.find((d) => d.id === "bluesky-follows-jan-apr-2023");
    assert.equal(pending?.status, "pending-publication");
    assert.equal(pending?.hfUrl, undefined);
    assert.equal(pending?.commit, undefined);
    assert.equal(pending?.files[0].sha256, "7dd28877db3a0af86e1acaf301fbf998d9d2c7a8e3f3a8cb4c2189f1c6092cf0");
    assert.equal(pending?.files[0].bytes, 30213587);
    assert.equal(pending?.files[0].rows, 1077317);
    const live = PUB!.datasets.find((d) => d.id === "bluesky-follow-graph");
    assert.equal(live?.commit, "7781ebd97b5769f4bf9198096b63aca65b0597d4");
    assert.equal(PUB!.code.model.sha256, "cbc78a8d2d7e13a32b2aaecdd412f56be640a23a32db867f16be24099fdf12b6");
    assert.equal(PUB!.videos.length, 2);
    assert.equal(PUB!.videos[0].src, undefined);
    assert.equal(PUB!.videos[1].embedUrl, undefined);
  });

  it("never invents a DOI in generated citations", () => {
    assert.equal(doiLabel(PUB!.citation), "DOI: Pending registration (TBD)");
    assert.equal(paperDoiLink(PUB!.citation.submissionId), null);
    assert.equal(paperDoiLink(24), "https://artaquest.com/d/p24");
    assert.equal(citeKey(PUB!.citation), "anonnd-entropy-conservation-laws");
    assert.equal(parseResearchView("bogus"), null);
    for (const text of [apaCitation(PUB!), bibtexCitation(PUB!), risCitation(PUB!), cffCitation(PUB!)]) {
      assert.doesNotMatch(text, /10\.\d{4,}\//);
      assert.match(text, /aqres:entropy-conservation-laws:draft/);
    }
  });
});

describe("research helpers", () => {
  it("diffs edited lines", () => {
    const d = lineDiff("a\nb\n", "a\nc\n");
    assert.deepEqual(d.map((x) => x.kind), ["same", "del", "add", "same"]);
  });

  it("converts SRT timestamps to WebVTT", () => {
    const vtt = srtToVtt("1\n00:00:01,000 --> 00:00:02,000\nHello\n");
    assert.match(vtt, /^WEBVTT/);
    assert.match(vtt, /00:00:01\.000 --> 00:00:02\.000/);
  });
});

describe("public /research copy", () => {
  const files = [
    "src/pages/ResearchHub.tsx",
    "src/data/research-publications.ts",
    "src/lib/research-cite.ts",
    "src/components/research/CitePanel.tsx",
    "src/components/research/CodeView.tsx",
    "src/components/research/DataView.tsx",
    "src/components/research/VideoView.tsx",
  ];

  it("has zero Kaggle mentions and never uses the word cohort", () => {
    for (const f of files) {
      const text = readFileSync(new URL(`../../${f}`, import.meta.url), "utf8");
      assert.doesNotMatch(text, /kaggle/i, f);
      assert.doesNotMatch(text, /\bcohort\b/i, f);
    }
  });

  it("does not hardcode a DOI prefix", () => {
    const text = readFileSync(new URL("../data/research-publications.ts", import.meta.url), "utf8");
    assert.doesNotMatch(text, /10\.\d{4,}\//);
    assert.equal(RESEARCH_PUBLICATIONS.length >= 1, true);
  });
});
