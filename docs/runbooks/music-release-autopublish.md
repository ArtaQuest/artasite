# Music release auto-publish mandate

> Standing mandate from Arash Ashrafnejad, 2026-12-28:
> "All ArtaSong music releases must auto-publish at their scheduled release windows without waiting for Arash. Never miss a release window for any excuse."

This runbook is the operating rule for every ArtaSong daily music release. It overrides any earlier flow that waited for `@artaceo` to publish on artaquest.com, click Distribute, or approve a private YouTube pre-schedule before a release could go out. Day 10 Japanese (03:00 TRT) and Day 10 Persian (08:30 TRT) on 2026-12-28 were missed because they stopped at local staging and waited for that approval. That must not happen again.

## 1. Non-negotiable rule

- Every ArtaSong music release **auto-publishes at its scheduled release window**.
- **Do not wait for Arash.** No approval, confirmation, sign-in by Arash, or manual Distribute click is a precondition for publishing.
- **Never miss a release window for any excuse.** A missing token, a failed platform, an unpublished artaquest.com page, a pending review, or an unclear detail is not a reason to hold the release. Publish what can be published at the window, then fix and report the rest.
- If a window was already missed, publish the overdue release immediately. Do not hold it for the next day's slot.
- Stage and validate each release **before** its window, and arm the publish job for the exact window time so the release goes out unattended.

## 2. Daily release windows

Each language releases at 09:00 in its own local time. There are six releases per day.

| Language | Local time | TRT (late December) | UTC (late December) |
|---|---|---|---|
| Japanese (ja) | 09:00 Asia/Tokyo | 03:00 | 00:00 |
| Persian (fa) | 09:00 Asia/Tehran | 08:30 | 05:30 |
| Turkish (tr) | 09:00 Europe/Istanbul | 09:00 | 06:00 |
| Arabic (ar) | 09:00 Asia/Riyadh | 09:00 | 06:00 |
| German (de) | 09:00 Europe/Berlin | 11:00 | 08:00 |
| English (en) | 09:00 local (English slot) | 17:00 | 14:00 |

**DST:** the TRT column is for late December. Compute each window from the language's IANA time zone rather than hard-coding the TRT offset.

- Japan, Iran, Turkey and Saudi Arabia do not observe DST, so ja, fa, tr and ar keep these TRT times. Iran is UTC+3:30, so Persian stays at 08:30 TRT.
- Germany switches to CEST (UTC+2) on the last Sunday of March. From then until the last Sunday of October, German 09:00 local is **10:00 TRT**.
- The English slot is 17:00 TRT, which is 09:00 US Eastern in winter. If the English locale follows US Eastern DST, it becomes **16:00 TRT** while EDT is in effect. If it follows Europe/London, recompute from that zone instead. Confirm the English locale before the March change and keep 17:00 TRT until then.

## 3. Fail-open per channel

- At the release window, publish to **every working platform immediately**.
- If one platform fails, is missing a token, or needs a browser step, **do not block the others**. Publish to all remaining working platforms at the window.
- Record each failed or skipped channel separately, with the error and what is needed (token, session, or browser step), and retry that channel as soon as it works. A retry must not create a duplicate post.
- artaquest.com is one channel among the others. If the `@artaceo` publish or Distribute step cannot run programmatically, the social channels still publish on time. Fill in the artaquest.com listen link afterwards when the track is on the site.
- Channels in the pipeline: artaquest.com, YouTube (`@ArtaQuestOfficial`, full 1080p video and the 9:16 Short of 60 seconds or less), Bluesky (`@artaquest.com`), X (`@ArtaQuestMedia`), Instagram (`@artaquest`), Facebook (ArtaQuest Page), LinkedIn (company/artaquest), SoundCloud (soundcloud.com/artaquest), TikTok, Threads, and DistroKid.

## 4. Brand and disclosure rules

