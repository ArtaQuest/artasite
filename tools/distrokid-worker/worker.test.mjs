import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';

import {
  ALLOWED_ARTISTS,
  DISTROKID_SELECTORS,
  DistroKidWorker,
  normalizeAllowedArtist,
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

function makeMockPage({
  present = Object.values(DISTROKID_SELECTORS).filter((s) => s !== DISTROKID_SELECTORS.artistSelect),
  selectOptions = {},
  counts = {},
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
    async evaluate(fn, arg) {
      if (typeof evaluateImpl === 'function') {
        return evaluateImpl(fn, arg);
      }
      return null;
    },
    locator(selector) {
      const exists = presentSet.has(selector);
      const countVal = Object.prototype.hasOwnProperty.call(counts, selector) ? counts[selector] : exists ? 1 : 0;
      const opts = selectOptions[selector] || null;
      const makeItem = (index = 0) => {
        const item = {
          async count() {
            return countVal;
          },
          first() {
            return makeItem(0);
          },
          nth(i) {
            return makeItem(i);
          },
          async check() {
            checks.push(countVal > 1 ? `${selector}[${index}]` : selector);
          },
          async isChecked() {
            return true;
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
            return fn({ options: opts || [] }, arg);
          },
        };
        return item;
      };
      return makeItem(0);
    },
  };
  return page;
}

test('normalizeAllowedArtist enforces ArtaQuest/ArtaCEO allowlist and maps legacy aliases', () => {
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

  for (const bad of ['Random Artist', 'ArtaSound', 'UnknownBand', 'Taylor Swift']) {
    assert.throws(
      () => normalizeAllowedArtist(bad),
      (err) => err && err.code === 'invalid_artist_name'
    );
  }
});

test('isMandatoryAgreementCheckbox accepts mandatory confirmations and rejects paid extras / Mixea', () => {
  // Mandatory agreement checkboxes -> true
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'confirm_recorded',
      labelText: 'I recorded this music, and am authorized to sell it in stores worldwide and collect all royalties.',
    }),
    true
  );
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'agree_terms',
      labelText: 'I have read and agree to the terms of the DistroKid Distribution Agreement.',
    }),
    true
  );
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'confirm_artist_name',
      labelText: "I'm not using any other artist's name in my song titles, album title, or artist name, without their approval.",
    }),
    true
  );
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'confirm_yt',
      required: true,
      labelText: "I selected YouTube Music as a store, so I won't email DistroKid asking why it's not on my channel.",
    }),
    true
  );

  // Paid extras & Mixea -> ALWAYS false (even if marked required)
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'extra_mixea',
      labelText: 'Mixea AI Mastering ($9.99/yr)',
      required: true,
    }),
    false
  );
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'extra_store_maximizer',
      labelText: 'Store Maximizer ($7.95/yr)',
    }),
    false
  );
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'extra_legacy',
      labelText: 'Leave a Legacy ($29 one-time)',
    }),
    false
  );
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'extra_cid',
      labelText: 'YouTube Content ID ($4.95/yr + 20% of YouTube ad revenue)',
    }),
    false
  );
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'extra_shazam',
      labelText: 'Shazam & iPhone Siri ($0.99/yr)',
    }),
    false
  );
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'extra_loudness',
      labelText: 'Loudness Normalization ($2.99 one-time)',
    }),
    false
  );
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'explicit1',
      labelText: 'Explicit lyrics',
    }),
    false
  );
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

test('fillDistroKidUploadForm normalizes ArtaSong -> ArtaQuest, sets AI flags and agreements', async () => {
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
    counts: {
      [DISTROKID_SELECTORS.agreements]: 3,
    },
  });

  const res = await fillDistroKidUploadForm(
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

  assert.equal(res.artistName, 'ArtaQuest');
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
    `${DISTROKID_SELECTORS.agreements}[0]`,
    `${DISTROKID_SELECTORS.agreements}[1]`,
    `${DISTROKID_SELECTORS.agreements}[2]`,
  ]);
  assert.deepEqual(page.files, [
    { selector: DISTROKID_SELECTORS.cover, filePath: '/tmp/cover.jpg' },
    { selector: DISTROKID_SELECTORS.audio, filePath: '/tmp/track.mp3' },
  ]);
});

