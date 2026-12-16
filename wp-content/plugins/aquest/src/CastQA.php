<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * ArtaCast Live — the audience room: a chat, questions for the guest, and votes on the questions.
 *
 * One room per episode, at /artacast/live/<live_key>/, linked from the YouTube description and the
 * show page. Anyone may read it. Members write in it: chatting, asking, and voting are signed-in
 * acts, because "one vote per person" is only true when a person is an account — an anonymous vote
 * is one vote per cookie, which is no rule at all. The host (or an operator) moderates: hide a
 * message or question, mark a question answered, or put one ON AIR — the question the host is
 * asking now, which the audience sees highlighted and the stream shows on screen.
 *
 * RANKING. Open questions are ranked by votes, ties broken by age (the earlier question first, so
 * a copy posted later cannot jump the original). A session holds at most MAX_QUESTIONS, so ranking
 * is a sort over a small set and stays exact.
 *
 * REALTIME = POLLING, like the rest of ArtaMeet (meet/lobby, rooms/messages ?after=): the page asks
 * every few seconds for chat after the last id it has and for the current ranking. The answers are
 * marked no-store so the CDN never serves a stale ranking.
 *
 * MODERATION AND RATE LIMITS. Per member: one chat line per ~3 s on average (20 a minute), five
 * questions per ten minutes, at most OPEN_PER_MEMBER open questions at once, no exact duplicate of
 * a question already in the room. Hidden rows are hidden from everyone but moderators. All three
 * tables are withheld from the public database (Extra::PRIVATE_TABLES).
 */
final class CastQA {

	const CHAT_MAX       = 300;
	const QUESTION_MAX   = 280;
	const MAX_QUESTIONS  = 400;
	const OPEN_PER_MEMBER = 3;
	const FEED_CHAT      = 80;
	const FEED_QUESTIONS = 100;
	/** The room accepts writing from the booking until a day after the booked end. */
	const AFTER_S = 86400;
	const STATES = [ 'open', 'onair', 'answered', 'hidden' ];

	// ── Pure helpers (tools/test-cast-live.php) ─────────────────────────────

