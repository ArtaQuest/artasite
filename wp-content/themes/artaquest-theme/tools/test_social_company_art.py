#!/usr/bin/env python3
"""Unit tests for the LinkedIn and Facebook company page art generator (issue #347).

Runs with Python stdlib only (plus optional Pillow pixel/compositing checks when
Pillow is installed) so CI verifies every invariant on every push:
  1. Exact headline copy: "The Social Network for Arts and Sciences" (singular
     "Network", plural "Sciences").
  2. No background circles anywhere in the generator (never calls orbit_rings).
  3. Minimalistic flat-dark logo geometry fits safely inside Facebook's inscribed
     circle with >10% radial margin.
  4. LinkedIn 1128x191 and 2256x382 layouts keep the gold bar, wordmark, and both
     headline lines strictly inside the safe box and 100% clear of the lower-left
     logo overlap zones on both desktop and mobile (including compact canvases
     where the 4px bar_w floor kicks in).
  5. Facebook 1640x624 layout keeps all content strictly inside the mobile 16:9
     horizontal crop and 100% clear of both desktop (lower-left) and mobile
     (bottom-centre) circular avatar overlap zones.
  6. Every file in OUTPUT_FILES exists under assets/brand/social/ with a valid
     PNG signature and exact expected (width, height) parsed from its IHDR chunk.
  7. Optional Pillow pixel verification for flat dark logo corners, exact
     mirror-symmetry on 1080x1080, and all 4 composite mockups.
"""
import importlib.util
import os
import struct
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))

EXPECTED_DIMENSIONS = {
    "linkedin-logo-400.png": (400, 400),
    "linkedin-logo-1024.png": (1024, 1024),
    "linkedin-cover-1128x191.png": (1128, 191),
    "linkedin-cover-2256x382.png": (2256, 382),
    "facebook-profile-1080.png": (1080, 1080),
    "facebook-cover-1640x624.png": (1640, 624),
    "mockup-linkedin-desktop.png": (1128, 320),
    "mockup-linkedin-mobile.png": (430, 230),
    "mockup-facebook-desktop.png": (820, 440),
    "mockup-facebook-mobile.png": (430, 380),
}


def _load_social_art():
    path = os.path.join(HERE, "social-company-art.py")
    spec = importlib.util.spec_from_file_location("aq_social_company_art", path)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


class _MockFace:
    """Minimal Face stand-in for stdlib-only layout and safe-area verification."""
    upem = 1000.0
    cap = 700.0

    def advance(self, ch):
        return 320.0 if ch == " " else 620.0

    def run_width(self, text, size, tracking):
        adv = sum(self.advance(c) for c in text) / self.upem * size
        return adv + tracking * size * max(0, len(text) - 1)

    def ink(self, _text):
        return (0.72, 0.12)


class SocialCompanyArtTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.sa = _load_social_art()

    def test_exact_headline_copy(self):
        self.assertEqual(self.sa.HEADLINE, "The Social Network for Arts and Sciences")
        self.assertEqual(
            f"{self.sa.HEADLINE_LINE1} {self.sa.HEADLINE_LINE2}",
            "The Social Network for Arts and Sciences",
        )
        self.assertIn("Network", self.sa.HEADLINE)
        self.assertNotIn("Networks", self.sa.HEADLINE)
        self.assertIn("Sciences", self.sa.HEADLINE)

    def test_no_background_circles_or_orbit_rings(self):
        src_path = os.path.join(HERE, "social-company-art.py")
        with open(src_path, "r", encoding="utf-8") as fh:
            src = fh.read()
        self.assertNotIn("orbit_rings(", src, "company page art must not draw orbit rings")

    def test_minimal_logo_stays_inside_inscribed_circle(self):
        # Inscribed circle radius is 0.50 of square side; keep >10% radial margin.
        max_r = self.sa.max_mark_radius_fraction()
        self.assertLess(max_r, 0.40)
        self.assertGreater(max_r, 0.30)
        self.assertEqual(self.sa.FLAT_DARK, self.sa.bk.SPACE[1])

    def test_linkedin_covers_clear_lower_left_logo_zones(self):
        face = _MockFace()
        for w, h in ((1128, 191), (2256, 382)):
            with self.subTest(size=f"{w}x{h}"):
                safe = self.sa.scale_box(self.sa.LINKEDIN_SAFE_FRAC, w, h)
                lay = self.sa.compute_banner_layout(w, h, safe, face, face)
                cr = lay["content_rect"]

                # Strictly inside safe area (clear of left 25%+ and edges).
                self.assertGreaterEqual(cr[0], safe[0])
                self.assertGreaterEqual(cr[1], safe[1])
                self.assertLessEqual(cr[2], safe[2])
                self.assertLessEqual(cr[3], safe[3])
                self.assertGreater(lay["bar_rect"][0], 0.25 * w)

                # Zero overlap with desktop and mobile lower-left logo zones.
                desk_logo = self.sa.scale_box(self.sa.LINKEDIN_DESKTOP_LOGO_FRAC, w, h)
                mob_logo = self.sa.scale_box(self.sa.LINKEDIN_MOBILE_LOGO_FRAC, w, h)
                for name in ("bar_rect", "wm_rect", "l1_rect", "l2_rect", "content_rect"):
                    self.assertFalse(
                        self.sa.boxes_overlap(lay[name], desk_logo),
                        f"{name} overlaps LinkedIn desktop logo zone at {w}x{h}",
                    )
                    self.assertFalse(
                        self.sa.boxes_overlap(lay[name], mob_logo),
                        f"{name} overlaps LinkedIn mobile logo zone at {w}x{h}",
                    )

    def test_compact_canvas_layout_respects_safe_box(self):
        # Exercises the non-linear 4px bar_w floor (h_cap < 18.2) to ensure content_rect
        # still fits strictly inside safe_box.
        face = _MockFace()
        safe = (20.0, 6.0, 120.0, 54.0)
        lay = self.sa.compute_banner_layout(140, 60, safe, face, face)
        cr = lay["content_rect"]
        self.assertGreaterEqual(cr[0], safe[0])
        self.assertGreaterEqual(cr[1], safe[1])
        self.assertLessEqual(cr[2], safe[2])
        self.assertLessEqual(cr[3], safe[3])

    def test_facebook_cover_clears_desktop_and_mobile_crops_and_avatars(self):
        face = _MockFace()
        w, h = self.sa.FACEBOOK_W, self.sa.FACEBOOK_H
        safe = self.sa.FACEBOOK_SAFE_BOX
        lay = self.sa.compute_banner_layout(w, h, safe, face, face)
        cr = lay["content_rect"]

        # Strictly inside intersection safe box.
        self.assertGreaterEqual(cr[0], safe[0])
        self.assertGreaterEqual(cr[1], safe[1])
        self.assertLessEqual(cr[2], safe[2])
        self.assertLessEqual(cr[3], safe[3])

        # Strictly inside mobile 16:9 horizontal crop with >= 40px side margin.
        mob_x1, mob_x2 = self.sa.FACEBOOK_MOBILE_CROP_X
        self.assertGreaterEqual(cr[0], mob_x1 + 40)
        self.assertLessEqual(cr[2], mob_x2 - 40)

        # Zero overlap with desktop lower-left avatar or mobile bottom-centre avatar.
        for name in ("bar_rect", "wm_rect", "l1_rect", "l2_rect", "content_rect"):
            self.assertFalse(
                self.sa.boxes_overlap(lay[name], self.sa.FACEBOOK_DESKTOP_LOGO_BOX),
                f"{name} overlaps Facebook desktop avatar zone",
            )
            self.assertFalse(
                self.sa.boxes_overlap(lay[name], self.sa.FACEBOOK_MOBILE_LOGO_BOX),
                f"{name} overlaps Facebook mobile bottom-centre avatar zone",
            )

    def test_output_manifest_contains_required_assets_and_mockups(self):
        self.assertEqual(set(self.sa.OUTPUT_FILES), set(EXPECTED_DIMENSIONS.keys()))

    def test_committed_pngs_exist_with_valid_ihdr_dimensions(self):
        social_dir = os.path.join(os.path.dirname(HERE), "assets", "brand", "social")
        png_sig = b"\x89PNG\r\n\x1a\n"
        for name, expected_size in EXPECTED_DIMENSIONS.items():
            path = os.path.join(social_dir, name)
            with self.subTest(file=name):
                self.assertTrue(os.path.isfile(path), f"missing generated PNG: {path}")
                with open(path, "rb") as fh:
                    header = fh.read(24)
                self.assertEqual(len(header), 24, f"truncated PNG header in {name}")
                self.assertEqual(header[:8], png_sig, f"invalid PNG signature in {name}")
                self.assertEqual(header[12:16], b"IHDR", f"missing IHDR chunk in {name}")
                w, h = struct.unpack(">II", header[16:24])
                self.assertEqual((w, h), expected_size, f"wrong PNG dimensions for {name}")

    def test_raster_minimal_logo_and_mockups_if_pillow_available(self):
        if self.sa.Image is None:
            self.skipTest("Pillow not installed in this environment")

        # Minimal logo: flat dark background, no orbit rings or corner arcs.
        logo = self.sa.minimal_logo(400)
        self.assertEqual(logo.size, (400, 400))
        px = logo.load()
        for pt in ((0, 0), (399, 0), (0, 399), (399, 399), (200, 4), (4, 200), (395, 200), (200, 395)):
            self.assertEqual(px[pt], self.sa.FLAT_DARK, f"expected flat dark at {pt}")

        # 1080x1080 logo parity check: equal left/right dark margins around the mark.
        logo_1080 = self.sa.minimal_logo(1080)
        self.assertEqual(logo_1080.size, (1080, 1080))
        p1080 = logo_1080.load()
        non_bg_xs = [x for x in range(1080) if p1080[x, 540] != self.sa.FLAT_DARK]
        self.assertTrue(non_bg_xs)
        self.assertEqual(non_bg_xs[0], 1079 - non_bg_xs[-1])

        # Mockup composites produce expected sizes.
        dummy_li = self.sa.bk.space_bg(1128, 191).convert("RGB")
        dummy_fb = self.sa.bk.space_bg(1640, 624).convert("RGB")
        self.assertEqual(self.sa.render_mockup_linkedin_desktop(dummy_li, logo).size, (1128, 320))
        self.assertEqual(self.sa.render_mockup_linkedin_mobile(dummy_li, logo).size, (430, 230))
        self.assertEqual(self.sa.render_mockup_facebook_desktop(dummy_fb, logo).size, (820, 440))
        self.assertEqual(self.sa.render_mockup_facebook_mobile(dummy_fb, logo).size, (430, 380))


if __name__ == "__main__":
    unittest.main()
