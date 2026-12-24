#!/usr/bin/env python3
"""ArtaQuest company page art generator for LinkedIn and Facebook (issue #347).

Reuses the canonical mark geometry, palette, and Montserrat typography helpers from
`brand-kit.py` without modifying any live-site logo, favicon, or existing brand assets.

    python3 wp-content/themes/artaquest-theme/tools/social-company-art.py

Writes all finished PNGs and 4 platform composite mockups (LinkedIn desktop/mobile,
Facebook desktop/mobile) into `wp-content/themes/artaquest-theme/assets/brand/social/`.
"""
import argparse
import importlib.util
import math
import os
import sys

try:
    from PIL import Image, ImageDraw
except ImportError:
    Image = ImageDraw = None

HERE = os.path.dirname(os.path.abspath(__file__))


def _load_brand_kit():
    path = os.path.join(HERE, "brand-kit.py")
    spec = importlib.util.spec_from_file_location("aq_brand_kit", path)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


bk = _load_brand_kit()

# ── Owner art direction (issue #347, 2026-12-24) ───────────────────────────
HEADLINE_LINE1 = "The Social Network"
HEADLINE_LINE2 = "for Arts and Sciences"
HEADLINE = f"{HEADLINE_LINE1} {HEADLINE_LINE2}"

# Flat dark canvas for minimalistic logos (no orbit rings, no corner arcs, no gradient).
FLAT_DARK = bk.SPACE[1]              # #06121E
INK_HEADLINE = (248, 250, 252)       # #F8FAFC — crisp bold white
INK_SUBHEAD = (226, 232, 240)        # #E2E8F0 — bold luminous off-white

# Mark box fraction of square logo canvas.
# The farthest vertex of A_OUTER from (50, 50) is ~61.96 units inside the 118-unit
# padded box (0.5251 * box). At MARK_FRAC = 0.74, max radius is 0.3886 * size,
# leaving >11% radial margin inside Facebook's inscribed circle (radius 0.50 * size).
MARK_FRAC = 0.74

# ── Platform dimensions & safe areas ───────────────────────────────────────
# LinkedIn company cover: 1128x191 (and 2256x382 2x master).
# The square logo overlaps the lower-left (~left 25% of width in the lower half on
# narrow desktop/mobile viewports). Keep all text and the gold bar strictly inside
# [0.28*w, 0.95*w] x [0.11*h, 0.88*h].
LINKEDIN_SAFE_FRAC = (0.28, 0.11, 0.95, 0.88)
# Conservative logo overlap zones (normalised fractions of cover w, h) for testing:
LINKEDIN_DESKTOP_LOGO_FRAC = (0.00, 0.45, 0.22, 1.00)
LINKEDIN_MOBILE_LOGO_FRAC = (0.00, 0.42, 0.26, 1.00)

# Facebook company cover: 1640x624 master (displays 820x312 on desktop).
# Mobile center-crops horizontally to ~16:9 (1109x624 -> x in [265, 1375]).
# Desktop circular avatar overlaps lower-left (x in [0, 400], y in [380, 624]).
# Mobile circular avatar overlaps bottom-centre (x in [610, 1030], y in [405, 624]).
# The intersection safe box clears desktop avatar, mobile avatar, and mobile crop.
FACEBOOK_W, FACEBOOK_H = 1640, 624
FACEBOOK_MOBILE_CROP_X = (265, 1375)
FACEBOOK_SAFE_BOX = (330, 72, 1310, 360)
FACEBOOK_DESKTOP_LOGO_BOX = (0, 380, 400, 624)
FACEBOOK_MOBILE_LOGO_BOX = (610, 405, 1030, 624)

OUTPUT_FILES = (
    "linkedin-logo-400.png",
    "linkedin-logo-1024.png",
    "linkedin-cover-1128x191.png",
    "linkedin-cover-2256x382.png",
    "facebook-profile-1080.png",
    "facebook-cover-1640x624.png",
    "mockup-linkedin-desktop.png",
    "mockup-linkedin-mobile.png",
    "mockup-facebook-desktop.png",
    "mockup-facebook-mobile.png",
)


def scale_box(fracs, w, h):
    """Convert normalised (x1, y1, x2, y2) fractions to pixel coordinates."""
    return (fracs[0] * w, fracs[1] * h, fracs[2] * w, fracs[3] * h)


