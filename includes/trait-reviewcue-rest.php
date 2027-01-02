<?php
/** REST routes. Extracted from main file (Gemini review 2026-12-28), no behaviour change.
 * @package ReviewCue
 */
declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) { exit; }
trait ReviewCue_Rest_Trait {
	public function register_rest_routes(): void {
		register_rest_route(
			'reviewcue/v1',
			'/invites',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'rest_create_invite' ],
				'permission_callback' => [ $this, 'rest_api_key_permission' ],
			]
		);
		register_rest_route(
			'reviewcue/v1',
			'/webhooks/bookcue',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'rest_bookcue_webhook' ],
				'permission_callback' => '__return_true', // Signature verified in callback.
			]
		);
		register_rest_route(
			'reviewcue/v1',
			'/stats',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'rest_stats' ],
				'permission_callback' => [ $this, 'rest_api_key_permission' ],
			]
		);
	}

	public function rest_api_key_permission( WP_REST_Request $request ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		// Per-IP auth-attempt limit (key rotation must not bypass it).
		if ( ! $this->rate_limiter()->allow( 'api_auth:' . $this->client_ip(), 'rate_limit_api' ) ) {
			return new WP_Error( 'reviewcue_rate_limited', 'Too many requests.', [ 'status' => 429 ] );
		}
		$key  = (string) $request->get_header( 'x-reviewcue-key' );
		$hash = (string) $this->settings()['api_key_hash'];
		return '' !== $key && '' !== $hash && hash_equals( $hash, hash( 'sha256', $key ) );
	}

	/**
	 * Resolve tenant from the credential, never from payload tenant_id.
	 * A disagreeing payload tenant_id is ignored and audited (spoof attempt).
	 */
	private function rest_tenant( WP_REST_Request $request, string $provider, $payload_tenant_id = null ): ReviewCue_Tenant_Context {
		$credential = 'api_key' === $provider
			? hash( 'sha256', (string) $request->get_header( 'x-reviewcue-key' ) )
			: hash( 'sha256', $this->setting_secret( 'webhook_secret' ) );
		$tenant = ReviewCue_Tenant_Resolver::from_credential( $provider, $credential, $this->repository(), $provider );
		if ( ReviewCue_Tenant_Resolver::is_spoof_attempt( $payload_tenant_id, $tenant ) ) {
			( new ReviewCue_Audit( $this->repository( $tenant ) ) )->record(
				'tenant.spoof_attempt', 'tenant', (string) $tenant->tenant_id(), null, null,
				[ 'provider' => $provider, 'claimed_tenant_id' => (int) $payload_tenant_id ]
			);
		}
		return $tenant;
	}

	private function rest_rate_limit( string $bucket, string $config_key ) {
		if ( $this->rate_limiter()->allow( $bucket, $config_key ) ) {
			return null;
		}
		return new WP_Error( 'reviewcue_rate_limited', 'Too many requests.', [ 'status' => 429 ] );
	}

	/**
	 * Inbox write-first wrapper: claim -> process -> complete/park.
	 * Replay processing 202, replay done 200, different payload 409.
	 *
	 * @param array<string,mixed> $payload
	 * @param callable():array{0:int,1:array<string,mixed>} $processor
	 *        Returns [http_status, response_body]; body may carry
	 *        '_needs_mapping' => reason to park in the 待對帳 queue.
	 */
	private function inbox_process( ReviewCue_Tenant_Context $tenant, string $source, string $event_id, string $event_type, array $payload, callable $processor ) {
		$inbox = $this->inbox( $tenant );
		$claim = $inbox->claim( $source, $event_id, $event_type, $payload );
		if ( 'process' !== $claim['action'] ) {
			$response = new WP_REST_Response( $claim['response'], $claim['http_status'] );
			return $response;
		}
		$event_row_id = (int) $claim['event']['id'];
		try {
			[ $http_status, $body ] = $processor();
		} catch ( Throwable $e ) {
			$inbox->fail( $event_row_id, 'processor_error' );
			return new WP_Error( 'reviewcue_processor_error', 'Event processing failed.', [ 'status' => 500 ] );
		}
		if ( ! empty( $body['_needs_mapping'] ) ) {
			$inbox->park_needs_mapping( $event_row_id, (string) $body['_needs_mapping'] );
			unset( $body['_needs_mapping'] );
			return new WP_REST_Response( $body, 202 );
		}
		$inbox->complete( $event_row_id, $body, isset( $body['invite_id'] ) ? (int) $body['invite_id'] : null );
		return new WP_REST_Response( $body, $http_status );
	}

	public function rest_create_invite( WP_REST_Request $request ) {
		$limited = $this->rest_rate_limit( 'api:' . hash( 'sha256', (string) $request->get_header( 'x-reviewcue-key' ) ), 'rate_limit_api' );
		if ( null !== $limited ) {
			return $limited;
		}
		$tenant  = $this->rest_tenant( $request, 'api_key', $request->get_param( 'tenant_id' ) );
		$payload = is_array( $request->get_json_params() ) ? $request->get_json_params() : [];
		$event_id = (string) ( $request->get_header( 'x-event-id' ) ?: ( $payload['event_id'] ?? '' ) );
		$process = function () use ( $request, $tenant ): array {
			$result = $this->create_invite(
				[
					'name'                 => (string) $request->get_param( 'name' ),
					'email'                => (string) $request->get_param( 'email' ),
					'phone'                => (string) $request->get_param( 'phone' ),
					'external_uid'         => (string) $request->get_param( 'external_uid' ),
					'external_uid_source'  => (string) $request->get_param( 'external_uid_source' ),
					'channel'              => (string) ( $request->get_param( 'channel' ) ?: 'auto' ),
					'service'              => (string) $request->get_param( 'service' ),
					'source'               => (string) ( $request->get_param( 'source' ) ?: 'api' ),
					'source_system'        => (string) ( $request->get_param( 'source_system' ) ?: '' ),
					'booking_ref'          => (string) $request->get_param( 'booking_ref' ),
					'order_item_id'        => (string) $request->get_param( 'order_item_id' ),
					'bookcue_code'         => (string) $request->get_param( 'bookcue_code' ),
					// bookcue_code_verified is NOT trusted from REST payload;
					// the service verifies against tenant records.
					'send_email'           => filter_var( $request->get_param( 'send_email' ), FILTER_VALIDATE_BOOLEAN ),
					'delay_hours'          => null !== $request->get_param( 'delay_hours' ) ? (int) $request->get_param( 'delay_hours' ) : (int) $this->settings()['delay_hours'],
					'force'                => filter_var( $request->get_param( 'force' ), FILTER_VALIDATE_BOOLEAN ),
					'idempotency_key'      => (string) ( $request->get_header( 'idempotency-key' ) ?: '' ),
					'refund_amount'        => null !== $request->get_param( 'refund_amount' ) ? (float) $request->get_param( 'refund_amount' ) : null,
				],
				$tenant
			);
			if ( is_wp_error( $result ) ) {
				$data = $result->get_error_data();
				return [ (int) ( $data['status'] ?? 500 ), [ 'error' => $result->get_error_code(), 'message' => $result->get_error_message() ] ];
			}
			if ( 'needs_mapping' === ( $result['status'] ?? '' ) ) {
				$result['_needs_mapping'] = (string) ( $result['detail'] ?? 'needs_mapping' );
			}
			return [ (int) ( $result['http_status'] ?? 200 ), $result ];
		};
		if ( '' !== $event_id ) {
			return $this->inbox_process( $tenant, 'api', $event_id, 'invite.create', $payload, $process );
		}
		[ $http_status, $body ] = $process();
		unset( $body['_needs_mapping'] );
		return new WP_REST_Response( $body, $http_status );
	}

	public function rest_bookcue_webhook( WP_REST_Request $request ) {
		$secret = $this->setting_secret( 'webhook_secret' );
		if ( '' === $secret ) {
			return new WP_Error( 'reviewcue_webhook_not_configured', 'Webhook secret is not configured.', [ 'status' => 503 ] );
		}
		$limited = $this->rest_rate_limit( 'webhook:bookcue:' . $this->client_ip(), 'rate_limit_webhook' );
		if ( null !== $limited ) {
			return $limited;
		}
		$body = (string) $request->get_body();
		$ok   = reviewcue_verify_bookcue_signature(
			$secret,
			$body,
			(string) $request->get_header( 'x-bookcue-timestamp' ),
			(string) $request->get_header( 'x-bookcue-signature' ),
			(string) $request->get_header( 'x-bookcue-signature-legacy' )
		);
		if ( ! $ok ) {
			return new WP_Error( 'reviewcue_bad_signature', 'Invalid webhook signature.', [ 'status' => 401 ] );
		}
		$payload = json_decode( $body, true );
		if ( ! is_array( $payload ) ) {
			return new WP_Error( 'reviewcue_bad_payload', 'Invalid JSON payload.', [ 'status' => 400 ] );
		}
		$tenant   = $this->rest_tenant( $request, 'webhook', $payload['tenant_id'] ?? null );
		$event    = (string) ( $payload['event'] ?? '' );
		$event_id = (string) ( $payload['event_id'] ?? ( $request->get_header( 'x-event-id' ) ?: hash( 'sha256', $body ) ) );
		return $this->inbox_process( $tenant, 'bookcue', $event_id, $event, $payload, function () use ( $payload, $event, $tenant ): array {
			$data    = is_array( $payload['data'] ?? null ) ? $payload['data'] : [];
			$booking = is_array( $data['booking'] ?? null ) ? $data['booking'] : [];
			$status  = (string) ( $data['status'] ?? ( $booking['status'] ?? '' ) );
			$booking_ref = (string) ( $booking['booking_code'] ?? ( $booking['id'] ?? '' ) );

			if ( in_array( $event, [ 'booking.refunded', 'booking.refund' ], true ) || 'refunded' === $status ) {
				$result = $this->invitation_service( $tenant )->apply_refund( [
					'booking_id'    => $booking_ref,
					'booking_ref'   => $booking_ref,
					'refund_amount' => isset( $data['refund_amount'] ) ? (float) $data['refund_amount'] : null,
					'refunded'      => true,
				] );
				$body = [ 'ok' => true, 'status' => $result['status'], 'invite_id' => isset( $result['invite']['id'] ) ? (int) $result['invite']['id'] : null ];
				if ( 'needs_mapping' === $result['status'] ) {
					$body['_needs_mapping'] = $result['reason'];
				}
				return [ 200, $body ];
			}
			if ( 'booking.completed' !== $event && ! ( 'booking.status_changed' === $event && 'completed' === $status ) ) {
				if ( 'booking.status_changed' === $event && '' !== $booking_ref ) {
					$this->invitation_service( $tenant )->cancel_unsent( [ 'booking_id' => $booking_ref, 'booking_ref' => $booking_ref ] );
				}
				return [ 200, [ 'ignored' => true, 'event' => $event ] ];
			}
			$contact = is_array( $data['contact'] ?? null ) ? $data['contact'] : $this->bookcue_contact( (int) ( $booking['contact_id'] ?? 0 ) );
			$result  = $this->create_invite(
				[
					'source'        => 'bookcue',
					'source_system' => 'bookcue',
					'booking_ref'   => $booking_ref,
					'name'          => (string) ( $contact['name'] ?? '' ),
					'email'         => (string) ( $contact['email'] ?? '' ),
					'phone'         => (string) ( $contact['phone'] ?? '' ),
					'external_uid'  => (string) ( $contact['external_uid'] ?? '' ),
					'service'       => $this->bookcue_plan_title( (int) ( $booking['plan_id'] ?? 0 ) ),
					'send_email'    => true,
				],
				$tenant
			);
			if ( is_wp_error( $result ) ) {
				$data_err = $result->get_error_data();
				return [ (int) ( $data_err['status'] ?? 500 ), [ 'error' => $result->get_error_code() ] ];
			}
			if ( 'needs_mapping' === ( $result['status'] ?? '' ) ) {
				$result['_needs_mapping'] = (string) ( $result['detail'] ?? 'needs_mapping' );
			}
			return [ 200, $result ];
		} );
	}

	
	
	
	
	public function rest_stats( WP_REST_Request $request ) {
		$limited = $this->rest_rate_limit( 'api:' . hash( 'sha256', (string) $request->get_header( 'x-reviewcue-key' ) ), 'rate_limit_api' );
		if ( null !== $limited ) {
			return $limited;
		}
		$days   = max( 1, min( 365, (int) ( $request->get_param( 'days' ) ?: 30 ) ) );
		$tenant = $this->rest_tenant( $request, 'api_key', $request->get_param( 'tenant_id' ) );
		return rest_ensure_response( $this->stats( $days, $tenant ) );
	}

	/**
	 * Tenant-scoped stats (Stage 4): every aggregate goes through the
	 * repository/delivery engine of the resolved tenant — a payload
	 * tenant_id is never trusted.
	 *
	 * @return array<string,mixed>
	 */
	public function stats( int $days = 30, ?ReviewCue_Tenant_Context $tenant = null ): array {
		$since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$row   = $this->repository( $tenant )->invite_stats( $since );
		$sent = (int) ( $row['sent'] ?? 0 );
		$opened = (int) ( $row['opened'] ?? 0 );
		$clicks = (int) ( $row['google_clicks'] ?? 0 );
		$delivery = $this->delivery( $tenant )->stats();
		$opened_pending = $this->repository( $tenant )->opened_without_delivered_confirmation_count();
		return [
			'days'          => $days,
			'invites'       => (int) ( $row['invites'] ?? 0 ),
			'sent'          => $sent,
			'opened'        => $opened,
			'opened_unsent' => (int) ( $row['opened_unsent'] ?? 0 ),
			'clicked_unsent' => (int) ( $row['clicked_unsent'] ?? 0 ),
			'test_invites'  => (int) ( $row['test_invites'] ?? 0 ),
			'test_opened'   => (int) ( $row['test_opened'] ?? 0 ),
			'delivered_confirmed' => (int) ( $row['delivered_confirmed'] ?? 0 ),
			'opened_without_delivered_confirmation' => (int) ( $row['opened_without_delivered_confirmation'] ?? 0 ),
			'google_clicks' => $clicks,
			// CTR denominator is sent (provider-accepted), NOT opened
			// and NOT delivered-confirmed; labelled in definitions.
			'click_rate'    => $sent > 0 ? round( $clicks / $sent, 4 ) : null,
			'open_rate'     => $sent > 0 ? round( $opened / $sent, 4 ) : null,
			'definitions'   => [
				'scope' => 'funnel counts cover the requested days window and exclude wizard_test; delivery buckets are all-time, one disjoint bucket per invite, wizard_test excluded',
				'sent' => 'invites with sent_at set (provider accepted) in window',
				'delivered' => 'delivery.delivered: invites whose best attempt state is delivered, i.e. a delivered callback/evidence confirmed delivery (all-time); accepted without callback is not delivered',
				'delivered_confirmed' => 'invites with delivery_confirmed_at set in window (callback-confirmed)',
				'opened' => 'invites opened (landing JS beacon) AFTER sent_at in window; opened implies the link reached the customer even when no delivered callback has returned',
				'opened_unsent' => 'anomaly: opened_at set but sent_at empty (queued/suppressed link opened early); excluded from opened/open_rate, listed in reconciliation',
				'test_opened' => 'wizard_test invites opened in window; test invites are excluded from all funnel/delivery stats and counted here only',
				'opened_without_delivered_confirmation' => 'opened invites in window with no delivery_confirmed_at; all-time exact count (also excluding delivered attempts) is delivery.opened_without_delivered_confirmation, listed in reconciliation',
				'click_rate' => 'google_clicks / sent',
				'open_rate' => 'opened (sent only) / sent',
				'reconciliation' => 'all-time: total = test (wizard_test) + formal; formal = bucketed (has a delivery attempt, one disjoint bucket each) + no_attempt (scheduled/suppressed/cancelled/other, never attempted). Bucket sum alone never equals total.',
				'failed_dead_needs_mapping' => 'cross-axis counts, overlaps explicit: failed = attempt bucket, dead_letter = job status dead, needs_mapping = source_validity (invites) plus source_events counted separately; failed_and_dead / failed_and_needs_mapping / dead_and_needs_mapping give the intersections, none is assumed a subset of another',
			],
			'reconciliation' => $this->repository( $tenant )->invite_reconciliation(),
			'feedback'      => (int) ( $row['feedback'] ?? 0 ),
			'low_ratings'   => (int) ( $row['low_ratings'] ?? 0 ),
			'avg_rating'    => isset( $row['avg_rating'] ) && null !== $row['avg_rating'] ? round( (float) $row['avg_rating'], 2 ) : null,
			// Stage 3: sent = provider accepted; delivered kept separate.
			'delivery'      => array_merge( $delivery, [ 'opened_without_delivered_confirmation' => $opened_pending ] ),
			'backlog'       => $this->delivery( $tenant )->backlog_status(),
		];
	}

	// ------------------------------------------------------------------
	// Review sync & monitoring (Places API / Google Business Profile API)
	// ------------------------------------------------------------------

}
