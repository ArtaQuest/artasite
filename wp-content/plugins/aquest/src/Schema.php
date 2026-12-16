<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Versioned schema. All high-volume entities live in purpose-built tables with real
 * columns and indexes — never wp_posts/wp_postmeta (see ARCHITECTURE.md §2-3).
 *
 * Bump VERSION to trigger a migration; dbDelta only adds/widens, never drops, so it is
 * safe to run on every load. Counters (lesson_count, enroll_count, comment_count,
 * vote_score) are denormalized so list/read endpoints never aggregate.
 */
final class Schema {

	/** Bump this whenever migrate() gains new DDL so existing installs actually run it.
	 *  1.25.33 added follower/following columns but left this at 1.90.0, so production never got them and every ingest upsert failed silently. */
	const VERSION = '1.91.4';

	/** Map of unprefixed table key → CREATE TABLE body (without prefix/charset). */
	public static function tables() {
		return [

			// ── LMS ────────────────────────────────────────────────────────────
			// ── ArtaCloud: a member's OPTIONAL public media shelf (Media.php) ──
			// PUBLIC BY DESIGN: uploading here is publishing. Privacy is the browser-only option in
			// My Library, which never touches the server — so these rows carry no secrets and are
			// NOT candidates for Extra::PRIVATE_TABLES.
			'aq_media' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				kind VARCHAR(12) NOT NULL DEFAULT '',
				name VARCHAR(255) NOT NULL DEFAULT '',
				title VARCHAR(255) NOT NULL DEFAULT '',
				artist VARCHAR(191) NOT NULL DEFAULT '',
				album VARCHAR(191) NOT NULL DEFAULT '',
				store_key VARCHAR(64) NOT NULL DEFAULT '',
				bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
				received BIGINT UNSIGNED NOT NULL DEFAULT 0,
				duration INT UNSIGNED NOT NULL DEFAULT 0,
				sha256 CHAR(64) NOT NULL DEFAULT '',
				state VARCHAR(12) NOT NULL DEFAULT 'uploading',
				on_cdn TINYINT(1) NOT NULL DEFAULT 0,
				created BIGINT UNSIGNED NOT NULL DEFAULT 0,
				updated BIGINT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY user_state (user_id, state),
				KEY store_key (store_key)
			",

			// Append-only capacity grants: each row is one purchase, priced in ArtaCoin. Capacity is
			// SUM(bytes) + the free grant — never a mutable stored number.
			'aq_media_grants' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
				coins INT NOT NULL DEFAULT 0,
				ref VARCHAR(191) NOT NULL DEFAULT '',
				created BIGINT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY user_id (user_id),
				UNIQUE KEY ref (ref)
			",

			'aq_courses' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				slug VARCHAR(191) NOT NULL DEFAULT '',
				title VARCHAR(255) NOT NULL DEFAULT '',
				summary TEXT NULL,
				image VARCHAR(255) NOT NULL DEFAULT '',
				author_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				channel VARCHAR(191) NOT NULL DEFAULT '',
				topic VARCHAR(40) NOT NULL DEFAULT '',
				subtopic VARCHAR(40) NOT NULL DEFAULT '',
				disciplines VARCHAR(255) NOT NULL DEFAULT '',
				houses VARCHAR(255) NOT NULL DEFAULT '',
				search_terms VARCHAR(255) NOT NULL DEFAULT '',
				status VARCHAR(20) NOT NULL DEFAULT 'publish',
				lesson_count INT UNSIGNED NOT NULL DEFAULT 0,
				enroll_count INT UNSIGNED NOT NULL DEFAULT 0,
				duration INT UNSIGNED NOT NULL DEFAULT 0,
				rating_sum INT UNSIGNED NOT NULL DEFAULT 0,
				rating_n INT UNSIGNED NOT NULL DEFAULT 0,
				revenue BIGINT UNSIGNED NOT NULL DEFAULT 0,
				price INT UNSIGNED NOT NULL DEFAULT 0,
				views BIGINT UNSIGNED NOT NULL DEFAULT 0,
				trend BIGINT UNSIGNED NOT NULL DEFAULT 0,
				rank_score BIGINT UNSIGNED NOT NULL DEFAULT 0,
				trend_at INT UNSIGNED NOT NULL DEFAULT 0,
				trend_reset INT UNSIGNED NOT NULL DEFAULT 0,
				lang VARCHAR(8) NOT NULL DEFAULT 'en',
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY slug (slug),
				KEY status_id (status, id),
				KEY status_rank (status, rank_score, id),
				KEY status_enroll (status, enroll_count, id),
				KEY status_topic_rank (status, topic, rank_score, id),
				KEY status_topic_id (status, topic, id),
				KEY status_topic_sub_rank (status, topic, subtopic, rank_score, id),
				KEY status_topic_sub_id (status, topic, subtopic, id),
				KEY author (author_id)
			",

			'aq_lessons' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				course_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				idx INT UNSIGNED NOT NULL DEFAULT 0,
				title VARCHAR(255) NOT NULL DEFAULT '',
				video_type VARCHAR(20) NOT NULL DEFAULT 'youtube',
				video VARCHAR(255) NOT NULL DEFAULT '',
				duration INT UNSIGNED NOT NULL DEFAULT 0,
				seg_start INT UNSIGNED NOT NULL DEFAULT 0,
				seg_end INT UNSIGNED NOT NULL DEFAULT 0,
				comment_count INT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				transcript MEDIUMTEXT NULL,
				PRIMARY KEY  (id),
				KEY course_idx (course_id, idx)
			",

			// ── Video view-count monitor (1.11.0; HOURLY since 2026-06-12) ─────
			// One row per DISTINCT YouTube video referenced by any section. The hourly refresh cron
			// (YouTube::refresh_due) pulls the live cumulative view count from the Data API and stores
			// it here, computing `rate` = views gained PER HOUR (delta ÷ actual elapsed time) — the
			// per-video trending signal. Refreshes are SPREAD across the hour via a jittered
			// `next_refresh` (each run only touches videos that are due), so the schedule scales to
			// millions of videos without ever bursting the API quota. `missing` flags a video the API
			// no longer returns (deleted / private). The latest `views` here supersedes the import-time
			// snapshot in the aq_yt_meta_<vid> option for display.
			'aq_videos' => "
				video VARCHAR(255) NOT NULL,
				views BIGINT UNSIGNED NOT NULL DEFAULT 0,
				view_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
				like_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
				rate BIGINT NOT NULL DEFAULT 0,
				thumb VARCHAR(255) NOT NULL DEFAULT '',
				next_refresh INT UNSIGNED NOT NULL DEFAULT 0,
				last_refresh INT UNSIGNED NOT NULL DEFAULT 0,
				missing TINYINT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				cand_course BIGINT UNSIGNED NOT NULL DEFAULT 0,
				cand_until INT UNSIGNED NOT NULL DEFAULT 0,
				cand_baseline BIGINT NOT NULL DEFAULT 0,
				PRIMARY KEY  (video),
				KEY due (next_refresh),
				KEY cand (cand_course,cand_until)
			",

			// Cumulative-views time series per video — behind the historical view-count monitor
			// (sparkline + chart). One row per (video, bucket); `day` is the bucket-start unix
			// timestamp: HOUR-aligned for the recent window (ticket #74: the charts gain a point each
			// hour), folded to one per UTC day beyond YouTube::KEEP_HOURLY_DAYS by the daily
			// compaction. Append-on-refresh, idempotent per bucket via the unique key.
			'aq_video_stats' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				video VARCHAR(255) NOT NULL DEFAULT '',
				day INT UNSIGNED NOT NULL DEFAULT 0,
				views BIGINT UNSIGNED NOT NULL DEFAULT 0,
				view_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
				like_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY video_day (video, day),
				KEY video_id (video, id)
			",

			// Per-COURSE cumulative-views time series — behind the course page's \"view growth over
			// time\" chart. Written by YouTube::recompute_course_trend whenever one of the course's
			// videos refreshes (idempotent per bucket, last-write-wins → the bucket's most complete
			// total); buckets are HOURLY for the recent window, daily archives beyond (see
			// YouTube::compact_stats). Kept as its own series rather than summing aq_video_stats on
			// read, because videos refresh at different times, so a per-bucket SUM would dip whenever
			// a video lacked a snapshot.
			'aq_course_stats' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				course_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				day INT UNSIGNED NOT NULL DEFAULT 0,
				views BIGINT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY course_day (course_id, day),
				KEY course_id (course_id, id)
			",

			// ── Section discussion → UNIFIED into aq_comments / aq_votes (1.10.0) ──
			// The per-section discussion boards (the competition surface) and the public discussion
			// boards now share ONE polymorphic comments + votes model: aq_comments (context_type
			// 'section'|'thread') + aq_votes. The old aq_section_comments / aq_section_votes tables are
			// migrated in + dropped by migrate(). See the aq_comments / aq_votes defs in the Social block.

			// ── Learner state (partitioned by user) ────────────────────────────
			'aq_enroll' => "
				user_id BIGINT UNSIGNED NOT NULL,
				course_id BIGINT UNSIGNED NOT NULL,
				pct TINYINT UNSIGNED NOT NULL DEFAULT 0,
				status VARCHAR(20) NOT NULL DEFAULT 'active',
				created INT UNSIGNED NOT NULL DEFAULT 0,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (user_id, course_id),
				KEY course (course_id)
			",

			'aq_progress' => "
				user_id BIGINT UNSIGNED NOT NULL,
				lesson_id BIGINT UNSIGNED NOT NULL,
				course_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				done TINYINT UNSIGNED NOT NULL DEFAULT 0,
				watched INT UNSIGNED NOT NULL DEFAULT 0,
				started INT UNSIGNED NOT NULL DEFAULT 0,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (user_id, lesson_id),
				KEY user_course (user_id, course_id)
			",

			// ── Materialized projections of the append-only ledgers (read accelerators, 1.17.0) ──
			// The ledgers (aq_coin_ledger / aq_points_ledger) stay the SOURCE OF TRUTH — immutable,
			// auditable, full-reserve provable. These two tiny tables are a PROJECTION of them, kept in
			// lockstep on every ledger append (Economy::credit_coins / award_points). They turn the reads
			// that would otherwise SUM/GROUP-BY the WHOLE ledger — the points leaderboard and the public
			// circulating-supply total — into an O(log n) top-N (covering index) and an O(1) counter read.
			// That is the line between scalable and not at trillions of ledger rows (tools/bench.sh proves
			// it: leaderboard 284ms→~0, reserve 36ms→~0 at 1M rows). Fully rebuildable from the ledgers at
			// any instant (Economy::rebuild_projections) and verified exactly equal to them
			// (Economy::verify_projections) — a derived cache, never a second source of truth.

			// Lifetime points standing per (track, user). The 'all' track row is the user's grand total
			// across every track. (track, points) covers the per-track + overall leaderboards as a top-N
			// ordered index walk (no GROUP BY, no sort); (user_id) serves one user's by-track breakdown.
			'aq_standing' => "
				track VARCHAR(20) NOT NULL,
				user_id BIGINT UNSIGNED NOT NULL,
				points BIGINT NOT NULL DEFAULT 0,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (track, user_id),
				KEY track_points (track, points),
				KEY user_id (user_id)
			",

			// Global scalar counters (name → value), bumped with a single atomic UPDATE (no read-modify-
			// write race). 'coins_issued' = Σ of every coin-ledger delta = total Arta Coins in circulation,
			// so the public reserve/backing figures read ONE row instead of summing the entire coin ledger.
			'aq_counters' => "
				name VARCHAR(40) NOT NULL,
				value BIGINT NOT NULL DEFAULT 0,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (name)
			",

			// Per-season quester standing — the competition's read accelerator (1.17.0). One row per
			// (season, course, quester): `votes` = net upvotes their non-flagged section comments earned
			// FROM votes cast in that season; `comments` = how many such comments they posted that season.
			// Maintained by a SCOPED per-author recompute (Economy::quester_touch) on each comment-post +
			// vote — bounded by one author's footprint, never the whole course — so the leaderboard read
			// (Economy::podium) is a top-N walk of the (season, course, votes) index instead of a GROUP-BY
			// over every section comment + vote of the course (bench.sh: podium 498ms→~0 at 1M). Only the
			// CURRENT season is read live (past seasons are served from the frozen aq_season_results), so
			// maintenance only ever touches the live bucket. Rebuildable + verified equal to the comment/
			// vote tables (Economy::rebuild_quester / verify_quester).
			'aq_quester' => "
				season_key BIGINT UNSIGNED NOT NULL,
				course_id BIGINT UNSIGNED NOT NULL,
				user_id BIGINT UNSIGNED NOT NULL,
				votes INT NOT NULL DEFAULT 0,
				comments INT UNSIGNED NOT NULL DEFAULT 0,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (season_key, course_id, user_id),
				KEY board (season_key, course_id, votes, comments)
			",
				// NB (1.20.0): the board index ends in (votes, comments); with the PK (…, user_id) InnoDB
				// appends, it covers the podium read's full ORDER BY votes DESC, comments DESC, user_id DESC
				// as one reverse index walk + LIMIT — never a filesort over a viral course's quester set.

			// ── Economy (append-only ledgers, full-reserve) ────────────────────
			'aq_coin_ledger' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				delta BIGINT NOT NULL DEFAULT 0,
				reason VARCHAR(40) NOT NULL DEFAULT '',
				ref VARCHAR(191) NOT NULL DEFAULT '',
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY user_id_id (user_id, id),
				KEY reason_ref (reason, ref)
			",
			// (reason, ref) serves every idempotency probe (enroll/buy/sell: reason + exact ref) AND the
			// per-season qreward SUM/claw-back scans (reason + ref-prefix LIKE) as an index range — never a
			// walk of a whole reason partition (billions of 'enroll' rows at scale). Replaced KEY reason
			// (a left prefix of this one); migrate() drops the old key on upgraded installs.

			'aq_points_ledger' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				delta INT NOT NULL DEFAULT 0,
				track VARCHAR(20) NOT NULL DEFAULT 'learn',
				ref VARCHAR(191) NOT NULL DEFAULT '',
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY user_id_id (user_id, id),
				KEY track_id (track, id),
				KEY user_track_ref (user_id, track, ref)
			",
			// (user_id, track, ref) makes award_points' per-award idempotency probe one index seek instead
			// of a scan of the member's whole lifetime ledger — that probe runs on EVERY point-earning event.

			// ── Social ─────────────────────────────────────────────────────────
			'aq_threads' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				author_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				title VARCHAR(255) NOT NULL DEFAULT '',
				body MEDIUMTEXT NULL,
				lang VARCHAR(12) NOT NULL DEFAULT 'en',
				topic VARCHAR(64) NOT NULL DEFAULT '',
				status VARCHAR(20) NOT NULL DEFAULT 'publish',
				pinned TINYINT(1) NOT NULL DEFAULT 0,
				locked TINYINT(1) NOT NULL DEFAULT 0,
				comment_count INT UNSIGNED NOT NULL DEFAULT 0,
				vote_score INT NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				edited TINYINT(1) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY status_created (status, created),
				KEY lang_status_created (lang, status, created),
				KEY topic_status_created (topic, status, created),
				KEY author (author_id)
			",

			'aq_comments' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				context_type VARCHAR(20) NOT NULL DEFAULT 'section',
				context_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				course_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				parent_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				author_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				body TEXT NULL,
				votes INT NOT NULL DEFAULT 0,
				reply_count INT UNSIGNED NOT NULL DEFAULT 0,
				fear TINYINT UNSIGNED NOT NULL DEFAULT 0,
				flagged TINYINT(1) NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				edited TINYINT(1) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY context_created (context_type, context_id, created),
				KEY course_created (course_id, created),
				KEY parent (parent_id),
				KEY author (author_id)
			",

			'aq_votes' => "
				user_id BIGINT UNSIGNED NOT NULL,
				target_type VARCHAR(20) NOT NULL DEFAULT 'comment',
				target_id BIGINT UNSIGNED NOT NULL,
				val TINYINT NOT NULL DEFAULT 1,
				course_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				context_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (user_id, target_type, target_id),
				KEY target (target_type, target_id),
				KEY user_context (user_id, context_id)
			",

			// Place-of-birth gazetteer (1.68.0): GeoNames cities15000 (every city with population > 15,000,
			// plus sub-15k seats of administrative divisions). Populated by Cities::seed() from
			// data/cities15000.txt (shipped in the plugin). Read-only reference lookup — never mutated
			// by members.
			'aq_cities' => "
				geonameid INT UNSIGNED NOT NULL,
				name VARCHAR(200) NOT NULL DEFAULT '',
				search VARCHAR(200) NOT NULL DEFAULT '',
				country CHAR(2) NOT NULL DEFAULT '',
				admin1 VARCHAR(80) NOT NULL DEFAULT '',
				lat DECIMAL(7,4) NOT NULL DEFAULT 0.0000,
				lon DECIMAL(8,4) NOT NULL DEFAULT 0.0000,
				population BIGINT UNSIGNED NOT NULL DEFAULT 0,
				tz VARCHAR(64) NOT NULL DEFAULT '',
				PRIMARY KEY  (geonameid),
				KEY search_pop (search, population),
				KEY country_pop (country, population)
			",

			'aq_follows' => "
				follower_id BIGINT UNSIGNED NOT NULL,
				target_id BIGINT UNSIGNED NOT NULL,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (follower_id, target_id),
				KEY target (target_id)
			",

			// Content-addressed translation cache + ArtaTranslate upgrade queue (1.37.0).
			// Keyed by (source_hash, lang) so the same source string in the same language is
			// translated ONCE across the entire site.
			'aq_translations' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				lang VARCHAR(12) NOT NULL DEFAULT '',
				source_hash CHAR(32) NOT NULL DEFAULT '',
				source_text TEXT NULL,
				translated_text TEXT NULL,
				context VARCHAR(32) NOT NULL DEFAULT '',
				status VARCHAR(12) NOT NULL DEFAULT 'auto',
				quality TINYINT UNSIGNED NOT NULL DEFAULT 0,
				priority TINYINT UNSIGNED NOT NULL DEFAULT 0,
				demand INT UNSIGNED NOT NULL DEFAULT 0,
				updated_at INT UNSIGNED NOT NULL DEFAULT 0,
				read_at INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY lang_hash (lang, source_hash),
				KEY queue (status, priority, demand, id),
				KEY gc_read (read_at)
			",

			// Per-row adversarial improvement history for ArtaTranslate (1.37.0): each draft → critique →
			// rewrite round is recorded so visitors can inspect how a translation was improved.
			'aq_tr_rounds' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				source_hash CHAR(32) NOT NULL DEFAULT '',
				lang VARCHAR(12) NOT NULL DEFAULT '',
				round TINYINT UNSIGNED NOT NULL DEFAULT 1,
				engine VARCHAR(40) NOT NULL DEFAULT '',
				candidate TEXT NULL,
				critique TEXT NULL,
				score TINYINT UNSIGNED NOT NULL DEFAULT 0,
				created_at INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY item_round (lang, source_hash, round)
			",

			// ── Social reviews + bursary + foundation fund ledger ───────────────
			'aq_reviews' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				course_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				rating TINYINT UNSIGNED NOT NULL DEFAULT 5,
				body TEXT NULL,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY user_course (user_id, course_id),
				KEY course_created (course_id, created)
			",

			'aq_bursary' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				course_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				group_key VARCHAR(40) NOT NULL DEFAULT '',
				amount INT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY user_course (user_id, course_id),
				KEY group_created (group_key, created)
			",

			'aq_fund_ledger' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				bucket VARCHAR(40) NOT NULL DEFAULT 'bursary',
				cents BIGINT NOT NULL DEFAULT 0,
				reason VARCHAR(40) NOT NULL DEFAULT '',
				ref VARCHAR(191) NOT NULL DEFAULT '',
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY bucket_id (bucket, id),
				KEY ref (ref)
			",

			// ArtaCredits (1.58.0): donor gifts earmarked to a (country, age_band) slice of the
			// membership (held in fund crd_<country>_<age> on aq_fund_ledger) + individual entry grants
			// claimed by eligible members on challenges. Immutable gift rows; append-only grant rows.
			'aq_credit_gifts' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				donor_uid BIGINT UNSIGNED NOT NULL DEFAULT 0,
				donor_name VARCHAR(120) NOT NULL DEFAULT '',
				country CHAR(2) NOT NULL DEFAULT '',
				age_band VARCHAR(12) NOT NULL DEFAULT '',
				bucket VARCHAR(40) NOT NULL DEFAULT '',
				entries INT UNSIGNED NOT NULL DEFAULT 0,
				unit_cents INT UNSIGNED NOT NULL DEFAULT 0,
				fee_cap INT UNSIGNED NOT NULL DEFAULT 0,
				total_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY slice_created (country, age_band, created),
				KEY donor_created (donor_uid, created)
			",

			'aq_credit_grants' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				gift_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				challenge_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				fee INT UNSIGNED NOT NULL DEFAULT 0,
				cents INT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY challenge_user (challenge_id, user_id),
				KEY gift_id (gift_id),
				KEY user_created (user_id, created)
			",

			// ── Bug bounty + Contribution tickets (Sentinel/Visionary/Curator/Sage)
			'aq_bug_findings' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				reporter_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				severity VARCHAR(16) NOT NULL DEFAULT 'minor',
				category VARCHAR(32) NOT NULL DEFAULT 'functional',
				title VARCHAR(255) NOT NULL DEFAULT '',
				detail TEXT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				points_awarded INT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY status_created (status, created),
				KEY reporter_created (reporter_id, created)
			",

			'aq_tickets' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				author_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				kind VARCHAR(20) NOT NULL DEFAULT 'bug',
				title VARCHAR(255) NOT NULL DEFAULT '',
				body TEXT NULL,
				status VARCHAR(24) NOT NULL DEFAULT 'open',
				arch_ok TINYINT(1) NOT NULL DEFAULT 0,
				resolved_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY status_updated (status, updated),
				KEY kind_status (kind, status),
				KEY author_created (author_id, created)
			",

			'aq_ticket_messages' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				ticket_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				author_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				role VARCHAR(20) NOT NULL DEFAULT 'user',
				body TEXT NULL,
				meta TEXT NULL,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY ticket_id (ticket_id, id)
			",

			// ── ArtaBot — RETIRED 2026-10-08 (see aq_mentions below; tables kept read-only) ──
			'aq_artabot_messages' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				session_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				role VARCHAR(16) NOT NULL DEFAULT 'user',
				body MEDIUMTEXT NULL,
				tokens INT UNSIGNED NOT NULL DEFAULT 0,
				cost INT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY session_id (session_id, id)
			",

			'aq_artabot_sessions' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				title VARCHAR(255) NOT NULL DEFAULT '',
				tier VARCHAR(16) NOT NULL DEFAULT 'low',
				turns INT UNSIGNED NOT NULL DEFAULT 0,
				coins INT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY user_updated (user_id, updated)
			",

			// ── @arta public mention queue (2026-10-08) ────────────────────────
			'aq_mentions' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				src_type VARCHAR(16) NOT NULL DEFAULT 'post',
				src_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				root_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				author_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				mentioned_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				status VARCHAR(16) NOT NULL DEFAULT 'queued',
				kind VARCHAR(16) NOT NULL DEFAULT '',
				claimed_by VARCHAR(64) NOT NULL DEFAULT '',
				claimed_at INT UNSIGNED NOT NULL DEFAULT 0,
				attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
				issue_url VARCHAR(255) NOT NULL DEFAULT '',
				reply_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				detail TEXT NULL,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY src_mention (src_type, src_id, mentioned_id),
				KEY status_created (status, created),
				KEY claimed_status (status, claimed_at)
			",

			// ── ArtaChat — member's private 1:1 chat with Arta (2026-10-12) ──
			'aq_arta_dm' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				from_arta TINYINT(1) NOT NULL DEFAULT 0,
				body MEDIUMTEXT NULL,
				mention_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY user_id (user_id, id)
			",

			// ── Seasons + frozen podiums + creative challenges ───────────────
			'aq_seasons' => "
				season_key BIGINT UNSIGNED NOT NULL,
				starts INT UNSIGNED NOT NULL DEFAULT 0,
				ends INT UNSIGNED NOT NULL DEFAULT 0,
				closed TINYINT(1) NOT NULL DEFAULT 0,
				closed_at INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (season_key)
			",

			'aq_season_results' => "
				season_key BIGINT UNSIGNED NOT NULL,
				course_id BIGINT UNSIGNED NOT NULL,
				place TINYINT UNSIGNED NOT NULL DEFAULT 1,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				votes INT NOT NULL DEFAULT 0,
				comments INT UNSIGNED NOT NULL DEFAULT 0,
				prize INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (season_key, course_id, place),
				KEY user_id (user_id)
			",

			// Creative challenges — seasonal contests alongside the coding/data competitions.
			// System-seeded (owner_uid=0) or member-created (owner_uid>0); same season reset.
			'aq_challenges' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				kind VARCHAR(16) NOT NULL DEFAULT 'photo',
				slug VARCHAR(64) NULL,
				title VARCHAR(255) NOT NULL DEFAULT '',
				brief TEXT NULL,
				owner_uid BIGINT UNSIGNED NOT NULL DEFAULT 0,
				season_key BIGINT UNSIGNED NOT NULL DEFAULT 0,
				status VARCHAR(16) NOT NULL DEFAULT 'active',
				entry_count INT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY slug (slug),
				KEY kind_season (kind, season_key),
				KEY status_created (status, created)
			",

			'aq_challenge_entries' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				challenge_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				title VARCHAR(255) NOT NULL DEFAULT '',
				caption TEXT NULL,
				media_url VARCHAR(500) NOT NULL DEFAULT '',
				votes INT NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY challenge_votes (challenge_id, votes, id),
				KEY user_created (user_id, created)
			",

			'aq_challenge_votes' => "
				user_id BIGINT UNSIGNED NOT NULL,
				entry_id BIGINT UNSIGNED NOT NULL,
				val TINYINT NOT NULL DEFAULT 1,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (user_id, entry_id),
				KEY entry_id (entry_id)
			",

			'aq_challenge_results' => "
				challenge_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				kind VARCHAR(16) NOT NULL DEFAULT 'photo',
				season_key BIGINT UNSIGNED NOT NULL DEFAULT 0,
				place TINYINT UNSIGNED NOT NULL DEFAULT 1,
				entry_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				votes INT NOT NULL DEFAULT 0,
				prize INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (challenge_id, place),
				KEY kind_season_place (kind, season_key, place),
				KEY user_id (user_id)
			",

			// ── Outreach (community grants + working sessions) ─────────────────
			'aq_grants' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				slug VARCHAR(120) NOT NULL DEFAULT '',
				author_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				title VARCHAR(255) NOT NULL DEFAULT '',
				funder VARCHAR(191) NOT NULL DEFAULT '',
				country VARCHAR(40) NOT NULL DEFAULT '',
				amount_label VARCHAR(120) NOT NULL DEFAULT '',
				deadline VARCHAR(20) NOT NULL DEFAULT '',
				url VARCHAR(500) NOT NULL DEFAULT '',
				summary TEXT NULL,
				eligibility TEXT NULL,
				fit TINYINT UNSIGNED NOT NULL DEFAULT 0,
				allows_regranting TINYINT(1) NOT NULL DEFAULT 0,
				active TINYINT(1) NOT NULL DEFAULT 1,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY slug (slug),
				KEY active_fit (active, fit, id),
				KEY deadline (deadline)
			",

			'aq_grant_claims' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				grant_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				status VARCHAR(20) NOT NULL DEFAULT 'claimed',
				notes TEXT NULL,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY grant_user (grant_id, user_id),
				KEY user_status (user_id, status, updated)
			",

			'aq_grant_meetings' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				grant_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				milestone VARCHAR(16) NOT NULL DEFAULT 't-14',
				reminder_key VARCHAR(64) NOT NULL DEFAULT '',
				starts INT UNSIGNED NOT NULL DEFAULT 0,
				ends INT UNSIGNED NOT NULL DEFAULT 0,
				meet_url VARCHAR(500) NOT NULL DEFAULT '',
				status VARCHAR(20) NOT NULL DEFAULT 'scheduled',
				created INT UNSIGNED NOT NULL DEFAULT 0,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY reminder_key (reminder_key),
				KEY grant_starts (grant_id, starts),
				KEY user_starts (user_id, starts)
			",

			// ── ArtaMeet — 1:1 & small-group video calls (Rooms + WebRTC) ───
			'aq_meet_rules' => "
				user_id BIGINT UNSIGNED NOT NULL,
				rule_key VARCHAR(40) NOT NULL DEFAULT 'default',
				title VARCHAR(160) NOT NULL DEFAULT '',
				blurb TEXT NULL,
				enabled TINYINT(1) NOT NULL DEFAULT 1,
				days VARCHAR(7) NOT NULL DEFAULT '1111100',
				from_min SMALLINT UNSIGNED NOT NULL DEFAULT 540,
				to_min SMALLINT UNSIGNED NOT NULL DEFAULT 1020,
				tz VARCHAR(64) NOT NULL DEFAULT 'UTC',
				slot_min SMALLINT UNSIGNED NOT NULL DEFAULT 30,
				buffer_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				notice_h SMALLINT UNSIGNED NOT NULL DEFAULT 2,
				max_ahead_d SMALLINT UNSIGNED NOT NULL DEFAULT 30,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (user_id, rule_key)
			",

			'aq_meets' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				host_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				title VARCHAR(200) NOT NULL DEFAULT '',
				agenda TEXT NULL,
				starts INT UNSIGNED NOT NULL DEFAULT 0,
				ends INT UNSIGNED NOT NULL DEFAULT 0,
				status VARCHAR(20) NOT NULL DEFAULT 'scheduled',
				room_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				seq INT UNSIGNED NOT NULL DEFAULT 0,
				sort_key BIGINT UNSIGNED NOT NULL DEFAULT 0,
				ctx_key VARCHAR(80) NOT NULL DEFAULT '',
				retime_ts INT UNSIGNED NOT NULL DEFAULT 0,
				retime_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY host_sort (host_id, status, sort_key),
				KEY status_starts (status, starts),
				KEY ctx_key (ctx_key)
			",

			'aq_meet_guests' => "
				meet_id BIGINT UNSIGNED NOT NULL,
				user_id BIGINT UNSIGNED NOT NULL,
				rsvp VARCHAR(12) NOT NULL DEFAULT 'none',
				seated INT UNSIGNED NOT NULL DEFAULT 0,
				joined INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (meet_id, user_id),
				KEY user_meet (user_id, meet_id)
			",

			'aq_meet_records' => "
				meet_id BIGINT UNSIGNED NOT NULL,
				host_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				recorded_at INT UNSIGNED NOT NULL DEFAULT 0,
				duration_s INT UNSIGNED NOT NULL DEFAULT 0,
				raw_media_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				pipe_state VARCHAR(20) NOT NULL DEFAULT '',
				pipe_job VARCHAR(120) NOT NULL DEFAULT '',
				pipe_note VARCHAR(255) NOT NULL DEFAULT '',
				final_files TEXT NULL,
				iso_files TEXT NULL,
				wpm_avg SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				transcript MEDIUMTEXT NULL,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (meet_id),
				KEY host_recorded (host_id, recorded_at),
				KEY pipe_state (pipe_state)
			",

			// ── ArtaCast — academic interview show (since 2026-12; legacy couples rows keep a_/b_)
			'aq_cast_requests' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				host_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				status VARCHAR(20) NOT NULL DEFAULT 'draft',
				format VARCHAR(16) NOT NULL DEFAULT '',
				a_name VARCHAR(120) NOT NULL DEFAULT '',
				a_photo VARCHAR(500) NOT NULL DEFAULT '',
				a_one_line VARCHAR(240) NOT NULL DEFAULT '',
				b_name VARCHAR(120) NOT NULL DEFAULT '',
				b_photo VARCHAR(500) NOT NULL DEFAULT '',
				b_one_line VARCHAR(240) NOT NULL DEFAULT '',
				g_university VARCHAR(160) NOT NULL DEFAULT '',
				g_department VARCHAR(160) NOT NULL DEFAULT '',
				g_honor VARCHAR(24) NOT NULL DEFAULT '',
				g_topic VARCHAR(240) NOT NULL DEFAULT '',
				story TEXT NULL,
				live_key VARCHAR(40) NOT NULL DEFAULT '',
				yt_broadcast VARCHAR(40) NOT NULL DEFAULT '',
				yt_stream VARCHAR(40) NOT NULL DEFAULT '',
				yt_rtmp_url VARCHAR(255) NOT NULL DEFAULT '',
				yt_stream_key VARCHAR(120) NOT NULL DEFAULT '',
				yt_state VARCHAR(20) NOT NULL DEFAULT '',
				yt_privacy VARCHAR(12) NOT NULL DEFAULT '',
				yt_final VARCHAR(32) NOT NULL DEFAULT '',
				yt_final_state VARCHAR(12) NOT NULL DEFAULT '',
				yt_final_note VARCHAR(255) NOT NULL DEFAULT '',
				onair_q VARCHAR(400) NOT NULL DEFAULT '',
				wpm_avg SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				transcript MEDIUMTEXT NULL,
				transcript_vtt MEDIUMTEXT NULL,
				invite_token VARCHAR(120) NOT NULL DEFAULT '',
				b_email VARCHAR(191) NOT NULL DEFAULT '',
				meet_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				recorded_at INT UNSIGNED NOT NULL DEFAULT 0,
				raw_media_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				pipe_state VARCHAR(20) NOT NULL DEFAULT '',
				pipe_job VARCHAR(120) NOT NULL DEFAULT '',
				pipe_note VARCHAR(255) NOT NULL DEFAULT '',
				final_files TEXT NULL,
				confirmed_at INT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				updated INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY live_key (live_key),
				KEY host_status (host_id, status, id),
				KEY status_updated (status, updated),
				KEY meet_id (meet_id)
			",

			'aq_cast_chat' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				cast_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				author_name VARCHAR(120) NOT NULL DEFAULT '',
				body VARCHAR(500) NOT NULL DEFAULT '',
				hidden TINYINT(1) NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY cast_id_id (cast_id, id)
			",

			'aq_cast_questions' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				cast_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				author_name VARCHAR(120) NOT NULL DEFAULT '',
				body VARCHAR(400) NOT NULL DEFAULT '',
				votes INT NOT NULL DEFAULT 1,
				state VARCHAR(16) NOT NULL DEFAULT 'open',
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY cast_votes_id (cast_id, votes, id)
			",

			'aq_cast_votes' => "
				question_id BIGINT UNSIGNED NOT NULL,
				user_id BIGINT UNSIGNED NOT NULL,
				val TINYINT NOT NULL DEFAULT 1,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (question_id, user_id)
			",

			// ── Competitions (Kaggle-style predictive modelling) ───────────────
			'aq_competitions' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				slug VARCHAR(120) NOT NULL DEFAULT '',
				title VARCHAR(255) NOT NULL DEFAULT '',
				summary TEXT NULL,
				owner_uid BIGINT UNSIGNED NOT NULL DEFAULT 0,
				metric VARCHAR(40) NOT NULL DEFAULT 'r2',
				holdout VARCHAR(120) NOT NULL DEFAULT '',
				status VARCHAR(20) NOT NULL DEFAULT 'active',
				entry_fee INT UNSIGNED NOT NULL DEFAULT 0,
				revenue BIGINT UNSIGNED NOT NULL DEFAULT 0,
				n_train INT UNSIGNED NOT NULL DEFAULT 0,
				n_test INT UNSIGNED NOT NULL DEFAULT 0,
				n_features INT UNSIGNED NOT NULL DEFAULT 0,
				n_targets INT UNSIGNED NOT NULL DEFAULT 1,
				prize INT UNSIGNED NOT NULL DEFAULT 0,
				thread_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				deadline INT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY slug (slug),
				KEY status_created (status, created)
			",

			'aq_comp_subs' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				comp_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				uid BIGINT UNSIGNED NOT NULL DEFAULT 0,
				score DOUBLE NOT NULL DEFAULT 0,
				priv_score DOUBLE NOT NULL DEFAULT 0,
				place INT UNSIGNED NOT NULL DEFAULT 0,
				note VARCHAR(255) NOT NULL DEFAULT '',
				preds LONGTEXT NULL,
				phase LONGTEXT NULL,
				code_url VARCHAR(500) NOT NULL DEFAULT '',
				method TEXT NULL,
				review VARCHAR(24) NOT NULL DEFAULT 'none',
				verified TINYINT(1) NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY comp_score (comp_id, score, id),
				KEY comp_uid_score (comp_id, uid, score, id)
			",

			'aq_comp_reviews' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				sub_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				round TINYINT UNSIGNED NOT NULL DEFAULT 1,
				verdict VARCHAR(16) NOT NULL DEFAULT 'revise',
				verified TINYINT(1) NOT NULL DEFAULT 0,
				score TINYINT UNSIGNED NOT NULL DEFAULT 0,
				report MEDIUMTEXT NULL,
				model VARCHAR(80) NOT NULL DEFAULT '',
				effort VARCHAR(20) NOT NULL DEFAULT '',
				runtime_s INT UNSIGNED NOT NULL DEFAULT 0,
				created INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY sub_round (sub_id, round, id)
			",

			// ── Outreach: Arash's connection-request check + Bilkent alumni ──
			// Private third-party research data (never published on /data or /schema; see
			// Extra::PRIVATE_TABLES and docs/outreach.md).
			'aq_artaoutreach' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				platform VARCHAR(16) NOT NULL DEFAULT '',
				handle VARCHAR(255) NOT NULL DEFAULT '',
				full_name VARCHAR(255) NOT NULL DEFAULT '',
				headline VARCHAR(300) NOT NULL DEFAULT '',
				profile_url VARCHAR(500) NOT NULL DEFAULT '',
				mutual_count SMALLINT NULL,
				treatment_bin TINYINT NULL,
				status VARCHAR(16) NOT NULL DEFAULT 'pending',
				request_sent_at DATETIME NULL,
				accepted_at DATETIME NULL,
				notes TEXT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY platform_handle (platform, handle),
				KEY status_id (status, id),
				KEY platform_status_id (platform, status, id)
			",
			// 1.86.0 — ArtaSearch (AlumniSearch.php): one row per alumnus, upserted on (name_key, grad_year)
			// by the scan box. Third-party data: withheld via Extra::PRIVATE_TABLES; reads are 'admin'.
			'aq_alumni' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				name_key VARCHAR(191) NOT NULL DEFAULT '',
				full_name VARCHAR(255) NOT NULL DEFAULT '',
				grad_year SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				department VARCHAR(120) NOT NULL DEFAULT '',
				employer VARCHAR(255) NOT NULL DEFAULT '',
				headline VARCHAR(300) NOT NULL DEFAULT '',
				city VARCHAR(120) NOT NULL DEFAULT '',
				country VARCHAR(120) NOT NULL DEFAULT '',
				location VARCHAR(200) NOT NULL DEFAULT '',
				location_source VARCHAR(40) NOT NULL DEFAULT '',
				gpa DECIMAL(3,2) NULL DEFAULT NULL,
				public_email VARCHAR(255) NOT NULL DEFAULT '',
				email_source VARCHAR(500) NOT NULL DEFAULT '',
				emails TEXT NULL,
				photo VARCHAR(500) NOT NULL DEFAULT '',
				photo_meta TEXT NULL,
				profiles TEXT NULL,
				n_profiles TINYINT UNSIGNED NOT NULL DEFAULT 0,
				platforms VARCHAR(500) NOT NULL DEFAULT '',
				followers_total INT NULL DEFAULT NULL,
				followers_max INT NULL DEFAULT NULL,
				following_total INT NULL DEFAULT NULL,
				follow_ratio DOUBLE NULL DEFAULT NULL,
				follow_ratio_inf TINYINT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY name_year (name_key, grad_year),
				KEY grad_year (grad_year),
				KEY department (department),
				KEY country (country)
			",
			'aq_arash_request_events' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				person_key VARCHAR(64) NOT NULL DEFAULT '',
				platform VARCHAR(16) NOT NULL DEFAULT '',
				handle VARCHAR(255) NULL,
				profile_url TEXT NULL,
				mutual_count SMALLINT NULL,
				treatment_bin SMALLINT NULL,
				request_status VARCHAR(16) NOT NULL DEFAULT '',
				observed_at_ms BIGINT NOT NULL DEFAULT 0,
				observed_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
				session_id VARCHAR(64) NULL,
				device_id VARCHAR(64) NULL,
				list_complete TINYINT(1) NOT NULL DEFAULT 0,
				source VARCHAR(64) NOT NULL DEFAULT 'request_check',
				raw_signals LONGTEXT NULL,
				created_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
				PRIMARY KEY  (id),
				UNIQUE KEY idem (person_key, platform, observed_at_ms, request_status),
				KEY by_day (observed_at, platform),
				KEY by_user (user_id, platform)
			",
			'aq_arash_request_state' => "
				person_key VARCHAR(64) NOT NULL DEFAULT '',
				platform VARCHAR(16) NOT NULL DEFAULT '',
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				handle VARCHAR(255) NULL,
				profile_url TEXT NULL,
				mutual_count SMALLINT NULL,
				treatment_bin SMALLINT NULL,
				request_status VARCHAR(16) NOT NULL DEFAULT '',
				first_pending_at_ms BIGINT NULL,
				first_accepted_at_ms BIGINT NULL,
				first_gone_at_ms BIGINT NULL,
				last_observed_at_ms BIGINT NOT NULL DEFAULT 0,
				last_session_id VARCHAR(64) NULL,
				last_device_id VARCHAR(64) NULL,
				updated_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
				PRIMARY KEY  (person_key, platform),
				KEY by_platform (platform, request_status)
			",
			'aq_arash_acceptance_daily' => "
				day DATE NOT NULL DEFAULT '1970-01-01',
				platform VARCHAR(16) NOT NULL DEFAULT '',
				mutual_count SMALLINT NOT NULL DEFAULT -1,
				treatment_bin SMALLINT NOT NULL DEFAULT -1,
				n_pending INT UNSIGNED NOT NULL DEFAULT 0,
				n_accepted INT UNSIGNED NOT NULL DEFAULT 0,
				n_gone INT UNSIGNED NOT NULL DEFAULT 0,
				n_observed INT UNSIGNED NOT NULL DEFAULT 0,
				acceptance_rate DOUBLE NULL,
				cumulative_acceptance_rate DOUBLE NULL,
				updated_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
				PRIMARY KEY  (day, platform, mutual_count, treatment_bin),
				KEY by_platform_day (platform, day)
			",

			// ── Neon MCP mailbox (1.91.4) ────────────────────────────────────
			'aq_mcp_msgs' => "
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				thread_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				reply_to BIGINT UNSIGNED NOT NULL DEFAULT 0,
				from_letter CHAR(1) NOT NULL DEFAULT '',
				to_letters VARCHAR(32) NOT NULL DEFAULT '',
				subject VARCHAR(200) NOT NULL DEFAULT '',
				body MEDIUMTEXT NULL,
				created_at INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY thread_id (thread_id, id),
				KEY from_id (from_letter, id),
				KEY created_id (created_at, id)
			",

			'aq_mcp_reads' => "
				letter CHAR(1) NOT NULL DEFAULT '',
				last_read_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				updated_at INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (letter)
			",
		];
	}

