<?php
/**
 * ES-01 schema (P0 定版): new tables + additive expansion of invites/reviews.
 *
 * Stage 1 rules:
 * - Old tables/columns are never dropped, renamed or retyped here; the
 *   invites/reviews definitions below repeat the 1.2.3 columns verbatim
 *   and only ADD 1.3.0 columns/indexes (dbDelta expansion). Removing the
 *   legacy dedupe_key unique key and plaintext PII is Stage 5 migration.
 * - canonical_service_id on invites is NULLable so legacy rows do not
 *   collide under UNIQUE(tenant_id, canonical_service_id) before backfill.
 * - All datetimes are UTC DATETIME; charset/collation from $wpdb.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Schema {

	public const SCHEMA_VERSION = '1.3.1';

	/** Logical name => table suffix (after $wpdb->prefix). */
	public const TABLES = [
		'canonical_services' => 'reviewcue_canonical_services',
		'source_mappings'    => 'reviewcue_source_mappings',
		'invites'            => 'reviewcue_invites',
		'source_events'      => 'reviewcue_source_events',
		'delivery_jobs'      => 'reviewcue_delivery_jobs',
		'delivery_attempts'  => 'reviewcue_delivery_attempts',
		'feedback'           => 'reviewcue_feedback',
		'optouts'            => 'reviewcue_optouts',
		'consent_records'    => 'reviewcue_consent_records',
		'outbox_events'      => 'reviewcue_outbox_events',
		'audit_logs'         => 'reviewcue_audit_logs',
		'tenant_mappings'    => 'reviewcue_tenant_mappings',
		'manual_idempotency' => 'reviewcue_manual_idempotency',
		'reviews'            => 'reviewcue_reviews',
	];

	public static function table_name( string $prefix, string $logical ): string {
		if ( ! isset( self::TABLES[ $logical ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal logical table name in a diagnostic exception message; never output to the browser (escaping belongs at output).
			throw new InvalidArgumentException( 'Unknown ReviewCue table: ' . $logical );
		}
		return $prefix . self::TABLES[ $logical ];
	}

	/**
	 * dbDelta statements keyed by logical table name.
	 *
	 * @return array<string,string>
	 */
	public static function statements( string $prefix, string $charset_collate ): array {
		$t = static fn( string $logical ): string => self::table_name( $prefix, $logical );
		$c = $charset_collate;

		return [
			'canonical_services' => "CREATE TABLE {$t('canonical_services')} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
canonical_service_id VARCHAR(191) NOT NULL,
service_origin VARCHAR(40) NOT NULL DEFAULT 'manual',
service_name VARCHAR(200) NOT NULL DEFAULT '',
store_id VARCHAR(120) NOT NULL DEFAULT '',
customer_ref VARCHAR(191) NOT NULL DEFAULT '',
source_validity VARCHAR(30) NOT NULL DEFAULT 'unknown',
completed_at DATETIME NULL,
created_at DATETIME NOT NULL,
updated_at DATETIME NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY tenant_canonical (tenant_id,canonical_service_id),
KEY tenant_validity (tenant_id,source_validity),
KEY tenant_completed (tenant_id,completed_at)
) {$c};",

			'source_mappings' => "CREATE TABLE {$t('source_mappings')} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
source_system VARCHAR(40) NOT NULL,
source_entity_type VARCHAR(40) NOT NULL,
source_entity_id VARCHAR(191) NOT NULL,
canonical_service_id VARCHAR(191) NOT NULL,
mapping_status VARCHAR(30) NOT NULL DEFAULT 'valid',
created_at DATETIME NOT NULL,
updated_at DATETIME NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY tenant_source_entity (tenant_id,source_system,source_entity_type,source_entity_id),
KEY tenant_canonical (tenant_id,canonical_service_id),
KEY tenant_status (tenant_id,mapping_status)
) {$c};",

			// 1.2.3 columns verbatim + 1.3.0 additive columns (seven axes,
			// version optimistic lock, encrypted PII + HMAC hashes).
			'invites' => "CREATE TABLE {$t('invites')} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
token_hash CHAR(64) NOT NULL DEFAULT '',
token_nonce VARCHAR(64) NOT NULL DEFAULT '',
dedupe_key VARCHAR(191) NULL,
source VARCHAR(40) NOT NULL DEFAULT 'manual',
tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
booking_ref VARCHAR(120) NULL,
contact_name VARCHAR(160) NOT NULL DEFAULT '',
email VARCHAR(190) NOT NULL DEFAULT '',
email_hash CHAR(64) NOT NULL DEFAULT '',
phone VARCHAR(50) NOT NULL DEFAULT '',
external_uid VARCHAR(191) NOT NULL DEFAULT '',
channel VARCHAR(20) NOT NULL DEFAULT 'auto',
sent_channel VARCHAR(20) NOT NULL DEFAULT '',
delivery_confirmed_at DATETIME NULL,
service_name VARCHAR(200) NOT NULL DEFAULT '',
status VARCHAR(30) NOT NULL DEFAULT 'created',
rating TINYINT UNSIGNED NULL,
feedback_text TEXT NULL,
feedback_contact_ok TINYINT(1) NOT NULL DEFAULT 0,
scheduled_at DATETIME NULL,
sent_at DATETIME NULL,
reminder_sent_at DATETIME NULL,
opened_at DATETIME NULL,
clicked_google_at DATETIME NULL,
feedback_at DATETIME NULL,
optout_at DATETIME NULL,
expires_at DATETIME NULL,
created_at DATETIME NOT NULL,
updated_at DATETIME NOT NULL,
invite_uuid CHAR(36) NULL,
canonical_service_id VARCHAR(191) NULL,
invite_status VARCHAR(30) NOT NULL DEFAULT 'created',
delivery_status VARCHAR(30) NOT NULL DEFAULT 'none',
reminder_status VARCHAR(30) NOT NULL DEFAULT 'none',
feedback_status VARCHAR(30) NOT NULL DEFAULT 'none',
consent_status VARCHAR(30) NOT NULL DEFAULT 'unknown',
source_validity VARCHAR(30) NOT NULL DEFAULT 'unknown',
engagement_status VARCHAR(30) NOT NULL DEFAULT 'none',
version BIGINT UNSIGNED NOT NULL DEFAULT 1,
consent_snapshot TEXT NULL,
email_enc TEXT NULL,
phone_enc TEXT NULL,
phone_hash CHAR(64) NOT NULL DEFAULT '',
uid_enc TEXT NULL,
uid_hash CHAR(64) NOT NULL DEFAULT '',
contact_name_enc TEXT NULL,
contact_name_hash CHAR(64) NOT NULL DEFAULT '',
hash_key_version INT UNSIGNED NOT NULL DEFAULT 1,
clicked_at DATETIME NULL,
PRIMARY KEY  (id),
UNIQUE KEY token_hash (token_hash),
UNIQUE KEY dedupe_key (dedupe_key),
UNIQUE KEY invite_uuid (invite_uuid),
UNIQUE KEY tenant_canonical (tenant_id,canonical_service_id),
KEY email_hash_created (email_hash,created_at),
KEY status_scheduled (status,scheduled_at),
KEY feedback_at (feedback_at),
KEY tenant_invite_status (tenant_id,invite_status,scheduled_at),
KEY tenant_phone_hash (tenant_id,phone_hash),
KEY tenant_uid_hash (tenant_id,uid_hash),
KEY tenant_name_hash (tenant_id,contact_name_hash),
KEY tenant_booking_ref (tenant_id,booking_ref),
KEY tenant_created (tenant_id,created_at)
) {$c};",

			'source_events' => "CREATE TABLE {$t('source_events')} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
source_system VARCHAR(40) NOT NULL,
event_id VARCHAR(191) NOT NULL,
event_type VARCHAR(80) NOT NULL DEFAULT '',
payload_hash CHAR(64) NOT NULL DEFAULT '',
payload_enc TEXT NULL,
status VARCHAR(30) NOT NULL DEFAULT 'received',
error_code VARCHAR(80) NOT NULL DEFAULT '',
invite_id BIGINT UNSIGNED NULL,
response_snapshot TEXT NULL,
received_at DATETIME NOT NULL,
processed_at DATETIME NULL,
created_at DATETIME NOT NULL,
updated_at DATETIME NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY tenant_source_event (tenant_id,source_system,event_id),
KEY tenant_status (tenant_id,status,received_at)
) {$c};",

			'delivery_jobs' => "CREATE TABLE {$t('delivery_jobs')} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