def boxes_overlap(a, b):
    """Return True if two (x1, y1, x2, y2) axis-aligned rectangles overlap."""
    return a[0] < b[2] and a[2] > b[0] and a[1] < b[3] and a[3] > b[1]


def max_mark_radius_fraction(mark_frac=MARK_FRAC, pad=bk.PAD):
    """Farthest distance from canvas centre to any mark ink, as a fraction of square size."""
    span = 100.0 + 2.0 * pad
    a_rad = max(math.hypot(x - 50.0, y - 50.0) for x, y in bk.A_OUTER)
    ring_rad = bk.RING_R + bk.RING_W / 2.0
    return (max(a_rad, ring_rad) / span) * mark_frac


# ═══════════════════════════════════════════════════════════════════════════
# Minimalistic logo (flat dark, mark only — no orbit rings, no corner arcs)
# ═══════════════════════════════════════════════════════════════════════════
def minimal_logo(size):
    """Square company profile picture: symmetric A-in-ring mark on flat dark #06121E."""
    im = Image.new("RGBA", (size, size), FLAT_DARK + (255,))
    box = int(round(size * MARK_FRAC))
    # Match box parity to size so left/right and top/bottom margins are exact integers.
    if (size - box) % 2:
        box += 1
    margin = (size - box) // 2
    im.alpha_composite(bk.mark_rgba(box, pad=bk.PAD), (margin, margin))
    return im.convert("RGB")


# ═══════════════════════════════════════════════════════════════════════════
# Bold company cover banner (no background circles)
# ═══════════════════════════════════════════════════════════════════════════
def _measure_block(eb, bold, h_cap):
    """Measure the wordmark + 2-line headline + gold vertical bar for a given headline cap."""
    wm_cap = h_cap * 0.66
    wm = bk.word_metrics(eb, wm_cap)

    l1_size = h_cap * eb.upem / eb.cap
    l1_above, l1_below = eb.ink(HEADLINE_LINE1)
    l1_w = eb.run_width(HEADLINE_LINE1, l1_size, -0.02)
    l1_a, l1_b = l1_above * l1_size, l1_below * l1_size

    l2_size = h_cap * bold.upem / bold.cap
    l2_above, l2_below = bold.ink(HEADLINE_LINE2)
    l2_w = bold.run_width(HEADLINE_LINE2, l2_size, -0.015)
    l2_a, l2_b = l2_above * l2_size, l2_below * l2_size

    bar_w = max(4.0, h_cap * 0.22)
    bar_gap = h_cap * 0.58
    gap_wm = h_cap * 0.50
    gap_lines = h_cap * 0.34

    text_w = max(wm["width"], l1_w, l2_w)
    total_w = bar_w + bar_gap + text_w
    total_h = wm["height"] + gap_wm + (l1_a + l1_b) + gap_lines + (l2_a + l2_b)

    return {
        "h_cap": h_cap,
        "wm_cap": wm_cap,
        "wm": wm,
        "l1_size": l1_size,
        "l1_w": l1_w,
        "l1_above": l1_a,
        "l1_below": l1_b,
        "l2_size": l2_size,
        "l2_w": l2_w,
        "l2_above": l2_a,
        "l2_below": l2_b,
        "bar_w": bar_w,
        "bar_gap": bar_gap,
        "gap_wm": gap_wm,
        "gap_lines": gap_lines,
        "text_w": text_w,
        "total_w": total_w,
        "total_h": total_h,
    }


