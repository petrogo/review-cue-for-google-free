<?php
/** Admin zones data layer, brand CSS variables, privacy
 * export/erasure, graded uninstall plan. Queries are
 * tenant-scoped; manual settings only.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Brand {

	/** @return array<string,string> zone slug => label */
	public static function zones(): array {
		return [
			'wizard'         => function_exists( '__' ) ? __( '快速上線', 'review-cue-for-google' ) : '快速上線',
			'overview'       => function_exists( '__' ) ? __( '總覽', 'review-cue-for-google' ) : '總覽',
			'invites'        => function_exists( '__' ) ? __( '邀請', 'review-cue-for-google' ) : '邀請',
			'reconciliation' => function_exists( '__' ) ? __( '待對帳', 'review-cue-for-google' ) : '待對帳',
			'reputation'     => function_exists( '__' ) ? __( '聲譽 Inbox', 'review-cue-for-google' ) : '聲譽 Inbox',
			'display'        => function_exists( '__' ) ? __( '展示', 'review-cue-for-google' ) : '展示',
			'settings'       => function_exists( '__' ) ? __( '設定', 'review-cue-for-google' ) : '設定',
		];
	}

	public static function font_size( array $settings ): int {
		// Spec: customer body text >= 17px; configurable upward (寬鬆).
		return max( 17, min( 28, (int) ( $settings['font_size_px'] ?? 17 ) ) );
	}

	/** Font preference => stack. */
	public static function font_family( array $settings ): string {
		$pref = strtolower( trim( (string) ( $settings['brand_font_preference'] ?? '' ) ) );
		return "system-ui,-apple-system,'PingFang TC','Microsoft JhengHei',sans-serif";
	}

	public static function color( string $value, string $fallback ): string {
		$value = trim( $value );
		return preg_match( '/^#[0-9a-fA-F]{3,8}$/', $value ) ? $value : $fallback;
	}

	/** @return array<string,string> CSS custom properties (brand reserved). */
	public static function css_variables( array $settings ): array {
		return [
			'--rc-primary' => self::color( (string) ( $settings['brand_primary_color'] ?? '' ), '#1a73e8' ),
			'--rc-accent'  => self::color( (string) ( $settings['brand_accent_color'] ?? '' ), '#f5a623' ),
			'--rc-bg'      => self::color( (string) ( $settings['brand_bg_color'] ?? '' ), '#f6f4f1' ),
			'--rc-text'    => self::color( (string) ( $settings['brand_text_color'] ?? '' ), '#26221f' ),
			'--rc-font-size' => self::font_size( $settings ) . 'px',
			'--rc-font-family' => self::font_family( $settings ),
		];
	}

	/**
	 * Brand + RWD stylesheet. Breakpoints: <640 / 640-1024 / >1024,
	 * shared by admin zones and customer pages (real-device check is
	 * still required at Release Gate).
	 */
	public static function css( array $settings, string $scope = '.reviewcue-admin' ): string {
		$vars = '';
		foreach ( self::css_variables( $settings ) as $name => $value ) {
			$vars .= $name . ':' . $value . ';';
		}
		return $scope . '{' . $vars . 'font-size:var(--rc-font-size);font-family:var(--rc-font-family);max-width:1200px}'
			. $scope . ' .rc-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px}'
			. $scope . ' .rc-card{background:#fff;border:1px solid #e2ddd5;border-radius:12px;padding:14px 18px;overflow-wrap:anywhere}'
			. $scope . ' .rc-table-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch}'
			. $scope . ' .rc-logo{max-height:48px;width:auto;max-width:100%}'
			. $scope . ' .nav-tab-wrapper{display:flex;flex-wrap:wrap;gap:2px}'
			. $scope . ' input[type=text],' . $scope . ' input[type=email],' . $scope . ' input[type=url],' . $scope . ' input[type=password],' . $scope . ' textarea,' . $scope . ' select{max-width:100%;box-sizing:border-box}'
			// Piano-key accordion: full-width keys, one section per key.
			. $scope . ' .rc-accordion{border:1px solid #e2ddd5;border-radius:12px;background:#fff;margin:12px 0;overflow:hidden}'
			. $scope . ' .rc-accordion>h2,' . $scope . ' .rc-accordion>h3{margin:0}'
			. $scope . ' .rc-accordion-btn{display:flex;justify-content:space-between;align-items:center;gap:12px;width:100%;min-height:52px;padding:14px 18px;background:#fbf9f6;border:0;border-bottom:1px solid #e2ddd5;font:inherit;font-weight:700;text-align:left;cursor:pointer;color:inherit}'
			. $scope . ' .rc-accordion-btn:focus-visible{outline:3px solid var(--rc-primary);outline-offset:-3px}'
			. $scope . ' .rc-accordion-btn .rc-acc-state{font-weight:400;color:#595959;white-space:nowrap}'
			. $scope . ' .rc-accordion-panel{padding:6px 18px 18px}'
			. $scope . ' .rc-accordion-panel[hidden]{display:none}'
			// RWD fix (Yun real-device): >=22px checkboxes, >=44px consent tap target, AA text.
			. $scope . ' input[type=checkbox]{width:22px;height:22px;min-width:22px;accent-color:var(--rc-primary);vertical-align:middle;cursor:pointer;margin:0 6px 0 0}'
			. $scope . ' .rc-consent{display:flex;align-items:center;gap:10px;min-height:44px;padding:8px 4px;cursor:pointer;color:#4f4a44}'
			. $scope . ' .description{color:#4f4a44}'
			. $scope . ' tr.rc-adv[hidden]{display:none}'
			// Wizard steps + checklist.
			. $scope . ' .rc-wizard-steps{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin:16px 0}'
			. $scope . ' .rc-wizard-step{background:#fff;border:1px solid #e2ddd5;border-radius:12px;padding:14px 18px}'
			. $scope . ' .rc-wizard-step.is-current{border-color:var(--rc-primary);box-shadow:0 0 0 1px var(--rc-primary)}'
			. $scope . ' .rc-wizard-step.is-done{border-color:#8a7a63;background:#fbf9f6}'
			. $scope . ' .rc-checklist{list-style:none;margin:8px 0;padding:0}'
			. $scope . ' .rc-checklist li{padding:6px 0}'
			. $scope . ' .rc-tenant-switcher{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:12px 0}'
			. '@media (max-width:639px){' . $scope . ' .rc-cards{grid-template-columns:repeat(2,1fr)}'
			. $scope . ' .rc-wizard-steps{grid-template-columns:1fr}'
			. $scope . ' table.widefat{font-size:14px}'
			. $scope . ' .form-table th,' . $scope . ' .form-table td{display:block;width:auto;padding:8px 0}'
			. $scope . ' input.regular-text,' . $scope . ' input.large-text,' . $scope . ' textarea.large-text{width:100%}'
			. $scope . ' .rc-accordion-panel{padding:6px 12px 14px}'
			. $scope . ' .button{min-height:44px}}'
			. '@media (min-width:640px) and (max-width:1024px){' . $scope . ' .rc-cards{grid-template-columns:repeat(3,1fr)}'
			. $scope . ' .rc-wizard-steps{grid-template-columns:repeat(3,1fr)}'
			. $scope . ' input.large-text,' . $scope . ' textarea.large-text{width:100%}}'
			. '@media (min-width:1025px){' . $scope . ' .rc-cards{grid-template-columns:repeat(auto-fill,minmax(170px,1fr))}}';
	}

	}

