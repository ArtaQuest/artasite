<?php
/**
 * Standalone unit-test harness for AQ\ReleaseCopy (#451):
 *   - Character, grapheme (Bluesky 300), and X-weighted length (280, CJK=2, URL=23) safety
 *   - Zero lyric loss across long-form descriptions (>2,000 chars) and Bluesky/X reply threads
 *     for English, Persian (fa), Arabic (ar), and Japanese CJK (ja) UTF-8 lyrics
 *   - YouTube & Shorts tags (<=500 chars), categoryId="10", BCP-47 defaultLanguage, #Shorts
 *   - Instagram above-the-fold hook (<=125 chars), 8-10 hashtags, strict <=2,200-char cap
 *   - TikTok <=4,000-char cap, Facebook 3-5 hashtags, LinkedIn framing, SoundCloud genre/tag_list/metadata
 *   - Bluesky UTF-8 byte-offset facets after multi-byte text
 *   - Optional custom tags (array/CSV) and per-platform template overrides
 *
 * Run: php wp-content/plugins/aquest/tools/test-release-copy.php
 * Exit codes: 0 = pass, 1 = fail.
 */

if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 403 );
	exit( 1 );
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
}

require_once dirname( __DIR__ ) . '/src/ReleaseCopy.php';

use AQ\ReleaseCopy;

$fails = 0;
$n     = 0;
$check = function ( $ok, $what ) use ( &$fails, &$n ) {
	$n++;
	if ( $ok ) {
		echo "PASS $what\n";
	} else {
		$fails++;
		echo "FAIL $what\n";
	}
};

// ── 1. X-weighted length (CJK=2, URL=23, Persian/Arabic/Latin=1) ─────────────
$check( ReleaseCopy::x_weighted_len( 'Hello world' ) === 11, 'X weight: ASCII counts as 1 per char' );
$check( ReleaseCopy::x_weighted_len( 'سلام دنیا' ) === 9, 'X weight: Persian counts as 1 per char' );
$check( ReleaseCopy::x_weighted_len( 'مرحبا بالعالم' ) === 13, 'X weight: Arabic counts as 1 per char' );
$check( ReleaseCopy::x_weighted_len( '雷神と火の伝説' ) === 14, 'X weight: 7 Japanese CJK chars count as 14 (2 each)' );
$long_url = 'https://artaquest.com/listen/987654321/mythological-heavy-metal-extended-edition-track';
$check( ReleaseCopy::x_weighted_len( $long_url ) === 23, 'X weight: long HTTPS URL counts as exactly 23' );
$check(
	ReleaseCopy::x_weighted_len( 'Check ' . $long_url . ' 雷神' ) === ( 6 + 23 + 1 + 4 ),
	'X weight: mixed ASCII + URL (23) + CJK (2 each) computes exact weight'
);

$clipped_x = ReleaseCopy::clip_x_weighted( str_repeat( '漢', 200 ), 280 );
$check(
	ReleaseCopy::x_weighted_len( $clipped_x ) === 280 && ReleaseCopy::utf8_len( $clipped_x ) === 140,
	'X clip: 200 CJK chars clipped to 140 chars (280 weighted)'
);

// ── 2. Bluesky grapheme counting & clipping ──────────────────────────────────
$family_emoji = "👨‍👩‍👧‍👦"; // 1 grapheme cluster, 7 code points
$combining    = "e\u{0301}";   // 1 grapheme cluster, 2 code points
$check( ReleaseCopy::grapheme_len( $family_emoji ) === 1, 'Bluesky grapheme_len counts ZWJ family emoji as 1 grapheme' );
$check( ReleaseCopy::grapheme_len( $combining ) === 1, 'Bluesky grapheme_len counts combining accent as 1 grapheme' );
$clipped_bsky = ReleaseCopy::clip_graphemes( str_repeat( $combining, 350 ), 300 );
$check( ReleaseCopy::grapheme_len( $clipped_bsky ) === 300, 'Bluesky clip_graphemes enforces exact 300-grapheme ceiling' );

