<?php
/** Email delivery governance. One engine owns every send;
 * attempt rows (with send lock) are created before sending,
 * states move monotonically, Email is at-most-once with a
 * configurable cooldown, and unknown results are never
 * auto-resent. Sent (accepted) and delivered are separate.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Delivery {

	private ReviewCue_Repository $repo;
	private ReviewCue_Config $config;
	private ReviewCue_Entitlement $entitlement;
	private ReviewCue_Audit $audit;
	private ReviewCue_Outbox $outbox;
	/** @var array<string,mixed> Injected transports/hooks (see constructor). */
	private array $hooks;
	private string $worker_id;
	private int $last_backlog_alert_at = 0;

	/**
	 * @param array<string,mixed> $hooks {
	 *   line_send: callable(array $payload, array $context): array,
	 *   line_query: callable(string $request_id, string $provider_message_id, array $context): array,
	 *   email_send: callable(array $invite, bool $is_reminder, array $context): bool|array,
	 *   line_configured: bool|callable(): bool,
	 *   hydrate: callable(array $row): array,
	 *   eligibility: callable(array $invite, string $channel): array{0:bool,1:string,2:string},
	 *   quiet_adjust: callable(int $ts): int,
	 *   payload_builder: callable(array $invite, array $job, string $idempotency_key): array,
	 *   alert: callable(string $type, array $context): void,
	 *   clock: callable(): int,
	 * }
	 */
	public function __construct(
		ReviewCue_Repository $repo,
		?ReviewCue_Config $config = null,
		?ReviewCue_Entitlement $entitlement = null,
		array $hooks = []
	) {
		$this->repo        = $repo;
		$this->config      = $config ?? new ReviewCue_Config();
		$this->entitlement = $entitlement ?? ReviewCue_Entitlement::resolve( $this->config );
		$this->audit       = new ReviewCue_Audit( $repo );
		$this->outbox      = new ReviewCue_Outbox( $repo );
		$this->hooks       = $hooks;
		$worker            = trim( (string) $this->config->get( 'delivery_worker_id', '' ) );
		$this->worker_id   = '' !== $worker ? $worker : 'worker-' . substr( hash( 'sha256', (string) getmypid() . ':' . spl_object_id( $this ) ), 0, 12 );
	}

	private function now_ts(): int {
		$clock = $this->hooks['clock'] ?? null;
		return is_callable( $clock ) ? (int) call_user_func( $clock ) : time();
	}

	private function now(): string {
		return gmdate( 'Y-m-d H:i:s', $this->now_ts() );
	}


	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function hydrate( array $row ): array {
		$fn = $this->hooks['hydrate'] ?? null;
		return is_callable( $fn ) ? (array) call_user_func( $fn, $row ) : $row;
	}

	private function alert( string $type, array $context ): void {
		$this->audit->record( 'delivery.alert', 'delivery', $type, null, null, $context + [ 'alert_type' => $type ] );
		$this->outbox->enqueue( 'delivery.alert', 'delivery', $type, $context + [ 'alert_type' => $type ] );
		$fn = $this->hooks['alert'] ?? null;
		if ( is_callable( $fn ) ) {
			call_user_func( $fn, $type, $context );
		}
	}

	// ------------------------------------------------------------------
	// Cron entry: recover -> adopt legacy -> schedule reminders ->
	// backlog check -> claim & process a batch (fallback jobs created
	// mid-batch are picked up in the same run, batch cap still applies).
	// ------------------------------------------------------------------

	/** @return array<string,mixed> Run summary. */
	public function process_due( ?int $limit = null ): array {
		$batch = max( 1, $limit ?? $this->config->int( 'cron_batch_size', 20 ) );
		$summary = [
			'recovered' => $this->recover_inflight(),
			'adopted'   => $this->adopt_legacy_due( $batch ),
			'reminders_scheduled' => $this->schedule_reminders(),
			'processed' => 0,
			'outcomes'  => [],
			'backlog'   => $this->backlog_status(),
		];
		$this->maybe_alert_backlog( $summary['backlog'] );

		$guard = 0;
		while ( $summary['processed'] < $batch && $guard++ < $batch + 5 ) {
			$due = $this->repo->due_jobs( $this->now(), $batch - $summary['processed'] );
			if ( [] === $due ) {
				break;
			}
			$progress = false;
			foreach ( $due as $job ) {
				if ( $summary['processed'] >= $batch ) {
					break;
				}
				$result = $this->process_job( $job );
				if ( 'claim_lost' === $result['outcome'] ) {
					continue; // Another worker owns it; not our progress.
				}
				$progress = true;
				$summary['processed']++;
				$summary['outcomes'][ $result['outcome'] ] = ( $summary['outcomes'][ $result['outcome'] ] ?? 0 ) + 1;
			}
			if ( ! $progress ) {
				break;
			}
		}
		$summary['backlog'] = $this->backlog_status();
		return $summary;
	}

	/** Backlog status + system-cron recommendation (WP-Cron is traffic-driven). @return array<string,mixed> */
	public function backlog_status(): array {
		$backlog = $this->repo->backlog( $this->now() );
		$oldest_age_hours = null;
		if ( null !== $backlog['oldest_run_at'] ) {
			$oldest_age_hours = round( max( 0, $this->now_ts() - (int) strtotime( $backlog['oldest_run_at'] . ' UTC' ) ) / 3600, 2 );
		}
		$threshold = max( 0, $this->config->int( 'cron_max_delay_hours', 2 ) );
		return [
			'due_count'        => $backlog['count'],
			'oldest_run_at'    => $backlog['oldest_run_at'],
			'oldest_age_hours' => $oldest_age_hours,
			'threshold_hours'  => $threshold,
			'alert'            => null !== $oldest_age_hours && $threshold > 0 && $oldest_age_hours > $threshold,
			'recommendation'   => 'WP-Cron 每 ' . max( 1, $this->config->int( 'cron_scan_minutes', 5 ) )
				. ' 分鐘掃描、每批 ' . max( 1, $this->config->int( 'cron_batch_size', 20 ) )
				. ' 個 job；低流量站建議改用系統 Cron 每 5 分鐘呼叫 wp-cron.php，避免派送延後。',
		];
	}

	/** @param array<string,mixed> $backlog */
	private function maybe_alert_backlog( array $backlog ): void {
		if ( empty( $backlog['alert'] ) || ! $this->config->bool( 'backlog_alert_enabled', true ) ) {
			return;
		}
		// Throttle repeat alerts from this process to once per hour;
		// the plugin alert hook additionally throttles across requests.
		if ( $this->now_ts() - $this->last_backlog_alert_at < 3600 ) {
			return;
		}
		$this->last_backlog_alert_at = $this->now_ts();
		$this->alert( 'backlog', [
			'due_count'        => $backlog['due_count'],
			'oldest_age_hours' => $backlog['oldest_age_hours'],
			'threshold_hours'  => $backlog['threshold_hours'],
		] );
	}

	/** Sent vs delivered statistics, always separate. @return array<string,int> */
	public function stats(): array {
		return $this->repo->delivery_stats();
	}

	// ------------------------------------------------------------------
	// Job creation / adoption / reminders
	// ------------------------------------------------------------------

	/**
	 * Ensure a job exists (unique tenant+invite+type+channel). Existing
	 * queued/running jobs are returned as-is; a finished job is only
	 * requeued when $requeue_finished and its last attempt explicitly
	 * failed (never after accepted/delivered/unknown).
	 *
	 * @return array{job:?array,created:bool,requeued:bool}
	 */
	public function ensure_job( int $invite_id, string $job_type, string $channel, ?string $run_at = null, bool $requeue_finished = false ): array {
		$existing = $this->repo->find_job( $invite_id, $job_type, $channel );
		if ( null !== $existing ) {
			if ( $requeue_finished && in_array( (string) $existing['status'], [ 'failed', 'dead', 'suppressed' ], true ) ) {
				$attempts = $this->repo->attempts_for_job( (int) $existing['id'] );
				$last = [] === $attempts ? null : $attempts[ count( $attempts ) - 1 ];
				if ( null === $last || 'failed' === (string) $last['state'] || 'suppressed' === (string) $last['state'] ) {
					$ok = $this->repo->update_job_fields( (int) $existing['id'], [ (string) $existing['status'] ], (int) $existing['version'], [
						'status' => 'queued',
						'run_at' => $run_at ?? $this->now(),
						'locked_by' => '',
						'locked_until' => null,
						'last_error' => '',
					] );
					if ( $ok ) {
						return [ 'job' => $this->repo->find_job_by_id( (int) $existing['id'] ), 'created' => false, 'requeued' => true ];
					}
				}
			}
			return [ 'job' => $existing, 'created' => false, 'requeued' => false ];
		}
		$id = $this->repo->insert_job( [
			'invite_id' => $invite_id,
			'job_type'  => $job_type,
			'channel'   => $channel,
			'status'    => 'queued',
			'run_at'    => $run_at ?? $this->now(),
			'version'   => 1,
		] );
		if ( null === $id ) {
			// Unique conflict: re-read the winner.
			return [ 'job' => $this->repo->find_job( $invite_id, $job_type, $channel ), 'created' => false, 'requeued' => false ];
		}
		return [ 'job' => $this->repo->find_job_by_id( $id ), 'created' => true, 'requeued' => false ];
	}

	/** Adopt legacy 1.2.3 scheduled invites into jobs (no double-send). */
	public function adopt_legacy_due( int $limit = 100 ): int {
		$adopted = 0;
		foreach ( $this->repo->legacy_due_invites( $this->now(), $limit ) as $invite ) {
			$channel = in_array( (string) ( $invite['channel'] ?? 'auto' ), [ 'auto', 'line', 'email' ], true )
				? (string) $invite['channel'] : 'auto';
			$run_at = ! empty( $invite['scheduled_at'] ) ? (string) $invite['scheduled_at'] : $this->now();
			$result = $this->ensure_job( (int) $invite['id'], 'initial', $channel, $run_at );
			if ( $result['created'] ) {
				$adopted++;
			}
		}
		return $adopted;
	}

	/** Reminder stop reason for an invite, or '' when it may still remind. @param array<string,mixed> $invite */
	public function reminder_stop_reason( array $invite ): string {
		if ( ! $this->config->bool( 'reminder_enabled', true ) ) {
			return 'reminder_disabled';
		}
		if ( ! empty( $invite['reminder_sent_at'] ) ) {
			return 'already_reminded';
		}
		if ( 'stopped' === (string) ( $invite['reminder_status'] ?? '' ) ) {
			return 'stopped';
		}
		if ( ! empty( $invite['opened_at'] ) ) {
			return 'opened';
		}
		if ( ! empty( $invite['clicked_google_at'] ) || ! empty( $invite['clicked_at'] ) ) {
			return 'clicked';
		}
		if ( ! empty( $invite['feedback_at'] ) || 'submitted' === (string) ( $invite['feedback_status'] ?? '' ) ) {
			return 'feedback';
		}
		if ( ! empty( $invite['optout_at'] ) ) {
			return 'optout';
		}
		if ( 'refunded' === (string) ( $invite['source_validity'] ?? '' ) ) {
			return 'refund';
		}
		if ( ! empty( $invite['expires_at'] ) && strtotime( (string) $invite['expires_at'] . ' UTC' ) <= $this->now_ts() ) {
			return 'expired';
		}
		return '';
	}

	/** Create due/future reminder jobs for sent invites (1 reminder, configurable days). */
	public function schedule_reminders(): int {
		if ( ! $this->config->bool( 'reminder_enabled', true ) ) {
			return 0;
		}
		$created = 0;
		foreach ( $this->repo->reminder_candidates() as $invite ) {
			$stop = $this->reminder_stop_reason( $invite );
			if ( '' !== $stop && 'already_reminded' !== $stop ) {
				$this->repo->update_invite_fields( (int) $invite['id'], [ 'reminder_status' => 'stopped' ] );
				continue;
			}
			if ( '' !== $stop ) {
				continue;
			}
			$sent_ts = (int) strtotime( (string) $invite['sent_at'] . ' UTC' );
			$run_ts  = $sent_ts + max( 0, $this->config->int( 'reminder_after_days', 3 ) ) * 86400;
			$result  = $this->ensure_job( (int) $invite['id'], 'reminder', 'auto', gmdate( 'Y-m-d H:i:s', max( $run_ts, $this->now_ts() ) ) );
			if ( $result['created'] ) {
				$created++;
				$this->repo->update_invite_fields( (int) $invite['id'], [ 'reminder_status' => 'scheduled' ] );
			}
		}
		return $created;
	}

	// ------------------------------------------------------------------
	// Core execution
	// ------------------------------------------------------------------

	/**
	 * Claim (optimistic lock) and execute one job.
	 *
	 * @param array<string,mixed> $job Job row snapshot.
	 * @param array<string,mixed> $options authorised_resend, override_cooldown.
	 * @return array<string,mixed> outcome + detail.
	 */
	public function process_job( array $job, array $options = [] ): array {
		$job_id = (int) $job['id'];
		$fresh  = $this->repo->find_job_by_id( $job_id );
		if ( null === $fresh ) {
			return [ 'outcome' => 'job_missing', 'job_id' => $job_id ];
		}
		if ( 'queued' !== (string) $fresh['status'] ) {
			return [ 'outcome' => 'not_queued', 'job_id' => $job_id, 'status' => (string) $fresh['status'] ];
		}
		$claimed = $this->repo->claim_job(
			$job_id,
			(int) $job['version'],
			$this->worker_id,
			max( 1, $this->config->int( 'job_lease_minutes', 15 ) )
		);
		if ( ! $claimed ) {
			return [ 'outcome' => 'claim_lost', 'job_id' => $job_id ];
		}
		$job = $this->repo->find_job_by_id( $job_id ) ?? $fresh;
		try {
			return $this->execute_claimed( $job, $options );
		} catch ( Throwable $e ) {
			// Unexpected failure after claim: release back to queued with
			// retry delay (attempt, if created, is recovered as unknown).
			$this->finish_job( $job, 'queued', 'worker_error', $this->now_ts() + max( 1, $this->config->int( 'delivery_retry_delay_minutes', 30 ) ) * 60 );
			$this->audit->record( 'delivery.worker_error', 'delivery_job', (string) $job_id, null, null, [ 'error' => $e->getMessage() ] );
			return [ 'outcome' => 'worker_error', 'job_id' => $job_id, 'error' => $e->getMessage() ];
		}
	}

	/** @param array<string,mixed> $job @param array<string,mixed> $options @return array<string,mixed> */
	private function execute_claimed( array $job, array $options ): array {
		$job_id    = (int) $job['id'];
		$invite_id = (int) $job['invite_id'];
		$job_type  = (string) $job['job_type'];
		$is_reminder = 'reminder' === $job_type;

		$invite_row = $this->repo->find_invite( $invite_id );
		if ( null === $invite_row ) {
			$this->finish_job( $job, 'dead', 'invite_missing' );
			return [ 'outcome' => 'invite_missing', 'job_id' => $job_id ];
		}
		$invite = $this->hydrate( $invite_row );

		// Duplicate guard: initial job for an already-accepted invite.
		if ( ! $is_reminder && ! empty( $invite['sent_at'] ) && empty( $options['authorised_resend'] ) ) {
			$this->finish_job( $job, 'completed', '' );
			return [ 'outcome' => 'already_sent', 'job_id' => $job_id, 'invite_id' => $invite_id ];
		}

		// Reminder stop conditions (opened/clicked/feedback/optout/refund/expiry).
		if ( $is_reminder ) {
			$stop = $this->reminder_stop_reason( $invite );
			if ( '' !== $stop ) {
				$this->finish_job( $job, 'suppressed', 'reminder_' . $stop );
				if ( 'already_reminded' !== $stop ) {
					$this->repo->update_invite_fields( $invite_id, [ 'reminder_status' => 'stopped' ] );
				}
				return [ 'outcome' => 'reminder_stopped', 'reason' => $stop, 'job_id' => $job_id, 'invite_id' => $invite_id ];
			}
		}

		// Quiet hours respected at send time: defer, never send inside.
		// Wizard self-test invites are explicit and exempt.
		$quiet = $this->hooks['quiet_adjust'] ?? null;
		if ( is_callable( $quiet ) && 'wizard_test' !== (string) ( $invite['source'] ?? '' ) ) {
			$adjusted = (int) call_user_func( $quiet, $this->now_ts() );
			if ( $adjusted > $this->now_ts() ) {
				$this->finish_job( $job, 'queued', 'quiet_hours', $adjusted );
				return [ 'outcome' => 'deferred_quiet_hours', 'job_id' => $job_id, 'run_at' => gmdate( 'Y-m-d H:i:s', $adjusted ) ];
			}
		}

		// Channel decision.
		$requested = (string) $job['channel'];
		[ $allowed, $reason, $effective ] = $this->check_eligibility( $invite, $requested );
		if ( ! $allowed ) {
			$this->finish_job( $job, 'suppressed', $reason );
			$this->audit->record( 'delivery.suppressed', 'invite', (string) $invite_id, null, null, [ 'reason' => $reason, 'job_type' => $job_type ] );
			if ( $is_reminder ) {
				$this->repo->update_invite_fields( $invite_id, [ 'reminder_status' => 'stopped' ] );
			}
			return [ 'outcome' => 'suppressed', 'reason' => $reason, 'job_id' => $job_id, 'invite_id' => $invite_id ];
		}
		$channel = ! empty( $options['channel_override'] )
			? $this->decide_channel( $invite, (string) $options['channel_override'] )
			: $this->decide_channel( $invite, $effective );
		if ( '' === $channel ) {
			// No reachable channel (e.g. LINE unbound and no email).
			$this->finish_job( $job, 'failed', 'no_channel' );
			$this->mark_invite_failed( $invite, $is_reminder );
			return [ 'outcome' => 'no_channel', 'job_id' => $job_id, 'invite_id' => $invite_id ];
		}
		if ( $channel !== $requested && 'auto' !== $requested ) {
			// Explicit-channel job downgraded (Free/unbound/optout scope):
			// hand over to a job for the effective channel, same type.
			$fallback = $this->ensure_job( $invite_id, $job_type, $channel, $this->now(), true );
			$this->finish_job( $job, 'completed', 'downgraded_to_' . $channel );
			return [
				'outcome' => 'downgraded', 'channel' => $channel, 'job_id' => $job_id,
				'fallback_job_id' => isset( $fallback['job']['id'] ) ? (int) $fallback['job']['id'] : null,
				'invite_id' => $invite_id,
			];
		}

		// Email at-most-once gate (before creating any attempt).
		if ( 'email' === $channel ) {
			$gate = $this->email_gate( $invite_id, $job_type, $options );
			if ( 'unknown' === $gate['state'] ) {
				$this->finish_job( $job, 'failed', 'email_unknown_no_resend' );
				$this->alert( 'email_unknown', [ 'invite_id' => $invite_id, 'job_id' => $job_id ] );
				return [ 'outcome' => 'email_unknown_blocked', 'job_id' => $job_id, 'invite_id' => $invite_id ];
			}
			if ( 'cooldown' === $gate['state'] ) {
				$this->finish_job( $job, 'queued', 'email_cooldown', $gate['until_ts'] );
				return [ 'outcome' => 'deferred_email_cooldown', 'job_id' => $job_id, 'run_at' => gmdate( 'Y-m-d H:i:s', $gate['until_ts'] ) ];
			}
		}

		// Dead-letter check: max attempts (suppressed deferrals excluded).
		$attempts = $this->repo->attempts_for_job( $job_id );
		$counted  = array_filter( $attempts, static fn( array $a ): bool => 'suppressed' !== (string) $a['state'] );
		$max      = max( 1, $this->config->int( 'job_max_attempts', 5 ) );
		if ( count( $counted ) >= $max && empty( $options['authorised_resend'] ) ) {
			$this->finish_job( $job, 'dead', 'max_attempts' );
			$this->alert( 'dead_letter', [ 'invite_id' => $invite_id, 'job_id' => $job_id, 'attempts' => count( $counted ) ] );
			$this->mark_invite_failed( $invite, $is_reminder );
			return [ 'outcome' => 'dead_letter', 'job_id' => $job_id, 'invite_id' => $invite_id ];
		}

		// Create the attempt BEFORE calling the provider (send lock set).
		$attempt_no = count( $attempts ) + 1;
		$tenant_id  = $this->repo->tenant()->tenant_id();
		$idempotency_key = "rc:{$tenant_id}:{$job_id}:{$attempt_no}";
		$attempt_id = $this->repo->insert_attempt( [
			'job_id'        => $job_id,
			'invite_id'     => $invite_id,
			'attempt_no'    => $attempt_no,
			'provider'      => 'wp_mail',
			'channel'       => $channel,
			'state'         => 'queued',
			'request_id'    => $idempotency_key,
			'send_lock_at'  => $this->now(),
		] );
		if ( null === $attempt_id ) {
			$this->finish_job( $job, 'queued', 'attempt_insert_failed', $this->now_ts() + 300 );
			return [ 'outcome' => 'attempt_insert_failed', 'job_id' => $job_id ];
		}
		// Job channel stays as requested (auto/line/email) — it is part of
		// the unique key; the actual channel lives on the attempt row.
		$this->repo->update_job_fields( $job_id, [ 'running' ], (int) $job['version'], [
			'attempt_count' => count( $attempts ) + 1,
		] );
		$job = $this->repo->find_job_by_id( $job_id ) ?? $job;

		if ( ! $is_reminder ) {
			$this->repo->update_invite_fields( $invite_id, [ 'invite_status' => 'sending', 'delivery_status' => 'queued' ] );
		} else {
			$this->repo->update_invite_fields( $invite_id, [ 'reminder_status' => 'sending' ] );
		}

		// Call the provider.
		$context = [
			'tenant_id' => $tenant_id, 'job_id' => $job_id, 'invite_id' => $invite_id,
			'job_type' => $job_type, 'channel' => $channel, 'attempt_no' => $attempt_no,
			'idempotency_key' => $idempotency_key, 'dedupe_key' => $idempotency_key,
			'is_reminder' => $is_reminder,
		];
		try {
			$result = $this->send_email( $invite, $is_reminder, $context );
		} catch ( Throwable $e ) {
			// Provider may or may not have received it: unknown, never
			// auto-switch channel, never auto-resend.
			$result = [ 'state' => 'unknown', 'error_code' => 'transport_exception', 'evidence' => [ 'error' => $e->getMessage() ] ];
		}
		$result = $this->normalise_result( $result, $channel );

		return $this->apply_result( $job, $invite, $attempt_id, $channel, $result, $options );
	}

	/** @param array<string,mixed> $invite @return array{0:bool,1:string,2:string} */
	private function check_eligibility( array $invite, string $channel ): array {
		$fn = $this->hooks['eligibility'] ?? null;
		if ( is_callable( $fn ) ) {
			$r = (array) call_user_func( $fn, $invite, $channel );
			return [ ! empty( $r[0] ), (string) ( $r[1] ?? '' ), (string) ( $r[2] ?? $channel ) ];
		}
		return [ true, '', $channel ];
	}

	/** Channel decision: Email is the only channel in this build. */
	private function decide_channel( array $invite, string $effective ): string {
		return '' !== trim( (string) ( $invite['email'] ?? '' ) ) ? 'email' : '';
	}

	/**
	 * Email at-most-once gate for this invite+job_type.
	 *
	 * @param array<string,mixed> $options
	 * @return array{state:string,until_ts:int} clear|unknown|cooldown
	 */
	private function email_gate( int $invite_id, string $job_type, array $options ): array {
		$cooldown_hours = max( 0, $this->config->int( 'email_resend_cooldown_hours', 24 ) );
		foreach ( $this->repo->attempts_for_invite( $invite_id, 'email' ) as $attempt ) {
			if ( $job_type !== (string) ( $attempt['job_type'] ?? '' ) ) {
				continue;
			}
			$state = (string) $attempt['state'];
			if ( 'unknown' === $state ) {
				return [ 'state' => 'unknown', 'until_ts' => 0 ]; // Never auto-resent.
			}
			if ( in_array( $state, [ 'accepted', 'delivered' ], true ) ) {
				$sent_ts = (int) strtotime( (string) $attempt['created_at'] . ' UTC' );
				$until   = $sent_ts + $cooldown_hours * 3600;
				if ( $cooldown_hours > 0 && $this->now_ts() < $until && empty( $options['override_cooldown'] ) ) {
					return [ 'state' => 'cooldown', 'until_ts' => $until ];
				}
				return [ 'state' => 'clear', 'until_ts' => 0 ];
			}
		}
		return [ 'state' => 'clear', 'until_ts' => 0 ];
	}

	
	/** @param array<string,mixed> $invite @param array<string,mixed> $context @return array<string,mixed> */
	private function send_email( array $invite, bool $is_reminder, array $context ): array {
		$send = $this->hooks['email_send'] ?? null;
		if ( ! is_callable( $send ) ) {
			return [ 'state' => 'failed', 'error_code' => 'email_not_configured' ];
		}
		$result = call_user_func( $send, $invite, $is_reminder, $context );
		if ( is_bool( $result ) ) {
			// wp_mail() true = accepted by the mailer, never delivered.
			return [ 'state' => $result ? 'accepted' : 'failed', 'error_code' => $result ? '' : 'wp_mail_failed' ];
		}
		return (array) $result;
	}

	/** @param array<string,mixed> $result @return array<string,mixed> */
	private function normalise_result( array $result, string $channel ): array {
		$state = strtolower( trim( (string) ( $result['state'] ?? 'unknown' ) ) );
		$aliases = [
			'sent' => 'accepted', 'ok' => 'accepted', 'success' => 'accepted',
			'error' => 'failed', 'rejected' => 'failed',
			'timeout' => 'unknown', 'network_error' => 'unknown',
		];
		$state = $aliases[ $state ] ?? $state;
		if ( ! in_array( $state, [ 'accepted', 'delivered', 'failed', 'unknown', 'auth_error' ], true ) ) {
			$state = 'unknown';
		}
		$result['state'] = $state;
		$result['error_code'] = (string) ( $result['error_code'] ?? ( $result['code'] ?? '' ) );
		$result['provider_message_id'] = (string) ( $result['provider_message_id'] ?? ( $result['message_id'] ?? '' ) );
		return $result;
	}

	/**
	 * Apply a provider result to attempt/job/invite per decision table.
	 *
	 * @param array<string,mixed> $job @param array<string,mixed> $invite
	 * @param array<string,mixed> $result @param array<string,mixed> $options
	 * @return array<string,mixed>
	 */
	private function apply_result( array $job, array $invite, int $attempt_id, string $channel, array $result, array $options ): array {
		$job_id      = (int) $job['id'];
		$invite_id   = (int) $invite['id'];
		$job_type    = (string) $job['job_type'];
		$is_reminder = 'reminder' === $job_type;
		$state       = (string) $result['state'];
		// Attempt evidence always carries provider detail (http status /
		// provider code / message, scrubbed + truncated by the client)
		// so failures are reconcilable from the attempt row alone.
		$evidence_arr = isset( $result['evidence'] ) && is_array( $result['evidence'] ) ? $result['evidence'] : [];
		if ( isset( $result['detail'] ) && is_array( $result['detail'] ) ) {
			$evidence_arr = array_merge( $evidence_arr, $result['detail'] );
		}
		foreach ( [ 'http_status', 'provider_code', 'provider_message', 'transport_error_code' ] as $k ) {
			if ( isset( $result[ $k ] ) && '' !== $result[ $k ] && 0 !== $result[ $k ] && ! isset( $evidence_arr[ $k ] ) ) {
				$evidence_arr[ $k ] = $result[ $k ];
			}
		}
		$evidence = [] !== $evidence_arr ? (string) json_encode( $evidence_arr, JSON_UNESCAPED_UNICODE ) : null;
		$base = [ 'job_id' => $job_id, 'invite_id' => $invite_id, 'attempt_id' => $attempt_id, 'channel' => $channel ];

		if ( 'auth_error' === $state ) {
			// No fallback on auth/signature errors: alert + audit, stop.
			$this->repo->transition_attempt( $attempt_id, 'queued', 'failed', [
				'error_code' => $result['error_code'] ?: 'auth_error', 'evidence' => $evidence,
			] );
			$this->finish_job( $job, 'dead', 'auth_error' );
			$this->alert( 'auth_error', [ 'invite_id' => $invite_id, 'job_id' => $job_id, 'channel' => $channel ] );
			$this->mark_invite_failed( $invite, $is_reminder );
			return $base + [ 'outcome' => 'auth_error_no_fallback' ];
		}

		if ( 'unknown' === $state ) {
			$this->repo->transition_attempt( $attempt_id, 'queued', 'unknown', [
				'error_code' => $result['error_code'] ?: 'unknown',
				'provider_message_id' => $result['provider_message_id'],
				'evidence' => $evidence,
			] );
			$this->finish_job( $job, 'failed', 'unknown' );
			$this->repo->update_invite_fields( $invite_id, [ 'delivery_status' => 'unknown' ] );
			$this->alert( 'delivery_unknown', [ 'invite_id' => $invite_id, 'job_id' => $job_id, 'channel' => $channel ] );
			return $base + [ 'outcome' => 'unknown_no_fallback' ];
		}

		if ( in_array( $state, [ 'accepted', 'delivered' ], true ) ) {
			$this->repo->transition_attempt( $attempt_id, 'queued', $state, [
				'provider_message_id' => $result['provider_message_id'],
				'evidence' => $evidence,
			] );
			$this->finish_job( $job, 'completed', '' );
			$this->mark_invite_sent( $invite, $channel, $state, $is_reminder );
			return $base + [ 'outcome' => $state ];
		}

		// Unbound recipient identity: clean needs_mapping rejection,
		// never unknown/502 limbo. Visible in reconciliation via
		// source_validity; manual handling after binding is fixed.
		// Decision table kept: with an email on file the customer is
		// still reached by Email fallback; without one, no fallback.
		$is_unbound = 'unbound' === $state;
		if ( ! $is_unbound && 'line' === $channel
			&& '' === trim( (string) ( $invite['external_uid'] ?? '' ) ) ) {
			// LINE was attempted with no mapped identity at all (e.g.
			// manual invite created without external_uid, phone only):
			// the provider can only reject the empty recipient
			// ("missing recipient"), which is an identity-mapping
			// problem, not a plain delivery failure. It must land in
			// needs_mapping reconciliation, not delivery_failed with
			// needs_mapping count stuck at 0 (2027-01-01 invite #19).
			// With a uid present, "missing recipient" stays failed:
			// that would be our payload bug, not a mapping issue.
			$is_unbound = true;
		}
		// Explicit failure.
		$error_code = $is_unbound && 'unbound' !== $state ? 'missing_external_uid'
			: ( 'unbound' === $state ? 'unbound' : ( $result['error_code'] ?: 'failed' ) );
		$this->repo->transition_attempt( $attempt_id, 'queued', 'failed', [
			'error_code' => $error_code,
			'provider_message_id' => $result['provider_message_id'],
			'evidence' => $evidence,
		] );
		$attempts = $this->repo->attempts_for_job( $job_id );
		$counted  = count( array_filter( $attempts, static fn( array $a ): bool => 'suppressed' !== (string) $a['state'] ) );
		$max      = max( 1, $this->config->int( 'job_max_attempts', 5 ) );
		$job_status = $counted >= $max && empty( $options['authorised_resend'] ) ? 'dead' : 'failed';
		$this->finish_job( $job, $job_status, $error_code );
		if ( 'dead' === $job_status ) {
			$this->alert( 'dead_letter', [ 'invite_id' => $invite_id, 'job_id' => $job_id, 'attempts' => $counted ] );
		}

		if ( $is_unbound ) {
			$this->repo->update_invite_fields( $invite_id, [ 'source_validity' => 'needs_mapping' ] );
			$this->audit->record( 'delivery.needs_mapping_unbound', 'invite', (string) $invite_id, null, null, [
				'error_code' => $error_code, 'job_type' => $job_type,
			] );
		}
		$this->mark_invite_failed( $invite, $is_reminder );
		return $base + [ 'outcome' => $is_unbound ? 'needs_mapping_unbound' : 'failed', 'needs_mapping' => $is_unbound ];
	}

	/** @param array<string,mixed> $job */
	private function finish_job( array $job, string $status, string $last_error, ?int $run_at_ts = null ): void {
		$fresh = $this->repo->find_job_by_id( (int) $job['id'] ) ?? $job;
		$fields = [
			'status' => $status,
			'last_error' => $last_error,
			'locked_by' => '',
			'locked_until' => null,
		];
		if ( null !== $run_at_ts ) {
			$fields['run_at'] = gmdate( 'Y-m-d H:i:s', $run_at_ts );
		}
		$this->repo->update_job_fields( (int) $job['id'], [ (string) $fresh['status'] ], (int) $fresh['version'], $fields );
	}

	/** @param array<string,mixed> $invite */
	private function mark_invite_sent( array $invite, string $channel, string $state, bool $is_reminder ): void {
		$invite_id = (int) $invite['id'];
		if ( $is_reminder ) {
			$fields = [
				'reminder_status' => 'sent',
				'reminder_sent_at' => $this->now(),
				'delivery_status' => $state,
				'sent_channel' => $channel,
			];
			if ( 'delivered' === $state ) {
				$fields['delivery_confirmed_at'] = $this->now();
			}
			$this->repo->update_invite_fields( $invite_id, $fields );
			return;
		}
		$fields = [
			'status' => 'sent',
			'invite_status' => 'sent',
			'delivery_status' => $state,
			'sent_channel' => $channel,
			'sent_at' => ! empty( $invite['sent_at'] ) ? (string) $invite['sent_at'] : $this->now(),
		];
		if ( 'delivered' === $state ) {
			$fields['delivery_confirmed_at'] = $this->now();
		}
		$this->repo->update_invite_fields( $invite_id, $fields );
		// Schedule the single reminder (stop conditions re-checked later).
		if ( $this->config->bool( 'reminder_enabled', true ) ) {
			$run_ts = $this->now_ts() + max( 0, $this->config->int( 'reminder_after_days', 3 ) ) * 86400;
			$this->ensure_job( $invite_id, 'reminder', 'auto', gmdate( 'Y-m-d H:i:s', $run_ts ) );
			$this->repo->update_invite_fields( $invite_id, [ 'reminder_status' => 'scheduled' ] );
		}
	}

	/** @param array<string,mixed> $invite */
	private function mark_invite_failed( array $invite, bool $is_reminder ): void {
		if ( $is_reminder ) {
			$this->repo->update_invite_fields( (int) $invite['id'], [ 'reminder_status' => 'failed', 'delivery_status' => 'failed' ] );
			return;
		}
		if ( empty( $invite['sent_at'] ) ) {
			$this->repo->update_invite_fields( (int) $invite['id'], [
				'status' => 'failed',
				'invite_status' => 'delivery_failed',
				'delivery_status' => 'failed',
			] );
		}
	}

	// ------------------------------------------------------------------
	// Manual resend: new attempt on the same job, authorisation +
	// eligibility re-check required. Never a new job/invite.
	// ------------------------------------------------------------------

	/**
	 * @param array<string,mixed> $options override_cooldown, process (default true)
	 * @return array<string,mixed>
	 */
	public function manual_resend( int $invite_id, bool $authorised, array $options = [] ): array {
		if ( ! $authorised ) {
			return [ 'outcome' => 'not_authorised', 'invite_id' => $invite_id ];
		}
		$invite_row = $this->repo->find_invite( $invite_id );
		if ( null === $invite_row ) {
			return [ 'outcome' => 'invite_missing', 'invite_id' => $invite_id ];
		}
		$invite = $this->hydrate( $invite_row );
		[ $allowed, $reason, $effective ] = $this->check_eligibility( $invite, (string) ( $invite['channel'] ?? 'auto' ) );
		if ( ! $allowed ) {
			$this->audit->record( 'delivery.manual_resend_blocked', 'invite', (string) $invite_id, null, null, [ 'reason' => $reason ] );
			return [ 'outcome' => 'ineligible', 'reason' => $reason, 'invite_id' => $invite_id ];
		}

		// Cooldown/dedupe guard (joint-test fix): an invite already
		// accepted/delivered inside the identity cooldown window must
		// NOT be dispatched again unless override_cooldown was ticked.
		// Previously only the 24h email gate applied, so a LINE resend
		// without the checkbox sent a second time. A never-sent /
		// failed invite is not in cooldown and may resend freely.
		if ( empty( $options['override_cooldown'] ) && ! empty( $invite['sent_at'] )
			&& in_array( (string) ( $invite['delivery_status'] ?? '' ), [ 'accepted', 'delivered' ], true ) ) {
			$no_engagement = empty( $invite['opened_at'] ) && empty( $invite['clicked_google_at'] ) && empty( $invite['feedback_at'] );
			$days = $this->config->int( 'cooldown_days', 90 );
			if ( $no_engagement && $this->config->bool( 'cooldown_use_no_engagement', true ) ) {
				$days = $this->config->int( 'cooldown_days_no_engagement', 45 );
			}
			$sent_ts = strtotime( (string) $invite['sent_at'] . ' UTC' );
			if ( $days > 0 && false !== $sent_ts && ( $this->now_ts() - $sent_ts ) < $days * 86400 ) {
				$this->audit->record( 'delivery.manual_resend_blocked', 'invite', (string) $invite_id, null, null, [ 'reason' => 'cooldown', 'cooldown_days' => $days ] );
				return [
					'outcome' => 'cooldown_blocked', 'reason' => 'cooldown', 'invite_id' => $invite_id,
					'cooldown_days' => $days,
					'cooldown_until' => gmdate( 'Y-m-d H:i:s', $sent_ts + $days * 86400 ),
					'message' => '冷卻期內（' . $days . ' 天）未勾選「略過冷卻」，已擋下重寄，未派送。',
				];
			}
		}

		// Pick the initial job (prefer the one that last failed).
		$jobs = array_filter( $this->repo->jobs_for_invite( $invite_id ), static fn( array $j ): bool => 'initial' === (string) $j['job_type'] );
		if ( [] === $jobs ) {
			$ensured = $this->ensure_job( $invite_id, 'initial', $effective, $this->now() );
			$jobs = null !== $ensured['job'] ? [ $ensured['job'] ] : [];
		}
		$job = null;
		foreach ( $jobs as $candidate ) {
			if ( in_array( (string) $candidate['status'], [ 'failed', 'dead', 'suppressed' ], true ) ) {
				$job = $candidate;
				break;
			}
		}
		$job ??= array_values( $jobs )[0] ?? null;
		if ( null === $job ) {
			return [ 'outcome' => 'job_missing', 'invite_id' => $invite_id ];
		}

		$attempts = $this->repo->attempts_for_job( (int) $job['id'] );
		$last = [] === $attempts ? null : $attempts[ count( $attempts ) - 1 ];
		if ( null !== $last && 'unknown' === (string) $last['state'] ) {
			// Query first; resending over an unknown risks a duplicate.
			return [ 'outcome' => 'unknown_query_first', 'invite_id' => $invite_id, 'attempt_id' => (int) $last['id'] ];
		}
		if ( 'running' === (string) $job['status'] || 'queued' === (string) $job['status'] ) {
			return [ 'outcome' => 'already_queued', 'invite_id' => $invite_id, 'job_id' => (int) $job['id'] ];
		}

		// Requeue the SAME job; execution creates the next attempt.
		$ok = $this->repo->update_job_fields( (int) $job['id'], [ (string) $job['status'] ], (int) $job['version'], [
			'status' => 'queued',
			'run_at' => $this->now(),
			'locked_by' => '',
			'locked_until' => null,
			'last_error' => '',
		] );
		if ( ! $ok ) {
			return [ 'outcome' => 'claim_lost', 'invite_id' => $invite_id ];
		}
		// Invite axis: delivery_failed -> scheduled (authorised + rechecked).
		if ( 'delivery_failed' === (string) ( $invite['invite_status'] ?? '' ) ) {
			$this->repo->update_invite_fields( $invite_id, [ 'invite_status' => 'scheduled', 'status' => 'scheduled', 'delivery_status' => 'queued' ] );
		}
		$this->audit->record( 'delivery.manual_resend', 'invite', (string) $invite_id, null, null, [
			'job_id' => (int) $job['id'], 'actor' => $this->repo->tenant()->actor(),
		] );
		$job = $this->repo->find_job_by_id( (int) $job['id'] );
		if ( false === ( $options['process'] ?? true ) || null === $job ) {
			return [ 'outcome' => 'queued', 'invite_id' => $invite_id, 'job_id' => (int) ( $job['id'] ?? 0 ) ];
		}
		// Resend on the channel that originally sent (at-most-once and
		// optout scope stay meaningful); fall back to the job channel.
		$channel_override = (string) ( $invite['sent_channel'] ?? '' );
		if ( 'email' !== $channel_override ) {
			$channel_override = (string) $job['channel'];
		}
		return $this->process_job( $job, [
			'authorised_resend' => true,
			'override_cooldown' => ! empty( $options['override_cooldown'] ),
			'channel_override' => $channel_override,
		] );
	}

	// ------------------------------------------------------------------
	// conflicts go to reconciliation (audit + outbox).
	// ------------------------------------------------------------------

	
	
	
	
	private function suppress_jobs_for_optout( int $invite_id, string $scope ): void {
		foreach ( $this->repo->jobs_for_invite( $invite_id ) as $job ) {
			if ( 'queued' !== (string) $job['status'] ) {
				continue;
			}
			$channel = (string) $job['channel'];
			$suppress = 'global' === $scope
				|| ( 'line' === $scope && 'line' === $channel )
				|| ( 'email' === $scope && 'email' === $channel );
			if ( $suppress ) {
				$this->repo->update_job_fields( (int) $job['id'], [ 'queued' ], (int) $job['version'], [
					'status' => 'suppressed', 'last_error' => 'optout_' . $scope,
				] );
			}
		}
	}

	// ------------------------------------------------------------------
	// Unknown query + recovery
	// ------------------------------------------------------------------

	
	/**
	 * Worker-start recovery: expired leases and in-flight attempts.
	 * queued attempt without send lock -> safe requeue; with send lock
	 * -> unknown (never auto-resent; manual reconciliation).
	 *
	 * @return array<string,int>
	 */
	public function recover_inflight(): array {
		$counts = [ 'requeued' => 0, 'marked_unknown' => 0 ];
		$now = $this->now();

		foreach ( $this->repo->stale_running_jobs( $now ) as $job ) {
			$attempts = $this->repo->attempts_for_job( (int) $job['id'] );
			$last = [] === $attempts ? null : $attempts[ count( $attempts ) - 1 ];
			if ( null === $last || 'suppressed' === (string) $last['state'] ) {
				$this->finish_job( $job, 'queued', 'lease_expired', $this->now_ts() );
				$counts['requeued']++;
				continue;
			}
			if ( 'queued' === (string) $last['state'] && empty( $last['send_lock_at'] ) ) {
				$this->repo->transition_attempt( (int) $last['id'], 'queued', 'suppressed', [ 'error_code' => 'worker_died_before_send' ] );
				$this->finish_job( $job, 'queued', 'lease_expired', $this->now_ts() );
				$counts['requeued']++;
				continue;
			}
			if ( 'queued' === (string) $last['state'] ) {
				// Send lock taken, outcome unknown: mark unknown, query.
				$this->repo->transition_attempt( (int) $last['id'], 'queued', 'unknown', [ 'error_code' => 'worker_died_inflight' ] );
				$this->finish_job( $job, 'failed', 'unknown' );
				$counts['marked_unknown']++;
				continue;
			}
			// Attempt already resolved; just close the stale job shell.
			$this->finish_job( $job, in_array( (string) $last['state'], [ 'accepted', 'delivered' ], true ) ? 'completed' : 'failed', 'lease_expired' );
		}

		return $counts;
	}
}
