<?php
/** Google review sync, wall and replies. Extracted from main file (cont. 2026-12-29), no behaviour change.
 * @package ReviewCue
 */
declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) { exit; }
trait ReviewCue_Reviews_Trait {


	
	

	
	public function reviews_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->reviews_table()} WHERE tenant_id = %d", $this->repository()->tenant()->tenant_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table; values bound via $wpdb->prepare() placeholders, only the internal table name is interpolated.
	}

	/**
	 * Insert or update a synced review. Returns true when newly seen.
	 *
	 * @param array<string,mixed> $r Review fields.
	 */
	private function store_review( array $r, string $source, bool $notify ): bool {
		global $wpdb;
		$gid = (string) ( $r['google_review_id'] ?? '' );
		if ( '' === $gid || 'gbp:' === $gid ) {
			return false;
		}
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$this->reviews_table()} WHERE tenant_id = %d AND google_review_id = %s LIMIT 1", $this->repository()->tenant()->tenant_id(), $gid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table; values bound via $wpdb->prepare() placeholders, only the internal table name is interpolated.
		$now      = gmdate( 'Y-m-d H:i:s' );
		$row      = [
			'tenant_id'        => $this->repository()->tenant()->tenant_id(),
			'google_review_id' => $gid,
			'source'           => $source,
			'author_name'      => sanitize_text_field( (string) ( $r['author_name'] ?? '' ) ),
			'author_photo'     => esc_url_raw( (string) ( $r['author_photo'] ?? '' ) ),
			'rating'           => max( 0, min( 5, (int) ( $r['rating'] ?? 0 ) ) ),
			'text'             => sanitize_textarea_field( (string) ( $r['text'] ?? '' ) ),
			'published_at'     => $r['published_at'] ?? null,
			'updated_at'       => $now,
		];
		if ( array_key_exists( 'reply_text', $r ) ) {
			$row['reply_text'] = sanitize_textarea_field( (string) $r['reply_text'] );
			$row['replied_at'] = $r['replied_at'] ?? null;
		}
		if ( is_array( $existing ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
			$wpdb->update( $this->reviews_table(), $row, [ 'tenant_id' => $this->repository()->tenant()->tenant_id(), 'id' => (int) $existing['id'] ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
			return false;
		}
		$row['created_at'] = $now;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$wpdb->insert( $this->reviews_table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$row['id'] = (int) $wpdb->insert_id;
		if ( $notify ) {
			$this->notify_new_review( $row );
		}
		do_action( 'reviewcue_new_google_review', $row );
		return true;
	}

	/** @param array<string,mixed> $review */
	private function notify_new_review( array $review ): void {
		$s      = $this->settings();
		$rating = (int) $review['rating'];
		$low    = reviewcue_is_low_rating( $rating );
		if ( $low || ! empty( $s['notify_new_reviews'] ) ) {
			$to = sanitize_email( (string) $s['feedback_notify_email'] );
			if ( '' === $to ) {
				$to = (string) get_option( 'admin_email' );
			}
			$shop    = '' !== trim( (string) $s['shop_name'] ) ? (string) $s['shop_name'] : (string) get_bloginfo( 'name' );
			$subject = ( $low ? '【Google 低分評價】' : '【新 Google 評價】' ) . $shop . ' 收到 ' . $rating . ' 星評價';
			$body    = '顧客：' . ( (string) $review['author_name'] ?: '（匿名）' ) . "\n星等：" . $rating . "\n內容：" . ( (string) $review['text'] ?: '（無文字）' ) . "\n\n請盡快回覆：" . admin_url( 'admin.php?page=reviewcue' );
			wp_mail( $to, $subject, $body );
		}
		$this->send_outbound_webhook(
			$low ? 'review.low_public' : 'review.new',
			[
				'review_id'   => (int) ( $review['id'] ?? 0 ),
				'author_name' => (string) $review['author_name'],
				'rating'      => $rating,
				'text'        => (string) $review['text'],
			]
		);
	}

	/** @param array<string,mixed> $payload */
	private function send_outbound_webhook( string $event, array $payload ): void {
		$s        = $this->settings();
		$hook_url = esc_url_raw( (string) $s['feedback_webhook_url'] );
		if ( '' === $hook_url || ! wp_http_validate_url( $hook_url ) ) {
			return;
		}
		$payload['event']       = $event;
		$payload['occurred_at'] = gmdate( 'Y-m-d\TH:i:s\Z' );
		$body    = (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$headers = [
			'Content-Type'      => 'application/json; charset=utf-8',
			'X-ReviewCue-Event' => $event,
		];
		$secret = $this->setting_secret( 'feedback_webhook_secret' );
		if ( '' !== $secret ) {
			$headers['X-ReviewCue-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body, $secret );
		}
		wp_safe_remote_post(
			$hook_url,
			[
				'timeout'  => 5,
				'blocking' => false,
				'headers'  => $headers,
				'body'     => $body,
			]
		);
	}

	/** Suggested reply draft (shop edits before sending). */
	public function reply_draft( int $rating, string $author ): string {
		$s    = $this->settings();
		$shop = '' !== trim( (string) $s['shop_name'] ) ? (string) $s['shop_name'] : (string) get_bloginfo( 'name' );
		$name = '' !== trim( $author ) ? $author . ' 您好，' : '您好，';
		if ( $rating >= 4 ) {
			return $name . '謝謝您給 ' . $shop . ' 這麼好的評價！您的支持是我們最大的動力，期待下次再為您服務。';
		}
		if ( 3 === $rating ) {
			return $name . '謝謝您的回饋。我們會檢視這次體驗中可以改進的地方，也歡迎您直接與我們聯繫，讓我們有機會做得更好。';
		}
		return $name . '很抱歉這次的體驗讓您失望，這不是我們希望給您的服務水準。能否請您與我們聯繫，讓我們了解情況並妥善處理？謝謝您願意告訴我們。';
	}

	
	// ------------------------------------------------------------------
	// Review wall (display synced reviews on the site)
	// ------------------------------------------------------------------

	public function register_wall(): void {
		add_shortcode( 'reviewcue_wall', [ $this, 'wall_shortcode' ] );
		wp_register_script( 'reviewcue-wall-block', '', [ 'wp-blocks', 'wp-element', 'wp-server-side-render' ], REVIEWCUE_VERSION, true );
		wp_add_inline_script(
			'reviewcue-wall-block',
			"(function(){var el=window.wp.element.createElement;window.wp.blocks.registerBlockType('reviewcue/wall',{title:'Review Cue 評價牆',icon:'star-filled',category:'widgets',attributes:{count:{type:'number',default:6},layout:{type:'string',default:'grid'}},edit:function(props){return el(window.wp.serverSideRender,{block:'reviewcue/wall',attributes:props.attributes});},save:function(){return null;}});})();"
		);
		register_block_type(
			'reviewcue/wall',
			[
				'editor_script'   => 'reviewcue-wall-block',
				'render_callback' => function ( $attrs ) {
					return $this->render_wall( is_array( $attrs ) ? $attrs : [] );
				},
				'attributes'      => [
					'count'  => [ 'type' => 'number', 'default' => 6 ],
					'layout' => [ 'type' => 'string', 'default' => 'grid' ],
				],
			]
		);
	}

	/** @param array<string,string>|string $atts */
	public function wall_shortcode( $atts ): string {
		$atts = shortcode_atts(
			[
				'count'      => 6,
				'layout'     => 'grid',
			],
			is_array( $atts ) ? $atts : [],
			'reviewcue_wall'
		);
		return $this->render_wall( $atts );
	}

	/** @param array<string,mixed> $atts */
	public function render_wall( array $atts ): string {
		global $wpdb;
		$s          = $this->effective_settings();
		$count      = max( 1, min( 30, (int) ( $atts['count'] ?? $s['wall_count'] ?? 6 ) ) );
		$layout     = in_array( (string) ( $atts['layout'] ?? $s['wall_layout'] ?? 'grid' ), [ 'grid', 'list' ], true ) ? (string) ( $atts['layout'] ?? $s['wall_layout'] ) : 'grid';
		$min_rating = 1; // Basic wall: no rating filter.
		$shop       = '' !== trim( (string) $s['shop_name'] ) ? (string) $s['shop_name'] : (string) get_bloginfo( 'name' );
		$rating     = (float) ( $s['google_rating'] ?? 0 );
		$total      = (int) ( $s['google_review_count'] ?? 0 );
		$reviews = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->reviews_table()} WHERE tenant_id = %d AND rating >= %d ORDER BY published_at DESC, id DESC LIMIT %d", $this->repository()->tenant()->tenant_id(), $min_rating, $count ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table; values bound via $wpdb->prepare() placeholders, only the internal table name is interpolated.
		$reviews = is_array( $reviews ) ? $reviews : [];
		if ( $rating <= 0 && ! empty( $reviews ) ) {
			$rating = array_sum( array_map( static fn( $r ) => (int) $r['rating'], $reviews ) ) / count( $reviews );
			$total  = $this->reviews_count();
		}
		$stars = static function ( float $r ): string {
			$full = (int) round( $r );
			return '<span aria-label="' . esc_attr( (string) $r ) . ' 星" style="color:#f5a623;letter-spacing:2px">' . str_repeat( '★', $full ) . '<span style="color:#ddd2c2">' . str_repeat( '★', 5 - $full ) . '</span></span>';
		};

		ob_start();
		?>
		<style><?php echo esc_html( ReviewCue_Brand::css( $s, '.reviewcue-wall' ) ); ?></style>
		<div class="reviewcue-wall" style="font-family:system-ui,-apple-system,'PingFang TC','Microsoft JhengHei',sans-serif;color:var(--rc-text)">
				<div style="text-align:center;margin-bottom:20px">
					<div style="font-size:34px;font-weight:800"><?php echo esc_html( number_format( $rating, 1 ) ); ?></div>
					<?php echo $stars( $rating ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped values. ?>
					<div style="color:#6b6259;margin-top:4px"><?php echo esc_html( $shop ); ?>・<?php echo esc_html( (string) $total ); ?> 則 Google 評價</div>
				</div>
				<?php if ( empty( $reviews ) ) : ?>
					<p style="text-align:center;color:#6b6259">尚無評價，請先在 Review Cue 後台手動新增展示用評價。</p>
				<?php else : ?>
					<div style="<?php echo 'grid' === $layout ? 'display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:16px' : 'display:flex;flex-direction:column;gap:16px'; ?>">
						<?php foreach ( $reviews as $r ) : ?>
							<article style="background:#fff;border:1px solid #eee5da;border-radius:16px;padding:18px 20px">
								<div style="display:flex;align-items:center;gap:10px;margin-bottom:8px">
									<?php if ( '' !== (string) $r['author_photo'] ) : ?>
										<img src="<?php echo esc_url( (string) $r['author_photo'] ); ?>" alt="" width="36" height="36" style="border-radius:50%" loading="lazy">
									<?php endif; ?>
									<div>
										<div style="font-weight:700"><?php echo esc_html( (string) $r['author_name'] ?: 'Google 使用者' ); ?></div>
										<div style="color:#5c554d;font-size:13px"><?php echo esc_html( ! empty( $r['published_at'] ) ? human_time_diff( (int) strtotime( (string) $r['published_at'] . ' UTC' ) ) . '前・來自 Google' : '來自 Google' ); ?></div>
									</div>
								</div>
								<?php echo $stars( (float) $r['rating'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped values. ?>
								<p style="line-height:1.7;margin:10px 0 0"><?php echo esc_html( (string) $r['text'] ); ?></p>
								<?php if ( ! empty( $r['replied_at'] ) && '' !== (string) $r['reply_text'] ) : ?>
									<div style="background:#f6f4f1;border-radius:12px;padding:12px 14px;margin-top:12px">
										<div style="font-weight:700;font-size:13px;color:#6b6259">店家回覆</div>
										<p style="line-height:1.6;margin:6px 0 0"><?php echo esc_html( (string) $r['reply_text'] ); ?></p>
									</div>
								<?php endif; ?>
							</article>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
				<?php if ( '' !== $this->google_url() ) : ?>
					<p style="text-align:center;margin-top:20px"><a href="<?php echo esc_url( add_query_arg( 'reviewcue_go', 'public', home_url( '/' ) ) ); ?>" rel="noopener" style="color:#1a73e8;font-weight:700;text-decoration:none">在 Google 分享您的體驗 →</a></p>
				<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
