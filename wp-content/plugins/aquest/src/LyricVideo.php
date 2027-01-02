<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Lyric Video Producer — public video generation & programmatic notebook API (#323, #349).
 *
 * Access policy (owner update 2026-12-20 / 2026-12-24):
 *   - Public (anyone, UI or notebook/CLI): track metadata, axis colors, 64-point lightning traces,
 *     programmatic render specs (SRT/LRC/chapters/8-platform release kit), and rate/size-limited
 *     Gemini Speech-to-Text auto-timestamping (with optional BYOK and deterministic even-spacing).
 *   - Admin-only (manage_options, no API tokens): one-click publishing of rendered lyric videos
 *     to ArtaQuest's official Instagram, Facebook, YouTube, X, and Bluesky accounts backed by
 *     AQ Security vault credentials (AQ\LyricVideoPublisher).
 *   - Privacy: zero unreleased lyrics are stored or bundled in the repository; callers always
 *     supply lyrics at runtime.
 */
final class LyricVideo {

	const DEFAULT_MODEL           = 'gemini-3.5-flash-lite';
	const DEFAULT_LYRIC_Y         = 88;
	const MAX_AUDIO_BYTES         = 12582912;  // 12 MiB decoded audio cap
	const MAX_VIDEO_BYTES         = 104857600; // 100 MiB rendered video cap for official publish
	const MAX_THUMB_BYTES         = 4194304;   // 4 MiB thumbnail cap
	const MAX_LYRICS_CHARS        = 20000;
	const MAX_LINE_CHARS          = 300;
	const MAX_LYRIC_LINES         = 400;
	const MAX_TITLE_CHARS         = 160;
	const MAX_ARTIST_CHARS        = 100;
	const MAX_CAPTION_CHARS       = 5000;
	const STT_RATE_LIMIT          = 20;       // Gemini STT requests per hour per user/IP
	const LOCAL_STT_RATE_LIMIT    = 120;      // deterministic even/timestamps requests per hour
	const STT_RATE_WINDOW         = 3600;
	const RENDER_SPEC_RATE_LIMIT  = 60;       // render-spec requests per hour per user/IP
	const RENDER_SPEC_RATE_WINDOW = 3600;
	const KEY_COOLDOWN_S          = 60;

	const ALLOWED_AUDIO_MIMES = [
		'audio/mpeg', 'audio/mp3', 'audio/wav', 'audio/x-wav',
		'audio/ogg', 'audio/webm', 'audio/mp4', 'audio/m4a',
		'audio/aac', 'audio/flac',
	];

	const ALLOWED_VIDEO_MIMES = [
		'video/mp4', 'video/webm', 'video/quicktime',
	];

	const ALLOWED_THUMB_MIMES = [
		'image/png', 'image/jpeg', 'image/jpg',
	];

	const ALLOWED_MODELS = [
		'gemini-3.5-flash-lite',
		'gemini-2.5-flash',
		'gemini-2.5-flash-lite',
		'gemini-2.0-flash',
	];

	const SONG_SEQUENCE = [ 7, 8, 9, 1, 2, 3, 4, 5, 6 ];

	const DUAL_PAIRS = [
		[ 1, 9 ],
		[ 2, 3 ],
		[ 4, 5 ],
		[ 7, 8 ],
	];

	const DUAL_TITLES = [
		'1-9' => 'Battle of Will vs. Faith',
		'9-1' => 'Battle of Faith vs. Will',
		'2-3' => 'Battle for the Mind',
		'3-2' => 'Battle for the Mind',
		'4-5' => 'Battle for the Body',
		'5-4' => 'Battle for the Body',
		'7-8' => 'Battle for Power',
		'8-7' => 'Battle for Power',
	];

	const PLATFORMS = [
		'youtube'    => [ 'name' => 'YouTube (Main Video)',  'ratio' => '16:9', 'specs' => '16:9 · 1920x1080 (1080p) · 60 FPS · Stereo 48kHz', 'launchUrl' => 'https://studio.youtube.com/' ],
		'shorts'     => [ 'name' => 'YouTube Shorts',        'ratio' => '9:16', 'specs' => '9:16 · 1080x1920 · 60 FPS · 15-45s Chorus Cut',    'launchUrl' => 'https://studio.youtube.com/' ],
		'tiktok'     => [ 'name' => 'TikTok',                'ratio' => '9:16', 'specs' => '9:16 · 1080x1920 · 60 FPS · H.264/WebM',           'launchUrl' => 'https://www.tiktok.com/upload' ],
		'instagram'  => [ 'name' => 'Instagram Reels',       'ratio' => '9:16', 'specs' => '9:16 · 1080x1920 · 60 FPS · 1:1 Cover',            'launchUrl' => 'https://www.instagram.com/' ],
		'bsky'       => [ 'name' => 'Bluesky',               'ratio' => '16:9', 'specs' => '16:9 · 1280x720 · <=300 char post + alt text',     'launchUrl' => 'https://bsky.app/' ],
		'x'          => [ 'name' => 'X',                     'ratio' => '16:9', 'specs' => '16:9 · 1280x720 · <=280 char post',                'launchUrl' => 'https://x.com/compose/post' ],
		'facebook'   => [ 'name' => 'Facebook',              'ratio' => '16:9', 'specs' => '16:9 · 1920x1080 · 60 FPS',                        'launchUrl' => 'https://business.facebook.com/' ],
		'soundcloud' => [ 'name' => 'SoundCloud',            'ratio' => '1:1',  'specs' => '1:1 · 1600x1600 Cover · WAV/MP3 Audio',            'launchUrl' => 'https://soundcloud.com/upload' ],
		'linkedin'   => [ 'name' => 'LinkedIn',              'ratio' => '16:9', 'specs' => 'Organization post · video or article link',         'launchUrl' => 'https://www.linkedin.com/' ],
		'threads'    => [ 'name' => 'Threads',               'ratio' => '9:16', 'specs' => 'Video or text · <=500 characters',                  'launchUrl' => 'https://www.threads.net/' ],
	];

	/** Test seams (null in production). */
	public static $http_post   = null;
	public static $throttle_fn = null;
	public static $secrets_fn  = null;
	public static $clock_fn    = null;

	/** In-memory rotation & cooldown state for CLI/tests (persisted in transients in WP). */
	private static $mem_rr       = 0;
	private static $mem_cooldown = [];

	/** Canonical 9-character album registry (Axis Color System). */
	public static function characters() {
		return [
			1 => [ 'id' => 1, 'track' => 4, 'dualOf' => 9,    'dept' => 'Will & Reason',        'axis' => 'Science & Logic Apex', 'archetype' => 'God Killer',       'role' => 'Anti-Hero', 'isHero' => false, 'pillar' => 'center',       'factionLabel' => 'Center',       'color' => '#ffd842', 'x' => 140, 'y' => 34  ],
			2 => [ 'id' => 2, 'track' => 5, 'dualOf' => 3,    'dept' => 'Logic & Law',          'axis' => 'Science & Logic',      'archetype' => 'Tongue Ripper',    'role' => 'Anti-Hero', 'isHero' => false, 'pillar' => 'conservative', 'factionLabel' => 'Conservative', 'color' => '#42a6ff', 'x' => 226, 'y' => 66  ],
			3 => [ 'id' => 3, 'track' => 6, 'dualOf' => 2,    'dept' => 'Pure Science',         'axis' => 'Science & Logic',      'archetype' => 'Mind Bender',      'role' => 'Anti-Hero', 'isHero' => false, 'pillar' => 'liberal',      'factionLabel' => 'Liberal',      'color' => '#a642ff', 'x' => 54,  'y' => 66  ],
			4 => [ 'id' => 4, 'track' => 7, 'dualOf' => 5,    'dept' => 'Defense & Order',      'axis' => 'Mind <-> Spirit',      'archetype' => 'Bone Smasher',     'role' => 'Anti-Hero', 'isHero' => false, 'pillar' => 'conservative', 'factionLabel' => 'Conservative', 'color' => '#42a6ff', 'x' => 226, 'y' => 128 ],
			5 => [ 'id' => 5, 'track' => 8, 'dualOf' => 4,    'dept' => 'Civic Ethics',         'axis' => 'Mind <-> Spirit',      'archetype' => 'Blood Sucker',     'role' => 'Anti-Hero', 'isHero' => false, 'pillar' => 'liberal',      'factionLabel' => 'Liberal',      'color' => '#a642ff', 'x' => 54,  'y' => 128 ],
			6 => [ 'id' => 6, 'track' => 9, 'dualOf' => null, 'dept' => 'Synthesis & Humanity', 'axis' => 'Living Balance',       'archetype' => 'War Breaker',      'role' => 'Sole Hero', 'isHero' => true,  'pillar' => 'center',       'factionLabel' => 'Center',       'color' => '#ffa642', 'x' => 140, 'y' => 144 ],
			7 => [ 'id' => 7, 'track' => 1, 'dualOf' => 8,    'dept' => 'Craft & Stewardship',  'axis' => 'Arts & Faith',         'archetype' => 'Mass Manipulator', 'role' => 'Anti-Hero', 'isHero' => false, 'pillar' => 'conservative', 'factionLabel' => 'Conservative', 'color' => '#42a6ff', 'x' => 226, 'y' => 194 ],
			8 => [ 'id' => 8, 'track' => 2, 'dualOf' => 7,    'dept' => 'Arts & Expression',    'axis' => 'Arts & Faith',         'archetype' => 'War Monger',       'role' => 'Anti-Hero', 'isHero' => false, 'pillar' => 'liberal',      'factionLabel' => 'Liberal',      'color' => '#a642ff', 'x' => 54,  'y' => 194 ],
			9 => [ 'id' => 9, 'track' => 3, 'dualOf' => 1,    'dept' => 'Faith & Belief',       'axis' => 'Arts & Faith Apex',    'archetype' => 'Soul Hunter',      'role' => 'Anti-Hero', 'isHero' => false, 'pillar' => 'center',       'factionLabel' => 'Center',       'color' => '#d94e2a', 'x' => 140, 'y' => 230 ],
		];
	}

	/** 64-point pixel-traced lightning coordinates per track (exact prototype geometry). */
	public static function lightning_traces() {
		static $cache = null;
		if ( null !== $cache ) { return $cache; }
		$raw = '{"7":{"purple":[[0.4813,0.0037],[0.4885,0.0185],[0.4885,0.0333],[0.4948,0.05],[0.4958,0.0648],[0.4969,0.0815],[0.4948,0.0963],[0.4938,0.113],[0.4958,0.1278],[0.501,0.1444],[0.5073,0.1593],[0.5125,0.1759],[0.5156,0.1907],[0.5177,0.2074],[0.5167,0.2222],[0.5188,0.2389],[0.5135,0.2537],[0.5115,0.2704],[0.5062,0.2852],[0.5021,0.3019],[0.5021,0.3167],[0.4969,0.3333],[0.4948,0.3481],[0.499,0.3648],[0.5,0.3796],[0.5,0.3963],[0.5021,0.4111],[0.5042,0.4278],[0.5042,0.4426],[0.5042,0.4593],[0.501,0.4741],[0.4927,0.4907],[0.4979,0.5056],[0.4958,0.5222],[0.4969,0.537],[0.4896,0.5537],[0.4875,0.5685],[0.4802,0.5852],[0.476,0.6],[0.4698,0.6167],[0.4479,0.6315],[0.4417,0.6481],[0.4406,0.663],[0.4396,0.6796],[0.4396,0.6944],[0.4344,0.7111],[0.425,0.7259],[0.425,0.7426],[0.4031,0.7574],[0.3937,0.7741],[0.3937,0.7889],[0.3823,0.8056],[0.4104,0.8204],[0.449,0.837],[0.4531,0.8519],[0.4562,0.8685],[0.4562,0.8833],[0.4875,0.9],[0.4844,0.9148],[0.4865,0.9315],[0.4875,0.9463],[0.4865,0.963],[0.4823,0.9778],[0.4781,0.9944]],"blue":[[0.5573,0.0037],[0.5542,0.0185],[0.551,0.0333],[0.5469,0.05],[0.5385,0.0648],[0.5385,0.0815],[0.5417,0.0963],[0.5427,0.113],[0.5437,0.1278],[0.5448,0.1444],[0.5427,0.1593],[0.5406,0.1759],[0.5344,0.1907],[0.5271,0.2074],[0.524,0.2222],[0.5208,0.2389],[0.5167,0.2537],[0.5188,0.2704],[0.5167,0.2852],[0.5198,0.3019],[0.5208,0.3167],[0.5281,0.3333],[0.5375,0.3481],[0.5323,0.3648],[0.5302,0.3796],[0.525,0.3963],[0.5219,0.4111],[0.5219,0.4278],[0.5125,0.4426],[0.5115,0.4593],[0.5104,0.4741],[0.5115,0.4907],[0.5135,0.5056],[0.5198,0.5222],[0.5198,0.537],[0.5219,0.5537],[0.5198,0.5685],[0.5188,0.5852],[0.5188,0.6],[0.5219,0.6167],[0.5208,0.6315],[0.5156,0.6481],[0.5135,0.663],[0.5062,0.6796],[0.5021,0.6944],[0.4865,0.7111],[0.4844,0.7259],[0.4813,0.7426],[0.4813,0.7574],[0.4854,0.7741],[0.4896,0.7889],[0.4906,0.8056],[0.5,0.8204],[0.5,0.837],[0.5,0.8519],[0.499,0.8685],[0.4948,0.8833],[0.5219,0.9],[0.526,0.9148],[0.525,0.9315],[0.526,0.9463],[0.5177,0.963],[0.5177,0.9778],[0.5188,0.9944]],"clash":[0.5146,0.4426]},"8":{"purple":[[0.4896,0.0037],[0.4896,0.0185],[0.4906,0.0333],[0.4896,0.05],[0.4958,0.0648],[0.4958,0.0815],[0.4948,0.0963],[0.4969,0.113],[0.4979,0.1278],[0.501,0.1444],[0.5042,0.1593],[0.5094,0.1759],[0.5156,0.1907],[0.5156,0.2074],[0.5156,0.2222],[0.5156,0.2389],[0.5135,0.2537],[0.5135,0.2704],[0.5042,0.2852],[0.5042,0.3019],[0.501,0.3167],[0.4958,0.3333],[0.4938,0.3481],[0.4948,0.3648],[0.499,0.3796],[0.499,0.3963],[0.501,0.4111],[0.5031,0.4278],[0.5042,0.4426],[0.5042,0.4593],[0.501,0.4741],[0.501,0.4907],[0.5,0.5056],[0.4979,0.5222],[0.4969,0.537],[0.4792,0.5537],[0.4771,0.5685],[0.4781,0.5852],[0.4771,0.6],[0.4458,0.6167],[0.4458,0.6315],[0.4365,0.6481],[0.4365,0.663],[0.4344,0.6796],[0.4333,0.6944],[0.4302,0.7111],[0.4188,0.7259],[0.4135,0.7426],[0.3979,0.7574],[0.3875,0.7741],[0.3812,0.7889],[0.3719,0.8056],[0.3719,0.8204],[0.4135,0.837],[0.45,0.8519],[0.4521,0.8685],[0.4531,0.8833],[0.4427,0.9],[0.4365,0.9148],[0.4313,0.9315],[0.4156,0.9463],[0.4094,0.963],[0.4062,0.9778],[0.3969,0.9944]],"blue":[[0.5594,0.0037],[0.5563,0.0185],[0.5531,0.0333],[0.5479,0.05],[0.5458,0.0648],[0.5458,0.0815],[0.5458,0.0963],[0.5479,0.113],[0.5479,0.1278],[0.5469,0.1444],[0.5458,0.1593],[0.5417,0.1759],[0.5354,0.1907],[0.5281,0.2074],[0.524,0.2222],[0.5188,0.2389],[0.5135,0.2537],[0.5125,0.2704],[0.5167,0.2852],[0.5198,0.3019],[0.526,0.3167],[0.526,0.3333],[0.5354,0.3481],[0.5333,0.3648],[0.5323,0.3796],[0.5323,0.3963],[0.5229,0.4111],[0.5229,0.4278],[0.5167,0.4426],[0.5104,0.4593],[0.5104,0.4741],[0.5115,0.4907],[0.5135,0.5056],[0.5198,0.5222],[0.5229,0.537],[0.524,0.5537],[0.5281,0.5685],[0.5333,0.5852],[0.5333,0.6],[0.5208,0.6167],[0.5198,0.6315],[0.5156,0.6481],[0.5146,0.663],[0.5073,0.6796],[0.5042,0.6944],[0.4854,0.7111],[0.4823,0.7259],[0.4781,0.7426],[0.476,0.7574],[0.4823,0.7741],[0.4875,0.7889],[0.4906,0.8056],[0.4938,0.8204],[0.5,0.837],[0.499,0.8519],[0.499,0.8685],[0.4938,0.8833],[0.4958,0.9],[0.5,0.9148],[0.525,0.9315],[0.5583,0.9463],[0.5896,0.963],[0.5844,0.9778],[0.5792,0.9944]],"clash":[0.5135,0.537]},"9":{"purple":[[0.4896,0.0037],[0.4875,0.0185],[0.4844,0.0333],[0.4844,0.05],[0.4865,0.0648],[0.4865,0.0815],[0.4917,0.0963],[0.4885,0.113],[0.4844,0.1278],[0.4823,0.1444],[0.4854,0.1593],[0.4917,0.1759],[0.4958,0.1907],[0.4885,0.2074],[0.4906,0.2222],[0.4906,0.2389],[0.4906,0.2537],[0.4865,0.2704],[0.4917,0.2852],[0.4885,0.3019],[0.4823,0.3167],[0.4823,0.3333],[0.4833,0.3481],[0.4844,0.3648],[0.4917,0.3796],[0.4865,0.3963],[0.4896,0.4111],[0.4948,0.4278],[0.4938,0.4426],[0.4979,0.4593],[0.4979,0.4741],[0.4927,0.4907],[0.474,0.5056],[0.4719,0.5222],[0.474,0.537],[0.4677,0.5537],[0.4708,0.5685],[0.4667,0.5852],[0.4667,0.6],[0.4844,0.6167],[0.4854,0.6315],[0.5104,0.6481],[0.5135,0.663],[0.5177,0.6796],[0.5167,0.6944],[0.5188,0.7111],[0.5188,0.7259],[0.5188,0.7426],[0.5188,0.7574],[0.5135,0.7741],[0.5135,0.7889],[0.5094,0.8056],[0.5031,0.8204],[0.4979,0.837],[0.4958,0.8519],[0.4948,0.8685],[0.501,0.8833],[0.499,0.9],[0.5021,0.9148],[0.5021,0.9315],[0.5,0.9463],[0.4948,0.963],[0.4948,0.9778],[0.4969,0.9944]],"blue":[[0.4969,0.0037],[0.4927,0.0185],[0.4906,0.0333],[0.4885,0.05],[0.4906,0.0648],[0.4917,0.0815],[0.4875,0.0963],[0.4813,0.113],[0.4792,0.1278],[0.4792,0.1444],[0.4802,0.1593],[0.4854,0.1759],[0.4906,0.1907],[0.4917,0.2074],[0.4938,0.2222],[0.4969,0.2389],[0.4979,0.2537],[0.4927,0.2704],[0.5021,0.2852],[0.5031,0.3019],[0.5094,0.3167],[0.5104,0.3333],[0.5083,0.3481],[0.5021,0.3648],[0.4958,0.3796],[0.4938,0.3963],[0.4948,0.4111],[0.499,0.4278],[0.499,0.4426],[0.499,0.4593],[0.499,0.4741],[0.5,0.4907],[0.5021,0.5056],[0.5021,0.5222],[0.4979,0.537],[0.4969,0.5537],[0.4938,0.5685],[0.4938,0.5852],[0.4938,0.6],[0.4948,0.6167],[0.5052,0.6315],[0.5083,0.6481],[0.5146,0.663],[0.5188,0.6796],[0.5208,0.6944],[0.524,0.7111],[0.5281,0.7259],[0.5302,0.7426],[0.524,0.7574],[0.5167,0.7741],[0.5125,0.7889],[0.5115,0.8056],[0.5052,0.8204],[0.4948,0.837],[0.4948,0.8519],[0.4979,0.8685],[0.5,0.8833],[0.5062,0.9],[0.5062,0.9148],[0.5021,0.9315],[0.501,0.9463],[0.4938,0.963],[0.4917,0.9778],[0.4917,0.9944]],"clash":[0.4938,0.5019],"leftColor":"#d94e2a","rightColor":"#ffd842","leftCore":"#ffebe3","rightCore":"#fffce6"},"1":{"purple":[[0.376,0.0037],[0.3781,0.0185],[0.3823,0.0333],[0.3812,0.05],[0.3927,0.0648],[0.399,0.0815],[0.399,0.0963],[0.3969,0.113],[0.401,0.1278],[0.4188,0.1444],[0.4135,0.1593],[0.4354,0.1759],[0.4469,0.1907],[0.4542,0.2074],[0.4552,0.2222],[0.4646,0.2389],[0.4635,0.2537],[0.4729,0.2704],[0.4677,0.2852],[0.475,0.3019],[0.4813,0.3167],[0.4833,0.3333],[0.4854,0.3481],[0.4896,0.3648],[0.4948,0.3796],[0.4802,0.3963],[0.474,0.4111],[0.4677,0.4278],[0.4677,0.4426],[0.4344,0.4593],[0.4406,0.4741],[0.4406,0.4907],[0.4458,0.5056],[0.4635,0.5222],[0.4781,0.537],[0.4729,0.5537],[0.4708,0.5685],[0.4708,0.5852],[0.474,0.6],[0.4865,0.6167],[0.4865,0.6315],[0.4854,0.6481],[0.4802,0.663],[0.4729,0.6796],[0.4635,0.6944],[0.4573,0.7111],[0.45,0.7259],[0.4458,0.7426],[0.4458,0.7574],[0.449,0.7741],[0.45,0.7889],[0.449,0.8056],[0.4417,0.8204],[0.4323,0.837],[0.425,0.8519],[0.4208,0.8685],[0.4104,0.8833],[0.4125,0.9],[0.4188,0.9148],[0.4125,0.9315],[0.4073,0.9463],[0.3927,0.963],[0.3885,0.9778],[0.3833,0.9944]],"blue":[[0.5833,0.0037],[0.5771,0.0185],[0.574,0.0333],[0.574,0.05],[0.574,0.0648],[0.5729,0.0815],[0.5677,0.0963],[0.5604,0.113],[0.5437,0.1278],[0.5427,0.1444],[0.5417,0.1593],[0.5365,0.1759],[0.5365,0.1907],[0.5417,0.2074],[0.5417,0.2222],[0.5479,0.2389],[0.5479,0.2537],[0.5469,0.2704],[0.5479,0.2852],[0.5396,0.3019],[0.5323,0.3167],[0.5229,0.3333],[0.5177,0.3481],[0.5156,0.3648],[0.5167,0.3796],[0.5156,0.3963],[0.5156,0.4111],[0.5073,0.4278],[0.5052,0.4426],[0.5083,0.4593],[0.5125,0.4741],[0.4833,0.4907],[0.4844,0.5056],[0.4917,0.5222],[0.4917,0.537],[0.5042,0.5537],[0.5115,0.5685],[0.5125,0.5852],[0.5208,0.6],[0.5219,0.6167],[0.5208,0.6315],[0.5208,0.6481],[0.5208,0.663],[0.5198,0.6796],[0.5177,0.6944],[0.5198,0.7111],[0.5302,0.7259],[0.551,0.7426],[0.5542,0.7574],[0.5573,0.7741],[0.5594,0.7889],[0.5594,0.8056],[0.5583,0.8204],[0.5583,0.837],[0.5563,0.8519],[0.5563,0.8685],[0.5594,0.8833],[0.5667,0.9],[0.574,0.9148],[0.576,0.9315],[0.5792,0.9463],[0.5854,0.963],[0.5865,0.9778],[0.5906,0.9944]],"clash":[0.4938,0.5111],"leftColor":"#d94e2a","rightColor":"#ffd842","leftCore":"#ffebe3","rightCore":"#fffce6"},"2":{"purple":[[0.4729,0.0037],[0.4792,0.0185],[0.4781,0.0333],[0.4865,0.05],[0.4854,0.0648],[0.4885,0.0815],[0.4875,0.0963],[0.4865,0.113],[0.4906,0.1278],[0.4958,0.1444],[0.499,0.1593],[0.5021,0.1759],[0.5052,0.1907],[0.5073,0.2074],[0.5062,0.2222],[0.5073,0.2389],[0.501,0.2537],[0.4979,0.2704],[0.4948,0.2852],[0.4948,0.3019],[0.4958,0.3167],[0.4958,0.3333],[0.4958,0.3481],[0.4927,0.3648],[0.4927,0.3796],[0.4875,0.3963],[0.4906,0.4111],[0.4938,0.4278],[0.4979,0.4426],[0.4938,0.4593],[0.4917,0.4741],[0.4917,0.4907],[0.4906,0.5056],[0.4885,0.5222],[0.4875,0.537],[0.4844,0.5537],[0.476,0.5685],[0.475,0.5852],[0.4583,0.6],[0.4552,0.6167],[0.4437,0.6315],[0.4,0.6481],[0.4,0.663],[0.3937,0.6796],[0.3917,0.6944],[0.3906,0.7111],[0.3937,0.7259],[0.3937,0.7426],[0.3958,0.7574],[0.3792,0.7741],[0.3688,0.7889],[0.3667,0.8056],[0.351,0.8204],[0.35,0.837],[0.3896,0.8519],[0.4333,0.8685],[0.4354,0.8833],[0.4385,0.9],[0.4323,0.9148],[0.4229,0.9315],[0.4167,0.9463],[0.4083,0.963],[0.3958,0.9778],[0.3917,0.9944]],"blue":[[0.549,0.0037],[0.549,0.0185],[0.5458,0.0333],[0.5333,0.05],[0.5312,0.0648],[0.5333,0.0815],[0.5406,0.0963],[0.5396,0.113],[0.5396,0.1278],[0.5375,0.1444],[0.5385,0.1593],[0.5302,0.1759],[0.524,0.1907],[0.5167,0.2074],[0.5125,0.2222],[0.5104,0.2389],[0.5062,0.2537],[0.501,0.2704],[0.5073,0.2852],[0.5094,0.3019],[0.5167,0.3167],[0.5208,0.3333],[0.5229,0.3481],[0.5229,0.3648],[0.5229,0.3796],[0.5177,0.3963],[0.5135,0.4111],[0.5135,0.4278],[0.5135,0.4426],[0.5115,0.4593],[0.5094,0.4741],[0.5021,0.4907],[0.5021,0.5056],[0.5104,0.5222],[0.5104,0.537],[0.5135,0.5537],[0.5167,0.5685],[0.5219,0.5852],[0.5229,0.6],[0.5208,0.6167],[0.5135,0.6315],[0.5115,0.6481],[0.5083,0.663],[0.4927,0.6796],[0.4948,0.6944],[0.4875,0.7111],[0.475,0.7259],[0.4708,0.7426],[0.4667,0.7574],[0.4667,0.7741],[0.4688,0.7889],[0.475,0.8056],[0.4781,0.8204],[0.4813,0.837],[0.4885,0.8519],[0.4896,0.8685],[0.4896,0.8833],[0.4833,0.9],[0.4844,0.9148],[0.4885,0.9315],[0.5177,0.9463],[0.5177,0.963],[0.5177,0.9778],[0.5177,0.9944]],"clash":[0.4896,0.4926]},"3":{"purple":[[0.4677,0.0037],[0.4729,0.0185],[0.4781,0.0333],[0.4781,0.05],[0.4854,0.0648],[0.4854,0.0815],[0.4875,0.0963],[0.4844,0.113],[0.4844,0.1278],[0.4927,0.1444],[0.4969,0.1593],[0.5021,0.1759],[0.5021,0.1907],[0.5073,0.2074],[0.5062,0.2222],[0.5062,0.2389],[0.5062,0.2537],[0.4969,0.2704],[0.4938,0.2852],[0.4948,0.3019],[0.4938,0.3167],[0.4938,0.3333],[0.4938,0.3481],[0.4906,0.3648],[0.4865,0.3796],[0.4865,0.3963],[0.4906,0.4111],[0.4906,0.4278],[0.4875,0.4426],[0.4833,0.4593],[0.4854,0.4741],[0.4813,0.4907],[0.4698,0.5056],[0.4688,0.5222],[0.4656,0.537],[0.4677,0.5537],[0.4646,0.5685],[0.4646,0.5852],[0.4635,0.6],[0.4562,0.6167],[0.4417,0.6315],[0.4229,0.6481],[0.4229,0.663],[0.4229,0.6796],[0.4188,0.6944],[0.4156,0.7111],[0.4167,0.7259],[0.3979,0.7426],[0.3833,0.7574],[0.3802,0.7741],[0.4229,0.7889],[0.4281,0.8056],[0.4333,0.8204],[0.4365,0.837],[0.4396,0.8519],[0.4396,0.8685],[0.4813,0.8833],[0.476,0.9],[0.4719,0.9148],[0.4719,0.9315],[0.474,0.9463],[0.474,0.963],[0.4698,0.9778],[0.4625,0.9944]],"blue":[[0.5479,0.0037],[0.5448,0.0185],[0.5437,0.0333],[0.5427,0.05],[0.5323,0.0648],[0.5323,0.0815],[0.5323,0.0963],[0.5323,0.113],[0.5354,0.1278],[0.5365,0.1444],[0.5365,0.1593],[0.5281,0.1759],[0.5229,0.1907],[0.5167,0.2074],[0.5135,0.2222],[0.5073,0.2389],[0.5021,0.2537],[0.5,0.2704],[0.5052,0.2852],[0.5073,0.3019],[0.5135,0.3167],[0.5156,0.3333],[0.5208,0.3481],[0.5208,0.3648],[0.5208,0.3796],[0.5219,0.3963],[0.5115,0.4111],[0.5115,0.4278],[0.5094,0.4426],[0.5,0.4593],[0.5,0.4741],[0.5,0.4907],[0.501,0.5056],[0.5083,0.5222],[0.5125,0.537],[0.5135,0.5537],[0.5177,0.5685],[0.5188,0.5852],[0.5198,0.6],[0.5188,0.6167],[0.5094,0.6315],[0.5042,0.6481],[0.5042,0.663],[0.4958,0.6796],[0.4917,0.6944],[0.4729,0.7111],[0.4698,0.7259],[0.4667,0.7426],[0.4656,0.7574],[0.4708,0.7741],[0.475,0.7889],[0.4771,0.8056],[0.4802,0.8204],[0.4875,0.837],[0.4885,0.8519],[0.4885,0.8685],[0.4813,0.8833],[0.476,0.9],[0.4719,0.9148],[0.4719,0.9315],[0.474,0.9463],[0.474,0.963],[0.4698,0.9778],[0.4698,0.9944]],"clash":[0.4958,0.5056]},"4":{"purple":[[0.474,0.0037],[0.474,0.0185],[0.4792,0.0333],[0.4802,0.05],[0.4813,0.0648],[0.4833,0.0815],[0.4813,0.0963],[0.4854,0.113],[0.4844,0.1278],[0.4875,0.1444],[0.501,0.1593],[0.501,0.1759],[0.5031,0.1907],[0.5052,0.2074],[0.5031,0.2222],[0.5031,0.2389],[0.4958,0.2537],[0.4927,0.2704],[0.4865,0.2852],[0.4865,0.3019],[0.4917,0.3167],[0.4917,0.3333],[0.4917,0.3481],[0.4865,0.3648],[0.4823,0.3796],[0.4823,0.3963],[0.4875,0.4111],[0.4865,0.4278],[0.4865,0.4426],[0.4865,0.4593],[0.4813,0.4741],[0.4792,0.4907],[0.4802,0.5056],[0.4802,0.5222],[0.4813,0.537],[0.4781,0.5537],[0.474,0.5685],[0.4708,0.5852],[0.4688,0.6],[0.4615,0.6167],[0.4594,0.6315],[0.4406,0.6481],[0.4167,0.663],[0.4167,0.6796],[0.4146,0.6944],[0.4115,0.7111],[0.4135,0.7259],[0.4125,0.7426],[0.4083,0.7574],[0.4021,0.7741],[0.3833,0.7889],[0.3729,0.8056],[0.3635,0.8204],[0.3615,0.837],[0.3563,0.8519],[0.3563,0.8685],[0.3563,0.8833],[0.3573,0.9],[0.3396,0.9148],[0.3385,0.9315],[0.3354,0.9463],[0.3208,0.963],[0.3146,0.9778],[0.3125,0.9944]],"blue":[[0.5417,0.0037],[0.5396,0.0185],[0.5312,0.0333],[0.526,0.05],[0.5302,0.0648],[0.5344,0.0815],[0.5365,0.0963],[0.5344,0.113],[0.5344,0.1278],[0.5344,0.1444],[0.5271,0.1593],[0.5229,0.1759],[0.5177,0.1907],[0.5094,0.2074],[0.5073,0.2222],[0.5042,0.2389],[0.5,0.2537],[0.4958,0.2704],[0.5031,0.2852],[0.5062,0.3019],[0.5125,0.3167],[0.5125,0.3333],[0.524,0.3481],[0.5188,0.3648],[0.5188,0.3796],[0.5115,0.3963],[0.5094,0.4111],[0.5094,0.4278],[0.5094,0.4426],[0.5062,0.4593],[0.4969,0.4741],[0.4958,0.4907],[0.4979,0.5056],[0.5,0.5222],[0.5052,0.537],[0.5083,0.5537],[0.5094,0.5685],[0.5125,0.5852],[0.5062,0.6],[0.5052,0.6167],[0.5052,0.6315],[0.5062,0.6481],[0.5062,0.663],[0.5052,0.6796],[0.5,0.6944],[0.4917,0.7111],[0.4906,0.7259],[0.4729,0.7426],[0.4677,0.7574],[0.4646,0.7741],[0.4615,0.7889],[0.4625,0.8056],[0.4667,0.8204],[0.4729,0.837],[0.475,0.8519],[0.4781,0.8685],[0.4833,0.8833],[0.4844,0.9],[0.4854,0.9148],[0.4813,0.9315],[0.475,0.9463],[0.4708,0.963],[0.4677,0.9778],[0.4688,0.9944]],"clash":[0.4917,0.5296]},"5":{"purple":[[0.4833,0.0037],[0.4875,0.0185],[0.4833,0.0333],[0.4875,0.05],[0.4875,0.0648],[0.4927,0.0815],[0.4927,0.0963],[0.4917,0.113],[0.4938,0.1278],[0.4969,0.1444],[0.501,0.1593],[0.5062,0.1759],[0.5094,0.1907],[0.5104,0.2074],[0.5146,0.2222],[0.5115,0.2389],[0.5115,0.2537],[0.5062,0.2704],[0.5021,0.2852],[0.4969,0.3019],[0.4969,0.3167],[0.4917,0.3333],[0.4906,0.3481],[0.4917,0.3648],[0.4948,0.3796],[0.4948,0.3963],[0.4927,0.4111],[0.4979,0.4278],[0.4979,0.4426],[0.4979,0.4593],[0.4958,0.4741],[0.4792,0.4907],[0.4792,0.5056],[0.4823,0.5222],[0.4875,0.537],[0.4854,0.5537],[0.4833,0.5685],[0.476,0.5852],[0.4729,0.6],[0.4573,0.6167],[0.4542,0.6315],[0.4385,0.6481],[0.4385,0.663],[0.4365,0.6796],[0.4375,0.6944],[0.4375,0.7111],[0.4313,0.7259],[0.4333,0.7426],[0.4781,0.7574],[0.4844,0.7741],[0.4875,0.7889],[0.4906,0.8056],[0.4938,0.8204],[0.451,0.837],[0.4531,0.8519],[0.4542,0.8685],[0.4458,0.8833],[0.4354,0.9],[0.4333,0.9148],[0.4177,0.9315],[0.4146,0.9463],[0.4062,0.963],[0.4,0.9778],[0.3979,0.9944]],"blue":[[0.5552,0.0037],[0.551,0.0185],[0.5479,0.0333],[0.5479,0.05],[0.5417,0.0648],[0.5323,0.0815],[0.5333,0.0963],[0.5365,0.113],[0.5365,0.1278],[0.5396,0.1444],[0.5375,0.1593],[0.5375,0.1759],[0.5333,0.1907],[0.524,0.2074],[0.5198,0.2222],[0.5156,0.2389],[0.5135,0.2537],[0.5094,0.2704],[0.5125,0.2852],[0.5135,0.3019],[0.5167,0.3167],[0.5198,0.3333],[0.526,0.3481],[0.526,0.3648],[0.526,0.3796],[0.526,0.3963],[0.5177,0.4111],[0.5188,0.4278],[0.5208,0.4426],[0.5177,0.4593],[0.5135,0.4741],[0.5073,0.4907],[0.5083,0.5056],[0.5146,0.5222],[0.5156,0.537],[0.5135,0.5537],[0.5146,0.5685],[0.5135,0.5852],[0.5156,0.6],[0.5146,0.6167],[0.5146,0.6315],[0.5115,0.6481],[0.5104,0.663],[0.5,0.6796],[0.4875,0.6944],[0.4813,0.7111],[0.4771,0.7259],[0.4771,0.7426],[0.4813,0.7574],[0.4844,0.7741],[0.4875,0.7889],[0.4906,0.8056],[0.4938,0.8204],[0.4958,0.837],[0.4969,0.8519],[0.4917,0.8685],[0.5312,0.8833],[0.5271,0.9],[0.525,0.9148],[0.5219,0.9315],[0.5146,0.9463],[0.5104,0.963],[0.5104,0.9778],[0.5104,0.9944]],"clash":[0.5115,0.4241]},"6":{"purple":[[0.2359,0.1389],[0.2359,0.1514],[0.2359,0.1639],[0.2336,0.1764],[0.2242,0.1889],[0.225,0.2014],[0.2188,0.2139],[0.207,0.2264],[0.207,0.2389],[0.2078,0.2514],[0.2148,0.2639],[0.2148,0.2764],[0.2297,0.2889],[0.232,0.3014],[0.232,0.3139],[0.2344,0.3264],[0.2344,0.3389],[0.232,0.3514],[0.2148,0.3653],[0.2039,0.3778],[0.2023,0.3903],[0.2023,0.4028],[0.2039,0.4153],[0.2023,0.4278],[0.1977,0.4403],[0.2078,0.4528],[0.2031,0.4653],[0.2023,0.4778],[0.2062,0.4903],[0.2078,0.5028],[0.2117,0.5153],[0.2023,0.5278],[0.193,0.5403],[0.1891,0.5528],[0.1891,0.5653],[0.1883,0.5792]],"blue":[[0.7227,0.1],[0.718,0.1125],[0.718,0.125],[0.718,0.1375],[0.7063,0.15],[0.7,0.1625],[0.7,0.175],[0.7008,0.1875],[0.6961,0.2],[0.6891,0.2125],[0.682,0.225],[0.6844,0.2375],[0.6852,0.25],[0.6805,0.2625],[0.6766,0.275],[0.6578,0.2875],[0.6516,0.3],[0.6516,0.3125],[0.6508,0.325],[0.6516,0.3375],[0.6453,0.35],[0.6406,0.3625],[0.6266,0.375],[0.6258,0.3875],[0.6234,0.4],[0.6219,0.4125],[0.618,0.425],[0.6148,0.4375],[0.6148,0.45],[0.6148,0.4625],[0.6148,0.475],[0.6133,0.4889]],"clash":[0.5,0.46],"isSoloBridge":true}}';
		$cache = json_decode( $raw, true ) ?: [];
		return $cache;
	}

	/** Resolve axis palette & persona mode for a given track character id (1-9). */
	public static function track_palette( $char_id ) {
		$chars = self::characters();
		$sp    = $chars[ $char_id ] ?? $chars[6];
		$is_all = ! empty( $sp['isHero'] );
		$is_center_duel = ! $is_all && ( $sp['id'] === 1 || $sp['id'] === 9 );
		if ( $is_all ) {
			return [
				'personaMode' => 'centerHero',
				'leftColor'   => '#a642ff',
				'centerColor' => '#ffa642',
				'rightColor'  => '#42a6ff',
				'chorusGlow'  => '#ffa642',
				'fontFamily'  => "'Cormorant Garamond', Georgia, serif",
			];
		}
		if ( $is_center_duel ) {
			return [
				'personaMode' => $sp['id'] === 1 ? 'altConservative' : 'altLiberal',
				'leftColor'   => '#d94e2a',
				'centerColor' => $sp['color'],
				'rightColor'  => '#ffd842',
				'chorusGlow'  => $sp['color'],
				'fontFamily'  => "'Cinzel', Georgia, serif",
			];
		}
		return [
			'personaMode' => $sp['pillar'] === 'conservative' ? 'altConservative' : 'altLiberal',
			'leftColor'   => '#a642ff',
			'centerColor' => $sp['color'],
			'rightColor'  => '#42a6ff',
			'chorusGlow'  => $sp['color'],
			'fontFamily'  => $sp['pillar'] === 'conservative' ? "'Cinzel', Georgia, serif" : "'JetBrains Mono', ui-monospace, monospace",
		];
	}

	/** Build full track descriptor (metadata + axis colors + lightning trace). */
	public static function track_descriptor( $char_id ) {
		$chars  = self::characters();
		$id     = (int) $char_id;
		if ( ! isset( $chars[ $id ] ) ) { return null; }
		$sp     = $chars[ $id ];
		$ls     = $sp['dualOf'] ? ( $chars[ $sp['dualOf'] ] ?? null ) : null;
		$traces = self::lightning_traces();
		$seq_i  = array_search( $id, self::SONG_SEQUENCE, true );
		$trk    = str_pad( (string) ( false === $seq_i ? 1 : $seq_i + 1 ), 2, '0', STR_PAD_LEFT );
		$dual   = $sp['isHero']
			? 'Four Pointless Wars (Finale)'
			: ( self::DUAL_TITLES[ $id . '-' . $sp['dualOf'] ] ?? ( $sp['archetype'] . ' vs. ' . ( $ls ? $ls['archetype'] : '' ) ) );

		return [
			'id'            => $id,
			'trackNumber'   => $trk,
			'archetype'     => $sp['archetype'],
			'role'          => $sp['role'],
			'isHero'        => $sp['isHero'],
			'pillar'        => $sp['pillar'],
			'factionLabel'  => $sp['factionLabel'],
			'dept'          => $sp['dept'],
			'axis'          => $sp['axis'],
			'color'         => $sp['color'],
			'dualOf'        => $sp['dualOf'],
			'dualTitle'     => $dual,
			'defaultTitle'  => $sp['isHero']
				? '09 · War Breaker — Four Pointless Wars (Finale)'
				: "{$trk} · {$sp['archetype']} — {$dual}",
			'palette'       => self::track_palette( $id ),
			'lightning'     => $traces[ (string) $id ] ?? null,
			'lyricY'        => self::DEFAULT_LYRIC_Y,
		];
	}

	/** GET /aq/v1/studio/lyric-video/config — public studio & programmatic config. */
	public static function config( $req ) {
		$tracks = [];
		foreach ( self::SONG_SEQUENCE as $cid ) {
			$tracks[] = self::track_descriptor( $cid );
		}
		return [
			'ok'                   => true,
			'song_sequence'        => self::SONG_SEQUENCE,
			'dual_pairs'           => self::DUAL_PAIRS,
			'default_lyric_y'      => self::DEFAULT_LYRIC_Y,
			'tracks'               => $tracks,
			'platforms'            => self::PLATFORMS,
			'stt'                  => [
				'default_model'         => self::DEFAULT_MODEL,
				'allowed_models'        => self::ALLOWED_MODELS,
				'max_audio_bytes'       => self::MAX_AUDIO_BYTES,
				'max_lyrics_chars'      => self::MAX_LYRICS_CHARS,
				'rate_limit_per_hour'   => self::STT_RATE_LIMIT,
				'allowed_audio_mimes'   => self::ALLOWED_AUDIO_MIMES,
				'server_stt_configured' => count( self::gemini_keys() ) > 0,
				'supports_byok'         => true,
			],
			'can_official_publish' => self::is_admin(),
			'lyrics_policy'        => 'runtime_only',
		];
	}

	/** GET /aq/v1/studio/lyric-video/tracks/(?P<id>[1-9]) — public single-track metadata. */
	public static function track( $req ) {
		$id   = (int) Rest::p( $req, 'id', 0 );
		$desc = self::track_descriptor( $id );
		if ( ! $desc ) {
			return Rest::err( 'invalid_track', 'Track id must be between 1 and 9.', 404 );
		}
		return [
			'ok'    => true,
			'track' => $desc,
		];
	}

	/**
	 * POST /aq/v1/studio/lyric-video/stt — public, rate- & size-limited auto-timestamping.
	 *
	 * Modes:
	 *   - timestamps: validate/normalize caller-supplied timed lines (no external API call)
	 *   - even:       deterministic even-spaced timing over `duration` seconds
	 *   - gemini:     server-side rotating Gemini key pool (or optional BYOK `api_key`)
	 */
	public static function stt( $req ) {
		$mode        = strtolower( trim( (string) Rest::p( $req, 'mode', '' ) ) );
		$lyrics_text = (string) Rest::p( $req, 'lyrics', '' );
		$lines_in    = Rest::p( $req, 'lines', null );
		$is_local    = ( $mode === 'even' || $mode === 'timestamps' || ( $mode === '' && is_array( $lines_in ) && ! empty( $lines_in ) ) );

		if ( $is_local ) {
			if ( self::is_throttled( 'lyric_video_stt_local', self::LOCAL_STT_RATE_LIMIT, self::STT_RATE_WINDOW ) ) {
				return Rest::err( 'rate_limited', 'Speech-to-text rate limit exceeded. Try again later.', 429 );
			}
		} elseif ( self::is_throttled( 'lyric_video_stt', self::STT_RATE_LIMIT, self::STT_RATE_WINDOW ) ) {
			return Rest::err( 'rate_limited', 'Speech-to-text rate limit exceeded. Try again later.', 429 );
		}

		$duration = (float) Rest::p( $req, 'duration', 36.0 );
		if ( ! is_finite( $duration ) || $duration <= 0 ) { $duration = 36.0; }
		$duration = max( 5.0, min( 900.0, $duration ) );

		if ( strlen( $lyrics_text ) > self::MAX_LYRICS_CHARS ) {
			return Rest::err( 'lyrics_too_large', 'Lyrics exceed the 20,000 character limit.', 413 );
		}

		if ( $mode === 'timestamps' || ( $mode === '' && is_array( $lines_in ) && ! empty( $lines_in ) ) ) {
			$normalized = self::normalize_lines( $lines_in, $duration );
			if ( empty( $normalized ) ) {
				return Rest::err( 'empty_lyrics', 'Provide at least one non-empty lyric line.', 400 );
			}
			return [
				'ok'     => true,
				'mode'   => 'timestamps',
				'model'  => 'caller',
				'lyrics' => $normalized,
				'srt'    => self::build_srt( $normalized, $duration ),
				'lrc'    => self::build_lrc( $normalized ),
			];
		}

		if ( $mode === 'even' ) {
			$normalized = self::even_timestamp_lyrics( $lyrics_text, $duration );
			if ( empty( $normalized ) ) {
				return Rest::err( 'empty_lyrics', 'Provide lyrics text to distribute timestamps.', 400 );
			}
			return [
				'ok'     => true,
				'mode'   => 'even',
				'model'  => 'deterministic-even',
				'lyrics' => $normalized,
				'srt'    => self::build_srt( $normalized, $duration ),
				'lrc'    => self::build_lrc( $normalized ),
			];
		}

		// Gemini Speech-to-Text mode (server rotating pool or optional BYOK).
		$audio_b64  = trim( (string) Rest::p( $req, 'audio_base64', '' ) );
		$audio_mime = self::normalize_mime( Rest::p( $req, 'audio_mime', 'audio/mpeg' ) );
		$model      = trim( (string) Rest::p( $req, 'model', self::DEFAULT_MODEL ) );
		$byok_key   = trim( (string) Rest::p( $req, 'api_key', '' ) );

		if ( ! in_array( $model, self::ALLOWED_MODELS, true ) ) {
			$model = self::DEFAULT_MODEL;
		}
		if ( ! in_array( $audio_mime, self::ALLOWED_AUDIO_MIMES, true ) ) {
			return Rest::err( 'invalid_audio_mime', 'Unsupported audio MIME type.', 400 );
		}
		if ( $audio_b64 === '' ) {
			return Rest::err( 'missing_audio', 'audio_base64 is required for Gemini speech-to-text mode (or pass mode="even" / mode="timestamps").', 400 );
		}
		// Fast base64 length pre-check BEFORE regex matching so oversized data URIs are rejected
		// with 413 without copying the full string in preg_match memory.
		$max_b64_len = (int) ceil( self::MAX_AUDIO_BYTES * 4 / 3 ) + 64;
		if ( strlen( $audio_b64 ) > $max_b64_len + 128 ) {
			return Rest::err( 'audio_too_large', 'Audio exceeds the 12 MB limit.', 413 );
		}
		// Strip optional data URI prefix (allowing optional MIME parameters like ;codecs=opus).
		if ( preg_match( '/^data:([^;]+)(?:;[^,]*)?;base64,(.*)$/si', $audio_b64, $m ) ) {
			$audio_mime = self::normalize_mime( $m[1] );
			if ( ! in_array( $audio_mime, self::ALLOWED_AUDIO_MIMES, true ) ) {
				return Rest::err( 'invalid_audio_mime', 'Unsupported audio MIME type in data URI.', 400 );
			}
			$audio_b64 = trim( $m[2] );
		}
		if ( strlen( $audio_b64 ) > $max_b64_len ) {
			return Rest::err( 'audio_too_large', 'Audio exceeds the 12 MB limit.', 413 );
		}
		$decoded = base64_decode( $audio_b64, true );
		if ( false === $decoded || strlen( $decoded ) === 0 ) {
			return Rest::err( 'invalid_audio', 'audio_base64 must be valid base64.', 400 );
		}
		if ( strlen( $decoded ) > self::MAX_AUDIO_BYTES ) {
			return Rest::err( 'audio_too_large', 'Audio exceeds the 12 MB limit.', 413 );
		}

		$keys = $byok_key !== '' ? [ $byok_key ] : self::gemini_keys();
		if ( empty( $keys ) ) {
			return Rest::err( 'stt_unconfigured', 'Server speech-to-text is not configured. Supply an optional api_key, pass mode="even", or supply timestamped lines.', 503 );
		}

		$prompt = self::build_stt_prompt( $lyrics_text, $duration );
		$body   = [
			'contents'         => [
				[
					'parts' => [
						[ 'inline_data' => [ 'mime_type' => $audio_mime, 'data' => $audio_b64 ] ],
						[ 'text' => $prompt ],
					],
				],
			],
			'generationConfig' => [
				'temperature'      => 0.1,
				'responseMimeType' => 'application/json',
			],
		];

		$result = self::call_gemini_with_rotation( $keys, $model, $body, $byok_key === '' );
		if ( isset( $result['error'] ) ) {
			return Rest::err( $result['error'], $result['message'], $result['status'] );
		}

		$parsed = self::parse_gemini_lyrics_response( $result['body'], $duration );
		if ( empty( $parsed ) ) {
			return Rest::err( 'stt_empty_response', 'Speech-to-text returned no valid lyric lines.', 502 );
		}

		return [
			'ok'     => true,
			'mode'   => 'gemini',
			'model'  => $model,
			'lyrics' => $parsed,
			'srt'    => self::build_srt( $parsed, $duration ),
			'lrc'    => self::build_lrc( $parsed ),
		];
	}

	/**
	 * POST /aq/v1/studio/lyric-video/render-spec — public programmatic render spec for notebooks/UI.
	 *
	 * Accepts runtime lyrics (plain text or timed array) + track_id (1-9) and returns a deterministic
	 * render spec (artwork/axis palette, 64-point lightning trace, normalized lyrics, SRT, LRC,
	 * YouTube chapters, and 8-platform release kit metadata).
	 */
	public static function render_spec( $req ) {
		if ( self::is_throttled( 'lyric_video_render_spec', self::RENDER_SPEC_RATE_LIMIT, self::RENDER_SPEC_RATE_WINDOW ) ) {
			return Rest::err( 'rate_limited', 'Render spec rate limit exceeded. Try again later.', 429 );
		}

		$track_id = (int) Rest::p( $req, 'track_id', 6 );
		$desc     = self::track_descriptor( $track_id );
		if ( ! $desc ) {
			return Rest::err( 'invalid_track', 'track_id must be between 1 and 9.', 400 );
		}

		$duration = (float) Rest::p( $req, 'duration', 36.0 );
		if ( ! is_finite( $duration ) || $duration <= 0 ) { $duration = 36.0; }
		$duration = max( 5.0, min( 900.0, $duration ) );

		$lyrics_in = Rest::p( $req, 'lyrics', null );
		$lyrics    = [];
		if ( is_array( $lyrics_in ) ) {
			$lyrics = self::normalize_lines( $lyrics_in, $duration );
		} elseif ( is_string( $lyrics_in ) ) {
			if ( strlen( $lyrics_in ) > self::MAX_LYRICS_CHARS ) {
				return Rest::err( 'lyrics_too_large', 'Lyrics exceed the 20,000 character limit.', 413 );
			}
			$lyrics = self::even_timestamp_lyrics( $lyrics_in, $duration );
		}
		if ( empty( $lyrics ) ) {
			return Rest::err( 'missing_lyrics', 'Supply lyrics at runtime (plain text or timestamped lines array).', 400 );
		}

		$aspect = (string) Rest::p( $req, 'aspect_ratio', '16:9' );
		if ( ! in_array( $aspect, [ '16:9', '9:16', '1:1' ], true ) ) { $aspect = '16:9'; }
		$resolution = (int) Rest::p( $req, 'resolution', 1080 );
		if ( ! in_array( $resolution, [ 720, 1080 ], true ) ) { $resolution = 1080; }
		$fps = (int) Rest::p( $req, 'fps', 60 );
		if ( ! in_array( $fps, [ 30, 60 ], true ) ) { $fps = 60; }
		$lyric_y = (int) Rest::p( $req, 'lyric_y', self::DEFAULT_LYRIC_Y );
		$lyric_y = max( 50, min( 95, $lyric_y ) );

		$title  = self::clip_str( trim( (string) Rest::p( $req, 'title', '' ) ), self::MAX_TITLE_CHARS );
		if ( $title === '' ) { $title = $desc['defaultTitle']; }
		$artist = self::clip_str( trim( (string) Rest::p( $req, 'artist', 'ArtaQuest' ) ), self::MAX_ARTIST_CHARS );
		if ( $artist === '' ) { $artist = 'ArtaQuest'; }

		[ $width, $height ] = self::canvas_dimensions( $aspect, $resolution );

		$srt      = self::build_srt( $lyrics, $duration );
		$lrc      = self::build_lrc( $lyrics );
		$chapters = self::build_chapters( $lyrics );
		$release  = self::build_release_kit( $desc, $title, $artist, $lyrics, $chapters );

		return [
			'ok'     => true,
			'schema' => 'aq.lyric_video.render_spec.v1',
			'track'  => $desc,
			'video'  => [
				'aspect_ratio' => $aspect,
				'resolution'   => $resolution,
				'width'        => $width,
				'height'       => $height,
				'fps'          => $fps,
				'duration'     => round( $duration, 2 ),
				'lyric_y'      => $lyric_y,
			],
			'title'    => $title,
			'artist'   => $artist,
			'lyrics'   => $lyrics,
			'srt'      => $srt,
			'lrc'      => $lrc,
			'chapters' => $chapters,
			'release'  => $release,
		];
	}

	/** GET /aq/v1/studio/lyric-video/publish/status — STRICTLY ADMIN-ONLY (manage_options). */
	public static function publish_status( $req ) {
		$denied = self::require_admin();
		if ( $denied ) { return $denied; }

		$resolver = [ self::class, 'resolve_secret' ];
		$status   = [];
		foreach ( self::PLATFORMS as $key => $meta ) {
			$is_api     = LyricVideoPublisher::is_api_platform( $key );
			$configured = $is_api && LyricVideoPublisher::is_configured( $key, $resolver );
			$status[ $key ] = [
				'name'             => $meta['name'],
				'ratio'            => $meta['ratio'],
				'specs'            => $meta['specs'],
				'launchUrl'        => $meta['launchUrl'],
				'configured'       => $configured,
				'mode'             => $is_api ? 'server_api' : 'local_export',
				'required_secrets' => $is_api ? LyricVideoPublisher::required_secrets( $key ) : [],
			];
		}

		return [
			'ok'        => true,
			'admin'     => true,
			'platforms' => $status,
		];
	}

	/**
	 * POST /aq/v1/studio/lyric-video/publish — STRICTLY ADMIN-ONLY one-click official publish (#349).
	 *
	 * Accepts multipart/form-data (`video` file, optional `thumbnail` file, `platforms`, `title`,
	 * `caption`, `captions`, `privacy`) OR JSON (`video_base64`, `video_mime`, optional
	 * `thumbnail_base64`, `thumbnail_mime`, `platforms`, `title`, `caption`, `captions`, `privacy`).
	 * Uploads the rendered video through each selected platform's API and returns live URLs or errors.
	 */
	public static function publish( $req ) {
		$denied = self::require_admin();
		if ( $denied ) { return $denied; }

		$targets_raw = Rest::p( $req, 'platforms', [] );
		if ( is_string( $targets_raw ) ) {
			$dec = json_decode( $targets_raw, true );
			$targets_raw = is_array( $dec ) ? $dec : array_filter( array_map( 'trim', explode( ',', $targets_raw ) ) );
		}
		if ( ! is_array( $targets_raw ) || empty( $targets_raw ) ) {
			return Rest::err( 'missing_platforms', 'Select at least one target platform.', 400 );
		}
		$title = self::clip_str( trim( (string) Rest::p( $req, 'title', '' ) ), self::MAX_TITLE_CHARS );
		if ( $title === '' ) {
			return Rest::err( 'missing_title', 'title is required for official publish.', 400 );
		}

		$video = self::extract_uploaded_video( $req );
		if ( isset( $video['error'] ) ) {
			return Rest::err( $video['error'], $video['message'], $video['status'] );
		}

		$thumb = self::extract_uploaded_thumbnail( $req );
		if ( isset( $thumb['error'] ) ) {
			return Rest::err( $thumb['error'], $thumb['message'], $thumb['status'] );
		}

		$default_caption = self::clip_str( trim( (string) Rest::p( $req, 'caption', '' ) ), self::MAX_CAPTION_CHARS );
		$captions_raw    = Rest::p( $req, 'captions', [] );
		if ( is_string( $captions_raw ) && $captions_raw !== '' ) {
			$dec_cap      = json_decode( $captions_raw, true );
			$captions_raw = is_array( $dec_cap ) ? $dec_cap : [];
		}
		$captions = is_array( $captions_raw ) ? $captions_raw : [];

		$privacy = strtolower( trim( (string) Rest::p( $req, 'privacy', 'unlisted' ) ) );
		if ( ! in_array( $privacy, [ 'public', 'unlisted', 'private' ], true ) ) {
			$privacy = 'unlisted';
		}

		$resolver = [ self::class, 'resolve_secret' ];
		$results  = [];
		$counts   = [
			'published'     => 0,
			'not_connected' => 0,
			'failed'        => 0,
			'local_export'  => 0,
		];

		$seen = [];
		foreach ( $targets_raw as $raw ) {
			$k = strtolower( trim( (string) $raw ) );
			if ( $k === '' || isset( $seen[ $k ] ) ) { continue; }
			$seen[ $k ] = true;
			if ( ! isset( self::PLATFORMS[ $k ] ) ) {
				$results[ $k ] = [ 'status' => 'failed', 'error' => 'Unknown platform.' ];
				$counts['failed']++;
				continue;
			}
			$plat_caption = isset( $captions[ $k ] ) && is_string( $captions[ $k ] ) && trim( $captions[ $k ] ) !== ''
				? self::clip_str( trim( $captions[ $k ] ), self::MAX_CAPTION_CHARS )
				: ( $default_caption !== '' ? $default_caption : $title );

			$media = [
				'video_bytes' => $video['bytes'],
				'video_mime'  => $video['mime'],
				'video_name'  => $video['name'],
				'thumb_bytes' => $thumb['bytes'],
				'thumb_mime'  => $thumb['mime'],
				'title'       => $title,
				'caption'     => $plat_caption,
				'privacy'     => $privacy,
			];

			$res = LyricVideoPublisher::publish( $k, $media, $resolver );
			$results[ $k ] = $res;
			$st = (string) ( $res['status'] ?? 'failed' );
			if ( $st === 'published' ) {
				$counts['published']++;
			} elseif ( $st === 'not_connected' ) {
				$counts['not_connected']++;
			} elseif ( $st === 'local_export_required' ) {
				$counts['local_export']++;
			} else {
				$counts['failed']++;
			}
		}

		return [
			'ok'      => true,
			'title'   => $title,
			'summary' => $counts,
			'results' => $results,
		];
	}

	/** Public secret resolver wrapper for AQ\LyricVideoPublisher (respects test seam). */
	public static function resolve_secret( $name ) {
		return self::get_secret( $name );
	}

	// ── Internal helpers ──────────────────────────────────────────────────────

	private static function normalize_mime( $raw ) {
		$m = strtolower( trim( (string) $raw ) );
		$semi = strpos( $m, ';' );
		if ( false !== $semi ) {
			$m = trim( substr( $m, 0, $semi ) );
		}
		return $m;
	}

	private static function extract_uploaded_video( $req ) {
		$files = ( is_object( $req ) && method_exists( $req, 'get_file_params' ) ) ? (array) $req->get_file_params() : [];
		if ( ! empty( $files['video'] ) && is_array( $files['video'] ) ) {
			$f = $files['video'];
			if ( ! empty( $f['error'] ) && (int) $f['error'] !== UPLOAD_ERR_OK ) {
				return [ 'error' => 'video_upload_error', 'message' => 'Rendered video file upload failed.', 'status' => 400 ];
			}
			$tmp  = (string) ( $f['tmp_name'] ?? '' );
			$size = (int) ( $f['size'] ?? 0 );
			if ( $tmp === '' || ! is_readable( $tmp ) ) {
				return [ 'error' => 'missing_video', 'message' => 'Rendered video file is missing or unreadable.', 'status' => 400 ];
			}
			$actual_size = filesize( $tmp );
			if ( false === $actual_size || $actual_size <= 0 ) {
				return [ 'error' => 'missing_video', 'message' => 'Rendered video file is empty.', 'status' => 400 ];
			}
			if ( $actual_size > self::MAX_VIDEO_BYTES || $size > self::MAX_VIDEO_BYTES ) {
				return [ 'error' => 'video_too_large', 'message' => 'Rendered video exceeds the 100 MB upload limit.', 'status' => 413 ];
			}
			$mime = self::normalize_mime( $f['type'] ?? '' );
			$name = trim( (string) ( $f['name'] ?? 'lyric-video.mp4' ) );
			if ( $mime === '' || $mime === 'application/octet-stream' ) {
				$lower_name = strtolower( $name );
				if ( str_ends_with( $lower_name, '.webm' ) ) {
					$mime = 'video/webm';
				} elseif ( str_ends_with( $lower_name, '.mov' ) ) {
					$mime = 'video/quicktime';
				} else {
					$mime = 'video/mp4';
				}
			}
			if ( ! in_array( $mime, self::ALLOWED_VIDEO_MIMES, true ) ) {
				return [ 'error' => 'invalid_video_mime', 'message' => 'Unsupported video MIME type. Use MP4, WebM, or QuickTime.', 'status' => 400 ];
			}
			$bytes = file_get_contents( $tmp );
			if ( false === $bytes || strlen( $bytes ) === 0 ) {
				return [ 'error' => 'missing_video', 'message' => 'Could not read rendered video bytes.', 'status' => 400 ];
			}
			return [
				'bytes' => $bytes,
				'mime'  => $mime,
				'name'  => $name !== '' ? $name : 'lyric-video.mp4',
			];
		}

		$b64  = trim( (string) Rest::p( $req, 'video_base64', '' ) );
		$mime = self::normalize_mime( Rest::p( $req, 'video_mime', 'video/mp4' ) );
		$name = trim( (string) Rest::p( $req, 'video_filename', '' ) );
		if ( $b64 === '' ) {
			return [ 'error' => 'missing_video', 'message' => 'Rendered video media is required for official publishing.', 'status' => 400 ];
		}
		$max_b64_len = (int) ceil( self::MAX_VIDEO_BYTES * 4 / 3 ) + 64;
		if ( strlen( $b64 ) > $max_b64_len + 128 ) {
			return [ 'error' => 'video_too_large', 'message' => 'Rendered video exceeds the 100 MB upload limit.', 'status' => 413 ];
		}
		if ( preg_match( '/^data:([^;]+)(?:;[^,]*)?;base64,(.*)$/s', $b64, $m ) ) {
			$mime = self::normalize_mime( $m[1] );
			$b64  = trim( $m[2] );
		}
		if ( ! in_array( $mime, self::ALLOWED_VIDEO_MIMES, true ) ) {
			return [ 'error' => 'invalid_video_mime', 'message' => 'Unsupported video MIME type. Use MP4, WebM, or QuickTime.', 'status' => 400 ];
		}
		if ( strlen( $b64 ) > $max_b64_len ) {
			return [ 'error' => 'video_too_large', 'message' => 'Rendered video exceeds the 100 MB upload limit.', 'status' => 413 ];
		}
		$bytes = base64_decode( $b64, true );
		if ( false === $bytes || strlen( $bytes ) === 0 ) {
			return [ 'error' => 'invalid_video', 'message' => 'video_base64 must be valid base64.', 'status' => 400 ];
		}
		if ( strlen( $bytes ) > self::MAX_VIDEO_BYTES ) {
			return [ 'error' => 'video_too_large', 'message' => 'Rendered video exceeds the 100 MB upload limit.', 'status' => 413 ];
		}
		if ( $name === '' ) {
			if ( $mime === 'video/webm' ) {
				$name = 'lyric-video.webm';
			} elseif ( $mime === 'video/quicktime' ) {
				$name = 'lyric-video.mov';
			} else {
				$name = 'lyric-video.mp4';
			}
		}
		return [
			'bytes' => $bytes,
			'mime'  => $mime,
			'name'  => $name,
		];
	}

	private static function extract_uploaded_thumbnail( $req ) {
		$files = ( is_object( $req ) && method_exists( $req, 'get_file_params' ) ) ? (array) $req->get_file_params() : [];
		if ( ! empty( $files['thumbnail'] ) && is_array( $files['thumbnail'] ) ) {
			$f = $files['thumbnail'];
			if ( ! empty( $f['error'] ) && (int) $f['error'] !== UPLOAD_ERR_OK ) {
				return [ 'error' => 'thumbnail_upload_error', 'message' => 'Thumbnail file upload failed.', 'status' => 400 ];
			}
			$tmp = (string) ( $f['tmp_name'] ?? '' );
			if ( $tmp !== '' && is_readable( $tmp ) ) {
				$actual_size = filesize( $tmp );
				if ( false !== $actual_size && $actual_size > self::MAX_THUMB_BYTES ) {
					return [ 'error' => 'thumbnail_too_large', 'message' => 'Thumbnail exceeds the 4 MB limit.', 'status' => 413 ];
				}
				$mime = self::normalize_mime( $f['type'] ?? 'image/png' );
				if ( $mime === 'image/jpg' ) { $mime = 'image/jpeg'; }
				if ( ! in_array( $mime, [ 'image/png', 'image/jpeg' ], true ) ) {
					return [ 'error' => 'invalid_thumbnail_mime', 'message' => 'Thumbnail must be PNG or JPEG.', 'status' => 400 ];
				}
				$bytes = file_get_contents( $tmp );
				return [ 'bytes' => false === $bytes ? '' : $bytes, 'mime' => $mime ];
			}
		}

		$b64  = trim( (string) Rest::p( $req, 'thumbnail_base64', '' ) );
		$mime = self::normalize_mime( Rest::p( $req, 'thumbnail_mime', 'image/png' ) );
		if ( $b64 === '' ) {
			return [ 'bytes' => '', 'mime' => 'image/png' ];
		}
		$max_b64_len = (int) ceil( self::MAX_THUMB_BYTES * 4 / 3 ) + 64;
		if ( strlen( $b64 ) > $max_b64_len + 128 ) {
			return [ 'error' => 'thumbnail_too_large', 'message' => 'Thumbnail exceeds the 4 MB limit.', 'status' => 413 ];
		}
		if ( preg_match( '/^data:([^;]+);base64,(.*)$/s', $b64, $m ) ) {
			$mime = self::normalize_mime( $m[1] );
			$b64  = trim( $m[2] );
		}
		if ( $mime === 'image/jpg' ) { $mime = 'image/jpeg'; }
		if ( ! in_array( $mime, [ 'image/png', 'image/jpeg' ], true ) ) {
			return [ 'error' => 'invalid_thumbnail_mime', 'message' => 'Thumbnail must be PNG or JPEG.', 'status' => 400 ];
		}
		$bytes = base64_decode( $b64, true );
		if ( false === $bytes ) {
			return [ 'error' => 'invalid_thumbnail', 'message' => 'thumbnail_base64 must be valid base64.', 'status' => 400 ];
		}
		if ( strlen( $bytes ) > self::MAX_THUMB_BYTES ) {
			return [ 'error' => 'thumbnail_too_large', 'message' => 'Thumbnail exceeds the 4 MB limit.', 'status' => 413 ];
		}
		return [ 'bytes' => $bytes, 'mime' => $mime ];
	}

	private static function clip_str( $str, $max_bytes ) {
		$s = (string) $str;
		if ( $max_bytes <= 0 || strlen( $s ) <= $max_bytes ) {
			return $s;
		}
		if ( function_exists( 'mb_strcut' ) ) {
			return trim( (string) mb_strcut( $s, 0, $max_bytes, 'UTF-8' ) );
		}
		return trim( substr( $s, 0, $max_bytes ) );
	}

	private static function is_admin() {
		if ( class_exists( 'AQ\\Api' ) && method_exists( 'AQ\\Api', 'via_token' ) && Api::via_token() ) {
			return false;
		}
		return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
	}

	private static function require_admin() {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			return Rest::err( 'unauthorized', 'Authentication required for official account publishing.', 401 );
		}
		if ( ! self::is_admin() ) {
			return Rest::err( 'forbidden', 'Administrator privileges (manage_options) required for official account publishing.', 403 );
		}
		return null;
	}

	private static function now() {
		return is_callable( self::$clock_fn ) ? (int) call_user_func( self::$clock_fn ) : time();
	}

	private static function is_throttled( $bucket, $limit, $window ) {
		if ( is_callable( self::$throttle_fn ) ) {
			return (bool) call_user_func( self::$throttle_fn, $bucket, $limit, $window );
		}
		return Rest::throttle( $bucket, $limit, $window );
	}

	private static function get_secret( $name ) {
		if ( is_callable( self::$secrets_fn ) ) {
			return (string) call_user_func( self::$secrets_fn, $name );
		}
		return Secrets::get( $name );
	}

	private static function has_secret( $name ) {
		return self::get_secret( $name ) !== '';
	}

	/** Collect configured server Gemini API keys (GEMINI_API_KEY_1..5 + GEMINI_API_KEY). */
	public static function gemini_keys() {
		$names = [
			'GEMINI_API_KEY_1',
			'GEMINI_API_KEY_2',
			'GEMINI_API_KEY_3',
			'GEMINI_API_KEY_4',
			'GEMINI_API_KEY_5',
			'GEMINI_API_KEY',
		];
		$keys = [];
		foreach ( $names as $n ) {
			$v = trim( self::get_secret( $n ) );
			if ( $v !== '' && $v !== 'REPLACE_ME' && ! in_array( $v, $keys, true ) ) {
				$keys[] = $v;
			}
		}
		return $keys;
	}

	/** Reset in-memory rotation state (used by unit tests). */
	public static function reset_key_pool_state() {
		self::$mem_rr       = 0;
		self::$mem_cooldown = [];
	}

	private static function call_gemini_with_rotation( $keys, $model, $payload, $use_pool_state ) {
		$n     = count( $keys );
		$now   = self::now();
		$start = 0;

		if ( $use_pool_state && $n > 1 ) {
			if ( function_exists( 'get_transient' ) ) {
				$rr = (int) get_transient( 'aq_lv_gemini_rr' );
				$start = $rr % $n;
				set_transient( 'aq_lv_gemini_rr', ( $start + 1 ) % $n, DAY_IN_SECONDS );
			} else {
				$start = self::$mem_rr % $n;
				self::$mem_rr = ( $start + 1 ) % $n;
			}
		}

		$last_status = 502;
		$last_msg    = 'Gemini speech-to-text request failed.';

		for ( $attempt = 0; $attempt < $n; $attempt++ ) {
			$idx = ( $start + $attempt ) % $n;
			$key = $keys[ $idx ];
			$kh  = substr( hash( 'sha256', $key ), 0, 12 );

			if ( $use_pool_state && self::is_key_cooling( $kh, $now ) ) {
				continue;
			}

			$url  = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent';
			$resp = self::http_post_json( $url, $payload, [
				'Content-Type'   => 'application/json',
				'x-goog-api-key' => $key,
			] );

			$code = (int) ( $resp['status'] ?? 0 );
			$body = (string) ( $resp['body'] ?? '' );

			if ( $code >= 200 && $code < 300 ) {
				return [ 'status' => $code, 'body' => $body ];
			}

			$is_429 = ( $code === 429 ) || ( stripos( $body, 'RESOURCE_EXHAUSTED' ) !== false );
			if ( $is_429 ) {
				if ( $use_pool_state ) {
					self::mark_key_cooldown( $kh, $now + self::KEY_COOLDOWN_S );
				}
				$last_status = 429;
				$last_msg    = 'Speech-to-text upstream quota exhausted. Retry shortly or pass mode="even".';
				continue;
			}

			$last_status = $code >= 400 && $code < 600 ? $code : 502;
			$last_msg    = self::scrub_key_from_message( 'Upstream speech-to-text error (HTTP ' . $last_status . ').', $keys );
			break;
		}

		return [ 'error' => $last_status === 429 ? 'stt_rate_limited' : 'stt_upstream_error', 'message' => $last_msg, 'status' => $last_status ];
	}

	private static function is_key_cooling( $key_hash, $now ) {
		if ( function_exists( 'get_transient' ) ) {
			$until = (int) get_transient( 'aq_lv_gcool_' . $key_hash );
			return $until > $now;
		}
		return ( self::$mem_cooldown[ $key_hash ] ?? 0 ) > $now;
	}

	private static function mark_key_cooldown( $key_hash, $until ) {
		if ( function_exists( 'set_transient' ) ) {
			set_transient( 'aq_lv_gcool_' . $key_hash, $until, self::KEY_COOLDOWN_S + 10 );
		} else {
			self::$mem_cooldown[ $key_hash ] = $until;
		}
	}

	private static function scrub_key_from_message( $msg, $keys ) {
		$out = (string) $msg;
		foreach ( $keys as $k ) {
			if ( $k !== '' ) {
				$out = str_replace( $k, '[REDACTED]', $out );
			}
		}
		return $out;
	}

	private static function http_post_json( $url, $payload, $headers ) {
		if ( is_callable( self::$http_post ) ) {
			return call_user_func( self::$http_post, $url, $payload, $headers );
		}
		if ( ! function_exists( 'wp_remote_post' ) ) {
			return [ 'status' => 503, 'body' => 'HTTP transport unavailable' ];
		}
		$r = wp_remote_post( $url, [
			'timeout' => 45,
			'headers' => $headers,
			'body'    => wp_json_encode( $payload ),
		] );
		if ( is_wp_error( $r ) ) {
			return [ 'status' => 502, 'body' => $r->get_error_message() ];
		}
		return [
			'status' => (int) wp_remote_retrieve_response_code( $r ),
			'body'   => (string) wp_remote_retrieve_body( $r ),
		];
	}

	private static function build_stt_prompt( $lyrics_text, $duration ) {
		$clean = trim( $lyrics_text );
		$base  = 'Listen to the attached audio (duration ~' . round( $duration, 1 ) . 's) and return ONLY a JSON array of lyric objects '
			. 'with schema [{"time": <seconds float>, "text": "<line>", "chorus": <bool>, "align": "center"|"left"|"right"|"split"}]. '
			. 'Times must be ascending in seconds starting >= 0.';
		if ( $clean !== '' ) {
			$base .= "\nAlign these exact user-supplied lyrics to the vocals:\n" . $clean;
		} else {
			$base .= "\nTranscribe the sung/spoken lyrics accurately line by line.";
		}
		return $base;
	}

	private static function parse_gemini_lyrics_response( $raw_body, $duration ) {
		$data = json_decode( (string) $raw_body, true );
		if ( ! is_array( $data ) ) { return []; }
		$text = (string) ( $data['candidates'][0]['content']['parts'][0]['text'] ?? '' );
		$text = trim( preg_replace( '/^```json\s*/i', '', preg_replace( '/```$/', '', trim( $text ) ) ) );
		if ( $text === '' ) { return []; }
		$parsed = json_decode( $text, true );
		if ( ! is_array( $parsed ) ) { return []; }
		$list = isset( $parsed['lyrics'] ) && is_array( $parsed['lyrics'] ) ? $parsed['lyrics'] : $parsed;
		return self::normalize_lines( $list, $duration );
	}

	public static function normalize_lines( $lines, $duration ) {
		if ( ! is_array( $lines ) ) { return []; }
		$out         = [];
		$i           = 1;
		$total_chars = 0;
		foreach ( $lines as $item ) {
			if ( ! is_array( $item ) ) { continue; }
			$remaining = self::MAX_LYRICS_CHARS - $total_chars;
			if ( $remaining <= 0 ) { break; }
			$text = trim( (string) ( $item['text'] ?? '' ) );
			if ( $text === '' ) { continue; }
			$line_cap = min( self::MAX_LINE_CHARS, $remaining );
			$text     = self::clip_str( $text, $line_cap );
			if ( $text === '' ) { continue; }
			$total_chars += strlen( $text );
			$time = (float) ( $item['time'] ?? 0 );
			if ( ! is_finite( $time ) || $time < 0 ) { $time = 0.0; }
			$time  = min( $duration, round( $time, 2 ) );
			$align = (string) ( $item['align'] ?? 'center' );
			if ( ! in_array( $align, [ 'center', 'left', 'right', 'split' ], true ) ) {
				$align = 'center';
			}
			$out[] = [
				'id'     => $i++,
				'time'   => $time,
				'text'   => $text,
				'chorus' => ! empty( $item['chorus'] ),
				'align'  => $align,
			];
			if ( count( $out ) >= self::MAX_LYRIC_LINES ) { break; }
		}
		usort( $out, function ( $a, $b ) {
			return $a['time'] <=> $b['time'];
		} );
		return array_values( $out );
	}

	public static function even_timestamp_lyrics( $raw_text, $duration ) {
		$raw_lines = preg_split( '/\r\n|\r|\n/', (string) $raw_text );
		$clean     = [];
		foreach ( (array) $raw_lines as $ln ) {
			$t = trim( $ln );
			if ( $t !== '' ) { $clean[] = $t; }
			if ( count( $clean ) >= self::MAX_LYRIC_LINES ) { break; }
		}
		$count = count( $clean );
		if ( $count === 0 ) { return []; }

		// Check for LRC timestamps [mm:ss.xx] on every line first.
		$lrc_lines = [];
		$all_lrc   = true;
		foreach ( $clean as $ln ) {
			if ( preg_match( '/^\[(\d{1,2}):(\d{2}(?:\.\d{1,3})?)\]\s*(.+)$/', $ln, $m ) ) {
				$lrc_lines[] = [
					'time'   => round( ( (int) $m[1] ) * 60 + (float) $m[2], 2 ),
					'text'   => trim( $m[3] ),
					'chorus' => false,
					'align'  => strpos( $m[3], '|' ) !== false ? 'split' : 'center',
				];
			} else {
				$all_lrc = false;
				break;
			}
		}
		if ( $all_lrc && ! empty( $lrc_lines ) ) {
			return self::normalize_lines( $lrc_lines, $duration );
		}

		$lead  = min( 1.5, $duration * 0.05 );
		$span  = max( 1.0, $duration - $lead - min( 2.0, $duration * 0.05 ) );
		$step  = $count > 1 ? $span / $count : $span;
		$items = [];
		foreach ( $clean as $idx => $text ) {
			$items[] = [
				'time'   => round( $lead + $idx * $step, 2 ),
				'text'   => $text,
				'chorus' => ( $text === strtoupper( $text ) && preg_match( '/[A-Z]/', $text ) ),
				'align'  => strpos( $text, '|' ) !== false ? 'split' : 'center',
			];
		}
		return self::normalize_lines( $items, $duration );
	}

	public static function canvas_dimensions( $aspect, $resolution ) {
		if ( $aspect === '9:16' ) {
			return $resolution >= 1080 ? [ 1080, 1920 ] : [ 720, 1280 ];
		}
		if ( $aspect === '1:1' ) {
			return $resolution >= 1080 ? [ 1080, 1080 ] : [ 720, 720 ];
		}
		return $resolution >= 1080 ? [ 1920, 1080 ] : [ 1280, 720 ];
	}

	public static function format_srt_time( $sec ) {
		$s  = max( 0.0, (float) $sec );
		$hh = str_pad( (string) floor( $s / 3600 ), 2, '0', STR_PAD_LEFT );
		$mm = str_pad( (string) floor( ( (int) $s % 3600 ) / 60 ), 2, '0', STR_PAD_LEFT );
		$ss = str_pad( (string) ( (int) $s % 60 ), 2, '0', STR_PAD_LEFT );
		$ms = str_pad( (string) round( ( $s - floor( $s ) ) * 1000 ), 3, '0', STR_PAD_LEFT );
		return "{$hh}:{$mm}:{$ss},{$ms}";
	}

	public static function build_srt( $lyrics, $duration ) {
		$n = count( $lyrics );
		if ( $n === 0 ) { return ''; }
		$blocks = [];
		foreach ( $lyrics as $i => $l ) {
			$start = (float) $l['time'];
			$next  = $lyrics[ $i + 1 ] ?? null;
			$end   = $next ? max( $start + 0.8, (float) $next['time'] - 0.08 ) : min( $duration, $start + 4.0 );
			if ( $end <= $start ) { $end = $start + 0.8; }
			$text     = trim( str_replace( '|', "\n", (string) $l['text'] ) );
			$blocks[] = ( $i + 1 ) . "\n" . self::format_srt_time( $start ) . ' --> ' . self::format_srt_time( $end ) . "\n" . $text . "\n";
		}
		return implode( "\n", $blocks );
	}

	public static function build_lrc( $lyrics ) {
		$rows = [];
		foreach ( $lyrics as $l ) {
			$s    = max( 0.0, (float) $l['time'] );
			$mm   = str_pad( (string) floor( $s / 60 ), 2, '0', STR_PAD_LEFT );
			$ss   = str_pad( number_format( fmod( $s, 60.0 ), 2, '.', '' ), 5, '0', STR_PAD_LEFT );
			$rows[] = "[{$mm}:{$ss}] {$l['text']}";
		}
		return implode( "\n", $rows );
	}

	public static function build_chapters( $lyrics ) {
		if ( empty( $lyrics ) ) { return '0:00 Intro'; }
		$lines = [ '0:00 Intro' ];
		$step  = max( 1, (int) floor( count( $lyrics ) / 4 ) );
		for ( $i = 0; $i < count( $lyrics ); $i += $step ) {
			$l     = $lyrics[ $i ];
			$mm    = (int) floor( (float) $l['time'] / 60 );
			$ss    = str_pad( (string) ( (int) floor( (float) $l['time'] ) % 60 ), 2, '0', STR_PAD_LEFT );
			$clean = substr( str_replace( '|', ' / ', (string) $l['text'] ), 0, 46 );
			$lines[] = "{$mm}:{$ss} {$clean}";
		}
		return implode( "\n", $lines );
	}

	private static function build_release_kit( $track, $title, $artist, $lyrics, $chapters ) {
		$hook = $title;
		foreach ( $lyrics as $l ) {
			if ( ! empty( $l['chorus'] ) ) { $hook = str_replace( '|', ' — ', $l['text'] ); break; }
		}
		if ( $hook === $title && ! empty( $lyrics[0]['text'] ) ) {
			$hook = str_replace( '|', ' — ', $lyrics[0]['text'] );
		}
		$tags = '#ArtaQuest #LyricVideo #DarkFantasyMusic';
		$kit  = [];
		foreach ( self::PLATFORMS as $k => $meta ) {
			$caption = "\"{$hook}\"\n\nTrack {$track['trackNumber']}/09 · {$track['archetype']} ({$track['factionLabel']})\n{$tags}";
			if ( $k === 'youtube' ) {
				$caption .= "\n\nChapters:\n{$chapters}";
			}
			if ( $k === 'x' && strlen( $caption ) > 280 ) {
				$caption = substr( $caption, 0, 277 ) . '...';
			} elseif ( $k === 'bsky' && strlen( $caption ) > 300 ) {
				$caption = substr( $caption, 0, 297 ) . '...';
			} elseif ( $k === 'threads' && strlen( $caption ) > 500 ) {
				$caption = substr( $caption, 0, 497 ) . '...';
			}
			$kit[ $k ] = [
				'name'      => $meta['name'],
				'ratio'     => $meta['ratio'],
				'specs'     => $meta['specs'],
				'launchUrl' => $meta['launchUrl'],
				'title'     => "{$title} — {$artist}",
				'caption'   => $caption,
				'tags'      => $tags,
			];
		}
		return $kit;
	}
}
