<?php
/**
 * Refer-a-friend: personal link, first-order gift for the friend, reward after the friend's first purchase.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Referrals {
	private const META   = 'smartdeal_ref';
	private const COOKIE = 'smartdeal_ref';
	public const ORDER   = '_smartdeal_referrer';

	public static function init(): void {
		add_action( 'template_redirect', array( self::class, 'visit' ), 1 );
		add_action( 'woocommerce_add_to_cart', array( self::class, 'gift' ), 5, 0 );
		add_action( 'woocommerce_checkout_create_order', array( self::class, 'attach' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( self::class, 'attach' ) );
		add_action( 'woocommerce_order_status_completed', array( self::class, 'reward' ), 45 );
	}

	public static function on(): bool {
		return Campaigns::live( 'referral_friend' ) || Campaigns::live( 'referral_reward' );
	}

	public static function link( int $user_id ): string {
		$code = (string) get_user_meta( $user_id, self::META, true );
		if ( '' === $code ) {
			$code = strtolower( wp_generate_password( 8, false ) );
			update_user_meta( $user_id, self::META, $code );
		}
		return home_url( '/?sdr=' . $code );
	}

	private static function owner( string $code ): int {
		if ( ! preg_match( '/^[a-z0-9]{8}$/', $code ) ) {
			return 0;
		}
		$ids = get_users( array( 'meta_key' => self::META, 'meta_value' => $code, 'number' => 1, 'fields' => 'ID' ) ); // phpcs:ignore
		return $ids ? (int) $ids[0] : 0;
	}

	public static function visit(): void {
		if ( empty( $_GET['sdr'] ) || ! is_string( $_GET['sdr'] ) ) { // phpcs:ignore
			return;
		}
		nocache_headers();
		$code  = strtolower( sanitize_key( wp_unslash( $_GET['sdr'] ) ) ); // phpcs:ignore
		$owner = self::on() ? self::owner( $code ) : 0;
		if ( $owner && get_current_user_id() !== $owner ) {
			wc_setcookie( self::COOKIE, $code, time() + 30 * DAY_IN_SECONDS, is_ssl(), true );
		}
		wp_safe_redirect( remove_query_arg( 'sdr' ) );
		exit;
	}

	private static function referrer(): int {
		return isset( $_COOKIE[ self::COOKIE ] ) ? self::owner( sanitize_key( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) ) : 0;
	}

	/** The friend's code is made with the first product in the cart, not for every visitor or bot. */
	public static function gift(): void {
		if ( ! isset( $_COOKIE[ self::COOKIE ] ) || ! WC()->session || WC()->session->get( 'smartdeal_gifted' ) ) {
			return;
		}
		$live = Campaigns::live( 'referral_friend' );
		$ref  = $live ? self::referrer() : 0;
		$uid  = get_current_user_id();
		$p    = $uid ? Customers::person( $uid ) : array( 'visitor' => (string) WC()->session->get_customer_id() );
		if ( ! $ref || $ref === $uid || ( $uid && Customers::paid_orders( $uid, $p['mobile'], $p['email'] ) ) ) {
			return;
		}
		$r = Runner::issue( $live[0], $p, 'friend', array( 'contactless' => true, 'context' => 'ref:' . $ref ) );
		WC()->session->set( 'smartdeal_gifted', 1 );
		if ( ! empty( $r['issue']['code'] ) ) {
			Coupons::set_pending( $r['issue']['code'] );
		}
	}

	private static function is_same( int $referrer, array $friend ): bool {
		$r = Customers::person( $referrer );
		foreach ( array( 'user_id', 'mobile', 'email' ) as $k ) {
			if ( ! empty( $r[ $k ] ) && (string) $r[ $k ] === (string) ( $friend[ $k ] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Remember the referrer on the friend's order. Buying with your own link earns nothing. */
	public static function attach( $order ): void {
		$ref = $order instanceof \WC_Order ? self::referrer() : 0;
		if ( ! $ref || $order->get_meta( self::ORDER ) ) {
			return;
		}
		$friend = Runner::order_person( $order );
		if ( ! self::is_same( $ref, $friend ) && 0 === Customers::paid_orders( $friend['user_id'], $friend['mobile'], $friend['email'] ) ) {
			$order->update_meta_data( self::ORDER, $ref );
		}
	}

	public static function reward( $order_id ): void {
		$order = wc_get_order( $order_id );
		$ref   = $order instanceof \WC_Order ? (int) $order->get_meta( self::ORDER ) : 0;
		if ( ! $ref ) {
			return;
		}
		$friend = Runner::order_person( $order );
		$p      = Customers::person( $ref );
		if ( ! $p || self::is_same( $ref, $friend ) ) {
			return;
		}
		if ( ! Campaigns::live( 'referral_reward' ) || Abuse::blocked( $friend ) || ! Abuse::reward_ok( $ref, $order ) ) {
			return;
		}
		foreach ( Campaigns::live( 'referral_reward' ) as $c ) {
			if ( Wallet::gross( $order ) >= (float) $c['config']['trig']['min_order'] ) {
				Runner::issue( $c, $p, 'f' . Customers::key( $friend ), array( 'contactless' => true, 'context' => 'friend-order:' . $order->get_id() ) );
			}
		}
		Messages::kick();
	}
}
