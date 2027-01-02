<?php
/**
 * Plugin Name: Review Cue for Google
 * Plugin URI: https://vpore.com/reviewcue
 * Description: Invite every customer to share their experience on Google after their visit, with private feedback, low-rating alerts and click tracking. No review gating.
 * Version: 1.3.1
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Author: ReviewCue Team
 * Author URI: https://vpore.com/reviewcue
 * License: GPLv2 or later
 * Text Domain: review-cue-for-google
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'REVIEWCUE_PLAN', 'free' ); // Free tree: plan fixed, paid code removed.
define( 'REVIEWCUE_VERSION', '1.3.1' );
define( 'REVIEWCUE_DB_VERSION', '1.3.1' );
define( 'REVIEWCUE_BUILD_ID', '1.3.1+free-strip.20261230.free' );
define( 'REVIEWCUE_FILE', __FILE__);

require_once plugin_dir_path( __FILE__ ) . 'includes/helpers.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/qr.php';
// 1.3.0 data layer + Stage 2 invitation core (all entry points via InvitationService).
foreach ( [ 'config', 'tenant-context', 'key-provider', 'crypto', 'entitlement', 'rate-limiter', 'state', 'schema', 'repository', 'audit', 'outbox', 'inbox', 'invitation-service', 'delivery', 'customer', 'security', 'migration', 'admin', 'wizard', 'maintenance' ] as $reviewcue_include ) {
	require_once plugin_dir_path( __FILE__ ) . 'includes/class-reviewcue-' . $reviewcue_include . '.php';
}
unset( $reviewcue_include );
foreach ( [ 'landing', 'rest', 'admin-render', 'reviews' ] as $reviewcue_trait ) {
	require_once plugin_dir_path( __FILE__ ) . 'includes/trait-reviewcue-' . $reviewcue_trait . '.php';
}
unset( $reviewcue_trait );

final class ReviewCue_Plugin {
	use ReviewCue_Landing_Trait;
	use ReviewCue_Rest_Trait;
	use ReviewCue_Admin_Render_Trait;
	use ReviewCue_Reviews_Trait;

	private const OPTION = 'reviewcue_settings';
	private const CRON_HOOK = 'reviewcue_process_due';

	public function __construct() {
		add_action( 'init', [ $this, 'register_shortcode' ] );
		add_action( 'init', [ $this, 'register_wall' ] );
		add_action( 'init', [ $this, 'maybe_upgrade' ] );
		add_action( 'init', [ 'ReviewCue_Plugin', 'install_capabilities' ] );
		add_action( 'template_redirect', [ $this, 'handle_landing']);
		add_action( 'admin_menu', [ $this, 'admin_menu']);
		add_action( 'admin_notices', [ $this, 'admin_notices']);
		add_action( 'admin_post_reviewcue_save_settings', [ $this, 'handle_save_settings']);
		add_action( 'admin_post_reviewcue_manual_invite', [ $this, 'handle_manual_invite']);
		add_action( 'admin_post_reviewcue_generate_api_key', [ $this, 'handle_generate_api_key']);
		add_action( 'admin_post_reviewcue_regenerate_webhook_secret', [ $this, 'handle_regenerate_webhook_secret' ] );
		add_action( 'admin_post_reviewcue_manual_review', [ $this, 'handle_manual_review' ] );
		add_action( 'admin_post_reviewcue_stand', [ $this, 'handle_stand' ] );
		add_action( 'rest_api_init', [ $this, 'register_rest_routes']);
		add_action( self::CRON_HOOK, [ $this, 'process_due']);
		add_filter( 'cron_schedules', [ $this, 'cron_schedules'] );
		add_action( 'init', [ $this, 'ensure_cron_schedule'] );
		add_action( 'admin_post_reviewcue_manual_resend', [ $this, 'handle_manual_resend'] );
		add_action( 'admin_post_reviewcue_migration_run', [ $this, 'handle_migration_run' ] );
		add_action( 'admin_post_reviewcue_migration_cutover', [ $this, 'handle_migration_cutover' ] );
		add_action( 'admin_post_reviewcue_migration_clear_pii', [ $this, 'handle_migration_clear_pii' ] );
		// Stage 6 six-zone actions.
		add_action( 'admin_post_reviewcue_cancel_invite', [ $this, 'handle_cancel_invite' ] );
		add_action( 'admin_post_reviewcue_reconcile', [ $this, 'handle_reconcile' ] );
		add_action( 'admin_post_reviewcue_export_data', [ $this, 'handle_export_data' ] );
		// Quick-start wizard + SaaS admin tenant switcher.
		add_action( 'admin_post_reviewcue_wizard_google', [ $this, 'handle_wizard_google' ] );
		add_action( 'admin_post_reviewcue_wizard_test_invite', [ $this, 'handle_wizard_test_invite' ] );
		add_action( 'admin_post_reviewcue_wizard_step', [ $this, 'handle_wizard_step' ] );
		add_action( 'admin_post_reviewcue_maintenance', [ $this, 'handle_maintenance' ] );

		// BookCue integration: same-site hook (preferred, has contact data).
		add_action( 'bookcue_booking_status_changed', [ $this, 'on_bookcue_status_changed'], 20, 2);

		add_filter( 'wp_privacy_personal_data_exporters', [ $this, 'privacy_exporters']);
		add_filter( 'wp_privacy_personal_data_erasers', [ $this, 'privacy_erasers']);
	}

	// ------------------------------------------------------------------
	// Lifecycle
	// ------------------------------------------------------------------

	public static function activate( $network_wide = false ): void {
		// Stage 6: 1.3.0 is single-site. Network activation is explicitly
		// unsupported (admin notice); install runs for the current site
		// only, never silently across the network.
		if ( $network_wide && function_exists( 'is_multisite' ) && is_multisite() ) {
			update_option( 'reviewcue_network_activation_unsupported', 1, false );
		}
		// Stage 1: schema lives in ReviewCue_Schema (ES-01). dbDelta
		// creates new tables and additively expands invites/reviews;
		// legacy tables/columns are untouched (migration = Stage 5).
		ReviewCue_Schema::install();
		self::install_capabilities();

		if ( false === get_option( self::OPTION, false)) {
			add_option( self::OPTION, self::defaults(), '', false );
		}
		update_option( 'reviewcue_db_version', REVIEWCUE_DB_VERSION, false );
		if (! wp_next_scheduled( self::CRON_HOOK)) {
			wp_schedule_event( time() + 300, 'reviewcue_five_minutes', self::CRON_HOOK);
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK);
	}

	/**
	 * Stage 4: reviewcue_manager capability. Managers may view
	 * invites/feedback and run day-to-day actions; settings and
	 * secrets stay manage_options-only (see ReviewCue_Security).
	 * Administrators/shop managers get the cap by default; sites can
	 * assign it to any role. Idempotent, safe on every upgrade.
	 */
	public static function install_capabilities(): void {
		if ( ! function_exists( 'get_role' ) || ( function_exists( 'is_admin' ) && ! is_admin() ) ) {
			return;
		}
		foreach ( [ 'administrator', 'shop_manager' ] as $role_name ) {
			$role = get_role( $role_name );
			if ( null !== $role && ! $role->has_cap( ReviewCue_Security::MANAGER_CAP ) ) {
				$role->add_cap( ReviewCue_Security::MANAGER_CAP );
			}
		}
	}

	/** @return array<string,mixed> */
	public static function defaults(): array {
		return [
			'enabled' => 1,
			'shop_name' => '',
			'invite_link_base_url' => '', // Shop-branded invite link base (https), empty = site URL.
			'google_review_url' => '',
			'place_id' => '',
			'delay_hours' => 2,
			'cooldown_days' => 90,
			'expiry_days' => 30,
			'reminder_enabled' => 1,
			'reminder_after_days' => 3,
			'bookcue_auto' => 1,
			'allow_public' => 1,
			'feedback_notify_email' => '',
			'notify_all_feedback' => 0,
			'feedback_webhook_url' => '',
			'feedback_webhook_secret' => '',
			'api_key_hash' => '',
			'webhook_secret' => '',
			'email_subject' => '{shop}：謝謝您的光臨，邀請您分享這次體驗',
			'email_body' => "{name} 您好，謝謝您來到 {shop} 體驗{service}（{date}）。\n\n這是 {shop} 的評價邀請：如果您願意，歡迎花一分鐘分享這次的真實體驗，您的意見能幫助其他顧客，也能讓我們做得更好。點開連結可留下評價，不需付款或輸入密碼：\n{link}\n\n若有任何不滿意的地方，也可以在同一個頁面私下告訴我們，我們會親自處理。\n\n謝謝您！\n{shop}",
			// 1.3.0 loose parameters (儘量寬鬆; see ReviewCue_Config).
			'cooldown_days_no_engagement' => 45,
			'cooldown_use_no_engagement' => 1,
			'tenant_enabled' => 1,
			'reminder_max_count' => 1,
			'refund_suppress_threshold' => 'any',
			'refund_suppress_min_amount' => 0,
			'quiet_hours_start' => 21,
			'quiet_hours_end' => 9,
			'store_timezone' => '',
			'cron_scan_minutes' => 5,
			'cron_batch_size' => 20,
			'cron_max_delay_hours' => 2,
			'job_lease_minutes' => 15,
			'job_max_attempts' => 5,
			'email_resend_cooldown_hours' => 24,
			'rate_limit_public_feedback' => 10,
			'rate_limit_public_landing' => 120,
			'rate_limit_api' => 120,
			'rate_limit_webhook' => 300,
			'hash_key_version' => 1,
			'encryption_key_version' => 1,
			// Stage 3 delivery governance (configurable, loose defaults).
			'delivery_retry_delay_minutes' => 30,
			'attempt_inflight_minutes' => 15,
			'unknown_recheck_minutes' => 30,
			'backlog_alert_enabled' => 1,
			'delivery_worker_id' => '',
			// Stage 4 customer-facing / admin security (configurable).
			'rate_limit_public_beacon' => 120,
			'rate_limit_public_optout' => 30,
			'rate_limit_public_click' => 120,
			'consent_text_version' => 'optout-v1',
			'manager_pii_masked' => 1,
			'sensitive_confirm_required' => 1,
			// Stage 5 migration (gated steps stay manual, default OFF).
			'migration_batch_size' => 100,
			'migration_max_batches_per_run' => 0,
			'migration_lock_ttl_minutes' => 30,
			'migration_observation_days' => 7,
			// Stage 6 brand / display / uninstall (manual fallback) +
			'brand_logo_url'              => '',
			'brand_primary_color'         => '#1a73e8',
			'brand_accent_color'          => '#f5a623',
			'brand_bg_color'              => '#f6f4f1',
			'brand_text_color'            => '#26221f',
			'brand_theme'                 => '',
			'brand_font_preference'       => '',
			'font_size_px'                => 17,
			'wall_count'                  => 6,
			'wall_layout'                 => 'grid',
			'admin_list_limit'            => 50,
			'admin_health_scan_limit'     => 500,
			'uninstall_mode'              => 'keep',
			'retention_outbox_days'       => 90,
			'retention_source_event_days' => 90,
			'retention_audit_days'        => 365,
			'retention_batch_size'        => 500,
		];
	}

	/** @return array<string,mixed> */
	public function settings(): array {
		$saved = get_option( self::OPTION, []);
		return array_merge( self::defaults(), is_array( $saved)? $saved: []);
	}

	
	
	/**
	 * Customer-facing shop name for an invite/tenant (Yun 2027-01-01):
	 * synced brand name for that tenant, then tenant-configured name,
	 * then manual setting, then site name only as last fallback — the
	 * platform site name must not pose as the shop name when a shop
	 * name is configured. Tenant comes from the invite row so LINE,
	 * Email and landing all name the same shop.
	 *
	 * @param array<string,mixed>|null $invite Invite row (tenant_id).
	 */
	public function shop_name_for( ?array $invite = null, ?ReviewCue_Tenant_Context $tenant = null ): string {
		if ( null === $tenant ) {
			$tid    = (int) ( $invite['tenant_id'] ?? 0 );
			$tenant = $tid >= 1 ? new ReviewCue_Tenant_Context( $tid, 'invite' ) : ReviewCue_Tenant_Context::single_store();
		}
		$s = $this->effective_settings( $tenant );
		return reviewcue_resolve_shop_name( [ (string) ( $s['shop_name'] ?? '' ), (string) get_bloginfo( 'name' ) ] );
	}

	/** Tenant context scoped to an invite row (default when absent). */
	public function tenant_for_invite( ?array $invite ): ReviewCue_Tenant_Context {
		$tid = (int) ( $invite['tenant_id'] ?? 0 );
		return $tid >= 1 ? new ReviewCue_Tenant_Context( $tid, 'invite' ) : ReviewCue_Tenant_Context::single_store();
	}

	/** Free edition: manual settings only (no brand sync). */
	public function effective_settings( ?ReviewCue_Tenant_Context $tenant = null ): array {
		return $this->settings();
	}

	private function table(): string {
		global $wpdb;
		return $wpdb->prefix. 'reviewcue_invites';
	}

	public function google_url( ?ReviewCue_Tenant_Context $tenant = null ): string {
		// Synced google_review_url/google_place_id count too; a
		// Provisioned tenants: payload > synced > manual.
		return reviewcue_resolve_google_url( $this->effective_settings( $tenant ) );
	}

	public function is_ready(): bool {
		$s = $this->settings();
		return! empty( $s['enabled']) && ''!== $this->google_url();
	}

	// ------------------------------------------------------------------
	// Invite creation / delivery
	// ------------------------------------------------------------------

	/**
	 * Create an invite — Stage 2: every entry point routes through
	 * InvitationService (canonical dedupe + eligibility). No direct
	 * INSERT into invites here; repository is the only writer.
	 *
	 * @param array<string,mixed> $input name,email,phone,service,source,
	 * booking_ref,send_email,delay_hours,force + 1.3.0 keys
	 * (source_system,booking_id,order_item_id,bookcue_code,
	 * bookcue_code_verified,refund_amount,store_id,idempotency_key).
	 * tenant_id in $input is ignored (never trusted from caller).
	 * @return array<string,mixed>|WP_Error
	 */
	public function create_invite( array $input, ?ReviewCue_Tenant_Context $tenant = null ) {
		$s = $this->settings();
		if ( empty( $s['enabled'] ) ) {
			return new WP_Error( 'reviewcue_disabled', __( 'Review Cue is disabled.', 'review-cue-for-google' ), [ 'status' => 503 ] );
		}
		if ( '' === $this->google_url() && current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'reviewcue_not_configured', __( 'Google review URL / Place ID is not configured yet.', 'review-cue-for-google' ), [ 'status' => 503 ] );
		}

		$email       = sanitize_email( (string) ( $input['email'] ?? '' ) );
		$source      = sanitize_key( (string) ( $input['source'] ?? 'manual' ) );
		$booking_ref = sanitize_text_field( (string) ( $input['booking_ref'] ?? ( $input['booking_id'] ?? '' ) ) );
		$uid         = reviewcue_namespaced_uid(
			sanitize_text_field( (string) ( $input['external_uid'] ?? ( $input['uid'] ?? '' ) ) ),
			(string) ( $input['external_uid_source'] ?? '' )
		);
		// Map legacy source labels to canonical source systems.
		$source_system = (string) ( $input['source_system'] ?? '' );
		if ( '' === $source_system ) {
			$source_system = match ( $source ) {
				'bookcue' => 'bookcue',
				'qr', 'public', 'public_qr' => 'public_qr',
				default => 'manual',
			};
		}
		// Blank manual invite guard (2027-01-01 #20): no name and no
		// contact channel -> error, no record. Checked here too so a
		// blank submit never claims an Idempotency-Key; the service
		// enforces the same rule for direct callers. QR/bookcue/
		// beauty_ops sources carry their own identity and are exempt.
		if ( 'manual' === $source_system
			&& '' === trim( (string) ( $input['name'] ?? '' ) )
			&& '' === $email
			&& '' === trim( (string) ( $input['phone'] ?? '' ) )
			&& '' === $uid ) {
			return new WP_Error( 'reviewcue_blank_invite', __( '請至少填寫顧客姓名或聯絡方式（Email／電話／LINE external_uid），空白邀請不會建立。', 'review-cue-for-google' ), [ 'status' => 400 ] );
		}
		$send_email  = array_key_exists( 'send_email', $input ) ? ! empty( $input['send_email'] ) : ( '' !== $email );
		$delay_hours = array_key_exists( 'delay_hours', $input ) && null !== $input['delay_hours']
			? max( 0, (int) $input['delay_hours'] ) : (int) $s['delay_hours'];
		// 1.2.3 observable: delay only applies when something can be sent.
		$can_send = $send_email && '' !== $email;

		$service_input = [
			'source_system'        => $source_system,
			'source_label'         => $source,
			'booking_id'           => $booking_ref,
			'booking_ref'          => $booking_ref,
			'order_item_id'        => sanitize_text_field( (string) ( $input['order_item_id'] ?? '' ) ),
			'bookcue_code'         => sanitize_text_field( (string) ( $input['bookcue_code'] ?? '' ) ),
			'bookcue_code_verified' => ! empty( $input['bookcue_code_verified'] ),
			'store_id'             => sanitize_text_field( (string) ( $input['store_id'] ?? 'default' ) ),
			'name'                 => sanitize_text_field( (string) ( $input['name'] ?? '' ) ),
			'email'                => $email,
			'phone'                => sanitize_text_field( (string) ( $input['phone'] ?? '' ) ),
			'uid'                  => $uid,
			'channel'              => 'email',
			'service_name'         => sanitize_text_field( (string) ( $input['service'] ?? ( $input['service_name'] ?? '' ) ) ),
			'delay_hours'          => $can_send ? $delay_hours : 0,
			'force'                => ! empty( $input['force'] ),
			'refunded'             => ! empty( $input['refunded'] ),
			'refund_amount'        => isset( $input['refund_amount'] ) ? (float) $input['refund_amount'] : null,
			'tenant_enabled'       => ! empty( $s['enabled'] ) && ! empty( $s['tenant_enabled'] ),
		];

		// Manual Idempotency-Key: same key+payload returns first result,
		// different payload -> 409 (manual_idempotency table).
		$idempotency_key = trim( (string) ( $input['idempotency_key'] ?? '' ) );
		$inbox           = null;
		if ( '' !== $idempotency_key && 'manual' === $source_system ) {
			$inbox  = $this->inbox( $tenant );
			$claim  = $inbox->claim_manual( $idempotency_key, $service_input );
			if ( 'conflict' === $claim['action'] ) {
				return new WP_Error( 'idempotency_conflict', 'Idempotency-Key was used with a different payload.', [ 'status' => 409 ] );
			}
			if ( 'replay' === $claim['action'] ) {
				return $claim['response'];
			}
			if ( 'replay_processing' === $claim['action'] ) {
				return [ 'skipped' => true, 'reason' => 'processing', 'status' => 'processing', 'http_status' => 202 ];
			}
		}

		try {
			$result = $this->invitation_service( $tenant )->create_invite( $service_input );
		} catch ( Throwable $e ) {
			return new WP_Error( 'reviewcue_db_error', __( 'Could not create the invite.', 'review-cue-for-google' ), [ 'status' => 500 ] );
		}

		if ( 'invalid' === $result['status'] ) {
			return new WP_Error( 'reviewcue_blank_invite', __( '請至少填寫顧客姓名或聯絡方式（Email／電話／LINE external_uid），空白邀請不會建立。', 'review-cue-for-google' ), [ 'status' => 400 ] );
		}
		if ( 'public_qr' === $result['status'] ) {
			$out = [ 'skipped' => true, 'reason' => 'public_qr', 'status' => 'public_qr', 'canonical_service_id' => $result['canonical_service_id'] ];
		} elseif ( 'needs_mapping' === $result['status'] ) {
			$out = [ 'skipped' => true, 'reason' => 'needs_mapping', 'status' => 'needs_mapping', 'detail' => $result['reason'], 'http_status' => 202 ];
		} elseif ( 'skipped' === $result['status'] || 'suppressed' === $result['status'] ) {
			$out = [
				'skipped'   => true,
				'reason'    => 'opted_out' === $result['reason'] ? 'opted_out' : $result['reason'],
				'status'    => $result['status'],
				'invite_id' => isset( $result['invite']['id'] ) ? (int) $result['invite']['id'] : null,
			];
		} else {
			$row   = $this->hydrate_invite( $result['invite'], $tenant );
			$token = (string) ( $result['token'] ?? $this->token_for( $row ) );
			if ( 'existing' === $result['status'] ) {
				$token = $this->token_for( $row );
			}
			$scheduled = ! empty( $row['scheduled_at'] ) && strtotime( (string) $row['scheduled_at'] . ' UTC' ) > time();
			if ( 'created' === $result['status'] && ! $scheduled
				&& $send_email ) {
				$this->dispatch_invite( $row, false );
				$row = $this->get_invite( (int) $row['id'], $tenant ) ?? $row;
			}
			if ( 'created' === $result['status'] ) {
				/** Fires after an invite is created. */
				do_action( 'reviewcue_invite_created', $row, $this->invite_url( $token, $row ) );
			}
			$out = $this->invite_result( $row, 'existing' === $result['status'], $token );
			$out['canonical_service_id'] = $result['canonical_service_id'];
		}

		if ( null !== $inbox ) {
			$inbox->complete_manual( $idempotency_key, $out, isset( $out['invite_id'] ) ? (int) $out['invite_id'] : null );
		}
		return $out;
	}

	/** @param array<string,mixed> $row */
	private function token_for( array $row): string {
		$raw = hash_hmac( 'sha256', (int) $row['id']. '.'. (string) $row['token_nonce'], wp_salt( 'auth'), true);
		return rtrim( strtr( base64_encode( $raw), '+/', '-_'), '=');
	}

	/**
	 * Invite landing URL: shop-branded base URL when configured
	 * (tenant config > manual setting, https-validated), else the
	 * site URL. Token + landing verification are unchanged; a bad
	 * base setting falls back instead of breaking the link.
	 *
	 * @param array<string,mixed>|null $invite Invite row (tenant).
	 */
	public function invite_url( string $token, ?array $invite = null, ?ReviewCue_Tenant_Context $tenant = null ): string {
		$tenant = $tenant ?? $this->tenant_for_invite( $invite );
		$base   = (string) ( $this->effective_settings( $tenant )['invite_link_base_url'] ?? '' );
		return reviewcue_build_branded_url( $base, 'reviewcue_invite', $token,
			add_query_arg( 'reviewcue_invite', $token, home_url( '/' ) ) );
	}

	/** Opt-out URL on the same branded base as the invite link. */
	public function optout_url( string $token, ?array $invite = null ): string {
		$tenant = $this->tenant_for_invite( $invite );
		$base   = (string) ( $this->effective_settings( $tenant )['invite_link_base_url'] ?? '' );
		return reviewcue_build_branded_url( $base, 'reviewcue_optout', $token,
			add_query_arg( 'reviewcue_optout', $token, home_url( '/' ) ) );
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function invite_result( array $row, bool $existing): array {
		$token = $this->token_for( $row);
		$url = $this->invite_url( $token, $row);
		return [
			'invite_id' => (int) $row['id'],
			'invite_url' => $url,
			'status' => (string) $row['status'],
			'existing' => $existing,
			'skipped' => false,
		];
	}

	/** @param array<string,mixed> $row */
	private function render_message( string $template, array $row, string $url): string {
		$shop = $this->shop_name_for( $row );
		$name = ''!== trim( (string) ( $row['contact_name']?? ''))? (string) $row['contact_name']: '您';
		$service = ''!== trim( (string) ( $row['service_name']?? ''))? '「'. (string) $row['service_name']. '」': '';
		$date    = reviewcue_invite_date_label( (string) ( $row['completed_at'] ?? $row['created_at'] ?? '' ) );
		$vars    = [
			'name' => $name,
			'shop' => $shop,
			'service' => $service,
			'date' => $date,
			'link' => $url,
			'optout' => isset( $row['id'], $row['token_nonce'] ) ? $this->optout_url( $this->token_for( $row ), $row ) : '',
		];
		$text = reviewcue_render_template( $template, $vars );
		// Anti-phishing context (Yun 2027-01-01): legacy/custom
		// templates without it still get shop+service+date and the
		// no-payment/no-password note before the link's message ends.
		// Subjects (no {link}) are untouched; no good-review inducement.
		if ( str_contains( $template, '{link}' ) && ! str_contains( $text, '不需付款' ) ) {
			$context = trim( $shop . ' ' . $service . ' ' . $date );
			$text   .= "\n（" . $context . "）這是評價邀請，點開連結可留下評價，不需付款或輸入密碼。";
		}
		return $text;
	}

	/**
	 * Raw email transport only (Stage 3): the delivery engine owns
	 * attempt/job/invite state. wp_mail() true = accepted, not delivered.
	 *
	 * @param array<string,mixed> $row Hydrated invite row.
	 */
	public function send_invite_email( array $row, bool $is_reminder): bool {
		$email = (string) ( $row['email']?? '');
		if ( '' === $email ||! is_email( $email)) {
			return false;
		}
		$s = $this->settings();
		$url = $this->invite_url( $this->token_for( $row), $row);
		$subject = $this->render_message( (string) $s['email_subject'], $row, $url);
		if ( $is_reminder) {
			$subject = '【提醒】' . $subject;
		}
		$body = $this->render_message( (string) $s['email_body'], $row, $url);
		$body = reviewcue_append_optout_line( $body . "\n\n—", $this->optout_url( $this->token_for( $row), $row ) );
		return (bool) wp_mail( $email, $subject, $body);
	}

	/**
	 * Cron (every 5 minutes): review sync + Stage 3 delivery engine.
	 * All sending goes through ReviewCue_Delivery (jobs/attempts,
	 * optimistic-lock claim, decision table); the 1.2.3 direct-send
	 * path is gone, so old/new can never double-send.
	 */
	public function process_due(): void {
		if ( ! $this->is_ready() ) {
			return;
		}
		$this->maybe_run_retention();
		$this->delivery()->process_due();
	}

	/** WP-Cron 5-minute delivery scan schedule (configurable minutes). @param array<string,mixed> $schedules @return array<string,mixed> */
	public function cron_schedules( array $schedules ): array {
		$minutes = max( 1, (int) ( $this->settings()['cron_scan_minutes'] ?? 5 ) );
		$schedules['reviewcue_five_minutes'] = [
			'interval' => $minutes * MINUTE_IN_SECONDS,
			'display'  => 'ReviewCue delivery scan',
		];
		return $schedules;
	}

	/** Ensure the delivery cron uses the 5-minute schedule (upgrade path). */
	public function ensure_cron_schedule(): void {
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( false === $next ) {
			wp_schedule_event( time() + 300, 'reviewcue_five_minutes', self::CRON_HOOK );
		} elseif ( 'reviewcue_five_minutes' !== wp_get_schedule( self::CRON_HOOK ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			wp_schedule_event( time() + 300, 'reviewcue_five_minutes', self::CRON_HOOK );
		}
	}

	/** @return array<string,mixed>|null */
	public function get_invite( int $id, ?ReviewCue_Tenant_Context $tenant = null ):?array {
		global $wpdb;
		// Stage 7 gate: tenant-scoped (was id-only).
		$tid = ( $tenant ?? ReviewCue_Tenant_Context::single_store() )->tenant_id();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE tenant_id = %d AND id = %d LIMIT 1", $tid, $id), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table.
		return is_array( $row)? $row: null;
	}

	/** @return array<string,mixed>|null */
	/**
	 * Token lookup by hash only (Stage 4). The raw token is never
	 * stored or logged. Lookup spans tenants because the public
	 * link carries no tenant (token_hash is globally unique);
	 * callers scope subsequent work to the row's tenant.
	 *
	 * @return array<string,mixed>|null
	 */
	private function get_invite_by_token( string $token):?array {
		if ( '' === $token) {
			return null;
		}
		return $this->repository()->find_invite_by_token_hash_any_tenant( hash( 'sha256', $token ) );
	}

	/** @param array<string,mixed> $fields */
	private function update_invite( int $id, array $fields, ?ReviewCue_Tenant_Context $tenant = null ): void {
		global $wpdb;
		$fields['updated_at'] = gmdate( 'Y-m-d H:i:s');
		// Stage 7 gate: tenant-scoped (was id-only).
		$tid = ( $tenant ?? ReviewCue_Tenant_Context::single_store() )->tenant_id();
		$wpdb->update( $this->table(), $fields, [ 'tenant_id' => $tid, 'id' => $id]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Custom plugin table.
	}

	// ------------------------------------------------------------------
	// Landing page (works inside LINE's external browser, no theme needed)
	// ------------------------------------------------------------------

	public function on_bookcue_status_changed( $booking, string $new_status = '' ): void {
		$s = $this->settings();
		if ( empty( $s['bookcue_auto'] ) || ! is_array( $booking ) ) {
			return;
		}
		$booking_ref = (string) ( $booking['booking_code'] ?? ( $booking['id'] ?? '' ) );
		if ( '' === $booking_ref ) {
			return;
		}
		// Same-site hook is a trusted internal caller; tenant is resolved
		// server-side (single store), booking tenant_id is not trusted.
		if ( in_array( $new_status, [ 'refunded', 'refund' ], true ) ) {
			$this->invitation_service()->apply_refund( [
				'booking_id'    => $booking_ref,
				'booking_ref'   => $booking_ref,
				'refund_amount' => isset( $booking['refund_amount'] ) ? (float) $booking['refund_amount'] : null,
				'refunded'      => true,
			] );
			return;
		}
		if ( 'completed' !== $new_status ) {
			// Correction away from completed cancels a still-unsent invite.
			$this->invitation_service()->cancel_unsent( [
				'booking_id'  => $booking_ref,
				'booking_ref' => $booking_ref,
			] );
			return;
		}
		if ( ! $this->is_ready() ) {
			return;
		}
		$contact = $this->bookcue_contact( (int) ( $booking['contact_id'] ?? 0 ) );
		$this->create_invite(
			[
				'source'        => 'bookcue',
				'source_system' => 'bookcue',
				'booking_ref'   => $booking_ref,
				'name'          => $contact['name'] ?? '',
				'email'         => $contact['email'] ?? '',
				'phone'         => $contact['phone'] ?? '',
				'external_uid'  => $contact['external_uid'] ?? '',
				'service'       => $this->bookcue_plan_title( (int) ( $booking['plan_id'] ?? 0 ) ),
				'send_email'    => true,
			]
		);
	}

	/** @return array<string,string> */
	private function bookcue_contact( int $contact_id ): array {
		global $wpdb;
		if ( $contact_id <= 0 ) {
			return [];
		}
		$table = $wpdb->prefix . 'bookcue_contacts';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT name, email, phone, external_uid FROM {$table} WHERE id = %d LIMIT 1", $contact_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table.
		return is_array( $row ) ? array_map( 'strval', $row ) : [];
	}

	private function bookcue_plan_title( int $plan_id ): string {
		global $wpdb;
		if ( $plan_id <= 0 ) {
			return '';
		}
		$table = $wpdb->prefix . 'bookcue_plans';
		$title = $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$table} WHERE id = %d LIMIT 1", $plan_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal table.
		return is_string( $title ) ? $title : '';
	}

	// ------------------------------------------------------------------
	// ------------------------------------------------------------------

	private function reviews_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'reviewcue_reviews';
	}

	public function maybe_upgrade(): void {
		if ( REVIEWCUE_BUILD_ID !== (string) get_option( 'reviewcue_autoload_audit', '' ) ) {
			ReviewCue_Maintenance::fix_option_autoload();
			update_option( 'reviewcue_autoload_audit', REVIEWCUE_BUILD_ID, false );
		}
		if ( REVIEWCUE_DB_VERSION !== (string) get_option( 'reviewcue_db_version', '' ) ) {
			self::activate();
			$this->encrypt_legacy_secrets();
		}
	}

	/**
	 * Stage 4: encrypt any legacy plaintext secrets in settings
	 * (webhook/feedback secrets were stored raw in 1.2.3). Idempotent:
	 * already-encrypted values are left untouched.
	 */
	private function encrypt_legacy_secrets(): void {
		$saved = get_option( self::OPTION, [] );
		if ( ! is_array( $saved ) ) {
			return;
		}
		$changed = false;
		foreach ( ReviewCue_Security::SECRET_KEYS as $key ) {
			$value = (string) ( $saved[ $key ] ?? '' );
			if ( '' !== $value && ! str_starts_with( $value, 'enc:v1:' ) && ! str_starts_with( $value, 'enc:v2:' ) ) {
				$saved[ $key ] = $this->encrypt_secret( $value );
				$changed = $changed || $saved[ $key ] !== $value;
			}
		}
		if ( $changed ) {
			update_option( self::OPTION, $saved, false );
		}
	}

	/** Encrypt a secret at rest via ReviewCue_Crypto (AES-256-GCM, versioned). */
	private function encrypt_secret( string $plain ): string {
		if ( '' === $plain || str_starts_with( $plain, 'enc:v1:' ) || str_starts_with( $plain, 'enc:v2:' ) || ! function_exists( 'openssl_encrypt' ) ) {
			return $plain;
		}
		try {
			return ReviewCue_Crypto::from_wp( new ReviewCue_Config( $this->settings() ) )->encrypt( $plain, 'tenant:1:secret' );
		} catch ( Throwable $e ) {
			return $plain;
		}
	}

	private function decrypt_secret( string $stored ): string {
		if ( ! str_starts_with( $stored, 'enc:v1:' ) && ! str_starts_with( $stored, 'enc:v2:' ) ) {
			return $stored;
		}
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		return ReviewCue_Crypto::from_wp( new ReviewCue_Config( $this->settings() ) )->decrypt( $stored, 'tenant:1:secret' );
	}

	/**
	 * 1.3.0 factories. Tenant comes from server-side resolution only
	 * (site / API key / tenant_mappings) — never caller payload.
	 */
	public function repository( ?ReviewCue_Tenant_Context $tenant = null ): ReviewCue_Repository {
		global $wpdb;
		return new ReviewCue_Repository( $wpdb, $tenant ?? ReviewCue_Tenant_Context::single_store() );
	}

	public function invitation_service( ?ReviewCue_Tenant_Context $tenant = null ): ReviewCue_Invitation_Service {
		$config = new ReviewCue_Config( $this->settings() );
		$repo   = $this->repository( $tenant );
		return new ReviewCue_Invitation_Service(
			$repo,
			ReviewCue_Crypto::from_wp( $config, $repo->tenant()->tenant_id() ),
			$config,
			null,
			null,
			ReviewCue_Entitlement::resolve( $config ),
			fn( array $row ): string => $this->token_for( $row )
		);
	}

	public function inbox( ?ReviewCue_Tenant_Context $tenant = null ): ReviewCue_Inbox {
		$config = new ReviewCue_Config( $this->settings() );
		$repo   = $this->repository( $tenant );
		return new ReviewCue_Inbox( $repo, ReviewCue_Crypto::from_wp( $config, $repo->tenant()->tenant_id() ) );
	}

	public function rate_limiter(): ReviewCue_Rate_Limiter {
		return new ReviewCue_Rate_Limiter( new ReviewCue_Config( $this->settings() ) );
	}

	/** Stage 4 customer-facing rules (landing/beacon/opt-out/feedback). */
	public function customer( ?ReviewCue_Tenant_Context $tenant = null ): ReviewCue_Customer {
		return new ReviewCue_Customer(
			$this->repository( $tenant ),
			$this->invitation_service( $tenant ),
			new ReviewCue_Config( $this->settings() )
		);
	}

	public function crypto( ?ReviewCue_Tenant_Context $tenant = null ): ReviewCue_Crypto {
		$repo = $this->repository( $tenant );
		return ReviewCue_Crypto::from_wp( new ReviewCue_Config( $this->settings() ), $repo->tenant()->tenant_id() );
	}

	/** Stage 5 migration engine (run = reversible only; cutover/clear gated). */
	public function migration( ?ReviewCue_Tenant_Context $tenant = null ): ReviewCue_Migration {
		global $wpdb;
		return new ReviewCue_Migration(
			$wpdb,
			$this->repository( $tenant ),
			$this->crypto( $tenant ),
			new ReviewCue_Config( $this->settings() )
		);
	}

	/**
	 * Stage 5 admin: run/resume reversible migration phases.
	 * manage_options + nonce. Never triggers cutover or PII clearing.
	 */
	public function handle_migration_run(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'review-cue-for-google' ) );
		}
		check_admin_referer( 'reviewcue_migration_run' );
		$result = $this->migration()->run();
		set_transient( 'reviewcue_migration_result_' . get_current_user_id(), $result, 300 );
		$this->redirect_admin( ! empty( $result['ok'] ) ? 'migration_ran' : 'migration_failed' );
	}

	/**
	 * Stage 5 GATED cutover: sensitive gate (manage_options + nonce +
	 * second confirmation) + explicit backup-verified checkbox.
	 * Default OFF; only this deliberate admin action can run it.
	 */
	public function handle_migration_cutover(): void {
		$this->require_sensitive( 'reviewcue_migration_cutover' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by require_sensitive() above.
		$backup = ! empty( $_POST['reviewcue_backup_verified'] );
		$result = $this->migration()->cutover( [
			'backup_verified' => $backup,
			'admin_confirmed' => true, // require_sensitive second confirmation.
		] );
		set_transient( 'reviewcue_migration_result_' . get_current_user_id(), $result, 300 );
		$this->redirect_admin( ! empty( $result['ok'] ) ? 'migration_cutover_done' : 'migration_gate_refused' );
	}

	/**
	 * Stage 5 GATED plaintext PII clearing (IRREVERSIBLE): sensitive
	 * gate + backup-verified checkbox. Never part of upgrade/run.
	 */
	public function handle_migration_clear_pii(): void {
		$this->require_sensitive( 'reviewcue_migration_clear_pii' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by require_sensitive() above.
		$backup = ! empty( $_POST['reviewcue_backup_verified'] );
		$result = $this->migration()->clear_plaintext_pii( [
			'backup_verified' => $backup,
			'admin_confirmed' => true,
		] );
		set_transient( 'reviewcue_migration_result_' . get_current_user_id(), $result, 300 );
		$this->redirect_admin( ! empty( $result['ok'] ) ? 'migration_pii_cleared' : 'migration_gate_refused' );
	}

	/** @return string[] Capability tiers held by the current user. */
	private function capability_tiers(): array {
		$tiers = [];
		if ( current_user_can( 'manage_options' ) ) {
			$tiers[] = 'admin';
		}
		if ( current_user_can( ReviewCue_Security::MANAGER_CAP ) ) {
			$tiers[] = 'manager';
		}
		return $tiers;
	}

	private function can_do( string $action ): bool {
		return ReviewCue_Security::can( $this->capability_tiers(), $action );
	}

	/** Send Stage 4 security headers on customer-facing responses. */
	private function send_customer_headers(): void {
		if ( headers_sent() ) {
			return;
		}
		foreach ( ReviewCue_Customer::headers() as $name => $value ) {
			header( $name . ': ' . $value );
		}
	}

	private function client_ip(): string {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
	}

	/** Public-endpoint rate limit; returns false when limited. */
	private function public_rate_ok( string $bucket, string $config_key ): bool {
		return $this->rate_limiter()->allow( $bucket . ':' . $this->client_ip(), $config_key );
	}

	
	/**
	 * Stage 3 delivery engine factory. All sending (cron, immediate
	 * dispatch, manual resend, callbacks) goes through this engine.
	 */
	public function delivery( ?ReviewCue_Tenant_Context $tenant = null ): ReviewCue_Delivery {
		$s       = $this->settings();
		$config  = new ReviewCue_Config( $s );
		$service = $this->invitation_service( $tenant );
		return new ReviewCue_Delivery(
			$this->repository( $tenant ),
			$config,
			ReviewCue_Entitlement::resolve( $config ),
			[
				'email_send' => fn( array $invite, bool $is_reminder, array $context ): bool => $this->send_invite_email( $invite, $is_reminder ),
				'hydrate' => fn( array $row ): array => $service->hydrate( $row ),
				'eligibility' => fn( array $invite, string $channel ): array => $service->check_delivery_eligibility( $invite, $channel ),
				'quiet_adjust' => fn( int $ts ): int => $service->quiet_hours_adjust( $ts ),
				'alert' => function ( string $type, array $context ): void {
					// Throttle admin-visible alerts across requests (1/hour/type).
					$key = 'reviewcue_delivery_alert_' . ( $tenant ?? ReviewCue_Tenant_Context::single_store() )->tenant_id() . '_' . $type;
					if ( false === get_transient( $key ) ) {
						set_transient( $key, $context, HOUR_IN_SECONDS );
					}
					do_action( 'reviewcue_delivery_alert', $type, $context );
				},
			]
		);
	}

	/** Manual resend (admin, nonce + capability): new attempt, same job. */
	public function handle_manual_resend(): void {
		$this->require_admin( 'reviewcue_manual_resend', 'manual_resend' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in require_admin().
		$invite_id = max( 0, (int) ( isset( $_POST['invite_id'] ) ? sanitize_text_field( wp_unslash( $_POST['invite_id'] ) ) : 0 ) );
		$override  = ! empty( $_POST['override_cooldown'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$result = $invite_id > 0
			? $this->delivery( $this->admin_tenant() )->manual_resend( $invite_id, $this->can_do( 'manual_resend' ), [ 'override_cooldown' => $override ] )
			: [ 'outcome' => 'invite_missing' ];
		set_transient( 'reviewcue_manual_result_' . get_current_user_id(), [ 'error' => ! empty( $result['message'] ) ? (string) $result['message'] : 'manual_resend: ' . (string) ( $result['outcome'] ?? '' ) ], 300 );
		$this->redirect_admin( 'manual' );
	}

	/**
	 * Dual-read PII: *_enc first, legacy plaintext fallback (Stage 5
	 * clears plaintext). contact_name is PII (Yun 2026-12-26).
	 *
	 * @param array<string,mixed>|null $row
	 * @return array<string,mixed>
	 */
	public function hydrate_invite( ?array $row, ?ReviewCue_Tenant_Context $tenant = null ): array {
		if ( null === $row ) {
			return [];
		}
		return $this->invitation_service( $tenant )->hydrate( $row );
	}

	private function setting_secret( string $key ): string {
		return $this->decrypt_secret( (string) ( $this->settings()[ $key ] ?? '' ) );
	}


	// ------------------------------------------------------------------
	// Admin actions: sync / manual review / reply / QR stand
	// ------------------------------------------------------------------


	public function handle_manual_review(): void {
		$this->require_admin( 'reviewcue_manual_review', 'manual_review' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in require_admin().
		$this->store_review(
			[
				'google_review_id' => 'manual:' . wp_generate_uuid4(),
				'author_name'      => sanitize_text_field( wp_unslash( $_POST['author_name'] ?? '' ) ),
				'rating'           => max( 1, min( 5, (int) ( isset( $_POST['rating'] ) ? sanitize_text_field( wp_unslash( $_POST['rating'] ) ) : 5 ) ) ),
				'text'             => sanitize_textarea_field( wp_unslash( $_POST['text'] ?? '' ) ),
				'published_at'     => gmdate( 'Y-m-d H:i:s' ),
			],
			'manual',
			false
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$this->redirect_admin( 'manual_review' );
	}

	public function handle_reply_review(): void {
		global $wpdb;
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in require_admin().
		$id   = (int) ( isset( $_POST['review_id'] ) ? sanitize_text_field( wp_unslash( $_POST['review_id'] ) ) : 0 );
		$text = sanitize_textarea_field( wp_unslash( $_POST['reply_text'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$review = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->reviews_table()} WHERE tenant_id = %d AND id = %d LIMIT 1", $this->repository()->tenant()->tenant_id(), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table; values bound via $wpdb->prepare() placeholders, only the internal table name is interpolated.
		if ( ! is_array( $review ) || '' === trim( $text ) ) {
			$this->redirect_admin( 'reply_error' );
		}
		// Local reply text shown on the wall / pasted into Google by the shop.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$wpdb->update( $this->reviews_table(), [ 'reply_text' => $text, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'tenant_id' => $this->repository()->tenant()->tenant_id(), 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$this->redirect_admin( 'reply_draft_saved' );
	}

	/** Printable QR stand page. */
	public function handle_stand(): void {
		$this->require_admin( 'reviewcue_stand', 'qr_stand' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in require_admin().
		$headline = sanitize_text_field( wp_unslash( $_POST['headline'] ?? '喜歡這次的體驗嗎？' ) );
		$subtext  = sanitize_text_field( wp_unslash( $_POST['subtext'] ?? '掃描 QR Code，在 Google 分享您的體驗' ) );
		$target   = sanitize_key( wp_unslash( $_POST['target'] ?? 'public' ) );
		$size     = sanitize_key( wp_unslash( $_POST['size'] ?? 'a6' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$shop = $this->shop_name_for( null, $this->admin_tenant() );
		$url  = 'google' === $target && '' !== $this->google_url() ? $this->google_url() : $this->invite_url( 'public' );
		$qr   = reviewcue_qr_svg( $url, 320 );
		$dims = [
			'a6'   => [ '105mm', '148mm' ],
			'a5'   => [ '148mm', '210mm' ],
			'tent' => [ '100mm', '150mm' ],
		][ $size ] ?? [ '105mm', '148mm' ];
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		?>
		<!doctype html>
		<html lang="zh-Hant"><head><meta charset="utf-8"><title><?php echo esc_html( $shop ); ?> QR 立牌</title>
		<style>
			body{margin:0;background:#e8e2d9;font-family:system-ui,-apple-system,"PingFang TC","Microsoft JhengHei",sans-serif}
			.toolbar{padding:16px;text-align:center}
			.toolbar button{background:#26221f;color:#fff;border:0;border-radius:10px;padding:12px 28px;font-size:16px;font-weight:700;cursor:pointer}
			.stand{width:<?php echo esc_html( $dims[0] ); ?>;height:<?php echo esc_html( $dims[1] ); ?>;margin:0 auto 24px;background:#fff;border-radius:6mm;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:8mm;box-sizing:border-box;box-shadow:0 10px 36px rgba(60,45,30,.18)}
			.shop{font-size:13px;letter-spacing:.22em;color:#5f4f3a;font-weight:700}
			.stars{color:#f5a623;font-size:26px;letter-spacing:6px;margin:10px 0 2px}
			h1{font-size:26px;margin:8px 0 6px;color:#26221f;line-height:1.35}
			p{color:#6b6259;margin:0 0 16px;line-height:1.6}
			.url{color:#5c554d;font-size:11px;margin-top:12px;word-break:break-all}
			@media print{body{background:#fff}.toolbar{display:none}.stand{box-shadow:none;margin:0;border-radius:0}@page{margin:0}}
		</style></head><body>
		<div class="toolbar"><button onclick="window.print()">列印立牌</button></div>
		<div class="stand">
			<div class="shop"><?php echo esc_html( $shop ); ?></div>
			<div class="stars">★★★★★</div>
			<h1><?php echo esc_html( $headline ); ?></h1>
			<p><?php echo esc_html( $subtext ); ?></p>
			<?php echo $qr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generated SVG with fixed structure. ?>
			<div class="url"><?php echo esc_html( $url ); ?></div>
		</div>
		</body></html>
		<?php
		exit;
	}

	// ------------------------------------------------------------------
	// ------------------------------------------------------------------


	/**
	 * Dispatch an invite through the Stage 3 delivery engine.
	 * Ensures the job exists, processes it now, and follows an Email
	 * fallback job created by an explicit LINE failure. Returns the
	 * channel used ('line'|'email'|'deferred'|'') for 1.2.3 callers.
	 *
	 * @param array<string,mixed> $row Invite row.
	 */
	public function dispatch_invite( array $row, bool $is_reminder = false ): string {
		$engine   = $this->delivery();
		$job_type = $is_reminder ? 'reminder' : 'initial';
		// Free edition: Email is the only channel.
		$channel  = 'email';
		$ensured  = $engine->ensure_job( (int) $row['id'], $job_type, $channel, gmdate( 'Y-m-d H:i:s' ), true );
		$job      = $ensured['job'];
		if ( null === $job ) {
			return '';
		}
		if ( 'queued' !== (string) $job['status'] ) {
			// Already accepted/completed: never resend from this path.
			$fresh = $this->get_invite( (int) $row['id'] );
			return is_array( $fresh ) && ! empty( $fresh['sent_at'] ) ? (string) ( $fresh['sent_channel'] ?? '' ) : '';
		}
		$result = $engine->process_job( $job );
		// Follow downgrade / email-fallback jobs in the same request.
		$guard = 0;
		while ( ! empty( $result['fallback_job_id'] ) && $guard++ < 3 ) {
			$fallback = $this->repository()->find_job_by_id( (int) $result['fallback_job_id'] );
			if ( null === $fallback || 'queued' !== (string) $fallback['status'] ) {
				break;
			}
			$result = $engine->process_job( $fallback );
		}
		return match ( (string) ( $result['outcome'] ?? '' ) ) {
			'accepted', 'delivered', 'already_sent' => (string) ( $result['channel'] ?? '' ),
			'deferred_quiet_hours', 'deferred_email_cooldown' => 'deferred',
			default => '',
		};
	}

	
	


	// ------------------------------------------------------------------
	// Admin
	// ------------------------------------------------------------------

	public function admin_menu(): void {
		add_menu_page(
			'ReviewCue Google 評價導流',
			'ReviewCue 評價',
			ReviewCue_Security::MANAGER_CAP,
			'reviewcue',
			[ $this, 'admin_page' ],
			'dashicons-star-filled',
			58
		);
	}

	public function admin_notices(): void {
		if ( ! $this->can_do( 'view_dashboard' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null !== $screen && 'toplevel_page_reviewcue' !== $screen->id ) {
			return;
		}
		if ( function_exists( 'is_multisite' ) && is_multisite() && get_option( 'reviewcue_network_activation_unsupported' ) ) {
			echo '<div class="notice notice-warning"><p><strong>ReviewCue：</strong>1.3.0 為單站版，不支援 Multisite network activation；請在各子站分別啟用（逐站 tenant）。</p></div>';
		}
		if ( '' === $this->google_url() ) {
			echo '<div class="notice notice-warning"><p><strong>ReviewCue：</strong>尚未設定 Google 評價連結或 Place ID，邀請不會寄出。請在下方填入後儲存。</p></div>';
		}
		// Stage 3 backlog alert: oldest due job delayed beyond threshold.
		try {
			$backlog = $this->delivery()->backlog_status();
		} catch ( Throwable $e ) {
			$backlog = [ 'alert' => false ];
		}
		if ( ! empty( $backlog['alert'] ) ) {
			echo '<div class="notice notice-error"><p><strong>ReviewCue 派送積壓：</strong>最舊待派送 job 已延後 '
				. esc_html( (string) $backlog['oldest_age_hours'] ) . ' 小時（門檻 '
				. esc_html( (string) $backlog['threshold_hours'] ) . ' 小時，待派送 '
				. esc_html( (string) $backlog['due_count'] ) . ' 個）。'
				. esc_html( (string) $backlog['recommendation'] ) . '</p></div>';
		}
	}

	/**
	 * Capability + nonce gate. With $action, the Stage 4 capability
	 * matrix decides (manager vs admin); without it, manage_options.
	 */
	private function require_admin( string $nonce_action, ?string $action = null ): void {
		$allowed = null !== $action ? $this->can_do( $action ) : current_user_can( 'manage_options' );
		if ( ! $allowed ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'review-cue-for-google' ) );
		}
		check_admin_referer( $nonce_action );
	}

	/**
	 * Sensitive operation gate (settings save, API key generate,
	 * webhook secret regenerate): manage_options + nonce + explicit
	 * second confirmation checkbox (configurable, default required).
	 * Managers can never pass this gate.
	 */
	private function require_sensitive( string $nonce_action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'review-cue-for-google' ) );
		}
		check_admin_referer( $nonce_action );
		$config = new ReviewCue_Config( $this->settings() );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by check_admin_referer() above.
		if ( $config->bool( 'sensitive_confirm_required', true ) && empty( $_POST['reviewcue_confirm'] ) ) {
			$this->redirect_admin( 'confirm_required' );
		}
	}

	private function redirect_admin( string $notice, string $zone = '' ): void {
		$args = [ 'page' => 'reviewcue', 'reviewcue_notice' => $notice ];
		if ( '' !== $zone ) {
			$args['zone'] = $zone;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public function admin_data( ?ReviewCue_Tenant_Context $tenant = null ): ReviewCue_Admin_Data {
		global $wpdb;
		$tenant ??= $this->admin_tenant();
		return new ReviewCue_Admin_Data( $wpdb, $this->repository( $tenant ), $this->crypto( $tenant ), new ReviewCue_Config( $this->settings() ) );
	}

	public function privacy_data( ?ReviewCue_Tenant_Context $tenant = null ): ReviewCue_Privacy_Data {
		global $wpdb;
		$tenant ??= $this->repository()->tenant();
		return new ReviewCue_Privacy_Data( $wpdb, $tenant->tenant_id(), $this->crypto( $tenant ), fn( array $row ) => $this->hydrate_invite( $row, $tenant ) );
	}

	public function handle_cancel_invite(): void {
		$this->require_admin( 'reviewcue_cancel_invite', 'cancel_invite' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in require_admin().
		$result = $this->admin_data( $this->admin_tenant() )->cancel_invite( max( 0, (int) ( isset( $_POST['invite_id'] ) ? sanitize_text_field( wp_unslash( $_POST['invite_id'] ) ) : 0 ) ), 'user:' . get_current_user_id() );
		set_transient( 'reviewcue_manual_result_' . get_current_user_id(), [ 'error' => 'cancel_invite: ' . ( ! empty( $result['ok'] ) ? 'ok' : (string) $result['error'] ) ], 300 );
		$this->redirect_admin( 'manual', 'invites' );
	}

	/** 待對帳 manual resolution: needs_mapping / unknown / dead / migration exception. */
	public function handle_reconcile(): void {
		$this->require_admin( 'reviewcue_reconcile', 'resolve_reconciliation' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in require_admin().
		$kind   = sanitize_key( wp_unslash( $_POST['kind'] ?? '' ) );
		$id     = max( 0, (int) ( isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : 0 ) );
		$action = sanitize_key( wp_unslash( $_POST['resolve_action'] ?? '' ) );
		$actor  = 'user:' . get_current_user_id();
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$data   = $this->admin_data( $this->admin_tenant() );
		$result = match ( $kind ) {
			'needs_mapping' => $data->resolve_needs_mapping( $id, $action, $actor ),
			'needs_mapping_invite' => $data->resolve_needs_mapping_invite( $id, $action, $actor ),
			'unknown'       => $data->resolve_unknown_attempt( $id, $action, $actor ),
			'dead'          => $data->retry_dead_job( $id, $actor ),
			'migration'     => [ 'ok' => $this->migration()->resolve_exception( sanitize_text_field( wp_unslash( $_POST['exception_key'] ?? '' ) ) ) ], // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
			default         => [ 'ok' => false, 'error' => 'bad_kind' ],
		};
		set_transient( 'reviewcue_manual_result_' . get_current_user_id(), [ 'error' => 'reconcile: ' . ( ! empty( $result['ok'] ) ? 'ok' : (string) ( $result['error'] ?? 'failed' ) ) ], 300 );
		$this->redirect_admin( 'manual', 'reconciliation' );
	}

	/** Export settings (secrets redacted) + table counts as JSON download. */
	public function handle_export_data(): void {
		$this->require_sensitive( 'reviewcue_export_data' );
		global $wpdb;
		$settings = $this->settings();
		foreach ( ReviewCue_Security::SECRET_KEYS as $secret_key ) {
			$settings[ $secret_key ] = '' !== (string) ( $settings[ $secret_key ] ?? '' ) ? '[redacted]' : '';
		}
		$settings['api_key_hash'] = '' !== (string) $settings['api_key_hash'] ? '[redacted]' : '';
		if ( is_array( $settings['provisioning_tenant_secrets'] ?? null ) ) {
			foreach ( $settings['provisioning_tenant_secrets'] as $slug => $enc ) {
				$settings['provisioning_tenant_secrets'][ $slug ] = '' !== (string) $enc ? '[redacted]' : '';
			}
		}
		$counts = [];
		foreach ( array_keys( ReviewCue_Schema::TABLES ) as $logical ) {
			$table = ReviewCue_Schema::table_name( $wpdb->prefix, $logical );
			// Stage 7 gate: counts tenant-scoped (was whole-table).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table.
			$counts[ $logical ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE tenant_id = %d", $this->repository()->tenant()->tenant_id() ) );
		}
		$payload = [ 'version' => REVIEWCUE_VERSION, 'build_id' => REVIEWCUE_BUILD_ID, 'exported_at' => gmdate( 'c' ), 'settings' => $settings, 'table_counts' => $counts ];
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="reviewcue-export.json"' );
		echo wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download.
		exit;
	}

	public function handle_save_settings(): void {
		$this->require_sensitive( 'reviewcue_save_settings' );
		$s = $this->settings();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in require_admin().
		$s['enabled']               = ! empty( $_POST['enabled'] ) ? 1 : 0;
		$s['shop_name']             = sanitize_text_field( wp_unslash( $_POST['shop_name'] ?? '' ) );
		$s['invite_link_base_url']  = reviewcue_validate_invite_base_url( sanitize_text_field( wp_unslash( $_POST['invite_link_base_url'] ?? '' ) ) );
		$raw_url                    = esc_url_raw( wp_unslash( $_POST['google_review_url'] ?? '' ) );
		$s['google_review_url']     = reviewcue_validate_google_url( $raw_url );
		$s['place_id']              = sanitize_text_field( wp_unslash( $_POST['place_id'] ?? '' ) );
		$s['delay_hours']           = max( 0, min( 168, (int) ( isset( $_POST['delay_hours'] ) ? sanitize_text_field( wp_unslash( $_POST['delay_hours'] ) ) : 2 ) ) );
		$s['cooldown_days']         = max( 0, min( 730, (int) ( isset( $_POST['cooldown_days'] ) ? sanitize_text_field( wp_unslash( $_POST['cooldown_days'] ) ) : 90 ) ) );
		$s['expiry_days']           = max( 1, min( 365, (int) ( isset( $_POST['expiry_days'] ) ? sanitize_text_field( wp_unslash( $_POST['expiry_days'] ) ) : 30 ) ) );
		$s['reminder_enabled']      = ! empty( $_POST['reminder_enabled'] ) ? 1 : 0;
		$s['reminder_after_days']   = max( 1, min( 30, (int) ( isset( $_POST['reminder_after_days'] ) ? sanitize_text_field( wp_unslash( $_POST['reminder_after_days'] ) ) : 3 ) ) );
		$s['bookcue_auto']          = ! empty( $_POST['bookcue_auto'] ) ? 1 : 0;
		$s['allow_public']          = ! empty( $_POST['allow_public'] ) ? 1 : 0;
		$s['feedback_notify_email'] = sanitize_email( wp_unslash( $_POST['feedback_notify_email'] ?? '' ) );
		$s['notify_all_feedback']   = ! empty( $_POST['notify_all_feedback'] ) ? 1 : 0;
		$s['feedback_webhook_url']  = esc_url_raw( wp_unslash( $_POST['feedback_webhook_url'] ?? '' ) );
		$hook_secret                = sanitize_text_field( wp_unslash( $_POST['feedback_webhook_secret'] ?? '' ) );
		if ( '' !== $hook_secret ) {
			$s['feedback_webhook_secret'] = $this->encrypt_secret( $hook_secret );
		}
		$s['email_subject'] = sanitize_text_field( wp_unslash( $_POST['email_subject'] ?? '' ) );
		$s['email_body']    = sanitize_textarea_field( wp_unslash( $_POST['email_body'] ?? '' ) );
		// Stage 6: timing/cooldown/quiet, brand, display, privacy/uninstall.
		if ( isset( $_POST['cooldown_days_no_engagement'] ) ) {
			$s['cooldown_days_no_engagement'] = max( 0, min( 730, (int) $_POST['cooldown_days_no_engagement'] ) );
			$s['cooldown_use_no_engagement']  = ! empty( $_POST['cooldown_use_no_engagement'] ) ? 1 : 0;
			$s['quiet_hours_start']           = max( 0, min( 23, (int) ( isset( $_POST['quiet_hours_start'] ) ? sanitize_text_field( wp_unslash( $_POST['quiet_hours_start'] ) ) : 21 ) ) );
			$s['quiet_hours_end']             = max( 0, min( 23, (int) ( isset( $_POST['quiet_hours_end'] ) ? sanitize_text_field( wp_unslash( $_POST['quiet_hours_end'] ) ) : 9 ) ) );
			$s['store_timezone']              = sanitize_text_field( wp_unslash( $_POST['store_timezone'] ?? '' ) );
			$s['brand_logo_url']              = esc_url_raw( wp_unslash( $_POST['brand_logo_url'] ?? '' ) );
			foreach ( [ 'brand_primary_color' => '#1a73e8', 'brand_accent_color' => '#f5a623', 'brand_bg_color' => '#f6f4f1', 'brand_text_color' => '#26221f' ] as $color_key => $fallback ) {
				$s[ $color_key ] = ReviewCue_Brand::color( sanitize_text_field( wp_unslash( $_POST[ $color_key ] ?? '' ) ), $fallback );
			}
			$s['font_size_px']    = ReviewCue_Brand::font_size( [ 'font_size_px' => (int) ( isset( $_POST['font_size_px'] ) ? sanitize_text_field( wp_unslash( $_POST['font_size_px'] ) ) : 17 ) ] );
			$s['wall_count']      = max( 1, min( 30, (int) ( isset( $_POST['wall_count'] ) ? sanitize_text_field( wp_unslash( $_POST['wall_count'] ) ) : 6 ) ) );
			$s['wall_layout']     = in_array( sanitize_key( wp_unslash( $_POST['wall_layout'] ?? 'grid' ) ), [ 'grid', 'list' ], true ) ? sanitize_key( wp_unslash( $_POST['wall_layout'] ) ) : 'grid';
			$s['uninstall_mode']  = ReviewCue_Uninstall_Plan::normalise_mode( sanitize_key( wp_unslash( $_POST['uninstall_mode'] ?? 'keep' ) ) );
			update_option( 'reviewcue_uninstall_mode', $s['uninstall_mode'], false );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		update_option( self::OPTION, $s, false );
		$this->redirect_admin( '' !== $raw_url && '' === $s['google_review_url'] ? 'bad_google_url' : 'saved' );
	}

	public function handle_manual_invite(): void {
		$this->require_admin( 'reviewcue_manual_invite', 'manual_invite' );
		// Hard explicit-create guard (2027-01-01 #25/#26): the
		// create button is type=button and only its real click sets
		// rc_create_invite=1. Implicit submission (Enter activates
		// the default submit button, firing its click), select
		// changes and stray form.submit() calls therefore arrive
		// without the flag and must create nothing.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in require_admin().
		if ( '1' !== sanitize_text_field( wp_unslash( $_POST['rc_create_invite'] ?? '' ) ) ) {
			set_transient( 'reviewcue_manual_result_' . get_current_user_id(), [ 'error' => __( '未按「建立邀請」按鈕，未建立邀請。', 'review-cue-for-google' ) ], 300 );
			$this->redirect_admin( 'manual' );
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in require_admin().
		$result = $this->create_invite(
			[
				'name'        => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
				'email'       => sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ),
				'phone'       => sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ),
				// Manual invite must carry the LINE identity: without it
				// the form could never create a LINE invite, dispatch
				// went out with an empty recipient and failed as plain
				// delivery_failed, never needs_mapping (2027-01-01 #19).
				'external_uid' => sanitize_text_field( wp_unslash( $_POST['external_uid'] ?? '' ) ),
				'channel'     => in_array( sanitize_key( wp_unslash( $_POST['channel'] ?? 'auto' ) ), [ 'auto', 'line', 'email' ], true )
					? sanitize_key( wp_unslash( $_POST['channel'] ?? 'auto' ) ) : 'auto',
				'service'     => sanitize_text_field( wp_unslash( $_POST['service'] ?? '' ) ),
				'source'      => 'manual',
				'send_email'  => ! empty( $_POST['send_email'] ),
				'delay_hours' => ! empty( $_POST['send_now'] ) ? 0 : (int) $this->settings()['delay_hours'],
				'force'           => ! empty( $_POST['force'] ),
				'idempotency_key' => sanitize_text_field( wp_unslash( $_POST['idempotency_key'] ?? '' ) ),
			]
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		set_transient( 'reviewcue_manual_result_' . get_current_user_id(), is_wp_error( $result ) ? [ 'error' => $result->get_error_message() ] : $result, 300 );
		$this->redirect_admin( 'manual' );
	}

	public function handle_generate_api_key(): void {
		$this->require_sensitive( 'reviewcue_generate_api_key' );
		$key = 'rc_' . wp_generate_password( 40, false );
		$s   = $this->settings();
		$s['api_key_hash'] = hash( 'sha256', $key );
		update_option( self::OPTION, $s, false );
		set_transient( 'reviewcue_new_api_key_' . get_current_user_id(), $key, 300 );
		$this->redirect_admin( 'api_key' );
	}

	public function handle_regenerate_webhook_secret(): void {
		$this->require_sensitive( 'reviewcue_regenerate_webhook_secret' );
		$s = $this->settings();
		$secret = wp_generate_password( 48, false );
		// Encrypted at rest; shown once via transient, never rendered
		// back from settings into HTML (Stage 4).
		$s['webhook_secret'] = $this->encrypt_secret( $secret );
		update_option( self::OPTION, $s, false );
		set_transient( 'reviewcue_new_webhook_secret_' . get_current_user_id(), $secret, 300 );
		$this->redirect_admin( 'webhook_secret' );
	}

	

	// ------------------------------------------------------------------
	// Quick-start wizard + SaaS admin tenant switcher
	// ------------------------------------------------------------------

	public function plan(): string {
		return ReviewCue_Entitlement::resolve( new ReviewCue_Config( $this->settings() ) )->plan();
	}

	
	/**
	 * Admin-view tenant: SaaS + manage_options may switch (stored in
	 * user meta, validated against the server-side allowlist every
	 * request); Free/Pro always single-store. Customer/REST/cron
	 * paths never use this — switching cannot mix tenant data.
	 */
	/** Free edition is single-store; admin view is always the store. */
	public function admin_tenant(): ReviewCue_Tenant_Context {
		return ReviewCue_Tenant_Context::single_store( 'admin' );
	}

	public function wizard_state( ?ReviewCue_Tenant_Context $tenant = null ): ReviewCue_Wizard_State {
		return new ReviewCue_Wizard_State( ( $tenant ?? $this->admin_tenant() )->tenant_id() );
	}

	/** @return array<string,mixed> Wizard progress incl. derived done. */
	public function wizard_progress( ?ReviewCue_Tenant_Context $tenant = null ): array {
		$tenant  = $tenant ?? $this->admin_tenant();
		$s       = $this->settings();
		$derived = [
			'google' => '' !== $this->google_url(),
			'test'   => false,
		];
		return $this->wizard_state( $tenant )->progress( $derived );
	}

	
	
	/** Step 2: confirm synced Google values, or save manual override. */
	public function handle_wizard_google(): void {
		$this->require_admin( 'reviewcue_wizard_google', 'wizard_google' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in require_admin().
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'manual';
		$raw_url = isset( $_POST['google_review_url'] ) ? esc_url_raw( wp_unslash( $_POST['google_review_url'] ) ) : '';
		$url     = reviewcue_validate_google_url( $raw_url );
		$place   = isset( $_POST['place_id'] ) ? sanitize_text_field( wp_unslash( $_POST['place_id'] ) ) : '';
		if ( '' !== $place && ! preg_match( '/^[A-Za-z0-9_-]{10,255}$/', $place ) ) {
			$place = '';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ( '' !== $raw_url && '' === $url ) || ( '' === $url && '' === $place ) ) {
			$this->redirect_admin( 'bad_google_url', 'wizard' );
		}
		$s = $this->settings();
		$s['google_review_url'] = $url;
		$s['place_id']          = $place;
		update_option( self::OPTION, $s, false );
		$this->wizard_state()->mark( 'google', false, 'manual' );
		$this->redirect_admin( 'wizard_google_saved', 'wizard' );
	}

	/**
	 * Step 3: test invite to self via the existing delivery path.
	 * Marked source=wizard_test (excluded from funnel/delivery
	 * stats). Explicit self-test overrides cooldown (force) but a
	 * global opt-out still blocks sending — the landing preview
	 * link is shown either way.
	 */
	public function handle_wizard_test_invite(): void {
		$this->require_admin( 'reviewcue_wizard_test_invite', 'wizard_test_invite' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in require_admin().
		$email = isset( $_POST['test_email'] ) ? sanitize_email( wp_unslash( $_POST['test_email'] ) ) : '';
		if ( '' === $email || ! is_email( $email ) ) {
			set_transient( 'reviewcue_wizard_test_result_' . get_current_user_id(), [ 'error' => '請輸入有效的 Email。' ], 300 );
			$this->redirect_admin( 'wizard_test', 'wizard' );
		}
		$result = $this->create_invite(
			[
				'name'        => '快速上線測試',
				'email'       => $email,
				'service'     => '快速上線測試',
				'source'      => 'wizard_test',
				'channel'     => 'email',
				'send_email'  => true,
				'delay_hours' => 0,
				'force'       => true,
			],
			$this->admin_tenant()
		);
		if ( is_wp_error( $result ) ) {
			$out = [ 'error' => $result->get_error_message() ];
		} elseif ( ! empty( $result['skipped'] ) ) {
			$out = [
				'error'   => 'opted_out' === (string) ( $result['reason'] ?? '' )
					? '此 Email 已全域退訂，測試信不會寄出（退訂不可強制覆寫）。請改用其他信箱，或用下方落地頁預覽。'
					: '測試邀請被略過：' . (string) ( $result['reason'] ?? '' ),
				'preview' => $this->invite_url( 'public' ),
			];
		} else {
			$out = [
				'invite_url' => (string) $result['invite_url'],
				'email'      => $email,
			];
			$this->wizard_state()->mark( 'test', false, 'sent' );
		}
		set_transient( 'reviewcue_wizard_test_result_' . get_current_user_id(), $out, 300 );
		$this->redirect_admin( 'wizard_test', 'wizard' );
	}

	/** Skip a step / dismiss / reset the wizard. */
	public function handle_wizard_step(): void {
		$this->require_admin( 'reviewcue_wizard_step', 'wizard_test_invite' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in require_admin().
		$op   = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( 'skip' === $op && in_array( $step, ReviewCue_Wizard_State::STEPS, true ) ) {
			$this->wizard_state()->mark( $step, true );
		} elseif ( 'dismiss' === $op ) {
			$this->wizard_state()->dismiss( true );
		} elseif ( 'reset' === $op ) {
			$this->wizard_state()->reset();
		}
		$this->redirect_admin( 'wizard_step', 'wizard' );
	}



	/** Daily retention cleanup (outbox/inbox/audit only; opt-out/consent never). */
	public function maybe_run_retention( bool $force = false ): array {
		$last = (int) get_option( 'reviewcue_retention_last_run', 0 );
		if ( ! $force && time() - $last < DAY_IN_SECONDS ) {
			return [];
		}
		update_option( 'reviewcue_retention_last_run', time(), false );
		$counts = ReviewCue_Maintenance::run_retention( $this->settings() );
		if ( array_sum( $counts ) > 0 ) {
			try {
				( new ReviewCue_Audit( $this->repository() ) )->record( 'retention.cleanup', 'system', 'retention', null, null, $counts );
			} catch ( Throwable $e ) { /* cleanup already done */ }
		}
		return $counts;
	}

	
	public function handle_maintenance(): void {
		$this->require_sensitive( 'reviewcue_maintenance' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in require_sensitive().
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		if ( 'retention_save' === $op ) {
			$s = $this->settings();
			foreach ( [ 'retention_outbox_days', 'retention_source_event_days', 'retention_audit_days' ] as $key ) {
				$s[ $key ] = max( 0, min( 3650, (int) sanitize_text_field( wp_unslash( $_POST[ $key ] ?? '0' ) ) ) );
			}
			update_option( self::OPTION, $s, false );
			set_transient( 'reviewcue_maintenance_result_' . get_current_user_id(), [ 'saved' => true ], 300 );
		} elseif ( 'retention_run' === $op ) {
			set_transient( 'reviewcue_maintenance_result_' . get_current_user_id(), [ 'counts' => $this->maybe_run_retention( true ) ], 300 );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$this->redirect_admin( 'maintenance_done', 'wizard' );
	}

	public function privacy_exporters( array $exporters ): array {
		$exporters['reviewcue'] = [
			'exporter_friendly_name' => 'ReviewCue 評價邀請',
			'callback'               => [ $this, 'privacy_export' ],
		];
		return $exporters;
	}

	/** @return array<string,mixed> */
	/**
	 * Stage 5: email_hash candidates across eras — legacy SHA-256 plus
	 * HMAC under every retained key version (migration recomputes
	 * email_hash to HMAC; export/erasure must keep working both sides
	 * of the cutpoint). Full new-table expansion is Stage 6.
	 *
	 * @return string[]
	 */
	private function email_hash_candidates( string $email ): array {
		$hashes = [ reviewcue_email_hash( $email ) ];
		try {
			$hashes = array_merge( $hashes, array_values( $this->crypto()->hashes_for( 'email', $email ) ) );
		} catch ( Throwable $e ) {
			// Legacy hash still applies.
		}
		return array_values( array_unique( array_filter( $hashes ) ) );
	}

	public function privacy_export( string $email, int $page = 1 ): array {
		// Stage 6: all 1.3.0 tables, tenant-scoped, dual hash versions.
		return $this->privacy_data()->export( $email, $page );
	}

	/** @param array<string,mixed> $erasers @return array<string,mixed> */
	public function privacy_erasers( array $erasers ): array {
		$erasers['reviewcue'] = [
			'eraser_friendly_name' => 'ReviewCue 評價邀請',
			'callback'             => [ $this, 'privacy_erase' ],
		];
		return $erasers;
	}

	/** @return array<string,mixed> */
	public function privacy_erase( string $email, int $page = 1 ): array {
		// Stage 6: erase across new tables; optouts/consent retained as
		// minimal hash (items_retained) so the person is not re-invited.
		$result = $this->privacy_data()->erase( $email );
		unset( $result['removed_rows'] );
		return $result;
	}
}

register_activation_hook( __FILE__, [ 'ReviewCue_Plugin', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'ReviewCue_Plugin', 'deactivate' ] );

$GLOBALS['reviewcue_plugin'] = new ReviewCue_Plugin();
