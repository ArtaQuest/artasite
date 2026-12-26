/**
 * Per-publication manifest for /research.
 *
 * Every publication page (overview, code, data, presentation, cite) is driven from this
 * list. Add a new entry here to give that study its own code viewer, data explorer,
 * video player, and citation panel. Do not invent DOIs, authors, dates, sample rows,
 * or live URLs: leave those fields null until they are real.
 */

export type ArtifactStatus = "live" | "pending-publication" | "pending-review";

export type ChecksumFile = {
  name: string;
  bytes?: number;
  rows?: number;
  sha256: string;
  note?: string;
};

export type ColumnSpec = {
  name: string;
  type: string;
  description: string;
};

export type DatasetManifest = {
  id: string;
  title: string;
  status: ArtifactStatus;
  license: string;
  hfId?: string;
  hfUrl?: string;
  commit?: string;
  viewer?: { config: string; split: string };
  files: ChecksumFile[];
  schema?: ColumnSpec[];
  filterNote?: string;
  pendingNote?: string;
};

export type CodeRepoManifest = {
  id: string;
  label: string;
  status: ArtifactStatus;
  kind: "dataset" | "model";
  hfId?: string;
  revision?: string;
  hfUrl?: string;
  pendingNote?: string;
  files?: ChecksumFile[];
};

export type VideoManifest = {
  id: string;
  title: string;
  status: ArtifactStatus;
  durationSec?: number;
  width?: number;
  height?: number;
  captionsIncluded?: boolean;
  src?: string;
  embedUrl?: string;
  captionsUrl?: string;
  transcript?: string;
  downloadUrl?: string;
  pendingNote?: string;
};

export type CitationManifest = {
  /** Local ArtaQuest identifier. Not a DOI. */
  identifier: string;
  identifierNote: string;
  citationTitle: string;
  version: string;
  doi: string | null;
  /**
   * aq_submissions id once this study is in the existing journal pipeline.
   * When set and a DOI has been minted, the citation panel uses Doi::paper_link
   * (`/d/p<id>`), the same short link the rest of the site already shows.
   */
  submissionId: number | null;
  arxivId: string | null;
  publishedDate: string | null;
  authors: string[];
  license: string;
  pdfUrl: string | null;
  publicUrl: string;
};

export type ResearchPublication = {
  slug: string;
  title: string;
  summary: string;
  status: ArtifactStatus;
  citation: CitationManifest;
  datasets: DatasetManifest[];
  code: {
    status: ArtifactStatus;
    pendingNote: string;
    repos: CodeRepoManifest[];
    model: {
      revision: string;
      file: string;
      sha256: string;
      status: ArtifactStatus;
      hfUrl: string | null;
      summary: string[];
    };
    stage2: {
      status: ArtifactStatus;
      checksum: string;
      hfUrl: string | null;
      note: string;
    };
  };
  videos: VideoManifest[];
  paper: {
    status: ArtifactStatus;
    pdfUrl: string | null;
    checksum: string;
    note: string;
  };
};

export const HF_ORG_URL = "https://huggingface.co/artaquest";

