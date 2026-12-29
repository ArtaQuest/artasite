import { lazy, Suspense, useEffect, useRef, useState } from "react";
import { DobWheel } from "../components/DobWheel";
import { checkUsername, currentUser, getDashboard, getCourseCards, isLoggedIn, localePath, LANGS_MAX, postProfileUpdate, CATEGORY_MAX, type CourseCard, type Dashboard, type Social, type UsernameCheck } from "../lib/wp";
import { SOCIAL_FIELDS, WEBSITE_FIELD } from "../lib/socials";
import { SocialIcon } from "../components/SocialLinks";
import { SocialOrder, PROFILE_SHOW } from "../components/SocialOrder";
import { Sessions, Funds, BURSARY_GROUPS, Account as AccountApi, ApiError, ApiTokens, KaggleIds, Passkeys, ShellAccount, UsageApi, myParticipation, type PasskeyItem, type ApiTokenItem, type ApiTokenScope, type KaggleIdItem, type SessionItem, type ShellInfo, type ShellKey, type UsageInfo, type BursaryResult, type BursaryStatus, type ShareKit , type Footprint } from "../lib/api";
import { signOut } from "../lib/auth";
import { VerifyApi, fileToImage, prepareProfilePhoto, triggerAvatarMlHooks, type EdgeFaceCheckTelemetry, type VerifyStatus } from "../lib/verify";
import { shouldAutoCropPhotoKind } from "../lib/face-autocrop";
import { AvatarCropPreview } from "../components/AvatarCropPreview";
import { BlueCheck } from "../components/BlueCheck";
import { Avatar, Button, Card, CertBadge, Chip, ErrorNote, Field, Input, Pill, Select, SignInGate, StatusNote, Textarea } from "../components/ui";
import { formatHappyPercent, HAPPY_UPDATED_EVENT, happyProps, isHappyScored, type HappyUpdatedDetail } from "../components/happy-ring";
import { setHappyOptOut } from "../lib/happy-api";
import { availableLangs } from "../lib/i18n";
import CitySelect from "../components/CitySelect";
import { cityLabel } from "../lib/api";
import { nameClass } from "../lib/fmt";
import { AD_LABEL_MAX, AD_URL_MAX, validateProfileAdDraft } from "./profile-ad";
import { PROFILE_NAME_MAX, profileNamesPatch, resolveProfileName } from "../lib/profile-names";
import { FacePrintToggle } from "../components/FacePrintToggle";
import { LiveSelfieCapture } from "../components/LiveSelfieCapture";
import { runEdgeIdPreCheck, type EdgeIdPreCheckResult } from "../lib/id-verify-edge";

/** code → LangMeta, built once: the picker and the chips both resolve names, and availableLangs()
 *  rebuilds an array of 132 on every call. */
const LANG_BY_CODE: Record<string, { code: string; native: string; name: string; dir: "ltr" | "rtl" }> =
  Object.fromEntries(availableLangs().map((l) => [l.code, l]));


function Stat({ label, value, sub }: { label: string; value: string; sub?: string }) {
  return (
    <Card className="px-5 py-4">
      <div className="text-[24px] font-bold leading-none text-ink">{value}</div>
      <div className="mt-1.5 text-[13px] font-semibold text-ink-2">{label}</div>
      {sub ? <div className="mt-0.5 text-[12px] text-ink-3">{sub}</div> : null}
    </Card>
  );
}

