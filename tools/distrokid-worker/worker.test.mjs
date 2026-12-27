import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';

import {
  ALLOWED_ARTISTS,
  AI_DISCLOSURE_QUESTIONS,
  DISTROKID_SELECTORS,
  DistroKidWorker,
  normalizeAllowedArtist,
  isPaidExtraCheckbox,
  isMandatoryAgreementCheckbox,
  setAiDisclosureFlags,
  checkMandatoryAgreements,
  detectVerificationChallenge,
  scrubSecrets,
  sanitizeDistroKidUrl,
  isConfirmedDistroKidPublish,
  downloadReleaseAssets,
  fillDistroKidUploadForm,
} from './worker.mjs';

const DEFAULT_TEXT_INPUT_PRESENT = Object.entries(DISTROKID_SELECTORS)
  .filter(([key]) => key !== 'artistSelect')
  .map(([, sel]) => sel);

function makeMockPage({
  present = DEFAULT_TEXT_INPUT_PRESENT,
  selectOptions = {},
  agreementItems = null,
  locatorTagNames = {},
  aiCheckReturnFalse = {},
  evaluateImpl = null,
} = {}) {
  const presentSet = new Set(present);
  const fills = [];
  const selects = [];
  const checks = [];
  const files = [];

  const page = {
    fills,
    selects,
    checks,
    files,
    async fill(selector, value) {
      fills.push({ selector, value });
    },
    async check(selector) {
      checks.push(selector);
    },
    locator(selector) {
      const isAgreements = selector === DISTROKID_SELECTORS.agreements && Array.isArray(agreementItems);
      const exists = isAgreements ? agreementItems.length > 0 : presentSet.has(selector);
      const opts = selectOptions[selector] || null;
      const makeBox = (index) => {
        const meta = isAgreements ? agreementItems[index] : null;
        return {
          async count() {
            return isAgreements ? agreementItems.length : exists ? 1 : 0;
          },
          first() {
            return makeBox(0);
          },
          nth(idx) {
            return makeBox(idx);
          },
          async check() {
            checks.push(meta ? `${selector}#${meta.id || meta.name || index}` : selector);
          },
          async isChecked() {
            return !aiCheckReturnFalse[selector];
          },
          async setInputFiles(filePath) {
            files.push({ selector, filePath });
          },
          async selectOption(arg) {
            if (opts) {
              if (typeof arg === 'string') {
                const hit = opts.find((o) => o.value === arg);
                if (!hit) throw new Error(`Option value not found: ${arg}`);
                selects.push({ selector, option: arg, resolved: hit });
                return [hit.value];
              }
              if (arg && typeof arg.label === 'string') {
                const hit = opts.find((o) => o.text === arg.label);
                if (!hit) throw new Error(`Option label not found: ${arg.label}`);
                selects.push({ selector, option: arg, resolved: hit });
                return [hit.value];
              }
              if (arg && typeof arg.value === 'string') {
                const hit = opts.find((o) => o.value === arg.value);
                if (!hit) throw new Error(`Option value not found: ${arg.value}`);
                selects.push({ selector, option: arg, resolved: hit });
                return [hit.value];
              }
            }
            selects.push({ selector, option: arg });
            return [];
          },
          async evaluate(fn, arg) {
            if (meta) {
              if (meta.throwOnEvaluate) {
                throw new Error('Simulated DOM evaluate failure');
              }
              return fn(meta, arg);
            }
            return fn(
              {
                tagName: locatorTagNames[selector] || (opts ? 'SELECT' : 'INPUT'),
                options: opts || [],
              },
              arg
            );
          },
        };
      };
      return makeBox(0);
    },
  };
  if (typeof evaluateImpl === 'function') {
    page.evaluate = evaluateImpl;
  }
  return page;
}

