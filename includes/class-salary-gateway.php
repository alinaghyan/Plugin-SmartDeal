<?php
/**
 * «کسر از حقوق» in the payment methods; visible only to staff whose organization allows it.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Salary_Gateway extends \WC_Payment_Gateway {
	public function __construct() {
		$this->id                 = Org_Salary::GATEWAY;
		$this->method_title       = 'کسر از حقوق (SmartDeal)';
		$this->method_description = 'فقط به کارکنان سازمان‌هایی نشان داده می‌شود که خرید از حقوق برایشان روشن است. تنظیم آن در «تخفیف هوشمند ← سازمان‌ها» است.';
		$this->title              = 'کسر از حقوق';
		$this->has_fields         = true;
		$this->enabled            = 'yes';
		$this->supports           = array( 'products' );
	}

	/** Cost of the cart, or of the order being paid. */
	private function due(): float {
		return (float) $this->get_order_total();
	}

	public function is_available() {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$due   = $this->due();
		$offer = $due > 0 ? Org_Salary::offer( get_current_user_id() ) : null;
		if ( ! $offer || $due > $offer['left'] + 0.01 ) {
			return false;
		}
		foreach ( Orgs::restricted( $offer['org'] ) && WC()->cart && ! is_wc_endpoint_url( 'order-pay' ) ? WC()->cart->get_cart() : array() as $item ) {
			if ( ! Orgs::allows( $offer['org'], (int) $item['product_id'] ) ) {
				return false;
			}
		}
		return true;
	}

	public function payment_fields() {
		$offer = Org_Salary::offer( get_current_user_id() );
		if ( ! $offer ) {
			return;
		}
		echo '<p>' . esc_html( self::text( $offer ) ) . '</p>';
		if ( $offer['parts'] > 1 ) {
			echo '<p class="form-row"><label for="smartdeal_parts">تعداد قسط</label> <select name="smartdeal_parts" id="smartdeal_parts">';
			foreach ( self::parts( $offer['parts'], $this->due() ) as $n => $label ) {
				echo '<option value="' . (int) $n . '">' . esc_html( $label ) . '</option>';
			}
			echo '</select></p>';
		}
		echo self::sign( $offer, $this->due() ); // phpcs:ignore -- escaped inside.
	}

	public static function text( array $offer ): string {
		return 'مبلغ این سفارش از حقوق شما در ' . $offer['org']['name'] . ' کم می‌شود. ماندهٔ سقف شما: ' . Util::price( $offer['left'] ) . '.' . ( $offer['org']['config']['salary_ok'] ? ' سفارش پس از تأیید سازمان ارسال می‌شود.' : '' );
	}

	/** Consent text, tick and code box of the classic checkout. */
	private static function sign( array $offer, float $due ): string {
		$mode = Consent::mode( $offer['org'] );
		if ( 'off' === $mode ) {
			return '';
		}
		$html = '<details class="smartdeal-sign"><summary>متن رضایت‌نامه</summary><p>' . nl2br( esc_html( Consent::text( $offer, $due, 0 ) ) ) . '</p></details><p class="form-row"><label class="smartdeal-tick"><input type="checkbox" name="smartdeal_sign_ok" value="1"> <span>رضایت‌نامه را خواندم و می‌پذیرم</span></label></p>';
		if ( 'sms' === $mode ) {
			$order = is_wc_endpoint_url( 'order-pay' ) ? absint( get_query_var( 'order-pay' ) ) : 0;
			$html .= '<p class="form-row smartdeal-code-row"><label for="smartdeal_sign_code">کد تأیید پیامکی</label><input type="text" class="input-text" id="smartdeal_sign_code" name="smartdeal_sign_code" inputmode="numeric" autocomplete="one-time-code" dir="ltr" maxlength="5"><button type="button" class="button" data-smartdeal-sign="' . $order . '">ارسال کد</button></p><p class="smartdeal-sign-msg" role="status"></p>';
		}
		return $html;
	}

	/** @return array<int,string> */
	public static function parts( int $max, float $due ): array {
		$out = array();
		for ( $n = 1; $n <= $max; $n++ ) {
			$out[ $n ] = 1 === $n ? 'یک‌جا' : Util::num( $n ) . ' قسط ماهی حدود ' . Util::price( $due / $n );
		}
		return $out;
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		$parts = isset( $_POST['smartdeal_parts'] ) ? absint( $_POST['smartdeal_parts'] ) : 1; // phpcs:ignore -- WooCommerce verified the checkout nonce.
		$sign  = array( 'ok' => ! empty( $_POST['smartdeal_sign_ok'] ), 'code' => isset( $_POST['smartdeal_sign_code'] ) && is_string( $_POST['smartdeal_sign_code'] ) ? sanitize_text_field( wp_unslash( $_POST['smartdeal_sign_code'] ) ) : '' ); // phpcs:ignore
		$ok    = Org_Salary::charge( $order, $parts, $sign );
		if ( is_wp_error( $ok ) ) {
			wc_add_notice( $ok->get_error_message(), 'error' );
			return array( 'result' => 'failure', 'message' => $ok->get_error_message() );
		}
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}
		return array( 'result' => 'success', 'redirect' => $this->get_return_url( $order ) );
	}
}
