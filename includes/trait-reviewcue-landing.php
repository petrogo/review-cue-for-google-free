<?php
/** Landing page. Extracted from main file (Gemini review 2026-12-28), no behaviour change.
 * @package ReviewCue
 */
declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) { exit; }
trait ReviewCue_Landing_Trait {
	public function register_shortcode(): void {
		add_shortcode( 'reviewcue', [ $this, 'shortcode']);
	}

	/** @param array<string,string>|string $atts */
	public function shortcode( $atts): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only token lookup.
		$token = reviewcue_landing_query_token( isset( $_GET ) && is_array( $_GET ) ? wp_unslash( $_GET ) : [], 'invite' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only token lookup, legacy rc alias accepted.
		$token = '' !== $token ? sanitize_text_field( $token ) : 'public';
		$invite = 'public' === $token? null: $this->get_invite_by_token( $token);
		return $this->render_card( $invite, $token, '');
	}

	/**
	 * Customer-facing entry (template_redirect). Stage 4 rules:
	 * - GET landing never writes opened_at (JS beacon only) and never
	 *   executes opt-out (confirmation page; POST + nonce executes).
	 * - Invalid/expired/unknown tokens share one unified error page.
	 * - Every response carries Referrer-Policy/Cache-Control headers
	 *   and is rate-limited per IP (configurable, loose defaults).
	 */
	public function handle_landing(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Token links from email/LINE; state-changing POSTs verify their own nonce below.
		$params = isset( $_GET ) && is_array( $_GET ) ? wp_unslash( $_GET ) : [];
		// Legacy links already sent as /review/?rc=TOKEN must open
		// even though no review page exists (Yun 2027-01-01 P0):
		// template_redirect runs before the 404 template, so
		// accepting the rc* aliases here turns the 404 into the
		// landing page. Canonical links stay root + reviewcue_*.
		$request_path = isset( $_SERVER['REQUEST_URI'] )
			? (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '/';
		$legacy_path = reviewcue_is_legacy_review_path( $request_path );
		$go     = sanitize_text_field( reviewcue_landing_query_token( $params, 'go' ) );
		$optout = sanitize_text_field( reviewcue_landing_query_token( $params, 'optout' ) );
		$beacon = sanitize_text_field( reviewcue_landing_query_token( $params, 'beacon' ) );
		$token  = sanitize_text_field( reviewcue_landing_query_token( $params, 'invite' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';

		// The short rc* aliases are generic names other code may
		// use: outside the legacy /review path, an alias token is
		// only ours when it resolves to an invite (or 'public').
		// Unresolved aliases elsewhere fall through to WordPress
		// untouched instead of hijacking the page.
		foreach ( [ 'go' => $go, 'optout' => $optout, 'beacon' => $beacon ] as $kind => $value ) {
			if ( '' !== $value && ! $legacy_path && reviewcue_landing_alias_only( $params, $kind )
				&& null === $this->get_invite_by_token( $value ) ) {
				$$kind = '';
			}
		}

		if ( '' !== $beacon ) {
			$this->handle_beacon( $beacon, $method );
		}
		if ( '' !== $go ) {
			$this->handle_google_click( $go );
		}
		if ( '' !== $optout ) {
			$this->handle_optout( $optout, $method );
		}
		if ( '' === $token ) {
			return;
		}
		$invite = 'public' === $token ? null : $this->get_invite_by_token( $token );
		if ( null === $invite && ! $legacy_path
			&& reviewcue_landing_alias_only( $params, 'invite' ) ) {
			return; // Someone else's ?rc= — not our landing link.
		}
		if ( 'public' === $token && empty( $this->settings()['allow_public'] ) ) {
			return;
		}
		if ( ! $this->public_rate_ok( 'public_landing', 'rate_limit_public_landing' ) ) {
			$this->render_unified_error( 429 );
		}

		$message = '';
		if ( 'POST' === $method && isset( $_POST['reviewcue_feedback'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in handle_feedback_post().
			$message = $this->handle_feedback_post( $invite, $token );
			if ( null !== $invite ) {
				$invite = $this->get_invite( (int) $invite['id'], $this->tenant_for_invite( $invite ) ) ?? $invite;
			}
		}
		// NOTE: no opened_at write on GET — prefetch/mail scanners and
		// preview bots must not count as opens (JS beacon only).
		$this->render_standalone( $invite, $token, $message );
	}

	/**
	 * JS beacon: the only path that records opened_at. POST only
	 * (navigator.sendBeacon / fetch keepalive); a GET here is a no-op.
	 * Response is identical for valid/invalid tokens (no existence leak).
	 */
	private function handle_beacon( string $token, string $method ): void {
		$this->send_customer_headers();
		if ( 'POST' === $method && $this->public_rate_ok( 'public_beacon', 'rate_limit_public_beacon' ) ) {
			$invite = 'public' === $token ? null : $this->get_invite_by_token( $token );
			$this->customer( $this->tenant_for_invite( $invite ) )->mark_opened( $invite, time() );
		}
		status_header( 204 );
		exit;
	}

	/**
	 * Google redirect. Destination is re-validated against the Google
	 * host allowlist at redirect time (never an open redirect, even if
	 * settings were tampered with). Invalid/expired tokens redirect
	 * to the same place without recording a click, so validity is not
	 * leaked; an unconfigured shop gets the unified error.
	 */
	private function handle_google_click( string $token ): void {
		$this->send_customer_headers();
		$invite = 'public' === $token ? null : $this->get_invite_by_token( $token );
		$google = reviewcue_validate_google_url( $this->google_url( $this->tenant_for_invite( $invite ) ) );
		if ( '' === $google ) {
			$this->render_unified_error( 200 );
		}
		if ( $this->public_rate_ok( 'public_click', 'rate_limit_public_click' ) && 'public' !== $token ) {
			if ( $this->customer( $this->tenant_for_invite( $invite ) )->mark_google_click( $invite, time() ) && null !== $invite ) {
				do_action( 'reviewcue_google_clicked', $invite );
			}
		}
		// External Google destination, allowlist-validated above.
		wp_redirect( $google, 302 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Opt-out: GET renders a confirmation page and NEVER executes
	 * (mail scanners / link previewers follow GET links). Only a
	 * nonce-verified POST confirmation executes, with scope choice
	 * line/email/global (global default and wins). The email opt-out
	 * link points here, i.e. at the confirmation page.
	 */
	private function handle_optout( string $token, string $method ): void {
		$this->send_customer_headers();
		if ( ! $this->public_rate_ok( 'public_optout', 'rate_limit_public_optout' ) ) {
			$this->render_unified_error( 429 );
		}
		$invite  = $this->get_invite_by_token( $token );
		$shop    = $this->shop_name_for( $invite );
		$model   = $this->customer( $this->tenant_for_invite( $invite ) )->optout_confirmation_model( $invite, $shop, time() );
		$done    = false;
		$scope   = 'global';

		if ( 'POST' === $method && isset( $_POST['reviewcue_optout_confirm'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified immediately below.
			if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'reviewcue_optout_' . $token ) ) {
				$this->render_unified_error( 200 );
			}
			$scope = isset( $_POST['optout_scope'] ) ? sanitize_key( wp_unslash( $_POST['optout_scope'] ) ) : 'global'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
			$result = $this->customer( $this->tenant_for_invite( $invite ) )->execute_optout( $invite, $scope, 'landing', time() );
			if ( 'opted_out' !== $result['outcome'] ) {
				$this->render_unified_error( 200 );
			}
			$scope = $result['scope'];
			$done  = true;
			do_action( 'reviewcue_customer_optout', $scope, $invite );
		}

		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( $shop ) . '</title></head>';
		echo '<body style="font-family:system-ui,-apple-system,sans-serif;padding:48px 20px;text-align:center;color:#222">';
		if ( $done ) {
			echo '<h1 style="font-size:22px">已取消訂閱</h1><p>您將不會再收到 ' . esc_html( $shop ) . ' 的評價邀請。謝謝您。</p>';
		} elseif ( 'confirm' === $model['state'] ) {
			echo '<h1 style="font-size:22px">取消訂閱評價邀請？</h1>';
			echo '<p>按下確認後，' . esc_html( $shop ) . ' 將不再寄送評價邀請給您。</p>';
			echo '<form method="post" style="display:inline-block;text-align:left">';
			wp_nonce_field( 'reviewcue_optout_' . $token );
			echo '<input type="hidden" name="reviewcue_optout_confirm" value="1">';
			echo '<label style="display:block;margin:8px 0"><input type="radio" name="optout_scope" value="global" checked> 全部停止（Email 與 LINE）</label>';
			echo '<label style="display:block;margin:8px 0"><input type="radio" name="optout_scope" value="email"> 只停止 Email</label>';
			echo '<label style="display:block;margin:8px 0"><input type="radio" name="optout_scope" value="line"> 只停止 LINE</label>';
			echo '<button type="submit" style="background:#26221f;color:#fff;border:0;border-radius:12px;padding:14px 28px;font-size:16px;font-weight:700;cursor:pointer;margin-top:12px">確認取消訂閱</button>';
			echo '</form>';
		} else {
			echo '<h1 style="font-size:22px">' . esc_html( ReviewCue_Customer::UNIFIED_ERROR ) . '</h1>';
		}
		echo '</body></html>';
		exit;
	}

	/** Unified error page: identical for invalid/expired/unknown. */
	private function render_unified_error( int $status ): void {
		$this->send_customer_headers();
		$shop = $this->shop_name_for();
		status_header( $status );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( $shop ) . '</title></head>';
		echo '<body style="font-family:system-ui,-apple-system,sans-serif;padding:48px 20px;text-align:center;color:#222">';
		echo '<h1 style="font-size:22px">' . esc_html( ReviewCue_Customer::UNIFIED_ERROR ) . '</h1>';
		echo '</body></html>';
		exit;
	}

	/**
	 * Private feedback submission. The Google button is always shown
	 * regardless of rating — this form never gates the public review.
	 * Stage 4: UNIQUE(tenant,invite) enforced in the handler, expiry
	 * enforced server-side, duplicate returns
	 * feedback_already_submitted without overwriting or re-notifying;
	 * nonce + honeypot + rate limit kept.
	 *
	 * @param array<string,mixed>|null $invite
	 */
	private function handle_feedback_post( ?array $invite, string $token ): string {
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'reviewcue_feedback_' . $token ) ) {
			return '表單已過期，請重新整理後再送出。';
		}
		// Honeypot.
		if ( ! empty( $_POST['reviewcue_website'] ) ) {
			return '謝謝您的回饋！';
		}
		// Rate limit: configurable, loose default 10/min/IP.
		if ( ! $this->public_rate_ok( 'public_feedback', 'rate_limit_public_feedback' ) ) {
			return '送出次數過多，請稍後再試。';
		}

		$rating  = isset( $_POST['rating'] ) ? max( 0, min( 5, (int) $_POST['rating'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		$text    = isset( $_POST['feedback'] ) ? sanitize_textarea_field( wp_unslash( $_POST['feedback'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		$contact = ! empty( $_POST['contact_ok'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		if ( 0 === $rating && '' === trim( $text ) ) {
			return '請先選擇星等或寫下您的意見。';
		}
		$text = mb_substr( $text, 0, 2000 );

		if ( null === $invite ) {
			if ( 'public' !== $token ) {
				// Unknown/expired token: unified error, no existence leak.
				return ReviewCue_Customer::UNIFIED_ERROR;
			}
			// Public QR: canonical public:{store} source record only, NO
			// personal invite; feedback stored independently marked public.
			$store = sanitize_text_field( (string) ( $this->settings()['store_id'] ?? 'default' ) ) ?: 'default';
			$qr    = $this->create_invite( [ 'source' => 'qr', 'source_system' => 'public_qr', 'store_id' => $store, 'send_email' => false ] );
			if ( is_wp_error( $qr ) ) {
				return '目前無法送出，請稍後再試。';
			}
			$canonical = (string) ( $qr['canonical_service_id'] ?? ( 'public:' . $store ) );
			$this->repository()->insert_feedback( [
				'invite_id'            => null,
				'canonical_service_id' => $canonical,
				'rating'               => $rating > 0 ? $rating : null,
				'feedback_text'        => $text,
				'contact_ok'           => $contact ? 1 : 0,
				'is_public'            => 1,
			] );
			$public_row = [
				'id' => 0, 'contact_name' => '', 'service_name' => '', 'rating' => $rating > 0 ? $rating : null,
				'feedback_text' => $text, 'feedback_contact_ok' => $contact ? 1 : 0,
				'email' => '', 'phone' => '', 'source' => 'qr', 'booking_ref' => null,
			];
			$this->notify_feedback( $public_row );
			do_action( 'reviewcue_feedback_received', $public_row );
			return '謝謝您的回饋，我們收到了！';
		}

		$result = $this->customer( $this->tenant_for_invite( $invite ) )->submit_feedback(
			$invite,
			$rating,
			$text,
			$contact,
			time(),
			function ( array $fresh ) use ( $invite ): void {
				$this->notify_feedback( $fresh );
				do_action( 'reviewcue_feedback_received', $fresh );
			}
		);
		return match ( $result['outcome'] ) {
			ReviewCue_Customer::FEEDBACK_SUBMITTED => '謝謝您的回饋，我們收到了！',
			ReviewCue_Customer::FEEDBACK_ALREADY_SUBMITTED => '您的私下回饋已送出，謝謝您。',
			default => ReviewCue_Customer::UNIFIED_ERROR,
		};
	}

	/** @param array<string,mixed> $invite */
	private function notify_feedback( array $invite): void {
		$s = $this->settings();
		$rating = isset( $invite['rating']) && null!== $invite['rating']? (int) $invite['rating']: null;
		$low = reviewcue_is_low_rating( $rating);

		if ( $low ||! empty( $s['notify_all_feedback'])) {
			$to = sanitize_email( (string) $s['feedback_notify_email']);
			if ( '' === $to) {
				$to = (string) get_option( 'admin_email');
			}
			$shop = $this->shop_name_for( $invite );
			$subject = ( $low? '': ''). $shop. ' 收到 '. ( null!== $rating? $rating. ' 星': '無星等'). '私下回饋';
			$lines = [
				'顧客：'. ( (string) $invite['contact_name']?: '（未提供）'),
				'服務：'. ( (string) $invite['service_name']?: '（未提供）'),
				'星等：'. ( null!== $rating? (string) $rating: '—'),
				'意見：'. ( (string) $invite['feedback_text']?: '（無文字）'),
			];
			if (! empty( $invite['feedback_contact_ok'])) {
				$lines[] = '顧客同意聯繫：'. trim( (string) $invite['email']. ' '. (string) $invite['phone']);
			}
			$lines[] = '後台查看：'. admin_url( 'admin.php?page=reviewcue');
			wp_mail( $to, $subject, implode( "\n", $lines));
		}

		$hook_url = esc_url_raw( (string) $s['feedback_webhook_url']);
		if ( ''!== $hook_url && wp_http_validate_url( $hook_url)) {
			$payload = [
				'event' => $low? 'review.low_rating': 'review.feedback',
				'invite_id' => (int) $invite['id'],
				'source' => (string) $invite['source'],
				'booking_ref' => $invite['booking_ref'],
				'rating' => $rating,
				'feedback' => (string) $invite['feedback_text'],
				'contact_ok' =>! empty( $invite['feedback_contact_ok']),
				'occurred_at' => gmdate( 'Y-m-d\TH:i:s\Z'),
			];
			$body = (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			$headers = [
				'Content-Type' => 'application/json; charset=utf-8',
				'X-ReviewCue-Event' => $payload['event'],
			];
			$secret = $this->setting_secret( 'feedback_webhook_secret' );
			if ( ''!== $secret) {
				$headers['X-ReviewCue-Signature'] = 'sha256='. hash_hmac( 'sha256', $body, $secret);
			}
			wp_safe_remote_post(
				$hook_url,
				[
					'timeout' => 5,
					'blocking' => false,
					'headers' => $headers,
					'body' => $body,
				]
			);
		}
	}

	/** @param array<string,mixed>|null $invite */
	private function render_standalone( ?array $invite, string $token, string $message ): void {
		$s    = $this->effective_settings( $this->tenant_for_invite( $invite ) );
		$shop = $this->shop_name_for( $invite );
		$model = $this->customer( $this->tenant_for_invite( $invite ) )->landing_model( $invite, $shop, '' !== $this->google_url( $this->tenant_for_invite( $invite ) ), 'public' === $token, time() );
		if ( 'invalid' === $model['state'] ) {
			$this->render_unified_error( 200 );
		}
		$this->send_customer_headers();
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8">';
		echo '<meta name="viewport" content="width=device-width,initial-scale=1">';
		echo '<meta name="referrer" content="no-referrer">';
		echo '<title>' . esc_html( $shop ) . '｜分享您的體驗</title>';
		echo '<style>body{margin:0;background:' . esc_html( ReviewCue_Brand::color( (string) ( $s['brand_bg_color'] ?? '' ), '#f6f4f1' ) ) . ';font-family:system-ui,-apple-system,"PingFang TC","Microsoft JhengHei",sans-serif;color:' . esc_html( ReviewCue_Brand::color( (string) ( $s['brand_text_color'] ?? '' ), '#26221f' ) ) . ';font-size:' . (int) ReviewCue_Brand::font_size( $s ) . 'px}.wrap{max-width:520px;margin:0 auto;padding:28px 16px 48px}'
			. esc_html( ReviewCue_Brand::css( $s, '.reviewcue-card' ) ) . '</style>';
		echo '</head><body><div class="wrap">';
		echo $this->render_card( $invite, $token, $message ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Card escapes all dynamic values.
		echo '</div></body></html>';
		exit;
	}

	/**
	 * The funnel card. Google CTA is always visible, before and after
	 * the private form, whatever the customer feels — no gating.
	 * Stage 4: NO PII output (no customer name, no service detail);
	 * refunded invites render identically (neutral, no refund label).
	 * Invalid/expired tokens render the unified error card.
	 *
	 * @param array<string,mixed>|null $invite
	 */
	private function render_card( ?array $invite, string $token, string $message ): string {
		$s     = $this->effective_settings( $this->tenant_for_invite( $invite ) );
		$shop  = $this->shop_name_for( $invite );
		$model = $this->customer( $this->tenant_for_invite( $invite ) )->landing_model( $invite, $shop, '' !== $this->google_url( $this->tenant_for_invite( $invite ) ), 'public' === $token, time() );
		if ( 'invalid' === $model['state'] ) {
			return '<div class="reviewcue-card" style="background:#fff;border-radius:20px;padding:32px 26px;box-shadow:0 10px 36px rgba(60,45,30,.10);text-align:center">'
				. '<p style="color:#6b6259;line-height:1.7;margin:0">' . esc_html( ReviewCue_Customer::UNIFIED_ERROR ) . '</p></div>';
		}
		$done   = ! empty( $model['feedback_done'] );
		$go_url = add_query_arg( 'reviewcue_go', $token, home_url( '/' ) );

		ob_start();
		?>
		<div class="reviewcue-card" style="background:#fff;border-radius:20px;padding:32px 26px;box-shadow:0 10px 36px rgba(60,45,30,.10);text-align:center">
		<?php if ( '' !== trim( (string) ( $s['brand_logo_url'] ?? '' ) ) ) : ?>
		<p style="margin:0 0 12px"><img src="<?php echo esc_url( (string) $s['brand_logo_url'] ); ?>" alt="<?php echo esc_attr( $shop ); ?>" style="max-height:56px;width:auto;max-width:100%"></p>
		<?php endif; ?>
		<div style="font-size:13px;letter-spacing:.18em;color:#5f4f3a;font-weight:600"><?php echo esc_html( $shop ); ?></div>
		<h1 style="font-size:25px;line-height:1.35;margin:12px 0 8px">謝謝您的光臨</h1>
		<p style="color:#6b6259;line-height:1.7;margin:0 0 24px">
		歡迎花一分鐘分享您的真實體驗，幫助其他顧客，也讓我們做得更好。
		</p>

		<?php if ( '' !== $message ) : ?>
		<div style="background:#eef7ee;color:#2e6b34;border-radius:12px;padding:12px 16px;margin-bottom:20px"><?php echo esc_html( $message ); ?></div>
		<?php endif; ?>

		<?php if ( ! empty( $model['show_google'] ) ) : ?>
		<a href="<?php echo esc_url( $go_url ); ?>" rel="noopener noreferrer" style="display:block;background:var(--rc-primary,#1a73e8);color:#fff;text-decoration:none;font-size:18px;font-weight:700;border-radius:14px;padding:16px 20px">
		<span aria-hidden="true">★★★★★</span> 在 Google 分享體驗
		</a>
		<p style="color:#5c554d;font-size:13px;margin:10px 0 0">點按後會開啟 Google 評價頁面</p>
		<?php else : ?>
		<p style="color:#b3261e">店家尚未設定 Google 評價連結。</p>
		<?php endif; ?>

		<?php if ( ! empty( $model['show_feedback'] ) ) : ?>
		<div style="display:flex;align-items:center;gap:12px;margin:28px 0 18px;color:#5c554d;font-size:13px">
		<span style="flex:1;border-top:1px solid #eee5da"></span>或私下告訴我們<span style="flex:1;border-top:1px solid #eee5da"></span>
		</div>
		<form method="post" style="text-align:left">
		<?php wp_nonce_field( 'reviewcue_feedback_' . $token ); ?>
		<input type="hidden" name="reviewcue_feedback" value="1">
		<input type="text" name="reviewcue_website" value="" tabindex="-1" autocomplete="off" style="position:absolute;left:-9999px" aria-hidden="true">
		<div role="radiogroup" aria-label="滿意度星等" style="display:flex;flex-direction:row-reverse;justify-content:center;gap:4px;margin-bottom:16px">
		<?php for ( $i = 5; $i >= 1; $i-- ) : ?>
		<label style="cursor:pointer;font-size:38px;line-height:1;color:#ddd2c2" title="<?php echo esc_attr( (string) $i ); ?> 星">
		<input type="radio" name="rating" value="<?php echo esc_attr( (string) $i ); ?>" style="position:absolute;opacity:0" onchange="reviewcueStars(this)">
		<span data-star="<?php echo esc_attr( (string) $i ); ?>">★</span>
		</label>
		<?php endfor; ?>
		</div>
		<textarea name="feedback" rows="4" maxlength="2000" placeholder="有什麼想告訴我們的嗎？（選填）" style="width:100%;box-sizing:border-box;border:1px solid #e3d9cc;border-radius:12px;padding:12px 14px;font-size:16px;font-family:inherit"></textarea>
		<label class="rc-consent" style="display:flex;gap:10px;align-items:center;min-height:44px;padding:8px 4px;margin:14px 0;color:#4f4a44;font-size:15px;line-height:1.5;cursor:pointer">
		<input type="checkbox" name="contact_ok" value="1" style="width:22px;height:22px;min-width:22px;flex:none;margin:0;accent-color:var(--rc-primary,#1a73e8);cursor:pointer">
		<span>我同意店家就這則回饋與我聯繫</span>
		</label>
		<button type="submit" style="width:100%;background:#26221f;color:#fff;border:0;border-radius:14px;padding:15px 20px;font-size:16px;font-weight:700;cursor:pointer">送出私下回饋</button>
		</form>
		<script>
		function reviewcueStars(input){
			var v=parseInt(input.value,10);
			document.querySelectorAll('[data-star]').forEach(function(el){
					el.style.color=parseInt(el.getAttribute('data-star'),10)<=v?'#f5a623':'#ddd2c2';
				});
		}
		<?php if ( 'public' !== $token ) : ?>
		// opened_at via JS beacon only: prefetch/bots never run this.
		(function(){
			var url=<?php echo wp_json_encode( add_query_arg( 'reviewcue_beacon', $token, home_url( '/' ) ) ); ?>;
			if (navigator.sendBeacon) { navigator.sendBeacon(url); }
			else if (window.fetch) { fetch(url,{method:'POST',keepalive:true,credentials:'same-origin'}); }
		})();
		<?php endif; ?>
		</script>
		<?php elseif ( $done ) : ?>
		<p style="color:#6b6259;margin-top:24px">您的私下回饋已送出，謝謝您。</p>
		<script>
		<?php if ( 'public' !== $token ) : ?>
		(function(){
			var url=<?php echo wp_json_encode( add_query_arg( 'reviewcue_beacon', $token, home_url( '/' ) ) ); ?>;
			if (navigator.sendBeacon) { navigator.sendBeacon(url); }
			else if (window.fetch) { fetch(url,{method:'POST',keepalive:true,credentials:'same-origin'}); }
		})();
		<?php endif; ?>
		</script>
		<?php endif; ?>

		<p style="color:#5c554d;font-size:13px;line-height:1.6;margin:26px 0 0">您的 Google 評價會公開顯示；私下回饋僅店家看得到。</p>
		<?php if ( 'public' !== $token && null !== $invite ) : // Personal invite only: executable opt-out needs the token identity. Link opens the confirmation page; GET never executes, POST + nonce confirms. ?>
		<p style="color:#5c554d;font-size:13px;line-height:1.6;margin:14px 0 0">不想再收到評價邀請？<a href="<?php echo esc_url( $this->optout_url( $token, $invite ) ); ?>" rel="noopener noreferrer" style="color:#5c554d;text-decoration:underline">取消訂閱</a></p>
		<?php else : // Public QR / no token: no identity to opt out, so no executable link and no identity collection (avoids enumeration). Guidance only. ?>
		<p style="color:#5c554d;font-size:13px;line-height:1.6;margin:14px 0 0">不想再收到評價邀請？請點邀請訊息中的取消訂閱連結，或聯絡店家處理。</p>
		<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	// BookCue integration
	// ------------------------------------------------------------------

	/**
	 * Same-site BookCue hook: booking completed → schedule the invite.
	 * A correction away from completed cancels a still-scheduled invite.
	 *
	 * @param mixed $booking Booking row from BookCue.
	 */
}
