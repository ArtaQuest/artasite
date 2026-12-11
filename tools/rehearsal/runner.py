#!/usr/bin/env python3
"""
10x-speed offline rehearsal runner for Artacast (Python 3.11 stdlib + aiohttp only).

Runs the full 15-minute (900 s) automated interview show against local MockCastLiveServer
and MockYouTubeServer with zero external YouTube or Gemini calls:
  - intro:       0.0 – 60.0 s
  - background:  60.0 – 210.0 s
  - studies:     210.0 – 450.0 s
  - plans:       450.0 – 675.0 s
  - Q&A handoff: 665.0 s (10 s before Q&A starts; sanitised live top-voted CastLive question)
  - qa:          675.0 – 840.0 s (165.0 s, inside [150.0, 180.0] s)
  - outro:       840.0 – 900.0 s
  - end:         900.0 s

Cast:
  - Host:  Emre Karahan (@emrekarahan), High Honor EEE
  - Guest: Selin Demirsoy (@quester), Honor IAED
  - Audience: Caner Yilmaz (@canerylmz), Duru Aksoy (@duruaksoy), Mert Ozdemir (@mertozdemir)
"""
from __future__ import annotations

import argparse
import asyncio
import json
import math
import re
import sys
import time
from dataclasses import dataclass, field
from typing import Any, Dict, List, Optional, Sequence, Tuple

import aiohttp

from tools.rehearsal.mock_castlive import MockCastLiveServer
from tools.rehearsal.mock_youtube import MockYouTubeServer

EPISODE_DURATION_S = 900.0
QA_HANDOFF_S = 665.0
DEFAULT_SPEED = 10.0

SHOW_SEGMENTS: Tuple[Tuple[str, float, float], ...] = (
    ("intro", 0.0, 60.0),
    ("background", 60.0, 210.0),
    ("studies", 210.0, 450.0),
    ("plans", 450.0, 675.0),
    ("qa", 675.0, 840.0),
    ("outro", 840.0, 900.0),
)

_SECRET_QUERY_KEY_RE = re.compile(
    r"(?:^|_)(?:token|access_token|refresh_token|api_key|apikey|secret|client_secret|password|key)$",
    re.IGNORECASE,
)
_SECRET_QUERY_VAL_RE = re.compile(r"^(?:tok-|yt-tok-|AIza[0-9A-Za-z_-]{16,})", re.IGNORECASE)


def query_param_is_secret(key: object, value: object) -> bool:
    """True for a real token/key parameter, not for substrings such as nextPageToken or secretary."""
    return bool(_SECRET_QUERY_KEY_RE.search(str(key)) or _SECRET_QUERY_VAL_RE.search(str(value)))


def _require(condition: bool, message: str) -> None:
    """Explicit runtime invariant check (preserved under python3 -O)."""
    if not condition:
        raise RuntimeError(message)


async def _require_status(resp: aiohttp.ClientResponse, expected: int, context: str) -> None:
    """Validate HTTP status code and raise RuntimeError with a bounded excerpt on mismatch."""
    if resp.status != expected:
        body = await resp.text()
        raise RuntimeError(f"{context}: expected HTTP {expected}, got {resp.status} ({body[:200]})")


class VirtualClock:
    """Scales wall-clock elapsed time by `speed` (default 10x) while keeping show timestamps in seconds."""

    def __init__(self, speed: float = DEFAULT_SPEED) -> None:
        if speed <= 0:
            raise ValueError("speed must be > 0")
        self.speed = float(speed)
        self._start_mono = time.monotonic()

    def now_s(self) -> float:
        return (time.monotonic() - self._start_mono) * self.speed

    async def sleep_until(self, target_s: float) -> None:
        while True:
            rem_show_s = float(target_s) - self.now_s()
            if rem_show_s <= 0:
                return
            await asyncio.sleep(min(rem_show_s / self.speed, 0.05))


def sanitize_cue_text(raw: str, max_len: int = 220) -> str:
    """Strip brackets, angle brackets, HTML tags, and newlines before host cue injection."""
    cleaned = re.sub(r"<[^>]*>", "", str(raw or ""))
    cleaned = re.sub(r"[\[\]<>`\r\n\x00\t]", " ", cleaned)
    cleaned = re.sub(r"\s{2,}", " ", cleaned).strip()
    return cleaned[:max_len]


# ── Merit-Based Question Scoring (Zero Author Hardcoding) ────────────────────────────────────
STOPWORDS = {
    "about", "after", "before", "being", "between", "could", "during", "first", "from",
    "have", "into", "just", "like", "more", "most", "really", "should", "some", "that",
    "their", "there", "these", "they", "this", "through", "what", "when", "where", "which",
    "while", "with", "would", "your", "selin", "emre", "bilkent", "artacast",
}


def _content_tokens(text: str) -> set[str]:
    words = re.findall(r"[a-zA-Z]{4,}", text.lower())
    return {w for w in words if w not in STOPWORDS}


def score_question_merit(
    question_text: str,
    transcript_history: Sequence[Dict[str, Any]],
    voter_keywords: Sequence[str] = (),
) -> float:
    """
    Pure content-based rubric scorer (1.0 .. 5.0):
      1. Transcript grounding: overlap with concrete terms spoken by Selin in the live interview.
      2. Multi-theme synthesis: connects both coursework/studies AND post-graduation/practice ideas.
      3. Read-aloud clarity: concise 80..210 char length ending with a single question mark.
      4. Mild voter interest alignment (up to +0.25) without ever inspecting author handle/name.
    """
    q = str(question_text or "").strip()
    if not q:
        return 1.0

    guest_tokens: set[str] = set()
    for turn in transcript_history:
        if turn.get("speaker") == "guest":
            guest_tokens |= _content_tokens(str(turn.get("text") or ""))

    q_tokens = _content_tokens(q)
    overlap = len(q_tokens & guest_tokens)
    grounding_pts = min(1.8, overlap * 0.36)

    studies_terms = {
        "studio", "iaed", "design", "courses", "building", "physics",
        "technical", "drafting", "statics", "critique", "modeling",
    }
    plans_terms = {
        "graduation", "graduate", "practice", "portfolio", "work", "master",
        "career", "deadlines", "adaptive", "reuse", "acoustic",
    }
    has_studies = bool(q_tokens & studies_terms)
    has_plans = bool(q_tokens & plans_terms)
    synthesis_pts = 1.15 if (has_studies and has_plans) else (0.55 if (has_studies or has_plans) else 0.1)

    length_ok = 80 <= len(q) <= 210
    ends_q = q.endswith("?") and q.count("?") == 1
    clarity_pts = (0.55 if length_ok else 0.20) + (0.30 if ends_q else 0.0)

    voter_tokens = {w.lower() for w in voter_keywords}
    affinity_pts = min(0.25, len(q_tokens & voter_tokens) * 0.12)

    score = 1.0 + grounding_pts + synthesis_pts + clarity_pts + affinity_pts
    return round(min(5.0, max(1.0, score)), 3)


