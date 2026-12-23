#!/usr/bin/env python3
"""ArtaQuest brand kit — regenerate every logo / social / banner asset from one source.

Why a generator and not hand-made files: the mark's geometry lives in exactly one place
(the path data below, identical to <LogoMark/> in artaquest-web/src/components/ui.tsx and
aq_brand_svg() in the theme), and the palette constants are kept in one place so every
SVG and PNG derivative stays in step.

    python3 tools/brand-kit.py [--font <Montserrat[wght].ttf>] [--out <theme dir>]

Everything it writes is listed in assets/brand/README.md.
"""
import argparse
import os
import re
import sys

try:
    from PIL import Image, ImageDraw, ImageFont
except ImportError:
    Image = ImageDraw = ImageFont = None

try:
    from fontTools.ttLib import TTFont
    from fontTools.varLib import instancer
    from fontTools.pens.svgPathPen import SVGPathPen
except ImportError:
    TTFont = instancer = SVGPathPen = None

# ── the mark, in viewBox 0 0 100 100 units ──────────────────────────────────
# Strictly mirror-symmetric about x = 50 (every vertex pair satisfies x1 + x2 == 100).
A_OUTER = [
    (43.4, 21.21), (56.6, 21.21),
    (90.75, 96.67), (77.75, 96.67),
    (66.52, 70.3), (33.48, 70.3),
    (22.25, 96.67), (9.25, 96.67),
]
A_COUNTER = [(50.0, 34.55), (38.57, 59.3), (61.43, 59.3)]


def _poly_d(pts):
    return "M" + "L".join(f"{x:g} {y:g}" for x, y in pts) + "Z"


A_OUTER_D = _poly_d(A_OUTER)
A_COUNTER_D = _poly_d(A_COUNTER)
RING_R, RING_W, MOAT = 41.6, 11.66, 7.0
RING_X1 = round(50.0 - (RING_R + RING_W / 2.0), 2)   # 2.57 — leftmost outer rim
RING_X2 = round(50.0 + (RING_R + RING_W / 2.0), 2)   # 97.43 — rightmost outer rim
PAD = 9.0                     # clear space around the 100-unit box, in the same units
BOX = 100.0 + 2 * PAD         # 118 — matches the favicon viewBox "-9 -9 118 118"

# — colour: Orbit v2 palette
GOLD = (255, 166, 66)    # #FFA642 (Yang / Solar Orange — solid centre A and "Arta")
BLUE = (66, 166, 255)    # #42A6FF (Yin / Azure Blue — ring right rim and "Quest" right)
PURPLE = (166, 66, 255)  # #A642FF (Rare Purple — ring left rim and "Quest" left)
HEX = lambda c: "#%02X%02X%02X" % c
SPACE = ((0x01, 0x0C, 0x17), (0x06, 0x12, 0x1E), (0x0C, 0x1E, 0x32))  # dark-space stops
INK_DIM = (0x9A, 0xA6, 0xBC)

TAGLINE = "Reproducible notebooks, published in a feed"
DOMAIN = "artaquest.com"

# ═══════════════════════════════════════════════════════════════════════════
# raster primitives
# ═══════════════════════════════════════════════════════════════════════════
SS = 8      # supersample factor for the mark


def _dilate(d, pts, s, off, radius, fill):
    """Minkowski sum of a closed polygon with a disc — exactly what the SVG mask's
    stroke-width=7 / stroke-linejoin=round produces around the A silhouette."""
    p = [(x * s + off[0], y * s + off[1]) for x, y in pts]
    r = radius * s
    d.polygon(p, fill=fill)
    d.line(p + [p[0]], fill=fill, width=max(1, int(round(2 * r))), joint="curve")
    for x, y in p:
        d.ellipse([x - r, y - r, x + r, y + r], fill=fill)


