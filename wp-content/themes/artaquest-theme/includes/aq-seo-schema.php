<?php
/**
 * Site-wide + per-page schema.org JSON-LD — classical-SEO + LLM-crawler friendly.
 * Emits a single @graph in <head>: Organization + WebSite always; then the Notebook Feed
 * surfaces (CollectionPage on /works/ + the eleven kind hubs; the per-kind typed node for one
 * published notebook at /nb/<id>/), Person/ProfilePage (/u/<slug>/), AboutPage and FAQPage.
 * The PUBLIC thread DiscussionForumPosting (/discussions/?thread=) is emitted by aq_app_head_meta()
 * in aq-app.php using the aq_seo_forum_author() / aq_seo_forum_comment() / aq_seo_forum_replies()
 * helpers below.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The active locale as BCP-47, for `inLanguage`.
 *
 * Every node below hardcoded 'en'. On /fa/ and /ar/ that made the structured data contradict the
 * markup — <html lang="fa" dir="rtl"> and a Persian hreflang, against a graph asserting the resource
 * is English. Where the two disagree Google trusts inLanguage, so ~133 locales' worth of pages were
 * classified as English duplicates of one another.
 *
 * Same lowercase-language / uppercase-region normalisation aq_app_hreflang_links() already applies,
 * so the two never drift (zh-tw -> zh-TW).
 */
function aq_seo_bcp47() {
	$code = class_exists( '\\AQ\\I18n' ) ? \AQ\I18n::current() : 'en';
	if ( ! $code ) {
		return 'en';
	}
	return strpos( $code, '-' ) !== false
		? preg_replace_callback( '/-([a-z]+)$/', function ( $r ) { return '-' . strtoupper( $r[1] ); }, $code )
		: $code;
}

/**
 * Drop a leading /{locale}/ that AQ\I18n::filter_home_url puts back on a localised request.
 *
 * Profile pages have one original: the unprefixed English URL. Locale copies (/af/u/{slug}/)
 * must not be their own canonical. Other routes are left alone — pass only a profile URL.
 * No-op when the path has no registered locale prefix (the English page itself).
 */
function aq_unprefixed_url( $url ) {
	$url = (string) $url;
	if ( ! class_exists( '\\AQ\\I18n' ) ) {
		return $url;
	}
	$p = wp_parse_url( $url );
	if ( ! $p || empty( $p['host'] ) || empty( $p['path'] ) ) {
		return $url;
	}
	if ( ! preg_match( '#^/([a-z]{2,3}(?:-[a-z]{2,4})?)(/.*)$#i', $p['path'], $m ) ) {
		return $url;
	}
	if ( 'en' === strtolower( $m[1] ) || ! \AQ\I18n::is_locale( $m[1] ) ) {
		return $url;
	}
	$origin = ( isset( $p['scheme'] ) ? $p['scheme'] : 'https' ) . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
	$query  = isset( $p['query'] ) ? '?' . $p['query'] : '';
	$frag   = isset( $p['fragment'] ) ? '#' . $p['fragment'] : '';
	return $origin . $m[2] . $query . $frag;
}

/**
 * THE official ArtaQuest accounts — one PHP source of truth, keyed by platform.
 *
 * WHY THIS EXISTS: the list used to be copy-pasted into the Organization node's `sameAs` AND into
 * templates/footer/index.php, each with its OWN get_option() default. Because the aq_social_*
 * options are unset in production, the two fell back to different literals and drifted apart —
 * the footer kept serving `x.com/artaquestorg`, which 404s, on the /?s= search route long after
 * the handle moved to `arta_quest`. (A comment in this file even claimed that template no longer
 * existed; it does.) Two PHP copies could always have shared a constant, so now they do.
 *
 * A dead entry is worse than a missing one: Google FOLLOWS these, and an unresolvable profile
 * weakens the entity rather than describing it. Verify a URL resolves before adding it.
 *
 * ⚠️ STILL MIRRORED in artaquest-web/src/lib/brand-links.ts (SOCIALS) — the visible SPA footer.
 * That one is React and cannot share this constant, so it remains a hand-kept copy: change a
 * handle here and you MUST change it there too. Cleanly separated from the founder's personal
 * accounts (`aq_founder_same_as()`).
 *
 * @return array<string,string> platform key => profile URL (empty entries filtered out).
 */
/** The founder's account — the one member the sitewide #founder Person node describes. */
function aq_is_founder( $u ) {
	return ( $u instanceof WP_User ) && 'artafather' === (string) $u->user_nicename;
}

/**
 * The Organization's `sameAs` URLs: GitHub org plus the official ArtaQuest content pages from
 * aq_social_profiles(). Cleanly separated from the founder's personal accounts (aq_founder_same_as).
 *
 * @return string[]
 */
function aq_org_same_as() {
	return array_values( array_unique( array_merge(
		array( 'https://github.com/ArtaQuest' ),
		array_values( aq_social_profiles() )
	) ) );
}

/**
 * The founder's own profiles elsewhere (ArtaCEO social accounts plus verified GitHub/Scholar/Kaggle
 * from his /u/artafather/ profile when present). Cleanly separated from Organization.sameAs so the
 * knowledge graph never conflates the Foundation with its founder.
 *
 * @return string[]
 */
