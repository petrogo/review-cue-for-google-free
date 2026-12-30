<?php
/**
 * Free-edition feature set (wp.org build).
 *
 * This tree ships the Free feature set only: invite core, Email,
 * landing page, public QR and the basic review wall. Paid features
 * (LINE delivery, AI, Google review sync, advanced wall, HQ report,
 * SaaS tenant switching, Beauty-OPS integration) are not present in
 * this codebase at all, so no constant, filter or setting can enable
 * them. The plan is fixed to 'free'; REVIEWCUE_PLAN / config values
 * are ignored by design.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Entitlement {

	public const PLANS = [ 'free' ];

	/** Features that exist in this Free codebase. */
	private const FEATURES = [
		'invite',
		'email',
		'landing',
		'public_qr',
		'wall_basic',
		'quiet_hours',
	];

	public function __construct( string $plan = 'free' ) {
		// Fixed: this build is Free regardless of any supplied value.
	}

	public static function resolve( ?ReviewCue_Config $config = null ): self {
		return new self( 'free' );
	}

	public function plan(): string {
		return 'free';
	}

	public function allows( string $feature ): bool {
		return in_array( $feature, self::FEATURES, true );
	}

	/**
	 * Gate a requested delivery channel. Email is the only delivery
	 * channel in this build; any other requested channel downgrades
	 * to email when an address is available, otherwise nothing sends.
	 */
	public function gate_channel( string $channel, bool $has_email ): string {
		$channel = strtolower( trim( $channel ) ) ?: 'auto';
		if ( 'email' === $channel || 'auto' === $channel ) {
			return $channel;
		}
		return $has_email ? 'email' : '';
	}
}