# ── Stub Dialogue Script (~2,220 words across 900 s: ~148 WPM mean, 29-39 WPM 10s-bin SD) ──────
@dataclass(frozen=True)
class DialogueTurn:
    segment: str
    speaker: str  # "host" | "guest"
    start_s: float
    end_s: float
    text: str


DEFAULT_DIALOGUE: Tuple[DialogueTurn, ...] = (
    # 1. Intro (0.0 – 60.0 s)
    DialogueTurn(
        "intro", "host", 1.5, 19.0,
        "Welcome back to ArtaCast on artaquest dot com. I am Emre Karahan from Bilkent Electrical and Electronics Engineering, "
        "and today I am thrilled to welcome Selin Demirsoy, an Honor student in Bilkent Interior Architecture and Environmental Design. "
        "Selin, welcome to the show."
    ),
    DialogueTurn(
        "intro", "guest", 21.5, 58.5,
        "Thank you so much Emre, it is genuinely wonderful to be here on ArtaCast today. I have been looking forward to sharing what daily life "
        "actually feels like inside the Bilkent IAED design studios, how I balance demanding model-making and jury critiques with rigorous technical "
        "courses, and what I am planning after graduation. Fifteen minutes goes by quickly when you start talking about studio projects, campus "
        "routines, and career tradeoffs, so I am excited to dive right in with you and everyone from Bilkent tuning in live across ArtaQuest and YouTube."
    ),
    # 2. Background (60.0 – 210.0 s)
    DialogueTurn(
        "background", "host", 61.0, 79.0,
        "Let us start at the beginning before Bilkent. Tell our listeners where and when you were born, "
        "what your family household felt like growing up, and how those early roots first pulled you toward interior architecture. Those early rooms still shape how you hear a space."
    ),
    DialogueTurn(
        "background", "guest", 81.5, 143.5,
        "I was born on May fourteenth, two thousand four, in Izmir, right along the Aegean coast, and growing up there shaped how I notice light, "
        "sea breeze, and neighborhood gathering spaces. My mother taught high school literature and filled every bookshelf in our apartment with novels, "
        "essays, and poetry, so at dinner we always talked about how rooms hold human stories, quiet rituals, and memory. Meanwhile, my father ran a small "
        "woodworking and custom furniture workshop just ten minutes from our house. Whenever school let out early, I would sit on a stack of cedar planks "
        "watching him measure joinery tolerances, plane walnut edges, and test how natural oil finishes catch late afternoon sunlight. Even as a kid, "
        "I loved sketching room layouts on the backs of scrap blueprints and building miniature interiors out of basswood offcuts and cardboard. "
        "My younger brother preferred taking apart old radios on the kitchen table, while I was endlessly rearranging furniture and testing how warm "
        "lamps changed the mood of our living room. By the time high school ended, choosing Interior Architecture and Environmental Design at Bilkent felt completely natural. I kept a small notebook of window proportions, stair widths, and how afternoon light landed on the walnut table, and those notes are still the first things I look for when I walk into a room."
    ),
    DialogueTurn(
        "background", "host", 146.0, 162.0,
        "That blend of literature and hands-on woodworking is memorable. How did your family react when you packed up for Ankara to start at Bilkent, "
        "and what surprised you most during your first weeks on campus, before classes really began?"
    ),
    DialogueTurn(
        "background", "guest", 164.5, 207.5,
        "They were behind me from the very first day, even though moving from sunny Izmir to crisp Ankara winters took real adjustment. "
        "Before I left home, my father built me a custom portable drafting board and packed a small set of precision calipers in my suitcase, "
        "while my mother slipped a linen notebook inside with a quote about observing people carefully before drawing walls. What surprised me most "
        "at Bilkent was how collaborative the upper-year studio culture felt right away. Walking past the faculty pin-up boards at eight in the evening "
        "and seeing students openly debating section drawings, daylight angles, and acoustic baffles made me realize I had found my exact community on campus."
    ),
    # 3. Studies (210.0 – 450.0 s)
    DialogueTurn(
        "studies", "host", 210.0, 228.0,
        "Now that you are deep into Bilkent IAED with Honor standing, let us talk about your coursework. "
        "Which studio or theory courses have you enjoyed most so far, and which classes did you enjoy least or find toughest in those early semesters?"
    ),
    DialogueTurn(
        "studies", "guest", 230.5, 295.5,
        "My absolute favorite courses have been Interior Design Studio Three and Materiality and Acoustic Design. In Interior Design Studio Three, "
        "we took an existing historic courtyard structure and redesigned it into a community reading and exhibition hub, working from physical massing "
        "models all the way to full daylighting simulations and circulation paths. What made it unforgettable was the live jury critique process, where "
        "professors and visiting architects challenged every spatial transition, threshold height, and material joint until the concept felt genuinely lived-in. "
        "Materiality and Acoustic Design was my second favorite because we ran hands-on reverberation and sound-absorption tests using perforated timber "
        "panels, lime plaster, felt baffles, and recycled stone composites, seeing directly how acoustic comfort transforms whether a room feels anxious or calm. "
        "On the flip side, the courses I enjoyed least early on were Technical Drafting and Structural Statics. Spending hours on hand-inked line weights, "
        "orthographic projection tolerances, and bending-moment diagrams felt rigid and repetitive when I just wanted to sculpt spaces. Looking back now, "
        "though, those exact courses gave me the structural vocabulary to defend bold cantilevers and custom acoustic ceilings without getting flagged during engineering review."
    ),
    DialogueTurn(
        "studies", "host", 298.0, 316.0,
        "That tension between open-ended studio creativity and strict structural statics resonates deeply in electrical engineering too. "
        "When studio jury week collides with problem sets and exams, what concrete weekly routines keep your Honor GPA steady without burning out during jury weeks?"
    ),
    DialogueTurn(
        "studies", "guest", 318.5, 374.5,
        "Time-blocking my week around studio critique milestones completely changed my university routine. During my first semester, I made the classic "
        "mistake of staying up all night before pin-up day and then sleeping through morning lectures, which hurt both my studio presentations and my theory "
        "exam scores. Starting in second year, I began treating physical model building and CAD drafting like daytime engineering shifts from nine to six. "
        "Every Sunday evening I break each studio brief into two-day checkpoints, reserve two quiet library mornings strictly for Structural Statics and "
        "environmental control problem sets, and keep a pocket sketchbook of lighting and joinery precedents. I also form a small three-person peer critique "
        "group every Wednesday afternoon so we catch weak circulation diagrams and unclear section details two days before the professors ever see them. "
        "Having that predictable rhythm protects seven hours of sleep even during final review weeks and kept my Honor standing consistent across every semester at Bilkent."
    ),
    DialogueTurn(
        "studies", "host", 377.0, 393.0,
        "A Wednesday peer critique group before Friday faculty reviews is smart. How do you document those physical models and acoustic prototypes "
        "so your portfolio actually communicates the engineering behind the aesthetics to a reviewer?"
    ),
    DialogueTurn(
        "studies", "guest", 395.5, 447.5,
        "I photograph every physical model inside a simple black-foam light box at three sun angles so reviewers immediately see how natural daylight "
        "enters the section, and I pair each photograph with a clean one-page technical diagram showing acoustic decay times, wall assembly layers, "
        "and material reuse ratios. Instead of dumping thirty raw renderings onto a spread, I tell a clear story from site problem to measurable human comfort. "
        "That habit has already helped me during summer studio internships because principals can verify in ten seconds that a space is both expressive and buildable. "
        "Even when a prototype fails an acoustic test on the first try, keeping that failure log right beside the revised joint detail proves you iterate "
        "like a disciplined designer rather than guessing, which always sparks the best conversations during portfolio interviews."
    ),
    # 4. Plans after graduation (450.0 – 675.0 s)
    DialogueTurn(
        "plans", "host", 450.0, 468.0,
        "Looking ahead past your final year at Bilkent, what are your concrete plans after graduation? "
        "Are you aiming straight for architectural studio practice, graduate research, or a deliberate sequence of both over the next few years after you graduate?"
    ),
    DialogueTurn(
        "plans", "guest", 470.5, 524.5,
        "I want a deliberate sequence of hands-on practice first and graduate research second. Right after graduation, my plan is to spend two full years "
        "working at a human-centered interior architecture studio in Istanbul or Milan that specializes in adaptive reuse and acoustic-friendly public "
        "spaces like libraries, neighborhood cultural centers, and university learning commons. Being on real construction sites, negotiating material budgets "
        "with local fabricators, and seeing how communities actually inhabit renovated heritage buildings will ground my judgment in ways no studio brief alone "
        "can match. Once I have two years of field experience under my belt, I plan to apply for a master's degree in sustainable interior environments, "
        "focusing on low-carbon local timber and mineral finishes alongside passive daylighting retrofits for older institutional buildings. Long term, "
        "I hope to co-lead an interdisciplinary practice where interior architects, acoustic engineers, and sustainability specialists collaborate from day one "
        "rather than treating comfort and embodied carbon as late afterthoughts."
    ),
    DialogueTurn(
        "plans", "host", 527.0, 545.0,
        "Adaptive reuse and passive daylighting retrofits for older campus buildings is a compelling mission. "
        "Before we open our live audience Q&A in a couple of minutes, what honest advice would you give incoming Bilkent first-years before their first jury?"
    ),
    DialogueTurn(
        "plans", "guest", 547.5, 595.5,
        "My honest advice to incoming first-years is never to build a mental wall between your creative courses and your technical ones. "
        "Every structural rule, material tolerance, or acoustic equation you master in first and second year becomes a genuine creative instrument later "
        "when you want to propose something ambitious. Second, ask specific questions during studio critiques instead of quietly guessing what a professor meant, "
        "and walk across campus to talk with students in engineering, computer science, or economics. Some of my sharpest project ideas came from casual "
        "conversations over tea with friends outside my own department who looked at spatial problems from a completely fresh angle. Finally, protect your sleep "
        "and keep a small physical notebook where you sketch real rooms you visit every week, because those quiet observations compound faster than any software shortcut."
    ),
    DialogueTurn(
        "plans", "host", 598.0, 620.0,
        "Walking across campus to talk with peers in other departments is advice every Bilkent student should take seriously. "
        "We are seeing great comments and questions coming in from the live room right now, so let us wrap up our plans segment with one quick reflection on what keeps you motivated during tough weeks of studio and exams."
    ),
    DialogueTurn(
        "plans", "guest", 622.5, 650.5,
        "Whenever a studio week feels overwhelming, I remind myself why I started: real people are going to study, read, rest, or collaborate inside the "
        "spaces we design. Seeing a finished prototype actually lower background noise in a crowded hallway or bring warm afternoon light onto a library table "
        "makes every calculation worth it, and having encouraging classmates at Bilkent turns hard weeks into shared momentum."
    ),
    DialogueTurn(
        "plans", "host", 653.0, 664.0,
        "That human-centered focus comes through in everything you build. We are tallying the final audience votes in CastLive right now before opening live Q&A for the audience."
    ),
    # 5. Audience Q&A (675.0 – 840.0 s = 165.0 s, inside [150.0, 180.0] s; handoff at 665.0 s)
    DialogueTurn(
        "qa", "host", 676.0, 704.0,
        "We are right on time for our live audience Q&A from ArtaQuest, and thank you to everyone commenting and voting in both CastLive and YouTube chat. "
        "Our top-voted question comes from {top_author_name}, @{top_author_handle}, who asks: {top_question_text} Selin, how do you approach that balance in your own studio work when the week gets crowded?"
    ),
    DialogueTurn(
        "qa", "guest", 706.5, 766.5,
        "Thank you {top_author_name}, that is a really thoughtful question and it goes right to the heart of how I work. In my studio process, "
        "I never treat technical constraints as something you bolt onto a pretty sketch at the very end. Instead, I start every project by mapping the "
        "non-negotiable engineering and environmental boundaries first—structural column spans, acoustic reverberation targets, ventilation clearances, "
        "and daylight angles across winter and summer solstices. Once those boundaries are clearly drawn on the base sheet, creative freedom actually increases "
        "because every spatial move and material joint has a clear functional reason behind it. For example, when a structural beam limits ceiling height "
        "in a reading room, you can turn that drop into an acoustic timber baffle that absorbs speech noise and guides warm indirect light across the desks. "
        "That is the exact workflow I am showcasing in my graduation portfolio for adaptive reuse studios, proving that rigorous statics and expressive "
        "human-centered spaces reinforce each other rather than competing."
    ),
    DialogueTurn(
        "qa", "host", 769.0, 793.0,
        "Turning a low structural beam into a warm acoustic baffle is a great concrete example for both IAED and engineering students listening live. "
        "We also saw strong follow-up questions from Duru Aksoy and Mert Ozdemir on jury checkpoints and studio timelines—in one quick sentence, what should listeners take away from our Q&A today before we close?"
    ),
    DialogueTurn(
        "qa", "guest", 795.5, 813.5,
        "If you treat every technical constraint as a creative partner and stay consistent with small weekly checkpoints, you can do ambitious design work "
        "without sacrificing your health or your Honor standing. Thank you again to @{top_author_handle}, Duru, and Mert for such thoughtful questions in the room."
    ),
    DialogueTurn(
        "qa", "host", 816.0, 838.0,
        "That wraps up our live audience Q&A segment right on schedule. Thank you again to everyone in the ArtaQuest audience room and YouTube Live Chat "
        "for shaping today's conversation with such sharp questions, thoughtful comments, and live votes before we head into our closing minute together."
    ),
    # 6. Outro (840.0 – 900.0 s)
    DialogueTurn(
        "outro", "host", 840.5, 864.5,
        "We are coming right up on the fifteen-minute mark here on ArtaCast. Selin Demirsoy, thank you so much for sharing your Izmir upbringing, "
        "your Bilkent IAED studio stories, your Honor study habits, and your vision for sustainable adaptive reuse after graduation. "
        "It has been an inspiring and grounded conversation for students across every department on campus."
    ),
    DialogueTurn(
        "outro", "guest", 867.0, 896.0,
        "Thank you so much Emre for such a warm and thoughtful conversation, and thank you to everyone at Bilkent University and across ArtaQuest "
        "who tuned in live today. If any first-year IAED students are listening, come say hello in the studio hallways anytime. I cannot wait to listen "
        "back to the finished episode and keep building spaces that bring people together. Wishing everyone a great rest of the semester."
    ),
)


