<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * ArtaRooms — group conversations and group calls, stored and served as plain text, like a 1:1
 * chat (src/Chat.php). ArtaQuest is radically transparent, so nothing here is encrypted: no room
 * key, no device keys, no sealing (decision of the owner, 2026-12-14). Anyone in the room reads it
 * and so can the server and the admins; aq_rooms, aq_room_members and aq_room_msgs hold plain rows.
 *
 * A message is one row in aq_room_msgs whose body column holds the same small JSON payload a DM
 * carries (text, reaction, attachment pointer, call handshake, whiteboard stroke...), validated by
 * Chat::clean_payload. Rows written while rooms were still encrypted have a NULL body and
 * keep their iv/ct columns untouched: the API flags them legacy and the client shows "Older
 * encrypted message". aq_room_keys (the sealed room keys) stays in the database, unused.
 *
 * ROOMS ARE ALSO WHERE CALLS LIVE. A room with one member is a member's own space — somewhere to
 * open a camera alone and then invite people into — and the same mesh signalling serves two people
 * or five. The participant cap is real and structural (see MESH_MAX): every pair in a mesh call is
 * its own peer connection, so N people means N(N-1)/2 of them, and past a handful that is the
 * participants' upload bandwidth, not our server's.
 */
final class Rooms {

	const TABLE_VERSION = '4';

	/** Members per room. Chat scales fine past this; a MESH call does not (see below), and one
	 *  number people can hold in their head beats two that disagree. */
	const MAX_MEMBERS = 12;
	/**
	 * Participants in a live call. A mesh call has no server in the middle (that is the whole point
	 * — see lib/webrtc.ts), so every participant uploads their camera separately to every other
	 * one: five people is ten connections and four uplinks each, which is roughly where a normal
	 * home connection stops coping. Raising this needs an SFU, i.e. a server that sees the media,
	 * i.e. the thing we removed on purpose.
	 */
	const MESH_MAX = 5;
	/** How long a member's "I am in this call" beacon lives without a refresh. */
	const PRESENCE_S = 25;
	/**
	 * How long a CALL SEAT survives without a beacon — far longer than presence, deliberately.
	 *
	 * Presence answers "is this member looking at the room", and 25s is right for that. A seat in a
	 * live call answers something else entirely: whether to tear down a working peer connection. A
	 * phone in a tunnel, or one whose screen has locked, stops beaconing for much longer than 25
	 * seconds while its media path is still perfectly good — and expiring the seat is what turns a
	 * recoverable interruption into everybody rebuilding a connection that never needed rebuilding.
	 */
	const CALL_PRESENCE_S = 70;
	/** Recommended active call heartbeat interval (s), well inside CALL_PRESENCE_S. */
	const CALL_HEARTBEAT_S = 20;
	/** Recommended backgrounded mobile heartbeat interval (s) to save radio/battery. */
	const CALL_BG_HEARTBEAT_S = 45;
	/** Grace window (s) for a backgrounded/screen-locked mobile client before deterministic eviction. */
	const CALL_BG_GRACE_S = 90;
	/** Room titles are member-authored and land in other people's sidebars. */
	const TITLE_MAX = 60;