def mark_masks(size, pad=PAD):
    """(orange A, gradient ring) alpha masks, `size`x`size`, art inset by `pad` units."""
    span, S = 100.0 + 2 * pad, size * SS
    s = S / span
    # Align x=50, y=50 to pixel-index centre (S - 1) / 2 so Pillow's ImageDraw primitives
    # are centred on the exact mirror axis rather than shifted +0.5 supersampled px right.
    off = (pad * s - 0.5, pad * s - 0.5)

    ring = Image.new("L", (S, S), 0)
    rd = ImageDraw.Draw(ring)
    cx = cy = 50.0 * s + off[0]
    for r, v in ((RING_R + RING_W / 2, 255), (RING_R - RING_W / 2, 0)):
        rr = r * s
        rd.ellipse([cx - rr, cy - rr, cx + rr, cy + rr], fill=v)
    _dilate(rd, A_OUTER, s, off, MOAT / 2, 0)

    a = Image.new("L", (S, S), 0)
    ad = ImageDraw.Draw(a)
    ad.polygon([(x * s + off[0], y * s + off[1]) for x, y in A_OUTER], fill=255)
    ad.polygon([(x * s + off[0], y * s + off[1]) for x, y in A_COUNTER], fill=0)

    # Neutralise 1-px scanline/endpoint rasterisation asymmetry in Pillow's ImageDraw
    # (which at SS=8 becomes a ~32 alpha delta after downsampling) before LANCZOS resize.
    flip = Image.Transpose.FLIP_LEFT_RIGHT
    a = Image.blend(a, a.transpose(flip), 0.5)
    ring = Image.blend(ring, ring.transpose(flip), 0.5)

    L = Image.Resampling.LANCZOS
    return a.resize((size, size), L), ring.resize((size, size), L)


def _horiz_gradient_rgba(width, height, x1, x2, left_rgb=PURPLE, right_rgb=BLUE):
    """Smooth left-to-right linear gradient from left_rgb at x1 to right_rgb at x2."""
    denom = max(1e-9, x2 - x1)
    strip = Image.new("RGB", (width, 1))
    px = strip.load()
    for x in range(width):
        # Sample pixel centre (x + 0.5) so symmetric spans stay exact mirrors.
        t = max(0.0, min(1.0, ((x + 0.5) - x1) / denom))
        px[x, 0] = tuple(round(a + (b - a) * t) for a, b in zip(left_rgb, right_rgb))
    return strip.resize((width, height), Image.Resampling.NEAREST).convert("RGBA")


def _ring_gradient_rgba(size, pad=PAD):
    """Smooth left-to-right linear gradient from PURPLE (#A642FF) at the ring's left rim
    to BLUE (#42A6FF) at the ring's right rim, matching svg_mark()'s linearGradient."""
    span = 100.0 + 2 * pad
    s = size / span
    return _horiz_gradient_rgba(size, size, (pad + RING_X1) * s, (pad + RING_X2) * s)


def mark_rgba(size, pad=PAD):
    """The mark on a fully transparent canvas — this IS the background-removed logo."""
    a, ring = mark_masks(size, pad)
    lo = _ring_gradient_rgba(size, pad)
    lo.putalpha(ring)
    hi = Image.new("RGBA", (size, size), GOLD + (255,))
    hi.putalpha(a)
    return Image.alpha_composite(lo, hi)


def space_bg(w, h):
    """The brand dark-space gradient, top to bottom across the three space tones."""
    strip = Image.new("RGB", (1, h))
    px = strip.load()
    for y in range(h):
        t = y / max(1, h - 1)
        lo, hi, k = (SPACE[0], SPACE[1], t / 0.5) if t <= 0.5 else (SPACE[1], SPACE[2], (t - 0.5) / 0.5)
        px[0, y] = tuple(round(a + (b - a) * k) for a, b in zip(lo, hi))
    return strip.resize((w, h), Image.Resampling.BILINEAR).convert("RGBA")


