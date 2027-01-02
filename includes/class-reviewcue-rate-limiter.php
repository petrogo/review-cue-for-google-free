<?php
/**
 * API rate limiting (configurable, loose defaults — 儘量寬鬆).
 *
 * Fixed one-minute windows keyed by a hashed bucket (API key hash / source
 * / IP). Storage: WP transients in production; an injectable array store
 * for tests. Limit <= 0 disables that bucket.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Rate_Limiter {

	private ReviewCue_Config $config;
	/** @var array<string,array{count:int,window:int}>|null */
	private ?array $memory;
	/** @var callable():int */
	private $clock;

	/**
	 * @param array<string,array{count:int,window:int}>|null $memory Pass an
	 *        array (by reference semantics via object holder in tests use
	 *        a static) — null uses WP transients.
	 */
	public function __construct( ?ReviewCue_Config $config = null, ?array &$memory = null, ?callable $clock = null ) {
		$this->config = $config ?? new ReviewCue_Config();
		$this->memory = &$memory;
		$this->clock  = $clock ?? static fn(): int => time();
	}

	/**
	 * Consume one unit from $bucket under config key $config_key
	 * (requests/minute). Returns true when allowed.
	 */
	public function allow( string $bucket, string $config_key ): bool {
		$limit = $this->config->int( $config_key, 0 );
		if ( $limit <= 0 ) {
			return true;
		}
		$now    = (int) call_user_func( $this->clock );
		$window = intdiv( $now, 60 );
		$key    = 'reviewcue_rl_' . hash( 'sha256', $bucket . '|' . $config_key . '|' . $window );

		if ( null !== $this->memory ) {
			$entry = $this->memory[ $key ] ?? [ 'count' => 0, 'window' => $window ];
			if ( $entry['count'] >= $limit ) {
				return false;
			}
			$entry['count']++;
			$this->memory[ $key ] = $entry;
			return true;
		}

		if ( function_exists( 'get_transient' ) && function_exists( 'set_transient' ) ) {
			$count = (int) get_transient( $key );
			if ( $count >= $limit ) {
				return false;
			}
			set_transient( $key, $count + 1, 70 );
			return true;
		}
		return true; // No storage available: fail open (寬鬆), never block invites.
	}
}