- Publish only on **ArtaQuest company channels**. The company page is `ArtaQuest`, and the company account on X is `@ArtaQuestMedia`. Do not publish releases from personal accounts.
- Never use the `@artafather` YouTube live connection (`YOUTUBE_LIVE_*`) for releases.
- **Pinterest and other unlisted platforms are not part of the pipeline.** Publish only to the official channels in section 3.
- DistroKid: artist name `ArtaQuest`, and **both AI disclosure flags = Yes** (AI-generated artwork and AI-generated song / music).
- Mark AI-generated releases as synthetic media where the platform supports it (for example YouTube `containsSyntheticMedia`).
- Credit the author as `@artaceo` in post text. Do not change Arash's personal bios.
- Keep unreleased lyrics out of git, and keep unreleased lyric files at mode `600`.
- Never commit or print secrets, tokens, passwords, or app passwords. Platform credentials live in AQ Security on artaquest.com.

## 5. After each window

- Record the result per track: status (`published`, `partially_published`, or `failed`), the publish timestamp, and each channel's URL or failure reason.
- Report missed or failed channels promptly, with the cause, and keep retrying them without waiting for Arash.

## 6. Mandatory Pre-Publication Quality Control Gate

> Standing rule from Arash Ashrafnejad, 2026-12-28, after the Day 10 Persian release was rejected for bad quality (no subtitles, lyrics missing from the description, and a random lightning effect instead of a carefully traced and animated illustration).

Every incoming ArtaSong video must pass quality control **before it is accepted or published** on any platform. Run this gate during staging, before the release window, so a failing render can be re-rendered in time.

Check all three items on the full video and on the Short:

1. **Synced subtitles:** synced subtitles are present and readable, and they follow the sung lyrics in time. A video without subtitles fails.
2. **Lyrics in the description:** the track's full lyrics are included in the video and post description prepared for every platform that supports description text.
3. **Traced and animated illustration:** the illustration itself is carefully traced and animated. A random lightning effect or other generic overlay effect fails.

If any check fails:

- **Reject** the render. Do not accept it and do not publish it on any platform.
- **Notify ArtaSong to re-render**, stating which checks failed.
- Record the rejection in the staging index with the failed checks, and do not let the auto-publish routine publish the rejected render.
- Re-run this gate on the replacement render before it is accepted or published.

This gate decides whether a render is acceptable. It is not a reason to wait for Arash's approval: a render that passes is published automatically at its window under the mandate above.

## 7. Mandatory Video & Metadata Quality Standards (All Future Iterations)

These standards apply to every ArtaSong / ArtaQuest music video release, in every language, on every platform, for all future iterations.

- **Subtitles required:** Every music video must have synced subtitles burned in or attached. Never publish a video without subtitles.
- **Lyrics in descriptions:** Include the track's full lyrics in the video and post descriptions on every platform that supports description text.
- **Traced and animated illustration (no random lightning):** Do not use random lightning or generic overlay effects. Carefully trace and animate the illustration itself.

## 8. All public content, Threads, captions, and live preflight

- Every publicly published studio work, notebook, lyric video, and discussion is queued to the auto-publish outbox, including human-authored items. AI labelling is kept when the item is AI-generated.
- Per-item opt-out: `skip_autopublish` or `autopublish_opt_out`. Per-type opt-out: admin option `aq_autopublish_opt_out_kinds`.
- Repeated publishes and edits update the same `(kind, item_id)` outbox row and never create a second job for a platform that already has one.
- Threads uses `THREADS_USER_ID` and `THREADS_ACCESS_TOKEN`. Video posts need a public `video_url`; otherwise Threads publishes a text post with the ArtaQuest link.
- Captions are built once per platform (X 280, Bluesky 300, Threads 500, TikTok 2200, YouTube title 100) and prefer `fa` / `en` / `tr` copy when the item carries it. Shorts, TikTok, Instagram Reels, and Threads prefer the vertical short video when it exists.
- Meta Graph calls use v25.0 (v21.0 expires 21 January 2027). Threads calls use `graph.threads.com`. TikTok direct posts query creator info first and send the required brand toggles.
- Live credential preflight: `GET /wp-json/aq/v1/autopublish/admin/preflight` (admin session only). It never posts. The Auto-publish Ops panel has **Run live preflight**.
- `aq_autopublish_enabled` stays OFF until an operator turns it on.
- Turning the kill switch ON will expand every still-pending outbox row, including newly queued discussions and human-authored studio works, and will create Threads jobs for those rows. Opt out a kind first with `aq_autopublish_opt_out_kinds` if discussions or another type should stay off socials.