// ── 3. Language BCP-47 mapping ───────────────────────────────────────────────
$lang_cases = [
	'English'        => 'en',
	'Persian'        => 'fa',
	'Farsi'          => 'fa',
	'فارسی'          => 'fa',
	'Arabic'         => 'ar',
	'Japanese'       => 'ja',
	'Turkish'        => 'tr',
	'German'         => 'de',
	'Persian (Farsi)' => 'fa',
	'pt-BR'          => 'pt-br',
];
$lang_ok = true;
foreach ( $lang_cases as $in => $exp ) {
	if ( ReleaseCopy::language_to_bcp47( $in ) !== $exp ) {
		$lang_ok = false;
	}
}
$check( $lang_ok, 'language_to_bcp47 maps multilingual names, native scripts, and BCP-47 codes' );

// ── 4. Long multilingual lyrics (>2,000 chars) across all platforms ──────────
$stanza_en = "[Verse]\nIron thunder rolls across the mountain spine,\nEchoes of the ancient forge ignite the pine.\nSteel meets shadow where the rivers climb,\nVoices of the epic burn beyond all time.";
$long_lyrics_en = implode( "\n\n", array_fill( 0, 15, $stanza_en ) ); // ~2,600+ chars
$check( ReleaseCopy::utf8_len( $long_lyrics_en ) > 2400, 'Test fixture English lyrics exceed old 2,000-char cap' );

$ctx_en = [
	'title'       => 'Forge of the Mountain Kings',
	'artist_name' => 'ArtaSong',
	'language'    => 'English',
	'genre'       => 'Symphonic Metal',
	'lore'        => 'Shahnameh & Highland Folklore',
	'bpm'         => '142',
	'musical_key' => 'D minor',
	'url'         => 'https://artaquest.com/listen/451/',
	'lyrics'      => $long_lyrics_en,
	'tags'        => 'Mythology, Heavy Metal, Epic Bass Baritone, Symphonic Metal',
];

// YouTube
$yt = ReleaseCopy::build_platform_copy( 'youtube', $ctx_en, '@artaceo' );
$check(
	$yt['category_id'] === '10'
	&& $yt['default_language'] === 'en'
	&& ReleaseCopy::utf8_len( $yt['text'] ) <= 5000
	&& strpos( $yt['text'], $long_lyrics_en ) !== false
	&& strpos( $yt['text'], 'https://artaquest.com/listen/451/' ) !== false
	&& strpos( $yt['text'], '@artaceo' ) !== false
	&& count( $yt['hashtags'] ) >= 3 && count( $yt['hashtags'] ) <= 5
	&& ReleaseCopy::youtube_tags_total_chars( $yt['tags'] ) <= 500
	&& count( $yt['tags'] ) >= 5,
	'YouTube: full >2,400-char lyrics, categoryId=10, language=en, 3-5 hashtags, tags <=500 chars'
);

// YouTube Shorts
$sh = ReleaseCopy::build_platform_copy( 'shorts', $ctx_en, '@artaceo' );
$check(
	stripos( $sh['title'], '#Shorts' ) !== false
	&& ReleaseCopy::utf8_len( $sh['title'] ) <= 100
	&& in_array( '#Shorts', $sh['hashtags'], true )
	&& strpos( $sh['text'], $long_lyrics_en ) !== false
	&& $sh['category_id'] === '10',
	'YouTube Shorts: #Shorts in title & hashtags, full lyrics preserved, categoryId=10'
);

// TikTok (<= 4,000 chars — preserves >2,400-char lyrics without old 2,200 truncation)
$tt = ReleaseCopy::build_platform_copy( 'tiktok', $ctx_en, '@artaceo' );
$check(
	ReleaseCopy::utf8_len( $tt['text'] ) <= 4000
	&& ReleaseCopy::utf8_len( $tt['text'] ) > 2400
	&& strpos( $tt['text'], $long_lyrics_en ) !== false
	&& strpos( $tt['text'], 'https://artaquest.com/listen/451/' ) !== false,
	'TikTok: full >2,400-char lyrics preserved cleanly within 4,000-char limit'
);