test('normalizeAllowedArtist enforces ArtaQuest / ArtaCEO allowlist and maps legacy ArtaSong/ArtaMusic', () => {
  assert.deepEqual(ALLOWED_ARTISTS, ['ArtaQuest', 'ArtaCEO']);
  assert.equal(normalizeAllowedArtist(''), 'ArtaQuest');
  assert.equal(normalizeAllowedArtist('   '), 'ArtaQuest');
  assert.equal(normalizeAllowedArtist(null), 'ArtaQuest');
  assert.equal(normalizeAllowedArtist('ArtaQuest'), 'ArtaQuest');
  assert.equal(normalizeAllowedArtist('artaquest'), 'ArtaQuest');
  assert.equal(normalizeAllowedArtist('ArtaSong'), 'ArtaQuest');
  assert.equal(normalizeAllowedArtist('artasong'), 'ArtaQuest');
  assert.equal(normalizeAllowedArtist('ArtaMusic'), 'ArtaQuest');
  assert.equal(normalizeAllowedArtist('ARTAMUSIC'), 'ArtaQuest');
  assert.equal(normalizeAllowedArtist('ArtaCEO'), 'ArtaCEO');
  assert.equal(normalizeAllowedArtist('artaceo'), 'ArtaCEO');

  for (const bad of ['Random Artist', 'Taylor Swift', 'ArtaSound', 'ArtaFather', 'Some Creator']) {
    assert.throws(
      () => normalizeAllowedArtist(bad),
      (err) => err && err.code === 'disallowed_artist'
    );
  }
});

test('isMandatoryAgreementCheckbox accepts required agreements and rejects paid extras, Mixea, and non-mandatory opt-ins', () => {
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'chkbox_youtube',
      label: 'I selected YouTube Music as a store, so I will not email DistroKid asking why...',
    }),
    true
  );
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'chkbox_recorded',
      label: 'I recorded this music, and I am authorized to sell it in stores worldwide and collect all royalties.',
    }),
    true
  );
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'chkbox_agreement',
      label: 'I have read and agree to the terms of the DistroKid Distribution Agreement.',
      required: true,
    }),
    true
  );
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'chkbox_promo',
      label: 'Send me occasional marketing announcements',
      required: false,
    }),
    false
  );

  const paidExtras = [
    { name: 'mixea_mastering', label: 'Mixea Instant Mastering ($9.99)', required: false },
    { name: 'chkbox_mixea', label: 'Enable Mixea loudness normalization ($9.99/yr)', required: true },
    { name: 'chkbox_store_maximizer', label: 'Store Maximizer ($7.95/yr)' },
    { name: 'chkbox_content_id', label: 'YouTube Content ID ($4.95/yr + 20%)' },
    { name: 'chkbox_legacy', label: 'Leave a Legacy ($29.00)' },
    { name: 'chkbox_shazam', label: 'Shazam & Siri ($0.99 per year)' },
    { name: 'chkbox_discovery', label: 'Discovery Pack ($0.99/yr)' },
    { name: 'chkbox_social_pack', label: 'Social Media Pack ($4.95/yr)' },
    {
      name: 'chkbox_addon_1',
      label: 'Enable this feature',
      sectionText: 'Album Extras: Mixea Mastering — $9.99/yr',
      required: true,
    },
  ];
  for (const extra of paidExtras) {
    assert.equal(isPaidExtraCheckbox(extra), true, `expected paid extra: ${extra.label}`);
    assert.equal(isMandatoryAgreementCheckbox(extra), false, `must not check paid extra: ${extra.label}`);
  }
});

test('detectVerificationChallenge flags 2FA URLs and prompts, ignores normal upload page', () => {
  assert.equal(detectVerificationChallenge('https://distrokid.com/new/', 'Upload your music').needed, false);
  assert.equal(detectVerificationChallenge('https://distrokid.com/twofactor/', '').needed, true);
  assert.equal(detectVerificationChallenge('https://distrokid.com/signin/', 'Please enter the verification code sent to your email').needed, true);
  assert.equal(detectVerificationChallenge('https://distrokid.com/signin/', 'Complete CAPTCHA to continue').needed, true);
});

test('sanitizeDistroKidUrl accepts only https distrokid.com / hyperfollow.com URLs', () => {
  assert.equal(sanitizeDistroKidUrl('https://distrokid.com/hyperfollow/artaceo/midnight'), 'https://distrokid.com/hyperfollow/artaceo/midnight');
  assert.equal(sanitizeDistroKidUrl('https://hyperfollow.com/artaceo/midnight'), 'https://hyperfollow.com/artaceo/midnight');
  assert.equal(sanitizeDistroKidUrl('http://distrokid.com/hyperfollow/artaceo/midnight'), '');
  assert.equal(sanitizeDistroKidUrl('https://evil.example/distrokid'), '');
  assert.equal(sanitizeDistroKidUrl('javascript:alert(1)'), '');
});