def orbit_rings(w, h, cx, cy, r_inner, opacity=1.0, bodies=True):
    """The signature ambient motif (OrbitRings in ui.tsx): concentric orbits with a
    gold and a blue body on them. Anchored on the mark, so the orbits read as a quest
    circling the A rather than as wallpaper. `r_inner` is where the first orbit sits.
    Drawn 3x and downsampled so the hairlines stay smooth; a body that would land off
    (or hard against) the canvas edge is dropped rather than clipped."""
    k = 3
    layer = Image.new("RGBA", (w * k, h * k), (0, 0, 0, 0))
    d = ImageDraw.Draw(layer)
    u = r_inner * k / 58.0                       # ui.tsx works in a 400-box: 58 is orbit 1
    CX, CY = cx * k, cy * k

    for r, alpha in ((58, 0.15), (108, 0.11), (162, 0.075), (196, 0.05)):
        rr, a = r * u, int(alpha * 255 * opacity)
        d.ellipse([CX - rr, CY - rr, CX + rr, CY + rr], outline=(255, 255, 255, a),
                  width=max(1, round(1.5 * u)))
    for r, colour, alpha, arc in ((108, GOLD, 0.55, (250, 340)), (162, BLUE, 0.5, (70, 165))):
        rr = r * u
        d.arc([CX - rr, CY - rr, CX + rr, CY + rr], arc[0], arc[1],
              fill=colour + (int(alpha * 255 * opacity),), width=max(1, round(2.2 * u)))
    if bodies:
        for (dx, dy), r, colour in (((0, -108), 6.5, GOLD), ((162, 0), 5.5, BLUE), ((138.6, -138.6), 4.8, PURPLE)):
            px, py, rr = CX + dx * u, CY + dy * u, r * u
            m = 0.075 * min(w, h) * k + rr
            if m < px < w * k - m and m < py < h * k - m:
                d.ellipse([px - rr, py - rr, px + rr, py + rr], fill=colour + (int(235 * opacity),))
    return layer.resize((w, h), Image.Resampling.LANCZOS)


# ═══════════════════════════════════════════════════════════════════════════
# type
# ═══════════════════════════════════════════════════════════════════════════
class Face:
    """A static instance of the Montserrat variable font at one weight."""

    def __init__(self, src, wght, cache):
        self.path = os.path.join(cache, "Montserrat-%d.ttf" % wght)
        if not os.path.exists(self.path):
            instancer.instantiateVariableFont(TTFont(src), {"wght": wght},
                                              inplace=False).save(self.path)
        self.tt = TTFont(self.path)
        self.upem = self.tt["head"].unitsPerEm
        self.cap = self.tt["OS/2"].sCapHeight
        self.hmtx = self.tt["hmtx"]
        self.cmap = self.tt.getBestCmap()
        self.glyphset = self.tt.getGlyphSet()

    def name(self, ch):
        return self.cmap[ord(ch)]

    def advance(self, ch):
        return self.hmtx[self.name(ch)][0]

    def run_width(self, text, size, tracking):
        """Advance width of `text` at pixel `size` with `tracking` in em (no trailing track)."""
        adv = sum(self.advance(c) for c in text) / self.upem * size
        return adv + tracking * size * max(0, len(text) - 1)

    def ink(self, text):
        """(above-baseline, below-baseline) ink extent of `text`, in em. The Q's tail and
        the round letters' overshoot both exceed the cap height, so a box sized on cap
        height alone clips them."""
        from fontTools.pens.boundsPen import BoundsPen
        hi = lo = 0.0
        for ch in set(text):
            bp = BoundsPen(self.glyphset)
            self.glyphset[self.name(ch)].draw(bp)
            if bp.bounds:
                hi, lo = max(hi, bp.bounds[3]), min(lo, bp.bounds[1])
        return hi / self.upem, -lo / self.upem

    def pil(self, size):
        return ImageFont.truetype(self.path, int(round(size)))

    def draw(self, d, xy, text, size, fill, tracking=0.0):
        """Draw `text` with per-glyph tracking; xy is the LEFT/BASELINE origin."""
        f = self.pil(size)
        x, y = xy
        for ch in text:
            d.text((x, y), ch, font=f, fill=fill, anchor="ls")
            x += self.advance(ch) / self.upem * size + tracking * size
        return x

    def svg_path(self, ch):
        pen = SVGPathPen(self.glyphset)
        self.glyphset[self.name(ch)].draw(pen)
        return pen.getCommands()