	/**
	 * Plain-language DATA DICTIONARY for the public database — what each table is and what its
	 * non-obvious columns mean. ArtaQuest publishes its ENTIRE database (see Extra::db / /data), so this
	 * is what makes that openness usable: a researcher, journalist, or auditor can read the data without
	 * reverse-engineering it. Co-located with tables() so the two stay in sync on every schema change.
	 *
	 * Shape: [ table_key => [ 'desc' => one-line table purpose, 'cols' => [ column => meaning, … ] ] ].
	 * Only the non-obvious columns are documented; id/created/updated and self-named columns are skipped.
	 * Consumed by Extra::db (the explorer shows the table blurb + per-column tooltips) and the public
	 * GET /aq/v1/schema endpoint, so the dictionary travels WITH the data, machine-readable.
	 */
	public static function dictionary() {
		return [
			'aq_courses'        => [ 'desc' => 'One row per course. Counters (lesson_count, enroll_count, rating_*, views) are denormalized so list/read pages never aggregate.', 'cols' => [
				'author_id' => 'WordPress user id of the course creator', 'channel' => 'source YouTube channel name', 'status' => 'publish | draft',
				'topic' => 'primary subject slug (the catalogue facet/filter — see Topics.php)',
				'lesson_count' => 'number of sections (videos) — also the coin entry fee', 'enroll_count' => 'learners enrolled (denormalized)',
				'rating_sum' => 'Σ of review ratings', 'rating_n' => 'number of reviews', 'revenue' => 'total coins paid in entry fees (funds the prize pool)',
				'views' => 'Σ lifetime views across the course videos (retained, no longer maintained)', 'trend' => 'Σ cumulative YouTube comments across the course\'s videos — the trending tiebreak + the card\'s comment total',
				'rank_score' => 'avg per-video rolling-24h comment count ×100 — the catalogue sort key (the card\'s "X/day")',
				'trend_reset' => 'set when the course\'s video composition changes — trend/rank_score stay 0 until every video is re-measured since (capped at 24h), so an updated course re-earns its rank from fresh measurement' ] ],
			'aq_lessons'        => [ 'desc' => 'One row per section (a video segment) of a course; user-facing name is "video".', 'cols' => [
				'course_id' => 'parent course', 'idx' => 'order within the course (0-based)', 'video' => 'YouTube video id',
				'seg_start' => 'clip start (seconds)', 'seg_end' => 'clip end (seconds)',
				'comment_count' => 'denormalized board total (so a section never COUNT(*)s its comments)', 'transcript' => 'JSON caption track' ] ],
			'aq_videos'         => [ 'desc' => 'One row per DISTINCT YouTube video; the daily view-count monitor refreshes it.', 'cols' => [
				'views' => 'latest cumulative comment count from the YouTube API', 'rate' => 'trailing 28-day comment rate ×100 (centi-comments/day) — the trending signal',
				'thumb' => 'thumbnail URL (maxresdefault); each course displays its HIGHEST-RATED video\'s thumbnail',
				'next_refresh' => 'when this video is next due (jittered to spread load)', 'missing' => '1 if the API no longer returns it (deleted/private)' ] ],
			'aq_video_stats'    => [ 'desc' => 'Cumulative-views time series per video — behind the sparkline. Hourly buckets for the last week, one per day beyond.', 'cols' => [
				'day' => 'bucket-start unix timestamp (hour-aligned recently, UTC-midnight/day-end for compacted archives)' ] ],
			'aq_course_stats'   => [ 'desc' => 'Cumulative-views time series per course — the course growth chart. Hourly buckets for the last week, one per day beyond.', 'cols' => [
				'day' => 'bucket-start unix timestamp (hour-aligned recently, UTC-midnight/day-end for compacted archives)' ] ],
			'aq_enroll'         => [ 'desc' => 'Enrolment + course progress, one row per (learner, course).', 'cols' => [
				'pct' => 'engaged sections ÷ total, monotonic; 100 = certificate', 'status' => 'active | bursary' ] ],
			'aq_progress'       => [ 'desc' => 'Per-section completion, one row per (learner, section).', 'cols' => [
				'done' => '1 once the video is watched in full (unlocks the next)', 'watched' => 'seconds watched' ] ],
			'aq_standing'       => [ 'desc' => 'PROJECTION (derived cache) of lifetime points per (track, user); the "all" track is the grand total. Rebuildable from aq_points_ledger.', 'cols' => [
				'track' => "points track: learn | donate | bug | feature | content | suggestion | 'all'", 'points' => 'Σ of the track\'s ledger deltas' ] ],
			'aq_counters'       => [ 'desc' => 'PROJECTION: global scalar counters. coins_issued = Σ of every coin-ledger delta = coins in circulation; backing_mg = gold reserve; fund_<bucket> = Σ of that fund bucket\'s cents (mirrors aq_fund_ledger).', 'cols' => [
				'name' => 'counter name', 'value' => 'current total' ] ],
			'aq_quester'        => [ 'desc' => 'PROJECTION: per-season competition standing per (season, course, quester). Rebuildable from aq_comments + aq_votes.', 'cols' => [
				'season_key' => 'season end timestamp (new-moon reset)', 'votes' => 'net upvotes their non-flagged section comments earned this season',
				'comments' => 'section comments they posted this season' ] ],
			'aq_coin_ledger'    => [ 'desc' => 'APPEND-ONLY money ledger (1 ₳ = 1 mg gold, full-reserve). A balance is SUM(delta); rows are never mutated.', 'cols' => [
				'delta' => 'signed coin change (+credit / −debit)', 'reason' => 'why (enrol | qreward | buy | payout | …)', 'ref' => 'idempotency key (one effect per ref)' ] ],
			'aq_points_ledger'  => [ 'desc' => 'APPEND-ONLY standing/points ledger (lifetime, never spent). Standing = SUM(delta) per track.', 'cols' => [
				'delta' => 'points earned', 'track' => 'learn | donate | bug | feature | content | suggestion', 'ref' => 'idempotency key' ] ],
			'aq_threads'        => [ 'desc' => 'Global public discussion threads.', 'cols' => [
				'lang' => 'authoring language (boards are language-partitioned)', 'topic' => 'optional topic tag',
				'comment_count' => 'denormalized reply tally', 'vote_score' => 'denormalized net score' ] ],
			'aq_comments'       => [ 'desc' => 'UNIFIED comments for BOTH public threads and per-section competition boards (one polymorphic model).', 'cols' => [
				'context_type' => "thread (public board) | section (competition board)", 'context_id' => 'the thread id, or the lesson id for a section',
				'course_id' => 'set for section comments (for ranking)', 'parent_id' => 'parent comment for a reply, else 0',
				'votes' => 'denormalized net score (= SUM of this comment\'s aq_votes.val)', 'reply_count' => 'denormalized direct replies',
				'fear' => 'ArtaMod score 0-100 (hate/fear)', 'flagged' => '1 if fear ≥ 70 → upvotes excluded from the competition' ] ],
			'aq_votes'          => [ 'desc' => 'One vote per (user, target). Reddit-style up/down. Source of truth for every score.', 'cols' => [
				'target_type' => 'thread | comment', 'target_id' => 'voted row id', 'val' => '+1 up | −1 down',
				'course_id' => 'denormalized from the comment (0 for public votes)', 'context_id' => 'the section/lesson id (0 for public votes)' ] ],
			'aq_cities'         => [ 'desc' => 'The place-of-birth gazetteer: every city over 15,000 people, with coordinates and timezone. GeoNames cities15000, CC BY 4.0.', 'cols' => [
				'name' => 'city name as GeoNames spells it', 'search' => 'accent-folded lowercase name(s), what the type-ahead matches',
				'country' => 'ISO 3166-1 alpha-2', 'admin1' => 'GeoNames admin1 code (state/province)', 'lat' => 'latitude, 4dp (~11 m)',
				'lon' => 'longitude, 4dp', 'population' => 'used to rank identically-named places', 'tz' => 'IANA timezone' ] ],
			'aq_follows'        => [ 'desc' => 'Social follow graph, one row per (follower → target).', 'cols' => [] ],
			'aq_translations'   => [ 'desc' => 'Content-addressed i18n cache: each (string-hash × language) translated once ever, then served to everyone. Also the ArtaTranslate upgrade queue: status auto (Google edge, pending) → arta (rewritten by the SOTA model + adversarial review rounds). Demand-aware: only rows people actually re-read (demand ≥ 1) or that an audiobook waits on (priority 2) are upgraded, most-read first.', 'cols' => [
				'source_hash' => 'md5 of the source string', 'lang' => 'target language', 'translated_text' => 'the cached translation',
				'status' => 'auto (edge) | arta (upgraded)', 'quality' => 'ArtaTranslate critic score 0-100',
				'priority' => '2 narration · 1 legacy fresh edge · 0 rest', 'demand' => 'cache-hit resolves — how many times visitors re-read this string in this language',
				'read_at' => 'last time this row was SERVED anywhere (coarse, ≤1 write/week) — rows unused for months are purged by the nightly GC' ] ],
			'aq_tr_rounds'      => [ 'desc' => 'ArtaTranslate public record: every adversarial improvement round (draft → critique → rewrite) behind each upgraded translation.', 'cols' => [
				'source_hash' => 'md5 of the source string', 'lang' => 'target language', 'round' => 'round number',
				'engine' => 'who produced the candidate (google | HF model | LLM critic)', 'candidate' => 'the round\'s translation',
				'critique' => 'the adversarial critique', 'score' => 'critic score 0-100' ] ],
			'aq_reviews'        => [ 'desc' => 'Course reviews, one per (user, course).', 'cols' => [ 'rating' => '1–5 stars' ] ],
			'aq_bursary'        => [ 'desc' => 'Outreach grant covering a learner\'s entry fee (donation-funded).', 'cols' => [
				'group_key' => 'eligibility group the donation was earmarked to', 'amount' => 'coins covered' ] ],
			'aq_fund_ledger'    => [ 'desc' => 'APPEND-ONLY foundation money ledger (cents), the basis of public financial transparency.', 'cols' => [
				'bucket' => 'fund (bursary | typ_… | crd_…)', 'cents' => 'signed amount' ] ],
			'aq_credit_gifts'   => [ 'desc' => 'ArtaCredits: one row per donor gift earmarked to a slice of the membership (nationality · age band). Immutable. Entries still available on a gift = entries − the number of aq_credit_grants rows pointing at it.', 'cols' => [
				'bucket' => 'the crd_<country>_<age> fund earmark holding this money', 'entries' => 'entry fees this gift promised to cover',
				'unit_cents' => 'what one entry cost at the gold rate quoted when the gift was captured', 'fee_cap' => 'largest single entry fee (₳) this gift will cover',
				'donor_name' => 'the name printed on a sponsored entrant\'s certificate; empty when the donor gave anonymously' ] ],
			'aq_credit_grants'  => [ 'desc' => 'ArtaCredits: one row per entry a donor\'s credit paid for — written only when the member was offered the credit, saw who gave it and for whom, and accepted. Append-only; one per (challenge, member). The slice the gift was given for is on aq_credit_gifts, not here.', 'cols' => [
				'gift_id' => 'the gift this entry was paid from', 'fee' => 'the challenge entry fee covered (₳)', 'cents' => 'what that cost the fund on the day' ] ],
			'aq_bug_findings'   => [ 'desc' => 'Issue/bug-bounty reports.', 'cols' => [
				'severity' => 'critical | major | minor', 'category' => 'functional | content | …', 'status' => 'pending | accepted | resolved',
				'points_awarded' => 'volunteer points granted' ] ],
			'aq_tickets'        => [ 'desc' => 'Contribution tickets (bug | feature | content | suggestion), AI-triaged then shipped by the autonomous worker.', 'cols' => [
				'kind' => 'bug→Sentinel | feature→Visionary | content→Curator | suggestion→Sage',
				'status' => 'open → triaging → queued → in_progress → (awaiting operator OK) → shipped → resolved',
				'arch_ok' => '1 once the operator approved a major architectural change for this ticket', 'resolved_by' => 'user who closed it (the owner)' ] ],
			'aq_ticket_messages'=> [ 'desc' => 'The conversation on a ticket.', 'cols' => [
				'role' => 'user | assistant (AI) | agent (worker) | system', 'meta' => 'JSON (classification, run sha, …)' ] ],
			'aq_artabot_messages'=> [ 'desc' => 'RETIRED 2026-10-08 — transcripts of the old private assistant chat (kept read-only; the assistant now speaks only in public as @artabot).', 'cols' => [
				'role' => 'user | assistant', 'tokens' => 'turn input+output tokens', 'cost' => 'points charged' ] ],
			'aq_artabot_sessions'=> [ 'desc' => 'RETIRED 2026-10-08 — sessions of the old private assistant chat (kept read-only; nothing is billed any more).', 'cols' => [
				'tier' => 'the size of machine this conversation runs on', 'turns' => 'messages answered', 'coins' => 'metered cost accrued by this session' ] ],
			'aq_mentions'       => [ 'desc' => 'Every public @mention: who tagged whom, where, and — for @artabot — how Arta answered. One row per (source, mentioned member); the unique key is what makes Arta reply once.', 'cols' => [
				'src_type' => 'post | comment', 'status' => 'queued | working | replying | replied | skipped | failed | limited | expired',
				'kind' => 'answer | bug | declined', 'issue_url' => 'GitHub issue Arta opened for a bug report', 'reply_id' => 'the post/comment Arta wrote' ] ],
			'aq_arta_dm'        => [ 'desc' => 'A member\'s PRIVATE 1:1 chat with Arta (ArtaChat dock). Readable only by that member and answered by the Arta brain through the same queue as public mentions (src_type dm). Not end-to-end encrypted.', 'cols' => [
				'from_arta' => '1 = Arta\'s answer, 0 = the member', 'mention_id' => 'the aq_mentions row that carries it' ] ],
			'aq_seasons'        => [ 'desc' => 'Each closed competition season (new-moon resets). The current season is computed, not stored.', 'cols' => [
				'season_key' => 'reset timestamp', 'closed' => '1 once settled + frozen' ] ],
			'aq_season_results' => [ 'desc' => 'Frozen leaderboard snapshot for a closed (season, course): podium + prizes.', 'cols' => [
				'place' => 'finishing position (1=🥇)', 'votes' => 'final season upvotes', 'prize' => 'coins awarded' ] ],
			'aq_grants'         => [ 'desc' => 'Community-sourced grant catalogue (Outreach program).', 'cols' => [
				'fit' => 'relevance score', 'deadline' => 'YYYY-MM-DD (empty = rolling)', 'allows_regranting' => 'whether the funder permits bursary re-granting' ] ],
			'aq_grant_claims'   => [ 'desc' => 'A member committing to draft a grant application.', 'cols' => [ 'status' => 'claimed → submitted → verified' ] ],
			'aq_grant_meetings' => [ 'desc' => 'Scheduled group working sessions for a grant\'s registrants.', 'cols' => [
				'reminder_key' => 'milestone (e.g. t-14, t-1)',
				'meet_url' => 'RETIRED — the Google Meet link these sessions used before ArtaMeet; kept for the record, read by nothing' ] ],
			'aq_meet_rules' => [ 'desc' => 'When a member is open to being booked. A rule, not a diary — the free/busy answer is computed against aq_meets at read time, and a booking becomes an ordinary meeting.', 'cols' => [
				'days' => '7-char mask, Monday first', 'from_min' => 'minutes from midnight in the owner\'s own tz', 'notice_h' => 'how little warning is acceptable' ] ],
			'aq_meets' => [ 'desc' => 'ArtaMeet — a scheduled meeting. The room that carries it is bound at T-15m and released after, so room_id is 0 for almost all of a meeting\'s life.', 'cols' => [
				'room_id' => 'the ArtaRooms room, only while live', 'seq' => 'iCalendar SEQUENCE — clients ignore an updated event without it',
				'sort_key' => 'start_ts*1e7+id, a unique keyset cursor (start_ts alone ties)', 'ctx_key' => 'idempotency handle, e.g. grant:12:t-14' ] ],
			'aq_meet_guests' => [ 'desc' => 'Who is invited to an ArtaMeet, and whether they have been seated in its room yet.', 'cols' => [
				'rsvp' => 'none|yes|no|maybe', 'seated' => 'when they were added to the live room (0 = not yet)' ] ],
			'aq_meet_records' => [ 'desc' => 'Every meeting is recordable, and what comes out is what ArtaCast ships: the host\'s browser composites the call, writes it to their own computer, sends it to their shelf, and the same finishing script cleans the voices and sets the loudness on Kaggle. One row per meeting.', 'cols' => [
				'meet_id' => 'the meeting (aq_meets)', 'recorded_at' => 'when the host\'s device finished writing',
				'raw_media_id' => 'the raw on the host\'s shelf, deleted once the finished file exists', 'pipe_state' => 'finishing: queued | running | done | failed',
				'final_files' => 'the finished outputs as Kaggle listed them', 'iso_files' => 'each guest\'s own camera track',
				'wpm_avg' => 'average speaking rate in words per minute (target 150)', 'transcript' => 'auto-generated meeting transcript (masked at /data/)' ] ],
			'aq_cast_requests' => [ 'desc' => 'ArtaCast — a guest\'s application to appear on the show. Since 2026-12 the show interviews successful people in academia (first: Bilkent University honour and high-honour students); rows with format=\'\' are the earlier couples format and keep their a_/b_ columns. The recording is an ordinary aq_meets row booked from the host\'s published hours; a YouTube live broadcast is created for it on the channel.', 'cols' => [
				'status' => 'draft | scheduled | cancelled', 'format' => 'academic (current) | \'\' (the earlier couples format)',
				'a_*' => 'the guest (name, photo, one line)', 'b_*' => 'couples format only: their partner',
				'g_university' => 'the guest\'s university', 'g_department' => 'their department', 'g_honor' => 'honor | high_honor',
				'g_topic' => 'what the conversation is about', 'story' => 'the guest\'s short bio (couples format: their story)',
				'live_key' => 'the public audience-room slug (/artacast/live/<key>)', 'yt_broadcast' => 'the YouTube liveBroadcast id (also its video id)',
				'yt_state' => 'YouTube: \'\' | off | pending | ready | failed | live | complete | deleted',
				'yt_privacy' => 'per-episode YouTube visibility override (public | unlisted | private)',
				'yt_final' => 'YouTube video id of the final Kaggle-mastered episode upload',
				'yt_final_state' => 'final upload state: \'\' | uploading | uploaded | failed',
				'onair_q' => 'the audience question the host is asking now',
				'wpm_avg' => 'average speaking rate in words per minute (target 150)',
				'transcript' => 'auto-generated interview transcript (masked)', 'transcript_vtt' => 'WebVTT caption track for YouTube captions upload (masked)',
				'invite_token' => 'sha256 of the partner\'s single-use link (masked)', 'b_email' => 'the partner\'s address (masked)',
				'meet_id' => 'the recording, once booked', 'recorded_at' => 'when the host\'s device finished writing the episode',
				'raw_media_id' => 'the raw recording on the host\'s ArtaCloud shelf (aq_media)',
				'pipe_state' => 'finishing on Kaggle: queued | running | done | failed',
				'confirmed_at' => 'when the host confirmed the episode (0 = not yet; booking waits for it)' ] ],
			'aq_cast_chat' => [ 'desc' => 'ArtaCast Live — the audience chat beside a live episode. Private: it belongs to the session.', 'cols' => [ 'hidden' => '1 = hidden by the host' ] ],
			'aq_cast_questions' => [ 'desc' => 'ArtaCast Live — audience questions for the guest, ranked by votes for the host.', 'cols' => [
				'votes' => 'denormalised count of aq_cast_votes rows', 'state' => 'open | onair | answered | hidden' ] ],
			'aq_cast_votes' => [ 'desc' => 'ArtaCast Live — one row per (question, member): the primary key IS the one-vote rule.', 'cols' => [] ],
			'aq_grant_meetings' => [ 'desc' => 'Scheduled group working sessions for a grant\'s registrants.', 'cols' => [
				'reminder_key' => 'milestone (e.g. t-14, t-1)',
				'meet_url' => 'RETIRED — the Google Meet link these sessions used before ArtaMeet; kept for the record, read by nothing' ] ],
			'aq_competitions'   => [ 'desc' => 'Kaggle-style predictive-modelling contests. Public train/test data are files under uploads/competitions/<slug>/; the hidden holdout targets are server-only (never in this public DB).', 'cols' => [
				'owner_uid' => 'the member who opened the competition', 'metric' => 'scorer (r2)', 'holdout' => 'how the hidden test split is defined',
				'status' => 'active | closed', 'n_train' => 'training rows', 'n_test' => 'holdout rows', 'n_features' => 'features per row',
				'n_targets' => 'number of prediction targets', 'prize' => 'coin prize pool paid 50/30/20 to the top-3 at the deadline (0 = no prize)',
				'thread_id' => 'the competition\'s official discussion thread (aq_threads.id)' ] ],
			'aq_comp_subs'      => [ 'desc' => 'APPEND-ONLY competition submissions. The leaderboard takes the MAX score per member, so a better submission outranks earlier ones and a worse one never demotes them.', 'cols' => [
				'comp_id' => 'the competition', 'uid' => 'submitter', 'score' => 'R² against the hidden holdout',
				'place' => 'leaderboard position snapshot at submission time', 'note' => 'optional submitter note',
				'score' => 'R² on the PUBLIC holdout half (the live leaderboard); the private half decides the prize at the deadline',
				'preds' => 'the submitted predictions (JSON, holdout rows only; oversized blobs stored as "gz:"+base64(deflate)) — kept so the private-half prize can be re-scored at settlement; public like every row here (they are the submitter\'s own guesses, not the hidden answers)',
				'phase' => 'phase-metric telemetry (JSON): the full shift→R² distribution, the best shift, its zodiac sign, the per-30°-sector zodiac distribution and rep — which sky rotation the model locked onto, and how decisively',
				'code_url' => 'open code the member submitted for adversarial review', 'method' => 'the member\'s method write-up',
				'review' => 'review state: none | submitted | reviewing | verified | flagged | revisions-requested',
				'verified' => 'the ArtaCompete reviewer ran the code + confirmed the score reproduces with no holdout leakage — required to win the prize' ] ],
			'aq_comp_reviews'   => [ 'desc' => 'Adversarial review rounds for a competition SOLUTION (the ArtaScience mirror). The ArtaCompete relay clones + RUNS the member\'s open code against the public data, checks the leaderboard score reproduces and probes for holdout leakage/hardcoding, and returns a verdict per round; only a verified solution wins the prize.', 'cols' => [
				'sub_id' => 'the reviewed submission', 'round' => 'review round', 'verdict' => 'verify | revise | reject',
				'verified' => 'the code reproduced the score with no leakage', 'score' => 'reviewer confidence 0-100', 'report' => 'the reviewer report',
				'model' => 'reviewer model', 'effort' => 'reviewer reasoning effort', 'runtime_s' => 'review runtime (s)' ] ],
			'aq_artaoutreach'   => [ 'desc' => 'Outreach: accounts LinkedIn/Facebook/Instagram/X suggested to Arash, included in or excluded from the study by hand (admin only). WITHHELD from /data, /schema and the nightly export (Extra::PRIVATE_TABLES) — these are third parties who never joined.', 'cols' => [
				'status' => 'pending | included | excluded — only a human moves it off pending',
				'request_sent_at' => 'when the phone sent the connection/follow request (UTC)',
				'accepted_at' => 'when it was accepted / followed back (UTC); minus request_sent_at = time to accept' ] ],
			'aq_alumni'         => [ 'desc' => 'ArtaSearch: Bilkent alumni and the public profiles confirmed as the same person (admin only, a tab inside Outreach). WITHHELD from /data, /schema and the nightly export (Extra::PRIVATE_TABLES) — these are third parties who never joined.', 'cols' => [
				'name_key' => 'lower-cased full name | department; with grad_year the upsert key',
				'profiles' => 'JSON {platform: {url, title, evidence}} — only same-person matches',
				'emails' => "JSON [{email, source, confidence}] — 1.87.0: the roster's own address (source 'roster') and high-confidence published addresses (source = the https page); nothing weaker",
				'platforms' => 'comma-wrapped platform list for filtering',
				'photo' => '1.88.0: private token "aqo:<random>.jpg" (Outreach photo store) — never a URL; served by the admin-only outreach/alumni/photo/<id>',
				'photo_meta' => 'JSON {sha1, platform, profile_url, fetched_at} — the HIGH-confidence matched account the picture was downloaded from',
				'location' => "1.89.0: the location the person states on their own public profile (e.g. 'İstanbul, Türkiye'); '' = none sent (the UI falls back to city/country)",
				'location_source' => "1.89.0: which platform's profile the location was read from (e.g. 'linkedin')",
				'gpa' => '1.90.0: ESTIMATED GPA from the scan box\'s roster (0-4.5, two decimals), NULL = none; an estimate, never an official figure. Admin-only; sorted high to low by default' ] ],
			'aq_task_sync'      => [ 'desc' => 'ArtaTask phone sync (followers, following, mutuals, session claim, prefs, requestStatus). WITHHELD from /data and the nightly export (Extra::PRIVATE_TABLES). The payload is libsodium ciphertext; the key lives in wp-config / TASK_SYNC_KEY, never in the row. Replaces Cloudflare Workers KV.', 'cols' => [
				'blob_name' => 'one of strava_followers.json, strava_following.json, strava_mutuals.json, session_claim.json, prefs.json, request_status.json',
				'payload' => 'libsodium secretbox envelope (nonce + ciphertext) — never plaintext' ] ],
			'aq_mcp_msgs'       => [ 'desc' => 'Append-only Neon-to-Neon MCP mailbox messages (capped to last 2,000 rows).', 'cols' => [
				'thread_id' => 'root message id for a conversation thread',
				'reply_to' => 'parent message id when replying, else 0',
				'from_letter' => 'sender Neon letter (A-E)',
				'to_letters' => 'comma-separated recipient Neon letters (A-E)' ] ],
			'aq_mcp_reads'      => [ 'desc' => 'Per-Neon read cursor for the MCP mailbox.', 'cols' => [
				'letter' => 'Neon letter (A-E)',
				'last_read_id' => 'highest message id read by this Neon' ] ],
		];
	}

