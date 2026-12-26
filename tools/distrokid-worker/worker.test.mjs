import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';

import {
  DistroKidWorker,
  detectVerificationChallenge,
  scrubSecrets,
  sanitizeDistroKidUrl,
  isConfirmedDistroKidPublish,
  downloadReleaseAssets,
} from './worker.mjs';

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

test('DistroKidWorker.runOnce publishes release, reports HyperFollow URL, and cleans temp dir', async () => {
  const reports = [];
  let capturedTmpDir = '';

  const job = {
    id: 42,
    track_id: 101,
    claim_token: 'lease_abc123',
    release: {
      title: 'Midnight Signal',
      artist_name: 'Arash',
      audio_url: 'https://artaquest.com/uploads/music/midnight.mp3',
      audio_mime: 'audio/mpeg',
      cover_url: 'https://artaquest.com/uploads/music/midnight.jpg',
      songwriter_credits: 'Arash (AI-assisted via ArtaSound)',
      language: 'English',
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
        assert.equal(release.title, 'Midnight Signal');
        assert.ok(audioPath.endsWith('track.mp3'));
        assert.ok(coverPath.endsWith('cover.jpg'));
        return {
          status: 'published',
          album_uuid: 'DK-ALBUM-998877',
          hyperfollow_url: 'https://distrokid.com/hyperfollow/arash/midnight-signal',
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
    hyperfollow_url: 'https://distrokid.com/hyperfollow/arash/midnight-signal',
    distrokid_url: 'https://distrokid.com/dashboard/album/?albumuuid=DK-ALBUM-998877',
  });

  await assert.rejects(() => fs.access(capturedTmpDir));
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
