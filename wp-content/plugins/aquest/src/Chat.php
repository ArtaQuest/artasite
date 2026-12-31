<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * ArtaChat — direct messages, stored and served as PLAIN TEXT.
 *
 * ArtaQuest's principle is radical transparency, so ArtaChat does not encrypt anything (decision of
 * the owner, 2026-12-14). It used to: every member's browser held a P-256 device key and every row
 * in aq_chat_msgs was AES-GCM ciphertext. That construction is gone, together with the key
 * registry, the recovery escrow and the key-exchange routes (chat/keys, chat/vault, chat/knock).
 *
 * What a message is now: one row in aq_chat_msgs whose body column holds a small JSON payload
 * ({"v":2,"t":"text","body":"..."} - the same payload shapes the client has always used for text,
 * reactions, replies, edits, deletes, stickers, attachments and call handshakes). The server reads
 * it, validates it (Chat::clean_payload: type whitelist, size caps, no control characters, an
 * attachment reference that must name one of our own files) and stores it as given; it is escaped
 * where it is displayed, never here. Anyone with access to the database or to the admin tools can
 * read every message. aq_chats and aq_chat_msgs are on Extra::PRIVATE_TABLES, so the public /data/
 * explorer and the export still withhold them: plain text in the database is not the same as
 * published, and that stays true.
 *
 * LEGACY ROWS. Messages sent before this change are ciphertext (ct + iv, sealed to device keys).
 * Nothing is deleted or migrated: those rows keep their columns, and the API flags them legacy
 * with no body, so the client shows "Older encrypted message". There is no decryption code
 * anywhere any more. aq_chat_keys and aq_chat_vault stay in the database, unused.
 *
 * What is still private: the conversation metadata is withheld from the explorer (above), and
 * every gate that was never about encryption is unchanged: sign-in, blocks, message requests
 * (REQUEST_MAX), rate limits, the disappearing-message timer, unsend, email opt-out.
 */
final class Chat {

	const TABLE_VERSION = '7';

	/** Largest message payload the server accepts (bytes of JSON). A DM, not a file drop: files go
	 *  through the blob store and only a pointer travels in the message. Call handshakes (an SDP
	 *  offer with its ICE candidates) are the largest legitimate payload, and fit comfortably. */
	const BODY_MAX = 20000;
	/** Longest single string inside a payload. */
	const STR_MAX = 16000;
	/** Payload kinds the server will store. Anything else is refused, so the table cannot be used as
	 *  free-form storage. */
	const TYPES = [ 'text', 'img', 'voice', 'file', 'react', 'edit', 'del', 'stick', 'call', 'rtc', 'mic', 'cheer',
		'hush', 'end', 'share', 'draw', 'hand', 'timer', 'point', 'link', 'rec', 'live' ];
	/** Attachment cap (bytes). Images, voice notes, short video, documents. */
	const BLOB_MAX = 6000000;
	/** Per-member attachment budget per rolling day — the per-minute throttle alone would still
	 *  let one hostile account write ~7 GB/hour of blobs to disk. */
	const BLOB_DAY_MAX = 200000000; // 200 MB
	/** The disappearing-message timers a chat can choose from (0 = keep forever). */
	const TTLS = [ 0, 3600, 86400, 604800 ];
	/** Typing signal lifetime (s) — a client re-pings while the member keeps typing. */
	const TYPING_S = 6;
	/** Presence lifetime (s) — refreshed by every chat list/messages poll. */
	const PRESENCE_S = 40;
	/** Largest payload (bytes of JSON) the conversation list will carry for a one-line preview.
	 *  Far more than a preview shows, and it keeps a 50-conversation list from putting a megabyte
	 *  of body text on the wire every 15 seconds. */
	const PREVIEW_BODY_MAX = 4000;
	/** How many messages a member may send into a conversation the other side has NOT accepted.
	 *  A message request is an ask, not a channel: it says who you are and why, and then it waits.
	 *  Without this cap "requests" would be a folder that still receives an unbounded stream. */
	const REQUEST_MAX = 3;
	/** How long an unanswered call beacon rings before the callee's client stops showing it.
	 *  Longer than the badge poll interval (30 s) BY CONSTRUCTION: a ring shorter than the poll can
	 *  begin and end between two requests, and a call that never rings is worse than no calling. */
	const RING_S = 75;
	/** Remote-media fetch (the "paste a GIF link" path) — ceiling, and the only content types we
	 *  will pull from a stranger's host on a member's behalf. */
	const FETCH_MAX  = 5000000;
	const FETCH_MIME = [ 'image/gif', 'image/png', 'image/jpeg', 'image/webp', 'video/mp4' ];

	public static function ensure_tables() {
		if ( get_option( 'aq_chat_table_version' ) === self::TABLE_VERSION ) { return; }
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix;
		// LEGACY, UNUSED since v7 (2026-12-14): the device-key registry from when ArtaChat was
		// encrypted. Nothing reads or writes it any more; it stays so no data is dropped.
		dbDelta( "CREATE TABLE {$p}aq_chat_keys (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			pub VARCHAR(96) NOT NULL DEFAULT '',
			fp VARCHAR(64) NOT NULL DEFAULT '',
			created INT UNSIGNED NOT NULL DEFAULT 0,
			seen INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY user_id_id (user_id, id),
			KEY user_id_seen (user_id, seen)
		) {$charset};" );
		// dbDelta silently skips an ADD COLUMN under Studio's SQLite, so add it explicitly there.
		$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$p}aq_chat_keys" );
		if ( is_array( $cols ) && ! in_array( 'seen', $cols, true ) ) {
			$wpdb->query( "ALTER TABLE {$p}aq_chat_keys ADD COLUMN seen INT UNSIGNED NOT NULL DEFAULT 0" );
		}
		// BACK-FILL UNCONDITIONALLY. This was nested inside the guard above, and on MySQL dbDelta had
		// already added the column by the time the guard ran — so the guard skipped, and every
		// existing row stayed at the DEFAULT 0. With the whole table at zero, `ORDER BY seen DESC,
		// id DESC` degenerates to exactly the `id DESC` this change exists to replace. The two are
		// separate questions: who adds the column, and whether the rows have a value.
		$wpdb->query( "UPDATE {$p}aq_chat_keys SET seen = created WHERE seen = 0 AND created > 0" );