# ── Stub Audience Agents ───────────────────────────────────────────────────────────────────────
@dataclass
class StubAudienceAgent:
    handle: str
    display_name: str
    cast_token: str
    yt_token: str
    comment_schedule: Tuple[Tuple[str, float, str], ...]  # (segment, ts_s, text)
    question_segment: str
    question_ts_s: float
    question_text: str
    vote_ts_s: float
    focus_keywords: Tuple[str, ...]
    max_peer_votes: int = 1
    posted_comments: List[Dict[str, Any]] = field(default_factory=list)
    posted_question_id: str = ""
    voted_for_id: str = ""


def default_audience_agents() -> List[StubAudienceAgent]:
    return [
        StubAudienceAgent(
            handle="canerylmz",
            display_name="Caner Yilmaz",
            cast_token="tok-aud-caner",
            yt_token="yt-tok-caner",
            comment_schedule=(
                ("background", 155.0, "Growing up around a woodworking shop in Izmir explains that tactile eye for materials."),
                ("plans", 545.0, "Adaptive reuse for older campus buildings is such a practical direction after graduation."),
            ),
            question_segment="studies",
            question_ts_s=330.0,
            question_text=(
                "How do you bridge the creative freedom of Interior Design Studio with strict Structural Statics "
                "and acoustic constraints when preparing your portfolio for studio practice after graduation?"
            ),
            vote_ts_s=595.0,
            focus_keywords=("studio", "constraints", "portfolio", "graduation", "practice"),
        ),
        StubAudienceAgent(
            handle="duruaksoy",
            display_name="Duru Aksoy",
            cast_token="tok-aud-duru",
            yt_token="yt-tok-duru",
            comment_schedule=(
                ("intro", 38.0, "Excited to hear an IAED perspective on balancing studio juries with Honor standing."),
                ("studies", 295.0, "Materiality and Acoustic Design really changes how you notice quiet spaces on campus."),
            ),
            question_segment="studies",
            question_ts_s=410.0,
            question_text=(
                "Which weekly checkpoint habit helped you most when Interior Design Studio critiques overlapped "
                "with Technical Drafting deadlines?"
            ),
            vote_ts_s=460.0,
            focus_keywords=("studio", "critiques", "materiality", "acoustic", "graduation"),
        ),
        StubAudienceAgent(
            handle="mertozdemir",
            display_name="Mert Ozdemir",
            cast_token="tok-aud-mert",
            yt_token="yt-tok-mert",
            comment_schedule=(
                ("background", 120.0, "Literature plus hands-on furniture craft at home is a strong foundation for design."),
                ("outro", 862.0, "Great fifteen-minute breakdown of Bilkent IAED studio life and post-grad plans."),
            ),
            question_segment="plans",
            question_ts_s=530.0,
            question_text=(
                "Between working two years at an architectural studio in Istanbul or Milan and starting a master's, "
                "what shaped your timeline after graduation?"
            ),
            vote_ts_s=580.0,
            focus_keywords=("graduation", "portfolio", "studio", "constraints", "adaptive"),
        ),
    ]