function aq_founder_same_as() {
	$canonical = array(
		'instagram'  => 'https://www.instagram.com/artaceo/',
		'x'          => 'https://x.com/ArtaCEO',
		'bluesky'    => 'https://bsky.app/profile/arta-ceo.bsky.social',
		'tiktok'     => 'https://www.tiktok.com/@artaceo',
		'soundcloud' => 'https://soundcloud.com/artaceo',
		'linkedin'   => 'https://www.linkedin.com/in/artafather/',
	);
	$out = array_values( $canonical );
	if ( class_exists( '\\AQ\\Auth' ) && method_exists( '\\AQ\\Auth', 'links' ) && function_exists( 'get_user_by' ) ) {
		$u = get_user_by( 'slug', 'artafather' );
		if ( $u ) {
			// Append verified research/code accounts (GitHub, Scholar, Kaggle) without re-introducing
			// old personal social handles or any official ArtaQuest Organization URL.
			$verified = array( 'github', 'scholar', 'kaggle' );
			$links    = (array) \AQ\Auth::links( (int) $u->ID );
			foreach ( $verified as $k ) {
				if ( ! empty( $links[ $k ] ) ) {
					$out[] = (string) $links[ $k ];
				}
			}
		}
	}
	$org_lower = array_map( 'strtolower', aq_org_same_as() );
	$seen      = array();
	$clean     = array();
	foreach ( $out as $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			continue;
		}
		$low = strtolower( $url );
		if ( in_array( $low, $org_lower, true ) || isset( $seen[ $low ] ) ) {
			continue;
		}
		$seen[ $low ] = true;
		$clean[]      = $url;
	}
	return $clean;
}

/**
 * The invisible facts about the founder that belong on his ONE Person entity, wherever that entity
 * is described (the sitewide #founder node, his profile's ProfilePage). One function so the nodes
 * that share the @id can never disagree. Everything here is already public on his profile or the
 * About page — nothing is invented: his handles (alternateName), his university (his profile bio
 * reads "Bilkent EE'19"), and the fields his About page is about (knowsAbout). The portrait is the
 * picture his profile shows, never a Gravatar.
 *
 * @return array property => value, ready to merge into a Person node.
 */
function aq_founder_facts() {
	static $facts = null;
	if ( null !== $facts ) { return $facts; }
	$facts = array(
		'alumniOf'  => array(
			'@type'  => 'CollegeOrUniversity',
			'name'   => 'Bilkent University',
			'sameAs' => 'https://en.wikipedia.org/wiki/Bilkent_University',
		),
		'knowsAbout' => array( 'Artificial intelligence', 'Machine learning', 'Reproducible research', 'Science education' ),
	);
	$u = get_user_by( 'slug', 'artafather' );
	if ( $u ) {
		$alts = array();
		foreach ( array( (string) $u->display_name, (string) $u->user_nicename ) as $a ) {
			$a = trim( $a );
			if ( '' !== $a && 'Arash Ashrafnejad' !== $a && ! in_array( $a, $alts, true ) ) { $alts[] = $a; }
		}
		if ( $alts ) { $facts['alternateName'] = $alts; }
		if ( class_exists( '\\AQ\\Verify' ) ) {
			$img = \AQ\Verify::avatar_url( (int) $u->ID, 512 );
			if ( $img ) { $facts['image'] = $img; }
		}
	}
	return $facts;
}

function aq_social_profiles() {
	// Official ArtaQuest company accounts (#360, #431) — matches artaquest-web/src/lib/brand-links.ts (SOCIALS),
	// served by both the WordPress fallback footer (templates/footer/index.php) and Organization.sameAs.
	return array_filter( array(
		'x'          => get_option( 'aq_social_x', 'https://x.com/ArtaQuestMedia' ),
		'instagram'  => get_option( 'aq_social_instagram', 'https://www.instagram.com/artaquest/' ),
		'linkedin'   => get_option( 'aq_social_linkedin', 'https://www.linkedin.com/company/artaquest' ),
		'bluesky'    => get_option( 'aq_social_bluesky', 'https://bsky.app/profile/artaquest.com' ),
		'youtube'    => get_option( 'aq_social_youtube', 'https://www.youtube.com/@ArtaQuestOfficial' ),
		'facebook'   => get_option( 'aq_social_facebook', 'https://www.facebook.com/profile.php?id=61594732287692' ),
		'soundcloud' => get_option( 'aq_social_soundcloud', 'https://soundcloud.com/artaquest' ),
		'github'     => get_option( 'aq_social_github', 'https://github.com/ArtaQuest' ),
	) );
}

/**
 * A schema.org author node (Person) for a forum post or reply that ALWAYS carries a `url`. Google's
 * DiscussionForumPosting reports "Missing field 'url' in 'author'" when it is absent, so a real member
 * links to their public profile (/u/<nicename>/) and a profile-less / since-deleted author falls back to
 * the site root — the field is then never missing. Shared by the section board (aq-seo-schema) and the
 * public thread (aq-app) emitters so the two stay identical.
 *
 * @param string $display_name member display name (may be empty).
 * @param string $nicename     user_nicename, or '' when there is no public profile.
 * @return array Person node with name + url.
 */
function aq_seo_forum_author( $display_name, $nicename ) {
	$nice = sanitize_title( (string) $nicename );
	$name = trim( (string) $display_name );
	// Issue #345: forum authors use the untranslated LTR/RTL profile name for the active language.
	if ( '' !== $nice && function_exists( 'aq_profile_name' ) && function_exists( 'get_user_by' ) ) {
		$fu = get_user_by( 'slug', $nice );
		if ( $fu ) {
			$fn = trim( (string) aq_profile_name( $fu ) );
			if ( '' !== $fn ) { $name = $fn; }
		}
	}
	return array(
		'@type' => 'Person',
		'name'  => '' !== $name ? $name : 'Quester',
		'url'   => '' !== $nice ? home_url( '/u/' . $nice . '/' ) : home_url( '/' ),
	);
}