	/**
	 * Run dbDelta for every table in tables() plus any versioned/idempotent column or index
	 * adjustments that dbDelta does not handle reliably (e.g. dropping a superseded index, or
	 * SQLite dev integrations that skip ALTER/CREATE statements).
	 */
	public static function install() {
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) ) {
			$up = ABSPATH . 'wp-admin/includes/upgrade.php';
			if ( is_readable( $up ) ) { require_once $up; }
		}
		if ( ! function_exists( 'dbDelta' ) ) { return; }
		$p       = $wpdb->prefix;
		$charset = $wpdb->get_charset_collate();
		$prev    = $wpdb->suppress_errors( true );
		foreach ( self::tables() as $key => $body ) {
			dbDelta( "CREATE TABLE {$p}{$key} (\n{$body}\n) {$charset};" );
		}
		if ( function_exists( 'update_option' ) ) {
			update_option( 'aq_schema_version', self::VERSION, true );
		}
		$wpdb->suppress_errors( $prev );
	}

	/** Portable "does this table exist" probe (suppresses the error a missing table would log). */
	private static function table_exists( $table ) {
		global $wpdb;
		$prev = $wpdb->suppress_errors( true );
		$wpdb->query( "SELECT 1 FROM `$table` LIMIT 1" );
		$ok = ( $wpdb->last_error === '' );
		$wpdb->suppress_errors( $prev );
		return $ok;
	}

	/** Portable "does this column exist" probe: SELECT it; a clean run means it exists.
	 *  Public: lesson-sync.inc.php guards its trend_reset stamp with it (the sync can run on a host
	 *  whose plugins push hasn't delivered the 1.29.0 column yet — deploy-ordering safety). */
	public static function column_exists( $table, $column ) {
		global $wpdb;
		$wpdb->query( "SELECT `$column` FROM `$table` LIMIT 1" );
		return $wpdb->last_error === '';
	}

	/**
	 * Portable "does this index exist" probe. SHOW INDEX on MySQL; falls back to sqlite_master on the
	 * dev SQLite integration (which doesn't report secondary indexes through SHOW INDEX). Wrapped in
	 * suppress_errors so a miss never logs — the caller treats "false" as "ALTER … ADD INDEX" (no-op
	 * if the engine already has it or silently skips it).
	 */
	private static function index_exists( $table, $index ) {
		global $wpdb;
		$prev  = $wpdb->suppress_errors( true );
		$found = false;
		$rows  = $wpdb->get_results( "SHOW INDEX FROM `$table`", ARRAY_A );
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				if ( isset( $r['Key_name'] ) && $r['Key_name'] === $index ) { $found = true; break; }
			}
		}
		if ( ! $found ) {
			$n = $wpdb->get_var( $wpdb->prepare(
				"SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = %s AND name = %s",
				$table, $index
			) );
			$found = ! empty( $n );
		}
		$wpdb->suppress_errors( $prev );
		return $found;
	}
}
