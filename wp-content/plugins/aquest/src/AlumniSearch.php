<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * ARTASEARCH — the alumni directory inside Outreach (operator 2026-10-16). ADMIN ONLY.
 *
 * One row per alumnus (name + graduation year) with the public profile links the ArtaSearch scan
 * confirmed as the same person: LinkedIn, Instagram, Facebook, ResearchGate, YouTube, GitHub, X, Strava, Bluesky, Spotify, TikTok.
 * These are third parties who never joined, so the table is in Extra::PRIVATE_TABLES (never in
 * /data, /schema or the nightly export) and every read route is 'outreach' (cookie + manage_options, or Outreach::EXTRA_SLUGS).
 *
 * The one write path from outside is POST outreach/alumni/ingest, used by the scan box. It is
 * 'public' in Rest::ROUTES only so the handler runs and can audit, exactly like Vault::rest_titan;
 * the handler then enforces a DEDICATED secret BOT_ARTASEARCH_TOKEN (≥32 chars, header
 * X-AQ-Alumni-Token, constant-time compare), HTTPS, a 60/hour/IP rate limit, a 2 MB body and 500
 * rows per request, and answers 404 while the secret is unset. Nothing here discovers or contacts
 * anyone; "send to queue" only copies a profile into aq_artaoutreach as pending for human review.
 */
final class AlumniSearch {

	const TABLE     = 'aq_alumni';
	const TOKEN     = 'BOT_ARTASEARCH_TOKEN';
	const PLATFORMS = [ 'linkedin', 'instagram', 'facebook', 'researchgate', 'youtube', 'github', 'x', 'strava', 'bluesky', 'spotify', 'tiktok' ];
	const HOSTS     = [
		'linkedin'     => 'linkedin.com',
		'instagram'    => 'instagram.com',
		'facebook'     => 'facebook.com',
		'researchgate' => 'researchgate.net',
		'youtube'      => 'youtube.com',
		'github'       => 'github.com',
		'x'            => 'x.com',
		'strava'       => 'strava.com',
		'bluesky'      => 'bsky.app', // https://bsky.app/profile/<handle>; the handle may be a custom domain
		'spotify'      => 'spotify.com', // https://open.spotify.com/user/<id> (open. is a subdomain)
		'tiktok'       => 'tiktok.com', // https://www.tiktok.com/@<handle>; profile roots only from the scan box
	];
	const BODY_MAX  = 2097152; // 2 MB
	const ROWS_MAX  = 500;
	const PER_PAGE  = 60;
	const FACET_MAX = 1000;

	private static function t() { global $wpdb; return $wpdb->prefix . self::TABLE; }
	private static function now() { return gmdate( 'Y-m-d H:i:s' ); }

	/** The upsert key: lower-cased, single-spaced full name + '|' + department (namesakes in one class
	 *  are common — 11 pairs in 2019 alone — and differ by department). With grad_year it is unique. */
	public static function name_key( $name, $department = '' ) {
		$n = function ( $v ) { return mb_strtolower( preg_replace( '/\s+/u', ' ', trim( (string) $v ) ) ); };
		return mb_substr( $n( $name ) . '|' . $n( $department ), 0, 191 );
	}

	/** A profile URL is kept only when it is https. Known platforms must be on that platform's own
	 *  host; any other well-formed platform key (auto-registered by the scan box) may use any host. */
	public static function clean_url( $platform, $url ) {
		$url = esc_url_raw( trim( (string) $url ), [ 'https' ] );
		if ( $url === '' || strlen( $url ) > 500 ) { return ''; }
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( $host === '' || strpos( $host, '.' ) === false ) { return ''; }
		$want = self::HOSTS[ $platform ] ?? '';
		if ( $want === '' ) { return $url; } // generic / future platform
		if ( $platform === 'x' && ( $host === 'twitter.com' || substr( $host, -12 ) === '.twitter.com' ) ) { return $url; }
		return ( $host === $want || substr( $host, -( strlen( $want ) + 1 ) ) === '.' . $want ) ? $url : '';
	}

	/**
	 * Person-level follower/following totals from the profiles that actually have a public count.
	 * Missing counts are not treated as zero. LinkedIn connections are not followers.
	 * follow_ratio = following_total / followers_total when followers_total > 0.
	 * followers_total = 0 with a known following_total is flagged follow_ratio_inf (sorts as max).
	 * Both sides blank -> ratio blank (sorts last).
	 */
	public static function tally_counts( array $profiles ) {
		$fols = []; $fings = [];
		foreach ( $profiles as $p ) {
			if ( ! is_array( $p ) ) { continue; }
			if ( array_key_exists( 'followers', $p ) && is_int( $p['followers'] ) && $p['followers'] >= 0 ) { $fols[] = $p['followers']; }
			if ( array_key_exists( 'following', $p ) && is_int( $p['following'] ) && $p['following'] >= 0 ) { $fings[] = $p['following']; }
		}
		$ft = $fols ? array_sum( $fols ) : null;
		$fg = $fings ? array_sum( $fings ) : null;
		$inf = ( $ft === 0 && $fg !== null ) ? 1 : 0;
		$ratio = ( $ft && $ft > 0 && $fg !== null ) ? round( $fg / $ft, 6 ) : null;
		return [
			'followers_total'   => $ft,
			'followers_max'     => $fols ? max( $fols ) : null,
			'following_total'   => $fg,
			'follow_ratio'      => $ratio,
			'follow_ratio_inf'  => $inf,
		];
	}

	/** A public count: a whole number >= 0, or null (blank — never guessed, never coerced from junk). */
	public static function count_or_null( $v ) {
		if ( $v === null || $v === '' ) { return null; }
		if ( is_int( $v ) && $v >= 0 && $v <= 1000000000000 ) { return $v; }
		if ( is_numeric( $v ) && (string) (int) $v === (string) $v && (int) $v >= 0 && (int) $v <= 1000000000000 ) { return (int) $v; }
		return null;
	}

	/** One ingest record → a row, or WP_Error. */
	public static function clean( array $r ) {
		$name = mb_substr( sanitize_text_field( (string) ( $r['full_name'] ?? '' ) ), 0, 255 );
		$year = (int) ( $r['grad_year'] ?? 0 );
		if ( $name === '' ) { return new \WP_Error( 'name', 'full_name is required' ); }
		if ( $year < 1986 || $year > 2100 ) { return new \WP_Error( 'year', 'grad_year must be a year' ); }
		$profiles = [];
		foreach ( (array) ( $r['profiles'] ?? [] ) as $pf => $p ) {
			$pf = sanitize_key( (string) $pf );
			if ( $pf === '' || strlen( $pf ) > 40 || ! is_array( $p ) ) { continue; }
			$url = self::clean_url( $pf, $p['url'] ?? '' );
			if ( $url === '' ) { continue; }
			if ( stripos( (string) ( $p['evidence'] ?? '' ), 'recheck' ) === 0 || ( $p['status'] ?? '' ) === 'recheck' ) { continue; } // 1.25.7: confirmed matches only
			$rec = [
				'url'      => $url,
				'title'    => mb_substr( sanitize_text_field( (string) ( $p['title'] ?? '' ) ), 0, 300 ),
				'evidence' => mb_substr( sanitize_text_field( (string) ( $p['evidence'] ?? '' ) ), 0, 120 ),
			];
			foreach ( [ 'followers', 'following', 'connections' ] as $ck ) {
				if ( array_key_exists( $ck, $p ) ) { $rec[ $ck ] = self::count_or_null( $p[ $ck ] ); }
			}
			if ( ! empty( $p['counts_at'] ) ) {
				$ts = strtotime( (string) $p['counts_at'] );
				if ( $ts ) { $rec['counts_at'] = gmdate( 'Y-m-d\TH:i:s\Z', $ts ); }
			}
			$src = (string) ( $p['counts_source'] ?? '' );
			if ( in_array( $src, [ 'snippet', 'page', 'page+snippet' ], true ) ) { $rec['counts_source'] = $src; }
			$profiles[ $pf ] = $rec;
		}
		$email = sanitize_email( (string) ( $r['public_email'] ?? '' ) );
		$src   = $email !== '' ? esc_url_raw( (string) ( $r['public_email_source'] ?? '' ), [ 'https' ] ) : '';
		$txt   = function ( $k, $n ) use ( $r ) { return mb_substr( sanitize_text_field( (string) ( $r[ $k ] ?? '' ) ), 0, $n ); };
		// 1.25.19 (Arash 2026-10-27): the location the person states on their own public profile + which platform it came from.
		// Only written when the record carries the key, so an older scan box that does not send it never blanks a stored value.
		$loc = [];
		if ( array_key_exists( 'location', $r ) ) {
			$loc['location']        = $txt( 'location', 200 );
			$loc['location_source'] = $loc['location'] !== '' ? mb_substr( sanitize_key( (string) ( $r['location_source'] ?? '' ) ), 0, 40 ) : '';
		}
		// 1.25.20 (Arash 2026-10-29): the ESTIMATED GPA from the scan box's roster (never an official figure). Only written when the
		// record carries the key (older payloads never blank it); anything that is not a number from 0 to 4.5 is stored as NULL.
		$gp = [];
		if ( array_key_exists( 'gpa', $r ) ) {
			$g = $r['gpa'];
			$gp['gpa'] = ( is_numeric( $g ) && (float) $g >= 0 && (float) $g <= 4.5 ) ? round( (float) $g, 2 ) : null;
		}
		$tally = self::tally_counts( $profiles );
		return $loc + $gp + $tally + [
			'emails'       => wp_json_encode( self::clean_emails( $r['emails'] ?? [] ) ),
			'name_key'     => self::name_key( $name, $txt( 'department', 120 ) ), // key from the stored (sanitised, 120-char) department, exactly what the prune keep-list builds
			'full_name'    => $name,
			'grad_year'    => $year,
			'department'   => $txt( 'department', 120 ),
			'employer'     => $txt( 'employer', 255 ),
			'headline'     => $txt( 'headline', 300 ),
			'city'         => $txt( 'city', 120 ),
			'country'      => $txt( 'country', 120 ),
			'public_email' => $src !== '' ? $email : '', // an email is kept only with the page it was published on
			'email_source' => $src !== '' ? mb_substr( $src, 0, 500 ) : '',
			'profiles'     => wp_json_encode( (object) $profiles ),
			'n_profiles'   => count( $profiles ),
			'platforms'    => $profiles ? ',' . implode( ',', array_keys( $profiles ) ) . ',' : '',
		];
	}

	/**
	 * 1.25.7 (operator 2026-10-23: "emails and as much data found confidently only"). At most 5 entries
	 * {email, source, confidence}: the roster's own address (source 'roster', confidence 'roster') or an
	 * address the scan rated HIGH (it carries the person's name and was published on the matched person's
	 * own page) with that https page as the source. Anything else — medium/low guesses — is dropped here too.
	 */
	public static function clean_emails( $list ) {
		$out = [];
		foreach ( is_array( $list ) ? array_slice( array_values( $list ), 0, 5 ) : [] as $e ) {
			if ( ! is_array( $e ) ) { continue; }
			$email = sanitize_email( (string) ( $e['email'] ?? '' ) );
			$conf  = sanitize_key( (string) ( $e['confidence'] ?? '' ) );
			$src   = (string) ( $e['source'] ?? '' );
			if ( $email === '' || ! is_email( $email ) || isset( $out[ strtolower( $email ) ] ) ) { continue; }
			if ( $conf === 'roster' && $src === 'roster' ) { $src = 'roster'; }
			elseif ( $conf === 'high' ) { $src = esc_url_raw( $src, [ 'https' ] ); if ( $src === '' || strlen( $src ) > 500 ) { continue; } }
			else { continue; }
			$out[ strtolower( $email ) ] = [ 'email' => $email, 'source' => $src, 'confidence' => $conf ];
		}
		return array_values( $out );
	}

	/** Insert or update on (name_key, grad_year). Returns 'inserted' | 'updated', or WP_Error if the write failed.
	 *  1.25.35: never report success when $wpdb->insert/update returns false (missing columns, etc.). */
	public static function upsert( array $row ) {
		global $wpdb;
		$cur = $wpdb->get_row( $wpdb->prepare( 'SELECT id, profiles FROM ' . self::t() . ' WHERE name_key = %s AND grad_year = %d', $row['name_key'], $row['grad_year'] ), ARRAY_A );
		$id  = $cur ? (int) $cur['id'] : 0;
		$row['updated_at'] = self::now();
		if ( $id ) {
			$ok = $wpdb->update( self::t(), $row, [ 'id' => $id ] );
			if ( $ok === false ) { return new \WP_Error( 'upsert', 'update failed: ' . ( $wpdb->last_error ?: 'unknown' ) ); }
			$reset = self::refollow_platforms( (string) $cur['profiles'], (string) ( $row['profiles'] ?? '' ) );
			if ( $reset ) { self::unfollow_platforms_everywhere( $id, $reset ); }
			return 'updated';
		}
		$row['created_at'] = $row['updated_at'];
		$ok = $wpdb->insert( self::t(), $row );
		if ( $ok === false ) { return new \WP_Error( 'upsert', 'insert failed: ' . ( $wpdb->last_error ?: 'unknown' ) ); }
		return 'inserted';
	}

