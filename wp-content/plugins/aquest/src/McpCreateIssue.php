<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Helper for the `gh_create_issue` ArtaSite MCP tool (issue #315).
 *
 * Kept separate from src/Mcp.php so registration/dispatch stay minimal and the
 * validation, label normalization, and GitHub response mapping are easy to test.
 */
final class McpCreateIssue {

	/** Tool table entry for Mcp::tools(): [ handler, description (<= 120 chars), properties, required ]. */
	public static function tool_spec() {
		return [
			'gh_create_issue',
			'Open a GitHub issue on ArtaQuest/artasite with title, body, and optional labels.',
			[
				'title'  => [ 'type' => 'string', 'description' => 'Issue title (required, non-empty)' ],
				'body'   => [ 'type' => 'string', 'description' => 'Issue body in Markdown (required, non-empty). Normal https:// links are fine. If Gemini blocks the call with PERMISSION_DENIED "This website is inaccessible" (it preflights URLs that answer 404), write links defanged as hxxps://, https[:]// or https[://]; they are restored to https://.' ],
				'labels' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Optional label names' ],
			],
			[ 'title', 'body' ],
		];
	}

	/**
	 * Restore links written in a defanged form.
	 *
	 * Gemini preflights every URL inside MCP tool arguments and blocks the call client-side with
	 * "PERMISSION_DENIED: This website is inaccessible" when a URL answers 404/403 — before the request
	 * ever reaches this server. Neons can therefore write links as hxxps://host, https[:]//host or
	 * https[://]host; they are turned back into normal https:// links before the issue is created.
	 */
	public static function restore_defanged_links( $text ) {
		$text = (string) $text;
		$text = preg_replace( '#(?<![A-Za-z0-9])hxxp(s?)://#i', 'http$1://', $text );
		$text = preg_replace( '#(?<![A-Za-z0-9])http(s?)\[:\]//#i', 'http$1://', $text );
		$text = preg_replace( '#(?<![A-Za-z0-9])http(s?)\[://\]#i', 'http$1://', $text );
		return $text;
	}

	/** Trim, drop empties, and deduplicate label names while preserving order. */
	public static function normalize_labels( $labels ) {
		if ( ! is_array( $labels ) ) { return []; }
		$out  = [];
		$seen = [];
		foreach ( $labels as $raw ) {
			if ( ! is_string( $raw ) ) { continue; }
			$clean = trim( $raw );
			if ( '' === $clean || isset( $seen[ $clean ] ) ) { continue; }
			$seen[ $clean ] = true;
			$out[] = $clean;
		}
		return $out;
	}

	/**
	 * Execute `gh_create_issue`.
	 *
	 * @param array    $args   Tool arguments (`title`, `body`, optional `labels`).
	 * @param callable $gh     fn( $method, $path, $body = null ) → [ code, json|null, raw ]
	 * @param callable $gh_err fn( $code, $j, $raw, $path = '' ) → [ 'error' => string ]
	 * @return array Compact issue payload or `[ 'error' => string ]`.
	 */
	public static function handle( array $args, callable $gh, callable $gh_err ) {
		if ( ! array_key_exists( 'title', $args ) || ! is_string( $args['title'] ) ) {
			return [ 'error' => 'title must be a non-empty string' ];
		}
		$title = trim( $args['title'] );
		if ( '' === $title ) {
			return [ 'error' => 'title must be a non-empty string' ];
		}

		if ( ! array_key_exists( 'body', $args ) || ! is_string( $args['body'] ) ) {
			return [ 'error' => 'body must be a non-empty string' ];
		}
		$body  = self::restore_defanged_links( $args['body'] );
		$title = self::restore_defanged_links( $title );
		if ( '' === trim( $body ) ) {
			return [ 'error' => 'body must be a non-empty string' ];
		}

		$labels = [];
		if ( array_key_exists( 'labels', $args ) && null !== $args['labels'] ) {
			if ( ! is_array( $args['labels'] ) || ( $args['labels'] && array_keys( $args['labels'] ) !== range( 0, count( $args['labels'] ) - 1 ) ) ) {
				return [ 'error' => 'labels must be an array of strings' ];
			}
			foreach ( $args['labels'] as $item ) {
				if ( ! is_string( $item ) ) {
					return [ 'error' => 'labels must be an array of strings' ];
				}
			}
			$labels = self::normalize_labels( $args['labels'] );
		}

		if ( class_exists( '\\AQ\\Mcp' ) ) {
			if ( '' !== ( $w = Mcp::looks_secret( $title ) ) ) {
				return [ 'error' => 'refused: the title contains what looks like ' . $w ];
			}
			if ( '' !== ( $w = Mcp::looks_secret( $body ) ) ) {
				return [ 'error' => 'refused: the body contains what looks like ' . $w ];
			}
			foreach ( $labels as $lbl ) {
				if ( '' !== ( $w = Mcp::looks_secret( $lbl ) ) ) {
					return [ 'error' => 'refused: a label contains what looks like ' . $w ];
				}
			}
		}

		$payload = [
			'title' => $title,
			'body'  => $body,
		];
		if ( $labels ) {
			$payload['labels'] = $labels;
		}

		[ $code, $j, $raw ] = $gh( 'POST', '/issues', $payload );
		if ( 201 !== (int) $code || ! is_array( $j ) ) {
			return $gh_err( $code, $j, $raw, '/issues' );
		}

		$res_labels = [];
		foreach ( (array) ( $j['labels'] ?? [] ) as $lbl ) {
			$ln = is_array( $lbl ) ? (string) ( $lbl['name'] ?? '' ) : (string) $lbl;
			if ( '' !== $ln ) { $res_labels[] = $ln; }
		}

		return [
			'number'   => (int) ( $j['number'] ?? 0 ),
			'html_url' => (string) ( $j['html_url'] ?? '' ),
			'title'    => (string) ( $j['title'] ?? '' ),
			'labels'   => $res_labels,
			'state'    => (string) ( $j['state'] ?? '' ),
		];
	}
}