// Inline profile editor — replaces the old /wp-admin/profile.php link (no WP UI).
function SettingsForm({ user, onSaved }: { user: Dashboard["user"]; onSaved: (name: string, bio: string, slug?: string, ad?: { adLabel?: string; adUrl?: string }, names?: { nameLtr?: string; nameRtl?: string }) => void }) {
  const [name, setName] = useState(user.name);
  const [nameLtr, setNameLtr] = useState(user.nameLtr || "");
  const [nameRtl, setNameRtl] = useState(user.nameRtl || "");
  const [savedNameLtr, setSavedNameLtr] = useState(user.nameLtr || "");
  const [savedNameRtl, setSavedNameRtl] = useState(user.nameRtl || "");
  const [bio, setBio] = useState(user.bio || "");
  // Held as its own state per network, so a member editing one field cannot disturb another and a
  // rejected value stays on screen to be corrected rather than being thrown away. Seeded from the
  // HANDLES the server returns (`socials`), not from URLs: the form shows "artafather", the server
  // builds the address.
  const savedSocials = (list?: Social[]) => {
    const by = Object.fromEntries((list ?? []).map((x) => [x.key, x.handle]));
    return Object.fromEntries([WEBSITE_FIELD, ...SOCIAL_FIELDS].map((f) => [f.key, by[f.key] ?? ""]));
  };
  const [initialLinks, setInitialLinks] = useState<Record<string, string>>(() => savedSocials(user.socials));
  const [links, setLinks] = useState<Record<string, string>>(() => savedSocials(user.socials));
  // THE MEMBER'S ICON ORDER. The server returns `socials` already in it (their saved order, then the
  // default network-size ranking), so the keys in that order ARE the saved order. `order` is what is
  // being edited; networks filled in since are appended in ranking order (see liveOrder).
  const serverOrder = (list?: Social[]) => (list ?? []).map((x) => x.key).filter((k) => k !== WEBSITE_FIELD.key);
  const [savedOrder, setSavedOrder] = useState<string[]>(() => serverOrder(user.socials));
  const [order, setOrder] = useState<string[]>(() => serverOrder(user.socials));
  const [ordering, setOrdering] = useState(false);
  const filledKeys = SOCIAL_FIELDS.filter((f) => (links[f.key] || "").trim()).map((f) => f.key);
  const liveOrder = [...order.filter((k) => filledKeys.includes(k)), ...filledKeys.filter((k) => !order.includes(k))];
  const savedLive = [...savedOrder.filter((k) => filledKeys.includes(k)), ...filledKeys.filter((k) => !savedOrder.includes(k))];
  const orderDirty = liveOrder.join(",") !== savedLive.join(",");
  const isDefaultOrder = liveOrder.join(",") === filledKeys.join(","); // filledKeys is in ranking order
  // The editor lists the networks in the SAVED order too (not the live one, so a row never jumps
  // away from the field being typed in), then the rest by ranking.
  const fieldsInOrder = [
    ...savedOrder.map((k) => SOCIAL_FIELDS.find((f) => f.key === k)).filter((f): f is (typeof SOCIAL_FIELDS)[number] => !!f),
    ...SOCIAL_FIELDS.filter((f) => !savedOrder.includes(f.key)),
  ];
  // The networks list folds: the ones already filled in, plus the first few, until the member asks
  // for all of them — thirty-four inputs at once is a form to endure, on a phone most of all.
  const [allNets, setAllNets] = useState(false);
  const [category, setCategory] = useState(user.category || "");
  const [location, setLocation] = useState(user.location || "");
  const [langs, setLangs] = useState<string[]>(() => user.languages ?? []);
  const [adLabel, setAdLabel] = useState(user.adLabel || "");
  const [adUrl, setAdUrl] = useState(user.adUrl || "");
  const [savedAdLabel, setSavedAdLabel] = useState(user.adLabel || "");
  const [savedAdUrl, setSavedAdUrl] = useState(user.adUrl || "");
  const [username, setUsername] = useState(user.slug || "");
  const [check, setCheck] = useState<UsernameCheck | null>(null); // live availability of a NEW handle
  const [saving, setSaving] = useState(false);
  const [msg, setMsg] = useState("");
  const usernameChanged = username !== (user.slug || "") && username !== "";
  const linksDirty = [WEBSITE_FIELD, ...SOCIAL_FIELDS].some(({ key: k }) => (links[k] || "").trim() !== (initialLinks[k] || ""));
  const adDirty = adLabel.trim() !== savedAdLabel || adUrl.trim() !== savedAdUrl;
  // Each name is tracked on its own, so saving only the RTL name never writes the LTR fallback (#345).
  const namePatch = profileNamesPatch(nameLtr, nameRtl, savedNameLtr, savedNameRtl);
  const namesDirty = namePatch.namesDirty;
  const adDraftError = adDirty ? validateProfileAdDraft(adLabel, adUrl) : null;
  const dirty = name.trim() !== user.name || bio !== (user.bio || "") || usernameChanged || linksDirty || orderDirty
    || category !== (user.category || "") || location !== (user.location || "")
    || langs.join(",") !== (user.languages ?? []).join(",")
    || adDirty
    || namesDirty;

  // Debounced live availability check — only while the handle differs from the current one.
  useEffect(() => {
    if (!usernameChanged) { setCheck(null); return; }
    let stale = false;
    setCheck(null); // typing again invalidates the previous verdict
    const t = setTimeout(() => { checkUsername(username).then((r) => { if (!stale) setCheck(r); }); }, 400);
    return () => { stale = true; clearTimeout(t); };
  }, [username, usernameChanged]);

  async function save() {
    if (!name.trim() || saving) return;
    if (usernameChanged && check && !check.available) return; // known-bad handle — keep editing
    if (adDraftError) { setMsg(adDraftError); return; }
    setSaving(true);
    setMsg("");
    try {
      // The order is sent only when the member changed it — and as [] when it is the default ranking,
      // so nobody is pinned to a custom order they never chose.
      const r = await postProfileUpdate(name.trim(), bio, usernameChanged ? username : undefined, links, category.trim(), location.trim(), langs,
        orderDirty ? (isDefaultOrder ? [] : liveOrder) : undefined,
        adDirty ? adLabel.trim() : undefined,
        adDirty ? adUrl.trim() : undefined,
        namePatch.nameLtr,
        namePatch.nameRtl);
      if (!r.ok) { setMsg(r.message || "Could not save — try again"); return; }
      // Adopt the NORMALISED handles: a pasted URL comes back as the handle it names, "artafather"
      // on Bluesky comes back as artafather.bsky.social — the form shows what the profile will show.
      if (r.socials) { const n = savedSocials(r.socials); setLinks(n); setInitialLinks(n); setSavedOrder(serverOrder(r.socials)); setOrder(serverOrder(r.socials)); }
      // Adopt what was STORED, not what was typed: the server trims and caps the location, so a
      // 70-character entry must come back as the 60 the profile will actually show.
      if (r.category !== undefined) setCategory(r.category);
      if (r.location !== undefined) setLocation(r.location);
      if (r.languages !== undefined) setLangs(r.languages);
      if (r.adLabel !== undefined) { setAdLabel(r.adLabel); setSavedAdLabel(r.adLabel); }
      if (r.adUrl !== undefined) { setAdUrl(r.adUrl); setSavedAdUrl(r.adUrl); }
      if (r.nameLtr !== undefined) { setNameLtr(r.nameLtr); setSavedNameLtr(r.nameLtr); }
      if (r.nameRtl !== undefined) { setNameRtl(r.nameRtl); setSavedNameRtl(r.nameRtl); }
      // Adopt what the server actually stored (a simultaneous claim can suffix the handle).
      if (r.slug) setUsername(r.slug);
      onSaved(
        r.name,
        r.bio,
        r.slug,
        r.adLabel !== undefined || r.adUrl !== undefined ? { adLabel: r.adLabel, adUrl: r.adUrl } : undefined,
        r.nameLtr !== undefined || r.nameRtl !== undefined ? { nameLtr: r.nameLtr, nameRtl: r.nameRtl } : undefined,
      );
      setMsg("Saved");
    } catch {
      setMsg("Could not save — try again");
    } finally {
      setSaving(false);
    }
  }

  return (
    <Card as="section" className="p-5">
      <h2 className="text-[18px] font-bold tracking-tight">Edit profile</h2>
      <div className="mt-4 flex flex-col gap-4">
        <Field label="Display name">
          <Input value={name} onChange={(e) => setName(e.target.value)} maxLength={80} className="bg-space-1 px-3.5" />
        </Field>
        {/* PROFILE NAMES BY DIRECTION (issue #338) — one LTR name and one RTL name, never translated.
            Plain container (not <Field>) so the two inner <label> controls aren't nested. */}
        <div className="flex flex-col gap-1.5 text-[13px] font-semibold text-ink-2">
          <span>Profile names <span className="font-normal text-ink-3">(never translated)</span></span>
          <span className="text-[12.5px] font-normal text-ink-3">
            Public — shown unchanged on every left-to-right or right-to-left language. Leave the RTL name blank to use your LTR name everywhere.
          </span>
          <div className="mt-1 grid gap-2 sm:grid-cols-2">
            <label className="flex flex-col gap-1">
              <span className="text-[12.5px] font-normal text-ink-3">LTR name</span>
              <Input
                value={nameLtr}
                onChange={(e) => setNameLtr(e.target.value.slice(0, PROFILE_NAME_MAX))}
                maxLength={PROFILE_NAME_MAX}
                dir="ltr"
                placeholder={user.fullName || user.name || "Your name in LTR languages"}
                className="h-11 bg-space-1 px-3.5 text-[16px] sm:text-[14px]"
              />
            </label>
            <label className="flex flex-col gap-1">
              <span className="text-[12.5px] font-normal text-ink-3">RTL name (optional)</span>
              <Input
                value={nameRtl}
                onChange={(e) => setNameRtl(e.target.value.slice(0, PROFILE_NAME_MAX))}
                maxLength={PROFILE_NAME_MAX}
                dir="rtl"
                placeholder="Optional RTL spelling"
                className="h-11 bg-space-1 px-3.5 text-[16px] sm:text-[14px]"
              />
            </label>
          </div>
        </div>
        <Field label="Username">
          <div className="flex items-center gap-2">
            <span className="text-[15px] font-semibold text-ink-3" aria-hidden>@</span>
            <Input
              value={username}
              onChange={(e) => setUsername(e.target.value.toLowerCase().replace(/[^a-z0-9-]/g, ""))}
              maxLength={30}
              autoCapitalize="none"
              autoCorrect="off"
              spellCheck={false}
              className="flex-1 bg-space-1 px-3.5"
            />
          </div>
          <span className="text-[12px] font-normal text-ink-3">
            Your public profile lives at /u/{username || "…"} — you can change it at any time, but links to your old address will stop working.
          </span>
          {usernameChanged && check && (
            <span role="status" className={`text-[12px] font-normal ${check.available ? "text-yang" : "text-rose-300"}`}>
              {check.available ? `@${check.username} is available` : check.message || "That username is already taken."}
            </span>
          )}
        </Field>
        <Field label="Bio">
          <Textarea value={bio} onChange={(e) => setBio(e.target.value.slice(0, 600))} rows={4} maxLength={600} placeholder="Tell the community what you are exploring." className="resize-y bg-space-1 px-3.5 text-[16px] sm:text-[15px]" />
          <span className="flex justify-between gap-3 text-[12px] font-normal text-ink-3">
            <span>Shown under your name. Line breaks and emoji are kept.</span>
            <span className={`tabular-nums ${bio.length >= 560 ? "text-yang-ink" : ""}`}>{bio.length}/600</span>
          </span>
        </Field>
        {/* ABOUT YOU — the profile's meta row, X-style (operator 2026-10-08): what you do, where you
            live, your website. All optional, all PUBLIC, and the label says so rather than leaving a
            member to find out from their own profile — this database is published in full, so there
            is no such thing as a quiet field here. Leave one blank and the profile does not mention
            it. Relationship status was retired the same day ("remove relationship status"). */}
        <Field label="About you">
          <span className="text-[12.5px] font-normal text-ink-3">
            Optional, and public — shown in a line under your bio. Leave any blank to say nothing.
          </span>
          <div className="mt-1 grid gap-2 sm:grid-cols-2">
            <label className="flex flex-col gap-1">
              <span className="text-[12.5px] font-normal text-ink-3">What you do</span>
              <Input value={category} onChange={(e) => setCategory(e.target.value.slice(0, CATEGORY_MAX))} maxLength={CATEGORY_MAX}
                placeholder="e.g. Education, Software engineer" enterKeyHint="next"
                className="h-11 bg-space-1 px-3.5 text-[16px] sm:text-[14px]" />
            </label>
            <label className="flex flex-col gap-1">
              <span className="text-[12.5px] font-normal text-ink-3">Where you live</span>
              {/* The same gazetteer as place of birth — one control for one kind of fact, and a city
                  we can resolve rather than four spellings of Istanbul. The browser's timezone offers
                  a one-tap suggestion; it is NEVER applied on its own, because a location we filled in
                  silently would be us stating somebody's whereabouts into a public database. */}
              <CitySelect value={location} suggestFromTimezone
                onPick={(c) => setLocation(cityLabel(c))}
                onClear={() => setLocation("")}
                placeholder="Start typing your city…" />
            </label>
            {/* The website lives here, beside the city, because that is where the profile shows it —
                not among the network marks. Stored with the handles (aq_links.website); any https
                address is accepted, and the profile shows it as the bare domain. */}
            <label className="flex flex-col gap-1 sm:col-span-2">
              <span className="text-[12.5px] font-normal text-ink-3">Website</span>
              <Input value={links.website || ""} onChange={(e) => setLinks((l) => ({ ...l, website: e.target.value }))}
                type="url" inputMode="url" autoCapitalize="none" autoCorrect="off" spellCheck={false} autoComplete="url"
                maxLength={300} placeholder={WEBSITE_FIELD.placeholder}
                className="h-11 bg-space-1 px-3.5 text-[16px] sm:text-[14px]" />
            </label>
          </div>
        </Field>

        {/* PROFILE AD BUTTON (issue #336) — optional CTA shown in the profile header beside Book/Follow.
            Plain container (not <Field>) so the two inner <label> controls aren't nested. */}
        <div className="flex flex-col gap-1.5 text-[13px] font-semibold text-ink-2">
          <span>Ad button <span className="font-normal text-ink-3">(optional)</span></span>
          <span className="text-[12.5px] font-normal text-ink-3">
            Public — shown as a button in your profile header. Opens in a new tab. Leave both blank to hide it.
          </span>
          <div className="mt-1 grid gap-2 sm:grid-cols-2">
            <label className="flex flex-col gap-1">
              <span className="text-[12.5px] font-normal text-ink-3">Button label</span>
              <Input value={adLabel} onChange={(e) => setAdLabel(e.target.value.slice(0, AD_LABEL_MAX))}
                maxLength={AD_LABEL_MAX} placeholder="e.g. Coaching, Book a call" enterKeyHint="next"
                className="h-11 bg-space-1 px-3.5 text-[16px] sm:text-[14px]" />
              <span className={`self-end text-[11.5px] font-normal tabular-nums ${adLabel.length >= AD_LABEL_MAX - 4 ? "text-yang-ink" : "text-ink-3"}`}>
                {adLabel.length}/{AD_LABEL_MAX}
              </span>
            </label>
            <label className="flex flex-col gap-1">
              <span className="text-[12.5px] font-normal text-ink-3">Button URL</span>
              <Input value={adUrl} onChange={(e) => setAdUrl(e.target.value.slice(0, AD_URL_MAX))}
                type="url" inputMode="url" autoCapitalize="none" autoCorrect="off" spellCheck={false} autoComplete="url"
                maxLength={AD_URL_MAX} placeholder="https://example.com"
                className="h-11 bg-space-1 px-3.5 text-[16px] sm:text-[14px]" />
            </label>
          </div>
          {adDraftError && (
            <span role="status" className="text-[12px] font-normal text-rose-300">{adDraftError}</span>
          )}
        </div>

        {/* LANGUAGES SPOKEN. Deliberately NOT inside <Field>: Field renders a <label>, and the chips
            below are buttons — a button inside a label swallows the click into the labelled control.
            So this reproduces Field's typography on a plain container instead.

            The list is the SAME 132-language registry the interface itself is translated into
            (availableLangs(), served in window.AQ_I18N at boot, so no extra request), because a
            member should not be able to claim a language the platform cannot render. Native name
            first with the English name beside it, matching LanguageSelector — and every endonym is
            wrapped in <bdi dir> with data-ay-skip, or an RTL name like فارسی reorders the
            punctuation of the Latin line it sits in, and the translation mesh tries to translate a
            proper noun. */}
        <div className="flex flex-col gap-1.5 text-[13px] font-semibold text-ink-2">
          <span>Languages you speak <span className="font-normal text-ink-3">(optional)</span></span>
          <span className="text-[12.5px] font-normal text-ink-3">
            Public, and up to {LANGS_MAX}. Add the ones you can actually hold a conversation in — nobody is checking, and that is rather the point.
          </span>
          {langs.length > 0 && (
            <ul className="mt-1 flex list-none flex-wrap gap-2">
              {langs.map((code) => {
                const l = LANG_BY_CODE[code];
                return (
                  <li key={code}>
                    <Chip active onClick={() => setLangs((cur) => cur.filter((c) => c !== code))}
                      className="gap-1.5" >
                      <bdi dir={l?.dir || "ltr"} data-ay-skip="1">{l?.native || code}</bdi>
                      <span aria-hidden className="text-[15px] leading-none text-ink-3">×</span>
                      <span className="sr-only">Remove</span>
                    </Chip>
                  </li>
                );
              })}
            </ul>
          )}
          <div className="mt-1">
            <Select
              value=""
              onChange={(code) => { if (code && !langs.includes(code) && langs.length < LANGS_MAX) setLangs((cur) => [...cur, code]); }}
              label="Add a language"
              className="w-full bg-space-1 sm:w-72"
              options={[
                { value: "", label: langs.length >= LANGS_MAX ? `That is ${LANGS_MAX} — remove one to add another` : "Add a language…" },
                ...availableLangs()
                  .filter((l) => !langs.includes(l.code))
                  .map((l) => ({ value: l.code, label: `${l.native} — ${l.name}` })),
              ]}
            />
          </div>
        </div>

        {/* SOCIAL PROFILES (operator 2026-10-08: the profile carries them again — every network is a
            round mark under the bio). Deliberately NOT inside <Field>: Field renders a <label>, and the
            "show all" control below is a button.

            ONE ROW PER NETWORK: its mark and name on the left, the input on the right, so a filled-in
            row still says which network it is (a placeholder-as-label vanishes the moment you type).
            Two rows across from `sm`, one on a phone. A bare handle is enough — the server checks it
            against that network's own rule, turns it into the address, and hands the canonical handle
            back, which is why a value can change under the cursor after a save. */}
        <div className="flex flex-col gap-1.5 text-[13px] font-semibold text-ink-2">
          <span className="flex items-baseline justify-between gap-3">
            <span>Social profiles <span className="font-normal text-ink-3">(optional)</span></span>
            <span className="text-[12px] font-normal tabular-nums text-ink-3">{SOCIAL_FIELDS.filter((f) => (links[f.key] || "").trim()).length} added</span>
          </span>
          <span className="text-[12.5px] font-normal text-ink-3">
            Public — the first four icons sit on your profile; the rest open from +. {isDefaultOrder ? "Biggest network first until you reorder." : "In your order."} Type just your handle, or paste the address of your profile.
          </span>
          {/* YOUR ORDER — the filled-in networks, first shown first. Folded behind a button: with
              thirty networks it is a long list, and most visits to this form are not to reorder. */}
          {liveOrder.length > 1 && (
            <div className="mt-1 rounded-card border border-line bg-space-2/40 p-2 sm:p-3">
              <div className="flex flex-wrap items-center justify-between gap-2 ps-1">
                <span className="min-w-0 text-[13px] font-semibold text-ink-2">
                  Icon order <span className="font-normal text-ink-3">· first 4 on profile · {isDefaultOrder ? "biggest network first" : "your own order"}</span>
                </span>
                <span className="flex items-center gap-1">
                  {ordering && !isDefaultOrder && (
                    <button type="button" onClick={() => setOrder(filledKeys)}
                      className="min-h-10 rounded-pill px-3 text-[12.5px] font-semibold text-ink-3 transition-colors hover:text-yang">
                      Reset
                    </button>
                  )}
                  <button type="button" onClick={() => setOrdering((v) => !v)} aria-expanded={ordering} aria-controls="aq-social-order"
                    className="inline-flex min-h-10 items-center gap-1.5 rounded-pill border border-line px-3.5 text-[12.5px] font-semibold text-ink-2 transition-colors hover:border-yang hover:text-ink">
                    {ordering ? "Done" : "Reorder"}
                    <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden
                      className={ordering ? "rotate-180" : ""}><path d="m6 9 6 6 6-6" /></svg>
                  </button>
                </span>
              </div>
              {ordering ? (
                <div id="aq-social-order" className="mt-2">
                  <SocialOrder items={liveOrder.map((k) => ({ key: k, label: SOCIAL_FIELDS.find((f) => f.key === k)?.label || k, handle: (links[k] || "").trim() }))}
                    onChange={setOrder} />
                </div>
              ) : (
                <div className="mt-1.5 flex flex-wrap items-center gap-2 ps-1" aria-hidden>
                  {liveOrder.slice(0, PROFILE_SHOW).map((k) => (
                    <span key={k} className="grid h-8 w-8 place-items-center rounded-full border border-line bg-space-1 text-ink-2">
                      <SocialIcon k={k} size={16} />
                    </span>
                  ))}
                  {liveOrder.length > PROFILE_SHOW && (
                    <span className="grid h-8 w-8 place-items-center rounded-full border border-line bg-space-1 text-[15px] font-semibold leading-none text-ink-3" title={`${liveOrder.length - PROFILE_SHOW} more`}>+</span>
                  )}
                </div>
              )}
            </div>
          )}
          <div className="mt-1 grid gap-x-4 gap-y-2 sm:grid-cols-2">
            {fieldsInOrder.map((f, i) => {
              const filled = !!(links[f.key] || "").trim() || !!initialLinks[f.key];
              if (!allNets && !filled && i >= 9) return null;
              return (
                <label key={f.key} className="flex min-w-0 items-center gap-2 sm:gap-2.5">
                  {/* A narrower label column on a phone, so a long handle (name.bsky.social) still
                      shows whole in the field beside it. */}
                  <span className="flex w-[6.5rem] shrink-0 items-center gap-1.5 text-[12.5px] font-medium text-ink-2 sm:w-[7.25rem] sm:gap-2 sm:text-[13px]">
                    <SocialIcon k={f.key} size={18} className="shrink-0 text-ink-3" />
                    <span className="truncate">{f.label}</span>
                  </span>
                  <Input value={links[f.key] || ""} onChange={(e) => setLinks((l) => ({ ...l, [f.key]: e.target.value }))}
                    inputMode="text" autoCapitalize="none" autoCorrect="off" spellCheck={false}
                    autoComplete="off" enterKeyHint="next" maxLength={300} aria-label={`${f.label} handle`}
                    placeholder={f.placeholder} className="h-11 min-w-0 flex-1 bg-space-1 px-2.5 text-[16px] sm:px-3 sm:text-[14px]" />
                </label>
              );
            })}
          </div>
          {!allNets && fieldsInOrder.some((f, i) => i >= 9 && !(links[f.key] || "").trim() && !initialLinks[f.key]) && (
            <button type="button" onClick={() => setAllNets(true)}
              className="mt-1 inline-flex min-h-11 items-center gap-1.5 self-start rounded-pill border border-line px-4 text-[13px] font-semibold text-ink-2 transition-colors hover:border-yang hover:text-ink">
              Show all {SOCIAL_FIELDS.length}
              <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden><path d="m6 9 6 6 6-6" /></svg>
            </button>
          )}
        </div>
        <div className="flex items-center gap-3">
          <Button type="button" onClick={save} disabled={!dirty || !name.trim() || saving || (usernameChanged && !!check && !check.available) || !!adDraftError} className="h-10 px-6 text-[14px] disabled:opacity-40">
            {saving ? "Saving…" : "Save changes"}
          </Button>
          {msg && <span role="status" className={`text-[13px] ${msg === "Saved" ? "text-yang" : "text-rose-300"}`}>{msg}</span>}
        </div>
      </div>
    </Card>
  );
}

// ── Security · active sign-in sessions ──────────────────────────────────────
// Surfaces the WordPress-recorded sessions (IP→location, device, time) so a member can SEE every
// place their account is signed in and sign out anything suspicious. Because the whole DB is public,
// being able to spot + kill a rogue session is the user's front-line defence against impersonation.
function deviceIcon(type: string) {
  return type === "mobile" ? "📱" : type === "tablet" ? "📓" : "🖥️";
}
function ago(ts: number) {
  if (!ts) return "";
  const s = Math.floor(Date.now() / 1000) - ts;
  if (s < 60) return "just now";
  const m = Math.floor(s / 60);
  if (m < 60) return `${m} min ago`;
  const h = Math.floor(m / 60);
  if (h < 24) return `${h} hr ago`;
  const d = Math.floor(h / 24);
  return d === 1 ? "yesterday" : `${d} days ago`;
}