test('isConfirmedDistroKidPublish rejects empty or /new/ or /signin/ URLs without release identifiers', () => {
  assert.equal(isConfirmedDistroKidPublish({ album_uuid: '', hyperfollow_url: '', distrokid_url: '' }), false);
  assert.equal(isConfirmedDistroKidPublish({ album_uuid: '', hyperfollow_url: '', distrokid_url: 'https://distrokid.com/new/' }), false);
  assert.equal(isConfirmedDistroKidPublish({ album_uuid: '', hyperfollow_url: '', distrokid_url: 'https://distrokid.com/signin/' }), false);
  assert.equal(isConfirmedDistroKidPublish({ album_uuid: 'DK-123', hyperfollow_url: '', distrokid_url: '' }), true);
  assert.equal(isConfirmedDistroKidPublish({ album_uuid: '', hyperfollow_url: 'https://hyperfollow.com/arash/song', distrokid_url: '' }), true);
  assert.equal(isConfirmedDistroKidPublish({ album_uuid: '', hyperfollow_url: '', distrokid_url: 'https://distrokid.com/dashboard/album/?albumuuid=DK-123' }), true);
});

test('scrubSecrets redacts worker token, passwords, and bearer tokens', () => {
  const secretPass = 'S3cr3tDkPass!';
  const secretTok = 'tok_abcdef0123456789';
  const raw = `Login failed for password=${secretPass} with Bearer ${secretTok} and token=${secretTok}`;
  const cleaned = scrubSecrets(raw, [secretPass, secretTok]);
  assert.ok(!cleaned.includes(secretPass));
  assert.ok(!cleaned.includes(secretTok));
  assert.ok(cleaned.includes('[REDACTED]'));
});

test('fillDistroKidUploadForm maps legacy ArtaSong to ArtaQuest, sets both AI flags to Yes, and checks mandatory agreements', async () => {
  const page = makeMockPage({
    selectOptions: {
      [DISTROKID_SELECTORS.language]: [
        { value: 'en', text: 'English' },
        { value: 'ja', text: 'Japanese' },
      ],
      [DISTROKID_SELECTORS.genre]: [
        { value: '14', text: 'Electronic' },
        { value: '27', text: 'J-Pop' },
      ],
    },
    agreementItems: [
      { id: 'chk_yt', name: 'chkbox_yt', label: 'I selected YouTube Music as a store', required: true },
      { id: 'chk_mixea', name: 'chkbox_mixea', label: 'Mixea Mastering ($9.99)', required: false },
      { id: 'chk_terms', name: 'chkbox_terms', label: 'I have read and agree to the terms of the DistroKid Distribution Agreement.', required: true },
    ],
  });

  await fillDistroKidUploadForm(
    page,
    {
      artist_name: 'ArtaSong',
      title: 'Sakura Horizon',
      language: 'Japanese',
      genre: 'J-Pop',
      songwriter_credits: 'ArtaQuest (AI-assisted via ArtaSound)',
      explicit: false,
    },
    { audioPath: '/tmp/track.mp3', coverPath: '/tmp/cover.jpg' }
  );

  assert.deepEqual(page.fills, [
    { selector: DISTROKID_SELECTORS.artist, value: 'ArtaQuest' },
    { selector: DISTROKID_SELECTORS.title, value: 'Sakura Horizon' },
    { selector: DISTROKID_SELECTORS.songwriter, value: 'ArtaQuest (AI-assisted via ArtaSound)' },
  ]);
  assert.deepEqual(
    page.selects.map((s) => ({ selector: s.selector, option: s.option, value: s.resolved?.value })),
    [
      { selector: DISTROKID_SELECTORS.language, option: { label: 'Japanese' }, value: 'ja' },
      { selector: DISTROKID_SELECTORS.genre, option: { label: 'J-Pop' }, value: '27' },
    ]
  );
  assert.deepEqual(page.checks, [
    DISTROKID_SELECTORS.aiArtworkYes,
    DISTROKID_SELECTORS.aiSongYes,
    `${DISTROKID_SELECTORS.agreements}#chk_yt`,
    `${DISTROKID_SELECTORS.agreements}#chk_terms`,
  ]);
  assert.ok(!page.checks.some((c) => c.includes('chk_mixea')));
  assert.deepEqual(page.files, [
    { selector: DISTROKID_SELECTORS.cover, filePath: '/tmp/cover.jpg' },
    { selector: DISTROKID_SELECTORS.audio, filePath: '/tmp/track.mp3' },
  ]);
});