/**
 * A schema.org Comment node for a forum reply, or null when it has no usable text. Google holds every
 * Comment to the same bar as the posting — one of text/image/video PLUS an author — so a reply that is
 * empty after tag-stripping is SKIPPED rather than emitted text-less (an empty `text` itself trips the
 * critical "neither text, image, nor video" error). The author always carries a url (aq_seo_forum_author).
 *
 * A top-level comment's own replies are nested under the `comment` property: Google's
 * DiscussionForumPosting RECOMMENDS a comment carry its replies there, and Search Console warns
 * "missing field 'comment' (in 'comment')" when a comment that has replies omits them. The board threads
 * exactly ONE level deep (aq_comments.parent_id; see Schema), so a reply never has replies of its own —
 * these nested nodes are leaves and the helper never recurses past the single pass below.
 *
 * @param object $r       row with body, votes, created, display_name, user_nicename, and optional reply_count.
 * @param array  $replies optional reply rows (same shape as $r) to nest under this comment as `comment`.
 * @return array|null Comment node, or null when there is no text to show.
 */
function aq_seo_forum_comment( $r, $replies = array() ) {
	$text = aq_display_mentions( trim( wp_strip_all_tags( isset( $r->body ) ? (string) $r->body : '' ) ) );
	if ( '' === $text ) {
		return null;
	}
	$node = array(
		'@type'       => 'Comment',
		'text'        => $text,
		'author'      => aq_seo_forum_author( isset( $r->display_name ) ? $r->display_name : '', isset( $r->user_nicename ) ? $r->user_nicename : '' ),
		'upvoteCount' => isset( $r->votes ) ? (int) $r->votes : 0,
	);
	if ( isset( $r->reply_count ) ) {
		$node['commentCount'] = (int) $r->reply_count;
	}
	// datePublished is REQUIRED on a Comment (Google holds a Comment to the same bar as the posting:
	// author + datePublished + one-of text/image/video). Always emit it — the real timestamp when known,
	// else the current time as a safe non-null fallback (every real row carries a created timestamp).
	$node['datePublished'] = gmdate( 'c', ! empty( $r->created ) ? (int) $r->created : time() );
	// Nested replies → schema.org `comment` (the field Search Console reported missing inside each
	// Comment). Each reply reuses this same builder (so it too carries author+url+datePublished+text and
	// any text-less one is dropped); replies are one level deep, so we pass no further replies down.
	if ( $replies ) {
		$children = array();
		foreach ( (array) $replies as $rep ) {
			$child = aq_seo_forum_comment( $rep );
			if ( $child ) {
				$children[] = $child;
			}
		}
		if ( $children ) {
			$node['comment'] = $children;
		}
	}
	return $node;
}

/**
 * Fetch the non-flagged direct replies for a set of top-level comment ids, grouped by parent id, so a
 * forum emitter can nest them under each Comment as schema.org `comment` (see aq_seo_forum_comment). One
 * batched query — NOT a per-comment N+1 — keyed on the indexed `parent` column; hate/fear (flagged)
 * replies are excluded to match how the competition and the top-level lists drop them. The total is
 * bounded (the boards thread one level, and top-level lists are already capped upstream).
 *
 * @param array $parent_ids top-level comment ids (only those with reply_count > 0 are worth passing).
 * @return array map of parent_id (int) → array of reply rows; empty when there are no ids/replies.
 */
function aq_seo_forum_replies( $parent_ids ) {
	$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $parent_ids ) ) ) );
	if ( ! $ids ) {
		return array();
	}
	global $wpdb;
	$place = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	$rows  = $wpdb->get_results( $wpdb->prepare(
		"SELECT c.parent_id, c.body, c.votes, c.created, u.display_name, u.user_nicename
		   FROM {$wpdb->prefix}aq_comments c
		   LEFT JOIN {$wpdb->prefix}users u ON u.ID = c.author_id
		  WHERE c.parent_id IN ($place) AND c.flagged = 0
		  ORDER BY c.parent_id ASC, c.id ASC
		  LIMIT 200",
		$ids
	) );
	$by_parent = array();
	foreach ( (array) $rows as $row ) {
		$by_parent[ (int) $row->parent_id ][] = $row;
	}
	return $by_parent;
}

/**
 * The Person node for a work's `author`: the KAGGLE author when the submitter is someone else.
 *
 * Any member may submit any PUBLIC Kaggle kernel (operator 2026-07-28), so the ArtaQuest member on
 * a row is its SUBMITTER. Naming them as `author` in structured data would tell Google —
 * permanently, and at scale — that they wrote work they did not. kg_facts carries what Kaggle
 * itself reports and kg_owner is the handle; falling back to the submitter is right only when
 * there is no Kaggle identity at all (a pre-reset row).
 */