test('fillDistroKidUploadForm supports <select> artist dropdown for ArtaQuest and ArtaCEO', async () => {
  const presentWithSelect = Object.values(DISTROKID_SELECTORS).filter((s) => s !== DISTROKID_SELECTORS.artist);
  const page = makeMockPage({
    present: presentWithSelect,
    selectOptions: {
      [DISTROKID_SELECTORS.artistSelect]: [
        { value: '101', text: 'ArtaQuest' },
        { value: '102', text: 'ArtaCEO' },
      ],
      [DISTROKID_SELECTORS.language]: [{ value: 'en', text: 'English' }],
      [DISTROKID_SELECTORS.genre]: [{ value: '14', text: 'Electronic' }],
    },
  });

  const res = await fillDistroKidUploadForm(
    page,
    { artist_name: 'ArtaCEO', title: 'Personal Track' },
    { audioPath: '/tmp/track.mp3' }
  );

  assert.equal(res.artistName, 'ArtaCEO');
  assert.deepEqual(page.fills, [{ selector: DISTROKID_SELECTORS.title, value: 'Personal Track' }]);
  assert.equal(page.selects[0].selector, DISTROKID_SELECTORS.artistSelect);
  assert.equal(page.selects[0].resolved.value, '102');

  // If the dropdown does not contain the allowed artist, fail closed
  const missingOptPage = makeMockPage({
    present: presentWithSelect,
    selectOptions: {
      [DISTROKID_SELECTORS.artistSelect]: [{ value: '101', text: 'ArtaQuest' }],
    },
  });
  await assert.rejects(
    () => fillDistroKidUploadForm(missingOptPage, { artist_name: 'ArtaCEO', title: 'No Slot' }, { audioPath: '/tmp/track.mp3' }),
    (err) => err && err.code === 'artist_select_failed'
  );
});

test('fillDistroKidUploadForm fails closed when either AI disclosure flag or agreements are missing', async () => {
  const withoutArtworkAi = Object.values(DISTROKID_SELECTORS).filter(
    (s) => s !== DISTROKID_SELECTORS.artistSelect && s !== DISTROKID_SELECTORS.aiArtworkYes
  );
  await assert.rejects(
    () => fillDistroKidUploadForm(makeMockPage({ present: withoutArtworkAi }), { artist_name: 'ArtaQuest', title: 'T1' }, { audioPath: '/tmp/t.mp3' }),
    (err) => err && err.code === 'missing_ai_artwork_flag'
  );

  const withoutSongAi = Object.values(DISTROKID_SELECTORS).filter(
    (s) => s !== DISTROKID_SELECTORS.artistSelect && s !== DISTROKID_SELECTORS.aiSongYes
  );
  await assert.rejects(
    () => fillDistroKidUploadForm(makeMockPage({ present: withoutSongAi }), { artist_name: 'ArtaQuest', title: 'T2' }, { audioPath: '/tmp/t.mp3' }),
    (err) => err && err.code === 'missing_ai_song_flag'
  );

  const withoutAgreements = Object.values(DISTROKID_SELECTORS).filter(
    (s) => s !== DISTROKID_SELECTORS.artistSelect && s !== DISTROKID_SELECTORS.agreements
  );
  await assert.rejects(
    () => fillDistroKidUploadForm(makeMockPage({ present: withoutAgreements }), { artist_name: 'ArtaQuest', title: 'T3' }, { audioPath: '/tmp/t.mp3' }),
    (err) => err && err.code === 'missing_agreement_checkboxes'
  );

  // Disallowed artist rejected before touching form
  await assert.rejects(
    () => fillDistroKidUploadForm(makeMockPage(), { artist_name: 'UnauthorizedArtist', title: 'T4' }, { audioPath: '/tmp/t.mp3' }),
    (err) => err && err.code === 'invalid_artist_name'
  );
});