test('fillDistroKidUploadForm supports DistroKid <select> artist dropdown and fails closed on <select id="artistName"> missing option', async () => {
  assert.equal(
    DISTROKID_SELECTORS.artist.split(',').some((s) => s.trim() === '#artistName'),
    false,
    'DISTROKID_SELECTORS.artist must not include untyped #artistName'
  );

  const presentWithDropdown = Object.entries(DISTROKID_SELECTORS)
    .filter(([key]) => key !== 'artist')
    .map(([, sel]) => sel);

  const page = makeMockPage({
    present: presentWithDropdown,
    selectOptions: {
      [DISTROKID_SELECTORS.artistSelect]: [
        { value: '101', text: 'ArtaQuest' },
        { value: '202', text: 'ArtaCEO' },
      ],
      [DISTROKID_SELECTORS.language]: [{ value: 'en', text: 'English' }],
      [DISTROKID_SELECTORS.genre]: [{ value: '14', text: 'Electronic' }],
    },
  });

  await fillDistroKidUploadForm(
    page,
    { artist_name: 'ArtaCEO', title: 'Founder Anthem', language: 'English', genre: 'Electronic' },
    { audioPath: '/tmp/track.mp3' }
  );

  assert.equal(page.fills.some((f) => f.selector === DISTROKID_SELECTORS.artist), false);
  assert.deepEqual(page.selects[0], {
    selector: DISTROKID_SELECTORS.artistSelect,
    option: { label: 'ArtaCEO' },
    resolved: { value: '202', text: 'ArtaCEO' },
  });

  // Missing option in dropdown with no text fallback fails closed.
  const missingOptPage = makeMockPage({
    present: presentWithDropdown,
    selectOptions: {
      [DISTROKID_SELECTORS.artistSelect]: [{ value: '101', text: 'ArtaQuest' }],
    },
  });
  await assert.rejects(
    () => fillDistroKidUploadForm(missingOptPage, { artist_name: 'ArtaCEO', title: 'Missing' }, { audioPath: '/tmp/track.mp3' }),
    (err) => err && err.code === 'missing_artist_option'
  );

  // Even if both artistSelect and artist locators resolve to <select id="artistName">,
  // missing allowed artist must fail closed with missing_artist_option and never call page.fill().
  const selectIdArtistNamePage = makeMockPage({
    present: Object.values(DISTROKID_SELECTORS),
    selectOptions: {
      [DISTROKID_SELECTORS.artistSelect]: [{ value: '101', text: 'ArtaQuest' }],
    },
    locatorTagNames: {
      [DISTROKID_SELECTORS.artistSelect]: 'SELECT',
      [DISTROKID_SELECTORS.artist]: 'SELECT',
    },
  });
  await assert.rejects(
    () =>
      fillDistroKidUploadForm(
        selectIdArtistNamePage,
        { artist_name: 'ArtaCEO', title: 'Select ArtistName Missing' },
        { audioPath: '/tmp/track.mp3' }
      ),
    (err) => err && err.code === 'missing_artist_option'
  );
  assert.equal(selectIdArtistNamePage.fills.length, 0);
});

test('fillDistroKidUploadForm refuses disallowed artist names before touching the form', async () => {
  const page = makeMockPage();
  await assert.rejects(
    () => fillDistroKidUploadForm(page, { artist_name: 'Unauthorized Band', title: 'Nope' }, { audioPath: '/tmp/track.mp3' }),
    (err) => err && err.code === 'disallowed_artist'
  );
  assert.equal(page.fills.length, 0);
  assert.equal(page.checks.length, 0);
});

