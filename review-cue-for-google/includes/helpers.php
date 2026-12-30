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
