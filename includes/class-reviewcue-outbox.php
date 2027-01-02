<?php
/**
 * Transactional outbox: events are written in the same DB transaction as
 * the state change; a later-stage publisher delivers them (webhooks etc.)
 * and marks published_at. Stage 1 provides enqueue only.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Outbox {

	private ReviewCue_Repository $repo;

	public function __construct( ReviewCue_Repository $repo ) {
		$this->repo = $repo;
	}

	/** @param array<string,mixed> $payload No plaintext PII. */
	public function enqueue( string $event_type, string $aggregate_type, string $aggregate_id, array $payload = [] ): ?int {
		return $this->repo->insert_outbox_event( [
			'event_type'     => $event_type,
			'aggregate_type' => $aggregate_type,
			'aggregate_id'   => $aggregate_id,
			'payload'        => (string) json_encode( $payload, JSON_UNESCAPED_UNICODE ),
			'status'         => 'pending',
		] );
	}
}
