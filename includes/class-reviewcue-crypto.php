<?php
/**
 * PII crypto: AES-256-GCM encryption + HMAC identity hash with key versions.
 * PII scope (Yun 2026-12-26): email / phone / uid / contact_name.
 *
 * - Encryption: `enc:v2:{key_version}:` . base64(iv|tag|ciphertext), AAD
 *   binds ciphertext to tenant+field so rows cannot be swapped across
 *   tenants. Legacy `enc:v1:` (1.2.3 secret format) stays decryptable.
 * - Identity hash: HMAC-SHA256 over "{type}:{normalised value}" so email /
 *   phone / uid can be exact-searched and cooldown/optout-matched without
 *   plaintext. hash_key_version is stored beside the hash; during rotation
 *   hashes_for() returns every retained version for dual compare, and old
 *   versions are kept until optout/cooldown rows are recomputed (P0 定案).
 * - Key material: REVIEWCUE_ENCRYPTION_KEY / REVIEWCUE_HASH_KEY constants
 *   (wp-config) win; otherwise derived from wp_salt('auth') with domain
 *   separation. Previous versions via REVIEWCUE_HASH_KEYS_OLD /
 *   REVIEWCUE_ENCRYPTION_KEYS_OLD (version => material arrays) or the
 *   reviewcue_crypto_keys filter. Keys are never stored in the DB.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Crypto {

	/** @var array<int,string> version => raw key material */
	private array $encryption_keys;
	/** @var array<int,string> version => raw key material */
	private array $hash_keys;
	private int $current_encryption_version;
	private int $current_hash_version;
	private ?string $legacy_material;

	/**
	 * @param array<int,string> $encryption_keys
	 * @param array<int,string> $hash_keys
	 */
	public function __construct(
		array $encryption_keys,
		array $hash_keys,
		int $current_encryption_version = 1,
		int $current_hash_version = 1,
		?string $legacy_material = null
	) {
		if ( [] === $encryption_keys || [] === $hash_keys ) {
			throw new InvalidArgumentException( 'crypto key material must not be empty' );
		}
		$this->encryption_keys            = $encryption_keys;
		$this->hash_keys                  = $hash_keys;
		$this->current_encryption_version = isset( $encryption_keys[ $current_encryption_version ] )
			? $current_encryption_version : (int) max( array_keys( $encryption_keys ) );
		$this->current_hash_version       = isset( $hash_keys[ $current_hash_version ] )
			? $current_hash_version : (int) max( array_keys( $hash_keys ) );
		$this->legacy_material            = $legacy_material;
	}

	public static function from_wp( ?ReviewCue_Config $config = null, int $tenant_id = 1 ): self {
		$config ??= ReviewCue_Config::from_settings();
		// Yun 2026-12-26: 金鑰平台代管 — provider chain platform > wp-config
		// constant > wp_salt fallback; raw keys never stored in DB.
		$provider = ReviewCue_Key_Providers::resolve( $config, $tenant_id );
		return new self(
			$provider->encryption_keys(),
			$provider->hash_keys(),
			$provider->current_encryption_version(),
			$provider->current_hash_version(),
			ReviewCue_Key_Providers::salt()
		);
	}

	public function current_hash_version(): int {
		return $this->current_hash_version;
	}

	public function current_encryption_version(): int {
		return $this->current_encryption_version;
	}

	private function derive( string $material, string $purpose ): string {
		return hash( 'sha256', 'reviewcue:' . $purpose . ':' . $material, true );
	}

	/** Encrypt with current key version. Empty string stays empty. */
	public function encrypt( string $plain, string $aad = '' ): string {
		if ( '' === $plain ) {
			return '';
		}
		if ( str_starts_with( $plain, 'enc:v2:' ) || str_starts_with( $plain, 'enc:v1:' ) ) {
			return $plain; // Already encrypted; never double-encrypt.
		}
		$key = $this->derive( $this->encryption_keys[ $this->current_encryption_version ], 'enc' );
		$iv  = random_bytes( 12 );
		$tag = '';
		$enc = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad );
		if ( false === $enc ) {
			throw new RuntimeException( 'encryption failed' );
		}
		return 'enc:v2:' . $this->current_encryption_version . ':' . base64_encode( $iv . $tag . $enc ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding encrypted bytes for storage.
	}

	/** Decrypt v2 (any retained version) and legacy v1. Failure returns ''. */
	public function decrypt( string $stored, string $aad = '' ): string {
		if ( '' === $stored ) {
			return '';
		}
		if ( str_starts_with( $stored, 'enc:v2:' ) ) {
			$parts = explode( ':', $stored, 4 );
			if ( 4 !== count( $parts ) ) {
				return '';
			}
			$version = (int) $parts[2];
			if ( ! isset( $this->encryption_keys[ $version ] ) ) {
				return '';
			}
			$raw = base64_decode( $parts[3], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding encrypted bytes from storage.
			if ( false === $raw || strlen( $raw ) < 29 ) {
				return '';
			}
			$key = $this->derive( $this->encryption_keys[ $version ], 'enc' );
			$dec = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ), $aad );
			return false === $dec ? '' : $dec;
		}
		if ( str_starts_with( $stored, 'enc:v1:' ) ) {
			// 1.2.3 format: key = sha256(wp_salt), no AAD, no version.
			if ( null === $this->legacy_material ) {
				return '';
			}
			$raw = base64_decode( substr( $stored, 7 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding encrypted bytes from storage.
			if ( false === $raw || strlen( $raw ) < 29 ) {
				return '';
			}
			$key = hash( 'sha256', $this->legacy_material, true );
			$dec = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
			return false === $dec ? '' : $dec;
		}
		return $stored; // Plaintext (pre-migration dual-read).
	}

	public static function normalise( string $type, string $value ): string {
		$value = trim( $value );
		switch ( $type ) {
			case 'email':
				return strtolower( $value );
			case 'phone':
				$digits = preg_replace( '/[^0-9+]/', '', $value ) ?? '';
				return str_starts_with( $digits, '+' ) ? '+' . preg_replace( '/[^0-9]/', '', substr( $digits, 1 ) ) : preg_replace( '/[^0-9]/', '', $digits );
			case 'name':
				// contact_name exact search: case/space-insensitive.
				return strtolower( preg_replace( '/\s+/u', ' ', $value ) ?? $value );
			default: // uid and others: exact string (namespaced uid must match across systems).
				return $value;
		}
	}

	/** HMAC hash under a specific key version. Empty value => ''. */
	public function hash_with_version( string $type, string $value, int $version ): string {
		$normalised = self::normalise( $type, $value );
		if ( '' === $normalised || ! isset( $this->hash_keys[ $version ] ) ) {
			return '';
		}
		$key = $this->derive( $this->hash_keys[ $version ], 'hash' );
		return hash_hmac( 'sha256', $type . ':' . $normalised, $key );
	}

	/** @return array{hash:string,version:int} Current-version hash for storage. */
	public function hash_identity( string $type, string $value ): array {
		return [
			'hash'    => $this->hash_with_version( $type, $value, $this->current_hash_version ),
			'version' => $this->current_hash_version,
		];
	}

	/**
	 * Dual compare set: hash under every retained key version.
	 * Use for optout/cooldown/exact-search lookups during rotation.
	 *
	 * @return array<int,string> version => hash (non-empty only)
	 */
	public function hashes_for( string $type, string $value ): array {
		$out = [];
		foreach ( array_keys( $this->hash_keys ) as $version ) {
			$hash = $this->hash_with_version( $type, $value, (int) $version );
			if ( '' !== $hash ) {
				$out[ (int) $version ] = $hash;
			}
		}
		return $out;
	}

	/** Verify a stored hash (with its stored version) against a value. */
	public function matches( string $stored_hash, int $stored_version, string $type, string $value ): bool {
		if ( '' === $stored_hash ) {
			return false;
		}
		$candidate = $this->hash_with_version( $type, $value, $stored_version );
		return '' !== $candidate && hash_equals( $stored_hash, $candidate );
	}
}
