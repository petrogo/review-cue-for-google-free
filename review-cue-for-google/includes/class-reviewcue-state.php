<?php
/**
 * ES-03 state machines (P0 定版) + seven-axis invite status.
 *
 * Axes are separate columns; no single status may mix meanings again.
 * Transitions are monotonic where callbacks are involved: an old callback
 * must never overwrite a newer state (guard + rank check).
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_State {

	/** Seven axes stored on the invites row: axis => column. */
	public const INVITE_AXES = [
		'invite'          => 'invite_status',
		'delivery'        => 'delivery_status',
		'reminder'        => 'reminder_status',
		'feedback'        => 'feedback_status',
		'consent'         => 'consent_status',
		'source_validity' => 'source_validity',
		'engagement'      => 'engagement_status',
	];

	/** @var array<string,array<string,string[]>> axis => from => [to...] */
	private const TRANSITIONS = [
		// ES-03 Invite. sent is terminal (token expiry never changes sent).
		'invite' => [
			'created'         => [ 'eligible', 'suppressed', 'cancelled' ],
			'eligible'        => [ 'scheduled', 'suppressed', 'cancelled' ],
			'scheduled'       => [ 'sending', 'cancelled', 'suppressed' ],
			'sending'         => [ 'sent', 'delivery_failed' ],
			'delivery_failed' => [ 'scheduled', 'cancelled', 'suppressed' ], // 授權重試需重檢資格.
			'sent'            => [],
			'suppressed'      => [ 'cancelled' ],
			'cancelled'       => [],
		],
		// Delivery axis mirrors the latest attempt outcome.
		'delivery' => [
			'none'       => [ 'queued', 'suppressed' ],
			'queued'     => [ 'accepted', 'failed', 'unknown', 'suppressed' ],
			'accepted'   => [ 'delivered', 'failed', 'unknown' ],
			'unknown'    => [ 'delivered', 'failed' ], // 僅證據/對帳.
			'failed'     => [ 'queued' ], // 新 attempt（人工重送不建新 job/invite）.
			'delivered'  => [],
			'suppressed' => [ 'queued' ],
		],
		// Reminder independent axis; stop on open/click/feedback/optout/refund/expiry.
		'reminder' => [
			'none'      => [ 'scheduled', 'stopped' ],
			'scheduled' => [ 'sending', 'stopped' ],
			'sending'   => [ 'sent', 'stopped', 'failed' ],
			'failed'    => [ 'scheduled', 'stopped' ],
			'sent'      => [ 'stopped' ],
			'stopped'   => [],
		],
		'feedback' => [
			'none'      => [ 'submitted' ],
			'submitted' => [], // UNIQUE(tenant,invite): 不可覆寫.
		],
		'consent' => [
			'unknown'   => [ 'granted', 'opted_out' ],
			'granted'   => [ 'opted_out' ],
			'opted_out' => [ 'granted' ], // 僅明確重新同意；重新綁定≠重新同意 (guard context).
		],
		'source_validity' => [
			'unknown'       => [ 'valid', 'needs_mapping', 'invalid', 'refunded' ],
			'valid'         => [ 'needs_mapping', 'invalid', 'refunded' ],
			'needs_mapping' => [ 'valid', 'invalid', 'refunded' ],
			'invalid'       => [],
			'refunded'      => [],
		],
		'engagement' => [
			'none'     => [ 'opened', 'clicked', 'feedback' ],
			'opened'   => [ 'clicked', 'feedback' ],
			'clicked'  => [ 'feedback' ],
			'feedback' => [],
		],
		// ES-03 Job.
		'job' => [
			'queued'    => [ 'running', 'cancelled', 'suppressed' ],
			'running'   => [ 'completed', 'failed', 'dead', 'queued' ], // queued = lease release.
			'failed'    => [ 'queued', 'dead' ],
			'completed' => [],
			'dead'      => [ 'queued' ], // 人工授權復活.
			'cancelled' => [],
			'suppressed' => [],
		],
		// ES-03 Attempt. Monotonic: 舊回呼不覆蓋.
		'attempt' => [
			'queued'     => [ 'accepted', 'failed', 'unknown', 'suppressed' ],
			'accepted'   => [ 'delivered', 'failed', 'unknown' ],
			'unknown'    => [ 'delivered', 'failed' ],
			'delivered'  => [],
			'failed'     => [],
			'suppressed' => [],
		],
		// Source event inbox.
		'source_event' => [
			'received'   => [ 'processing', 'needs_mapping', 'failed' ],
			'processing' => [ 'processed', 'needs_mapping', 'failed', 'dismissed' ],
			'needs_mapping' => [ 'processing', 'failed', 'dismissed' ], // dismissed = manual reconciliation (Stage 6).
			'failed'     => [ 'processing' ],
			'processed'  => [],
			'dismissed'  => [],
		],
	];

	/** Monotonic rank for callback-driven axes (higher = later). */
	private const RANKS = [
		'attempt'  => [ 'queued' => 0, 'suppressed' => 1, 'accepted' => 1, 'unknown' => 2, 'failed' => 3, 'delivered' => 3 ],
		'delivery' => [ 'none' => 0, 'queued' => 1, 'suppressed' => 1, 'accepted' => 2, 'unknown' => 3, 'failed' => 4, 'delivered' => 4 ],
	];

	/** Reminder stop triggers (ES-03). */
	public const REMINDER_STOP_TRIGGERS = [ 'opened', 'clicked', 'feedback', 'optout', 'refund', 'expired' ];

	public static function axes(): array {
		return array_keys( self::TRANSITIONS );
	}

	/** @return string[] Legal targets from $from on $axis (empty = terminal/unknown). */
	public static function allowed( string $axis, string $from ): array {
		return self::TRANSITIONS[ $axis ][ $from ] ?? [];
	}

	public static function is_known( string $axis, string $state ): bool {
		return isset( self::TRANSITIONS[ $axis ][ $state ] );
	}

	public static function is_terminal( string $axis, string $state ): bool {
		return self::is_known( $axis, $state ) && [] === self::allowed( $axis, $state );
	}

	/**
	 * @param array<string,mixed> $context e.g. ['explicit_reconsent'=>true,
	 *                                     'authorised_retry'=>true, 'evidence'=>true]
	 */
	public static function can( string $axis, string $from, string $to, array $context = [] ): bool {
		if ( $from === $to ) {
			return true; // Idempotent re-assert (duplicate callback, same state).
		}
		if ( ! in_array( $to, self::allowed( $axis, $from ), true ) ) {
			return false;
		}
		// Contextual guards from the P0 decisions.
		if ( 'consent' === $axis && 'opted_out' === $from && 'granted' === $to ) {
			return ! empty( $context['explicit_reconsent'] );
		}
		if ( 'invite' === $axis && 'delivery_failed' === $from && 'scheduled' === $to ) {
			return ! empty( $context['authorised_retry'] ) && ! empty( $context['eligibility_rechecked'] );
		}
		if ( in_array( $axis, [ 'attempt', 'delivery' ], true ) && 'unknown' === $from ) {
			return ! empty( $context['evidence'] ) || ! empty( $context['reconciliation'] );
		}
		if ( 'job' === $axis && 'dead' === $from && 'queued' === $to ) {
			return ! empty( $context['authorised_retry'] );
		}
		// Monotonicity: never move backwards on callback axes.
		if ( isset( self::RANKS[ $axis ][ $from ], self::RANKS[ $axis ][ $to ] )
			&& self::RANKS[ $axis ][ $to ] < self::RANKS[ $axis ][ $from ] ) {
			return false;
		}
		return true;
	}

	/** @param array<string,mixed> $context */
	public static function guard( string $axis, string $from, string $to, array $context = [] ): void {
		if ( ! self::can( $axis, $from, $to, $context ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal state names in a diagnostic exception message; never output to the browser (escaping belongs at output).
			throw new DomainException( "Illegal {$axis} transition: {$from} -> {$to}" );
		}
	}
}