final class ReviewCue_Admin_Data {

	/** @var object wpdb-like */
	private $wpdb;
	private ReviewCue_Repository $repo;
	private ReviewCue_Crypto $crypto;
	private ReviewCue_Config $config;
	private ReviewCue_Audit $audit;

	public function __construct( $wpdb, ReviewCue_Repository $repo, ReviewCue_Crypto $crypto, ?ReviewCue_Config $config = null ) {
		$this->wpdb   = $wpdb;
		$this->repo   = $repo;
		$this->crypto = $crypto;
		$this->config = $config ?? new ReviewCue_Config();
		$this->audit  = new ReviewCue_Audit( $repo );
	}

	private function tenant_id(): int {
		return $this->repo->tenant()->tenant_id();
	}

	private function table( string $logical ): string {
		return $this->repo->table( $logical );
	}

	/** @param array<int,mixed> $args @return array<int,array<string,mixed>> */
	private function rows( string $sql, array $args = [] ): array {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Callers pass placeholder SQL interpolating only internal table/column names; all values are bound via prepare() here. Sniffs do not recognise $this->wpdb->prepare().
		$prepared = [] === $args ? $sql : $this->wpdb->prepare( $sql, ...$args );
		$rows     = $this->wpdb->get_results( $prepared, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		return is_array( $rows ) ? $rows : [];
	}

	/** @param array<int,mixed> $args */
	private function count( string $sql, array $args = [] ): int {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Callers pass placeholder SQL interpolating only internal table/column names; all values are bound via prepare() here. Sniffs do not recognise $this->wpdb->prepare().
		$prepared = [] === $args ? $sql : $this->wpdb->prepare( $sql, ...$args );
		return (int) $this->wpdb->get_var( $prepared );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	// ------------------------------------------------------------------
	// 總覽
	// ------------------------------------------------------------------

	/** @return array<string,mixed> 30-day funnel + alerts + health. */
	public function overview( int $days = 30 ): array {
		$since  = gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * 86400 );
		$funnel = $this->repo->invite_stats( $since );
		$health = $this->integration_health();
		return [
			'days'              => $days,
			'funnel'            => $funnel,
			'avg_rating'        => isset( $funnel['avg_rating'] ) && null !== $funnel['avg_rating'] ? round( (float) $funnel['avg_rating'], 2 ) : null,
			'low_rating_pending' => $this->low_rating_pending(),
			'integration_health' => $health,
			'alerts'            => [
				'backlog_due'    => $health['backlog']['count'],
				'dead_letter'    => $health['dead_letter'],
				'unknown'        => $health['unknown_attempts'],
				'needs_mapping'  => $health['needs_mapping'],
				'opened_without_delivered_confirmation' => $health['opened_without_delivered_confirmation'],
				'opened_unsent' => $this->repo->opened_unsent_count(),
			],
		];
	}

	/** Low ratings still awaiting handling (feedback + unreplied reviews). */
	public function low_rating_pending( int $limit = 20 ): array {
		$feedback = $this->rows(
			"SELECT f.*, i.service_name FROM {$this->table('feedback')} f LEFT JOIN {$this->table('invites')} i ON i.id = f.invite_id AND i.tenant_id = f.tenant_id WHERE f.tenant_id = %d AND f.rating IS NOT NULL AND f.rating <= 3 ORDER BY f.id DESC LIMIT %d",
			[ $this->tenant_id(), max( 1, $limit ) ]
		);
		$reviews = $this->rows(
			"SELECT * FROM {$this->table('reviews')} WHERE tenant_id = %d AND rating <= 3 AND (replied_at IS NULL OR replied_at = '') ORDER BY id DESC LIMIT %d",
			[ $this->tenant_id(), max( 1, $limit ) ]
		);
		return [ 'feedback' => $feedback, 'reviews' => $reviews, 'total' => count( $feedback ) + count( $reviews ) ];
	}

	/**
	 * Integration health counters.
	 *
	 * @return array<string,mixed>
	 */
	public function integration_health(): array {
		$by_status = [];
		foreach ( $this->rows( "SELECT source_system, status, COUNT(*) AS c FROM {$this->table('source_events')} WHERE tenant_id = %d GROUP BY source_system, status", [ $this->tenant_id() ] ) as $row ) {
			$by_status[ (string) $row['source_system'] ][ (string) $row['status'] ] = (int) $row['c'];
		}
		return [
			'source_events'              => $by_status,
			'checkout_scanned'           => 0,
			'checkout_without_bookcue_code' => 0,
			'checkout_without_code_ratio' => null,
			// Same scope as delivery_stats/reconciliation: test
			// invites excluded; needs_mapping = events + unbound invites.
			'needs_mapping'              => $this->count( "SELECT COUNT(*) FROM {$this->table('source_events')} WHERE tenant_id = %d AND status = 'needs_mapping'", [ $this->tenant_id() ] )
				+ $this->count( "SELECT COUNT(*) FROM {$this->table('invites')} WHERE tenant_id = %d AND source_validity = 'needs_mapping' AND source <> 'wizard_test'", [ $this->tenant_id() ] ),
			'dead_letter'                => $this->count( "SELECT COUNT(*) FROM {$this->table('delivery_jobs')} j LEFT JOIN {$this->table('invites')} i ON i.id = j.invite_id AND i.tenant_id = j.tenant_id WHERE j.tenant_id = %d AND j.status = 'dead' AND (i.source IS NULL OR i.source <> 'wizard_test')", [ $this->tenant_id() ] ),
			'unknown_attempts'           => $this->count( "SELECT COUNT(*) FROM {$this->table('delivery_attempts')} a LEFT JOIN {$this->table('invites')} i ON i.id = a.invite_id AND i.tenant_id = a.tenant_id WHERE a.tenant_id = %d AND a.state = 'unknown' AND (i.source IS NULL OR i.source <> 'wizard_test')", [ $this->tenant_id() ] ),
			'opened_without_delivered_confirmation' => $this->repo->opened_without_delivered_confirmation_count(),
			'backlog'                    => $this->repo->backlog( gmdate( 'Y-m-d H:i:s' ) ),
		];
	}

	// ------------------------------------------------------------------
	// 邀請
	// ------------------------------------------------------------------

	/** @return array<int,array<string,mixed>> Recent invites (raw; renderer hydrates+masks). */
	public function invites_list( int $limit = 50 ): array {
		return $this->rows(
			"SELECT * FROM {$this->table('invites')} WHERE tenant_id = %d ORDER BY id DESC LIMIT %d",
			[ $this->tenant_id(), max( 1, min( 200, $limit ) ) ]
		);
	}

	/** Seven-axis status + jobs/attempts/feedback/audit timeline. */
	public function invite_timeline( int $invite_id ): array {
		$invite = $this->repo->find_invite( $invite_id );
		if ( null === $invite ) {
			return [ 'invite' => null, 'axes' => [], 'events' => [] ];
		}
		$axes = [];
		foreach ( [ 'invite_status', 'delivery_status', 'reminder_status', 'feedback_status', 'consent_status', 'source_validity', 'engagement_status' ] as $axis ) {
			$axes[ $axis ] = (string) ( $invite[ $axis ] ?? '' );
		}
		$events = [];
		foreach ( [ 'created_at' => '建立', 'scheduled_at' => '排程', 'sent_at' => '寄出（已接受）', 'delivery_confirmed_at' => '送達確認', 'opened_at' => '開啟', 'clicked_google_at' => 'Google 點擊', 'feedback_at' => '私下回饋', 'reminder_sent_at' => '提醒寄出', 'optout_at' => '退訂', 'expires_at' => '到期' ] as $field => $label ) {
			if ( ! empty( $invite[ $field ] ) ) {
				$events[] = [ 'at' => (string) $invite[ $field ], 'label' => $label ];
			}
		}
		foreach ( $this->repo->attempts_for_invite( $invite_id ) as $attempt ) {
			$events[] = [ 'at' => (string) ( $attempt['created_at'] ?? '' ), 'label' => '派送 ' . (string) $attempt['channel'] . ' / ' . (string) $attempt['state'] ];
		}
		foreach ( $this->rows( "SELECT action, created_at FROM {$this->table('audit_logs')} WHERE tenant_id = %d AND entity_type = 'invite' AND entity_id = %s ORDER BY id ASC", [ $this->tenant_id(), (string) $invite_id ] ) as $log ) {
			$events[] = [ 'at' => (string) $log['created_at'], 'label' => '稽核 ' . (string) $log['action'] ];
		}
		usort( $events, static fn( $a, $b ) => strcmp( (string) $a['at'], (string) $b['at'] ) );
		return [ 'invite' => $invite, 'axes' => $axes, 'events' => $events, 'jobs' => $this->repo->jobs_for_invite( $invite_id ) ];
	}

	/** Cancel an unsent invite + suppress queued jobs. Sent = refused. */
	public function cancel_invite( int $invite_id, string $actor = 'admin' ): array {
		$invite = $this->repo->find_invite( $invite_id );
		if ( null === $invite ) {
			return [ 'ok' => false, 'error' => 'invite_missing' ];
		}
		if ( ! empty( $invite['sent_at'] ) || 'sent' === (string) ( $invite['invite_status'] ?? '' ) ) {
			return [ 'ok' => false, 'error' => 'already_sent' ];
		}
		$this->repo->update_invite_fields( $invite_id, [
			'invite_status'   => 'cancelled',
			'reminder_status' => 'stopped',
			'status'          => 'cancelled',
		] );
		$suppressed = $this->repo->suppress_queued_jobs( $invite_id );
		$this->audit->record( 'invite.cancelled', 'invite', (string) $invite_id, null, null, [ 'actor' => $actor, 'suppressed_jobs' => $suppressed ] );
		return [ 'ok' => true, 'suppressed_jobs' => $suppressed ];
	}

	// ------------------------------------------------------------------
	// 待對帳
	// ------------------------------------------------------------------

	/** @return array<string,array<int,array<string,mixed>>> */
	public function reconciliation_lists( int $limit = 50 ): array {
		$limit = max( 1, min( 200, $limit ) );
		return [
			'needs_mapping' => $this->repo->needs_mapping_events( $limit ),
			'needs_mapping_invites' => $this->rows( "SELECT * FROM {$this->table('invites')} WHERE tenant_id = %d AND source_validity = 'needs_mapping' AND source <> 'wizard_test' ORDER BY id DESC LIMIT %d", [ $this->tenant_id(), $limit ] ),
			'unknown'       => $this->rows( "SELECT a.* FROM {$this->table('delivery_attempts')} a LEFT JOIN {$this->table('invites')} i ON i.id = a.invite_id AND i.tenant_id = a.tenant_id WHERE a.tenant_id = %d AND a.state = 'unknown' AND (i.source IS NULL OR i.source <> 'wizard_test') ORDER BY a.id DESC LIMIT %d", [ $this->tenant_id(), $limit ] ),
			'opened_without_delivered' => $this->repo->opened_without_delivered_confirmation_invites( $limit ),
			'opened_unsent' => $this->repo->opened_unsent_invites( $limit ),
			'dead_letter'   => $this->rows( "SELECT j.* FROM {$this->table('delivery_jobs')} j LEFT JOIN {$this->table('invites')} i ON i.id = j.invite_id AND i.tenant_id = j.tenant_id WHERE j.tenant_id = %d AND j.status = 'dead' AND (i.source IS NULL OR i.source <> 'wizard_test') ORDER BY j.id DESC LIMIT %d", [ $this->tenant_id(), $limit ] ),
		];
	}

	/** Manual resolution of a needs_mapping event (dismiss / mark processed). */
	public function resolve_needs_mapping( int $event_id, string $action, string $actor = 'admin' ): array {
		if ( ! in_array( $action, [ 'dismiss', 'mark_processed' ], true ) ) {
			return [ 'ok' => false, 'error' => 'bad_action' ];
		}
		$to = 'dismiss' === $action ? 'dismissed' : 'processed';
		if ( 'processed' === $to ) {
			// State machine: needs_mapping -> processing -> processed.
			$this->repo->update_source_event_result( $event_id, 'needs_mapping', 'processing', 'manual_resolution', null, null );
		}
		$ok = $this->repo->update_source_event_result(
			$event_id,
			'processed' === $to ? 'processing' : 'needs_mapping',
			$to,
			'manual_' . $action,
			[ 'ok' => true, 'manual_resolution' => $action, 'actor' => $actor ],
			null
		);
		if ( $ok ) {
			$this->audit->record( 'reconciliation.needs_mapping_' . $action, 'source_event', (string) $event_id, null, null, [ 'actor' => $actor ] );
		}
		return [ 'ok' => $ok, 'error' => $ok ? '' : 'not_in_needs_mapping' ];
	}

	/** Manual resolution of an unbound needs_mapping invite. */
	public function resolve_needs_mapping_invite( int $invite_id, string $action, string $actor = 'admin' ): array {
		if ( ! in_array( $action, [ 'mark_processed', 'dismiss' ], true ) ) {
			return [ 'ok' => false, 'error' => 'bad_action' ];
		}
		$invite = $this->repo->find_invite( $invite_id );
		if ( null === $invite || 'needs_mapping' !== (string) ( $invite['source_validity'] ?? '' ) ) {
			return [ 'ok' => false, 'error' => 'not_in_needs_mapping' ];
		}
		// mark_processed = binding fixed (valid); dismiss = invalid.
		$this->repo->update_invite_fields( $invite_id, [ 'source_validity' => 'mark_processed' === $action ? 'valid' : 'invalid' ] );
		$this->audit->record( 'reconciliation.needs_mapping_invite_' . $action, 'invite', (string) $invite_id, null, null, [ 'actor' => $actor ] );
		return [ 'ok' => true, 'error' => '' ];
	}

	/** Manual verdict for an unknown attempt (evidence = human decision). */
	public function resolve_unknown_attempt( int $attempt_id, string $verdict, string $actor = 'admin' ): array {
		if ( ! in_array( $verdict, [ 'failed', 'delivered', 'accepted' ], true ) ) {
			return [ 'ok' => false, 'error' => 'bad_verdict' ];
		}
		$attempt = $this->repo->find_attempt_by_id( $attempt_id );
		if ( null === $attempt || 'unknown' !== (string) $attempt['state'] ) {
			return [ 'ok' => false, 'error' => 'not_unknown' ];
		}
		$ok = $this->repo->transition_attempt( $attempt_id, 'unknown', $verdict, [ 'error_code' => 'manual_' . $verdict ], [ 'evidence' => true ] );
		if ( $ok ) {
			$this->repo->update_invite_fields( (int) $attempt['invite_id'], [ 'delivery_status' => $verdict ] );
			$this->audit->record( 'reconciliation.unknown_' . $verdict, 'delivery_attempt', (string) $attempt_id, null, null, [ 'actor' => $actor, 'invite_id' => (int) $attempt['invite_id'] ] );
		}
		return [ 'ok' => $ok, 'error' => $ok ? '' : 'transition_refused' ];
	}

	/** Requeue a dead-letter job (authorised manual retry). */
	public function retry_dead_job( int $job_id, string $actor = 'admin' ): array {
		$job = $this->repo->find_job_by_id( $job_id );
		if ( null === $job || 'dead' !== (string) $job['status'] ) {
			return [ 'ok' => false, 'error' => 'not_dead' ];
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Values bound via prepare() placeholders; only the internal allowlisted table name is interpolated. Sniffs do not recognise $this->wpdb->prepare().
		$affected = $this->wpdb->query( $this->wpdb->prepare(
			"UPDATE {$this->table('delivery_jobs')} SET status = 'queued', run_at = %s, version = version + 1, last_error = '' WHERE tenant_id = %d AND id = %d AND status = 'dead'",
			gmdate( 'Y-m-d H:i:s' ),
			$this->tenant_id(),
			$job_id
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ok = 1 === (int) $affected;
		if ( $ok ) {
			$this->audit->record( 'reconciliation.dead_letter_retry', 'delivery_job', (string) $job_id, null, null, [ 'actor' => $actor, 'invite_id' => (int) $job['invite_id'] ] );
		}
		return [ 'ok' => $ok, 'error' => $ok ? '' : 'retry_refused' ];
	}

	// ------------------------------------------------------------------
	// 聲譽 Inbox
	// ------------------------------------------------------------------

	/** Private feedback + Google reviews; AI reply draft is a placeholder. */
	public function reputation_inbox( int $limit = 30 ): array {
		$limit = max( 1, min( 100, $limit ) );
		return [
			'feedback'       => $this->rows( "SELECT f.*, i.service_name FROM {$this->table('feedback')} f LEFT JOIN {$this->table('invites')} i ON i.id = f.invite_id AND i.tenant_id = f.tenant_id WHERE f.tenant_id = %d ORDER BY f.id DESC LIMIT %d", [ $this->tenant_id(), $limit ] ),
			'reviews'        => $this->rows( "SELECT * FROM {$this->table('reviews')} WHERE tenant_id = %d ORDER BY published_at DESC, id DESC LIMIT %d", [ $this->tenant_id(), $limit ] ),
			'ai_reply_draft' => [ 'status' => 'deferred', 'note' => 'AI 回覆草稿延後（1.3.0 不實作）；請用人工回覆。' ],
		];
	}
}

/**
 * Privacy exporter/eraser over all 1.3.0 tables (tenant-scoped, dual
 * hash versions + legacy SHA-256). Erasure keeps optouts/consent as
 * minimal hash only (退訂保留協調) and reports items_retained.
 */
final class ReviewCue_Privacy_Data {

	/** @var object wpdb-like */
	private $wpdb;
	private int $tenant_id;
	private ReviewCue_Crypto $crypto;
	/** @var null|callable(array):array */
	private $hydrate;

	public function __construct( $wpdb, int $tenant_id, ReviewCue_Crypto $crypto, ?callable $hydrate = null ) {
		$this->wpdb      = $wpdb;
		$this->tenant_id = $tenant_id;
		$this->crypto    = $crypto;
		$this->hydrate   = $hydrate;
	}

	private function table( string $logical ): string {
		return ReviewCue_Schema::table_name( $this->wpdb->prefix, $logical );
	}

	/** @return string[] legacy SHA-256 + every retained HMAC version */
	public function email_hash_candidates( string $email ): array {
		$hashes = [ hash( 'sha256', strtolower( trim( $email ) ) ) ];
		try {
			$hashes = array_merge( $hashes, array_values( $this->crypto->hashes_for( 'email', $email ) ) );
		} catch ( Throwable $e ) {
			// Legacy hash still applies.
		}
		return array_values( array_unique( array_filter( $hashes ) ) );
	}

	/** @return array<int,array<string,mixed>> invites for the email identity */
	private function invites_for( array $hashes ): array {
		$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Values bound via prepare() placeholders; only the internal table name and a generated %s placeholder list are interpolated (placeholder/arg counts match at runtime). Sniffs do not recognise $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare( "SELECT * FROM {$this->table('invites')} WHERE tenant_id = %d AND email_hash IN ({$placeholders}) ORDER BY id ASC", $this->tenant_id, ...$hashes ),
			defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A'
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return is_array( $rows ) ? $rows : [];
	}

	/** @param int[] $ids @return string placeholders */
	private static function in_list( array $ids ): string {
		return implode( ',', array_map( 'intval', $ids ) );
	}

	/** WP privacy exporter payload (all new tables). */
	public function export( string $email, int $page = 1 ): array {
		$hashes  = $this->email_hash_candidates( $email );
		$invites = $this->invites_for( $hashes );
		$data    = [];
		$add     = static function ( string $group, string $label, string $item_id, array $fields ) use ( &$data ): void {
			$rows = [];
			foreach ( $fields as $name => $value ) {
				$rows[] = [ 'name' => $name, 'value' => null === $value ? '' : (string) $value ];
			}
			$data[] = [ 'group_id' => $group, 'group_label' => $label, 'item_id' => $item_id, 'data' => $rows ];
		};
		$invite_ids = [];
		$canonicals = [];
		foreach ( $invites as $row ) {
			$invite_ids[] = (int) $row['id'];
			if ( ! empty( $row['canonical_service_id'] ) ) {
				$canonicals[] = (string) $row['canonical_service_id'];
			}
			$hydrated = null !== $this->hydrate ? ( $this->hydrate )( $row ) : $row;
			$add( 'reviewcue', 'ReviewCue 評價邀請', 'reviewcue-invite-' . (int) $row['id'], [
				'姓名' => $hydrated['contact_name'] ?? '', 'Email' => $hydrated['email'] ?? '',
				'電話' => $hydrated['phone'] ?? '', '服務' => $row['service_name'] ?? '',
				'來源' => $row['source'] ?? '', '狀態' => $row['invite_status'] ?? $row['status'] ?? '',
				'星等' => $row['rating'] ?? '', '私下回饋' => $row['feedback_text'] ?? '',
				'建立時間' => $row['created_at'] ?? '',
			] );
		}
		if ( [] !== $invite_ids ) {
			$in = self::in_list( $invite_ids );
			foreach ( [
				'feedback'          => [ 'ReviewCue 私下回饋', [ 'rating' => '星等', 'feedback_text' => '回饋內容', 'created_at' => '時間' ] ],
				'delivery_jobs'     => [ 'ReviewCue 派送工作', [ 'job_type' => '類型', 'channel' => '通道', 'status' => '狀態', 'created_at' => '時間' ] ],
				'delivery_attempts' => [ 'ReviewCue 派送嘗試', [ 'channel' => '通道', 'state' => '狀態', 'provider' => '供應商', 'created_at' => '時間' ] ],
				'source_events'     => [ 'ReviewCue 來源事件', [ 'source_system' => '來源', 'event_type' => '事件', 'status' => '狀態', 'received_at' => '時間' ] ],
				'manual_idempotency' => [ 'ReviewCue 手動邀請冪等紀錄', [ 'created_at' => '時間' ] ],
			] as $logical => [ $label, $fields ] ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Tenant value bound via prepare() placeholder; interpolated IN list contains only (int)-cast IDs and the internal allowlisted table name. Sniffs do not recognise $this->wpdb->prepare().
				$rows = $this->wpdb->get_results( $this->wpdb->prepare( "SELECT * FROM {$this->table($logical)} WHERE tenant_id = %d AND invite_id IN ({$in}) ORDER BY id ASC", $this->tenant_id ), defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
				foreach ( is_array( $rows ) ? $rows : [] as $row ) {
					$picked = [];
					foreach ( $fields as $col => $name ) {
						$picked[ $name ] = $row[ $col ] ?? '';
					}
					$add( 'reviewcue', $label, 'reviewcue-' . $logical . '-' . (int) $row['id'], $picked );
				}
			}
			// Audit rows about these invites (entity reference only).
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Tenant value bound via prepare() placeholder; interpolated IN list contains only quoted (int)-cast IDs and the internal table name. Sniffs do not recognise $this->wpdb->prepare().
			$rows = $this->wpdb->get_results( $this->wpdb->prepare( "SELECT * FROM {$this->table('audit_logs')} WHERE tenant_id = %d AND entity_type = 'invite' AND entity_id IN (" . implode( ',', array_map( static fn( $id ) => "'" . (int) $id . "'", $invite_ids ) ) . ') ORDER BY id ASC', $this->tenant_id ), defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				$add( 'reviewcue', 'ReviewCue 稽核紀錄', 'reviewcue-audit-' . (int) $row['id'], [ '動作' => $row['action'] ?? '', '時間' => $row['created_at'] ?? '' ] );
			}
		}
		if ( [] !== $canonicals ) {
			$placeholders = implode( ',', array_fill( 0, count( $canonicals ), '%s' ) );
			foreach ( [ 'canonical_services', 'source_mappings' ] as $logical ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Values bound via prepare() placeholders; only the internal table name and a generated %s placeholder list are interpolated (placeholder/arg counts match at runtime). Sniffs do not recognise $this->wpdb->prepare().
				$rows = $this->wpdb->get_results( $this->wpdb->prepare( "SELECT * FROM {$this->table($logical)} WHERE tenant_id = %d AND canonical_service_id IN ({$placeholders}) ORDER BY id ASC", $this->tenant_id, ...$canonicals ), defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
				foreach ( is_array( $rows ) ? $rows : [] as $row ) {
					$add( 'reviewcue', 'ReviewCue 服務對應', 'reviewcue-' . $logical . '-' . (int) $row['id'], [ 'Canonical' => $row['canonical_service_id'] ?? '', '服務' => $row['service_name'] ?? ( $row['source_system'] ?? '' ) ] );
				}
			}
		}
		// Optouts + consent (identity hashes, all retained versions).
		$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		foreach ( [ 'optouts' => 'ReviewCue 退訂紀錄', 'consent_records' => 'ReviewCue 同意紀錄' ] as $logical => $label ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Values bound via prepare() placeholders; only the internal table name and a generated %s placeholder list are interpolated (placeholder/arg counts match at runtime). Sniffs do not recognise $this->wpdb->prepare().
			$rows = $this->wpdb->get_results( $this->wpdb->prepare( "SELECT * FROM {$this->table($logical)} WHERE tenant_id = %d AND identity_hash IN ({$placeholders}) ORDER BY id ASC", $this->tenant_id, ...$hashes ), defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				$add( 'reviewcue', $label, 'reviewcue-' . $logical . '-' . (int) $row['id'], [ '範圍' => $row['scope'] ?? '', '狀態' => $row['consent_status'] ?? 'opted_out', '時間' => $row['created_at'] ?? '' ] );
			}
		}
		return [ 'data' => $data, 'done' => true ];
	}

	/**
	 * Erasure: delete personal rows across new tables; retain optouts /
	 * consent as minimal hash so the person is never re-invited.
	 */
	public function erase( string $email ): array {
		$hashes  = $this->email_hash_candidates( $email );
		$invites = $this->invites_for( $hashes );
		$ids     = array_map( static fn( $r ) => (int) $r['id'], $invites );
		$canonicals = array_values( array_filter( array_map( static fn( $r ) => (string) ( $r['canonical_service_id'] ?? '' ), $invites ) ) );
		$removed = 0;
		if ( [] !== $ids ) {
			$in = self::in_list( $ids );
			foreach ( [ 'feedback', 'delivery_attempts', 'delivery_jobs', 'source_events', 'manual_idempotency' ] as $logical ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Tenant value bound via prepare() placeholder; interpolated IN list contains only (int)-cast IDs and the internal allowlisted table name. Sniffs do not recognise $this->wpdb->prepare().
				$removed += (int) $this->wpdb->query( $this->wpdb->prepare( "DELETE FROM {$this->table($logical)} WHERE tenant_id = %d AND invite_id IN ({$in})", $this->tenant_id ) );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Tenant value bound via prepare() placeholder; interpolated IN list contains only quoted (int)-cast IDs and the internal table name. Sniffs do not recognise $this->wpdb->prepare().
			$removed += (int) $this->wpdb->query( $this->wpdb->prepare( "DELETE FROM {$this->table('outbox_events')} WHERE tenant_id = %d AND aggregate_type = 'invite' AND aggregate_id IN (" . implode( ',', array_map( static fn( $id ) => "'" . (int) $id . "'", $ids ) ) . ')', $this->tenant_id ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Tenant value bound via prepare() placeholder; interpolated IN list contains only quoted (int)-cast IDs and the internal table name. Sniffs do not recognise $this->wpdb->prepare().
			$removed += (int) $this->wpdb->query( $this->wpdb->prepare( "DELETE FROM {$this->table('audit_logs')} WHERE tenant_id = %d AND entity_type = 'invite' AND entity_id IN (" . implode( ',', array_map( static fn( $id ) => "'" . (int) $id . "'", $ids ) ) . ')', $this->tenant_id ) );
			$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Values bound via prepare() placeholders; only the internal table name and a generated %s placeholder list are interpolated (placeholder/arg counts match at runtime). Sniffs do not recognise $this->wpdb->prepare().
			$removed += (int) $this->wpdb->query( $this->wpdb->prepare( "DELETE FROM {$this->table('invites')} WHERE tenant_id = %d AND email_hash IN ({$placeholders})", $this->tenant_id, ...$hashes ) );
		}
		if ( [] !== $canonicals ) {
			$placeholders = implode( ',', array_fill( 0, count( $canonicals ), '%s' ) );
			foreach ( [ 'source_mappings', 'canonical_services' ] as $logical ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Values bound via prepare() placeholders; only the internal table name and a generated %s placeholder list are interpolated (placeholder/arg counts match at runtime). Sniffs do not recognise $this->wpdb->prepare().
				$removed += (int) $this->wpdb->query( $this->wpdb->prepare( "DELETE FROM {$this->table($logical)} WHERE tenant_id = %d AND canonical_service_id IN ({$placeholders})", $this->tenant_id, ...$canonicals ) );
			}
		}
		$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Values bound via prepare() placeholders; only the internal table name and a generated %s placeholder list are interpolated (placeholder/arg counts match at runtime). Sniffs do not recognise $this->wpdb->prepare().
		$retained = (int) $this->wpdb->get_var( $this->wpdb->prepare( "SELECT COUNT(*) FROM {$this->table('optouts')} WHERE tenant_id = %d AND identity_hash IN ({$placeholders})", $this->tenant_id, ...$hashes ) )
			+ (int) $this->wpdb->get_var( $this->wpdb->prepare( "SELECT COUNT(*) FROM {$this->table('consent_records')} WHERE tenant_id = %d AND identity_hash IN ({$placeholders})", $this->tenant_id, ...$hashes ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return [
			'items_removed'  => $removed > 0,
			'removed_rows'   => $removed,
			'items_retained' => $retained > 0,
			'messages'       => $retained > 0 ? [ '退訂／同意紀錄以最小化 hash 保留，避免再次邀請。' ] : [],
			'done'           => true,
		];
	}
}

/**
 * Graded uninstall (停用/移除/刪資料/匯出分開): default 'keep' drops
 * nothing and keeps optouts; 'delete_data' drops data tables but keeps
 * optouts + consent; 'delete_all' is the only mode that removes them.
 */
final class ReviewCue_Uninstall_Plan {

	public const MODES = [ 'keep', 'delete_data', 'delete_all' ];
	public const KEPT_TABLES = [ 'optouts', 'consent_records' ];

	public static function normalise_mode( string $mode ): string {
		$mode = strtolower( trim( $mode ) );
		return in_array( $mode, self::MODES, true ) ? $mode : 'keep';
	}

	/** @return string[] logical tables to drop for the mode */
	public static function tables_to_drop( string $mode ): array {
		$mode = self::normalise_mode( $mode );
		if ( 'keep' === $mode ) {
			return [];
		}
		$all = array_keys( ReviewCue_Schema::TABLES );
		return 'delete_all' === $mode ? $all : array_values( array_diff( $all, self::KEPT_TABLES ) );
	}

	/** @return string[] options to delete for the mode */
	public static function options_to_delete( string $mode ): array {
		return 'keep' === self::normalise_mode( $mode )
			? []
			: [ 'reviewcue_settings', 'reviewcue_db_version', 'reviewcue_schema_version', 'reviewcue_uninstall_mode' ];
	}
}
