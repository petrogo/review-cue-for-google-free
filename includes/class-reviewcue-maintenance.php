<?php
/**
 * Gemini review batch (2026-12-28): retention cleanup, option
 *
 * Retention NEVER touches optouts / consent_records / tenant
 * old audit rows, batched, configurable (0 = keep forever).
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Maintenance {

	/** Tables eligible for retention: logical => [days_key, terminal_statuses|null]. */
	public static function retention_plan(): array {
		return [
			'outbox_events' => [ 'retention_outbox_days', [ 'published', 'sent', 'failed', 'dead' ] ],
			'source_events' => [ 'retention_source_event_days', [ 'processed', 'rejected', 'failed' ] ],
			'audit_logs'    => [ 'retention_audit_days', null ],
		];
	}

	/** Protected tables, documented + asserted in tests. */
	public static function protected_tables(): array {
		return [ 'optouts', 'consent_records', 'tenant_mappings', 'invites', 'feedback' ];
	}

	/**
	 * Run batched cleanup. $deleter(logical, cutoff, statuses, batch): int
	 * injectable for tests; default uses $wpdb with internal table names.
	 *
	 * @return array<string,int> Deleted counts per logical table.
	 */
	public static function run_retention( array $settings, ?callable $deleter = null, ?int $now = null ): array {
		$now   = $now ?? time();
		$batch = max( 1, min( 5000, (int) ( $settings['retention_batch_size'] ?? 500 ) ) );
		$out   = [];
		foreach ( self::retention_plan() as $logical => [ $key, $statuses ] ) {
			$days = (int) ( $settings[ $key ] ?? 0 );
			if ( $days <= 0 ) {
				$out[ $logical ] = 0;
				continue;
			}
			$cutoff = gmdate( 'Y-m-d H:i:s', $now - $days * 86400 );
			$out[ $logical ] = null !== $deleter
				? (int) $deleter( $logical, $cutoff, $statuses, $batch )
				: self::delete_batch( $logical, $cutoff, $statuses, $batch );
		}
		return $out;
	}

	private static function delete_batch( string $logical, string $cutoff, ?array $statuses, int $batch ): int {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return 0;
		}
		$table = ReviewCue_Schema::table_name( (string) $wpdb->prefix, $logical );
		if ( null === $statuses ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table name.
			$n = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s LIMIT %d", $cutoff, $batch ) );
		} else {
			$in = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Internal table + dynamic IN placeholders, spread args.
			$n = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s AND status IN ({$in}) LIMIT %d", ...array_merge( [ $cutoff ], $statuses, [ $batch ] ) ) );
		}
		return false === $n ? 0 : (int) $n;
	}

	/** Option names/prefixes that must never autoload (secrets/tenant/large). */
	public static function no_autoload_patterns(): array {
		return [
			'reviewcue_settings', 'reviewcue_db_version', 'reviewcue_schema_version',
			'reviewcue_uninstall_mode', 'reviewcue_network_activation_unsupported',
			'reviewcue_wizard_%',
			'reviewcue_migration_%', 'reviewcue_retention_%',
			'reviewcue_autoload_audit',
		];
	}

	/** Fix autoload='no' on existing rows (upgrade path). Returns rows changed. */
	public static function fix_option_autoload(): int {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return 0;
		}
		$changed = 0;
		foreach ( self::no_autoload_patterns() as $pattern ) {
			if ( str_contains( $pattern, '%' ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Options table maintenance.
				$n = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET autoload = 'no' WHERE option_name LIKE %s AND autoload <> 'no'", $pattern ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Options table maintenance.
				$n = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET autoload = 'no' WHERE option_name = %s AND autoload <> 'no'", $pattern ) );
			}
			$changed += false === $n ? 0 : (int) $n;
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'alloptions', 'options' );
		}
		return $changed;
	}

	
	public static function error_message_zh( string $code ): string {
		return self::error_messages_zh()[ $code ] ?? '串接失敗，請稍後重試或聯絡管理員。';
	}

	
	/**
	 * Migration rollback checklist state. Abort is only possible
	 * before the irreversible cutpoint (cutover / PII clearing).
	 *
	 * @param array<string,mixed> $migration_status ReviewCue_Migration::status()
	 * @return array{can_abort:bool,items:array<int,array{label:string,done:bool}>}
	 */
	public static function rollback_checklist( array $migration_status, bool $backup_verified ): array {
		$cutpoint = ! empty( $migration_status['irreversible_cutpoint_at'] )
			|| in_array( (string) ( $migration_status['phase'] ?? '' ), [ 'cutover', 'post_monitoring', 'pii_cleared' ], true );
		return [
			'can_abort' => ! $cutpoint,
			'items'     => [
				[ 'label' => '備份已建立並驗證可還原（DB + 外掛檔案）', 'done' => $backup_verified ],
				[ 'label' => '對帳（reconciliation）通過、無未處置異常', 'done' => empty( $migration_status['exception_count'] ) ],
				[ 'label' => '尚未跨越不可逆切斷點（cutover／明文 PII 清除前可中止）', 'done' => ! $cutpoint ],
				[ 'label' => '回滾方式：還原備份 DB + 換回 1.2.3 外掛檔案，舊連結 token 保留可用', 'done' => true ],
				[ 'label' => '退訂（opt-out）紀錄在回滾後仍保留，不重新寄送', 'done' => true ],
			],
		];
	}
}