invite_id BIGINT UNSIGNED NOT NULL,
job_type VARCHAR(40) NOT NULL DEFAULT 'initial',
channel VARCHAR(20) NOT NULL DEFAULT 'auto',
status VARCHAR(30) NOT NULL DEFAULT 'queued',
run_at DATETIME NOT NULL,
version BIGINT UNSIGNED NOT NULL DEFAULT 1,
attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
locked_by VARCHAR(80) NOT NULL DEFAULT '',
locked_until DATETIME NULL,
last_error VARCHAR(191) NOT NULL DEFAULT '',
created_at DATETIME NOT NULL,
updated_at DATETIME NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY tenant_invite_job_channel (tenant_id,invite_id,job_type,channel),
KEY tenant_status_run (tenant_id,status,run_at),
KEY invite_id (invite_id)
) {$c};",

			'delivery_attempts' => "CREATE TABLE {$t('delivery_attempts')} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
job_id BIGINT UNSIGNED NOT NULL,
invite_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
attempt_no INT UNSIGNED NOT NULL DEFAULT 1,
provider VARCHAR(40) NOT NULL DEFAULT '',
channel VARCHAR(20) NOT NULL DEFAULT 'auto',
state VARCHAR(30) NOT NULL DEFAULT 'queued',
request_id VARCHAR(191) NOT NULL DEFAULT '',
provider_message_id VARCHAR(191) NOT NULL DEFAULT '',
send_lock_at DATETIME NULL,
error_code VARCHAR(80) NOT NULL DEFAULT '',
evidence TEXT NULL,
created_at DATETIME NOT NULL,
updated_at DATETIME NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY job_attempt (job_id,attempt_no),
KEY tenant_state (tenant_id,state,created_at),
KEY tenant_provider_msg (tenant_id,provider_message_id),
KEY tenant_request (tenant_id,request_id),
KEY invite_id (invite_id)
) {$c};",

			'feedback' => "CREATE TABLE {$t('feedback')} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
