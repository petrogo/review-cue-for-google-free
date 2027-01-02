<?php
/** Quick-start wizard state: Google link step + test invite
 * step, persisted per store.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


final class ReviewCue_Wizard_State {

	public const STEPS = [ 'google', 'test' ];

	/** @var null|callable():array */
	private $get_state;
	/** @var null|callable(array):void */
	private $set_state;
	/** @var callable():int */
	private $clock;
	private int $tenant_id;

	public function __construct( int $tenant_id = 1, ?callable $get_state = null, ?callable $set_state = null, ?callable $clock = null ) {
		$this->tenant_id = max( 1, $tenant_id );
		$this->get_state = $get_state;
		$this->set_state = $set_state;
		$this->clock     = $clock ?? static fn(): int => time();
	}

	public static function option_name( int $tenant_id ): string {
		return 'reviewcue_wizard_' . max( 1, $tenant_id );
	}

	/** @return array<string,mixed> */
	public function state(): array {
		if ( null !== $this->get_state ) {
			$state = call_user_func( $this->get_state );
		} elseif ( function_exists( 'get_option' ) ) {
			$state = get_option( self::option_name( $this->tenant_id ), [] );
		} else {
			$state = [];
		}
		return self::normalise( is_array( $state ) ? $state : [] );
	}

	/** @param array<string,mixed> $state @return array<string,mixed> */
	public static function normalise( array $state ): array {
		$out = [ 'steps' => [], 'dismissed' => ! empty( $state['dismissed'] ) ];
		foreach ( self::STEPS as $step ) {
			$row = is_array( $state['steps'][ $step ] ?? null ) ? $state['steps'][ $step ] : [];
			$out['steps'][ $step ] = [
				'done'    => ! empty( $row['done'] ),
				'skipped' => ! empty( $row['skipped'] ),
				'at'      => isset( $row['at'] ) ? (int) $row['at'] : null,
				'note'    => isset( $row['note'] ) ? (string) $row['note'] : '',
			];
		}
		return $out;
	}

	private function save( array $state ): void {
		$state['tenant_id'] = $this->tenant_id;
		if ( null !== $this->set_state ) {
			call_user_func( $this->set_state, $state );
		} elseif ( function_exists( 'update_option' ) ) {
			update_option( self::option_name( $this->tenant_id ), $state, false );
		}
	}

	public function mark( string $step, bool $skipped = false, string $note = '' ): array {
		$state = $this->state();
		if ( in_array( $step, self::STEPS, true ) ) {
			$state['steps'][ $step ] = [
				'done'    => ! $skipped,
				'skipped' => $skipped,
				'at'      => (int) call_user_func( $this->clock ),
				'note'    => $note,
			];
			$this->save( $state );
		}
		return $state;
	}

	public function dismiss( bool $dismissed = true ): array {
		$state              = $this->state();
		$state['dismissed'] = $dismissed;
		$this->save( $state );
		return $state;
	}

	public function reset(): array {
		$state = self::normalise( [] );
		$this->save( $state );
		return $state;
	}

	/**
	 * Progress summary for the overview checklist / wizard header.
	 * $derived lets live settings count as done (e.g. brand sync
	 * already configured before the wizard existed) without writing.
	 *
	 * @param array<string,bool> $derived step => done by configuration.
	 * @return array{steps:array<string,array>,done:int,total:int,complete:bool,current:?string,dismissed:bool}
	 */
	public function progress( array $derived = [] ): array {
		$state   = $this->state();
		$done    = 0;
		$current = null;
		foreach ( self::STEPS as $step ) {
			$row = $state['steps'][ $step ];
			if ( ! $row['done'] && ! $row['skipped'] && ! empty( $derived[ $step ] ) ) {
				$row['done']    = true;
				$row['derived'] = true;
			}
			$state['steps'][ $step ] = $row;
			if ( $row['done'] || $row['skipped'] ) {
				$done++;
			} elseif ( null === $current ) {
				$current = $step;
			}
		}
		return [
			'steps'     => $state['steps'],
			'done'      => $done,
			'total'     => count( self::STEPS ),
			'complete'  => $done === count( self::STEPS ),
			'current'   => $current,
			'dismissed' => $state['dismissed'],
		];
	}
}