function SessionManager() {
  const [items, setItems] = useState<SessionItem[] | null>(null);
  const [err, setErr] = useState(false);
  const [busy, setBusy] = useState<string>(""); // id (or "others") currently being revoked

  const load = () => {
    Sessions.list()
      .then((r) => { setItems(r.items); setErr(false); })
      .catch(() => setErr(true));
  };
  useEffect(load, []);

  async function revokeOne(s: SessionItem) {
    setBusy(s.id);
    try {
      if (s.current) {
        // Signing out THIS device → the shared immediate sign-out (API logout + straight home —
        // never the WP logout URL, whose nonce would fail and show a confirmation page, #42).
        await signOut();
        return;
      }
      await Sessions.revoke(s.id);
      setItems((prev) => (prev ? prev.filter((x) => x.id !== s.id) : prev));
    } catch { setErr(true); } finally { setBusy(""); }
  }
  async function revokeOthers() {
    setBusy("others");
    try {
      await Sessions.revokeOthers();
      setItems((prev) => (prev ? prev.filter((x) => x.current) : prev));
    } catch { setErr(true); } finally { setBusy(""); }
  }

  const others = items?.filter((x) => !x.current).length ?? 0;

  return (
    <section>
      <div className="flex flex-wrap items-baseline justify-between gap-3">
        <h2 className="text-[20px] font-bold tracking-tight">Security · where you&apos;re signed in</h2>
        {others > 0 && (
          <Button variant="outline" onClick={revokeOthers} disabled={busy === "others"} className="h-9 px-3 text-[13px] hover:text-rose-300">
            {busy === "others" ? "Signing out…" : `Sign out all other devices (${others})`}
          </Button>
        )}
      </div>
      <p className="mt-1 text-[13px] text-ink-3">
        Each active sign-in is listed below with its approximate location, device, and time. See something you don&apos;t recognise? Sign it out — and request a fresh code next time you sign in.
      </p>

      {err && <ErrorNote className="mt-4">We couldn&apos;t load your sessions. Please reload the page.</ErrorNote>}
      {!items && !err && <StatusNote className="py-4 text-start">Loading sessions…</StatusNote>}

      {items && items.length > 0 && (
        <ul className="mt-4 flex flex-col gap-3">
          {items.map((s) => (
            <li key={s.id}>
              <Card className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                <div className="flex min-w-0 items-center gap-3">
                  <span className="text-[22px] leading-none" aria-hidden>{deviceIcon(s.device.type)}</span>
                  <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="text-[15px] font-semibold">{s.device.label}</span>
                      {s.current && <Pill className="px-2 py-0.5 text-[11px] text-yang">This device</Pill>}
                    </div>
                    <div className="mt-0.5 text-[12px] text-ink-3">
                      <span aria-hidden>{s.location.flag}</span> {s.location.label}
                      {s.ip && <span className="text-ink-3/70"> · {s.ip}</span>}
                      {s.login ? <span> · signed in {ago(s.login)}</span> : null}
                    </div>
                  </div>
                </div>
                <Button
                  variant="outline"
                  onClick={() => revokeOne(s)}
                  disabled={busy === s.id}
                  className="h-9 px-3 text-[13px] hover:text-rose-300"
                >
                  {busy === s.id ? "Signing out…" : "Sign out"}
                </Button>
              </Card>
            </li>
          ))}
        </ul>
      )}
      {items && items.length === 0 && !err && (
        <p className="mt-4 text-[14px] text-ink-3">No other active sessions.</p>
      )}
    </section>
  );
}

// ── Developer API tokens ────────────────────────────────────────────────────
// Personal access tokens for scripts + AI agents (docs at /developers). The raw token is shown
// exactly once, in the create response; the server keeps only a hash. Management is deliberately
// session-only — a token can never mint or revoke tokens — and publication always needs the
// author's own emailed confirmation, so a delegated credential can never push work public.
const SCOPE_HELP: Record<ApiTokenScope, string> = {
  read: "read your studio, wallet, feed and notifications",
  write: "create, edit and run works; request publication; post, comment, heart, follow",
  economy: "move real value: challenges, coin buy/sell, payouts, bursary applications",
  sync: "read and write your ArtaTask phone sync (followers, following, mutuals, session, prefs) — nothing else",
};

function TokenManager() {
  const [items, setItems] = useState<ApiTokenItem[] | null>(null);
  const [err, setErr] = useState(false);
  const [busy, setBusy] = useState<number | "create" | "">("");
  const [creating, setCreating] = useState(false);
  const [armed, setArmed] = useState<number | null>(null);
  const [label, setLabel] = useState("");
  const [scopes, setScopes] = useState<ApiTokenScope[]>(["read", "write"]);
  const [minted, setMinted] = useState<{ token: string; label: string } | null>(null);
  const [copied, setCopied] = useState(false);
  const [createErr, setCreateErr] = useState("");

  useEffect(() => {
    ApiTokens.list().then((r) => setItems(r.items)).catch(() => setErr(true));
  }, []);

  const toggleScope = (s: ApiTokenScope) =>
    setScopes((prev) => (prev.includes(s) ? prev.filter((x) => x !== s) : [...prev, s]));

  async function create() {
    setBusy("create");
    setCreateErr("");
    try {
      const r = await ApiTokens.create(label.trim() || "API token", scopes.length ? scopes : ["read"]);
      setMinted({ token: r.token, label: r.item.label });
      setItems((prev) => (prev ? [r.item, ...prev] : [r.item]));
      setCreating(false);
      setLabel("");
      setCopied(false);
    } catch (e) {
      setCreateErr(e instanceof ApiError ? e.message : "Could not create the token — please try again.");
    } finally { setBusy(""); }
  }
  async function revoke(t: ApiTokenItem) {
    setBusy(t.id);
    try {
      await ApiTokens.revoke(t.id);
      setItems((prev) => (prev ? prev.map((x) => (x.id === t.id ? { ...x, revoked: true } : x)) : prev));
    } catch { setErr(true); } finally { setBusy(""); }
  }

  const active = items?.filter((t) => !t.revoked) ?? [];

  return (
    <section>
      <div className="flex flex-wrap items-baseline justify-between gap-3">
        <h2 className="text-[20px] font-bold tracking-tight">Developers · API tokens</h2>
        <Button variant="outline" onClick={() => { setCreating((v) => !v); setMinted(null); }} className="h-9 px-3 text-[13px]">
          {creating ? "Cancel" : "New token"}
        </Button>
      </div>
      <p className="mt-1 text-[13px] text-ink-3">
        Let scripts and AI agents act as you through the open API — see the <a className="text-yin-ink hover:underline" href={localePath("/developers/")}>developer docs</a>.
        Whatever a token does, publishing still requires your own emailed confirmation — the single-use link sent to your registered address — so nothing goes public without you.
      </p>

      {err && <ErrorNote className="mt-4">Something went wrong with your tokens. Please reload the page.</ErrorNote>}

      {minted && (
        <Card className="mt-4 border-yang/40 px-4 py-3">
          <div className="text-[14px] font-semibold text-yang">“{minted.label}” created — copy it now</div>
          <div className="mt-1 text-[12.5px] text-ink-3">This is the only time the token is shown. Treat it like a password; revoke it here any time.</div>
          <div className="mt-2 flex flex-wrap items-center gap-2">
            <code data-ay-skip="1" className="break-all rounded bg-space-2 px-2 py-1 text-[13px] text-ink">{minted.token}</code>
            <Button variant="outline" className="h-8 px-3 text-[12px]"
              onClick={() => { navigator.clipboard?.writeText(minted.token).then(() => setCopied(true)); }}>
              {copied ? "Copied" : "Copy"}
            </Button>
          </div>
        </Card>
      )}

      {creating && (
        <Card className="mt-4 px-4 py-4">
          <Field label="Token name">
            <Input value={label} onChange={(e) => setLabel(e.target.value)} placeholder="e.g. My research agent" maxLength={80} />
          </Field>
          <div className="mt-3 flex flex-col gap-2">
            {(Object.keys(SCOPE_HELP) as ApiTokenScope[]).map((s) => (
              <label key={s} className="flex cursor-pointer items-start gap-2 text-[14px] text-ink-2">
                <input type="checkbox" checked={scopes.includes(s)} onChange={() => toggleScope(s)} className="mt-1 accent-[var(--color-yang)]" />
                <span><b className="text-ink">{s}</b> — {SCOPE_HELP[s]}</span>
              </label>
            ))}
          </div>
          {createErr && <ErrorNote className="mt-3">{createErr}</ErrorNote>}
          <Button onClick={create} disabled={busy === "create"} className="mt-4 h-9 px-4 text-[13px]">
            {busy === "create" ? "Creating…" : "Create token"}
          </Button>
        </Card>
      )}

      {!items && !err && <StatusNote className="py-4 text-start">Loading tokens…</StatusNote>}
      {items && items.length > 0 && (
        <ul className="mt-4 flex flex-col gap-3">
          {items.map((t) => (
            <li key={t.id}>
              <Card className={`flex flex-wrap items-center justify-between gap-3 px-4 py-3 ${t.revoked ? "opacity-50" : ""}`}>
                <div className="min-w-0">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="text-[15px] font-semibold">{t.label}</span>
                    <code data-ay-skip="1" className="text-[12px] text-ink-3">{t.prefix}</code>
                    {t.scopes.map((s) => <Pill key={s} className="px-2 py-0.5 text-[11px]">{s}</Pill>)}
                    {t.revoked && <Pill className="px-2 py-0.5 text-[11px] text-rose-300">revoked</Pill>}
                  </div>
                  <div className="mt-0.5 text-[12px] text-ink-3">
                    {t.calls} request{t.calls === 1 ? "" : "s"}
                    {t.last_used ? ` · last used ${ago(t.last_used)}` : " · never used"}
                    {t.created ? ` · created ${ago(t.created)}` : ""}
                  </div>
                </div>
                {!t.revoked && (
                  <Button variant="outline"
                    onClick={() => { if (armed === t.id) { setArmed(null); revoke(t); } else { setArmed(t.id); } }}
                    disabled={busy === t.id}
                    className={"h-9 px-3 text-[13px] " + (armed === t.id ? "border-rose-400/60 text-rose-300" : "hover:text-rose-300")}>
                    {busy === t.id ? "Revoking…" : armed === t.id ? "Really revoke? Anything using it stops working" : "Revoke"}
                  </Button>
                )}
              </Card>
            </li>
          ))}
        </ul>
      )}
      {items && active.length === 0 && !err && !creating && (
        <p className="mt-4 text-[14px] text-ink-3">No active tokens.</p>
      )}
    </section>
  );
}

