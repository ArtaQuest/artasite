/**
 * The official ArtaQuest links — the legal pages and the accounts — as DATA, so the two places that
 * render them cannot drift: the footer (below lg) and the right column's foot (lg+, RightRail.tsx).
 * They moved out of Footer.tsx when the right column took over the footer's job on a wide screen;
 * a component module cannot export plain constants without breaking Fast Refresh.
 */
export const LEGAL: { label: string; href: string }[] = [
  { label: "Code of Conduct", href: "/code-of-conduct/" },
  { label: "Privacy Policy", href: "/privacy-policy/" },
  { label: "Terms & Conditions", href: "/terms-and-conditions/" },
];

export type BrandSocialLink = {
  label: string;
  href: string;
  path: string;
  viewBox?: string;
  key: string;
};

/**
 * The official ArtaQuest accounts (Bluesky, YouTube, Facebook Page, Audiomack).
 * Mirrored by `aq_social_profiles()` in `wp-content/themes/artaquest-theme/includes/aq-seo-schema.php`
 * (the PHP fallback footer and Organization `sameAs`). Cleanly separated from the founder's personal
 * accounts (`FOUNDER_SOCIALS` / `#founder` Person `sameAs`).
 */
export const SOCIALS: BrandSocialLink[] = [
  {
    label: "Bluesky",
    key: "bluesky",
    href: "https://bsky.app/profile/artaquest.com",
    path: "M5.202 2.857C7.954 4.922 10.913 9.11 12 11.358c1.087-2.247 4.046-6.436 6.798-8.501C20.783 1.366 24 .213 24 3.883c0 .732-.42 6.156-.667 7.037-.856 3.061-3.978 3.842-6.755 3.37 4.854.826 6.089 3.562 3.422 6.299-5.065 5.196-7.28-1.304-7.847-2.97-.104-.305-.152-.448-.153-.327 0-.121-.05.022-.153.327-.568 1.666-2.782 8.166-7.847 2.97-2.667-2.737-1.432-5.473 3.422-6.3-2.777.473-5.899-.308-6.755-3.369C.42 10.04 0 4.615 0 3.883c0-3.67 3.217-2.517 5.202-1.026",
  },
  {
    label: "YouTube",
    key: "youtube",
    href: "https://www.youtube.com/@ArtaQuestOfficial",
    path: "M23.498 6.186a3.016 3.016 0 0 0-2.122-2.136C19.505 3.545 12 3.545 12 3.545s-7.505 0-9.377.505A3.017 3.017 0 0 0 .502 6.186C0 8.07 0 12 0 12s0 3.93.502 5.814a3.016 3.016 0 0 0 2.122 2.136c1.871.505 9.376.505 9.376.505s7.505 0 9.377-.505a3.015 3.015 0 0 0 2.122-2.136C24 15.93 24 12 24 12s0-3.93-.502-5.814zM9.545 15.568V8.432L15.818 12l-6.273 3.568z",
  },
  {
    label: "Facebook",
    key: "facebook",
    href: "https://www.facebook.com/profile.php?id=61594732287692",
    path: "M9.101 23.691v-7.98H6.627v-3.667h2.474v-1.58c0-4.085 1.848-5.978 5.858-5.978.401 0 .955.042 1.468.103a8.68 8.68 0 0 1 1.141.195v3.325a8.623 8.623 0 0 0-.653-.036 26.805 26.805 0 0 0-.733-.009c-.707 0-1.259.096-1.675.309a1.686 1.686 0 0 0-.679.622c-.258.42-.374.995-.374 1.752v1.297h3.919l-.386 2.103-.287 1.564h-3.246v8.245C19.396 23.238 24 18.179 24 12.044c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.628 3.874 10.35 9.101 11.647Z",
  },
  {
    label: "Audiomack",
    key: "audiomack",
    href: "https://audiomack.com/artaquest",
    path: "M12 2.5a1 1 0 0 1 1 1v17a1 1 0 1 1-2 0v-17a1 1 0 0 1 1-1Zm4 3a1 1 0 0 1 1 1v11a1 1 0 1 1-2 0v-11a1 1 0 0 1 1-1Zm-8 1.5a1 1 0 0 1 1 1v8a1 1 0 1 1-2 0v-8a1 1 0 0 1 1-1Zm12 1.5a1 1 0 0 1 1 1v5a1 1 0 1 1-2 0v-5a1 1 0 0 1 1-1Zm-16 1a1 1 0 0 1 1 1v3a1 1 0 1 1-2 0v-3a1 1 0 0 1 1-1Z",
  },
];

/**
 * Canonical founder / personal (ArtaCEO — Arash Ashrafnejad) social accounts.
 * Mirrored by `aq_founder_same_as()` in `aq-seo-schema.php` and kept separate from `SOCIALS`.
 */
export const FOUNDER_SOCIALS: { label: string; key: string; href: string }[] = [
  { label: "Instagram", key: "instagram", href: "https://www.instagram.com/artaceo/" },
  { label: "X", key: "x", href: "https://x.com/ArtaCEO" },
  { label: "Bluesky", key: "bluesky", href: "https://bsky.app/profile/arta-ceo.bsky.social" },
  { label: "TikTok", key: "tiktok", href: "https://www.tiktok.com/@artaceo" },
  { label: "SoundCloud", key: "soundcloud", href: "https://soundcloud.com/artaceo" },
  { label: "LinkedIn", key: "linkedin", href: "https://www.linkedin.com/in/artafather/" },
];