		/**
		 * LEGACY, UNUSED since v7 (2026-12-14). THE ESCROW from when ArtaChat was encrypted. One row per member: their own private key, sealed in their browser under a
		 * 160-bit recovery code we never see, so a new device can restore the SAME key and open the
		 * whole history instead of starting a fresh epoch and orphaning it.
		 *
		 * Storing this in a database published in full at /data/ is deliberate and safe, for exactly
		 * the reason the message ciphertext beside it is safe: we hold no key for either. It is not a
		 * platform secret and Secrets::get has nothing to do with it. What makes it safe is that the
		 * code is GENERATED, never chosen — a member's password would be brute-forced offline by
		 * anyone who downloaded this table, and 160 random bits cannot be.
		 *
		 * The column is `vault_key` so Extra::redact_row's default-deny-by-name-shape masks it in the
		 * explorer anyway. Belt and braces: publishing it would not be a breach, and not publishing
		 * it costs nothing.
		 */
		dbDelta( "CREATE TABLE {$p}aq_chat_vault (
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			vault_key TEXT NOT NULL,
			fp VARCHAR(64) NOT NULL DEFAULT '',
			created INT UNSIGNED NOT NULL DEFAULT 0,
			updated INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (user_id)
		) {$charset};" );
		// One row per 1:1 conversation; the pair is stored ordered (a < b) so it's unique.
		// a_read/b_read are read watermarks (last message id each side has seen); `ttl` is the
		// disappearing-message timer both parties see (0 = keep; else seconds a row lives).
		//
		// v3 adds the two things a 1:1 conversation needs beyond its messages:
		//  • WHO ASKED (`starter`) and WHETHER THE OTHER SIDE SAID YES (`accepted`). A conversation
		//    a stranger opens is a message REQUEST until the recipient accepts it: it sits in its own
		//    box, it rings the bell exactly once, and the sender may add at most REQUEST_MAX messages
		//    to it. Replying accepts, because there is no way to reply by accident.
		//  • PER-SIDE state — block / mute / pin / archive. Deliberately one column per side rather
		//    than a shared flag: muting is MY choice about MY inbox and must never be visible as a
		//    change to the other person's conversation. (It is visible in the public DB, like all
		//    ArtaChat metadata — that is the standing trade, and the reason nothing here is a secret.)
		dbDelta( "CREATE TABLE {$p}aq_chats (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			a_uid BIGINT UNSIGNED NOT NULL DEFAULT 0,
			b_uid BIGINT UNSIGNED NOT NULL DEFAULT 0,
			last_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			last_at INT UNSIGNED NOT NULL DEFAULT 0,
			a_read BIGINT UNSIGNED NOT NULL DEFAULT 0,
			b_read BIGINT UNSIGNED NOT NULL DEFAULT 0,
			ttl INT UNSIGNED NOT NULL DEFAULT 0,
			starter BIGINT UNSIGNED NOT NULL DEFAULT 0,
			accepted TINYINT UNSIGNED NOT NULL DEFAULT 1,
			a_block TINYINT UNSIGNED NOT NULL DEFAULT 0,
			b_block TINYINT UNSIGNED NOT NULL DEFAULT 0,
			a_mute TINYINT UNSIGNED NOT NULL DEFAULT 0,
			b_mute TINYINT UNSIGNED NOT NULL DEFAULT 0,
			a_pin TINYINT UNSIGNED NOT NULL DEFAULT 0,
			b_pin TINYINT UNSIGNED NOT NULL DEFAULT 0,
			a_arch TINYINT UNSIGNED NOT NULL DEFAULT 0,
			b_arch TINYINT UNSIGNED NOT NULL DEFAULT 0,
			created INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY pair (a_uid, b_uid),
			KEY a_last (a_uid, last_id),
			KEY b_last (b_uid, last_id)
		) {$charset};" );
		// The messages. v7 (2026-12-14) removed encryption: body holds the plain JSON payload (text,
		// reaction, reply, edit, delete marker, attachment pointer, call handshake - the kind lives in
		// the payload) and is NULL on every row written before that. Those legacy rows keep their
		// iv/ct (base64 ciphertext) and akid/bkid (the aq_chat_keys ids they were sealed for)
		// untouched and unread: nothing is migrated or deleted, and no code decrypts them.
		// blob (optional) names the attachment file so the TTL purge / unsend can unlink it.
		dbDelta( "CREATE TABLE {$p}aq_chat_msgs (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			chat_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			sender_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			akid BIGINT UNSIGNED NOT NULL DEFAULT 0,
			bkid BIGINT UNSIGNED NOT NULL DEFAULT 0,
			iv VARCHAR(32) NOT NULL DEFAULT '',
			ct TEXT NULL,
			blob VARCHAR(191) NOT NULL DEFAULT '',
			body MEDIUMTEXT NULL,
			created INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY chat_id_id (chat_id, id)
		) {$charset};" );
		// dbDelta adds new columns on MySQL, but the SQLite dev integration can skip ALTERs on an
		// existing table — add the v2/v3 columns explicitly when absent (a no-op where dbDelta did
		// it). `accepted` defaults to 1 on purpose: every conversation that existed before message
		// requests was, by definition, already accepted, and a default of 0 would have quietly
		// swept the whole site's history into the Requests box on deploy.
		$flag = 'TINYINT UNSIGNED NOT NULL DEFAULT 0';
		$want = [];   // table → columns this version REQUIRES, checked for real below
		foreach ( [ [ 'aq_chats', 'ttl', 'INT UNSIGNED NOT NULL DEFAULT 0' ],
					[ 'aq_chats', 'starter', 'BIGINT UNSIGNED NOT NULL DEFAULT 0' ],
					[ 'aq_chats', 'accepted', 'TINYINT UNSIGNED NOT NULL DEFAULT 1' ],
					[ 'aq_chats', 'a_block', $flag ], [ 'aq_chats', 'b_block', $flag ],
					[ 'aq_chats', 'a_mute',  $flag ], [ 'aq_chats', 'b_mute',  $flag ],
					[ 'aq_chats', 'a_pin',   $flag ], [ 'aq_chats', 'b_pin',   $flag ],
					[ 'aq_chats', 'a_arch',  $flag ], [ 'aq_chats', 'b_arch',  $flag ],
					[ 'aq_chat_msgs', 'blob', "VARCHAR(191) NOT NULL DEFAULT ''" ],
					[ 'aq_chat_msgs', 'body', 'MEDIUMTEXT NULL' ] ] as [ $t, $col, $def ] ) {
			$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$p}{$t}" );
			if ( $cols && ! in_array( $col, $cols, true ) ) {
				$wpdb->query( "ALTER TABLE {$p}{$t} ADD COLUMN `$col` $def" );
			}
			$want[ $t ][] = $col;
		}
		// VERIFY BEFORE CLAIMING. The version option is a "do not run this again" guard, so writing
		// it is a promise that the columns are there — and every query below this line names them.
		// Recorded unconditionally, one silently-failed ALTER would leave the guard saying "migrated"
		// while every chat query referenced a column that does not exist: Messages broken for
		// everyone, and the retry that would fix it suppressed by the very flag that lied.
		//
		// This is not hypothetical caution. dbDelta is already known in this codebase to emit nothing
		// at all under the SQLite dev integration for shapes it dislikes, which is why the explicit
		// ALTERs above exist; a migration that cannot tell whether it worked has the same shape.
		// Re-read the live schema instead, and if anything is missing leave the option UNSET so the
		// next request tries again rather than proceeding on a false promise.
		$missing = [];
		foreach ( $want as $t => $cols_wanted ) {
			$have = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$p}{$t}" );
			foreach ( $cols_wanted as $c ) {
				if ( ! in_array( $c, $have, true ) ) { $missing[] = "$t.$c"; }
			}
		}
		if ( $missing ) {
			error_log( 'AQ Chat: schema v' . self::TABLE_VERSION . ' incomplete, not recording the version — missing ' . implode( ', ', $missing ) );
			return;
		}
		update_option( 'aq_chat_table_version', self::TABLE_VERSION, true );
	}

	// ── Helpers ─────────────────────────────────────────────────────────────

	/** The caller's + peer's ordered pair (low, high). */
	private static function pair( $u1, $u2 ) {
		return $u1 < $u2 ? [ (int) $u1, (int) $u2 ] : [ (int) $u2, (int) $u1 ];
	}

	/**
	 * Has $uid blocked $other?
	 *
	 * A block is a property of a CONVERSATION, not a global list, so no conversation means no
	 * block — which is right: you cannot have blocked somebody you have never spoken to. Public
	 * because blocking has to mean the same thing everywhere a person can reach you, and since
	 * the booking page went live that includes your diary.
	 */
	public static function blocks( $uid, $other ) {
		$c = self::chat_row( (int) $uid, (int) $other );
		return $c ? self::flag( $c, (int) $uid, 'block' ) : false;
	}

	private static function chat_row( $u1, $u2 ) {
		[ $a, $b ] = self::pair( $u1, $u2 );
		return Data::one( 'SELECT * FROM ' . Data::t( 'aq_chats' ) . ' WHERE a_uid = %d AND b_uid = %d', [ $a, $b ] );
	}

	/**
	 * The conversation between these two, created if it does not exist yet — THE ONLY PLACE a row in
	 * aq_chats is minted.
	 *
	 * That exclusivity is the point, and it was a real hole before this existed. `accepted` defaults
	 * to 1 in the schema (so that every conversation predating message requests stays accepted), so
	 * any creation path that forgets to say otherwise silently produces an ACCEPTED conversation.
	 * chat/ttl had exactly that shape: a stranger could set a disappearing-message timer on a
	 * conversation that did not exist, which minted an accepted row, and then write to that member
	 * without ever passing through the request gate at all. Deciding it here, once, means a new
	 * creation path cannot reintroduce the bypass by omission.
	 */
	private static function ensure_chat( $uid, $peer ) {
		$chat = self::chat_row( $uid, $peer );
		if ( $chat ) { return $chat; }
		[ $low, $high ] = self::pair( $uid, $peer );
		Data::upsert( 'aq_chats', [ 'a_uid' => $low, 'b_uid' => $high ], [
			'created'  => Data::now(),
			'starter'  => (int) $uid,
			'accepted' => self::pre_accepted( $uid, $peer ) ? 1 : 0,
		] );
		return self::chat_row( $uid, $peer );
	}



	private static function user_card( $uid ) {
		$u = get_userdata( (int) $uid );
		return [
			'id'     => (int) $uid,
			'name'   => $u ? $u->display_name : 'Quester',
			'slug'   => $u ? $u->user_nicename : '',
			'avatar' => class_exists( '\\AQ\\Verify' ) ? Verify::avatar_url( (int) $uid, 96 ) : '',
		];
	}


	// ── Per-side conversation state (requests · block · mute · pin · archive) ──
	//
	// Every one of these is stored twice, once per side, in a column prefixed a_/b_ by the pair's
	// low/high uid. `side()` turns "me" into that prefix so nothing downstream has to remember
	// which of us is `a`, and `flag()` reads one of my own flags off a chat row.

	/** 'a' or 'b' — which half of this ordered pair the given member is. */
	private static function side( $chat, $uid ) {
		return (int) $chat['a_uid'] === (int) $uid ? 'a' : 'b';
	}

	/** One of $uid's own per-side flags on this conversation (block|mute|pin|arch). */
	private static function flag( $chat, $uid, $name ) {
		return (int) ( $chat[ self::side( $chat, $uid ) . '_' . $name ] ?? 0 ) === 1;
	}

	/** …and the OTHER side's. */
	private static function peer_flag( $chat, $uid, $name ) {
		return (int) ( $chat[ ( self::side( $chat, $uid ) === 'a' ? 'b' : 'a' ) . '_' . $name ] ?? 0 ) === 1;
	}

	/**
	 * Is this conversation still an unanswered REQUEST sitting in $uid's request box?
	 *
	 * True only for the RECIPIENT of an un-accepted conversation. To the person who opened it, their
	 * own outgoing request is just a conversation they started — showing them a "request" box
	 * containing their own message would say nothing they don't know and hide the thread they are
	 * waiting on.
	 */
	private static function is_request( $chat, $uid ) {
		return ! (int) $chat['accepted'] && (int) $chat['starter'] !== (int) $uid;
	}

	/**
	 * Does the recipient already know the sender well enough to skip the request box?
	 *
	 * Following someone is a public, deliberate act that says "I want to hear from this account", so
	 * a message from someone the RECIPIENT follows goes straight to their inbox. The reverse (the
	 * sender following the recipient) is deliberately NOT enough — anyone can follow anyone, so it
	 * would be a one-click bypass of the whole mechanism.
	 */
	private static function pre_accepted( $sender, $peer ) {
		if ( (int) $sender === (int) $peer ) { return true; } // notes to yourself
		return (bool) Data::col(
			'SELECT 1 FROM ' . Data::t( 'aq_follows' ) . ' WHERE follower_id = %d AND target_id = %d LIMIT 1',
			[ (int) $peer, (int) $sender ]
		);
	}

	// ── Liveness (typing + presence) — pure transients, nothing rests in the DB ──

	/**
	 * Refresh the caller's "active now" beacon.
	 *
	 * Presence means "IN a conversation", not "has ArtaQuest open". That distinction is the whole
	 * point: Chat::send only rings the bell and sends the away-email when the recipient is NOT
	 * online, so anything that marks presence on a routine background poll switches those
	 * notifications off. Listing conversations used to do exactly that — so a member who left the
	 * Messages tab open (or, once the dock shipped, ANY tab) was permanently "online" and silently
	 * received no bell and no email for the rest of the session. Only opening a thread
	 * (Chat::messages) or typing in one (Chat::typing) marks presence now.
	 */
	private static function mark_presence( $uid, $chat_id = 0 ) {
		set_transient( 'aq_chat_on_' . (int) $uid, time(), self::PRESENCE_S );
		// …and, when we know WHICH conversation, a per-chat beacon. See in_chat() for why the
		// global flag alone is not safe to gate notifications on.
		if ( $chat_id ) { set_transient( 'aq_chat_in_' . (int) $uid . '_' . (int) $chat_id, 1, self::PRESENCE_S ); }
	}

	/**
	 * Is this member sitting in THIS conversation right now?
	 *
	 * The notification gate has to ask that, not "are they anywhere in chat". The dock keeps a
	 * thread open across page navigation, and its poller marks presence every few seconds — so with
	 * a single global flag, one member reading a conversation with Bob for an hour would look
	 * present to Carol, Dave and Erin too, and every message they sent would arrive with no bell
	 * and no email. Silence from the people you are NOT talking to is the worst failure this
	 * feature has, because nothing on screen shows it is happening.
	 */
	private static function in_chat( $uid, $chat_id ) {
		return $chat_id ? (bool) get_transient( 'aq_chat_in_' . (int) $uid . '_' . (int) $chat_id ) : false;
	}

	/**
	 * GET chat/unread — the caller's badge state, and nothing else: unread messages, waiting
	 * requests, and whether somebody is ringing them right now.
	 *
	 * Deliberately does NOT mark presence: this is what the always-present chat dock polls from
	 * every page, and a badge refresh must never be mistaken for the member sitting in a
	 * conversation (see mark_presence). One indexed COUNT over the conversations they're in.
	 *
	 * MUTED, ARCHIVED, BLOCKED and un-accepted conversations are all excluded from the count. A
	 * badge is a claim that something needs attention: a muted thread by definition does not, and a
	 * stranger's request is counted separately so accepting it is a decision rather than a chore
	 * that arrives pre-attached to the same number as your friends' messages.
	 */
	public static function unread( $req ) {
		self::ensure_tables();
		$uid = Rest::uid();
		if ( ! $uid ) { return Rest::err( 'auth', 'Please sign in.', 401 ); }
		$mine = ' ( CASE WHEN c.a_uid = %d THEN c.a_read ELSE c.b_read END )';
		$n = (int) Data::col(
			'SELECT COUNT(*) FROM ' . Data::t( 'aq_chat_msgs' ) . ' m JOIN ' . Data::t( 'aq_chats' ) . ' c ON c.id = m.chat_id'
			. ' WHERE ( c.a_uid = %d OR c.b_uid = %d ) AND m.sender_id != %d'
			// Only conversations that are actually in the inbox: accepted (or my own outgoing ask),
			// not muted by me, not archived by me, not blocked by me.
			. ' AND ( c.accepted = 1 OR c.starter = %d )'
			. ' AND ( CASE WHEN c.a_uid = %d THEN c.a_mute + c.a_arch + c.a_block ELSE c.b_mute + c.b_arch + c.b_block END ) = 0'
			// Skip conversations with nothing unread BEFORE touching the message table — last_id is
			// the cheap denormalised watermark the list already keeps, and it keeps this badge poll
			// off aq_chat_msgs entirely for every conversation the member is caught up on.
			. ' AND c.last_id >' . $mine
			. ' AND m.id >' . $mine
			// Never count a message the disappearing-message timer has already retired. Rows are
			// purged lazily (on the next read of that chat), so between expiry and purge they still
			// exist — and a badge that counts messages the member can never open is just a lie that
			// cannot be cleared by reading.
			. ' AND ( c.ttl = 0 OR m.created >= %d - c.ttl )',
			[ $uid, $uid, $uid, $uid, $uid, $uid, $uid, Data::now() ]
		);
		return [ 'unread' => $n, 'requests' => self::request_count( $uid ), 'ring' => self::ring_state( $uid ) ];
	}

	/** How many un-accepted conversations are waiting on this member's yes-or-no (never their own). */
	private static function request_count( $uid ) {
		return (int) Data::col(
			'SELECT COUNT(*) FROM ' . Data::t( 'aq_chats' )
			. ' WHERE ( a_uid = %d OR b_uid = %d ) AND accepted = 0 AND starter != %d AND last_id > 0'
			. ' AND ( CASE WHEN a_uid = %d THEN a_block ELSE b_block END ) = 0',
			[ (int) $uid, (int) $uid, (int) $uid, (int) $uid ]
		);
	}

	private static function online( $uid ) {
		return (bool) get_transient( 'aq_chat_on_' . (int) $uid );
	}

	// ── Video calls (Jitsi) ─────────────────────────────────────────────────
	//
	// THE SERVER STORES NO ROOM FOR A 1:1 CALL. A call is proposed as an ordinary message (an rtc
	// offer payload, then a "call" bubble), so the database says "these two people had a call at
	// 14:05" exactly as it says it about a photo. What the server holds beyond that is a short
	// beacon saying somebody is ringing, because a ring has to reach a member who is reading a
	// different page.

	/** POST chat/call {with, action:ring|end} — start or stop ringing the other side. */
	public static function call( $req ) {
		self::ensure_tables();
		if ( Rest::throttle( 'aq_chat_call', 20, 60 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$uid  = Rest::uid();
		$peer = Rest::pint( $req, 'with', 0 );
		if ( ! $peer || ! get_userdata( $peer ) ) { return Rest::err( 'bad_peer', 'No such member', 404 ); }
		if ( Arta::is_arta( $peer ) ) { return Rest::err( 'arta_public_only', 'Arta only talks in public — mention @arta in a post or a comment.', 403 ); }
		$chat = self::chat_row( $uid, $peer );
		if ( ! $chat ) { return Rest::err( 'no_chat', 'Open the conversation first.', 400 ); }
		$act = (string) Rest::p( $req, 'action', 'ring' );
		if ( $act === 'end' ) {
			// `end` is BOTH sides of hanging up, and it has to clear whichever beacon belongs to the
			// caller. Hanging up as the CALLER clears the ring sitting on the callee; declining as the
			// CALLEE clears the one sitting on me. Only the first case existed at first, so declining
			// a call in the thread left the dock's banner ringing for the rest of the 75 seconds —
			// the one moment a member is most certain they have already answered.
			//
			// Each branch verifies the beacon actually belongs to this pair, so neither side can
			// silence a call they are not part of.
			foreach ( [ $peer => $uid, $uid => $peer ] as $holder => $from ) {
				$r = get_transient( 'aq_chat_ring_' . $holder );
				if ( is_array( $r ) && (int) ( $r['from'] ?? 0 ) === (int) $from ) {
					delete_transient( 'aq_chat_ring_' . $holder );
				}
			}
			return [ 'ok' => true ];
		}
		// Ringing is a message, so it obeys the same gates one does: no calling somebody who blocked
		// you, and no calling out of a request the other side has not accepted.
		if ( self::peer_flag( $chat, $uid, 'block' ) ) { return Rest::err( 'blocked', 'You can’t call this member.', 403 ); }
		if ( self::is_request( $chat, $peer ) ) { return Rest::err( 'pending', 'They haven’t accepted your message request yet.', 403 ); }
		$me   = get_userdata( $uid );
		$name = $me ? $me->display_name : 'A member';
		set_transient( 'aq_chat_ring_' . $peer, [ 'from' => $uid, 'chat' => (int) $chat['id'], 'at' => Data::now() ], self::RING_S );
		if ( ! self::flag( $chat, $peer, 'mute' ) ) {
			Notify::push( $peer, 'call', self::safe_sender_name( $name ) . ' is calling you', '', '/messages/?with=' . rawurlencode( $me ? $me->user_nicename : '' ), 'ring' . $chat['id'] . '-' . intdiv( Data::now(), 60 ) );
		}
		return [ 'ok' => true, 'ringing' => true ];
	}

	/** The live inbound ring for this member, or null — carried on the badge poll so a call reaches
	 *  them wherever they are on the site. Never carries the room (see above). */
	private static function ring_state( $uid ) {
		$r = get_transient( 'aq_chat_ring_' . (int) $uid );
		if ( ! is_array( $r ) || empty( $r['from'] ) ) { return null; }
		return [
			'from' => self::user_card( (int) $r['from'] ),
			'chat' => (int) ( $r['chat'] ?? 0 ),
			'at'   => (int) ( $r['at'] ?? 0 ),
		];
	}

	/**
	 * The attachment directory (uploads/aq-chat), created and HARDENED on first use.
	 *
	 * These files must stay publicly fetchable by their (unguessable, 128-bit) name — the recipient's
	 * browser downloads the .bin over plain HTTP — so this is deliberately not the deny-all guard
	 * uploads/bursary-docs uses. They are NOT encrypted any more: the file is the attachment as the
	 * sender uploaded it. What the directory does stop is the rest: no directory listing, and no
	 * chance of a stored blob ever being interpreted as anything but opaque bytes — chat/blob
	 * accepts arbitrary content, so the served type is forced to application/octet-stream and the
	 * client builds a typed object URL itself, from a short whitelist of media types.
	 *
	 * Apache-only, honestly: production is WordPress.com Atomic behind nginx, which ignores
	 * .htaccess. The index.php stops listing everywhere, and the served Content-Type for .bin is
	 * application/octet-stream on both, which is what actually keeps a blob from executing.
	 */
	private static function blob_dir() {
		$up  = wp_upload_dir();
		$dir = trailingslashit( $up['basedir'] ) . 'aq-chat';
		if ( ! is_dir( $dir ) ) { wp_mkdir_p( $dir ); }
		if ( is_dir( $dir ) && ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		if ( is_dir( $dir ) && ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents(
				$dir . '/.htaccess',
				"Options -Indexes\n"
				. "<IfModule mod_headers.c>\n"
				. "Header set X-Content-Type-Options nosniff\n"
				. "Header set Content-Disposition attachment\n"
				. "</IfModule>\n"
				. "<FilesMatch \"\\.bin$\">\n"
				. "ForceType application/octet-stream\n"
				. "</FilesMatch>\n"
			);
		}
		return [ $dir, trailingslashit( $up['baseurl'] ) . 'aq-chat' ];
	}

	private static function unlink_blob( $name ) {
		if ( $name === '' || ! preg_match( '/^[a-f0-9]{32}\.bin$/', $name ) ) { return; }
		[ $dir ] = self::blob_dir();
		$f = $dir . '/' . $name;
		if ( is_file( $f ) ) { @unlink( $f ); }
	}

	/**
	 * Disappearing messages: hard-delete every row (and its attachment) older than the
	 * chat's ttl. Runs on every read/send of the chat, so expiry needs no cron — a message can
	 * outlive its timer only while nobody looks, and the next look removes it.
	 */
	private static function purge_expired( $chat ) {
		$ttl = (int) ( $chat['ttl'] ?? 0 );
		if ( $ttl <= 0 ) { return null; }
		global $wpdb;
		$t      = Data::t( 'aq_chat_msgs' );
		$cutoff = Data::now() - $ttl;
		$dead   = Data::all( "SELECT id, `blob` FROM $t WHERE chat_id = %d AND created < %d", [ (int) $chat['id'], $cutoff ] );
		if ( ! $dead ) { return null; }
		foreach ( $dead as $d ) { self::unlink_blob( (string) $d['blob'] ); }
		$wpdb->query( $wpdb->prepare( "DELETE FROM $t WHERE chat_id = %d AND created < %d", (int) $chat['id'], $cutoff ) );
		return self::resync_last( (int) $chat['id'] );
	}

	/**
	 * Re-point a conversation's denormalised last_id/last_at at the newest row that still exists.
	 *
	 * Rows leave by two doors — the disappearing-message purge and unsend — and neither used to
	 * touch this. A conversation whose last message was removed kept a last_id naming a row that is
	 * gone, which is the cheap watermark the unread badge and the request box both test against:
	 * a request whose only message was unsent stayed in the recipient's Requests list forever,
	 * pointing at nothing.
	 */
	private static function resync_last( $chat_id ) {
		$row = Data::one(
			'SELECT id, created FROM ' . Data::t( 'aq_chat_msgs' ) . ' WHERE chat_id = %d ORDER BY id DESC LIMIT 1',
			[ (int) $chat_id ]
		);
		$synced = [
			'last_id' => $row ? (int) $row['id'] : 0,
			'last_at' => $row ? (int) $row['created'] : 0,
		];
		Data::update( 'aq_chats', $synced, [ 'id' => (int) $chat_id ] );
		return $synced;
	}

	// ── Keys ────────────────────────────────────────────────────────────────






	// ── Conversations ───────────────────────────────────────────────────────

	/**
	 * GET chat/list — the caller's conversations, most recent first (keyset on last_id).
	 *
	 * Each row also ships its LAST message payload (`last`), so the client can draw a one-line
	 * preview — the thing every messenger's list is actually made of. A row written before
	 * encryption was removed has no body; it ships as `legacy` and the client says so.
	 *
	 * ?box= picks WHICH list: `chats` (the inbox), `requests` (strangers waiting on a yes),
	 * `archived`, or `blocked`. One route, because they are one query with a different filter, and
	 * because a conversation moves between them — a request that gets accepted must not need a
	 * different endpoint to appear.
	 */
	public static function list_chats( $req ) {
		self::ensure_tables();
		$uid = Rest::uid();
		if ( ! $uid ) { return Rest::err( 'auth', 'Please sign in.', 401 ); }
		$box = (string) Rest::p( $req, 'box', 'chats' );
		if ( ! in_array( $box, [ 'chats', 'requests', 'archived', 'blocked' ], true ) ) { $box = 'chats'; }
		// No mark_presence here — see mark_presence(). Listing conversations is browsing, not being
		// in one, and marking presence on this poll silently suppressed every bell and away-email
		// for as long as a Messages tab stayed open.
		//
		// The per-side flags are selected as `mine_*` so the filters below read the same whichever
		// half of the pair the caller is.
		$mine = fn( $col ) => "( CASE WHEN c.a_uid = %d THEN c.a_$col ELSE c.b_$col END )";
		$sel  = 'SELECT c.*, ' . $mine( 'block' ) . ' AS mine_block, ' . $mine( 'mute' ) . ' AS mine_mute, '
			. $mine( 'pin' ) . ' AS mine_pin, ' . $mine( 'arch' ) . ' AS mine_arch';
		$args = [ $uid, $uid, $uid, $uid ];       // the four CASE expressions above
		$where = ' FROM ' . Data::t( 'aq_chats' ) . ' c WHERE ( c.a_uid = %d OR c.b_uid = %d )';
		array_push( $args, $uid, $uid );
		if ( $box === 'blocked' ) {
			$where .= ' AND ' . $mine( 'block' ) . ' = 1';
			$args[] = $uid;
		} else {
			$where .= ' AND ' . $mine( 'block' ) . ' = 0';
			$args[] = $uid;
			if ( $box === 'requests' ) {
				// Somebody else's ask, not yet answered — and never an empty shell (a conversation row
				// is created by set_ttl too, and an empty one is not a request).
				$where .= ' AND c.accepted = 0 AND c.starter != %d AND c.last_id > 0';
				$args[] = $uid;
			} elseif ( $box === 'archived' ) {
				$where .= ' AND ' . $mine( 'arch' ) . ' = 1';
				$args[] = $uid;
			} else {
				$where .= ' AND ' . $mine( 'arch' ) . ' = 0 AND ( c.accepted = 1 OR c.starter = %d )';
				array_push( $args, $uid, $uid );
			}
		}
		// Pinned conversations first, then most recent — the one ordering every messenger has, and
		// the reason `pin` exists at all.
		$order = ' ORDER BY ' . $mine( 'pin' ) . ' DESC, c.last_id DESC LIMIT 60';
		$args[] = $uid;
		$rows = Data::all( $sel . $where . $order, $args );
		$items = [];
		foreach ( $rows as $r ) {
			// Disappearing messages expire on READ, and this IS a read — purge BEFORE counting
			// unread or reading last_at/preview so expired rows never leave phantom badges,
			// stale timestamps, or resurrected text in the sidebar.
			$synced = self::purge_expired( $r );
			if ( $synced !== null ) {
				$r['last_id'] = $synced['last_id'];
				$r['last_at'] = $synced['last_at'];
			}
			$is_a   = (int) $r['a_uid'] === $uid;
			$peer   = $is_a ? (int) $r['b_uid'] : (int) $r['a_uid'];
			$seen   = (int) ( $is_a ? $r['a_read'] : $r['b_read'] );
			$unread = 0;
			if ( (int) $r['last_id'] > $seen ) {
				$ttl = (int) ( $r['ttl'] ?? 0 );
				if ( $ttl > 0 ) {
					$unread = (int) Data::col(
						'SELECT COUNT(*) FROM ' . Data::t( 'aq_chat_msgs' )
						. ' WHERE chat_id = %d AND id > %d AND sender_id != %d AND created >= %d',
						[ (int) $r['id'], $seen, $uid, Data::now() - $ttl ]
					);
				} else {
					$unread = (int) Data::col(
						'SELECT COUNT(*) FROM ' . Data::t( 'aq_chat_msgs' )
						. ' WHERE chat_id = %d AND id > %d AND sender_id != %d',
						[ (int) $r['id'], $seen, $uid ]
					);
				}
			}
			// The newest row — read by id (not last_id), so a conversation whose last message was
			// unsent or expired previews the one before it instead of going blank. Oversized
			// payloads are skipped: a preview is one line, and shipping every conversation's full
			// body on a 15s poll would put megabytes on the wire for text that is then truncated.
			// A legacy (encrypted) row has no body at all and is always eligible: it previews as such.
			$last = Data::one(
				'SELECT id, sender_id, body, created FROM ' . Data::t( 'aq_chat_msgs' )
				. ' WHERE chat_id = %d AND ( body IS NULL OR LENGTH(body) <= %d ) ORDER BY id DESC LIMIT 1',
				[ (int) $r['id'], self::PREVIEW_BODY_MAX ]
			);
			$items[] = [
				'id'      => (int) $r['id'],
				'peer'    => self::user_card( $peer ),
				'last_at' => (int) $r['last_at'],
				'unread'  => $unread,
				'online'  => self::online( $peer ),
				'low_uid' => min( $uid, $peer ),
				// Per-side state, from the caller's point of view only. `pending` = they asked and I
				// have not answered; `asked` = I asked and they have not — two different rows in the
				// UI, and the second is the reason an outgoing request stays in my own inbox.
				'pending' => self::is_request( $r, $uid ),
				'asked'   => ! (int) $r['accepted'] && (int) $r['starter'] === $uid,
				'muted'   => (int) ( $r['mine_mute'] ?? 0 ) === 1,
				'pinned'  => (int) ( $r['mine_pin'] ?? 0 ) === 1,
				'archived' => (int) ( $r['mine_arch'] ?? 0 ) === 1,
				'blocked' => (int) ( $r['mine_block'] ?? 0 ) === 1,
				'last'    => $last ? [
					'id'     => (int) $last['id'],
					'sender' => (int) $last['sender_id'],
					'legacy' => $last['body'] === null,
					'body'   => $last['body'] === null ? '' : (string) $last['body'],
					'at'     => (int) $last['created'],
				] : null,
			];
		}
		return [
			'items'    => $items,
			'me'       => $uid,
			'box'      => $box,
			// Always shipped, whichever box was asked for, so the tab that is NOT on screen can still
			// carry its badge without a second request.
			'requests' => self::request_count( $uid ),
			// …and the inbound ring, for the same reason: while a surface is showing the list, the
			// badge poll is switched OFF (chat-store), so this is the only thing still asking.
			'ring'     => self::ring_state( $uid ),
		];
	}


	/**
	 * POST chat/relation {with, action} — every per-side decision about one conversation in one
	 * route: accept · decline · block · unblock · mute · unmute · pin · unpin · archive · unarchive.
	 *
	 * They are one route because they are one row and one shape of authorisation — "this is MY side
	 * of MY conversation" — and because the alternative is ten near-identical handlers that drift.
	 *
	 * ACCEPT and DECLINE are the two ends of a message request. Accepting is permanent and mutual:
	 * the conversation becomes an ordinary one for both of us. Declining sets my block flag, which
	 * is honest about what declining actually does — it stops them writing — and, unlike deleting
	 * the thread, does not reach into the other person's copy of a conversation they can still see.
	 * It is reversible from the Blocked list; nothing here destroys a message.
	 */
	public static function relation( $req ) {
		self::ensure_tables();
		if ( Rest::throttle( 'aq_chat_rel', 40, 60 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$uid  = Rest::uid();
		$peer = Rest::pint( $req, 'with', 0 );
		if ( ! $peer || ! get_userdata( $peer ) ) { return Rest::err( 'bad_peer', 'No such member', 404 ); }
		$act  = (string) Rest::p( $req, 'action', '' );
		$chat = self::chat_row( $uid, $peer );
		if ( ! $chat ) { return Rest::err( 'no_chat', 'No conversation with that member.', 404 ); }
		$s = self::side( $chat, $uid );
		// action → the column it sets and the value it sets. `accept` is the one that is not a
		// per-side flag: it clears the request for BOTH sides, which is the whole point of accepting.
		$map = [
			'accept'    => [ 'accepted', 1 ],
			'decline'   => [ $s . '_block', 1 ],
			'block'     => [ $s . '_block', 1 ],
			'unblock'   => [ $s . '_block', 0 ],
			'mute'      => [ $s . '_mute', 1 ],
			'unmute'    => [ $s . '_mute', 0 ],
			'pin'       => [ $s . '_pin', 1 ],
			'unpin'     => [ $s . '_pin', 0 ],
			'archive'   => [ $s . '_arch', 1 ],
			'unarchive' => [ $s . '_arch', 0 ],
		];
		if ( ! isset( $map[ $act ] ) ) { return Rest::err( 'bad_action', 'Unknown action.', 400 ); }
		// ONLY THE RECIPIENT MAY ACCEPT. Every other action here is per-side and therefore
		// self-authorising — but `accept` is the one that clears the request for BOTH of us, so
		// without this the person who opened the conversation could accept their own request and
		// walk straight past the gate. The cap on messages would still hold; the request box, the
		// one-notification rule and the recipient's actual consent would not.
		if ( $act === 'accept' && (int) $chat['starter'] === $uid && (int) $chat['accepted'] !== 1 ) {
			return Rest::err( 'not_yours', 'Only the person you wrote to can accept a message request.', 403 );
		}
		[ $col, $val ] = $map[ $act ];
		$patch = [ $col => $val ];
		// Accepting also un-blocks and un-archives: saying yes to someone can't leave the thread in
		// a box where the yes has no visible effect.
		if ( $act === 'accept' ) { $patch[ $s . '_block' ] = 0; $patch[ $s . '_arch' ] = 0; }
		// Un-blocking a conversation you never accepted returns it to the request box rather than
		// silently letting them back into your inbox.
		Data::update( 'aq_chats', $patch, [ 'id' => (int) $chat['id'] ] );
		$fresh = self::chat_row( $uid, $peer );
		return [
			'ok'       => true,
			'action'   => $act,
			'pending'  => self::is_request( $fresh, $uid ),
			'blocked'  => self::flag( $fresh, $uid, 'block' ),
			'muted'    => self::flag( $fresh, $uid, 'mute' ),
			'pinned'   => self::flag( $fresh, $uid, 'pin' ),
			'archived' => self::flag( $fresh, $uid, 'arch' ),
			'requests' => self::request_count( $uid ),
		];
	}

	/**
	 * GET chat/members?q=&cursor= — the member DIRECTORY with live presence: everyone you could
	 * write to, and who is online right now.
	 *
	 * There is nothing to hide here — the whole user table is already public in /data/ — so this
	 * exposes exactly what that does plus the presence beacon, and no more. Ordered online-first
	 * (then by name) so the answer to "who is around?" is the top of the list. Every member can be messaged:
	 * there is no key to have or lack.
	 *
	 * Presence lives in per-user transients, which SQL cannot ORDER BY — so this reads a bounded
	 * window (SCAN_MAX) and sorts in PHP.
	 *
	 * Deliberately ONE page, no cursor. A keyset cursor is the house rule for every other list, but
	 * it cannot be honest here: the sort key is live presence, so a member coming online between two
	 * requests reshuffles the order underneath a positional cursor and the second page silently
	 * duplicates and drops people. One bounded, self-consistent answer — with `listed`/`total` saying
	 * plainly when it is bounded — beats a paginated one that lies. Search narrows it.
	 */
	const SCAN_MAX = 200;

	public static function members( $req ) {
		self::ensure_tables();
		global $wpdb;
		$uid = Rest::uid();
		if ( ! $uid ) { return Rest::err( 'auth', 'Please sign in.', 401 ); }
		if ( Rest::throttle( 'aq_chat_dir', 40, 60 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		// No mark_presence here either — browsing the member directory is not being in a chat.

		$q = trim( (string) Rest::p( $req, 'q', '' ) );

		// Service accounts are not people to strike up a conversation with. Excluded in SQL, not
		// after the fact, so `total` counts exactly what the list can show — otherwise the footer
		// ("showing the first N of M") would report a shortfall that is really just the bots.
		$bot   = (int) get_option( 'aq_artabot_uid', 0 );
		$where = 'WHERE u.ID != %d AND u.ID != %d'
			. " AND u.ID NOT IN ( SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = '_aq_is_bot' AND meta_value != '' )";
		$args  = [ $uid, $bot ];
		if ( $q !== '' ) {
			$like   = '%' . $wpdb->esc_like( $q ) . '%';
			$where .= ' AND ( u.display_name LIKE %s OR u.user_nicename LIKE %s )';
			$args[] = $like;
			$args[] = $like;
		}
		// Bounded scan: presence lives in transients that SQL cannot sort on, so a window is read and
		// ordered in PHP. `total` vs `listed` lets the UI say so rather than silently truncating.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} u $where", $args ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT u.ID, u.display_name, u.user_nicename FROM {$wpdb->users} u $where ORDER BY u.display_name ASC LIMIT %d", array_merge( $args, [ self::SCAN_MAX ] ) )
		) ?: [];

		$ids = array_map( fn( $u ) => (int) $u->ID, $rows );

		// Prime the caches ONCE for the whole window. Read naively, each row cost a get_userdata, a
		// usermeta fetch (avatar + flag) and a transient lookup — ~3 queries per member, so a 200-row
		// directory refreshing every 20s was ~600 queries a tick, per open tab.
		if ( $ids ) {
			cache_users( $ids );
			update_meta_cache( 'user', $ids );
		}
		// Presence in ONE query too. An expiring transient is not autoloaded, so get_transient() per
		// member is a fresh options read each — 200 members would be hundreds of queries a tick. The
		// expiry sibling is checked here exactly as get_transient would, so a stale beacon still reads
		// as offline. With a persistent object cache present, fall back to the normal path.
		$live = [];
		if ( $ids && ! wp_using_ext_object_cache() ) {
			$names = array_map( fn( $i ) => '_transient_aq_chat_on_' . $i, $ids );
			$exp   = array_map( fn( $i ) => '_transient_timeout_aq_chat_on_' . $i, $ids );
			$all   = array_merge( $names, $exp );
			$ph    = implode( ',', array_fill( 0, count( $all ), '%s' ) );
			$rowsO = (array) $wpdb->get_results( $wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ($ph)", $all
			) );
			$val = []; $till = [];
			foreach ( $rowsO as $o ) {
				if ( strpos( $o->option_name, '_transient_timeout_aq_chat_on_' ) === 0 ) {
					$till[ (int) substr( $o->option_name, strlen( '_transient_timeout_aq_chat_on_' ) ) ] = (int) $o->option_value;
				} else {
					$val[ (int) substr( $o->option_name, strlen( '_transient_aq_chat_on_' ) ) ] = true;
				}
			}
			$now = time();
			foreach ( $ids as $i ) { $live[ $i ] = isset( $val[ $i ] ) && ( $till[ $i ] ?? 0 ) > $now; }
		}
		$is_online = fn( $id ) => array_key_exists( $id, $live ) ? $live[ $id ] : self::online( $id );

		$items = [];
		foreach ( $rows as $u ) {
			$id = (int) $u->ID;
			$items[] = [
				'id'      => $id,
				'name'    => (string) $u->display_name,
				'slug'    => (string) $u->user_nicename,
				'avatar'  => Verify::avatar_url( $id, 96 ),
				'online'  => $is_online( $id ),
			];
		}
		// Online first, then alphabetical — a stable, predictable directory.
		usort( $items, function ( $a, $b ) {
			if ( $a['online'] !== $b['online'] ) { return $a['online'] ? -1 : 1; }
			return strcasecmp( $a['name'], $b['name'] );
		} );

		return [
			'items'  => $items,
			'total'  => $total,
			'online' => count( array_filter( $items, fn( $m ) => $m['online'] ) ),
			'listed' => count( $items ),
			// True when the directory is showing a bounded slice of a larger membership — the UI says
			// so rather than pretending the list is everyone. Note the window is the alphabetically
			// first SCAN_MAX, so beyond that "online first" orders only what was scanned; search is
			// the way to reach anyone outside it.
			'capped' => $total > count( $items ),
		];
	}

	/**
	 * GET chat/peer?user=<slug|id> — resolve a member to their card, so a conversation can be opened
	 * from a handle or a profile link. (This was chat/keys, which also returned the member's device
	 * key; there are no keys now, so it is only the card.)
	 */
	public static function peer( $req ) {
		self::ensure_tables();
		if ( ! Rest::uid() ) { return Rest::err( 'auth', 'Please sign in.', 401 ); }
		if ( Rest::throttle( 'aq_chat_peer', 60, 60 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$who = trim( (string) Rest::p( $req, 'user', '' ) );
		$u   = ctype_digit( $who ) ? get_userdata( (int) $who ) : get_user_by( 'slug', sanitize_title( $who ) );
		if ( ! $u ) { return Rest::err( 'not_found', 'No such member', 404 ); }
		return [ 'user' => self::user_card( $u->ID ) ];
	}

	/**
	 * GET chat/messages?with=<uid>&cursor=|&after= — one conversation's messages.
	 * cursor pages BACK through history (DESC keyset, like every list); `after` returns only rows
	 * newer than an id (ASC) — the live-polling path. Each row carries its plain JSON payload
	 * (`body`); a row from before encryption was removed has none and is flagged `legacy`.
	 */
	public static function messages( $req ) {
		self::ensure_tables();
		$uid = Rest::uid();
		if ( ! $uid ) { return Rest::err( 'auth', 'Please sign in.', 401 ); }
		$peer = Rest::pint( $req, 'with', 0 );
		// Self-chat is allowed — 'notes to yourself' (operator 2026-07-14).
		if ( ! $peer || ! get_userdata( $peer ) ) { return Rest::err( 'bad_peer', 'No such member', 404 ); }
		$chat  = self::chat_row( $uid, $peer );
		// Presence is marked for THIS conversation as well as globally, so a thread the member keeps
		// open in the dock never silences the people they are not talking to (see in_chat()).
		self::mark_presence( $uid, $chat ? (int) $chat['id'] : 0 );
		$items = [];
		$next  = null;
		if ( $chat ) {
			self::purge_expired( $chat );
			$after = Rest::pint( $req, 'after', 0 );
			if ( $after > 0 ) {
				$items = Data::all(
					'SELECT id, sender_id, body, `blob`, created FROM ' . Data::t( 'aq_chat_msgs' )
					. ' WHERE chat_id = %d AND id > %d ORDER BY id ASC LIMIT 100',
					[ (int) $chat['id'], $after ]
				);
			} else {
				[ $items, $next ] = Data::page(
					'aq_chat_msgs', 'chat_id = %d', [ (int) $chat['id'] ],
					Rest::pint( $req, 'cursor', 0 ), Rest::pint( $req, 'limit', 50 ),
					'DESC', 'id', [ 'id', 'sender_id', 'body', 'blob', 'created' ]
				);
			}
			// Mark the caller's side read up to the newest row they just received.
			$max = 0;
			foreach ( $items as $m ) { $max = max( $max, (int) $m['id'] ); }
			if ( $max > 0 ) {
				$col = (int) $chat['a_uid'] === $uid ? 'a_read' : 'b_read';
				if ( $max > (int) $chat[ $col ] ) {
					Data::update( 'aq_chats', [ $col => $max ], [ 'id' => (int) $chat['id'] ] );
					// They have caught up, so re-arm the email cooldown: the NEXT message that lands
					// while they are away should be announced, not eaten by a cooldown left over
					// from the batch they just finished reading.
					self::clear_dm_mail_cooldown( $uid, $peer );
				}
			}
		}
		// Liveness + receipt facts for the header/ticks: is the peer here, are they typing to ME,
		// and what's the newest of MY messages they've seen (their read watermark).
		$peer_read = 0;
		if ( $chat ) {
			$peer_read = (int) ( (int) $chat['a_uid'] === $peer ? $chat['a_read'] : $chat['b_read'] );
		}
		// How many more messages this member may add to a request the other side has not answered —
		// shown in the composer, so the cap is a visible rule rather than a refusal that arrives
		// without warning at the fourth message.
		$left = self::REQUEST_MAX;
		if ( $chat && ! (int) $chat['accepted'] && (int) $chat['starter'] === $uid ) {
			$left = max( 0, self::REQUEST_MAX - (int) Data::col(
				'SELECT COUNT(*) FROM ' . Data::t( 'aq_chat_msgs' ) . ' WHERE chat_id = %d AND sender_id = %d',
				[ (int) $chat['id'], $uid ]
			) );
		}
		return [
			'chat_id'     => $chat ? (int) $chat['id'] : 0,
			'me'          => $uid,
			'peer'        => self::user_card( $peer ),
			// The caller's side of this conversation — what the thread header and composer need to
			// know before showing a send box: is this an unanswered request (mine or theirs), have
			// either of us blocked the other, is it muted/pinned/archived.
			'pending'      => $chat ? self::is_request( $chat, $uid ) : false,
			'asked'        => $chat ? ( ! (int) $chat['accepted'] && (int) $chat['starter'] === $uid ) : false,
			// BEFORE the first word is typed, not after it is sent. `asked` can only be true once a
			// message exists, so someone writing to a stranger learned their message was a request —
			// capped at three, deliverable only if the other side agrees — from a line that appeared
			// AFTERWARDS. This is the same question asked one moment earlier: if I write here now,
			// is it a request? Only meaningful while the conversation does not exist yet.
			'will_request' => $chat ? false : ! self::pre_accepted( $uid, $peer ),
			'request_left' => $left,
			'blocked'      => $chat ? self::flag( $chat, $uid, 'block' ) : false,
			'blocked_by'   => $chat ? self::peer_flag( $chat, $uid, 'block' ) : false,
			'muted'        => $chat ? self::flag( $chat, $uid, 'mute' ) : false,
			'pinned'       => $chat ? self::flag( $chat, $uid, 'pin' ) : false,
			'archived'     => $chat ? self::flag( $chat, $uid, 'arch' ) : false,
			'ttl'         => $chat ? (int) $chat['ttl'] : 0,
			'peer_read'   => $peer_read,
			'peer_online' => self::online( $peer ),
			'peer_typing' => $chat ? (bool) get_transient( 'aq_chat_typing_' . (int) $chat['id'] . '_' . $peer ) : false,
			'items'       => array_map( fn( $m ) => [
				'id'     => (int) $m['id'],
				'sender' => (int) $m['sender_id'],
				// NULL body = written while ArtaChat was still encrypted. Flagged, never shipped.
				'legacy' => ! isset( $m['body'] ),
				'body'   => isset( $m['body'] ) ? (string) $m['body'] : '',
				'blob'   => isset( $m['body'] ) ? (string) ( $m['blob'] ?? '' ) : '',
				'at'     => (int) $m['created'],
			], $items ),
			'next'        => $next,
		];
	}

	/**
	 * Validate and normalise one message payload (the JSON string a client sends as `body`).
	 *
	 * Used by every plain-text message route (DMs here, rooms in Rooms::send). Returns
	 * [ json, blob, error ]: json is the cleaned payload re-encoded (null on refusal), blob is the
	 * attachment file name it references ('' when none), error is a member-readable sentence.
	 *
	 * This is validation, not HTML escaping: a message is stored as the text the member wrote and is
	 * escaped by whatever displays it (React text nodes in the client; nothing here renders it).
	 * What the server does enforce: valid UTF-8, no control characters, a size ceiling, a whitelist
	 * of payload kinds, a bounded nesting depth, and — for attachments — that the reference names a
	 * file in our own blob store (the URL is rebuilt here, never trusted), so a payload can never
	 * point another member's browser at somebody else's host.
	 */
	public static function clean_payload( $raw ) {
		if ( ! is_string( $raw ) || trim( $raw ) === '' ) { return [ null, '', 'Message is empty.' ]; }
		if ( strlen( $raw ) > self::BODY_MAX ) { return [ null, '', 'Message is too long.' ]; }
		if ( wp_check_invalid_utf8( $raw ) === '' ) { return [ null, '', 'Message is not valid text.' ]; }
		$j = json_decode( $raw, true, 8 );
		if ( ! is_array( $j ) || array_is_list( $j ) || (int) ( $j['v'] ?? 0 ) !== 2
			|| ! is_string( $j['t'] ?? null ) || ! in_array( $j['t'], self::TYPES, true ) ) {
			return [ null, '', 'Unrecognised message.' ];
		}
		try { $j = self::clean_val( $j, 0 ); } catch ( \RuntimeException $e ) { return [ null, '', 'Message is malformed.' ]; }
		$t = $j['t'];
		// The kinds that carry words must actually carry some.
		if ( ( $t === 'text' || $t === 'edit' ) && ( ! is_string( $j['body'] ?? null ) || trim( $j['body'] ) === '' ) ) {
			return [ null, '', 'Message is empty.' ];
		}
		if ( ( $t === 'edit' || $t === 'del' || $t === 'react' ) && (int) ( $j['ref'] ?? 0 ) < 1 ) {
			return [ null, '', 'Malformed message.' ];
		}
		if ( $t === 'react' && ( ! is_string( $j['emoji'] ?? null ) || $j['emoji'] === '' || mb_strlen( $j['emoji'] ) > 32 ) ) {
			return [ null, '', 'Malformed reaction.' ];
		}
		if ( $t === 'stick' && ( ! is_string( $j['id'] ?? null ) || $j['id'] === '' || strlen( $j['id'] ) > 64 ) ) {
			return [ null, '', 'Malformed sticker.' ];
		}
		$blob = '';
		if ( $t === 'img' || $t === 'voice' || $t === 'file' ) {
			$att  = is_array( $j['att'] ?? null ) ? $j['att'] : [];
			$name = (string) ( $att['blob'] ?? '' );
			if ( ! preg_match( '/^[a-f0-9]{32}\.bin$/', $name ) ) { return [ null, '', 'Malformed attachment reference.' ]; }
			[ $bdir, $burl ] = self::blob_dir();
			if ( ! is_file( $bdir . '/' . $name ) ) { return [ null, '', 'No such attachment.' ]; }
			$mime = strtolower( trim( (string) ( $att['mime'] ?? '' ) ) );
			if ( ! preg_match( '#^[a-z0-9][a-z0-9.+-]{0,62}/[a-z0-9][a-z0-9.+-]{0,62}$#', $mime ) ) { $mime = 'application/octet-stream'; }
			$clean = [ 'blob' => $name, 'url' => $burl . '/' . $name, 'mime' => $mime, 'size' => max( 0, min( self::BLOB_MAX, (int) ( $att['size'] ?? 0 ) ) ) ];
			foreach ( [ 'w', 'h', 'dur' ] as $k ) {
				if ( isset( $att[ $k ] ) ) { $clean[ $k ] = max( 0, min( 100000, (int) $att[ $k ] ) ); }
			}
			if ( ! empty( $att['gif'] ) ) { $clean['gif'] = true; }
			if ( is_string( $att['name'] ?? null ) && $att['name'] !== '' ) { $clean['name'] = mb_substr( $att['name'], 0, 200 ); }
			$j['att'] = $clean;
			$blob     = $name;
		}
		$json = wp_json_encode( $j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) || strlen( $json ) > self::BODY_MAX ) { return [ null, '', 'Message is too long.' ]; }
		return [ $json, $blob, '' ];
	}

	/** Recursive scrub for clean_payload: strings lose control characters (newline and tab stay),
	 *  keys must be plain identifiers, depth and breadth are bounded. Throws on anything else. */
	private static function clean_val( $v, $depth ) {
		if ( $depth > 5 ) { throw new \RuntimeException( 'depth' ); }
		if ( is_string( $v ) ) {
			if ( strlen( $v ) > self::STR_MAX ) { throw new \RuntimeException( 'long' ); }
			return (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $v );
		}
		if ( is_int( $v ) || is_float( $v ) || is_bool( $v ) || $v === null ) { return $v; }
		if ( is_array( $v ) ) {
			if ( count( $v ) > 600 ) { throw new \RuntimeException( 'wide' ); }
			$out = [];
			foreach ( $v as $k => $x ) {
				if ( is_string( $k ) && ! preg_match( '/^[A-Za-z0-9_]{1,24}$/', $k ) ) { throw new \RuntimeException( 'key' ); }
				$out[ $k ] = self::clean_val( $x, $depth + 1 );
			}
			return $out;
		}
		throw new \RuntimeException( 'type' );
	}

	/**
	 * POST chat/send {to, body, notify?} — append one message. `body` is the JSON payload (see
	 * clean_payload). Everything that gates a message that was never about encryption still applies,
	 * in this order: sign-in, the rate limit, the recipient exists and is a member, the payload is
	 * valid, the recipient has not blocked the sender, and a message request is capped at
	 * REQUEST_MAX. Creates the conversation row on first contact. No device key is needed by either
	 * side: every member can be messaged.
	 */
	public static function send( $req ) {
		self::ensure_tables();
		if ( Rest::throttle( 'aq_chat_send', 30, 60 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$uid  = Rest::uid();
		$peer = Rest::pint( $req, 'to', 0 );
		// Self-chat is allowed — 'notes to yourself' (operator 2026-07-14).
		if ( ! $peer || ! get_userdata( $peer ) ) { return Rest::err( 'bad_peer', 'No such member', 404 ); }
		if ( Arta::is_arta( $peer ) ) { return Rest::err( 'arta_public_only', 'Arta only talks in public — mention @arta in a post or a comment.', 403 ); }
		[ $body, $blob, $why ] = self::clean_payload( Rest::p( $req, 'body', '' ) );
		if ( $body === null ) { return Rest::err( 'bad_body', $why, 400 ); }
		// First contact mints the row, and ensure_chat() is where "conversation or REQUEST" is decided.
		$chat = self::ensure_chat( $uid, $peer );
		if ( ! $chat ) { return Rest::err( 'server_error', 'Could not open the conversation.', 500 ); }
		// ── The two gates a message has to pass before it is stored ──
		// Blocked: silence, stated plainly to the sender. Telling them is the honest option — a
		// message that vanishes without a word is worse for everyone, and blocking is public
		// metadata in this database anyway, so pretending otherwise would fool nobody.
		if ( self::peer_flag( $chat, $uid, 'block' ) ) {
			return Rest::err( 'blocked', 'This member isn’t accepting messages from you.', 403 );
		}
		// Request: the sender gets REQUEST_MAX messages to say who they are, and then it waits.
		if ( ! (int) $chat['accepted'] ) {
			if ( (int) $chat['starter'] === $uid ) {
				$sent = (int) Data::col(
					'SELECT COUNT(*) FROM ' . Data::t( 'aq_chat_msgs' ) . ' WHERE chat_id = %d AND sender_id = %d',
					[ (int) $chat['id'], $uid ]
				);
				if ( $sent >= self::REQUEST_MAX ) {
					return Rest::err( 'pending', 'They haven’t accepted your message request yet — you can write again once they do.', 403 );
				}
			} else {
				// Replying IS accepting. There is no way to answer a request by accident, so asking
				// the recipient to press a button they have already effectively pressed is friction
				// with nothing on the other side of it.
				Data::update( 'aq_chats', [ 'accepted' => 1 ], [ 'id' => (int) $chat['id'] ] );
				$chat['accepted'] = 1;
			}
		}
		self::purge_expired( $chat );
		delete_transient( 'aq_chat_typing_' . (int) $chat['id'] . '_' . $uid ); // sending ends "typing…"
		$now = Data::now();
		$id  = Data::insert( 'aq_chat_msgs', [
			'chat_id'   => (int) $chat['id'],
			'sender_id' => $uid,
			// akid/bkid/iv/ct are the legacy ciphertext columns: unused, left empty on new rows.
			'akid'      => 0,
			'bkid'      => 0,
			'iv'        => '',
			'ct'        => '',
			'blob'      => $blob,
			'body'      => $body,
			'created'   => $now,
		] );
		// A FAILED INSERT MUST NOT REPORT SUCCESS: the client would believe a message was stored
		// that was never written.
		if ( ! $id ) { return Rest::err( 'server_error', 'Could not store the message.', 500 ); }
		// Sender has trivially "read" their own message.
		$col = (int) $chat['a_uid'] === $uid ? 'a_read' : 'b_read';
		Data::update( 'aq_chats', [ 'last_id' => $id, 'last_at' => $now, $col => $id ], [ 'id' => (int) $chat['id'] ] );
		// Bell + email only when the peer isn't actively in chat (presence beacon dark) — an online
		// peer sees the message arrive live.
		//
		// `notify` is the sender's client saying "this row is a real message, not a reaction, an
		// edit or a tombstone". The server could work that out from the payload, but the
		// hint predates it and is kept as the single switch. It is a HINT, not a permission — a hostile client can
		// only silence or repeat notifications it was already entitled to send to that one peer, and
		// the cooldown below bounds the repeat. Absent (older clients) = notify, so nothing regresses.
		// The gate is "are they in THIS conversation", not "are they anywhere in chat" — otherwise one
		// thread left open in the dock would silence every OTHER sender for as long as it stayed open.
		//
		// A MUTED conversation and an already-announced REQUEST are both silent. A request rings
		// once — the first message — and then the other two the sender is allowed say nothing more
		// than the first did: the recipient has been told somebody is asking, and repeating it is
		// how a request box becomes the thing it was built to prevent.
		$is_request = ! (int) $chat['accepted'] && (int) $chat['starter'] === $uid;
		$first_ask  = $is_request && (int) Data::col(
			'SELECT COUNT(*) FROM ' . Data::t( 'aq_chat_msgs' ) . ' WHERE chat_id = %d AND sender_id = %d',
			[ (int) $chat['id'], $uid ]
		) === 1;
		if ( $peer !== $uid
			&& (int) Rest::p( $req, 'notify', 1 ) === 1
			&& ! self::in_chat( $peer, (int) $chat['id'] )
			&& ! self::flag( $chat, $peer, 'mute' )
			&& ( ! $is_request || $first_ask ) ) {
			$me   = get_userdata( $uid );
			$name = $me ? $me->display_name : 'A member';
			Notify::push(
				$peer, 'dm',
				$name . ( $is_request ? ' wants to message you' : ' sent you a message' ),
				'', '/messages/', 'dm' . $id
			);
			self::email_dm( $peer, $uid, $name, (int) $chat['id'], $id, $is_request );
		}
		return [ 'ok' => true, 'id' => $id, 'chat_id' => (int) $chat['id'], 'at' => $now, 'request' => $is_request ];
	}

	/**
	 * Email the recipient that a message is waiting, while they are away.
	 *
	 * NOT IMMEDIATELY — after QUIET_S. An email about an unread message is only worth sending if the
	 * message is still unread when it arrives, and the overwhelmingly common case is that it is not:
	 * someone is mid-conversation, steps away for ninety seconds, comes back. Sending on the instant
	 * the presence beacon goes dark turned every such pause into an inbox item about a message the
	 * member had already read by the time they saw the notification. So the send is scheduled a few
	 * minutes out and RE-CHECKED at the last moment against the read watermark: read it in the
	 * meantime — on any device, in the dock, anywhere — and the email is simply never sent.
	 *
	 * This is a stranger-triggered email sent from ArtaQuest's ONE signing identity — the same one
	 * sign-in codes go out on — so it is treated as an abuse surface first and a feature second:
	 *
	 *  • THREE limits, not one. Per pair (a burst of chat is one email), per RECIPIENT across all
	 *    senders (so N accounts cannot gang up on one inbox), and per SENDER across all recipients
	 *    (so one account cannot spray the member list). The pair cooldown alone bounded neither.
	 *  • The sender's name is SCRUBBED, not trusted. display_name is member-controlled and lands in
	 *    the subject line and — after the body's auto-linker — could otherwise become a live
	 *    hyperlink inside a DKIM-signed ArtaQuest email: a ready-made phishing lure. URLs are
	 *    stripped, entities decoded, CR/LF removed (header injection), length capped.
	 *  • The send is DEFERRED to cron. wp_mail with Vault SMTP opens an authenticated socket with a
	 *    10s timeout; doing that inline made the recipient's mail server a dependency of the
	 *    sender's message going through.
	 *  • Opt-out (`aq_dm_email_off`) is honoured, and the claim is only kept if the mail actually
	 *    goes out — a relay hiccup must not silence the next 30 minutes.
	 */
	const EMAIL_COOLDOWN = 1800;      // per conversation
	const EMAIL_RCPT_MAX = 6;         // …per recipient, across ALL senders
	const EMAIL_RCPT_WINDOW = 3600;
	const EMAIL_SENDER_MAX = 20;      // …per sender, across ALL recipients
	const EMAIL_SENDER_WINDOW = 86400;
	/** How long a message must sit UNREAD before we email about it. Long enough that stepping away
	 *  from an open conversation costs nobody an inbox item; short enough to still be a notification
	 *  rather than a digest. */
	const EMAIL_QUIET_S = 300;

	/** A member-controlled name made safe for a subject header and an auto-linking HTML body. */
	private static function safe_sender_name( $name ) {
		$n = wp_specialchars_decode( (string) $name, ENT_QUOTES ); // WP stores it entity-encoded
		$n = preg_replace( '#\b(?:https?://|www\.)\S*#i', '', $n );        // no links…
		$n = preg_replace( '#\b[\w.-]+\.(?:com|net|org|io|ru|xyz|link)\b#i', '', $n ); // …or bare domains
		$n = str_replace( [ "\r", "\n", "\t" ], ' ', (string) $n );        // no header injection
		$n = trim( preg_replace( '/\s+/', ' ', $n ) );
		$n = mb_substr( $n, 0, 40 );
		return $n !== '' ? $n : 'A member';
	}

	private static function email_dm( $peer, $from, $sender_name, $chat_id = 0, $msg_id = 0, $is_request = false ) {
		$peer = (int) $peer;
		$from = (int) $from;
		if ( get_user_meta( $peer, 'aq_dm_email_off', true ) ) { return; }

		$pair = 'aq_dm_mail_' . $peer . '_' . $from;
		if ( get_transient( $pair ) ) { return; }
		// Volume caps BEFORE the claim, so a blocked send doesn't also burn the pair cooldown.
		$rk = 'aq_dm_mail_rcpt_' . $peer;
		$sk = 'aq_dm_mail_send_' . $from;
		if ( (int) get_transient( $rk ) >= self::EMAIL_RCPT_MAX ) { return; }
		if ( (int) get_transient( $sk ) >= self::EMAIL_SENDER_MAX ) { return; }

		$u = get_userdata( $peer );
		if ( ! $u || ! is_email( $u->user_email ) ) { return; }

		// The cooldown is claimed NOW rather than at send time, so a burst of ten messages schedules
		// one email, not ten that each discover the others at the last moment.
		set_transient( $pair, 1, self::EMAIL_COOLDOWN );
		set_transient( $rk, (int) get_transient( $rk ) + 1, self::EMAIL_RCPT_WINDOW );
		set_transient( $sk, (int) get_transient( $sk ) + 1, self::EMAIL_SENDER_WINDOW );

		// Off the request path — the sender's message is already stored and must not wait on SMTP —
		// and QUIET_S out, so a member who reads it in the meantime is never emailed at all.
		wp_schedule_single_event(
			time() + self::EMAIL_QUIET_S, 'aq_dm_email',
			[ $peer, self::safe_sender_name( $sender_name ), (int) $chat_id, (int) $msg_id, $is_request ? 1 : 0 ]
		);
	}

	/**
	 * Cron target for the deferred DM email. Fail-soft: a bounce never costs anyone their message,
	 * and a failed send releases the pair cooldown so the next message can still be announced.
	 *
	 * The LAST-MOMENT CHECK lives here: an email about an unread message is only true while the
	 * message is unread. `$msg_id` is compared with the recipient's own read watermark, so anything
	 * they caught up on during the quiet window is silently dropped.
	 */
	public static function send_dm_email( $peer, $sender_name, $chat_id = 0, $msg_id = 0, $is_request = 0 ) {
		$u = get_userdata( (int) $peer );
		if ( ! $u || ! is_email( $u->user_email ) || ! class_exists( '\\AQ\\Mailer' ) ) { return; }
		if ( get_user_meta( (int) $peer, 'aq_dm_email_off', true ) ) { return; } // opted out since
		// Still unread? (Older scheduled events carry no ids — those send, as they always did.)
		if ( $chat_id && $msg_id ) {
			$c = Data::one( 'SELECT a_uid, b_uid, a_read, b_read FROM ' . Data::t( 'aq_chats' ) . ' WHERE id = %d', [ (int) $chat_id ] );
			if ( ! $c ) { return; } // conversation gone (declined, purged) — nothing to announce
			$is_a = (int) $c['a_uid'] === (int) $peer;
			$read = (int) ( $is_a ? $c['a_read'] : $c['b_read'] );
			if ( $read >= (int) $msg_id ) {
				// They read it. Release the pair cooldown so the NEXT message that lands while they
				// are away is announced normally instead of inheriting this one's silence.
				self::clear_dm_mail_cooldown( (int) $peer, (int) ( $is_a ? $c['b_uid'] : $c['a_uid'] ) );
				return;
			}
		}
		$ok = false;
		try {
			$ok = (bool) Mailer::send(
				(int) $is_request ? 'dm_request' : 'dm_received',
				$u->user_email, [ 'sender' => (string) $sender_name ]
			);
		} catch ( \Throwable $e ) { $ok = false; }
		if ( ! $ok ) {
			// Don't hold a 30-minute silence for an email that never left.
			global $wpdb;
			$like = $wpdb->esc_like( 'aq_dm_mail_' . (int) $peer . '_' ) . '%';
			foreach ( (array) $wpdb->get_col( $wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", '_transient_' . $like
			) ) as $opt ) {
				delete_transient( substr( (string) $opt, strlen( '_transient_' ) ) );
			}
		}
	}

	/** Clear the "already emailed" cooldown for every conversation this member has just read, so a
	 *  later message while they are away is announced again instead of being silently swallowed. */
	private static function clear_dm_mail_cooldown( $uid, $peer ) {
		delete_transient( 'aq_dm_mail_' . (int) $uid . '_' . (int) $peer );
	}

	/**
	 * GET|POST chat/email-prefs — read or set whether this member is emailed about messages that
	 * arrive while they are away. On by default (an unread DM nobody is told about is a broken
	 * inbox), off with one tap, and stored as a plain user meta so the opt-out survives everything.
	 */
	public static function email_prefs( $req ) {
		$uid = Rest::uid();
		if ( ! $uid ) { return Rest::err( 'auth', 'Please sign in.', 401 ); }
		if ( $req->get_method() === 'POST' ) {
			if ( Rest::throttle( 'aq_chat_mailpref', 20, 60 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
			// `on` is the member-facing sense (email me); the meta stores the NEGATIVE so that the
			// default for every account that has never touched this — no row — is "on".
			if ( (int) Rest::p( $req, 'on', 1 ) === 1 ) { delete_user_meta( $uid, 'aq_dm_email_off' ); }
			else { update_user_meta( $uid, 'aq_dm_email_off', 1 ); }
		}
		return [ 'ok' => true, 'email_on' => ! get_user_meta( $uid, 'aq_dm_email_off', true ) ];
	}

	/**
	 * POST chat/typing {with} — a 6-second "typing…" beacon the peer's next poll picks up.
	 * Pure transient; nothing is stored. No-op until the conversation exists.
	 */
	public static function typing( $req ) {
		self::ensure_tables();
		if ( Rest::throttle( 'aq_chat_typing', 60, 60 ) ) { return [ 'ok' => true ]; }
		$uid  = Rest::uid();
		$peer = Rest::pint( $req, 'with', 0 );
		$chat = $peer && $peer !== $uid ? self::chat_row( $uid, $peer ) : null;
		if ( $chat ) {
			set_transient( 'aq_chat_typing_' . (int) $chat['id'] . '_' . $uid, 1, self::TYPING_S );
		}
		self::mark_presence( $uid, $chat ? (int) $chat['id'] : 0 );
		return [ 'ok' => true ];
	}

	/**
	 * POST chat/ttl {with, ttl} — set the conversation's disappearing-message timer (either
	 * party; both live under it, WhatsApp/Signal-style). The timer itself is public metadata;
	 * expiry HARD-DELETES rows + attachments on the next read, so disappeared means gone.
	 */
	public static function set_ttl( $req ) {
		self::ensure_tables();
		if ( Rest::throttle( 'aq_chat_ttl', 10, 60 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$uid  = Rest::uid();
		$peer = Rest::pint( $req, 'with', 0 );
		// Self-chat is allowed — 'notes to yourself' (operator 2026-07-14).
		if ( ! $peer || ! get_userdata( $peer ) ) { return Rest::err( 'bad_peer', 'No such member', 404 ); }
		if ( Arta::is_arta( $peer ) ) { return Rest::err( 'arta_public_only', 'Arta only talks in public — mention @arta in a post or a comment.', 403 ); }
		$ttl = Rest::pint( $req, 'ttl', 0 );
		if ( ! in_array( $ttl, self::TTLS, true ) ) { return Rest::err( 'bad_ttl', 'Unsupported timer.', 400 ); }
		// Through ensure_chat, so setting a timer on a conversation that does not exist yet cannot
		// mint an ACCEPTED one and walk past the request gate (see that method).
		$chat = self::ensure_chat( $uid, $peer );
		if ( ! $chat ) { return Rest::err( 'server_error', 'Could not open the conversation.', 500 ); }
		// A disappearing-message timer is a shared setting, so it is not something a stranger gets to
		// impose while their request is still unanswered.
		if ( self::is_request( $chat, $peer ) || self::peer_flag( $chat, $uid, 'block' ) ) {
			return Rest::err( 'pending', 'You can set a timer once they’ve accepted your message request.', 403 );
		}
		Data::update( 'aq_chats', [ 'ttl' => $ttl ], [ 'id' => (int) $chat['id'] ] );
		$chat['ttl'] = $ttl;
		self::purge_expired( $chat );
		return [ 'ok' => true, 'ttl' => $ttl ];
	}

	/**
	 * POST chat/unsend {id} — the sender hard-deletes one of their own rows (and its
	 * attachment) from the database. Pairs with a delete-marker the client sends so the
	 * peer's open screen drops the bubble immediately; this removes the stored message itself.
	 */
	/**
	 * Erase one member from ArtaChat — every message they SENT (row + attachment blob),
	 * every conversation they were party to, and any device keys and recovery escrow left over from
	 * when ArtaChat was encrypted.
	 * Called by Account::purge. The other party's messages in a shared conversation are the other
	 * party's and stay; a messenger that deletes your account clears your side, not theirs.
	 */
	public static function purge_member( $uid ) {
		global $wpdb;
		$uid = (int) $uid;
		$M = Data::t( 'aq_chat_msgs' ); $C = Data::t( 'aq_chats' );
		foreach ( Data::all( "SELECT `blob` FROM $M WHERE sender_id = %d AND `blob` <> ''", [ $uid ] ) as $r ) {
			self::unlink_blob( (string) $r['blob'] );
		}
		$wpdb->delete( $M, [ 'sender_id' => $uid ] );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $C WHERE a_uid = %d OR b_uid = %d", $uid, $uid ) );
		$wpdb->delete( Data::t( 'aq_chat_keys' ),  [ 'user_id' => $uid ] );
		$wpdb->delete( Data::t( 'aq_chat_vault' ), [ 'user_id' => $uid ] );
	}

	public static function unsend( $req ) {
		self::ensure_tables();
		if ( Rest::throttle( 'aq_chat_unsend', 30, 60 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		global $wpdb;
		$uid = Rest::uid();
		$id  = Rest::pint( $req, 'id', 0 );
		$row = Data::one( 'SELECT * FROM ' . Data::t( 'aq_chat_msgs' ) . ' WHERE id = %d', [ $id ] );
		if ( ! $row || (int) $row['sender_id'] !== $uid ) { return Rest::err( 'not_found', 'No such message of yours.', 404 ); }
		self::unlink_blob( (string) ( $row['blob'] ?? '' ) );
		$wpdb->delete( Data::t( 'aq_chat_msgs' ), [ 'id' => $id, 'sender_id' => $uid ] );
		self::resync_last( (int) $row['chat_id'] ); // the list's watermark must not name a deleted row
		return [ 'ok' => true ];
	}

	/**
	 * POST chat/fetch {url} — pull a remote image/GIF on the member's behalf and hand back the raw
	 * bytes (base64) for the browser to upload like any other attachment.
	 *
	 * This exists so "paste a GIF link" can work without the recipient's browser ever touching the
	 * source host: by the time the message is sent, the GIF is a file in our own blob store, and
	 * opening it tells the source host nothing about who is looking. Fetching client-side was not an option either way — our
	 * CSP `connect-src` is 'self', deliberately.
	 *
	 * Fetching an arbitrary URL from the server is an SSRF primitive, so it is fenced accordingly:
	 * https only; no redirects followed (a 302 to 169.254.169.254 is the classic bypass, and
	 * validating hop one proves nothing about hop two); every resolved address checked against the
	 * private/loopback/link-local ranges; a media content type from a fixed list; and a hard byte
	 * ceiling enforced on the response we actually received, not on the Content-Length it claimed.
	 */
	public static function fetch_url( $req ) {
		self::ensure_tables();
		if ( Rest::throttle( 'aq_chat_fetch', 12, 60 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$url  = trim( (string) Rest::p( $req, 'url', '' ) );
		$bits = wp_parse_url( $url );
		if ( ! $bits || strtolower( $bits['scheme'] ?? '' ) !== 'https' || empty( $bits['host'] ) ) {
			return Rest::err( 'bad_url', 'Paste an https:// link to an image or GIF.', 400 );
		}
		$host = $bits['host'];
		// Every address the host resolves to must be public. gethostbyname returns the input string
		// unchanged when it cannot resolve, which is not an address — and therefore not allowed.
		$ips = [];
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$ips = [ $host ];
		} else {
			$recs = @dns_get_record( $host, DNS_A | DNS_AAAA ) ?: [];
			foreach ( $recs as $r ) {
				if ( ! empty( $r['ip'] ) )   { $ips[] = $r['ip']; }
				if ( ! empty( $r['ipv6'] ) ) { $ips[] = $r['ipv6']; }
			}
		}
		if ( ! $ips ) { return Rest::err( 'bad_url', 'That host doesn’t resolve.', 400 ); }
		foreach ( $ips as $ip ) {
			if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return Rest::err( 'bad_url', 'That address isn’t reachable from here.', 400 );
			}
		}
		// wp_SAFE_remote_get, not wp_remote_get: WP's own SSRF guard (wp_http_validate_url) runs on
		// the request AND on every redirect the transport would follow, which is the one thing the
		// check above genuinely cannot do — DNS can answer differently between our resolution and
		// curl's. Two independent guards, and the belt is the one that sees the second hop.
		$resp = wp_safe_remote_get( $url, [
			'timeout'     => 12,
			'redirection' => 0,   // see the docblock: a followed redirect is an unvalidated second request
			'headers'     => [ 'Accept' => implode( ',', self::FETCH_MIME ) ],
		] );
		if ( is_wp_error( $resp ) ) { return Rest::err( 'fetch_failed', 'Couldn’t download that link.', 502 ); }
		if ( (int) wp_remote_retrieve_response_code( $resp ) !== 200 ) {
			return Rest::err( 'fetch_failed', 'That link didn’t return an image.', 502 );
		}
		$mime = strtolower( trim( explode( ';', (string) wp_remote_retrieve_header( $resp, 'content-type' ) )[0] ) );
		if ( ! in_array( $mime, self::FETCH_MIME, true ) ) {
			return Rest::err( 'bad_type', 'That link isn’t an image, GIF or MP4.', 400 );
		}
		$body = (string) wp_remote_retrieve_body( $resp );
		if ( $body === '' || strlen( $body ) > self::FETCH_MAX ) {
			return Rest::err( 'too_big', 'That file is empty or larger than 5 MB.', 400 );
		}
		return [ 'ok' => true, 'mime' => $mime, 'size' => strlen( $body ), 'data' => base64_encode( $body ) ];
	}

	/**
	 * Cron: unlink attachments no message points at.
	 *
	 * chat/blob stores the bytes BEFORE chat/send names them, so every abandoned composer — a failed
	 * send, a closed tab, a member who changed their mind — leaves an orphan on disk that nothing
	 * will ever read or delete. One a day is invisible; the daily budget allows 200 MB per member,
	 * so at the ceiling this is the difference between a bounded store and an unbounded one.
	 *
	 * The 24-hour floor matters: a file younger than that may be an upload whose chat/send has not
	 * arrived yet, and deleting it would break a message as it was being written.
	 */
	public static function gc_blobs() {
		self::ensure_tables();
		[ $dir ] = self::blob_dir();
		if ( ! is_dir( $dir ) ) { return 0; }
		$files = glob( $dir . '/*.bin' ) ?: [];
		if ( ! $files ) { return 0; }
		$cutoff = time() - DAY_IN_SECONDS;
		$stale  = [];
		foreach ( $files as $f ) {
			if ( @filemtime( $f ) < $cutoff ) { $stale[ basename( $f ) ] = $f; }
		}
		if ( ! $stale ) { return 0; }
		global $wpdb;
		$room_tbl  = Data::t( 'aq_room_msgs' );
		$room_like = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $room_tbl ) : $room_tbl;
		$has_rooms = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $room_like ) ) === $room_tbl;
		$n = 0;
		// Ask the DB about the stale names only, in chunks — never load every referenced blob name.
		foreach ( array_chunk( array_keys( $stale ), 200 ) as $chunk ) {
			$ph   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$live = (array) $wpdb->get_col( $wpdb->prepare(
				'SELECT `blob` FROM ' . Data::t( 'aq_chat_msgs' ) . " WHERE `blob` IN ($ph)", $chunk
			) );
			if ( $has_rooms ) {
				$room_live = (array) $wpdb->get_col( $wpdb->prepare(
					"SELECT att FROM {$room_tbl} WHERE att IN ($ph)", $chunk
				) );
				if ( $room_live ) {
					$live = array_merge( $live, $room_live );
				}
			}
			foreach ( array_diff( $chunk, $live ) as $name ) {
				if ( @unlink( $stale[ $name ] ) ) { $n++; }
			}
		}
		return $n;
	}

	/**
	 * POST chat/blob — store one attachment (multipart `file`) as an opaque .bin. Returns the
	 * reference name the message payload names in att.blob (see clean_payload, which checks the file
	 * exists and rebuilds the URL).
	 */
	public static function blob( $req ) {
		self::ensure_tables();
		if ( Rest::throttle( 'aq_chat_blob', 20, 60 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$files = $req->get_file_params();
		$f     = $files['file'] ?? null;
		if ( ! $f || ! is_uploaded_file( $f['tmp_name'] ?? '' ) ) { return Rest::err( 'no_file', 'Attach a file.', 400 ); }
		if ( (int) $f['size'] <= 0 || (int) $f['size'] > self::BLOB_MAX ) {
			return Rest::err( 'too_big', 'Attachments are capped at 6 MB.', 400 );
		}
		$day_key = 'aq_chat_blob_day_' . Rest::uid();
		$spent   = (int) get_transient( $day_key );
		if ( $spent + (int) $f['size'] > self::BLOB_DAY_MAX ) {
			return Rest::err( 'quota', 'Daily attachment budget reached — try again tomorrow.', 429 );
		}
		set_transient( $day_key, $spent + (int) $f['size'], DAY_IN_SECONDS );
		[ $dir, $url ] = self::blob_dir();
		$name = bin2hex( random_bytes( 16 ) ) . '.bin';
		if ( ! move_uploaded_file( $f['tmp_name'], $dir . '/' . $name ) ) {
			return Rest::err( 'server_error', 'Could not store the attachment.', 500 );
		}
		return [ 'ok' => true, 'blob' => $name, 'url' => $url . '/' . $name ];
	}
}