	public static function ensure_tables() {
		if ( get_option( 'aq_rooms_table_version' ) === self::TABLE_VERSION ) { return; }
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix;

		dbDelta( "CREATE TABLE {$p}aq_rooms (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			owner_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			title VARCHAR(96) NOT NULL DEFAULT '',
			personal TINYINT UNSIGNED NOT NULL DEFAULT 0,
			managed TINYINT UNSIGNED NOT NULL DEFAULT 0,
			key_epoch INT UNSIGNED NOT NULL DEFAULT 1,
			last_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			last_at INT UNSIGNED NOT NULL DEFAULT 0,
			created INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY owner_id (owner_id)
		) {$charset};" );

		// One row per (room, member). `last_read` is the watermark, exactly as a DM's is.
		dbDelta( "CREATE TABLE {$p}aq_room_members (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			room_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			role VARCHAR(12) NOT NULL DEFAULT 'member',
			last_read BIGINT UNSIGNED NOT NULL DEFAULT 0,
			muted TINYINT UNSIGNED NOT NULL DEFAULT 0,
			joined INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY room_user (room_id, user_id),
			KEY user_id (user_id)
		) {$charset};" );

		/**
		 * LEGACY, UNUSED since v4 (2026-12-14): rooms are plain text now and nothing reads or writes
		 * this table. It stays so no data is dropped. It used to hold the room key, sealed once per
		 * DEVICE per epoch — `kid` is the recipient's device key.
		 *
		 * It used to be one row per MEMBER, which quietly made every member single-device: the row
		 * named one device key, and the moment you opened the room in a second browser that browser
		 * became your current key, the existing row no longer matched it, and the only seal slot you
		 * had was re-used for the new device. The browser that was working stopped working. Worse,
		 * getting back in needed somebody ELSE with the key to be on the page at that moment, so a
		 * two-person meeting where the other person had closed their laptop was unrecoverable.
		 *
		 * Per device, a device that has ever been given the key keeps it. Opening a second browser
		 * adds a row; it does not take one away.
		 */
		dbDelta( "CREATE TABLE {$p}aq_room_keys (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			room_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			epoch INT UNSIGNED NOT NULL DEFAULT 1,
			kid BIGINT UNSIGNED NOT NULL DEFAULT 0,
			from_uid BIGINT UNSIGNED NOT NULL DEFAULT 0,
			akid BIGINT UNSIGNED NOT NULL DEFAULT 0,
			bkid BIGINT UNSIGNED NOT NULL DEFAULT 0,
			iv VARCHAR(32) NOT NULL DEFAULT '',
			ct VARCHAR(2048) NOT NULL DEFAULT '',
			created INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY room_user_epoch_kid (room_id, user_id, epoch, kid),
			KEY room_user_epoch (room_id, user_id, epoch)
		) {$charset};" );
		// dbDelta will not drop the old UNIQUE (room_id,user_id,epoch), and leaving it there would
		// still allow exactly one row per member — the whole defect. Add the column, back-fill `kid`
		// from the seal each row already names, then swap the index. Each step is guarded so the
		// migration is safe to re-run and safe on a table that never had the old shape.
		$rk = "{$p}aq_room_keys";
		$cols = $wpdb->get_col( "SHOW COLUMNS FROM $rk" );
		if ( is_array( $cols ) && ! in_array( 'kid', $cols, true ) ) {
			$wpdb->query( "ALTER TABLE $rk ADD COLUMN kid BIGINT UNSIGNED NOT NULL DEFAULT 0" );
		}
		// The recipient's own key is whichever of the pair belongs to them: akid for the LOW uid of
		// the sealing pair, bkid for the high — the ordering every pairwise row here uses.
		$wpdb->query( "UPDATE $rk SET kid = IF(user_id < from_uid, akid, bkid) WHERE kid = 0" );
		$idx = $wpdb->get_results( "SHOW INDEX FROM $rk", ARRAY_A );
		$names = is_array( $idx ) ? array_column( $idx, 'Key_name' ) : [];
		if ( in_array( 'room_user_epoch', $names, true ) && ! in_array( 'room_user_epoch_kid', $names, true ) ) {
			$wpdb->query( "ALTER TABLE $rk ADD UNIQUE KEY room_user_epoch_kid (room_id, user_id, epoch, kid)" );
		}
		$idx = $wpdb->get_results( "SHOW INDEX FROM $rk", ARRAY_A );
		$names = is_array( $idx ) ? array_column( $idx, 'Key_name' ) : [];
		$unique_member = false;
		foreach ( (array) $idx as $r ) {
			if ( 'room_user_epoch' === ( $r['Key_name'] ?? '' ) && '0' === (string) ( $r['Non_unique'] ?? '1' ) ) { $unique_member = true; }
		}
		if ( $unique_member && in_array( 'room_user_epoch_kid', $names, true ) ) {
			$wpdb->query( "ALTER TABLE $rk DROP INDEX room_user_epoch" );
			$wpdb->query( "ALTER TABLE $rk ADD INDEX room_user_epoch (room_id, user_id, epoch)" );
		}

		// Messages. Same shape as a DM's row. v4 (2026-12-14) removed encryption: body holds the plain
		// JSON payload and is NULL on every row written before that; those legacy rows keep their
		// epoch/iv/ct untouched and are never read.
		dbDelta( "CREATE TABLE {$p}aq_room_msgs (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			room_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			sender_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			epoch INT UNSIGNED NOT NULL DEFAULT 1,
			iv VARCHAR(32) NOT NULL DEFAULT '',
			ct TEXT NULL,
			-- `att`, NOT `blob`: dbDelta silently emits NO TABLE AT ALL for a column named `blob`
			-- under the SQLite dev integration, because it is a type name there. The failure is
			-- invisible — CREATE returns, nothing exists — and it cost this build a green test run
			-- that had stored no messages. aq_chat_msgs only survives the same name because its
			-- column was added by an explicit ALTER long after its CREATE.
			att VARCHAR(191) NOT NULL DEFAULT '',
			body MEDIUMTEXT NULL,
			created INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY room_id_id (room_id, id)
		) {$charset};" );

		// A COLUMN ADDED TO AN EXISTING TABLE NEEDS AN EXPLICIT ALTER. dbDelta is documented to add
		// one, and under the SQLite dev integration it simply does not — `managed` was written into
		// the CREATE above, the version bumped, and the column never appeared. Chat::ensure_tables
		// already carries this loop for the same reason; every column added after a table's first
		// release belongs in it.
		foreach ( [ [ 'aq_rooms', 'managed', 'TINYINT UNSIGNED NOT NULL DEFAULT 0' ],
					[ 'aq_room_msgs', 'body', 'MEDIUMTEXT NULL' ] ] as [ $t, $col, $def ] ) {
			$cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$p}{$t}" );
			if ( $cols && ! in_array( $col, $cols, true ) ) {
				$wpdb->query( "ALTER TABLE {$p}{$t} ADD COLUMN `$col` $def" );
			}
		}