def compute_banner_layout(w, h, safe_box, eb, bold):
    """Compute exact bounding boxes for the banner content strictly inside `safe_box`."""
    sx1, sy1, sx2, sy2 = safe_box
    sw, sh = sx2 - sx1, sy2 - sy1

    m = _measure_block(eb, bold, sh * 0.23)
    fit = min(1.0, (sw * 0.94) / m["total_w"], (sh * 0.92) / m["total_h"])
    if fit < 1.0:
        m = _measure_block(eb, bold, m["h_cap"] * fit)
    # Re-check width fit if the 4px bar_w floor kicks in on compact canvases.
    if m["total_w"] > sw * 0.94:
        avail = max(1.0, sw * 0.94 - m["bar_w"])
        shrink = avail / max(1e-9, m["bar_gap"] + m["text_w"])
        m = _measure_block(eb, bold, m["h_cap"] * shrink)

    x0 = sx1 + (sw - m["total_w"]) / 2.0
    y0 = sy1 + (sh - m["total_h"]) / 2.0
    text_x = x0 + m["bar_w"] + m["bar_gap"]

    wm_baseline = y0 + m["wm"]["above"]
    l1_top = y0 + m["wm"]["height"] + m["gap_wm"]
    l1_baseline = l1_top + m["l1_above"]
    l2_top = l1_baseline + m["l1_below"] + m["gap_lines"]
    l2_baseline = l2_top + m["l2_above"]

    bar_rect = (x0, y0, x0 + m["bar_w"], y0 + m["total_h"])
    wm_rect = (text_x, y0, text_x + m["wm"]["width"], y0 + m["wm"]["height"])
    l1_rect = (text_x, l1_top, text_x + m["l1_w"], l1_baseline + m["l1_below"])
    l2_rect = (text_x, l2_top, text_x + m["l2_w"], l2_baseline + m["l2_below"])
    content_rect = (x0, y0, x0 + m["total_w"], y0 + m["total_h"])

    return {
        "metrics": m,
        "text_x": text_x,
        "wm_baseline": wm_baseline,
        "l1_baseline": l1_baseline,
        "l2_baseline": l2_baseline,
        "bar_rect": bar_rect,
        "wm_rect": wm_rect,
        "l1_rect": l1_rect,
        "l2_rect": l2_rect,
        "content_rect": content_rect,
        "accent_h": max(4, int(round(h * 0.022))),
    }


def render_banner(w, h, safe_box, eb, bold):
    """Render a bold dark-space company cover with zero background circles."""
    im = bk.space_bg(w, h)
    lay = compute_banner_layout(w, h, safe_box, eb, bold)
    m = lay["metrics"]

    # Crisp full-width purple-to-blue brand gradient rule along the bottom edge.
    ah = lay["accent_h"]
    rule = bk._horiz_gradient_rgba(w, ah, 0.0, float(w), bk.PURPLE, bk.BLUE)
    im.alpha_composite(rule, (0, h - ah))

    d = ImageDraw.Draw(im)

    # Bold solid gold vertical accent bar beside the text block.
    d.rectangle(lay["bar_rect"], fill=bk.GOLD + (255,))

    # "ArtaQuest" wordmark (solid gold "Arta" + purple-to-blue gradient "Quest").
    bk.draw_wordmark(im, eb, m["wm_cap"], lay["text_x"], lay["wm_baseline"])

    # Two-line bold headline: "The Social Network" / "for Arts and Sciences".
    d = ImageDraw.Draw(im)
    eb.draw(d, (lay["text_x"], lay["l1_baseline"]), HEADLINE_LINE1,
            m["l1_size"], INK_HEADLINE + (255,), tracking=-0.02)
    bold.draw(d, (lay["text_x"], lay["l2_baseline"]), HEADLINE_LINE2,
              m["l2_size"], INK_SUBHEAD + (255,), tracking=-0.015)

    return im.convert("RGB")


# ═══════════════════════════════════════════════════════════════════════════
# Platform composite mockups (prove zero overlap / cropping)
# ═══════════════════════════════════════════════════════════════════════════
def _circle_avatar(logo_im, diameter, border_px, border_rgb=(255, 255, 255)):
    """Return an RGBA circular avatar with a crisp outer ring border."""
    total = diameter + 2 * border_px
    out = Image.new("RGBA", (total, total), (0, 0, 0, 0))
    d = ImageDraw.Draw(out)
    d.ellipse([0, 0, total - 1, total - 1], fill=border_rgb + (255,))

    inner = logo_im.resize((diameter, diameter), Image.Resampling.LANCZOS).convert("RGBA")
    mask = Image.new("L", (diameter, diameter), 0)
    ImageDraw.Draw(mask).ellipse([0, 0, diameter - 1, diameter - 1], fill=255)
    out.paste(inner, (border_px, border_px), mask)
    return out


def _square_avatar(logo_im, side, border_px, border_rgb=(255, 255, 255)):
    """Return an RGBA square avatar with a crisp outer border (LinkedIn style)."""
    total = side + 2 * border_px
    out = Image.new("RGBA", (total, total), border_rgb + (255,))
    inner = logo_im.resize((side, side), Image.Resampling.LANCZOS).convert("RGBA")
    out.paste(inner, (border_px, border_px))
    return out


