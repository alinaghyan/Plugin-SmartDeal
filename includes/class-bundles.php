<?php
/**
 * «خرید یک‌جا»: a small discount for products put in the cart together with one button.
 *
 * The recommendation plugin shows the set and checks what may be in it; this class remembers the set
 * and takes the money off through one automatic coupon, so reports, refunds, the profit shield and
 * accounting treat it like every other campaign. Only complete sets are discounted, piece by piece.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Bundles {
	/** In the WooCommerce session: list of { ids, off }. */
	public const KEY      = 'smartdeal_sets';
	public const META     = '_smartdeal_sets';
	public const OPTION   = 'smartdeal_bundle_campaign';
	private const MAX_OFF = 50;

	/** Money off per line of the calculation that runs now. @var array<string,float> */
	private static array $share = array();

	public static function init(): void {
		add_action( 'pr_bundle_added', array( self::class, 'start' ), 10, 2 );
		add_filter( 'pr_bundle_saving', array( self::class, 'saving' ), 10, 3 );
		add_filter( 'woocommerce_coupon_is_valid', array( self::class, 'validate' ), 15, 3 );
		add_filter( 'woocommerce_coupon_get_amount', array( self::class, 'amount' ), 30, 2 );
		add_filter( 'woocommerce_coupon_get_discount_amount', array( self::class, 'line' ), 30, 5 );
		add_filter( 'woocommerce_order_recalculate_coupons_coupon_object', array( self::class, 'order_context' ), 15, 4 );
		add_action( 'woocommerce_checkout_create_order', array( self::class, 'remember' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( self::class, 'remember' ) );
		add_action( 'woocommerce_cart_emptied', static function (): void {
			if ( WC()->session ) {
				WC()->session->set( self::KEY, null );
			}
		} );
	}

	/** Is this the coupon of the sets? */
	public static function is( $coupon ): bool {
		$id = (int) get_option( self::OPTION );
		return $id && $coupon instanceof \WC_Coupon && $id === (int) $coupon->get_meta( Coupons::META_CAMPAIGN, true );
	}

	/** The shop can stop the discount from the campaign list; the button keeps working without it. */
	private static function stopped(): bool {
		$c = Campaigns::get( (int) get_option( self::OPTION ) );
		return $c && 'active' !== $c['status'];
	}

	/**
	 * A complete set was just put in the cart.
	 *
	 * @param int[] $ids Parent product ids, checked by the recommendation plugin.
	 * @param float $off Percent promised on the page.
	 */
	public static function start( $ids, $off ): void {
		$ids = Util::ids( (array) $ids );
		$off = min( self::MAX_OFF, (float) $off );
		if ( count( $ids ) < 2 || $off <= 0 || ! WC()->session || ! WC()->cart || ! wc_coupons_enabled() ) {
			return;
		}
		$old = Campaigns::get( (int) get_option( self::OPTION ) );
		if ( $old && 'active' === $old['status'] && 'publish' !== get_post_status( (int) $old['coupon_id'] ) ) {
			$old = null; // Its coupon was deleted in WooCommerce: start a new campaign.
			delete_option( self::OPTION );
		}
		$new = ! $old;
		if ( ! Studio::campaign( self::OPTION, 'خرید یک‌جا', 'bundle', array( 'type' => 'percent', 'amount' => $off ) + ( $new ? array( 'mode' => 'shared', 'auto' => 1, 'stackable' => 1, 'per_user' => 0 ) : array() ) ) ) {
			return;
		}
		sort( $ids );
		$sets = array( implode( '-', $ids ) => array( 'ids' => $ids, 'off' => $off ) ) + self::sets();
		WC()->session->set( self::KEY, array_slice( $sets, 0, 10, true ) );
		// Pressing the button again takes back an earlier «remove».
		WC()->session->set( 'smartdeal_declined', array_values( array_diff( (array) WC()->session->get( 'smartdeal_declined', array() ), array( (int) get_option( self::OPTION ) ) ) ) );
		WC()->cart->calculate_totals();
	}

	/** @return array<string,array{ids:int[],off:float}> */
	private static function sets( $object = null ): array {
		$raw = $object instanceof \WC_Order ? $object->get_meta( self::META, true ) : ( WC()->session ? WC()->session->get( self::KEY ) : array() );
		return array_filter( is_array( $raw ) ? $raw : array(), static fn( $s ) => is_array( $s ) && ! empty( $s['ids'] ) && ! empty( $s['off'] ) );
	}

	/** Give every complete set its discount; a piece belongs to one set only. */
	private static function allocate( \WC_Discounts $discounts ): void {
		self::$share = array();
		$lines       = array();
		foreach ( $discounts->get_items() as $key => $item ) {
			if ( ! $item->product || $item->quantity < 1 ) {
				continue;
			}
			$pid                     = $item->product->is_type( 'variation' ) ? $item->product->get_parent_id() : $item->product->get_id();
			$lines[ $pid ][ $key ]   = array( 'left' => (int) floor( (float) $item->quantity ), 'price' => (float) wc_remove_number_precision( $item->price ) / (float) $item->quantity );
		}
		$sets = self::sets( $discounts->get_object() );
		// The set that saves the customer most goes first.
		$worth = static fn( $set ) => $set['off'] * array_sum( array_map( static fn( $id ) => $lines[ $id ] ? max( array_column( $lines[ $id ], 'price' ) ) : 0, array_filter( $set['ids'], static fn( $id ) => isset( $lines[ $id ] ) ) ) );
		uasort( $sets, static fn( $a, $b ) => $worth( $b ) <=> $worth( $a ) );
		foreach ( $sets as $set ) {
			$times = min( array_map( static fn( $id ) => array_sum( array_column( $lines[ $id ] ?? array(), 'left' ) ), $set['ids'] ) );
			if ( $times < 1 ) {
				continue;
			}
			foreach ( $set['ids'] as $id ) {
				$need = $times;
				foreach ( $lines[ $id ] as $key => $l ) {
					$n = min( $need, $l['left'] );
					if ( $n > 0 ) {
						self::$share[ $key ]          = ( self::$share[ $key ] ?? 0.0 ) + $n * $l['price'] * min( self::MAX_OFF, (float) $set['off'] ) / 100;
						$lines[ $id ][ $key ]['left'] -= $n;
						$need                         -= $n;
					}
				}
			}
		}
	}

	public static function validate( $valid, $coupon, $discounts = null ) {
		if ( ! $valid || ! self::is( $coupon ) || ! $discounts instanceof \WC_Discounts ) {
			return $valid;
		}
		self::allocate( $discounts );
		if ( ! self::$share ) {
			throw new \Exception( 'این تخفیف برای کالاهایی است که با دکمهٔ «با هم بخرید» کنار هم به سبد رفته باشند.', 100 );
		}
		return $valid;
	}

	/** @param array|\WC_Order_Item|mixed $item */
	private static function key( $item ): string {
		return $item instanceof \WC_Order_Item ? (string) $item->get_id() : ( is_array( $item ) ? (string) ( $item['key'] ?? '' ) : '' );
	}

	public static function amount( $amount, $coupon ) {
		return self::is( $coupon ) ? array_sum( self::$share ) : $amount;
	}

	public static function line( $discount, $price, $item, $single, $coupon ) {
		if ( ! self::is( $coupon ) ) {
			return $discount;
		}
		$qty = $item instanceof \WC_Order_Item ? (float) $item->get_quantity() : (float) ( is_array( $item ) ? $item['quantity'] ?? 1 : 1 );
		$off = self::$share[ self::key( $item ) ] ?? 0.0;
		return min( (float) $price, $single ? $off / max( 1, $qty ) : $off );
	}

	/** «Recalculate» on an order: the sets are read from the order itself. */
	public static function order_context( $coupon, $code, $item, $order ) {
		if ( $order instanceof \WC_Order ) {
			$real = self::is( $coupon ) ? $coupon : new \WC_Coupon( (int) wc_get_coupon_id_by_code( $code ) );
			if ( self::is( $real ) ) {
				self::allocate( new \WC_Discounts( $order ) );
				return $real;
			}
		}
		return $coupon;
	}

	public static function remember( $order ): void {
		if ( ! $order instanceof \WC_Order || ! WC()->cart ) {
			return;
		}
		foreach ( WC()->cart->get_applied_coupons() as $code ) {
			if ( self::is( new \WC_Coupon( $code ) ) ) {
				$order->update_meta_data( self::META, self::sets() );
				return;
			}
		}
	}

	/**
	 * Money the set saves, as the cart will count it.
	 *
	 * @param float         $saving   0.
	 * @param \WC_Product[] $products One piece of each.
	 * @param float         $off      Percent.
	 */
	public static function saving( $saving, $products, $off ): float {
		if ( ! wc_coupons_enabled() || self::stopped() ) {
			return 0.0;
		}
		$sum = 0.0;
		foreach ( (array) $products as $p ) {
			$price = (float) $p->get_price();
			$cut   = $price * min( self::MAX_OFF, (float) $off ) / 100;
			if ( 'block' === Util::get( 'shield' ) ) {
				$floor = Shield::floor( $p );
				$cut   = null === $floor ? $cut : min( $cut, max( 0.0, $price - $floor ) );
			}
			$sum += $price > 0 ? $cut * (float) wc_get_price_to_display( $p ) / $price : 0;
		}
		return $sum;
	}
}