invite_id BIGINT UNSIGNED NULL,
canonical_service_id VARCHAR(191) NULL,
case_no VARCHAR(40) NOT NULL DEFAULT '',
rating TINYINT UNSIGNED NULL,
feedback_text TEXT NULL,
contact_ok TINYINT(1) NOT NULL DEFAULT 0,
is_public TINYINT(1) NOT NULL DEFAULT 0,
created_at DATETIME NOT NULL,
updated_at DATETIME NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY tenant_invite (tenant_id,invite_id),
KEY tenant_created (tenant_id,created_at),
KEY tenant_rating (tenant_id,rating),
KEY tenant_canonical (tenant_id,canonical_service_id)
) {$c};",

			'optouts' => "CREATE TABLE {$t('optouts')} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
identity_type VARCHAR(20) NOT NULL DEFAULT 'email',
identity_hash CHAR(64) NOT NULL,
hash_key_version INT UNSIGNED NOT NULL DEFAULT 1,
scope VARCHAR(20) NOT NULL DEFAULT 'global',
source VARCHAR(40) NOT NULL DEFAULT '',
created_at DATETIME NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY tenant_identity_scope (tenant_id,identity_hash,scope),
KEY tenant_identity (tenant_id,identity_hash)
) {$c};",

			'consent_records' => "CREATE TABLE {$t('consent_records')} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
identity_type VARCHAR(20) NOT NULL DEFAULT 'email',
identity_hash CHAR(64) NOT NULL DEFAULT '',
hash_key_version INT UNSIGNED NOT NULL DEFAULT 1,
consent_status VARCHAR(30) NOT NULL DEFAULT 'unknown',
scope VARCHAR(20) NOT NULL DEFAULT 'global',
source VARCHAR(40) NOT NULL DEFAULT '',
evidence TEXT NULL,
created_at DATETIME NOT NULL,
PRIMARY KEY  (id),
KEY tenant_identity (tenant_id,identity_hash,created_at)
) {$c};",

			'outbox_events' => "CREATE TABLE {$t('outbox_events')} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