test('setAiDisclosureFlags and fillDistroKidUploadForm fail closed when either AI disclosure flag is missing or unchecked', async () => {
  assert.match(AI_DISCLOSURE_QUESTIONS.artwork, /artwork contain mostly AI-generated/i);
  assert.match(AI_DISCLOSURE_QUESTIONS.song, /song include AI-generated music, vocals, or lyrics/i);

  const missingArtwork = makeMockPage({
    present: DEFAULT_TEXT_INPUT_PRESENT.filter((s) => s !== DISTROKID_SELECTORS.aiArtworkYes),
  });
  await assert.rejects(
    () => setAiDisclosureFlags(missingArtwork),
    (err) => err && err.code === 'missing_ai_artwork_disclosure'
  );

  const missingSong = makeMockPage({
    present: DEFAULT_TEXT_INPUT_PRESENT.filter((s) => s !== DISTROKID_SELECTORS.aiSongYes),
  });
  await assert.rejects(
    () => fillDistroKidUploadForm(missingSong, { artist_name: 'ArtaQuest', title: 'No Song AI Flag' }, { audioPath: '/tmp/track.mp3' }),
    (err) => err && err.code === 'missing_ai_song_disclosure'
  );

  const unconfirmedSong = makeMockPage({
    aiCheckReturnFalse: { [DISTROKID_SELECTORS.aiSongYes]: true },
  });
  await assert.rejects(
    () => setAiDisclosureFlags(unconfirmedSong),
    (err) => err && err.code === 'missing_ai_song_disclosure'
  );
});

test('setAiDisclosureFlags DOM fallback stops climbing before a shared container holding both AI questions', async () => {
  const artworkRadio = {
    id: 'art_yes',
    value: 'yes',
    checked: false,
    click() {
      this.checked = true;
    },
    closest() {
      return null;
    },
    parentElement: { textContent: 'Yes' },
    dispatchEvent() {},
  };

  const sharedContainer = {
    textContent: `${AI_DISCLOSURE_QUESTIONS.artwork} Yes No ${AI_DISCLOSURE_QUESTIONS.song}`,
    parentElement: null,
    querySelectorAll(sel) {
      if (sel === 'input[type="radio"]') return [artworkRadio];
      return [];
    },
  };
  const songLabelNode = {
    textContent: AI_DISCLOSURE_QUESTIONS.song,
    parentElement: sharedContainer,
    querySelectorAll() {
      return [];
    },
  };
  const artworkBlock = {
    textContent: `${AI_DISCLOSURE_QUESTIONS.artwork} Yes No`,
    parentElement: sharedContainer,
    querySelectorAll(sel) {
      if (sel === 'input[type="radio"]') return [artworkRadio];
      return [];
    },
  };

  const origDoc = globalThis.document;
  globalThis.document = {
    body: sharedContainer,
    querySelectorAll() {
      return [sharedContainer, artworkBlock, songLabelNode];
    },
    querySelector() {
      return null;
    },
  };
  try {
    const page = makeMockPage({
      present: DEFAULT_TEXT_INPUT_PRESENT.filter(
        (s) => s !== DISTROKID_SELECTORS.aiArtworkYes && s !== DISTROKID_SELECTORS.aiSongYes
      ),
      evaluateImpl: async (fn, arg) => fn(arg),
    });

    await assert.rejects(
      () => setAiDisclosureFlags(page),
      (err) => err && err.code === 'missing_ai_song_disclosure'
    );
    assert.equal(artworkRadio.checked, true);
  } finally {
    if (origDoc === undefined) {
      delete globalThis.document;
    } else {
      globalThis.document = origDoc;
    }
  }
});

