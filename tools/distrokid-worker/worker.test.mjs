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
  setAiDisclosureYes,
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
  locatorElements = {},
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
    async evaluate(fn, arg) {
      if (typeof evaluateImpl === 'function') {
        return evaluateImpl(fn, arg);
      }
      return null;
    },
    locator(selector) {
      const elems = locatorElements[selector] || null;
      const exists = presentSet.has(selector) || Boolean(elems && elems.length > 0);
      const countVal = Object.prototype.hasOwnProperty.call(counts, selector)
        ? counts[selector]
        : elems
          ? elems.length
          : exists
            ? 1
            : 0;
      const opts = selectOptions[selector] || null;
      const makeItem = (index = 0) => {
        const el = elems ? elems[index] || null : null;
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
          async isDisabled() {
            return Boolean(el && el.disabled);
          },
          async check() {
            if (el) el.checked = true;
            checks.push(countVal > 1 ? `${selector}[${index}]` : selector);
          },
          async isChecked() {
            if (aiCheckReturnFalse[selector]) return false;
            return el ? Boolean(el.checked) : true;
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
            if (el && el._throwEvaluate) {
              throw new Error('Simulated evaluate error');
            }
            return fn(
              el || {
                tagName: locatorTagNames[selector] || (opts ? 'SELECT' : 'INPUT'),
                options: opts || [],
              },
              arg
            );
          },
        };
        return item;
      };
      return makeItem(0);
    },
  };
  return page;
}

/**
 * Minimal fake DOM tree for executing the real `page.evaluate` callbacks from `worker.mjs`.
 */
function matchesSingleSelector(node, rawSel) {
  const sel = rawSel.trim();
  if (!sel || !node || !node.tagName) return false;

  const labelForMatch = sel.match(/^label\[for="([^"]+)"\]$/i);
  if (labelForMatch) {
    const target = labelForMatch[1].replace(/\\(.)/g, '$1');
    return node.tagName === 'LABEL' && node.htmlFor === target;
  }

  const attrContainsMatch = sel.match(/^\[(class|id)\*="([^"]+)"(?:\s+i)?\]$/i);
  if (attrContainsMatch) {
    const attr = attrContainsMatch[1].toLowerCase() === 'class' ? node.className : node.id;
    return String(attr || '').toLowerCase().includes(attrContainsMatch[2].toLowerCase());
  }

  const inputTypeMatch = sel.match(/^input\[type="([^"]+)"\]$/i);
  if (inputTypeMatch) {
    return node.tagName === 'INPUT' && String(node.type || '').toLowerCase() === inputTypeMatch[1].toLowerCase();
  }

  return node.tagName === sel.toUpperCase();
}

function matchesSelectorList(node, selectorList) {
  return String(selectorList || '')
    .split(',')
    .some((part) => matchesSingleSelector(node, part));
}

function makeFakeNode({
  tagName = 'div',
  type = '',
  id = '',
  name = '',
  className = '',
  value = '',
  htmlFor = '',
  text = '',
  disabled = false,
  checked = false,
  required = false,
  ariaRequired = '',
  options = [],
  children = [],
} = {}) {
  const node = {
    tagName: tagName.toUpperCase(),
    type,
    id,
    name,
    className,
    value,
    htmlFor,
    disabled,
    checked,
    required,
    options,
    children: [],
    parentElement: null,
    nextElementSibling: null,
    nextSibling: null,
    get textContent() {
      return [text, ...this.children.map((c) => c.textContent)].filter(Boolean).join(' ').trim();
    },
    get innerText() {
      return this.textContent;
    },
    getAttribute(attr) {
      if (attr === 'aria-required') return ariaRequired || null;
      if (attr === 'for') return this.htmlFor || null;
      return null;
    },
    click() {
      if (this.disabled) return;
      if (this.tagName === 'INPUT' && this.type === 'radio') {
        this.checked = true;
      } else if (this.tagName === 'INPUT' && this.type === 'checkbox') {
        this.checked = !this.checked;
      }
    },
    dispatchEvent() {
      return true;
    },
    closest(selectorList) {
      let cur = this;
      while (cur) {
        if (matchesSelectorList(cur, selectorList)) return cur;
        cur = cur.parentElement;
      }
      return null;
    },
    querySelectorAll(selectorList) {
      const out = [];
      const walk = (n) => {
        for (const child of n.children) {
          if (matchesSelectorList(child, selectorList)) out.push(child);
          walk(child);
        }
      };
      walk(this);
      return out;
    },
    querySelector(selectorList) {
      return this.querySelectorAll(selectorList)[0] || null;
    },
  };

  for (let i = 0; i < children.length; i += 1) {
    const child = children[i];
    child.parentElement = node;
    node.children.push(child);
  }
  for (let i = 0; i < node.children.length; i += 1) {
    node.children[i].nextElementSibling = node.children[i + 1] || null;
    node.children[i].nextSibling = node.children[i + 1] || null;
  }
  return node;
}