function aq_seo_work_author( $n, $author, $url ) {
	$facts = isset( $n->kg_facts ) ? json_decode( (string) $n->kg_facts, true ) : null;
	$kg    = is_array( $facts ) ? trim( (string) ( $facts['author'] ?? '' ) ) : '';
	$owner = isset( $n->kg_owner ) ? trim( (string) $n->kg_owner ) : '';
	if ( '' === $kg && '' !== $owner ) { $kg = $owner; }
	// A work whose Kaggle author IS the founder (his Kaggle handle is one of the verified accounts on
	// his own profile) names the one founder entity — same @id, name and profile URL as everywhere
	// else — so the byline on every one of his works points at /u/artafather/. Only on an exact
	// handle match: a submitter is never promoted to author (see above).
	if ( '' !== $owner && function_exists( 'aq_founder_same_as' ) ) {
		foreach ( aq_founder_same_as() as $link ) {
			if ( 0 === strcasecmp( rtrim( (string) $link, '/' ), 'https://www.kaggle.com/' . rawurlencode( $owner ) ) ) {
				return array(
					'@type'  => 'Person',
					'@id'    => home_url( '/' ) . '#founder',
					'name'   => 'Arash Ashrafnejad',
					'url'    => aq_unprefixed_url( home_url( '/u/artafather/' ) ),
					'sameAs' => (string) $link,
				);
			}
		}
	}
	if ( '' !== $kg ) {
		return array(
			'@type' => 'Person',
			'name'  => $kg,
			'url'   => '' !== $owner ? 'https://www.kaggle.com/' . rawurlencode( $owner ) : $url,
		);
	}
	return array(
		'@type' => 'Person',
		'name'  => ( $author && function_exists( 'aq_profile_name' ) && '' !== aq_profile_name( $author ) ) ? aq_profile_name( $author ) : ( ( $author && $author->display_name !== '' ) ? $author->display_name : 'ArtaQuest member' ),
		'url'   => $author ? home_url( '/u/' . $author->user_nicename . '/' ) : $url,
	);
}

/**
 * schema.org node for a PUBLISHED feed notebook (/nb/<id>/(<slug>/)) — the page's OWN main
 * entity, typed sensibly per kind: Dataset for a dataset (Google Dataset Search) and a survey,
 * ScholarlyArticle for an article, VisualArtwork for a 2D/3D illustration, VideoGame for a 2D/3D
 * game, SoftwareSourceCode for a model, MusicRecording for a music track, and CreativeWork for a
 * 2D/3D animation. Every node states the platform's one principle in `genre`/`learningResourceType`-adjacent
 * fields honestly: the work IS a public Kaggle notebook that has been run. When a DOI is minted, the
 * permanent short link home_url('/d/n<id>') becomes the node's sameAs and the DOI its identifier.
 *
 * @param object $n published aq_notebooks row: id, kind, slug, title, abstract, thumb, doi,
 *                  published_at, author_id.
 * @return array typed schema.org node.
 */
function aq_seo_notebook( $n ) {
	$url    = aq_notebook_url( $n );
	$author = get_userdata( (int) $n->author_id );
	// The 11-kind roster (2026-07-22; music re-added as the eleventh, 2026-07-26). 3D kinds keep
	// the same schema.org type as their 2D sibling — the third dimension is an extra published
	// artifact, not a distinct schema type.
	$types  = array(
		'dataset'        => 'Dataset',
		'model'          => 'SoftwareSourceCode',
		'article'        => 'ScholarlyArticle',
		'survey'         => 'Dataset',
		'illustration2d' => 'VisualArtwork',
		'illustration3d' => 'VisualArtwork',
		'animation2d'    => 'CreativeWork',
		'animation3d'    => 'CreativeWork',
		'game2d'         => 'VideoGame',
		'game3d'         => 'VideoGame',
		'music'          => 'MusicRecording',
	);
	$kind = (string) $n->kind;
	$node = array(
		'@type'               => isset( $types[ $kind ] ) ? $types[ $kind ] : 'CreativeWork',
		'@id'                 => $url,
		'name'                => (string) $n->title,
		'url'                 => $url,
		'genre'               => $kind,
		'inLanguage'          => 'en',
		'isAccessibleForFree' => true,
		'encodingFormat'      => 'application/x-ipynb+json', // the work IS a public Kaggle notebook (Jupyter)
		// THE AUTHOR IS WHOEVER WROTE THE NOTEBOOK. Any member may submit any PUBLIC Kaggle kernel
		// (operator 2026-07-28), so the ArtaQuest member on a row is its SUBMITTER. Naming them as
		// `author` in structured data would tell Google — permanently, and at scale — that they
		// wrote work they did not. The Zenodo deposit already credits the Kaggle author; this must
		// agree with it. `contributor` records who brought it here.
		'author'              => aq_seo_work_author( $n, $author, $url ),
		'publisher'           => array(
			'@type' => array( 'Organization', 'NGO' ),
			'name'  => 'ArtaQuest Foundation',
			'@id'   => home_url( '/' ) . '#org',
		),
	);
	$ts = aq_notebook_published_ts( $n );
	if ( $ts ) {
		$node['datePublished'] = gmdate( 'c', $ts );
	}
	$abs = trim( wp_strip_all_tags( (string) $n->abstract ) );
	if ( '' !== $abs ) {
		$node['abstract']    = $abs;
		$node['description'] = mb_substr( $abs, 0, 300 );
	}
	if ( ! empty( $n->thumb ) ) {
		$node['image'] = (string) $n->thumb;
	}
	// The permanent DOI short link (/d/n<id>) is the canonical scholarly pointer once a DOI exists.
	if ( '' !== trim( (string) $n->doi ) ) {
		$node['sameAs']     = home_url( '/d/n' . (int) $n->id );
		$node['identifier'] = trim( (string) $n->doi );
	}
	// THE PROVENANCE, stated where a machine can read it. This platform's whole claim is that a work
	// IS a public Kaggle notebook that has been run, from public inputs, which anyone can re-run and
	// contradict — and the structured record said nothing about it. `isBasedOn` is the schema.org
	// property for "this derives from that resource"; `codeRepository` is what a search engine reads
	// to find the source of a SoftwareSourceCode. Both point at the kernel the checklist was read
	// from, so the citation, the DOI and the provenance all resolve to the same artefact.
	$kernel = isset( $n->kg_url ) ? trim( (string) $n->kg_url ) : '';
	if ( '' !== $kernel ) {
		$node['isBasedOn'] = $kernel;
		if ( 'SoftwareSourceCode' === $node['@type'] ) {
			$node['codeRepository'] = $kernel;
		}
	}
	if ( 'article' === $kind ) {
		$node['headline'] = (string) $n->title;
		$node['license']  = 'https://creativecommons.org/licenses/by/4.0/';
	}
	if ( 'music' === $kind ) {
		// byArtist is MusicRecording's canonical creator property — the same Person as `author`
		// (the notebook's author IS the composer; the model that renders the piece is theirs).
		$node['byArtist'] = $node['author'];
	}
	return $node;
}