# ── the wordmark: "Arta" (gold) + "Quest" (purple -> blue gradient), matching <Logo/> in ui.tsx ─
TRACK = -0.025          # Tailwind `tracking-tight`
# The lockup is STACKED, not side-by-side: the mark IS a letter A, so setting it beside
# the wordmark reads "A ArtaQuest". The live shell never puts them adjacent either — the
# rail shows <LogoMark/> alone, the topbar shows <Logo/> alone.
MARK_TO_CAP = 2.55      # mark box height as a multiple of the wordmark cap height
STACK_GAP = 0.30        # vertical gap, in cap heights


def word_metrics(face, cap_px):
    """Box the wordmark on its real INK, not on the cap height: Montserrat's Q drops a
    tail below the baseline and its round letters overshoot the cap line, so a cap-height
    box clips both."""
    size = cap_px * face.upem / face.cap
    above, below = face.ink("ArtaQuest")
    return dict(size=size, width=face.run_width("ArtaQuest", size, TRACK),
                above=above * size, below=below * size, height=(above + below) * size)


def draw_wordmark(im, face, cap_px, left, baseline):
    d = ImageDraw.Draw(im)
    size = cap_px * face.upem / face.cap
    x = face.draw(d, (left, baseline), "Arta", size, GOLD + (255,), TRACK)
    x += TRACK * size                           # the inter-run track
    quest_x1 = x
    quest_x2 = quest_x1 + face.run_width("Quest", size, TRACK)
    mask = Image.new("L", im.size, 0)
    md = ImageDraw.Draw(mask)
    end_x = face.draw(md, (quest_x1, baseline), "Quest", size, 255, TRACK)
    grad = _horiz_gradient_rgba(im.width, im.height, quest_x1, quest_x2, PURPLE, BLUE)
    grad.putalpha(mask)
    im.alpha_composite(grad)
    return end_x


def lockup_metrics(face, cap_px):
    w = word_metrics(face, cap_px)
    mark, gap = MARK_TO_CAP * cap_px, STACK_GAP * cap_px
    return dict(width=max(mark, w["width"]), height=mark + gap + w["height"],
                mark=mark, gap=gap, baseline=mark + gap + w["above"], size=w["size"])


def draw_lockup(im, face, cap_px, cx, top):
    """Stacked lockup: mark centred above the wordmark. `top` is the top of the ink.
    Returns its metrics."""
    m = lockup_metrics(face, cap_px)
    box = int(round(m["mark"]))
    im.alpha_composite(mark_rgba(box, pad=PAD), (round(cx - box / 2), round(top)))
    w = word_metrics(face, cap_px)
    draw_wordmark(im, face, cap_px, cx - w["width"] / 2, top + m["baseline"])
    return m


