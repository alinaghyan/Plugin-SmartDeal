<?php
/**
 * Purchase credit («اعتبار سازمانی»): a personal amount that pays for the goods; the rest is paid by the customer.
 *
 * The balance is never stored. It is always credit − reservations, and a reservation is one row per order,
 * taken under a lock when the order is placed and freed when the order is cancelled, failed or refunded.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Credit {
	/** An unpaid order (customer left the bank page) holds credit this long. */
	private const HOLD = HOUR_IN_SECONDS;

	public static function init(): void {
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'on_checkout' ), 5, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'on_checkout' ), 5 );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_status' ), 15 );
		add_action( 'woocommerce_order_refunded', array( self::class, 'on_status' ), 15 );
		add_action( 'woocommerce_trash_order', array( self::class, 'release' ) );
		add_action( 'woocommerce_delete_order', array( self::class, 'release' ) );
		add_action( 'woocommerce_untrash_order', array( self::class, 'on_status' ) );
		add_filter( 'woocommerce_payment_complete_order_status', array( self::class, 'on_paid' ), 50, 3 );
		add_action( 'woocommerce_before_pay_action', array( self::class, 'before_pay' ) );
	}

	/** Issue id behind a credit coupon, 0 for any other coupon. */
	public static function issue_of( $coupon ): int {
		$r = $coupon instanceof \WC_Coupon ? $coupon->get_meta( Coupons::META_RULES, true ) : array();
		return is_array( $r ) && ! empty( $r['credit'] ) ? (int) $coupon->get_meta( Coupons::META_ISSUE, true ) : 0;
	}

	public static function total( int $issue_id ): float {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( 'SELECT credit FROM ' . DB::t( 'issues' ) . ' WHERE id = %d', $issue_id ) ); // phpcs:ignore
	}

	/** SQL sum of live reservations for alias i. */
	public static function used_sql(): string {
		global $wpdb;
		return $wpdb->prepare( '(SELECT COALESCE(SUM(cr.amount),0) FROM ' . DB::t( 'credit' ) . ' cr WHERE cr.issue_id = i.id AND (cr.held = 0 OR cr.updated_at > %s))', Util::now( -self::HOLD ) ); // phpcs:ignore
	}

	/** What is left, not counting $except_order (the order being placed or edited). */
	public static function balance( int $issue_id, int $except_order = 0 ): float {
		global $wpdb;
		$used = (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount),0) FROM ' . DB::t( 'credit' ) . ' WHERE issue_id = %d AND order_id <> %d AND (held = 0 OR updated_at > %s)', $issue_id, $except_order, Util::now( -self::HOLD ) ) ); // phpcs:ignore
		return max( 0.0, self::total( $issue_id ) - $used );
	}

	/** The order this visitor started and has not paid yet; WooCommerce reuses it on the next attempt. */
	public static function waiting_order(): int {
		return WC()->session ? absint( WC()->session->get( 'order_awaiting_payment' ) ) ?: absint( WC()->session->get( 'store_api_draft_order' ) ) : 0;
	}

	/** Credit used on an order, by issue id. @return array<int,float> */
	private static function lines( \WC_Order $order ): array {
		$out = array();
		foreach ( $order->get_items( 'coupon' ) as $item ) {
			$id    = (int) wc_get_coupon_id_by_code( $item->get_code() );
			$issue = $id ? self::issue_of( new \WC_Coupon( $id ) ) : 0;
			if ( $issue ) {
				$out[ $issue ] = ( $out[ $issue ] ?? 0 ) + (float) $item->get_discount() + (float) $item->get_discount_tax();
			}
		}
		return $out;
	}

	/**
	 * Reserve an order's credit. Two checkouts at the same moment queue on the lock, so together they
	 * can never spend more than the credit.
	 */
	private static function reserve( \WC_Order $order, bool $strict ): bool {
		global $wpdb;
		$lines = self::lines( $order );
		foreach ( $lines as $issue => $amount ) {
			$lock = 'smartdeal_credit_' . $wpdb->prefix . $issue;
			$got  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) );
			$ok   = $got && $amount <= self::balance( $issue, $order->get_id() ) + 0.01;
			if ( $ok || ! $strict ) {
				$wpdb->replace(
					DB::t( 'credit' ),
					array(
						'order_id'   => $order->get_id(),
						'issue_id'   => $issue,
						'amount'     => $amount,
						'held'       => $order->has_status( 'pending' ) ? 1 : 0,
						'updated_at' => Util::now(),
					)
				);
			}
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			if ( ! $ok && $strict ) {
				return false;
			}
		}
		return true;
	}

	/** Runs before payment starts; throwing shows the message and stops the checkout. */
	public static function on_checkout( $order, $data = null, $object = null ): void {
		$order = $object instanceof \WC_Order ? $object : ( $order instanceof \WC_Order ? $order : wc_get_order( $order ) );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		// Back from the bank with a changed cart: the unfinished order gives its credit to this one.
		$old = self::waiting_order();
		$old = $old && $old !== $order->get_id() ? wc_get_order( $old ) : null;
		if ( $old instanceof \WC_Order && $old->has_status( 'pending' ) && array_intersect_key( self::lines( $old ), self::lines( $order ) ) ) {
			$old->update_status( 'cancelled', 'SmartDeal: مشتری سفارش دیگری با همین اعتبار ثبت کرد.' );
		}
		if ( self::reserve( $order, true ) ) {
			return;
		}
		$message = 'اعتبار شما هم‌زمان در سفارش دیگری استفاده شده است. صفحه را تازه کنید تا ماندهٔ جدید محاسبه شود.';
		if ( doing_action( 'woocommerce_store_api_checkout_order_processed' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'smartdeal_credit', esc_html( $message ), 400 );
		}
		throw new \Exception( esc_html( $message ) );
	}

	public static function on_status( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( $order->has_status( array( 'cancelled', 'failed', 'refunded', 'trash', 'checkout-draft' ) ) ) {
			self::release( $order_id );
		} else {
			self::reserve( $order, false ); // The shop's own decision (or a completed payment) always counts.
		}
	}

	public static function release( $order_id ): void {
		global $wpdb;
		$wpdb->delete( DB::t( 'credit' ), array( 'order_id' => (int) $order_id ) );
	}

	/**
	 * Money arrived for an order whose credit was meanwhile spent on another one (two bank pages open at once).
	 * The order waits for the shop instead of being shipped.
	 */
	public static function on_paid( $status, $order_id = 0, $order = null ) {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || self::reserve( $order, true ) ) {
			return $status;
		}
		$order->add_order_note( 'SmartDeal: اعتبار استفاده‌شده در این سفارش پیش‌تر در سفارش دیگری مصرف شده است. پیش از ارسال بررسی کنید.' );
		return 'on-hold';
	}

	/** Paying an old order later: its credit may have been spent elsewhere meanwhile. */
	public static function before_pay( $order ): void {
		if ( $order instanceof \WC_Order && ! self::reserve( $order, true ) ) {
			wc_add_notice( 'ماندهٔ اعتبار شما برای این سفارش کافی نیست. لطفاً سفارش تازه‌ای ثبت کنید.', 'error' );
		}
	}
}