def _draw_mockup_label(im, text, xy, face=None, size=14, fill=(90, 102, 118), center_x=None):
    d = ImageDraw.Draw(im)
    x, y = xy
    if center_x is not None and face is not None:
        x = center_x - face.run_width(text, size, 0.0) / 2.0
    if face is not None:
        face.draw(d, (x, y), text, size, fill + (255,), tracking=0.0)
    else:
        d.text((x, y), text, fill=fill)


def render_mockup_linkedin_desktop(cover_1128, logo_im, eb=None, med=None):
    """LinkedIn desktop company page composite (1128x320): square logo over lower-left."""
    w, cover_h, card_h = 1128, 191, 129
    im = Image.new("RGBA", (w, cover_h + card_h), (255, 255, 255, 255))
    cover = cover_1128.resize((w, cover_h), Image.Resampling.LANCZOS).convert("RGBA")
    im.paste(cover, (0, 0))

    # LinkedIn desktop: 112x112 logo (+ 4px white frame) at (24, 108), overlapping bottom ~43% of cover.
    av = _square_avatar(logo_im, 112, 4)
    im.alpha_composite(av, (24, 108))

    _draw_mockup_label(im, "ArtaQuest", (28, 260), face=eb, size=24, fill=(25, 25, 25))
    _draw_mockup_label(im, HEADLINE + "  |  LinkedIn Desktop Preview", (28, 286),
                       face=med, size=14, fill=(90, 102, 118))
    return im.convert("RGB")


def render_mockup_linkedin_mobile(cover_1128, logo_im, eb=None, med=None):
    """LinkedIn mobile company page composite (430x230): square logo over lower-left."""
    w = 430
    cover_h = int(round(w * 191 / 1128))   # 73 px
    card_h = 157
    im = Image.new("RGBA", (w, cover_h + card_h), (255, 255, 255, 255))
    cover = cover_1128.resize((w, cover_h), Image.Resampling.LANCZOS).convert("RGBA")
    im.paste(cover, (0, 0))

    # LinkedIn mobile: 76x76 logo (+ 3px white frame) at (16, 36), overlapping lower half & ~23% width.
    av = _square_avatar(logo_im, 76, 3)
    im.alpha_composite(av, (16, 36))

    _draw_mockup_label(im, "ArtaQuest", (18, 150), face=eb, size=20, fill=(25, 25, 25))
    _draw_mockup_label(im, HEADLINE, (18, 174), face=med, size=12, fill=(70, 82, 98))
    _draw_mockup_label(im, "LinkedIn Mobile Preview (430px)", (18, 196),
                       face=med, size=11, fill=(115, 126, 140))
    return im.convert("RGB")


def render_mockup_facebook_desktop(cover_1640, logo_im, eb=None, med=None):
    """Facebook desktop page composite (820x440): circular profile pic over lower-left."""
    w, cover_h, card_h = 820, 312, 128
    im = Image.new("RGBA", (w, cover_h + card_h), (255, 255, 255, 255))
    cover = cover_1640.resize((w, cover_h), Image.Resampling.LANCZOS).convert("RGBA")
    im.paste(cover, (0, 0))

    # Facebook desktop: 168px circle (+ 4px white ring = 176px) at (24, 190).
    av = _circle_avatar(logo_im, 168, 4)
    im.alpha_composite(av, (24, 190))

    _draw_mockup_label(im, "ArtaQuest", (218, 364), face=eb, size=28, fill=(25, 25, 25))
    _draw_mockup_label(im, HEADLINE + "  |  Facebook Desktop Preview", (218, 392),
                       face=med, size=14, fill=(90, 102, 118))
    return im.convert("RGB")


