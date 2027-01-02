<?php
/** Admin rendering zones. Extracted from main file (Gemini review 2026-12-28), no behaviour change.
 * @package ReviewCue
 */
declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) { exit; }
trait ReviewCue_Admin_Render_Trait {

	// ------------------------------------------------------------------
	// Stage 6 zone renderers (capability checked by admin_page/handlers)
	// ------------------------------------------------------------------

	/** Overview beginner checklist = wizard entry/status. */
	private function render_wizard_checklist(): void {
		$progress = $this->wizard_progress();
		if ( $progress['complete'] && $progress['dismissed'] ) {
			return;
		}
		$labels = [
			'google'     => '1. 確認 Google 評價連結／Place ID',
			'test'       => '2. 寄一封測試邀請給自己',
		];
		$wizard_url = add_query_arg( [ 'page' => 'reviewcue', 'zone' => 'wizard' ], admin_url( 'admin.php' ) );
		?>
		<div class="rc-card" style="margin:16px 0">
			<strong><?php echo esc_html__( '快速上線精靈', 'review-cue-for-google' ); ?></strong>
			（<?php echo esc_html( (string) $progress['done'] ); ?>/<?php echo esc_html( (string) $progress['total'] ); ?>）
			<ul class="rc-checklist">
			<?php foreach ( $labels as $step => $label ) :
				$row = $progress['steps'][ $step ]; ?>
				<li><?php echo $row['done'] ? '✅' : ( $row['skipped'] ? '⏭️' : '⬜' ); ?>
				<a href="<?php echo esc_url( $wizard_url ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php echo $row['skipped'] ? esc_html__( '（已略過）', 'review-cue-for-google' ) : ''; ?></li>
			<?php endforeach; ?>
			</ul>
			<a class="button button-primary" href="<?php echo esc_url( $wizard_url ); ?>"><?php echo esc_html( $progress['complete'] ? __( '查看精靈', 'review-cue-for-google' ) : __( '繼續快速上線', 'review-cue-for-google' ) ); ?></a>
		</div>
		<?php
	}

	
	/** Piano-key accordion script: default collapsed, remembered per user (localStorage), accessible. */
	private function render_admin_ux_script(): void {
		?>
		<script>
		(function(){
			// Explicit-submit guard (2027-01-01 #20): choosing a
			// channel in the manual invite form submitted it and
			// created a blank invite. No admin POST form may submit
			// unless its own submit button was actually clicked, so
			// select changes / Enter / stray script submits create
			// nothing. Applies to every POST form on this page
			// (tenant switcher, settings, manual invite, ...).
			document.querySelectorAll('.reviewcue-admin form[method="post" i]').forEach(function(form){
				var clicked=false;
				form.querySelectorAll('button[type="submit"],button:not([type]),input[type="submit"]').forEach(function(b){
					b.addEventListener('click',function(){clicked=true;});
				});
				form.addEventListener('submit',function(e){
					// Manual invite: only the explicit-create flag set
					// by the type=button create button may submit.
					// Implicit submission fires the default button's
					// click, so a click flag alone cannot tell a real
					// click from Enter/select-change submits (#25/#26).
					var flag=form.querySelector('input[name="rc_create_invite"]');
					if(flag){if(flag.value!=='1'){e.preventDefault();}return;}
					if(!clicked){e.preventDefault();}
					clicked=false;
				});
				// form.submit() bypasses the submit event entirely;
				// block it for the manual invite form unless explicit.
				if(form.classList.contains('rc-manual-invite-form')){
					var nativeSubmit=form.submit.bind(form);
					form.submit=function(){
						var flag=form.querySelector('input[name="rc_create_invite"]');
						if(flag&&flag.value==='1'){nativeSubmit();}
					};
					var btn=form.querySelector('#rc-create-invite-btn');
					if(btn){btn.addEventListener('click',function(){
						var flag=form.querySelector('input[name="rc_create_invite"]');
						if(flag){flag.value='1';}
						if(form.requestSubmit){form.requestSubmit();}else{nativeSubmit();}
					});}
				}
			});
			var store={get:function(k){try{return window.localStorage.getItem(k);}catch(e){return null;}},
				set:function(k,v){try{window.localStorage.setItem(k,v);}catch(e){}}};
			// Advanced settings rows: folded by default.
			var adv=document.querySelectorAll('.reviewcue-admin tr.rc-adv');
			var advBtn=document.getElementById('rc-adv-toggle');
			if(adv.length&&advBtn){
				var advOpen=store.get('rc_adv_open')==='1';
				var applyAdv=function(){adv.forEach(function(r){r.hidden=!advOpen;});
					advBtn.setAttribute('aria-expanded',advOpen?'true':'false');
					advBtn.textContent=advOpen?'進階設定（收合）':'進階設定（展開）';};
				advBtn.addEventListener('click',function(){advOpen=!advOpen;store.set('rc_adv_open',advOpen?'1':'0');applyAdv();});
				applyAdv();
			}
			// Piano-key sections marked h2.rc-acc-h2.
			document.querySelectorAll('.reviewcue-admin h2.rc-acc-h2').forEach(function(h2){
				var id=h2.getAttribute('data-rc-acc')||h2.textContent.trim();
				var panel=document.createElement('div');panel.className='rc-accordion-panel';
				panel.id='rc-acc-panel-'+id.replace(/[^a-z0-9_-]/gi,'-');
				var node=h2.nextSibling;
				while(node&&!(node.nodeType===1&&(node.tagName==='H2'))){
					var next=node.nextSibling;panel.appendChild(node);node=next;
				}
				var remembered=store.get('rc_acc_'+id);
				var open=remembered!==null?remembered==='1':h2.getAttribute('data-rc-open')==='1';
				panel.hidden=!open;
				var wrap=document.createElement('section');wrap.className='rc-accordion';
				h2.parentNode.insertBefore(wrap,h2);wrap.appendChild(h2);wrap.appendChild(panel);
				var btn=document.createElement('button');btn.type='button';btn.className='rc-accordion-btn';
				btn.setAttribute('aria-controls',panel.id);
				btn.setAttribute('aria-expanded',open?'true':'false');
				var title=document.createElement('span');title.textContent=h2.textContent.trim();
				var state=document.createElement('span');state.className='rc-acc-state';state.setAttribute('aria-hidden','true');
				state.textContent=open?'收合 ▲':'展開 ▼';
				btn.appendChild(title);btn.appendChild(state);
				h2.textContent='';h2.appendChild(btn);
				var apply=function(){panel.hidden=!open;btn.setAttribute('aria-expanded',open?'true':'false');
					state.textContent=open?'收合 ▲':'展開 ▼';};
				btn.addEventListener('click',function(){open=!open;store.set('rc_acc_'+id,open?'1':'0');apply();});
				apply();
			});
		})();
		</script>
		<?php
	}

