<?php
/**
 * Stage 5: Migration 1.2.3 → 1.3.0 (ES-08 / R-04 逐欄 mapping).
 *
 * Phases: Preflight → Schema Expansion → Backfill → Reconciliation →
 * Validation → Cutover (GATED) → Post-Monitoring.
 *
 * Safety boundary (Yun decides production timing):
 * - run() only performs reversible, idempotent backfill + reconciliation.
 *   It NEVER clears plaintext PII and NEVER performs cutover.
 * - cutover() and clear_plaintext_pii() are separate deliberate actions.
 *   Both refuse unless ALL of: reconciliation passed, backup-verified
 *   flag supplied by an admin, explicit admin confirmation supplied.
 *   Default is OFF; nothing here is hooked to upgrade/cron.
 * - Plaintext clearing records an irreversible-cutpoint marker (state +
 *   audit + WP option). After it, downgrade is not promised (ES-08:
 *   程式可退版、資料只向前；明文已清者以 hash 比對).
 * - No data is dropped and no merge is guessed: conflicts / unknown
 *   legacy values go to the exception list for manual handling.
 * - Batched by invite id with a persisted checkpoint; a migration lock
 *   (owner + TTL) prevents concurrent runs. Re-running is idempotent:
 *   every write first checks for the existing row/value.
 *
 * Per-field mapping (R-04):
 * - invites.id kept; token_hash/token_nonce untouched (old links valid).
 * - dedupe_key → canonical `legacy:{dedupe_key}` + source_mapping
 *   (system=legacy); no dedupe_key → `legacy:invite:{id}`.
 *   source/booking_ref stay on the invite as evidence; they are NOT
 *   promoted to an authoritative bc:/ops: mapping (no guessing).
 * - status single column → seven axes (see map_axes() precedence).
 * - rating/feedback_* embedded → feedback table UNIQUE(tenant,invite).
 * - channel/sent_channel/delivery_confirmed_at → delivery_jobs/attempts.
 * - contact_name/email/phone/external_uid plaintext → *_enc + *_hash +
 *   hash_key_version (dual-read via hydrate() during observation);
 *   email_hash legacy SHA-256 verified then recomputed to HMAC.
 * - optout_at rows → optouts (global) + consent_records (append-only,
 *   written once per identity by migration).
 * - reviews: tenant_id backfilled where unset; UNIQUE(tenant,
 *   google_review_id) already added by schema expansion (Stage 1).
 * - service_name → canonical_services snapshot.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Migration {

	public const PHASES = [
		'preflight', 'schema_expansion', 'backfill', 'reconciliation',
		'validation', 'cutover', 'post_monitoring',
	];

	/** Legacy status values known from 1.2.3 + R-04 list. */
	public const KNOWN_LEGACY_STATUSES = [
		'created', 'scheduled', 'sent', 'opened', 'clicked', 'feedback',
		'failed', 'suppressed', 'skipped',
		'cancelled', 'expired', 'optout',
	];

	/** @var object wpdb-like */
	private $wpdb;
	private ReviewCue_Repository $repo;
	private ReviewCue_Crypto $crypto;
	private ReviewCue_Config $config;
	private ReviewCue_Audit $audit;
	/** @var null|callable():array */
	private $state_getter;
	/** @var null|callable(array):void */
	private $state_setter;

	/**
	 * @param object        $wpdb         wpdb-like (prepare/insert/update/get_* /query, prefix).
	 * @param null|callable $state_getter fn(): array — defaults to WP option.
	 * @param null|callable $state_setter fn(array): void — defaults to WP option.
	 */
	public function __construct( $wpdb, ReviewCue_Repository $repo, ReviewCue_Crypto $crypto, ?ReviewCue_Config $config = null, ?callable $state_getter = null, ?callable $state_setter = null ) {
		$this->wpdb         = $wpdb;
		$this->repo         = $repo;
		$this->crypto       = $crypto;
		$this->config       = $config ?? new ReviewCue_Config();
		$this->audit        = new ReviewCue_Audit( $repo );
		$this->state_getter = $state_getter;
		$this->state_setter = $state_setter;
	}

	private function tenant_id(): int {
		return $this->repo->tenant()->tenant_id();
	}

	private function table( string $logical ): string {
		return $this->repo->table( $logical );
	}

	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	// ------------------------------------------------------------------
	// Persisted state (checkpoint / baseline / exceptions / markers)
	// ------------------------------------------------------------------

	/** @return array<string,mixed> */
	public function state(): array {
		if ( null !== $this->state_getter ) {
			$state = call_user_func( $this->state_getter );
			return is_array( $state ) ? $state : [];
		}
		if ( function_exists( 'get_option' ) ) {
			$state = get_option( 'reviewcue_migration_state_' . $this->tenant_id(), [] );
			return is_array( $state ) ? $state : [];
		}
		return [];
	}

	/** @param array<string,mixed> $state */
	private function save_state( array $state ): void {
		$state['updated_at'] = self::now();
		if ( null !== $this->state_setter ) {
			call_user_func( $this->state_setter, $state );
			return;
		}
		if ( function_exists( 'update_option' ) ) {
			update_option( 'reviewcue_migration_state_' . $this->tenant_id(), $state, false );
		}
	}

	/**
	 * Record a manual-handling exception (deduplicated by type+entity).
	 * Exceptions never drop data; the row stays as-is for a human.
	 *
	 * @param array<string,mixed> $state
	 */
	private function add_exception( array &$state, string $type, string $entity, string $detail ): void {
		$key = $type . ':' . $entity;
		$state['exceptions'] ??= [];
		if ( ! isset( $state['exceptions'][ $key ] ) ) {
			$state['exceptions'][ $key ] = [
				'type'       => $type,
				'entity'     => $entity,
				'detail'     => $detail,
				'first_seen' => self::now(),
				'resolved'   => false,
			];
		}
	}

	/** Mark an exception resolved (manual handling done). */
	public function resolve_exception( string $key ): bool {
		$state = $this->state();
		if ( ! isset( $state['exceptions'][ $key ] ) ) {
			return false;
		}
		$state['exceptions'][ $key ]['resolved']    = true;
		$state['exceptions'][ $key ]['resolved_at'] = self::now();
		$this->save_state( $state );
		return true;
	}

	// ------------------------------------------------------------------
	// Lock
	// ------------------------------------------------------------------

	/** @param array<string,mixed> $state */
	private function acquire_lock( array &$state, string $owner ): bool {
		$lock = is_array( $state['lock'] ?? null ) ? $state['lock'] : [];
		$ttl  = max( 1, $this->config->int( 'migration_lock_ttl_minutes', 30 ) ) * 60;
		if ( ! empty( $lock['owner'] ) && $lock['owner'] !== $owner
			&& ( time() - (int) ( $lock['acquired_ts'] ?? 0 ) ) < $ttl ) {
			return false;
		}
		$state['lock'] = [ 'owner' => $owner, 'acquired_ts' => time(), 'acquired_at' => self::now() ];
		$this->save_state( $state );
		return true;
	}

	/** @param array<string,mixed> $state */
	private function release_lock( array &$state, string $owner ): void {
		if ( ( $state['lock']['owner'] ?? '' ) === $owner ) {
			$state['lock'] = [];
			$this->save_state( $state );
		}
	}

	// ------------------------------------------------------------------
	// Small query helpers (tenant-scoped, prepared)
	// ------------------------------------------------------------------

	private function count_sql( string $sql, array $args = [] ): int {
		try {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Callers pass placeholder SQL interpolating only internal table/column names; all values are bound via prepare() here. Sniffs do not recognise $this->wpdb->prepare().
			$prepared = [] === $args ? $sql : $this->wpdb->prepare( $sql, ...$args );
			return (int) $this->wpdb->get_var( $prepared );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		} catch ( Throwable $e ) {
			return -1; // Table missing / query error — preflight reports it.
		}
	}

	/** @return array<int,array<string,mixed>> */
	private function rows_sql( string $sql, array $args = [] ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Callers pass placeholder SQL interpolating only internal table/column names; all values are bound via prepare() here. Sniffs do not recognise $this->wpdb->prepare().
		$prepared = [] === $args ? $sql : $this->wpdb->prepare( $sql, ...$args );
		$rows     = $this->wpdb->get_results( $prepared, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		return is_array( $rows ) ? $rows : [];
	}

	// ------------------------------------------------------------------
	// Phase 1: Preflight (+ baseline snapshot, taken once)
	// ------------------------------------------------------------------

	/** @return array<string,mixed> */
	public function preflight( array &$state ): array {
		$checks = [];
		foreach ( array_keys( ReviewCue_Schema::TABLES ) as $logical ) {
			$count            = $this->count_sql( "SELECT COUNT(*) FROM {$this->table( $logical )}" );
			$checks[ $logical ] = $count >= 0;
		}
		// Crypto round-trip with the live keys/AAD shape.
		$probe           = $this->crypto->encrypt( 'migration-preflight', 'tenant:' . $this->tenant_id() . ':email' );
		$checks['crypto'] = 'migration-preflight' === $this->crypto->decrypt( $probe, 'tenant:' . $this->tenant_id() . ':email' );
		$checks['php']    = version_compare( PHP_VERSION, '8.1', '>=' );

		if ( empty( $state['baseline'] ) ) {
			$state['baseline'] = $this->snapshot();
			$state['baseline']['taken_at'] = self::now();
		}
		$ok = ! in_array( false, $checks, true );
		$state['preflight'] = [ 'ok' => $ok, 'checks' => $checks, 'at' => self::now() ];
		return $state['preflight'];
	}

	/** Live counts used for baseline + reconciliation. @return array<string,mixed> */
	public function snapshot(): array {
		$invites = $this->table( 'invites' );
		$tid     = $this->tenant_id();
		$status  = [];
		foreach ( $this->rows_sql(
			"SELECT status, COUNT(*) AS c FROM {$invites} WHERE tenant_id = %d GROUP BY status",
			[ $tid ]
		) as $row ) {
			$status[ (string) $row['status'] ] = (int) $row['c'];
		}
		return [
			'invites'          => $this->count_sql( "SELECT COUNT(*) FROM {$invites} WHERE tenant_id = %d", [ $tid ] ),
			'status'           => $status,
			'embedded_feedback' => $this->count_sql(
				"SELECT COUNT(*) FROM {$invites} WHERE tenant_id = %d AND (feedback_at IS NOT NULL OR rating IS NOT NULL OR (feedback_text IS NOT NULL AND feedback_text <> ''))",
				[ $tid ]
			),
			'optout_rows'      => $this->count_sql(
				"SELECT COUNT(*) FROM {$invites} WHERE tenant_id = %d AND optout_at IS NOT NULL",
				[ $tid ]
			),
			'token_rows'       => $this->count_sql(
				"SELECT COUNT(*) FROM {$invites} WHERE tenant_id = %d AND token_hash <> ''",
				[ $tid ]
			),
			'plaintext_rows'   => $this->count_sql(
				"SELECT COUNT(*) FROM {$invites} WHERE tenant_id = %d AND (email <> '' OR phone <> '' OR external_uid <> '' OR contact_name <> '')",
				[ $tid ]
			),
			'reviews'          => $this->count_sql(
				"SELECT COUNT(*) FROM {$this->table( 'reviews' )} WHERE tenant_id = %d OR tenant_id IS NULL OR tenant_id = 0",
				[ $tid ]
			),
		];
	}

	// ------------------------------------------------------------------
	// Phase 2: Schema expansion (dbDelta additive; idempotent)
	// ------------------------------------------------------------------

	/** @return array<string,mixed> */
	public function schema_expansion( array &$state ): array {
		$ran = false;
		if ( function_exists( 'dbDelta' ) || defined( 'ABSPATH' ) ) {
			ReviewCue_Schema::install();
			$ran = true;
		}
		$state['schema_expansion'] = [
			'ok'             => true,
			'dbdelta_ran'    => $ran,
			'schema_version' => ReviewCue_Schema::SCHEMA_VERSION,
			'at'             => self::now(),
		];
		return $state['schema_expansion'];
	}

	// ------------------------------------------------------------------
	// Phase 3: Backfill (batched, checkpointed, idempotent)
	// ------------------------------------------------------------------

	/**
	 * Seven-axis mapping from a legacy row. Precedence when several
	 * legacy facts coexist (sent / reminder / feedback / optout /
	 * expires): sent evidence wins for invite_status (sent is terminal;
	 * expiry/optout/feedback never rewrite it), optout wins for
	 * consent, feedback > click > open for engagement, delivery
	 * confirmed > accepted > failed. Unknown status → exception by the
	 * caller; axes still derive from timestamp evidence only.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,string> axis column => value
	 */
	public static function map_axes( array $row, ?int $now_ts = null ): array {
		$now_ts   ??= time();
		$status     = (string) ( $row['status'] ?? 'created' );
		$sent       = ! empty( $row['sent_at'] )
			|| in_array( $status, [ 'sent', 'opened', 'clicked', 'feedback' ], true );
		$optout     = ! empty( $row['optout_at'] ) || 'optout' === $status;
		$feedback   = ! empty( $row['feedback_at'] ) || null !== ( $row['rating'] ?? null )
			|| '' !== trim( (string) ( $row['feedback_text'] ?? '' ) );
		$clicked    = ! empty( $row['clicked_google_at'] ) || ! empty( $row['clicked_at'] );
		$opened     = ! empty( $row['opened_at'] );
		$expired    = 'expired' === $status
			|| ( ! empty( $row['expires_at'] ) && strtotime( (string) $row['expires_at'] . ' UTC' ) < $now_ts );
		$suppressed = in_array( $status, [ 'suppressed', 'skipped' ], true ) || ( $optout && ! $sent );

		if ( $sent ) {
			$invite = 'sent';
		} elseif ( 'cancelled' === $status || ( $expired && ! $sent ) ) {
			$invite = 'cancelled'; // Unsent + expired: no axis for expired; cancelled is terminal-safe.
		} elseif ( $suppressed ) {
			$invite = 'suppressed';
		} elseif ( 'failed' === $status ) {
			$invite = 'delivery_failed';
		} elseif ( 'scheduled' === $status ) {
			$invite = 'scheduled';
		} else {
			$invite = 'created'; // created + unknown (exception recorded separately).
		}

		if ( ! empty( $row['delivery_confirmed_at'] ) ) {
			$delivery = 'delivered';
		} elseif ( $sent ) {
			$delivery = 'accepted'; // sent = provider accepted (Stage 3); delivered kept separate.
		} elseif ( 'failed' === $status ) {
			$delivery = 'failed';
		} elseif ( $suppressed ) {
			$delivery = 'suppressed';
		} elseif ( 'scheduled' === $status ) {
			$delivery = 'queued';
		} else {
			$delivery = 'none';
		}

		if ( ! empty( $row['reminder_sent_at'] ) ) {
			$reminder = 'sent';
		} elseif ( $optout || $feedback || $clicked || $opened || $expired ) {
			$reminder = 'stopped'; // ES-03 reminder stop triggers.
		} elseif ( $sent ) {
			$reminder = 'scheduled';
		} else {
			$reminder = 'none';
		}

		return [
			'invite_status'     => $invite,
			'delivery_status'   => $delivery,
			'reminder_status'   => $reminder,
			'feedback_status'   => $feedback ? 'submitted' : 'none',
			'consent_status'    => $optout ? 'opted_out' : 'unknown',
			'source_validity'   => ( '' !== trim( (string) ( $row['dedupe_key'] ?? '' ) )
				|| '' !== trim( (string) ( $row['booking_ref'] ?? '' ) ) ) ? 'valid' : 'unknown',
			'engagement_status' => $feedback ? 'feedback' : ( $clicked ? 'clicked' : ( $opened ? 'opened' : 'none' ) ),
		];
	}

	private static function uuid4(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return wp_generate_uuid4();
		}
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}

	/**
	 * Backfill one legacy invite. All writes are check-first so a
	 * re-run changes nothing (idempotent). Returns per-row counters.
	 *
	 * @param array<string,mixed> $row
	 * @param array<string,mixed> $state
	 * @return array<string,int>
	 */
	public function backfill_invite( array $row, array &$state ): array {
		$tid      = $this->tenant_id();
		$id       = (int) $row['id'];
		$counters = [ 'canonical' => 0, 'mapping' => 0, 'feedback' => 0, 'optout' => 0, 'jobs' => 0, 'attempts' => 0, 'pii' => 0 ];
		$status   = (string) ( $row['status'] ?? '' );
		if ( ! in_array( $status, self::KNOWN_LEGACY_STATUSES, true ) ) {
			$this->add_exception( $state, 'unknown_status', 'invite:' . $id, "Legacy status '{$status}' not in R-04 map; axes derived from timestamps only." );
		}

		$first_migration = '' === trim( (string) ( $row['canonical_service_id'] ?? '' ) );
		$canonical       = trim( (string) ( $row['canonical_service_id'] ?? '' ) );
		$updates         = [];

		// --- Canonical + mapping (dedupe_key → legacy canonical) ---
		if ( $first_migration ) {
			$dedupe    = trim( (string) ( $row['dedupe_key'] ?? '' ) );
			$candidate = '' !== $dedupe ? 'legacy:' . $dedupe : 'legacy:invite:' . $id;
			$owner     = $this->repo->find_invite_by_canonical( $candidate );
			if ( null !== $owner && (int) $owner['id'] !== $id ) {
				// No guessing merges: keep this invite unassigned.
				$this->add_exception( $state, 'canonical_conflict', 'invite:' . $id, "Canonical {$candidate} already owned by invite {$owner['id']}." );
			} else {
				$canonical = $candidate;
				if ( null === $this->repo->find_canonical( $canonical ) ) {
					$this->repo->insert_canonical( [
						'canonical_service_id' => $canonical,
						'service_origin'       => 'legacy',
						'service_name'         => (string) ( $row['service_name'] ?? '' ),
						'source_validity'      => '' !== $dedupe || '' !== trim( (string) ( $row['booking_ref'] ?? '' ) ) ? 'valid' : 'unknown',
						'completed_at'         => $row['created_at'] ?? null,
					] );
					$counters['canonical']++;
				}
				$entity_type = '' !== $dedupe ? 'dedupe_key' : 'invite';
				$entity_id   = '' !== $dedupe ? $dedupe : (string) $id;
				if ( null === $this->repo->find_mapping( 'legacy', $entity_type, $entity_id ) ) {
					$this->repo->insert_mapping( [
						'source_system'        => 'legacy',
						'source_entity_type'   => $entity_type,
						'source_entity_id'     => $entity_id,
						'canonical_service_id' => $canonical,
						'mapping_status'       => 'valid',
					] );
					$counters['mapping']++;
				}
				$updates['canonical_service_id'] = $canonical;
			}
			// Axes only on first migration: later live transitions must
			// never be overwritten by a re-run.
			$updates = array_merge( $updates, self::map_axes( $row ) );
			if ( '' === trim( (string) ( $row['invite_uuid'] ?? '' ) ) ) {
				$updates['invite_uuid'] = self::uuid4();
			}
		}

		// --- PII plaintext → *_enc + *_hash (dual-read observation) ---
		$pii_map = [
			// plain column => [enc column, hash column, hash type, AAD field]
			'email'        => [ 'email_enc', 'email_hash', 'email', 'email' ],
			'phone'        => [ 'phone_enc', 'phone_hash', 'phone', 'phone' ],
			'external_uid' => [ 'uid_enc', 'uid_hash', 'uid', 'uid' ],
			'contact_name' => [ 'contact_name_enc', 'contact_name_hash', 'name', 'contact_name' ],
		];
		$identity_hashes = [];
		foreach ( $pii_map as $plain => [ $enc_col, $hash_col, $type, $aad_field ] ) {
			$value = trim( (string) ( $row[ $plain ] ?? '' ) );
			if ( '' === $value ) {
				continue;
			}
			if ( empty( $row[ $enc_col ] ) ) {
				$updates[ $enc_col ] = $this->crypto->encrypt( $value, 'tenant:' . $tid . ':' . $aad_field );
				$counters['pii']++;
			}
			$hash = $this->crypto->hash_identity( $type, $value );
			$identity_hashes[ $type ] = $hash;
			if ( (string) ( $row[ $hash_col ] ?? '' ) !== $hash['hash'] ) {
				if ( 'email' === $plain && '' !== (string) ( $row['email_hash'] ?? '' ) ) {
					// R-04 email_hash 重算驗證: legacy SHA-256 or any
					// retained HMAC version is expected; anything else
					// is an exception, plaintext stays authoritative.
					$legacy = hash( 'sha256', ReviewCue_Crypto::normalise( 'email', $value ) );
					$known  = array_values( $this->crypto->hashes_for( 'email', $value ) );
					if ( ! hash_equals( $legacy, (string) $row['email_hash'] )
						&& ! in_array( (string) $row['email_hash'], $known, true ) ) {
						$this->add_exception( $state, 'email_hash_mismatch', 'invite:' . $id, 'Stored email_hash matches neither legacy SHA-256 nor HMAC; recomputed from plaintext.' );
					}
				}
				$updates[ $hash_col ] = $hash['hash'];
			}
		}
		if ( [] !== $identity_hashes ) {
			$updates['hash_key_version'] = $this->crypto->current_hash_version();
		}

		if ( [] !== $updates ) {
			$sets = [];
			$args = [];
			foreach ( $updates as $column => $value ) {
				$sets[] = "{$column} = %s"; // Column names are internal constants above.
				$args[] = $value;
			}
			$sets[] = 'version = version + 1';
			$sets[] = 'updated_at = %s';
			$args[] = self::now();
			$args[] = $tid;
			$args[] = $id;
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- SET list built from internal constant column names with %s placeholders; all values bound via prepare(), only the internal table name is interpolated (placeholder/arg counts match at runtime). Sniffs do not recognise $this->wpdb->prepare().
			$this->wpdb->query( $this->wpdb->prepare(
				"UPDATE {$this->table( 'invites' )} SET " . implode( ', ', $sets ) . ' WHERE tenant_id = %d AND id = %d',
				...$args
			) );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$row = array_merge( $row, $updates );
		}

		// --- Embedded feedback → feedback table ---
		$axes = self::map_axes( $row );
		if ( 'submitted' === $axes['feedback_status'] ) {
			$existing = $this->repo->find_feedback( $id );
			if ( null === $existing ) {
				$this->repo->insert_feedback( [
					'invite_id'            => $id,
					'canonical_service_id' => '' !== $canonical ? $canonical : null,
					'rating'               => null !== ( $row['rating'] ?? null ) ? (int) $row['rating'] : null,
					'feedback_text'        => $row['feedback_text'] ?? null,
					'contact_ok'           => (int) ( $row['feedback_contact_ok'] ?? 0 ),
					'created_at'           => $row['feedback_at'] ?? ( $row['updated_at'] ?? self::now() ),
				] );
				$counters['feedback']++;
			} elseif ( (string) ( $existing['rating'] ?? '' ) !== (string) ( $row['rating'] ?? '' )
				|| (string) ( $existing['feedback_text'] ?? '' ) !== (string) ( $row['feedback_text'] ?? '' ) ) {
				$this->add_exception( $state, 'feedback_conflict', 'invite:' . $id, 'Feedback table row differs from embedded legacy feedback; table row kept.' );
			}
		}

		// --- Legacy optout → optouts + consent_records (once) ---
		if ( ! empty( $row['optout_at'] ) ) {
			foreach ( [ 'email', 'uid', 'phone' ] as $type ) {
				if ( ! isset( $identity_hashes[ $type ] ) ) {
					continue;
				}
				$hash     = $identity_hashes[ $type ]['hash'];
				$existing = $this->repo->find_optouts( [ $hash ] );
				$found    = false;
				foreach ( $existing as $optout ) {
					if ( 'global' === (string) $optout['scope'] ) {
						$found = true;
					}
				}
				if ( ! $found ) {
					$this->repo->insert_optout( [
						'identity_type'    => $type,
						'identity_hash'    => $hash,
						'hash_key_version' => $identity_hashes[ $type ]['version'],
						'scope'            => 'global',
						'source'           => 'legacy_migration',
						'created_at'       => (string) $row['optout_at'],
					] );
					$counters['optout']++;
				}
				$consents = $this->repo->consent_records_for( [ $hash ] );
				$recorded = false;
				foreach ( $consents as $consent ) {
					if ( 'legacy_migration' === (string) ( $consent['source'] ?? '' ) ) {
						$recorded = true;
					}
				}
				if ( ! $recorded ) {
					$this->repo->insert_consent_record( [
						'identity_type'    => $type,
						'identity_hash'    => $hash,
						'hash_key_version' => $identity_hashes[ $type ]['version'],
						'consent_status'   => 'opted_out',
						'scope'            => 'global',
						'source'           => 'legacy_migration',
						'evidence'         => (string) json_encode( [
							'text_version' => 'legacy-1.2.3',
							'confirmed_at' => (string) $row['optout_at'],
							'scope'        => 'global',
							'source'       => 'legacy_migration',
						], JSON_UNESCAPED_UNICODE ),
						'created_at'       => (string) $row['optout_at'],
					] );
				}
			}
		}

		// --- channel/sent_channel/delivery_confirmed_at → jobs/attempts ---
		$sent_channel = in_array( (string) ( $row['sent_channel'] ?? '' ), [ 'line', 'email' ], true )
			? (string) $row['sent_channel'] : '';
		$channel      = in_array( (string) ( $row['channel'] ?? '' ), [ 'auto', 'line', 'email' ], true )
			? (string) $row['channel'] : 'auto';
		if ( ! empty( $row['sent_at'] ) || 'sent' === $status ) {
			$job_channel = '' !== $sent_channel ? $sent_channel : ( 'auto' === $channel ? 'email' : $channel );
			$counters['jobs']     += $this->ensure_legacy_job( $id, 'initial', $job_channel, 'completed', $row['scheduled_at'] ?? $row['sent_at'] ?? null );
			$counters['attempts'] += $this->ensure_legacy_attempt(
				$id, 'initial', $job_channel,
				! empty( $row['delivery_confirmed_at'] ) ? 'delivered' : 'accepted',
				$row['sent_at'] ?? null
			);
		} elseif ( 'failed' === $status ) {
			$job_channel = '' !== $sent_channel ? $sent_channel : $channel;
			$counters['jobs']     += $this->ensure_legacy_job( $id, 'initial', $job_channel, 'failed', $row['scheduled_at'] ?? null );
			$counters['attempts'] += $this->ensure_legacy_attempt( $id, 'initial', $job_channel, 'failed', $row['updated_at'] ?? null );
		} elseif ( 'scheduled' === $status ) {
			$counters['jobs'] += $this->ensure_legacy_job( $id, 'initial', $channel, 'queued', $row['scheduled_at'] ?? null );
		} elseif ( in_array( $status, [ 'suppressed', 'optout', 'cancelled' ], true ) && ! empty( $row['scheduled_at'] ) ) {
			$counters['jobs'] += $this->ensure_legacy_job( $id, 'initial', $channel, 'suppressed', $row['scheduled_at'] );
		}
		if ( ! empty( $row['reminder_sent_at'] ) ) {
			$job_channel = '' !== $sent_channel ? $sent_channel : 'email';
			$counters['jobs']     += $this->ensure_legacy_job( $id, 'reminder', $job_channel, 'completed', $row['reminder_sent_at'] );
			$counters['attempts'] += $this->ensure_legacy_attempt( $id, 'reminder', $job_channel, 'accepted', $row['reminder_sent_at'] );
		}

		return $counters;
	}

	private function ensure_legacy_job( int $invite_id, string $job_type, string $channel, string $status, ?string $run_at ): int {
		if ( null !== $this->repo->find_job( $invite_id, $job_type, $channel ) ) {
			return 0;
		}
		$id = $this->repo->insert_job( [
			'invite_id'     => $invite_id,
			'job_type'      => $job_type,
			'channel'       => $channel,
			'status'        => $status,
			'run_at'        => $run_at ?? self::now(),
			'attempt_count' => in_array( $status, [ 'completed', 'failed' ], true ) ? 1 : 0,
			'last_error'    => 'legacy_migration',
		] );
		return null !== $id ? 1 : 0;
	}

	private function ensure_legacy_attempt( int $invite_id, string $job_type, string $channel, string $state_value, ?string $at ): int {
		$job = $this->repo->find_job( $invite_id, $job_type, $channel );
		if ( null === $job ) {
			return 0;
		}
		if ( [] !== $this->repo->attempts_for_job( (int) $job['id'] ) ) {
			return 0;
		}
		$id = $this->repo->insert_attempt( [
			'job_id'     => (int) $job['id'],
			'invite_id'  => $invite_id,
			'attempt_no' => 1,
			'provider'   => 'legacy',
			'channel'    => $channel,
			'state'      => $state_value,
			'evidence'   => (string) json_encode( [ 'migrated' => true, 'at' => $at ], JSON_UNESCAPED_UNICODE ),
			'created_at' => $at ?? self::now(),
		] );
		return null !== $id ? 1 : 0;
	}

	/** Reviews: claim unset tenant rows; report duplicates as exceptions. */
	public function backfill_reviews( array &$state ): int {
		$reviews = $this->table( 'reviews' );
		$tid     = $this->tenant_id();
		$updated = 0;
		foreach ( $this->rows_sql(
			"SELECT id, google_review_id FROM {$reviews} WHERE tenant_id IS NULL OR tenant_id = 0 ORDER BY id ASC"
		) as $row ) {
			$existing = $this->repo->find_review( (string) $row['google_review_id'] );
			if ( null !== $existing && (int) $existing['id'] !== (int) $row['id'] ) {
				$this->add_exception( $state, 'review_duplicate', 'review:' . $row['id'], "google_review_id already present for tenant {$tid} as review {$existing['id']}." );
				continue;
			}
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
			$affected = $this->wpdb->query( $this->wpdb->prepare(
				"UPDATE {$reviews} SET tenant_id = %d WHERE id = %d AND (tenant_id IS NULL OR tenant_id = 0)",
				$tid,
				(int) $row['id']
			) );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$updated += (int) $affected;
		}
		return $updated;
	}

	// ------------------------------------------------------------------
	// Phase 4+5: Reconciliation + Validation
	// ------------------------------------------------------------------

	/** @return array<string,mixed> */
	public function reconcile( array &$state ): array {
		$invites = $this->table( 'invites' );
		$tid     = $this->tenant_id();
		$now     = $this->snapshot();
		$base    = is_array( $state['baseline'] ?? null ) ? $state['baseline'] : $now;
		$checks  = [];

		$add = static function ( string $name, $expected, $actual ) use ( &$checks ): void {
			$checks[] = [ 'name' => $name, 'expected' => $expected, 'actual' => $actual, 'ok' => $expected === $actual ];
		};

		// Invite count never shrinks; legacy status distribution is
		// untouched by migration (status column is evidence, kept).
		$checks[] = [
			'name' => 'invites_not_lost', 'expected' => '>= ' . (int) $base['invites'],
			'actual' => $now['invites'], 'ok' => $now['invites'] >= (int) $base['invites'],
		];
		$add( 'status_distribution_sum', $now['invites'], array_sum( $now['status'] ) );
		if ( $now['invites'] === (int) $base['invites'] ) {
			$add( 'status_distribution_unchanged', $base['status'], $now['status'] );
		}
		$add( 'token_rows_preserved', (int) $base['token_rows'], $now['token_rows'] );

		// Canonical coverage: every invite assigned, except conflicts
		// already on the exception list.
		$unassigned = $this->count_sql(
			"SELECT COUNT(*) FROM {$invites} WHERE tenant_id = %d AND (canonical_service_id IS NULL OR canonical_service_id = '')",
			[ $tid ]
		);
		$conflicts  = 0;
		foreach ( (array) ( $state['exceptions'] ?? [] ) as $exception ) {
			if ( 'canonical_conflict' === ( $exception['type'] ?? '' ) && empty( $exception['resolved'] ) ) {
				$conflicts++;
			}
		}
		$add( 'canonical_coverage', $conflicts, $unassigned );

		// Embedded feedback fully mirrored into feedback table.
		$feedback_rows = $this->count_sql(
			"SELECT COUNT(*) FROM {$this->table( 'feedback' )} f INNER JOIN {$invites} i ON i.id = f.invite_id"
			. " WHERE f.tenant_id = %d AND (i.feedback_at IS NOT NULL OR i.rating IS NOT NULL OR (i.feedback_text IS NOT NULL AND i.feedback_text <> ''))",
			[ $tid ]
		);
		$add( 'feedback_count', $now['embedded_feedback'], $feedback_rows );

		// Every legacy optout identity present in optouts (global).
		$optout_identities = 0;
		$optout_found      = 0;
		foreach ( $this->rows_sql(
			"SELECT email_hash, uid_hash, phone_hash FROM {$invites} WHERE tenant_id = %d AND optout_at IS NOT NULL",
			[ $tid ]
		) as $row ) {
			foreach ( [ 'email_hash', 'uid_hash', 'phone_hash' ] as $column ) {
				$hash = trim( (string) ( $row[ $column ] ?? '' ) );
				if ( '' === $hash ) {
					continue;
				}
				$optout_identities++;
				foreach ( $this->repo->find_optouts( [ $hash ] ) as $optout ) {
					if ( 'global' === (string) $optout['scope'] ) {
						$optout_found++;
						break;
					}
				}
			}
		}
		$add( 'optout_identities_preserved', $optout_identities, $optout_found );
		$add( 'optout_rows_preserved', (int) $base['optout_rows'], $now['optout_rows'] );

		// PII: every plaintext value has enc + hash (dual-read ready).
		$pii_missing = $this->count_sql(
			"SELECT COUNT(*) FROM {$invites} WHERE tenant_id = %d AND ("
			. "(email <> '' AND (email_enc IS NULL OR email_enc = '' OR email_hash = ''))"
			. " OR (phone <> '' AND (phone_enc IS NULL OR phone_enc = '' OR phone_hash = ''))"
			. " OR (external_uid <> '' AND (uid_enc IS NULL OR uid_enc = '' OR uid_hash = ''))"
			. " OR (contact_name <> '' AND (contact_name_enc IS NULL OR contact_name_enc = '' OR contact_name_hash = '')))",
			[ $tid ]
		);
		$add( 'pii_enc_hash_coverage_missing', 0, $pii_missing );

		// Reviews all tenant-assigned for this tenant's claim set.
		$reviews_unassigned = $this->count_sql(
			"SELECT COUNT(*) FROM {$this->table( 'reviews' )} WHERE tenant_id IS NULL OR tenant_id = 0"
		);
		$review_exceptions = 0;
		foreach ( (array) ( $state['exceptions'] ?? [] ) as $exception ) {
			if ( 'review_duplicate' === ( $exception['type'] ?? '' ) && empty( $exception['resolved'] ) ) {
				$review_exceptions++;
			}
		}
		$add( 'reviews_tenant_assigned', $review_exceptions, $reviews_unassigned );

		$ok = true;
		foreach ( $checks as $check ) {
			if ( ! $check['ok'] ) {
				$ok = false;
				$this->add_exception(
					$state,
					'reconciliation_mismatch',
					$check['name'],
					'expected ' . json_encode( $check['expected'] ) . ' actual ' . json_encode( $check['actual'] )
				);
			}
		}
		$result = [ 'ok' => $ok, 'checks' => $checks, 'snapshot' => $now, 'at' => self::now() ];
		$state['reconciliation'] = $result;
		return $result;
	}

	/** Validation: enc values actually decrypt; token hashes intact. @return array<string,mixed> */
	public function validate( array &$state ): array {
		$invites = $this->table( 'invites' );
		$tid     = $this->tenant_id();
		$bad     = 0;
		$checked = 0;
		$last_id = 0;
		$batch   = max( 10, $this->config->int( 'migration_batch_size', 100 ) );
		do {
			$rows = $this->rows_sql(
				"SELECT id, email, email_enc, phone, phone_enc, external_uid, uid_enc, contact_name, contact_name_enc"
				. " FROM {$invites} WHERE tenant_id = %d AND id > %d ORDER BY id ASC LIMIT %d",
				[ $tid, $last_id, $batch ]
			);
			foreach ( $rows as $row ) {
				$last_id = (int) $row['id'];
				foreach ( [ 'email' => 'email', 'phone' => 'phone', 'external_uid' => 'uid', 'contact_name' => 'contact_name' ] as $plain => $field ) {
					$enc_column = 'external_uid' === $plain ? 'uid_enc' : $plain . '_enc';
					if ( '' !== trim( (string) ( $row[ $plain ] ?? '' ) ) && ! empty( $row[ $enc_column ] ) ) {
						$checked++;
						if ( (string) $row[ $plain ] !== $this->crypto->decrypt( (string) $row[ $enc_column ], 'tenant:' . $tid . ':' . $field ) ) {
							$bad++;
							$this->add_exception( $state, 'pii_decrypt_mismatch', 'invite:' . $row['id'], "Field {$plain} does not decrypt to plaintext." );
						}
					}
				}
			}
		} while ( count( $rows ) === $batch );

		$result = [
			'ok'           => 0 === $bad,
			'pii_checked'  => $checked,
			'pii_mismatch' => $bad,
			'at'           => self::now(),
		];
		$state['validation'] = $result;
		return $result;
	}

	// ------------------------------------------------------------------
	// run(): reversible phases only. NEVER cutover / clear.
	// ------------------------------------------------------------------

	/**
	 * @param array{max_batches?:int,owner?:string} $options
	 * @return array<string,mixed>
	 */
	public function run( array $options = [] ): array {
		$state = $this->state();
		$owner = (string) ( $options['owner'] ?? ( 'migration-' . bin2hex( random_bytes( 4 ) ) ) );
		if ( ! $this->acquire_lock( $state, $owner ) ) {
			return [ 'ok' => false, 'error' => 'migration_locked', 'phase' => $state['phase'] ?? 'preflight' ];
		}
		try {
			$state['phase']      = 'preflight';
			$state['started_at'] ??= self::now();
			$preflight           = $this->preflight( $state );
			if ( ! $preflight['ok'] ) {
				$state['complete'] = false;
				$this->save_state( $state );
				return [ 'ok' => false, 'error' => 'preflight_failed', 'preflight' => $preflight ];
			}

			$state['phase'] = 'schema_expansion';
			$this->schema_expansion( $state );
			$this->save_state( $state );

			// Backfill invites in id batches from the checkpoint. A
			// completed migration rescans from 0 on re-run (idempotent
			// writes) so new legacy rows are picked up and idempotency
			// is continuously provable.
			if ( ! empty( $state['complete'] ) && empty( $options['resume_only'] ) ) {
				$state['checkpoint_invite_id'] = 0;
			}
			$state['phase'] = 'backfill';
			$batch_size     = max( 1, $this->config->int( 'migration_batch_size', 100 ) );
			$max_batches    = (int) ( $options['max_batches'] ?? $this->config->int( 'migration_max_batches_per_run', 0 ) );
			$processed      = 0;
			$batches        = 0;
			$totals         = [ 'canonical' => 0, 'mapping' => 0, 'feedback' => 0, 'optout' => 0, 'jobs' => 0, 'attempts' => 0, 'pii' => 0 ];
			while ( true ) {
				$checkpoint = (int) ( $state['checkpoint_invite_id'] ?? 0 );
				$rows       = $this->rows_sql(
					"SELECT * FROM {$this->table( 'invites' )} WHERE tenant_id = %d AND id > %d ORDER BY id ASC LIMIT %d",
					[ $this->tenant_id(), $checkpoint, $batch_size ]
				);
				if ( [] === $rows ) {
					break;
				}
				foreach ( $rows as $row ) {
					$counters = $this->backfill_invite( $row, $state );
					foreach ( $totals as $key => $value ) {
						$totals[ $key ] = $value + ( $counters[ $key ] ?? 0 );
					}
					$state['checkpoint_invite_id'] = (int) $row['id'];
					$processed++;
				}
				$batches++;
				$this->save_state( $state ); // Checkpoint after every batch.
				if ( count( $rows ) < $batch_size ) {
					break;
				}
				if ( $max_batches > 0 && $batches >= $max_batches ) {
					$state['complete'] = false;
					$this->save_state( $state );
					return [
						'ok' => true, 'phase' => 'backfill', 'complete' => false,
						'processed' => $processed, 'checkpoint' => $state['checkpoint_invite_id'],
						'totals' => $totals, 'exceptions' => $this->open_exceptions( $state ),
					];
				}
			}
			$reviews_updated = $this->backfill_reviews( $state );
			if ( empty( $state['dual_read_since'] ) ) {
				$state['dual_read_since'] = self::now();
			}
			$this->save_state( $state );

			$state['phase']   = 'reconciliation';
			$reconciliation   = $this->reconcile( $state );
			$state['phase']   = 'validation';
			$validation       = $this->validate( $state );
			$state['complete'] = $reconciliation['ok'] && $validation['ok'];
			$state['phase']    = $state['complete']
				? ( ! empty( $state['cutover_at'] ) ? 'post_monitoring' : 'validation' )
				: 'reconciliation';
			if ( $state['complete'] ) {
				$state['completed_at'] = self::now();
			}
			$this->save_state( $state );
			$this->audit->record( 'migration.run', 'migration', (string) $this->tenant_id(), null, [
				'complete' => $state['complete'], 'processed' => $processed,
			], [ 'totals' => $totals, 'reviews_updated' => $reviews_updated ] );

			return [
				'ok'              => true,
				'phase'           => $state['phase'],
				'complete'        => $state['complete'],
				'processed'       => $processed,
				'totals'          => $totals,
				'reviews_updated' => $reviews_updated,
				'reconciliation'  => $reconciliation,
				'validation'      => $validation,
				'exceptions'      => $this->open_exceptions( $state ),
				// Explicit: gated steps are NOT part of run().
				'cutover_done'    => ! empty( $state['cutover_at'] ),
				'plaintext_cleared' => ! empty( $state['irreversible_cutpoint_at'] ),
			];
		} finally {
			$state = $this->state();
			$this->release_lock( $state, $owner );
		}
	}

	/** @param array<string,mixed> $state @return array<int,array<string,mixed>> */
	public function open_exceptions( array $state ): array {
		$open = [];
		foreach ( (array) ( $state['exceptions'] ?? [] ) as $key => $exception ) {
			if ( empty( $exception['resolved'] ) ) {
				$open[] = array_merge( [ 'key' => $key ], (array) $exception );
			}
		}
		return $open;
	}

	/** Status for admin UI / post-monitoring. @return array<string,mixed> */
	public function status(): array {
		$state = $this->state();
		return [
			'phase'             => $state['phase'] ?? 'preflight',
			'complete'          => ! empty( $state['complete'] ),
			'checkpoint'        => (int) ( $state['checkpoint_invite_id'] ?? 0 ),
			'baseline'          => $state['baseline'] ?? null,
			'reconciliation'    => $state['reconciliation'] ?? null,
			'validation'        => $state['validation'] ?? null,
			'exceptions'        => $this->open_exceptions( $state ),
			'exception_count'   => count( $this->open_exceptions( $state ) ),
			'dual_read_since'   => $state['dual_read_since'] ?? null,
			'observation_days'  => $this->config->int( 'migration_observation_days', 7 ),
			'cutover_at'        => $state['cutover_at'] ?? null,
			'irreversible_cutpoint_at' => $state['irreversible_cutpoint_at'] ?? null,
			'plaintext_rows'    => $this->snapshot()['plaintext_rows'],
			'locked'            => ! empty( $state['lock']['owner'] ),
		];
	}

	// ------------------------------------------------------------------
	// GATED irreversible steps — separate deliberate admin actions.
	// Default OFF, never called by run()/upgrade/cron.
	// ------------------------------------------------------------------

	/**
	 * Shared gate. Returns error code or '' when allowed.
	 *
	 * @param array<string,mixed> $state
	 * @param array{backup_verified?:bool,admin_confirmed?:bool} $gate
	 */
	private function gate_error( array $state, array $gate ): string {
		if ( empty( $state['complete'] ) || empty( $state['reconciliation']['ok'] ) ) {
			return 'reconciliation_not_passed';
		}
		if ( empty( $gate['backup_verified'] ) ) {
			return 'backup_not_verified';
		}
		if ( empty( $gate['admin_confirmed'] ) ) {
			return 'admin_confirmation_required';
		}
		return '';
	}

	/**
	 * Cutover (GATED): drop legacy global unique keys that 1.3.0
	 * supersedes (invites.dedupe_key, reviews.google_review_id) on
	 * MySQL, then enter post-monitoring. Refuses without backup
	 * verification + explicit admin confirmation.
	 *
	 * @param array{backup_verified?:bool,admin_confirmed?:bool,owner?:string} $gate
	 * @return array<string,mixed>
	 */
	public function cutover( array $gate ): array {
		$state = $this->state();
		$error = $this->gate_error( $state, $gate );
		if ( '' !== $error ) {
			return [ 'ok' => false, 'error' => $error ];
		}
		$owner = (string) ( $gate['owner'] ?? ( 'cutover-' . bin2hex( random_bytes( 4 ) ) ) );
		if ( ! $this->acquire_lock( $state, $owner ) ) {
			return [ 'ok' => false, 'error' => 'migration_locked' ];
		}
		try {
			$dropped = [];
			foreach ( [ [ 'invites', 'dedupe_key' ], [ 'reviews', 'google_review_id' ] ] as [ $logical, $index ] ) {
				if ( $this->mysql_index_exists( $this->table( $logical ), $index ) ) {
					$this->wpdb->query( "ALTER TABLE {$this->table( $logical )} DROP INDEX {$index}" ); // phpcs:ignore -- Internal table/index names.
					$dropped[] = $logical . '.' . $index;
				}
			}
			$state['cutover_at']       = self::now();
			$state['cutover_by']       = $this->repo->tenant()->actor();
			$state['backup_verified_at'] = self::now();
			$state['phase']            = 'post_monitoring';
			$this->save_state( $state );
			$this->audit->record( 'migration.cutover', 'migration', (string) $this->tenant_id(), null, [
				'cutover_at' => $state['cutover_at'], 'dropped_indexes' => $dropped,
			], [ 'backup_verified' => true ] );
			return [ 'ok' => true, 'cutover_at' => $state['cutover_at'], 'dropped_indexes' => $dropped, 'phase' => 'post_monitoring' ];
		} finally {
			$state = $this->state();
			$this->release_lock( $state, $owner );
		}
	}

	private function mysql_index_exists( string $table, string $index ): bool {
		try {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Index name bound via prepare() placeholder; only the internal table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", $index ),
				defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
			return is_array( $rows ) && [] !== $rows;
		} catch ( Throwable $e ) {
			return false; // SQLite rehearsal / non-MySQL: nothing to drop.
		}
	}

	/**
	 * Clear plaintext PII (GATED, IRREVERSIBLE). Separate deliberate
	 * action — never part of automatic upgrade or run(). Requires
	 * reconciliation passed + backup verified + explicit admin
	 * confirmation. Records the irreversible cutpoint in state, audit
	 * and WP option; after this, downgrade is not promised.
	 * Only rows whose *_enc is present are cleared; rows without enc
	 * are reported and left untouched.
	 *
	 * @param array{backup_verified?:bool,admin_confirmed?:bool,owner?:string} $gate
	 * @return array<string,mixed>
	 */
	public function clear_plaintext_pii( array $gate ): array {
		$state = $this->state();
		$error = $this->gate_error( $state, $gate );
		if ( '' !== $error ) {
			return [ 'ok' => false, 'error' => $error ];
		}
		$owner = (string) ( $gate['owner'] ?? ( 'clear-pii-' . bin2hex( random_bytes( 4 ) ) ) );
		if ( ! $this->acquire_lock( $state, $owner ) ) {
			return [ 'ok' => false, 'error' => 'migration_locked' ];
		}
		try {
			$invites = $this->table( 'invites' );
			$tid     = $this->tenant_id();
			$skipped = $this->count_sql(
				"SELECT COUNT(*) FROM {$invites} WHERE tenant_id = %d AND ("
				. "(email <> '' AND (email_enc IS NULL OR email_enc = ''))"
				. " OR (phone <> '' AND (phone_enc IS NULL OR phone_enc = ''))"
				. " OR (external_uid <> '' AND (uid_enc IS NULL OR uid_enc = ''))"
				. " OR (contact_name <> '' AND (contact_name_enc IS NULL OR contact_name_enc = '')))",
				[ $tid ]
			);
			$cleared = 0;
			foreach ( [
				[ 'email', 'email_enc' ], [ 'phone', 'phone_enc' ],
				[ 'external_uid', 'uid_enc' ], [ 'contact_name', 'contact_name_enc' ],
			] as [ $plain, $enc ] ) {
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Values bound via prepare() placeholders; interpolated identifiers are the internal table name and column names from a fixed internal list. Sniffs do not recognise $this->wpdb->prepare().
				$affected = $this->wpdb->query( $this->wpdb->prepare(
					"UPDATE {$invites} SET {$plain} = '', version = version + 1, updated_at = %s"
					. " WHERE tenant_id = %d AND {$plain} <> '' AND {$enc} IS NOT NULL AND {$enc} <> ''",
					self::now(),
					$tid
				) );
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
				$cleared += (int) $affected;
			}
			$cutpoint = self::now();
			$state['irreversible_cutpoint_at'] = $cutpoint;
			$state['plaintext_cleared_by']     = $this->repo->tenant()->actor();
			$state['backup_verified_at']       = $cutpoint;
			$state['phase']                    = 'post_monitoring';
			$this->save_state( $state );
			if ( function_exists( 'update_option' ) ) {
				update_option( 'reviewcue_migration_irreversible_cutpoint_' . $tid, $cutpoint, false );
			}
			$this->audit->record( 'migration.plaintext_cleared', 'migration', (string) $tid, null, [
				'irreversible_cutpoint_at' => $cutpoint, 'fields_cleared' => $cleared, 'rows_skipped_no_enc' => $skipped,
			], [ 'backup_verified' => true, 'downgrade_promised' => false ] );
			return [
				'ok' => true, 'irreversible_cutpoint_at' => $cutpoint,
				'fields_cleared' => $cleared, 'rows_skipped_no_enc' => $skipped,
				'plaintext_rows_remaining' => $this->snapshot()['plaintext_rows'],
			];
		} finally {
			$state = $this->state();
			$this->release_lock( $state, $owner );
		}
	}
}
