<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Per-platform release copy, metadata, tag/hashtag, and full-lyrics thread builder (#451).
 *
 * Generates native, search- and engagement-optimized copy for every official ArtaQuest
 * distribution platform while guaranteeing:
 *   - Full lyrics on long-form platforms (youtube, shorts, instagram, tiktok, facebook,
 *     linkedin, soundcloud) without premature 2,000-char truncation.
 *   - Limit-safe root posts + automatic numbered full-lyrics reply threads on short-post
 *     platforms (bsky <= 300 graphemes; x <= 280 weighted chars with CJK=2 and URL=23).
 *   - Platform-specific metadata: YouTube tags (<=500 chars total), categoryId="10",
 *     BCP-47 defaultLanguage/defaultAudioLanguage; SoundCloud genre & quoted tag_list;
 *     Instagram above-the-fold hook (<=125 chars) + 8-10 curated hashtags (<=2,200 chars);
 *     TikTok (<=4,000 chars); Facebook story intro + 3-5 hashtags; LinkedIn creative/tech
 *     framing + 3-5 professional hashtags.
 *   - Optional per-platform template overrides and custom tags with smart localized defaults.
 */
final class ReleaseCopy {

	const SITE_URL           = 'https://artaquest.com';
	const MAX_CAPTION_STORE  = 20000;
	const MAX_LYRICS_STORE   = 20000;
	const YT_TITLE_MAX       = 100;
	const YT_DESC_MAX        = 5000;
	const YT_TAGS_MAX_CHARS  = 500;
	const IG_CAPTION_MAX     = 2200;
	const IG_HOOK_MAX        = 125;
	const TIKTOK_CAPTION_MAX = 4000;
	const FB_DESC_MAX        = 5000;
	const LINKEDIN_MAX       = 3000;
	const SOUNDCLOUD_MAX     = 4000;
	const SOUNDCLOUD_TAG_MAX = 500;
	const BSKY_GRAPHEME_MAX  = 300;
	const X_WEIGHTED_MAX     = 280;
	const X_URL_WEIGHT       = 23;
	const THREADS_TEXT_MAX   = 500;

	const PLATFORMS = [
		'youtube',
		'shorts',
		'instagram',
		'facebook',
		'x',
		'bsky',
		'tiktok',
		'soundcloud',
		'linkedin',
		'threads',
	];

	/** Map common language names and aliases to BCP-47 codes. */
	const LANGUAGE_CODES = [
		'english'    => 'en',
		'en'         => 'en',
		'persian'    => 'fa',
		'farsi'      => 'fa',
		'fa'         => 'fa',
		'فارسی'      => 'fa',
		'arabic'     => 'ar',
		'ar'         => 'ar',
		'العربية'    => 'ar',
		'japanese'   => 'ja',
		'ja'         => 'ja',
		'jp'         => 'ja',
		'日本語'     => 'ja',
		'turkish'    => 'tr',
		'tr'         => 'tr',
		'türkçe'     => 'tr',
		'german'     => 'de',
		'de'         => 'de',
		'deutsch'    => 'de',
		'spanish'    => 'es',
		'es'         => 'es',
		'español'    => 'es',
		'french'     => 'fr',
		'fr'         => 'fr',
		'français'   => 'fr',
		'korean'     => 'ko',
		'ko'         => 'ko',
		'한국어'     => 'ko',
		'chinese'    => 'zh',
		'mandarin'   => 'zh',
		'zh'         => 'zh',
		'中文'       => 'zh',
		'russian'    => 'ru',
		'ru'         => 'ru',
		'русский'    => 'ru',
		'italian'    => 'it',
		'it'         => 'it',
		'italiano'   => 'it',
		'portuguese' => 'pt',
		'pt'         => 'pt',
		'português'  => 'pt',
		'hindi'      => 'hi',
		'hi'         => 'hi',
		'हिन्दी'     => 'hi',
	];

	/** Localized strings and native hashtags per BCP-47 base language. */
	const LOCALES = [
		'en' => [
			'new_release' => 'New release',
			'listen'      => 'Listen on ArtaQuest',
			'lyrics'      => 'Lyrics:',
			'thread_cue'  => 'Full lyrics in thread',
			'fb_intro'    => 'A new sonic chapter arrives on ArtaQuest.',
			'li_intro'    => 'New music release on ArtaQuest — blending independent artistry with open creative tools.',
			'hashtags'    => [ 'NewMusic', 'IndieMusic', 'MusicRelease' ],
		],
		'fa' => [
			'new_release' => 'انتشار جدید',
			'listen'      => 'در آرتاکوئست بشنوید',
			'lyrics'      => 'متن ترانه:',
			'thread_cue'  => 'متن کامل در ادامه رشته',
			'fb_intro'    => 'اثر تازه‌ای از آرتاکوئست منتشر شد.',
			'li_intro'    => 'انتشار جدید در آرتاکوئست — پیوند هنر مستقل و فناوری خلاق.',
			'hashtags'    => [ 'موسیقی', 'آهنگ_جدید', 'موسیقی_ایرانی', 'آرتاکوئست' ],
		],
		'ar' => [
			'new_release' => 'إصدار جديد',
			'listen'      => 'استمع على ArtaQuest',
			'lyrics'      => 'كلمات الأغنية:',
			'thread_cue'  => 'الكلمات الكاملة في السلسلة',
			'fb_intro'    => 'إصدار موسيقي جديد الآن على ArtaQuest.',
			'li_intro'    => 'إصدار موسيقي جديد على ArtaQuest يجمع بين الإبداع الفني والتقنية.',
			'hashtags'    => [ 'موسيقى', 'أغنية_جديدة', 'فن_عربي' ],
		],
		'ja' => [
			'new_release' => '新曲リリース',
			'listen'      => 'ArtaQuestで聴く',
			'lyrics'      => '歌詞:',
			'thread_cue'  => '全文歌詞はスレッドへ',
			'fb_intro'    => 'ArtaQuestから新たな音楽作品をお届けします。',
			'li_intro'    => 'ArtaQuestの最新音楽リリース — クリエイティブ表現とテクノロジーの融合。',
			'hashtags'    => [ '新曲', '音楽', 'オリジナル曲' ],
		],
		'tr' => [
			'new_release' => 'Yeni çalışma',
			'listen'      => "ArtaQuest'te dinle",
			'lyrics'      => 'Şarkı Sözleri:',
			'thread_cue'  => 'Tam sözler zincirde',
			'fb_intro'    => "ArtaQuest'te yeni bir müzik yolculuğu başlıyor.",
			'li_intro'    => "ArtaQuest'te yeni müzik yayını — bağımsız sanat ve yaratıcı teknolojinin buluşması.",
			'hashtags'    => [ 'Müzik', 'YeniŞarkı', 'TürkçeMüzik' ],
		],
		'de' => [
			'new_release' => 'Neuerscheinung',
			'listen'      => 'Auf ArtaQuest anhören',
			'lyrics'      => 'Songtext:',
			'thread_cue'  => 'Vollständiger Text im Thread',
			'fb_intro'    => 'Ein neues musikalisches Kapitel auf ArtaQuest.',
			'li_intro'    => 'Neuer Musik-Release auf ArtaQuest — unabhängige Kunst trifft kreative Technologie.',
			'hashtags'    => [ 'NeueMusik', 'Musik', 'DeutschMusik' ],
		],
		'es' => [
			'new_release' => 'Nuevo lanzamiento',
			'listen'      => 'Escucha en ArtaQuest',
			'lyrics'      => 'Letra:',
			'thread_cue'  => 'Letra completa en el hilo',
			'fb_intro'    => 'Un nuevo capítulo musical llega a ArtaQuest.',
			'li_intro'    => 'Nuevo lanzamiento musical en ArtaQuest — arte independiente y tecnología creativa.',
			'hashtags'    => [ 'NuevaMúsica', 'Música', 'Lanzamiento' ],
		],
		'fr' => [
			'new_release' => 'Nouvelle sortie',
			'listen'      => 'Écouter sur ArtaQuest',
			'lyrics'      => 'Paroles :',
			'thread_cue'  => 'Paroles complètes dans le fil',
			'fb_intro'    => 'Un nouveau chapitre musical arrive sur ArtaQuest.',
			'li_intro'    => 'Nouvelle sortie musicale sur ArtaQuest — art indépendant et technologie créative.',
			'hashtags'    => [ 'NouvelleMusique', 'Musique', 'SortieMusicale' ],
		],
	];

	// ── UTF-8, Grapheme, and X-Weighted Length Primitives ─────────────────────

	/** UTF-8 codepoint length. */
	public static function utf8_len( $s ) {
		$s = (string) $s;
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $s, 'UTF-8' );
		}
		return strlen( $s );
	}

	/** UTF-8 codepoint slice. */
	public static function clip_utf8( $s, $max ) {
		$s   = (string) $s;
		$max = max( 0, (int) $max );
		if ( $max === 0 || $s === '' ) {
			return '';
		}
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $s, 0, $max, 'UTF-8' );
		}
		return substr( $s, 0, $max );
	}

	/** Extended grapheme cluster count (Bluesky's 300-grapheme rule). */
	public static function grapheme_len( $s ) {
		$s = (string) $s;
		if ( $s === '' ) {
			return 0;
		}
		if ( function_exists( 'grapheme_strlen' ) ) {
			$n = grapheme_strlen( $s );
			if ( is_int( $n ) && $n >= 0 ) {
				return $n;
			}
		}
		$count = @preg_match_all( '/\X/u', $s );
		if ( is_int( $count ) && $count >= 0 ) {
			return $count;
		}
		return self::utf8_len( $s );
	}

	/** Clip a string to at most `$max` extended grapheme clusters. */
	public static function clip_graphemes( $s, $max ) {
		$s   = (string) $s;
		$max = max( 0, (int) $max );
		if ( $max === 0 || $s === '' ) {
			return '';
		}
		if ( self::grapheme_len( $s ) <= $max ) {
			return $s;
		}
		if ( function_exists( 'grapheme_substr' ) ) {
			$out = grapheme_substr( $s, 0, $max );
			if ( is_string( $out ) ) {
				return $out;
			}
		}
		$clusters = @preg_split( '/(?=\X)/u', $s, -1, PREG_SPLIT_NO_EMPTY );
		if ( is_array( $clusters ) ) {
			return implode( '', array_slice( $clusters, 0, $max ) );
		}
		return self::clip_utf8( $s, $max );
	}

	/**
	 * Weight of a single Unicode code point under X's v3 weighted-length rules:
	 *   - ASCII, Latin, Arabic/Persian, Cyrillic, Greek, Hebrew, etc. (<= U+10FF) and
	 *     common punctuation ranges => 1
	 *   - CJK, Hangul, Kana, Emoji, fullwidth forms, and other high code points => 2
	 */
	public static function x_codepoint_weight( $cp ) {
		$cp = (int) $cp;
		if ( $cp <= 0x10FF ) {
			return 1;
		}
		if (
			( $cp >= 0x2000 && $cp <= 0x200D )
			|| ( $cp >= 0x2010 && $cp <= 0x201F )
			|| ( $cp >= 0x2032 && $cp <= 0x2037 )
		) {
			return 1;
		}
		return 2;
	}

	/**
	 * Compute X (Twitter) weighted character length:
	 *   - Every http(s):// URL counts as exactly 23 weighted chars.
	 *   - Every non-URL code point uses `x_codepoint_weight()` (CJK/Emoji = 2, Latin/Persian/Arabic = 1).
	 */
	public static function x_weighted_len( $s ) {
		$s = (string) $s;
		if ( $s === '' ) {
			return 0;
		}
		$total  = 0;
		$offset = 0;
		$len    = strlen( $s );
		if ( preg_match_all( '#https?://[^\s<>"\'\)\]]+#iu', $s, $matches, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches[0] as $m ) {
				$raw_url = (string) $m[0];
				$pos     = (int) $m[1];
				$url     = rtrim( $raw_url, '.,;:!?)' );
				if ( $pos > $offset ) {
					$total += self::x_plain_weight( substr( $s, $offset, $pos - $offset ) );
				}
				$total += self::X_URL_WEIGHT;
				$trail  = substr( $raw_url, strlen( $url ) );
				if ( $trail !== '' ) {
					$total += self::x_plain_weight( $trail );
				}
				$offset = $pos + strlen( $raw_url );
			}
		}
		if ( $offset < $len ) {
			$total += self::x_plain_weight( substr( $s, $offset ) );
		}
		return $total;
	}

	/** Weighted length of plain text (no URL replacement). */
	private static function x_plain_weight( $s ) {
		if ( $s === '' ) {
			return 0;
		}
		$chars = @preg_split( '//u', $s, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			return strlen( $s );
		}
		$w = 0;
		foreach ( $chars as $ch ) {
			$w += self::x_codepoint_weight( self::utf8_ord( $ch ) );
		}
		return $w;
	}

	/** Decode Unicode code point of a single UTF-8 character. */
	private static function utf8_ord( $ch ) {
		if ( function_exists( 'mb_ord' ) ) {
			$v = mb_ord( $ch, 'UTF-8' );
			if ( is_int( $v ) ) {
				return $v;
			}
		}
		$b0 = ord( $ch[0] );
		if ( $b0 < 0x80 ) {
			return $b0;
		}
		if ( ( $b0 & 0xE0 ) === 0xC0 && isset( $ch[1] ) ) {
			return ( ( $b0 & 0x1F ) << 6 ) | ( ord( $ch[1] ) & 0x3F );
		}
		if ( ( $b0 & 0xF0 ) === 0xE0 && isset( $ch[2] ) ) {
			return ( ( $b0 & 0x0F ) << 12 ) | ( ( ord( $ch[1] ) & 0x3F ) << 6 ) | ( ord( $ch[2] ) & 0x3F );
		}
		if ( ( $b0 & 0xF8 ) === 0xF0 && isset( $ch[3] ) ) {
			return ( ( $b0 & 0x07 ) << 18 ) | ( ( ord( $ch[1] ) & 0x3F ) << 12 ) | ( ( ord( $ch[2] ) & 0x3F ) << 6 ) | ( ord( $ch[3] ) & 0x3F );
		}
		return $b0;
	}

	/** Clip a string to at most `$max` X-weighted chars without breaking URLs or UTF-8 code points. */
	public static function clip_x_weighted( $s, $max = self::X_WEIGHTED_MAX ) {
		$s   = (string) $s;
		$max = max( 0, (int) $max );
		if ( $max === 0 || $s === '' ) {
			return '';
		}
		if ( self::x_weighted_len( $s ) <= $max ) {
			return $s;
		}
		// Tokenize into URL tokens and individual UTF-8 chars.
		$tokens = [];
		$offset = 0;
		$len    = strlen( $s );
		if ( preg_match_all( '#https?://[^\s<>"\'\)\]]+#iu', $s, $matches, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches[0] as $m ) {
				$raw_url = (string) $m[0];
				$pos     = (int) $m[1];
				$url     = rtrim( $raw_url, '.,;:!?)' );
				if ( $pos > $offset ) {
					$chars = @preg_split( '//u', substr( $s, $offset, $pos - $offset ), -1, PREG_SPLIT_NO_EMPTY ) ?: [];
					foreach ( $chars as $ch ) {
						$tokens[] = [ $ch, self::x_codepoint_weight( self::utf8_ord( $ch ) ) ];
					}
				}
				$tokens[] = [ $url, self::X_URL_WEIGHT ];
				$trail    = substr( $raw_url, strlen( $url ) );
				if ( $trail !== '' ) {
					$tchars = @preg_split( '//u', $trail, -1, PREG_SPLIT_NO_EMPTY ) ?: [];
					foreach ( $tchars as $ch ) {
						$tokens[] = [ $ch, self::x_codepoint_weight( self::utf8_ord( $ch ) ) ];
					}
				}
				$offset = $pos + strlen( $raw_url );
			}
		}
		if ( $offset < $len ) {
			$chars = @preg_split( '//u', substr( $s, $offset ), -1, PREG_SPLIT_NO_EMPTY ) ?: [];
			foreach ( $chars as $ch ) {
				$tokens[] = [ $ch, self::x_codepoint_weight( self::utf8_ord( $ch ) ) ];
			}
		}
		$out = '';
		$w   = 0;
		foreach ( $tokens as [ $tok, $tw ] ) {
			if ( $w + $tw > $max ) {
				break;
			}
			$out .= $tok;
			$w   += $tw;
		}
		return rtrim( $out );
	}

	// ── Language, Tags, Hashtags & Override Normalization ─────────────────────

	/** Map release language name or code to BCP-47 tag (default 'en'). */
	public static function language_to_bcp47( $language ) {
		$raw = trim( (string) $language );
		if ( $raw === '' ) {
			return 'en';
		}
		$low = function_exists( 'mb_strtolower' ) ? mb_strtolower( $raw, 'UTF-8' ) : strtolower( $raw );
		if ( isset( self::LANGUAGE_CODES[ $low ] ) ) {
			return self::LANGUAGE_CODES[ $low ];
		}
		if ( preg_match( '/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/i', $raw ) ) {
			return strtolower( $raw );
		}
		// Match leading word (e.g. "Persian (Farsi)" -> "persian").
		$first = preg_split( '/[\s(\/,_-]+/u', $low );
		if ( is_array( $first ) && isset( $first[0] ) && isset( self::LANGUAGE_CODES[ $first[0] ] ) ) {
			return self::LANGUAGE_CODES[ $first[0] ];
		}
		return 'en';
	}

	/** Base 2-letter locale key for `LOCALES`. */
	private static function locale_for( $language ) {
		$code = self::language_to_bcp47( $language );
		$base = explode( '-', $code )[0];
		return self::LOCALES[ $base ] ?? self::LOCALES['en'];
	}

	/**
	 * Normalize optional tags input (array of strings or comma/newline-separated string)
	 * into a deduplicated list of clean keyword strings.
	 *
	 * @param mixed $raw
	 * @return string[]
	 */
	public static function normalize_tags( $raw ) {
		$items = [];
		if ( is_array( $raw ) ) {
			$items = $raw;
		} elseif ( is_string( $raw ) && trim( $raw ) !== '' ) {
			$trimmed = trim( $raw );
			if ( $trimmed[0] === '[' ) {
				$dec = json_decode( $trimmed, true );
				if ( is_array( $dec ) ) {
					$items = $dec;
				}
			}
			if ( empty( $items ) ) {
				$items = preg_split( '/[,;\r\n]+/u', $trimmed ) ?: [];
			}
		}
		$out  = [];
		$seen = [];
		foreach ( $items as $it ) {
			if ( ! is_scalar( $it ) ) {
				continue;
			}
			$t = trim( preg_replace( '/\s+/u', ' ', str_replace( [ '<', '>', '"' ], '', ltrim( trim( (string) $it ), '#' ) ) ) );
			if ( $t === '' ) {
				continue;
			}
			$t   = self::clip_utf8( $t, 60 );
			$key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $t, 'UTF-8' ) : strtolower( $t );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = $t;
			if ( count( $out ) >= 40 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Normalize optional per-platform template overrides (associative array or JSON string).
	 *
	 * @param mixed $raw
	 * @return array<string,array<string,mixed>>
	 */
	public static function normalize_platform_overrides( $raw ) {
		if ( is_string( $raw ) ) {
			$trimmed = trim( $raw );
			if ( $trimmed === '' ) {
				return [];
			}
			$dec = json_decode( $trimmed, true );
			$raw = is_array( $dec ) ? $dec : [];
		}
		if ( ! is_array( $raw ) ) {
			return [];
		}
		$out = [];
		foreach ( $raw as $pf => $val ) {
			$key = strtolower( trim( (string) $pf ) );
			if ( ! in_array( $key, self::PLATFORMS, true ) ) {
				continue;
			}
			if ( is_string( $val ) ) {
				$txt = self::clean_multiline( $val, self::MAX_CAPTION_STORE );
				if ( $txt !== '' ) {
					$out[ $key ] = [ 'caption' => $txt ];
				}
				continue;
			}
			if ( ! is_array( $val ) ) {
				continue;
			}
			$entry = [];
			if ( isset( $val['title'] ) && is_scalar( $val['title'] ) ) {
				$t = self::clean_inline( (string) $val['title'], 255 );
				if ( $t !== '' ) {
					$entry['title'] = $t;
				}
			}
			foreach ( [ 'caption', 'description', 'text' ] as $ck ) {
				if ( isset( $val[ $ck ] ) && is_scalar( $val[ $ck ] ) ) {
					$c = self::clean_multiline( (string) $val[ $ck ], self::MAX_CAPTION_STORE );
					if ( $c !== '' ) {
						$entry['caption'] = $c;
						break;
					}
				}
			}
			if ( isset( $val['hook'] ) && is_scalar( $val['hook'] ) ) {
				$h = self::clean_inline( (string) $val['hook'], 300 );
				if ( $h !== '' ) {
					$entry['hook'] = $h;
				}
			}
			if ( isset( $val['tags'] ) ) {
				$tg = self::normalize_tags( $val['tags'] );
				if ( ! empty( $tg ) ) {
					$entry['tags'] = $tg;
				}
			}
			if ( isset( $val['hashtags'] ) ) {
				$ht = self::normalize_hashtags( $val['hashtags'] );
				if ( ! empty( $ht ) ) {
					$entry['hashtags'] = $ht;
				}
			}
			if ( ! empty( $entry ) ) {
				$out[ $key ] = $entry;
			}
		}
		return $out;
	}

	/** Convert raw hashtag list/string into deduplicated `#Tag` tokens. */
	public static function normalize_hashtags( $raw ) {
		$items = [];
		if ( is_array( $raw ) ) {
			$items = $raw;
		} elseif ( is_string( $raw ) && trim( $raw ) !== '' ) {
			$items = preg_split( '/[\s,;\r\n]+/u', trim( $raw ) ) ?: [];
		}
		$out  = [];
		$seen = [];
		foreach ( $items as $it ) {
			if ( ! is_scalar( $it ) ) {
				continue;
			}
			$tag = self::to_hashtag( (string) $it );
			if ( $tag === '' ) {
				continue;
			}
			$k = function_exists( 'mb_strtolower' ) ? mb_strtolower( $tag, 'UTF-8' ) : strtolower( $tag );
			if ( isset( $seen[ $k ] ) ) {
				continue;
			}
			$seen[ $k ] = true;
			$out[]      = $tag;
		}
		return $out;
	}

	/** Convert a phrase into a valid Unicode `#Hashtag` token. */
	public static function to_hashtag( $phrase ) {
		$s = ltrim( trim( (string) $phrase ), '#' );
		if ( $s === '' ) {
			return '';
		}
		// Keep Unicode letters, digits, marks, and underscores; drop spaces/punctuation.
		$clean = preg_replace( '/[^\p{L}\p{N}\p{M}_]+/u', '', $s );
		if ( ! is_string( $clean ) || $clean === '' ) {
			return '';
		}
		$clean = self::clip_utf8( $clean, 40 );
		return '#' . $clean;
	}

	/**
	 * Build YouTube `tags` array strictly within YouTube's 500-char total limit.
	 * YouTube counts each tag's length + 2 quotes if it contains a space + 1 comma between tags.
	 *
	 * @return string[]
	 */
	public static function build_youtube_tags( array $ctx, array $override_tags = [] ) {
		$cands = array_merge(
			$override_tags,
			self::normalize_tags( $ctx['tags'] ?? [] ),
			self::default_keywords( $ctx )
		);
		$out   = [];
		$seen  = [];
		$total = 0;
		foreach ( $cands as $raw ) {
			$t = trim( preg_replace( '/\s+/u', ' ', str_replace( [ '<', '>', '"' ], '', (string) $raw ) ) );
			if ( $t === '' ) {
				continue;
			}
			$k = function_exists( 'mb_strtolower' ) ? mb_strtolower( $t, 'UTF-8' ) : strtolower( $t );
			if ( isset( $seen[ $k ] ) ) {
				continue;
			}
			$cost = self::utf8_len( $t ) + ( strpos( $t, ' ' ) !== false ? 2 : 0 );
			$sep  = empty( $out ) ? 0 : 1;
			if ( $total + $sep + $cost > self::YT_TAGS_MAX_CHARS ) {
				continue;
			}
			$seen[ $k ] = true;
			$out[]      = $t;
			$total     += $sep + $cost;
		}
		return $out;
	}

	/** Compute YouTube's exact serialized character count for a tags array. */
	public static function youtube_tags_total_chars( array $tags ) {
		$total = 0;
		foreach ( $tags as $idx => $t ) {
			$t      = (string) $t;
			$total += ( $idx > 0 ? 1 : 0 ) + self::utf8_len( $t ) + ( strpos( $t, ' ' ) !== false ? 2 : 0 );
		}
		return $total;
	}

	/** Build SoundCloud space-separated `tag_list` with multi-word tags quoted. */
	public static function build_soundcloud_tag_list( array $ctx, array $override_tags = [] ) {
		$cands = array_merge(
			$override_tags,
			self::normalize_tags( $ctx['tags'] ?? [] ),
			self::default_keywords( $ctx )
		);
		$parts = [];
		$seen  = [];
		$len   = 0;
		foreach ( $cands as $raw ) {
			$t = trim( preg_replace( '/\s+/u', ' ', str_replace( '"', '', (string) $raw ) ) );
			if ( $t === '' ) {
				continue;
			}
			$k = function_exists( 'mb_strtolower' ) ? mb_strtolower( $t, 'UTF-8' ) : strtolower( $t );
			if ( isset( $seen[ $k ] ) ) {
				continue;
			}
			$token = strpos( $t, ' ' ) !== false ? '"' . $t . '"' : $t;
			$add   = ( empty( $parts ) ? 0 : 1 ) + self::utf8_len( $token );
			if ( $len + $add > self::SOUNDCLOUD_TAG_MAX ) {
				break;
			}
			$seen[ $k ] = true;
			$parts[]    = $token;
			$len       += $add;
		}
		return implode( ' ', $parts );
	}

	/** Default localized + English keywords derived from release metadata. */
	private static function default_keywords( array $ctx ) {
		$title  = self::clean_inline( (string) ( $ctx['title'] ?? '' ), 80 );
		$artist = self::clean_inline( (string) ( $ctx['artist_name'] ?? '' ), 60 );
		$genre  = self::clean_inline( (string) ( $ctx['genre'] ?? '' ), 50 );
		$lang   = self::clean_inline( (string) ( $ctx['language'] ?? '' ), 40 );
		$lore   = self::clean_inline( (string) ( $ctx['lore'] ?? $ctx['sources'] ?? '' ), 120 );
		$loc    = self::locale_for( $lang );

		$kw = [];
		if ( $title !== '' ) {
			$kw[] = $title;
		}
		if ( $artist !== '' ) {
			$kw[] = $artist;
		}
		if ( $genre !== '' ) {
			$kw[] = $genre;
		}
		if ( $lang !== '' && strtolower( $lang ) !== 'english' ) {
			$kw[] = $lang . ' Music';
		}
		if ( $lore !== '' ) {
			foreach ( preg_split( '/[,;•|\/]+/u', $lore ) ?: [] as $lp ) {
				$lp = trim( $lp );
				if ( $lp !== '' && self::utf8_len( $lp ) <= 40 ) {
					$kw[] = $lp;
				}
			}
		}
		foreach ( $loc['hashtags'] as $lh ) {
			$kw[] = $lh;
		}
		$kw[] = 'ArtaQuest';
		$kw[] = 'ArtaSong';
		$kw[] = 'New Music';
		$kw[] = 'Lyric Video';
		$kw[] = 'Mythology';
		return $kw;
	}

	/** Build platform-sized hashtag array. */
	public static function build_hashtags( $platform, array $ctx, array $override_hashtags = [] ) {
		$loc   = self::locale_for( (string) ( $ctx['language'] ?? 'English' ) );
		$genre = self::clean_inline( (string) ( $ctx['genre'] ?? '' ), 50 );
		$lang  = self::clean_inline( (string) ( $ctx['language'] ?? '' ), 40 );
		$tags  = self::normalize_tags( $ctx['tags'] ?? [] );

		$limits = [
			'youtube'    => [ 3, 5 ],
			'shorts'     => [ 3, 5 ],
			'instagram'  => [ 8, 10 ],
			'tiktok'     => [ 4, 6 ],
			'facebook'   => [ 3, 5 ],
			'linkedin'   => [ 3, 5 ],
			'bsky'       => [ 3, 5 ],
			'x'          => [ 3, 5 ],
			'threads'    => [ 1, 3 ],
			'soundcloud' => [ 0, 0 ],
		];
		[ $min_n, $max_n ] = $limits[ $platform ] ?? [ 3, 5 ];
		if ( $max_n === 0 ) {
			return [];
		}

		$pool = [];
		if ( $platform === 'shorts' ) {
			$pool[] = '#Shorts';
		}
		foreach ( $override_hashtags as $oh ) {
			$pool[] = $oh;
		}
		if ( $platform === 'linkedin' ) {
			$pool[] = '#ArtaQuest';
			$pool[] = '#MusicTech';
			$pool[] = '#CreativeTech';
			$pool[] = '#NewMusic';
			if ( $genre !== '' ) {
				$pool[] = $genre;
			}
		} else {
			$pool[] = '#ArtaQuest';
			if ( $genre !== '' ) {
				$pool[] = $genre;
			}
			foreach ( $loc['hashtags'] as $lh ) {
				$pool[] = $lh;
			}
			foreach ( $tags as $t ) {
				$pool[] = $t;
			}
			if ( $lang !== '' && strtolower( $lang ) !== 'english' ) {
				$pool[] = $lang . 'Music';
			}
			$pool[] = '#ArtaSong';
			$pool[] = '#NewMusic';
			$pool[] = '#Lyrics';
			$pool[] = '#Mythology';
			$pool[] = '#IndieMusic';
			$pool[] = '#MusicVideo';
		}

		$norm = self::normalize_hashtags( $pool );
		return array_slice( $norm, 0, $max_n );
	}

	// ── Lyrics Extraction & Thread Splitting ──────────────────────────────────

	/**
	 * Extract normalized full lyrics from `$ctx` (`lyrics` field preferred; falls back to
	 * multi-line `caption` body if `lyrics` is omitted).
	 */
	public static function extract_lyrics( array $ctx ) {
		$explicit = self::clean_multiline( (string) ( $ctx['lyrics'] ?? '' ), self::MAX_LYRICS_STORE );
		if ( $explicit !== '' ) {
			return $explicit;
		}
		$caption = self::clean_multiline( (string) ( $ctx['caption'] ?? '' ), self::MAX_CAPTION_STORE );
		if ( $caption === '' ) {
			return '';
		}
		// Check for explicit Lyrics heading inside caption.
		if ( preg_match( '/(?:^|\n)(?:lyrics|متن ترانه|كلمات الأغنية|歌詞|şarkı sözleri|songtext|letra|paroles)\s*[:：]?\s*\n+(.+)$/isu', $caption, $m ) ) {
			return trim( (string) $m[1] );
		}
		// If caption has >= 3 lines, treat the multi-line text (minus any trailing URL/hashtag-only line) as lyrics.
		if ( substr_count( $caption, "\n" ) >= 2 ) {
			return $caption;
		}
		return '';
	}

	/**
	 * Split full lyrics into numbered reply posts `(1/N)\n...` strictly respecting either
	 * Bluesky's 300-grapheme limit or X's 280-weighted-char limit with ZERO lyric loss.
	 *
	 * @param string $lyrics   Full lyrics text.
	 * @param string $platform 'bsky' or 'x'.
	 * @return string[]
	 */
	public static function split_lyrics_thread( $lyrics, $platform ) {
		$lyrics = self::clean_multiline( (string) $lyrics, self::MAX_LYRICS_STORE );
		if ( $lyrics === '' ) {
			return [];
		}
		$is_x   = ( $platform === 'x' );
		$limit  = $is_x ? self::X_WEIGHTED_MAX : self::BSKY_GRAPHEME_MAX;
		$len_fn = $is_x
			? static fn( $s ) => self::x_weighted_len( $s )
			: static fn( $s ) => self::grapheme_len( $s );

		// Two-pass numbering: reserve header width for `(99/99)\n` (8 chars); widen if >=100 chunks.
		$reserve = 8;
		for ( $pass = 0; $pass < 2; $pass++ ) {
			$budget = max( 20, $limit - $reserve );
			$bodies = self::chunk_lyrics_bodies( $lyrics, $budget, $len_fn, $is_x );
			$total  = count( $bodies );
			if ( $total === 0 ) {
				return [];
			}
			$max_hdr = '(' . $total . '/' . $total . ")\n";
			$hdr_len = $len_fn( $max_hdr );
			if ( $hdr_len <= $reserve ) {
				$posts = [];
				foreach ( $bodies as $idx => $body ) {
					$posts[] = '(' . ( $idx + 1 ) . '/' . $total . ")\n" . $body;
				}
				return $posts;
			}
			$reserve = $hdr_len;
		}

		// Final guaranteed fallback with exact reserve.
		$budget = max( 20, $limit - $reserve );
		$bodies = self::chunk_lyrics_bodies( $lyrics, $budget, $len_fn, $is_x );
		$total  = count( $bodies );
		$posts  = [];
		foreach ( $bodies as $idx => $body ) {
			$posts[] = '(' . ( $idx + 1 ) . '/' . $total . ")\n" . $body;
		}
		return $posts;
	}

	/**
	 * Pack lyrics lines into chunks each fitting strictly within `$budget` under `$len_fn`,
	 * preserving 100% of every line/word/character without dropping anything.
	 *
	 * @return string[]
	 */
	private static function chunk_lyrics_bodies( $lyrics, $budget, callable $len_fn, $is_x ) {
		$lines  = explode( "\n", $lyrics );
		$chunks = [];
		$cur    = '';

		foreach ( $lines as $line ) {
			// If a single line exceeds budget, flush current chunk and split the line cleanly.
			if ( $len_fn( $line ) > $budget ) {
				if ( $cur !== '' ) {
					$chunks[] = $cur;
					$cur      = '';
				}
				foreach ( self::split_oversized_line( $line, $budget, $len_fn, $is_x ) as $piece ) {
					if ( $piece !== '' ) {
						$chunks[] = $piece;
					}
				}
				continue;
			}

			if ( $cur === '' ) {
				if ( $line === '' ) {
					continue; // Don't start a chunk with a leading blank line.
				}
				$cur = $line;
				continue;
			}

			$cand = $cur . "\n" . $line;
			if ( $len_fn( $cand ) <= $budget ) {
				$cur = $cand;
			} else {
				$chunks[] = rtrim( $cur, "\n" );
				$cur      = $line === '' ? '' : $line;
			}
		}

		if ( trim( $cur ) !== '' ) {
			$chunks[] = rtrim( $cur, "\n" );
		}

		return $chunks;
	}

	/** Split a single line exceeding `$budget` on spaces first, then grapheme/codepoint boundaries. */
	private static function split_oversized_line( $line, $budget, callable $len_fn, $is_x ) {
		$pieces = [];
		$words  = preg_split( '/(\s+)/u', $line, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $words ) || count( $words ) <= 1 ) {
			return self::split_by_units( $line, $budget, $len_fn, $is_x );
		}
		$cur = '';
		foreach ( $words as $tok ) {
			if ( $cur === '' && trim( $tok ) === '' ) {
				continue;
			}
			if ( $len_fn( $tok ) > $budget ) {
				if ( trim( $cur ) !== '' ) {
					$pieces[] = rtrim( $cur );
					$cur      = '';
				}
				foreach ( self::split_by_units( $tok, $budget, $len_fn, $is_x ) as $u ) {
					if ( $u !== '' ) {
						$pieces[] = $u;
					}
				}
				continue;
			}
			$cand = $cur . $tok;
			if ( $len_fn( $cand ) <= $budget ) {
				$cur = $cand;
			} else {
				if ( trim( $cur ) !== '' ) {
					$pieces[] = rtrim( $cur );
				}
				$cur = trim( $tok ) === '' ? '' : $tok;
			}
		}
		if ( trim( $cur ) !== '' ) {
			$pieces[] = rtrim( $cur );
		}
		return $pieces;
	}

	/** Split an unspaced string (e.g. long CJK line) by grapheme/UTF-8 units within `$budget`. */
	private static function split_by_units( $str, $budget, callable $len_fn, $is_x ) {
		$units = $is_x
			? ( @preg_split( '//u', $str, -1, PREG_SPLIT_NO_EMPTY ) ?: str_split( $str ) )
			: ( @preg_split( '/(?=\X)/u', $str, -1, PREG_SPLIT_NO_EMPTY ) ?: str_split( $str ) );
		$out   = [];
		$cur   = '';
		foreach ( $units as $u ) {
			if ( $cur !== '' && $len_fn( $cur . $u ) > $budget ) {
				$out[] = $cur;
				$cur   = $u;
			} else {
				$cur .= $u;
			}
		}
		if ( $cur !== '' ) {
			$out[] = $cur;
		}
		return $out;
	}

	// ── Bluesky Rich-Text Facets (UTF-8 byte offsets for URLs & hashtags) ────

	/**
	 * Build AT Protocol `app.bsky.richtext.facet` entries for http(s) URLs and #hashtags
	 * using exact UTF-8 byte offsets.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function bsky_facets( $text ) {
		$text   = (string) $text;
		$facets = [];
		if ( $text === '' ) {
			return $facets;
		}
		if ( preg_match_all( '#https?://[^\s<>"\'\)\]]+#iu', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[0] as $hit ) {
				$url   = rtrim( (string) $hit[0], '.,;:!?)' );
				$start = (int) $hit[1];
				$end   = $start + strlen( $url );
				if ( $end > $start ) {
					$facets[] = [
						'index'    => [ 'byteStart' => $start, 'byteEnd' => $end ],
						'features' => [ [ '$type' => 'app.bsky.richtext.facet#link', 'uri' => $url ] ],
					];
				}
			}
		}
		if ( preg_match_all( '/(?<![\p{L}\p{N}_])#([\p{L}\p{N}\p{M}_]{1,64})/u', $text, $hm, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $hm[0] as $idx => $hit ) {
				$full  = (string) $hit[0];
				$start = (int) $hit[1];
				$end   = $start + strlen( $full );
				$tag   = (string) ( $hm[1][ $idx ][0] ?? '' );
				if ( $tag !== '' && $end > $start ) {
					$facets[] = [
						'index'    => [ 'byteStart' => $start, 'byteEnd' => $end ],
						'features' => [ [ '$type' => 'app.bsky.richtext.facet#tag', 'tag' => $tag ] ],
					];
				}
			}
		}
		return $facets;
	}

	// ── Main Per-Platform Copy Builder ────────────────────────────────────────

	/**
	 * Determine whether a `$media` payload carries release metadata that should trigger
	 * automatic per-platform copy optimization.
	 */
	public static function should_optimize( array $media ) {
		if ( ! empty( $media['optimize_copy'] ) ) {
			return true;
		}
		foreach ( [ 'lyrics', 'tags', 'language', 'genre', 'lore', 'sources', 'bpm', 'musical_key', 'platform_overrides' ] as $k ) {
			if ( isset( $media[ $k ] ) && $media[ $k ] !== '' && $media[ $k ] !== [] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Single caption builder for every auto-publish platform.
	 * Music releases with lyrics/tags/language keep the existing ReleaseCopy formatters.
	 * Other public content gets a language-aware title + excerpt + link fitted to the platform limit.
	 *
	 * @return array{title:string,text:string,thread:string[],tags:string[],tag_list:string,genre:string,category_id:string,default_language:string,hashtags:string[]}
	 */
	public static function build_share_caption( $platform, array $ctx, $author_tag = '' ) {
		$pf       = strtolower( trim( (string) $platform ) );
		$optimize = self::should_optimize( $ctx );
		$lang     = self::pick_caption_language( $ctx );
		if ( $lang !== '' ) {
			$ctx['language'] = $lang;
			$localized       = self::localized_caption_text( $ctx, $lang );
			if ( $localized !== '' ) {
				$ctx['caption'] = $localized;
			}
			$localized_title = self::localized_title_text( $ctx, $lang );
			if ( $localized_title !== '' ) {
				$ctx['title'] = $localized_title;
			}
		}
		if ( $optimize && in_array( $pf, self::PLATFORMS, true ) ) {
			return self::build_platform_copy( $pf, $ctx, $author_tag );
		}

		$title   = self::clean_inline( (string) ( $ctx['title'] ?? '' ), 255 );
		$caption = self::clean_multiline( (string) ( $ctx['caption'] ?? $ctx['summary'] ?? $ctx['abstract'] ?? '' ), self::MAX_CAPTION_STORE );
		$url     = self::resolve_link( $ctx );
		$loc     = self::locale_for( $lang !== '' ? $lang : 'en' );
		$kind    = strtolower( trim( (string) ( $ctx['kind'] ?? '' ) ) );
		$cta     = self::share_cta( $kind, $loc );
		$hook    = $title !== '' ? $title : $cta;
		if ( $caption !== '' && $caption !== $title ) {
			$hook .= "\n\n" . $caption;
		}
		$parts = array_filter( [ $hook, $url !== '' ? $cta . ': ' . $url : '', '#ArtaQuest' ], static fn( $s ) => $s !== '' );
		$text  = implode( "\n\n", $parts );

		$out_title = $title;
		if ( $pf === 'shorts' ) {
			if ( stripos( $out_title, '#shorts' ) === false ) {
				$out_title = self::yt_sanitize( $out_title !== '' ? $out_title : 'ArtaQuest', 92 ) . ' #Shorts';
			} else {
				$out_title = self::yt_sanitize( $out_title, self::YT_TITLE_MAX );
			}
		} elseif ( $pf === 'youtube' ) {
			$out_title = self::yt_sanitize( $out_title !== '' ? $out_title : 'ArtaQuest', self::YT_TITLE_MAX );
		}

		if ( $pf === 'x' || $pf === 'bsky' || $pf === 'threads' ) {
			$text = self::build_short_root_post( $pf, $title !== '' ? $title : $cta, '', $url, [ '#ArtaQuest' ], false, $loc, $author_tag, $caption !== '' && $caption !== $title ? $caption : '' );
		} else {
			$text = self::append_author_tag_utf8( $text, $author_tag, self::platform_max_chars( $pf ) );
			if ( $pf === 'youtube' || $pf === 'shorts' ) {
				$text = self::yt_sanitize( $text, self::YT_DESC_MAX );
			}
		}

		return [
			'title'            => $out_title !== '' ? $out_title : 'ArtaQuest',
			'text'             => $text,
			'thread'           => [],
			'tags'             => [],
			'tag_list'         => '',
			'genre'            => '',
			'category_id'      => '22',
			'default_language' => self::language_to_bcp47( $lang !== '' ? $lang : 'en' ),
			'hashtags'         => [ '#ArtaQuest' ],
		];
	}

	/** Prefer fa/en/tr (or any carried language) from captions_i18n / titles_i18n / language / lang. */
	public static function pick_caption_language( array $ctx ) {
		foreach ( [ 'caption_language', 'language', 'lang' ] as $k ) {
			$raw = strtolower( trim( (string) ( $ctx[ $k ] ?? '' ) ) );
			if ( $raw !== '' ) {
				return self::language_to_bcp47( $raw );
			}
		}
		return '';
	}

	private static function localized_caption_text( array $ctx, $lang ) {
		$map = $ctx['captions_i18n'] ?? $ctx['captions'] ?? [];
		if ( ! is_array( $map ) ) {
			return '';
		}
		$base = explode( '-', strtolower( (string) $lang ) )[0];
		foreach ( [ $lang, $base, 'en', 'fa', 'tr' ] as $k ) {
			if ( isset( $map[ $k ] ) && trim( (string) $map[ $k ] ) !== '' ) {
				return trim( (string) $map[ $k ] );
			}
		}
		return '';
	}

	private static function localized_title_text( array $ctx, $lang ) {
		$map = $ctx['titles_i18n'] ?? [];
		if ( ! is_array( $map ) ) {
			return '';
		}
		$base = explode( '-', strtolower( (string) $lang ) )[0];
		foreach ( [ $lang, $base ] as $k ) {
			if ( isset( $map[ $k ] ) && trim( (string) $map[ $k ] ) !== '' ) {
				return trim( (string) $map[ $k ] );
			}
		}
		return '';
	}

	private static function share_cta( $kind, array $loc ) {
		if ( in_array( $kind, [ 'track', 'lyric_video' ], true ) ) {
			return (string) ( $loc['listen'] ?? 'Listen on ArtaQuest' );
		}
		if ( in_array( $kind, [ 'film', 'animation' ], true ) ) {
			return 'Watch on ArtaQuest';
		}
		return 'Read on ArtaQuest';
	}

	/** Threads length: emoji and other non-BMP characters count as UTF-8 bytes. */
	public static function threads_len( $s ) {
		$s = (string) $s;
		if ( $s === '' ) {
			return 0;
		}
		$chars = preg_split( '//u', $s, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			return strlen( $s );
		}
		$n = 0;
		foreach ( $chars as $ch ) {
			$n += strlen( $ch ) > 1 ? strlen( $ch ) : 1;
		}
		return $n;
	}

	public static function clip_threads( $s, $max ) {
		$s   = (string) $s;
		$max = max( 0, (int) $max );
		if ( $max === 0 || $s === '' ) {
			return '';
		}
		if ( self::threads_len( $s ) <= $max ) {
			return $s;
		}
		$chars = preg_split( '//u', $s, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			return self::clip_utf8( $s, $max );
		}
		$out = '';
		$n   = 0;
		foreach ( $chars as $ch ) {
			$cost = strlen( $ch ) > 1 ? strlen( $ch ) : 1;
			if ( $n + $cost > $max ) {
				break;
			}
			$out .= $ch;
			$n   += $cost;
		}
		return $out;
	}

	/**
	 * Build optimized per-platform title, description/caption/root post, optional reply thread,
	 * tags, hashtags, genre, and language metadata.
	 *
	 * @param string $platform   One of self::PLATFORMS.
	 * @param array  $ctx        Release context (title, artist_name, language, genre, caption,
	 *                           lyrics, lore, sources, bpm, musical_key, url, tags, platform_overrides).
	 * @param string $author_tag Optional '@handle' tag to include safely within limits.
	 * @return array{
	 *   title:string,
	 *   text:string,
	 *   thread:string[],
	 *   tags:string[],
	 *   tag_list:string,
	 *   genre:string,
	 *   category_id:string,
	 *   default_language:string,
	 *   hashtags:string[]
	 * }
	 */
	public static function build_platform_copy( $platform, array $ctx, $author_tag = '' ) {
		$pf         = strtolower( trim( (string) $platform ) );
		$author_tag = trim( (string) $author_tag );
		$overrides  = self::normalize_platform_overrides( $ctx['platform_overrides'] ?? [] );
		$ov         = $overrides[ $pf ] ?? [];

		$base_title = self::clean_inline( (string) ( $ctx['title'] ?? '' ), 255 );
		$artist     = self::clean_inline( (string) ( $ctx['artist_name'] ?? '' ), 160 );
		$language   = self::clean_inline( (string) ( $ctx['language'] ?? 'English' ), 64 ) ?: 'English';
		$lang_code  = self::language_to_bcp47( $language );
		$loc        = self::locale_for( $language );
		$genre      = self::clean_inline( (string) ( $ctx['genre'] ?? 'Electronic' ), 64 ) ?: 'Electronic';
		$lore       = self::clean_multiline( (string) ( $ctx['lore'] ?? $ctx['sources'] ?? '' ), 1000 );
		$bpm        = self::clean_inline( (string) ( $ctx['bpm'] ?? '' ), 32 );
		$mkey       = self::clean_inline( (string) ( $ctx['musical_key'] ?? $ctx['key'] ?? '' ), 32 );
		$url        = self::resolve_link( $ctx );
		$lyrics     = self::extract_lyrics( $ctx );
		$caption    = self::clean_multiline( (string) ( $ctx['caption'] ?? '' ), self::MAX_CAPTION_STORE );

		$ov_tags     = isset( $ov['tags'] ) && is_array( $ov['tags'] ) ? $ov['tags'] : [];
		$ov_hashtags = isset( $ov['hashtags'] ) && is_array( $ov['hashtags'] ) ? $ov['hashtags'] : [];
		$yt_tags     = self::build_youtube_tags( $ctx, $ov_tags );
		$sc_tags     = self::build_soundcloud_tag_list( $ctx, $ov_tags );
		$hashtags    = self::build_hashtags( $pf, $ctx, $ov_hashtags );
		$hash_line   = implode( ' ', $hashtags );

		$vars = [
			'{title}'    => $base_title,
			'{artist}'   => $artist,
			'{url}'      => $url,
			'{lyrics}'   => $lyrics,
			'{genre}'    => $genre,
			'{language}' => $language,
			'{hashtags}' => $hash_line,
			'{lore}'     => $lore,
		];

		$title     = ! empty( $ov['title'] )
			? self::clean_inline( strtr( (string) $ov['title'], $vars ), 255 )
			: $base_title;
		$out_title = $title;
		if ( $pf === 'shorts' ) {
			if ( stripos( $out_title, '#shorts' ) === false ) {
				$out_title = self::yt_sanitize( $out_title, 92 ) . ' #Shorts';
			} else {
				$out_title = self::yt_sanitize( $out_title, self::YT_TITLE_MAX );
			}
		} elseif ( $pf === 'youtube' ) {
			$out_title = self::yt_sanitize( $out_title, self::YT_TITLE_MAX );
		}

		// Explicit per-platform caption template override.
		if ( ! empty( $ov['caption'] ) ) {
			$custom = strtr( (string) $ov['caption'], $vars );
			if ( $pf === 'bsky' || $pf === 'x' || $pf === 'threads' ) {
				$thread = ( $pf !== 'threads' && $lyrics !== '' ) ? self::split_lyrics_thread( $lyrics, $pf ) : [];
				$root   = self::fit_short_post( $pf, $custom, $author_tag );
				return [
					'title'            => $out_title,
					'text'             => $root,
					'thread'           => $thread,
					'tags'             => $yt_tags,
					'tag_list'         => $sc_tags,
					'genre'            => $genre,
					'category_id'      => '10',
					'default_language' => $lang_code,
					'hashtags'         => $hashtags,
				];
			}
			$cap = self::platform_max_chars( $pf );
			if ( $pf === 'youtube' || $pf === 'shorts' ) {
				$custom = self::yt_sanitize( $custom, $cap );
			}
			$text = self::append_author_tag_utf8( $custom, $author_tag, $cap );
			return [
				'title'            => $out_title,
				'text'             => $text,
				'thread'           => [],
				'tags'             => $yt_tags,
				'tag_list'         => $sc_tags,
				'genre'            => $genre,
				'category_id'      => '10',
				'default_language' => $lang_code,
				'hashtags'         => $hashtags,
			];
		}

		$hook_ov = ! empty( $ov['hook'] ) ? strtr( (string) $ov['hook'], $vars ) : '';
		$thread  = [];

		switch ( $pf ) {
			case 'youtube':
			case 'shorts':
				$text = self::build_youtube_desc( $pf, $title, $artist, $genre, $language, $lore, $url, $lyrics, $caption, $hash_line, $loc, $author_tag, $hook_ov );
				break;

			case 'instagram':
				$text = self::build_instagram_caption( $title, $artist, $genre, $lore, $url, $lyrics, $caption, $hashtags, $loc, $author_tag, $hook_ov );
				break;

			case 'tiktok':
				$text = self::build_tiktok_caption( $title, $artist, $url, $lyrics, $caption, $hash_line, $loc, $author_tag, $hook_ov );
				break;

			case 'facebook':
				$text = self::build_facebook_desc( $title, $artist, $genre, $lore, $url, $lyrics, $caption, $hash_line, $loc, $author_tag, $hook_ov );
				break;

			case 'linkedin':
				$text = self::build_linkedin_commentary( $title, $artist, $genre, $language, $lore, $url, $lyrics, $caption, $hash_line, $loc, $author_tag, $hook_ov );
				break;

			case 'soundcloud':
				$text = self::build_soundcloud_desc( $title, $artist, $genre, $language, $bpm, $mkey, $lore, $url, $lyrics, $caption, $loc, $author_tag, $hook_ov );
				break;

			case 'bsky':
			case 'x':
			case 'threads':
				$thread = ( $pf !== 'threads' && $lyrics !== '' ) ? self::split_lyrics_thread( $lyrics, $pf ) : [];
				$text   = self::build_short_root_post( $pf, $title, $artist, $url, $hashtags, ! empty( $thread ), $loc, $author_tag, $hook_ov );
				break;

			default:
				$text = self::append_author_tag_utf8( $caption !== '' ? $caption : $title, $author_tag, 4000 );
				break;
		}

		return [
			'title'            => $out_title,
			'text'             => $text,
			'thread'           => $thread,
			'tags'             => $yt_tags,
			'tag_list'         => $sc_tags,
			'genre'            => $genre,
			'category_id'      => '10',
			'default_language' => $lang_code,
			'hashtags'         => $hashtags,
		];
	}

	// ── Per-Platform Formatters ───────────────────────────────────────────────

	private static function build_youtube_desc( $pf, $title, $artist, $genre, $language, $lore, $url, $lyrics, $caption, $hash_line, array $loc, $author_tag, $hook_ov ) {
		$header = $hook_ov !== ''
			? $hook_ov
			: trim( $title . ( $artist !== '' ? ' — ' . $artist : '' ) . ' (' . $genre . ')' );
		$parts  = [ $header ];
		$parts[] = $loc['listen'] . ': ' . $url;
		if ( stripos( $url, 'artaquest.com' ) === false ) {
			$parts[] = self::SITE_URL;
		}
		if ( $lore !== '' ) {
			$parts[] = $lore;
		} elseif ( $caption !== '' && $lyrics === '' ) {
			$parts[] = $caption;
		}
		if ( $lyrics !== '' ) {
			$parts[] = $loc['lyrics'] . "\n" . $lyrics;
		}
		if ( $hash_line !== '' ) {
			$parts[] = $hash_line;
		}
		$raw = self::yt_sanitize( implode( "\n\n", array_filter( $parts, static fn( $p ) => trim( $p ) !== '' ) ), self::YT_DESC_MAX );
		return self::append_author_tag_utf8( $raw, $author_tag, self::YT_DESC_MAX );
	}

	private static function build_instagram_caption( $title, $artist, $genre, $lore, $url, $lyrics, $caption, array $hashtags, array $loc, $author_tag, $hook_ov ) {
		// Strong hook strictly within first 125 chars (above the fold).
		$raw_hook = $hook_ov !== ''
			? $hook_ov
			: trim( $loc['new_release'] . ': ' . $title . ( $artist !== '' ? ' — ' . $artist : '' ) . ' (' . $genre . ')' );
		$hook     = self::clip_utf8( $raw_hook, self::IG_HOOK_MAX );
		$cta      = $loc['listen'] . ': artaquest.com' . ( $url !== self::SITE_URL && stripos( $url, 'artaquest.com' ) !== false ? ' (' . $url . ')' : '' );
		$body     = $lyrics !== '' ? ( $loc['lyrics'] . "\n" . $lyrics ) : $caption;

		// Assemble preserving 100% of lyrics inside IG's strict 2,200-char limit.
		$hash_str = implode( ' ', $hashtags );
		$assemble = static function ( $use_lore, $use_cta, $use_hash ) use ( $hook, $cta, $lore, $body ) {
			$p = [ $hook ];
			if ( $use_cta !== '' ) {
				$p[] = $use_cta;
			}
			if ( $use_lore !== '' ) {
				$p[] = $use_lore;
			}
			if ( $body !== '' ) {
				$p[] = $body;
			}
			if ( $use_hash !== '' ) {
				$p[] = $use_hash;
			}
			return implode( "\n\n", $p );
		};

		$tag_reserve = $author_tag !== '' ? ( self::utf8_len( $author_tag ) + 1 ) : 0;
		$max_body    = self::IG_CAPTION_MAX - $tag_reserve;

		$cand = $assemble( $lore, $cta, $hash_str );
		if ( self::utf8_len( $cand ) > $max_body ) {
			// Drop optional lore first to protect full lyrics + hashtags.
			$cand = $assemble( '', $loc['listen'] . ': artaquest.com', $hash_str );
		}
		if ( self::utf8_len( $cand ) > $max_body && count( $hashtags ) > 5 ) {
			// Trim hashtags down progressively only if needed to preserve full lyrics.
			$trimmed_tags = $hashtags;
			while ( count( $trimmed_tags ) > 3 && self::utf8_len( $assemble( '', $loc['listen'] . ': artaquest.com', implode( ' ', $trimmed_tags ) ) ) > $max_body ) {
				array_pop( $trimmed_tags );
			}
			$cand = $assemble( '', $loc['listen'] . ': artaquest.com', implode( ' ', $trimmed_tags ) );
		}
		return self::append_author_tag_utf8( $cand, $author_tag, self::IG_CAPTION_MAX );
	}

	private static function build_tiktok_caption( $title, $artist, $url, $lyrics, $caption, $hash_line, array $loc, $author_tag, $hook_ov ) {
		$opener = $hook_ov !== ''
			? $hook_ov
			: trim( $title . ( $artist !== '' ? ' — ' . $artist : '' ) . ' | ' . $url );
		$parts  = [ $opener ];
		if ( $hash_line !== '' ) {
			$parts[] = $hash_line;
		}
		if ( $lyrics !== '' ) {
			$parts[] = $loc['lyrics'] . "\n" . $lyrics;
		} elseif ( $caption !== '' ) {
			$parts[] = $caption;
		}
		$raw = implode( "\n\n", array_filter( $parts, static fn( $p ) => trim( $p ) !== '' ) );
		return self::append_author_tag_utf8( $raw, $author_tag, self::TIKTOK_CAPTION_MAX );
	}

	private static function build_facebook_desc( $title, $artist, $genre, $lore, $url, $lyrics, $caption, $hash_line, array $loc, $author_tag, $hook_ov ) {
		$intro = $hook_ov !== ''
			? $hook_ov
			: trim( $loc['fb_intro'] . ' "' . $title . '"' . ( $artist !== '' ? ' — ' . $artist : '' ) . ' (' . $genre . ').' );
		$parts = [ $intro ];
		if ( $lore !== '' ) {
			$parts[] = $lore;
		}
		$parts[] = $loc['listen'] . ': ' . $url;
		if ( $lyrics !== '' ) {
			$parts[] = $loc['lyrics'] . "\n" . $lyrics;
		} elseif ( $caption !== '' ) {
			$parts[] = $caption;
		}
		if ( $hash_line !== '' ) {
			$parts[] = $hash_line;
		}
		$raw = implode( "\n\n", array_filter( $parts, static fn( $p ) => trim( $p ) !== '' ) );
		return self::append_author_tag_utf8( $raw, $author_tag, self::FB_DESC_MAX );
	}

	private static function build_linkedin_commentary( $title, $artist, $genre, $language, $lore, $url, $lyrics, $caption, $hash_line, array $loc, $author_tag, $hook_ov ) {
		$intro = $hook_ov !== ''
			? $hook_ov
			: trim( $loc['li_intro'] . "\n" . $title . ( $artist !== '' ? ' — ' . $artist : '' ) . ' (' . $genre . ' · ' . $language . ')' );
		$parts = [ $intro ];
		if ( $lore !== '' ) {
			$parts[] = $lore;
		}
		$parts[] = $loc['listen'] . ': ' . $url;
		if ( $lyrics !== '' ) {
			$parts[] = $loc['lyrics'] . "\n" . $lyrics;
		} elseif ( $caption !== '' ) {
			$parts[] = $caption;
		}
		if ( $hash_line !== '' ) {
			$parts[] = $hash_line;
		}
		$raw = implode( "\n\n", array_filter( $parts, static fn( $p ) => trim( $p ) !== '' ) );
		return self::append_author_tag_utf8( $raw, $author_tag, self::LINKEDIN_MAX );
	}

	private static function build_soundcloud_desc( $title, $artist, $genre, $language, $bpm, $mkey, $lore, $url, $lyrics, $caption, array $loc, $author_tag, $hook_ov ) {
		$meta_lines = [];
		if ( $hook_ov !== '' ) {
			$meta_lines[] = $hook_ov;
		} else {
			$meta_lines[] = trim( $title . ( $artist !== '' ? ' — ' . $artist : '' ) );
		}
		$specs = array_filter( [
			$genre !== '' ? 'Genre: ' . $genre : '',
			$language !== '' ? 'Language: ' . $language : '',
			$bpm !== '' ? 'BPM: ' . $bpm : '',
			$mkey !== '' ? 'Key: ' . $mkey : '',
		] );
		if ( ! empty( $specs ) ) {
			$meta_lines[] = implode( ' | ', $specs );
		}
		if ( $lore !== '' ) {
			$meta_lines[] = 'Sources: ' . $lore;
		}
		$parts   = [ implode( "\n", $meta_lines ) ];
		$parts[] = $loc['listen'] . ': ' . $url;
		if ( $lyrics !== '' ) {
			$parts[] = $loc['lyrics'] . "\n" . $lyrics;
		} elseif ( $caption !== '' ) {
			$parts[] = $caption;
		}
		$raw = implode( "\n\n", array_filter( $parts, static fn( $p ) => trim( $p ) !== '' ) );
		return self::append_author_tag_utf8( $raw, $author_tag, self::SOUNDCLOUD_MAX );
	}

	private static function build_short_root_post( $pf, $title, $artist, $url, array $hashtags, $has_thread, array $loc, $author_tag, $hook_ov ) {
		$is_x       = ( $pf === 'x' );
		$is_threads = ( $pf === 'threads' );
		$limit      = $is_x ? self::X_WEIGHTED_MAX : ( $is_threads ? self::THREADS_TEXT_MAX : self::BSKY_GRAPHEME_MAX );
		$len_fn     = $is_x
			? static fn( $s ) => self::x_weighted_len( $s )
			: ( $is_threads
				? static fn( $s ) => self::threads_len( $s )
				: static fn( $s ) => self::grapheme_len( $s ) );

		$hook = $hook_ov !== ''
			? $hook_ov
			: trim( $loc['new_release'] . ': ' . $title . ( $artist !== '' ? ' — ' . $artist : '' ) );
		$cue  = $has_thread ? $loc['thread_cue'] : '';

		// Build fixed tail (URL + optional cue + author tag) and pack hashtags + hook within limit.
		$tail_parts = [ $url ];
		if ( $cue !== '' ) {
			$tail_parts[] = $cue;
		}
		if ( $author_tag !== '' ) {
			$tail_parts[] = $author_tag;
		}

		$tags = $hashtags;
		while ( true ) {
			$hash_line = implode( ' ', $tags );
			$pieces    = array_filter( [ $hook, implode( "\n", $tail_parts ), $hash_line ], static fn( $s ) => $s !== '' );
			$cand      = implode( "\n", $pieces );
			if ( $len_fn( $cand ) <= $limit ) {
				return $cand;
			}
			if ( count( $tags ) > 3 ) {
				array_pop( $tags );
				continue;
			}
			// Trim hook cleanly to fit while keeping URL, cue, author_tag, and hashtags intact.
			$fixed = implode( "\n", array_filter( [ implode( "\n", $tail_parts ), $hash_line ], static fn( $s ) => $s !== '' ) );
			$avail = $limit - $len_fn( $fixed ) - 1;
			if ( $avail >= 12 ) {
				$clipped_hook = $is_x ? self::clip_x_weighted( $hook, $avail ) : ( $is_threads ? self::clip_threads( $hook, $avail ) : self::clip_graphemes( $hook, $avail ) );
				return trim( $clipped_hook ) . "\n" . $fixed;
			}
			if ( ! empty( $tags ) ) {
				array_pop( $tags );
				continue;
			}
			return self::fit_short_post( $pf, $cand, $author_tag );
		}
	}

	/** Ensure an arbitrary short post fits strictly within Bluesky/X limits while preserving `$author_tag`. */
	private static function fit_short_post( $pf, $text, $author_tag ) {
		$is_x       = ( $pf === 'x' );
		$is_threads = ( $pf === 'threads' );
		$limit      = $is_x ? self::X_WEIGHTED_MAX : ( $is_threads ? self::THREADS_TEXT_MAX : self::BSKY_GRAPHEME_MAX );
		$len_fn     = $is_x
			? static fn( $s ) => self::x_weighted_len( $s )
			: ( $is_threads
				? static fn( $s ) => self::threads_len( $s )
				: static fn( $s ) => self::grapheme_len( $s ) );
		$clip_fn = $is_x
			? static fn( $s, $m ) => self::clip_x_weighted( $s, $m )
			: ( $is_threads
				? static fn( $s, $m ) => self::clip_threads( $s, $m )
				: static fn( $s, $m ) => self::clip_graphemes( $s, $m ) );

		$text = trim( (string) $text );
		if ( $author_tag === '' ) {
			return $clip_fn( $text, $limit );
		}
		$pattern = '/(?<![A-Za-z0-9._-])' . preg_quote( $author_tag, '/' ) . '(?![A-Za-z0-9._-])/i';
		if ( $text !== '' && preg_match( $pattern, $text ) ) {
			$clipped = $clip_fn( $text, $limit );
			if ( preg_match( $pattern, $clipped ) ) {
				return $clipped;
			}
		}
		$suffix = ' ' . $author_tag;
		$avail  = $limit - $len_fn( $suffix );
		if ( $avail <= 0 ) {
			return $clip_fn( $author_tag, $limit );
		}
		$body = rtrim( $clip_fn( $text, $avail ) );
		return $body !== '' ? ( $body . $suffix ) : $clip_fn( $author_tag, $limit );
	}

	// ── Small Sanitization & Utility Helpers ──────────────────────────────────

	private static function resolve_link( array $ctx ) {
		$u = trim( (string) ( $ctx['url'] ?? $ctx['public_url'] ?? '' ) );
		if ( $u !== '' && preg_match( '#^https?://#i', $u ) ) {
			return $u;
		}
		return self::SITE_URL;
	}

	private static function platform_max_chars( $pf ) {
		switch ( $pf ) {
			case 'youtube':
			case 'shorts':
				return self::YT_DESC_MAX;
			case 'instagram':
				return self::IG_CAPTION_MAX;
			case 'tiktok':
				return self::TIKTOK_CAPTION_MAX;
			case 'facebook':
				return self::FB_DESC_MAX;
			case 'linkedin':
				return self::LINKEDIN_MAX;
			case 'soundcloud':
				return self::SOUNDCLOUD_MAX;
			case 'threads':
				return self::THREADS_TEXT_MAX;
			case 'x':
				return self::X_WEIGHTED_MAX;
			case 'bsky':
				return self::BSKY_GRAPHEME_MAX;
			default:
				return 4000;
		}
	}

	private static function append_author_tag_utf8( $text, $author_tag, $max_chars ) {
		$text       = trim( (string) $text );
		$author_tag = trim( (string) $author_tag );
		$max_chars  = max( 1, (int) $max_chars );

		if ( $author_tag === '' ) {
			return self::clip_utf8( $text, $max_chars );
		}
		$pattern = '/(?<![A-Za-z0-9._-])' . preg_quote( $author_tag, '/' ) . '(?![A-Za-z0-9._-])/i';
		if ( $text !== '' && preg_match( $pattern, $text ) ) {
			$clipped = self::clip_utf8( $text, $max_chars );
			if ( preg_match( $pattern, $clipped ) ) {
				return $clipped;
			}
		}
		if ( $text === '' ) {
			return self::clip_utf8( $author_tag, $max_chars );
		}
		$suffix = ' ' . $author_tag;
		$avail  = $max_chars - self::utf8_len( $suffix );
		if ( $avail <= 0 ) {
			return self::clip_utf8( $author_tag, $max_chars );
		}
		$body = rtrim( self::clip_utf8( $text, $avail ) );
		return $body !== '' ? ( $body . $suffix ) : self::clip_utf8( $author_tag, $max_chars );
	}

	/** YouTube forbids `<` and `>` in titles and descriptions. */
	private static function yt_sanitize( $s, $max ) {
		$clean = str_replace( [ '<', '>' ], '', (string) $s );
		return self::clip_utf8( trim( $clean ), $max );
	}

	private static function clean_inline( $s, $max ) {
		$s = trim( preg_replace( '/\s+/u', ' ', strip_tags( (string) $s ) ) );
		return self::clip_utf8( $s, $max );
	}

	public static function clean_multiline( $s, $max ) {
		$s = str_replace( [ "\r\n", "\r" ], "\n", strip_tags( (string) $s ) );
		$s = preg_replace( "/\n{3,}/u", "\n\n", $s );
		return self::clip_utf8( trim( (string) $s ), $max );
	}
}
