<?php
/**
 * Written consent of an employee before a purchase is withheld from salary: the text, when, from where,
 * and a code sent to the number the organization knows.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Consent {
	public const MODES = array( 'sms' => 'کد پیامکی روی موبایل کارمند', 'tick' => 'فقط تیک «می‌پذیرم»', 'off' => 'بدون رضایت‌نامه' );
	public const TEXT  = 'اینجانب {name} (موبایل {mobile}، کد پرسنلی {code}) می‌پذیرم که {org} مبلغ {amount} بابت سفارش {order} از {shop} را در {parts} قسط از حقوق من کسر کند. اگر همکاری من با سازمان پایان یابد، ماندهٔ قسط‌ها یک‌جا از تسویه‌حساب من کسر می‌شود.';
	private const LIFE = 10 * MINUTE_IN_SECONDS;

	public static function init(): void {
		add_action( 'wp_ajax_smartdeal_salary_code', array( self::class, 'ajax' ) );
		add_action( 'template_redirect', array( self::class, 'mine' ), 4 );
	}

	public static function mode( array $org ): string {
		return isset( self::MODES[ $org['config']['sign'] ?? '' ] ) ? $org['config']['sign'] : 'sms';
	}

	/** Words of this purchase. The order number is not known before the order is placed. */
	public static function text( array $offer, float $amount, int $parts, string $order = '' ): string {
		$m = $offer['member'];
		$t = trim( (string) ( $offer['org']['config']['sign_text'] ?? '' ) ) ?: self::TEXT;
		return Messages::render(
			$t,
			array(
				'name'   => Orgs::name( $m ),
				'mobile' => Util::fa( $m['mobile'] ),
				'code'   => Util::fa( $m['code'] ?: '—' ),
				'org'    => $offer['org']['info']['legal'] ?: $offer['org']['name'],
				'amount' => $amount > 0 ? Util::price( $amount ) : 'قابل پرداخت',
				'order'  => '' !== $order ? Util::fa( $order ) : 'حاضر',
				'shop'   => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
				'parts'  => $parts ? Util::num( $parts ) : 'تعداد انتخاب‌شدهٔ',
				'date'   => Util::date( time() ),
			)
		);
	}

	/* ---------- the code ---------- */

	private static function key( int $uid ): string {
		return 'smartdeal_sign_' . $uid;
	}

	private static function hash( int $uid, string $code ): string {
		return hash_hmac( 'sha256', $uid . '|' . $code, wp_salt( 'nonce' ) );
	}

	/** What the visitor is about to pay, worked out here and never taken from the browser. */
	private static function due(): float {
		$id    = isset( $_POST['order'] ) ? absint( $_POST['order'] ) : 0; // phpcs:ignore
		$order = $id ? wc_get_order( $id ) : null;
		if ( $order instanceof \WC_Order && (int) $order->get_customer_id() === get_current_user_id() && $order->needs_payment() ) {
			return (float) $order->get_total();
		}
		WC()->cart->calculate_totals();
		return (float) WC()->cart->get_total( 'edit' );
	}

	public static function ajax(): void {
		check_ajax_referer( 'smartdeal_salary', 'nonce' );
		$uid   = get_current_user_id();
		$offer = $uid ? Org_Salary::offer( $uid ) : null;
		$due   = $offer && WC()->cart ? self::due() : 0.0;
		if ( ! $offer || $due <= 0 || $due > $offer['left'] + 0.01 ) {
			wp_send_json_error( array( 'message' => 'سقف خرید از حقوق شما برای این سفارش کافی نیست.' ) );
		}
		if ( ! Util::rate_limit( 'sign1_' . $uid, 1, MINUTE_IN_SECONDS ) ) {
			wp_send_json_error( array( 'message' => 'کد فرستاده شد؛ برای ارسال دوباره یک دقیقه صبر کنید.' ) );
		}
		if ( ! Util::rate_limit( 'sign_' . $uid, 6, HOUR_IN_SECONDS ) ) {
			wp_send_json_error( array( 'message' => 'تعداد درخواست زیاد بود؛ یک ساعت دیگر امتحان کنید.' ) );
		}
		$code   = (string) random_int( 10000, 99999 );
		$mobile = $offer['member']['mobile'];
		$tpl    = (string) Util::get( 'sign_template' );
		$ok     = '' !== $tpl
			? Sms::pattern( $mobile, $tpl, array( 'token' => $code, 'token2' => Util::price( $due ), 'token20' => $offer['org']['name'] ) )
			: Sms::text( $mobile, 'کد تأیید کسر ' . Util::price( $due ) . ' از حقوق شما در ' . $offer['org']['name'] . ":\n" . $code . "\nاگر شما خرید نمی‌کنید، این کد را به کسی ندهید." );
		if ( is_wp_error( $ok ) ) {
			wc_get_logger()->warning( 'salary consent: ' . $ok->get_error_message(), array( 'source' => 'smartdeal' ) );
			wp_send_json_error( array( 'message' => 'پیامک فرستاده نشد؛ کمی بعد دوباره امتحان کنید.' ) );
		}
		set_transient( self::key( $uid ), array( 'hash' => self::hash( $uid, $code ), 'amount' => $due, 'org' => $offer['org']['id'], 'tries' => 0 ), self::LIFE );
		wp_send_json_success( array( 'message' => 'کد به ' . Util::fa( substr( $mobile, 0, 4 ) . '***' . substr( $mobile, -4 ) ) . ' فرستاده شد.' ) );
	}

	/** Check what the customer typed or ticked for an order of this amount. @return true|\WP_Error */
	public static function check( array $org, int $uid, float $amount, array $in ) {
		$mode = self::mode( $org );
		if ( 'off' === $mode ) {
			return true;
		}
		if ( empty( $in['ok'] ) ) {
			return new \WP_Error( 'salary', 'برای کسر از حقوق، تیک پذیرش رضایت‌نامه را بزنید.' );
		}
		if ( 'tick' === $mode ) {
			return true;
		}
		$s = get_transient( self::key( $uid ) );
		if ( ! is_array( $s ) || $s['org'] !== $org['id'] ) {
			return new \WP_Error( 'salary', 'کد تأیید کسر از حقوق منقضی شده است؛ «ارسال کد» را بزنید.' );
		}
		if ( abs( $s['amount'] - $amount ) > 0.5 ) {
			return new \WP_Error( 'salary', 'مبلغ سفارش بعد از ارسال کد عوض شده است؛ کد تازه بگیرید.' );
		}
		if ( $s['tries'] >= 5 ) {
			delete_transient( self::key( $uid ) );
			return new \WP_Error( 'salary', 'کد چند بار اشتباه وارد شد؛ کد تازه بگیرید.' );
		}
		if ( ! hash_equals( $s['hash'], self::hash( $uid, (string) preg_replace( '/\D/', '', Util::digits( (string) ( $in['code'] ?? '' ) ) ) ) ) ) {
			++$s['tries'];
			set_transient( self::key( $uid ), $s, self::LIFE );
			return new \WP_Error( 'salary', 'کد تأیید کسر از حقوق درست نیست.' );
		}
		return true;
	}

	/** Keep the signed words with the order; they are never rewritten. */
	public static function store( \WC_Order $order, array $offer, int $parts ): void {
		global $wpdb;
		$mode = self::mode( $offer['org'] );
		$uid  = (int) $order->get_customer_id();
		if ( 'off' === $mode ) {
			return;
		}
		delete_transient( self::key( $uid ) );
		$row         = array(
			'order_id'   => $order->get_id(),
			'org_id'     => $offer['org']['id'],
			'user_id'    => $uid,
			'mobile'     => $offer['member']['mobile'],
			'name'       => Orgs::name( $offer['member'] ),
			'method'     => $mode,
			'amount'     => (float) $order->get_total(),
			'parts'      => $parts,
			'words'      => self::text( $offer, (float) $order->get_total(), $parts, $order->get_order_number() ),
			'ip'         => Util::ip(),
			'created_at' => Util::now(),
		);
		$row['seal'] = self::seal( $row );
		$wpdb->delete( DB::t( 'org_consents' ), array( 'order_id' => $order->get_id() ) ); // The same order tried again.
		$wpdb->insert( DB::t( 'org_consents' ), $row );
	}

	/** Changes made directly in the database show up as a broken seal. */
	private static function seal( array $r ): string {
		return substr( hash_hmac( 'sha256', implode( '|', array( $r['order_id'], $r['org_id'], $r['user_id'], $r['mobile'], $r['method'], number_format( (float) $r['amount'], 4, '.', '' ), $r['parts'], $r['words'], $r['ip'], $r['created_at'] ) ), wp_salt( 'secure_auth' ) ), 0, 24 );
	}

	public static function of_order( int $order ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'org_consents' ) . ' WHERE order_id = %d', $order ), ARRAY_A ); // phpcs:ignore
		return $r ? $r + array( 'whole' => hash_equals( self::seal( $r ), $r['seal'] ) ) : null;
	}

	/** The employee's own copy. */
	public static function mine(): void {
		$id = isset( $_GET['sd_consent'] ) ? absint( $_GET['sd_consent'] ) : 0; // phpcs:ignore
		if ( ! $id ) {
			return;
		}
		$c = self::of_order( $id );
		if ( ! $c || ! get_current_user_id() || (int) $c['user_id'] !== get_current_user_id() ) {
			wp_die( 'رضایت‌نامه پیدا نشد.', '', array( 'response' => 404 ) );
		}
		nocache_headers();
		Org_View::consent( Orgs::get( (int) $c['org_id'] ), $c );
	}
}
