<?php
/**
 * Append-only audit log. Never store plaintext PII in audit payloads —
 * pass hashes / ids / state names only.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Audit {

	private ReviewCue_Repository $repo;

	public function __construct( ReviewCue_Repository $repo ) {
		$this->repo = $repo;
	}

	/**
	 * @param array<string,mixed>|null $before
	 * @param array<string,mixed>|null $after
	 * @param array<string,mixed>      $context
	 */
	public function record( string $action, string $entity_type, string $entity_id, ?array $before = null, ?array $after = null, array $context = [] ): ?int {
		$encode = static fn( ?array $v ): ?string => null === $v ? null : (string) json_encode( $v, JSON_UNESCAPED_UNICODE );
		return $this->repo->insert_audit_log( [
			'actor'        => $this->repo->tenant()->actor(),
			'action'       => $action,
			'entity_type'  => $entity_type,
			'entity_id'    => $entity_id,
			'before_state' => $encode( $before ),
			'after_state'  => $encode( $after ),
			'context'      => $encode( $context ),
		] );
	}
}