# ═══════════════════════════════════════════════════════════════════════════
# SVG emitters
# ═══════════════════════════════════════════════════════════════════════════
def _transform_svg_path(d, tx, ty, sx, sy):
    """Apply translate(tx, ty) scale(sx, sy) to an absolute SVG path (M/L/H/V/Q/C/Z).

    Baking the per-glyph transform into root-space coordinates keeps every glyph in the
    <svg> user coordinate system so a single userSpaceOnUse <linearGradient> spans the
    entire "Quest" run continuously from Q (#A642FF) to t (#42A6FF) without resetting
    per glyph.
    """
    tokens = re.findall(r"[A-Za-z]|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?", d)
    out = []
    i = 0
    cmd = None
    while i < len(tokens):
        tok = tokens[i]
        if tok.isalpha():
            cmd = tok
            i += 1
            if cmd == "Z":
                out.append("Z")
            elif cmd not in ("M", "L", "H", "V", "Q", "C"):
                raise ValueError(f"Unsupported SVG path command {cmd!r} in {d!r}")
            continue
        if cmd in ("M", "L"):
            x, y = float(tokens[i]), float(tokens[i + 1])
            out.append(f"{cmd}{x * sx + tx:.2f} {y * sy + ty:.2f}")
            i += 2
            if cmd == "M":
                cmd = "L"
        elif cmd == "H":
            x = float(tokens[i])
            out.append(f"H{x * sx + tx:.2f}")
            i += 1
        elif cmd == "V":
            y = float(tokens[i])
            out.append(f"V{y * sy + ty:.2f}")
            i += 1
        elif cmd == "Q":
            x1, y1, x2, y2 = (float(tokens[i + k]) for k in range(4))
            out.append(
                f"Q{x1 * sx + tx:.2f} {y1 * sy + ty:.2f} "
                f"{x2 * sx + tx:.2f} {y2 * sy + ty:.2f}"
            )
            i += 4
        elif cmd == "C":
            x1, y1, x2, y2, x3, y3 = (float(tokens[i + k]) for k in range(6))
            out.append(
                f"C{x1 * sx + tx:.2f} {y1 * sy + ty:.2f} "
                f"{x2 * sx + tx:.2f} {y2 * sy + ty:.2f} "
                f"{x3 * sx + tx:.2f} {y3 * sy + ty:.2f}"
            )
            i += 6
        else:
            raise ValueError(f"Unexpected numeric token {tok!r} before command in {d!r}")
    return "".join(out)


def svg_mark():
    return f'''<svg xmlns="http://www.w3.org/2000/svg" viewBox="-9 -9 118 118" fill="none" role="img" aria-label="ArtaQuest">
  <!-- ArtaQuest brand mark — mirror-symmetric Solar Orange "A" ({HEX(GOLD)}) cutting through a
       smooth Rare Purple ({HEX(PURPLE)}) to Azure Blue ({HEX(BLUE)}) gradient ring.
       NO BACKGROUND: transparent moat where the A crosses the ring. -->
  <defs>
    <linearGradient id="aq-ring-grad" gradientUnits="userSpaceOnUse" x1="{RING_X1:g}" y1="50" x2="{RING_X2:g}" y2="50">
      <stop offset="0%" stop-color="{HEX(PURPLE)}"/>
      <stop offset="100%" stop-color="{HEX(BLUE)}"/>
    </linearGradient>
    <mask id="aq-moat">
      <rect x="-9" y="-9" width="118" height="118" fill="#fff"/>
      <path d="{A_OUTER_D}" fill="#000" stroke="#000" stroke-width="{MOAT:g}" stroke-linejoin="round"/>
    </mask>
  </defs>
  <circle cx="50" cy="50" r="{RING_R:g}" fill="none" stroke="url(#aq-ring-grad)" style="stroke:url(#aq-ring-grad)" stroke-width="{RING_W:g}" mask="url(#aq-moat)"/>
  <path fill="{HEX(GOLD)}" style="fill:{HEX(GOLD)}" fill-rule="evenodd" d="{A_OUTER_D}{A_COUNTER_D}"/>
</svg>
'''


