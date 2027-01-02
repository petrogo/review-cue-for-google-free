<?php
/**
 * Pure helpers (no WordPress calls) so they can be unit-tested standalone.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Build the Google write-review URL from a Place ID.
 * Returns '' for an implausible Place ID.
 */
function reviewcue_google_url_from_place_id( string $place_id ): string {
	$place_id = trim( $place_id );
	if ( '' === $place_id || ! preg_match( '/^[A-Za-z0-9_\-]{10,}$/', $place_id ) ) {
		return '';
	}
	return 'https://search.google.com/local/writereview?placeid=' . rawurlencode( $place_id );
}

/**
 * Accept only Google-owned review destinations, so a mistyped or
 * malicious setting can never turn the funnel into an open redirect.
 * Allowed: g.page short links, search.google.com writereview,
 * www.google.com/maps, maps.app.goo.gl / goo.gl/maps share links.
 */
function reviewcue_validate_google_url( string $url ): string {
	$url = trim( $url );
	if ( '' === $url ) {
		return '';
	}
	$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Fallback for standalone unit tests.
	if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
		return '';
	}
	$host = strtolower( (string) ( $parts['host'] ?? '' ) );
	$path = (string) ( $parts['path'] ?? '' );

	$ok = false;
	if ( 'g.page' === $host ) {
		$ok = true;
	} elseif ( 'search.google.com' === $host && str_starts_with( $path, '/local/writereview' ) ) {
		$ok = true;
	} elseif ( in_array( $host, [ 'www.google.com', 'google.com', 'maps.google.com' ], true ) && str_starts_with( $path, '/maps' ) ) {
		$ok = true;
	} elseif ( in_array( $host, [ 'maps.app.goo.gl', 'goo.gl' ], true ) ) {
		$ok = true;
	}

	return $ok ? $url : '';
}

/**
 * Resolve the effective Google review URL from settings.
 * An explicit URL wins; otherwise derive it from the Place ID.
 *
 * @param array<string,mixed> $settings Plugin settings.
 */
function reviewcue_resolve_google_url( array $settings ): string {
	$url = reviewcue_validate_google_url( (string) ( $settings['google_review_url'] ?? '' ) );
	if ( '' !== $url ) {
		return $url;
	}
	return reviewcue_google_url_from_place_id( (string) ( $settings['place_id'] ?? '' ) );
}

/**
 * Admin shop-name field state: manual input in the Free edition. Empty stays empty with an
 * explicit unset notice — the site name is never shown as the shop
 * name in the field (customer copy keeps site name only as the
 * documented last fallback).
 *
 * @param array<string,mixed> $effective Tenant-scoped effective settings.
 * @return array{value:string,source:string,editable:bool,linked:bool,notice_key:string,manual_kept:string}
 */
function reviewcue_shop_name_field_state( array $effective, bool $linked, string $manual = '' ): array {
	$value  = trim( (string) ( $effective['shop_name'] ?? '' ) );
	$manual = trim( $manual );
	$synced = $linked && '' !== $value
		&& 'synced' === (string) ( $effective['_brand_sources']['shop_name'] ?? '' );
	if ( $synced ) {
		return [
			'value'       => $value,
			'source'      => 'synced',
			'editable'    => false,
			'linked'      => true,
			'notice_key'  => 'synced',
			'manual_kept' => ( '' !== $manual && $manual !== $value ) ? $manual : '',
		];
	}
	return [
		'value'       => $value,
		'source'      => '' !== $value ? 'manual' : 'none',
		'editable'    => true,
		'linked'      => $linked,
		'notice_key'  => '' !== $value ? 'manual' : ( $linked ? 'linked_pending' : 'unset' ),
		'manual_kept' => '',
	];
}

/**
 * Resolve the customer-facing shop name by priority: synced brand
 * name, then tenant-configured name, then manual setting, then the
 * site name as last fallback. Pure function for testability; the
 * caller supplies already-scoped values for the invite's tenant.
 *
 * @param string[] $candidates Values in priority order.
 */
function reviewcue_resolve_shop_name( array $candidates ): string {
	foreach ( $candidates as $candidate ) {
		$name = trim( (string) $candidate );
		if ( '' !== $name ) {
			return $name;
		}
	}
	return '';
}