// Facebook (story intro + link + full lyrics + 3-5 clean hashtags)
$fb = ReleaseCopy::build_platform_copy( 'facebook', $ctx_en, '@artaceo' );
$check(
	ReleaseCopy::utf8_len( $fb['text'] ) <= 5000
	&& strpos( $fb['text'], $long_lyrics_en ) !== false
	&& strpos( $fb['text'], 'https://artaquest.com/listen/451/' ) !== false
	&& count( $fb['hashtags'] ) >= 3 && count( $fb['hashtags'] ) <= 5,
	'Facebook: story intro, link, full lyrics, and 3-5 clean hashtags (no stuffing)'
);

// LinkedIn (creative/tech framing + link + full lyrics <= 3,000 chars + 3-5 professional hashtags)
$li_ctx           = $ctx_en;
$li_ctx['lyrics'] = implode( "\n\n", array_fill( 0, 8, $stanza_en ) ); // ~1,400 chars
$li = ReleaseCopy::build_platform_copy( 'linkedin', $li_ctx, '@artaceo' );
$check(
	ReleaseCopy::utf8_len( $li['text'] ) <= 3000
	&& strpos( $li['text'], $li_ctx['lyrics'] ) !== false
	&& strpos( $li['text'], 'https://artaquest.com/listen/451/' ) !== false
	&& count( $li['hashtags'] ) >= 3 && count( $li['hashtags'] ) <= 5
	&& in_array( '#MusicTech', $li['hashtags'], true ),
	'LinkedIn: creative/tech framing, link, full lyrics, and 3-5 professional hashtags within 3,000 chars'
);

// SoundCloud (BPM/Key/Genre/Sources + link + full lyrics + genre + quoted tag_list)
$sc = ReleaseCopy::build_platform_copy( 'soundcloud', $ctx_en, '@artaceo' );
$check(
	ReleaseCopy::utf8_len( $sc['text'] ) <= 4000
	&& strpos( $sc['text'], 'BPM: 142' ) !== false
	&& strpos( $sc['text'], 'Key: D minor' ) !== false
	&& strpos( $sc['text'], 'Sources: Shahnameh' ) !== false
	&& strpos( $sc['text'], $long_lyrics_en ) !== false
	&& $sc['genre'] === 'Symphonic Metal'
	&& strpos( $sc['tag_list'], '"Heavy Metal"' ) !== false
	&& ReleaseCopy::utf8_len( $sc['tag_list'] ) <= 500,
	'SoundCloud: BPM/Key/Genre/Sources metadata, full lyrics, genre, and quoted tag_list'
);

// Instagram (hook <=125 chars, artaquest.com callout, 8-10 curated hashtags, full lyrics, strictly <=2,200 chars)
$ig_lyrics = implode( "\n\n", array_fill( 0, 7, $stanza_en ) ); // ~1,200 chars
$ig_ctx    = $ctx_en;
$ig_ctx['lyrics'] = $ig_lyrics;
$ig = ReleaseCopy::build_platform_copy( 'instagram', $ig_ctx, '@artaceo' );
$ig_first_para = explode( "\n\n", $ig['text'] )[0] ?? '';
$check(
	ReleaseCopy::utf8_len( $ig['text'] ) <= 2200
	&& ReleaseCopy::utf8_len( $ig_first_para ) <= 125
	&& strpos( $ig['text'], 'artaquest.com' ) !== false
	&& strpos( $ig['text'], $ig_lyrics ) !== false
	&& count( $ig['hashtags'] ) >= 8 && count( $ig['hashtags'] ) <= 10,
	'Instagram: above-the-fold hook <=125 chars, artaquest.com callout, full lyrics, 8-10 hashtags, <=2,200 chars'
);

// Instagram with huge lyrics still enforces strict <= 2,200 char ceiling
$ig_huge = ReleaseCopy::build_platform_copy( 'instagram', $ctx_en, '@artaceo' );
$check(
	ReleaseCopy::utf8_len( $ig_huge['text'] ) <= 2200,
	'Instagram: enforces strict <=2,200-char cap even when lyrics exceed 2,400 chars'
);

