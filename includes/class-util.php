<?php
/**
 * Settings, normalising and formatting helpers.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Util {
	public const OPTION = 'smartdeal_settings';

	private static ?array $settings = null;

	/* ---------- settings ---------- */

	public static function defaults(): array {
		return array(
			'sms_provider'    => 'auto', // auto|kavenegar|smsir|melipayamak|off.
			'sms_key'         => '',
			'sms_line'        => '',
			'sms_user'        => '',
			'from_name'       => '',
			'from_email'      => '',
			'smtp_on'         => 0,
			'smtp_site'       => 0,
			'smtp_host'       => '',
			'smtp_port'       => 587,
			'smtp_secure'     => 'tls',
			'smtp_user'       => '',
			'smtp_pass'       => '',
			'email_accent'    => '#8f1748',
			'email_footer'    => '',
			'window_from'     => 9,
			'window_to'       => 21,
			'batch'           => 40,
			'daily_cap'       => 0,
			'attempts'        => 3,
			'birth_account'   => 1,
			'birth_checkout'  => 0,
			'birth_register'  => 0,
			'birth_meta'      => 'smartdeal_birthdate',
			'nid_meta'        => '',
			'consent_show'    => 1,
			'consent_need'    => 0,
			'consent_label'   => 'مایلم پیامک و ایمیل تخفیف‌ها و پیشنهادهای فروشگاه را دریافت کنم.',
			'new_days'        => 30,
			'loyal_orders'    => 3,
			'inactive_days'   => 90,
			'cleanup_days'    => 30,
			'cart_capture'    => 1,
			'my_codes'        => 1,
			'popups_on'       => 1,
			'wallet_on'       => 0,
			'orgs_on'         => 0,
			'org_join'        => 'approve', // off|approve|auto: may organizations register themselves.
			'gifts_on'        => 0,
			'shield'          => 'warn', // off|warn|block.
			'shield_basis'    => 'max', // max|last|avg.
			'shield_margin'   => 0,
			'cb_on'           => 0,
			'cb_rows'         => '[]', // [from, percent|fixed, value, cap].
			'cb_delay'        => 3,
			'cb_ex_cats'      => '[]',
			'cb_wallet'       => 0,
			'cb_coupon'       => 1,
			'cb_sms'          => 1,
			'club_on'         => 0,
			'club_rows'       => '[]', // [name, from, percent].
			'club_months'     => 12,
			'club_mode'       => 'max', // max|sum with the cashback steps.
			'club_sms'        => '',
			'pt_on'           => 0,
			'pt_per'          => 10000, // Money for one point.
			'pt_value'        => 100, // Wallet money of one point.
			'pt_min'          => 100,
			'pt_months'       => 12,
			'pt_signup'       => 0,
			'pt_review'       => 0,
			'wh_on'           => 0,
			'wh_title'        => 'گردونهٔ شانس',
			'wh_rows'         => '[]', // [{k,label,type,value,weight,stock}].
			'wh_who'          => 'mobile', // mobile|buyer|any.
			'wh_free'         => 1,
			'wh_days'         => 30,
			'wh_order'        => 0,
			'wh_since'        => 0,
			'wh_cost'         => 0,
			'wh_valid'        => 7,
			'wh_min'          => 0,
			'wh_from'         => 0,
			'wh_to'           => 0,
			'wh_float'        => 1,
			'wh_side'         => 'right', // right|left.
			'refill_cats'     => '[]', // [category, days].
			'abuse_on'        => 1,
			'abuse_min'       => 3,
			'abuse_hold'      => 1,
			'quote_days'      => 7,
			'gift_sell'       => 1,
			'gift_amounts'    => '',
			'gift_min'        => 0,
			'gift_max'        => 0,
			'gift_days'       => 365,
			'gift_sms'        => "{name} عزیز، {from} برای شما {occasion} به مبلغ {amount} فرستاد:\n{link}",
			'gift_template'   => '',
			'sign_template'   => '',
			'wallet_engine'   => 'auto', // auto|own|external.
			'wallet_sms'      => '{name} عزیز، کیف پول شما در {shop_name} به مبلغ {amount} {action}. موجودی: {balance}',
			'wallet_template' => '',
			'progress_bar'    => 1,
			'calendar'        => 'jalali',
			'delete_data'     => 0,
		);
	}

	public static function settings(): array {
		if ( null === self::$settings ) {
			$saved          = get_option( self::OPTION, array() );
			self::$settings = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		}
		return self::$settings;
	}

	/** @return mixed */
	public static function get( string $key ) {
		return self::settings()[ $key ] ?? null;
	}

	public static function save_settings( array $values ): void {
		update_option( self::OPTION, array_merge( self::settings(), $values ) );
		self::$settings = null;
	}

	/** Secrets are stored encrypted with the site's own salt. */
	public static function encrypt( string $plain ): string {
		if ( '' === $plain || ! function_exists( 'openssl_encrypt' ) ) {
			return $plain;
		}
		$iv  = random_bytes( 12 );
		$tag = '';
		$out = openssl_encrypt( $plain, 'aes-256-gcm', hash( 'sha256', wp_salt( 'secure_auth' ), true ), OPENSSL_RAW_DATA, $iv, $tag );
		return false === $out ? $plain : 'sdenc:' . base64_encode( $iv . $tag . $out ); // phpcs:ignore
	}

	public static function secret( string $key ): string {
		return self::decrypt( (string) self::get( $key ) );
	}

	public static function decrypt( string $value ): string {
		if ( 0 !== strpos( $value, 'sdenc:' ) ) {
			return $value;
		}
		$raw = (string) base64_decode( substr( $value, 6 ), true ); // phpcs:ignore
		if ( strlen( $raw ) < 29 ) {
			return '';
		}
		$out = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', hash( 'sha256', wp_salt( 'secure_auth' ), true ), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $out ? '' : $out;
	}

	/* ---------- normalising ---------- */

	public static function digits( string $value ): string {
		return strtr(
			$value,
			array(
				'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
				'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
			)
		);
	}

	public static function fa( $value ): string {
		return strtr( (string) $value, array( '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹' ) );
	}

	/** Localised integer with thousands separators and Persian digits. */
	public static function num( $value ): string {
		return self::fa( number_format( (float) $value, 0, '.', '٬' ) );
	}

	/** Any Iranian mobile spelling → 09xxxxxxxxx, or ''. Same rule as the MaliDev SMS plugin. */
	public static function mobile( $value ): string {
		$p = (string) preg_replace( '/\D/', '', self::digits( is_scalar( $value ) ? (string) $value : '' ) );
		if ( 0 === strpos( $p, '0098' ) ) {
			$p = '0' . substr( $p, 4 );
		} elseif ( 0 === strpos( $p, '98' ) && 12 === strlen( $p ) ) {
			$p = '0' . substr( $p, 2 );
		} elseif ( 0 === strpos( $p, '9' ) && 10 === strlen( $p ) ) {
			$p = '0' . $p;
		}
		return preg_match( '/^09\d{9}$/', $p ) ? $p : '';
	}

	public static function email( $value ): string {
		$e = strtolower( trim( is_scalar( $value ) ? (string) $value : '' ) );
		return is_email( $e ) ? $e : '';
	}

	/** Valid 10-digit Iranian national code (checksum), or ''. Excel often drops leading zeros. */
	public static function national_id( $value ): string {
		$c = (string) preg_replace( '/\D/', '', self::digits( is_scalar( $value ) ? (string) $value : '' ) );
		if ( strlen( $c ) < 8 || strlen( $c ) > 10 ) {
			return '';
		}
		$c = str_pad( $c, 10, '0', STR_PAD_LEFT );
		if ( preg_match( '/^(\d)\1{9}$/', $c ) ) {
			return '';
		}
		$sum = 0;
		for ( $i = 0; $i < 9; $i++ ) {
			$sum += (int) $c[ $i ] * ( 10 - $i );
		}
		$r = $sum % 11;
		return ( $r < 2 ? $r : 11 - $r ) === (int) $c[9] ? $c : '';
	}

	/** National codes are only ever stored as a keyed hash. */
	public static function nid_hash( string $code ): string {
		return hash_hmac( 'sha256', $code, wp_salt( 'auth' ) );
	}

	public static function nid_meta(): string {
		$key = sanitize_key( (string) self::get( 'nid_meta' ) );
		if ( '' === $key && class_exists( '\\MaliDev_Shahkar' ) && is_callable( array( '\\MaliDev_Shahkar', 'settings' ) ) ) {
			$key = sanitize_key( (string) ( \MaliDev_Shahkar::settings()['meta_key'] ?? '' ) );
		}
		return '' !== $key ? $key : 'otino_national_code';
	}

	public static function amount( $value ): float {
		$v = str_replace( array( ',', '٬', '،', ' ' ), '', self::digits( is_scalar( $value ) ? (string) $value : '' ) );
		$v = str_replace( '٫', '.', $v );
		return is_numeric( $v ) ? max( 0.0, (float) $v ) : 0.0;
	}

	/** Arabic ي/ك → Persian ی/ک. */
	public static function text( string $value ): string {
		return str_replace( array( 'ي', 'ك' ), array( 'ی', 'ک' ), $value );
	}

	/* ---------- time ---------- */

	public static function now( int $offset = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}

	public static function gmt( int $ts ): string {
		return gmdate( 'Y-m-d H:i:s', $ts );
	}

	/** GMT «Y-m-d H:i:s» → timestamp. */
	public static function ts( ?string $gmt ): int {
		return $gmt ? (int) strtotime( $gmt . ' UTC' ) : 0;
	}

	public static function is_jalali(): bool {
		return 'gregorian' !== self::get( 'calendar' );
	}

	/** Local date for humans, in the chosen calendar. */
	public static function date( int $ts, bool $time = false, bool $latin = false ): string {
		if ( ! $ts ) {
			return '—';
		}
		if ( self::is_jalali() ) {
			$out = vsprintf( '%04d/%02d/%02d', Jalali::parts( $ts ) );
		} else {
			$out = self::raw_date( 'Y/m/d', $ts );
		}
		if ( $time ) {
			$out .= ' ' . self::raw_date( 'H:i', $ts );
		}
		return $latin ? $out : self::fa( $out );
	}

	/** Site-timezone date() without other plugins' Jalali filters. */
	public static function raw_date( string $format, int $ts ): string {
		return ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( wp_timezone() )->format( $format );
	}

	/** «1405/10/02» or «2026-12-23» (+ «HH:MM») in site time → timestamp, 0 when invalid/empty. */
	public static function parse_date( string $date, string $time = '00:00' ): int {
		$date = trim( self::digits( $date ) );
		if ( ! preg_match( '#^(\d{4})[/-](\d{1,2})[/-](\d{1,2})$#', $date, $m ) ) {
			return 0;
		}
		[ $y, $mo, $d ] = array( (int) $m[1], (int) $m[2], (int) $m[3] );
		if ( $y < 1700 ) {
			if ( $mo < 1 || $mo > 12 || $d < 1 || $d > Jalali::days_in_month( $y, $mo ) ) {
				return 0;
			}
			[ $y, $mo, $d ] = Jalali::to_gregorian( $y, $mo, $d );
		} elseif ( ! checkdate( $mo, $d, $y ) ) {
			return 0;
		}
		$time = self::digits( $time );
		$h    = preg_match( '/^(\d{1,2}):(\d{2})$/', $time, $t ) && $t[1] < 24 && $t[2] < 60 ? array( (int) $t[1], (int) $t[2] ) : array( 0, 0 );
		return ( new \DateTimeImmutable( 'now', wp_timezone() ) )->setDate( $y, $mo, $d )->setTime( $h[0], $h[1] )->getTimestamp();
	}

	/** Start of the local day of $ts, moved by whole days. */
	public static function day( int $ts, int $add = 0, int $hour = 0 ): int {
		return ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( wp_timezone() )->setTime( $hour, 0 )->modify( ( $add >= 0 ? '+' : '' ) . $add . ' days' )->getTimestamp();
	}

	/* ---------- misc ---------- */

	/** «۱٬۲۰۰٬۰۰۰ تومان»: Persian digits, unit after the number, decimals only when there are any. */
	public static function price( $amount ): string {
		$amount = round( (float) $amount, wc_get_price_decimals() );
		$number = number_format( $amount, floor( $amount ) === $amount ? 0 : wc_get_price_decimals(), '٫', '٬' );
		return self::fa( $number ) . ' ' . trim( html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) );
	}

	/** Fixed-window limit. False once $max hits were recorded inside $window seconds. */
	public static function rate_limit( string $bucket, int $max, int $window ): bool {
		$key   = 'smartdeal_rl_' . substr( hash_hmac( 'sha256', $bucket, wp_salt( 'nonce' ) ), 0, 32 );
		$state = get_transient( $key );
		if ( ! is_array( $state ) || $state['reset'] <= time() ) {
			$state = array( 'n' => 0, 'reset' => time() + $window );
		}
		if ( $state['n'] >= $max ) {
			return false;
		}
		++$state['n'];
		set_transient( $key, $state, max( 1, $state['reset'] - time() ) );
		return true;
	}

	/** Proxy headers are ignored on purpose: any visitor can forge them. */
	public static function ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
	}

	/** Positive integer ids, unique. @return int[] */
	public static function ids( $value ): array {
		return array_values( array_unique( array_filter( array_map( 'absint', (array) $value ) ) ) );
	}
}
