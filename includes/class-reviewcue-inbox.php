<?php
/**
 * Inbox (source_events) write-first idempotency + manual Idempotency-Key.
 *
 * Slim spec: Inbox 先寫後處理 — replay while processing -> 202, replay
 * after completion -> 200 (stored result), same event_id with a different
 * payload -> 409 idempotency_conflict + quarantine/audit, never overwrite
 * the original event. Unverifiable input parks in needs_mapping (待對帳
 * queue) instead of guessing.
 *
 * Payloads are stored encrypted (payload_enc) with a canonical-JSON
 * payload_hash for conflict detection; plaintext PII never lands in
 * source_events/audit.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Inbox {

	private ReviewCue_Repository $repo;
	private ReviewCue_Crypto $crypto;
	private ReviewCue_Audit $audit;

	public function __construct( ReviewCue_Repository $repo, ReviewCue_Crypto $crypto, ?ReviewCue_Audit $audit = null ) {
		$this->repo   = $repo;
		$this->crypto = $crypto;
		$this->audit  = $audit ?? new ReviewCue_Audit( $repo );
	}

	/** Canonical JSON (recursive key sort) so hash is order-insensitive. */
	public static function canonical_json( $value ): string {
		if ( is_array( $value ) ) {
			$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
			if ( ! $is_list ) {
				ksort( $value );
			}
			foreach ( $value as $k => $v ) {
				$value[ $k ] = json_decode( self::canonical_json( $v ), true );
			}
			return (string) json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		return (string) json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	public static function payload_hash( array $payload ): string {
		return hash( 'sha256', self::canonical_json( $payload ) );
	}

	/**
	 * Write-first claim of an event.
	 *
	 * @param array<string,mixed> $payload
	 * @return array{action:string,http_status:int,event:?array,response:?array,reason:string}
	 *   action: process (new, caller processes then complete()/park())
	 *           replay_processing (202) | replay_done (200, response set)
	 *           conflict (409) | needs_mapping replay (202)
	 */
	public function claim( string $source_system, string $event_id, string $event_type, array $payload ): array {
		$hash     = self::payload_hash( $payload );
		$existing = $this->repo->find_source_event( $source_system, $event_id );
		if ( null !== $existing ) {
			return $this->replay_result( $existing, $hash, $source_system, $event_id );
		}

		$tenant_id = $this->repo->tenant()->tenant_id();
		$id        = $this->repo->insert_source_event( [
			'source_system' => $source_system,
			'event_id'      => $event_id,
			'event_type'    => $event_type,
			'payload_hash'  => $hash,
			'payload_enc'   => $this->crypto->encrypt( self::canonical_json( $payload ), 'tenant:' . $tenant_id . ':source_event' ),
			'status'        => 'processing',
		] );
		if ( null === $id ) {
			if ( $this->repo->was_duplicate() ) {
				// Concurrent writer won; treat as replay of the winner.
				$winner = $this->repo->find_source_event( $source_system, $event_id );
				if ( null !== $winner ) {
					return $this->replay_result( $winner, $hash, $source_system, $event_id );
				}
			}
			throw new RuntimeException( 'source_event insert failed' );
		}
		return [
			'action'      => 'process',
			'http_status' => 200,
			'event'       => $this->repo->find_source_event( $source_system, $event_id ),
			'response'    => null,
			'reason'      => '',
		];
	}

	/** @param array<string,mixed> $existing */
	private function replay_result( array $existing, string $hash, string $source_system, string $event_id ): array {
		if ( ! hash_equals( (string) $existing['payload_hash'], $hash ) ) {
			// Quarantine: original event untouched, conflict audited for 待對帳.
			$this->audit->record( 'inbox.idempotency_conflict', 'source_event', (string) $existing['id'], null, null, [
				'source_system' => $source_system,
				'event_id'      => $event_id,
				'quarantine'    => true,
			] );
			return [
				'action'      => 'conflict',
				'http_status' => 409,
				'event'       => $existing,
				'response'    => [ 'error' => 'idempotency_conflict', 'event_id' => $event_id ],
				'reason'      => 'idempotency_conflict',
			];
		}
		$status = (string) $existing['status'];
		if ( 'processed' === $status ) {
			$snapshot = isset( $existing['response_snapshot'] ) && '' !== (string) $existing['response_snapshot']
				? json_decode( (string) $existing['response_snapshot'], true )
				: null;
			return [
				'action'      => 'replay_done',
				'http_status' => 200,
				'event'       => $existing,
				'response'    => is_array( $snapshot ) ? $snapshot : [ 'ok' => true, 'duplicate' => true ],
				'reason'      => 'duplicate',
			];
		}
		// processing / received / needs_mapping / failed-but-claimed: 202.
		return [
			'action'      => 'needs_mapping' === $status ? 'replay_needs_mapping' : 'replay_processing',
			'http_status' => 202,
			'event'       => $existing,
			'response'    => [ 'ok' => true, 'status' => $status, 'duplicate' => true ],
			'reason'      => $status,
		];
	}

	/**
	 * Mark a claimed event processed and store the response snapshot for
	 * 200 replays. $from is the status claim() left it in ('processing').
	 *
	 * @param array<string,mixed> $response
	 */
	public function complete( int $event_row_id, array $response, ?int $invite_id = null, string $from = 'processing' ): bool {
		return $this->repo->update_source_event_result( $event_row_id, $from, 'processed', '', $response, $invite_id );
	}

	/** Park in needs_mapping queue (待對帳) — never guess. */
	public function park_needs_mapping( int $event_row_id, string $reason, string $from = 'processing' ): bool {
		$ok = $this->repo->update_source_event_result( $event_row_id, $from, 'needs_mapping', $reason, null, null );
		if ( $ok ) {
			$this->audit->record( 'inbox.needs_mapping', 'source_event', (string) $event_row_id, null, null, [ 'reason' => $reason ] );
		}
		return $ok;
	}

	public function fail( int $event_row_id, string $error_code, string $from = 'processing' ): bool {
		return $this->repo->update_source_event_result( $event_row_id, $from, 'failed', $error_code, null, null );
	}

	// ------------------------------------------------------------------
	// Manual invite Idempotency-Key (manual_idempotency table)
	// ------------------------------------------------------------------

	/**
	 * @param array<string,mixed> $request Normalised manual-invite request.
	 * @return array{action:string,http_status:int,response:?array,reason:string}
	 *   action: process | replay (first result) | conflict (409)
	 */
	public function claim_manual( string $idempotency_key, array $request ): array {
		$hash     = self::payload_hash( $request );
		$existing = $this->repo->find_manual_idempotency( $idempotency_key );
		if ( null !== $existing ) {
			return $this->manual_replay( $existing, $hash, $idempotency_key );
		}
		$id = $this->repo->insert_manual_idempotency( [
			'idempotency_key' => $idempotency_key,
			'request_hash'    => $hash,
			'expires_at'      => gmdate( 'Y-m-d H:i:s', time() + 7 * 86400 ),
		] );
		if ( null === $id ) {
			if ( $this->repo->was_duplicate() ) {
				$winner = $this->repo->find_manual_idempotency( $idempotency_key );
				if ( null !== $winner ) {
					return $this->manual_replay( $winner, $hash, $idempotency_key );
				}
			}
			throw new RuntimeException( 'manual_idempotency insert failed' );
		}
		return [ 'action' => 'process', 'http_status' => 200, 'response' => null, 'reason' => '' ];
	}

	/** @param array<string,mixed> $existing */
	private function manual_replay( array $existing, string $hash, string $key ): array {
		if ( ! hash_equals( (string) $existing['request_hash'], $hash ) ) {
			$this->audit->record( 'manual.idempotency_conflict', 'manual_idempotency', (string) $existing['id'], null, null, [
				'quarantine' => true,
			] );
			return [
				'action'      => 'conflict',
				'http_status' => 409,
				'response'    => [ 'error' => 'idempotency_conflict' ],
				'reason'      => 'idempotency_conflict',
			];
		}
		$snapshot = isset( $existing['response_snapshot'] ) && '' !== (string) $existing['response_snapshot']
			? json_decode( (string) $existing['response_snapshot'], true )
			: null;
		if ( is_array( $snapshot ) ) {
			return [ 'action' => 'replay', 'http_status' => 200, 'response' => $snapshot, 'reason' => 'duplicate' ];
		}
		// Claimed but first request still in flight.
		return [ 'action' => 'replay_processing', 'http_status' => 202, 'response' => [ 'ok' => true, 'status' => 'processing', 'duplicate' => true ], 'reason' => 'processing' ];
	}

	/** @param array<string,mixed> $response */
	public function complete_manual( string $idempotency_key, array $response, ?int $invite_id = null ): bool {
		return $this->repo->update_manual_idempotency_result( $idempotency_key, $response, $invite_id );
	}
}