test('checkMandatoryAgreements skips paid extras (including container sectionText), disabled, non-mandatory, and evaluate-error boxes', async () => {
  const onlyPaid = makeMockPage({
    agreementItems: [
      { id: 'paid_mixea', name: 'chkbox_mixea', label: 'Mixea Mastering ($9.99)', required: false },
      { id: 'paid_cid', name: 'chkbox_content_id', label: 'YouTube Content ID ($4.95/yr)', required: false },
      {
        id: 'paid_section',
        name: 'chkbox_extra_opt',
        label: 'Enable',
        sectionText: 'Album Extras: Store Maximizer ($7.95/yr)',
        required: true,
      },
    ],
  });
  await assert.rejects(
    () => checkMandatoryAgreements(onlyPaid),
    (err) => err && err.code === 'missing_agreement_checkboxes'
  );
  assert.equal(onlyPaid.checks.length, 0);

  const mixedPage = makeMockPage({
    agreementItems: [
      { id: 'chk_disabled', name: 'chkbox_terms', label: 'Distribution Agreement', required: true, disabled: true },
      { id: 'chk_promo', name: 'chkbox_promo', label: 'Email me tips and offers', required: false },
      { id: 'chk_eval_err', name: 'chkbox_broken', throwOnEvaluate: true },
      {
        id: 'chk_container_paid',
        name: 'chkbox_addon',
        label: 'Add to release',
        closest(sel) {
          if (sel === 'fieldset, section, tr, li') {
            return { textContent: 'Mixea Instant Mastering — $9.99 per year' };
          }
          return null;
        },
        required: true,
      },
      {
        id: 'chk:agree"1',
        name: 'chkbox_agreement',
        label: 'I have read and agree to the terms of the DistroKid Distribution Agreement.',
        required: true,
      },
    ],
  });

  const res = await checkMandatoryAgreements(mixedPage);
  assert.equal(res.checkedCount, 1);
  assert.equal(res.skippedPaidExtras, 1);
  assert.deepEqual(mixedPage.checks, [`${DISTROKID_SELECTORS.agreements}#chk:agree"1`]);

  const missingAgreements = makeMockPage({
    present: DEFAULT_TEXT_INPUT_PRESENT.filter((s) => s !== DISTROKID_SELECTORS.agreements),
  });
  await assert.rejects(
    () => checkMandatoryAgreements(missingAgreements),
    (err) => err && err.code === 'missing_agreement_checkboxes'
  );
});

test('fillDistroKidUploadForm falls back to defaults and supports case-insensitive dropdown matching', async () => {
  const page = makeMockPage({
    selectOptions: {
      [DISTROKID_SELECTORS.language]: [
        { value: 'en', text: 'English' },
        { value: 'ja', text: 'Japanese' },
      ],
      [DISTROKID_SELECTORS.genre]: [
        { value: '14', text: 'Electronic' },
        { value: '27', text: 'J-Pop' },
      ],
    },
  });

  await fillDistroKidUploadForm(
    page,
    {
      artist_name: '   ',
      title: '',
      language: 'japanese',
      genre: 'j-pop',
      explicit: true,
    },
    { audioPath: '/tmp/track.mp3' }
  );

  assert.deepEqual(page.fills, [
    { selector: DISTROKID_SELECTORS.artist, value: 'ArtaQuest' },
    { selector: DISTROKID_SELECTORS.title, value: 'Untitled' },
  ]);
  assert.deepEqual(
    page.selects.map((s) => ({ selector: s.selector, value: s.resolved?.value })),
    [
      { selector: DISTROKID_SELECTORS.language, value: 'ja' },
      { selector: DISTROKID_SELECTORS.genre, value: '27' },
    ]
  );
  assert.deepEqual(page.checks, [
    DISTROKID_SELECTORS.explicit,
    DISTROKID_SELECTORS.aiArtworkYes,
    DISTROKID_SELECTORS.aiSongYes,
    DISTROKID_SELECTORS.agreements,
  ]);

  const defaultsPage = makeMockPage();
  await fillDistroKidUploadForm(defaultsPage, {}, { audioPath: '/tmp/track.mp3' });
  assert.deepEqual(defaultsPage.selects, [
    { selector: DISTROKID_SELECTORS.language, option: { label: 'English' } },
    { selector: DISTROKID_SELECTORS.genre, option: { label: 'Electronic' } },
  ]);
});

test('DistroKidWorker.runOnce returns idle when queue is empty', async () => {
  const reports = [];
  const worker = new DistroKidWorker({
    api: {
      async claim() { return null; },
      async reportStatus(p) { reports.push(p); },
    },
    driver: {
      async submitRelease() { throw new Error('should not be called'); },
    },
  });

  const res = await worker.runOnce();
  assert.deepEqual(res, { idle: true });
  assert.equal(reports.length, 0);
});