// ── What your terminal costs ────────────────────────────────────────────────
// Only terminal sessions are metered now: @arta is free and public, and the old private assistant
// chat (and its billing) is retired. Charging after the fact is only fair if it can be taken apart,
// so this shows the parts: what ran, for how long, the compute cost, and what that came to in coins
// at the gold price of the moment. Older lines from the retired chat stay listed as history.
function UsageManager() {
  const [info, setInfo] = useState<UsageInfo | null>(null);
  const [days, setDays] = useState<{ day: string; items: number; total_usd: string; total_coins: string; sent: number }[] | null>(null);
  const [err, setErr] = useState(false);
  const [open, setOpen] = useState(false);

  useEffect(() => {
    UsageApi.mine().then(setInfo).catch(() => setErr(true));
    UsageApi.invoices().then((r) => setDays(r.items)).catch(() => setDays([]));
  }, []);

  const n = (v: string | number, d = 4) => Number(v).toLocaleString(undefined, { minimumFractionDigits: d, maximumFractionDigits: d });
  const when = (t: number) => new Date(t * 1000).toLocaleString(undefined, { month: "short", day: "numeric", hour: "2-digit", minute: "2-digit" });
  // The line's `tier` is the stored KEY ("low", "high"); the table above names the same thing
  // "Quick" and "Max". One row per mode, one name for it.
  const label = (key: string) => info?.tiers.find((t) => t.key === key)?.label ?? key;

  return (
    <section>
      <h2 className="text-[20px] font-bold tracking-tight">What your terminal costs</h2>
      <p className="mt-1 text-[13px] text-ink-3">
        Asking @arta is free. Only terminal sessions are charged, and only for what actually ran — a session when it
        ends — from the compute it really used and the gold price at the time. Assistant usage from the retired private
        chat that had not been charged yet has been written off. Nothing is estimated or held in advance. One ArtaCoin is one milligram
        of gold, and gold has no fractions of a milligram, so usage adds up exactly and only whole coins are taken; the
        remainder carries to the next day rather than being rounded away in either direction.
      </p>

      {err && <ErrorNote className="mt-4">Could not load your usage. Please reload the page.</ErrorNote>}
      {!info && !err && <StatusNote className="py-4 text-start">Loading…</StatusNote>}

      {info && (
        <>
          {/* auto-fit, not `sm:grid-cols-4` (operator 2026-08-21). `sm:` is a 640px VIEWPORT query
              while the shell leaves this page ~686px at a 1440px window and ~410px at 1100, so four
              fixed tracks were 53px of tile around a 24px money figure. Each tile asks for 9rem. */}
          <div data-ay-skip="1" className="mt-4 grid grid-cols-[repeat(auto-fit,minmax(min(100%,9rem),1fr))] gap-3">
            <Stat label="Balance" value={`${n(info.balance, 2)} ₳`} sub={info.balance <= info.floor ? "below the floor" : "spendable"} />
            <Stat label="Not yet charged" value={`${n(info.carry)} ₳`} sub="settles daily, in whole coins" />
            <Stat label="One ArtaCoin" value={`$${n(info.coin_usd, 4)}`} sub="1 mg of gold" />
            <Stat label="Gold" value={`$${Number(info.spot).toLocaleString()}`} sub="per troy ounce" />
          </div>

          <Card className="mt-4 px-4 py-3">
            <div className="text-[13px] font-semibold text-ink">What each mode gives you</div>
            <div className="mt-2 overflow-x-auto">
              <table data-ay-skip="1" className="w-full text-[12.5px]">
                <thead className="text-ink-3">
                  <tr><th className="py-1 text-start font-normal">Mode</th><th className="text-start font-normal">What it does</th><th className="text-start font-normal">Max time</th><th className="text-end font-normal">Compute / min</th></tr>
                </thead>
                <tbody>
                  {info.tiers.map((t) => (
                    <tr key={t.key} className="border-t border-line">
                      <td className="py-1.5 text-ink">{t.label}</td>
                      <td className="text-ink-2">{t.blurb}</td>
                      <td className="text-ink-2">{t.max_secs >= 120 ? `${Math.round(t.max_secs / 60)} min` : `${t.max_secs}s`}</td>
                      <td className="text-end tabular-nums text-ink-2">{n(t.compute_coins_per_min)} ₳</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            {/* Said plainly, because the compute figure above is the small half of the bill and quoting
                it alone would read like the whole price. */}
            <p className="mt-2 text-[12px] text-ink-3">
              Compute per minute of terminal time. Nothing else on this page is charged.
            </p>
          </Card>

          {days && days.length === 0 && info.recent.length > 0 && (
            <p className="mt-4 text-[13px] text-ink-3">Your first daily statement is emailed once today&apos;s usage settles.</p>
          )}
          {days && days.length > 0 && (
            <div className="mt-4">
              <div className="text-[13px] font-semibold text-ink">Daily statements</div>
              <ul className="mt-2 flex flex-col gap-2">
                {days.slice(0, 7).map((d) => (
                  <li key={d.day}>
                    <Card className="flex items-center justify-between gap-3 px-4 py-2.5">
                      <span className="text-[14px] text-ink">{d.day}</span>
                      <span data-ay-skip="1" className="text-[13px] text-ink-3">
                        {d.items} item{d.items === 1 ? "" : "s"} · <b className="text-ink-2">{n(d.total_coins)} ₳</b>
                        {d.sent ? " · emailed" : ""}
                      </span>
                    </Card>
                  </li>
                ))}
              </ul>
            </div>
          )}

          <div className="mt-4 flex items-baseline justify-between">
            <div className="text-[13px] font-semibold text-ink">Every charge, itemised</div>
            {info.recent.length > 6 && (
              <Button variant="outline" onClick={() => setOpen((v) => !v)} className="h-8 px-3 text-[12px]">
                {open ? "Show less" : `Show all ${info.recent.length}`}
              </Button>
            )}
          </div>
          {info.recent.length === 0 && <p className="mt-2 text-[14px] text-ink-3">Nothing yet.</p>}
          {info.recent.length > 0 && (
            <div className="mt-2 overflow-x-auto">
              <table data-ay-skip="1" className="w-full text-[12.5px]">
                <thead className="text-ink-3">
                  <tr><th className="py-1 text-start font-normal">When</th><th className="text-start font-normal">Mode</th><th className="text-end font-normal">Time</th><th className="text-end font-normal">AI</th><th className="text-end font-normal">Compute</th><th className="text-end font-normal">Total</th></tr>
                </thead>
                <tbody>
                  {(open ? info.recent : info.recent.slice(0, 6)).map((l) => (
                    <tr key={l.id} className="border-t border-line align-top">
                      <td className="py-1.5 text-ink-3">{when(l.ended ?? 0)}</td>
                      <td className="text-ink-2" title={l.note}>{label(l.tier)}{l.session_id ? ` · #${l.session_id}` : ""}</td>
                      <td className="text-end tabular-nums text-ink-3">{l.secs}s</td>
                      <td className="text-end tabular-nums text-ink-3">${n(l.ai_usd)}</td>
                      <td className="text-end tabular-nums text-ink-3">${n(l.azure_usd, 6)}</td>
                      <td className="text-end tabular-nums text-ink">{n(l.coins)} ₳</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </>
      )}
    </section>
  );
}

// ── Your machine — a real Linux account, reachable over SSH ─────────────────
// The account is not a shell on ArtaQuest's server: sshd force-commands every session into the SAME
// sandbox the platform's tool runs use, with the member's own persistent home.
const TerminalPanel = lazy(() => import("../components/Terminal"));

function ShellManager() {
  const [term, setTerm] = useState(false);
  const [info, setInfo] = useState<ShellInfo | null>(null);
  const [err, setErr] = useState(false);
  const [adding, setAdding] = useState(false);
  const [label, setLabel] = useState("");
  const [key, setKey] = useState("");
  const [addErr, setAddErr] = useState("");
  const [busy, setBusy] = useState<number | "add" | "">("");
  const [armed, setArmed] = useState<number | null>(null);
  const [copied, setCopied] = useState(false);

  useEffect(() => { ShellAccount.mine().then(setInfo).catch(() => setErr(true)); }, []);

  async function add() {
    setBusy("add"); setAddErr("");
    try {
      setInfo(await ShellAccount.addKey(label.trim(), key.trim()));
      setAdding(false); setLabel(""); setKey("");
    } catch (e) {
      setAddErr(e instanceof ApiError ? e.message : "Could not add that key — please try again.");
    } finally { setBusy(""); }
  }
  async function remove(k: ShellKey) {
    setBusy(k.id);
    try { setInfo(await ShellAccount.removeKey(k.id)); } catch { setErr(true); } finally { setBusy(""); }
  }

  return (
    <section>
      <div className="flex flex-wrap items-baseline justify-between gap-3">
        <h2 className="text-[20px] font-bold tracking-tight">Your machine · SSH</h2>
        {info?.unix && (
          <Button variant="outline" onClick={() => setAdding((v) => !v)} className="h-9 px-3 text-[13px]">
            {adding ? "Cancel" : "Add a key"}
          </Button>
        )}
      </div>
      <p className="mt-1 text-[13px] text-ink-3">
        You have your own Linux account — a sandbox with a shell, Python, Node, git and the open internet. It is the
        same sandbox the platform&apos;s tools run in. Your
        files persist on a file share; 2 GB of space. The machine around them, this database and everyone else&apos;s files
        are out of reach from it, and there are no ArtaQuest credentials inside.
      </p>

      {err && <ErrorNote className="mt-4">Something went wrong loading your shell. Please reload the page.</ErrorNote>}
      {!info && !err && <StatusNote className="py-4 text-start">Loading…</StatusNote>}

      {info?.blocked && <StatusNote className="mt-4 py-3 text-start">{info.blocked}</StatusNote>}

      {/* While there is no machine to reach, the copyable ssh line is replaced rather than left to
          time out — and key management stays open, because the keys outlive the move. */}
      {info?.unix && info.moving && (
        <StatusNote className="mt-4 py-3 text-start">{info.moving}</StatusNote>
      )}

      {info?.unix && !info.moving && (
        <>
          <div className="mt-4 flex flex-wrap items-center gap-3">
            <Button onClick={() => setTerm((v) => !v)} className="h-10 px-4 text-[14px]">
              {term ? "Close the terminal" : "Open a terminal"}
            </Button>
            <span className="text-[12.5px] text-ink-3">
              Opens in this page. Your machine starts when you connect and stops when you leave, and you are charged for
              the seconds it ran.
            </span>
          </div>
          {term && <Suspense fallback={<StatusNote className="mt-4 py-4 text-start">Loading the terminal…</StatusNote>}>
            <TerminalPanel onClose={() => setTerm(false)} />
          </Suspense>}
        </>
      )}

      {/* Only ever a NAME, and only once it resolves — the card used to offer the machine's raw address
          while DNS was pending, which published infrastructure to save members a wait. */}
      {info?.unix && !info.moving && info.ssh && (
        <p className="mt-3 text-[12.5px] text-ink-3">{info.ssh}</p>
      )}

      {info?.unix && !info.moving && info.command && (
        <Card className="mt-4 px-4 py-3">
          <div className="text-[13px] text-ink-3">Sign in from your own terminal with</div>
          <div className="mt-1 flex flex-wrap items-center gap-2">
            <code data-ay-skip="1" className="break-all rounded bg-space-2 px-2 py-1 text-[14px] text-ink">{info.command}</code>
            <Button variant="outline" className="h-8 px-3 text-[12px]"
              onClick={() => { navigator.clipboard?.writeText(info.command).then(() => setCopied(true)); }}>
              {copied ? "Copied" : "Copy"}
            </Button>
          </div>
          {info.keys.length === 0 && (
            <div className="mt-2 text-[12.5px] text-ink-3">
              Add a key below first — that is what lets you in. On your own computer:{" "}
              <code data-ay-skip="1" className="rounded bg-space-2 px-1.5 py-0.5 text-[12px]">ssh-keygen -t ed25519</code>{" "}
              then paste the contents of <code data-ay-skip="1" className="rounded bg-space-2 px-1.5 py-0.5 text-[12px]">~/.ssh/id_ed25519.pub</code>.
            </div>
          )}
        </Card>
      )}

      {adding && (
        <Card className="mt-4 px-4 py-4">
          <Field label="What is this key for?">
            <Input value={label} onChange={(e) => setLabel(e.target.value)} placeholder="e.g. Work laptop" maxLength={60} />
          </Field>
          <Field label="Your PUBLIC key (the .pub file)">
            <textarea value={key} onChange={(e) => setKey(e.target.value)} rows={3} spellCheck={false}
              placeholder="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5..."
              className="w-full rounded-card border border-line bg-space-2 px-3 py-2 font-mono text-[12.5px] text-ink outline-none focus:border-yin-ink" />
          </Field>
          {/* Said plainly because the consequence is permanent: everything in this database is
              published at /data/, so a private key pasted here would be published too. */}
          <p className="mt-2 text-[12.5px] text-ink-3">
            Paste the <b className="text-ink">public</b> half only — the file ending <code data-ay-skip="1">.pub</code>. Never a private key:
            ArtaQuest&apos;s whole database is public, so anything you put here is public too.
          </p>
          {addErr && <ErrorNote className="mt-3">{addErr}</ErrorNote>}
          <Button onClick={add} disabled={busy === "add" || !key.trim()} className="mt-4 h-9 px-4 text-[13px]">
            {busy === "add" ? "Adding…" : "Add key"}
          </Button>
        </Card>
      )}

      {info && info.keys.length > 0 && (
        <ul className="mt-4 flex flex-col gap-3">
          {info.keys.map((k) => (
            <li key={k.id}>
              <Card className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                <div className="min-w-0">
                  <div className="text-[15px] font-semibold">{k.label || "Key"}</div>
                  {/* The fingerprint, so it can be checked against `ssh-keygen -lf` rather than believed. */}
                  <code data-ay-skip="1" className="mt-0.5 block break-all text-[12px] text-ink-3">{k.fp}</code>
                </div>
                <Button variant="outline"
                  onClick={() => { if (armed === k.id) { setArmed(null); remove(k); } else { setArmed(k.id); } }}
                  disabled={busy === k.id}
                  className={"h-9 px-3 text-[13px] " + (armed === k.id ? "border-rose-400/60 text-rose-300" : "hover:text-rose-300")}>
                  {busy === k.id ? "Removing…" : armed === k.id ? "Really remove? That computer stops being able to sign in" : "Remove"}
                </Button>
              </Card>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

// ── Passkeys — the publication signing key ──────────────────────────────────
// WebAuthn credentials whose private half lives ONLY in the member's device. Once enrolled,
// publishing requires the device to sign the exact work — a consent no agent, operator or
// server can forge, verifiable by anyone from the public ledger.
const b64uToBuf = (s: string) => {
  const b = atob(s.replace(/-/g, "+").replace(/_/g, "/") + "=".repeat((4 - (s.length % 4)) % 4));
  return Uint8Array.from(b, (c) => c.charCodeAt(0)).buffer;
};
const bufToB64u = (b: ArrayBuffer) =>
  btoa(String.fromCharCode(...new Uint8Array(b))).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");

function PasskeyManager() {
  const [items, setItems] = useState<PasskeyItem[] | null>(null);
  const [msg, setMsg] = useState("");
  const [busy, setBusy] = useState(false);
  const [armed, setArmed] = useState<number | null>(null);
  const supported = typeof window !== "undefined" && !!window.PublicKeyCredential;

  useEffect(() => {
    Passkeys.list().then((r) => setItems(r.items)).catch(() => setMsg("Could not load your passkeys."));
  }, []);

  async function enroll() {
    setBusy(true);
    setMsg("");
    try {
      const o = (await Passkeys.registerOptions()) as {
        challenge: string; rp: { id: string; name: string };
        user: { id: string; name: string; displayName: string };
        pubKeyCredParams: PublicKeyCredentialParameters[]; timeout: number;
        authenticatorSelection: AuthenticatorSelectionCriteria; attestation: AttestationConveyancePreference;
      };
      const cred = (await navigator.credentials.create({
        publicKey: {
          ...o,
          challenge: b64uToBuf(o.challenge),
          user: { ...o.user, id: b64uToBuf(o.user.id) },
        },
      })) as PublicKeyCredential;
      const resp = cred.response as AuthenticatorAttestationResponse;
      await Passkeys.register({
        label: navigator.platform || "Passkey",
        clientDataJSON: bufToB64u(resp.clientDataJSON),
        attestationObject: bufToB64u(resp.attestationObject),
      });
      const r = await Passkeys.list();
      setItems(r.items);
      setMsg("Passkey enrolled — from now on, publishing asks this device to sign your work.");
    } catch (e) {
      setMsg(e instanceof ApiError ? e.message : "Enrollment was cancelled or failed.");
    } finally { setBusy(false); }
  }

  async function revoke(k: PasskeyItem) {
    try {
      await Passkeys.revoke(k.id);
      setItems((prev) => (prev ? prev.map((x) => (x.id === k.id ? { ...x, revoked: true } : x)) : prev));
    } catch { setMsg("Could not revoke — reload and try again."); }
  }

  return (
    <section>
      <div className="flex flex-wrap items-baseline justify-between gap-3">
        <h2 className="text-[20px] font-bold tracking-tight">Publication signing key</h2>
        {supported && (
          <Button variant="outline" onClick={enroll} disabled={busy} className="h-9 px-3 text-[13px]">
            {busy ? "Waiting for your device…" : "Add a passkey"}
          </Button>
        )}
      </div>
      <p className="mt-1 text-[13px] text-ink-3">
        A passkey turns publishing into a cryptographic act: your device signs the exact work being
        published, the signature joins the public record, and no AI agent, script, or even someone with
        full server access can forge it — the private key never leaves your device. Once you have one,
        every publication requires it (alongside your emailed confirmation).
      </p>
      {!supported && <p className="mt-2 text-[13px] text-ink-3">This browser does not support passkeys.</p>}
      {msg && <StatusNote className="mt-3 py-2 text-start">{msg}</StatusNote>}
      {items && items.length > 0 && (
        <ul className="mt-4 flex flex-col gap-3">
          {items.map((k) => (
            <li key={k.id}>
              <Card className={`flex flex-wrap items-center justify-between gap-3 px-4 py-3 ${k.revoked ? "opacity-50" : ""}`}>
                <div className="min-w-0">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="text-[15px] font-semibold">{k.label}</span>
                    {k.revoked && <Pill className="px-2 py-0.5 text-[11px] text-rose-300">revoked</Pill>}
                  </div>
                  <div className="mt-0.5 text-[12px] text-ink-3">
                    {k.created ? `enrolled ${ago(k.created)}` : ""}
                    {k.last_used ? ` · last signed ${ago(k.last_used)}` : " · never signed"}
                  </div>
                </div>
                {!k.revoked && (
                  <Button variant="outline"
                    onClick={() => { if (armed === k.id) { setArmed(null); revoke(k); } else { setArmed(k.id); } }}
                    className={"h-9 px-3 text-[13px] " + (armed === k.id ? "border-rose-400/60 text-rose-300" : "hover:text-rose-300")}>
                    {armed === k.id ? "Really revoke this signing key?" : "Revoke"}
                  </Button>
                )}
              </Card>
            </li>
          ))}
        </ul>
      )}
      {items && items.filter((k) => !k.revoked).length === 0 && (
        <p className="mt-4 text-[14px] text-ink-3">No passkey yet — your publications are protected by email confirmation only.</p>
      )}
    </section>
  );
}

// ── Danger zone · delete account ────────────────────────────────────────────
/**
 * DELETE EVERYTHING I MADE, AND KEEP MY ACCOUNT (operator 2026-08-16: contents and posts fully
 * deletable and purgable by authors and users).
 *
 * Account deletion already destroyed all of this — while taking the account with it. A member who
 * wants their work down and their account open (a rethink, a job, a change of mind about publishing
 * in public) otherwise had to delete a hundred things by hand, or delete themselves.
 *
 * Same two-key guard as deletion, because it is equally irreversible: a code emailed to the
 * registered address and the typed word. The scope is stated plainly — what goes, and what stays.
 */
function PurgeContent() {
  const [open, setOpen] = useState(false);
  const [stage, setStage] = useState<"intro" | "code" | "done">("intro");
  const [sentTo, setSentTo] = useState("");
  const [code, setCode] = useState("");
  const [confirm, setConfirm] = useState("");
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState("");
  const [fp, setFp] = useState<Footprint | null>(null);
  const [done, setDone] = useState<{ works: number; posts: number; comments: number; books: number; uploads: number } | null>(null);
  useEffect(() => { if (open) AccountApi.footprint().then(setFp).catch(() => setFp(null)); }, [open]);

  async function sendCode() {
    setBusy(true); setErr("");
    try {
      const r = await AccountApi.contentPurgeRequest();
      setSentTo(r.email || "your email address");
      setStage("code");
    } catch (e) {
      setErr(e instanceof ApiError ? e.message : "Couldn't send the code — please try again.");
    } finally { setBusy(false); }
  }
  async function run() {
    if (confirm !== "DELETE" || code.length < 6 || busy) return;
    setBusy(true); setErr("");
    try {
      const r = await AccountApi.contentPurgeConfirm(code, confirm);
      setDone({ works: r.works, posts: r.posts, comments: r.comments, books: r.books, uploads: r.uploads });
      setStage("done");
    } catch (e) {
      setErr(e instanceof ApiError ? e.message : "Couldn't delete your content — please try again.");
    } finally { setBusy(false); }
  }

  return (
    <Card as="section" className="flex flex-col gap-3 p-5">
      <h2 className="text-[15px] font-bold text-ink">Delete everything you&apos;ve made</h2>
      <p className="text-[13px] leading-relaxed text-ink-3">
        Destroy all your works, posts, replies, books and uploads — permanently, including the files themselves — and keep your account. Your identity, follows, conversations, meetings and wallet are untouched.
      </p>
      {!open ? (
        <div><Button variant="outline" onClick={() => setOpen(true)}>Delete all my content…</Button></div>
      ) : stage === "done" && done ? (
        <p className="text-[14px] text-ink-2">
          Done — {done.works} work{done.works === 1 ? "" : "s"}, {done.posts} post{done.posts === 1 ? "" : "s"}, {done.comments} repl{done.comments === 1 ? "y" : "ies"}, {done.books} book{done.books === 1 ? "" : "s"} and {done.uploads} upload{done.uploads === 1 ? "" : "s"} deleted. Your account is still yours.
        </p>
      ) : (
        <div className="flex flex-col gap-4">
          {stage === "intro" ? (
            <>
              {fp ? (
                <div className="rounded-card border border-line bg-space-1 p-4 text-[13px] leading-relaxed text-ink-2">
                  <p className="mb-1"><strong className="text-ink">{fp.works_published + fp.works_drafts}</strong> works · <strong className="text-ink">{fp.posts}</strong> posts · <strong className="text-ink">{fp.comments}</strong> replies · <strong className="text-ink">{fp.files}</strong> files</p>
                  {fp.works_with_doi > 0 && (
                    <p className="text-[12.5px] text-ink-3">{fp.works_with_doi} minted a DOI: each stays a valid link that will say the work was deleted by its author, and Zenodo&apos;s archived copy is outside our control.</p>
                  )}
                </div>
              ) : null}
              <p className="text-[14px] text-ink-2">We&apos;ll email a confirmation code, which you enter with the word <strong className="text-ink">DELETE</strong>.</p>
              <div className="flex flex-wrap items-center gap-3">
                <Button onClick={() => void sendCode()} disabled={busy} className="h-10 px-5 text-[14px]">{busy ? "Sending…" : "Email me a confirmation code"}</Button>
                <Button variant="ghost" onClick={() => { setOpen(false); setErr(""); }} disabled={busy} className="h-10 px-4 text-[14px]">Cancel</Button>
              </div>
            </>
          ) : (
            <>
              <p className="text-[14px] text-ink-2">We emailed a 6-digit code to <strong className="text-ink">{sentTo}</strong>.</p>
              <Field label="Confirmation code">
                <Input value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, "").slice(0, 6))}
                  inputMode="numeric" autoComplete="one-time-code" placeholder="123456" className="bg-space-1 px-3.5 tracking-[0.3em]" />
              </Field>
              <Field label="Type DELETE to confirm">
                <Input value={confirm} onChange={(e) => setConfirm(e.target.value)}
                  autoCapitalize="characters" autoCorrect="off" spellCheck={false} placeholder="DELETE" className="bg-space-1 px-3.5" />
              </Field>
              <div className="flex flex-wrap items-center gap-3">
                <Button onClick={() => void run()} disabled={busy || confirm !== "DELETE" || code.length < 6} className="h-10 px-5 text-[14px] disabled:opacity-40">
                  {busy ? "Deleting…" : "Permanently delete my content"}
                </Button>
                <Button variant="ghost" onClick={() => { setOpen(false); setStage("intro"); setErr(""); }} disabled={busy} className="h-10 px-4 text-[14px]">Cancel</Button>
              </div>
            </>
          )}
          {err ? <p className="text-[13px] text-rose-300">{err}</p> : null}
        </div>
      )}
    </Card>
  );
}

// Irreversibly purges the member's entire profile from the (public) database — identity, posts,
// progress, certificates. Because that can't be undone, it's guarded by BOTH a typed confirmation
// (the word DELETE) AND a re-auth code emailed to the member (passwordless re-auth), so neither an
// accidental click nor a hijacked live session can trigger it. The backend signs the member out on
// success (Account.php), so we leave the SPA entirely afterwards.
function DeleteAccount() {
  const [open, setOpen] = useState(false);
  const [stage, setStage] = useState<"intro" | "code">("intro");
  const [sentTo, setSentTo] = useState("");
  const [code, setCode] = useState("");
  const [confirm, setConfirm] = useState("");
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState("");
  // WHAT WILL GO, IN NUMBERS (operator 2026-08-16: authors purge ALL their data). Read when the
  // panel opens, so the confirmation is a list of the member's own things rather than adjectives.
  const [fp, setFp] = useState<Footprint | null>(null);
  useEffect(() => {
    if (!open) return;
    AccountApi.footprint().then(setFp).catch(() => setFp(null));
  }, [open]);

  function reset() {
    setOpen(false); setStage("intro"); setCode(""); setConfirm(""); setErr("");
  }
  async function sendCode() {
    setBusy(true); setErr("");
    try {
      const r = await AccountApi.deleteRequest();
      setSentTo(r.email || "your email address");
      setStage("code");
    } catch (e) {
      setErr(e instanceof ApiError ? e.message : "Couldn't send the code — please try again.");
    } finally { setBusy(false); }
  }
  async function confirmDelete() {
    if (confirm !== "DELETE" || code.length < 6 || busy) return;
    setBusy(true); setErr("");
    try {
      const r = await AccountApi.deleteConfirm(code, confirm);
      // Account is gone and the server has already signed us out — leave the SPA for the homepage.
      window.location.assign(r.redirect || "/");
    } catch (e) {
      setErr(e instanceof ApiError ? e.message : "Couldn't delete your account — please try again.");
      setBusy(false); // keep the panel open so they can retry / re-enter the code
    }
  }

  return (
    <Card as="section" className="flex flex-col gap-3 border-rose-400/25 p-5">
      <h2 className="text-[15px] font-bold text-rose-300">Delete account</h2>
      <p className="text-[13px] leading-relaxed text-ink-3">
        Permanently erase you from ArtaQuest — your identity and everything you made here: works and their published files, posts, replies, hearts, uploads, your side of every conversation, meetings, keys and tokens. The whole database is public, so this removes you from it for good. It can&apos;t be undone.
      </p>

      {!open ? (
        <div>
          <Button variant="outline" onClick={() => setOpen(true)} className="border-rose-400/40 text-rose-300 hover:border-rose-300 hover:text-rose-200">
            Delete my account…
          </Button>
        </div>
      ) : (
        <div className="flex flex-col gap-4">
          {stage === "intro" ? (
            <>
              {fp ? (
                <div className="rounded-card border border-line bg-space-1 p-4 text-[13px] leading-relaxed text-ink-2">
                  <p className="mb-2 font-semibold text-ink">This will destroy:</p>
                  <ul className="grid grid-cols-2 gap-x-6 gap-y-1 sm:grid-cols-3">
                    {([
                      ["works", fp.works_published + fp.works_drafts],
                      ["posts", fp.posts], ["replies", fp.comments], ["hearts you gave", fp.hearts_given],
                      ["files", fp.files], ["messages", fp.messages],
                      ["meetings you host", fp.meetings_hosted], ["challenges you founded", fp.challenges_founded],
                    ] as [string, number][]).map(([label, n]) => (
                      <li key={label} className={n ? "" : "text-ink-3"}><strong className="tabular-nums">{n}</strong> {label}</li>
                    ))}
                  </ul>
                  {fp.works_with_doi > 0 && (
                    <p className="mt-3 text-[12.5px] text-ink-3">
                      {fp.works_with_doi} of your works minted a DOI. A DOI is a promise that a link resolves, so each will keep resolving — to a notice that the work was deleted by its author. The copy Zenodo archived when it was published is outside our control.
                    </p>
                  )}
                  {fp.challenges_founded > 0 && (
                    <p className="mt-2 text-[12.5px] text-ink-3">
                      A challenge you founded that already holds other members&apos; entry fees is kept, without your name on it — the pool is their money and settles on its own deadline.
                    </p>
                  )}
                  <p className="mt-2 text-[12.5px] text-ink-3">
                    Kept, without a name attached: the coin and points ledgers and any invoices — money records the Foundation must retain, none of which resolve to a person once your account is gone.
                  </p>
                </div>
              ) : null}
              <p className="text-[14px] text-ink-2">
                To be sure it&apos;s really you, we&apos;ll email a confirmation code to your address. You&apos;ll enter it together with the word <strong className="text-ink">DELETE</strong> to finish.
              </p>
              <div className="flex flex-wrap items-center gap-3">
                <Button onClick={() => void sendCode()} disabled={busy} className="h-10 px-5 text-[14px]">
                  {busy ? "Sending…" : "Email me a confirmation code"}
                </Button>
                <Button variant="ghost" onClick={reset} disabled={busy} className="h-10 px-4 text-[14px]">Cancel</Button>
              </div>
            </>
          ) : (
            <>
              <p className="text-[14px] text-ink-2">
                We emailed a 6-digit code to <strong className="text-ink">{sentTo}</strong>. Enter it below, type <strong className="text-ink">DELETE</strong> to confirm, then delete your account.
              </p>
              <Field label="Confirmation code">
                <Input value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, "").slice(0, 6))}
                  inputMode="numeric" autoComplete="one-time-code" placeholder="123456" className="bg-space-1 px-3.5 tracking-[0.3em]" />
              </Field>
              <Field label="Type DELETE to confirm">
                <Input value={confirm} onChange={(e) => setConfirm(e.target.value)}
                  autoCapitalize="characters" autoCorrect="off" spellCheck={false} placeholder="DELETE" className="bg-space-1 px-3.5" />
              </Field>
              <div className="flex flex-wrap items-center gap-3">
                <Button onClick={() => void confirmDelete()} disabled={busy || confirm !== "DELETE" || code.length < 6}
                  className="h-10 px-5 text-[14px] disabled:opacity-40 hover:text-rose-300">
                  {busy ? "Deleting…" : "Permanently delete my account"}
                </Button>
                <Button variant="ghost" onClick={() => void sendCode()} disabled={busy} className="h-10 px-4 text-[14px]">Resend code</Button>
                <Button variant="ghost" onClick={reset} disabled={busy} className="h-10 px-4 text-[14px]">Cancel</Button>
              </div>
            </>
          )}
          {err && <ErrorNote>{err}</ErrorNote>}
        </div>
      )}
    </Card>
  );
}

// ── Identity & the blue check ────────────────────────────────────────────────
// Real full name + birthday are required to post (set freely here). The blue check additionally
// confirms a government ID with an AI vision check — ID front/back + a selfie are sent ONCE for the check and
// never stored; only the verdict, name, birthday, and the verified profile photo are kept.
function PhotoTile({ label, hint, value, onPick }: { label: string; hint: string; value?: string; onPick: (f: File | null) => void }) {
  const ref = useRef<HTMLInputElement>(null);
  return (
    <button type="button" onClick={() => ref.current?.click()}
      className="group flex flex-col items-center justify-center gap-1.5 rounded-card border border-dashed border-line bg-space-2/40 p-3 text-center transition-colors hover:border-yin-ink/50">
      {value
        ? <img src={value} alt="" className="h-20 w-full rounded-lg object-cover" />
        : <span className="flex h-20 w-full items-center justify-center text-[22px] text-ink-3" aria-hidden>＋</span>}
      <span className="text-[13px] font-semibold">{label}{value ? " ✓" : ""}</span>
      <span className="text-[11px] text-ink-2">{hint}</span>
      <input ref={ref} type="file" accept="image/*" capture="environment" className="hidden"
        onChange={(e) => { onPick(e.target.files?.[0] ?? null); e.target.value = ""; }} />
    </button>
  );
}

// Happy score (issue #365): on-device profile-picture score + opt-out/opt-in toggle.
function HappyScoreCard({
  user,
  onChange,
}: {
  user: Dashboard["user"];
  onChange: (score: number | null, status: string) => void;
}) {
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState("");
  const scored = isHappyScored(user.happyScore, user.happyStatus);
  const optedOut = user.happyStatus === "opted_out";
  const noFace = user.happyStatus === "no_face";

  async function toggleOptOut() {
    if (busy) return;
    setBusy(true);
    setErr("");
    try {
      const nextOptOut = !optedOut;
      const r = await setHappyOptOut(nextOptOut);
      onChange(r.happy_score, r.happy_status);
    } catch (e) {
      setErr(e instanceof Error ? e.message : "Could not update your happy score setting.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <section aria-labelledby="aq-happy-score-heading">
      <Card className="p-5 sm:p-6">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div className="min-w-0">
            <div className="flex flex-wrap items-baseline gap-2.5">
              <h2 id="aq-happy-score-heading" className="text-[18px] font-bold tracking-tight">Happy score</h2>
              {scored ? (
                <span data-ay-skip="1" className="rounded-full border border-yang/40 bg-yang/10 px-2.5 py-0.5 text-[13px] font-bold tabular-nums text-yang">
                  {formatHappyPercent(user.happyScore as number)}
                </span>
              ) : (
                <span className="text-[13px] font-medium text-ink-3">
                  {optedOut ? "Opted out" : noFace ? "No face detected" : "Not scored yet"}
                </span>
              )}
            </div>
            <p className="mt-1 text-[13.5px] text-ink-3">
              Computed on-device from your profile picture. When enabled, your score appears as a ring around your avatar and on the{" "}
              <a href={localePath("/happy/")} className="text-yang hover:underline">
                Happy leaderboard <span aria-hidden className="inline-block rtl:-scale-x-100">→</span>
              </a>
              .
            </p>
            {err && <p className="mt-2 text-[13px] text-rose-300">{err}</p>}
          </div>
          <div className="shrink-0">
            <Button
              type="button"
              variant="outline"
              aria-pressed={optedOut}
              disabled={busy}
              onClick={() => void toggleOptOut()}
              className="h-9 px-4 text-[13px]"
            >
              {busy ? "Updating…" : optedOut ? "Opt back in" : "Opt out"}
            </Button>
          </div>
        </div>
      </Card>
    </section>
  );
}

// Palm "back photo" (ticket #94): an opt-in, public image of the member's open palm that flips into
// view behind their profile picture — a human, self-chosen "I'm a real person" signal, separate from
// the blue-check identity verification. Upload / replace / remove here; the header avatar (which the
// live preview points at) flips the moment it's saved.
function PalmBackPhoto({ user, onChange }: { user: Dashboard["user"]; onChange: (palm: string) => void }) {
  const ref = useRef<HTMLInputElement>(null);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState("");
  const palm = user.palm || "";
  async function upload(file: File | null) {
    if (!file) return;
    setBusy(true); setErr("");
    try {
      const image = await fileToImage(file, 512, 0.9);
      const r = await VerifyApi.setPalm(image);
      if (typeof r?.palm === "string") onChange(r.palm);
      else setErr(r?.message || r?.error || "Couldn't save that photo.");
    } catch { setErr("Couldn't read that image."); }
    finally { setBusy(false); }
  }
  async function remove() {
    setBusy(true); setErr("");
    try {
      const r = await VerifyApi.removePalm();
      if (r?.ok) onChange("");
      else setErr(r?.message || r?.error || "Couldn't remove that photo.");
    } catch { setErr("Something went wrong — please try again."); }
    finally { setBusy(false); }
  }
  return (
    <section>
      <Card className="p-5 sm:p-6">
        <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:gap-6">
          <Avatar src={user.avatar} name={user.name} palm={palm || undefined} {...happyProps(user)} showHappyPct className="h-20 w-20 shrink-0 ring-2 ring-line" />
          <div className="min-w-0 flex-1">
            <h2 className="text-[18px] font-bold tracking-tight">Palm back photo</h2>
            <p className="mt-1 text-[14px] text-ink-3">
              Add a photo of your open palm as a “back” for your picture. Anyone can tap your profile picture to
              flip it and see your palm — a human, self-chosen sign that you’re a real person. It’s separate from
              the blue-check verification, and public like the rest of your profile. {palm ? "Tap your picture to preview the flip." : ""}
            </p>
            {err && <p className="mt-2 text-[13px] text-yin-ink">{err}</p>}
            <div className="mt-3 flex flex-wrap gap-2">
              <Button variant="outline" onClick={() => ref.current?.click()} disabled={busy} className="h-9 px-4 text-[13px]">
                {busy ? "Working…" : palm ? "Replace palm photo" : "Add palm photo"}
              </Button>
              {palm && <Button variant="ghost" onClick={() => void remove()} disabled={busy} className="h-9 px-4 text-[13px] hover:text-rose-300">Remove</Button>}
              <input ref={ref} type="file" accept="image/*" className="hidden" onChange={(e) => upload(e.target.files?.[0] || null)} />
            </div>
          </div>
        </div>
      </Card>
    </section>
  );
}

function IdentityVerification() {
  const [st, setSt] = useState<VerifyStatus | null>(null);
  const [name, setName] = useState("");
  // Seed from the shell so a birthday already saved is on screen before /verify/status returns.
  // The wheel also adopts a complete value that arrives later (see DobWheel).
  const [bday, setBday] = useState(() => currentUser()?.birthday || "");
  const [idSaving, setIdSaving] = useState(false);
  const [idMsg, setIdMsg] = useState("");
  const [imgs, setImgs] = useState<{ profile_pic?: string; id_front?: string; id_back?: string; selfie?: string }>({});
  const [profileCrop, setProfileCrop] = useState<{ cropped: string; original: string; useCropped: boolean } | null>(null);
  const [profileNotice, setProfileNotice] = useState("");
  const [checking, setChecking] = useState(false);
  const [preCheck, setPreCheck] = useState<EdgeIdPreCheckResult | null>(null);
  const [liveOpen, setLiveOpen] = useState(false);
  const [livenessPassed, setLivenessPassed] = useState(false);
  const [busy, setBusy] = useState(false);
  const [vmsg, setVmsg] = useState<{ ok: boolean; text: string } | null>(null);
  const canLiveCamera = typeof navigator !== "undefined" && !!navigator.mediaDevices?.getUserMedia;
  // No nationality here since 2026-10-08 (operator: "I want the nationality removed") — it is not
  // asked anywhere on the platform, and the blue check no longer reads it.
  const load = () => VerifyApi.status().then((s) => {
    if (s && !("error" in s && (s as { error?: string }).error)) {
      setSt(s); setName(s.full_name || ""); setBday(s.birthday || "");
    }
  });
  useEffect(() => { load(); }, []);

  async function saveIdentity() {
    // Check here as well as on the server. The server is the rule (Rest::birthday_gate), but a
    // member who submits an empty date should be told which field, not handed a generic refusal.
    if (!/^\d{4}-\d{2}-\d{2}$/.test(bday)) { setIdMsg("Add your date of birth — every member states one."); return; }
    if (name.trim() && name.trim().length < 2) { setIdMsg("Your full name needs at least two letters — or leave it empty."); return; }
    setIdSaving(true); setIdMsg("");
    const r = await VerifyApi.setIdentity(name.trim(), bday);
    setIdSaving(false);
    if (r.ok) { setIdMsg("Saved"); load(); } else { setIdMsg(r.message || "Couldn't save — check your details."); }
  }
  async function pick(kind: "profile_pic" | "id_front" | "id_back" | "selfie", file: File | null) {
    if (!file) return;
    try {
      // Auto-crop ONLY the profile photo tile; NEVER auto-crop government ID front/back or liveness selfie.
      if (shouldAutoCropPhotoKind(kind)) {
        setProfileNotice("");
        const prepared = await prepareProfilePhoto(file, kind, 1600, 0.85);
        if (prepared.status === "cropped" && prepared.cropped) {
          setProfileCrop({ cropped: prepared.cropped, original: prepared.original, useCropped: true });
          setImgs((p) => ({ ...p, profile_pic: prepared.cropped! }));
        } else {
          setProfileCrop(null);
          setImgs((p) => ({ ...p, profile_pic: prepared.original }));
          setProfileNotice(
            prepared.status === "no_face"
              ? "No face detected — using your original photo."
              : "Auto-crop unavailable — using your original photo.",
          );
        }
        setPreCheck(null);
        return;
      }
      const url = await fileToImage(file);
      setImgs((p) => ({ ...p, [kind]: url }));
      setPreCheck(null);
      if (kind === "selfie") setLivenessPassed(false);
    } catch {
      setVmsg({ ok: false, text: "Couldn't read that image." });
    }
  }
  async function submitToServer(telemetry?: EdgeFaceCheckTelemetry | null) {
    if (!imgs.profile_pic || !imgs.id_front || !imgs.id_back || !imgs.selfie) { setVmsg({ ok: false, text: "Attach all four photos first." }); return; }
    const submittedProfilePic = imgs.profile_pic;
    setBusy(true);
    const r = await VerifyApi.verify({
      profile_pic: imgs.profile_pic,
      id_front: imgs.id_front,
      id_back: imgs.id_back,
      selfie: imgs.selfie,
      ...(telemetry ? { edge_face_check: telemetry } : {}),
    });
    setBusy(false);
    if (r.verified) {
      setVmsg({ ok: true, text: "Verified — you've earned the blue check." });
      setImgs({});
      setProfileCrop(null);
      setProfileNotice("");
      setPreCheck(null);
      setLivenessPassed(false);
      setLiveOpen(false);
      void triggerAvatarMlHooks(undefined, submittedProfilePic);
    } else {
      setVmsg({ ok: false, text: r.reason || r.message || "We couldn't verify your identity." });
    }
    load();
  }
  async function submit() {
    if (!imgs.profile_pic || !imgs.id_front || !imgs.id_back || !imgs.selfie) { setVmsg({ ok: false, text: "Attach all four photos first." }); return; }
    setChecking(true); setPreCheck(null); setVmsg(null);
    const check = await runEdgeIdPreCheck({
      idFront: imgs.id_front,
      selfie: imgs.selfie,
      profilePic: imgs.profile_pic,
      livenessPassed,
    });
    setChecking(false);
    setPreCheck(check);
    if (check.status === "retake") {
      setVmsg({ ok: false, text: check.message });
      return;
    }

    await submitToServer(check.telemetry);
  }

  const ready = !!(imgs.profile_pic && imgs.id_front && imgs.id_back && imgs.selfie);

  return (
    <section className="flex flex-col gap-4">
      <div>
        <h2 className="flex items-center gap-2 text-[20px] font-bold tracking-tight">
          Identity {(st?.verified || st?.badge) && <BlueCheck size={18} />}
        </h2>
        <p className="mt-1 text-[13px] text-ink-3">Your date of birth is required to post. Your full legal name is optional — it is needed only for the blue check, which confirms both against a government ID and is required to cash out. Both are public.</p>
      </div>

      {/* Date of birth (gates posting) + the full legal name (read by the blue check). Nationality sat
          here from 2026-08-18 to 2026-10-08 and is gone from the platform; gender went before it. */}
      <Card as="div" className="flex flex-col gap-3 p-5">
        {/* The date-of-birth wheel is three selects side by side and cannot go under ~17rem; two
            fixed tracks gave it 179px at 1100. auto-fit keeps the pair on one line only where both
            halves fit. */}
        <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,17rem),1fr))] gap-3">
          {/* MANDATORY, and the form says so. Rest::birthday_gate refuses EVERY mutation from an
              account with no exact date of birth. */}
          <Field label="Date of birth" required hint="Public on your profile, and required before you can post.">
            {/* Same three wheels as sign-up — one control for one fact, everywhere it is asked for. */}
            <DobWheel value={bday} onChange={setBday} minYear={new Date().getFullYear() - 120}
              maxYear={new Date().getFullYear() - 13} invalid={bday !== "" && !/^\d{4}-\d{2}-\d{2}$/.test(bday)} />
          </Field>
          <Field label="Full legal name" hint="Optional — needed only for the blue check. Leave it empty and you appear under your display name.">
            <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="As written on your ID" autoComplete="name" maxLength={80} />
          </Field>
        </div>
        <div className="flex items-center gap-3">
          <Button onClick={saveIdentity} disabled={idSaving} className="h-10 px-4 text-[14px]">{idSaving ? "Saving…" : "Save"}</Button>
          {idMsg && <span className="text-[13px] text-ink-3">{idMsg}</span>}
          {st && !st.has_identity && <span className="text-[13px] text-rose-300">Required before you can post</span>}
        </div>
      </Card>

      {/* Blue check verification */}
      <Card as="div" className="flex flex-col gap-3 p-5">
        {/* An operator-granted badge (Verify::grant_badge) shows on the profile already; say so, and
            say plainly that the ID check below is still what unlocks cash-out. */}
        {!st?.verified && st?.badge_granted && (
          <p className="flex items-start gap-2 text-[14px] text-ink-2">
            <BlueCheck size={18} className="mt-0.5" />
            <span><span className="font-semibold text-ink">Your blue check was granted by the ArtaQuest team.</span> Verifying your ID below is still needed to cash out.</span>
          </p>
        )}
        {st?.verified ? (
          <div className="flex items-center gap-2 text-[15px] font-semibold text-yin-ink">
            <BlueCheck size={18} /> Verified{st.verified_at ? ` · ${new Date(st.verified_at * 1000).toLocaleDateString()}` : ""}
          </div>
        ) : !st?.configured ? (
          <p className="text-[14px] text-ink-3">Identity verification is temporarily unavailable. Please check back soon.</p>
        ) : !st?.has_identity || !st?.full_name ? (
          <p className="text-[14px] text-ink-3">Save your full legal name and date of birth above first, then verify your ID.</p>
        ) : (
          <>
            <h3 className="text-[16px] font-bold">Get the blue check</h3>
            <p className="text-[13px] text-ink-3">Verifying is free. Add a clear photo of your face (it becomes your profile picture), the front and back of a government photo ID from any country — a passport, national ID card, driver licence or residence permit — and a selfie. A quick on-device face check helps catch blurry or mismatched photos before submitting; our server vision check then confirms the ID is genuine and that the name (given name and surname) and date of birth on it are yours. Your ID and selfie are used only for this check and are never stored.</p>
            {/* A 59px preview of a passport at 1100 was not a preview. 8rem minimum. */}
            <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,8rem),1fr))] gap-3">
              <PhotoTile label="Profile photo" hint="your face" value={imgs.profile_pic} onPick={(f) => pick("profile_pic", f)} />
              <PhotoTile label="ID front" hint="government ID" value={imgs.id_front} onPick={(f) => pick("id_front", f)} />
              <PhotoTile label="ID back" hint="government ID" value={imgs.id_back} onPick={(f) => pick("id_back", f)} />
              <PhotoTile label="Selfie" hint={livenessPassed ? "live check ✓" : "holding still"} value={imgs.selfie} onPick={(f) => pick("selfie", f)} />
            </div>
            {profileCrop && (
              <AvatarCropPreview
                compact
                cropped={profileCrop.cropped}
                original={profileCrop.original}
                useCropped={profileCrop.useCropped}
                busy={checking || busy}
                onToggle={(useCropped) => {
                  setProfileCrop((prev) => (prev ? { ...prev, useCropped } : prev));
                  setImgs((p) => ({
                    ...p,
                    profile_pic: useCropped ? profileCrop.cropped : profileCrop.original,
                  }));
                  setPreCheck(null);
                }}
              />
            )}
            {profileNotice && (
              <p role="status" className="text-[12.5px] text-ink-3">{profileNotice}</p>
            )}
            {canLiveCamera && (
              <div className="flex flex-col gap-2">
                <div className="flex flex-wrap items-center gap-2">
                  <Button
                    type="button"
                    variant="outline"
                    onClick={() => setLiveOpen((v) => !v)}
                    disabled={checking || busy}
                    className="h-9 px-3.5 text-[13px]"
                  >
                    {liveOpen ? "Hide live camera" : "Use live camera for selfie (optional)"}
                  </Button>
                  {livenessPassed && imgs.selfie && (
                    <Pill className="px-2.5 py-0.5 text-[11.5px] text-yang">Live pose check passed</Pill>
                  )}
                </div>
                {liveOpen && (
                  <LiveSelfieCapture
                    onCapture={({ dataUrl, livenessPassed: passed }) => {
                      setImgs((p) => ({ ...p, selfie: dataUrl }));
                      setLivenessPassed(passed);
                      setPreCheck(null);
                      setLiveOpen(false);
                    }}
                    onClose={() => setLiveOpen(false)}
                  />
                )}
              </div>
            )}
            <div className="flex flex-wrap items-center gap-3">
              <Button onClick={submit} disabled={checking || busy || !ready} className="h-10 px-5 text-[14px]">
                {checking ? "Checking photos on device…" : busy ? "Verifying…" : "Verify"}
              </Button>
              {preCheck?.status === "retake" && !checking && !busy && (
                <Button
                  type="button"
                  variant="outline"
                  onClick={() => void submitToServer(preCheck.telemetry)}
                  disabled={!ready}
                  className="h-10 px-4 text-[13.5px]"
                >
                  Submit anyway for server review
                </Button>
              )}
              {preCheck && preCheck.status === "pass" && busy && (
                <span className="text-[12.5px] text-ink-3">{preCheck.message}</span>
              )}
            </div>
          </>
        )}
        {vmsg && <p className={`text-[14px] ${vmsg.ok ? "text-yin-ink" : "text-rose-300"}`}>{vmsg.text}</p>}
      </Card>
    </section>
  );
}

// ── Kaggle handle — the account whose notebooks you may submit ──────────────
// Publishing mints a permanent DOI that credits the notebook's KAGGLE author, so the platform has
// to know that author is you. The proof reads Kaggle's public API with no credential at all: we
// mint a one-time string and keep only its sha256, the member puts it in a public notebook under
// the handle, and we read it back — a check any stranger can repeat against the same kernel.

/** Kaggle's own path segments — never a username, so a half-pasted URL can't be claimed as one. */
const KAGGLE_SECTIONS = /^(code|datasets|models|competitions|discussions|organizations|learn|work)$/;

/** Accept a bare handle, an @handle, or a pasted Kaggle URL (profile, /code/… or the legacy
 *  owner/slug shape) — all of them name the same account, and members paste all three. A URL we
 *  cannot read an owner out of gives '' rather than a handle made of its own characters. */
function kaggleHandle(v: string) {
  const s = v.trim().replace(/^@+/, "");
  const looksUrl = /^https?:\/\//i.test(s) || /kaggle\.com\//i.test(s);
  const m = s.match(/kaggle\.com\/(?:code\/|datasets\/|models\/)?([^/?#]+)/i);
  const h = (looksUrl ? (m ? m[1] : "") : s).toLowerCase().replace(/[^a-z0-9_-]/g, "");
  return KAGGLE_SECTIONS.test(h) ? "" : h;
}
const kernelLink = (u: string) => (/^https?:\/\//i.test(u) ? u : "");

function KaggleIdentity() {
  const [items, setItems] = useState<KaggleIdItem[] | null>(null);
  const [loadErr, setLoadErr] = useState(false);
  const [handle, setHandle] = useState("");
  const [proving, setProving] = useState("");   // the handle the paste-back form is aimed at
  // The minted string, held in memory only — the server kept a hash, so once this is gone it is
  // gone for everyone. Never persisted anywhere.
  const [proof, setProof] = useState<{ handle: string; proof: string } | null>(null);
  const [copied, setCopied] = useState(false);
  const [url, setUrl] = useState("");
  const [busy, setBusy] = useState<"" | "claim" | "verify">("");
  // `at` decides whether the "check all of these" list belongs under the message: it answers a
  // failed READ of the notebook, and would be noise under a refused claim.
  const [err, setErr] = useState<{ at: "claim" | "verify"; text: string } | null>(null);
  const [done, setDone] = useState("");
  // The field holds what the member typed; the handle is DERIVED for display and for the call, so a
  // half-typed URL is never rewritten under their cursor.
  const wanted = kaggleHandle(handle);

  const load = () =>
    KaggleIds.list().then((r) => { setItems(r.items); setLoadErr(false); }).catch(() => setLoadErr(true));
  useEffect(() => { void load(); }, []);

  async function claim(raw: string) {
    const name = kaggleHandle(raw);
    if (!name || busy) return;
    setBusy("claim"); setErr(null); setDone(""); setCopied(false); setUrl("");
    try {
      const r = await KaggleIds.claim(name);
      setProof({ handle: r.handle || name, proof: r.proof });
      setProving(r.handle || name);
      void load();
    } catch (e) {
      setErr({ at: "claim", text: e instanceof ApiError ? e.message : "Could not start that claim — please try again." });
    } finally { setBusy(""); }
  }

  async function verify() {
    if (!proving || !url.trim() || busy) return;
    setBusy("verify"); setErr(null); setDone("");
    try {
      const r = await KaggleIds.verify(proving, url.trim());
      if (r.state === "verified") {
        setDone(`@${r.handle || proving} is yours — you can submit its notebooks`);
        setProof(null); setProving(""); setUrl(""); setHandle("");
      } else {
        // Kaggle answered and the handle is still pending — the proof was not in what it gave us.
        setErr({ at: "verify", text: "We read that notebook but did not find your string in it." });
      }
      void load();
    } catch (e) {
      setErr({ at: "verify", text: e instanceof ApiError ? e.message : "Could not check that notebook — please try again." });
    } finally { setBusy(""); }
  }

  return (
    <section>
      <h2 className="text-[20px] font-bold tracking-tight">Your Kaggle handle</h2>
      <p className="mt-1 text-[13px] text-ink-3">
        Publishing a work mints a permanent DOI crediting the notebook&apos;s Kaggle author, so we only accept
        notebooks from an account you have proved is yours. Type your Kaggle username, copy the one-time
        string, paste it into any public notebook of yours on Kaggle, then paste that notebook&apos;s URL back
        here. We read the notebook with no login at all, exactly as any stranger can.
      </p>

      {loadErr && <ErrorNote className="mt-4">We couldn&apos;t load your handles. Please reload the page.</ErrorNote>}
      {!items && !loadErr && <StatusNote className="py-4 text-start">Loading handles…</StatusNote>}
      {done && <StatusNote className="mt-3 py-2 text-start text-yang-ink">{done}</StatusNote>}

      {items && items.length > 0 && (
        <ul className="mt-4 flex list-none flex-col gap-3 p-0">
          {items.map((k) => (
            <li key={k.handle}>
              <Card className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                <div className="min-w-0">
                  <div className="flex flex-wrap items-center gap-2">
                    <a href={`https://www.kaggle.com/${k.handle}`} target="_blank" rel="noopener noreferrer"
                      data-ay-skip="1" className="text-[15px] font-semibold hover:text-yang"><bdi dir="ltr">@{k.handle}</bdi></a>
                    {k.state === "verified"
                      ? <Pill className="px-2 py-0.5 text-[11px]">proved</Pill>
                      : <Pill className="bg-yin/15 px-2 py-0.5 text-[11px] text-yin-ink">not proved yet</Pill>}
                  </div>
                  <div className="mt-0.5 text-[12px] text-ink-3">
                    {k.state === "verified" ? (
                      <>
                        {k.verified_at ? `proved ${ago(k.verified_at)}` : "proved"}
                        {kernelLink(k.proof_kernel) && (
                          <> · <a className="text-yin-ink hover:underline" href={kernelLink(k.proof_kernel)}
                            target="_blank" rel="noopener noreferrer">the notebook we read it from</a></>
                        )}
                      </>
                    ) : "Waiting for your string to appear in a public notebook under this handle"}
                  </div>
                </div>
                {k.state !== "verified" && proving !== k.handle && (
                  <Button variant="outline" onClick={() => { setProving(k.handle); setErr(null); setDone(""); }}
                    className="h-9 px-3 text-[13px]">Finish proving it</Button>
                )}
              </Card>
            </li>
          ))}
        </ul>
      )}

      {/* Claim — a first handle, or another one. */}
      <Card className="mt-4 px-4 py-4">
        <Field label="Kaggle username"
          hint={wanted && wanted !== handle.trim()
            ? <>This claims @<span data-ay-skip="1">{wanted}</span></>
            : "A profile or notebook URL works too — we take the username out of it."}>
          <Input value={handle} onChange={(e) => setHandle(e.target.value)} placeholder="your-kaggle-username"
            maxLength={300} autoCapitalize="none" autoCorrect="off" spellCheck={false}
            className="bg-space-1 px-3.5" />
        </Field>
        <Button variant="outline" onClick={() => void claim(handle)} disabled={!wanted || busy === "claim"}
          className="mt-4 h-9 px-4 text-[13px] disabled:opacity-40">
          {busy === "claim" ? "Minting…" : "Get my one-time string"}
        </Button>
      </Card>

      {proving && (
        <Card className={`mt-3 px-4 py-4 ${proof ? "border-yang/40" : ""}`}>
          {proof && proof.handle === proving ? (
            <>
              <div className="text-[14px] font-semibold text-yang-ink">Your string for @<span data-ay-skip="1">{proving}</span> — copy it now</div>
              <div className="mt-1 text-[12.5px] text-ink-3">
                This is the only time it is shown: we keep just a fingerprint of it, so nobody here can read it
                back to you. Lose it and you claim again for a new one.
              </div>
              <div className="mt-2 flex flex-wrap items-center gap-2">
                <code data-ay-skip="1" className="break-all rounded bg-space-2 px-2 py-1 text-[13px] text-ink">{proof.proof}</code>
                <Button variant="outline" className="h-8 px-3 text-[12px]"
                  onClick={() => { navigator.clipboard?.writeText(proof.proof).then(() => setCopied(true)).catch(() => {}); }}>
                  {copied ? "Copied" : "Copy"}
                </Button>
              </div>
            </>
          ) : (
            <div className="text-[13px] text-ink-3">
              You claimed @<span data-ay-skip="1" className="font-semibold text-ink">{proving}</span> earlier. Your string was shown once
              and we cannot show it again —{" "}
              <button type="button" onClick={() => void claim(proving)} disabled={busy === "claim"} className="text-yin-ink hover:underline">
                claim again for a new one
              </button>{" "}
              if you no longer have it. The old string stops working the moment you do.
            </div>
          )}

          <Field className="mt-4" label="The notebook you put it in"
            hint="Any public notebook under this handle — the string can sit in a cell or in the title.">
            <Input value={url} onChange={(e) => setUrl(e.target.value)} type="url" inputMode="url"
              placeholder="https://www.kaggle.com/code/…" autoCapitalize="none" autoCorrect="off"
              spellCheck={false} className="bg-space-1 px-3.5" />
          </Field>
          <Button onClick={() => void verify()} disabled={!url.trim() || busy === "verify"}
            className="mt-4 h-10 px-5 text-[14px] disabled:opacity-40">
            {busy === "verify" ? "Reading Kaggle…" : "Check it"}
          </Button>
        </Card>
      )}

      {err && (
        <>
          <ErrorNote className="mt-3">{err.text}</ErrorNote>
          {err.at === "verify" && (
            <ul className="mt-2 flex list-none flex-col gap-1 p-0 text-[13px] text-ink-3">
              <li>The notebook is public and saved — Kaggle answers for a private, draft or deleted one the same way, and we can read none of them</li>
              <li>It belongs to @<span data-ay-skip="1">{proving}</span> — a notebook you can edit but do not own says nothing about the account</li>
              <li>The string is somewhere in it: any cell, or the title, exactly as it was given to you</li>
              <li>Nobody else has proved that handle already — only one member can hold it. If it is truly yours, <a className="text-yin-ink hover:underline" href={localePath("/issues/")}>report an issue</a></li>
            </ul>
          )}
        </>
      )}
    </section>
  );
}

// "Help grow the fund" — shown when the bursary fund can't cover a place. Turns a
// dead-end into a one-minute way to refill it: ready-to-share posts + share links.
function GrowFund({ share, donateUrl, note }: { share: ShareKit; donateUrl: string; note?: string }) {
  const [copied, setCopied] = useState(false);
  const post = `${share.message} ${share.url}`;
  const channels: { key: keyof ShareKit["links"]; label: string }[] = [
    { key: "x", label: "Share on X" }, { key: "facebook", label: "Facebook" },
    { key: "linkedin", label: "LinkedIn" }, { key: "whatsapp", label: "WhatsApp" },
  ];
  return (
    <Card data-goal="bursary-grow" className="flex flex-col gap-4 p-6">
      <div>
        <h2 className="text-[20px] font-bold tracking-tight">The bursary fund is empty right now</h2>
        <p className="mt-1 text-[14px] leading-relaxed text-ink-2">{note || "Bursaries are paid from donations, and there isn't enough in the fund to cover a place today."} You can change that in a minute — share ArtaQuest and a donor can open the door, for you and others.</p>
      </div>
      <div className="rounded-field border border-line bg-space-1 p-4 text-[14px] leading-relaxed text-ink-2">{post}</div>
      <div className="flex flex-wrap gap-2">
        {channels.map((c) => (
          <Button key={c.key} href={share.links[c.key]} target="_blank" rel="noopener noreferrer" variant="outline" className="h-10 px-4 text-[14px]">{c.label}</Button>
        ))}
        <Button onClick={() => { navigator.clipboard?.writeText(post).then(() => setCopied(true)).catch(() => {}); }} variant="outline" className="h-10 px-4 text-[14px]">{copied ? "Copied ✓" : "Copy post"}</Button>
      </div>
      <Button href={localePath(donateUrl.replace(/^https?:\/\/[^/]+/, "")) || "/donate/"} data-goal="bursary-donate" className="h-11 px-6 text-[15px]">Or donate to the fund</Button>
      <p className="text-[12px] text-ink-3">When the fund can cover a place again, this becomes the application form automatically.</p>
    </Card>
  );
}

// Apply for a bursary — covers a course's entry fee from the bursary fund for learners
// in an eligible group. Bursaries are only offered when the fund can actually pay
// (never promise a place the books can't cover); otherwise we ask for help growing it.
function BursaryApply() {
  const sp = new URLSearchParams(typeof window !== "undefined" ? window.location.search : "");
  const [courses, setCourses] = useState<CourseCard[]>([]);
  const [courseId, setCourseId] = useState<number>(Number(sp.get("course")) || 0);
  const [group, setGroup] = useState("");
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [res, setRes] = useState<BursaryResult | null>(null);
  const [status, setStatus] = useState<BursaryStatus | null>(null);
  useEffect(() => {
    getCourseCards("", null).then((r) => { setCourses(r.items); setCourseId((c) => c || (r.items[0]?.id ?? 0)); }).catch(() => {});
    Funds.bursaryStatus().then(setStatus).catch(() => setStatus(null));
  }, []);
  async function apply() {
    if (!courseId || !group || busy) return;
    setBusy(true); setRes(null);
    try { setRes(await Funds.bursaryApply(courseId, group, reason.trim())); }
    catch { setRes({ ok: false, message: "Something went wrong — please try again." }); }
    finally { setBusy(false); }
  }

  // The fund can't cover a place → show the grow-the-fund call to action instead of
  // the form (either known upfront from /bursary/status, or returned by an apply).
  const fundShare = res?.fund_empty ? res.share : (status && !status.available ? status.share : null);
  if (fundShare) return <GrowFund share={fundShare} donateUrl={status?.donate_url || "/donate/"} note={res?.fund_empty ? res.message : undefined} />;

  const cls = "h-11 w-full rounded-field border border-line bg-space-1 px-3.5 text-[15px] text-ink outline-none focus:border-yin-ink";
  return (
    <Card className="flex flex-col gap-4 p-6">
      <div>
        <h2 className="text-[20px] font-bold tracking-tight">Apply for a bursary</h2>
        <p className="mt-1 text-[14px] leading-relaxed text-ink-2">Reading, playing and running every work is always free. Where an entry fee is a barrier, a bursary from the member fund covers it in full — usually within a day. The process is confidential.</p>
      </div>
      {res?.ok ? (
        <div data-goal="bursary-granted" className="rounded-field border border-yang/40 bg-yang/[0.06] p-4">
          <p className="text-[15px] font-semibold text-yang">{res.already ? "You already have a bursary for this course." : "Access granted — you can start the course now."}</p>
          {res.course && <p className="mt-1 text-[13px] text-ink-2">{res.course}{res.group ? ` · ${res.group}` : ""}</p>}
          <Button href={localePath("/courses/")} className="mt-3 h-10 px-5 text-[14px]">Browse courses</Button>
        </div>
      ) : (
        <>
          <Field label="Course">
            <select value={courseId} onChange={(e) => setCourseId(Number(e.target.value))} className={cls}>
              {courses.length === 0 && <option value={0}>Loading courses…</option>}
              {courses.map((c) => <option key={c.id} value={c.id}>{c.title}</option>)}
            </select>
          </Field>
          <Field label="Which group do you belong to?">
            <select data-goal="bursary-group" value={group} onChange={(e) => setGroup(e.target.value)} className={cls}>
              <option value="">Choose an eligibility group…</option>
              {BURSARY_GROUPS.map((g) => <option key={g.key} value={g.key}>{g.label}</option>)}
            </select>
          </Field>
          <Field label="Anything we should know?" optional>
            <Textarea value={reason} onChange={(e) => setReason(e.target.value)} rows={3} maxLength={600} placeholder="A sentence on your situation helps, but isn't required." className="w-full resize-y" />
          </Field>
          {res && !res.ok && <p className="text-[13px] text-yin-ink">{res.message || res.error || "Couldn't submit — please try again."}</p>}
          <Button data-goal="bursary-apply" onClick={apply} disabled={busy || !courseId || !group} className="h-11 px-6 text-[15px] disabled:opacity-50">{busy ? "Applying…" : "Apply for a bursary"}</Button>
        </>
      )}
    </Card>
  );
}

/** Every challenge this member has entered, and the Certificate of Participation each one carries.
 *  Without this the certificate was reachable only from the transient note shown the moment you
 *  entered — a permanent, verifiable document with no way back to it. */
function ParticipationCerts() {
  const [items, setItems] = useState<Awaited<ReturnType<typeof myParticipation>>["items"]>([]);
  useEffect(() => { myParticipation().then((r) => setItems(r.items)).catch(() => {}); }, []);
  if (!items.length) return null;
  return (
    <section>
      <div className="flex items-baseline justify-between gap-3">
        <h2 className="text-[20px] font-bold tracking-tight">Your certificates</h2>
        <span className="text-[13px] text-ink-2">{items.length} challenge{items.length === 1 ? "" : "s"} entered</span>
      </div>
      <ul className="mt-4 grid list-none grid-cols-1 gap-3 p-0 sm:grid-cols-2">
        {items.map((c) => (
          <li key={c.challenge_id}>
            <Card as="a" href={localePath(c.url)} className="group block w-full px-4 py-3 hover:border-yin-ink/40">
              <span className={`block font-semibold transition-colors group-hover:text-yang ${nameClass(c.challenge, 15)}`} data-ay-skip="1">{c.challenge}</span>
              <span className="mt-0.5 block text-[12px] text-ink-2">
                <span data-ay-skip="1">{c.kind} · {c.topic}</span> ·{" "}
                {c.settled ? "settled at its full moon" : "open until its full moon"}
              </span>
            </Card>
          </li>
        ))}
      </ul>
    </section>
  );
}

export default function Account() {
  // `acct` (not the legacy `ay_acct` — the i18n layer strips `ay_*` query params).
  const acct = typeof window !== "undefined" ? new URLSearchParams(window.location.search).get("acct") : null;
  const [d, setD] = useState<Dashboard | null>(null);
  // Open the editor directly when arrived from the user-drawer "Settings" link (?settings=1).
  const [editing, setEditing] = useState(() => typeof window !== "undefined" && new URLSearchParams(window.location.search).has("settings"));
  const [loaded, setLoaded] = useState(false);
  useEffect(() => {
    if (isLoggedIn()) { getDashboard().then((x) => { setD(x); setLoaded(true); }).catch(() => setLoaded(true)); }
    else { setLoaded(true); }
  }, []);

  useEffect(() => {
    if (typeof window === "undefined") return;
    const onHappy = (ev: Event) => {
      const detail = (ev as CustomEvent<HappyUpdatedDetail>).detail;
      if (!detail) return;
      setD((prev) => (prev ? { ...prev, user: { ...prev.user, happyScore: detail.score, happyStatus: detail.status } } : prev));
    };
    window.addEventListener(HAPPY_UPDATED_EVENT, onHappy);
    return () => window.removeEventListener(HAPPY_UPDATED_EVENT, onHappy);
  }, []);

  // Change just the avatar — one click on the camera badge, pick a file, preview auto-cropped
  // vs original framing, and save. Falls back cleanly to shrink-only upload on no_face/error.
  const photoRef = useRef<HTMLInputElement>(null);
  const [photoBusy, setPhotoBusy] = useState(false);
  const [photoErr, setPhotoErr] = useState("");
  const [photoNotice, setPhotoNotice] = useState("");
  const [pendingPhoto, setPendingPhoto] = useState<{ cropped: string; original: string; useCropped: boolean } | null>(null);

  async function uploadAvatarImage(imageDataUrl: string, notice = "") {
    const r = await VerifyApi.setPhoto(imageDataUrl);
    if (r?.avatar) {
      setD((prev) => (prev ? { ...prev, user: { ...prev.user, avatar: r.avatar! } } : prev));
      setPendingPhoto(null);
      setPhotoNotice(notice);
      void triggerAvatarMlHooks(r.avatar, imageDataUrl);
    } else {
      setPhotoErr(r?.message || r?.error || "Couldn't update your photo.");
    }
  }

  async function changePhoto(file: File | null) {
    if (!file) return;
    setPhotoBusy(true); setPhotoErr(""); setPhotoNotice("");
    try {
      const prepared = await prepareProfilePhoto(file, "avatar", 512, 0.9);
      if (prepared.status === "cropped" && prepared.cropped) {
        setPendingPhoto({ cropped: prepared.cropped, original: prepared.original, useCropped: true });
      } else {
        const notice =
          prepared.status === "no_face"
            ? "No face detected — uploaded your original photo."
            : "Auto-crop unavailable — uploaded your original photo.";
        await uploadAvatarImage(prepared.original, notice);
      }
    } catch { setPhotoErr("Couldn't read that image."); }
    finally { setPhotoBusy(false); }
  }

  async function savePendingPhoto() {
    if (!pendingPhoto || photoBusy) return;
    setPhotoBusy(true); setPhotoErr(""); setPhotoNotice("");
    try {
      const chosen = pendingPhoto.useCropped ? pendingPhoto.cropped : pendingPhoto.original;
      await uploadAvatarImage(chosen);
    } catch { setPhotoErr("Couldn't update your photo."); }
    finally { setPhotoBusy(false); }
  }

  if (!isLoggedIn()) {
    return <SignInGate title="Your account" body="Sign in to see your courses, coins, and certificates." />;
  }
  if (!d) {
    // Loaded but no dashboard (e.g. session expired / not really authed) — don't hang on a spinner.
    return loaded
      ? <SignInGate title="Your account" body="We couldn't load your account. Please sign in again." />
      : <StatusNote className="py-16">Loading…</StatusNote>;
  }

  const displayName = resolveProfileName(d.user);

  return (
    <div className="flex flex-col gap-8">
      <header className="flex flex-col items-start gap-5 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
        <div className="flex min-w-0 grow shrink basis-0 items-center gap-4 sm:basis-auto">
          <div className="relative shrink-0">
            <span data-ay-skip="1" className="inline-flex">
              <Avatar src={d.user.avatar} name={displayName} palm={d.user.palm} {...happyProps(d.user)} showHappyPct className="h-16 w-16 ring-2 ring-line" />
            </span>
            <button type="button" data-goal="change-photo" onClick={() => photoRef.current?.click()} disabled={photoBusy}
              aria-label="Change profile picture" title="Change profile picture"
              className="absolute -bottom-1 -end-1 z-20 grid h-7 w-7 place-items-center rounded-full border border-line bg-space-2 text-ink-2 shadow-md transition-colors hover:border-yang/50 hover:text-yang disabled:opacity-50">
              {photoBusy
                ? <svg viewBox="0 0 24 24" width="13" height="13" className="animate-spin" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden><path d="M21 12a9 9 0 1 1-6.2-8.5" strokeLinecap="round" /></svg>
                : <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z" /><circle cx="12" cy="13" r="4" /></svg>}
            </button>
            <input ref={photoRef} type="file" accept="image/*" className="hidden" onChange={(e) => { void changePhoto(e.target.files?.[0] || null); e.target.value = ""; }} />
          </div>
          <div className="min-w-0">
            <h1 data-ay-skip="1" className="text-[26px] font-bold leading-tight tracking-tight wrap-anywhere">{displayName}</h1>
            {photoErr && <p className="mt-0.5 text-[12px] text-yin-ink">{photoErr}</p>}
            {photoNotice && !photoErr && <p role="status" className="mt-0.5 text-[12px] text-ink-3">{photoNotice}</p>}
            <div className="mt-1 flex items-center gap-2">
              {d.tier.next
                ? <Pill className="px-3 py-0.5 text-[13px]">{d.tier.pct}% to {d.tier.next}</Pill>
                : <Pill className="px-3 py-0.5 text-[13px]">Top tier</Pill>}
              {d.user.slug && <a href={localePath(`/u/${d.user.slug}/`)} className="text-[13px] text-ink-3 hover:text-yang">View public profile <span aria-hidden className="inline-block rtl:-scale-x-100">→</span></a>}
            </div>
          </div>
        </div>
        <div className="flex min-w-0 max-w-full flex-wrap gap-2">
          <Button variant="outline" onClick={() => setEditing((v) => !v)} aria-pressed={editing} className="h-10 px-4 text-[14px]">{editing ? "Close" : "Edit profile"}</Button>
          <Button variant="outline" href="/issues/" className="h-10 px-4 text-[14px]">Report an issue</Button>
          {/* Immediate sign-out via the API (#42) — the WP logout URL's baked nonce can be stale
              (SW-cached shell) and would stop at WP's confirmation page instead of logging out. */}
          <Button variant="outline" onClick={() => void signOut()} className="h-10 px-4 text-[14px] hover:text-rose-300">Log out</Button>
        </div>
      </header>

      {pendingPhoto && (
        <AvatarCropPreview
          cropped={pendingPhoto.cropped}
          original={pendingPhoto.original}
          useCropped={pendingPhoto.useCropped}
          busy={photoBusy}
          onToggle={(useCropped) => setPendingPhoto((prev) => (prev ? { ...prev, useCropped } : prev))}
          onConfirm={() => void savePendingPhoto()}
          onCancel={() => setPendingPhoto(null)}
        />
      )}

      {/* "Apply for a bursary" buttons across the app link here (?ay_acct=bursary) —
          surface the application form so the goal is actually reachable. */}
      {acct === "bursary" && <BursaryApply />}

      {/* Keep the editor OPEN after a save so the form's "Saved" confirmation actually shows (and
          Save disables, since it's no longer dirty) — auto-closing swallowed the only feedback a bio
          edit gets. The updated d.user flows back so the header reflects a new name immediately; the
          user closes the editor via the header toggle when done. */}
      {editing && <SettingsForm user={d.user} onSaved={(name, bio, slug, ad, names) => setD({ ...d, user: { ...d.user, name, bio, slug: slug || d.user.slug, ...(ad?.adLabel !== undefined ? { adLabel: ad.adLabel } : {}), ...(ad?.adUrl !== undefined ? { adUrl: ad.adUrl } : {}), ...(names?.nameLtr !== undefined ? { nameLtr: names.nameLtr } : {}), ...(names?.nameRtl !== undefined ? { nameRtl: names.nameRtl } : {}) } })} />}

      {/* `lg:` fires at the 1024px viewport — the exact width at which the shell ADDS its 330px
          right column, so the tiles tripled their track count in the same pixel the column lost a
          third of its width (50px of tile at 1100). auto-fit asks the box instead. */}
      <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,10rem),1fr))] gap-4">
        {/* The four real tiles getDashboard composes: Courses, Completed, Points, Coins —
            grid-cols-2 → lg:grid-cols-4 fills every row evenly (no orphan tile / empty column). */}
        {d.stats.map((s) => <Stat key={s.label} label={s.label} value={s.value} sub={s.sub} />)}
      </div>

      <section>
        <div className="flex items-baseline justify-between gap-3">
          <h2 className="text-[20px] font-bold tracking-tight">Your courses</h2>
          {d.courses.some((c) => c.cert) && (
            <span className="text-[13px] font-semibold text-yang">{d.courses.filter((c) => c.cert).length} certificate{d.courses.filter((c) => c.cert).length === 1 ? "" : "s"} earned</span>
          )}
        </div>
        {d.courses.length === 0 ? (
          <p className="mt-3 text-[15px] text-ink-3">You have not joined a course yet. <a href={localePath("/courses/")} className="text-yang hover:underline">Browse courses <span aria-hidden className="inline-block rtl:-scale-x-100">→</span></a></p>
        ) : (
          <ul className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
            {d.courses.map((c) => (
              <li key={c.url} className="flex flex-col items-start gap-1.5">
                <Card as="a" href={localePath(c.url)} className="group block w-full px-4 py-3 hover:border-yin-ink/40">
                  <span className="block text-[15px] font-semibold transition-colors group-hover:text-yang">{c.value}</span>
                  <span className="mt-0.5 block text-[12px] text-ink-3">{c.pct ?? 0}% complete{c.lessons ? ` · ${c.lessons} video${c.lessons === 1 ? "" : "s"}` : ""}</span>
                </Card>
                {c.cert && <CertBadge course={c.id} />}
              </li>
            ))}
          </ul>
        )}
      </section>

      <ParticipationCerts />

      <HappyScoreCard
        user={d.user}
        onChange={(happyScore, happyStatus) =>
          setD((prev) => (prev ? { ...prev, user: { ...prev.user, happyScore, happyStatus } } : prev))
        }
      />

      <PalmBackPhoto user={d.user} onChange={(palm) => setD((prev) => (prev ? { ...prev, user: { ...prev.user, palm } } : prev))} />

      <FacePrintToggle initialOptOut={d.user.face_print_opt_out} />

      <IdentityVerification />

      <KaggleIdentity />

      <SessionManager />

      <TokenManager />
      <UsageManager />
      <ShellManager />
      <PasskeyManager />

      <PurgeContent />
      <DeleteAccount />
    </div>
  );
}