function makeFakeDocument(rootChildren = []) {
  const root = makeFakeNode({ tagName: 'body', children: rootChildren });
  return {
    body: root,
    querySelectorAll: (sel) => root.querySelectorAll(sel),
    querySelector: (sel) => root.querySelector(sel),
  };
}

function runWithFakeDocument(doc, fn, arg) {
  const hadDoc = Object.prototype.hasOwnProperty.call(globalThis, 'document');
  const prevDoc = globalThis.document;
  globalThis.document = doc;
  try {
    return fn(arg);
  } finally {
    if (hadDoc) {
      globalThis.document = prevDoc;
    } else {
      delete globalThis.document;
    }
  }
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

test('isMandatoryAgreementCheckbox accepts mandatory confirmations and rejects paid extras, Mixea, and non-mandatory boxes', () => {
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

  // Paid extras & Mixea -> ALWAYS false (even if marked required or via sectionText)
  const paidExtras = [
    { name: 'extra_mixea', labelText: 'Mixea AI Mastering ($9.99/yr)', required: true },
    { name: 'extra_store_maximizer', labelText: 'Store Maximizer ($7.95/yr)' },
    { name: 'extra_legacy', labelText: 'Leave a Legacy ($29 one-time)' },
    { name: 'extra_cid', labelText: 'YouTube Content ID ($4.95/yr + 20% of YouTube ad revenue)' },
    { name: 'extra_shazam', labelText: 'Shazam & iPhone Siri ($0.99/yr)' },
    { name: 'extra_loudness', labelText: 'Loudness Normalisation ($2.99 one-time)' },
    { name: 'extra_dolby', labelText: 'Dolby Atmos spatial audio' },
    { name: 'extra_wheel', labelText: 'Wheel of Playlist promo' },
    { name: 'chkbox_addon', labelText: 'Enable this feature', sectionText: 'Album Extras: Mixea Mastering $9.99/yr' },
  ];
  for (const extra of paidExtras) {
    assert.equal(isPaidExtraCheckbox(extra), true, `expected paid extra: ${extra.labelText}`);
    assert.equal(isMandatoryAgreementCheckbox(extra), false, `must not check paid extra: ${extra.labelText}`);
  }

  // Non-mandatory / negated checkboxes -> false (even if sectionText mentions agreement)
  assert.equal(
    isMandatoryAgreementCheckbox({
      name: 'explicit1',
      labelText: 'Explicit lyrics',
    }),
    false
  );
  assert.equal(
    isMandatoryAgreementCheckbox({
      id: 'non_mandatory',
      name: 'chkboxPromo',
      labelText: 'Subscribe to promotional emails',
      sectionText: 'Important agreement section',
    }),
    false
  );
  assert.equal(
    isMandatoryAgreementCheckbox({
      id: 'not-mandatory',
      name: 'newsletter',
      labelText: 'This is a non-mandatory newsletter option',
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

test('fillDistroKidUploadForm supports <select> artist dropdown and fails closed on missing option, <select> fallback, or missing artist control', async () => {
  // DISTROKID_SELECTORS.artist must not contain untyped #artistName
  const artistParts = DISTROKID_SELECTORS.artist.split(',').map((s) => s.trim());
  assert.equal(artistParts.includes('#artistName'), false);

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

  // If the dropdown does not contain the allowed artist, fail closed (never fall through to page.fill)
  const missingOptPage = makeMockPage({
    present: Object.values(DISTROKID_SELECTORS),
    selectOptions: {
      [DISTROKID_SELECTORS.artistSelect]: [{ value: '101', text: 'ArtaQuest' }],
    },
  });
  await assert.rejects(
    () => fillDistroKidUploadForm(missingOptPage, { artist_name: 'ArtaCEO', title: 'No Slot' }, { audioPath: '/tmp/track.mp3' }),
    (err) => err && err.code === 'artist_select_failed'
  );
  assert.equal(missingOptPage.fills.length, 0);

  // Even if artist locator resolves to a <select>, never call page.fill()
  const selectTagOnArtistPage = makeMockPage({
    present: Object.values(DISTROKID_SELECTORS).filter((s) => s !== DISTROKID_SELECTORS.artistSelect),
    selectOptions: {
      [DISTROKID_SELECTORS.artist]: [{ value: '101', text: 'ArtaQuest' }],
    },
    locatorTagNames: {
      [DISTROKID_SELECTORS.artist]: 'SELECT',
    },
  });
  await assert.rejects(
    () => fillDistroKidUploadForm(selectTagOnArtistPage, { artist_name: 'ArtaCEO', title: 'Select Tag Guard' }, { audioPath: '/tmp/track.mp3' }),
    (err) => err && err.code === 'artist_select_failed'
  );
  assert.equal(selectTagOnArtistPage.fills.length, 0);

  // If neither artistSelect nor artist input exists, fail closed with missing_artist_control
  const noArtistPage = makeMockPage({
    present: Object.values(DISTROKID_SELECTORS).filter(
      (s) => s !== DISTROKID_SELECTORS.artistSelect && s !== DISTROKID_SELECTORS.artist
    ),
  });
  await assert.rejects(
    () => fillDistroKidUploadForm(noArtistPage, { artist_name: 'ArtaQuest', title: 'No Artist Field' }, { audioPath: '/tmp/track.mp3' }),
    (err) => err && err.code === 'missing_artist_control'
  );
});

test('fillDistroKidUploadForm fails closed when either AI disclosure flag, confirmation, or agreements are missing', async () => {
  assert.match(AI_DISCLOSURE_QUESTIONS.artwork.label, /artwork contain mostly AI-generated/i);
  assert.match(AI_DISCLOSURE_QUESTIONS.song.label, /song include AI-generated music, vocals, or lyrics/i);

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

  // Unconfirmed AI radio (isChecked() returns false) must fail closed
  const unconfirmedSong = makeMockPage({
    aiCheckReturnFalse: { [DISTROKID_SELECTORS.aiSongYes]: true },
  });
  await assert.rejects(
    () => setAiDisclosureFlags(unconfirmedSong),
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
  const badArtistPage = makeMockPage();
  await assert.rejects(
    () => fillDistroKidUploadForm(badArtistPage, { artist_name: 'UnauthorizedArtist', title: 'T4' }, { audioPath: '/tmp/t.mp3' }),
    (err) => err && err.code === 'invalid_artist_name'
  );
  assert.equal(badArtistPage.fills.length, 0);
  assert.equal(badArtistPage.checks.length, 0);
});

test('setAiDisclosureFlags executes real DOM callback and fails closed when one AI question is missing in a shared <form>', async () => {
  // Happy path: both AI disclosure questions have dedicated containers (radio + select)
  const artYes = makeFakeNode({ tagName: 'input', type: 'radio', id: 'art_yes', name: 'dk_ai_art', value: 'yes' });
  const artNo = makeFakeNode({ tagName: 'input', type: 'radio', id: 'art_no', name: 'dk_ai_art', value: 'no' });
  const songSelect = makeFakeNode({
    tagName: 'select',
    id: 'dk_ai_song',
    name: 'dk_ai_song',
    options: [
      { value: 'no', text: 'No' },
      { value: 'yes', text: 'Yes' },
    ],
  });
  const explicitYes = makeFakeNode({ tagName: 'input', type: 'radio', id: 'exp_yes', name: 'explicit_flag', value: 'yes' });

  const happyDoc = makeFakeDocument([
    makeFakeNode({
      tagName: 'form',
      children: [
        makeFakeNode({
          tagName: 'div',
          text: 'Explicit lyrics?',
          children: [makeFakeNode({ tagName: 'label', text: 'Yes', children: [explicitYes] })],
        }),
        makeFakeNode({
          tagName: 'fieldset',
          text: 'Does this artwork contain mostly AI-generated content?',
          children: [
            makeFakeNode({ tagName: 'label', text: 'Yes', children: [artYes] }),
            makeFakeNode({ tagName: 'label', text: 'No', children: [artNo] }),
          ],
        }),
        makeFakeNode({
          tagName: 'div',
          text: 'Does this song include AI-generated music, vocals, or lyrics?',
          children: [songSelect],
        }),
      ],
    }),
  ]);

  const happyPage = makeMockPage({
    present: [],
    evaluateImpl: (fn, arg) => runWithFakeDocument(happyDoc, fn, arg),
  });
  const aiRes = await setAiDisclosureFlags(happyPage);
  assert.equal(aiRes.artwork.ok, true);
  assert.equal(aiRes.artwork.method, 'dom_radio');
  assert.equal(artYes.checked, true);
  assert.equal(aiRes.song.ok, true);
  assert.equal(aiRes.song.method, 'dom_select');
  assert.equal(songSelect.value, 'yes');
  assert.equal(explicitYes.checked, false, 'Unrelated explicit radio must not be clicked');

  // Regression: artwork AI question has NO radio control, while explicit "Yes" radio and song AI radio exist in the same <form> and wrapper <div>
  const regExplicitYes = makeFakeNode({ tagName: 'input', type: 'radio', id: 'reg_exp_yes', name: 'explicit_flag', value: 'yes' });
  const regSongYes = makeFakeNode({ tagName: 'input', type: 'radio', id: 'reg_song_yes', name: 'dk_ai_song', value: 'yes' });
  const regSongNo = makeFakeNode({ tagName: 'input', type: 'radio', id: 'reg_song_no', name: 'dk_ai_song', value: 'no' });

  const missingArtworkDoc = makeFakeDocument([
    makeFakeNode({
      tagName: 'form',
      children: [
        makeFakeNode({
          tagName: 'div',
          children: [
            makeFakeNode({ tagName: 'div', text: 'Does this artwork contain mostly AI-generated content?' }),
            makeFakeNode({
              tagName: 'div',
              text: 'Explicit lyrics?',
              children: [makeFakeNode({ tagName: 'label', text: 'Yes', children: [regExplicitYes] })],
            }),
            makeFakeNode({
              tagName: 'div',
              text: 'Does this song include AI-generated music, vocals, or lyrics?',
              children: [
                makeFakeNode({ tagName: 'label', text: 'Yes', children: [regSongYes] }),
                makeFakeNode({ tagName: 'label', text: 'No', children: [regSongNo] }),
              ],
            }),
          ],
        }),
      ],
    }),
  ]);

  const missingArtworkPage = makeMockPage({
    present: [],
    evaluateImpl: (fn, arg) => runWithFakeDocument(missingArtworkDoc, fn, arg),
  });
  await assert.rejects(
    () => setAiDisclosureYes(missingArtworkPage, 'artwork'),
    (err) => err && err.code === 'missing_ai_artwork_flag'
  );
  assert.equal(regExplicitYes.checked, false, 'Must not click unrelated explicit Yes radio');
  assert.equal(regSongYes.checked, false, 'Must not click the other AI question radio');

  // Regression: container holding multiple distinct radio name groups is rejected
  const multiArtYes = makeFakeNode({ tagName: 'input', type: 'radio', name: 'dk_ai_art', value: 'yes' });
  const multiOtherYes = makeFakeNode({ tagName: 'input', type: 'radio', name: 'previously_released', value: 'yes' });
  const multiGroupDoc = makeFakeDocument([
    makeFakeNode({
      tagName: 'div',
      text: 'Does this artwork contain mostly AI-generated content?',
      children: [
        makeFakeNode({ tagName: 'label', text: 'Yes', children: [multiArtYes] }),
        makeFakeNode({ tagName: 'label', text: 'Yes', children: [multiOtherYes] }),
      ],
    }),
  ]);
  const multiGroupPage = makeMockPage({
    present: [],
    evaluateImpl: (fn, arg) => runWithFakeDocument(multiGroupDoc, fn, arg),
  });
  await assert.rejects(
    () => setAiDisclosureYes(multiGroupPage, 'artwork'),
    (err) => err && err.code === 'missing_ai_artwork_flag'
  );
  assert.equal(multiArtYes.checked, false);
  assert.equal(multiOtherYes.checked, false);
});

test('checkMandatoryAgreements executes real DOM callback, skips Mixea/paid extras (including via sectionText)/disabled, and never falls through on live DOM', async () => {
  const mixeaCb = makeFakeNode({ tagName: 'input', type: 'checkbox', id: 'mixea_cb', name: 'confirm_mixea' });
  const legacyCb = makeFakeNode({ tagName: 'input', type: 'checkbox', id: 'legacy_cb', name: 'extra_legacy' });
  const sectionPaidCb = makeFakeNode({ tagName: 'input', type: 'checkbox', id: 'sec_paid_cb', name: 'chkbox_opt' });
  const disabledCb = makeFakeNode({ tagName: 'input', type: 'checkbox', id: 'disabled_cb', name: 'confirm_disabled', disabled: true, required: true });
  const nonMandCb = makeFakeNode({ tagName: 'input', type: 'checkbox', id: 'non_mandatory', name: 'chkboxPromo' });
  const mand1 = makeFakeNode({ tagName: 'input', type: 'checkbox', id: 'c1', name: 'confirm_1', required: true });
  const mand2 = makeFakeNode({ tagName: 'input', type: 'checkbox', id: 'c2', name: 'confirm_2' });

  const agreeDoc = makeFakeDocument([
    makeFakeNode({
      tagName: 'div',
      className: 'album-extras-section',
      children: [
        makeFakeNode({ tagName: 'label', text: 'Mixea Mastering ($9.99/yr)', children: [mixeaCb] }),
        makeFakeNode({ tagName: 'label', text: 'Leave a Legacy ($29 one-time)', children: [legacyCb] }),
      ],
    }),
    // Paid extra without "extra"/"mixea" class or id, detected via bounded enclosing sectionText
    makeFakeNode({
      tagName: 'section',
      text: 'Store Maximizer ($7.95/yr)',
      children: [makeFakeNode({ tagName: 'label', text: 'Enable', children: [sectionPaidCb] })],
    }),
    makeFakeNode({
      tagName: 'div',
      className: 'mandatoryCheckboxes',
      children: [
        makeFakeNode({ tagName: 'label', text: 'I recorded this music and am authorized to sell it.', children: [mand1] }),
        makeFakeNode({ tagName: 'label', text: 'I have read and agree to the DistroKid Distribution Agreement.', children: [mand2] }),
        makeFakeNode({ tagName: 'label', text: 'I confirm this disabled item.', children: [disabledCb] }),
        makeFakeNode({ tagName: 'label', text: 'Subscribe to promotional tips.', children: [nonMandCb] }),
      ],
    }),
  ]);

  const domAgreePage = makeMockPage({
    present: [],
    evaluateImpl: (fn, arg) => runWithFakeDocument(agreeDoc, fn, arg),
  });

  const res = await checkMandatoryAgreements(domAgreePage);
  assert.equal(res.checkedCount, 2);
  assert.equal(res.skippedPaidExtras, 3);
  assert.equal(mixeaCb.checked, false, 'Mixea must stay unchecked');
  assert.equal(legacyCb.checked, false, 'Leave a Legacy must stay unchecked');
  assert.equal(sectionPaidCb.checked, false, 'Paid extra identified via sectionText must stay unchecked');
  assert.equal(disabledCb.checked, false, 'Disabled checkbox must stay unchecked');
  assert.equal(nonMandCb.checked, false, 'Non-mandatory checkbox must stay unchecked');
  assert.equal(mand1.checked, true, 'Mandatory confirmation 1 must be checked');
  assert.equal(mand2.checked, true, 'Mandatory agreement 2 must be checked');

  // If live DOM scan ran and only paid extras existed (checkedCount === 0), MUST fail closed without falling through to locator
  const onlyPaidCb = makeFakeNode({ tagName: 'input', type: 'checkbox', id: 'only_mixea', name: 'confirm_mixea' });
  const onlyPaidDoc = makeFakeDocument([
    makeFakeNode({
      tagName: 'div',
      className: 'album-extras',
      children: [makeFakeNode({ tagName: 'label', text: 'Mixea AI Mastering ($9.99/yr)', children: [onlyPaidCb] })],
    }),
  ]);
  const noFallthroughPage = makeMockPage({
    present: [DISTROKID_SELECTORS.agreements],
    evaluateImpl: (fn, arg) => runWithFakeDocument(onlyPaidDoc, fn, arg),
  });
  await assert.rejects(
    () => checkMandatoryAgreements(noFallthroughPage),
    (err) => err && err.code === 'missing_agreement_checkboxes'
  );
  assert.equal(noFallthroughPage.checks.length, 0, 'Must not fall through to unfiltered locator loop');
});

test('checkMandatoryAgreements locator fallback skips paid extras (including via sectionText), disabled, non-mandatory, and evaluate errors', async () => {
  const mixeaEl = makeFakeNode({ tagName: 'input', type: 'checkbox', name: 'confirm_mixea', id: 'mixea1' });
  makeFakeNode({ tagName: 'div', className: 'mixea-upsell', children: [makeFakeNode({ tagName: 'label', text: 'Confirm Mixea ($9.99/yr)', children: [mixeaEl] })] });

  const sectionPaidEl = makeFakeNode({ tagName: 'input', type: 'checkbox', name: 'chkbox_opt', id: 'sec_paid_loc' });
  makeFakeNode({
    tagName: 'section',
    text: 'Paid Extras: Store Maximizer ($7.95/yr)',
    children: [makeFakeNode({ tagName: 'div', text: 'Enable', children: [sectionPaidEl] })],
  });

  const disabledEl = makeFakeNode({ tagName: 'input', type: 'checkbox', name: 'confirm_old', disabled: true, required: true });
  const nonMandEl = makeFakeNode({ tagName: 'input', type: 'checkbox', name: 'chkboxPromo', id: 'non_mandatory' });
  makeFakeNode({ tagName: 'label', text: 'Send me promotional emails', children: [nonMandEl] });

  const evalErrEl = { name: 'chkbox_err', id: 'eval_err', _throwEvaluate: true };

  // Special-character id without matching label[for] still captures parent text
  const validEl = makeFakeNode({ tagName: 'input', type: 'checkbox', name: 'chkbox_agreement', id: 'chk"special:1', required: true });
  makeFakeNode({ tagName: 'div', text: 'I have read and agree to the DistroKid Distribution Agreement.', children: [validEl] });

  const fallbackPage = makeMockPage({
    present: [DISTROKID_SELECTORS.agreements],
    locatorElements: {
      [DISTROKID_SELECTORS.agreements]: [mixeaEl, sectionPaidEl, disabledEl, nonMandEl, evalErrEl, validEl],
    },
    evaluateImpl: () => null,
  });

  const res = await checkMandatoryAgreements(fallbackPage);
  assert.equal(res.checkedCount, 1);
  assert.equal(res.skippedPaidExtras, 2);
  assert.equal(mixeaEl.checked, false, 'Locator fallback must skip Mixea');
  assert.equal(sectionPaidEl.checked, false, 'Locator fallback must skip sectionText paid extra');
  assert.equal(disabledEl.checked, false, 'Locator fallback must skip disabled checkbox');
  assert.equal(nonMandEl.checked, false, 'Locator fallback must skip non-mandatory checkbox');
  assert.equal(validEl.checked, true, 'Locator fallback must check valid mandatory agreement');
  assert.deepEqual(fallbackPage.checks, [`${DISTROKID_SELECTORS.agreements}[5]`]);

  // If locator fallback only matches paid extras / disabled / non-mandatory / evaluate errors, fail closed
  const allBlockedPage = makeMockPage({
    present: [DISTROKID_SELECTORS.agreements],
    locatorElements: {
      [DISTROKID_SELECTORS.agreements]: [mixeaEl, sectionPaidEl, disabledEl, nonMandEl, evalErrEl],
    },
    evaluateImpl: () => null,
  });
  await assert.rejects(
    () => checkMandatoryAgreements(allBlockedPage),
    (err) => err && err.code === 'missing_agreement_checkboxes'
  );
  assert.equal(allBlockedPage.checks.length, 0);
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