		// SQLite (dev) can skip ALTERs dbDelta emits; verify rather than assume, and only record the
		// version when the tables really exist — the same rule Chat::ensure_tables follows after a
		// migration that claimed success it could not honour.
		$missing = [];
		foreach ( [ 'aq_rooms' => [ 'managed' ], 'aq_room_members' => [], 'aq_room_keys' => [], 'aq_room_msgs' => [ 'body' ] ] as $t => $want ) {
			$cols = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$p}{$t}" );
			if ( ! $cols ) { $missing[] = $t; continue; }
			// The version option is a "do not run this again" guard, so recording it is a promise the
			// columns are there. A missing `managed` would leave every room unmanaged and silently
			// reopen the hole this version was cut to close.
			foreach ( $want as $col ) {
				if ( ! in_array( $col, $cols, true ) ) { $missing[] = $t . '.' . $col; }
			}
		}
		if ( $missing ) {
			error_log( 'AQ Rooms: schema incomplete, not recording the version — missing ' . implode( ', ', $missing ) );
			return;
		}
		update_option( 'aq_rooms_table_version', self::TABLE_VERSION, true );
	}

	// ── Helpers ─────────────────────────────────────────────────────────────

	private static function room( $id ) {
		return Data::one( 'SELECT * FROM ' . Data::t( 'aq_rooms' ) . ' WHERE id = %d', [ (int) $id ] );
	}

	/** The caller's membership row, or null when they are not in this room. EVERY handler goes
	 *  through this: a room id is a guessable integer, so membership is the only thing standing
	 *  between a stranger and a group's messages + metadata. */
	private static function member( $room_id, $uid ) {
		return Data::one(
			'SELECT * FROM ' . Data::t( 'aq_room_members' ) . ' WHERE room_id = %d AND user_id = %d',
			[ (int) $room_id, (int) $uid ]
		);
	}

	/** Cookie-authenticated site administrators may view any existing room read-only (#358).
	 *  API token sessions are explicitly excluded (cookie auth only). */
	private static function is_admin_reader( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) { return false; }
		if ( class_exists( '\\AQ\\Api' ) && method_exists( '\\AQ\\Api', 'via_token' ) && Api::via_token() ) {
			return false;
		}
		if ( function_exists( 'user_can' ) ) {
			return user_can( $uid, 'manage_options' );
		}
		return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
	}

	/** Public membership check for sibling room endpoints (e.g. RoomWpm). */
	public static function is_member( $room_id, $uid ) {
		return (bool) self::member( $room_id, $uid );
	}

	private static function members_of( $room_id ) {
		return Data::all(
			'SELECT user_id, role, muted, last_read FROM ' . Data::t( 'aq_room_members' ) . ' WHERE room_id = %d ORDER BY id ASC',
			[ (int) $room_id ]
		);
	}

	private static function card( $uid ) {
		$u = get_userdata( (int) $uid );
		return [
			'id'     => (int) $uid,
			'name'   => $u ? $u->display_name : 'Quester',
			'slug'   => $u ? $u->user_nicename : '',
			'avatar' => class_exists( '\\AQ\\Verify' ) ? Verify::avatar_url( (int) $uid, 96 ) : '',
		];
	}



	/** A room as the client sees it: who is in it, and my unread count. */
	private static function payload( $room, $uid ) {
		$rid     = (int) $room['id'];
		$members = self::members_of( $rid );
		$me      = null;
		$people  = [];
		foreach ( $members as $m ) {
			if ( (int) $m['user_id'] === (int) $uid ) { $me = $m; }
			$people[] = self::card( (int) $m['user_id'] ) + [ 'role' => (string) $m['role'] ];
		}
		$seen   = (int) ( $me['last_read'] ?? 0 );
		$unread = ( $me && (int) $room['last_id'] > $seen ) ? (int) Data::col(
			'SELECT COUNT(*) FROM ' . Data::t( 'aq_room_msgs' ) . ' WHERE room_id = %d AND id > %d AND sender_id != %d',
			[ $rid, $seen, (int) $uid ]
		) : 0;
		return [
			// A room bound to a meeting is MANAGED — its guest list belongs to the meeting. The client
			// needs to know, or it offers Leave and Invite on a room where one strands the member and
			// the other now refuses with an error they cannot act on.
			'managed'     => (int) ( $room['managed'] ?? 0 ) === 1,
			'id'          => $rid,
			'title'       => (string) $room['title'],
			'personal'    => (int) $room['personal'] === 1,
			'owner'       => (int) $room['owner_id'],
			'epoch'       => (int) $room['key_epoch'],
			'members'     => $people,
			'count'       => count( $people ),
			'unread'      => $unread,
			'muted'       => (int) ( $me['muted'] ?? 0 ) === 1,
			'is_member'   => $me !== null,
			'read_only'   => $me === null,
			'last_at'     => (int) $room['last_at'],
			'in_call'     => self::call_roster( $rid, null, $members ),
			'max_call'    => self::MESH_MAX,
			'max_members' => self::MAX_MEMBERS,
		];
	}

	/**
	 * Who is in this room's call right now — presence beacons with deterministic timeout cleanup.
	 *
	 * Beacons store `[ 'at' => unix_ts, 'bg' => 0|1, 'ttl' => seconds ]` (legacy scalar `1` stays
	 * accepted for in-flight clients). Any beacon whose elapsed time exceeds its `ttl` is actively
	 * deleted so a locked phone that stopped heartbeating never lingers as a ghost participant.
	 */
	public static function call_roster( $room_id, $now = null, $members = null ) {
		$rid  = (int) $room_id;
		$ts   = $now === null ? Data::now() : (int) $now;
		$list = is_array( $members ) ? $members : self::members_of( $rid );
		$out  = [];
		foreach ( $list as $m ) {
			$uid = (int) $m['user_id'];
			$key = 'aq_room_in_' . $rid . '_' . $uid;
			$val = get_transient( $key );
			if ( ! $val ) { continue; }
			if ( is_array( $val ) && isset( $val['at'] ) ) {
				$ttl = isset( $val['ttl'] ) ? max( 1, (int) $val['ttl'] ) : self::CALL_PRESENCE_S;
				if ( ( $ts - (int) $val['at'] ) > $ttl ) {
					delete_transient( $key );
					continue;
				}
			}
			$out[] = $uid;
		}
		return $out;
	}

	/**
	 * Deterministically prune expired call beacons for a room and return the evicted user IDs.
	 * Prevents locked phones or disconnected mobile clients from lingering as ghost participants.
	 */
	public static function prune_stale_callers( $room_id, $now = null ) {
		$rid    = (int) $room_id;
		$ts     = $now === null ? Data::now() : (int) $now;
		$pruned = [];
		foreach ( self::members_of( $rid ) as $m ) {
			$uid = (int) $m['user_id'];
			$key = 'aq_room_in_' . $rid . '_' . $uid;
			$val = get_transient( $key );
			if ( is_array( $val ) && isset( $val['at'] ) ) {
				$ttl = isset( $val['ttl'] ) ? max( 1, (int) $val['ttl'] ) : self::CALL_PRESENCE_S;
				if ( ( $ts - (int) $val['at'] ) > $ttl ) {
					delete_transient( $key );
					$pruned[] = $uid;
				}
			}
		}
		return $pruned;
	}

	/**
	 * Ensure every TURN relay host in `$urls` also offers TCP/TLS on port 443 for mobile carrier
	 * CGNATs and restrictive firewalls that block UDP/3478.
	 *
	 * Preserves all existing URLs in order (deduplicated) and appends `turns:<host>:443?transport=tcp`
	 * and `turn:<host>:443?transport=tcp` when a TURN host lacks an explicit 443 TCP/TLS entry.
	 */
	public static function ensure_turn_443( array $urls ) {
		$clean = [];
		foreach ( $urls as $u ) {
			$s = trim( (string) $u );
			if ( $s !== '' && ! in_array( $s, $clean, true ) ) {
				$clean[] = $s;
			}
		}
		$hosts   = [];
		$has_443 = [];
		foreach ( $clean as $s ) {
			if ( ! preg_match( '/^(turns?):(\[[0-9a-fA-F:]+\]|[^:\/?]+)(?::(\d+))?(?:\?(.*))?$/i', $s, $m ) ) {
				continue;
			}
			$scheme = strtolower( $m[1] );
			$host   = strtolower( $m[2] );
			$port   = isset( $m[3] ) && $m[3] !== '' ? (int) $m[3] : ( $scheme === 'turns' ? 5349 : 3478 );
			$query  = strtolower( (string) ( $m[4] ?? '' ) );
			$hosts[ $host ] = $m[2];
			if ( $port === 443 && ( $scheme === 'turns' || strpos( $query, 'transport=tcp' ) !== false ) ) {
				$has_443[ $host ] = true;
			}
		}
		foreach ( $hosts as $lower => $orig_host ) {
			if ( ! empty( $has_443[ $lower ] ) ) { continue; }
			foreach ( [ 'turns:' . $orig_host . ':443?transport=tcp', 'turn:' . $orig_host . ':443?transport=tcp' ] as $extra ) {
				if ( ! in_array( $extra, $clean, true ) ) {
					$clean[] = $extra;
				}
			}
		}
		return $clean;
	}

	// ── Rooms ───────────────────────────────────────────────────────────────

	/**
	 * POST rooms/create {title, personal} — open a room. The creator is its owner and only member;
	 * the room KEY is minted in their browser and posted separately (rooms/key), because this server
	 * must never be in a position to hold it.
	 */
	public static function create( $req ) {
		self::ensure_tables();
		if ( Rest::throttle( 'aq_room_new', 10, 300 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$uid = Rest::uid();
		if ( ! $uid ) { return Rest::err( 'auth', 'Please sign in.', 401 ); }
		$personal = (int) Rest::p( $req, 'personal', 0 ) === 1;
		// EXACTLY ONE personal room per member — it is "your room", not "a room you keep making".
		if ( $personal ) {
			$own = Data::one( 'SELECT * FROM ' . Data::t( 'aq_rooms' ) . ' WHERE owner_id = %d AND personal = 1', [ $uid ] );
			if ( $own ) { return [ 'ok' => true, 'room' => self::payload( $own, $uid ), 'existing' => true ]; }
		}
		$title = trim( (string) Rest::p( $req, 'title', '' ) );
		$title = mb_substr( wp_strip_all_tags( $title ), 0, self::TITLE_MAX );
		if ( $title === '' ) {
			$u = get_userdata( $uid );
			$title = $personal ? ( ( $u ? $u->display_name : 'My' ) . '’s room' ) : 'New room';
		}
		$now = Data::now();
		// MANAGED rooms belong to something else — ArtaMeet binds one to a meeting at T-30m — and
		// their membership is that thing's business, not their members'. Ordinary rooms are
		// unaffected (managed defaults to 0), which is the point: the rules below only tighten for
		// a room whose guest list somebody else is answerable for.
		$managed = (int) Rest::p( $req, 'managed', 0 ) === 1;
		$rid = Data::insert( 'aq_rooms', [
			'owner_id' => $uid, 'title' => $title, 'personal' => $personal ? 1 : 0,
			'managed' => $managed ? 1 : 0, 'key_epoch' => 1, 'created' => $now,
		] );
		if ( ! $rid ) { return Rest::err( 'server_error', 'Could not create the room.', 500 ); }
		Data::insert( 'aq_room_members', [
			'room_id' => $rid, 'user_id' => $uid, 'role' => 'owner', 'joined' => $now,
		] );
		return [ 'ok' => true, 'room' => self::payload( self::room( $rid ), $uid ) ];
	}

	/** GET rooms/list — every room the caller is in, most recent first. */
	public static function list_rooms( $req ) {
		self::ensure_tables();
		$uid = Rest::uid();
		if ( ! $uid ) { return Rest::err( 'auth', 'Please sign in.', 401 ); }
		$rows = Data::all(
			'SELECT r.* FROM ' . Data::t( 'aq_rooms' ) . ' r JOIN ' . Data::t( 'aq_room_members' ) . ' m ON m.room_id = r.id'
			. ' WHERE m.user_id = %d ORDER BY r.last_id DESC LIMIT 60',
			[ $uid ]
		);
		$items = [];
		foreach ( $rows as $r ) { $items[] = self::payload( $r, $uid ); }
		return [ 'items' => $items, 'me' => $uid ];
	}

	/** GET rooms/get?id= — one room, for the header and the member list. */
	public static function get( $req ) {
		self::ensure_tables();
		$uid = Rest::uid();
		if ( ! $uid ) { return Rest::err( 'auth', 'Please sign in.', 401 ); }
		$rid  = Rest::pint( $req, 'id', 0 );
		$room = $rid ? self::room( $rid ) : null;
		if ( ! $room || ( ! self::member( $rid, $uid ) && ! self::is_admin_reader( $uid ) ) ) {
			return Rest::err( 'not_found', 'No such room.', 404 );
		}
		return [ 'room' => self::payload( $room, $uid ), 'me' => $uid ];
	}

	/**
	 * POST rooms/invite {id, user} — add somebody. Any member may invite; they can read the room as
	 * soon as they are in it.
	 */
	public static function invite( $req ) {
		self::ensure_tables();
		if ( Rest::throttle( 'aq_room_invite', 30, 60 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$uid  = Rest::uid();
		$rid  = Rest::pint( $req, 'id', 0 );
		$room = $rid ? self::room( $rid ) : null;
		if ( ! $room || ! self::member( $rid, $uid ) ) { return Rest::err( 'not_found', 'No such room.', 404 ); }
		// THE HOLE THIS CLOSES: a meeting's room is an ordinary room, so a guest who had been seated
		// in it could call rooms/invite DIRECTLY and put a stranger inside a meeting — walking
		// straight around ArtaMeet's host-only invite rule by not using it. Membership of a managed
		// room is decided by whatever manages it, which does its own seating rather than coming
		// through here.
		if ( (int) $room['managed'] === 1 ) {
			return Rest::err( 'managed', 'This room belongs to a meeting — its guest list is the meeting’s.', 403 );
		}
		$who = (string) Rest::p( $req, 'user', '' );
		$u   = ctype_digit( $who ) ? get_userdata( (int) $who ) : get_user_by( 'slug', sanitize_title( $who ) );
		if ( ! $u ) { return Rest::err( 'no_member', 'No member with that username.', 404 ); }
		$target = (int) $u->ID;
		if ( self::member( $rid, $target ) ) { return [ 'ok' => true, 'already' => true, 'room' => self::payload( $room, $uid ) ]; }
		if ( count( self::members_of( $rid ) ) >= self::MAX_MEMBERS ) {
			return Rest::err( 'full', 'This room is full (' . self::MAX_MEMBERS . ' members).', 400 );
		}
		Data::insert( 'aq_room_members', [
			'room_id' => $rid, 'user_id' => $target, 'role' => 'member', 'joined' => Data::now(),
		] );
		$me = get_userdata( $uid );
		Notify::push(
			$target, 'room',
			( $me ? $me->display_name : 'A member' ) . ' added you to ' . $room['title'],
			'', '/messages/?room=' . $rid, 'room' . $rid . '-' . $target
		);
		return [ 'ok' => true, 'room' => self::payload( self::room( $rid ), $uid ), 'invited' => self::card( $target ) ];
	}

	/** POST rooms/leave {id} — leave, or (owner) remove somebody with {user}. The room is deleted
	 *  when the last member goes, because an empty room is just rows nobody can reach. */
	public static function leave( $req ) {
		self::ensure_tables();
		global $wpdb;
		$uid  = Rest::uid();
		$rid  = Rest::pint( $req, 'id', 0 );
		$room = $rid ? self::room( $rid ) : null;
		$mine = $room ? self::member( $rid, $uid ) : null;
		if ( ! $room || ! $mine ) { return Rest::err( 'not_found', 'No such room.', 404 ); }
		$target = Rest::pint( $req, 'user', 0 ) ?: $uid;
		// Leaving is always yours. Removing SOMEONE ELSE from a managed room is not: the room's owner
		// is whoever happened to bind it first, which for a meeting is an accident of arrival order
		// and no basis for authority over the guest list.
		if ( $target !== $uid && (int) $room['managed'] === 1 ) {
			return Rest::err( 'managed', 'This room belongs to a meeting — remove people from the meeting instead.', 403 );
		}
		if ( $target !== $uid && (int) $room['owner_id'] !== $uid ) {
			return Rest::err( 'not_owner', 'Only the room’s owner can remove someone.', 403 );
		}
		$wpdb->delete( Data::t( 'aq_room_members' ), [ 'room_id' => $rid, 'user_id' => $target ] );
		delete_transient( 'aq_room_in_' . $rid . '_' . $target );
		delete_transient( 'aq_room_seen_' . $rid . '_' . $target );
		$left = self::members_of( $rid );
		if ( ! $left ) {
			$wpdb->delete( Data::t( 'aq_room_msgs' ), [ 'room_id' => $rid ] );
			$wpdb->delete( Data::t( 'aq_rooms' ), [ 'id' => $rid ] );
			return [ 'ok' => true, 'deleted' => true ];
		}
		// The owner leaving hands the room to whoever has been in it longest, so a room is never
		// ownerless (and therefore never un-manageable).
		if ( (int) $room['owner_id'] === $target ) {
			Data::update( 'aq_rooms', [ 'owner_id' => (int) $left[0]['user_id'] ], [ 'id' => $rid ] );
			Data::update( 'aq_room_members', [ 'role' => 'owner' ], [ 'room_id' => $rid, 'user_id' => (int) $left[0]['user_id'] ] );
		}
		return [ 'ok' => true, 'removed' => $target ];
	}

	// ── The room key ────────────────────────────────────────────────────────




	// ── Messages ────────────────────────────────────────────────────────────

	/** GET rooms/messages?id=&after=|&cursor=&compact= — the room's messages, newest-last on the live path.
	 *  A row from before encryption was removed has no body: it ships as legacy, with nothing to read. */
	public static function messages( $req ) {
		self::ensure_tables();
		$uid = Rest::uid();
		if ( ! $uid ) { return Rest::err( 'auth', 'Please sign in.', 401 ); }
		$rid  = Rest::pint( $req, 'id', 0 );
		$room = $rid ? self::room( $rid ) : null;
		$mine = $room ? self::member( $rid, $uid ) : null;
		if ( ! $room || ( ! $mine && ! self::is_admin_reader( $uid ) ) ) {
			return Rest::err( 'not_found', 'No such room.', 404 );
		}
		$after = Rest::pint( $req, 'after', 0 );
		$next  = null;
		if ( $after > 0 ) {
			$items = Data::all(
				'SELECT id, sender_id, body, att, created FROM ' . Data::t( 'aq_room_msgs' )
				. ' WHERE room_id = %d AND id > %d ORDER BY id ASC LIMIT 100',
				[ $rid, $after ]
			);
		} else {
			[ $items, $next ] = Data::page(
				'aq_room_msgs', 'room_id = %d', [ $rid ],
				Rest::pint( $req, 'cursor', 0 ), Rest::pint( $req, 'limit', 50 ),
				'DESC', 'id', [ 'id', 'sender_id', 'body', 'att', 'created' ]
			);
		}
		if ( $mine ) {
			$max = 0;
			foreach ( $items as $m ) { $max = max( $max, (int) $m['id'] ); }
			if ( $max > (int) $mine['last_read'] ) {
				Data::update( 'aq_room_members', [ 'last_read' => $max ], [ 'room_id' => $rid, 'user_id' => $uid ] );
			}
			// Being here is being in the room — it is what the call roster and the "who is around" dot read.
			set_transient( 'aq_room_seen_' . $rid . '_' . $uid, 1, self::PRESENCE_S );
		}
		$mapped = array_map( fn( $m ) => [
			'id'     => (int) $m['id'],
			'sender' => (int) $m['sender_id'],
			'legacy' => ! isset( $m['body'] ),
			'body'   => isset( $m['body'] ) ? (string) $m['body'] : '',
			'att'    => isset( $m['body'] ) ? (string) ( $m['att'] ?? '' ) : '',
			'at'     => (int) $m['created'],
		], $items );
		// Compact signalling poll (`after > 0` + `compact=1`): omit heavy member-card profiles on
		// mobile cellular links while still returning the live call roster and new signalling rows.
		if ( $after > 0 && (int) Rest::p( $req, 'compact', 0 ) === 1 ) {
			return [
				'in_call' => self::call_roster( $rid ),
				'me'      => $uid,
				'items'   => $mapped,
				'next'    => $next,
				'poll_s'  => self::CALL_HEARTBEAT_S,
			];
		}
		return [
			'room'  => self::payload( $room, $uid ),
			'me'    => $uid,
			'items' => $mapped,
			'next'  => $next,
		];
	}

	/** POST rooms/send {id, body, notify?} — append one message to the room. `body` is the JSON
	 *  payload, validated and normalised by Chat::clean_payload (the attachment reference, if any, is
	 *  taken from inside it). */
	public static function send( $req ) {
		self::ensure_tables();
		if ( Rest::throttle( 'aq_room_send', 40, 60 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$uid  = Rest::uid();
		$rid  = Rest::pint( $req, 'id', 0 );
		$room = $rid ? self::room( $rid ) : null;
		if ( ! $room || ! self::member( $rid, $uid ) ) { return Rest::err( 'not_found', 'No such room.', 404 ); }
		[ $body, $att, $why ] = Chat::clean_payload( Rest::p( $req, 'body', '' ) );
		if ( $body === null ) { return Rest::err( 'bad_body', $why, 400 ); }
		$now = Data::now();
		$id  = Data::insert( 'aq_room_msgs', [
			// iv/ct are the legacy ciphertext columns: unused, left empty on new rows.
			'room_id' => $rid, 'sender_id' => $uid, 'epoch' => (int) $room['key_epoch'],
			'iv' => '', 'ct' => '', 'att' => $att, 'body' => $body, 'created' => $now,
		] );
		// A FAILED INSERT MUST NOT REPORT SUCCESS. This returned ok with id 0 while the table did not
		// even exist, so the client believed a message had been stored that was never written — the
		// worst possible answer for a messenger to give.
		if ( ! $id ) { return Rest::err( 'server_error', 'Could not store the message.', 500 ); }
		Data::update( 'aq_rooms', [ 'last_id' => $id, 'last_at' => $now ], [ 'id' => $rid ] );
		Data::update( 'aq_room_members', [ 'last_read' => $id ], [ 'room_id' => $rid, 'user_id' => $uid ] );
		// One bell per member who is neither here nor muted. Same `notify` hint a DM uses: the
		// sending client says whether this row is a real message or a reaction/handshake.
		if ( (int) Rest::p( $req, 'notify', 1 ) === 1 ) {
			$me   = get_userdata( $uid );
			$name = $me ? $me->display_name : 'A member';
			foreach ( self::members_of( $rid ) as $m ) {
				$target = (int) $m['user_id'];
				if ( $target === $uid || (int) $m['muted'] === 1 ) { continue; }
				if ( get_transient( 'aq_room_seen_' . $rid . '_' . $target ) ) { continue; }
				Notify::push( $target, 'room', $name . ' posted in ' . $room['title'], '', '/messages/?room=' . $rid, 'rm' . $id . '-' . $target );
			}
		}
		return [ 'ok' => true, 'id' => $id, 'at' => $now ];
	}

	// ── Calls ───────────────────────────────────────────────────────────────

	/**
	 * POST rooms/call {id, action:join|heartbeat|leave, bg?:0|1} — the call roster.
	 *
	 * A beacon, nothing more: it says WHO is in the call so the others know to offer them a peer
	 * connection. The WebRTC handshake itself travels as room messages (rtc payloads), and the media
	 * flows directly between the participants, never through this server — as for a 1:1 (see Chat::call).
	 * Backgrounded mobile clients (`bg=1`) receive `CALL_BG_GRACE_S` so brief screen locks do not
	 * drop the seat, while `call_roster()` deterministically evicts expired beacons so locked phones
	 * never linger as ghost participants.
	 */
	public static function call( $req ) {
		self::ensure_tables();
		if ( Rest::throttle( 'aq_room_call', 120, 60 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$uid  = Rest::uid();
		$rid  = Rest::pint( $req, 'id', 0 );
		$room = $rid ? self::room( $rid ) : null;
		if ( ! $room || ! self::member( $rid, $uid ) ) { return Rest::err( 'not_found', 'No such room.', 404 ); }
		$act = (string) Rest::p( $req, 'action', 'join' );
		if ( $act === 'leave' ) {
			delete_transient( 'aq_room_in_' . $rid . '_' . $uid );
			return [ 'ok' => true, 'in_call' => self::call_roster( $rid ) ];
		}
		$now     = Data::now();
		$members = self::members_of( $rid );
		$roster  = self::call_roster( $rid, $now, $members );
		$was_in  = in_array( $uid, $roster, true );
		if ( ! $was_in && count( $roster ) >= self::MESH_MAX ) {
			return Rest::err( 'call_full', 'This call is full — ' . self::MESH_MAX . ' people is the limit for a call with no server in the middle.', 400 );
		}
		$bg  = (int) Rest::p( $req, 'bg', 0 ) === 1;
		$ttl = $bg ? self::CALL_BG_GRACE_S : self::CALL_PRESENCE_S;
		set_transient( 'aq_room_in_' . $rid . '_' . $uid, [ 'at' => $now, 'bg' => $bg ? 1 : 0, 'ttl' => $ttl ], $ttl );
		// Tell the room somebody started a call — once per member per minute, and never the mutes.
		if ( $act !== 'heartbeat' && count( $roster ) === 0 ) {
			$me = get_userdata( $uid );
			foreach ( $members as $m ) {
				$target = (int) $m['user_id'];
				if ( $target === $uid || (int) $m['muted'] === 1 ) { continue; }
				Notify::push(
					$target, 'call', ( $me ? $me->display_name : 'Someone' ) . ' started a call in ' . $room['title'],
					'', '/messages/?room=' . $rid, 'rcall' . $rid . '-' . intdiv( $now, 60 )
				);
			}
		}
		if ( ! $was_in ) {
			$roster[] = $uid;
		}
		return [
			'ok'          => true,
			'in_call'     => $roster,
			'heartbeat_s' => $bg ? self::CALL_BG_HEARTBEAT_S : self::CALL_HEARTBEAT_S,
			'bg_grace_s'  => self::CALL_BG_GRACE_S,
			'timeout_s'   => $ttl,
		];
	}

	/**
	 * GET rooms/ice — the ICE servers a call is built with.
	 *
	 * STUN alone joins most pairs of devices; the pairs it cannot (symmetric NAT, a carrier's CGNAT,
	 * an office that allows nothing but 443) need a TURN RELAY, which forwards the encrypted packets
	 * and can read none of them. The relay is configured in the Vault, never here, in one of two
	 * shapes: a static relay (`CALLS_TURN_URLS` comma-separated, `CALLS_TURN_USER`, `CALLS_TURN_PASSWORD`) or a
	 * Cloudflare Realtime TURN key (`CALLS_TURN_KEY_ID`, `CALLS_TURN_KEY_TOKEN`), from which
	 * short-lived credentials are minted and cached for everybody. Every configured TURN host is
	 * guaranteed to include TCP/TLS on port 443 (`ensure_turn_443`) for carrier NAT traversal.
	 * With neither, the answer is the STUN list and `relay:false`, and the call surface words a
	 * failed connection accordingly.
	 */
	const TURN_TTL_S        = 43200; // minted credentials live twice as long as the cache
	const TURN_CACHE_S      = 21600;
	/** Short negative-cache backoff (s) when Cloudflare TURN minting fails, so outages do not stall PHP workers. */
	const TURN_FAIL_CACHE_S = 60;
	public static function ice( $req = null ) {
		if ( Rest::throttle( 'aq_room_ice', 30, 60 ) ) { return Rest::err( 'rate_limited', 'Slow down', 429 ); }
		$stun = [
			[ 'urls' => [ 'stun:stun.l.google.com:19302', 'stun:stun1.l.google.com:19302' ] ],
			[ 'urls' => [ 'stun:stun.cloudflare.com:3478' ] ],
		];
		$turn = [];
		$urls = trim( (string) Secrets::get( 'CALLS_TURN_URLS' ) );
		if ( $urls !== '' ) {
			$list = self::ensure_turn_443( explode( ',', $urls ) );
			if ( $list ) {
				$turn[] = [ 'urls' => $list, 'username' => (string) Secrets::get( 'CALLS_TURN_USER' ), 'credential' => (string) Secrets::get( 'CALLS_TURN_PASSWORD' ) ];
			}
		}
		$kid = trim( (string) Secrets::get( 'CALLS_TURN_KEY_ID' ) );
		$tok = trim( (string) Secrets::get( 'CALLS_TURN_KEY_TOKEN' ) );
		if ( $kid !== '' && $tok !== '' ) {
			$cached = get_transient( 'aq_turn_cf' );
			if ( is_array( $cached ) && ! empty( $cached['urls'] ) ) {
				$cached['urls'] = self::ensure_turn_443( (array) $cached['urls'] );
				$turn[] = $cached;
			} elseif ( ! get_transient( 'aq_turn_cf_fail' ) ) {
				$r = wp_remote_post( 'https://rtc.live.cloudflare.com/v1/turn/keys/' . rawurlencode( $kid ) . '/credentials/generate-ice-servers', [
					'timeout' => 8,
					'headers' => [ 'Authorization' => 'Bearer ' . $tok, 'Content-Type' => 'application/json' ],
					'body'    => wp_json_encode( [ 'ttl' => self::TURN_TTL_S ] ),
				] );
				$j = is_wp_error( $r ) ? null : json_decode( wp_remote_retrieve_body( $r ), true );
				$servers = is_array( $j ) && ! empty( $j['iceServers'] ) ? $j['iceServers'] : ( is_array( $j ) && ! empty( $j['ice_servers'] ) ? $j['ice_servers'] : null );
				$first = is_array( $servers ) ? ( isset( $servers['urls'] ) ? $servers : ( $servers[0] ?? null ) ) : null;
				if ( is_array( $first ) && ! empty( $first['urls'] ) && ! empty( $first['username'] ) ) {
					$entry = [ 'urls' => self::ensure_turn_443( (array) $first['urls'] ), 'username' => (string) $first['username'], 'credential' => (string) $first['credential'] ];
					set_transient( 'aq_turn_cf', $entry, self::TURN_CACHE_S );
					$turn[] = $entry;
				} else {
					set_transient( 'aq_turn_cf_fail', 1, self::TURN_FAIL_CACHE_S );
				}
			}
		}
		$has_443 = false;
		foreach ( $turn as $srv ) {
			foreach ( (array) ( $srv['urls'] ?? [] ) as $u ) {
				if ( preg_match( '/^turns?:[^?]+:443(\?|$)/i', (string) $u ) ) {
					$has_443 = true;
					break 2;
				}
			}
		}
		return [ 'ok' => true, 'servers' => array_merge( $stun, $turn ), 'relay' => count( $turn ) > 0, 'turn_443' => $has_443 ];
	}

	/** POST rooms/mute {id, on} — this member's own notification switch for this room. */
	public static function mute( $req ) {
		self::ensure_tables();
		$uid = Rest::uid();
		$rid = Rest::pint( $req, 'id', 0 );
		if ( ! $rid || ! self::member( $rid, $uid ) ) { return Rest::err( 'not_found', 'No such room.', 404 ); }
		Data::update( 'aq_room_members', [ 'muted' => (int) Rest::p( $req, 'on', 1 ) === 1 ? 1 : 0 ], [ 'room_id' => $rid, 'user_id' => $uid ] );
		return [ 'ok' => true ];
	}
}
