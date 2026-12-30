<?php
/**
 * Tenant Context: the single source of tenant identity for data access.
 *
 * 1.3.0 is single-store/single-site (tenant model retained for SaaS later),
 * but every repository query is forced through a context so cross-tenant
 * leakage is structurally impossible rather than a per-query discipline.
 * Tenant identity must come from server-side resolution (site, API key,
 * tenant_mappings) — never trusted from caller-supplied input (Stage 2
 * wires the resolvers; Stage 1 provides the container).
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Tenant_Context {

	private int $tenant_id;
	private string $source; // site|api_key|tenant_mapping|system|test
	private string $actor;  // user id / system label for audit.

	public function __construct( int $tenant_id, string $source = 'site', string $actor = 'system' ) {
		if ( $tenant_id < 1 ) {
			throw new InvalidArgumentException( 'tenant_id must be >= 1' );
		}
		$this->tenant_id = $tenant_id;
		$this->source    = $source;
		$this->actor     = $actor;
	}

	/** Default single-store context (Free/Pro 單店單站 = tenant 1). */
	public static function single_store( string $actor = 'system' ): self {
		$tenant_id = 1;
		if ( function_exists( 'apply_filters' ) ) {
			$tenant_id = max( 1, (int) apply_filters( 'reviewcue_default_tenant_id', 1 ) );
		}
		return new self( $tenant_id, 'site', $actor );
	}

	public function tenant_id(): int {
		return $this->tenant_id;
	}

	public function source(): string {
		return $this->source;
	}

	public function actor(): string {
		return $this->actor;
	}

	/** Guard: a row fetched by id must belong to this tenant. */
	public function owns( ?array $row ): bool {
		return null !== $row && isset( $row['tenant_id'] ) && (int) $row['tenant_id'] === $this->tenant_id;
	}
}

/**
 * Tenant resolution from server-side credentials only.
 *
 * tenant_id in a caller payload is NEVER trusted (Stage 2): the tenant is
 * derived from the API key / webhook secret identity, optionally via
 * tenant_mappings (provider='api_key'|'webhook', external id = key hash
 * prefix), falling back to the single-store tenant. A payload tenant_id
 * that disagrees is a spoof attempt: ignored + audited by the caller.
 */
final class ReviewCue_Tenant_Resolver {

	/**
	 * @param object|null $repo Repository for tenant_mappings lookup
	 *                          (its own tenant scope is irrelevant there).
	 */
	public static function from_credential( string $provider, string $credential_hash, $repo = null, string $actor = 'api' ): ReviewCue_Tenant_Context {
		if ( null !== $repo && method_exists( $repo, 'find_tenant_mapping' ) && '' !== $credential_hash ) {
			$environment = defined( 'REVIEWCUE_ENVIRONMENT' ) ? (string) REVIEWCUE_ENVIRONMENT : 'production';
			$mapping     = $repo->find_tenant_mapping( $provider, $environment, substr( $credential_hash, 0, 32 ) );
			if ( is_array( $mapping ) && (int) ( $mapping['tenant_id'] ?? 0 ) >= 1
				&& 'active' === (string) ( $mapping['status'] ?? 'active' ) ) {
				return new ReviewCue_Tenant_Context( (int) $mapping['tenant_id'], 'tenant_mapping', $actor );
			}
		}
		$ctx = ReviewCue_Tenant_Context::single_store( $actor );
		return new ReviewCue_Tenant_Context( $ctx->tenant_id(), 'api_key' === $provider ? 'api_key' : 'site', $actor );
	}

	/** True when a payload tenant_id disagrees with the resolved tenant. */
	public static function is_spoof_attempt( $payload_tenant_id, ReviewCue_Tenant_Context $resolved ): bool {
		if ( null === $payload_tenant_id || '' === $payload_tenant_id ) {
			return false;
		}
		return (int) $payload_tenant_id !== $resolved->tenant_id();
	}
}