export const RESEARCH_PUBLICATIONS: ResearchPublication[] = [
  {
    slug: "entropy-conservation-laws",
    title: "Entropy Conservation Laws on Social Follow Graphs",
    summary:
      "A study of conservation laws on a social follow graph. Public data, model notes, checksums, and local verification steps are listed here. Items still in review stay marked pending.",
    status: "pending-review",
    citation: {
      identifier: "aqres:entropy-conservation-laws:draft",
      identifierNote: "Local ArtaQuest identifier. This is not a DOI.",
      citationTitle: "Entropy Conservation Laws on Social Follow Graphs",
      version: "draft",
      doi: null,
      submissionId: null,
      arxivId: null,
      publishedDate: null,
      authors: [],
      license: "CC BY 4.0",
      pdfUrl: null,
      publicUrl: "https://artaquest.com/research/entropy-conservation-laws/",
    },
    datasets: [
      {
        id: "bluesky-follow-graph",
        title: "Bluesky follow graph (full crawl, November 2026)",
        status: "live",
        license: "CC BY 4.0",
        hfId: "artaquest/bluesky-follow-graph",
        hfUrl: "https://huggingface.co/datasets/artaquest/bluesky-follow-graph",
        commit: "7781ebd97b5769f4bf9198096b63aca65b0597d4",
        viewer: { config: "edges", split: "train" },
        files: [],
        schema: [
          { name: "follower_id", type: "int64", description: "Account id of the follower in the published edge table." },
          { name: "followed_id", type: "int64", description: "Account id of the followed account in the published edge table." },
          { name: "dt", type: "int64", description: "Microseconds since the previous row, in time order." },
        ],
      },
      {
        id: "bluesky-follows-jan-apr-2023",
        title: "Bluesky Follows Stream (Jan–Apr 2023)",
        status: "pending-publication",
        license: "CC BY 4.0",
        files: [
          {
            name: "head_v4.csv",
            bytes: 30213587,
            rows: 1077317,
            sha256: "7dd28877db3a0af86e1acaf301fbf998d9d2c7a8e3f3a8cb4c2189f1c6092cf0",
          },
          {
            name: "convert_dt.py",
            bytes: 5238,
            sha256: "2efda01ebf4f0c593b237c564de04beb278aa516ecf83cc50bc73889df760a93",
          },
          {
            name: "meta.json",
            bytes: 3928,
            sha256: "15264dcb0b553415f9d4d7f6b1260b01a064d92571429cdca668799198cd57d7",
            note: 'Upstream release_sha256 is recorded as "unknown". coverage_json.included is false.',
          },
        ],
        filterNote:
          "Distinct non-self follow graph for bin < -27 (2 January 2023 to 23 April 2023), iteratively pruned to in-degree and out-degree of at least 10, yielding N = 880 active accounts.",
        pendingNote:
          "Pending publication (TBD). The Hugging Face URL and commit SHA will be added after upload. No sample rows are shown until the files are public.",
      },
    ],
    code: {
      status: "pending-review",
      pendingNote:
        "Pending final review. Implementation code, Stage-2 outputs, and the paper PDF are not published yet.",
      repos: [
        {
          id: "upstream-dataset-files",
          label: "Upstream dataset files",
          status: "live",
          kind: "dataset",
          hfId: "artaquest/bluesky-follow-graph",
          revision: "7781ebd97b5769f4bf9198096b63aca65b0597d4",
          hfUrl: "https://huggingface.co/datasets/artaquest/bluesky-follow-graph",
        },
        {
          id: "study-code",
          label: "Study implementation code",
          status: "pending-review",
          kind: "model",
          pendingNote: "Pending final review. Hugging Face URL: TBD. Checksum: TBD.",
        },
      ],
      model: {
        revision: "v4_iter99",
        file: "model_body.md",
        sha256: "cbc78a8d2d7e13a32b2aaecdd412f56be640a23a32db867f16be24099fdf12b6",
        status: "pending-publication",
        hfUrl: null,
        summary: [
          "Stage-1 model specification, revision v4_iter99 (model_body.md). Accepted for this draft. Public Hugging Face link: pending publication (TBD).",
          "Physical analogy: each active account is a neutral atom with N protons of mass 1/N each (total mass 1) and N massless electrons. One electron transfers per follow edge i -> j.",
          "Net charge q_i = f_i - g_i, mass 1, and current J_i = q_i v_i. Like charges repel and opposite charges attract. Parallel currents attract (Ampère's law).",
          "The model uses potential V(X), voltage (potential difference), and account temperature T_j (global average T_bar). It obeys Maxwell's equations and the four laws of thermodynamics. The third law is labelled 3rd-law analogue (positivity only).",
        ],
      },
      stage2: {
        status: "pending-review",
        checksum: "TBD",
        hfUrl: null,
        note: "Stage-2 plan, implementation code, reproducibility verification outputs, paper PDF, and explainer videos: Pending final review. Checksum: TBD. Hugging Face URL: TBD.",
      },
    },
    videos: [
      {
        id: "stage-1-explainer",
        title: "Stage-1 explainer video",
        status: "pending-review",
        durationSec: 117,
        width: 1280,
        height: 720,
        pendingNote: "Pending final review / publication (TBD). About 117 seconds, 1280×720. No public video URL yet.",
      },
      {
        id: "presentation-talk",
        title: "Presentation talk",
        status: "pending-review",
        durationSec: 604.5,
        width: 1920,
        height: 1080,
        captionsIncluded: true,
        pendingNote:
          "Pending final review / publication (TBD). About 604.5 seconds, 1920×1080, captions included. No public video URL yet.",
      },
    ],
    paper: {
      status: "pending-review",
      pdfUrl: null,
      checksum: "TBD",
      note: "Paper PDF: Pending final review. Checksum: TBD. Hugging Face URL: TBD.",
    },
  },
];

export function publicationBySlug(slug: string): ResearchPublication | undefined {
  return RESEARCH_PUBLICATIONS.find((p) => p.slug === slug);
}

export const RESEARCH_VIEWS = ["overview", "code", "data", "presentation", "cite"] as const;
export type ResearchView = (typeof RESEARCH_VIEWS)[number];

export function parseResearchView(raw: string | undefined): ResearchView | null {
  if (!raw) return "overview";
  if ((RESEARCH_VIEWS as readonly string[]).includes(raw)) return raw as ResearchView;
  return null;
}
