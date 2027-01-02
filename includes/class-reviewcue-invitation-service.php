<?php
/** InvitationService: single entry point for creating invites.
 * Canonical dedupe (BookCue booking / manual / legacy / public
 * QR), eligibility (opt-out, cooldown, refund suppression,
 * quiet hours), PII stored encrypted + HMAC-hashed.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Invitation_Service {

	private ReviewCue_Repository $repo;
	private ReviewCue_Crypto $crypto;
	private ReviewCue_Config $config;
	private ReviewCue_Audit $audit;
	private ReviewCue_Outbox $outbox;
	private ReviewCue_Entitlement $entitlement;
	/** @var null|callable(array<string,mixed>):string Derives landing token from row (id+nonce). */
	private $token_deriver;

	public function __construct(
		ReviewCue_Repository $repo,
		ReviewCue_Crypto $crypto,
		?ReviewCue_Config $config = null,
		?ReviewCue_Audit $audit = null,
		?ReviewCue_Outbox $outbox = null,
		?ReviewCue_Entitlement $entitlement = null,
		?callable $token_deriver = null
	) {
		$this->repo          = $repo;
		$this->crypto        = $crypto;
		$this->config        = $config ?? new ReviewCue_Config();
		$this->audit         = $audit ?? new ReviewCue_Audit( $repo );
		$this->outbox        = $outbox ?? new ReviewCue_Outbox( $repo );
		$this->entitlement   = $entitlement ?? ReviewCue_Entitlement::resolve( $this->config );
		$this->token_deriver = $token_deriver;
	}

	public function entitlement(): ReviewCue_Entitlement {
		return $this->entitlement;
	}

	public static function uuid(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return wp_generate_uuid4();
		}
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}

	/**
	 * Resolve the canonical service id from a creation request.
	 *
	 * @param array<string,mixed> $input
	 * @return array{canonical:?string,origin:string,needs_mapping:bool,reason:string}
	 */
	public function resolve_canonical( array $input ): array {
		$explicit = trim( (string) ( $input['canonical_service_id'] ?? '' ) );
		if ( '' !== $explicit ) {
			return [ 'canonical' => $explicit, 'origin' => (string) ( $input['service_origin'] ?? 'explicit' ), 'needs_mapping' => false, 'reason' => '' ];
		}

		$source = strtolower( trim( (string) ( $input['source_system'] ?? 'manual' ) ) );

		if ( 'bookcue' === $source ) {
			$booking_id = trim( (string) ( $input['booking_id'] ?? ( $input['booking_ref'] ?? '' ) ) );
			if ( '' === $booking_id ) {
				return [ 'canonical' => null, 'origin' => 'bookcue', 'needs_mapping' => true, 'reason' => 'missing_booking_id' ];
			}
			return [ 'canonical' => 'bc:' . $booking_id, 'origin' => 'bookcue', 'needs_mapping' => false, 'reason' => '' ];
		}

		if ( 'legacy' === $source ) {
			$dedupe_key = trim( (string) ( $input['dedupe_key'] ?? '' ) );
			if ( '' === $dedupe_key ) {
				return [ 'canonical' => null, 'origin' => 'legacy', 'needs_mapping' => true, 'reason' => 'missing_dedupe_key' ];
			}
			return [ 'canonical' => 'legacy:' . $dedupe_key, 'origin' => 'legacy', 'needs_mapping' => false, 'reason' => '' ];
		}

		if ( in_array( $source, [ 'public_qr', 'qr', 'public' ], true ) ) {
			$store = trim( (string) ( $input['store_id'] ?? 'default' ) ) ?: 'default';
			return [ 'canonical' => 'public:' . $store, 'origin' => 'public_qr', 'needs_mapping' => false, 'reason' => 'public_qr_no_personal_invite' ];
		}

		// Manual / API (default): fresh UUID canonical per manual invite.
		return [ 'canonical' => 'manual:' . self::uuid(), 'origin' => 'manual', 'needs_mapping' => false, 'reason' => '' ];
	}

	// ------------------------------------------------------------------
	// Eligibility
	// ------------------------------------------------------------------

	/** Refund threshold gate: any (default) | amount | none. */
	public function refund_suppresses( array $input ): bool {
		$threshold = (string) $this->config->get( 'refund_suppress_threshold', 'any' );
		if ( 'none' === $threshold ) {
			return false;
		}
		$amount = isset( $input['refund_amount'] ) ? (float) $input['refund_amount'] : null;
		if ( 'amount' === $threshold ) {
			return null !== $amount && $amount >= (float) $this->config->get( 'refund_suppress_min_amount', 0 )
				&& $amount > 0;
		}
		return ! empty( $input['refunded'] ) || ( null !== $amount && $amount > 0 );
	}

	/**
	 * If $ts falls in quiet hours (store timezone), return the timestamp
	 * quiet hours end; otherwise return $ts unchanged.
	 */
	public function quiet_hours_adjust( int $ts ): int {
		$start = $this->config->int( 'quiet_hours_start', 21 );
		$end   = $this->config->int( 'quiet_hours_end', 9 );
		if ( $start === $end ) {
			return $ts;
		}
		$tz_name = trim( (string) $this->config->get( 'store_timezone', '' ) );
		if ( '' === $tz_name && function_exists( 'wp_timezone_string' ) ) {
			$tz_name = (string) wp_timezone_string();
		}
		try {
			$tz = new DateTimeZone( '' !== $tz_name ? $tz_name : 'UTC' );
		} catch ( Throwable $e ) {
			$tz = new DateTimeZone( 'UTC' );
		}
		$local = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz );
		$hour  = (int) $local->format( 'G' );
		$in_quiet = $start > $end
			? ( $hour >= $start || $hour < $end )   // wraps midnight, e.g. 21-09
			: ( $hour >= $start && $hour < $end );
		if ( ! $in_quiet ) {
			return $ts;
		}
		$until = $local->setTime( $end, 0, 0 );
		if ( $until->getTimestamp() <= $ts ) {
			$until = $until->modify( '+1 day' );
		}
		return $until->getTimestamp();
	}

	/**
	 * Evaluate eligibility. Returns [allowed, reason, effective_channel].
	 * Refund is handled by the caller (creates a suppressed invite).
	 *
	 * @param array<string,mixed> $input
	 * @return array{0:bool,1:string,2:string}
	 */
	public function check_eligibility( array $input ): array {
		$tenant_enabled = array_key_exists( 'tenant_enabled', $input )
			? ! empty( $input['tenant_enabled'] )
			: $this->config->bool( 'tenant_enabled', true );
		if ( ! $tenant_enabled ) {
			return [ false, 'tenant_disabled', '' ];
		}

		$email   = trim( (string) ( $input['email'] ?? '' ) );
		$phone   = trim( (string) ( $input['phone'] ?? '' ) );
		$uid     = trim( (string) ( $input['uid'] ?? ( $input['external_uid'] ?? '' ) ) );
		$channel = strtolower( trim( (string) ( $input['channel'] ?? 'auto' ) ) ) ?: 'auto';
		if ( ! in_array( $channel, [ 'auto', 'line', 'email' ], true ) ) {
			$channel = 'auto';
		}

		// Entitlement server-side gate (Free: no LINE/AI).
		$gated = $this->entitlement->gate_channel( $channel, '' !== $email );
		if ( '' === $gated ) {
			return [ false, 'entitlement', '' ];
		}
		$channel = $gated;

		// Optout, scope-aware, dual hash version; global wins.
		$hashes = [];
		foreach ( [ 'email' => $email, 'uid' => $uid, 'phone' => $phone ] as $type => $value ) {
			if ( '' !== $value ) {
				$hashes = array_merge( $hashes, array_values( $this->crypto->hashes_for( $type, $value ) ) );
			}
		}
		$scopes = [];
		foreach ( $this->repo->find_optouts( $hashes ) as $row ) {
			$scopes[ (string) $row['scope'] ] = true;
		}
		// Legacy 1.2.3 optout_at marker = global (pre-scope behaviour).
		if ( '' !== $email && $this->repo->has_legacy_optout( 'email', array_merge(
			array_values( $this->crypto->hashes_for( 'email', $email ) ),
			[ hash( 'sha256', strtolower( $email ) ) ]
		) ) ) {
			$scopes['global'] = true;
		}
		if ( '' !== $uid && $this->repo->has_legacy_optout( 'uid', array_values( $this->crypto->hashes_for( 'uid', $uid ) ) ) ) {
			$scopes['global'] = true;
		}
		if ( isset( $scopes['global'] ) ) {
			return [ false, 'opted_out', '' ];
		}
		$can_line  = $this->entitlement->allows( 'line' ) && ( '' !== $uid || '' !== $phone );
		$can_email = '' !== $email;
		if ( 'line' === $channel && isset( $scopes['line'] ) ) {
			if ( $can_email && ! isset( $scopes['email'] ) ) {
				$channel = 'email';
			} else {
				return [ false, 'opted_out', '' ];
			}
		} elseif ( 'email' === $channel && isset( $scopes['email'] ) ) {
			if ( $can_line && ! isset( $scopes['line'] ) ) {
				$channel = 'line';
			} else {
				return [ false, 'opted_out', '' ];
			}
		} elseif ( 'auto' === $channel ) {
			$line_blocked  = isset( $scopes['line'] );
			$email_blocked = isset( $scopes['email'] );
			if ( $line_blocked && $email_blocked ) {
				return [ false, 'opted_out', '' ];
			}
			if ( $line_blocked && $can_email ) {
				$channel = 'email';
			} elseif ( $email_blocked && $can_line ) {
				$channel = 'line';
			} elseif ( $email_blocked && ! $can_line ) {
				return [ false, 'opted_out', '' ];
			} elseif ( $line_blocked && ! $can_email ) {
				return [ false, 'opted_out', '' ];
			}
		}

		// Cooldown via identity_hash: email first, uid second.
		if ( empty( $input['force'] ) ) {
			$last = null;
			if ( '' !== $email ) {
				$last = $this->repo->latest_invite_by_identity( 'email', array_merge(
					array_values( $this->crypto->hashes_for( 'email', $email ) ),
					[ hash( 'sha256', strtolower( $email ) ) ] // legacy 1.2.3 hash
				) );
			}
			if ( null === $last && '' !== $uid ) {
				$last = $this->repo->latest_invite_by_identity( 'uid', array_values( $this->crypto->hashes_for( 'uid', $uid ) ) );
			}
			if ( null !== $last
				&& ! in_array( (string) ( $last['invite_status'] ?? '' ), [ 'suppressed', 'cancelled' ], true )
				&& ! in_array( (string) ( $last['status'] ?? '' ), [ 'suppressed', 'cancelled' ], true ) ) {
				$no_engagement = empty( $last['opened_at'] ) && empty( $last['clicked_google_at'] ) && empty( $last['feedback_at'] );
				$days = $this->config->int( 'cooldown_days', 90 );
				if ( $no_engagement && $this->config->bool( 'cooldown_use_no_engagement', true ) ) {
					$days = $this->config->int( 'cooldown_days_no_engagement', 45 );
				}
				$now     = isset( $input['now_ts'] ) ? (int) $input['now_ts'] : time();
				$last_ts = strtotime( (string) $last['created_at'] . ' UTC' );
				if ( $days > 0 && false !== $last_ts && ( $now - $last_ts ) < $days * 86400 ) {
					return [ false, 'cooldown', '' ];
				}
			}
		}

		return [ true, '', $channel ];
	}

	/**
	 * Delivery-time eligibility re-check (Stage 3): optout scope, refund,
	 * expiry, tenant, entitlement. Cooldown is NOT re-applied (the invite
	 * itself is the latest one). Input is a hydrated invite row.
	 *
	 * @param array<string,mixed> $invite Hydrated row (email/phone/external_uid filled).
	 * @return array{0:bool,1:string,2:string} [allowed, reason, effective_channel]
	 */
	public function check_delivery_eligibility( array $invite, string $channel = 'auto' ): array {
		if ( ! $this->config->bool( 'tenant_enabled', true ) ) {
			return [ false, 'tenant_disabled', '' ];
		}
		if ( in_array( (string) ( $invite['invite_status'] ?? '' ), [ 'suppressed', 'cancelled' ], true )
			|| in_array( (string) ( $invite['status'] ?? '' ), [ 'suppressed', 'cancelled', 'optout' ], true ) ) {
			return [ false, 'suppressed', '' ];
		}
		if ( 'refunded' === (string) ( $invite['source_validity'] ?? '' ) && empty( $invite['sent_at'] ) ) {
			return [ false, 'refunded', '' ];
		}
		if ( ! empty( $invite['optout_at'] ) ) {
			return [ false, 'opted_out', '' ];
		}
		if ( ! empty( $invite['expires_at'] ) && strtotime( (string) $invite['expires_at'] . ' UTC' ) <= time()
			&& empty( $invite['sent_at'] ) ) {
			return [ false, 'expired', '' ];
		}
		$email = trim( (string) ( $invite['email'] ?? '' ) );
		$phone = trim( (string) ( $invite['phone'] ?? '' ) );
		$uid   = trim( (string) ( $invite['external_uid'] ?? '' ) );
		$channel = in_array( $channel, [ 'auto', 'line', 'email' ], true ) ? $channel : 'auto';
		$gated = $this->entitlement->gate_channel( $channel, '' !== $email );
		if ( '' === $gated ) {
			return [ false, 'entitlement', '' ];
		}
		$channel = $gated;
		$hashes = [];
		foreach ( [ 'email' => $email, 'uid' => $uid, 'phone' => $phone ] as $type => $value ) {
			if ( '' !== $value ) {
				$hashes = array_merge( $hashes, array_values( $this->crypto->hashes_for( $type, $value ) ) );
			}
		}
		$scopes = [];
		foreach ( $this->repo->find_optouts( $hashes ) as $row ) {
			$scopes[ (string) $row['scope'] ] = true;
		}
		if ( isset( $scopes['global'] ) ) {
			return [ false, 'opted_out', '' ];
		}
		$can_line  = $this->entitlement->allows( 'line' ) && ( '' !== $uid || '' !== $phone );
		$can_email = '' !== $email;
		if ( 'line' === $channel && isset( $scopes['line'] ) ) {
			return $can_email && ! isset( $scopes['email'] ) ? [ true, '', 'email' ] : [ false, 'opted_out', '' ];
		}
		if ( 'email' === $channel && isset( $scopes['email'] ) ) {
			return $can_line && ! isset( $scopes['line'] ) ? [ true, '', 'line' ] : [ false, 'opted_out', '' ];
		}
		if ( 'auto' === $channel ) {
			if ( isset( $scopes['line'] ) && isset( $scopes['email'] ) ) {
				return [ false, 'opted_out', '' ];
			}
			if ( isset( $scopes['line'] ) && $can_email ) {
				$channel = 'email';
			} elseif ( isset( $scopes['email'] ) && $can_line ) {
				$channel = 'line';
			} elseif ( isset( $scopes['email'] ) && ! $can_line ) {
				return [ false, 'opted_out', '' ];
			} elseif ( isset( $scopes['line'] ) && ! $can_email ) {
				return [ false, 'opted_out', '' ];
			}
		}
		return [ true, '', $channel ];
	}

	// ------------------------------------------------------------------
	// Create
	// ------------------------------------------------------------------

	/**
	 * Create (or return existing) invite for one canonical service.
	 *
	 * @param array<string,mixed> $input resolve_canonical() keys plus:
	 *   email, phone, uid/external_uid, name, service_name/service, channel,
	 *   scheduled_at, delay_hours, force, refunded/refund_amount,
	 *   tenant_enabled, now_ts, source_label, dedupe_key, booking_ref.
	 * @return array<string,mixed> status: created|existing|skipped|
	 *   suppressed|needs_mapping|public_qr (+ reason, invite, channel,
	 *   scheduled_at, token on create)
	 */
	public function create_invite( array $input ): array {
		// Blank manual/API invite guard (2027-01-01 #20): selecting a
		// channel in the admin form submitted it with every field
		// empty and created a blank invite. A manual invite with no
		// name and no contact channel (email/phone/uid) can never be
		// delivered or identified, so reject it without creating any
		// record. Source systems carrying their own identity are
		// exempt: bookcue/beauty_ops/legacy resolve via booking/order
		// refs (needs_mapping when missing) and public_qr records no
		// personal invite by design.
		$blank_source = strtolower( trim( (string) ( $input['source_system'] ?? 'manual' ) ) );
		if ( '' === trim( (string) ( $input['canonical_service_id'] ?? '' ) )
			&& ! in_array( $blank_source, [ 'bookcue', 'beauty_ops', 'beauty-ops', 'ops', 'legacy', 'public_qr', 'qr', 'public' ], true )
			&& '' === trim( (string) ( $input['name'] ?? ( $input['contact_name'] ?? '' ) ) )
			&& '' === trim( (string) ( $input['email'] ?? '' ) )
			&& '' === trim( (string) ( $input['phone'] ?? '' ) )
			&& '' === trim( (string) ( $input['uid'] ?? ( $input['external_uid'] ?? '' ) ) ) ) {
			$this->audit->record( 'invite.blank_rejected', 'canonical_service', '', null, null, [ 'reason' => 'blank_invite' ] );
			return [ 'status' => 'invalid', 'reason' => 'blank_invite', 'canonical_service_id' => null, 'invite' => null ];
		}
		$resolved = $this->resolve_canonical( $input );
		if ( $resolved['needs_mapping'] || null === $resolved['canonical'] ) {
			$this->audit->record( 'invite.needs_mapping', 'canonical_service', '', null, null, [ 'reason' => $resolved['reason'] ] );
			return [ 'status' => 'needs_mapping', 'reason' => $resolved['reason'], 'canonical_service_id' => null, 'invite' => null ];
		}
		$canonical = $resolved['canonical'];

		if ( 'public_qr' === $resolved['origin'] ) {
			// 公開 QR 只記錄來源，不建個人 invite (P0 定案).
			$this->ensure_canonical( $canonical, $resolved['origin'], $input );
			return [ 'status' => 'public_qr', 'reason' => 'public_qr_no_personal_invite', 'canonical_service_id' => $canonical, 'invite' => null ];
		}

		// Fast path: canonical invite already exists -> winner.
		$existing = $this->repo->find_invite_by_canonical( $canonical );
		if ( null === $existing ) {
			// Legacy 1.2.3 row (canonical not yet backfilled, Stage 5).
			$dedupe = $this->legacy_dedupe_key( $input, $resolved );
			if ( '' !== $dedupe ) {
				$existing = $this->repo->find_invite_by_dedupe_key( $dedupe );
			}
		}
		if ( null !== $existing ) {
			return [ 'status' => 'existing', 'reason' => '', 'canonical_service_id' => $canonical, 'invite' => $existing, 'channel' => (string) ( $existing['channel'] ?? 'auto' ) ];
		}

		$refund_suppressed = $this->refund_suppresses( $input );
		$channel           = strtolower( trim( (string) ( $input['channel'] ?? 'auto' ) ) ) ?: 'auto';
		if ( ! $refund_suppressed ) {
			[ $allowed, $reason, $channel ] = $this->check_eligibility( $input );
			if ( ! $allowed ) {
				$this->audit->record( 'invite.skipped', 'canonical_service', $canonical, null, null, [ 'reason' => $reason ] );
				return [ 'status' => 'skipped', 'reason' => $reason, 'canonical_service_id' => $canonical, 'invite' => null, 'channel' => '' ];
			}
		}

		$tenant_id = $this->repo->tenant()->tenant_id();
		$now_ts    = isset( $input['now_ts'] ) ? (int) $input['now_ts'] : time();
		$now       = gmdate( 'Y-m-d H:i:s', $now_ts );

		$email = trim( (string) ( $input['email'] ?? '' ) );
		$phone = trim( (string) ( $input['phone'] ?? '' ) );
		$uid   = trim( (string) ( $input['uid'] ?? ( $input['external_uid'] ?? '' ) ) );
		$name  = trim( (string) ( $input['name'] ?? ( $input['contact_name'] ?? '' ) ) );
		$aad   = static fn( string $field ): string => 'tenant:' . $tenant_id . ':' . $field;

		// Scheduling: delay + quiet hours (store timezone).
		$scheduled_ts = null;
		if ( ! $refund_suppressed ) {
			if ( ! empty( $input['scheduled_at'] ) ) {
				$parsed = is_numeric( $input['scheduled_at'] )
					? (int) $input['scheduled_at']
					: strtotime( (string) $input['scheduled_at'] . ' UTC' );
				$scheduled_ts = false === $parsed ? null : $parsed;
			} elseif ( array_key_exists( 'delay_hours', $input ) && null !== $input['delay_hours'] ) {
				$delay = max( 0, (int) $input['delay_hours'] );
				$scheduled_ts = $delay > 0 ? $now_ts + $delay * 3600 : null;
			}
			// Wizard self-test is explicit + immediate: quiet hours
			// protect customers, not the shop owner testing.
			$is_wizard_test = 'wizard_test' === (string) ( $input['source_label'] ?? '' );
			$send_ts        = $is_wizard_test
				? ( $scheduled_ts ?? $now_ts )
				: $this->quiet_hours_adjust( $scheduled_ts ?? $now_ts );
			$scheduled_ts = $send_ts > $now_ts ? $send_ts : null;
		}
		$scheduled_at = null !== $scheduled_ts ? gmdate( 'Y-m-d H:i:s', $scheduled_ts ) : null;

		$token_nonce = bin2hex( random_bytes( 16 ) );
		$token       = bin2hex( random_bytes( 32 ) );
		$source_label = (string) ( $input['source_label'] ?? ( $input['source_system'] ?? $resolved['origin'] ) );
		$dedupe_key   = $this->legacy_dedupe_key( $input, $resolved );

		$this->repo->begin();
		try {
			$this->ensure_canonical( $canonical, $resolved['origin'], $input );
			if ( $refund_suppressed ) {
				$this->repo->update_canonical_fields( $canonical, [ 'source_validity' => 'refunded' ] );
			}

			$entity_type = (string) ( $input['source_entity_type'] ?? $resolved['origin'] );
			$entity_id   = (string) ( $input['source_entity_id'] ?? $canonical );
			$mapping_id  = $this->repo->insert_mapping( [
				'source_system'        => (string) ( $input['source_system'] ?? $resolved['origin'] ),
				'source_entity_type'   => $entity_type,
				'source_entity_id'     => $entity_id,
				'canonical_service_id' => $canonical,
				'mapping_status'       => 'valid',
			] );
			if ( null === $mapping_id && ! $this->repo->was_duplicate() ) {
				throw new RuntimeException( 'source_mapping insert failed' );
			}
			if ( null === $mapping_id ) {
				$winner_mapping = $this->repo->find_mapping( (string) ( $input['source_system'] ?? $resolved['origin'] ), $entity_type, $entity_id );
				if ( null !== $winner_mapping && $winner_mapping['canonical_service_id'] !== $canonical ) {
					$this->repo->rollback();
					$this->audit->record( 'invite.needs_mapping', 'canonical_service', $canonical, null, null, [ 'reason' => 'mapping_conflict' ] );
					return [ 'status' => 'needs_mapping', 'reason' => 'mapping_conflict', 'canonical_service_id' => $canonical, 'invite' => null ];
				}
			}

			$invite_id = $this->repo->insert_invite( [
				'invite_uuid'          => self::uuid(),
				'canonical_service_id' => $canonical,
				'dedupe_key'           => '' !== $dedupe_key ? $dedupe_key : null,
				'source'               => $source_label,
				'booking_ref'          => isset( $input['booking_id'] ) || isset( $input['booking_ref'] )
					? (string) ( $input['booking_id'] ?? $input['booking_ref'] ) : null,
				// PII only in *_enc + *_hash (incl. contact_name, Yun 2026-12-26);
				// legacy plaintext columns stay empty on the new path.
				'contact_name'         => '',
				'contact_name_enc'     => '' !== $name ? $this->crypto->encrypt( $name, $aad( 'contact_name' ) ) : null,
				'contact_name_hash'    => $this->crypto->hash_identity( 'name', $name )['hash'],
				'email'                => '',
				'phone'                => '',
				'external_uid'         => '',
				'email_enc'            => '' !== $email ? $this->crypto->encrypt( $email, $aad( 'email' ) ) : null,
				'email_hash'           => $this->crypto->hash_identity( 'email', $email )['hash'],
				'phone_enc'            => '' !== $phone ? $this->crypto->encrypt( $phone, $aad( 'phone' ) ) : null,
				'phone_hash'           => $this->crypto->hash_identity( 'phone', $phone )['hash'],
				'uid_enc'              => '' !== $uid ? $this->crypto->encrypt( $uid, $aad( 'uid' ) ) : null,
				'uid_hash'             => $this->crypto->hash_identity( 'uid', $uid )['hash'],
				'hash_key_version'     => $this->crypto->current_hash_version(),
				'channel'              => $channel,
				'service_name'         => (string) ( $input['service_name'] ?? ( $input['service'] ?? '' ) ),
				'status'               => $refund_suppressed ? 'suppressed' : ( null !== $scheduled_at ? 'scheduled' : 'created' ),
				'invite_status'        => $refund_suppressed ? 'suppressed' : ( null !== $scheduled_at ? 'scheduled' : 'eligible' ),
				'delivery_status'      => $refund_suppressed ? 'suppressed' : 'queued',
				'reminder_status'      => $refund_suppressed ? 'stopped' : ( $this->config->bool( 'reminder_enabled', true ) ? 'scheduled' : 'none' ),
				'feedback_status'      => 'none',
				'consent_status'       => 'unknown',
				'source_validity'      => $refund_suppressed ? 'refunded' : 'valid',
				'engagement_status'    => 'none',
				'version'              => 1,
				'consent_snapshot'     => isset( $input['consent_snapshot'] ) ? (string) json_encode( $input['consent_snapshot'], JSON_UNESCAPED_UNICODE ) : null,
				'token_hash'           => hash( 'sha256', $token ),
				'token_nonce'          => $token_nonce,
				'scheduled_at'         => $scheduled_at,
				'expires_at'           => $input['expires_at'] ?? gmdate( 'Y-m-d H:i:s', $now_ts + max( 1, $this->config->int( 'expiry_days', 30 ) ) * 86400 ),
				'created_at'           => $now,
				'updated_at'           => $now,
			] );

			if ( null === $invite_id ) {
				if ( $this->repo->was_duplicate() ) {
					$this->repo->rollback();
					$winner = $this->repo->find_invite_by_canonical( $canonical )
						?? ( '' !== $dedupe_key ? $this->repo->find_invite_by_dedupe_key( $dedupe_key ) : null );
					if ( null !== $winner ) {
						return [ 'status' => 'existing', 'reason' => 'unique_conflict_reread', 'canonical_service_id' => $canonical, 'invite' => $winner, 'channel' => (string) ( $winner['channel'] ?? 'auto' ) ];
					}
				}
				// Duplicate key with no winner in this tenant (e.g. legacy
				// global dedupe_key owned elsewhere): queue, never guess.
				$this->repo->rollback();
				$this->audit->record( 'invite.needs_mapping', 'canonical_service', $canonical, null, null, [ 'reason' => 'duplicate_unresolved' ] );
				return [ 'status' => 'needs_mapping', 'reason' => 'duplicate_unresolved', 'canonical_service_id' => $canonical, 'invite' => null ];
			}

			// Landing token: derive from id+nonce when the plugin injects
			// its 1.2.3 token_for() so existing links keep working.
			if ( null !== $this->token_deriver ) {
				$token = (string) call_user_func( $this->token_deriver, [ 'id' => $invite_id, 'token_nonce' => $token_nonce ] );
				$this->repo->update_invite_fields( $invite_id, [ 'token_hash' => hash( 'sha256', $token ) ] );
			}

			if ( ! $refund_suppressed ) {
				$job_id = $this->repo->insert_job( [
					'invite_id' => $invite_id,
					'job_type'  => 'initial',
					'channel'   => $channel,
					'status'    => 'queued',
					'run_at'    => $scheduled_at ?? $now,
					'version'   => 1,
				] );
				if ( null === $job_id && ! $this->repo->was_duplicate() ) {
					throw new RuntimeException( 'delivery_job insert failed' );
				}
			}

			$this->outbox->enqueue( $refund_suppressed ? 'invite.suppressed_refund' : 'invite.created', 'invite', (string) $invite_id, [
				'canonical_service_id' => $canonical,
				'origin'               => $resolved['origin'],
			] );
			$this->audit->record( $refund_suppressed ? 'invite.suppressed_refund' : 'invite.created', 'invite', (string) $invite_id, null, [
				'canonical_service_id' => $canonical,
				'invite_status'        => $refund_suppressed ? 'suppressed' : ( null !== $scheduled_at ? 'scheduled' : 'eligible' ),
			] );

			$this->repo->commit();
		} catch ( Throwable $e ) {
			$this->repo->rollback();
			throw $e;
		}

		$invite = $this->repo->find_invite( $invite_id );
		return [
			'status'               => $refund_suppressed ? 'suppressed' : 'created',
			'reason'               => $refund_suppressed ? 'refund' : '',
			'canonical_service_id' => $canonical,
			'invite'               => $invite,
			'channel'              => $channel,
			'scheduled_at'         => $scheduled_at,
			// Returned once for link building; only its hash is stored.
			'token'                => $token,
		];
	}

	/** Legacy dedupe_key format "source:booking_ref" (1.2.3). */
	private function legacy_dedupe_key( array $input, array $resolved ): string {
		if ( ! empty( $input['dedupe_key'] ) && 'legacy' !== ( $input['source_system'] ?? '' ) ) {
			return (string) $input['dedupe_key'];
		}
		$booking_ref = trim( (string) ( $input['booking_ref'] ?? ( $input['booking_id'] ?? '' ) ) );
		if ( '' === $booking_ref ) {
			return '';
		}
		$label = (string) ( $input['source_label'] ?? ( $input['source_system'] ?? $resolved['origin'] ) );
		// Legacy dedupe_key UNIQUE is global (removed Stage 5); namespace
		// non-default tenants so the same booking id cannot collide.
		$tenant_id = $this->repo->tenant()->tenant_id();
		return ( $tenant_id > 1 ? 't' . $tenant_id . ':' : '' ) . $label . ':' . $booking_ref;
	}

	// ------------------------------------------------------------------
	// Refund / cancel / optout applied to an existing invite
	// ------------------------------------------------------------------

	/**
	 * Refund event: unsent invite suppressed + jobs suppressed + reminder
	 * stopped; already-sent invite keeps its landing page but neutral
	 * (source_validity=refunded) and reminder stops. Never withdrawn.
	 *
	 * @param array<string,mixed> $input refunded/refund_amount + canonical
	 *        or booking_ref/dedupe_key identification.
	 * @return array<string,mixed>
	 */
	public function apply_refund( array $input ): array {
		if ( ! $this->refund_suppresses( $input + [ 'refunded' => true ] ) ) {
			return [ 'status' => 'ignored', 'reason' => 'below_threshold', 'invite' => null ];
		}
		$invite = $this->find_target_invite( $input );
		if ( null === $invite ) {
			$this->audit->record( 'invite.refund_no_target', 'canonical_service', (string) ( $input['canonical_service_id'] ?? '' ), null, null, [] );
			return [ 'status' => 'needs_mapping', 'reason' => 'refund_target_not_found', 'invite' => null ];
		}
		$canonical = (string) ( $invite['canonical_service_id'] ?? '' );
		if ( '' !== $canonical ) {
			$this->repo->update_canonical_fields( $canonical, [ 'source_validity' => 'refunded' ] );
		}
		$sent = ! empty( $invite['sent_at'] ) || 'sent' === (string) ( $invite['invite_status'] ?? '' );
		if ( $sent ) {
			$this->repo->update_invite_fields( (int) $invite['id'], [
				'source_validity' => 'refunded',
				'reminder_status' => 'stopped',
			] );
			$this->audit->record( 'invite.refund_sent_neutral', 'invite', (string) $invite['id'], null, [ 'source_validity' => 'refunded' ] );
			return [ 'status' => 'sent_neutral', 'reason' => 'refund', 'invite' => $this->repo->find_invite( (int) $invite['id'] ), 'landing_neutral' => true ];
		}
		$this->repo->suppress_queued_jobs( (int) $invite['id'] );
		$this->repo->update_invite_fields( (int) $invite['id'], [
			'status'          => 'suppressed',
			'invite_status'   => 'suppressed',
			'delivery_status' => 'suppressed',
			'reminder_status' => 'stopped',
			'source_validity' => 'refunded',
		] );
		$this->outbox->enqueue( 'invite.suppressed_refund', 'invite', (string) $invite['id'], [ 'canonical_service_id' => $canonical ] );
		$this->audit->record( 'invite.suppressed_refund', 'invite', (string) $invite['id'], null, [ 'invite_status' => 'suppressed' ] );
		return [ 'status' => 'suppressed', 'reason' => 'refund', 'invite' => $this->repo->find_invite( (int) $invite['id'] ) ];
	}

	/** Booking corrected away from completed: cancel if still unsent. */
	public function cancel_unsent( array $input ): array {
		$invite = $this->find_target_invite( $input );
		if ( null === $invite ) {
			return [ 'status' => 'not_found', 'invite' => null ];
		}
		if ( ! empty( $invite['sent_at'] ) ) {
			return [ 'status' => 'already_sent', 'invite' => $invite ];
		}
		$this->repo->suppress_queued_jobs( (int) $invite['id'] );
		$this->repo->update_invite_fields( (int) $invite['id'], [
			'status'          => 'cancelled',
			'invite_status'   => 'cancelled',
			'delivery_status' => 'suppressed',
			'reminder_status' => 'stopped',
		] );
		$this->audit->record( 'invite.cancelled', 'invite', (string) $invite['id'], null, [ 'invite_status' => 'cancelled' ] );
		return [ 'status' => 'cancelled', 'invite' => $this->repo->find_invite( (int) $invite['id'] ) ];
	}

	/** @param array<string,mixed> $input */
	private function find_target_invite( array $input ): ?array {
		$canonical = trim( (string) ( $input['canonical_service_id'] ?? '' ) );
		if ( '' === $canonical && ! empty( $input['booking_id'] ) ) {
			$canonical = 'bc:' . trim( (string) $input['booking_id'] );
		}
		if ( '' === $canonical && ! empty( $input['order_item_id'] ) ) {
			$canonical = 'ops:' . trim( (string) $input['order_item_id'] );
		}
		if ( '' !== $canonical ) {
			$invite = $this->repo->find_invite_by_canonical( $canonical );
			if ( null !== $invite ) {
				return $invite;
			}
		}
		$dedupe = trim( (string) ( $input['dedupe_key'] ?? '' ) );
		if ( '' === $dedupe && ! empty( $input['booking_ref'] ) ) {
			$dedupe = (string) ( $input['source_label'] ?? 'bookcue' ) . ':' . trim( (string) $input['booking_ref'] );
		}
		return '' !== $dedupe ? $this->repo->find_invite_by_dedupe_key( $dedupe ) : null;
	}

	/**
	 * Record an optout. The optouts row is unique per (identity,scope);
	 * consent_records is append-only — every explicit confirmation
	 * appends a record with source/time/text version, even when the
	 * optout already existed. Scope: line|email|global, global wins.
	 * Re-binding an identity never clears optouts (重新綁定≠重新同意);
	 * only an explicit re-consent flow may grant again.
	 *
	 * @param array<string,mixed> $meta text_version/confirmed_at/confirmation.
	 */
	public function record_optout( string $identity_type, string $identity_value, string $scope, string $source, array $meta = [] ): bool {
		if ( '' === trim( $identity_value ) || ! in_array( $scope, [ 'line', 'email', 'global' ], true ) ) {
			return false;
		}
		$hash = $this->crypto->hash_identity( $identity_type, $identity_value );
		$id   = $this->repo->insert_optout( [
			'identity_type'    => $identity_type,
			'identity_hash'    => $hash['hash'],
			'hash_key_version' => $hash['version'],
			'scope'            => $scope,
			'source'           => $source,
		] );
		if ( null === $id && ! $this->repo->was_duplicate() ) {
			return false;
		}
		$evidence = array_merge(
			[
				'text_version' => (string) $this->config->get( 'consent_text_version', 'optout-v1' ),
				'confirmed_at' => gmdate( 'Y-m-d H:i:s' ),
				'scope'        => $scope,
				'source'       => $source,
			],
			$meta
		);
		$this->repo->insert_consent_record( [
			'identity_type'    => $identity_type,
			'identity_hash'    => $hash['hash'],
			'hash_key_version' => $hash['version'],
			'consent_status'   => 'opted_out',
			'scope'            => $scope,
			'source'           => $source,
			'evidence'         => (string) json_encode( $evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
		] );
		$this->audit->record( 'consent.optout', 'identity', $hash['hash'], null, null, [ 'scope' => $scope, 'source' => $source ] );
		return true;
	}

	/**
	 * Cancel every still-pending invite of the opted-out identities
	 * (Yun 2027-01-01 #27). Opt-out previously only recorded consent,
	 * suppressed the primary invite's queued jobs and stopped its
	 * reminder — the invite axis stayed 'scheduled' and other
	 * pending invites of the same identity were untouched. Sent
	 * invites are never rewritten (see Repository). Audited per
	 * cancelled invite.
	 *
	 * @param array<int,array{0:string,1:string}> $identities [type, value] pairs.
	 * @return int Number of invites cancelled.
	 */
	public function cancel_pending_for_optout( array $identities, string $scope, string $source, int $now_ts ): int {
		$scope = in_array( $scope, [ 'line', 'email', 'global' ], true ) ? $scope : 'global';
		$seen = [];
		$cancelled = 0;
		foreach ( $identities as $identity ) {
			[ $type, $value ] = [ (string) ( $identity[0] ?? '' ), (string) ( $identity[1] ?? '' ) ];
			if ( '' === trim( $value ) || ! in_array( $type, [ 'email', 'uid', 'phone' ], true ) ) {
				continue;
			}
			$hashes = array_values( $this->crypto->hashes_for( $type, $value ) );
			foreach ( $this->repo->find_invites_by_identity_hash( $type, $hashes, 200 ) as $row ) {
				$invite_id = (int) $row['id'];
				if ( isset( $seen[ $invite_id ] ) ) {
					continue;
				}
				$seen[ $invite_id ] = true;
				$fresh = $this->repo->find_invite( $invite_id );
				if ( null === $fresh ) {
					continue;
				}
				$before = (string) ( $fresh['invite_status'] ?? '' );
				if ( $this->repo->cancel_pending_invite_for_optout( $fresh, $scope, $now_ts ) ) {
					$cancelled++;
					$this->audit->record( 'invite.cancelled_optout', 'invite', (string) $invite_id,
						[ 'invite_status' => $before ], [ 'invite_status' => 'cancelled' ],
						[ 'scope' => $scope, 'source' => $source ] );
				}
			}
		}
		return $cancelled;
	}

	// ------------------------------------------------------------------
	// Dual-read PII (enc first, legacy plaintext fallback until Stage 5)
	// ------------------------------------------------------------------

	/**
	 * Fill contact_name/email/phone/external_uid on a row from *_enc,
	 * falling back to legacy plaintext columns.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	public function hydrate( array $row ): array {
		$tenant_id = (int) ( $row['tenant_id'] ?? $this->repo->tenant()->tenant_id() );
		$map = [
			'contact_name' => 'contact_name_enc',
			'email'        => 'email_enc',
			'phone'        => 'phone_enc',
			'external_uid' => 'uid_enc',
		];
		foreach ( $map as $plain => $enc_column ) {
			if ( '' === trim( (string) ( $row[ $plain ] ?? '' ) ) && ! empty( $row[ $enc_column ] ) ) {
				$field = 'external_uid' === $plain ? 'uid' : $plain;
				$row[ $plain ] = $this->crypto->decrypt( (string) $row[ $enc_column ], 'tenant:' . $tenant_id . ':' . $field );
			}
		}
		return $row;
	}

	/** @param array<string,mixed> $input */
	private function ensure_canonical( string $canonical, string $origin, array $input ): void {
		if ( null !== $this->repo->find_canonical( $canonical ) ) {
			return;
		}
		$id = $this->repo->insert_canonical( [
			'canonical_service_id' => $canonical,
			'service_origin'       => $origin,
			'service_name'         => (string) ( $input['service_name'] ?? ( $input['service'] ?? '' ) ),
			'store_id'             => (string) ( $input['store_id'] ?? '' ),
			'customer_ref'         => (string) ( $input['customer_ref'] ?? '' ),
			'source_validity'      => 'valid',
			'completed_at'         => $input['completed_at'] ?? null,
		] );
		if ( null === $id && ! $this->repo->was_duplicate() ) {
			throw new RuntimeException( 'canonical_service insert failed' );
		}
	}
}