def _word_paths(face, cap, x0, baseline, quest_grad_id="aqw-quest-grad"):
    """Return (quest_gradient_xml, outlined_groups_xml) — no font dependency, no <text>."""
    size = cap * face.upem / face.cap
    scale = size / face.upem
    x = x0

    arta_ds = []
    for ch in "Arta":
        p = face.svg_path(ch)
        if p:
            arta_ds.append(f'<path transform="translate({x:.2f} {baseline:.2f}) '
                           f'scale({scale:.6f} {-scale:.6f})" d="{p}"/>')
        x += face.advance(ch) / face.upem * size + TRACK * size
    x += TRACK * size

    quest_x1 = x
    quest_x2 = quest_x1 + face.run_width("Quest", size, TRACK)
    quest_ds = []
    for ch in "Quest":
        p = face.svg_path(ch)
        if p:
            d_root = _transform_svg_path(p, x, baseline, scale, -scale)
            quest_ds.append(f'<path d="{d_root}"/>')
        x += face.advance(ch) / face.upem * size + TRACK * size

    grad_xml = (
        f'<linearGradient id="{quest_grad_id}" gradientUnits="userSpaceOnUse" '
        f'x1="{quest_x1:.2f}" y1="{baseline:.2f}" x2="{quest_x2:.2f}" y2="{baseline:.2f}">\n'
        f'      <stop offset="0%" stop-color="{HEX(PURPLE)}"/>\n'
        f'      <stop offset="100%" stop-color="{HEX(BLUE)}"/>\n'
        f'    </linearGradient>'
    )
    # fill= AND style= : the attribute is the plain value, the inline style makes the
    # run immune to index.css's sentinel remap if the file is ever inlined into a page.
    runs = [
        f'<g fill="{HEX(GOLD)}" style="fill:{HEX(GOLD)}">' + "".join(arta_ds) + "</g>",
        f'<g fill="url(#{quest_grad_id})" style="fill:url(#{quest_grad_id})">' + "".join(quest_ds) + "</g>",
    ]
    return grad_xml, "\n  ".join(runs)


def svg_wordmark(face):
    cap = 100.0
    w = word_metrics(face, cap)
    W, H = w["width"] + 2 * PAD, w["height"] + 2 * PAD
    quest_grad, word_groups = _word_paths(face, cap, PAD, PAD + w["above"], "aqw-quest-grad")
    return f'''<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {W:.2f} {H:.2f}" width="{W:.0f}" height="{H:.0f}" role="img" aria-label="ArtaQuest">
  <!-- ArtaQuest wordmark — "Arta" solid Solar Orange ({HEX(GOLD)}) + "Quest" smooth
       Rare Purple ({HEX(PURPLE)}) to Azure Blue ({HEX(BLUE)}) gradient (owner decision #339,
       matching the #288 ring gradient), Montserrat ExtraBold, tracking -0.025em,
       glyphs OUTLINED so no webfont is required. NO BACKGROUND. -->
  <defs>
    {quest_grad}
  </defs>
  {word_groups}
</svg>
'''


def svg_lockup(face):
    """Stacked mark-over-wordmark, transparent, glyphs outlined."""
    cap = 100.0
    m = lockup_metrics(face, cap)
    w = word_metrics(face, cap)
    W, H = m["width"] + 2 * PAD, m["height"] + 2 * PAD
    ms = m["mark"] / BOX                                  # mark art scale into the lockup
    mx = PAD + (m["width"] - m["mark"]) / 2               # mark box left edge
    g = f'translate({mx:.2f} {PAD:g}) scale({ms:.6f}) translate({PAD:g} {PAD:g})'
    quest_grad, word_groups = _word_paths(
        face, cap, PAD + (m["width"] - w["width"]) / 2, PAD + m["baseline"], "aql-quest-grad"
    )
    return f'''<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {W:.2f} {H:.2f}" width="{W:.0f}" height="{H:.0f}" fill="none" role="img" aria-label="ArtaQuest">
  <!-- ArtaQuest lockup — mirror-symmetric A-in-ring mark STACKED over the wordmark.
       NO BACKGROUND anywhere. Solar Orange {HEX(GOLD)} ("A" and "Arta") + Rare Purple {HEX(PURPLE)}
       to Azure Blue {HEX(BLUE)} gradient (ring #288 and "Quest" #339). -->
  <defs>
    <linearGradient id="aql-ring-grad" gradientUnits="userSpaceOnUse" x1="{RING_X1:g}" y1="50" x2="{RING_X2:g}" y2="50">
      <stop offset="0%" stop-color="{HEX(PURPLE)}"/>
      <stop offset="100%" stop-color="{HEX(BLUE)}"/>
    </linearGradient>
    {quest_grad}
    <mask id="aql-moat">
      <rect x="0" y="0" width="{W:.2f}" height="{H:.2f}" fill="#fff"/>
      <path transform="{g}" d="{A_OUTER_D}" fill="#000" stroke="#000" stroke-width="{MOAT:g}" stroke-linejoin="round"/>
    </mask>
  </defs>
  <g transform="{g}">
    <circle cx="50" cy="50" r="{RING_R:g}" fill="none" stroke="url(#aql-ring-grad)" style="stroke:url(#aql-ring-grad)" stroke-width="{RING_W:g}" mask="url(#aql-moat)"/>
    <path fill="{HEX(GOLD)}" style="fill:{HEX(GOLD)}" fill-rule="evenodd" d="{A_OUTER_D}{A_COUNTER_D}"/>
  </g>
  {word_groups}
</svg>
'''