# ── Pace & Turn-Switch Telemetry Calculator ────────────────────────────────────────────────────
def compute_pace_and_switches(
    turns: Sequence[DialogueTurn],
    total_duration_s: float = EPISODE_DURATION_S,
) -> Dict[str, Any]:
    """Compute 10-second bin WPM mean/SD, per-turn WPMs, and real inter-turn silence switches."""
    n_bins = int(math.ceil(total_duration_s / 10.0))
    bin_words = [0] * n_bins
    total_words = 0
    turn_wpms: List[float] = []

    for t in turns:
        words = [w for w in t.text.split() if w.strip()]
        if not words:
            continue
        span = max(0.2, t.end_s - t.start_s)
        n_w = len(words)
        total_words += n_w
        turn_wpms.append(round((n_w / span) * 60.0, 1))
        for i in range(n_w):
            frac = (i + 0.5) / n_w
            w_ts = t.start_s + frac * span
            b_idx = min(n_bins - 1, max(0, int(w_ts // 10.0)))
            bin_words[b_idx] += 1

    wpms = [c * 6.0 for c in bin_words]
    mean_wpm = sum(wpms) / len(wpms) if wpms else 0.0
    sd_wpm = (
        math.sqrt(sum((x - mean_wpm) ** 2 for x in wpms) / (len(wpms) - 1))
        if len(wpms) > 1
        else 0.0
    )

    switches = []
    for prev_t, next_t in zip(turns, turns[1:]):
        if prev_t.speaker != next_t.speaker:
            sil = round(max(0.0, next_t.start_s - prev_t.end_s), 2)
            switches.append({
                "from": prev_t.speaker,
                "to": next_t.speaker,
                "at_s": round(next_t.start_s, 2),
                "silence_s": sil,
            })

    return {
        "bins": n_bins,
        "total_words": total_words,
        "mean_wpm": round(mean_wpm, 1),
        "sd_wpm": round(sd_wpm, 1),
        "min_turn_wpm": min(turn_wpms) if turn_wpms else 0.0,
        "max_turn_wpm": max(turn_wpms) if turn_wpms else 0.0,
        "turn_switches": switches,
    }


# ── Rehearsal Runner ───────────────────────────────────────────────────────────────────────────
async def run_rehearsal(
    speed: float = DEFAULT_SPEED,
    cast_base_url: Optional[str] = None,
    yt_base_url: Optional[str] = None,
    room_id: str = "artacast-rehearsal-15m",
    agents: Optional[List[StubAudienceAgent]] = None,
    dialogue: Sequence[DialogueTurn] = DEFAULT_DIALOGUE,
) -> Dict[str, Any]:
    """
    Execute the complete 900-second show rehearsal at `speed` (default 10x) against local
    MockCastLiveServer and MockYouTubeServer (unless external URLs are passed).
    """
    own_cast: Optional[MockCastLiveServer] = None
    own_yt: Optional[MockYouTubeServer] = None

    if not cast_base_url:
        own_cast = MockCastLiveServer()
        cast_base_url = await own_cast.start()
    if not yt_base_url:
        own_yt = MockYouTubeServer()
        yt_base_url = await own_yt.start()

    cast_api = f"{cast_base_url.rstrip('/')}/aquest/v1/cast"
    yt_api = f"{yt_base_url.rstrip('/')}/youtube/v3"
    aud_agents = agents if agents is not None else default_audience_agents()

    host_cast_hdrs = {"Authorization": "Bearer tok-host-emre", "Content-Type": "application/json"}
    host_yt_hdrs = {"Authorization": "Bearer yt-tok-host", "Content-Type": "application/json"}

    clock = VirtualClock(speed=speed)
    timeline_events: List[Dict[str, Any]] = []
    segment_windows: Dict[str, Dict[str, float]] = {}
    transcript_history: List[Dict[str, Any]] = []
    dual_chat_deliveries: List[Dict[str, Any]] = []
    executed_turns: List[DialogueTurn] = []

    try:
        async with aiohttp.ClientSession() as session:
            # 1. Provision unlisted YouTube stream + broadcast + bind + transition to live
            async with session.post(
                f"{yt_api}/liveStreams?part=snippet,cdn,contentDetails",
                headers=host_yt_hdrs,
                json={"snippet": {"title": f"stream-{room_id}"}},
            ) as r_st:
                await _require_status(r_st, 200, "liveStreams.insert")
                stream_obj = await r_st.json()
                stream_id = stream_obj["id"]

            async with session.post(
                f"{yt_api}/liveBroadcasts?part=snippet,status,contentDetails",
                headers=host_yt_hdrs,
                json={
                    "snippet": {"title": "ArtaCast · Selin Demirsoy (Rehearsal)", "scheduledStartTime": "2026-12-11T09:00:00Z"},
                    "status": {"privacyStatus": "unlisted", "selfDeclaredMadeForKids": False},
                    "contentDetails": {"enableAutoStart": True, "enableAutoStop": True},
                },
            ) as r_bc:
                await _require_status(r_bc, 200, "liveBroadcasts.insert")
                bcast_obj = await r_bc.json()
                broadcast_id = bcast_obj["id"]
                live_chat_id = bcast_obj["snippet"]["liveChatId"]

            async with session.post(
                f"{yt_api}/liveBroadcasts/bind?part=id,contentDetails&id={broadcast_id}&streamId={stream_id}",
                headers=host_yt_hdrs,
            ) as r_bind:
                await _require_status(r_bind, 200, "liveBroadcasts.bind")

            async with session.post(
                f"{yt_api}/liveBroadcasts/transition?part=id,status&id={broadcast_id}&broadcastStatus=live",
                headers=host_yt_hdrs,
            ) as r_live:
                await _require_status(r_live, 200, "liveBroadcasts.transition(live)")

            # Initialize CastLive room state
            async with session.post(
                f"{cast_api}/rooms/{room_id}/state",
                headers=host_cast_hdrs,
                json={
                    "episode_id": f"ep-{room_id}",
                    "status": "live",
                    "current_segment": "intro",
                    "elapsed_s": 0.0,
                    "yt_broadcast_id": broadcast_id,
                    "yt_live_chat_id": live_chat_id,
                },
            ) as r_init:
                await _require_status(r_init, 200, "cast.state(init)")

            # Build scheduled action list sorted by show timestamp
            actions: List[Tuple[float, int, str, Any]] = []
            for idx, (seg_name, seg_start, seg_end) in enumerate(SHOW_SEGMENTS):
                actions.append((seg_start, idx * 10, "segment_start", (seg_name, seg_end)))
                actions.append((seg_end, 900 + idx, "segment_end", seg_name))

            for idx, turn in enumerate(dialogue):
                actions.append((turn.start_s, 100 + idx, "dialogue_turn", turn))

            for a_idx, ag in enumerate(aud_agents):
                for c_idx, (c_seg, c_ts, c_txt) in enumerate(ag.comment_schedule):
                    actions.append((c_ts, 300 + a_idx * 10 + c_idx, "audience_comment", (ag, c_seg, c_txt)))
                actions.append((ag.question_ts_s, 400 + a_idx, "audience_question", ag))
                actions.append((ag.vote_ts_s, 500 + a_idx, "audience_vote", ag))

            actions.append((QA_HANDOFF_S, 600, "qa_handoff", None))
            actions.append((EPISODE_DURATION_S, 999, "show_complete", None))

            actions.sort(key=lambda item: (item[0], item[1]))

            handoff_payload: Optional[Dict[str, Any]] = None
            top_qa_question: Optional[Dict[str, Any]] = None

            for sched_s, _prio, kind, payload in actions:
                await clock.sleep_until(sched_s)
                actual_s = round(clock.now_s(), 2)

                if kind == "segment_start":
                    seg_name, _seg_end = payload
                    segment_windows[seg_name] = {"start_s": sched_s, "actual_start_s": actual_s}
                    timeline_events.append({"type": "segment_start", "segment": seg_name, "ts_s": sched_s})
                    async with session.post(
                        f"{cast_api}/rooms/{room_id}/state",
                        headers=host_cast_hdrs,
                        json={"current_segment": seg_name, "elapsed_s": sched_s},
                    ) as r_seg:
                        await _require_status(r_seg, 200, f"cast.state({seg_name})")

                elif kind == "segment_end":
                    seg_name = payload
                    segment_windows[seg_name]["end_s"] = sched_s
                    segment_windows[seg_name]["actual_end_s"] = actual_s
                    segment_windows[seg_name]["duration_s"] = round(sched_s - segment_windows[seg_name]["start_s"], 2)
                    timeline_events.append({"type": "segment_end", "segment": seg_name, "ts_s": sched_s})

                elif kind == "dialogue_turn":
                    turn = payload
                    spoken_text = turn.text
                    if turn.segment == "qa" and "{top_question_text}" in spoken_text:
                        if top_qa_question is None:
                            raise RuntimeError("Q&A handoff must complete before host reads top question")
                        spoken_text = spoken_text.format(
                            top_author_name=sanitize_cue_text(top_qa_question["author_name"], 48),
                            top_author_handle=re.sub(r"[^A-Za-z0-9_]", "", top_qa_question["author_handle"]),
                            top_question_text=sanitize_cue_text(top_qa_question["question"], 220),
                        )
                    elif turn.segment == "qa" and "{top_author_name}" in spoken_text:
                        if top_qa_question is None:
                            raise RuntimeError("Q&A handoff must complete before host credits top asker")
                        spoken_text = spoken_text.format(
                            top_author_name=sanitize_cue_text(top_qa_question["author_name"], 48),
                            top_author_handle=re.sub(r"[^A-Za-z0-9_]", "", top_qa_question["author_handle"]),
                        )
                    elif turn.segment == "qa" and "{top_author_handle}" in spoken_text:
                        if top_qa_question is None:
                            raise RuntimeError("Q&A handoff must complete before host credits top asker handle")
                        spoken_text = spoken_text.format(
                            top_author_handle=re.sub(r"[^A-Za-z0-9_]", "", top_qa_question["author_handle"]),
                        )

                    realized = DialogueTurn(
                        segment=turn.segment,
                        speaker=turn.speaker,
                        start_s=turn.start_s,
                        end_s=turn.end_s,
                        text=spoken_text,
                    )
                    executed_turns.append(realized)
                    transcript_history.append({
                        "segment": turn.segment,
                        "speaker": turn.speaker,
                        "start_s": turn.start_s,
                        "end_s": turn.end_s,
                        "text": spoken_text,
                    })

                elif kind == "audience_comment":
                    ag, c_seg, c_txt = payload
                    cast_hdr = {"Authorization": f"Bearer {ag.cast_token}", "Content-Type": "application/json"}
                    yt_hdr = {"Authorization": f"Bearer {ag.yt_token}", "Content-Type": "application/json"}

                    async with session.post(
                        f"{cast_api}/rooms/{room_id}/chat",
                        headers=cast_hdr,
                        json={"text": c_txt, "ts_s": sched_s},
                    ) as r_cc:
                        await _require_status(r_cc, 200, f"cast.chat({ag.handle})")
                        cc_json = await r_cc.json()

                    async with session.post(
                        f"{yt_api}/liveChat/messages?part=snippet",
                        headers=yt_hdr,
                        json={
                            "snippet": {
                                "liveChatId": live_chat_id,
                                "type": "textMessageEvent",
                                "textMessageDetails": {"messageText": c_txt},
                            }
                        },
                    ) as r_yc:
                        await _require_status(r_yc, 200, f"youtube.liveChat.insert({ag.handle})")
                        yc_json = await r_yc.json()

                    entry = {
                        "handle": ag.handle,
                        "segment": c_seg,
                        "ts_s": sched_s,
                        "text": c_txt,
                        "cast_msg_id": cc_json["id"],
                        "yt_msg_id": yc_json["id"],
                    }
                    ag.posted_comments.append(entry)
                    dual_chat_deliveries.append(entry)

                elif kind == "audience_question":
                    ag = payload
                    cast_hdr = {"Authorization": f"Bearer {ag.cast_token}", "Content-Type": "application/json"}
                    async with session.post(
                        f"{cast_api}/rooms/{room_id}/questions",
                        headers=cast_hdr,
                        json={"question": ag.question_text, "ts_s": sched_s},
                    ) as r_q:
                        await _require_status(r_q, 200, f"cast.questions.insert({ag.handle})")
                        q_json = await r_q.json()
                        ag.posted_question_id = q_json["id"]

                elif kind == "audience_vote":
                    ag = payload
                    if ag.voted_for_id:
                        continue
                    cast_hdr = {"Authorization": f"Bearer {ag.cast_token}", "Content-Type": "application/json"}
                    async with session.get(
                        f"{cast_api}/rooms/{room_id}/questions?sort=votes_desc",
                        headers=cast_hdr,
                    ) as r_list:
                        await _require_status(r_list, 200, f"cast.questions.list({ag.handle})")
                        q_data = await r_list.json()

                    candidates = [
                        q
                        for q in q_data.get("questions", [])
                        if q["author_handle"] != ag.handle and (sched_s - float(q["posted_at_s"])) >= 15.0
                    ]
                    if not candidates:
                        candidates = [q for q in q_data.get("questions", []) if q["author_handle"] != ag.handle]

                    if candidates:
                        scored = sorted(
                            candidates,
                            key=lambda q: (
                                score_question_merit(q["question"], transcript_history, ag.focus_keywords),
                                -float(q["posted_at_s"]),
                            ),
                            reverse=True,
                        )
                        best = scored[0]
                        async with session.post(
                            f"{cast_api}/rooms/{room_id}/questions/{best['id']}/vote",
                            headers=cast_hdr,
                            json={"id": best["id"]},
                        ) as r_v:
                            await _require_status(r_v, 200, f"cast.questions.vote({ag.handle})")
                            ag.voted_for_id = best["id"]

                elif kind == "qa_handoff":
                    async with session.get(
                        f"{cast_api}/rooms/{room_id}/questions?sort=votes_desc",
                        headers=host_cast_hdrs,
                    ) as r_top:
                        await _require_status(r_top, 200, "cast.questions.list(handoff)")
                        top_data = await r_top.json()
                    ranked_qs = top_data.get("questions") or []
                    if not ranked_qs:
                        raise RuntimeError("Expected at least one audience question before Q&A handoff")
                    top_qa_question = ranked_qs[0]
                    sanitized_q = sanitize_cue_text(top_qa_question["question"], 220)
                    cue_text = (
                        f"[QA_TRIGGER: 675s — Top-voted question from {sanitize_cue_text(top_qa_question['author_name'], 48)} "
                        f"(@{top_qa_question['author_handle']}): <viewer_question>{sanitized_q}</viewer_question>]"
                    )
                    async with session.post(
                        f"{cast_api}/rooms/{room_id}/enqueue",
                        headers=host_cast_hdrs,
                        json={
                            "action": "qa_handoff",
                            "question_id": top_qa_question["id"],
                            "cue_text": cue_text,
                            "segment": "plans",
                            "ts_s": sched_s,
                        },
                    ) as r_eq:
                        await _require_status(r_eq, 200, "cast.enqueue(qa_handoff)")
                        handoff_payload = {
                            "ts_s": sched_s,
                            "actual_ts_s": actual_s,
                            "top_question": top_qa_question,
                            "cue_text": cue_text,
                        }
                    async with session.post(
                        f"{cast_api}/rooms/{room_id}/enqueue",
                        headers=host_cast_hdrs,
                        json={
                            "action": "ask_now",
                            "question_id": top_qa_question["id"],
                            "cue_text": cue_text,
                            "segment": "qa",
                            "ts_s": 675.0,
                        },
                    ) as r_ask:
                        await _require_status(r_ask, 200, "cast.enqueue(ask_now)")
                    timeline_events.append({"type": "qa_handoff", "ts_s": sched_s, "question_id": top_qa_question["id"]})

                elif kind == "show_complete":
                    async with session.post(
                        f"{cast_api}/rooms/{room_id}/state",
                        headers=host_cast_hdrs,
                        json={"status": "complete", "current_segment": "outro", "elapsed_s": EPISODE_DURATION_S},
                    ) as r_done:
                        await _require_status(r_done, 200, "cast.state(complete)")
                    async with session.post(
                        f"{yt_api}/liveBroadcasts/transition?part=id,status&id={broadcast_id}&broadcastStatus=complete",
                        headers=host_yt_hdrs,
                    ) as r_yt_end:
                        await _require_status(r_yt_end, 200, "liveBroadcasts.transition(complete)")

            # Pull final state from both mock servers for verification
            async with session.get(f"{cast_api}/rooms/{room_id}", headers=host_cast_hdrs) as r_room:
                await _require_status(r_room, 200, "cast.rooms.get(final)")
                final_room = await r_room.json()
            async with session.get(f"{cast_api}/rooms/{room_id}/chat", headers=host_cast_hdrs) as r_cchat:
                await _require_status(r_cchat, 200, "cast.chat.get(final)")
                final_cast_chat = (await r_cchat.json())["messages"]
            async with session.get(f"{cast_api}/rooms/{room_id}/enqueue", headers=host_cast_hdrs) as r_ceq:
                await _require_status(r_ceq, 200, "cast.enqueue.get(final)")
                final_enqueued = (await r_ceq.json())["enqueued"]
            async with session.get(
                f"{yt_api}/liveChat/messages?liveChatId={live_chat_id}&part=snippet,authorDetails",
                headers=host_yt_hdrs,
            ) as r_ychat:
                await _require_status(r_ychat, 200, "youtube.liveChat.list(final)")
                final_yt_chat = (await r_ychat.json())["items"]
            async with session.get(
                f"{yt_api}/liveBroadcasts?part=snippet,status,contentDetails&id={broadcast_id}",
                headers=host_yt_hdrs,
            ) as r_ybc:
                await _require_status(r_ybc, 200, "youtube.liveBroadcasts.list(final)")
                final_broadcast = (await r_ybc.json())["items"][0]

        pace_metrics = compute_pace_and_switches(executed_turns, total_duration_s=EPISODE_DURATION_S)
        result = {
            "ok": True,
            "speed": speed,
            "wall_elapsed_s": round(time.monotonic() - clock._start_mono, 3),
            "show_duration_s": EPISODE_DURATION_S,
            "room_id": room_id,
            "broadcast": final_broadcast,
            "room": final_room,
            "segment_windows": segment_windows,
            "timeline_events": timeline_events,
            "handoff": handoff_payload,
            "enqueued": final_enqueued,
            "dual_chat_deliveries": dual_chat_deliveries,
            "cast_chat": final_cast_chat,
            "yt_chat": final_yt_chat,
            "pace": pace_metrics,
            "cast_request_log": own_cast.request_log if own_cast else [],
            "yt_request_log": own_yt.request_log if own_yt else [],
        }
        verify_rehearsal_result(result)
        return result
    finally:
        if own_cast is not None:
            await own_cast.stop()
        if own_yt is not None:
            await own_yt.stop()


def verify_rehearsal_result(result: Dict[str, Any]) -> None:
    """Validate ordering, timing windows, merit-based voting, dual-chat delivery, pacing & zero URL secrets."""
    # 1. Strict segment ordering & timing windows
    expected_order = [s[0] for s in SHOW_SEGMENTS]
    started_order = [e["segment"] for e in result["timeline_events"] if e["type"] == "segment_start"]
    _require(started_order == expected_order, f"Segment order mismatch: {started_order} != {expected_order}")

    win = result["segment_windows"]
    for seg_name, exp_start, exp_end in SHOW_SEGMENTS:
        _require(seg_name in win, f"Missing segment {seg_name}")
        _require(abs(win[seg_name]["start_s"] - exp_start) < 0.01, f"{seg_name} start mismatch")
        _require(abs(win[seg_name]["end_s"] - exp_end) < 0.01, f"{seg_name} end mismatch")
    qa_dur = win["qa"]["duration_s"]
    _require(150.0 <= qa_dur <= 180.0, f"Q&A duration {qa_dur}s outside [150, 180]s")

    # 2. Q&A handoff at 665 s (strictly before 675 s Q&A start)
    handoff = result["handoff"]
    _require(handoff is not None, "Missing Q&A handoff")
    _require(abs(handoff["ts_s"] - QA_HANDOFF_S) < 0.01, f"Handoff at {handoff['ts_s']}s != {QA_HANDOFF_S}s")
    _require(handoff["ts_s"] < win["qa"]["start_s"], "Q&A handoff must precede Q&A segment start")

    # 3. Merit-based voting: strictly > #2, >= 2 votes, matches handoff winner
    questions = result["room"]["questions"]
    _require(len(questions) == 3, f"Expected 3 audience questions, got {len(questions)}")
    top_q, second_q = questions[0], questions[1]
    _require(top_q["votes_count"] >= 2, f"Top question votes {top_q['votes_count']} < 2")
    _require(top_q["votes_count"] > second_q["votes_count"], f"Tie detected: {top_q} vs {second_q}")
    _require(handoff["top_question"]["id"] == top_q["id"], "Handoff question does not match top-voted question")

    # 4. Every audience post reaches BOTH CastLive chat and YouTube liveChatMessages
    deliveries = result["dual_chat_deliveries"]
    _require(len(deliveries) >= 3, f"Expected >= 3 dual-chat posts, got {len(deliveries)}")
    cast_pairs = [(m["author_handle"], m["text"]) for m in result["cast_chat"]]
    yt_pairs = [(m["authorDetails"]["handle"], m["snippet"]["textMessageDetails"]["messageText"]) for m in result["yt_chat"]]
    for d in deliveries:
        pair = (d["handle"], d["text"])
        _require(pair in cast_pairs, f"Audience post missing from CastLive chat: {pair}")
        _require(pair in yt_pairs, f"Audience post missing from YouTube Live Chat: {pair}")
    _require(
        {d["handle"] for d in deliveries} == {"canerylmz", "duruaksoy", "mertozdemir"},
        "All three audience agents must post to both chats",
    )

    # 5. Unlisted YouTube broadcast lifecycle & TEDx pace / turn-switch checks
    bcast = result["broadcast"]
    _require(bcast["status"]["privacyStatus"] == "unlisted", "Broadcast privacyStatus must be unlisted")
    _require(bcast["status"]["lifeCycleStatus"] == "complete", "Broadcast lifeCycleStatus must be complete")
    pace = result["pace"]
    _require(120.0 <= pace["mean_wpm"] <= 176.0, f"Mean WPM {pace['mean_wpm']} out of [120, 176]")
    _require(29.0 <= pace["sd_wpm"] <= 39.0, f"SD WPM {pace['sd_wpm']} out of [29, 39]")
    for sw in pace["turn_switches"]:
        _require(2.0 <= sw["silence_s"] <= 3.2, f"Turn switch silence {sw['silence_s']}s out of [2.0, 3.2]s")

    # 6. Zero secrets in any recorded request query string
    for entry in result.get("cast_request_log", []) + result.get("yt_request_log", []):
        for k, v in entry.get("query", {}).items():
            _require(not query_param_is_secret(k, v), f"Secret leaked in query param {k}")


def main() -> int:
    ap = argparse.ArgumentParser(description="Artacast 10x-speed offline rehearsal harness")
    ap.add_argument("--speed", type=float, default=DEFAULT_SPEED, help="Time acceleration factor (default: 10.0)")
    ap.add_argument("--room-id", default="artacast-rehearsal-15m", help="CastLive room id")
    ap.add_argument("--out", default="", help="Optional JSON report output path")
    args = ap.parse_args()

    res = asyncio.run(run_rehearsal(speed=args.speed, room_id=args.room_id))
    summary = {
        "ok": res["ok"],
        "speed": res["speed"],
        "wall_elapsed_s": res["wall_elapsed_s"],
        "show_duration_s": res["show_duration_s"],
        "segments": list(res["segment_windows"].keys()),
        "qa_handoff_s": res["handoff"]["ts_s"],
        "qa_duration_s": res["segment_windows"]["qa"]["duration_s"],
        "top_question_author": res["room"]["questions"][0]["author_handle"],
        "top_question_votes": res["room"]["questions"][0]["votes_count"],
        "dual_chat_posts": len(res["dual_chat_deliveries"]),
        "pace": {
            "total_words": res["pace"]["total_words"],
            "mean_wpm": res["pace"]["mean_wpm"],
            "sd_wpm": res["pace"]["sd_wpm"],
            "switches": len(res["pace"]["turn_switches"]),
        },
    }
    if args.out:
        with open(args.out, "w", encoding="utf-8") as f:
            json.dump(res, f, indent=2, ensure_ascii=False)
    print(json.dumps(summary, indent=2, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main())