// ── 5. Multilingual (Persian, Arabic, Japanese CJK) Threads — Zero Lyric Loss ─
$reconstruct_thread = static function ( array $thread ) {
	$bodies = [];
	foreach ( $thread as $post ) {
		$bodies[] = preg_replace( '/^\(\d+\/\d+\)\n/u', '', $post );
	}
	return implode( "\n", $bodies );
};
$normalize_lines = static function ( $text ) {
	$lines = array_values( array_filter( array_map( 'trim', explode( "\n", trim( $text ) ) ), static fn( $l ) => $l !== '' ) );
	return implode( "\n", $lines );
};

// 5a. Persian (fa)
$fa_lyrics = implode( "\n\n", array_fill( 0, 8, "در دل کوهستان آتش می‌درخشد\nصدای طبل نبرد در شب می‌پیچد\nرستم و سیمرغ در افق پدیدارند\nحماسه‌ای که هرگز خاموش نمی‌شود" ) );
$ctx_fa = [
	'title'       => 'آتش سیمرغ',
	'artist_name' => 'ArtaSong',
	'language'    => 'Persian',
	'genre'       => 'Folk Metal',
	'lore'        => 'شاهنامه فردوسی',
	'url'         => 'https://artaquest.com/listen/501/',
	'lyrics'      => $fa_lyrics,
];

$yt_fa   = ReleaseCopy::build_platform_copy( 'youtube', $ctx_fa, '@artaceo' );
$bsky_fa = ReleaseCopy::build_platform_copy( 'bsky', $ctx_fa, '@artaceo' );
$x_fa    = ReleaseCopy::build_platform_copy( 'x', $ctx_fa, '@artaceo' );

$check( $yt_fa['default_language'] === 'fa', 'Persian YouTube sets default_language=fa' );
$bsky_fa_ok = ReleaseCopy::grapheme_len( $bsky_fa['text'] ) <= 300 && count( $bsky_fa['thread'] ) >= 2;
foreach ( $bsky_fa['thread'] as $p ) {
	if ( ReleaseCopy::grapheme_len( $p ) > 300 ) {
		$bsky_fa_ok = false;
	}
}
$check(
	$bsky_fa_ok && $normalize_lines( $reconstruct_thread( $bsky_fa['thread'] ) ) === $normalize_lines( $fa_lyrics ),
	'Bluesky Persian thread: root & every reply <=300 graphemes with ZERO lyric loss'
);

$x_fa_ok = ReleaseCopy::x_weighted_len( $x_fa['text'] ) <= 280 && count( $x_fa['thread'] ) >= 2;
foreach ( $x_fa['thread'] as $p ) {
	if ( ReleaseCopy::x_weighted_len( $p ) > 280 ) {
		$x_fa_ok = false;
	}
}
$check(
	$x_fa_ok && $normalize_lines( $reconstruct_thread( $x_fa['thread'] ) ) === $normalize_lines( $fa_lyrics ),
	'X Persian thread: root & every reply <=280 weighted chars with ZERO lyric loss'
);

// 5b. Japanese CJK (ja) including an unspaced 180-char CJK line (360 X-weighted chars!)
$ja_long_line = str_repeat( '雷鳴が響き渡る古代の山脈に炎の剣が燃え上がる', 8 ); // 184 CJK chars = 368 X-weighted!
$ja_lyrics    = "嵐の夜に目覚める神話\n" . $ja_long_line . "\n静寂を裂く鋼の響き\n永遠の歌がここに響く";
$ctx_ja       = [
	'title'       => '雷神の炎',
	'artist_name' => 'ArtaSong',
	'language'    => 'Japanese',
	'genre'       => 'Heavy Metal',
	'lore'        => '古事記',
	'url'         => 'https://artaquest.com/listen/502/',
	'lyrics'      => $ja_lyrics,
];

$yt_ja   = ReleaseCopy::build_platform_copy( 'youtube', $ctx_ja, '@artaceo' );
$bsky_ja = ReleaseCopy::build_platform_copy( 'bsky', $ctx_ja, '@artaceo' );
$x_ja    = ReleaseCopy::build_platform_copy( 'x', $ctx_ja, '@artaceo' );

