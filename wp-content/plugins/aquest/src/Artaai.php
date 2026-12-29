<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Shared ArtaAI helpers still used by platform surfaces:
 *   - public_model()      — normalises stored model ids to the public 'ArtaAI' label
 *                           (Science, Music, Competitions)
 *   - pause enforcement   — honours the existing `aq_ai_paused` option on relay poll
 *                           handlers (Rest::dispatch) and moderation (Fearometer::process_queue)
 *
 * The wp-admin ArtaAI page and Studio/Console ArtaAI monitor tab/REST routes were removed (#455).
 */
final class Artaai {

	/**
	 * How a stored model id is SHOWN publicly. Review rows keep whatever id the relay reported (the
	 * record is untouched); pages only ever see the platform's own name for it.
	 */
	public static function public_model( $m ) {
		return trim( (string) $m ) === '' ? '' : 'ArtaAI';
	}

	/**
	 * Pausable AI surfaces and their relay poll handlers.
	 *   pausable — whether `aq_ai_paused` may hold new work for this surface
	 *   poll     — the relay poll handler Rest::dispatch blocks while paused ('' = not poll-fed)
	 */
	const SURFACES = [
		'chat'         => [ 'pausable' => false, 'poll' => '' ],
		'moderation'   => [ 'pausable' => true,  'poll' => '' ],
		'science'      => [ 'pausable' => true,  'poll' => 'Science::review_poll' ],
		'library'      => [ 'pausable' => true,  'poll' => 'Library::doc_poll' ],
		'music'        => [ 'pausable' => true,  'poll' => 'Music::track_poll' ],
		'motion'       => [ 'pausable' => true,  'poll' => 'Motion::anim_poll' ],
		'film'         => [ 'pausable' => true,  'poll' => 'Film::film_poll' ],
		'illustration' => [ 'pausable' => true,  'poll' => 'Illustration::illust_poll' ],
		'narrate'      => [ 'pausable' => true,  'poll' => 'Narrate::poll' ],
		'translate'    => [ 'pausable' => true,  'poll' => 'Translate::poll' ],
		'compete'      => [ 'pausable' => true,  'poll' => 'Competitions::review_poll' ],
	];

	const OPT_PAUSED = 'aq_ai_paused'; // array: surface-key => 1 (plus '*' => 1 for a global pause)

	// ── the central pause enforcement (called from Rest::dispatch & Fearometer) ──

	/** Is this surface paused (globally or individually)? */
	public static function paused( $surface ) {
		$p = get_option( self::OPT_PAUSED, [] );
		if ( ! is_array( $p ) ) { return false; }
		return ! empty( $p['*'] ) || ! empty( $p[ $surface ] );
	}

	/** Map a relay poll handler ('Class::method') → its surface key, or '' if it isn't a pausable poll. */
	public static function poll_surface( $handler ) {
		foreach ( self::SURFACES as $key => $s ) {
			if ( $s['pausable'] && $s['poll'] !== '' && $s['poll'] === $handler ) { return $key; }
		}
		return '';
	}

	/** True when Rest::dispatch should SHORT-CIRCUIT a relay poll (its surface is paused). The daemon
	 *  then just sees the normal "no work" answer and sleeps — no job leaves the queue. The option is
	 *  only read once a poll handler matches, so ordinary requests never pay for it. */
	public static function should_block_poll( $handler ) {
		$surface = self::poll_surface( $handler );
		return $surface !== '' && self::paused( $surface );
	}
}