# ═══════════════════════════════════════════════════════════════════════════
# composed surfaces
# ═══════════════════════════════════════════════════════════════════════════
def avatar(size):
    """Square profile picture. A canvas is mandatory here — every platform crops the
    avatar to a circle over a page colour we don't control — so it is the brand's own
    dark space, and the art stays well inside the inscribed circle."""
    im = space_bg(size, size)
    c = size / 2
    im.alpha_composite(orbit_rings(size, size, c, c, size * 0.345, 0.75, bodies=False))
    box = int(round(size * 0.545))
    im.alpha_composite(mark_rgba(box, pad=PAD * 0.35), (round(c - box / 2), round(c - box / 2)))
    return im.convert("RGB")


def card(w, h, eb, med, cap, cy=None, orbit=1.0, domain=True):
    """A dark-space banner: the stacked lockup, the tagline, a gold hairline, the domain.
    The orbit motif is anchored on the MARK so the orbits circle the A."""
    im = space_bg(w, h)
    m = lockup_metrics(eb, cap)
    block = m["height"] + cap * 1.05 + (cap * 1.30 if domain else 0)
    cy = h * 0.5 if cy is None else cy
    top = cy - block / 2

    im.alpha_composite(orbit_rings(w, h, w / 2, top + m["mark"] / 2, m["mark"] * 0.80,
                                   orbit, bodies=True))
    draw_lockup(im, eb, cap, w / 2, top)

    d = ImageDraw.Draw(im)
    y = top + m["height"] + cap * 0.95
    tsz = cap * 0.50
    tw = med.run_width(TAGLINE, tsz, 0.004)
    med.draw(d, ((w - tw) / 2, y), TAGLINE, tsz, INK_DIM + (255,), 0.004)
    if domain:
        y += cap * 0.72
        gw, gh = cap * 1.35, max(2.0, cap * 0.032)
        d.rectangle([(w - gw) / 2, y, (w + gw) / 2, y + gh], fill=GOLD + (255,))
        y += cap * 0.62
        dsz = cap * 0.33
        dw = med.run_width(DOMAIN, dsz, 0.10)
        med.draw(d, ((w - dw) / 2, y), DOMAIN, dsz, GOLD + (205,), 0.10)
    return im.convert("RGB")