	// 1.25.31 (Arash 2026-11-15: "if a bluesky or strava account is found on someone, then it should be toggled back so they can be
	// followed again"). 1.25.32: the same rule applies to a newly found Spotify or TikTok account.
	// 1.25.37: only the newly found platform's own follow state is cleared (follow is per platform, not shared).
	const REFOLLOW_PLATFORMS = [ 'bluesky', 'strava', 'spotify', 'tiktok' ];

	/** Platforms in REFOLLOW_PLATFORMS whose URL is new or changed in $new_json (pure; tested in tools/test-alumni-refollow.php). */
	public static function refollow_platforms( $old_json, $new_json ) {
		$o = json_decode( (string) $old_json, true ); $o = is_array( $o ) ? $o : [];
		$n = json_decode( (string) $new_json, true ); $n = is_array( $n ) ? $n : [];
		$k = static function ( $u ) { return strtolower( rtrim( preg_replace( '~^https?://(www\.)?~i', '', (string) $u ), '/' ) ); };
		$out = [];
		foreach ( self::REFOLLOW_PLATFORMS as $pf ) {
			$nu = is_array( $n[ $pf ] ?? null ) ? (string) ( $n[ $pf ]['url'] ?? '' ) : '';
			if ( $nu === '' ) { continue; }
			$ou = is_array( $o[ $pf ] ?? null ) ? (string) ( $o[ $pf ]['url'] ?? '' ) : '';
			if ( $k( $nu ) !== $k( $ou ) ) { $out[] = $pf; }
		}
		return $out;
	}

	/** True when $new_json has a Bluesky/Strava/Spotify/TikTok URL that $old_json did not have. */
	public static function refollow_needed( $old_json, $new_json ) {
		return (bool) self::refollow_platforms( $old_json, $new_json );
	}

	/** Remove the given platforms' follow state for alumni row $id from every admin (1.25.37 per-platform map). */
	private static function unfollow_platforms_everywhere( $id, array $platforms ) {
		global $wpdb;
		$platforms = array_values( array_filter( $platforms, function ( $pf ) { return (bool) preg_match( '/^[a-z0-9_]{1,40}$/', (string) $pf ); } ) );
		if ( ! $platforms ) { return; }
		$uids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", self::PF_FOLLOW_META ) );
		foreach ( $uids as $uid ) {
			$m = get_user_meta( (int) $uid, self::PF_FOLLOW_META, true );
			if ( ! is_array( $m ) || ! isset( $m[ $id ] ) || ! is_array( $m[ $id ] ) ) { continue; }
			$changed = false;
			foreach ( $platforms as $pf ) {
				if ( isset( $m[ $id ][ $pf ] ) ) { unset( $m[ $id ][ $pf ] ); $changed = true; }
			}
			if ( $changed ) {
				if ( ! $m[ $id ] ) { unset( $m[ $id ] ); }
				update_user_meta( (int) $uid, self::PF_FOLLOW_META, $m );
			}
		}
	}

	/** The stored estimated GPA as a float with two decimals, or null (MySQL returns a string, SQLite a float). */
	public static function gpa_out( $v ) {
		return ( $v === null || $v === '' || ! is_numeric( $v ) ) ? null : round( (float) $v, 2 );
	}

	private static function out( $r ) {
		$p = json_decode( (string) $r['profiles'], true );
		$out = [
			'id' => (int) $r['id'], 'full_name' => $r['full_name'], 'grad_year' => (int) $r['grad_year'],
			'department' => $r['department'], 'employer' => $r['employer'], 'headline' => $r['headline'],
			'city' => $r['city'], 'country' => $r['country'], 'public_email' => $r['public_email'],
			'location' => (string) ( $r['location'] ?? '' ), 'location_source' => (string) ( $r['location_source'] ?? '' ),
			'gpa' => self::gpa_out( $r['gpa'] ?? null ),
			'followers_total' => self::count_or_null( $r['followers_total'] ?? null ),
			'followers_max' => self::count_or_null( $r['followers_max'] ?? null ),
			'following_total' => self::count_or_null( $r['following_total'] ?? null ),
			'follow_ratio' => ( isset( $r['follow_ratio'] ) && is_numeric( $r['follow_ratio'] ) ) ? round( (float) $r['follow_ratio'], 6 ) : null,
			'follow_ratio_inf' => ! empty( $r['follow_ratio_inf'] ),
			'gpa_follow_score' => ( self::gpa_out( $r['gpa'] ?? null ) !== null && isset( $r['follow_ratio'] ) && is_numeric( $r['follow_ratio'] ) ) ? round( ( (float) self::gpa_out( $r['gpa'] ) ) * (float) $r['follow_ratio'], 6 ) : null,
			'gpa_follow_score_inf' => ( self::gpa_out( $r['gpa'] ?? null ) !== null && ! empty( $r['follow_ratio_inf'] ) ),
			'email_source' => $r['email_source'], 'photo' => preg_match( Outreach::PHOTO_RE, (string) $r['photo'] ) ? 'private' : '', 'n_profiles' => (int) $r['n_profiles'],
			'photo_private' => (bool) preg_match( Outreach::PHOTO_RE, (string) $r['photo'] ),
			'photo_meta' => is_array( $pm = json_decode( (string) ( $r['photo_meta'] ?? '' ), true ) ) ? array_intersect_key( $pm, array_flip( [ 'platform', 'profile_url', 'fetched_at' ] ) ) : null,
			'emails' => is_array( $em = json_decode( (string) ( $r['emails'] ?? '' ), true ) ) ? $em : [],
			'profiles' => is_array( $p ) ? $p : [], 'updated_at' => $r['updated_at'],
			'follows' => self::pf_follows()[ (int) $r['id'] ] ?? (object) [],
			'followed_at' => self::followed_at_for( (int) $r['id'], self::$view_pf ),
			'li_followed_at' => self::followed_at_for( (int) $r['id'], 'linkedin' ),
		];
		if ( self::$view_pf !== '' && is_array( $p ) && isset( $p[ self::$view_pf ] ) && is_array( $p[ self::$view_pf ] ) ) {
			$tally = self::tally_counts( [ self::$view_pf => $p[ self::$view_pf ] ] );
			$out['followers_total']  = $tally['followers_total'];
			$out['followers_max']    = $tally['followers_max'];
			$out['following_total']  = $tally['following_total'];
			$out['follow_ratio']     = $tally['follow_ratio'];
			$out['follow_ratio_inf'] = ! empty( $tally['follow_ratio_inf'] );
			$gpa = $out['gpa'];
			$out['gpa_follow_score'] = ( $gpa !== null && $tally['follow_ratio'] !== null ) ? round( ( (float) $gpa ) * (float) $tally['follow_ratio'], 6 ) : null;
			$out['gpa_follow_score_inf'] = ( $gpa !== null && ! empty( $tally['follow_ratio_inf'] ) );
			$out['view_platform'] = self::$view_pf;
		}
		$attempts = self::$view_pf !== '' ? self::follow_attempts_for( (int) $r['id'], self::$view_pf ) : 0;
		$out['follow_attempts'] = $attempts;
		$out['pending_until']   = null;
		if ( self::$view_pf === 'instagram' ) {
			$ig = self::ig_follow_state(
				is_array( $p ) && isset( $p['instagram']['url'] ) ? strtolower( self::handle_from( 'instagram', (string) $p['instagram']['url'] ) ) : '',
				$out['followed_at'],
				$attempts
			);
			$out['followed_at']   = $ig['followed_at'];
			$out['follow_status'] = $ig['status'];
			$out['pending_until'] = $ig['pending_until'];
			if ( $ig['followed_at'] === null && is_array( $out['follows'] ) ) {
				unset( $out['follows']['instagram'] );
				if ( ! $out['follows'] ) { $out['follows'] = (object) []; }
			}
		} else {
			$out['follow_status'] = $out['followed_at'] ? 'followed' : 'not_followed';
		}
		return $out;
	}

	/** The platform the current list/export is scoped to (empty = person-level totals, legacy). */
	const IG_DRIVE_FOLDER = '1Qv6uafNluFlr4Tv0O36f_wYbhgXSXsdC';
	private static $view_pf = '';
	private static $ig_followers = null;
	private static $ig_following = null;
	private static $ig_pending = null;
	private static $ig_sync = null;
	private static function reset_ig_sync() { self::$ig_followers = null; self::$ig_following = null; self::$ig_pending = null; self::$ig_sync = null; }