/**
 * Schema.org NewsArticle node for one ArtaNews detection (/news/<slug>/).
 *
 * @param object $det Row from aq_news_events.
 * @return array
 */
function aq_seo_detection( $det ) {
	$home = home_url( '/' );
	$url  = function_exists( 'aq_detection_url' ) ? aq_detection_url( $det ) : $home;
	$desc = function_exists( 'aq_detection_description' )
		? aq_detection_description( $det )
		: (string) ( $det->headline ?? '' );
	$meta = json_decode( (string) ( $det->measures ?? '' ), true );
	$meta = is_array( $meta ) ? $meta : array();
	$node = array(
		'@type'               => 'NewsArticle',
		'@id'                 => $url . '#article',
		'url'                 => $url,
		'mainEntityOfPage'    => array(
			'@type' => 'WebPage',
			'@id'   => $url,
		),
		'headline'            => (string) ( $det->headline ?? '' ),
		'description'         => $desc,
		'inLanguage'          => aq_seo_bcp47(),
		'isAccessibleForFree' => true,
		'image'               => get_theme_file_uri( 'assets/brand/social-card-1200x630.png' ),
		'author'              => array(
			'@type' => array( 'Organization', 'NGO' ),
			'name'  => 'ArtaQuest Foundation',
			'url'   => $home,
			'@id'   => $home . '#org',
		),
		'publisher'           => array(
			'@type' => array( 'Organization', 'NGO' ),
			'name'  => 'ArtaQuest Foundation',
			'@id'   => $home . '#org',
		),
	);
	$first = (int) ( $det->first_ts ?? 0 );
	$last  = (int) ( $det->last_ts ?? 0 );
	if ( $first > 0 ) {
		$node['datePublished'] = gmdate( 'c', $first );
	}
	if ( $last > 0 ) {
		$node['dateModified'] = gmdate( 'c', $last );
	} elseif ( $first > 0 ) {
		$node['dateModified'] = gmdate( 'c', $first );
	}
	$place   = trim( (string) ( $det->place ?? '' ) );
	$country = trim( (string) ( $det->country ?? '' ) );
	$where   = ( '' !== $place && '' !== $country && false === stripos( $place, $country ) )
		? $place . ', ' . $country
		: ( '' !== $place ? $place : $country );
	if ( '' !== $where ) {
		$node['contentLocation'] = array(
			'@type' => 'Place',
			'name'  => $where,
		);
	}
	$src_url = trim( (string) ( $meta['source']['url'] ?? '' ) );
	if ( '' !== $src_url && preg_match( '#^https?://#i', $src_url ) ) {
		$node['isBasedOn'] = $src_url;
	}
	return $node;
}

