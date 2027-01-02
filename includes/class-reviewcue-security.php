<?php
/**
 * Stage 4 admin security: capability matrix, PII masking, exact search,
 * secret-field inventory.
 *
 * Capability model (slim spec 安全/權限):
 * - manage_options (site admin): everything, incl. settings + secrets.
 * - reviewcue_manager: view invites/feedback + exact search (PII masked
 *   by default, configurable), manual invite / resend / reply / sync.
 *   Managers can NEVER change settings or secrets.
 * Sensitive operations (API key generate, webhook secret regenerate,
 * settings save) additionally require nonce + explicit second
 * confirmation (configurable, default on — 儘量寬鬆 but safe default).
 *
 * Secrets are encrypted at rest and never rendered back into HTML:
 * forms show only "已設定（留空不變更）" placeholders with empty values.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Security {

	public const MANAGER_CAP = 'reviewcue_manager';

	/** Settings keys that hold secrets: encrypt at rest, never echo. */
	public const SECRET_KEYS = [
		'feedback_webhook_secret',
		'webhook_secret',
		'places_api_key',
		'gbp_client_secret',
		'gbp_refresh_token',
		'beauty_ops_api_key',
		'provisioning_secret',
	];

	/** Actions requiring nonce + second confirmation. */
	public const SENSITIVE_ACTIONS = [
		'reviewcue_save_settings',
		'reviewcue_generate_api_key',
		'reviewcue_regenerate_webhook_secret',
	];

	/**
	 * Capability matrix: action => allowed capability tiers.
	 * 'admin' = manage_options, 'manager' = reviewcue_manager.
	 *
	 * @return array<string,string[]>
	 */
	public static function capability_matrix(): array {
		return [
			'view_dashboard'        => [ 'admin', 'manager' ],
			'view_invites'          => [ 'admin', 'manager' ],
			'view_feedback'         => [ 'admin', 'manager' ],
			'exact_search'          => [ 'admin', 'manager' ],
			'manual_invite'         => [ 'admin', 'manager' ],
			'manual_resend'         => [ 'admin', 'manager' ],
			'manual_review'         => [ 'admin', 'manager' ],
			'reply_review'          => [ 'admin', 'manager' ],
			'qr_stand'              => [ 'admin', 'manager' ],
			'save_settings'         => [ 'admin' ],
			'generate_api_key'      => [ 'admin' ],
			'regenerate_secret'     => [ 'admin' ],
			'view_secrets'          => [], // Nobody: secrets never render.
			'view_pii_unmasked'     => [ 'admin' ],
			// Stage 6 six zones.
			'view_reconciliation'   => [ 'admin', 'manager' ],
			'resolve_reconciliation' => [ 'admin', 'manager' ],
			'cancel_invite'         => [ 'admin', 'manager' ],
			'view_display'          => [ 'admin', 'manager' ],
			'export_data'           => [ 'admin' ],
			'uninstall_settings'    => [ 'admin' ],
			// Quick-start wizard + SaaS tenant switcher.
			'wizard_google'         => [ 'admin' ],
			'wizard_test_invite'    => [ 'admin', 'manager' ],
		];
	}

	/** @param string[] $tiers Capability tiers the user holds. */
	public static function can( array $tiers, string $action ): bool {
		$allowed = self::capability_matrix()[ $action ] ?? [];
		return [] !== array_intersect( $tiers, $allowed );
	}

	// ------------------------------------------------------------------
	// PII masking (manager view; admin sees full values)
	// ------------------------------------------------------------------

	public static function mask_email( string $email ): string {
		$email = trim( $email );
		if ( '' === $email || ! str_contains( $email, '@' ) ) {
			return '' === $email ? '' : '•••';
		}
		[ $local, $domain ] = explode( '@', $email, 2 );
		$head = mb_substr( $local, 0, 1 );
		return $head . '•••@' . $domain;
	}

	public static function mask_phone( string $phone ): string {
		$digits = preg_replace( '/\D+/', '', $phone ) ?? '';
		if ( strlen( $digits ) < 4 ) {
			return '' === trim( $phone ) ? '' : '•••';
		}
		return '•••' . substr( $digits, -3 );
	}

	public static function mask_name( string $name ): string {
		$name = trim( $name );
		if ( '' === $name ) {
			return '';
		}
		return mb_substr( $name, 0, 1 ) . '••';
	}

	/**
	 * Mask PII fields on a hydrated invite row for display.
	 * $unmasked=true (admin, or manager masking disabled by config)
	 * returns the row unchanged.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	public static function mask_invite( array $row, bool $unmasked ): array {
		if ( $unmasked ) {
			return $row;
		}
		$row['contact_name'] = self::mask_name( (string) ( $row['contact_name'] ?? '' ) );
		$row['email']        = self::mask_email( (string) ( $row['email'] ?? '' ) );
		$row['phone']        = self::mask_phone( (string) ( $row['phone'] ?? '' ) );
		$row['external_uid'] = '' === trim( (string) ( $row['external_uid'] ?? '' ) ) ? '' : '•••';
		return $row;
	}

	// ------------------------------------------------------------------
	// Exact-match search (後台僅精確搜尋; no LIKE scans over PII)
	// ------------------------------------------------------------------

	/**
	 * Detect the search type from the query shape (configurable
	 * override via $type): email / phone / name / booking_ref.
	 */
	public static function detect_search_type( string $query ): string {
		$query = trim( $query );
		if ( str_contains( $query, '@' ) ) {
			return 'email';
		}
		$digits = preg_replace( '/[\s\-()]+/', '', $query ) ?? '';
		if ( preg_match( '/^\+?\d{7,15}$/', $digits ) ) {
			return 'phone';
		}
		return 'name';
	}

	/**
	 * Exact search within the tenant. Email/phone/name go through the
	 * HMAC hash columns (dual hash-version compare, plus the legacy
	 * SHA-256 email hash for un-migrated 1.2.3 rows); booking_ref is an
	 * exact column match. Partial matches never return rows.
	 *
	 * @return array<int,array<string,mixed>> Raw invite rows.
	 */
	public static function exact_search( ReviewCue_Repository $repo, ReviewCue_Crypto $crypto, string $query, string $type = '', int $limit = 20 ): array {
		$query = trim( $query );
		if ( '' === $query ) {
			return [];
		}
		$type = in_array( $type, [ 'email', 'phone', 'name', 'booking_ref' ], true )
			? $type : self::detect_search_type( $query );
		if ( 'booking_ref' === $type ) {
			return $repo->find_invites_by_booking_ref( $query, $limit );
		}
		$hashes = array_values( $crypto->hashes_for( $type, $query ) );
		if ( 'email' === $type ) {
			$hashes[] = hash( 'sha256', strtolower( $query ) ); // legacy 1.2.3
		}
		return $repo->find_invites_by_identity_hash( $type, $hashes, $limit );
	}
}