	private static function parse_ig_blob( $blob ) {
		if ( ! is_array( $blob ) || ! array_key_exists( 'data', $blob ) || ! is_array( $blob['data'] ) ) { return null; }
		$d   = $blob['data'];
		$raw = isset( $d['handles'] ) && is_array( $d['handles'] )
			? $d['handles']
			: ( ! isset( $d['handles'] ) && ! isset( $d['at'] ) && ! isset( $d['complete'] ) ? $d : [] );
		$set = [];
		foreach ( $raw as $h ) {
			if ( is_string( $h ) && ( $h = strtolower( trim( ltrim( $h, '@' ) ) ) ) !== '' ) { $set[ $h ] = true; }
		}
		$pset = [];
		if ( isset( $d['pending'] ) && is_array( $d['pending'] ) ) {
			foreach ( $d['pending'] as $h ) {
				if ( is_string( $h ) && ( $h = strtolower( trim( ltrim( $h, '@' ) ) ) ) !== '' ) { $pset[ $h ] = true; }
			}
		}
		$ts = 0;
		foreach ( [ $d['at'] ?? null, $blob['updated'] ?? null ] as $cand ) {
			if ( $cand === null || $cand === '' ) { continue; }
			if ( is_numeric( $cand ) ) {
				$n = (float) $cand;
				if ( $n > 0 ) { $ts = $n > 1e12 ? (int) floor( $n / 1000 ) : (int) $n; break; }
			} elseif ( is_string( $cand ) ) {
				$p = strtotime( $cand );
				if ( $p !== false && $p > 0 ) { $ts = (int) $p; break; }
			}
		}
		$at = $ts > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $ts ) : null;
		return [ 'set' => $set, 'pending_set' => $pset, 'at' => $at, 'updated' => $ts, 'count' => count( $set ), 'pending_count' => count( $pset ) ];
	}

	/** List items inside a link-shared Google Drive folder via embeddedfolderview. */
	private static function drive_list_folder( string $folder_id ): array {
		$r = wp_remote_get( 'https://drive.google.com/embeddedfolderview?id=' . rawurlencode( $folder_id ) . '#list', [ 'timeout' => 15 ] );
		if ( is_wp_error( $r ) || wp_remote_retrieve_response_code( $r ) !== 200 ) { return []; }
		$b = (string) wp_remote_retrieve_body( $r );
		preg_match_all( '~id="entry-([A-Za-z0-9_-]{15,})".*?flip-entry-title">([^<]+)<~s', $b, $m, PREG_SET_ORDER );
		$out = [];
		foreach ( $m as $x ) {
			$out[] = [ 'id' => $x[1], 'name' => html_entity_decode( trim( $x[2] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ];
		}
		return $out;
	}

	/** Parse Instagram export JSON entries ({string_list_data}, {label_values}, or {title}) -> [[handle, ts], ...]. */
	private static function parse_ig_export_entries( string $json ): array {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) { return []; }
		$arr = array_keys( $data ) === range( 0, count( $data ) - 1 ) ? $data : [];
		if ( ! $arr ) {
			foreach ( $data as $v ) {
				if ( is_array( $v ) ) { $arr = $v; break; }
			}
		}
		$from_href = static function ( string $href ): string {
			$u = rtrim( (string) preg_replace( '/[?#].*$/', '', $href ), '/' );
			$p = strrpos( $u, '/' );
			return $p !== false ? substr( $u, $p + 1 ) : $u;
		};
		$out = [];
		foreach ( $arr as $e ) {
			if ( ! is_array( $e ) ) { continue; }
			$h  = '';
			$ts = isset( $e['timestamp'] ) && is_numeric( $e['timestamp'] ) ? (int) $e['timestamp'] : 0;
			if ( isset( $e['string_list_data'][0] ) && is_array( $e['string_list_data'][0] ) ) {
				$d  = $e['string_list_data'][0];
				$h  = (string) ( $d['value'] ?? '' );
				if ( $h === '' ) { $h = $from_href( (string) ( $d['href'] ?? '' ) ); }
				if ( isset( $d['timestamp'] ) && is_numeric( $d['timestamp'] ) ) { $ts = (int) $d['timestamp']; }
			}
			if ( $h === '' && isset( $e['label_values'] ) && is_array( $e['label_values'] ) ) {
				foreach ( $e['label_values'] as $lv ) {
					if ( is_array( $lv ) && strtolower( (string) ( $lv['label'] ?? '' ) ) === 'username' && ! empty( $lv['value'] ) ) {
						$h = (string) $lv['value'];
						break;
					}
				}
				if ( $h === '' ) {
					foreach ( $e['label_values'] as $lv ) {
						if ( is_array( $lv ) && strtolower( (string) ( $lv['label'] ?? '' ) ) === 'url' && ! empty( $lv['value'] ) ) {
							$h = $from_href( (string) $lv['value'] );
							break;
						}
					}
				}
			}
			if ( $h === '' ) { $h = (string) ( $e['title'] ?? '' ); }
			$h = strtolower( trim( ltrim( $h, '@' ) ) );
			if ( preg_match( '/^[a-z0-9._]{1,30}$/', $h ) && ! in_array( $h, [ 'followers', 'following', 'follow', 'remove' ], true ) ) {
				$out[] = [ $h, $ts ];
			}
		}
		return $out;
	}

	/**
	 * Incremental sync of Instagram daily exports from Google Drive into aq_task_sync.
	 * Instagram's first Drive export is a full baseline; subsequent daily folders carry incremental
	 * followers_N.json / pending_follow_requests.json / recently_unfollowed_profiles.json deltas and a
	 * full current following.json. Each folder ID is imported once and cached in ig_drive_state.json.
	 */
	public static function sync_ig_drive( int $uid, bool $force = false ): bool {
		if ( $uid <= 0 || ! TaskSync::available() ) { return false; }
		$u = get_userdata( $uid );
		if ( ! $u || ( strtolower( (string) $u->user_nicename ) !== self::FOLLOWS_ADMIN_SLUG && strtolower( (string) $u->user_login ) !== self::FOLLOWS_ADMIN_SLUG ) ) { return false; }
		$chk_key  = 'aq_ig_drive_chk_' . $uid;
		$lock_key = 'aq_ig_drive_lck_' . $uid;
		if ( ! $force && get_transient( $chk_key ) ) { return false; }
		if ( get_transient( $lock_key ) ) { return false; }
		set_transient( $lock_key, 1, 90 );
		try {
			$folders = self::drive_list_folder( self::IG_DRIVE_FOLDER );
			set_transient( $chk_key, time(), 2 * HOUR_IN_SECONDS );
			if ( ! $folders ) { return false; }
			usort( $folders, static function ( $a, $b ) { return strcmp( $a['name'], $b['name'] ); } );
			$st_blob       = TaskSync::read_blob( $uid, 'ig_drive_state.json' );
			$st            = is_array( $st_blob['data'] ?? null ) ? $st_blob['data'] : [];
			$imported      = is_array( $st['imported'] ?? null ) ? $st['imported'] : [];
			$followers_map = [];
			foreach ( (array) ( $st['followers'] ?? [] ) as $h ) {
				if ( is_string( $h ) && $h !== '' ) { $followers_map[ $h ] = true; }
			}
			$following_list = is_array( $st['following'] ?? null ) ? array_values( $st['following'] ) : [];
			$pending_at     = is_array( $st['pending_at'] ?? null ) ? $st['pending_at'] : [];
			$unfollowed_at  = is_array( $st['unfollowed_at'] ?? null ) ? $st['unfollowed_at'] : [];
			$latest_at_ms   = isset( $st['latest_at_ms'] ) ? (int) $st['latest_at_ms'] : 0;

			$changed = false;
			foreach ( $folders as $fld ) {
				$fid = (string) $fld['id'];
				if ( isset( $imported[ $fid ] ) ) { continue; }
				$top  = self::drive_list_folder( $fid );
				$conn = null;
				foreach ( $top as $t ) {
					if ( strtolower( $t['name'] ) === 'connections' ) { $conn = $t['id']; break; }
				}
				if ( ! $conn ) { continue; }
				$sub    = self::drive_list_folder( $conn );
				$ff_dir = null;
				foreach ( $sub as $s ) {
					if ( strtolower( $s['name'] ) === 'followers_and_following' ) { $ff_dir = $s['id']; break; }
				}
				if ( ! $ff_dir ) { continue; }
				$files = self::drive_list_folder( $ff_dir );
				if ( ! $files ) { continue; }
				$max_ts = 0;
				if ( preg_match( '/(20\d{2}-\d{2}-\d{2})/', $fld['name'], $dm ) ) {
					$dts = strtotime( $dm[1] . ' 16:00:00 UTC' );
					if ( $dts ) { $max_ts = (int) $dts; }
				}
				foreach ( $files as $file ) {
					$fn     = strtolower( $file['name'] );
					$is_fo  = (bool) preg_match( '/^followers(_\d+)?\.json$/', $fn );
					$is_fg  = ( $fn === 'following.json' );
					$is_pe  = ( $fn === 'pending_follow_requests.json' );
					$is_un  = ( $fn === 'recently_unfollowed_profiles.json' );
					if ( ! $is_fo && ! $is_fg && ! $is_pe && ! $is_un ) { continue; }
					$dl = wp_remote_get( 'https://drive.usercontent.google.com/download?id=' . rawurlencode( $file['id'] ) . '&export=download', [ 'timeout' => 25 ] );
					if ( is_wp_error( $dl ) || wp_remote_retrieve_response_code( $dl ) !== 200 ) { continue; }
					$entries = self::parse_ig_export_entries( (string) wp_remote_retrieve_body( $dl ) );
					if ( $is_fo ) {
						foreach ( $entries as [ $h, $ts ] ) { $followers_map[ $h ] = true; if ( $ts > $max_ts ) { $max_ts = $ts; } }
					} elseif ( $is_fg ) {
						$fg_seen = [];
						foreach ( $entries as [ $h, $ts ] ) { $fg_seen[ $h ] = true; if ( $ts > $max_ts ) { $max_ts = $ts; } }
						if ( $fg_seen ) { $following_list = array_keys( $fg_seen ); }
					} elseif ( $is_pe ) {
						foreach ( $entries as [ $h, $ts ] ) {
							if ( $ts >= (int) ( $pending_at[ $h ] ?? 0 ) ) { $pending_at[ $h ] = $ts; }
							if ( $ts > $max_ts ) { $max_ts = $ts; }
						}
					} elseif ( $is_un ) {
						foreach ( $entries as [ $h, $ts ] ) {
							if ( $ts >= (int) ( $unfollowed_at[ $h ] ?? 0 ) ) { $unfollowed_at[ $h ] = $ts; }
							if ( $ts > $max_ts ) { $max_ts = $ts; }
						}
					}
				}
				if ( $max_ts > 0 && $max_ts * 1000 > $latest_at_ms ) {
					$latest_at_ms = $max_ts * 1000;
				}
				$imported[ $fid ] = $fld['name'];
				$changed          = true;
			}
			if ( ! $changed && ! $force ) { return false; }
			if ( ! $followers_map && ! $following_list ) { return false; }
			if ( $latest_at_ms <= 0 ) { $latest_at_ms = time() * 1000; }
			$fg_set         = array_flip( $following_list );
			$active_pending = [];
			foreach ( $pending_at as $h => $ts ) {
				if ( ! isset( $fg_set[ $h ] ) && (int) $ts > (int) ( $unfollowed_at[ $h ] ?? 0 ) ) {
					$active_pending[] = (string) $h;
				}
			}
			$followers_list = array_keys( $followers_map );
			TaskSync::write_blob( $uid, 'ig_drive_state.json', (string) wp_json_encode( [
				'imported'      => $imported,
				'followers'     => $followers_list,
				'following'     => $following_list,
				'pending_at'    => $pending_at,
				'unfollowed_at' => $unfollowed_at,
				'latest_at_ms'  => $latest_at_ms,
			] ) );
			TaskSync::write_blob( $uid, 'ig_followers.json', (string) wp_json_encode( [
				'at'       => $latest_at_ms,
				'header'   => count( $followers_list ),
				'complete' => true,
				'read'     => count( $followers_list ),
				'handles'  => $followers_list,
			] ) );
			TaskSync::write_blob( $uid, 'ig_following.json', (string) wp_json_encode( [
				'at'       => $latest_at_ms,
				'header'   => -1,
				'complete' => true,
				'read'     => count( $following_list ),
				'handles'  => $following_list,
				'pending'  => $active_pending,
			] ) );
			return true;
		} finally {
			delete_transient( $lock_key );
		}
	}

	/** POST outreach/alumni/ig-sync — force-pull new daily exports from Google Drive and return ig_sync. */
	public static function ig_sync_rest( $req ) {
		$uid = Rest::uid();
		self::sync_ig_drive( $uid, true );
		self::load_ig_sync( false );
		return self::$ig_sync;
	}

	private static function load_ig_sync( bool $allow_auto = true ) {
		$uid = Rest::uid();
		if ( $uid && $allow_auto && ! get_transient( 'aq_ig_drive_chk_' . $uid ) ) {
			self::sync_ig_drive( $uid, false );
		}
		$f = $uid ? self::parse_ig_blob( TaskSync::read_blob( $uid, 'ig_followers.json' ) ) : null;
		$g = $uid ? self::parse_ig_blob( TaskSync::read_blob( $uid, 'ig_following.json' ) ) : null;
		if ( $uid && $allow_auto && ( ! $f || ! $g ) ) {
			if ( self::sync_ig_drive( $uid, true ) ) {
				$f = self::parse_ig_blob( TaskSync::read_blob( $uid, 'ig_followers.json' ) );
				$g = self::parse_ig_blob( TaskSync::read_blob( $uid, 'ig_following.json' ) );
			}
		}
		self::$ig_followers    = $f ? $f['set'] : null;
		self::$ig_followers_ts = $f ? (int) $f['updated'] : 0;
		self::$ig_following    = $g ? $g['set'] : null;
		self::$ig_pending      = $g ? $g['pending_set'] : null;
		$now                   = time();
		$stale                 = ! $f || ! $g || ( $now - $f['updated'] > 2 * DAY_IN_SECONDS ) || ( $now - $g['updated'] > 2 * DAY_IN_SECONDS );
		self::$ig_sync         = [
			'followers_at'    => $f ? $f['at'] : null,
			'following_at'    => $g ? $g['at'] : null,
			'followers_count' => $f ? $f['count'] : 0,
			'following_count' => $g ? $g['count'] : 0,
			'pending_count'   => $g ? (int) ( $g['pending_count'] ?? 0 ) : 0,
			'stale'           => $stale,
		];
	}

	private static function ig_follow_state( $handle, $followed_at, $attempts = 0 ) {
		$in_f   = $handle !== '' && self::$ig_followers !== null && isset( self::$ig_followers[ $handle ] );
		$in_g   = $handle !== '' && self::$ig_following !== null && isset( self::$ig_following[ $handle ] );
		$in_p   = $handle !== '' && self::$ig_pending !== null && isset( self::$ig_pending[ $handle ] );
		$has_fa = ! empty( $followed_at );
		if ( $in_f ) {
			return [
				'status'        => ( $has_fa || $in_g || $in_p ) ? 'mutual' : 'follows_you',
				'followed_at'   => $has_fa ? $followed_at : null,
				'pending_until' => null,
			];
		}
		$fa_ts  = $has_fa ? self::parse_utc_ts( (string) $followed_at ) : 0;
		$win    = self::pending_window( $attempts ?: 1 );
		$p_ts   = $fa_ts > 0 ? ( $fa_ts + $win ) : 0;
		$in_win = $p_ts > 0 && time() < $p_ts;
		if ( $in_g ) {
			return [
				'status'        => $in_win ? 'pending' : 'following',
				'followed_at'   => $has_fa ? $followed_at : null,
				'pending_until' => $in_win ? gmdate( 'Y-m-d\TH:i:s\Z', $p_ts ) : null,
			];
		}
		if ( $in_p || $in_win ) {
			return [
				'status'        => 'pending',
				'followed_at'   => $has_fa ? $followed_at : null,
				'pending_until' => $in_win ? gmdate( 'Y-m-d\TH:i:s\Z', $p_ts ) : null,
			];
		}
		return [ 'status' => 'not_followed', 'followed_at' => null, 'pending_until' => null ];
	}
	private static function ig_follow_status( $handle, $followed_at, $attempts = 0 ) { return self::ig_follow_state( $handle, $followed_at, $attempts )['status']; }

	// 1.25.12 Follow (Arash 2026-10-23): per admin user, in user meta (survives reloads and devices): {alumni id: followed_at UTC}.
	// 1.25.37: that shared map is legacy. The live state is PF_FOLLOW_META: {alumni id: {platform: followed_at UTC}}.
	const FOLLOW_META = 'aq_alumni_follows';
	const PF_FOLLOW_META    = 'aq_alumni_pf_follows';
	const PF_ATTEMPTS_META = 'aq_alumni_pf_attempts';
	const PF_BACKFILL_FLAG  = 'aq_alumni_pf_follows_v1';
	private static $pf_bf_done = []; private static $ig_followers_ts = 0; private static function pf_attempts( $uid = 0 ) { $uid = $uid ?: get_current_user_id(); if ( $uid <= 0 ) { return []; } $m = get_user_meta( $uid, self::PF_ATTEMPTS_META, true ); return is_array( $m ) ? $m : []; } private static function follow_attempts_for( $id, $pf ) { $m = self::pf_attempts()[ (int) $id ] ?? []; return ( is_array( $m ) && $pf !== '' && isset( $m[ $pf ] ) ) ? max( 0, (int) $m[ $pf ] ) : 0; } private static function pending_window( $attempts ) { return 7 * DAY_IN_SECONDS * ( 1 << min( max( (int) $attempts - 1, 0 ), 6 ) ); } private static function parse_utc_ts( $s ) { $s = trim( (string) $s ); if ( $s === '' ) { return 0; } $ts = preg_match( '/(Z|[+-]\d{2}:?\d{2}|UTC)$/i', $s ) ? strtotime( $s ) : strtotime( $s . ' UTC' ); return $ts ? (int) $ts : 0; }

	/** The current user's legacy shared follows: [id => 'Y-m-d H:i:s' UTC]. Used only to migrate. */
	private static function follows() {
		$m = get_user_meta( get_current_user_id(), self::FOLLOW_META, true );
		return is_array( $m ) ? $m : [];
	}

	/** Current user's per-platform follows: [id => [platform => 'Y-m-d H:i:s' UTC]]. Backfills once. */
	private static function pf_follows( $uid = 0 ) {
		$uid = $uid ?: get_current_user_id();
		if ( $uid <= 0 ) { return []; }
		self::pf_backfill( $uid );
		$m = get_user_meta( $uid, self::PF_FOLLOW_META, true );
		return is_array( $m ) ? $m : [];
	}

	/** followed_at for one person on one platform, or null. Empty $pf → any platform (first). */
	private static function followed_at_for( $id, $pf ) {
		$m = self::pf_follows()[ (int) $id ] ?? [];
		if ( ! is_array( $m ) ) { return null; }
		if ( $pf === '' ) { return $m ? (string) reset( $m ) : null; }
		return isset( $m[ $pf ] ) && is_string( $m[ $pf ] ) ? $m[ $pf ] : null;
	}

	/**
	 * Pure merge of legacy shared + LinkedIn maps into the per-platform shape (tested in tools/test-alumni-pf-follows.php).
	 * Existing per-platform timestamps are kept. Shared follows are copied onto every non-LinkedIn
	 * platform the person had at migration time; LinkedIn comes from the LinkedIn map.
	 *
	 * @param array $legacy_shared [id => timestamp]
	 * @param array $legacy_li     [id => timestamp]
	 * @param array $keys_by_id    [id => [platform, ...]]
	 * @param array $existing      [id => [platform => timestamp]]
	 */
	public static function merge_pf_follows( array $legacy_shared, array $legacy_li, array $keys_by_id, array $existing = [] ) {
		$out = $existing;
		foreach ( $legacy_li as $id => $at ) {
			$id = (int) $id;
			if ( $id <= 0 || ! is_string( $at ) || $at === '' ) { continue; }
			if ( ! isset( $out[ $id ] ) || ! is_array( $out[ $id ] ) ) { $out[ $id ] = []; }
			if ( ! isset( $out[ $id ]['linkedin'] ) ) { $out[ $id ]['linkedin'] = $at; }
		}
		foreach ( $legacy_shared as $id => $at ) {
			$id = (int) $id;
			if ( $id <= 0 || ! is_string( $at ) || $at === '' ) { continue; }
			$keys = $keys_by_id[ $id ] ?? [];
			if ( ! isset( $out[ $id ] ) || ! is_array( $out[ $id ] ) ) { $out[ $id ] = []; }
			foreach ( $keys as $pf ) {
				$pf = strtolower( preg_replace( '/[^a-z0-9_]/', '', (string) $pf ) );
				if ( $pf === '' || $pf === 'linkedin' ) { continue; }
				if ( ! isset( $out[ $id ][ $pf ] ) ) { $out[ $id ][ $pf ] = $at; }
			}
		}
		foreach ( $out as $id => $m ) {
			if ( ! is_array( $m ) || ! $m ) { unset( $out[ $id ] ); }
		}
		return $out;
	}

	// 1.25.38 (Arash 2026-11-22: reset Outreach Follow for people who do not follow artafather back on Instagram).
	// Live state is per-platform (aq_alumni_pf_follows). These helpers are pure and tested in tools/test-alumni-follow-reset.php.
	const FOLLOWS_ADMIN_SLUG = 'artafather';
	const FOLLOWS_TS_RE      = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';

	/**
	 * Clear one platform on the given alumni ids in a per-platform follow map.
	 * Never touches other platforms (including linkedin) or other ids. Refuses linkedin: returns $map unchanged.
	 */
	public static function pf_clear_ids( array $map, array $ids, $platform ) {
		$pf = strtolower( preg_replace( '/[^a-z0-9_]/', '', (string) $platform ) );
		if ( $pf === '' || $pf === 'linkedin' ) { return $map; }
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id <= 0 || ! isset( $map[ $id ] ) || ! is_array( $map[ $id ] ) ) { continue; }
			unset( $map[ $id ][ $pf ] );
			if ( ! $map[ $id ] ) { unset( $map[ $id ] ); }
		}
		return $map;
	}

	/**
	 * Restore one platform's followed_at on the given ids (original timestamps kept).
	 * $items is [id => 'Y-m-d H:i:s'] or a list of {id, followed_at}. Other platforms are left alone. Refuses linkedin.
	 */
	public static function pf_restore_ids( array $map, array $items, $platform ) {
		$pf = strtolower( preg_replace( '/[^a-z0-9_]/', '', (string) $platform ) );
		if ( $pf === '' || $pf === 'linkedin' ) { return $map; }
		foreach ( self::follows_item_pairs( $items ) as $id => $at ) {
			if ( ! isset( $map[ $id ] ) || ! is_array( $map[ $id ] ) ) { $map[ $id ] = []; }
			$map[ $id ][ $pf ] = $at;
		}
		return $map;
	}

	/** Normalise {id, followed_at} lists or [id => timestamp] maps; invalid timestamps are dropped. @return array [id => 'Y-m-d H:i:s'] */
	public static function follows_item_pairs( array $items ) {
		$out = [];
		$is_list = $items && array_keys( $items ) === range( 0, count( $items ) - 1 );
		if ( $is_list ) {
			foreach ( $items as $it ) {
				if ( ! is_array( $it ) ) { continue; }
				$id = (int) ( $it['id'] ?? 0 );
				$at = (string) ( $it['followed_at'] ?? '' );
				if ( $id > 0 && preg_match( self::FOLLOWS_TS_RE, $at ) ) { $out[ $id ] = $at; }
			}
		} else {
			foreach ( $items as $id => $at ) {
				$id = (int) $id;
				$at = is_array( $at ) ? (string) ( $at['followed_at'] ?? '' ) : (string) $at;
				if ( $id > 0 && preg_match( self::FOLLOWS_TS_RE, $at ) ) { $out[ $id ] = $at; }
			}
		}
		return $out;
	}

	/** Remove ids from a legacy shared follow map (aq_alumni_follows). */
	public static function legacy_clear_ids( array $legacy, array $ids ) {
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id <= 0 ) { continue; }
			unset( $legacy[ $id ], $legacy[ (string) $id ] );
		}
		return $legacy;
	}

	/** Restore ids into a legacy shared follow map with their original timestamps. */
	public static function legacy_restore_ids( array $legacy, array $items ) {
		foreach ( self::follows_item_pairs( $items ) as $id => $at ) { $legacy[ $id ] = $at; }
		return $legacy;
	}

	/** One-time per user: copy legacy shared + LinkedIn follow maps into PF_FOLLOW_META. Idempotent. */
	private static function pf_backfill( $uid ) {
		global $wpdb;
		$uid = (int) $uid;
		if ( $uid <= 0 || isset( self::$pf_bf_done[ $uid ] ) ) { return; }
		self::$pf_bf_done[ $uid ] = true;
		if ( get_user_meta( $uid, self::PF_BACKFILL_FLAG, true ) ) { return; }
		$legacy_shared = get_user_meta( $uid, self::FOLLOW_META, true );
		$legacy_li     = get_user_meta( $uid, self::LI_FOLLOW_META, true );
		$existing      = get_user_meta( $uid, self::PF_FOLLOW_META, true );
		$legacy_shared = is_array( $legacy_shared ) ? $legacy_shared : [];
		$legacy_li     = is_array( $legacy_li ) ? $legacy_li : [];
		$existing      = is_array( $existing ) ? $existing : [];
		$ids = array_values( array_unique( array_map( 'intval', array_merge( array_keys( $legacy_shared ), array_keys( $legacy_li ) ) ) ) );
		$keys_by_id = [];
		if ( $ids ) {
			$in   = implode( ',', $ids );
			$rows = (array) $wpdb->get_results( 'SELECT id, profiles FROM ' . self::t() . " WHERE id IN ({$in})", ARRAY_A );
			foreach ( $rows as $r ) {
				$pr = json_decode( (string) $r['profiles'], true );
				$keys_by_id[ (int) $r['id'] ] = is_array( $pr ) ? array_keys( $pr ) : [];
			}
		}
		$merged = self::merge_pf_follows( $legacy_shared, $legacy_li, $keys_by_id, $existing );
		if ( $merged !== $existing ) { update_user_meta( $uid, self::PF_FOLLOW_META, $merged ); }
		update_user_meta( $uid, self::PF_BACKFILL_FLAG, gmdate( 'Y-m-d H:i:s' ) );
	}

	/** Schema migrate hook (1.25.37 / schema 1.90.2): backfill every admin who has any follow map. */
	public static function migrate_pf_follows() {
		global $wpdb;
		$keys = [ self::FOLLOW_META, self::LI_FOLLOW_META, self::PF_FOLLOW_META ];
		$in   = implode( ',', array_map( function ( $k ) use ( $wpdb ) { return $wpdb->prepare( '%s', $k ); }, $keys ) );
		$uids = array_values( array_unique( array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key IN ({$in})" ) ) ) );
		foreach ( $uids as $uid ) { self::pf_backfill( $uid ); }
	}

	// 1.25.23 LinkedIn Follow (Arash 2026-10-30: "linkedin to have its own separate follow button since it has lower weekly limit").
	// LinkedIn gets its own per-user state and a ROLLING 7-day quota; the shared Follow no longer opens or counts LinkedIn.
	// Nothing is automated: the button only opens the public profile URL in the admin's own browser and records the click.
	const LI_FOLLOW_META = 'aq_alumni_li_follows';      // {alumni id: followed_at UTC}
	const LI_LOG_META    = 'aq_alumni_li_follow_log';   // [UTC 'Y-m-d H:i:s', ...] every LinkedIn follow click, last 7 days (unfollow does NOT refund)
	const LI_CAP_OPTION  = 'aq_alumni_li_weekly_cap';   // site option; default below, 0 = LinkedIn follows off
	const LI_CAP_DEFAULT = 80;
	const LI_WINDOW_S    = 7 * DAY_IN_SECONDS;

	private static function li_follows() {
		$uid = get_current_user_id();
		self::li_backfill( $uid );
		$m = get_user_meta( $uid, self::LI_FOLLOW_META, true );
		return is_array( $m ) ? $m : [];
	}

	// 1.25.25 (Arash 2026-10-30: "the ones that previously were followed should also have the linkedin followed"):
	// ONE-TIME per admin user. Every pre-split shared follow (followed before 1.25.24 went live) of a row that has a LinkedIn
	// profile is copied into aq_alumni_li_follows with the SAME followed_at. Never written to the log, so it never counts
	// against the weekly cap. Guarded by a per-user flag (the follow state itself is per user); idempotent (keeps existing).
	const LI_BACKFILL_FLAG = 'aq_alumni_li_backfill_v1';
	const SPLIT_LIVE_UTC   = '2026-10-30 17:30:00';
	private static $li_bf_done = [];

	private static function li_backfill( $uid ) {
		global $wpdb;
		if ( $uid <= 0 || isset( self::$li_bf_done[ $uid ] ) ) { return; }
		self::$li_bf_done[ $uid ] = true;
		if ( get_user_meta( $uid, self::LI_BACKFILL_FLAG, true ) ) { return; }
		$legacy = array_filter( self::follows(), function ( $t ) { return is_string( $t ) && $t < self::SPLIT_LIVE_UTC; } );
		$m = get_user_meta( $uid, self::LI_FOLLOW_META, true ); $m = is_array( $m ) ? $m : [];
		$n = 0;
		if ( $legacy ) {
			$ids  = implode( ',', array_map( 'intval', array_keys( $legacy ) ) );
			$rows = (array) $wpdb->get_results( 'SELECT id, profiles FROM ' . self::t() . " WHERE id IN ({$ids})", ARRAY_A );
			foreach ( $rows as $r ) {
				$pr = json_decode( (string) $r['profiles'], true );
				$id = (int) $r['id'];
				if ( ! isset( $m[ $id ] ) && self::is_linkedin_url( (string) ( $pr['linkedin']['url'] ?? '' ) ) ) { $m[ $id ] = $legacy[ $id ]; $n++; }
			}
			if ( $n ) { update_user_meta( $uid, self::LI_FOLLOW_META, $m ); }
		}
		update_user_meta( $uid, self::LI_BACKFILL_FLAG, gmdate( 'Y-m-d H:i:s' ) . ' n=' . $n );
	}

	/** https URL on linkedin.com or a locale subdomain (tr.linkedin.com, www.), any path (/in/, /pub/). */
	public static function is_linkedin_url( $u ) {
		$h = strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) );
		return in_array( strtolower( (string) wp_parse_url( $u, PHP_URL_SCHEME ) ), [ 'http', 'https' ], true )
			&& (bool) preg_match( '/(^|\.)linkedin\.com$/', $h );
	}

	/** The LinkedIn weekly cap: the option if set, else the default; `aq_alumni_li_weekly_cap` filter last. Clamped 0..500. */
	public static function li_cap() {
		$v = get_option( self::LI_CAP_OPTION, '' );
		$c = ( $v === '' || $v === false ) ? self::LI_CAP_DEFAULT : (int) $v;
		return max( 0, min( 500, (int) apply_filters( 'aq_alumni_li_weekly_cap', $c ) ) );
	}

	/** This user's LinkedIn follow clicks inside the rolling window (pruned). */
	private static function li_log() {
		$l   = get_user_meta( get_current_user_id(), self::LI_LOG_META, true );
		$cut = gmdate( 'Y-m-d H:i:s', time() - self::LI_WINDOW_S );
		return array_values( array_filter( is_array( $l ) ? $l : [], function ( $t ) use ( $cut ) { return is_string( $t ) && $t > $cut; } ) );
	}

	/** {cap, used, remaining, resets_at|null} — resets_at = when the oldest click in the window falls out (UTC). */
	private static function li_quota( $log = null ) {
		$log = $log ?? self::li_log();
		sort( $log );
		$cap = self::li_cap(); $used = count( $log );
		return [ 'cap' => $cap, 'used' => $used, 'remaining' => max( 0, $cap - $used ),
			'resets_at' => $log ? gmdate( 'Y-m-d H:i:s', strtotime( $log[0] . ' UTC' ) + self::LI_WINDOW_S ) : null ];
	}

	/** GET outreach/alumni/linkedin-quota -> {cap, used, remaining, resets_at}. */
	public static function li_quota_rest( $req ) { return self::li_quota(); }

	/** POST outreach/alumni/linkedin-quota {cap} -> quota. Sets the site-wide LinkedIn weekly cap (0..500). */
	public static function li_cap_rest( $req ) {
		update_option( self::LI_CAP_OPTION, (string) max( 0, min( 500, Rest::pint( $req, 'cap' ) ) ), false );
		return self::li_quota();
	}

	/** POST outreach/alumni/follow {id, follow: bool, platform: required} -> {id, platform, followed_at|null, li_followed_at?, quota?}.
	 *  1.25.37: platform is required; state is stored per platform. LinkedIn keeps its own lock, click log and li_follows row (kept in sync). */
	public static function follow( $req ) {
		global $wpdb;
		$id = Rest::pint( $req, 'id' );
		$row = $id ? $wpdb->get_row( $wpdb->prepare( 'SELECT id, profiles FROM ' . self::t() . ' WHERE id = %d', $id ), ARRAY_A ) : null;
		if ( ! $row ) { return new \WP_Error( 'not_found', 'no such person', 404 ); }
		$pf = sanitize_key( (string) Rest::p( $req, 'platform' ) );
		if ( $pf === '' || ! preg_match( '/^[a-z0-9_]{1,40}$/', $pf ) ) { return new \WP_Error( 'platform', 'platform is required', 400 ); }
		$pr = json_decode( (string) $row['profiles'], true );
		$pr = is_array( $pr ) ? $pr : [];
		if ( $pf === 'linkedin' ) {
			if ( ! self::is_linkedin_url( (string) ( $pr['linkedin']['url'] ?? '' ) ) ) { return new \WP_Error( 'no_linkedin', 'this person has no LinkedIn profile', 400 ); }
		} elseif ( empty( $pr[ $pf ]['url'] ) ) {
			return new \WP_Error( 'no_profile', 'this person has no ' . $pf . ' profile', 400 );
		}
		$on  = rest_sanitize_boolean( Rest::p( $req, 'follow', true ) );
		$uid = get_current_user_id();
		$at  = null;
		$quota = null;
		if ( $pf === 'linkedin' ) {
			// Serialize this user's LinkedIn follows (two fast clicks / two tabs must not both take the last slot):
			// a MySQL named lock around the read-modify-write of the two user-meta rows; the meta cache is dropped so we read fresh.
			$lock = 'aq_li_follow_' . $uid;
			if ( ! (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) { return new \WP_Error( 'busy', 'try again', 503 ); }
			try {
				wp_cache_delete( $uid, 'user_meta' );
				$m = self::li_follows(); $log = self::li_log();
				if ( $on && ! isset( $m[ $id ] ) ) {
					// 1.25.26: no refusal past the weekly number; the click is still logged so the counter stays as a soft display.
					$m[ $id ] = $log[] = gmdate( 'Y-m-d H:i:s' );
				} elseif ( ! $on ) { unset( $m[ $id ] ); }
				update_user_meta( $uid, self::LI_FOLLOW_META, $m );
				update_user_meta( $uid, self::LI_LOG_META, array_slice( $log, -1000 ) ); // pruned to 7 days by li_log(); hard bound too
				$at = $m[ $id ] ?? null;
				$quota = self::li_quota( $log );
			} finally {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
		wp_cache_delete( $uid, 'user_meta' );
		$map = self::pf_follows( $uid ); $attempts_map = self::pf_attempts( $uid ); $attempts = isset( $attempts_map[ $id ][ $pf ] ) ? max( 0, (int) $attempts_map[ $id ][ $pf ] ) : 0; $pending_until = null;
		if ( $on ) {
			if ( ! isset( $map[ $id ] ) || ! is_array( $map[ $id ] ) ) { $map[ $id ] = []; }
			$existing = $map[ $id ][ $pf ] ?? null; $expired = $pf === 'instagram' && $existing && ( ( $ets = self::parse_utc_ts( $existing ) ) <= 0 || time() >= $ets + self::pending_window( $attempts ) ); $map[ $id ][ $pf ] = ( ! $existing || $expired ) ? ( $at ?: gmdate( 'Y-m-d H:i:s' ) ) : $existing; if ( ! isset( $attempts_map[ $id ] ) || ! is_array( $attempts_map[ $id ] ) ) { $attempts_map[ $id ] = []; } $attempts++; $attempts_map[ $id ][ $pf ] = $attempts; update_user_meta( $uid, self::PF_ATTEMPTS_META, $attempts_map ); if ( $pf === 'instagram' && ( $ts = self::parse_utc_ts( $map[ $id ][ $pf ] ) ) ) { $pending_until = gmdate( 'Y-m-d H:i:s', $ts + self::pending_window( $attempts ) ); }
			$at = $map[ $id ][ $pf ];
		} else {
			if ( isset( $map[ $id ][ $pf ] ) ) { unset( $map[ $id ][ $pf ] ); }
			if ( isset( $map[ $id ] ) && ! $map[ $id ] ) { unset( $map[ $id ] ); }
			$at = null;
		}
		update_user_meta( $uid, self::PF_FOLLOW_META, $map );
		$out = [ 'id' => $id, 'platform' => $pf, 'followed_at' => $at, 'follow_status' => $on ? ( $pf === 'instagram' ? 'pending' : 'followed' ) : 'not_followed', 'follow_attempts' => $attempts, 'pending_until' => $pending_until ];
		if ( $pf === 'linkedin' ) { $out['li_followed_at'] = $at; $out['quota'] = $quota; }
		return $out;
	}

	/** WHERE clause + args from ?year=&department=&platform=&platforms=a,b,email&country=&location=&q= */
	private static function where( $req ) {
		global $wpdb;
		$w = [ '1=1' ]; $a = [];
		// 1.25.22 (Arash 2026-10-29: "every person must show Est. GPA, or else not be in the list"): people without an estimated GPA are
		// HIDDEN by default (rows stay in the table, nothing is deleted). ?with_no_gpa=1 shows them too (the tab's small toggle).
		if ( (string) Rest::p( $req, 'with_no_gpa' ) !== '1' ) { $w[] = 'gpa IS NOT NULL'; }
		if ( $y = Rest::pint( $req, 'year' ) ) { $w[] = 'grad_year = %d'; $a[] = $y; }
		if ( ( $d = sanitize_text_field( (string) Rest::p( $req, 'department' ) ) ) !== '' ) { $w[] = 'department = %s'; $a[] = $d; }
		if ( ( $c = sanitize_text_field( (string) Rest::p( $req, 'country' ) ) ) !== '' ) { $w[] = 'country = %s'; $a[] = $c; }
		// ?location= (1.25.19): free text against the self-stated location, city and country.
		if ( ( $lq = trim( sanitize_text_field( (string) Rest::p( $req, 'location' ) ) ) ) !== '' ) {
			$ll = '%' . $wpdb->esc_like( mb_substr( $lq, 0, 100 ) ) . '%';
			$w[] = '(location LIKE %s OR city LIKE %s OR country LIKE %s)'; array_push( $a, $ll, $ll, $ll );
		}
		$pf = sanitize_key( (string) Rest::p( $req, 'platform' ) );
		if ( $pf === 'any' ) { $w[] = 'n_profiles > 0'; }
		elseif ( $pf !== '' && $pf !== 'email' && preg_match( '/^[a-z0-9_]{1,40}$/', $pf ) ) { $w[] = 'platforms LIKE %s'; $a[] = '%,' . $pf . ',%'; }
		// 1.25.13 multi-select (Arash 2026-10-23): ?platforms=linkedin,instagram,email -> rows with ALL of them (AND).
		// Absent/empty = no filter (everyone). (1.25.11 was ANY/OR.) 1.25.33: any sanitised platform key, not only the shipped list.
		$sel = array_values( array_unique( array_filter( array_map( 'sanitize_key', explode( ',', (string) Rest::p( $req, 'platforms' ) ) ) ) ) );
		$sel = array_values( array_filter( $sel, function ( $k ) { return $k === 'email' || preg_match( '/^[a-z0-9_]{1,40}$/', $k ); } ) );
		foreach ( $sel as $k ) {
			if ( $k === 'email' ) { $w[] = self::HAS_EMAIL; }
			else { $w[] = 'platforms LIKE %s'; $a[] = '%,' . $k . ',%'; }
		}
		// ?followed=1 / 0: people the current admin follows / does not follow. 1.25.37: when ?platform= is set, that platform only.
		$fo = (string) Rest::p( $req, 'followed' );
		if ( ( $fo === '1' || $fo === '0' ) && self::$view_pf !== 'instagram' ) {
			$view = sanitize_key( (string) Rest::p( $req, 'platform' ) );
			$view = ( $view !== '' && $view !== 'email' && preg_match( '/^[a-z0-9_]{1,40}$/', $view ) ) ? $view : '';
			$ids = [];
			foreach ( self::pf_follows() as $aid => $m ) {
				if ( ! is_array( $m ) || ! $m ) { continue; }
				if ( $view === '' || isset( $m[ $view ] ) ) { $ids[] = (int) $aid; }
			}
			$ids = array_values( array_unique( array_filter( $ids ) ) );
			if ( $fo === '1' ) { $w[] = $ids ? 'id IN (' . implode( ',', $ids ) . ')' : '1=0'; }
			elseif ( $ids ) { $w[] = 'id NOT IN (' . implode( ',', $ids ) . ')'; }
		}
		elseif ( in_array( $fo, [ 'pending', 'following', 'mutual', 'follows_you' ], true ) || ( ( $fo === '1' || $fo === '0' ) && self::$view_pf === 'instagram' ) ) {
			if ( self::$view_pf !== 'instagram' ) { $w[] = '1=0'; }
			else {
				$ig_rows = (array) $wpdb->get_results( 'SELECT id, profiles FROM ' . self::t() . " WHERE platforms LIKE '%,instagram,%'", ARRAY_A );
				$ids     = [];
				foreach ( $ig_rows as $ir ) {
					$ip    = json_decode( (string) $ir['profiles'], true );
					$ih    = is_array( $ip ) && isset( $ip['instagram']['url'] ) ? strtolower( self::handle_from( 'instagram', (string) $ip['instagram']['url'] ) ) : '';
					$st    = self::ig_follow_status( $ih, self::followed_at_for( (int) $ir['id'], 'instagram' ), self::follow_attempts_for( (int) $ir['id'], 'instagram' ) );
					$match = $fo === '1'
						? ( $st === 'pending' || $st === 'following' || $st === 'mutual' )
						: ( $fo === '0' ? $st === 'not_followed' : $st === $fo );
					if ( $match ) { $ids[] = (int) $ir['id']; }
				}
				$w[] = $ids ? 'id IN (' . implode( ',', $ids ) . ')' : '1=0';
			}
		}
		if ( ( $q = trim( sanitize_text_field( (string) Rest::p( $req, 'q' ) ) ) ) !== '' ) {
			$like = '%' . $wpdb->esc_like( mb_substr( $q, 0, 100 ) ) . '%';
			$w[] = '(full_name LIKE %s OR employer LIKE %s OR headline LIKE %s)'; array_push( $a, $like, $like, $like );
		}
		return [ implode( ' AND ', $w ), $a ];
	}

	/** A row with at least one confident email (1.87.0 emails JSON, or the older single public_email). */
	const HAS_EMAIL = "((emails IS NOT NULL AND emails NOT IN ('', '[]')) OR public_email <> '')";

	/** The scan's final-roster order (2026-10-23): youngest class first, then department, then name. */
	const ORDER = 'grad_year DESC, department ASC, full_name ASC, id ASC';

	/** ?sort= (1.25.20, Arash 2026-10-29): the DEFAULT is estimated GPA high to low with people who have none last; the id tie-break keeps
	 *  the cursor (an offset) stable. 'class' is the previous order. */
	const ORDERS = [
		'year_gpa_desc' => 'grad_year DESC, (gpa IS NULL) ASC, gpa DESC, full_name ASC, id ASC',
			'gpa_desc' => '(gpa IS NULL) ASC, gpa DESC, grad_year DESC, department ASC, full_name ASC, id ASC',
		'gpa_asc'  => '(gpa IS NULL) ASC, gpa ASC, grad_year DESC, department ASC, full_name ASC, id ASC',
		'class'    => self::ORDER,
		'name'     => 'full_name ASC, grad_year DESC, department ASC, id ASC',
		// 1.25.33: blanks last (NULL counts). follow_ratio_desc: 0-followers with a known following
		// count sort first as maximum (follow_ratio_inf=1) and are flagged in the API; other blanks last.
		'followers_total_desc' => '(followers_total IS NULL) ASC, followers_total DESC, grad_year DESC, department ASC, full_name ASC, id ASC',
		'followers_max_desc'   => '(followers_max IS NULL) ASC, followers_max DESC, grad_year DESC, department ASC, full_name ASC, id ASC',
		'following_total_desc' => '(following_total IS NULL) ASC, following_total DESC, grad_year DESC, department ASC, full_name ASC, id ASC',
		'follow_ratio_desc'    => '(CASE WHEN follow_ratio IS NULL AND IFNULL(follow_ratio_inf,0)=0 THEN 1 ELSE 0 END) ASC, follow_ratio_inf DESC, follow_ratio DESC, grad_year DESC, department ASC, full_name ASC, id ASC',
		// 1.25.34: GPA × (following/followers). Blanks last. followers=0 with a known following
		// count is flagged and sorts as maximum (then higher GPA first); finite scores high to low.
		'gpa_follow_score_desc' => '(CASE WHEN gpa IS NULL OR (follow_ratio IS NULL AND IFNULL(follow_ratio_inf,0)=0) THEN 1 ELSE 0 END) ASC, IFNULL(follow_ratio_inf,0) DESC, (gpa * follow_ratio) DESC, gpa DESC, grad_year DESC, department ASC, full_name ASC, id ASC',
	];

	/** The ORDER BY for ?sort= (unknown or absent = gpa_desc). Only ever one of the constants above
	 *  (or a sanitised per-platform JSON path for followers_platform), never raw user text. */
	public static function order( $req ) {
		$s = sanitize_key( (string) Rest::p( $req, 'sort' ) );
		$pf = sanitize_key( (string) Rest::p( $req, 'platform' ) );
		if ( $s === 'followers_platform' ) {
			$sp = sanitize_key( (string) Rest::p( $req, 'sort_platform' ) );
			if ( preg_match( '/^[a-z0-9_]{1,40}$/', (string) $sp ) ) { $pf = $sp; }
			$s = 'followers_total_desc';
		}
		if ( $pf !== '' && $pf !== 'email' && preg_match( '/^[a-z0-9_]{1,40}$/', $pf )
			&& in_array( $s, [ 'followers_total_desc', 'followers_max_desc', 'following_total_desc', 'follow_ratio_desc', 'gpa_follow_score_desc' ], true ) ) {
			return self::platform_order( $pf, $s );
		}
		return self::ORDERS[ $s ] ?? self::ORDERS['year_gpa_desc'];
	}

	/** ORDER BY for the selected platform's own counts (JSON paths; $pf is a sanitised key). */
	private static function platform_order( $pf, $sort ) {
		$fol  = "CAST(JSON_EXTRACT(profiles, '$.{$pf}.followers') AS UNSIGNED)";
		$fing = "CAST(JSON_EXTRACT(profiles, '$.{$pf}.following') AS UNSIGNED)";
		$has_fol  = "JSON_EXTRACT(profiles, '$.{$pf}.followers') IS NOT NULL";
		$has_fing = "JSON_EXTRACT(profiles, '$.{$pf}.following') IS NOT NULL";
		$blank_ratio = "(CASE WHEN NOT {$has_fol} AND NOT {$has_fing} THEN 1 WHEN {$has_fol} AND {$fol} = 0 AND {$has_fing} THEN 0 WHEN NOT {$has_fol} OR NOT {$has_fing} THEN 1 ELSE 0 END)";
		$inf = "(CASE WHEN {$has_fol} AND {$fol} = 0 AND {$has_fing} THEN 1 ELSE 0 END)";
		$ratio = "({$fing} / NULLIF({$fol}, 0))";
		$tie = 'grad_year DESC, department ASC, full_name ASC, id ASC';
		if ( $sort === 'following_total_desc' ) {
			return "(JSON_EXTRACT(profiles, '$.{$pf}.following') IS NULL) ASC, {$fing} DESC, {$tie}";
		}
		if ( $sort === 'follow_ratio_desc' ) {
			return "{$blank_ratio} ASC, {$inf} DESC, {$ratio} DESC, {$tie}";
		}
		if ( $sort === 'gpa_follow_score_desc' ) {
			return "(CASE WHEN gpa IS NULL THEN 1 ELSE {$blank_ratio} END) ASC, {$inf} DESC, (gpa * {$ratio}) DESC, gpa DESC, {$tie}";
		}
		// followers_total_desc and followers_max_desc: one account, so they are the same.
		return "(JSON_EXTRACT(profiles, '$.{$pf}.followers') IS NULL) ASC, {$fol} DESC, {$tie}";
	}

	/** The ?platform= key when it names a real social network (not 'any' or 'email'). */
	private static function view_platform( $req ) {
		$pf = sanitize_key( (string) Rest::p( $req, 'platform' ) );
		return ( $pf !== '' && $pf !== 'any' && $pf !== 'email' && preg_match( '/^[a-z0-9_]{1,40}$/', $pf ) ) ? $pf : '';
	}

	/** GET outreach/alumni — highest estimated GPA first by default (?sort=gpa_desc|gpa_asc|class|name, self::ORDERS); ?cursor= is an opaque offset (0 = first page) + the filtered total. */
	public static function list( $req ) {
		global $wpdb;
		self::$view_pf = self::view_platform( $req );
if ( self::$view_pf === 'instagram' ) { self::load_ig_sync(); } else { self::reset_ig_sync(); }
		[ $w, $a ] = self::where( $req );
		$total  = (int) $wpdb->get_var( $a ? $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t() . " WHERE {$w}", $a ) : 'SELECT COUNT(*) FROM ' . self::t() . " WHERE {$w}" );
		$cursor = max( 0, Rest::pint( $req, 'cursor' ) );
		$sql    = 'SELECT * FROM ' . self::t() . " WHERE {$w} ORDER BY " . self::order( $req ) . ' LIMIT %d OFFSET %d';
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $a, [ self::PER_PAGE, $cursor ] ) ), ARRAY_A );
		$next   = count( $rows ) === self::PER_PAGE ? $cursor + self::PER_PAGE : 0;
		$out = [ 'items' => array_map( [ self::class, 'out' ], $rows ), 'next' => $next, 'total' => $total ]; 
