<?php
/**
 * Loose, admin-configurable parameters (Yun 2026-12-26: 儘量寬鬆).
 *
 * Every limit/threshold that later stages need lives here with a loose
 * default. Values can be overridden from the reviewcue_settings option
 * (same keys) or the `reviewcue_config` filter — never hard-code a limit
 * in business logic; read it through ReviewCue_Config::get().
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Config {

	/** @var array<string,mixed> */
	private array $values;

	/** @param array<string,mixed> $overrides Settings array (option values win over defaults). */
	public function __construct( array $overrides = [] ) {
		$this->values = array_merge( self::defaults(), $overrides );
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'reviewcue_config', $this->values );
			if ( is_array( $filtered ) ) {
				$this->values = array_merge( $this->values, $filtered );
			}
		}
	}

	public static function from_settings(): self {
		$saved = function_exists( 'get_option' ) ? get_option( 'reviewcue_settings', [] ) : [];
		return new self( is_array( $saved ) ? $saved : [] );
	}

	/** @return array<string,mixed> Loose defaults; tighten later from real usage. */
	public static function defaults(): array {
		return [
			// Invite lifecycle.
			'cooldown_days'               => 90,
			'cooldown_days_no_engagement' => 45, // 未點擊未回饋可設 45 天.
			'cooldown_use_no_engagement'  => 1, // 寬鬆預設啟用 45 天; 0 = 一律 cooldown_days.
			'tenant_enabled'              => 1, // 租戶啟用閘門 (server-side).
			'expiry_days'                 => 30, // Token 預設 30 天.
			'delay_hours'                 => 2,
			'reminder_enabled'            => 1,
			'reminder_after_days'         => 3,
			'reminder_max_count'          => 1,
			'refund_suppress_threshold'   => 'any', // any|none|amount; 預設 any.
			'refund_suppress_min_amount'  => 0,
			// Quiet hours (store timezone), loose window.
			'quiet_hours_start'           => 21,
			'quiet_hours_end'             => 9,
			'store_timezone'              => '', // '' = WP timezone.
			// Delivery / queue.
			'cron_scan_minutes'           => 5,
			'cron_batch_size'             => 20,
			'cron_max_delay_hours'        => 2, // 最大允許延後告警.
			'job_lease_minutes'           => 15,
			'job_max_attempts'            => 5,
			'email_resend_cooldown_hours' => 24, // at-most-once 冷卻窗.
			// Stage 3 delivery governance (all loose / configurable).
			'delivery_retry_delay_minutes' => 30, // failed job requeue delay (manual/auto retry).
			'attempt_inflight_minutes'    => 15, // queued+send-lock 超過視為 unknown 待查.
			'unknown_recheck_minutes'     => 30, // unknown 查詢間隔建議值.
			'backlog_alert_enabled'       => 1, // 積壓告警開關 (閾值 cron_max_delay_hours).
			'delivery_worker_id'          => '', // '' = 自動產生.
			// Rate limits (per minute), deliberately loose.
			'rate_limit_public_feedback'  => 10, // per IP.
			'rate_limit_public_landing'   => 120, // per IP.
			'rate_limit_api'              => 120, // per API key.
			'rate_limit_webhook'          => 300, // per source.
			// Stage 4 customer-facing / admin security (loose, tunable).
			'rate_limit_public_beacon'    => 120, // opened beacon per IP/min.
			'rate_limit_public_optout'    => 30, // opt-out confirm per IP/min.
			'rate_limit_public_click'     => 120, // Google click redirect per IP/min.
			'consent_text_version'        => 'optout-v1', // recorded with opt-outs.
			'manager_pii_masked'          => 1, // reviewcue_manager sees masked PII.
			'sensitive_confirm_required'  => 1, // nonce + second confirmation.
			// Crypto key versions (rotation: keep old until recomputed).
			'hash_key_version'            => 1,
			'encryption_key_version'      => 1,
			// Stage 5 migration (loose; gated steps stay manual).
			'migration_batch_size'        => 100, // invites per batch/checkpoint.
			'migration_max_batches_per_run' => 0, // 0 = run to completion; >0 = resume-able chunks.
			'migration_lock_ttl_minutes'  => 30,
			'migration_observation_days'  => 7, // dual-read observation before clearing (advisory; admin confirm decides).
			// Stage 6 admin / brand / display (manual settings, CSS
			// (default OFF = manual only; endpoint not yet implemented).
			'brand_logo_url'              => '',
			'brand_primary_color'         => '#1a73e8',
			'brand_accent_color'          => '#f5a623',
			'brand_bg_color'              => '#f6f4f1',
			'brand_text_color'            => '#26221f',
			'brand_theme'                 => '', // manual fallback for synced theme key.
			'brand_font_preference'       => '', // manual fallback for synced font.
			// secret = endpoints disabled, zero behaviour change.
			'font_size_px'                => 17, // 內文 >=17px, 可調大.
			'wall_count'                  => 6,
			'wall_layout'                 => 'grid', // grid|list|badge.
			'admin_list_limit'            => 50,
			'admin_health_scan_limit'     => 500, // checkout ratio scan bound.
			'uninstall_mode'              => 'keep', // keep|delete_data|delete_all (default keeps optouts).
			// Retention (days); 0 = keep. Loose by default.
			'retention_audit_days'        => 365,
			'retention_source_event_days' => 90,
			'retention_outbox_days'       => 90,
			'retention_batch_size'        => 500,
		];
	}

	public function get( string $key, $fallback = null ) {
		return $this->values[ $key ] ?? $fallback;
	}

	public function int( string $key, int $fallback = 0 ): int {
		return isset( $this->values[ $key ] ) ? (int) $this->values[ $key ] : $fallback;
	}

	public function bool( string $key, bool $fallback = false ): bool {
		return isset( $this->values[ $key ] ) ? ! empty( $this->values[ $key ] ) : $fallback;
	}

	/** @return array<string,mixed> */
	public function all(): array {
		return $this->values;
	}
}