add_action(
	'wp_head',
	function () {
		$home  = home_url( '/' );
		$nodes = array();

		// ── Site-wide: Organization + WebSite ──
		// Typed as an NGO with its legal entity — ArtaQuest is run by the registered Canadian
		// not-for-profit "ArtaQuest Foundation" (matters for donors + grant-givers searching, and
		// for the knowledge panel). `name` stays the product brand "ArtaQuest" (brand-name is a flagged
		// user decision); only the settled legalName + nonprofit typing are added.
		$org = array(
			'@type'            => array( 'Organization', 'NGO' ),
			'@id'              => $home . '#org',
			'name'             => 'ArtaQuest',
			'legalName'        => 'ArtaQuest Foundation',
			'url'              => $home,
			'description'      => 'The notebook feed: every published work — surveys, datasets, models, articles, 2D and 3D illustrations, 2D and 3D animations, 2D and 3D games, and music — is a public Kaggle notebook that has been run, checked against Kaggle\'s public record and published by its own author with a permanent DOI short link.',
			'foundingLocation' => array( '@type' => 'Place', 'name' => 'Canada' ),
			'founder'          => array( '@id' => $home . '#founder' ),
			// Public contact point — feeds Google's knowledge panel and matches the /faq-contact/
			// page's "Email support" button. support@artaquest.org is the single canonical address.
			'contactPoint'     => array(
				'@type'       => 'ContactPoint',
				'email'       => 'support@artaquest.org',
				'contactType' => 'customer support',
			),
			// sameAs — the official ArtaQuest profiles (GitHub org + official ArtaQuest content pages
			// from aq_social_profiles()). Cleanly separated from the founder's personal accounts in
			// aq_founder_same_as() so the knowledge graph never merges the Foundation with a person.
			'sameAs'           => aq_org_same_as(),
		);
		// Organization logo — the version-controlled brand mark (theme asset). NOT get_theme_mod(
		// 'custom_logo'): that still points at a deleted `artayab-*` attachment (404) from before the
		// rebrand, which would feed Google's knowledge panel a broken image.
		// This pointed at quest-logo-2x.png — the RETIRED magnifying-glass "Quest" wordmark, dropped
		// as the mark in 2026-05-30 — so the knowledge panel advertised a logo the site itself has
		// not shown for two months. Use the square brand avatar: Google wants >=112x112 and renders
		// the logo on a surface we don't control, so the opaque brand-space square is the safe
		// choice over the transparent mark (whose gold A is only ~1.8:1 on white).
		$org['logo'] = get_theme_file_uri( 'assets/brand/social-avatar-1024.png' );
		$nodes[] = $org;
		// The founder as a first-class entity (knowledge-graph), bidirectionally linked to the org.
		// `url` is his PROFILE, not /about/: every page on the site carries this node, so it is the
		// one sitewide statement of which URL is "Arash Ashrafnejad" — and a search for his name
		// should land on the page that is about him (the About page is about the Foundation and
		// links to the profile anyway). `sameAs` is the same set of accounts his profile lists and
		// its own Person node claims, so the sitewide entity and the profile entity resolve to one
		// person rather than two nodes that merely share a string.
		$founder_node = array(
			'@type'    => 'Person',
			'@id'      => $home . '#founder',
			'name'     => 'Arash Ashrafnejad',
			'jobTitle' => 'Founder',
			'worksFor' => array( '@id' => $home . '#org' ),
			'url'      => aq_unprefixed_url( home_url( '/u/artafather/' ) ),
		);
		$founder_node = array_merge( $founder_node, aq_founder_facts() );
		$founder_links = aq_founder_same_as();
		if ( $founder_links ) {
			$founder_node['sameAs'] = $founder_links;
		}
		$nodes[] = $founder_node;
		$nodes[] = array(
			'@type'            => 'WebSite',
			'@id'              => $home . '#website',
			'url'              => $home,
			'name'             => 'ArtaQuest',
			'publisher'        => array( '@id' => $home . '#org' ),
			'inLanguage'       => aq_seo_bcp47(),
			// (potentialAction SearchAction REMOVED 2026-10-23: Google retired the sitelinks search box
			// in Nov 2024, and its target /?s= results are noindexed since PR #109.)
		);


		// ── Public profile (/u/<slug>/) → ProfilePage + Person ──
		$slug = get_query_var( 'aq_profile' );
		// One ProfilePage per page. aq_app_head_meta() (aq-app.php) emits the complete ProfilePage
		// block for every profile it resolves — same Person @id plus sameAs/knowsLanguage — so this
		// graph used to add a SECOND, thinner ProfilePage for the same URL (Rich Results flags
		// duplicate ProfilePage items). Defer to that block whenever it will be printed; keep this
		// one only as the fallback for a request that path does not handle.
		if ( $slug && function_exists( 'aq_app_is_app_page' ) && function_exists( 'aq_profile_user' )
			&& aq_app_is_app_page() && ! aq_app_is_dashboard() && aq_profile_user( $slug ) ) {
			$slug = '';
		}
		if ( $slug ) {
			$u = get_user_by( 'login', sanitize_title( $slug ) );
			if ( ! $u ) {
				$u = get_user_by( 'slug', sanitize_title( $slug ) );
			}
			if ( $u ) {
				$purl   = aq_unprefixed_url( home_url( '/u/' . $u->user_nicename . '/' ) );
				// Same name the <title> and the crawler h1 use (aq_profile_name): the real full name,
				// not display_name, which is often only a handle ("Arash"). The handle stays as
				// alternateName so a search for either string still lands here.
				$pname  = function_exists( 'aq_profile_name' ) ? aq_profile_name( $u ) : (string) $u->display_name;
				$person = array(
					'@type' => 'Person',
					'@id'   => $purl . '#person',
					'name'  => $pname,
					'url'   => $purl,
					// Verify::avatar_url, not get_avatar_url — the picture the page actually shows, and
					// never a Gravatar URL, which is a hash of the member's email address. The
					// pre_get_avatar_data filter now covers the bare call too, but a schema.org emitter
					// naming a real person should say which resolver it means.
					'image' => class_exists( '\AQ\Verify' ) ? \AQ\Verify::avatar_url( $u->ID, 160 ) : '',
				);
				if ( $u->display_name && $u->display_name !== $pname ) {
					$person['alternateName'] = (string) $u->display_name;
				}
				$bio = get_user_meta( $u->ID, 'description', true );
				if ( $bio ) {
					$person['description'] = wp_strip_all_tags( $bio );
				}
				// The founder's profile IS the sitewide #founder entity: same @id, so the graph
				// merges them into one Person instead of describing him twice.
				if ( aq_is_founder( $u ) ) {
					$person['@id']      = $home . '#founder';
					$person['jobTitle'] = 'Founder';
					$person['worksFor'] = array( '@id' => $home . '#org' );
					$person = array_merge( $person, aq_founder_facts() );
				}
				$nodes[] = array(
					'@type'      => 'ProfilePage',
					'url'        => $purl,
					'mainEntity' => $person,
				);
			}
		}

		// ── About page → AboutPage about the Organization (ties /about/ to the #org entity) ──
		if ( is_page( 'about' ) ) {
			// `about` is the property that carries an AboutPage's subject; `mainEntity` stays as well so
			// the pre-existing edge is not dropped. isPartOf/inLanguage bring it in line with every
			// other node on the page — this was the only one emitting neither.
			$nodes[] = array(
				'@type'       => 'AboutPage',
				'@id'         => $home . 'about/#aboutpage',
				'url'         => $home . 'about/',
				'name'        => 'About ArtaQuest',
				// Describes what the PAGE is about, which since 2026-08-15 is chiefly its founder's own
				// account. `mentions` names him as an entity and points at his profile, so a search for
				// his name has an edge to follow from the page that actually tells his story.
				'description' => 'Why ArtaQuest exists, in the words of the person who runs it. Arash Ashrafnejad — born in Tehran, 1994 — on leaving a PhD in artificial intelligence to return to teaching, and on building a not-for-profit feed where every post is a public Kaggle notebook anyone can run again and check.',
				'inLanguage'  => aq_seo_bcp47(),
				'isPartOf'    => array( '@id' => $home . '#website' ),
				'about'       => array( '@id' => $home . '#org' ),
				'mainEntity'  => array( '@id' => $home . '#org' ),
				'mentions'    => array(
					'@type' => 'Person',
					'name'  => 'Arash Ashrafnejad',
					'url'   => $home . 'u/artafather/',
					'jobTitle' => 'Founder',
					'worksFor' => array( '@id' => $home . '#org' ),
				),
			);
		}

		// ── FAQ page (/faq-contact/) → FAQPage (Q&A semantics for search + AI crawlers) ──
		if ( is_page( 'faq-contact' ) && function_exists( 'aq_faq_items' ) ) {
			$qa = array();
			foreach ( aq_faq_items() as $item ) {
				$qa[] = array(
					'@type'          => 'Question',
					'name'           => $item[0],
					'acceptedAnswer' => array( '@type' => 'Answer', 'text' => $item[1] ),
				);
			}
			if ( $qa ) {
				$nodes[] = array(
					'@type'      => 'FAQPage',
					'@id'        => $home . 'faq-contact/#faq',
					'url'        => $home . 'faq-contact/',
					'mainEntity' => $qa,
				);
			}
		}

		// ── Feed hubs (/works/ + the eleven kind hubs) → CollectionPage (+ ItemList) ──
		// These are is_404() SPA soft-routes, so WP emits no page schema; give crawlers a structured
		// collection — the hub's name + description + the most recent published notebooks as an
		// ItemList, each typed like its detail page (aq_seo_notebook's kind map). Read-only; the table
		// name is a fixed prefix and `status` is a literal; the kind is bound with a placeholder.
		// Guarded — the aq_notebooks table may not exist yet on a cold site.
		$aq_mkt_hub  = trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ), '/' );
		$aq_mkt_hubs = function_exists( 'aq_feed_hubs' ) ? aq_feed_hubs() : array();
		if ( 'works' === $aq_mkt_hub || isset( $aq_mkt_hubs[ $aq_mkt_hub ] ) ) {
			$hurl = $home . $aq_mkt_hub . '/';
			$page = array(
				'@type'       => 'CollectionPage',
				'@id'         => $hurl . '#page',
				'url'         => $hurl,
				'name'        => 'works' === $aq_mkt_hub ? 'The Feed' : 'ArtaQuest ' . $aq_mkt_hubs[ $aq_mkt_hub ][0],
				'description' => 'works' === $aq_mkt_hub
					? 'Every published work on ArtaQuest across all eleven categories — each a public Kaggle notebook that has been run, checked against Kaggle\'s public record and published by its own author with a permanent DOI short link.'
					: $aq_mkt_hubs[ $aq_mkt_hub ][2],
				'isPartOf'    => array( '@id' => $home . '#website' ),
			);
			global $wpdb;
			$ntbl = $wpdb->prefix . 'aq_notebooks';
			if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $ntbl ) ) === $ntbl ) {
				if ( 'works' === $aq_mkt_hub ) {
					$srows = $wpdb->get_results( "SELECT id, slug, kind, title, abstract, thumb, doi, published_at, author_id FROM {$ntbl} WHERE status = 'published' ORDER BY id DESC LIMIT 24" );
				} else {
					$srows = $wpdb->get_results( $wpdb->prepare(
						"SELECT id, slug, kind, title, abstract, thumb, doi, published_at, author_id FROM {$ntbl} WHERE status = 'published' AND kind = %s ORDER BY id DESC LIMIT 24",
						aq_feed_kind_for( $aq_mkt_hub )
					) );
				}
				$sitems = array();
				foreach ( (array) $srows as $sr ) {
					if ( empty( $sr->title ) ) {
						continue;
					}
					$su = aq_notebook_url( $sr );
					$sitems[] = array(
						'@type'    => 'ListItem',
						'position' => count( $sitems ) + 1,
						'url'      => $su,
						'item'     => array( '@type' => aq_seo_notebook( $sr )['@type'], 'name' => (string) $sr->title, 'url' => $su ),
					);
				}
				if ( $sitems ) {
					$page['mainEntity'] = array( '@type' => 'ItemList', 'numberOfItems' => count( $sitems ), 'itemListElement' => $sitems );
				}
			}
			$nodes[] = $page;
		}

		// ── One published notebook (/nb/<id>/(<slug>/)) → its per-kind typed node ──
		if ( function_exists( 'aq_app_current_notebook' ) ) {
			$aq_nb = aq_app_current_notebook();
			if ( $aq_nb ) {
				$nodes[] = aq_seo_notebook( $aq_nb );
			}
		}

		// ── One ArtaNews detection (/news/<slug>/) → NewsArticle ──
		if ( function_exists( 'aq_app_current_detection' ) ) {
			$aq_det = aq_app_current_detection();
			if ( $aq_det ) {
				$nodes[] = aq_seo_detection( $aq_det );
			}
		}

		// ── Breadcrumbs on inner content (generic singular pages) ──
		// Skip the thread pages: they're real WP pages (is_singular true) but a richer,
		// content-aware breadcrumb is built for them below — emitting both would conflict.
		$lean_bc = function_exists( 'aq_app_current_thread' ) && aq_app_current_thread();
		if ( is_singular() && ! is_front_page() && ! $lean_bc ) {
			$bp = get_queried_object();
			if ( $bp instanceof WP_Post ) {
				// Localise the crumb label from the mesh cache (AQ_I18N_Store was retired; use the
				// active AQ\I18n cache via the theme's aq_seo_tr helper). No-op in English / when uncached.
				$bt = function_exists( 'aq_seo_tr' ) ? aq_seo_tr( get_the_title( $bp ) ) : get_the_title( $bp );
				$nodes[] = array(
					'@type'           => 'BreadcrumbList',
					'itemListElement' => array(
						array( '@type' => 'ListItem', 'position' => 1, 'name' => 'ArtaQuest', 'item' => $home ),
						array( '@type' => 'ListItem', 'position' => 2, 'name' => $bt, 'item' => get_permalink( $bp ) ),
					),
				);
			}
		}

		// ── Breadcrumbs for the lean app routes (notebook / thread / profile) ──
		// The is_singular() block above can't fire on these — they're is_404() in WP's eyes — so our
		// most important pages had no BreadcrumbList. Build the trail from the resolved soft content:
		// a notebook threads Home → The Feed → its kind hub → the work itself.
		$crumbs = null;
		if ( function_exists( 'aq_app_current_notebook' ) && ( $bn = aq_app_current_notebook() ) ) {
			$bhub   = aq_feed_hub_for_kind( (string) $bn->kind );
			$bhubs  = aq_feed_hubs();
			$crumbs = array(
				array( 'ArtaQuest', $home ),
				array( 'The Feed', $home . 'works/' ),
			);
			if ( isset( $bhubs[ $bhub ] ) ) {
				$crumbs[] = array( $bhubs[ $bhub ][0], $home . $bhub . '/' );
			}
			$crumbs[] = array( (string) $bn->title, aq_notebook_url( $bn ) );
		} elseif ( function_exists( 'aq_app_current_detection' ) && ( $bd = aq_app_current_detection() ) ) {
			$crumbs = array(
				array( 'ArtaQuest', $home ),
				array( 'The Feed', $home . 'works/' ),
				array( (string) $bd->headline, function_exists( 'aq_detection_url' ) ? aq_detection_url( $bd ) : $home ),
			);
		} elseif ( function_exists( 'aq_app_current_thread' ) && ( $bt2 = aq_app_current_thread() ) ) {
			$crumbs = array(
				array( 'ArtaQuest', $home ),
				array( 'Discussions', $home . 'discussions/' ),
				array( $bt2->title, $home . 'discussions/?forum=' . rawurlencode( $bt2->topic ? $bt2->topic : 'general' ) . '&thread=' . (int) $bt2->id ),
			);
		} else {
			$bps = get_query_var( 'aq_profile' );
			if ( $bps ) {
				$bu = get_user_by( 'slug', sanitize_title( $bps ) );
				if ( ! $bu ) { $bu = get_user_by( 'login', sanitize_title( $bps ) ); }
				if ( $bu ) {
					$bname  = function_exists( 'aq_profile_name' ) ? aq_profile_name( $bu ) : (string) $bu->display_name;
					$crumbs = array(
						array( 'ArtaQuest', $home ),
						array( $bname, aq_unprefixed_url( home_url( '/u/' . $bu->user_nicename . '/' ) ) ),
					);
				}
			}
		}
		if ( $crumbs ) {
			$items = array();
			foreach ( $crumbs as $i => $c ) {
				$items[] = array( '@type' => 'ListItem', 'position' => $i + 1, 'name' => $c[0], 'item' => $c[1] );
			}
			$nodes[] = array( '@type' => 'BreadcrumbList', 'itemListElement' => $items );
		}

		$graph = array( '@context' => 'https://schema.org', '@graph' => $nodes );
		// JSON_HEX_TAG escapes < and > to < / > so no string field (course/comment/topic name,
		// citation title, blurb, …) can break out of this inline <script> with a literal </script>.
		echo "\n<script type=\"application/ld+json\">" . wp_json_encode( $graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	},
	5
);

/**
 * Display copy for member text: an @artabot mention reads as "Arta" (link-card descriptions, structured
 * data). The stored text keeps "@artabot". Falls through untouched when the plugin isn't loaded.
 */
if ( ! function_exists( 'aq_display_mentions' ) ) {
	function aq_display_mentions( $text ) {
		return class_exists( '\\AQ\\Arta' ) ? \AQ\Arta::display_mentions( (string) $text ) : (string) $text;
	}
}
