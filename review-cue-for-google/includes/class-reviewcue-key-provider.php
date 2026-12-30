<?php
/**
 * Key provider abstraction (Yun 2026-12-26: 金鑰平台代管).
 *
 * Raw key material is NEVER stored in the DB / options. Resolution order:
 *   1. Platform-managed: `reviewcue_key_provider` filter returning a
 *      ReviewCue_Key_Provider (SaaS platform injects per-tenant keys), or
 *      REVIEWCUE_PLATFORM_ENCRYPTION_KEY / REVIEWCUE_PLATFORM_HASH_KEY
 *      constants injected by the platform bootstrap.
 *   2. Self-hosted Free/Pro: wp-config constants REVIEWCUE_ENCRYPTION_KEY /
 *      REVIEWCUE_HASH_KEY (+ *_KEYS_OLD arrays for rotation).
 *   3. Fallback: derived from wp_salt('auth') (1.2.3 compatible) so a
 *      fresh install works before keys are provisioned.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface ReviewCue_Key_Provider {
	/** @return array<int,string> version => raw material */
	public function encryption_keys(): array;
	/** @return array<int,string> version => raw material */
	public function hash_keys(): array;
	public function current_encryption_version(): int;
	public function current_hash_version(): int;
	/** platform|constant|salt — for diagnostics, never the material itself. */
	public function source(): string;
}

final class ReviewCue_Array_Key_Provider implements ReviewCue_Key_Provider {
	/** @var array<int,string> */
	private array $enc;
	/** @var array<int,string> */
	private array $hash;
	private int $enc_version;
	private int $hash_version;
	private string $source;

	/**
	 * @param array<int,string> $enc
	 * @param array<int,string> $hash
	 */
	public function __construct( array $enc, array $hash, int $enc_version, int $hash_version, string $source ) {
		$this->enc          = $enc;
		$this->hash         = $hash;
		$this->enc_version  = isset( $enc[ $enc_version ] ) ? $enc_version : (int) max( array_keys( $enc ) );
		$this->hash_version = isset( $hash[ $hash_version ] ) ? $hash_version : (int) max( array_keys( $hash ) );
		$this->source       = $source;
	}

	public function encryption_keys(): array {
		return $this->enc;
	}
	public function hash_keys(): array {
		return $this->hash;
	}
	public function current_encryption_version(): int {
		return $this->enc_version;
	}
	public function current_hash_version(): int {
		return $this->hash_version;
	}
	public function source(): string {
		return $this->source;
	}
}

final class ReviewCue_Key_Providers {

