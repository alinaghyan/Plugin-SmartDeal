<?php
/**
 * Abandoned carts: remembers carts whose owner can be reached and offers a code to come back.
 * Orders waiting for payment are not handled here (the MaliDev SMS plugin reminds those).
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Carts {
	public static function init(): void {
		add_action( 'woocommerce_after_calculate_totals', array( self::class, 'watch' ), 900 );
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'on_order' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'on_order' ) );
		add_action( 'wp_ajax_nopriv_smartdeal_contact', array( self::class, 'ajax_contact' ) );
		add_action( 'template_redirect', array( self::class, 'restore' ), 1 );
	}

	/** Only collect anything while a cart campaign is running. */
	public static function on(): bool {
		return Util::get( 'cart_capture' ) && Campaigns::live( 'cart' );
	}

	private static function session_key(): string {
		return WC()->session ? (string) WC()->session->get_customer_id() : '';
	}

	public static function watch( $cart ): void {
		global $wpdb;
		static $last = '';
		if ( ! $cart instanceof \WC_Cart || ! self::on() || '' === self::session_key() ) {
			return;
		}
		$key   = self::session_key();
		$items = array();
		foreach ( $cart->get_cart() as $line ) {
			$items[] = array( 'p' => (int) $line['product_id'], 'v' => (int) $line['variation_id'], 'q' => (float) $line['quantity'], 'a' => (array) $line['variation'] );
		}
		$json = (string) wp_json_encode( $items );
		if ( $last === $json ) {
			return;
		}
		$last = $json;
		$t    = DB::t( 'carts' );
		$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE session_key = %s", $key ), ARRAY_A );
		if ( ! $items ) {
			if ( $row && in_array( $row['status'], array( 'open', 'reminded' ), true ) ) {
				$wpdb->delete( $t, array( 'id' => $row['id'] ) );
			}
			return;
		}
		if ( $row && $row['items'] === $json && in_array( $row['status'], array( 'open', 'reminded' ), true ) ) {
			return; // Same cart, still being viewed or already reminded.
		}
		$contact = get_current_user_id() ? Customers::person( get_current_user_id() ) : (array) WC()->session->get( 'smartdeal_contact', array() );
		$data    = array_intersect_key( $contact, array_flip( array( 'user_id', 'mobile', 'email', 'first_name', 'last_name' ) ) ) + array(
			'items'      => $json,
			'total'      => (float) $cart->get_displayed_subtotal(),
			'updated_at' => Util::now(),
		);
		if ( $row ) {
			// A changed cart may be reminded again only after a finished purchase started a new one.
			if ( in_array( $row['status'], array( 'ordered', 'recovered' ), true ) ) {
				$data += array( 'status' => 'open', 'order_id' => 0, 'token' => wp_generate_password( 20, false ) );
			}
			$wpdb->update( $t, $data, array( 'id' => $row['id'] ) );
		} else {
			$wpdb->insert( $t, $data + array( 'session_key' => $key, 'token' => wp_generate_password( 20, false ) ) );
		}
	}

	/** Guest typed a mobile or email on the checkout form. */
	public static function ajax_contact(): void {
		global $wpdb;
		if ( ! check_ajax_referer( 'smartdeal_front', 'nonce', false ) || ! self::on() || ! WC()->session || ! Util::rate_limit( 'contact|' . self::session_key(), 20, HOUR_IN_SECONDS ) ) {
			wp_send_json_error( null, 200 );
		}
		$p = array_filter(
			array(
				'mobile'     => Util::mobile( wp_unslash( $_POST['mobile'] ?? '' ) ), // phpcs:ignore
				'email'      => Util::email( wp_unslash( $_POST['email'] ?? '' ) ), // phpcs:ignore
				'first_name' => mb_substr( sanitize_text_field( wp_unslash( (string) ( $_POST['first_name'] ?? '' ) ) ), 0, 90 ),
				'last_name'  => mb_substr( sanitize_text_field( wp_unslash( (string) ( $_POST['last_name'] ?? '' ) ) ), 0, 90 ),
			)
		);
		if ( empty( $p['mobile'] ) && empty( $p['email'] ) ) {
			wp_send_json_error( null, 200 );
		}
		WC()->session->set( 'smartdeal_contact', $p );
		$wpdb->update( DB::t( 'carts' ), $p + array( 'updated_at' => Util::now() ), array( 'session_key' => self::session_key(), 'status' => 'open' ) );
		wp_send_json_success();
	}

	public static function on_order( $order ): void {
		global $wpdb;
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$t      = DB::t( 'carts' );
		$mobile = Util::mobile( $order->get_billing_phone() );
		$or     = array( $wpdb->prepare( 'session_key = %s', self::session_key() ) );
		if ( $order->get_customer_id() ) {
			$or[] = $wpdb->prepare( 'user_id = %d', $order->get_customer_id() );
		}
		if ( '' !== $mobile ) {
			$or[] = $wpdb->prepare( 'mobile = %s', $mobile );
		}
		$wpdb->query( $wpdb->prepare( "UPDATE $t SET status = IF(status = 'reminded', 'recovered', 'ordered'), order_id = %d WHERE status IN ('open','reminded') AND (", $order->get_id() ) . implode( ' OR ', $or ) . ')' ); // phpcs:ignore
	}

	/** Called every few minutes: message owners of carts left alone long enough. */
	public static function scan(): void {
		global $wpdb;
		$t = DB::t( 'carts' );
		foreach ( Campaigns::live( 'cart' ) as $c ) {
			$delay = max( 10, (int) $c['config']['trig']['delay'] );
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE status = 'open' AND updated_at <= %s AND updated_at > %s AND total >= %f AND (mobile <> '' OR email <> '') ORDER BY id LIMIT 100", Util::now( -$delay * MINUTE_IN_SECONDS ), Util::now( -$delay * MINUTE_IN_SECONDS - 3 * DAY_IN_SECONDS ), $c['config']['trig']['min_cart'] ), ARRAY_A ); // phpcs:ignore
			foreach ( $rows as $cart ) {
				$p = array( 'user_id' => (int) $cart['user_id'], 'mobile' => $cart['mobile'], 'email' => $cart['email'], 'first_name' => $cart['first_name'], 'last_name' => $cart['last_name'] );
				if ( Runner::in_cooldown( $c, $p ) || ! Segments::matches( $c['config']['audience'], $p ) ) {
					continue;
				}
				if ( ! $wpdb->update( $t, array( 'status' => 'reminded' ), array( 'id' => $cart['id'], 'status' => 'open' ) ) ) {
					continue; // Another process took it, or the order just came in.
				}
				$r = Runner::issue( $c, $p, 'k' . $cart['id'] . '-' . Util::ts( $cart['updated_at'] ), array( 'context' => 'cart:' . $cart['token'] ) );
				if ( 'new' !== $r['state'] ) {
					$wpdb->update( $t, array( 'status' => 'skipped' ), array( 'id' => $cart['id'] ) );
				}
			}
		}
	}

	public static function cleanup(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . DB::t( 'carts' ) . ' WHERE updated_at < %s', Util::now( -60 * DAY_IN_SECONDS ) ) ); // phpcs:ignore
	}

	public static function url( string $token ): string {
		return home_url( '/?sdc=' . rawurlencode( $token ) );
	}

	/** «?sdc=token»: rebuild the cart, apply the code, open the cart page. */
	public static function restore(): void {
		global $wpdb;
		if ( empty( $_GET['sdc'] ) || ! is_string( $_GET['sdc'] ) || ! WC()->cart ) { // phpcs:ignore
			return;
		}
		nocache_headers();
		$token = (string) preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['sdc'] ) ) ); // phpcs:ignore
		$row   = strlen( $token ) >= 16 ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'carts' ) . ' WHERE token = %s', $token ), ARRAY_A ) : null; // phpcs:ignore
		if ( $row && ! in_array( $row['status'], array( 'ordered', 'recovered' ), true ) ) {
			$issue = $wpdb->get_row( $wpdb->prepare( 'SELECT id, code FROM ' . DB::t( 'issues' ) . ' WHERE context = %s ORDER BY id DESC LIMIT 1', 'cart:' . $token ), ARRAY_A ); // phpcs:ignore
			if ( WC()->session && ! WC()->session->has_session() ) {
				WC()->session->set_customer_session_cookie( true );
			}
			if ( $issue && $issue['code'] ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB::t( 'issues' ) . ' SET clicks = clicks + 1 WHERE id = %d', $issue['id'] ) ); // phpcs:ignore
				Coupons::set_pending( $issue['code'] );
			}
			if ( WC()->cart->is_empty() ) {
				foreach ( (array) json_decode( $row['items'], true ) as $i ) {
					WC()->cart->add_to_cart( (int) $i['p'], (float) $i['q'], (int) $i['v'], (array) $i['a'] );
				}
			} else {
				WC()->cart->calculate_totals();
			}
		}
		wp_safe_redirect( wc_get_cart_url() );
		exit;
	}
}
