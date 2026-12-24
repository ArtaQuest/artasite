#!/usr/bin/env python3
"""Unit tests for the ArtaQuest brand-kit mark and wordmark generator (issues #288, #339).

Verifies the owner spec with Python stdlib only (plus optional Pillow pixel checks
when Pillow is installed):
  1. Vertical mirror symmetry about x = 50 for every vertex in A_OUTER, A_COUNTER,
     and every path emitted by svg_mark() (no off-axis star node).
  2. Smooth horizontal linearGradient on the ring from Rare Purple (#A642FF) on the
     left rim to Azure Blue (#42A6FF) on the right rim, using gradientUnits="userSpaceOnUse".
  3. Solid flat Solar Orange (#FFA642) fill for the centre A and for "Arta", with no
     background rect.
  4. Smooth horizontal linearGradient on "Quest" from Rare Purple (#A642FF) to Azure
     Blue (#42A6FF) using gradientUnits="userSpaceOnUse" across the whole "Quest" run
     (root-space glyph paths with no per-glyph transform reset) in svg_wordmark() and
     svg_lockup(), plus inline SPA boot-screen parity.
  5. Byte-for-byte parity between svg_mark() and the on-disk mark/favicon SVGs, plus
     geometry/gradient sync checks for updated inline SPA marks.
"""
import importlib.util
import os
import re
import unittest
import xml.etree.ElementTree as ET

SVG_NS = "http://www.w3.org/2000/svg"
HERE = os.path.dirname(os.path.abspath(__file__))
THEME_DIR = os.path.dirname(HERE)
REPO_ROOT = os.path.abspath(os.path.join(THEME_DIR, "..", "..", ".."))


def _load_brand_kit():
    path = os.path.join(HERE, "brand-kit.py")
    spec = importlib.util.spec_from_file_location("aq_brand_kit", path)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def _parse_polygon_subpaths(d):
    """Parse M/L/Z SVG path data into a list of closed polygons [(x, y), ...]."""
    subpaths = []
    cur = []
    tokens = re.findall(r"[MLZmlz]|-?\d+(?:\.\d+)?", d)
    i = 0
    cmd = None
    while i < len(tokens):
        tok = tokens[i]
        if tok in "MLZmlz":
            cmd = tok
            i += 1
            if cmd in "Zz":
                if cur:
                    subpaths.append(cur)
                    cur = []
            continue
        if cmd not in ("M", "L"):
            raise AssertionError(f"Unexpected SVG path command {cmd!r} in {d!r}")
        x = float(tokens[i])
        y = float(tokens[i + 1])
        cur.append((x, y))
        i += 2
        if cmd == "M":
            cmd = "L"
    if cur:
        subpaths.append(cur)
    return subpaths


def _is_mirror_symmetric(pts, axis=50.0, tol=1e-6):
    for x, y in pts:
        mx = 2.0 * axis - x
        if not any(abs(ox - mx) <= tol and abs(oy - y) <= tol for ox, oy in pts):
            return False
    return True


class _MockFace:
    """Minimal Face stand-in so svg_wordmark()/svg_lockup() can be tested without fontTools."""
    upem = 1000.0
    cap = 700.0

    def advance(self, _ch):
        return 600.0

    def run_width(self, text, size, tracking):
        adv = sum(self.advance(c) for c in text) / self.upem * size
        return adv + tracking * size * max(0, len(text) - 1)

    def ink(self, _text):
        return (0.72, 0.12)

    def svg_path(self, _ch):
        return "M0 0L500 0L500 700L0 700Z"


class BrandKitMarkTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.bk = _load_brand_kit()

    def test_geometry_constants_are_mirror_symmetric(self):
        self.assertTrue(_is_mirror_symmetric(self.bk.A_OUTER, axis=50.0))
        self.assertTrue(_is_mirror_symmetric(self.bk.A_COUNTER, axis=50.0))
        self.assertAlmostEqual(self.bk.RING_X1 + self.bk.RING_X2, 100.0, places=6)
        self.assertAlmostEqual(
            self.bk.RING_X1,
            round(50.0 - (self.bk.RING_R + self.bk.RING_W / 2.0), 2),
            places=6,
        )
        self.assertFalse(hasattr(self.bk, "STAR_D"), "off-axis star node must be removed")
        self.assertFalse(hasattr(self.bk, "STAR_PTS"), "off-axis star node must be removed")

    def test_transform_svg_path_applies_translate_and_scale(self):
        d = "M-10 0 100 200H300V50Q10 20 30 40C1 2 3 4 5 6Z"
        got = self.bk._transform_svg_path(d, 50.0, 100.0, 0.5, -0.5)
        self.assertEqual(
            got,
            "M45.00 100.00L100.00 0.00H200.00V75.00"
            "Q55.00 90.00 65.00 80.00C50.50 99.00 51.50 98.00 52.50 97.00Z",
        )

    def test_svg_mark_ring_gradient_and_solid_orange_centre(self):
        root = ET.fromstring(self.bk.svg_mark())
        self.assertEqual(root.tag, f"{{{SVG_NS}}}svg")
        self.assertEqual(root.attrib.get("viewBox"), "-9 -9 118 118")
        self.assertEqual(root.attrib.get("fill"), "none")

        # No background rect as a direct child of <svg>.
        direct_rects = [el for el in root if el.tag == f"{{{SVG_NS}}}rect"]
        self.assertEqual(direct_rects, [], "mark must carry no background")

        # Linear gradient: userSpaceOnUse, symmetric horizontal span, purple -> blue.
        grads = root.findall(f".//{{{SVG_NS}}}linearGradient")
        self.assertEqual(len(grads), 1)
        grad = grads[0]
        self.assertEqual(grad.attrib.get("id"), "aq-ring-grad")
        self.assertEqual(grad.attrib.get("gradientUnits"), "userSpaceOnUse")
        x1, x2 = float(grad.attrib["x1"]), float(grad.attrib["x2"])
        y1, y2 = float(grad.attrib["y1"]), float(grad.attrib["y2"])
        self.assertLess(x1, x2)
        self.assertAlmostEqual(x1 + x2, 100.0, places=6)
        self.assertAlmostEqual(y1, y2, places=6)

        stops = grad.findall(f"{{{SVG_NS}}}stop")
        self.assertEqual(len(stops), 2)
        self.assertEqual(stops[0].attrib.get("offset"), "0%")
        self.assertEqual(stops[0].attrib.get("stop-color", "").upper(), "#A642FF")
        self.assertEqual(stops[1].attrib.get("offset"), "100%")
        self.assertEqual(stops[1].attrib.get("stop-color", "").upper(), "#42A6FF")

        # Mask: transparent moat around the symmetric A only (no star moat).
        masks = root.findall(f".//{{{SVG_NS}}}mask")
        self.assertEqual(len(masks), 1)
        mask_paths = masks[0].findall(f"{{{SVG_NS}}}path")
        self.assertEqual(len(mask_paths), 1)
        for poly in _parse_polygon_subpaths(mask_paths[0].attrib["d"]):
            self.assertTrue(_is_mirror_symmetric(poly, axis=50.0))

        # Ring: single continuous centred circle stroking with the linearGradient.
        circles = [el for el in root if el.tag == f"{{{SVG_NS}}}circle"]
        self.assertEqual(len(circles), 1)
        ring = circles[0]
        self.assertAlmostEqual(float(ring.attrib["cx"]), 50.0, places=6)
        self.assertAlmostEqual(float(ring.attrib["cy"]), 50.0, places=6)
        self.assertEqual(ring.attrib.get("stroke"), "url(#aq-ring-grad)")
        self.assertIn("stroke:url(#aq-ring-grad)", ring.attrib.get("style", ""))
        self.assertEqual(ring.attrib.get("mask"), "url(#aq-moat)")

        # Centre A: single direct <path>, solid #FFA642 fill, symmetric outer + counter.
        direct_paths = [el for el in root if el.tag == f"{{{SVG_NS}}}path"]
        self.assertEqual(len(direct_paths), 1, "expected only the symmetric A path")
        a_el = direct_paths[0]
        self.assertEqual(a_el.attrib.get("fill", "").upper(), "#FFA642")
        self.assertNotIn("url(", a_el.attrib.get("fill", ""))
        self.assertIn("FILL:#FFA642", a_el.attrib.get("style", "").upper())
        self.assertEqual(a_el.attrib.get("fill-rule"), "evenodd")
        subpaths = _parse_polygon_subpaths(a_el.attrib["d"])
        self.assertEqual(len(subpaths), 2)
        for poly in subpaths:
            self.assertTrue(_is_mirror_symmetric(poly, axis=50.0))

    def _assert_quest_gradient_and_gold_arta(self, root, grad_id):
        grads = {g.attrib.get("id"): g for g in root.findall(f".//{{{SVG_NS}}}linearGradient")}
        self.assertIn(grad_id, grads)
        qgrad = grads[grad_id]
        self.assertEqual(qgrad.attrib.get("gradientUnits"), "userSpaceOnUse")
        qx1, qx2 = float(qgrad.attrib["x1"]), float(qgrad.attrib["x2"])
        qy1, qy2 = float(qgrad.attrib["y1"]), float(qgrad.attrib["y2"])
        self.assertLess(qx1, qx2)
        self.assertAlmostEqual(qy1, qy2, places=6)
        stops = qgrad.findall(f"{{{SVG_NS}}}stop")
        self.assertEqual(len(stops), 2)
        self.assertEqual(stops[0].attrib.get("offset"), "0%")
        self.assertEqual(stops[0].attrib.get("stop-color", "").upper(), "#A642FF")
        self.assertEqual(stops[1].attrib.get("offset"), "100%")
        self.assertEqual(stops[1].attrib.get("stop-color", "").upper(), "#42A6FF")

        direct_groups = [el for el in root if el.tag == f"{{{SVG_NS}}}g"]
        arta_g = [g for g in direct_groups if g.attrib.get("fill", "").upper() == "#FFA642"]
        quest_g = [g for g in direct_groups if g.attrib.get("fill") == f"url(#{grad_id})"]
        self.assertEqual(len(arta_g), 1, 'expected one solid #FFA642 "Arta" group')
        self.assertEqual(len(quest_g), 1, f'expected one url(#{grad_id}) "Quest" group')
        self.assertIn("FILL:#FFA642", arta_g[0].attrib.get("style", "").upper())
        self.assertIn(f"fill:url(#{grad_id})", quest_g[0].attrib.get("style", ""))
        self.assertEqual(len(arta_g[0].findall(f"{{{SVG_NS}}}path")), 4)

        quest_paths = quest_g[0].findall(f"{{{SVG_NS}}}path")
        self.assertEqual(len(quest_paths), 5)
        all_xs = []
        for p in quest_paths:
            self.assertNotIn(
                "transform",
                p.attrib,
                'Quest glyph paths must be in root user space so userSpaceOnUse spans Q..t',
            )
            for poly in _parse_polygon_subpaths(p.attrib["d"]):
                all_xs.extend(pt[0] for pt in poly)
        self.assertAlmostEqual(min(all_xs), qx1, delta=1.0)
        self.assertLessEqual(max(all_xs), qx2 + 1.0)
        self.assertGreater(max(all_xs) - min(all_xs), (qx2 - qx1) * 0.75)

    def test_svg_wordmark_quest_gradient_and_solid_gold_arta(self):
        root = ET.fromstring(self.bk.svg_wordmark(_MockFace()))
        direct_rects = [el for el in root if el.tag == f"{{{SVG_NS}}}rect"]
        self.assertEqual(direct_rects, [], "wordmark must carry no background")
        self._assert_quest_gradient_and_gold_arta(root, "aqw-quest-grad")

    def test_svg_lockup_uses_aql_ring_and_quest_grads_with_solid_orange(self):
        root = ET.fromstring(self.bk.svg_lockup(_MockFace()))
        grads = {g.attrib.get("id"): g for g in root.findall(f".//{{{SVG_NS}}}linearGradient")}
        self.assertEqual(set(grads.keys()), {"aql-ring-grad", "aql-quest-grad"})
        rgrad = grads["aql-ring-grad"]
        self.assertEqual(rgrad.attrib.get("gradientUnits"), "userSpaceOnUse")
        stops = rgrad.findall(f"{{{SVG_NS}}}stop")
        self.assertEqual(len(stops), 2)
        self.assertEqual(stops[0].attrib.get("stop-color", "").upper(), "#A642FF")
        self.assertEqual(stops[1].attrib.get("stop-color", "").upper(), "#42A6FF")

        circles = root.findall(f".//{{{SVG_NS}}}circle")
        self.assertEqual(len(circles), 1)
        self.assertEqual(circles[0].attrib.get("stroke"), "url(#aql-ring-grad)")
        self.assertIn("stroke:url(#aql-ring-grad)", circles[0].attrib.get("style", ""))

        self._assert_quest_gradient_and_gold_arta(root, "aql-quest-grad")

    def test_on_disk_mark_svgs_match_generator(self):
        expected = self.bk.svg_mark()
        targets = (
            os.path.join(THEME_DIR, "assets", "brand", "artaquest-mark.svg"),
            os.path.join(THEME_DIR, "assets", "favicon.svg"),
            os.path.join(REPO_ROOT, "artaquest-web", "public", "favicon.svg"),
        )
        for path in targets:
            with self.subTest(path=os.path.relpath(path, REPO_ROOT)):
                with open(path, "r", encoding="utf-8") as fh:
                    self.assertEqual(fh.read(), expected)

    def test_inline_spa_marks_and_boot_wordmark_match_spec(self):
        a_full = self.bk.A_OUTER_D + self.bk.A_COUNTER_D
        targets = (
            (
                os.path.join(REPO_ROOT, "artaquest-web", "index.html"),
                "aqbRingGrad",
            ),
            (
                os.path.join(REPO_ROOT, "artaquest-web", "src", "components", "cast", "CastPreview.tsx"),
                "aq-cast-ring-grad",
            ),
        )
        for path, grad_id in targets:
            with self.subTest(path=os.path.relpath(path, REPO_ROOT)):
                with open(path, "r", encoding="utf-8") as fh:
                    src = fh.read()
                self.assertIn(self.bk.A_OUTER_D, src)
                self.assertIn(a_full, src)
                self.assertIn(f'id="{grad_id}"', src)
                self.assertIn('gradientUnits="userSpaceOnUse"', src)
                self.assertIn(f'x1="{self.bk.RING_X1:g}"', src)
                self.assertIn(f'x2="{self.bk.RING_X2:g}"', src)
                self.assertIn(f'stroke="url(#{grad_id})"', src)
                self.assertIn("#A642FF", src.upper())
                self.assertIn("#42A6FF", src.upper())
                self.assertIn("#FFA642", src.upper())
                self.assertNotIn("M43.33", src, "old asymmetric A path must be removed")
                self.assertNotIn("79.42", src, "old off-axis star path must be removed")

        # Boot screen wordmark in artaquest-web/index.html: gold "Arta" + purple->blue "Quest".
        index_html = os.path.join(REPO_ROOT, "artaquest-web", "index.html")
        with open(index_html, "r", encoding="utf-8") as fh:
            src = fh.read()
        self.assertIn('<span style="color:#ffa642">Arta</span>', src)
        self.assertIn("linear-gradient(90deg,#A642FF,#42A6FF)", src)
        self.assertIn("background-clip:text", src)
        self.assertNotIn('<span style="color:#42a6ff">Quest</span>', src)

    def test_on_disk_wordmark_and_lockup_carry_quest_gradient(self):
        # Issue #339: the committed brand files must be regenerated from brand-kit.py,
        # so the on-disk wordmark and lockup carry the purple-to-blue "Quest" gradient.
        for name, grad_id in (("artaquest-wordmark.svg", "aqw-quest-grad"), ("artaquest-lockup.svg", "aql-quest-grad")):
            path = os.path.join(THEME_DIR, "assets", "brand", name)
            with self.subTest(path=os.path.relpath(path, REPO_ROOT)):
                with open(path, "r", encoding="utf-8") as fh:
                    src = fh.read()
                root = ET.fromstring(src)
                grads = [g for g in root.iter() if g.tag.endswith("linearGradient") and g.attrib.get("id") == grad_id]
                self.assertEqual(len(grads), 1, f"{name} must define #{grad_id}")
                self.assertEqual(grads[0].attrib.get("gradientUnits"), "userSpaceOnUse")
                stops = [c.attrib.get("stop-color", "").upper() for c in grads[0] if c.tag.endswith("stop")]
                self.assertEqual(stops[:2], ["#A642FF", "#42A6FF"])
                self.assertIn(f"url(#{grad_id})", src)
                self.assertIn("#FFA642", src.upper())
                groups = [g for g in root if g.tag.endswith("}g")]
                quest = [g for g in groups if g.attrib.get("fill") == f"url(#{grad_id})"]
                self.assertEqual(len(quest), 1, f'{name} must have one "Quest" group filled with #{grad_id}')
                self.assertEqual(len([g for g in groups if g.attrib.get("fill", "").upper() == "#FFA642"]), 1)
                for path_el in quest[0]:
                    self.assertNotIn("transform", path_el.attrib, "Quest glyphs must be in root user space")

    def test_inline_logo_and_boot_template_use_quest_gradient(self):
        # Issue #339: inline wordmarks in the SPA Logo and the theme boot screen match the gradient spec.
        ui = os.path.join(REPO_ROOT, "artaquest-web", "src", "components", "ui.tsx")
        with open(ui, "r", encoding="utf-8") as fh:
            src = fh.read()
        logo = src[src.index("export function Logo("):]
        logo = logo[: logo.index("\n}\n")]
        self.assertIn('color: "var(--color-yang)"', logo)
        self.assertIn("linear-gradient(90deg, #A642FF, #42A6FF)", logo)
        self.assertIn('backgroundClip: "text"', logo)
        self.assertNotIn('color: "var(--color-yin)" }}>{q}', logo)

        tpl = os.path.join(THEME_DIR, "template-aq-app.php")
        with open(tpl, "r", encoding="utf-8") as fh:
            src = fh.read()
        self.assertIn('<span style="color:#ffa642">Arta</span>', src)
        self.assertIn("linear-gradient(90deg,#A642FF,#42A6FF)", src)
        self.assertNotIn('<span style="color:#42a6ff">Quest</span>', src)

    def test_raster_mark_and_gradient_if_pillow_available(self):
        if self.bk.Image is None:
            self.skipTest("Pillow not installed in this environment")
        size = 128
        im = self.bk.mark_rgba(size)
        px = im.load()

        # Corners stay fully transparent (no background).
        for cx, cy in ((0, 0), (size - 1, 0), (0, size - 1), (size - 1, size - 1)):
            self.assertEqual(px[cx, cy][3], 0)

        # Alpha silhouette is mirror-symmetric across the vertical centreline.
        max_alpha_diff = 0
        for y in range(size):
            for x in range(size // 2):
                diff = abs(px[x, y][3] - px[size - 1 - x, y][3])
                if diff > max_alpha_diff:
                    max_alpha_diff = diff
        self.assertLessEqual(max_alpha_diff, 2)

        # Left rim of ring (y=50, x=8.4) is purple; right rim (y=50, x=91.6) is blue.
        span = 100.0 + 2 * self.bk.PAD
        s = size / span
        mid_y = int(round((self.bk.PAD + 50.0) * s))
        left_x = int(round((self.bk.PAD + (50.0 - self.bk.RING_R)) * s))
        right_x = size - 1 - left_x
        lr, lg, lb, la = px[left_x, mid_y]
        rr, rg, rb, ra = px[right_x, mid_y]
        self.assertGreater(la, 240)
        self.assertGreater(ra, 240)
        self.assertGreater(lr, 145)
        self.assertLess(lg, 90)
        self.assertGreater(lb, 240)
        self.assertLess(rr, 90)
        self.assertGreater(rg, 145)
        self.assertGreater(rb, 240)

        # Crossbar centre (x=50, y=64.5) is solid Solar Orange #FFA642.
        bar_x = size // 2
        bar_y = int(round((self.bk.PAD + 64.5) * s))
        self.assertEqual(px[bar_x, bar_y], (255, 166, 66, 255))

        # Horizontal gradient helper used by both ring and "Quest" wordmark.
        grad = self.bk._horiz_gradient_rgba(100, 10, 10.0, 90.0, self.bk.PURPLE, self.bk.BLUE)
        gpx = grad.load()
        self.assertEqual(gpx[0, 5], (166, 66, 255, 255))
        self.assertEqual(gpx[50, 5][:3], (115, 117, 255))
        self.assertEqual(gpx[99, 5], (66, 166, 255, 255))


# Also expose SocialCompanyArtTest (#347) so CI's Brand kit tests step runs both suites.
_social_spec = importlib.util.spec_from_file_location(
    "aq_test_social_company_art", os.path.join(HERE, "test_social_company_art.py")
)
_social_mod = importlib.util.module_from_spec(_social_spec)
_social_spec.loader.exec_module(_social_mod)
SocialCompanyArtTest = _social_mod.SocialCompanyArtTest


if __name__ == "__main__":
    unittest.main()
