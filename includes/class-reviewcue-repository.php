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
	 * Cancel a still-pending invite after opt-out (Yun 2027-01-01
	 * #27: invite axis stayed 'scheduled' after opt-out — only the
	 * consent/reminder axes moved, so the row looked dispatchable).
	 *
	 * Pending = unsent (no sent_at, invite axis created/eligible/
	 * scheduled/delivery_failed, delivery not accepted/delivered/
	 * unknown, no running job). Sent invites are never rewritten:
	 * their invite axis stays 'sent', only the reminder stops.
	 *
	 * Scope: global cancels every pending invite. A scoped opt-out
	 * (email/line) suppresses that channel's queued jobs and cancels
	 * only when the invite cannot proceed on another channel: its
	 * channel is the opted-out one, it has no alternative identity,
	 * or no queued job survives the suppression (a scheduled invite
	 * with no job would strand forever). An invite with a surviving
	 * alternative-channel job stays scheduled.
	 *
	 * @param array<string,mixed> $invite Fresh invite row.
	 * @return bool True when the invite was cancelled.
	 */
	public function cancel_pending_invite_for_optout( array $invite, string $scope, int $now_ts ): bool {
		$scope = in_array( $scope, [ 'line', 'email', 'global' ], true ) ? $scope : 'global';
		$invite_id = (int) ( $invite['id'] ?? 0 );
		if ( $invite_id <= 0 || ! empty( $invite['sent_at'] ) ) {
			return false;
		}
		if ( ! in_array( (string) ( $invite['invite_status'] ?? '' ), [ 'created', 'eligible', 'scheduled', 'delivery_failed' ], true )
			|| in_array( (string) ( $invite['delivery_status'] ?? '' ), [ 'accepted', 'delivered', 'unknown' ], true ) ) {
			return false;
		}
		$jobs = $this->jobs_for_invite( $invite_id );
		foreach ( $jobs as $job ) {
			if ( 'running' === (string) $job['status'] ) {
				return false; // Dispatch in flight; eligibility re-check owns it.
			}
		}
		if ( 'global' !== $scope ) {
			$this->suppress_queued_jobs( $invite_id, $scope );
			$channel = strtolower( trim( (string) ( $invite['channel'] ?? 'auto' ) ) );
			$alternative_hash = 'email' === $scope
				? trim( (string) ( $invite['uid_hash'] ?? '' ) )
				: trim( (string) ( $invite['email_hash'] ?? '' ) );
			$surviving = 0;
			foreach ( $this->jobs_for_invite( $invite_id ) as $job ) {
				if ( 'queued' === (string) $job['status'] ) {
					$surviving++;
				}
			}
			if ( $channel !== $scope && '' !== $alternative_hash && $surviving > 0 ) {
				return false; // Proceeds on the other channel.
			}
		}
		$this->suppress_queued_jobs( $invite_id );
		$fields = [
			'status'          => 'optout',
			'invite_status'   => 'cancelled',
			'reminder_status' => 'stopped',
		];
		if ( in_array( (string) ( $invite['delivery_status'] ?? 'none' ), [ 'none', 'queued' ], true ) ) {
			$fields['delivery_status'] = 'suppressed';
		}
		if ( 'global' === $scope ) {
			$fields['optout_at']      = gmdate( 'Y-m-d H:i:s', $now_ts );
			$fields['consent_status'] = 'opted_out';
		}
		return $this->update_invite_fields( $invite_id, $fields );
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
	 * Public landing token lookup across tenants (Yun 2027-01-01
	 * P0): the customer link carries no tenant, and token_hash is
	 * globally UNIQUE with a high-entropy token, so the row itself
	 * determines the tenant for everything after lookup. Scoping
	 * this to the default tenant made every non-default tenant's
	 * invite link resolve to nothing. Callers must scope all
	 * subsequent reads/writes to the returned row's tenant.
	 *
	 * @return array<string,mixed>|null
	 */
	public function find_invite_by_token_hash_any_tenant( string $token_hash ): ?array {
		if ( '' === $token_hash ) {
			return null;
		}
		return $this->get_row(
			"SELECT * FROM {$this->table('invites')} WHERE token_hash = %s LIMIT 1",
			[ $token_hash ]
		);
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
			// Open/click numerators count only after sent_at (provider
			// accepted): a queued/suppressed invite whose link was
			// opened early must not inflate open_rate/CTR; it is
			// surfaced separately as opened_unsent anomaly.
			. ' SUM(sent_at IS NOT NULL AND opened_at IS NOT NULL) AS opened,'
			. ' SUM(sent_at IS NULL AND opened_at IS NOT NULL) AS opened_unsent,'
			. ' SUM(delivery_confirmed_at IS NOT NULL) AS delivered_confirmed,'
			. ' SUM(sent_at IS NOT NULL AND opened_at IS NOT NULL AND delivery_confirmed_at IS NULL) AS opened_without_delivered_confirmation,'
			. ' SUM(sent_at IS NOT NULL AND clicked_google_at IS NOT NULL) AS google_clicks,'
			. ' SUM(sent_at IS NULL AND clicked_google_at IS NOT NULL) AS clicked_unsent,'
			. ' SUM(feedback_at IS NOT NULL) AS feedback,'
			. ' SUM(rating IS NOT NULL AND rating <= 3) AS low_ratings,'
			. " AVG(rating) AS avg_rating FROM {$this->table('invites')}"
			. ' WHERE tenant_id = %d AND created_at >= %s AND source <> \'wizard_test\'',
			[ $this->tenant->tenant_id(), $since ]
		);
		$row = is_array( $row ) ? $row : [];
		// Test invites (wizard_test) are excluded above; count them
		// separately so an opened test invite (e.g. #15) is visibly
		// accounted for instead of silently missing from stats.
		$test = $this->get_row(
			"SELECT COUNT(*) AS test_invites, SUM(opened_at IS NOT NULL) AS test_opened FROM {$this->table('invites')}"
			. ' WHERE tenant_id = %d AND created_at >= %s AND source = \'wizard_test\'',
			[ $this->tenant->tenant_id(), $since ]
		);
		$row['test_invites'] = (int) ( $test['test_invites'] ?? 0 );
		$row['test_opened']  = (int) ( $test['test_opened'] ?? 0 );
		return $row;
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
		// One disjoint bucket per invite (joint-test fix): priority
		// delivered > unknown > accepted > failed > queued >
		// suppressed, so a failed LINE attempt + accepted Email
		// fallback (or accepted + delivered attempts) is counted
		// once, never in two buckets. accepted != delivered: only a
		// delivered attempt/callback lands in delivered. Test invites
		// excluded, same scope as alerts/reconciliation.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT bucket, COUNT(*) AS invites FROM (SELECT a.invite_id, CASE MAX(CASE a.state WHEN 'delivered' THEN 5 WHEN 'unknown' THEN 4 WHEN 'accepted' THEN 3 WHEN 'failed' THEN 2 WHEN 'queued' THEN 1 ELSE 0 END) WHEN 5 THEN 'delivered' WHEN 4 THEN 'unknown' WHEN 3 THEN 'accepted' WHEN 2 THEN 'failed' WHEN 1 THEN 'queued' ELSE 'suppressed' END AS bucket FROM {$this->table('delivery_attempts')} a LEFT JOIN {$this->table('invites')} i ON i.id = a.invite_id AND i.tenant_id = a.tenant_id WHERE a.tenant_id = %d AND (i.source IS NULL OR i.source <> 'wizard_test') GROUP BY a.invite_id) per_invite GROUP BY bucket",
				$this->tenant->tenant_id()
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$stats = [ 'accepted' => 0, 'delivered' => 0, 'failed' => 0, 'unknown' => 0, 'suppressed' => 0, 'queued' => 0 ];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$state = (string) ( $row['bucket'] ?? '' );
			if ( isset( $stats[ $state ] ) ) {
				$stats[ $state ] = (int) $row['invites'];
			}
		}
		$stats['sent'] = $stats['accepted'] + $stats['delivered'];
		return $stats;
	}

	/**
	 * All-time invite reconciliation (Yun 2027-01-02: invites 16 vs
	 * buckets 10). delivery_stats buckets only cover invites WITH a
	 * delivery attempt; invites never attempted (still scheduled,
	 * suppressed/cancelled before dispatch, legacy sent) and
	 * wizard_test invites are outside them, so bucket sum alone
	 * never equals the invite total. This accounts for every row:
	 *   total = test + formal
	 *   formal = bucketed (has attempt) + no_attempt
	 *   no_attempt = scheduled + suppressed + cancelled + other
	 * Failure axes cross: failed is an attempt bucket, dead_letter
	 * is a job status, needs_mapping is source_validity — overlaps
	 * are reported explicitly instead of implying subsets.
	 *
	 * @return array<string,mixed>
	 */
	public function invite_reconciliation(): array {
		$tid     = $this->tenant->tenant_id();
		$invites = $this->table( 'invites' );
		$attempts = $this->table( 'delivery_attempts' );
		$jobs    = $this->table( 'delivery_jobs' );
		$has_attempt = "EXISTS (SELECT 1 FROM {$attempts} a WHERE a.tenant_id = i.tenant_id AND a.invite_id = i.id)";
		$row = $this->get_row(
			"SELECT COUNT(*) AS total,"
			. " SUM(i.source = 'wizard_test') AS test,"
			. " SUM(i.source <> 'wizard_test') AS formal,"
			. " SUM(i.source <> 'wizard_test' AND {$has_attempt}) AS bucketed,"
			. " SUM(i.source <> 'wizard_test' AND NOT {$has_attempt}) AS no_attempt,"
			. " SUM(i.source <> 'wizard_test' AND NOT {$has_attempt} AND i.invite_status IN ('created','eligible','scheduled','sending')) AS no_attempt_scheduled,"
			. " SUM(i.source <> 'wizard_test' AND NOT {$has_attempt} AND i.invite_status = 'suppressed') AS no_attempt_suppressed,"
			. " SUM(i.source <> 'wizard_test' AND NOT {$has_attempt} AND i.invite_status = 'cancelled') AS no_attempt_cancelled,"
			. " SUM(i.source <> 'wizard_test' AND i.source_validity = 'needs_mapping') AS needs_mapping_invites"
			. " FROM {$invites} i WHERE i.tenant_id = %d",
			[ $tid ]
		);
		$row = is_array( $row ) ? $row : [];
		$int = static fn( string $k ): int => (int) ( $row[ $k ] ?? 0 );
		$buckets = $this->delivery_stats();
		$bucket_sum = $buckets['delivered'] + $buckets['unknown'] + $buckets['accepted']
			+ $buckets['failed'] + $buckets['queued'] + $buckets['suppressed'];
		// Cross-axis failure relations (formal invites only).
		$failed_bucket = "EXISTS (SELECT 1 FROM {$attempts} a WHERE a.tenant_id = i.tenant_id AND a.invite_id = i.id AND a.state = 'failed')"
			. " AND NOT EXISTS (SELECT 1 FROM {$attempts} a2 WHERE a2.tenant_id = i.tenant_id AND a2.invite_id = i.id AND a2.state IN ('delivered','unknown','accepted'))";
		$dead_job = "EXISTS (SELECT 1 FROM {$jobs} j WHERE j.tenant_id = i.tenant_id AND j.invite_id = i.id AND j.status = 'dead')";
		$cross = $this->get_row(
			"SELECT SUM({$dead_job}) AS dead_invites,"
			. " SUM({$failed_bucket} AND {$dead_job}) AS failed_and_dead,"
			. " SUM({$failed_bucket} AND i.source_validity = 'needs_mapping') AS failed_and_needs_mapping,"
			. " SUM({$dead_job} AND i.source_validity = 'needs_mapping') AS dead_and_needs_mapping"
			. " FROM {$invites} i WHERE i.tenant_id = %d AND i.source <> 'wizard_test'",
			[ $tid ]
		);
		$cross = is_array( $cross ) ? $cross : [];
		$dead_jobs_row = $this->get_row(
			"SELECT COUNT(*) AS c FROM {$jobs} j LEFT JOIN {$invites} i ON i.id = j.invite_id AND i.tenant_id = j.tenant_id"
			. " WHERE j.tenant_id = %d AND j.status = 'dead' AND (i.source IS NULL OR i.source <> 'wizard_test')",
			[ $tid ]
		);
		$events_row = $this->get_row(
			"SELECT COUNT(*) AS c FROM {$this->table('source_events')} WHERE tenant_id = %d AND status = 'needs_mapping'",
			[ $tid ]
		);
		$no_attempt_other = $int( 'no_attempt' ) - $int( 'no_attempt_scheduled' )
			- $int( 'no_attempt_suppressed' ) - $int( 'no_attempt_cancelled' );
		return [
			'scope' => 'all-time, tenant-scoped',
			'total' => $int( 'total' ),
			'test' => $int( 'test' ),
			'formal' => $int( 'formal' ),
			'buckets' => $buckets,
			'bucket_sum' => $bucket_sum,
			'bucketed' => $int( 'bucketed' ),
			'no_attempt' => $int( 'no_attempt' ),
			'no_attempt_scheduled' => $int( 'no_attempt_scheduled' ),
			'no_attempt_suppressed' => $int( 'no_attempt_suppressed' ),
			'no_attempt_cancelled' => $int( 'no_attempt_cancelled' ),
			'no_attempt_other' => $no_attempt_other,
			// bucket_sum may exceed bucketed only via orphan attempts
			// (attempt rows whose invite is gone); flag, never hide.
			'orphan_attempt_invites' => $bucket_sum - $int( 'bucketed' ),
			'balanced' => $int( 'total' ) === $int( 'test' ) + $int( 'formal' )
				&& $int( 'formal' ) === $int( 'bucketed' ) + $int( 'no_attempt' ),
			'failed' => $buckets['failed'],
			'dead_letter_jobs' => (int) ( $dead_jobs_row['c'] ?? 0 ),
			'dead_letter_invites' => (int) ( $cross['dead_invites'] ?? 0 ),
			'needs_mapping_invites' => $int( 'needs_mapping_invites' ),
			'needs_mapping_events' => (int) ( $events_row['c'] ?? 0 ),
			'failed_and_dead' => (int) ( $cross['failed_and_dead'] ?? 0 ),
			'failed_and_needs_mapping' => (int) ( $cross['failed_and_needs_mapping'] ?? 0 ),
			'dead_and_needs_mapping' => (int) ( $cross['dead_and_needs_mapping'] ?? 0 ),
		];
	}

	/**
	 * Opened invites with no delivered confirmation (all-time,
	 * wizard_test excluded — same scope as delivery_stats /
	 * reconciliation). Opened implies the customer reached the
	 * landing page, so these are callback-pending, not undelivered:
	 * no delivery_confirmed_at and no delivered attempt.
	 */
	public function opened_without_delivered_confirmation_count(): int {
		$row = $this->get_row(
			"SELECT COUNT(*) AS c FROM {$this->table('invites')} i WHERE i.tenant_id = %d AND i.source <> 'wizard_test' AND i.sent_at IS NOT NULL AND i.opened_at IS NOT NULL AND i.delivery_confirmed_at IS NULL AND NOT EXISTS (SELECT 1 FROM {$this->table('delivery_attempts')} a WHERE a.tenant_id = i.tenant_id AND a.invite_id = i.id AND a.state = 'delivered')",
			[ $this->tenant->tenant_id() ]
		);
		return (int) ( $row['c'] ?? 0 );
	}

	/** @return array<int,array<string,mixed>> Same scope as the count above. */
	public function opened_without_delivered_confirmation_invites( int $limit = 50 ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare() placeholders; only internal allowlisted table names are interpolated.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT i.* FROM {$this->table('invites')} i WHERE i.tenant_id = %d AND i.source <> 'wizard_test' AND i.sent_at IS NOT NULL AND i.opened_at IS NOT NULL AND i.delivery_confirmed_at IS NULL AND NOT EXISTS (SELECT 1 FROM {$this->table('delivery_attempts')} a WHERE a.tenant_id = i.tenant_id AND a.invite_id = i.id AND a.state = 'delivered') ORDER BY i.opened_at DESC, i.id DESC LIMIT %d",
				$this->tenant->tenant_id(),
				max( 1, min( 200, $limit ) )
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : [];
	}

	/** Opened before sent (queued/suppressed anomaly), all-time. */
	public function opened_unsent_count(): int {
		$row = $this->get_row(
			"SELECT COUNT(*) AS c FROM {$this->table('invites')} WHERE tenant_id = %d AND source <> 'wizard_test' AND sent_at IS NULL AND opened_at IS NOT NULL",
			[ $this->tenant->tenant_id() ]
		);
		return (int) ( $row['c'] ?? 0 );
	}

	/** @return array<int,array<string,mixed>> */
	public function opened_unsent_invites( int $limit = 50 ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare(); only internal table name interpolated.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM {$this->table('invites')} WHERE tenant_id = %d AND source <> 'wizard_test' AND sent_at IS NULL AND opened_at IS NOT NULL ORDER BY opened_at DESC, id DESC LIMIT %d",
				$this->tenant->tenant_id(),
				max( 1, min( 200, $limit ) )
			),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : [];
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