def render_mockup_facebook_mobile(cover_1640, logo_im, eb=None, med=None):
    """Facebook mobile page composite (430x380): 16:9 side-crop + bottom-centre circular avatar."""
    w, cover_h, card_h = 430, 242, 138
    im = Image.new("RGBA", (w, cover_h + card_h), (255, 255, 255, 255))

    # Mobile center-crops 1640x624 to 16:9 -> x in [265, 1375].
    crop_x1, crop_x2 = FACEBOOK_MOBILE_CROP_X
    cropped = cover_1640.crop((crop_x1, 0, crop_x2, cover_1640.height))
    cover = cropped.resize((w, cover_h), Image.Resampling.LANCZOS).convert("RGBA")
    im.paste(cover, (0, 0))

    # Facebook mobile: 136px circle (+ 4px white ring = 144px) centered at bottom of cover.
    av = _circle_avatar(logo_im, 136, 4)
    im.alpha_composite(av, ((w - av.width) // 2, 158))

    _draw_mockup_label(im, "ArtaQuest", (152, 330), face=eb, size=22, fill=(25, 25, 25),
                       center_x=w / 2.0)
    _draw_mockup_label(im, "Facebook Mobile Preview (16:9 crop)", (104, 354),
                       face=med, size=12, fill=(90, 102, 118), center_x=w / 2.0)
    return im.convert("RGB")


# ═══════════════════════════════════════════════════════════════════════════
def main():
    if Image is None or bk.TTFont is None:
        sys.exit("social-company-art.py requires Pillow and fontTools to generate PNGs.")
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument("--cache", default=os.path.join(HERE, ".brand-cache"),
                    help="where the Montserrat instances live (gitignored)")
    ap.add_argument("--font", default=None, help="Montserrat[wght].ttf (fetched if absent)")
    ap.add_argument("--out", default=os.path.dirname(HERE), help="theme directory to write into")
    a = ap.parse_args()

    os.makedirs(a.cache, exist_ok=True)
    font = a.font or os.path.join(a.cache, "Montserrat[wght].ttf")
    if not os.path.exists(font):
        import urllib.request
        url = ("https://raw.githubusercontent.com/google/fonts/main/ofl/montserrat/"
               "Montserrat%5Bwght%5D.ttf")
        print("fetching Montserrat (OFL-1.1) -> %s" % font)
        try:
            with urllib.request.urlopen(url, timeout=60) as r:
                data = r.read()
            with open(font, "wb") as fh:
                fh.write(data)
        except Exception as e:
            sys.exit("could not fetch the font (%s). Pass --font <Montserrat[wght].ttf>." % e)

    eb = bk.Face(font, 800, a.cache)
    bold = bk.Face(font, 700, a.cache)
    med = bk.Face(font, 500, a.cache)

    out_dir = os.path.join(a.out, "assets", "brand", "social")
    os.makedirs(out_dir, exist_ok=True)

    def save_png(im, name):
        path = os.path.join(out_dir, name)
        im.save(path, "PNG", optimize=True)
        print("  %-44s %7d B  %sx%s" % (name, os.path.getsize(path), *im.size))
        return im

    print("company page art — LinkedIn & Facebook (#347)")
    li_logo_400 = save_png(minimal_logo(400), "linkedin-logo-400.png")
    save_png(minimal_logo(1024), "linkedin-logo-1024.png")

    li_cover_1128 = save_png(
        render_banner(1128, 191, scale_box(LINKEDIN_SAFE_FRAC, 1128, 191), eb, bold),
        "linkedin-cover-1128x191.png",
    )
    save_png(
        render_banner(2256, 382, scale_box(LINKEDIN_SAFE_FRAC, 2256, 382), eb, bold),
        "linkedin-cover-2256x382.png",
    )

    fb_profile = save_png(minimal_logo(1080), "facebook-profile-1080.png")
    fb_cover = save_png(
        render_banner(FACEBOOK_W, FACEBOOK_H, FACEBOOK_SAFE_BOX, eb, bold),
        "facebook-cover-1640x624.png",
    )

    print("platform composite mockups")
    save_png(render_mockup_linkedin_desktop(li_cover_1128, li_logo_400, eb, med),
             "mockup-linkedin-desktop.png")
    save_png(render_mockup_linkedin_mobile(li_cover_1128, li_logo_400, eb, med),
             "mockup-linkedin-mobile.png")
    save_png(render_mockup_facebook_desktop(fb_cover, fb_profile, eb, med),
             "mockup-facebook-desktop.png")
    save_png(render_mockup_facebook_mobile(fb_cover, fb_profile, eb, med),
             "mockup-facebook-mobile.png")


if __name__ == "__main__":
    main()