/**
 * Validate a shop-branded invite link base URL (anti-phishing,
 * Yun 2027-01-01): https only, real host, no credentials/query/
 * fragment. Returns normalised base (no trailing slash) or '' —
 * callers fall back to the site URL so a bad setting never breaks
 * invite links. The branded host/path must route to this site's
 * landing handler (proxy/redirect preserving the query string).
 */
function reviewcue_validate_invite_base_url( string $url ): string {
	$url = trim( $url );
	if ( '' === $url || preg_match( '/\s/', $url ) ) {
		return '';
	}
	$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure helper, unit-tested standalone.
	if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
		return '';
	}
	$host = strtolower( (string) ( $parts['host'] ?? '' ) );
	if ( '' === $host || isset( $parts['user'] ) || isset( $parts['pass'] )
		|| isset( $parts['query'] ) || isset( $parts['fragment'] )
		|| ! preg_match( '/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $host ) ) {
		return '';
	}
	$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
	$path = rtrim( (string) ( $parts['path'] ?? '' ), '/' );
	if ( '' !== $path && ! preg_match( '#^/[A-Za-z0-9\-._~!$&\'()*+,;=:@%]+(?:/[A-Za-z0-9\-._~!$&\'()*+,;=:@%]+)*$#', $path ) ) {
		return '';
	}
	return 'https://' . $host . $port . $path;
}

/** Build an invite/opt-out URL on a branded base, else fallback. */
function reviewcue_build_branded_url( string $base_url, string $param, string $token, string $fallback_url ): string {
	$base = reviewcue_validate_invite_base_url( $base_url );
	if ( '' === $base ) {
		return $fallback_url;
	}
	return $base . '/?' . $param . '=' . rawurlencode( $token );
}

/**
 * Landing-link query token, with legacy alias compatibility
 * (Yun 2027-01-01 P0): links already sent as /review/?rc=TOKEN
 * (no such page on the site, so WordPress 404s) must still open.
 * Canonical generated links stay site-root + reviewcue_invite /
 * reviewcue_optout; the short rc* names are accepted on read only.
 * Primary parameter wins over the alias.
 *
 * @param array<string,mixed> $params Query parameters (already unslashed).
 * @param string              $kind   invite|optout|go|beacon.
 */
function reviewcue_landing_query_token( array $params, string $kind ): string {
	$keys = [
		'invite' => [ 'reviewcue_invite', 'rc' ],
		'optout' => [ 'reviewcue_optout', 'rc_optout' ],
		'go'     => [ 'reviewcue_go', 'rc_go' ],
		'beacon' => [ 'reviewcue_beacon', 'rc_beacon' ],
	][ $kind ] ?? [];
	foreach ( $keys as $key ) {
		$value = $params[ $key ] ?? '';
		if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
			return trim( (string) $value );
		}
	}
	return '';
}

/** True when only the legacy rc* alias carries the token. */
function reviewcue_landing_alias_only( array $params, string $kind ): bool {
	$primary = [
		'invite' => 'reviewcue_invite',
		'optout' => 'reviewcue_optout',
		'go'     => 'reviewcue_go',
		'beacon' => 'reviewcue_beacon',
	][ $kind ] ?? '';
	$value = '' !== $primary ? ( $params[ $primary ] ?? '' ) : '';
	return ( ! is_scalar( $value ) || '' === trim( (string) $value ) )
		&& '' !== reviewcue_landing_query_token( $params, $kind );
}

/** Legacy /review(/) landing path (page need not exist). */
function reviewcue_is_legacy_review_path( string $path ): bool {
	$path = '/' . trim( $path, '/' );
	return '/review' === $path || str_ends_with( $path, '/review' );
}

/**
 * Append the opt-out line to invite copy (Email/LINE consistency,
 * Yun 2027-01-01) unless the copy already carries an opt-out link
 * (e.g. a custom template using {optout}). The link lands on the
 * confirmation page: GET never executes, POST + nonce confirms.
 */