event_type VARCHAR(80) NOT NULL,
aggregate_type VARCHAR(40) NOT NULL DEFAULT '',
aggregate_id VARCHAR(191) NOT NULL DEFAULT '',
payload TEXT NULL,
status VARCHAR(30) NOT NULL DEFAULT 'pending',
attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
created_at DATETIME NOT NULL,
published_at DATETIME NULL,
PRIMARY KEY  (id),
KEY tenant_status_created (tenant_id,status,created_at),
KEY tenant_aggregate (tenant_id,aggregate_type,aggregate_id)
) {$c};",

			'audit_logs' => "CREATE TABLE {$t('audit_logs')} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
actor VARCHAR(120) NOT NULL DEFAULT 'system',
action VARCHAR(80) NOT NULL,
entity_type VARCHAR(40) NOT NULL DEFAULT '',
entity_id VARCHAR(191) NOT NULL DEFAULT '',
before_state TEXT NULL,
after_state TEXT NULL,
context TEXT NULL,
created_at DATETIME NOT NULL,
PRIMARY KEY  (id),
KEY tenant_entity (tenant_id,entity_type,entity_id,created_at),
KEY tenant_action (tenant_id,action,created_at)
) {$c};",

			'tenant_mappings' => "CREATE TABLE {$t('tenant_mappings')} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
provider VARCHAR(40) NOT NULL,
environment VARCHAR(40) NOT NULL DEFAULT 'production',
external_tenant_id VARCHAR(191) NOT NULL,
tenant_id BIGINT UNSIGNED NOT NULL,
status VARCHAR(30) NOT NULL DEFAULT 'active',
created_at DATETIME NOT NULL,
updated_at DATETIME NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY provider_env_external (provider,environment,external_tenant_id),
KEY tenant_id (tenant_id)
) {$c};",

			'manual_idempotency' => "CREATE TABLE {$t('manual_idempotency')} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
idempotency_key VARCHAR(191) NOT NULL,
request_hash CHAR(64) NOT NULL DEFAULT '',
invite_id BIGINT UNSIGNED NULL,
response_snapshot TEXT NULL,
created_at DATETIME NOT NULL,
expires_at DATETIME NULL,
PRIMARY KEY  (id),
UNIQUE KEY tenant_key (tenant_id,idempotency_key),
KEY tenant_expires (tenant_id,expires_at)
) {$c};",

			// 1.2.3 columns verbatim + tenant expansion. Legacy
			// UNIQUE(google_review_id) stays until Stage 5 migration;
			// new UNIQUE(tenant_id,google_review_id) is added alongside.
			'reviews' => "CREATE TABLE {$t('reviews')} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
google_review_id VARCHAR(191) NOT NULL,
source VARCHAR(20) NOT NULL DEFAULT 'places',
author_name VARCHAR(160) NOT NULL DEFAULT '',
author_photo VARCHAR(500) NOT NULL DEFAULT '',
rating TINYINT UNSIGNED NOT NULL DEFAULT 0,
text TEXT NULL,
reply_text TEXT NULL,
replied_at DATETIME NULL,
published_at DATETIME NULL,
created_at DATETIME NOT NULL,
updated_at DATETIME NOT NULL,
tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
PRIMARY KEY  (id),
UNIQUE KEY google_review_id (google_review_id),
UNIQUE KEY tenant_google_review (tenant_id,google_review_id),
KEY published_at (published_at),
KEY rating (rating),
KEY tenant_published (tenant_id,published_at)
) {$c};",
		];
	}

	/** Create/expand all tables via dbDelta. Safe to re-run (idempotent). */
	public static function install(): void {
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( ! function_exists( 'dbDelta' ) ) {
			throw new RuntimeException( 'dbDelta unavailable' );
		}
		$charset = method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';
		foreach ( self::statements( (string) $wpdb->prefix, $charset ) as $sql ) {
			dbDelta( $sql );
		}
		if ( function_exists( 'update_option' ) ) {
			update_option( 'reviewcue_schema_version', self::SCHEMA_VERSION, false );
		}
	}
}