	/** One line of member text: tags stripped, whitespace collapsed, clipped. '' when nothing is left. */
	public static function clean( $s, $max ) {
		$s = wp_strip_all_tags( (string) $s );
		$s = preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $s );
		$s = trim( preg_replace( '/\s+/u', ' ', (string) $s ) );
		return mb_substr( $s, 0, (int) $max );
	}

	/** Open/onair questions by votes DESC, then id ASC; answered after them; hidden last. */
	public static function rank( array $qs ) {
		$w = [ 'onair' => 0, 'open' => 1, 'answered' => 2, 'hidden' => 3 ];
		usort( $qs, function ( $a, $b ) use ( $w ) {
			$sa = $w[ (string) $a['state'] ] ?? 4; $sb = $w[ (string) $b['state'] ] ?? 4;
			if ( $sa !== $sb ) { return $sa <=> $sb; }
			if ( (int) $a['votes'] !== (int) $b['votes'] ) { return (int) $b['votes'] <=> (int) $a['votes']; }
			return (int) $a['id'] <=> (int) $b['id'];
		} );
		return $qs;
	}

	/** A comparable fingerprint of a question, for the duplicate check. */
	public static function fingerprint( $s ) {
		return md5( preg_replace( '/[^\p{L}\p{N}]+/u', '', mb_strtolower( (string) $s ) ) );
	}

	// ── The room ────────────────────────────────────────────────────────────

	private static function room( $req ) {
		return Cast::by_live_key( (string) Rest::p( $req, 'key', '' ) );
	}

	private static function meet_of( $r ) {
		return (int) $r['meet_id'] > 0 ? Data::one( 'SELECT id, host_id, start_ts, end_ts, tz, status FROM ' . Data::t( 'aq_meets' ) . ' WHERE id = %d', [ (int) $r['meet_id'] ] ) : null;
	}

	/** May members write here now? [ bool, reason ]. */
	public static function writable( $r, $m, $now ) {
		if ( ! $r || 'cancelled' === (string) $r['status'] ) { return [ false, 'This episode was called off.' ]; }
		if ( (int) ( $r['confirmed_at'] ?? 0 ) <= 0 ) { return [ false, 'This episode has not been confirmed yet.' ]; }
		if ( $m && 'cancelled' === (string) $m['status'] ) { return [ false, 'This episode was called off.' ]; }
		if ( $m && (int) $m['end_ts'] + self::AFTER_S < $now ) { return [ false, 'This room has closed — the episode aired.' ]; }
		return [ true, '' ];
	}

	/** No-store, so the CDN never answers for the room (Rest::dispatch caches anonymous GETs). */
	private static function fresh( $body ) {
		$res = new \WP_REST_Response( $body, 200 );
		$res->header( 'Cache-Control', 'no-store, max-age=0' );
		return $res;
	}

	/** GET artacast/live/room?key= — what the audience page shows above the chat. Public. */
	public static function room_info( $req ) {
		if ( Rest::throttle( 'aq_cast_room', 120, 300 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$r = self::room( $req );
		if ( ! $r || ! Cast::is_academic( $r ) ) { return Rest::err( 'not_found', 'There is no ArtaCast room here.', 404 ); }
		$m   = self::meet_of( $r );
		$uid = Rest::uid();
		$h   = Cast::host_of( $r );
		[ $can, $why ] = self::writable( $r, $m, Data::now() );
		$mod = Cast::can_moderate( $r, $uid );
		return self::fresh( [
			'ok'      => true,
			'key'     => (string) $r['live_key'],
			'guest'   => [
				'name'       => (string) $r['a_name'],
				'photo'      => (string) $r['a_photo'],
				'university' => (string) $r['g_university'],
				'department' => (string) $r['g_department'],
				'honor'      => (string) ( Cast::HONORS[ (string) $r['g_honor'] ] ?? '' ),
				'level'      => (string) $r['g_level'],
				'topic'      => (string) $r['g_topic'],
				'bio'        => (string) $r['story'],
				'life_path'  => class_exists( '\\AQ\\LifePath' ) ? LifePath::for_viewer( (int) ( $r['requester_id'] ?? 0 ), $uid, $mod ) : null,
			],
			'host'    => $h ? Cast::card( $h->ID ) : null,
			'start_ts' => $m ? (int) $m['start_ts'] : 0,
			'end_ts'   => $m ? (int) $m['end_ts'] : 0,
			'tz'       => $m ? (string) $m['tz'] : '',
			'live'     => CastLive::payload( $r, '' ),
			'writable' => $can,
			'closed_note' => $why,
			'signed_in' => $uid > 0,
			'moderator' => $mod,
			'now'      => Data::now(),
		] );
	}

	/**
	 * GET artacast/live/feed?key=&after= — chat after `after` (or the last FEED_CHAT lines), and the
	 * ranked questions with the caller's own votes. ?mod=1 from a moderator includes hidden rows.
	 * Also accepts ?id=<request> for the host's panel in the meeting room.
	 */
	public static function feed( $req ) {
		if ( Rest::throttle( 'aq_cast_feed', 200, 300 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$uid = Rest::uid();
		$r = self::room( $req );
		if ( ! $r && Rest::pint( $req, 'id', 0 ) > 0 ) {
			$c = Cast::row( Rest::pint( $req, 'id', 0 ) );
			if ( $c && Cast::can_moderate( $c, $uid ) ) { $r = $c; }
		}
		if ( ! $r || ! Cast::is_academic( $r ) ) { return Rest::err( 'not_found', 'There is no ArtaCast room here.', 404 ); }
		$mod   = Rest::pint( $req, 'mod', 0 ) === 1 && Cast::can_moderate( $r, $uid );
		$rid   = (int) $r['id'];
		$after = max( 0, Rest::pint( $req, 'after', 0 ) );
		$hide  = $mod ? '' : ' AND hidden = 0';
		$chat  = $after > 0
			? Data::all( 'SELECT id, user_id, name, body, hidden, created FROM ' . Data::t( 'aq_cast_chat' ) . ' WHERE request_id = %d AND id > %d' . $hide . ' ORDER BY id ASC LIMIT %d', [ $rid, $after, self::FEED_CHAT ] )
			: array_reverse( Data::all( 'SELECT id, user_id, name, body, hidden, created FROM ' . Data::t( 'aq_cast_chat' ) . ' WHERE request_id = %d' . $hide . ' ORDER BY id DESC LIMIT %d', [ $rid, self::FEED_CHAT ] ) );
		$qs = Data::all(
			'SELECT id, user_id, name, body, votes, state, created FROM ' . Data::t( 'aq_cast_questions' ) . ' WHERE request_id = %d' . ( $mod ? '' : " AND state <> 'hidden'" ) . ' ORDER BY id DESC LIMIT %d',
			[ $rid, self::MAX_QUESTIONS ]
		);
		$mine = [];
		if ( $uid > 0 && $qs ) {
			$ids = implode( ',', array_map( 'intval', array_column( $qs, 'id' ) ) );
			foreach ( Data::all( 'SELECT question_id FROM ' . Data::t( 'aq_cast_votes' ) . ' WHERE user_id = %d AND question_id IN (' . $ids . ')', [ $uid ] ) as $v ) { $mine[ (int) $v['question_id'] ] = true; }
		}
		$qs = array_slice( self::rank( $qs ), 0, self::FEED_QUESTIONS );
		$q_out = array_map( function ( $q ) use ( $mine, $uid ) {
			$card = Cast::card( (int) $q['user_id'] );
			return [
				'id' => (int) $q['id'], 'name' => (string) $q['name'], 'body' => (string) $q['body'],
				'handle' => is_array( $card ) ? (string) ( $card['slug'] ?? '' ) : '',
				'votes' => (int) $q['votes'], 'state' => (string) $q['state'], 'created' => (int) $q['created'],
				'voted' => isset( $mine[ (int) $q['id'] ] ), 'mine' => $uid > 0 && (int) $q['user_id'] === $uid,
			];
		}, $qs );
		$c_out = array_map( function ( $c ) use ( $uid ) {
			return [ 'id' => (int) $c['id'], 'name' => (string) $c['name'], 'body' => (string) $c['body'], 'created' => (int) $c['created'], 'hidden' => (int) $c['hidden'] === 1, 'mine' => $uid > 0 && (int) $c['user_id'] === $uid ];
		}, $chat );
		$onair = null;
		foreach ( $q_out as $q ) { if ( 'onair' === $q['state'] ) { $onair = $q; break; } }
		return self::fresh( [
			'ok'        => true,
			'chat'      => $c_out,
			'last'      => $c_out ? (int) end( $c_out )['id'] : $after,
			'questions' => $q_out,
			'onair'     => $onair,
			'live'      => CastLive::payload( $r, '' ),
			'moderator' => $mod,
			'now'       => Data::now(),
		] );
	}

	/** The room a member is writing to, or an error response. */
	private static function writing( $req, $bucket, $limit, $window ) {
		if ( Rest::throttle( $bucket, $limit, $window ) ) { return [ null, Rest::err( 'rate_limited', 'Slow down a little — you can write again in a moment.', 429 ) ]; }
		$uid = Rest::uid();
		if ( ! $uid ) { return [ null, Rest::err( 'auth', 'Sign in to take part.', 401 ) ]; }
		$r = self::room( $req );
		if ( ! $r || ! Cast::is_academic( $r ) ) { return [ null, Rest::err( 'not_found', 'There is no ArtaCast room here.', 404 ) ]; }
		[ $ok, $why ] = self::writable( $r, self::meet_of( $r ), Data::now() );
		if ( ! $ok ) { return [ null, Rest::err( 'closed', $why, 409 ) ]; }
		return [ $r, null ];
	}

	private static function name_of( $uid ) {
		$c = Cast::card( $uid );
		return mb_substr( (string) ( $c['name'] ?? 'Member' ), 0, 60 );
	}

	/** POST artacast/live/chat {key, body} */
	public static function chat( $req ) {
		[ $r, $err ] = self::writing( $req, 'aq_cast_chat', 20, 60 );
		if ( $err ) { return $err; }
		$body = self::clean( Rest::p( $req, 'body', '' ), self::CHAT_MAX );
		if ( '' === $body ) { return Rest::err( 'empty', 'Write something first.', 400 ); }
		$uid = Rest::uid();
		$id = Data::insert( 'aq_cast_chat', [ 'request_id' => (int) $r['id'], 'user_id' => $uid, 'name' => self::name_of( $uid ), 'body' => $body, 'hidden' => 0, 'created' => Data::now() ] );
		if ( ! $id ) { return Rest::err( 'server_error', 'Could not send that.', 500 ); }
		return [ 'ok' => true, 'id' => (int) $id ];
	}

	/** POST artacast/live/ask {key, body} */
	public static function ask( $req ) {
		[ $r, $err ] = self::writing( $req, 'aq_cast_ask', 5, 600 );
		if ( $err ) { return $err; }
		$body = self::clean( Rest::p( $req, 'body', '' ), self::QUESTION_MAX );
		if ( mb_strlen( $body ) < 8 ) { return Rest::err( 'short', 'Ask a whole question — a few more words.', 400 ); }
		$uid = Rest::uid();
		$rid = (int) $r['id'];
		$t   = Data::t( 'aq_cast_questions' );
		if ( (int) Data::col( "SELECT COUNT(*) FROM $t WHERE request_id = %d", [ $rid ] ) >= self::MAX_QUESTIONS ) {
			return Rest::err( 'full', 'This room has all the questions it can take — vote for the ones already here.', 409 );
		}
		if ( (int) Data::col( "SELECT COUNT(*) FROM $t WHERE request_id = %d AND user_id = %d AND state = 'open'", [ $rid, $uid ] ) >= self::OPEN_PER_MEMBER ) {
			return Rest::err( 'too_many', 'You have ' . self::OPEN_PER_MEMBER . ' questions waiting already — vote for others until one is answered.', 409 );
		}
		$fp = self::fingerprint( $body );
		foreach ( Data::all( "SELECT id, body FROM $t WHERE request_id = %d AND state <> 'hidden' ORDER BY id DESC LIMIT %d", [ $rid, self::MAX_QUESTIONS ] ) as $q ) {
			if ( self::fingerprint( $q['body'] ) === $fp ) { return Rest::err( 'duplicate', 'That question is already in the room — vote for it instead.', 409, [ 'question_id' => (int) $q['id'] ] ); }
		}
		$now = Data::now();
		$id = Data::insert( 'aq_cast_questions', [ 'request_id' => $rid, 'user_id' => $uid, 'name' => self::name_of( $uid ), 'body' => $body, 'votes' => 0, 'state' => 'open', 'created' => $now, 'updated' => $now ] );
		if ( ! $id ) { return Rest::err( 'server_error', 'Could not send that.', 500 ); }
		// Asking is voting for your own question — it starts with one, and the asker cannot add another.
		self::set_vote( (int) $id, $uid, true );
		return [ 'ok' => true, 'id' => (int) $id ];
	}

	/** Add or remove ONE member's vote; true when something changed. The primary key decides. */
	public static function set_vote( $qid, $uid, $on ) {
		global $wpdb;
		$v = Data::t( 'aq_cast_votes' );
		$q = Data::t( 'aq_cast_questions' );
		if ( $on ) {
			$n = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $v (question_id, user_id, created) VALUES (%d, %d, %d)", [ (int) $qid, (int) $uid, Data::now() ] ) );
			if ( $n > 0 ) { $wpdb->query( $wpdb->prepare( "UPDATE $q SET votes = votes + 1, updated = %d WHERE id = %d", [ Data::now(), (int) $qid ] ) ); }
			return $n > 0;
		}
		$n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM $v WHERE question_id = %d AND user_id = %d", [ (int) $qid, (int) $uid ] ) );
		if ( $n > 0 ) { $wpdb->query( $wpdb->prepare( "UPDATE $q SET votes = votes - 1, updated = %d WHERE id = %d AND votes > 0", [ Data::now(), (int) $qid ] ) ); }
		return $n > 0;
	}

	/** POST artacast/live/vote {key, id, on} — one vote per member per question; on=0 takes it back. */
	public static function vote( $req ) {
		[ $r, $err ] = self::writing( $req, 'aq_cast_vote', 120, 300 );
		if ( $err ) { return $err; }
		$qid = Rest::pint( $req, 'id', 0 );
		$q = Data::one( 'SELECT id, request_id, user_id, state, votes FROM ' . Data::t( 'aq_cast_questions' ) . ' WHERE id = %d', [ $qid ] );
		if ( ! $q || (int) $q['request_id'] !== (int) $r['id'] || 'hidden' === (string) $q['state'] ) { return Rest::err( 'not_found', 'No such question.', 404 ); }
		$uid = Rest::uid();
		if ( (int) $q['user_id'] === $uid ) { return Rest::err( 'own', 'Your own question carries your vote already.', 400 ); }
		if ( 'answered' === (string) $q['state'] ) { return Rest::err( 'answered', 'That question has been answered.', 409 ); }
		$on = Rest::pint( $req, 'on', 1 ) === 1;
		self::set_vote( $qid, $uid, $on );
		$votes = (int) Data::col( 'SELECT votes FROM ' . Data::t( 'aq_cast_questions' ) . ' WHERE id = %d', [ $qid ] );
		return [ 'ok' => true, 'id' => $qid, 'votes' => $votes, 'voted' => $on ];
	}

	/**
	 * POST artacast/live/moderate {id (question or chat id), kind: question|chat, action}
	 *   question: hide | unhide | answered | reopen | onair
	 *   chat:     hide | unhide
	 * The request's host, the meeting's host, or an operator. ONAIR is one at a time: the question
	 * that was on air becomes answered.
	 */
	public static function moderate( $req ) {
		if ( Rest::throttle( 'aq_cast_mod', 240, 300 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$uid = Rest::uid();
		if ( ! $uid ) { return Rest::err( 'auth', 'Please sign in.', 401 ); }
		$kind   = 'chat' === (string) Rest::p( $req, 'kind', 'question' ) ? 'chat' : 'question';
		$action = sanitize_key( (string) Rest::p( $req, 'action', '' ) );
		$id     = Rest::pint( $req, 'id', 0 );
		$table  = 'chat' === $kind ? 'aq_cast_chat' : 'aq_cast_questions';
		$row    = Data::one( 'SELECT * FROM ' . Data::t( $table ) . ' WHERE id = %d', [ $id ] );
		$r      = $row ? Cast::row( (int) $row['request_id'] ) : null;
		if ( ! $row || ! $r ) { return Rest::err( 'not_found', 'Nothing to moderate.', 404 ); }
		if ( ! Cast::can_moderate( $r, $uid ) ) { return Rest::err( 'forbidden', 'Only the host moderates the room.', 403 ); }
		$now = Data::now();
		if ( 'chat' === $kind ) {
			if ( ! in_array( $action, [ 'hide', 'unhide' ], true ) ) { return Rest::err( 'bad_action', 'Hide or unhide.', 400 ); }
			Data::update( 'aq_cast_chat', [ 'hidden' => 'hide' === $action ? 1 : 0 ], [ 'id' => $id ] );
			return [ 'ok' => true ];
		}
		$to = [ 'hide' => 'hidden', 'unhide' => 'open', 'answered' => 'answered', 'reopen' => 'open', 'onair' => 'onair' ][ $action ] ?? '';
		if ( '' === $to ) { return Rest::err( 'bad_action', 'Unknown action.', 400 ); }
		if ( 'onair' === $to ) {
			global $wpdb;
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Data::t( 'aq_cast_questions' ) . " SET state = 'answered', updated = %d WHERE request_id = %d AND state = 'onair' AND id <> %d", [ $now, (int) $r['id'], $id ] ) );
			Data::update( 'aq_cast_requests', [ 'onair_q' => $id ], [ 'id' => (int) $r['id'] ] );
		} elseif ( (int) ( $r['onair_q'] ?? 0 ) === $id ) {
			Data::update( 'aq_cast_requests', [ 'onair_q' => 0 ], [ 'id' => (int) $r['id'] ] );
		}
		Data::update( 'aq_cast_questions', [ 'state' => $to, 'updated' => $now ], [ 'id' => $id ] );
		return [ 'ok' => true, 'state' => $to ];
	}
}
