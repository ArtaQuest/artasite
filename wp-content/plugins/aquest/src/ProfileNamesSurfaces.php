<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Propagate untranslated LTR/RTL profile names (`name_ltr` / `name_rtl`) across feed, notebook,
 * challenge rankings, leaderboard, follow suggestions, and server-rendered document titles (issue #343).
 *
 * Keeps existing `name` fields untouched for backwards compatibility and enriches REST payloads
 * emitted by Notebook, Economy, Challenges, Search, Social, and Learn via `rest_post_dispatch`.
 */
final class ProfileNamesSurfaces {

	/** @var array<int,array{name_ltr:string,name_rtl:string}> per-request memo by uid */
	private static $pair_cache = [];

	/** @var array<string,array{name_ltr:string,name_rtl:string}|null> per-request memo by slug (including misses) */
	private static $slug_cache = [];

	/** Wire REST payload enrichment and locale-aware server document titles. */
	public static function hooks() {
		if ( ! function_exists( 'add_filter' ) ) {
			return;
		}
		add_filter( 'rest_post_dispatch', [ self::class, 'enrich_rest_response' ], 20, 3 );
		add_filter( 'document_title_parts', [ self::class, 'filter_document_title_parts' ], 20 );
	}

	/** Clear the per-request pair and slug caches (used by unit tests). */
	public static function reset_cache() {
		self::$pair_cache = [];
		self::$slug_cache = [];
	}

	/** Resolve the current active UI language code. */
	public static function active_lang() {
		if ( class_exists( '\\AQ\\I18n' ) && method_exists( '\\AQ\\I18n', 'current' ) ) {
			$code = (string) I18n::current();
			if ( '' !== $code ) {
				return $code;
			}
		}
		return 'en';
	}

	/** Resolve and memoise ProfileNames::pair() by user id or fallback slug (caching misses too). */
	public static function pair_for( $uid, $slug = '' ) {
		$uid      = (int) $uid;
		$slug_key = strtolower( trim( (string) $slug ) );
		if ( $uid > 0 && isset( self::$pair_cache[ $uid ] ) ) {
			return self::$pair_cache[ $uid ];
		}
		if ( $uid <= 0 && '' !== $slug_key && array_key_exists( $slug_key, self::$slug_cache ) ) {
			return self::$slug_cache[ $slug_key ];
		}
		$u = ( $uid > 0 && function_exists( 'get_userdata' ) ) ? get_userdata( $uid ) : null;
		if ( ! is_object( $u ) && '' !== $slug_key ) {
			if ( array_key_exists( $slug_key, self::$slug_cache ) ) {
				return self::$slug_cache[ $slug_key ];
			}
			if ( function_exists( 'get_user_by' ) ) {
				$s = trim( (string) $slug );
				$u = get_user_by( 'slug', $s );
				if ( ! is_object( $u ) ) {
					$u = get_user_by( 'login', $s );
				}
			}
		}
		if ( is_object( $u ) && isset( $u->ID ) ) {
			$uid = (int) $u->ID;
		}
		if ( $uid <= 0 ) {
			if ( '' !== $slug_key ) {
				self::$slug_cache[ $slug_key ] = null;
			}
			return null;
		}
		if ( isset( self::$pair_cache[ $uid ] ) ) {
			if ( '' !== $slug_key ) {
				self::$slug_cache[ $slug_key ] = self::$pair_cache[ $uid ];
			}
			return self::$pair_cache[ $uid ];
		}
		$pair = ProfileNames::pair( $uid, is_object( $u ) ? $u : null );
		self::$pair_cache[ $uid ] = $pair;
		if ( '' !== $slug_key ) {
			self::$slug_cache[ $slug_key ] = $pair;
		}
		return $pair;
	}

	/** Add `name_ltr` / `name_rtl` to an author or member card while preserving `name`. */
	public static function enrich_card( $card ) {
		if ( ! is_array( $card ) ) {
			return $card;
		}
		if ( array_key_exists( 'name_ltr', $card ) && array_key_exists( 'name_rtl', $card ) ) {
			return $card;
		}
		$uid  = isset( $card['id'] ) ? (int) $card['id'] : 0;
		$slug = isset( $card['slug'] ) ? (string) $card['slug'] : ( isset( $card['handle'] ) ? (string) $card['handle'] : '' );
		if ( $uid <= 0 && '' === $slug ) {
			return $card;
		}
		$pair = self::pair_for( $uid, $slug );
		if ( null === $pair ) {
			return $card;
		}
		$card['name_ltr'] = $pair['name_ltr'];
		$card['name_rtl'] = $pair['name_rtl'];
		return $card;
	}

	/** Enrich a notebook card or full notebook payload's author block. */
	public static function enrich_notebook( $nb ) {
		if ( ! is_array( $nb ) ) {
			return $nb;
		}
		if ( isset( $nb['author'] ) && is_array( $nb['author'] ) ) {
			$nb['author'] = self::enrich_card( $nb['author'] );
		}
		return $nb;
	}

	/** Enrich a notebook comment and its nested replies. */
	public static function enrich_comment( $c, $depth = 0 ) {
		if ( ! is_array( $c ) ) {
			return $c;
		}
		if ( isset( $c['author'] ) && is_array( $c['author'] ) ) {
			$c['author'] = self::enrich_card( $c['author'] );
		}
		if ( $depth < 2 && isset( $c['replies'] ) && is_array( $c['replies'] ) ) {
			$c['replies'] = array_map(
				static function ( $rep ) use ( $depth ) {
					return self::enrich_comment( $rep, $depth + 1 );
				},
				$c['replies']
			);
		}
		return $c;
	}

	/** Enrich a feed post (author, attached notebook, library work authors, repost, parent). */
	public static function enrich_post( $post, $depth = 0 ) {
		if ( ! is_array( $post ) ) {
			return $post;
		}
		if ( isset( $post['author'] ) && is_array( $post['author'] ) ) {
			$post['author'] = self::enrich_card( $post['author'] );
		}
		if ( isset( $post['nb'] ) && is_array( $post['nb'] ) ) {
			$post['nb'] = self::enrich_notebook( $post['nb'] );
		}
		if ( isset( $post['media'] ) && is_array( $post['media'] ) ) {
			foreach ( $post['media'] as $i => $m ) {
				if ( is_array( $m ) && isset( $m['work'] ) && is_array( $m['work'] ) && isset( $m['work']['author'] ) && is_array( $m['work']['author'] ) ) {
					$post['media'][ $i ]['work']['author'] = self::enrich_card( $m['work']['author'] );
				}
			}
		}
		if ( $depth < 2 ) {
			if ( isset( $post['repost'] ) && is_array( $post['repost'] ) ) {
				$post['repost'] = self::enrich_post( $post['repost'], $depth + 1 );
			}
			if ( isset( $post['parent'] ) && is_array( $post['parent'] ) ) {
				$post['parent'] = self::enrich_post( $post['parent'], $depth + 1 );
			}
		}
		return $post;
	}

	/** Enrich a challenge object's board entries (`board[].author`). */
	public static function enrich_challenge( $ch ) {
		if ( ! is_array( $ch ) ) {
			return $ch;
		}
		if ( isset( $ch['board'] ) && is_array( $ch['board'] ) ) {
			foreach ( $ch['board'] as $i => $entry ) {
				if ( is_array( $entry ) && isset( $entry['author'] ) && is_array( $entry['author'] ) ) {
					$ch['board'][ $i ]['author'] = self::enrich_card( $entry['author'] );
				}
			}
		}
		return $ch;
	}

	/** Enrich matching `/aq/v1/*` REST responses with `name_ltr` / `name_rtl`. */
	public static function enrich_rest_response( $response, $server, $request ) {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
			return $response;
		}
		if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) || ! method_exists( $response, 'set_data' ) ) {
			return $response;
		}
		if ( method_exists( $response, 'get_status' ) && (int) $response->get_status() >= 400 ) {
			return $response;
		}
		$route  = (string) $request->get_route();
		$prefix = '/' . trim( class_exists( '\\AQ\\Rest' ) ? Rest::NS : 'aq/v1', '/' ) . '/';
		if ( 0 !== strpos( $route, $prefix ) ) {
			return $response;
		}
		$sub  = substr( $route, strlen( $prefix ) );
		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}

		$changed = false;

		if ( 'posts' === $sub || 0 === strpos( $sub, 'posts/' ) || 'arta/replies' === $sub ) {
			if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
				$data['items'] = array_map( [ self::class, 'enrich_post' ], $data['items'] );
				$changed       = true;
			} elseif ( isset( $data['author'] ) && is_array( $data['author'] ) ) {
				$data    = self::enrich_post( $data );
				$changed = true;
			}
		} elseif ( preg_match( '#^notebooks/\d+/comments$#', $sub ) ) {
			if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
				$data['items'] = array_map( [ self::class, 'enrich_comment' ], $data['items'] );
				$changed       = true;
			} elseif ( isset( $data['author'] ) && is_array( $data['author'] ) ) {
				$data    = self::enrich_comment( $data );
				$changed = true;
			}
		} elseif ( 'notebooks' === $sub || 0 === strpos( $sub, 'notebooks/' ) || 'my/notebooks' === $sub || preg_match( '#^author/[^/]+/notebooks$#', $sub ) ) {
			if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
				$data['items'] = array_map( [ self::class, 'enrich_notebook' ], $data['items'] );
				$changed       = true;
			} elseif ( isset( $data['author'] ) && is_array( $data['author'] ) ) {
				$data    = self::enrich_notebook( $data );
				$changed = true;
			}
		} elseif ( 'leaderboard' === $sub || 'suggest/follow' === $sub || preg_match( '#^courses/\d+/rankings$#', $sub ) ) {
			if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
				$data['items'] = array_map( [ self::class, 'enrich_card' ], $data['items'] );
				$changed       = true;
			}
		} elseif ( 'challenges' === $sub || 0 === strpos( $sub, 'challenges/' ) ) {
			if ( isset( $data['board'] ) && is_array( $data['board'] ) ) {
				$data    = self::enrich_challenge( $data );
				$changed = true;
			}
			foreach ( [ 'current', 'past', 'items' ] as $k ) {
				if ( isset( $data[ $k ] ) && is_array( $data[ $k ] ) ) {
					$data[ $k ] = array_map( [ self::class, 'enrich_challenge' ], $data[ $k ] );
					$changed    = true;
				}
			}
		} elseif ( 'search' === $sub ) {
			foreach ( [ 'notebooks', 'works' ] as $k ) {
				if ( isset( $data[ $k ] ) && is_array( $data[ $k ] ) ) {
					$data[ $k ] = array_map( [ self::class, 'enrich_notebook' ], $data[ $k ] );
					$changed    = true;
				}
			}
			if ( isset( $data['posts'] ) && is_array( $data['posts'] ) ) {
				$data['posts'] = array_map( [ self::class, 'enrich_post' ], $data['posts'] );
				$changed       = true;
			}
			foreach ( [ 'members', 'people' ] as $k ) {
				if ( isset( $data[ $k ] ) && is_array( $data[ $k ] ) ) {
					$data[ $k ] = array_map( [ self::class, 'enrich_card' ], $data[ $k ] );
					$changed    = true;
				}
			}
		}

		if ( $changed ) {
			$response->set_data( $data );
		}
		return $response;
	}

	/**
	 * Use ProfileNames::for_lang() for server-rendered <title> on profile and focused-post routes
	 * so crawler HTML titles respect LTR/RTL untranslated profile names for the active language.
	 */
	public static function filter_document_title_parts( $parts ) {
		if ( ! is_array( $parts ) ) {
			return $parts;
		}
		$lang = self::active_lang();

		if ( function_exists( 'aq_app_current_feed_post' ) ) {
			$fp = aq_app_current_feed_post();
			if ( is_array( $fp ) && isset( $fp['author'] ) && is_array( $fp['author'] ) ) {
				$uid   = (int) ( $fp['author']['id'] ?? 0 );
				$aname = $uid > 0 ? ProfileNames::for_lang( $uid, $lang ) : '';
				if ( '' !== $aname && isset( $parts['title'] ) && is_string( $parts['title'] ) ) {
					$raw = (string) ( $fp['author']['name'] ?? '' );
					if ( '' !== $raw && 0 === strpos( $parts['title'], $raw ) ) {
						$parts['title'] = $aname . substr( $parts['title'], strlen( $raw ) );
					}
				}
				return $parts;
			}
		}

		if ( function_exists( 'get_query_var' ) ) {
			$slug = (string) get_query_var( 'aq_profile' );
			if ( '' !== $slug ) {
				$u = function_exists( 'aq_profile_user' ) ? aq_profile_user( $slug ) : null;
				if ( ! is_object( $u ) && function_exists( 'get_user_by' ) ) {
					$u = get_user_by( 'slug', $slug ) ?: get_user_by( 'login', $slug );
				}
				if ( is_object( $u ) && isset( $u->ID ) ) {
					$name = ProfileNames::for_lang( (int) $u->ID, $lang, $u );
					if ( '' !== $name ) {
						$parts['title'] = $name;
					}
				}
			}
		}

		return $parts;
	}
}