$check( $yt_ja['default_language'] === 'ja', 'Japanese YouTube sets default_language=ja' );
$x_ja_ok = ReleaseCopy::x_weighted_len( $x_ja['text'] ) <= 280 && count( $x_ja['thread'] ) >= 2;
foreach ( $x_ja['thread'] as $p ) {
	if ( ReleaseCopy::x_weighted_len( $p ) > 280 ) {
		$x_ja_ok = false;
	}
}
$ja_joined = str_replace( "\n", '', $reconstruct_thread( $x_ja['thread'] ) );
$ja_orig   = str_replace( "\n", '', $ja_lyrics );
$check(
	$x_ja_ok && $ja_joined === $ja_orig,
	'X Japanese CJK thread: unspaced 184-char CJK line splits cleanly <=280 weighted with ZERO char loss'
);

$bsky_ja_ok = ReleaseCopy::grapheme_len( $bsky_ja['text'] ) <= 300 && count( $bsky_ja['thread'] ) >= 1;
foreach ( $bsky_ja['thread'] as $p ) {
	if ( ReleaseCopy::grapheme_len( $p ) > 300 ) {
		$bsky_ja_ok = false;
	}
}
$check(
	$bsky_ja_ok && str_replace( "\n", '', $reconstruct_thread( $bsky_ja['thread'] ) ) === $ja_orig,
	'Bluesky Japanese CJK thread: root & every reply <=300 graphemes with ZERO char loss'
);

// 5c. Arabic (ar)
$ar_lyrics = implode( "\n\n", array_fill( 0, 7, "في ظلال الصحراء يعلو صوت الرعد\nسيوف النور تكتب ملحمة الأبد\nمن أعماق التاريخ تنهض الأسطورة\nنغمة حديدية تهز كل الجبال" ) );
$ctx_ar = [
	'title'    => 'أسطورة الرعد',
	'language' => 'Arabic',
	'genre'    => 'Heavy Metal',
	'url'      => 'https://artaquest.com/listen/503/',
	'lyrics'   => $ar_lyrics,
];
$x_ar = ReleaseCopy::build_platform_copy( 'x', $ctx_ar );
$x_ar_ok = ReleaseCopy::x_weighted_len( $x_ar['text'] ) <= 280 && count( $x_ar['thread'] ) >= 2;
foreach ( $x_ar['thread'] as $p ) {
	if ( ReleaseCopy::x_weighted_len( $p ) > 280 ) {
		$x_ar_ok = false;
	}
}
$check(
	$x_ar_ok && $normalize_lines( $reconstruct_thread( $x_ar['thread'] ) ) === $normalize_lines( $ar_lyrics ),
	'X Arabic thread: root & every reply <=280 weighted chars with ZERO lyric loss'
);

// ── 6. Bluesky UTF-8 byte-offset facets ──────────────────────────────────────
$facet_text = "آتش سیمرغ 🔥\nhttps://artaquest.com/listen/501/\n#ArtaQuest #موسیقی";
$facets     = ReleaseCopy::bsky_facets( $facet_text );
$link_facet = null;
$tag_facets = [];
foreach ( $facets as $f ) {
	$type = $f['features'][0]['$type'] ?? '';
	if ( $type === 'app.bsky.richtext.facet#link' ) {
		$link_facet = $f;
	} elseif ( $type === 'app.bsky.richtext.facet#tag' ) {
		$tag_facets[] = $f;
	}
}
$link_slice = $link_facet
	? substr( $facet_text, $link_facet['index']['byteStart'], $link_facet['index']['byteEnd'] - $link_facet['index']['byteStart'] )
	: '';
$check(
	$link_slice === 'https://artaquest.com/listen/501/' && count( $tag_facets ) === 2,
	'Bluesky facets compute exact UTF-8 byte offsets for URLs & Unicode hashtags after multi-byte text'
);