test('setAiDisclosureFlags and checkMandatoryAgreements work via DOM evaluation and never enable Mixea/extras', async () => {
  // Simulate DOM evaluate returning success for both AI disclosure questions
  const seenPatterns = [];
  const domAiPage = makeMockPage({
    present: [],
    evaluateImpl: (_fn, arg) => {
      seenPatterns.push(arg.patternSource);
      return { ok: true, method: 'dom_radio' };
    },
  });
  const aiRes = await setAiDisclosureFlags(domAiPage);
  assert.equal(aiRes.artwork.ok, true);
  assert.equal(aiRes.song.ok, true);
  assert.equal(seenPatterns.length, 2);
  assert.match(seenPatterns[0], /artwork/i);
  assert.match(seenPatterns[1], /vocals/i);

  // Simulate DOM checkboxes containing both mandatory agreements and paid extras/Mixea
  const domCheckboxes = [
    { name: 'extra_mixea', id: 'mixea', className: 'album-extras', required: false, labelText: 'Mixea Mastering ($9.99/yr)', checked: false },
    { name: 'extra_legacy', id: 'legacy', className: 'album-extras', required: false, labelText: 'Leave a Legacy ($29 one-time)', checked: false },
    { name: 'confirm_1', id: 'c1', className: 'mandatory', required: true, labelText: 'I recorded this music and am authorized to sell it.', checked: false },
    { name: 'confirm_2', id: 'c2', className: 'mandatory', required: false, labelText: 'I have read and agree to the DistroKid Distribution Agreement.', checked: false },
  ];
  const domAgreePage = makeMockPage({
    present: [],
    evaluateImpl: (_fn, arg) => {
      const paidRe = new RegExp(arg.paidSource, arg.paidFlags);
      const mandatoryRe = new RegExp(arg.mandatorySource, arg.mandatoryFlags);
      let checkedCount = 0;
      let skippedPaidCount = 0;
      for (const cb of domCheckboxes) {
        const combined = `${cb.name} ${cb.id} ${cb.className} ${cb.labelText}`;
        if (paidRe.test(combined)) {
          skippedPaidCount += 1;
          continue;
        }
        if (cb.required || mandatoryRe.test(combined)) {
          cb.checked = true;
          checkedCount += 1;
        }
      }
      return { checkedCount, failedCount: 0, skippedPaidCount };
    },
  });

  const count = await checkMandatoryAgreements(domAgreePage);
  assert.equal(count, 2);
  assert.equal(domCheckboxes[0].checked, false, 'Mixea must stay unchecked');
  assert.equal(domCheckboxes[1].checked, false, 'Leave a Legacy must stay unchecked');
  assert.equal(domCheckboxes[2].checked, true, 'Mandatory confirmation 1 must be checked');
  assert.equal(domCheckboxes[3].checked, true, 'Mandatory agreement 2 must be checked');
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

test('DistroKidWorker.runOnce publishes release, normalizes ArtaSong -> ArtaQuest, and cleans temp dir', async () => {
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
      assert.equal(release.artist_name, 'ArtaQuest');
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

test('DistroKidWorker.runOnce rejects disallowed artist before fetching assets or calling driver', async () => {
  const reports = [];
  let fetched = false;
  let submitted = false;

  const worker = new DistroKidWorker({
    api: {
      async claim() {
        return {
          id: 46,
          claim_token: 'lease_bad_artist',
          release: {
            title: 'Rogue Release',
            artist_name: 'SomeOtherBand',
            audio_url: 'https://artaquest.com/uploads/music/rogue.mp3',
          },
        };
      },
      async reportStatus(p) { reports.push(p); },
    },
    assetFetcher: async () => {
      fetched = true;
      return { audioPath: '/tmp/x.mp3', coverPath: null };
    },
    driver: {
      async submitRelease() {
        submitted = true;
        return { status: 'published', album_uuid: 'X' };
      },
    },
  });

  const res = await worker.runOnce();
  assert.equal(res.status, 'failed');
  assert.equal(res.error_code, 'invalid_artist_name');
  assert.equal(fetched, false);
  assert.equal(submitted, false);
  assert.equal(reports.length, 1);
  assert.equal(reports[0].error_code, 'invalid_artist_name');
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
