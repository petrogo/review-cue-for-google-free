<?php
/**
 * Stage 4 customer-facing rules (landing / beacon / opt-out / feedback).
 *
 * Pure orchestration over Repository + InvitationService so the security
 * behaviour is unit-testable without WordPress. The plugin class owns
 * only HTTP concerns (headers, redirects, nonce verification, HTML).
 *
 * Rules (slim spec 安全/權限 + 雙審查採納):
 * - Landing outputs NO PII (no customer name, no service detail) —
 *   refunded invites are therefore indistinguishable from normal ones.
 * - Invalid / expired / unknown tokens share ONE unified error; the
 *   response never reveals whether a token ever existed.
 * - opened_at is recorded ONLY via the JS beacon endpoint; a plain GET
 *   (prefetch / mail scanner / preview bot) never marks opened.
 * - Opt-out never executes on GET: GET renders a confirmation page,
 *   only a nonce-verified POST confirmation executes. Scopes
 *   line/email/global, global wins; re-binding != re-consent.
 * - Feedback: UNIQUE(tenant,invite) enforced in the handler — a second
 *   submit returns feedback_already_submitted without overwriting the
 *   first or re-notifying. Expiry is enforced server-side.
 * - Token expiry (default 30 days, configurable) blocks public actions
 *   but never changes the sent status (ES-03: sent is terminal).
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewCue_Customer {

	/** One message for invalid, expired and unknown tokens alike. */
	public const UNIFIED_ERROR = '此連結已失效或不存在，請聯繫店家。';

	public const FEEDBACK_ALREADY_SUBMITTED = 'feedback_already_submitted';
	public const FEEDBACK_SUBMITTED         = 'feedback_submitted';
	public const TOKEN_INVALID              = 'token_invalid';

	/** Consent text version recorded with every opt-out confirmation. */
	public const CONSENT_TEXT_VERSION = 'optout-v1';

	private ReviewCue_Repository $repo;
	private ReviewCue_Invitation_Service $service;
	private ReviewCue_Config $config;

	public function __construct( ReviewCue_Repository $repo, ReviewCue_Invitation_Service $service, ReviewCue_Config $config ) {
		$this->repo    = $repo;
		$this->service = $service;
		$this->config  = $config;
	}

	/**
	 * Security headers for every customer-facing response (landing,
	 * opt-out confirmation, beacon, unified error). Token URLs must
	 * never leak via Referer or sit in a shared cache.
	 *
	 * @return array<string,string>
	 */
	public static function headers(): array {
		return [
			'Referrer-Policy'        => 'no-referrer',
			'Cache-Control'          => 'no-store, no-cache, must-revalidate, private',
			'Pragma'                 => 'no-cache',
			'X-Robots-Tag'           => 'noindex, nofollow',
			'X-Content-Type-Options' => 'nosniff',
		];
	}

	/** @param array<string,mixed>|null $invite */
	public static function is_expired( ?array $invite, int $now_ts ): bool {
		if ( null === $invite || empty( $invite['expires_at'] ) ) {
			return false;
		}
		$expires = strtotime( (string) $invite['expires_at'] . ' UTC' );
		return false !== $expires && $expires <= $now_ts;
	}

	/**
	 * Token validity for public actions. Unknown, expired, suppressed
	 * and cancelled invites are all the same 'invalid' — callers must
	 * not distinguish them in any response. A refunded-but-sent invite
	 * stays valid and renders neutrally (never withdrawn, no label).
	 *
	 * @param array<string,mixed>|null $invite
	 */
	public static function token_state( ?array $invite, int $now_ts ): string {
		if ( null === $invite ) {
			return 'invalid';
		}
		if ( self::is_expired( $invite, $now_ts ) ) {
			return 'invalid';
		}
		if ( 'optout' !== (string) ( $invite['status'] ?? '' )
			&& ( in_array( (string) ( $invite['invite_status'] ?? '' ), [ 'suppressed', 'cancelled' ], true )
			|| in_array( (string) ( $invite['status'] ?? '' ), [ 'suppressed', 'cancelled' ], true ) ) ) {
			// Cancelled-by-opt-out rows (legacy status 'optout') stay
			// resolvable: repeat confirmation appends consent and the
			// landing behaves as it did before the opt-out. Admin
			// cancellation / refund suppression stay invalid.
			return 'invalid';
		}
		return 'valid';
	}

	/**
	 * Landing view model. Deliberately contains NO customer name, NO
	 * service detail and NO refund marker, so a forwarded/screenshotted
	 * link identifies nobody and a refunded invite looks identical to
	 * a normal one. Google button + private feedback are always shown
	 * together (no gating); feedback form hides only after submission.
	 *
	 * @param array<string,mixed>|null $invite Raw (unhydrated) invite row.
	 * @return array<string,mixed>
	 */
	public function landing_model( ?array $invite, string $shop_name, bool $google_configured, bool $is_public, int $now_ts ): array {
		if ( ! $is_public && 'valid' !== self::token_state( $invite, $now_ts ) ) {
			return [
				'state'          => 'invalid',
				'error'          => self::UNIFIED_ERROR,
				'shop_name'      => $shop_name,
				'show_google'    => false,
				'show_feedback'  => false,
				'feedback_done'  => false,
			];
		}
		$done = null !== $invite && ( ! empty( $invite['feedback_at'] ) || 'submitted' === (string) ( $invite['feedback_status'] ?? '' ) );
		return [
			'state'         => 'valid',
			'error'         => '',
			'shop_name'     => $shop_name,
			'show_google'   => $google_configured,
			'show_feedback' => ! $done,
			'feedback_done' => $done,
		];
	}

	/**
	 * JS-beacon opened marker. This is the ONLY path that sets
	 * opened_at; landing GET / prefetch / bots never call it.
	 * Idempotent: only the first beacon writes.
	 *
	 * @param array<string,mixed>|null $invite
	 * @return string opened|already_opened|invalid
	 */
	public function mark_opened( ?array $invite, int $now_ts ): string {
		if ( 'valid' !== self::token_state( $invite, $now_ts ) ) {
			return 'invalid';
		}
		if ( ! empty( $invite['opened_at'] ) ) {
			return 'already_opened';
		}
		$fields = [
			'opened_at'         => gmdate( 'Y-m-d H:i:s', $now_ts ),
			'engagement_status' => 'opened' === (string) ( $invite['engagement_status'] ?? '' )
				|| 'none' === (string) ( $invite['engagement_status'] ?? 'none' )
				? 'opened' : (string) $invite['engagement_status'],
		];
		// Legacy status mirror only from pre-open states; sent axis
		// (invite_status) is never touched by engagement.
		if ( in_array( (string) ( $invite['status'] ?? '' ), [ 'created', 'scheduled', 'sent' ], true ) ) {
			$fields['status'] = 'opened';
		}
		$this->repo->update_invite_fields( (int) $invite['id'], $fields );
		return 'opened';
	}

	/**
	 * Google-click marker (redirect target is allowlisted separately).
	 * Expired/invalid tokens do not record a click; the caller still
	 * redirects to the same allowlisted Google URL so the response
	 * does not reveal token validity.
	 *
	 * @param array<string,mixed>|null $invite
	 */
	public function mark_google_click( ?array $invite, int $now_ts ): bool {
		if ( 'valid' !== self::token_state( $invite, $now_ts ) || ! empty( $invite['clicked_google_at'] ) ) {
			return false;
		}
		$fields = [
			'clicked_google_at' => gmdate( 'Y-m-d H:i:s', $now_ts ),
			'clicked_at'        => gmdate( 'Y-m-d H:i:s', $now_ts ),
		];
		if ( in_array( (string) ( $invite['engagement_status'] ?? 'none' ), [ 'none', 'opened' ], true ) ) {
			$fields['engagement_status'] = 'clicked';
		}
		if ( empty( $invite['feedback_at'] ) ) {
			$fields['status'] = 'clicked';
		}
		$this->repo->update_invite_fields( (int) $invite['id'], $fields );
		return true;
	}

	/**
	 * Opt-out confirmation model for the GET page. Rendering this must
	 * have NO side effects. Unknown/expired tokens get the same page
	 * shape (with the unified error) so existence is not leaked; the
	 * form is only offered for a valid token.
	 *
	 * @param array<string,mixed>|null $invite
	 * @return array<string,mixed>
	 */
	public function optout_confirmation_model( ?array $invite, string $shop_name, int $now_ts ): array {
		$valid = 'valid' === self::token_state( $invite, $now_ts );
		return [
			'state'        => $valid ? 'confirm' : 'invalid',
			'error'        => $valid ? '' : self::UNIFIED_ERROR,
			'shop_name'    => $shop_name,
			'scopes'       => [ 'global', 'email', 'line' ],
			'default_scope' => 'global',
			'text_version' => (string) $this->config->get( 'consent_text_version', self::CONSENT_TEXT_VERSION ),
		];
	}

	/**
	 * Execute an opt-out after explicit POST confirmation (the plugin
	 * verifies the nonce before calling this; GET never reaches here).
	 *
	 * Scope semantics: global records every known identity and stops
	 * everything; email/line record only that channel's identities and
	 * suppress only that channel's queued jobs. Global always wins in
	 * eligibility checks. Re-binding a LINE/email identity later never
	 * clears these rows (re-binding != re-consent).
	 *
	 * @param array<string,mixed>|null $invite Hydrated invite row.
	 * @return array{outcome:string,scope:string} outcome: opted_out|invalid
	 */
	public function execute_optout( ?array $invite, string $scope, string $source, int $now_ts ): array {
		$scope = in_array( $scope, [ 'line', 'email', 'global' ], true ) ? $scope : 'global';
		if ( 'valid' !== self::token_state( $invite, $now_ts ) ) {
			return [ 'outcome' => 'invalid', 'scope' => $scope ];
		}
		$hydrated = $this->service->hydrate( $invite );
		$meta     = [
			'text_version' => (string) $this->config->get( 'consent_text_version', self::CONSENT_TEXT_VERSION ),
			'confirmed_at' => gmdate( 'Y-m-d H:i:s', $now_ts ),
			'confirmation' => 'explicit_post',
		];
		$identities = [];
		if ( 'global' === $scope || 'email' === $scope ) {
			if ( '' !== trim( (string) ( $hydrated['email'] ?? '' ) ) ) {
				$identities[] = [ 'email', (string) $hydrated['email'] ];
			}
		}
		if ( 'global' === $scope || 'line' === $scope ) {
			if ( '' !== trim( (string) ( $hydrated['external_uid'] ?? '' ) ) ) {
				$identities[] = [ 'uid', (string) $hydrated['external_uid'] ];
			}
			if ( '' !== trim( (string) ( $hydrated['phone'] ?? '' ) ) ) {
				$identities[] = [ 'phone', (string) $hydrated['phone'] ];
			}
		}
		foreach ( $identities as [ $type, $value ] ) {
			$this->service->record_optout( $type, $value, $scope, $source, $meta );
		}
		$this->repo->suppress_queued_jobs( (int) $invite['id'], 'global' === $scope ? '' : $scope );
		// Pending invites of this identity reach a terminal cancelled
		// state instead of staying 'scheduled' (#27); sent invites
		// keep their sent axis, only the reminder stops (below).
		$this->service->cancel_pending_for_optout( $identities, $scope, $source, $now_ts );
		if ( 'global' === $scope ) {
			$fields = [
				'optout_at'       => gmdate( 'Y-m-d H:i:s', $now_ts ),
				'consent_status'  => 'opted_out',
				'reminder_status' => 'stopped',
			];
			if ( empty( $invite['feedback_at'] ) ) {
				$fields['status'] = 'optout';
			}
			$this->repo->update_invite_fields( (int) $invite['id'], $fields );
		}
		return [ 'outcome' => 'opted_out', 'scope' => $scope ];
	}

	/**
	 * Private feedback submission for a personal invite.
	 *
	 * Order matters: expiry/validity first, then the feedback-table
	 * insert (UNIQUE tenant+invite) is the gate — only the winner
	 * mirrors onto the invite row and notifies. A duplicate (including
	 * a legacy row with feedback_at but no feedback-table row, which
	 * is backfilled as the winner) returns feedback_already_submitted
	 * without overwriting or re-notifying.
	 *
	 * @param array<string,mixed>|null $invite
	 * @param callable(array<string,mixed>):void|null $notify Called once, winner only.
	 * @return array{outcome:string,low_rating:bool}
	 */
	public function submit_feedback( ?array $invite, int $rating, string $text, bool $contact_ok, int $now_ts, ?callable $notify = null ): array {
		if ( 'valid' !== self::token_state( $invite, $now_ts ) ) {
			return [ 'outcome' => self::TOKEN_INVALID, 'low_rating' => false ];
		}
		$rating = max( 0, min( 5, $rating ) );
		$invite_id = (int) $invite['id'];

		$existing = $this->repo->find_feedback( $invite_id );
		if ( null !== $existing || ! empty( $invite['feedback_at'] ) || 'submitted' === (string) ( $invite['feedback_status'] ?? '' ) ) {
			if ( null === $existing ) {
				// Legacy 1.2.3 inline feedback: adopt it into the table
				// as the immutable first submission (Stage 5 backfills
				// the rest); the new attempt still does not overwrite.
				$this->repo->insert_feedback( [
					'invite_id'            => $invite_id,
					'canonical_service_id' => (string) ( $invite['canonical_service_id'] ?? '' ) ?: null,
					'rating'               => isset( $invite['rating'] ) && null !== $invite['rating'] ? (int) $invite['rating'] : null,
					'feedback_text'        => (string) ( $invite['feedback_text'] ?? '' ),
					'contact_ok'           => ! empty( $invite['feedback_contact_ok'] ) ? 1 : 0,
					'is_public'            => 0,
					'created_at'           => (string) ( $invite['feedback_at'] ?? gmdate( 'Y-m-d H:i:s', $now_ts ) ),
				] );
			}
			return [ 'outcome' => self::FEEDBACK_ALREADY_SUBMITTED, 'low_rating' => false ];
		}

		$feedback_id = $this->repo->insert_feedback( [
			'invite_id'            => $invite_id,
			'canonical_service_id' => (string) ( $invite['canonical_service_id'] ?? '' ) ?: null,
			'rating'               => $rating > 0 ? $rating : null,
			'feedback_text'        => $text,
			'contact_ok'           => $contact_ok ? 1 : 0,
			'is_public'            => 0,
		] );
		if ( null === $feedback_id ) {
			// Lost a concurrent race on UNIQUE(tenant,invite).
			return [ 'outcome' => $this->repo->was_duplicate() ? self::FEEDBACK_ALREADY_SUBMITTED : 'feedback_failed', 'low_rating' => false ];
		}

		$this->repo->update_invite_fields( $invite_id, [
			'rating'              => $rating > 0 ? $rating : null,
			'feedback_text'       => $text,
			'feedback_contact_ok' => $contact_ok ? 1 : 0,
			'feedback_at'         => gmdate( 'Y-m-d H:i:s', $now_ts ),
			'feedback_status'     => 'submitted',
			'engagement_status'   => 'feedback',
			'status'              => 'feedback',
		] );
		$low = $rating >= 1 && $rating <= 3;
		if ( null !== $notify ) {
			$fresh = $this->repo->find_invite( $invite_id ) ?? $invite;
			$notify( $this->service->hydrate( $fresh ) );
		}
		return [ 'outcome' => self::FEEDBACK_SUBMITTED, 'low_rating' => $low ];
	}
}