// ── 7. YouTube 500-char tags cap stress test ─────────────────────────────────
$many_tags = [];
for ( $i = 1; $i <= 40; $i++ ) {
	$many_tags[] = "Mythological Metal Keyword {$i}";
}
$yt_capped = ReleaseCopy::build_youtube_tags( [ 'tags' => $many_tags, 'title' => 'Test' ] );
$check(
	ReleaseCopy::youtube_tags_total_chars( $yt_capped ) <= 500 && count( $yt_capped ) >= 10,
	'YouTube tags builder caps total serialized tag length strictly <=500 chars'
);

// ── 8. Per-platform template overrides & custom tags ─────────────────────────
$ctx_ov = $ctx_en;
$ctx_ov['platform_overrides'] = json_encode( [
	'youtube' => [
		'title'   => 'Custom SEO Title — {title}',
		'caption' => "Custom YT Intro for {title} by {artist}\n{url}\n\n{lyrics}\n\n{hashtags}",
		'tags'    => [ 'CustomTagOne', 'Custom Tag Two' ],
	],
	'x' => [
		'caption' => 'Custom X Hook: {title} {url} {hashtags}',
	],
	'unknown_platform' => [ 'caption' => 'Ignored' ],
] );
$yt_ov = ReleaseCopy::build_platform_copy( 'youtube', $ctx_ov, '@artaceo' );
$x_ov  = ReleaseCopy::build_platform_copy( 'x', $ctx_ov, '@artaceo' );
$check(
	$yt_ov['title'] === 'Custom SEO Title — {title}' || strpos( $yt_ov['title'], 'Custom SEO Title' ) === 0,
	'YouTube override applies custom title'
);
$check(
	strpos( $yt_ov['text'], 'Custom YT Intro for Forge of the Mountain Kings by ArtaSong' ) === 0
	&& strpos( $yt_ov['text'], $long_lyrics_en ) !== false
	&& in_array( 'CustomTagOne', $yt_ov['tags'], true )
	&& in_array( 'Custom Tag Two', $yt_ov['tags'], true ),
	'YouTube override interpolates {title}/{artist}/{url}/{lyrics}/{hashtags} and prepends custom tags'
);
$check(
	strpos( $x_ov['text'], 'Custom X Hook: Forge of the Mountain Kings' ) === 0
	&& ReleaseCopy::x_weighted_len( $x_ov['text'] ) <= 280
	&& count( $x_ov['thread'] ) >= 2,
	'X override enforces <=280 weighted chars and still builds full-lyrics reply thread'
);

// ── 9. LyricVideoPublisher Integration (YouTube, SoundCloud, X & Bluesky Threads) ──
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $v, $flags = 0 ) {
		return json_encode( $v, $flags );
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
}

require_once dirname( __DIR__ ) . '/src/CastLive.php';
require_once dirname( __DIR__ ) . '/src/LyricVideoPublisher.php';

\AQ\LyricVideoPublisher::$sleep_fn = static function () {};