test('DistroKidWorker.runOnce publishes release, normalizes legacy ArtaSong to ArtaQuest, and cleans temp dir', async () => {
  const reports = [];
  let capturedTmpDir = '';

  const job = {
    id: 42,
    track_id: 101,
    claim_token: 'lease_abc123',
    release: {
      title: 'Sakura Signal',
      artist_name: 'ArtaSong',
      audio_url: 'https://artaquest.com/uploads/music/sakura.mp3',
      audio_mime: 'audio/mpeg',
      cover_url: 'https://artaquest.com/uploads/music/sakura.jpg',
      songwriter_credits: 'ArtaQuest (AI-assisted via ArtaSound)',
      language: 'Japanese',
      genre: 'J-Pop',
      explicit: false,
    },
  };

  const worker = new DistroKidWorker({
    api: {
      async claim() { return job; },
      async reportStatus(p) { reports.push(p); },
    },
    assetFetcher: async (release, tmpDir) => {
      capturedTmpDir = tmpDir;
      const audioPath = path.join(tmpDir, 'track.mp3');
      const coverPath = path.join(tmpDir, 'cover.jpg');
      await fs.writeFile(audioPath, Buffer.alloc(64, 1));
      await fs.writeFile(coverPath, Buffer.alloc(64, 2));
      return { audioPath, coverPath };
    },
    driver: {
      async submitRelease({ release, audioPath, coverPath }) {
        assert.equal(release.title, 'Sakura Signal');
        assert.equal(release.artist_name, 'ArtaQuest');
        assert.equal(release.language, 'Japanese');
        assert.equal(release.genre, 'J-Pop');
        assert.ok(audioPath.endsWith('track.mp3'));
        assert.ok(coverPath.endsWith('cover.jpg'));
        return {
          status: 'published',
          album_uuid: 'DK-ALBUM-998877',
          hyperfollow_url: 'https://distrokid.com/hyperfollow/artaquest/sakura-signal',
          distrokid_url: 'https://distrokid.com/dashboard/album/?albumuuid=DK-ALBUM-998877',
        };
      },
    },
  });

  const res = await worker.runOnce();
  assert.equal(res.status, 'published');
  assert.equal(res.album_uuid, 'DK-ALBUM-998877');
  assert.equal(reports.length, 1);
  assert.deepEqual(reports[0], {
    job_id: 42,
    claim_token: 'lease_abc123',
    status: 'published',
    album_uuid: 'DK-ALBUM-998877',
    hyperfollow_url: 'https://distrokid.com/hyperfollow/artaquest/sakura-signal',
    distrokid_url: 'https://distrokid.com/dashboard/album/?albumuuid=DK-ALBUM-998877',
  });

  await assert.rejects(() => fs.access(capturedTmpDir));
});

test('DistroKidWorker.runOnce rejects disallowed artist before downloading assets or calling driver', async () => {
  const reports = [];
  let fetcherCalled = false;
  let driverCalled = false;

  const worker = new DistroKidWorker({
    api: {
      async claim() {
        return {
          id: 46,
          claim_token: 'lease_bad_artist',
          release: {
            title: 'Unauthorized Track',
            artist_name: 'Other Artist',
            audio_url: 'https://artaquest.com/uploads/music/other.mp3',
          },
        };
      },
      async reportStatus(p) { reports.push(p); },
    },
    assetFetcher: async () => {
      fetcherCalled = true;
      throw new Error('should not fetch');
    },
    driver: {
      async submitRelease() {
        driverCalled = true;
        throw new Error('should not submit');
      },
    },
  });

  const res = await worker.runOnce();
  assert.equal(fetcherCalled, false);
  assert.equal(driverCalled, false);
  assert.equal(res.status, 'failed');
  assert.equal(res.error_code, 'disallowed_artist');
  assert.equal(reports.length, 1);
  assert.equal(reports[0].error_code, 'disallowed_artist');
});

test('DistroKidWorker.runOnce rejects unconfirmed published outcome stuck on /new/', async () => {
  const reports = [];
  const worker = new DistroKidWorker({
    api: {
      async claim() {
        return {
          id: 45,
          claim_token: 'lease_unconfirmed',
          release: { title: 'Stuck Form', audio_url: 'https://artaquest.com/uploads/music/stuck.mp3' },
        };
      },
      async reportStatus(p) { reports.push(p); },
    },
    assetFetcher: async (_r, tmpDir) => {
      const audioPath = path.join(tmpDir, 'track.mp3');
      await fs.writeFile(audioPath, Buffer.alloc(64, 1));
      return { audioPath, coverPath: null };
    },
    driver: {
      async submitRelease() {
        return {
          status: 'published',
          album_uuid: '',
          hyperfollow_url: '',
          distrokid_url: 'https://distrokid.com/new/',
        };
      },
    },
  });

  const res = await worker.runOnce();
  assert.equal(res.status, 'failed');
  assert.equal(res.error_code, 'unconfirmed_submit');
  assert.equal(reports.length, 1);
  assert.equal(reports[0].status, 'failed');
  assert.equal(reports[0].error_code, 'unconfirmed_submit');
});

