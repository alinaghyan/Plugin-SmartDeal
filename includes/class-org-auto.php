<?php
/**
 * Monthly credit that an organization gives its staff by itself: on a chosen day last month's leftovers
 * may come back first, then everybody gets the new amount.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Org_Auto {
	public static function defaults(): array {
		return array( 'on' => 0, 'day' => 1, 'amount' => 0, 'depts' => array(), 'back' => 1, 'sms' => 0, 'note' => 'اعتبار ماهانه', 'from' => '' );
	}

	public static function of( array $org ): array {
		return array_merge( self::defaults(), (array) ( $org['config']['auto'] ?? array() ) );
	}

	public static function clean( array $in, array $org ): array {
		$old  = self::of( $org );
		$out  = array(
			'on'     => empty( $in['on'] ) ? 0 : 1,
			'day'    => min( 31, max( 1, (int) Util::amount( $in['day'] ?? 1 ) ) ),
			'amount' => round( Util::amount( $in['amount'] ?? 0 ), wc_get_price_decimals() ),
			'depts'  => array(),
			'back'   => empty( $in['back'] ) ? 0 : 1,
			'sms'    => empty( $in['sms'] ) || ! Orgs::can( $org, 'sms' ) ? 0 : 1,
			'note'   => mb_substr( trim( Util::text( sanitize_text_field( is_scalar( $in['note'] ?? '' ) ? (string) ( $in['note'] ?? '' ) : '' ) ) ), 0, 120 ) ?: 'اعتبار ماهانه',
			'from'   => $old['from'],
		);
		$have = Orgs::depts( $org );
		foreach ( (array) ( $in['dept'] ?? array() ) as $i => $name ) {
			$name = is_scalar( $name ) ? (string) $name : '';
			$v    = $in['dept_amount'][ $i ] ?? '';
			if ( in_array( $name, $have, true ) && is_scalar( $v ) && '' !== trim( (string) $v ) ) {
				$out['depts'][ $name ] = round( Util::amount( $v ), wc_get_price_decimals() ); // 0 = this department gets nothing.
			}
		}
		if ( $out['on'] && ( ! $old['on'] || $old['day'] !== $out['day'] ) ) {
			// Switched on after its day: the first run is next month, not a surprise a minute later.
			$out['from'] = Orgs::period( null, self::today() > self::day( $out ) ? 1 : 0 );
		}
		return $out;
	}

	private static function today(): int {
		return (int) ( Util::is_jalali() ? Jalali::parts()[2] : Util::raw_date( 'j', time() ) );
	}

	/** The chosen day, or the last day of a shorter month. */
	private static function day( array $a ): int {
		[ $from, $to ] = Orgs::bounds( Orgs::period() );
		return min( $a['day'], (int) round( ( $to - $from ) / DAY_IN_SECONDS ) );
	}

	/** @return array<string,float> what everybody gets */
	public static function rows( array $org ): array {
		$a   = self::of( $org );
		$out = array();
		foreach ( Orgs::members( $org, '', '', true ) as $m ) {
			$v = (float) ( $a['depts'][ $m['dept'] ] ?? $a['amount'] );
			if ( $v > 0 && '' !== $m['mobile'] ) {
				$out[ $m['mobile'] ] = $v;
			}
		}
		return $out;
	}

	private static function key( int $org, string $period ): string {
		return 'smartdeal_auto_' . $org . '_' . $period;
	}

	/** Result of a month for the panel. @return array{step:string,text:string,at:int}|array{} */
	public static function state( array $org, ?string $period = null ): array {
		$s = get_option( self::key( $org['id'], $period ?? Orgs::period() ) );
		return is_array( $s ) ? $s : array();
	}

	/** Every tick; each step happens once a month. */
	public static function run(): void {
		if ( ! Orgs::on() || ! Wallet::own() ) {
			return;
		}
		$period = Orgs::period();
		foreach ( Orgs::all() as $org ) {
			$a = self::of( $org );
			if ( 'active' !== $org['status'] || ! $a['on'] || $period < $a['from'] || self::today() < self::day( $a ) || ! Orgs::can( $org, 'give', 0 ) ) {
				continue;
			}
			self::step( $org, $a, self::key( $org['id'], $period ) );
		}
	}

	private static function save( string $key, string $step, string $text = '', int $batch = 0 ): void {
		update_option( $key, array( 'step' => $step, 'text' => $text, 'batch' => $batch, 'at' => time() ), false );
	}

	private static function step( array $org, array $a, string $key ): void {
		$s = get_option( $key );
		if ( ! is_array( $s ) ) {
			if ( ! add_option( $key, array( 'step' => 'start', 'text' => '', 'batch' => 0, 'at' => time() ), '', false ) ) {
				return; // Another process has just begun.
			}
			$s = get_option( $key );
			if ( $a['back'] ) {
				Org_Credit::forget();
				$back = Org_Credit::take( $org, array_map( '__return_zero', Org_Credit::people( $org ) ), 'پایان مهلت اعتبار ماه قبل' );
				if ( ! is_wp_error( $back ) ) {
					self::save( $key, 'back', '', $back );
					$s = get_option( $key );
				}
			}
		}
		if ( 'done' === $s['step'] || 'run' === $s['step'] ) {
			return;
		}
		if ( 'back' === $s['step'] && 'running' === ( Wallet_Batch::get( (int) $s['batch'] )['status'] ?? '' ) ) {
			return; // Big organizations: wait until all the leftovers are back.
		}
		if ( 'fail' === $s['step'] && $s['at'] > time() - HOUR_IN_SECONDS ) {
			return;
		}
		$told = 'fail' === $s['step'];
		$rows = self::rows( $org );
		if ( ! $rows ) {
			self::save( $key, 'done', 'کسی برای شارژ نبود.' );
			return;
		}
		self::save( $key, 'run' ); // If the server dies from here on, the month is not repeated.
		Org_Credit::forget();
		$ok = Org_Credit::give( $org, $rows, $a['note'], (bool) $a['sms'] );
		if ( is_wp_error( $ok ) ) {
			self::save( $key, 'fail', $ok->get_error_message() );
			if ( ! $told ) {
				Orgs::log( $org['id'], 'auto', 'انجام نشد: ' . $ok->get_error_message() );
				Org_Bills::tell_managers( $org, 'give', 'شارژ خودکار این ماه انجام نشد. ' . $ok->get_error_message() );
			}
			return;
		}
		$text = Util::num( count( $rows ) ) . ' نفر، ' . Util::price( array_sum( $rows ) );
		self::save( $key, 'done', $text );
		Orgs::log( $org['id'], 'auto', $text );
	}
}