	/** Quick-start wizard zone (3 steps). */
	private function render_wizard_zone( bool $is_admin ): void {
		$tenant   = $this->admin_tenant();
		$progress = $this->wizard_progress( $tenant );
		$s        = $this->settings();
		$test     = get_transient( 'reviewcue_wizard_test_result_' . get_current_user_id() );
		if ( $test ) {
			delete_transient( 'reviewcue_wizard_test_result_' . get_current_user_id() );
		}
		$step_labels = [
			'google'     => '1. Google 評價連結',
			'test'       => '2. 測試邀請給自己',
		];
		?>
		<h2><?php echo esc_html__( '快速上線精靈', 'review-cue-for-google' ); ?></h2>
		<p class="description"><?php echo esc_html__( '兩步完成上線；每步都可略過，之後隨時回來補。預設寬鬆，進階設定在「設定」區摺疊。', 'review-cue-for-google' ); ?></p>
		<div class="rc-wizard-steps">
		<?php foreach ( $step_labels as $step => $label ) :
			$row = $progress['steps'][ $step ]; ?>
			<div class="rc-wizard-step<?php echo $step === $progress['current'] ? ' is-current' : ''; ?><?php echo $row['done'] ? ' is-done' : ''; ?>">
				<strong><?php echo $row['done'] ? '✅ ' : ( $row['skipped'] ? '⏭️ ' : '' ); ?><?php echo esc_html( $label ); ?></strong>
			</div>
		<?php endforeach; ?>
		</div>
		<?php if ( ! $is_admin ) : ?>
		<div class="notice notice-warning inline"><p><?php echo esc_html__( 'Google 設定需管理員權限；你仍可寄測試邀請（步驟 2）。', 'review-cue-for-google' ); ?></p></div>
		<?php endif; ?>

		<h2 class="rc-acc-h2" data-rc-acc="wizard-google" data-rc-open="<?php echo 'google' === $progress['current'] ? '1' : '0'; ?>"><?php echo esc_html__( '步驟 1：Google 評價連結／Place ID', 'review-cue-for-google' ); ?></h2>
		<?php if ( $is_admin ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="reviewcue_wizard_google">
			<?php wp_nonce_field( 'reviewcue_wizard_google' ); ?>
			<p><label><?php echo esc_html__( 'Google 評價連結', 'review-cue-for-google' ); ?>
			<input name="google_review_url" class="large-text" value="<?php echo esc_attr( $manual_url ); ?>" placeholder="https://g.page/r/xxxx/review"></label></p>
			<p><label>Place ID <input name="place_id" class="regular-text" value="<?php echo esc_attr( $manual_place ); ?>" placeholder="ChIJ..."></label></p>
			<?php submit_button( __( '儲存 Google 設定', 'review-cue-for-google' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php endif; ?>

		<h2 class="rc-acc-h2" data-rc-acc="wizard-test" data-rc-open="<?php echo 'test' === $progress['current'] ? '1' : '0'; ?>"><?php echo esc_html__( '步驟 2：寄測試邀請給自己', 'review-cue-for-google' ); ?></h2>
		<p class="description"><?php echo esc_html__( '透過正式派送路徑寄出，標記為測試邀請、不計入統計。全域退訂的信箱不會寄出。', 'review-cue-for-google' ); ?>
		<a href="<?php echo esc_url( $this->invite_url( 'public' ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html__( '落地頁預覽', 'review-cue-for-google' ); ?></a></p>
		<?php if ( is_array( $test ) ) : ?>
			<?php if ( ! empty( $test['error'] ) ) : ?>
			<div class="notice notice-warning inline"><p><?php echo esc_html( (string) $test['error'] ); ?>
			<?php if ( ! empty( $test['preview'] ) ) : ?><br><a href="<?php echo esc_url( (string) $test['preview'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html__( '開啟落地頁預覽', 'review-cue-for-google' ); ?></a><?php endif; ?></p></div>
			<?php else : ?>
			<div class="notice notice-success inline"><p><?php echo esc_html( sprintf( /* translators: %s: recipient email address. */ __( '測試邀請已寄出至 %s。', 'review-cue-for-google' ), (string) $test['email'] ) ); ?><br>
			<?php echo esc_html__( '邀請連結：', 'review-cue-for-google' ); ?><code><?php echo esc_html( (string) $test['invite_url'] ); ?></code></p></div>
			<?php endif; ?>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="reviewcue_wizard_test_invite">
			<?php wp_nonce_field( 'reviewcue_wizard_test_invite' ); ?>
			<p><label><?php echo esc_html__( '你的 Email', 'review-cue-for-google' ); ?>
			<input name="test_email" type="email" class="regular-text" required placeholder="you@example.com"></label>
			<?php submit_button( __( '寄出測試邀請', 'review-cue-for-google' ), 'primary', 'submit', false ); ?></p>
		</form>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px">
			<input type="hidden" name="action" value="reviewcue_wizard_step">
			<?php wp_nonce_field( 'reviewcue_wizard_step' ); ?>
			<?php if ( null !== $progress['current'] ) : ?>
			<button type="submit" class="button" name="op" value="skip"><?php echo esc_html__( '略過目前步驟', 'review-cue-for-google' ); ?></button>
			<input type="hidden" name="step" value="<?php echo esc_attr( (string) $progress['current'] ); ?>">
			<?php endif; ?>
			<button type="submit" class="button" name="op" value="dismiss"><?php echo esc_html__( '完成／隱藏清單', 'review-cue-for-google' ); ?></button>
			<button type="submit" class="button" name="op" value="reset"><?php echo esc_html__( '重置精靈進度', 'review-cue-for-google' ); ?></button>
		</form>
		<?php
		if ( $is_admin ) {
		}
	}

	/** @param array<string,mixed> $overview */
	private function render_overview_extras( array $overview ): void {
		$health = $overview['integration_health'];
		$alerts = $overview['alerts'];
		?>
		<h2 class="rc-acc-h2" data-rc-acc="overview-health"><?php echo esc_html__( '整合健康與告警', 'review-cue-for-google' ); ?></h2>
		<div class="rc-cards">
			<div class="rc-card"><strong><?php echo esc_html( (string) $alerts['backlog_due'] ); ?></strong><br><?php echo esc_html__( '待派送積壓', 'review-cue-for-google' ); ?></div>
			<div class="rc-card"><strong><?php echo esc_html( (string) $alerts['dead_letter'] ); ?></strong><br><?php echo esc_html__( 'Dead letter', 'review-cue-for-google' ); ?></div>
			<div class="rc-card"><strong><?php echo esc_html( (string) $alerts['unknown'] ); ?></strong><br><?php echo esc_html__( 'Unknown 派送', 'review-cue-for-google' ); ?></div>
			<div class="rc-card"><strong><?php echo esc_html( (string) $alerts['needs_mapping'] ); ?></strong><br><?php echo esc_html__( '待對帳 needs_mapping', 'review-cue-for-google' ); ?></div>
			<div class="rc-card"><strong><?php echo esc_html( (string) ( $alerts['opened_without_delivered_confirmation'] ?? 0 ) ); ?></strong><br><?php echo esc_html__( '已開啟但未確認送達（callback 未回）', 'review-cue-for-google' ); ?></div>
			<div class="rc-card"><strong><?php echo esc_html( (string) ( $alerts['opened_unsent'] ?? 0 ) ); ?></strong><br><?php echo esc_html__( '未寄送先開啟（異常）', 'review-cue-for-google' ); ?></div>
			<div class="rc-card"><strong><?php echo esc_html( (string) $overview['low_rating_pending']['total'] ); ?></strong><br><?php echo esc_html__( '低分待處理', 'review-cue-for-google' ); ?></div>
			<div class="rc-card"><strong><?php echo esc_html( null === $health['checkout_without_code_ratio'] ? '—' : round( $health['checkout_without_code_ratio'] * 100, 1 ) . '%' ); ?></strong><br><?php echo esc_html__( '結帳無 bookcue_code 比例', 'review-cue-for-google' ); ?>（<?php echo esc_html( (string) $health['checkout_without_bookcue_code'] ); ?>/<?php echo esc_html( (string) $health['checkout_scanned'] ); ?>）</div>
		</div>
		<?php if ( $alerts['dead_letter'] > 0 || $alerts['unknown'] > 0 || $alerts['needs_mapping'] > 0 || ( $alerts['opened_without_delivered_confirmation'] ?? 0 ) > 0 || ( $alerts['opened_unsent'] ?? 0 ) > 0 ) : ?>
		<div class="notice notice-warning inline"><p><?php echo esc_html__( '有待對帳項目，請到「待對帳」區人工處置（所有處置都會寫稽核紀錄）。', 'review-cue-for-google' ); ?></p></div>
		<?php endif; ?>
		<?php
	}

	private function render_invites_zone( bool $unmasked ): void {
		$limit   = max( 1, (int) ( $this->settings()['admin_list_limit'] ?? 50 ) );
		$invites = $this->admin_data()->invites_list( $limit );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only detail selector.
		$detail_id = isset( $_GET['invite_id'] ) ? max( 0, (int) $_GET['invite_id'] ) : 0;
		?>
		<h2><?php echo esc_html__( '邀請列表（七軸狀態）', 'review-cue-for-google' ); ?></h2>
		<div class="rc-table-wrap"><table class="widefat striped">
		<thead><tr><th>ID</th><th><?php echo esc_html__( '顧客', 'review-cue-for-google' ); ?></th><th><?php echo esc_html__( '服務', 'review-cue-for-google' ); ?></th><th>invite</th><th>delivery</th><th>reminder</th><th>feedback</th><th>consent</th><th>source_validity</th><th>source</th><th>engagement</th><th><?php echo esc_html__( '操作', 'review-cue-for-google' ); ?></th></tr></thead>
		<tbody>
		<?php foreach ( $invites as $row ) :
			$masked = ReviewCue_Security::mask_invite( $this->hydrate_invite( $row ), $unmasked ); ?>
			<tr>
			<td><a href="<?php echo esc_url( add_query_arg( [ 'page' => 'reviewcue', 'zone' => 'invites', 'invite_id' => (int) $row['id'] ], admin_url( 'admin.php' ) ) ); ?>">#<?php echo esc_html( (string) $row['id'] ); ?></a></td>
			<td><?php echo esc_html( (string) $masked['contact_name'] ); ?><br><small><?php echo esc_html( (string) $masked['email'] ); ?></small></td>
			<td><?php echo esc_html( (string) $row['service_name'] ); ?></td>
			<?php foreach ( [ 'invite_status', 'delivery_status', 'reminder_status', 'feedback_status', 'consent_status', 'source_validity' ] as $axis ) : ?>
			<td><code><?php echo esc_html( (string) ( $row[ $axis ] ?? '' ) ); ?></code></td>
			<?php endforeach; ?>
			<td><?php if ( 'wizard_test' === (string) ( $row['source'] ?? '' ) ) : ?><strong><?php echo esc_html__( '測試（不入統計）', 'review-cue-for-google' ); ?></strong><br><?php endif; ?><code><?php echo esc_html( (string) ( $row['source'] ?? '' ) ); ?></code></td>
			<td><code><?php echo esc_html( (string) ( $row['engagement_status'] ?? '' ) ); ?></code></td>
			<td>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
					<input type="hidden" name="action" value="reviewcue_manual_resend">
					<input type="hidden" name="invite_id" value="<?php echo esc_attr( (string) $row['id'] ); ?>">
					<?php wp_nonce_field( 'reviewcue_manual_resend' ); ?>
					<label><input type="checkbox" name="override_cooldown" value="1"><?php echo esc_html__( '略過冷卻', 'review-cue-for-google' ); ?></label>
					<?php submit_button( __( '授權重寄', 'review-cue-for-google' ), 'small', 'submit', false ); ?>
				</form>
				<?php if ( empty( $row['sent_at'] ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
					<input type="hidden" name="action" value="reviewcue_cancel_invite">
					<input type="hidden" name="invite_id" value="<?php echo esc_attr( (string) $row['id'] ); ?>">
					<?php wp_nonce_field( 'reviewcue_cancel_invite' ); ?>
					<?php submit_button( __( '取消邀請', 'review-cue-for-google' ), 'small', 'submit', false ); ?>
				</form>
				<?php endif; ?>
			</td>
			</tr>
		<?php endforeach; ?>
		</tbody></table></div>
		<?php if ( $detail_id > 0 ) :
			$timeline = $this->admin_data()->invite_timeline( $detail_id ); ?>
			<h3><?php echo esc_html__( '邀請時間軸', 'review-cue-for-google' ); ?> #<?php echo esc_html( (string) $detail_id ); ?></h3>
			<?php if ( null === $timeline['invite'] ) : ?>
			<p><?php echo esc_html__( '查無此邀請（或不屬於本租戶）。', 'review-cue-for-google' ); ?></p>
			<?php else : ?>
			<ul>
			<?php foreach ( $timeline['events'] as $event ) : ?>
				<li><code><?php echo esc_html( (string) $event['at'] ); ?></code> <?php echo esc_html( (string) $event['label'] ); ?></li>
			<?php endforeach; ?>
			</ul>
			<?php endif; ?>
		<?php endif; ?>
		<?php
	}

	private function render_reconciliation_zone(): void {
		$lists     = $this->admin_data()->reconciliation_lists( max( 1, (int) ( $this->settings()['admin_list_limit'] ?? 50 ) ) );
		$migration = $this->migration()->status();
		$form      = function ( string $kind, int $id, array $actions, string $extra = '' ): void {
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
				<input type="hidden" name="action" value="reviewcue_reconcile">
				<input type="hidden" name="kind" value="<?php echo esc_attr( $kind ); ?>">
				<input type="hidden" name="id" value="<?php echo esc_attr( (string) $id ); ?>">
				<?php echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped values. ?>
				<?php wp_nonce_field( 'reviewcue_reconcile' ); ?>
				<?php if ( count( $actions ) > 1 ) : ?>
				<select name="resolve_action">
				<?php foreach ( $actions as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
				</select>
				<?php else : ?>
				<input type="hidden" name="resolve_action" value="<?php echo esc_attr( (string) array_key_first( $actions ) ); ?>">
				<?php endif; ?>
				<?php submit_button( __( '處置', 'review-cue-for-google' ), 'small', 'submit', false ); ?>
			</form>
			<?php
		};
		?>
		<h2><?php echo esc_html__( '待對帳', 'review-cue-for-google' ); ?></h2>
		<p class="description"><?php echo esc_html__( '人工處置一律寫稽核紀錄；不猜測合併、不自動重寄 unknown。', 'review-cue-for-google' ); ?></p>

		<h3>needs_mapping（<?php echo esc_html( (string) count( $lists['needs_mapping'] ) ); ?>）</h3>
		<?php if ( empty( $lists['needs_mapping'] ) ) : ?><p><?php echo esc_html__( '無待對帳事件。', 'review-cue-for-google' ); ?></p><?php else : ?>
		<div class="rc-table-wrap"><table class="widefat striped"><thead><tr><th>ID</th><th><?php echo esc_html__( '來源', 'review-cue-for-google' ); ?></th><th>Event</th><th><?php echo esc_html__( '原因', 'review-cue-for-google' ); ?></th><th><?php echo esc_html__( '操作', 'review-cue-for-google' ); ?></th></tr></thead><tbody>
		<?php foreach ( $lists['needs_mapping'] as $row ) : ?>
			<tr><td>#<?php echo esc_html( (string) $row['id'] ); ?></td><td><?php echo esc_html( (string) $row['source_system'] ); ?></td><td><code><?php echo esc_html( (string) $row['event_id'] ); ?></code></td><td><?php echo esc_html( (string) $row['error_code'] ); ?></td>
			<td><?php $form( 'needs_mapping', (int) $row['id'], [ 'mark_processed' => __( '標記已處理', 'review-cue-for-google' ), 'dismiss' => __( '忽略', 'review-cue-for-google' ) ] ); ?></td></tr>
		<?php endforeach; ?>
		</tbody></table></div><?php endif; ?>

		<h3><?php echo esc_html__( 'needs_mapping 邀請（未綁定）', 'review-cue-for-google' ); ?>（<?php echo esc_html( (string) count( $lists['needs_mapping_invites'] ?? [] ) ); ?>）</h3>
		<?php if ( empty( $lists['needs_mapping_invites'] ) ) : ?><p><?php echo esc_html__( '無未綁定待對帳邀請。', 'review-cue-for-google' ); ?></p><?php else : ?>
		<div class="rc-table-wrap"><table class="widefat striped"><thead><tr><th>Invite</th><th>delivery</th><th><?php echo esc_html__( '操作', 'review-cue-for-google' ); ?></th></tr></thead><tbody>
		<?php foreach ( $lists['needs_mapping_invites'] as $row ) : ?>
			<tr><td>#<?php echo esc_html( (string) $row['id'] ); ?></td><td><code><?php echo esc_html( (string) ( $row['delivery_status'] ?? '' ) ); ?></code></td>
			<td><?php $form( 'needs_mapping_invite', (int) $row['id'], [ 'mark_processed' => __( '綁定已修', 'review-cue-for-google' ), 'dismiss' => __( '忽略', 'review-cue-for-google' ) ] ); ?></td></tr>
		<?php endforeach; ?>
		</tbody></table></div><?php endif; ?>

		<h3><?php echo esc_html__( '已開啟但未確認送達（callback 未回）', 'review-cue-for-google' ); ?>（<?php echo esc_html( (string) count( $lists['opened_without_delivered'] ?? [] ) ); ?>）</h3>
		<p class="description"><?php echo esc_html__( '顧客已開啟落地頁（連結已到達），但尚無 delivered callback 確認送達；delivered 統計只算 callback 確認，故可能 delivered 少於 opened。請確認派送服務 delivered callback 是否回送；callback 到達後自動移出本清單，不需人工處置、不要重寄。', 'review-cue-for-google' ); ?></p>
		<?php if ( empty( $lists['opened_without_delivered'] ) ) : ?><p><?php echo esc_html__( '無此類邀請。', 'review-cue-for-google' ); ?></p><?php else : ?>
		<div class="rc-table-wrap"><table class="widefat striped"><thead><tr><th>Invite</th><th>delivery</th><th><?php echo esc_html__( '開啟時間', 'review-cue-for-google' ); ?></th></tr></thead><tbody>
		<?php foreach ( $lists['opened_without_delivered'] as $row ) : ?>
			<tr><td>#<?php echo esc_html( (string) $row['id'] ); ?></td><td><code><?php echo esc_html( (string) ( $row['delivery_status'] ?? '' ) ); ?></code></td><td><?php echo esc_html( (string) ( $row['opened_at'] ?? '' ) ); ?></td></tr>
		<?php endforeach; ?>
		</tbody></table></div><?php endif; ?>

		<h3><?php echo esc_html__( '未寄送先開啟（異常）', 'review-cue-for-google' ); ?>（<?php echo esc_html( (string) count( $lists['opened_unsent'] ?? [] ) ); ?>）</h3>
		<p class="description"><?php echo esc_html__( '邀請尚未寄送（queued／suppressed，sent_at 空）就被開啟，開啟率與 CTR 分子不計此類；請確認連結是否被提前外流或排程異常，派送後自動移出。', 'review-cue-for-google' ); ?></p>
		<?php if ( empty( $lists['opened_unsent'] ) ) : ?><p><?php echo esc_html__( '無此類邀請。', 'review-cue-for-google' ); ?></p><?php else : ?>
		<div class="rc-table-wrap"><table class="widefat striped"><thead><tr><th>Invite</th><th>invite</th><th>delivery</th><th><?php echo esc_html__( '開啟時間', 'review-cue-for-google' ); ?></th></tr></thead><tbody>
		<?php foreach ( $lists['opened_unsent'] as $row ) : ?>
			<tr><td>#<?php echo esc_html( (string) $row['id'] ); ?></td><td><code><?php echo esc_html( (string) ( $row['invite_status'] ?? '' ) ); ?></code></td><td><code><?php echo esc_html( (string) ( $row['delivery_status'] ?? '' ) ); ?></code></td><td><?php echo esc_html( (string) ( $row['opened_at'] ?? '' ) ); ?></td></tr>
		<?php endforeach; ?>
		</tbody></table></div><?php endif; ?>

		<h3><?php echo esc_html__( 'Unknown 派送', 'review-cue-for-google' ); ?>（<?php echo esc_html( (string) count( $lists['unknown'] ) ); ?>）</h3>
		<?php if ( empty( $lists['unknown'] ) ) : ?><p><?php echo esc_html__( '無 unknown 派送。', 'review-cue-for-google' ); ?></p><?php else : ?>
		<div class="rc-table-wrap"><table class="widefat striped"><thead><tr><th>Attempt</th><th>Invite</th><th><?php echo esc_html__( '通道', 'review-cue-for-google' ); ?></th><th><?php echo esc_html__( '人工判定', 'review-cue-for-google' ); ?></th></tr></thead><tbody>
		<?php foreach ( $lists['unknown'] as $row ) : ?>
			<tr><td>#<?php echo esc_html( (string) $row['id'] ); ?></td><td>#<?php echo esc_html( (string) $row['invite_id'] ); ?></td><td><?php echo esc_html( (string) $row['channel'] ); ?></td>
			<td><?php $form( 'unknown', (int) $row['id'], [ 'failed' => __( '判定失敗', 'review-cue-for-google' ), 'delivered' => __( '判定已送達', 'review-cue-for-google' ), 'accepted' => __( '判定已接受', 'review-cue-for-google' ) ] ); ?></td></tr>
		<?php endforeach; ?>
		</tbody></table></div><?php endif; ?>

		<h3>Dead letter（<?php echo esc_html( (string) count( $lists['dead_letter'] ) ); ?>）</h3>
		<?php if ( empty( $lists['dead_letter'] ) ) : ?><p><?php echo esc_html__( '無 dead letter。', 'review-cue-for-google' ); ?></p><?php else : ?>
		<div class="rc-table-wrap"><table class="widefat striped"><thead><tr><th>Job</th><th>Invite</th><th><?php echo esc_html__( '類型／通道', 'review-cue-for-google' ); ?></th><th><?php echo esc_html__( '錯誤', 'review-cue-for-google' ); ?></th><th><?php echo esc_html__( '操作', 'review-cue-for-google' ); ?></th></tr></thead><tbody>
		<?php foreach ( $lists['dead_letter'] as $row ) : ?>
			<tr><td>#<?php echo esc_html( (string) $row['id'] ); ?></td><td>#<?php echo esc_html( (string) $row['invite_id'] ); ?></td><td><?php echo esc_html( (string) $row['job_type'] . ' / ' . (string) $row['channel'] ); ?></td><td><?php echo esc_html( (string) $row['last_error'] ); ?></td>
			<td><?php $form( 'dead', (int) $row['id'], [ 'retry' => __( '授權重試', 'review-cue-for-google' ) ] ); ?></td></tr>
		<?php endforeach; ?>
		</tbody></table></div><?php endif; ?>

		<h3><?php echo esc_html__( 'Migration 異常', 'review-cue-for-google' ); ?>（<?php echo esc_html( (string) $migration['exception_count'] ); ?>）</h3>
		<?php if ( empty( $migration['exceptions'] ) ) : ?><p><?php echo esc_html__( '無 migration 異常。', 'review-cue-for-google' ); ?></p><?php else : ?>
		<div class="rc-table-wrap"><table class="widefat striped"><thead><tr><th>Exception</th><th><?php echo esc_html__( '對象', 'review-cue-for-google' ); ?></th><th><?php echo esc_html__( '說明', 'review-cue-for-google' ); ?></th><th><?php echo esc_html__( '操作', 'review-cue-for-google' ); ?></th></tr></thead><tbody>
		<?php foreach ( $migration['exceptions'] as $exception ) :
			$key = (string) ( $exception['key'] ?? ( $exception['type'] . '|' . $exception['entity'] ) ); ?>
			<tr><td><code><?php echo esc_html( (string) $exception['type'] ); ?></code></td><td><?php echo esc_html( (string) $exception['entity'] ); ?></td><td><?php echo esc_html( (string) $exception['detail'] ); ?></td>
			<td><?php $form( 'migration', 0, [ 'resolved' => __( '標記已處置', 'review-cue-for-google' ) ], '<input type="hidden" name="exception_key" value="' . esc_attr( $key ) . '">' ); ?></td></tr>
		<?php endforeach; ?>
		</tbody></table></div><?php endif; ?>
		<?php
	}

	private function render_display_extras(): void {
		$s = $this->effective_settings( $this->admin_tenant() );
		?>
		<h2 class="rc-acc-h2" data-rc-acc="brand-display"><?php echo esc_html__( '品牌與展示設定', 'review-cue-for-google' ); ?></h2>
		<?php if ( '' !== trim( (string) $s['brand_logo_url'] ) ) : ?>
		<p><img class="rc-logo" src="<?php echo esc_url( (string) $s['brand_logo_url'] ); ?>" alt="<?php echo esc_attr( (string) $s['shop_name'] ); ?>"></p>
		<?php endif; ?>
		<p class="description"><?php echo esc_html__( '店名／LOGO／主題色在「設定」區手動維護（CSS 變數 --rc-primary 等）；評價牆預設值（數量／版型）也在設定區。', 'review-cue-for-google' ); ?></p>
		<h3><?php echo esc_html__( '評價牆預覽', 'review-cue-for-google' ); ?></h3>
		<?php echo $this->render_wall( [] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Wall escapes dynamic values. ?>
		<?php
	}

	private function render_settings_extras( bool $is_admin ): void {
		$s    = $this->settings();
		$plan = ReviewCue_Entitlement::resolve( new ReviewCue_Config( $s ) )->plan();
		?>
		<h2 class="rc-acc-h2" data-rc-acc="version-plan"><?php echo esc_html__( '版本與方案', 'review-cue-for-google' ); ?></h2>
		<table class="widefat striped" style="max-width:900px">
			<tr><td><?php echo esc_html__( '外掛版本', 'review-cue-for-google' ); ?></td><td><?php echo esc_html( REVIEWCUE_VERSION ); ?></td></tr>
			<tr><td>Build ID</td><td><code><?php echo esc_html( REVIEWCUE_BUILD_ID ); ?></code></td></tr>
			<tr><td>Schema</td><td><?php echo esc_html( ReviewCue_Schema::SCHEMA_VERSION ); ?></td></tr>
			<tr><td><?php echo esc_html__( '方案（Entitlement）', 'review-cue-for-google' ); ?></td><td><?php echo esc_html( strtoupper( $plan ) ); ?></td></tr>
			<tr><td><?php echo esc_html__( '移除模式', 'review-cue-for-google' ); ?></td><td><code><?php echo esc_html( ReviewCue_Uninstall_Plan::normalise_mode( (string) $s['uninstall_mode'] ) ); ?></code>（<?php echo esc_html__( '預設 keep：移除外掛不刪資料、保留退訂', 'review-cue-for-google' ); ?>）</td></tr>
		</table>
		<?php if ( $is_admin ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:12px 0">
			<input type="hidden" name="action" value="reviewcue_export_data">
			<?php wp_nonce_field( 'reviewcue_export_data' ); ?>
			<label><input type="checkbox" name="reviewcue_confirm" value="1"> <?php echo esc_html__( '二次確認匯出（設定不含金鑰）', 'review-cue-for-google' ); ?></label>
			<?php submit_button( __( '匯出設定與資料筆數（JSON）', 'review-cue-for-google' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php endif; ?>
		<?php
	}

	public function admin_page(): void {
		if ( ! $this->can_do( 'view_dashboard' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'review-cue-for-google' ) );
		}
		global $wpdb;
		$s        = $this->settings();
		$stats    = $this->stats( 30, $this->admin_tenant() );
		$is_admin = current_user_can( 'manage_options' );
		// PII unmasked only for admins (manager masking configurable).
		$unmasked = $is_admin || empty( $s['manager_pii_masked'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice flag.
		$notice = isset( $_GET['reviewcue_notice'] ) ? sanitize_key( wp_unslash( $_GET['reviewcue_notice'] ) ) : '';
		$messages = [
			'saved'          => '設定已儲存。',
			'bad_google_url' => 'Google 評價連結格式不正確（只接受 g.page、search.google.com writereview、Google Maps 連結），未儲存該欄位。',
			'manual'         => '手動邀請已處理，結果如下。',
			'api_key'        => 'API Key 已產生，請立即複製保存（只顯示這一次）。',
			'webhook_secret' => 'Webhook Secret 已重新產生，請同步更新 BookCue 的 webhook 設定。',
			'manual_review'  => '評價已新增到展示牆。',
			'replied'        => '回覆已送出到 Google。',
			'reply_draft_saved' => '回覆草稿已儲存（未串 GBP API，請複製到 Google 商家檔案回覆）。',
			'reply_error'    => '回覆處理失敗，請看下方訊息。',
			'confirm_required' => '此為敏感操作，請勾選二次確認後再送出。',
			'migration_ran' => 'Migration 已執行（可逆階段），結果見下方 Migration 區塊。',
			'migration_failed' => 'Migration 未能執行，請看下方 Migration 區塊狀態。',
			'migration_cutover_done' => 'Cutover 已完成，進入 Post-Monitoring。',
			'migration_pii_cleared' => '明文 PII 已清除，不可逆切斷點已記錄；清除後不承諾降版。',
			'migration_gate_refused' => 'Gated 操作被拒絕：需對帳通過、備份已驗證並勾選二次確認。',
			'wizard_google_saved' => 'Google 設定已確認／儲存。',
			'wizard_test' => '測試邀請已處理，結果見精靈步驟 3。',
			'wizard_step' => '精靈進度已更新。',
			'maintenance_done' => '維護操作已完成（詳見下方結果）。',
		];
		$new_key = get_transient( 'reviewcue_new_api_key_' . get_current_user_id() );
		if ( $new_key ) {
			delete_transient( 'reviewcue_new_api_key_' . get_current_user_id() );
		}
		$manual = get_transient( 'reviewcue_manual_result_' . get_current_user_id() );
		if ( $manual ) {
			delete_transient( 'reviewcue_manual_result_' . get_current_user_id() );
		}
		$new_secret = $is_admin ? get_transient( 'reviewcue_new_webhook_secret_' . get_current_user_id() ) : false;
		if ( $new_secret ) {
			delete_transient( 'reviewcue_new_webhook_secret_' . get_current_user_id() );
		}
		// Tenant-scoped recent feedback, PII masked by role.
		$recent = array_map(
			fn( $r ) => ReviewCue_Security::mask_invite( $this->hydrate_invite( is_array( $r ) ? $r : [] ), $unmasked ),
			$this->repository( $this->admin_tenant() )->recent_feedback_invites( 20 )
		);
		// Exact-match search (後台僅精確搜尋): email/phone/name via HMAC
		// hash, booking_ref exact. Nonce-verified GET form.
		$search_q       = '';
		$search_type    = '';
		$search_results = null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified immediately below when present.
		if ( isset( $_GET['reviewcue_q'] ) && '' !== trim( sanitize_text_field( wp_unslash( $_GET['reviewcue_q'] ) ) ) ) {
			check_admin_referer( 'reviewcue_exact_search' );
			$search_q    = sanitize_text_field( wp_unslash( $_GET['reviewcue_q'] ) );
			$search_type = isset( $_GET['reviewcue_qtype'] ) ? sanitize_key( wp_unslash( $_GET['reviewcue_qtype'] ) ) : '';
			$search_results = array_map(
				fn( $r ) => ReviewCue_Security::mask_invite( $this->hydrate_invite( is_array( $r ) ? $r : [] ), $unmasked ),
				ReviewCue_Security::exact_search( $this->repository( $this->admin_tenant() ), $this->crypto( $this->admin_tenant() ), $search_q, $search_type )
			);
		}
		$public_url = $this->invite_url( 'public' );
		// Stage 6 six zones under the single menu.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only zone selector.
		$zone = isset( $_GET['zone'] ) ? sanitize_key( wp_unslash( $_GET['zone'] ) ) : 'overview';
		if ( ! isset( ReviewCue_Brand::zones()[ $zone ] ) ) {
			$zone = 'overview';
		}
		?>
		<div class="wrap reviewcue-admin">
		<style><?php echo esc_html( ReviewCue_Brand::css( $s ) ); ?></style>
		<h1>ReviewCue – Google 評價導流</h1>
		<nav class="nav-tab-wrapper" aria-label="ReviewCue">
		<?php foreach ( ReviewCue_Brand::zones() as $zone_slug => $zone_label ) : ?>
			<a class="nav-tab <?php echo $zone_slug === $zone ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( [ 'page' => 'reviewcue', 'zone' => $zone_slug ], admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html( $zone_label ); ?></a>
		<?php endforeach; ?>
		</nav>
		<p class="description">Version <?php echo esc_html( REVIEWCUE_VERSION ); ?> · Build ID <code><?php echo esc_html( REVIEWCUE_BUILD_ID ); ?></code> · Schema <?php echo esc_html( ReviewCue_Schema::SCHEMA_VERSION ); ?></p>
		<?php $delivery_stats = $stats['delivery'] ?? []; $backlog = $stats['backlog'] ?? []; $recon = $stats['reconciliation'] ?? []; ?>
		<p class="description">派送（全期、不含測試邀請、一邀請一桶）：已接受 sent（provider 已接受）<?php echo esc_html( (string) ( $delivery_stats['sent'] ?? 0 ) ); ?> · 已確認送達 delivered（delivered callback 確認）<?php echo esc_html( (string) ( $delivery_stats['delivered'] ?? 0 ) ); ?> · 已開啟但未確認送達（callback 未回，待對帳）<?php echo esc_html( (string) ( $delivery_stats['opened_without_delivered_confirmation'] ?? 0 ) ); ?> · 失敗 <?php echo esc_html( (string) ( $delivery_stats['failed'] ?? 0 ) ); ?> · 未知 <?php echo esc_html( (string) ( $delivery_stats['unknown'] ?? 0 ) ); ?> · 待派送 <?php echo esc_html( (string) ( $backlog['due_count'] ?? 0 ) ); ?><br>delivered 只算 callback 確認，opened 算落地頁開啟；已開啟代表連結已到達，callback 未回時 delivered 可少於 opened（見待對帳）。<br><?php echo esc_html( (string) ( $backlog['recommendation'] ?? '' ) ); ?></p>
		<?php if ( [] !== $recon ) : ?>
		<p class="description">邀請對帳（全期）：總邀請 <?php echo esc_html( (string) ( $recon['total'] ?? 0 ) ); ?> ＝ 測試 <?php echo esc_html( (string) ( $recon['test'] ?? 0 ) ); ?> ＋ 正式 <?php echo esc_html( (string) ( $recon['formal'] ?? 0 ) ); ?>；正式 ＝ 分桶 <?php echo esc_html( (string) ( $recon['bucket_sum'] ?? 0 ) ); ?>（有派送嘗試）＋ 未嘗試 <?php echo esc_html( (string) ( $recon['no_attempt'] ?? 0 ) ); ?>（排程中 <?php echo esc_html( (string) ( $recon['no_attempt_scheduled'] ?? 0 ) ); ?>／已抑制 <?php echo esc_html( (string) ( $recon['no_attempt_suppressed'] ?? 0 ) ); ?>／已取消 <?php echo esc_html( (string) ( $recon['no_attempt_cancelled'] ?? 0 ) ); ?>／其他 <?php echo esc_html( (string) ( $recon['no_attempt_other'] ?? 0 ) ); ?>）<?php echo ! empty( $recon['balanced'] ) ? '，對帳平衡' : '，<strong>對帳不平衡，請查 orphan attempt</strong>'; ?>。失敗 <?php echo esc_html( (string) ( $recon['failed'] ?? 0 ) ); ?>（attempt 分桶）／Dead <?php echo esc_html( (string) ( $recon['dead_letter_jobs'] ?? 0 ) ); ?> job（<?php echo esc_html( (string) ( $recon['dead_letter_invites'] ?? 0 ) ); ?> 邀請）／needs_mapping <?php echo esc_html( (string) ( $recon['needs_mapping_invites'] ?? 0 ) ); ?> 邀請＋<?php echo esc_html( (string) ( $recon['needs_mapping_events'] ?? 0 ) ); ?> 事件為不同軸，交集：失敗∩Dead <?php echo esc_html( (string) ( $recon['failed_and_dead'] ?? 0 ) ); ?>、失敗∩needs_mapping <?php echo esc_html( (string) ( $recon['failed_and_needs_mapping'] ?? 0 ) ); ?>、Dead∩needs_mapping <?php echo esc_html( (string) ( $recon['dead_and_needs_mapping'] ?? 0 ) ); ?>，不可直接相加。</p>
		<?php endif; ?>
		<?php if ( isset( $messages[ $notice ] ) ) : ?>
		<div class="notice notice-<?php echo in_array( $notice, [ 'bad_google_url' ], true ) ? 'error' : 'success'; ?> is-dismissible"><p><?php echo esc_html( $messages[ $notice ] ); ?></p></div>
		<?php endif; ?>
		<?php if ( $new_key && $is_admin ) : ?>
		<div class="notice notice-warning"><p>新的 API Key：<code><?php echo esc_html( (string) $new_key ); ?></code></p></div>
		<?php endif; ?>
		<?php if ( $new_secret ) : ?>
		<div class="notice notice-warning"><p>新的 Webhook Secret（只顯示這一次，請同步更新 BookCue）：<code><?php echo esc_html( (string) $new_secret ); ?></code></p></div>
		<?php endif; ?>
		<?php if ( is_array( $manual ) ) : ?>
		<div class="notice notice-info"><p>
		<?php if ( ! empty( $manual['error'] ) ) : ?>
		<?php echo esc_html( (string) $manual['error'] ); ?>
		<?php elseif ( ! empty( $manual['skipped'] ) ) : ?>
		已略過（<?php echo esc_html( (string) ( $manual['reason'] ?? '' ) ); ?>）：冷卻期內或顧客已取消訂閱。勾選「略過冷卻期」可強制建立。
		<?php else : ?>
		邀請連結：<code><?php echo esc_html( (string) $manual['invite_url'] ); ?></code><br>
		<?php endif; ?>
		</p></div>
		<?php endif; ?>

		<?php if ( 'wizard' === $zone ) : $this->render_wizard_zone( $is_admin ); endif; ?>

		<?php if ( 'overview' === $zone ) : ?>
		<?php $this->render_wizard_checklist(); ?>
			<div class="rc-cards" style="margin:16px 0">
		<?php
		$cards = [
			'近 30 天邀請' => $stats['invites'],
			'已寄送（sent）' => $stats['sent'],
			'已確認送達（callback）' => $stats['delivered_confirmed'] ?? 0,
			'已開啟（寄送後）' => $stats['opened'],
			'Google 點擊'  => $stats['google_clicks'],
			'點擊率 CTR（Google 點擊／已寄送）' => null !== $stats['click_rate'] ? round( $stats['click_rate'] * 100, 1 ) . '%（' . (int) $stats['google_clicks'] . '/' . (int) $stats['sent'] . '）' : '—（分母已寄送 0）',
			'開啟率（已開啟／已寄送）' => null !== ( $stats['open_rate'] ?? null ) ? round( $stats['open_rate'] * 100, 1 ) . '%（' . (int) $stats['opened'] . '/' . (int) $stats['sent'] . '）' : '—（分母已寄送 0）',
			'私下回饋'     => $stats['feedback'],
			'低分（≤3）'   => $stats['low_ratings'],
			'平均星等'     => null !== $stats['avg_rating'] ? $stats['avg_rating'] : '—',
		];
		foreach ( $cards as $label => $value ) :
		?>
		<div style="background:#fff;border:1px solid #e2ddd5;border-radius:12px;padding:14px 18px;min-width:110px">
		<div style="font-size:24px;font-weight:700"><?php echo esc_html( (string) $value ); ?></div>
		<div style="color:#595959"><?php echo esc_html( $label ); ?></div>
		</div>
		<?php endforeach; ?>
		</div>

		<p class="description">統計口徑（近 30 天、不含測試邀請）：已寄送＝provider 已接受（sent_at）；已確認送達＝delivered callback 確認（delivery_confirmed_at）；已開啟＝寄送後落地頁 JS beacon（sent_at 與 opened_at 皆有），已開啟代表連結已到達；未寄送先開啟（queued／suppressed）不計入開啟率／CTR 分子，列待對帳異常。CTR＝Google 點擊／已寄送，開啟率＝已開啟／已寄送，分母皆為已寄送（非 opened、非 delivered）。測試邀請（wizard_test）不入統計，近 30 天測試開啟 <?php echo esc_html( (string) ( $stats['test_opened'] ?? 0 ) ); ?> 筆另計。<?php if ( ( $stats['opened_without_delivered_confirmation'] ?? 0 ) > 0 ) : ?><strong>注意：近 30 天有 <?php echo esc_html( (string) $stats['opened_without_delivered_confirmation'] ); ?> 筆已開啟但未確認送達，delivered callback 可能未回，請到「待對帳」確認。</strong><?php endif; ?></p>
		<div class="notice notice-info inline" style="margin:0 0 16px"><p>
		<strong>合規原則（Google 政策）：</strong>所有顧客收到同一份邀請、落地頁永遠同時顯示 Google 按鈕與私下回饋，不依星等分流、不提供折扣或贈品換評價、不要求五星或指定內容。違反會導致評價被移除、商家檔案受限。
		</p></div>
		<?php $this->render_overview_extras( $this->admin_data()->overview( 30 ) ); ?>
		<?php endif; // overview ?>

		<?php if ( 'reconciliation' === $zone ) : $this->render_reconciliation_zone(); endif; ?>

		<?php if ( 'settings' === $zone ) : ?>
		<?php
		// Stage 5 migration UI, now in the settings zone (gated).
		$migration_status = $this->migration()->status();
		$migration_result = get_transient( 'reviewcue_migration_result_' . get_current_user_id() );
		if ( $migration_result ) {
			delete_transient( 'reviewcue_migration_result_' . get_current_user_id() );
		}
		?>
		<h2 class="rc-acc-h2" data-rc-acc="migration">Migration 1.2.3 → 1.3.0</h2>
		<p class="description">
			階段：<code><?php echo esc_html( (string) $migration_status['phase'] ); ?></code> ·
			對帳完成：<?php echo $migration_status['complete'] ? '是' : '否'; ?> ·
			Checkpoint invite #<?php echo esc_html( (string) $migration_status['checkpoint'] ); ?> ·
			待人工處置 exception：<?php echo esc_html( (string) $migration_status['exception_count'] ); ?> ·
			仍有明文 PII 的邀請：<?php echo esc_html( (string) $migration_status['plaintext_rows'] ); ?>
			<?php if ( ! empty( $migration_status['dual_read_since'] ) ) : ?>
			· 雙讀觀察期自 <?php echo esc_html( (string) $migration_status['dual_read_since'] ); ?>（建議 <?php echo esc_html( (string) $migration_status['observation_days'] ); ?> 天）
			<?php endif; ?>
			<?php if ( ! empty( $migration_status['cutover_at'] ) ) : ?>
			· Cutover：<?php echo esc_html( (string) $migration_status['cutover_at'] ); ?>
			<?php endif; ?>
			<?php if ( ! empty( $migration_status['irreversible_cutpoint_at'] ) ) : ?>
			· <strong>不可逆切斷點：<?php echo esc_html( (string) $migration_status['irreversible_cutpoint_at'] ); ?>（明文已清，不承諾降版）</strong>
			<?php endif; ?>
		</p>
		<?php if ( is_array( $migration_result ) ) : ?>
		<div class="notice notice-<?php echo ! empty( $migration_result['ok'] ) ? 'success' : 'error'; ?> inline"><p>
			<?php echo esc_html( (string) wp_json_encode( $migration_result, JSON_UNESCAPED_UNICODE ) ); ?>
		</p></div>
		<?php endif; ?>
		<?php if ( ! empty( $migration_status['exceptions'] ) ) : ?>
		<table class="widefat striped" style="max-width:900px"><thead><tr><th>Exception</th><th>對象</th><th>說明</th></tr></thead><tbody>
		<?php foreach ( array_slice( $migration_status['exceptions'], 0, 50 ) as $exception ) : ?>
			<tr><td><code><?php echo esc_html( (string) $exception['type'] ); ?></code></td>
			<td><?php echo esc_html( (string) $exception['entity'] ); ?></td>
			<td><?php echo esc_html( (string) $exception['detail'] ); ?></td></tr>
		<?php endforeach; ?>
		</tbody></table>
		<?php endif; ?>
		<?php if ( $is_admin ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:12px 0">
			<input type="hidden" name="action" value="reviewcue_migration_run">
			<?php wp_nonce_field( 'reviewcue_migration_run' ); ?>
			<button type="submit" class="button button-primary">執行／續跑 Migration（可逆階段）</button>
			<span class="description">Preflight → Schema → Backfill → 對帳 → 驗證；不含 cutover、不清明文，可重跑。</span>
		</form>
		<div class="notice notice-warning inline" style="margin:12px 0"><p>
			<strong>以下為 gated 不可逆操作，預設不執行，由管理員在備份驗證後自行決定時機。</strong>
			兩者都要求對帳已通過、勾選「備份已驗證」與二次確認；明文清除後不承諾降版。
		</p></div>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:8px 0">
			<input type="hidden" name="action" value="reviewcue_migration_cutover">
			<?php wp_nonce_field( 'reviewcue_migration_cutover' ); ?>
			<label><input type="checkbox" name="reviewcue_backup_verified" value="1"> 備份已完成並驗證可還原</label>
			<label><input type="checkbox" name="reviewcue_confirm" value="1"> 二次確認執行 Cutover</label>
			<button type="submit" class="button">執行 Cutover（gated）</button>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:8px 0 20px">
			<input type="hidden" name="action" value="reviewcue_migration_clear_pii">
			<?php wp_nonce_field( 'reviewcue_migration_clear_pii' ); ?>
			<label><input type="checkbox" name="reviewcue_backup_verified" value="1"> 備份已完成並驗證可還原</label>
			<label><input type="checkbox" name="reviewcue_confirm" value="1"> 二次確認清除明文 PII（不可逆）</label>
			<button type="submit" class="button">清除明文 PII（gated、不可逆）</button>
		</form>
		<?php endif; ?>

		<?php if ( $is_admin ) : ?>
		<h2>設定</h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="reviewcue_save_settings">
		<?php wp_nonce_field( 'reviewcue_save_settings' ); ?>
		<table class="form-table" role="presentation">
		<tr><th scope="row">啟用</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked( ! empty( $s['enabled'] ) ); ?>> 啟用評價導流</label></td></tr>
		<?php $rc_shop = reviewcue_shop_name_field_state( $this->effective_settings( $this->admin_tenant() ), false, (string) $s['shop_name'] ); ?>
		<tr><th scope="row"><label for="rc-shop">店名</label></th><td>
		<input id="rc-shop" name="shop_name" class="regular-text" value="<?php echo esc_attr( $rc_shop['value'] ); ?>" placeholder="尚未設定店名"<?php echo $rc_shop['editable'] ? '' : ' readonly'; ?>>
		<?php if ( 'synced' === $rc_shop['notice_key'] ) : ?>
		<p class="description">同步店名（唯讀）。<?php echo '' !== $rc_shop['manual_kept'] ? '手動店名保留中。' : ''; ?></p>
		<?php elseif ( 'linked_pending' === $rc_shop['notice_key'] ) : ?>
		<p class="description"><strong>店名未設定。</strong>請手動輸入店名。</p>
		<?php elseif ( 'unset' === $rc_shop['notice_key'] ) : ?>
		<p class="description"><strong>店名未設定。</strong>請在此手動輸入保存。設定前顧客文案暫以站名作最後 fallback，後台不以站名充店名。</p>
		<?php else : ?>
		<p class="description">手動店名。</p>
		<?php endif; ?>
		</td></tr>
		<tr><th scope="row"><label for="rc-invite-base">邀請連結品牌網域</label></th><td>
		<input id="rc-invite-base" name="invite_link_base_url" class="large-text" value="<?php echo esc_attr( (string) ( $s['invite_link_base_url'] ?? '' ) ); ?>" placeholder="https://review.你的店家網域">
		<p class="description">選填。LINE／Email 邀請連結改用店家品牌網域（須 https，且該網域／路徑要能轉到本站並保留 ?reviewcue_invite= 參數；含路徑如 https://店家網域/review 會接成 /review/?reviewcue_invite=…），降低顧客誤認詐騙。留空或格式錯誤自動用本站根目錄連結（/?reviewcue_invite=…，不需 review 頁面）。舊連結 /review/?rc=… 仍可開啟。</p>
		</td></tr>
		<tr><th scope="row"><label for="rc-url">Google 評價連結</label></th><td>
		<input id="rc-url" name="google_review_url" class="large-text" value="<?php echo esc_attr( (string) $s['google_review_url'] ); ?>" placeholder="https://g.page/r/xxxx/review">
		<p class="description">在 Google 商家檔案 →「閱讀評價」→「取得更多評價」複製連結貼上（建議）。或只填下方 Place ID 自動產生。</p>
		</td></tr>
		<tr><th scope="row"><label for="rc-place">Google Place ID</label></th><td><input id="rc-place" name="place_id" class="regular-text" value="<?php echo esc_attr( (string) $s['place_id'] ); ?>" placeholder="ChIJ..."></td></tr>
		<tr><th scope="row">寄送時機</th><td>
		服務完成後 <input type="number" name="delay_hours" min="0" max="168" value="<?php echo esc_attr( (string) $s['delay_hours'] ); ?>" style="width:70px"> 小時寄出；
		同一顧客冷卻 <input type="number" name="cooldown_days" min="0" max="730" value="<?php echo esc_attr( (string) $s['cooldown_days'] ); ?>" style="width:70px"> 天；
		連結有效 <input type="number" name="expiry_days" min="1" max="365" value="<?php echo esc_attr( (string) $s['expiry_days'] ); ?>" style="width:70px"> 天
		</td></tr>
		<tr><th scope="row">提醒</th><td><label><input type="checkbox" name="reminder_enabled" value="1" <?php checked( ! empty( $s['reminder_enabled'] ) ); ?>> 未點擊時提醒一次，寄出後</label>
		<input type="number" name="reminder_after_days" min="1" max="30" value="<?php echo esc_attr( (string) $s['reminder_after_days'] ); ?>" style="width:70px"> 天</td></tr>
		<tr><th scope="row">自動觸發</th><td>
		<label><input type="checkbox" name="bookcue_auto" value="1" <?php checked( ! empty( $s['bookcue_auto'] ) ); ?>> BookCue 預約完成（completed）時自動建立邀請</label><br>
		<label><input type="checkbox" name="allow_public" value="1" <?php checked( ! empty( $s['allow_public'] ) ); ?>> 允許公開連結（櫃檯 QR Code 用）：</label>
		<code><?php echo esc_html( $public_url ); ?></code>
		</td></tr>
		<tr><th scope="row"><label for="rc-notify">回饋通知信箱</label></th><td>
		<input id="rc-notify" name="feedback_notify_email" type="email" class="regular-text" value="<?php echo esc_attr( (string) $s['feedback_notify_email'] ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
		<label><input type="checkbox" name="notify_all_feedback" value="1" <?php checked( ! empty( $s['notify_all_feedback'] ) ); ?>> 所有回饋都通知（預設只通知 ≤3 星）</label>
		</td></tr>
		<tr><th scope="row">進階設定</th><td><button type="button" id="rc-adv-toggle" class="button" aria-expanded="false">進階設定（展開）</button>
		<p class="description">Webhook、文案、品牌、評價牆等進階項目預設摺疊；基本設定在上方，快速上線請用精靈。</p><noscript><style>.reviewcue-admin tr.rc-adv{display:table-row!important}#rc-adv-toggle{display:none}</style></noscript></td></tr>
		<tr class="rc-adv" hidden><th scope="row"><label for="rc-hook">回饋 Webhook</label></th><td>
		<input id="rc-hook" name="feedback_webhook_url" class="large-text" value="<?php echo esc_attr( (string) $s['feedback_webhook_url'] ); ?>" placeholder="https://example.com/webhooks/reviewcue">
		<p class="description">低分／回饋事件 POST 到你自己的系統（HMAC 簽章 X-ReviewCue-Signature）。</p>
		<input name="feedback_webhook_secret" type="password" class="regular-text" value="" placeholder="Webhook 簽章密鑰（留空不變更）" autocomplete="new-password">
		</td></tr>
					<tr class="rc-adv" hidden><th scope="row"><label for="rc-subject">Email 主旨</label></th><td><input id="rc-subject" name="email_subject" class="large-text" value="<?php echo esc_attr( (string) $s['email_subject'] ); ?>"></td></tr>
		<tr class="rc-adv" hidden><th scope="row"><label for="rc-body">Email 內容</label></th><td><textarea id="rc-body" name="email_body" rows="8" class="large-text"><?php echo esc_textarea( (string) $s['email_body'] ); ?></textarea>
		<p class="description">可用變數：{name} {shop} {service} {date} {link}</p></td></tr>
		<tr class="rc-adv" hidden><th scope="row">冷卻與靜默</th><td>
		<label>未點擊未回饋冷卻 <input type="number" name="cooldown_days_no_engagement" min="0" max="730" value="<?php echo esc_attr( (string) $s['cooldown_days_no_engagement'] ); ?>" style="width:70px"> 天</label>
		<label><input type="checkbox" name="cooldown_use_no_engagement" value="1" <?php checked( ! empty( $s['cooldown_use_no_engagement'] ) ); ?>> 啟用未互動冷卻</label><br>
		<label>靜默時段 <input type="number" name="quiet_hours_start" min="0" max="23" value="<?php echo esc_attr( (string) $s['quiet_hours_start'] ); ?>" style="width:60px"> 時至 <input type="number" name="quiet_hours_end" min="0" max="23" value="<?php echo esc_attr( (string) $s['quiet_hours_end'] ); ?>" style="width:60px"> 時（店家時區）</label>
		<input name="store_timezone" value="<?php echo esc_attr( (string) $s['store_timezone'] ); ?>" placeholder="Asia/Taipei（留空用站台時區）">
		</td></tr>
		<tr class="rc-adv" hidden><th scope="row">品牌</th><td>
		<input name="brand_logo_url" class="large-text" value="<?php echo esc_attr( (string) $s['brand_logo_url'] ); ?>" placeholder="LOGO URL">
		<p class="description">主題色（CSS 變數）：主色 <input type="color" name="brand_primary_color" value="<?php echo esc_attr( ReviewCue_Brand::color( (string) $s['brand_primary_color'], '#1a73e8' ) ); ?>">
		強調 <input type="color" name="brand_accent_color" value="<?php echo esc_attr( ReviewCue_Brand::color( (string) $s['brand_accent_color'], '#f5a623' ) ); ?>">
		背景 <input type="color" name="brand_bg_color" value="<?php echo esc_attr( ReviewCue_Brand::color( (string) $s['brand_bg_color'], '#f6f4f1' ) ); ?>">
		文字 <input type="color" name="brand_text_color" value="<?php echo esc_attr( ReviewCue_Brand::color( (string) $s['brand_text_color'], '#26221f' ) ); ?>"></p>
		<label>內文字體 <input type="number" name="font_size_px" min="17" max="28" value="<?php echo esc_attr( (string) ReviewCue_Brand::font_size( $s ) ); ?>" style="width:60px"> px（最低 17）</label>
		</td></tr>
		<tr class="rc-adv" hidden><th scope="row">評價牆預設</th><td>
		<label>數量 <input type="number" name="wall_count" min="1" max="30" value="<?php echo esc_attr( (string) $s['wall_count'] ); ?>" style="width:60px"></label>
		</td></tr>
		<tr class="rc-adv" hidden><th scope="row">隱私與移除</th><td>
		<select name="uninstall_mode">
		<option value="keep" <?php selected( 'keep' === $s['uninstall_mode'] ); ?>>移除外掛保留全部資料（預設，保留退訂）</option>
		<option value="delete_data" <?php selected( 'delete_data' === $s['uninstall_mode'] ); ?>>移除時刪資料，但保留退訂／同意</option>
		<option value="delete_all" <?php selected( 'delete_all' === $s['uninstall_mode'] ); ?>>移除時刪全部（含退訂，不可逆）</option>
		</select>
		<p class="description">停用不刪資料；匯出在下方「版本與方案」；刪資料與匯出分開，預設不刪退訂。</p>
		</td></tr>
		</table>
		<p><label><input type="checkbox" name="reviewcue_confirm" value="1"> 二次確認：我確認要儲存以上設定（含金鑰變更）</label></p>
		<?php submit_button( '儲存設定' ); ?>
		</form>
		<?php endif; ?>
		<?php $this->render_settings_extras( $is_admin ); ?>
		<?php endif; // settings (migration + form) ?>

		<?php if ( 'invites' === $zone ) : ?>
		<h2>精確搜尋邀請</h2>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
		<input type="hidden" name="page" value="reviewcue">
		<input type="hidden" name="zone" value="invites">
		<?php wp_nonce_field( 'reviewcue_exact_search' ); ?>
		<p>
		<input name="reviewcue_q" class="regular-text" value="<?php echo esc_attr( $search_q ); ?>" placeholder="完整 Email／電話／姓名／預約編號（精確比對）">
		<select name="reviewcue_qtype">
		<option value="" <?php selected( '' === $search_type ); ?>>自動判斷</option>
		<option value="email" <?php selected( 'email' === $search_type ); ?>>Email</option>
		<option value="phone" <?php selected( 'phone' === $search_type ); ?>>電話</option>
		<option value="name" <?php selected( 'name' === $search_type ); ?>>姓名</option>
		<option value="booking_ref" <?php selected( 'booking_ref' === $search_type ); ?>>預約編號</option>
		</select>
		<?php submit_button( '搜尋', 'secondary', 'submit', false ); ?>
		</p>
		</form>
		<?php if ( null !== $search_results ) : ?>
		<?php if ( empty( $search_results ) ) : ?>
		<p>查無符合的邀請（精確比對，不支援模糊搜尋）。</p>
		<?php else : ?>
		<table class="widefat striped">
		<thead><tr><th>建立時間</th><th>顧客</th><th>Email</th><th>電話</th><th>服務</th><th>狀態</th><th>預約編號</th></tr></thead>
		<tbody>
		<?php foreach ( $search_results as $r ) : ?>
		<tr>
		<td><?php echo esc_html( get_date_from_gmt( (string) $r['created_at'], 'Y-m-d H:i' ) ); ?></td>
		<td><?php echo esc_html( (string) $r['contact_name'] ); ?></td>
		<td><?php echo esc_html( (string) $r['email'] ); ?></td>
		<td><?php echo esc_html( (string) $r['phone'] ); ?></td>
		<td><?php echo esc_html( (string) $r['service_name'] ); ?></td>
		<td><?php echo esc_html( (string) ( $r['invite_status'] ?? $r['status'] ) ); ?></td>
		<td><?php echo esc_html( (string) ( $r['booking_ref'] ?? '' ) ); ?></td>
		</tr>
		<?php endforeach; ?>
		</tbody>
		</table>
		<?php endif; ?>
		<?php endif; ?>

		<h2>手動建立邀請</h2>
		<form method="post" class="rc-manual-invite-form" onsubmit="return this.rc_create_invite&&this.rc_create_invite.value==='1'" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<input type="hidden" name="rc_create_invite" value="">
		<input type="hidden" name="action" value="reviewcue_manual_invite">
		<?php wp_nonce_field( 'reviewcue_manual_invite' ); ?>
		<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( ReviewCue_Invitation_Service::uuid() ); ?>">
		<p>
		<input name="name" placeholder="顧客姓名">
		<input name="email" type="email" placeholder="Email">
		<input name="phone" placeholder="電話">
		<input name="service" placeholder="服務項目">
		</p>
		<p>
		<label><input type="checkbox" name="send_email" value="1" checked> 寄 Email</label>
		<label><input type="checkbox" name="send_now" value="1"> 立即寄（不延遲）</label>
		<label><input type="checkbox" name="force" value="1"> 略過冷卻期</label>
		<button type="button" id="rc-create-invite-btn" class="button button-secondary">建立邀請</button>
		<noscript><span style="color:#666">建立邀請需啟用 JavaScript（避免誤送出）。</span></noscript>
		</p>
		</form>
		<?php $this->render_invites_zone( $unmasked ); ?>
		<?php endif; // invites ?>

		<?php if ( 'reputation' === $zone ) : ?>
<h2>聲譽 Inbox</h2>
			<?php
			$synced = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}reviewcue_reviews WHERE tenant_id = %d ORDER BY published_at DESC, id DESC LIMIT 20", $this->admin_tenant()->tenant_id() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom plugin table; values bound via $wpdb->prepare() placeholders, only the internal table name is interpolated.
			if ( empty( $synced ) ) :
				?>
				<p>尚無評價。用下方表單手動新增展示用評價。</p>
			<?php else : ?>
				<table class="widefat striped">
					<thead><tr><th>時間</th><th>星等</th><th>顧客</th><th>評價內容</th><th>回覆</th></tr></thead>
					<tbody>
					<?php foreach ( $synced as $r ) : ?>
						<tr>
							<td><?php echo esc_html( ! empty( $r['published_at'] ) ? get_date_from_gmt( (string) $r['published_at'], 'Y-m-d' ) : '—' ); ?></td>
							<td><?php echo esc_html( str_repeat( '★', (int) $r['rating'] ) ); ?></td>
							<td><?php echo esc_html( (string) $r['author_name'] ); ?></td>
							<td><?php echo esc_html( (string) $r['text'] ); ?></td>
							<td style="min-width:280px">
								<?php if ( ! empty( $r['replied_at'] ) ) : ?>
									<span style="color:#2e6b34">已回覆：</span><?php echo esc_html( (string) $r['reply_text'] ); ?>
								<?php else : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<input type="hidden" name="action" value="reviewcue_reply_review">
										<input type="hidden" name="review_id" value="<?php echo esc_attr( (string) $r['id'] ); ?>">
										<?php wp_nonce_field( 'reviewcue_reply_review' ); ?>
										<textarea name="reply_text" rows="3" style="width:100%"><?php echo esc_textarea( '' !== (string) $r['reply_text'] ? (string) $r['reply_text'] : $this->reply_draft( (int) $r['rating'], (string) $r['author_name'] ) ); ?></textarea>
										<?php submit_button( '儲存回覆', 'small', 'submit', false ); ?>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="reviewcue_manual_review">
				<?php wp_nonce_field( 'reviewcue_manual_review' ); ?>
				<p>
					<input name="author_name" placeholder="顧客名稱" required>
					<select name="rating"><option value="5">★★★★★</option><option value="4">★★★★</option><option value="3">★★★</option><option value="2">★★</option><option value="1">★</option></select>
					<input name="text" placeholder="評價內容" style="width:320px" required>
					<?php submit_button( '手動新增評價（展示用）', 'secondary', 'submit', false ); ?>
				</p>
			</form>
		<?php endif; // reputation (reviews) ?>

		<?php if ( 'display' === $zone ) : ?>
		<?php $this->render_display_extras(); ?>
			<h2 class="rc-acc-h2" data-rc-acc="wall">網站評價展示牆</h2>
			<p>把短碼貼到任一頁面，或在區塊編輯器搜尋「Review Cue 評價牆」：</p>
			<p><code>[reviewcue_wall count="6" layout="grid"]</code>（layout 可選 grid／list）</p>

			<h2 class="rc-acc-h2" data-rc-acc="qr-stand">QR 立牌產生器</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" target="_blank">
				<input type="hidden" name="action" value="reviewcue_stand">
				<?php wp_nonce_field( 'reviewcue_stand' ); ?>
				<p>
					<input name="headline" value="喜歡這次的體驗嗎？" style="width:220px">
					<input name="subtext" value="掃描 QR Code，在 Google 分享您的體驗" style="width:300px">
					<select name="target">
						<option value="public">連到評價落地頁（可私下回饋）</option>
						<option value="google">直連 Google 評價頁</option>
					</select>
					<select name="size">
						<option value="a6">A6 立牌</option>
						<option value="a5">A5 海報</option>
						<option value="tent">桌上三角立牌</option>
					</select>
					<?php submit_button( '產生可列印立牌', 'secondary', 'submit', false ); ?>
				</p>
			</form>
		<?php endif; // display ?>

		<?php if ( 'settings' === $zone ) : ?>
<h2 class="rc-acc-h2" data-rc-acc="api-info">串接資訊</h2>
		<table class="widefat striped" style="max-width:900px">
		<tr><td style="width:240px">建立邀請 API</td><td><code>POST <?php echo esc_html( rest_url( 'reviewcue/v1/invites' ) ); ?></code><br>Header：<code>X-ReviewCue-Key: 你的 API Key</code>，Body JSON：name / email / phone / service / booking_ref / send_email / delay_hours。回傳 invite_url。</td></tr>
		<tr><td>BookCue Webhook</td><td><code>POST <?php echo esc_html( rest_url( 'reviewcue/v1/webhooks/bookcue' ) ); ?></code><br>把此 URL 與下方 Secret 填入 BookCue 的 cloud webhook 設定；同站安裝也可只靠自動觸發，不需 webhook。</td></tr>
		<tr><td>統計 API</td><td><code>GET <?php echo esc_html( rest_url( 'reviewcue/v1/stats?days=30' ) ); ?></code></td></tr>
		<tr><td>短碼</td><td><code>[reviewcue]</code> 可放在任一頁面顯示評價卡片。</td></tr>
		</table>
		<?php if ( $is_admin ) : ?>
		<p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
		<input type="hidden" name="action" value="reviewcue_generate_api_key">
		<?php wp_nonce_field( 'reviewcue_generate_api_key' ); ?>
		<label><input type="checkbox" name="reviewcue_confirm" value="1"> 二次確認</label>
		<?php submit_button( '' !== (string) $s['api_key_hash'] ? '重新產生 API Key' : '產生 API Key', 'secondary', 'submit', false ); ?>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
		<input type="hidden" name="action" value="reviewcue_regenerate_webhook_secret">
		<?php wp_nonce_field( 'reviewcue_regenerate_webhook_secret' ); ?>
		<label><input type="checkbox" name="reviewcue_confirm" value="1"> 二次確認</label>
		<?php submit_button( '重新產生 Webhook Secret', 'secondary', 'submit', false ); ?>
		</form>
		</p>
		<p class="description">Webhook Secret：<?php echo '' !== (string) $s['webhook_secret'] ? '已設定（加密保存，不顯示；重新產生後只顯示一次）' : '尚未設定'; ?></p>
		<?php endif; ?>
		<?php endif; // settings (API) ?>

		<?php if ( 'reputation' === $zone ) : ?>
		<h2 class="rc-acc-h2" data-rc-acc="recent-feedback">最近私下回饋</h2>
		<?php if ( empty( $recent ) ) : ?>
		<p>尚無回饋。</p>
		<?php else : ?>
		<table class="widefat striped">
		<thead><tr><th>時間</th><th>星等</th><th>顧客</th><th>服務</th><th>意見</th><th>可聯繫</th></tr></thead>
		<tbody>
		<?php foreach ( $recent as $r ) : ?>
		<tr>
		<td><?php echo esc_html( get_date_from_gmt( (string) $r['feedback_at'], 'Y-m-d H:i' ) ); ?></td>
		<td><?php echo null !== $r['rating'] ? esc_html( str_repeat( '★', (int) $r['rating'] ) ) : '—'; ?></td>
		<td><?php echo esc_html( (string) $r['contact_name'] ); ?></td>
		<td><?php echo esc_html( (string) $r['service_name'] ); ?></td>
		<td><?php echo esc_html( (string) $r['feedback_text'] ); ?></td>
		<td><?php echo ! empty( $r['feedback_contact_ok'] ) ? esc_html( trim( (string) $r['email'] . ' ' . (string) $r['phone'] ) ) : '否'; ?></td>
		</tr>
		<?php endforeach; ?>
		</tbody>
		</table>
		<?php endif; ?>
		<?php endif; // reputation (feedback) ?>
		<?php $this->render_admin_ux_script(); ?>
		</div>
		<?php
	}

	// ------------------------------------------------------------------
	// Privacy (export / erasure by email)
	// ------------------------------------------------------------------

	/** @param array<string,mixed> $exporters @return array<string,mixed> */

	private function render_maintenance_admin(): void {
		$s = $this->settings();
		$result = get_transient( 'reviewcue_maintenance_result_' . get_current_user_id() );
		if ( is_array( $result ) ) {
			delete_transient( 'reviewcue_maintenance_result_' . get_current_user_id() );
			echo '<div class="notice notice-info inline"><p>';
			if ( isset( $result['counts'] ) ) {
				echo esc_html( '保留期清理完成：' . wp_json_encode( $result['counts'] ) );
			} else {
				echo esc_html__( '已儲存。', 'review-cue-for-google' );
			}
			echo '</p></div>';
		}
		?>
		<h3><?php echo esc_html__( '資料保留期清理', 'review-cue-for-google' ); ?></h3>
		<p class="description"><?php echo esc_html__( '僅清理已完成的 outbox／inbox 與舊 audit（每日自動、分批）；退訂、同意紀錄永不刪除。0 = 永久保留。', 'review-cue-for-google' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="reviewcue_maintenance">
			<?php wp_nonce_field( 'reviewcue_maintenance' ); ?>
			<p>
			<label>Outbox（天）<input type="number" name="retention_outbox_days" min="0" max="3650" value="<?php echo esc_attr( (string) (int) ( $s['retention_outbox_days'] ?? 90 ) ); ?>"></label>
			<label>Inbox（天）<input type="number" name="retention_source_event_days" min="0" max="3650" value="<?php echo esc_attr( (string) (int) ( $s['retention_source_event_days'] ?? 90 ) ); ?>"></label>
			<label>Audit（天）<input type="number" name="retention_audit_days" min="0" max="3650" value="<?php echo esc_attr( (string) (int) ( $s['retention_audit_days'] ?? 365 ) ); ?>"></label>
			</p>
			<label><input type="checkbox" name="reviewcue_confirm" value="1"> <?php echo esc_html__( '二次確認', 'review-cue-for-google' ); ?></label>
			<button type="submit" class="button button-secondary" name="op" value="retention_save"><?php echo esc_html__( '儲存保留期', 'review-cue-for-google' ); ?></button>
			<button type="submit" class="button" name="op" value="retention_run"><?php echo esc_html__( '立即清理', 'review-cue-for-google' ); ?></button>
		</form>
		<h3><?php echo esc_html__( 'Migration 回滾檢查', 'review-cue-for-google' ); ?></h3>
		<?php
		try { $mig = $this->migration()->status(); } catch ( Throwable $e ) { $mig = []; }
		$rb = ReviewCue_Maintenance::rollback_checklist( $mig, ! empty( $s['migration_backup_verified'] ) );
		?>
		<p><?php echo esc_html( $rb['can_abort'] ? '目前可中止／回滾（尚未跨越不可逆切斷點）。' : '已跨越不可逆切斷點，不承諾降版；請以備份還原。' ); ?></p>
		<ul class="rc-checklist">
		<?php foreach ( $rb['items'] as $item ) : ?>
			<li><?php echo $item['done'] ? '✅' : '⬜'; ?> <?php echo esc_html( $item['label'] ); ?></li>
		<?php endforeach; ?>
		</ul>
		<?php
	}
}
