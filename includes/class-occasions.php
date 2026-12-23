<?php
/**
 * Yearly occasions. Solar dates are exact; lunar ones are calculated and may be off by a day.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Occasions {
	private const SOLAR = array(
		array( 1, 1, 'نوروز' ), array( 1, 13, 'سیزده‌به‌در' ), array( 2, 11, 'روز کارگر' ), array( 2, 12, 'روز معلم' ),
		array( 6, 1, 'روز پزشک' ), array( 7, 1, 'بازگشایی مدارس' ), array( 7, 20, 'روز حافظ' ), array( 9, 16, 'روز دانشجو' ), array( 9, 30, 'شب یلدا' ),
		array( 11, 25, 'ولنتاین' ), array( 12, 5, 'سپندارمذگان و روز مهندس' ), array( 12, 17, 'روز جهانی زن' ),
	);
	/** Hijri month, day. */
	private const LUNAR = array( array( 6, 20, 'روز مادر' ), array( 7, 13, 'روز پدر' ), array( 11, 1, 'روز دختر' ), array( 10, 1, 'عید فطر' ), array( 12, 10, 'عید قربان' ), array( 12, 18, 'عید غدیر' ) );

	/**
	 * @return array<int,array{ts:int,name:string,approx:bool}> sorted by date, inside [from, to).
	 */
	public static function between( int $from, int $to ): array {
		$out = array();
		$add = static function ( int $ts, string $name, bool $approx = false ) use ( &$out, $from, $to ): void {
			if ( $ts >= $from && $ts < $to ) {
				$out[] = array( 'ts' => $ts, 'name' => $name, 'approx' => $approx );
			}
		};
		$y1 = Jalali::parts( $from )[0];
		$y2 = Jalali::parts( $to )[0];
		for ( $y = $y1; $y <= $y2; $y++ ) {
			foreach ( self::SOLAR as [ $m, $d, $name ] ) {
				$add( Util::parse_date( "$y/$m/$d" ), $name );
			}
		}
		$g1 = (int) Util::raw_date( 'Y', $from );
		$g2 = (int) Util::raw_date( 'Y', $to );
		for ( $g = $g1; $g <= $g2; $g++ ) {
			// The Friday after the fourth Thursday of November.
			$bf = new \DateTimeImmutable( "fourth thursday of november $g", wp_timezone() );
			$add( $bf->modify( '+1 day' )->getTimestamp(), 'بلک فرایدی' );
		}
		if ( class_exists( '\\IntlCalendar' ) ) {
			$cal = \IntlCalendar::createInstance( wp_timezone_string(), 'en@calendar=islamic-civil' );
			$cal = $cal ?: null;
			for ( $h = $g1 - 580; $cal && $h <= $g2 - 577; $h++ ) {
				foreach ( self::LUNAR as [ $m, $d, $name ] ) {
					$cal->clear();
					$cal->set( $h, $m - 1, $d );
					$add( Util::day( (int) ( $cal->getTime() / 1000 ) ), $name, true );
				}
			}
		}
		usort( $out, static fn( $a, $b ) => $a['ts'] <=> $b['ts'] );
		return $out;
	}

	public static function upcoming( int $days = 365 ): array {
		return self::between( Util::day( time() ), Util::day( time(), $days ) );
	}
}