# ═══════════════════════════════════════════════════════════════════════════
def main():
    if Image is None or TTFont is None:
        sys.exit("brand-kit.py requires Pillow and fontTools to regenerate PNG/font assets.")
    here = os.path.dirname(os.path.abspath(__file__))
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument("--cache", default=os.path.join(here, ".brand-cache"),
                    help="where the Montserrat instances live (gitignored)")
    ap.add_argument("--font", default=None, help="Montserrat[wght].ttf (fetched if absent)")
    ap.add_argument("--out", default=os.path.dirname(here), help="theme directory to write into")
    ap.add_argument("--spa", default=os.path.join(os.path.dirname(here), "..", "..", "..",
                                                  "artaquest-web", "public"),
                    help="the SPA public/ dir, which keeps its own copy of favicon.svg")
    a = ap.parse_args()
    os.makedirs(a.cache, exist_ok=True)
    font = a.font or os.path.join(a.cache, "Montserrat[wght].ttf")
    if not os.path.exists(font):
        # The wordmark needs Montserrat ExtraBold. Vendoring 745 KB of font for a build-time
        # tool is not worth it, so fetch it once into the cache. OFL-1.1, so redistributable.
        import urllib.request
        url = ("https://raw.githubusercontent.com/google/fonts/main/ofl/montserrat/"
               "Montserrat%5Bwght%5D.ttf")
        print("fetching Montserrat (OFL-1.1) -> %s" % font)
        try:
            with urllib.request.urlopen(url, timeout=60) as r, open(font, "wb") as fh:
                fh.write(r.read())
        except Exception as e:
            sys.exit("could not fetch the font (%s). Pass --font <Montserrat[wght].ttf>." % e)
    a.font = font
    brand = os.path.join(a.out, "assets", "brand")
    assets = os.path.join(a.out, "assets")
    os.makedirs(brand, exist_ok=True)
    eb, med = Face(a.font, 800, a.cache), Face(a.font, 500, a.cache)

    def png(im, path, **kw):
        im.save(path, "PNG", optimize=True, **kw)
        print("  %-58s %7d B  %sx%s" % (os.path.relpath(path, a.out), os.path.getsize(path), *im.size))

    def txt(s, path):
        open(path, "w").write(s)
        print("  %-58s %7d B" % (os.path.relpath(path, a.out), os.path.getsize(path)))

    print("logo — symmetric, background removed, ring & Quest %s -> %s, A & Arta %s"
          % (HEX(PURPLE), HEX(BLUE), HEX(GOLD)))
    txt(svg_mark(), os.path.join(brand, "artaquest-mark.svg"))
    txt(svg_wordmark(eb), os.path.join(brand, "artaquest-wordmark.svg"))
    txt(svg_lockup(eb), os.path.join(brand, "artaquest-lockup.svg"))
    png(mark_rgba(1024), os.path.join(brand, "artaquest-mark-1024.png"))

    cap = 150
    m = lockup_metrics(eb, cap)
    lock = Image.new("RGBA", (round(m["width"] + 2 * PAD), round(m["height"] + 2 * PAD)), (0, 0, 0, 0))
    draw_lockup(lock, eb, cap, lock.width / 2, PAD)
    png(lock, os.path.join(brand, "artaquest-lockup-1024.png"))

    print("social")
    png(avatar(1024), os.path.join(brand, "social-avatar-1024.png"))
    png(card(1200, 630, eb, med, 62), os.path.join(brand, "social-card-1200x630.png"))
    # X crops the header on narrow viewports and drops the avatar over the lower left,
    # so the block is centred and the type stays clear of that corner.
    png(card(1500, 500, eb, med, 46, orbit=0.85), os.path.join(brand, "social-banner-x-1500x500.png"))
    # YouTube/LinkedIn/Facebook covers all crop to a centred strip, so keeping the whole
    # block inside YouTube's 1546x423 TV-safe area makes every other crop inherit it.
    png(card(2560, 1440, eb, med, 58, orbit=0.6), os.path.join(brand, "social-banner-2560x1440.png"))

    print("favicons + og (in place — same filenames the theme already links)")
    txt(svg_mark(), os.path.join(assets, "favicon.svg"))
    png(mark_rgba(32, pad=3.0), os.path.join(assets, "favicon-32.png"))
    png(avatar(180), os.path.join(assets, "favicon-180.png"))   # apple-touch: opaque by convention
    png(card(1200, 630, eb, med, 62), os.path.join(assets, "images", "og-image.png"))
    spa = os.path.normpath(a.spa)
    if os.path.isdir(spa):
        # The SPA ships its own byte-identical favicon.svg; if the two drift, which one a
        # visitor gets depends on whether the theme shell or the app wrote the <link>.
        open(os.path.join(spa, "favicon.svg"), "w").write(svg_mark())
        print("  %-58s %7d B" % (os.path.relpath(os.path.join(spa, "favicon.svg"), a.out),
                                 os.path.getsize(os.path.join(spa, "favicon.svg"))))


if __name__ == "__main__":
    main()