function reviewcue_append_optout_line( string $text, string $optout_url ): string {
	$optout_url = trim( $optout_url );
	if ( '' === $optout_url || str_contains( $text, $optout_url ) || str_contains( $text, 'reviewcue_optout=' ) ) {
		return $text;
	}
	return rtrim( $text ) . "\n不想再收到評價邀請：" . $optout_url;
}

/** Format an invite date for message context (Y/m/d, '' if unknown). */
function reviewcue_invite_date_label( ?string $datetime ): string {
	$ts = null !== $datetime && '' !== trim( $datetime ) ? strtotime( trim( $datetime ) . ' UTC' ) : false;
	return false === $ts ? '' : gmdate( 'Y/m/d', $ts );
}

/**
 * Replace {name} {shop} {service} {link} placeholders.
 * Unknown placeholders are left untouched.
 *
 * @param array<string,string> $vars Replacement values.
 */
function reviewcue_render_template( string $template, array $vars ): string {
	$map = [];
	foreach ( $vars as $key => $value ) {
		$map[ '{' . $key . '}' ] = $value;
	}
	return strtr( $template, $map );
}

/**
 * Verify a BookCue webhook signature.
 * BookCue signs "timestamp.body" and also sends a legacy body-only
 * signature during its transition; accept either, constant-time.
 */
function reviewcue_verify_bookcue_signature( string $secret, string $body, string $timestamp, string $signature, string $legacy_signature = '', int $now = 0, int $tolerance = 300 ): bool {
	if ( '' === $secret || ( '' === $signature && '' === $legacy_signature ) ) {
		return false;
	}
	if ( '' !== $signature && '' !== $timestamp ) {
		$ts = (int) $timestamp;
		$now = $now > 0 ? $now : time();
		if ( $ts <= 0 || abs( $now - $ts ) > $tolerance ) {
			return false;
		}
		$expected = 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
		if ( hash_equals( $expected, $signature ) ) {
			return true;
		}
	}
	if ( '' !== $legacy_signature ) {
		$expected = 'sha256=' . hash_hmac( 'sha256', $body, $secret );
		return hash_equals( $expected, $legacy_signature );
	}
	return false;
}

/** A private rating that should alert the shop promptly. */
function reviewcue_is_low_rating( ?int $rating ): bool {
	return null !== $rating && $rating >= 1 && $rating <= 3;
}

/** Normalise an email for hashing / cooldown lookups. */
function reviewcue_email_hash( string $email ): string {
	$email = strtolower( trim( $email ) );
	return '' === $email ? '' : hash( 'sha256', $email );
}

/**
 * Decide whether a new invite may be created given the last invite
 * for the same customer. Pure function for testability.
 *
 * @param int|null $last_invite_ts Unix time of the previous invite, null if none.
 * @param bool     $opted_out      Customer previously opted out.
 */
function reviewcue_cooldown_allows( ?int $last_invite_ts, int $cooldown_days, int $now, bool $opted_out, bool $force = false ): bool {
	if ( $opted_out && ! $force ) {
		return false;
	}
	if ( $force || null === $last_invite_ts || $cooldown_days <= 0 ) {
		return true;
	}
	return ( $now - $last_invite_ts ) >= $cooldown_days * 86400;
}


/**
 * Namespace an external uid exactly the way BookCue does
 * (BookingService::namespaced_uid): prefix "source:" only when a
 * source is given and the uid has no colon yet. The resulting
 * string must be identical across BookCue and Review Cue.
 */
function reviewcue_namespaced_uid( string $uid, string $source = '' ): string {
	$uid = trim( $uid );
	if ( '' === $uid ) {
		return '';
	}
	$source = function_exists( 'sanitize_key' ) ? sanitize_key( $source ) : strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '', $source ) );
	if ( '' !== $source && ! str_contains( $uid, ':' ) ) {
		$uid = $source . ':' . $uid;
	}
	return $uid;
}

/** Raw uid part after a known namespace prefix. */
function reviewcue_raw_uid( string $external_uid ): string {
	foreach ( [ 'line:' ] as $prefix ) {
		if ( str_starts_with( $external_uid, $prefix ) ) {
			return substr( $external_uid, strlen( $prefix ) );
		}
	}
	return $external_uid;
}