// 9a. YouTube sends snippet.tags (<=500 chars), categoryId="10", defaultLanguage & defaultAudioLanguage
$yt_init_meta = null;
\AQ\LyricVideoPublisher::$http = static function ( $method, $url, $args = [] ) use ( &$yt_init_meta ) {
	if ( strpos( $url, '/token' ) !== false ) {
		return [ 200, json_encode( [ 'access_token' => 'yt_tok_451' ] ), [] ];
	}
	if ( strpos( $url, 'uploadType=resumable' ) !== false ) {
		$yt_init_meta = json_decode( (string) ( $args['body'] ?? '' ), true );
		return [ 200, '{}', [ 'Location' => \AQ\CastLive::UPLOAD_API . 'videos?upload_id=YT451' ] ];
	}
	if ( strpos( $url, 'upload_id=YT451' ) !== false ) {
		return [ 200, json_encode( [ 'id' => 'YT_VID_451' ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$yt_secrets = static function ( $k ) {
	return [
		'YOUTUBE_ARTAQUEST_CLIENT_ID'     => 'cid',
		'YOUTUBE_ARTAQUEST_CLIENT_SECRET' => 'csec',
		'YOUTUBE_ARTAQUEST_REFRESH_TOKEN' => 'rtok',
	][ $k ] ?? '';
};
$yt_pub = \AQ\LyricVideoPublisher::publish(
	'youtube',
	$ctx_fa + [ 'video_bytes' => 'MP4DATA', 'privacy' => 'public', 'author_handle' => 'artaceo' ],
	$yt_secrets
);
$check(
	( $yt_pub['status'] ?? '' ) === 'published'
	&& ( $yt_init_meta['snippet']['categoryId'] ?? '' ) === '10'
	&& ( $yt_init_meta['snippet']['defaultLanguage'] ?? '' ) === 'fa'
	&& ( $yt_init_meta['snippet']['defaultAudioLanguage'] ?? '' ) === 'fa'
	&& is_array( $yt_init_meta['snippet']['tags'] ?? null )
	&& ReleaseCopy::youtube_tags_total_chars( $yt_init_meta['snippet']['tags'] ) <= 500
	&& strpos( (string) ( $yt_init_meta['snippet']['description'] ?? '' ), $fa_lyrics ) !== false,
	'LyricVideoPublisher YouTube: sends tags <=500 chars, categoryId=10, defaultLanguage/defaultAudioLanguage=fa, full lyrics'
);

// 9b. SoundCloud sends track[genre], track[tag_list], BPM/Key/Sources, and full lyrics
$sc_raw_body = '';
\AQ\LyricVideoPublisher::$http = static function ( $method, $url, $args = [] ) use ( &$sc_raw_body ) {
	if ( strpos( $url, '/tracks' ) !== false ) {
		$sc_raw_body = (string) ( $args['body'] ?? '' );
		return [ 201, json_encode( [ 'id' => 'SC_451' ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$sc_pub = \AQ\LyricVideoPublisher::publish(
	'soundcloud',
	$ctx_en + [ 'audio_bytes' => 'MP3DATA', 'privacy' => 'public', 'author_handle' => 'artaceo' ],
	static fn( $k ) => $k === 'SOUNDCLOUD_ACCESS_TOKEN' ? 'sc_tok_451' : ''
);
$check(
	( $sc_pub['status'] ?? '' ) === 'published'
	&& strpos( $sc_raw_body, 'name="track[genre]"' ) !== false
	&& strpos( $sc_raw_body, 'Symphonic Metal' ) !== false
	&& strpos( $sc_raw_body, 'name="track[tag_list]"' ) !== false
	&& strpos( $sc_raw_body, 'BPM: 142' ) !== false
	&& strpos( $sc_raw_body, $long_lyrics_en ) !== false,
	'LyricVideoPublisher SoundCloud: populates track[genre], track[tag_list], BPM/Key/Sources, and full lyrics'
);

// 9c. X publishes root tweet + chained full-lyrics reply thread
$x_tweets = [];
$x_seq    = 0;
\AQ\LyricVideoPublisher::$http = static function ( $method, $url, $args = [] ) use ( &$x_tweets, &$x_seq ) {
	if ( strpos( $url, 'media/upload/initialize' ) !== false ) {
		return [ 202, json_encode( [ 'data' => [ 'id' => 'XM_451' ] ] ), [] ];
	}
	if ( strpos( $url, '/append' ) !== false ) {
		return [ 204, '', [] ];
	}
	if ( strpos( $url, '/finalize' ) !== false ) {
		return [ 200, json_encode( [ 'data' => [ 'id' => 'XM_451' ] ] ), [] ];
	}
	if ( strpos( $url, '/2/tweets' ) !== false ) {
		$x_seq++;
		$body       = json_decode( (string) ( $args['body'] ?? '' ), true );
		$x_tweets[] = $body;
		return [ 201, json_encode( [ 'data' => [ 'id' => 'TWEET_' . $x_seq ] ] ), [] ];
	}
	return [ 500, '{}', [] ];
};
$x_pub = \AQ\LyricVideoPublisher::publish(
	'x',
	$ctx_ja + [ 'video_bytes' => 'MP4DATA', 'author_handle' => 'artaceo' ],
	static fn( $k ) => $k === 'X_PUBLISH_ACCESS_TOKEN' ? 'x_tok_451' : ''
);
$x_chain_ok = ( $x_pub['status'] ?? '' ) === 'published'
	&& count( $x_tweets ) >= 3
	&& ( $x_tweets[1]['reply']['in_reply_to_tweet_id'] ?? '' ) === 'TWEET_1'
	&& ( $x_tweets[2]['reply']['in_reply_to_tweet_id'] ?? '' ) === 'TWEET_2';
$x_reply_texts = array_map( static fn( $t ) => (string) ( $t['text'] ?? '' ), array_slice( $x_tweets, 1 ) );
$check(
	$x_chain_ok && str_replace( "\n", '', $reconstruct_thread( $x_reply_texts ) ) === $ja_orig,
	'LyricVideoPublisher X: chains full-lyrics reply thread with zero CJK loss'
);

// 9d. Bluesky publishes root post with facets/langs + chained reply thread
$bsky_records = [];
$bsky_seq     = 0;
\AQ\LyricVideoPublisher::$http = static function ( $method, $url, $args = [] ) use ( &$bsky_records, &$bsky_seq ) {
	if ( strpos( $url, 'createSession' ) !== false ) {
		return [ 200, json_encode( [ 'accessJwt' => 'jwt_451', 'did' => 'did:plc:arta451', 'handle' => 'artaquest' . '.com' ] ), [] ];
	}
	if ( strpos( $url, 'getServiceAuth' ) !== false ) {
		return [ 200, json_encode( [ 'token' => 'svc_451' ] ), [] ];
	}
	if ( strpos( $url, 'uploadVideo' ) !== false ) {
		return [ 200, json_encode( [ 'jobStatus' => [ 'jobId' => 'J451', 'blob' => [ '$type' => 'blob', 'ref' => [ '$link' => 'bafy451' ] ] ] ] ), [] ];
	}
	if ( strpos( $url, 'createRecord' ) !== false ) {
		$bsky_seq++;
		$body           = json_decode( (string) ( $args['body'] ?? '' ), true );
		$bsky_records[] = $body['record'] ?? [];
		return [
			200,
			json_encode( [
				'uri' => 'at://did:plc:arta451/app.bsky.feed.post/rkey' . $bsky_seq,
				'cid' => 'cid_' . $bsky_seq,
			] ),
			[],
		];
	}
	return [ 500, '{}', [] ];
};
$bsky_pub = \AQ\LyricVideoPublisher::publish(
	'bsky',
	$ctx_fa + [ 'video_bytes' => 'MP4DATA', 'author_handle' => 'artaceo' ],
	static fn( $k ) => [ 'BLUESKY_HANDLE' => 'artaquest' . '.com', 'BLUESKY_APP_PASSWORD' => 'app_pw' ][ $k ] ?? ''
);
$bsky_chain_ok = ( $bsky_pub['status'] ?? '' ) === 'published'
	&& count( $bsky_records ) >= 3
	&& ! empty( $bsky_records[0]['facets'] )
	&& ( $bsky_records[0]['langs'] ?? [] ) === [ 'fa' ]
	&& ( $bsky_records[1]['reply']['root']['cid'] ?? '' ) === 'cid_1'
	&& ( $bsky_records[1]['reply']['parent']['cid'] ?? '' ) === 'cid_1'
	&& ( $bsky_records[2]['reply']['root']['cid'] ?? '' ) === 'cid_1'
	&& ( $bsky_records[2]['reply']['parent']['cid'] ?? '' ) === 'cid_2';
$bsky_reply_texts = array_map( static fn( $r ) => (string) ( $r['text'] ?? '' ), array_slice( $bsky_records, 1 ) );
$check(
	$bsky_chain_ok && $normalize_lines( $reconstruct_thread( $bsky_reply_texts ) ) === $normalize_lines( $fa_lyrics ),
	'LyricVideoPublisher Bluesky: sends root facets/langs and chains full-lyrics reply thread with zero loss'
);

\AQ\LyricVideoPublisher::$http     = null;
\AQ\LyricVideoPublisher::$sleep_fn = null;

echo "\nTotal: $n checks, $fails failures\n";
exit( $fails > 0 ? 1 : 0 );