if ( self::$view_pf === 'instagram' ) { $out['ig_sync'] = self::$ig_sync; }
return $out;
	}

	/** GET outreach/alumni/facets — the unique values of each filterable column (≤1000 each) + platform counts. */
	public static function facets() {
		global $wpdb;
		$t = self::t(); $out = [];
		foreach ( [ 'grad_year' => 'years', 'department' => 'departments', 'country' => 'countries' ] as $col => $key ) {
			$out[ $key ] = array_map( function ( $r ) use ( $col ) { return [ 'value' => $col === 'grad_year' ? (int) $r['v'] : $r['v'], 'n' => (int) $r['n'] ]; },
				(array) $wpdb->get_results( "SELECT {$col} AS v, COUNT(*) AS n FROM {$t} WHERE {$col} <> '' AND {$col} IS NOT NULL GROUP BY {$col} ORDER BY {$col}" . ( $col === 'grad_year' ? ' DESC' : '' ) . " LIMIT " . self::FACET_MAX, ARRAY_A ) );
		}
		$out['platforms'] = [];
		$seen = [];
		foreach ( (array) $wpdb->get_col( "SELECT platforms FROM {$t} WHERE gpa IS NOT NULL AND platforms <> ''" ) as $csv ) {
			foreach ( array_filter( explode( ',', (string) $csv ) ) as $pf ) {
				$pf = sanitize_key( $pf );
				if ( $pf === '' ) { continue; }
				$seen[ $pf ] = ( $seen[ $pf ] ?? 0 ) + 1;
			}
		}
		foreach ( array_merge( self::PLATFORMS, array_keys( $seen ) ) as $pf ) {
			if ( isset( $out['platforms'][ $pf ] ) ) { continue; }
			$out['platforms'][ $pf ] = (int) ( $seen[ $pf ] ?? 0 );
		}
		$out['with_email'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE gpa IS NOT NULL AND " . self::HAS_EMAIL );
		$out['total']     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE gpa IS NOT NULL" );   // the visible list (people with an estimated GPA)
		$out['with_any']  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE gpa IS NOT NULL AND n_profiles > 0" );
		$out['with_gpa']  = $out['total'];
		$out['without_gpa'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE gpa IS NULL" );   // hidden unless ?with_no_gpa=1
		$out['synced_at'] = (string) $wpdb->get_var( "SELECT MAX(updated_at) FROM {$t}" );
		return $out;
	}

	/** GET outreach/alumni/export — the filtered set as CSV, formula-guarded. */
	public static function export( $req ) {
		global $wpdb;
		self::$view_pf = self::view_platform( $req );
		if ( self::$view_pf === 'instagram' ) { self::load_ig_sync(); } else { self::reset_ig_sync(); }
		[ $w, $a ] = self::where( $req );
		$sql  = 'SELECT * FROM ' . self::t() . " WHERE {$w} ORDER BY " . self::order( $req ) . ' LIMIT 100000';
		$rows = (array) $wpdb->get_results( $a ? $wpdb->prepare( $sql, $a ) : $sql, ARRAY_A );
		$pfs = self::PLATFORMS;
		foreach ( $rows as $r ) {
			foreach ( array_keys( json_decode( (string) $r['profiles'], true ) ?: [] ) as $pf ) {
				$pf = sanitize_key( $pf );
				if ( $pf && ! in_array( $pf, $pfs, true ) ) { $pfs[] = $pf; }
			}
		}
		$cols = array_merge( [ 'full_name', 'grad_year', 'department', 'employer', 'headline', 'city', 'country', 'location', 'location_source', 'gpa', 'followers_total', 'followers_max', 'following_total', 'follow_ratio', 'public_email', 'email_source', 'emails' ], array_merge( ... array_map( function ( $p ) { return [ $p . '_url', $p . '_followers', $p . '_following' ]; }, $pfs ) ) );
		$cell = function ( $v ) {
			$v = (string) $v;
			if ( $v !== '' && strpbrk( $v[0], "=+-@\t\r" ) !== false ) { $v = "'" . $v; }
			return '"' . str_replace( '"', '""', $v ) . '"';
		};
		$lines = [ implode( ',', $cols ) ];
		foreach ( $rows as $r ) {
			$p = json_decode( (string) $r['profiles'], true ) ?: [];
			$vals = [];
			$em = json_decode( (string) ( $r['emails'] ?? '' ), true ) ?: [];
			$r['emails'] = implode( '; ', array_map( function ( $e ) { return ( $e['email'] ?? '' ) . ' (' . ( $e['source'] ?? '' ) . ')'; }, is_array( $em ) ? $em : [] ) );
			foreach ( $cols as $c ) {
				if ( substr( $c, -4 ) === '_url' ) { $vals[] = $cell( $p[ substr( $c, 0, -4 ) ]['url'] ?? '' ); }
				elseif ( substr( $c, -10 ) === '_followers' ) { $vals[] = $cell( $p[ substr( $c, 0, -10 ) ]['followers'] ?? '' ); }
				elseif ( substr( $c, -10 ) === '_following' ) { $vals[] = $cell( $p[ substr( $c, 0, -10 ) ]['following'] ?? '' ); }
				else { $vals[] = $cell( $r[ $c ] ?? '' ); }
			}
			$lines[] = implode( ',', $vals );
		}
		return [ 'filename' => 'artasearch-' . gmdate( 'Ymd' ) . '.csv', 'rows' => count( $rows ), 'csv' => "\xEF\xBB\xBF" . implode( "\r\n", $lines ) . "\r\n" ];
	}

	/**
	 * POST outreach/alumni/to-queue {id, platforms[]} — copy chosen profiles into the Outreach review
	 * queue as pending (Outreach::upsert never changes an existing row's status). Only platforms the
	 * queue knows are copied; ResearchGate and YouTube are not request-based and are skipped.
	 */
	public static function to_queue( $req ) {
		global $wpdb;
		$id  = Rest::pint( $req, 'id' );
		$row = $id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE id = %d', $id ), ARRAY_A ) : null;
		if ( ! $row ) { return new \WP_Error( 'not_found', 'no such alumnus', 404 ); }
		$want = array_map( 'sanitize_key', (array) Rest::p( $req, 'platforms', [] ) );
		$p    = json_decode( (string) $row['profiles'], true ) ?: [];
		$out  = [ 'inserted' => 0, 'updated' => 0, 'skipped' => [] ];
		foreach ( $p as $pf => $info ) {
			if ( $want && ! in_array( $pf, $want, true ) ) { continue; }
			$handle = self::handle_from( $pf, (string) ( $info['url'] ?? '' ) );
			if ( ! in_array( $pf, Outreach::PLATFORMS, true ) || $handle === '' ) { $out['skipped'][] = $pf; continue; }
			$clean = Outreach::clean( [
				'platform' => $pf, 'handle' => $handle, 'profile_url' => $info['url'], 'full_name' => $row['full_name'],
				'tagline' => trim( $row['department'] . ' · Bilkent ' . $row['grad_year'] ), 'photo' => '',
				'source' => 'artasearch',
			] );
			if ( is_wp_error( $clean ) ) { $out['skipped'][] = $pf; continue; }
			$out[ Outreach::upsert( $clean, null, [] ) ]++;
		}
		return $out;
	}

	// ── Photos (1.25.9, operator 2026-10-23) ─────────────────────────────────────────────────────
	// The scan box downloads the picture of a HIGH-confidence matched account (Instagram > LinkedIn >
	// Facebook > GitHub) at collection time and sends it base64 with {sha1, platform, profile_url,
	// fetched_at}. It is stored like an Outreach zip photo (Outreach::store_photo: content-checked,
	// re-encoded, metadata-free JPEG in the secret uploads dir; the row keeps only an "aqo:" token) and
	// served to admins only by outreach/alumni/photo/<id>. CDN URLs are never stored or hotlinked.
	const PHOTO_PLATFORMS = [ 'instagram', 'linkedin', 'facebook', 'github' ];
	const PHOTO_B64_MAX   = 1048576; // 1 MB of base64 per photo

	/** Apply one ingest record's photo to row $id. 'kept' | 'stored' | 'cleared' | 'need' | WP_Error. */
	private static function photo_apply( $id, array $r, array $profiles ) {
		global $wpdb;
		$cur  = $wpdb->get_row( $wpdb->prepare( 'SELECT photo, photo_meta FROM ' . self::t() . ' WHERE id = %d', $id ), ARRAY_A ) ?: [ 'photo' => '', 'photo_meta' => '' ];
		$meta = json_decode( (string) $cur['photo_meta'], true ) ?: [];
		$p    = $r['photo'] ?? null;
		$drop = function () use ( $cur ) { if ( preg_match( Outreach::PHOTO_RE, (string) $cur['photo'] ) ) { $f = Outreach::photo_path( $cur['photo'] ); if ( $f && is_file( $f ) ) { @unlink( $f ); } } };
		if ( ! is_array( $p ) ) { // no photo in the record: the scan box has none (or the account was removed) -> clear
			if ( $cur['photo'] === '' && ! $meta ) { return 'kept'; }
			$drop(); $wpdb->update( self::t(), [ 'photo' => '', 'photo_meta' => null ], [ 'id' => $id ] ); return 'cleared';
		}
		$pf  = sanitize_key( (string) ( $p['platform'] ?? '' ) );
		$sha = strtolower( (string) ( $p['sha1'] ?? '' ) );
		$url = in_array( $pf, self::PHOTO_PLATFORMS, true ) ? self::clean_url( $pf, $p['profile_url'] ?? '' ) : '';
		if ( $url === '' || ! preg_match( '/^[0-9a-f]{40}$/', $sha ) ) { return new \WP_Error( 'photo', 'photo needs platform, profile_url and sha1' ); }
		$norm = function ( $u ) { return rtrim( strtolower( rawurldecode( (string) $u ) ), '/' ); };
		if ( ! isset( $profiles[ $pf ] ) || $norm( $profiles[ $pf ]['url'] ) !== $norm( $url ) ) { return new \WP_Error( 'photo', 'photo must come from the row\'s matched ' . $pf . ' account' ); }
		$have = preg_match( Outreach::PHOTO_RE, (string) $cur['photo'] ) && is_file( Outreach::photo_path( $cur['photo'] ) );
		if ( $have && ( $meta['sha1'] ?? '' ) === $sha && $norm( $meta['profile_url'] ?? '' ) === $norm( $url ) ) { return 'kept'; }
		$b64 = (string) ( $p['b64'] ?? '' );
		if ( $b64 === '' ) { return 'need'; }
		if ( strlen( $b64 ) > self::PHOTO_B64_MAX ) { return new \WP_Error( 'photo', 'photo over 1 MB' ); }
		$bytes = base64_decode( $b64, true );
		if ( $bytes === false || sha1( $bytes ) !== $sha ) { return new \WP_Error( 'photo', 'photo bytes do not match sha1' ); }
		$tok = Outreach::store_photo( $bytes );
		if ( is_wp_error( $tok ) ) { return $tok; }
		$drop();
		$fa = preg_match( '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', (string) ( $p['fetched_at'] ?? '' ) ) ? (string) $p['fetched_at'] : gmdate( 'Y-m-d' );
		$wpdb->update( self::t(), [ 'photo' => $tok, 'photo_meta' => wp_json_encode( [ 'sha1' => $sha, 'platform' => $pf, 'profile_url' => $url, 'fetched_at' => $fa ] ) ], [ 'id' => $id ] );
		return 'stored';
	}

	/** GET outreach/alumni/photo/<id> — the stored picture, admins only (route 'outreach'); <img> passes ?_wpnonce=. */
	public static function photo( $req ) {
		global $wpdb;
		$tok = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT photo FROM ' . self::t() . ' WHERE id = %d', (int) $req['id'] ) );
		$f   = Outreach::photo_path( $tok );
		if ( ! $f || ! is_file( $f ) ) { return new \WP_Error( 'not_found', 'no photo', 404 ); }
		nocache_headers();
		header( 'Content-Type: image/jpeg' );
		header( 'Content-Length: ' . filesize( $f ) );
		header( 'Cache-Control: private, no-store, max-age=0' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
		header( "Content-Security-Policy: default-src 'none'" );
		readfile( $f );
		exit;
	}

	/** Delete rows by id, with their stored photos. */
	private static function delete_ids( array $ids ) {
		global $wpdb;
		$n = 0;
		foreach ( array_chunk( array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ), 200 ) as $ch ) {
			$in = implode( ',', $ch );
			foreach ( (array) $wpdb->get_col( 'SELECT photo FROM ' . self::t() . " WHERE id IN ({$in})" ) as $tok ) {
				$f = Outreach::photo_path( $tok ); if ( $f && is_file( $f ) ) { @unlink( $f ); }
			}
			$n += (int) $wpdb->query( 'DELETE FROM ' . self::t() . " WHERE id IN ({$in})" );
		}
		return $n;
	}

	/** The account handle from a profile URL's first meaningful path segment ('' when unknown). */
	public static function handle_from( $platform, $url ) {
		$path  = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$parts = $path === '' ? [] : explode( '/', $path );
		if ( $platform === 'linkedin' ) { return ( $parts[0] ?? '' ) === 'in' ? rawurldecode( $parts[1] ?? '' ) : ''; }
		if ( $platform === 'facebook' && ( $parts[0] ?? '' ) === 'profile.php' ) {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
			return isset( $q['id'] ) ? preg_replace( '/\D/', '', (string) $q['id'] ) : '';
		}
		$h = rawurldecode( $parts[0] ?? '' );
		return preg_match( '/^[A-Za-z0-9._-]{1,100}$/', $h ) ? $h : '';
	}

	/** POST outreach/alumni/ingest — the scan box. See the class comment for every guard. */
	public static function ingest( $req ) {
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '0';
		$audit = function ( $result ) use ( $ip ) {
			if ( class_exists( '\\AQ\\Watchdog' ) ) { Watchdog::note( "alumni/ingest {$result} ip={$ip}" ); }
		};
		$reply = function ( $body, $status ) {
			$res = new \WP_REST_Response( $body, $status );
			$res->header( 'Cache-Control', 'no-store' );
			return $res;
		};
		$want = (string) Secrets::get( self::TOKEN );
		if ( strlen( $want ) < 32 ) { return $reply( [ 'error' => 'not_found' ], 404 ); } // closed until configured
		$https = is_ssl() || ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && strtolower( (string) $_SERVER['HTTP_X_FORWARDED_PROTO'] ) === 'https' );
		if ( ! $https && ! ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ) { $audit( 'fail:insecure' ); return $reply( [ 'error' => 'https_required' ], 403 ); }
		if ( Rest::throttle( 'alumni_ingest', 60, HOUR_IN_SECONDS ) ) {
			// 1.25.14: the throttle is a fixed clock-hour window, so tell the scan box exactly when it reopens.
			$audit( 'fail:rate' );
			$ra  = HOUR_IN_SECONDS - ( time() % HOUR_IN_SECONDS );
			$res = $reply( [ 'error' => 'rate_limited', 'retry_after' => $ra ], 429 );
			$res->header( 'Retry-After', (string) $ra );
			return $res;
		}
		$got = (string) $req->get_header( 'x_aq_alumni_token' );
		if ( $got === '' ) { $audit( 'fail:no-token' ); return $reply( [ 'error' => 'unauthorized' ], 401 ); }
		if ( ! hash_equals( $want, $got ) ) { $audit( 'fail:bad-token' ); return $reply( [ 'error' => 'forbidden' ], 403 ); }
		if ( strlen( (string) $req->get_body() ) > self::BODY_MAX ) { return $reply( [ 'error' => 'too_large', 'message' => 'body over 2 MB' ], 413 ); }
		$body = (array) $req->get_json_params();
		$list = isset( $body['alumni'] ) && is_array( $body['alumni'] ) ? array_values( $body['alumni'] ) : null;
		if ( $list === null && ( isset( $body['prune'] ) || isset( $body['verify'] ) || isset( $body['dump'] ) || isset( $body['delete'] ) || isset( $body['gpa'] ) || isset( $body['follows'] ) ) ) { $list = []; }
		if ( $list === null ) { return $reply( [ 'error' => 'alumni', 'message' => '{alumni:[…]} required' ], 400 ); }
		if ( count( $list ) > self::ROWS_MAX ) { return $reply( [ 'error' => 'too_many', 'message' => 'max 500 rows per request' ], 413 ); }
		// One shot (1.25.2): rows written under the 1.25.0 name-only key carry no '|' — drop them so the
		// name|department key does not leave stale duplicates. The scan box re-sends the full set.
		$out = [ 'inserted' => 0, 'updated' => 0, 'errors' => [] ];
		if ( get_option( 'aq_alumni_key_v2' ) !== '1' ) {
			global $wpdb;
			$out['purged_v1'] = (int) $wpdb->query( 'DELETE FROM ' . self::t() . " WHERE name_key NOT LIKE '%|%'" );
			update_option( 'aq_alumni_key_v2', '1', false );
		}
		foreach ( $list as $i => $r ) {
			$row = is_array( $r ) ? self::clean( $r ) : new \WP_Error( 'item', 'not an object' );
			if ( is_wp_error( $row ) ) { $out['errors'][] = [ 'row' => $i, 'error' => $row->get_error_message() ]; continue; }
			$which = self::upsert( $row );
			if ( is_wp_error( $which ) ) { $out['errors'][] = [ 'row' => $i, 'error' => $which->get_error_message() ]; continue; }
			$out[ $which ]++;
			global $wpdb;
			$rid = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::t() . ' WHERE name_key = %s AND grad_year = %d', $row['name_key'], $row['grad_year'] ) );
			$ph  = $rid ? self::photo_apply( $rid, $r, json_decode( $row['profiles'], true ) ?: [] ) : 'kept';
			if ( is_wp_error( $ph ) ) { $out['errors'][] = [ 'row' => $i, 'error' => $ph->get_error_message() ]; }
			else { $out[ 'photo_' . $ph ] = ( $out[ 'photo_' . $ph ] ?? 0 ) + 1; if ( $ph === 'need' ) { $out['need_photo'][] = $i; } }
		}
		// Read-back (1.25.8): {verify:[{full_name,department,grad_year},…]} (max 500) answers what the site now stores for those
		// keys — platforms + profile URLs and email count only — so the scan box can confirm a sync landed. Same token as ingest.
		if ( isset( $body['verify'] ) && is_array( $body['verify'] ) ) {
			global $wpdb;
			$out['verify'] = [];
			foreach ( array_slice( $body['verify'], 0, self::ROWS_MAX ) as $k ) {
				if ( ! is_array( $k ) || ( $k['full_name'] ?? '' ) === '' ) { continue; }
				$nk  = self::name_key( mb_substr( sanitize_text_field( (string) $k['full_name'] ), 0, 255 ), mb_substr( sanitize_text_field( (string) ( $k['department'] ?? '' ) ), 0, 120 ) );
				$got = $wpdb->get_row( $wpdb->prepare( 'SELECT profiles, emails, photo, photo_meta, location, gpa, updated_at FROM ' . self::t() . ' WHERE name_key = %s AND grad_year = %d', $nk, (int) ( $k['grad_year'] ?? 0 ) ), ARRAY_A );
				$pm  = $got ? ( json_decode( (string) $got['photo_meta'], true ) ?: null ) : null;
				$pf  = $got ? ( json_decode( (string) $got['profiles'], true ) ?: [] ) : [];
				$em  = $got ? ( json_decode( (string) ( $got['emails'] ?? '' ), true ) ?: [] ) : [];
				$out['verify'][] = [
					'key'        => $nk,
					'found'      => (bool) $got,
					'profiles'   => array_map( function ( $p ) { return (string) ( $p['url'] ?? '' ); }, is_array( $pf ) ? $pf : [] ),
					'n_emails'   => is_array( $em ) ? count( $em ) : 0,
					'photo'      => $pm && is_file( Outreach::photo_path( (string) $got['photo'] ) ) ? [ 'sha1' => $pm['sha1'] ?? '', 'platform' => $pm['platform'] ?? '' ] : null,
					'location'   => $got ? (string) ( $got['location'] ?? '' ) : null,
					'gpa'        => $got ? self::gpa_out( $got['gpa'] ?? null ) : null,
					'updated_at' => $got ? $got['updated_at'] : null,
				];
			}
		}
		// GPA-only update (1.25.20): {gpa:[{full_name,department,grad_year,gpa|null},…]} (max 500) sets ONLY the estimated GPA of the rows with
		// those keys (a number 0-4.5, else NULL) and touches nothing else, not even updated_at, so a backfill never needs the whole record.
		if ( isset( $body['gpa'] ) && is_array( $body['gpa'] ) ) {
			global $wpdb;
			$out['gpa_updated'] = 0; $out['gpa_missing'] = 0;
			foreach ( array_slice( $body['gpa'], 0, self::ROWS_MAX ) as $k ) {
				if ( ! is_array( $k ) || ( $k['full_name'] ?? '' ) === '' ) { continue; }
				$nk = self::name_key( mb_substr( sanitize_text_field( (string) $k['full_name'] ), 0, 255 ), mb_substr( sanitize_text_field( (string) ( $k['department'] ?? '' ) ), 0, 120 ) );
				$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::t() . ' WHERE name_key = %s AND grad_year = %d', $nk, (int) ( $k['grad_year'] ?? 0 ) ) );
				if ( ! $id ) { $out['gpa_missing']++; continue; }
				$g = $k['gpa'] ?? null;
				$wpdb->update( self::t(), [ 'gpa' => ( is_numeric( $g ) && (float) $g >= 0 && (float) $g <= 4.5 ) ? round( (float) $g, 2 ) : null ], [ 'id' => $id ] );
				$out['gpa_updated']++;
			}
		}
		// Backup read (1.25.9): {dump:{offset,limit<=500}} -> every column except the photo token, plus row counts per year.
		if ( isset( $body['dump'] ) && is_array( $body['dump'] ) ) {
			global $wpdb;
			$off = max( 0, (int) ( $body['dump']['offset'] ?? 0 ) ); $lim = min( self::ROWS_MAX, max( 1, (int) ( $body['dump']['limit'] ?? self::ROWS_MAX ) ) );
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' ORDER BY id ASC LIMIT %d OFFSET %d', $lim, $off ), ARRAY_A );
			foreach ( $rows as &$dr ) { $dr['photo'] = preg_match( Outreach::PHOTO_RE, (string) $dr['photo'] ) ? 'private' : (string) $dr['photo']; }
			unset( $dr );
			$out['dump']  = $rows;
			$out['total'] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::t() );
			$out['years'] = array_map( function ( $y ) { return [ 'year' => (int) $y['grad_year'], 'n' => (int) $y['n'] ]; }, (array) $wpdb->get_results( 'SELECT grad_year, COUNT(*) AS n FROM ' . self::t() . ' GROUP BY grad_year ORDER BY grad_year DESC', ARRAY_A ) );
		}
		// Explicit removal (1.25.9, operator 2026-10-23 "I don't want to see the old data"): {delete:{ids:[…<=500], confirm:'delete-rows'}}.
		if ( isset( $body['delete'] ) && is_array( $body['delete'] ) ) {
			$ids = isset( $body['delete']['ids'] ) && is_array( $body['delete']['ids'] ) ? $body['delete']['ids'] : [];
			if ( ( $body['delete']['confirm'] ?? '' ) !== 'delete-rows' || count( $ids ) < 1 || count( $ids ) > self::ROWS_MAX ) {
				$out['errors'][] = [ 'row' => 'delete', 'error' => 'delete needs confirm:"delete-rows" and 1-500 ids' ];
			} else { $out['deleted'] = self::delete_ids( $ids ); }
		}
		// Full replace per year (1.25.3): {prune:{year:Y, keep:[{full_name,department},…]}} deletes that year's
		// rows whose key is not in keep. Sent once, after every batch of the year has been upserted.
		if ( isset( $body['prune'] ) && is_array( $body['prune'] ) ) {
			$py   = (int) ( $body['prune']['year'] ?? 0 );
			$keep = isset( $body['prune']['keep'] ) && is_array( $body['prune']['keep'] ) ? $body['prune']['keep'] : [];
			if ( $py < 1986 || $py > 2100 || count( $keep ) < 1 || count( $keep ) > 5000 ) {
				$out['errors'][] = [ 'row' => 'prune', 'error' => 'prune needs a year and 1-5000 keep entries' ];
			} else {
				global $wpdb;
				$keys = [];
				foreach ( $keep as $k ) {
					if ( is_array( $k ) && ( $k['full_name'] ?? '' ) !== '' ) {
						$keys[ self::name_key( mb_substr( sanitize_text_field( (string) $k['full_name'] ), 0, 255 ), mb_substr( sanitize_text_field( (string) ( $k['department'] ?? '' ) ), 0, 120 ) ) ] = 1; // same normalisation as clean()
					}
				}
				$have = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name_key FROM ' . self::t() . ' WHERE grad_year = %d', $py ), ARRAY_A );
				$drop = [];
				foreach ( (array) $have as $h ) { if ( ! isset( $keys[ $h['name_key'] ] ) ) { $drop[] = (int) $h['id']; } }
				if ( $keys && count( $drop ) <= max( 10, (int) ( 0.1 * count( (array) $have ) ) ) ) { // guard: a bad keep list may remove at most 10% of a year (min 10)
					self::delete_ids( $drop ); // 1.25.9: drops stored photos too
					$out['pruned'] = count( $drop );
				} else {
					$out['errors'][] = [ 'row' => 'prune', 'error' => 'refused: would delete ' . count( $drop ) . ' of ' . count( (array) $have ) ];
				}
			}
		}
		// 1.25.38: {follows:{op:list|clear|restore, user:'artafather', platform:'instagram', ...}} — token-auth only,
		// artafather's Instagram follow state (live: aq_alumni_pf_follows). Never touches LinkedIn or any other admin.
		if ( isset( $body['follows'] ) && is_array( $body['follows'] ) ) {
			$fo = self::follows_admin( $body['follows'] );
			if ( is_wp_error( $fo ) ) { $out['errors'][] = [ 'row' => 'follows', 'error' => $fo->get_error_message() ]; }
			else { $out['follows'] = $fo; }
		}
		$audit( "ok:{$out['inserted']}+{$out['updated']}" . ( isset( $out['pruned'] ) ? "-{$out['pruned']}" : '' ) );
		return $reply( $out, 200 );
	}

	/**
	 * Token-auth follow reset for the artafather account only (called from ingest).
	 * list: Instagram follows + handle. clear: confirm:'clear-follows', ids[]≤500. restore: confirm:'restore-follows', items[{id,followed_at}]≤500.
	 */
	private static function follows_admin( array $req ) {
		global $wpdb;
		$user = sanitize_key( (string) ( $req['user'] ?? '' ) );
		$pf   = sanitize_key( (string) ( $req['platform'] ?? '' ) );
		$op   = sanitize_key( (string) ( $req['op'] ?? '' ) );
		if ( $user !== self::FOLLOWS_ADMIN_SLUG ) { return new \WP_Error( 'follows', 'user must be ' . self::FOLLOWS_ADMIN_SLUG ); }
		if ( $pf !== 'instagram' ) { return new \WP_Error( 'follows', 'platform must be instagram' ); }
		$u = get_user_by( 'slug', self::FOLLOWS_ADMIN_SLUG );
		if ( ! $u ) { return new \WP_Error( 'follows', 'artafather account not found' ); }
		$uid = (int) $u->ID;
		self::pf_backfill( $uid );
		wp_cache_delete( $uid, 'user_meta' );
		$map = get_user_meta( $uid, self::PF_FOLLOW_META, true );
		$map = is_array( $map ) ? $map : [];
		$legacy = get_user_meta( $uid, self::FOLLOW_META, true );
		$legacy = is_array( $legacy ) ? $legacy : [];

		if ( $op === 'list' ) {
			$ids = [];
			foreach ( $map as $id => $m ) {
				$id = (int) $id;
				if ( $id > 0 && is_array( $m ) && isset( $m[ $pf ] ) && is_string( $m[ $pf ] ) && $m[ $pf ] !== '' ) { $ids[] = $id; }
			}
			$alumni = [];
			foreach ( array_chunk( $ids, 500 ) as $chunk ) {
				$in = implode( ',', array_map( 'intval', $chunk ) );
				foreach ( (array) $wpdb->get_results( 'SELECT id, full_name, grad_year, department, profiles FROM ' . self::t() . " WHERE id IN ({$in})", ARRAY_A ) as $r ) {
					$alumni[ (int) $r['id'] ] = $r;
				}
			}
			$items = [];
			foreach ( $ids as $id ) {
				$r   = $alumni[ $id ] ?? null;
				$pr  = $r ? ( json_decode( (string) $r['profiles'], true ) ?: [] ) : [];
				$url = is_array( $pr['instagram'] ?? null ) ? (string) ( $pr['instagram']['url'] ?? '' ) : '';
				$h   = $url !== '' ? strtolower( self::handle_from( 'instagram', $url ) ) : '';
				$leg = $legacy[ $id ] ?? $legacy[ (string) $id ] ?? null;
				$items[] = [
					'id' => $id,
					'full_name' => $r['full_name'] ?? '',
					'grad_year' => $r ? (int) $r['grad_year'] : 0,
					'department' => $r['department'] ?? '',
					'instagram_handle' => $h,
					'instagram_url' => $url,
					'followed_at' => (string) $map[ $id ][ $pf ],
					'legacy_followed_at' => is_string( $leg ) && $leg !== '' ? $leg : null,
					'platforms' => $map[ $id ],
				];
			}
			$n_any = 0;
			foreach ( $map as $m ) { if ( is_array( $m ) && $m ) { $n_any++; } }
			$off = max( 0, (int) ( $req['offset'] ?? 0 ) );
			$lim = min( 10000, max( 1, (int) ( $req['limit'] ?? 10000 ) ) );
			return [
				'user' => self::FOLLOWS_ADMIN_SLUG, 'platform' => $pf,
				'n' => count( $items ), 'n_any' => $n_any,
				'items' => array_slice( $items, $off, $lim ),
			];
		}

		if ( $op === 'clear' ) {
			$ids = isset( $req['ids'] ) && is_array( $req['ids'] ) ? array_values( array_unique( array_map( 'intval', $req['ids'] ) ) ) : [];
			$ids = array_values( array_filter( $ids, function ( $id ) { return $id > 0; } ) );
			if ( ( $req['confirm'] ?? '' ) !== 'clear-follows' || count( $ids ) < 1 || count( $ids ) > self::ROWS_MAX ) {
				return new \WP_Error( 'follows', 'clear needs confirm:"clear-follows" and 1-500 ids' );
			}
			$have = [];
			foreach ( $ids as $id ) {
				if ( isset( $map[ $id ][ $pf ] ) ) { $have[] = $id; }
			}
			$new = self::pf_clear_ids( $map, $have, $pf );
			update_user_meta( $uid, self::PF_FOLLOW_META, $new );
			update_user_meta( $uid, self::FOLLOW_META, self::legacy_clear_ids( $legacy, $have ) );
			// LinkedIn (aq_alumni_li_follows and platforms.linkedin) is never written here.
			return [ 'cleared' => count( $have ), 'missing' => count( $ids ) - count( $have ), 'ids' => $have ];
		}

		if ( $op === 'restore' ) {
			$raw = isset( $req['items'] ) && is_array( $req['items'] ) ? $req['items'] : [];
			$pairs = self::follows_item_pairs( $raw );
			if ( ( $req['confirm'] ?? '' ) !== 'restore-follows' || count( $pairs ) < 1 || count( $raw ) > self::ROWS_MAX ) {
				return new \WP_Error( 'follows', 'restore needs confirm:"restore-follows" and 1-500 items with followed_at' );
			}
			update_user_meta( $uid, self::PF_FOLLOW_META, self::pf_restore_ids( $map, $pairs, $pf ) );
			$legacy_items = [];
			foreach ( $raw as $it ) {
				if ( ! is_array( $it ) ) { continue; }
				$id = (int) ( $it['id'] ?? 0 );
				$at = (string) ( $it['legacy_followed_at'] ?? '' );
				if ( $id > 0 && preg_match( self::FOLLOWS_TS_RE, $at ) ) { $legacy_items[ $id ] = $at; }
			}
			if ( $legacy_items ) { update_user_meta( $uid, self::FOLLOW_META, self::legacy_restore_ids( $legacy, $legacy_items ) ); }
			return [ 'restored' => count( $pairs ), 'legacy_restored' => count( $legacy_items ), 'ids' => array_map( 'intval', array_keys( $pairs ) ) ];
		}

		return new \WP_Error( 'follows', 'op must be list, clear or restore' );
	}
}

