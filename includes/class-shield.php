<?php
/**
 * Profit shield: knows what each product cost and keeps the sum of all discounts from selling it at a loss.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Shield {
	public const MODES = array(
		'off'   => 'خاموش',
		'warn'  => 'فقط هشدار به من',
		'block' => 'جلوی ضرر را بگیر (تخفیف تا مرز سود کم شود)',
	);
	public const BASIS = array(
		'max'  => 'هرکدام بیشتر بود (امن‌تر در تورم)',
		'last' => 'قیمت خرید ثبت‌شده در محصول',
		'avg'  => 'میانگین بهای انبار',
	);
	/** Unit cost of an order line at the time it was sold. */
	private const ITEM_META = '_smartdeal_cost';

	/** @var array<int,?float> */
	private static array $costs = array();
	/** Discounts object being calculated right now. */
	private static ?\WC_Discounts $now = null;
	/** Codes that were cut in the last calculation. @var array<string,bool> */
	private static array $cut = array();

	public static function init(): void {
		if ( 'block' !== Util::get( 'shield' ) ) {
			return;
		}
		add_filter( 'woocommerce_coupon_is_valid', array( self::class, 'watch' ), 999, 3 );
		add_filter( 'woocommerce_coupon_get_discount_amount', array( self::class, 'cap' ), 90, 5 );
		add_filter( 'woocommerce_cart_totals_coupon_html', array( self::class, 'note' ), 20, 2 );
	}

	public static function on(): bool {
		return 'off' !== Util::get( 'shield' );
	}

	/* ---------- cost ---------- */

	/** Read many costs at once. @param int[] $ids product or variation ids */
	public static function prime( array $ids ): void {
		$ids = array_values( array_filter( Util::ids( $ids ), static fn( $id ) => ! array_key_exists( $id, self::$costs ) ) );
		if ( ! $ids ) {
			return;
		}
		$avg = class_exists( '\\MDA_Price_Service' ) && method_exists( '\\MDA_Price_Service', 'accounting_costs' ) ? \MDA_Price_Service::accounting_costs( $ids ) : array();
		update_meta_cache( 'post', $ids );
		$basis = (string) Util::get( 'shield_basis' );
		foreach ( $ids as $id ) {
			$last = self::typed( $id );
			$mean = ( $avg[ $id ]['qty'] ?? 0 ) > 0 ? (float) $avg[ $id ]['avg'] : 0.0;
			$cost = 'last' === $basis ? ( $last ?: $mean ) : ( 'avg' === $basis ? ( $mean ?: $last ) : max( $last, $mean ) );
			$cost = (float) apply_filters( 'smartdeal_product_cost', $cost, $id );
			self::$costs[ $id ] = $cost > 0 ? $cost : null;
		}
	}

	/** Purchase price written on the product: accounting plugin first, then WooCommerce's own cost field. */
	private static function typed( int $id ): float {
		foreach ( array( '_mda_purchase_price', '_cogs_total_value' ) as $key ) {
			$v = Util::amount( get_post_meta( $id, $key, true ) );
			if ( $v > 0 ) {
				return $v;
			}
		}
		$parent = 'product_variation' === get_post_type( $id ) ? (int) wp_get_post_parent_id( $id ) : 0;
		return $parent ? self::typed( $parent ) : 0.0;
	}

	/** Null = nobody has entered it. */
	public static function cost( int $id ): ?float {
		self::prime( array( $id ) );
		return self::$costs[ $id ] ?? null;
	}

	public static function forget(): void {
		self::$costs = array();
	}

	/** Lowest unit price that still earns the wanted margin, in the terms prices are typed in. */
	public static function floor( \WC_Product $product ): ?float {
		$cost = self::cost( $product->get_id() );
		if ( null === $cost ) {
			return null;
		}
		$floor = $cost * ( 1 + min( 500, (float) Util::get( 'shield_margin' ) ) / 100 );
		// The cost is written without tax; typed prices may contain it.
		return wc_prices_include_tax() && wc_tax_enabled() ? $floor + self::tax_gap( $product, $floor ) : $floor;
	}

	private static function tax_gap( \WC_Product $product, float $floor ): float {
		if ( ! $product->is_taxable() ) {
			return 0.0;
		}
		return array_sum( \WC_Tax::calc_exclusive_tax( $floor, \WC_Tax::get_rates( $product->get_tax_class() ) ) );
	}

	/* ---------- in the cart ---------- */

	/** The last check before a coupon is spread over the lines tells us which calculation is running. */
	public static function watch( $valid, $coupon, $discounts = null ) {
		if ( $discounts instanceof \WC_Discounts ) {
			if ( self::$now !== $discounts ) {
				self::$now = $discounts;
				self::$cut = array();
			}
		}
		return $valid;
	}

	/** Bought credit is money, and a campaign may be allowed to lose on purpose. */
	private static function exempt( \WC_Coupon $coupon ): bool {
		static $seen = array();
		$id = $coupon->get_id();
		if ( ! isset( $seen[ $id ] ) ) {
			$r           = $coupon->get_meta( Coupons::META_RULES, true );
			$seen[ $id ] = is_array( $r ) && ( ! empty( $r['credit'] ) || ! empty( $r['below_cost'] ) );
		}
		return $seen[ $id ];
	}

	/** Discount the line can still take, before this coupon; null = no limit. */
	public static function room( array $item, \WC_Coupon $coupon ): ?float {
		$key = $item['key'] ?? '';
		if ( ! self::$now || '' === $key || ! ( $item['data'] ?? null ) instanceof \WC_Product || self::exempt( $coupon ) ) {
			return null;
		}
		$floor = self::floor( $item['data'] );
		$line  = self::$now->get_items()[ $key ] ?? null;
		if ( null === $floor || ! $line ) {
			return null;
		}
		$taken = 0.0;
		foreach ( self::$now->get_discounts() as $code => $lines ) {
			if ( ! empty( $lines[ $key ] ) && ! self::exempt( wc_is_same_coupon( $code, $coupon->get_code() ) ? $coupon : new \WC_Coupon( $code ) ) ) {
				$taken += (float) $lines[ $key ];
			}
		}
		return max( 0.0, (float) wc_remove_number_precision( $line->price ) - $floor * (float) $line->quantity - $taken );
	}

	public static function cap( $discount, $price, $item, $single, $coupon ) {
		if ( ! is_array( $item ) || ! $coupon instanceof \WC_Coupon || $discount <= 0 ) {
			return $discount;
		}
		$room = self::room( $item, $coupon );
		if ( null === $room ) {
			return $discount;
		}
		$room = $single ? $room / max( 1, (float) $item['quantity'] ) : $room;
		if ( $discount > $room + 0.0001 ) {
			self::$cut[ wc_format_coupon_code( $coupon->get_code() ) ] = true;
			return $room;
		}
		return $discount;
	}

	/** Lines of the running calculation, for a fixed amount that is spread by hand. */
	public static function item( string $key ): ?array {
		$line = self::$now ? ( self::$now->get_items()[ $key ] ?? null ) : null;
		return $line && is_array( $line->object ) ? $line->object : null;
	}

	public static function note( $html, $coupon ) {
		return $coupon instanceof \WC_Coupon && isset( self::$cut[ wc_format_coupon_code( $coupon->get_code() ) ] ) ? $html . '<small class="smartdeal-cut">این کد روی بعضی کالاهای سبد تا سقف مجازشان حساب شده است.</small>' : $html;
	}

	/* ---------- before a campaign starts ---------- */

	/** Most a campaign can take from one unit of this price. */
	private static function worst( array $cfg, float $price ): float {
		$cp   = $cfg['coupon'];
		$min  = (float) $cfg['rules']['min_amount'];
		$part = static fn( float $amount, float $from ): float => min( $price, $amount * $price / max( $price, $from, 1 ) );
		if ( 'none' === $cp['mode'] || $price <= 0 ) {
			return 0.0;
		}
		switch ( $cp['type'] ) {
			case 'percent':
				$off = $price * $cp['amount'] / 100;
				break;
			case 'fixed_product':
				$off = min( $price, (float) $cp['amount'] );
				break;
			case 'fixed':
				return $part( (float) $cp['amount'], $min );
			case 'tiers':
				$off = 0.0;
				foreach ( $cp['tiers']['rows'] as [ $from, $v ] ) {
					$off = max( $off, 'percent' === $cp['tiers']['kind'] ? $price * $v / 100 : $part( (float) $v, 'amount' === $cp['tiers']['by'] ? max( $min, (float) $from ) : max( $min, $price * (float) $from ) ) );
				}
				break;
			default:
				return 0.0; // Credit is money; free shipping has no product price.
		}
		return $cp['max_discount'] > 0 ? min( $off, (float) $cp['max_discount'] ) : $off;
	}

	/** Automatic and combinable campaigns that would meet this one in the same cart. @return array[] */
	private static function company( array $c ): array {
		if ( ! $c['config']['coupon']['stackable'] ) {
			return array();
		}
		return array_values( array_filter( Campaigns::live( 'public' ), static fn( $o ) => $o['id'] !== (int) $c['id'] && $o['config']['coupon']['stackable'] && ! in_array( $o['config']['coupon']['type'], array( 'credit', 'none' ), true ) ) );
	}

	private static function touches( array $c, \WC_Product $p ): bool {
		$coupon = Coupons::probe( $c );
		return ! $coupon->is_type( wc_get_product_coupon_types() ) || $coupon->is_valid_for_product( $p, array( 'quantity' => 1 ) );
	}

	/** Published things with a price: simple products and variations. @return array<int,float> id => price */
	private static function prices(): array {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT l.product_id, l.min_price FROM {$wpdb->prefix}wc_product_meta_lookup l JOIN $wpdb->posts p ON p.ID = l.product_id LEFT JOIN $wpdb->posts m ON m.ID = p.post_parent WHERE l.min_price > 0 AND ((p.post_type = 'product' AND p.post_status = 'publish' AND NOT EXISTS (SELECT 1 FROM $wpdb->posts v WHERE v.post_parent = p.ID AND v.post_type = 'product_variation')) OR (p.post_type = 'product_variation' AND p.post_status = 'publish' AND m.post_status = 'publish')) ORDER BY l.total_sales DESC LIMIT 8000" ); // phpcs:ignore
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r->product_id ] = (float) $r->min_price;
		}
		foreach ( array_chunk( array_keys( $out ), 500 ) as $chunk ) {
			self::prime( $chunk );
		}
		return $out;
	}

	/**
	 * Products this campaign would sell under the floor.
	 *
	 * @return array{n:int,more:bool,known:int,all:int,with:string[],rows:array<int,array{id:int,name:string,price:float,after:float,floor:float}>}
	 */
	public static function scan( array $c, int $show = 5 ): array {
		$cfg   = $c['config'];
		$with  = self::company( $c );
		$all   = self::prices();
		$rate  = 1 + min( 500, (float) Util::get( 'shield_margin' ) ) / 100;
		$out   = array( 'n' => 0, 'more' => false, 'known' => 0, 'all' => count( $all ), 'with' => array_column( $with, 'name' ), 'rows' => array() );
		$tried = 0;
		foreach ( $all as $id => $price ) {
			$cost = self::$costs[ $id ] ?? null;
			if ( null === $cost ) {
				continue;
			}
			++$out['known'];
			$off = self::worst( $cfg, $price );
			$sum = $off + array_sum( array_map( static fn( $o ) => self::worst( $o['config'], $price ), $with ) );
			if ( $off <= 0 || $price - $sum >= $cost * $rate - 0.01 ) {
				continue; // Cheap test first; only suspects are loaded.
			}
			if ( ++$tried > 400 ) {
				$out['more'] = true;
				break;
			}
			$p = wc_get_product( $id );
			if ( ! $p || ! self::touches( $c, $p ) ) {
				continue;
			}
			foreach ( $with as $o ) {
				$off += self::touches( $o, $p ) ? self::worst( $o['config'], $price ) : 0;
			}
			$floor = (float) self::floor( $p );
			if ( $price - $off < $floor - 0.01 ) {
				++$out['n'];
				if ( count( $out['rows'] ) < $show ) {
					$out['rows'][] = array( 'id' => $id, 'name' => html_entity_decode( wp_strip_all_tags( $p->get_name() ), ENT_QUOTES, 'UTF-8' ), 'price' => $price, 'after' => max( 0.0, $price - $off ), 'floor' => $floor );
				}
			}
		}
		return $out;
	}

	/** The scan in one sentence; '' when there is nothing to say. */
	public static function words( array $c ): string {
		if ( ! self::on() || in_array( $c['config']['coupon']['type'], array( 'credit', 'none' ), true ) || 'none' === $c['config']['coupon']['mode'] ) {
			return '';
		}
		$s = self::scan( $c, 3 );
		if ( ! $s['known'] ) {
			return $s['all'] ? 'سپر سود: قیمت خرید هیچ کالایی ثبت نشده است.' : '';
		}
		if ( ! $s['n'] ) {
			return '';
		}
		$goods = implode( '، ', array_map( static fn( $r ) => $r['name'] . ' (' . Util::price( $r['after'] ) . '، مرز ' . Util::price( $r['floor'] ) . ')', $s['rows'] ) );
		return 'با این تخفیف ' . ( $s['with'] ? 'و جمع شدنش با «' . implode( '»، «', $s['with'] ) . '» ' : '' ) . ( $s['more'] ? 'بیش از ' : '' ) . Util::num( $s['n'] ) . ' کالا زیر ' . ( Util::get( 'shield_margin' ) > 0 ? 'مرز سود' : 'قیمت خرید' ) . ' می‌رود: ' . $goods . ( $s['n'] > count( $s['rows'] ) ? ' و …' : '.' ) . ' ' . ( ! empty( $c['config']['coupon']['below_cost'] ) ? 'این کمپین اجازهٔ فروش با ضرر دارد.' : ( 'block' === Util::get( 'shield' ) ? 'سپر سود تخفیف این کالاها را در سبد کم می‌کند.' : 'سپر سود فقط هشدار می‌دهد.' ) );
	}

	/** Goods whose price is already under the floor, without any code. */
	public static function losing( int $limit = 30 ): array {
		$out = array( 'rows' => array(), 'n' => 0, 'known' => 0, 'all' => 0 );
		foreach ( self::prices() as $id => $price ) {
			++$out['all'];
			$cost = self::$costs[ $id ] ?? null;
			if ( null === $cost ) {
				continue;
			}
			++$out['known'];
			if ( $price < $cost * ( 1 + min( 500, (float) Util::get( 'shield_margin' ) ) / 100 ) - 0.01 ) {
				++$out['n'];
				if ( count( $out['rows'] ) < $limit ) {
					$out['rows'][] = array( 'id' => $id, 'price' => $price, 'cost' => $cost );
				}
			}
		}
		return $out;
	}

	/* ---------- profit of an order ---------- */

	/** Goods sold minus what they cost; null when the cost of any line is unknown. */
	public static function profit( \WC_Order $order, bool $live = false ): ?float {
		$sum = 0.0;
		$n   = 0;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$cost = (float) $item->get_meta( self::ITEM_META );
			if ( $cost <= 0 ) {
				$cost = (float) self::cost( (int) ( $item->get_variation_id() ?: $item->get_product_id() ) );
				if ( $cost <= 0 ) {
					return null;
				}
				if ( $live ) { // Prices change; keep the cost of the day it was sold.
					$item->update_meta_data( self::ITEM_META, (string) $cost );
					$item->save_meta_data();
				}
			}
			$qty  = $item->get_quantity() + $order->get_qty_refunded_for_item( $item->get_id() );
			$sum += (float) $item->get_total() - (float) $order->get_total_refunded_for_item( $item->get_id() ) - $cost * $qty;
			++$n;
		}
		return $n ? $sum : null;
	}
}
