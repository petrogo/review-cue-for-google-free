<?php
/**
 * Repository: ALL new-code queries go through here, forced tenant scope.
 *
 * Every method takes the tenant from the injected ReviewCue_Tenant_Context;
 * callers cannot pass a tenant_id (any tenant_id in $data is overwritten).
 * The only tenant-less table is tenant_mappings (it *resolves* tenants),
 * exposed via find_tenant_mapping() with provider+environment scoping.
 *
 * $wpdb is injected (not global) so tests can use an in-memory fake.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Repository {

	/** @var object wpdb-like: prepare/insert/update/get_row/get_results/get_var/query, insert_id, last_error, prefix */
	private $wpdb;
	private ReviewCue_Tenant_Context $tenant;
	private string $prefix;

	public function __construct( $wpdb, ReviewCue_Tenant_Context $tenant ) {
		$this->wpdb   = $wpdb;
		$this->tenant = $tenant;
		$this->prefix = (string) ( $wpdb->prefix ?? 'wp_' );
	}

	public function tenant(): ReviewCue_Tenant_Context {
		return $this->tenant;
	}

	public function table( string $logical ): string {
		return ReviewCue_Schema::table_name( $this->prefix, $logical );
	}

	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	private function is_duplicate_error(): bool {
		$error = (string) ( $this->wpdb->last_error ?? '' );
		return str_contains( $error, 'Duplicate entry' )
			|| str_contains( $error, 'UNIQUE constraint failed' )
			|| str_contains( $error, 'duplicate key' );
	}

	/**
	 * Insert with tenant forced. Returns new id, or null on failure;
	 * check was_duplicate() to distinguish unique-conflict (re-read winner).
	 *
	 * @param array<string,mixed> $data
	 */
	private bool $last_was_duplicate = false;

	public function was_duplicate(): bool {
		return $this->last_was_duplicate;
	}

	/** @param array<string,mixed> $data */
	private function insert_tenant_row( string $logical, array $data ): ?int {
		$data['tenant_id'] = $this->tenant->tenant_id();
		$data['created_at'] ??= self::now();
		if ( in_array( $logical, [ 'canonical_services', 'source_mappings', 'invites', 'source_events', 'delivery_jobs', 'delivery_attempts', 'feedback', 'tenant_mappings' ], true ) ) {
			$data['updated_at'] ??= $data['created_at'];
		}
		$ok = $this->wpdb->insert( $this->table( $logical ), $data );
		$this->last_was_duplicate = ! $ok && $this->is_duplicate_error();
		return $ok ? (int) $this->wpdb->insert_id : null;
	}

	/** @return array<string,mixed>|null */
	private function get_row( string $sql, array $args ): ?array {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Callers pass placeholder SQL interpolating only internal table/column names; all values are bound via prepare() here. Sniffs do not recognise $this->wpdb->prepare().
		$row = $this->wpdb->get_row( $this->wpdb->prepare( $sql, ...$args ), defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		return is_array( $row ) ? $row : null;
	}

	// ---------------------------------------------------------------
	// Canonical services & source mappings
	// ---------------------------------------------------------------

	/** @param array<string,mixed> $data */
	public function insert_canonical( array $data ): ?int {
		return $this->insert_tenant_row( 'canonical_services', $data );
	}

	/** @return array<string,mixed>|null */
	public function find_canonical( string $canonical_service_id ): ?array {
		return $this->get_row(
			"SELECT * FROM {$this->table('canonical_services')} WHERE tenant_id = %d AND canonical_service_id = %s LIMIT 1",
			[ $this->tenant->tenant_id(), $canonical_service_id ]
		);
	}

	/** @param array<string,mixed> $data */
	public function insert_mapping( array $data ): ?int {
		return $this->insert_tenant_row( 'source_mappings', $data );
	}

	/** @return array<string,mixed>|null */
	public function find_mapping( string $system, string $type, string $entity_id ): ?array {
		return $this->get_row(
			"SELECT * FROM {$this->table('source_mappings')} WHERE tenant_id = %d AND source_system = %s AND source_entity_type = %s AND source_entity_id = %s LIMIT 1",
			[ $this->tenant->tenant_id(), $system, $type, $entity_id ]
		);
	}

	/** @return array<int,array<string,mixed>> */
	public function mappings_for_canonical( string $canonical_service_id ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table('source_mappings')} WHERE tenant_id = %d AND canonical_service_id = %s",
				$this->tenant->tenant_id(),
				$canonical_service_id
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : [];
	}

	// ---------------------------------------------------------------
	// Invites
	// ---------------------------------------------------------------

	/** @param array<string,mixed> $data */
	public function insert_invite( array $data ): ?int {
		return $this->insert_tenant_row( 'invites', $data );
	}

	/** @return array<string,mixed>|null */
	public function find_invite_by_canonical( string $canonical_service_id ): ?array {
		return $this->get_row(
			"SELECT * FROM {$this->table('invites')} WHERE tenant_id = %d AND canonical_service_id = %s LIMIT 1",
			[ $this->tenant->tenant_id(), $canonical_service_id ]
		);
	}

	/** @return array<string,mixed>|null Tenant-checked fetch by id. */
	public function find_invite( int $invite_id ): ?array {
		$row = $this->get_row(
			"SELECT * FROM {$this->table('invites')} WHERE tenant_id = %d AND id = %d LIMIT 1",
			[ $this->tenant->tenant_id(), $invite_id ]
		);
		return $this->tenant->owns( $row ) ? $row : null;
	}

	/**
	 * Optimistic-lock axis transition: succeeds only if the row is still
	 * in $from at $version. Returns true when exactly one row changed.
	 */
	public function transition_invite_axis( int $invite_id, string $axis, string $from, string $to, int $version ): bool {
		$column = ReviewCue_State::INVITE_AXES[ $axis ] ?? null;
		if ( null === $column ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal axis name in a diagnostic exception message; never output to the browser (escaping belongs at output).
			throw new InvalidArgumentException( 'Unknown invite axis: ' . $axis );
		}
		ReviewCue_State::guard( $axis, $from, $to );
		// Column name comes from the whitelist above, never from input.
		$sql = "UPDATE {$this->table('invites')} SET {$column} = %s, version = version + 1, updated_at = %s"
			. " WHERE tenant_id = %d AND id = %d AND {$column} = %s AND version = %d";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values bound via prepare() placeholders; interpolated identifiers are the internal table name and a whitelisted column name. Sniffs do not recognise $this->wpdb->prepare().
		$affected = $this->wpdb->query( $this->wpdb->prepare( $sql, $to, self::now(), $this->tenant->tenant_id(), $invite_id, $from, $version ) );
		return 1 === (int) $affected;
	}

	/**
	 * Exact identity search (後台僅精確搜尋) across hash versions.
	 *
	 * @param string[] $hashes Candidate hashes (dual compare set).
	 * @return array<int,array<string,mixed>>
	 */
	public function find_invites_by_identity_hash( string $type, array $hashes, int $limit = 20 ): array {
		$column = [ 'email' => 'email_hash', 'phone' => 'phone_hash', 'uid' => 'uid_hash', 'name' => 'contact_name_hash' ][ $type ] ?? null;
		$hashes = array_values( array_filter( array_map( 'strval', $hashes ) ) );
		if ( null === $column || [] === $hashes ) {
			return [];
		}
		$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		$sql = "SELECT * FROM {$this->table('invites')} WHERE tenant_id = %d AND {$column} IN ({$placeholders}) ORDER BY id DESC LIMIT %d";
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values bound via prepare() placeholders; only the internal table name, a whitelisted column and a generated %s placeholder list are interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, $this->tenant->tenant_id(), ...array_merge( $hashes, [ max( 1, $limit ) ] ) ),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		return is_array( $rows ) ? $rows : [];
	}

	/** Legacy 1.2.3 dedupe lookup (rows not yet backfilled to canonical). */
	public function find_invite_by_dedupe_key( string $dedupe_key ): ?array {
		return $this->get_row(
			"SELECT * FROM {$this->table('invites')} WHERE tenant_id = %d AND dedupe_key = %s LIMIT 1",
			[ $this->tenant->tenant_id(), $dedupe_key ]
		);
	}

	/**
	 * Tenant-scoped field update for an invite (axis mirrors, suppression,
	 * token hash finalisation). Column whitelist — never raw input keys.
	 *
	 * @param array<string,mixed> $fields
	 */
	public function update_invite_fields( int $invite_id, array $fields ): bool {
		$allowed = [ 'status', 'invite_status', 'delivery_status', 'reminder_status',
			'feedback_status', 'consent_status', 'source_validity', 'engagement_status',
			'token_hash', 'scheduled_at', 'sent_at', 'reminder_sent_at', 'optout_at',
			'opened_at', 'clicked_google_at', 'feedback_at', 'rating', 'feedback_text',
			'feedback_contact_ok', 'delivery_confirmed_at', 'sent_channel', 'clicked_at', 'channel', 'expires_at' ];
		$sets = [];
		$args = [];
		foreach ( $fields as $column => $value ) {
			if ( ! in_array( $column, $allowed, true ) ) {
				continue;
			}
			$sets[] = "{$column} = %s";
			$args[] = $value;
		}
		if ( [] === $sets ) {
			return false;
		}
		$sets[] = 'version = version + 1';
		$sets[] = 'updated_at = %s';
		$args[] = self::now();
		$args[] = $this->tenant->tenant_id();
		$args[] = $invite_id;
		$sql = "UPDATE {$this->table('invites')} SET " . implode( ', ', $sets )
			. ' WHERE tenant_id = %d AND id = %d';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SET list built from whitelisted columns with %s placeholders; all values bound via prepare(), only the internal table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		return 1 === (int) $this->wpdb->query( $this->wpdb->prepare( $sql, ...$args ) );
	}

	/** @param array<string,mixed> $fields */
	public function update_canonical_fields( string $canonical_service_id, array $fields ): bool {
		$allowed = [ 'source_validity', 'service_name', 'store_id', 'completed_at' ];
		$sets = [];
		$args = [];
		foreach ( $fields as $column => $value ) {
			if ( ! in_array( $column, $allowed, true ) ) {
				continue;
			}
			$sets[] = "{$column} = %s";
			$args[] = $value;
		}
		if ( [] === $sets ) {
			return false;
		}
		$sets[] = 'updated_at = %s';
		$args[] = self::now();
		$args[] = $this->tenant->tenant_id();
		$args[] = $canonical_service_id;
		$sql = "UPDATE {$this->table('canonical_services')} SET " . implode( ', ', $sets )
			. ' WHERE tenant_id = %d AND canonical_service_id = %s';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SET list built from whitelisted columns with %s placeholders; all values bound via prepare(), only the internal table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		return 1 === (int) $this->wpdb->query( $this->wpdb->prepare( $sql, ...$args ) );
	}

	/**
	 * Suppress still-queued jobs for an invite (refund/optout).
	 * $channel '' = all channels (global); 'line'/'email' suppresses
	 * only that channel's jobs (scoped opt-out).
	 */
	public function suppress_queued_jobs( int $invite_id, string $channel = '' ): int {
		$sql  = "UPDATE {$this->table('delivery_jobs')} SET status = 'suppressed', version = version + 1, updated_at = %s"
			. " WHERE tenant_id = %d AND invite_id = %d AND status = 'queued'";
		$args = [ self::now(), $this->tenant->tenant_id(), $invite_id ];
		if ( in_array( $channel, [ 'line', 'email' ], true ) ) {
			$sql   .= ' AND channel = %s';
			$args[] = $channel;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values bound via prepare() placeholders; only the internal table name is interpolated and the optional clause is a fixed string with its own placeholder. Sniffs do not recognise $this->wpdb->prepare().
		return (int) $this->wpdb->query( $this->wpdb->prepare( $sql, ...$args ) );
	}

	/**
	 * Public-token lookup by hash only (Stage 4). The raw token is
	 * never stored, logged or queried; tenant scope is forced so a
	 * token from another tenant resolves to nothing.
	 *
	 * @return array<string,mixed>|null
	 */
	public function find_invite_by_token_hash( string $token_hash ): ?array {
		if ( '' === $token_hash ) {
			return null;
		}
		$row = $this->get_row(
			"SELECT * FROM {$this->table('invites')} WHERE tenant_id = %d AND token_hash = %s LIMIT 1",
			[ $this->tenant->tenant_id(), $token_hash ]
		);
		return $this->tenant->owns( $row ) ? $row : null;
	}

	/**
	 * Exact booking_ref search (admin 後台僅精確搜尋).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function find_invites_by_booking_ref( string $booking_ref, int $limit = 20 ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table('invites')} WHERE tenant_id = %d AND booking_ref = %s ORDER BY id DESC LIMIT %d",
				$this->tenant->tenant_id(),
				$booking_ref,
				max( 1, $limit )
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Recent feedback invites, tenant-scoped (admin list).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function recent_feedback_invites( int $limit = 20 ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table('invites')} WHERE tenant_id = %d AND feedback_at IS NOT NULL ORDER BY feedback_at DESC LIMIT %d",
				$this->tenant->tenant_id(),
				max( 1, $limit )
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Invite funnel aggregate, tenant-scoped (stats API, Stage 4:
	 * previously the plugin queried without a tenant filter).
	 *
	 * @return array<string,mixed>
	 */
	public function invite_stats( string $since ): array {
		$row = $this->get_row(
			"SELECT COUNT(*) AS invites,"
			. ' SUM(sent_at IS NOT NULL) AS sent,'
			. ' SUM(opened_at IS NOT NULL) AS opened,'
			. ' SUM(clicked_google_at IS NOT NULL) AS google_clicks,'
			. ' SUM(feedback_at IS NOT NULL) AS feedback,'
			. ' SUM(rating IS NOT NULL AND rating <= 3) AS low_ratings,'
			. " AVG(rating) AS avg_rating FROM {$this->table('invites')}"
			. ' WHERE tenant_id = %d AND created_at >= %s AND source <> \'wizard_test\'',
			[ $this->tenant->tenant_id(), $since ]
		);
		return is_array( $row ) ? $row : [];
	}

	/**
	 * Consent records for identity hashes (append-only audit trail).
	 *
	 * @param string[] $hashes
	 * @return array<int,array<string,mixed>>
	 */
	public function consent_records_for( array $hashes ): array {
		$hashes = array_values( array_filter( array_map( 'strval', $hashes ) ) );
		if ( [] === $hashes ) {
			return [];
		}
		$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Values bound via prepare() placeholders; only the internal table name and a generated %s placeholder list are interpolated (placeholder/arg counts match at runtime). Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table('consent_records')} WHERE tenant_id = %d AND identity_hash IN ({$placeholders}) ORDER BY id ASC",
				$this->tenant->tenant_id(),
				...$hashes
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return is_array( $rows ) ? $rows : [];
	}

	/** @return array<int,array<string,mixed>> */
	public function jobs_for_invite( int $invite_id ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table('delivery_jobs')} WHERE tenant_id = %d AND invite_id = %d ORDER BY id ASC",
				$this->tenant->tenant_id(),
				$invite_id
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Latest invite for an identity (cooldown basis), dual hash versions.
	 *
	 * @param string[] $hashes
	 * @return array<string,mixed>|null
	 */
	public function latest_invite_by_identity( string $type, array $hashes ): ?array {
		$rows = $this->find_invites_by_identity_hash( $type, $hashes, 1 );
		return $rows[0] ?? null;
	}

	/** Legacy optout marker on invites (1.2.3 optout_at), by identity hashes. */
	public function has_legacy_optout( string $type, array $hashes ): bool {
		$column = [ 'email' => 'email_hash', 'uid' => 'uid_hash' ][ $type ] ?? null;
		$hashes = array_values( array_filter( array_map( 'strval', $hashes ) ) );
		if ( null === $column || [] === $hashes ) {
			return false;
		}
		$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		$sql = "SELECT COUNT(*) FROM {$this->table('invites')} WHERE tenant_id = %d AND {$column} IN ({$placeholders}) AND optout_at IS NOT NULL";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values bound via prepare() placeholders; only the internal table name, a whitelisted column and a generated %s placeholder list are interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$count = $this->wpdb->get_var( $this->wpdb->prepare( $sql, $this->tenant->tenant_id(), ...$hashes ) );
		return (int) $count > 0;
	}

	// ---------------------------------------------------------------
	// Source events (inbox)
	// ---------------------------------------------------------------

	/** @param array<string,mixed> $data */
	public function insert_source_event( array $data ): ?int {
		$data['received_at'] ??= self::now();
		return $this->insert_tenant_row( 'source_events', $data );
	}

	/** @return array<string,mixed>|null */
	public function find_source_event( string $system, string $event_id ): ?array {
		return $this->get_row(
			"SELECT * FROM {$this->table('source_events')} WHERE tenant_id = %d AND source_system = %s AND event_id = %s LIMIT 1",
			[ $this->tenant->tenant_id(), $system, $event_id ]
		);
	}

	public function update_source_event_status( int $id, string $from, string $to, string $error_code = '' ): bool {
		ReviewCue_State::guard( 'source_event', $from, $to );
		$sql = "UPDATE {$this->table('source_events')} SET status = %s, error_code = %s, processed_at = %s, updated_at = %s"
			. ' WHERE tenant_id = %d AND id = %d AND status = %s';
		$processed_at = in_array( $to, [ 'processed', 'failed' ], true ) ? self::now() : null;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$affected = $this->wpdb->query( $this->wpdb->prepare( $sql, $to, $error_code, $processed_at, self::now(), $this->tenant->tenant_id(), $id, $from ) );
		return 1 === (int) $affected;
	}

	/**
	 * Inbox result write with status guard (processing -> processed /
	 * needs_mapping / failed), storing the replay response snapshot.
	 *
	 * @param array<string,mixed>|null $response
	 */
	public function update_source_event_result( int $id, string $from, string $to, string $error_code = '', ?array $response = null, ?int $invite_id = null ): bool {
		ReviewCue_State::guard( 'source_event', $from, $to );
		$sql = "UPDATE {$this->table('source_events')} SET status = %s, error_code = %s,"
			. ' invite_id = %s, response_snapshot = %s, processed_at = %s, updated_at = %s'
			. ' WHERE tenant_id = %d AND id = %d AND status = %s';
		$processed_at = in_array( $to, [ 'processed', 'failed' ], true ) ? self::now() : null;
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$affected = $this->wpdb->query( $this->wpdb->prepare(
			$sql,
			$to,
			$error_code,
			$invite_id,
			null === $response ? null : (string) json_encode( $response, JSON_UNESCAPED_UNICODE ),
			$processed_at,
			self::now(),
			$this->tenant->tenant_id(),
			$id,
			$from
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		return 1 === (int) $affected;
	}

	/** needs_mapping queue (待對帳), oldest first. @return array<int,array<string,mixed>> */
	public function needs_mapping_events( int $limit = 50 ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table('source_events')} WHERE tenant_id = %d AND status = 'needs_mapping' ORDER BY id ASC LIMIT %d",
				$this->tenant->tenant_id(),
				max( 1, $limit )
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : [];
	}

	// ---------------------------------------------------------------
	// Manual idempotency
	// ---------------------------------------------------------------

	/** @param array<string,mixed> $data */
	public function insert_manual_idempotency( array $data ): ?int {
		return $this->insert_tenant_row( 'manual_idempotency', $data );
	}

	/** @return array<string,mixed>|null */
	public function find_manual_idempotency( string $key ): ?array {
		return $this->get_row(
			"SELECT * FROM {$this->table('manual_idempotency')} WHERE tenant_id = %d AND idempotency_key = %s LIMIT 1",
			[ $this->tenant->tenant_id(), $key ]
		);
	}

	/** @param array<string,mixed> $response */
	public function update_manual_idempotency_result( string $key, array $response, ?int $invite_id = null ): bool {
		$sql = "UPDATE {$this->table('manual_idempotency')} SET response_snapshot = %s, invite_id = %s"
			. ' WHERE tenant_id = %d AND idempotency_key = %s';
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$affected = $this->wpdb->query( $this->wpdb->prepare(
			$sql,
			(string) json_encode( $response, JSON_UNESCAPED_UNICODE ),
			$invite_id,
			$this->tenant->tenant_id(),
			$key
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		return 1 === (int) $affected;
	}

	// ---------------------------------------------------------------
	// Delivery jobs & attempts
	// ---------------------------------------------------------------

	/** @param array<string,mixed> $data */
	public function insert_job( array $data ): ?int {
		$data['run_at'] ??= self::now();
		return $this->insert_tenant_row( 'delivery_jobs', $data );
	}

	/** @return array<string,mixed>|null */
	public function find_job( int $invite_id, string $job_type, string $channel ): ?array {
		return $this->get_row(
			"SELECT * FROM {$this->table('delivery_jobs')} WHERE tenant_id = %d AND invite_id = %d AND job_type = %s AND channel = %s LIMIT 1",
			[ $this->tenant->tenant_id(), $invite_id, $job_type, $channel ]
		);
	}

	/**
	 * Optimistic-lock job claim (WP-Cron 搶 job): UPDATE WHERE status/version,
	 * affected_rows=1 wins. Returns true for the winner only.
	 */
	public function claim_job( int $job_id, int $version, string $locked_by, int $lease_minutes ): bool {
		$sql = "UPDATE {$this->table('delivery_jobs')} SET status = 'running', version = version + 1,"
			. ' locked_by = %s, locked_until = %s, updated_at = %s'
			. " WHERE tenant_id = %d AND id = %d AND status = 'queued' AND version = %d";
		$until = gmdate( 'Y-m-d H:i:s', time() + max( 1, $lease_minutes ) * 60 );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$affected = $this->wpdb->query( $this->wpdb->prepare( $sql, $locked_by, $until, self::now(), $this->tenant->tenant_id(), $job_id, $version ) );
		return 1 === (int) $affected;
	}

	/** @param array<string,mixed> $data */
	public function insert_attempt( array $data ): ?int {
		return $this->insert_tenant_row( 'delivery_attempts', $data );
	}

	/** @return array<string,mixed>|null */
	public function find_attempt_by_provider_message( string $provider_message_id ): ?array {
		return $this->get_row(
			"SELECT * FROM {$this->table('delivery_attempts')} WHERE tenant_id = %d AND provider_message_id = %s LIMIT 1",
			[ $this->tenant->tenant_id(), $provider_message_id ]
		);
	}

	// ---------------------------------------------------------------
	// Feedback / optouts / consent
	// ---------------------------------------------------------------

	/** @param array<string,mixed> $data */
	public function insert_feedback( array $data ): ?int {
		return $this->insert_tenant_row( 'feedback', $data );
	}

	/** @return array<string,mixed>|null */
	public function find_feedback( int $invite_id ): ?array {
		return $this->get_row(
			"SELECT * FROM {$this->table('feedback')} WHERE tenant_id = %d AND invite_id = %d LIMIT 1",
			[ $this->tenant->tenant_id(), $invite_id ]
		);
	}

	/** @param array<string,mixed> $data */
	public function insert_optout( array $data ): ?int {
		return $this->insert_tenant_row( 'optouts', $data );
	}

	/**
	 * Optout lookup across hash versions; global scope wins.
	 *
	 * @param string[] $hashes
	 * @return array<int,array<string,mixed>>
	 */
	public function find_optouts( array $hashes ): array {
		$hashes = array_values( array_filter( array_map( 'strval', $hashes ) ) );
		if ( [] === $hashes ) {
			return [];
		}
		$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		$sql = "SELECT * FROM {$this->table('optouts')} WHERE tenant_id = %d AND identity_hash IN ({$placeholders})";
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Values bound via prepare() placeholders; only the internal table name and a generated %s placeholder list are interpolated (placeholder/arg counts match at runtime). Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, $this->tenant->tenant_id(), ...$hashes ),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $rows ) ? $rows : [];
	}

	/** Append-only. @param array<string,mixed> $data */
	public function insert_consent_record( array $data ): ?int {
		return $this->insert_tenant_row( 'consent_records', $data );
	}

	// ---------------------------------------------------------------
	// Outbox / audit (append-only; written in the same transaction by callers)
	// ---------------------------------------------------------------

	/** @param array<string,mixed> $data */
	public function insert_outbox_event( array $data ): ?int {
		return $this->insert_tenant_row( 'outbox_events', $data );
	}

	/** @param array<string,mixed> $data */
	public function insert_audit_log( array $data ): ?int {
		return $this->insert_tenant_row( 'audit_logs', $data );
	}

	// ---------------------------------------------------------------
	// Tenant mappings (resolves tenants; scoped by provider+environment)
	// ---------------------------------------------------------------

	/** @return array<string,mixed>|null */
	public function find_tenant_mapping( string $provider, string $environment, string $external_tenant_id ): ?array {
		return $this->get_row(
			"SELECT * FROM {$this->table('tenant_mappings')} WHERE provider = %s AND environment = %s AND external_tenant_id = %s LIMIT 1",
			[ $provider, $environment, $external_tenant_id ]
		);
	}

	
	
	/**
	 * Recent audit rows for the given actions across tenants (admin
	 * audit history; caller must be manage_options).
	 *
	 * @param string[] $actions
	 * @return array<int,array<string,mixed>>
	 */
	public function recent_audit_actions( array $actions, int $limit = 20 ): array {
		$actions = array_values( array_filter( array_map( 'strval', $actions ) ) );
		if ( [] === $actions ) {
			return [];
		}
		$placeholders = implode( ',', array_fill( 0, count( $actions ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Values bound via prepare(); placeholders built from count only, internal table name.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table('audit_logs')} WHERE action IN ({$placeholders}) ORDER BY id DESC LIMIT %d",
				...array_merge( $actions, [ max( 1, min( 100, $limit ) ) ] )
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return is_array( $rows ) ? $rows : [];
	}

	// ---------------------------------------------------------------
	// Reviews
	// ---------------------------------------------------------------

	/** @return array<string,mixed>|null */
	public function find_review( string $google_review_id ): ?array {
		return $this->get_row(
			"SELECT * FROM {$this->table('reviews')} WHERE tenant_id = %d AND google_review_id = %s LIMIT 1",
			[ $this->tenant->tenant_id(), $google_review_id ]
		);
	}

	// ---------------------------------------------------------------
	// Stage 3 delivery governance queries
	// ---------------------------------------------------------------

	/** @return array<string,mixed>|null */
	public function find_job_by_id( int $job_id ): ?array {
		$row = $this->get_row(
			"SELECT * FROM {$this->table('delivery_jobs')} WHERE tenant_id = %d AND id = %d LIMIT 1",
			[ $this->tenant->tenant_id(), $job_id ]
		);
		return $this->tenant->owns( $row ) ? $row : null;
	}

	/** Due queued jobs, oldest first. @return array<int,array<string,mixed>> */
	public function due_jobs( string $now, int $limit ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table('delivery_jobs')} WHERE tenant_id = %d AND status = 'queued' AND run_at <= %s ORDER BY run_at ASC, id ASC LIMIT %d",
				$this->tenant->tenant_id(),
				$now,
				max( 1, $limit )
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Optimistic-lock job field update. $from_statuses guards the current
	 * status; version must still match. Returns true for the winner only.
	 *
	 * @param string[] $from_statuses
	 * @param array<string,mixed> $fields
	 */
	public function update_job_fields( int $job_id, array $from_statuses, int $version, array $fields ): bool {
		$allowed = [ 'status', 'run_at', 'attempt_count', 'locked_by', 'locked_until', 'last_error', 'channel' ];
		$sets = [];
		$args = [];
		foreach ( $fields as $column => $value ) {
			if ( ! in_array( $column, $allowed, true ) ) {
				continue;
			}
			$sets[] = "{$column} = %s";
			$args[] = $value;
		}
		if ( [] === $sets || [] === $from_statuses ) {
			return false;
		}
		$sets[] = 'version = version + 1';
		$sets[] = 'updated_at = %s';
		$args[] = self::now();
		$args[] = $this->tenant->tenant_id();
		$args[] = $job_id;
		$placeholders = implode( ',', array_fill( 0, count( $from_statuses ), '%s' ) );
		foreach ( $from_statuses as $status ) {
			$args[] = $status;
		}
		$args[] = $version;
		$sql = "UPDATE {$this->table('delivery_jobs')} SET " . implode( ', ', $sets )
			. " WHERE tenant_id = %d AND id = %d AND status IN ({$placeholders}) AND version = %d";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SET list built from whitelisted columns with %s placeholders and a generated %s IN-list; all values bound via prepare(), only the internal table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		return 1 === (int) $this->wpdb->query( $this->wpdb->prepare( $sql, ...$args ) );
	}

	/** @return array<int,array<string,mixed>> */
	public function attempts_for_job( int $job_id ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table('delivery_attempts')} WHERE tenant_id = %d AND job_id = %d ORDER BY attempt_no ASC",
				$this->tenant->tenant_id(),
				$job_id
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : [];
	}

	/** @return array<int,array<string,mixed>> Attempts for an invite, newest first. */
	public function attempts_for_invite( int $invite_id, string $channel = '' ): array {
		$sql = "SELECT a.*, j.job_type FROM {$this->table('delivery_attempts')} a"
			. " JOIN {$this->table('delivery_jobs')} j ON j.id = a.job_id AND j.tenant_id = a.tenant_id"
			. ' WHERE a.tenant_id = %d AND a.invite_id = %d';
		$args = [ $this->tenant->tenant_id(), $invite_id ];
		if ( '' !== $channel ) {
			$sql .= ' AND a.channel = %s';
			$args[] = $channel;
		}
		$sql .= ' ORDER BY a.id DESC';
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values bound via prepare() placeholders; only internal allowlisted table names are interpolated and the optional clause is a fixed string with its own placeholder. Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, ...$args ),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		return is_array( $rows ) ? $rows : [];
	}

	/** @return array<string,mixed>|null */
	public function find_attempt_by_request_id( string $request_id ): ?array {
		if ( '' === $request_id ) {
			return null;
		}
		return $this->get_row(
			"SELECT * FROM {$this->table('delivery_attempts')} WHERE tenant_id = %d AND request_id = %s LIMIT 1",
			[ $this->tenant->tenant_id(), $request_id ]
		);
	}

	/** @return array<string,mixed>|null */
	public function find_attempt_by_id( int $attempt_id ): ?array {
		$row = $this->get_row(
			"SELECT * FROM {$this->table('delivery_attempts')} WHERE tenant_id = %d AND id = %d LIMIT 1",
			[ $this->tenant->tenant_id(), $attempt_id ]
		);
		return $this->tenant->owns( $row ) ? $row : null;
	}

	/**
	 * Monotonic attempt transition: guarded by current state, state
	 * machine checked. Returns true only when this call moved the row.
	 *
	 * @param array<string,mixed> $fields provider_message_id|error_code|evidence|send_lock_at
	 * @param array<string,mixed> $context evidence|reconciliation for unknown exits.
	 */
	public function transition_attempt( int $attempt_id, string $from, string $to, array $fields = [], array $context = [] ): bool {
		if ( $from !== $to ) {
			ReviewCue_State::guard( 'attempt', $from, $to, $context );
		}
		$allowed = [ 'provider_message_id', 'error_code', 'evidence', 'send_lock_at' ];
		$sets = [ 'state = %s' ];
		$args = [ $to ];
		foreach ( $fields as $column => $value ) {
			if ( ! in_array( $column, $allowed, true ) ) {
				continue;
			}
			$sets[] = "{$column} = %s";
			$args[] = $value;
		}
		$sets[] = 'updated_at = %s';
		$args[] = self::now();
		$args[] = $this->tenant->tenant_id();
		$args[] = $attempt_id;
		$args[] = $from;
		$sql = "UPDATE {$this->table('delivery_attempts')} SET " . implode( ', ', $sets )
			. ' WHERE tenant_id = %d AND id = %d AND state = %s';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SET list built from whitelisted columns with %s placeholders; all values bound via prepare(), only the internal table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		return 1 === (int) $this->wpdb->query( $this->wpdb->prepare( $sql, ...$args ) );
	}

	/** Running jobs whose lease expired (worker died mid-flight). @return array<int,array<string,mixed>> */
	public function stale_running_jobs( string $now, int $limit = 50 ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table('delivery_jobs')} WHERE tenant_id = %d AND status = 'running' AND (locked_until IS NULL OR locked_until <= %s) ORDER BY id ASC LIMIT %d",
				$this->tenant->tenant_id(),
				$now,
				max( 1, $limit )
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : [];
	}

	/** In-flight attempts (queued with send lock / accepted / unknown) older than $cutoff. @return array<int,array<string,mixed>> */
	public function inflight_attempts( string $cutoff, int $limit = 50 ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table('delivery_attempts')} WHERE tenant_id = %d AND state IN ('queued','accepted','unknown') AND updated_at <= %s ORDER BY id ASC LIMIT %d",
				$this->tenant->tenant_id(),
				$cutoff,
				max( 1, $limit )
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : [];
	}

	/** Backlog: due queued count + oldest run_at. @return array{count:int,oldest_run_at:?string} */
	public function backlog( string $now ): array {
		$row = $this->get_row(
			"SELECT COUNT(*) AS c, MIN(run_at) AS oldest FROM {$this->table('delivery_jobs')} WHERE tenant_id = %d AND status = 'queued' AND run_at <= %s",
			[ $this->tenant->tenant_id(), $now ]
		);
		return [
			'count'         => (int) ( $row['c'] ?? 0 ),
			'oldest_run_at' => isset( $row['oldest'] ) && '' !== (string) $row['oldest'] ? (string) $row['oldest'] : null,
		];
	}

	/**
	 * Sent vs delivered kept separate (sent = provider accepted).
	 * Distinct invites per state bucket.
	 *
	 * @return array<string,int>
	 */
	public function delivery_stats(): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT a.state, COUNT(DISTINCT a.invite_id) AS invites, COUNT(*) AS attempts FROM {$this->table('delivery_attempts')} a LEFT JOIN {$this->table('invites')} i ON i.id = a.invite_id AND i.tenant_id = a.tenant_id WHERE a.tenant_id = %d AND (i.source IS NULL OR i.source <> 'wizard_test') GROUP BY a.state",
				$this->tenant->tenant_id()
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$stats = [ 'accepted' => 0, 'delivered' => 0, 'failed' => 0, 'unknown' => 0, 'suppressed' => 0, 'queued' => 0 ];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$state = (string) ( $row['state'] ?? '' );
			if ( isset( $stats[ $state ] ) ) {
				$stats[ $state ] = (int) $row['invites'];
			}
		}
		$stats['sent'] = $stats['accepted'] + $stats['delivered'];
		return $stats;
	}

	
	/**
	 * Sent invites that may still need a reminder job (engine creates the
	 * job; stop conditions are re-checked at execution).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function reminder_candidates( int $limit = 100 ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table('invites')} WHERE tenant_id = %d AND sent_at IS NOT NULL AND reminder_sent_at IS NULL"
				. " AND (reminder_status IS NULL OR reminder_status IN ('scheduled','none'))"
				. ' ORDER BY id ASC LIMIT %d',
				$this->tenant->tenant_id(),
				max( 1, $limit )
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Legacy 1.2.3 scheduled invites with no initial job yet (adoption:
	 * engine creates the job so old/new paths never double-send).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function legacy_due_invites( string $now, int $limit = 100 ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare() placeholders; only internal allowlisted table names are interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT i.* FROM {$this->table('invites')} i"
				. " LEFT JOIN {$this->table('delivery_jobs')} j ON j.tenant_id = i.tenant_id AND j.invite_id = i.id AND j.job_type = 'initial'"
				. " WHERE i.tenant_id = %d AND i.sent_at IS NULL AND j.id IS NULL"
				. " AND (i.status IN ('scheduled','created') OR i.invite_status IN ('scheduled','eligible'))"
				. ' AND (i.scheduled_at IS NULL OR i.scheduled_at <= %s)'
				. ' ORDER BY i.id ASC LIMIT %d',
				$this->tenant->tenant_id(),
				$now,
				max( 1, $limit )
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : [];
	}

	/** Count audit rows for an action (alert de-duplication / tests). */
	public function audit_count( string $action ): int {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table('audit_logs')} WHERE tenant_id = %d AND action = %s",
				$this->tenant->tenant_id(),
				$action
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $count;
	}

	// ---------------------------------------------------------------
	// Transactions (best-effort; MyISAM/no-transaction hosts degrade safely)
	// ---------------------------------------------------------------

	public function begin(): void {
		$this->wpdb->query( 'START TRANSACTION' );
	}

	public function commit(): void {
		$this->wpdb->query( 'COMMIT' );
	}

	public function rollback(): void {
		$this->wpdb->query( 'ROLLBACK' );
	}
}