test('DistroKidWorker.runOnce pauses cleanly on 2FA as needs_verification without retrying', async () => {
  const reports = [];
  let driverCalls = 0;

  const worker = new DistroKidWorker({
    api: {
      async claim() {
        return {
          id: 43,
          claim_token: 'lease_2fa',
          release: { title: 'Solaris', audio_url: 'https://artaquest.com/uploads/music/solaris.mp3' },
        };
      },
      async reportStatus(p) { reports.push(p); },
    },
    assetFetcher: async (_r, tmpDir) => {
      const audioPath = path.join(tmpDir, 'track.mp3');
      await fs.writeFile(audioPath, Buffer.alloc(64, 1));
      return { audioPath, coverPath: null };
    },
    driver: {
      async submitRelease() {
        driverCalls += 1;
        return {
          status: 'needs_verification',
          note: 'DistroKid requested email 2FA code — complete verification and resume in Studio.',
        };
      },
    },
  });

  const res = await worker.runOnce();
  assert.equal(driverCalls, 1);
  assert.equal(res.status, 'needs_verification');
  assert.equal(reports.length, 1);
  assert.equal(reports[0].status, 'needs_verification');
  assert.equal(reports[0].job_id, 43);
  assert.equal(reports[0].claim_token, 'lease_2fa');
  assert.match(reports[0].verification_note, /2FA/);
});

test('DistroKidWorker.runOnce scrubs credentials on driver failure', async () => {
  const reports = [];
  const secretPass = 'TopSecretDKPassword99';

  const worker = new DistroKidWorker({
    api: {
      async claim() {
        return {
          id: 44,
          claim_token: 'lease_fail',
          release: { title: 'Broken', audio_url: 'https://artaquest.com/uploads/music/broken.mp3' },
        };
      },
      async reportStatus(p) { reports.push(p); },
    },
    assetFetcher: async (_r, tmpDir) => {
      const audioPath = path.join(tmpDir, 'track.mp3');
      await fs.writeFile(audioPath, Buffer.alloc(64, 1));
      return { audioPath, coverPath: null };
    },
    driver: {
      async submitRelease() {
        throw Object.assign(new Error(`Form submit crashed with password=${secretPass}`), { code: 'upload_timeout' });
      },
    },
    secretsToScrub: [secretPass],
  });

  const res = await worker.runOnce();
  assert.equal(res.status, 'failed');
  assert.equal(reports.length, 1);
  assert.equal(reports[0].error_code, 'upload_timeout');
  assert.ok(!reports[0].error_message.includes(secretPass));
  assert.ok(reports[0].error_message.includes('[REDACTED]'));
});

test('downloadReleaseAssets enforces https, missing audio_url, and byte limits', async () => {
  await assert.rejects(
    () => downloadReleaseAssets({ title: 'No audio', audio_url: '' }, '/tmp'),
    (err) => err && err.code === 'missing_audio'
  );
  await assert.rejects(
    () => downloadReleaseAssets({ title: 'Plain HTTP', audio_url: 'http://evil.example/track.mp3' }, '/tmp'),
    (err) => err && err.code === 'invalid_asset_url'
  );
  const tmpDir = await fs.mkdtemp(path.join(os.tmpdir(), 'aq-dk-test-'));
  try {
    const fakeFetch = async () => ({
      ok: true,
      status: 200,
      headers: { get: (k) => (k.toLowerCase() === 'content-length' ? '9999' : '') },
      async arrayBuffer() { return new Uint8Array(9999).buffer; },
    });
    await assert.rejects(
      () => downloadReleaseAssets(
        { title: 'Too Big', audio_url: 'https://artaquest.com/uploads/music/big.mp3' },
        tmpDir,
        fakeFetch,
        { maxAudioBytes: 1024 }
      ),
      (err) => err && err.code === 'audio_too_large'
    );
  } finally {
    await fs.rm(tmpDir, { recursive: true, force: true });
  }
});