	/**
	 * Resolve the active provider. $tenant_id lets the platform return
	 * per-tenant keys via the filter.
	 */
	public static function resolve( ?ReviewCue_Config $config = null, int $tenant_id = 1 ): ReviewCue_Key_Provider {
		$config ??= new ReviewCue_Config();
		$enc_version  = max( 1, $config->int( 'encryption_key_version', 1 ) );
		$hash_version = max( 1, $config->int( 'hash_key_version', 1 ) );

		// 1a. Platform-managed provider object injected by SaaS bootstrap.
		if ( function_exists( 'apply_filters' ) ) {
			$injected = apply_filters( 'reviewcue_key_provider', null, $tenant_id );
			if ( $injected instanceof ReviewCue_Key_Provider ) {
				return $injected;
			}
			// 1b. Platform may also return plain key arrays via filter.
			$arrays = apply_filters( 'reviewcue_platform_keys', null, $tenant_id );
			if ( is_array( $arrays ) && ! empty( $arrays['encryption'] ) && ! empty( $arrays['hash'] ) ) {
				return new ReviewCue_Array_Key_Provider(
					self::int_keys( (array) $arrays['encryption'] ),
					self::int_keys( (array) $arrays['hash'] ),
					(int) ( $arrays['encryption_version'] ?? $enc_version ),
					(int) ( $arrays['hash_version'] ?? $hash_version ),
					'platform'
				);
			}
		}

		// 1c. Platform constants (injected outside the DB).
		if ( defined( 'REVIEWCUE_PLATFORM_ENCRYPTION_KEY' ) || defined( 'REVIEWCUE_PLATFORM_HASH_KEY' ) ) {
			$enc  = [ $enc_version => defined( 'REVIEWCUE_PLATFORM_ENCRYPTION_KEY' ) ? (string) REVIEWCUE_PLATFORM_ENCRYPTION_KEY : '' ];
			$hash = [ $hash_version => defined( 'REVIEWCUE_PLATFORM_HASH_KEY' ) ? (string) REVIEWCUE_PLATFORM_HASH_KEY : '' ];
			self::merge_old( $enc, 'REVIEWCUE_PLATFORM_ENCRYPTION_KEYS_OLD' );
			self::merge_old( $hash, 'REVIEWCUE_PLATFORM_HASH_KEYS_OLD' );
			$enc  = array_filter( $enc, static fn( $v ) => '' !== $v );
			$hash = array_filter( $hash, static fn( $v ) => '' !== $v );
			if ( [] !== $enc && [] !== $hash ) {
				return new ReviewCue_Array_Key_Provider( $enc, $hash, $enc_version, $hash_version, 'platform' );
			}
		}

		// 2. Self-hosted wp-config constants.
		if ( defined( 'REVIEWCUE_ENCRYPTION_KEY' ) || defined( 'REVIEWCUE_HASH_KEY' ) ) {
			$salt = self::salt();
			$enc  = [ $enc_version => defined( 'REVIEWCUE_ENCRYPTION_KEY' ) ? (string) REVIEWCUE_ENCRYPTION_KEY : $salt ];
			$hash = [ $hash_version => defined( 'REVIEWCUE_HASH_KEY' ) ? (string) REVIEWCUE_HASH_KEY : $salt ];
			self::merge_old( $enc, 'REVIEWCUE_ENCRYPTION_KEYS_OLD' );
			self::merge_old( $hash, 'REVIEWCUE_HASH_KEYS_OLD' );
			return new ReviewCue_Array_Key_Provider( $enc, $hash, $enc_version, $hash_version, 'constant' );
		}

		// 3. Salt fallback (also keeps 1.2.3 enc:v1 secrets readable).
		$salt = self::salt();
		$enc  = [ $enc_version => $salt ];
		$hash = [ $hash_version => $salt ];
		self::merge_old( $enc, 'REVIEWCUE_ENCRYPTION_KEYS_OLD' );
		self::merge_old( $hash, 'REVIEWCUE_HASH_KEYS_OLD' );
		// Legacy extra-keys filter from Stage 1 keeps working.
		if ( function_exists( 'apply_filters' ) ) {
			$extra = apply_filters( 'reviewcue_crypto_keys', [ 'encryption' => [], 'hash' => [] ] );
			if ( is_array( $extra ) ) {
				foreach ( (array) ( $extra['encryption'] ?? [] ) as $v => $material ) {
					$enc[ (int) $v ] = (string) $material;
				}
				foreach ( (array) ( $extra['hash'] ?? [] ) as $v => $material ) {
					$hash[ (int) $v ] = (string) $material;
				}
			}
		}
		return new ReviewCue_Array_Key_Provider( $enc, $hash, $enc_version, $hash_version, 'salt' );
	}

	public static function salt(): string {
		return function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : 'reviewcue-dev-salt';
	}

	/** @param array<int|string,string> $in @return array<int,string> */
	private static function int_keys( array $in ): array {
		$out = [];
		foreach ( $in as $v => $material ) {
			$out[ (int) $v ] = (string) $material;
		}
		return $out;
	}

	/** @param array<int,string> $keys */
	private static function merge_old( array &$keys, string $constant ): void {
		if ( defined( $constant ) && is_array( constant( $constant ) ) ) {
			foreach ( constant( $constant ) as $v => $material ) {
				$keys[ (int) $v ] = (string) $material;
			}
		}
	}
}
