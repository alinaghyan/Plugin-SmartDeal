<?php
/**
 * Discount engine on top of native WooCommerce coupons: creation, extra rules, tiers and caps,
 * automatic cart discounts, coupon links and usage accounting.
 *
 * Rules are copied into the coupon when it is made, so editing a campaign never changes a code
 * that has already been promised to a customer.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Coupons {
	public const TYPE          = 'smartdeal_fixed';
	public const META_CAMPAIGN = '_smartdeal_campaign';
	public const META_ISSUE    = '_smartdeal_issue';
	public const META_RULES    = '_smartdeal_rules';
	private const COOKIE       = 'smartdeal_code';
	/** Unambiguous characters: no 0/O, 1/I/L. */
	private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

	private static bool $busy = false;
	/** Lines of the cart/order being discounted, per coupon id. @var array<int,array> */
	private static array $ctx = array();

	public static function init(): void {
		add_filter( 'woocommerce_coupon_discount_types', static fn( $t ) => (array) $t + array( self::TYPE => 'مبلغ ثابت روی محصولات مشمول (SmartDeal)' ) );
		add_filter( 'woocommerce_product_coupon_types', static fn( $t ) => array_merge( (array) $t, array( self::TYPE ) ) );
		add_filter( 'woocommerce_coupon_is_valid', array( self::class, 'validate' ), 20, 3 );
		add_filter( 'woocommerce_coupon_is_valid_for_product', array( self::class, 'valid_for_product' ), 20, 4 );
		add_filter( 'woocommerce_coupon_get_amount', array( self::class, 'amount' ), 20, 2 );
		add_filter( 'woocommerce_coupon_get_discount_amount', array( self::class, 'item_discount' ), 20, 5 );
		add_filter( 'woocommerce_coupon_custom_discounts_array', array( self::class, 'exact_total' ), 20, 2 );
		add_filter( 'woocommerce_order_recalculate_coupons_coupon_object', array( self::class, 'order_context' ), 20, 4 );
		add_filter( 'woocommerce_apply_with_individual_use_coupon', array( self::class, 'manual_beats_auto' ), 20, 3 );

		add_action( 'woocommerce_after_calculate_totals', array( self::class, 'reconcile' ), 50 );
		add_action( 'woocommerce_removed_coupon', array( self::class, 'on_removed' ) );
		add_action( 'woocommerce_cart_emptied', array( self::class, 'on_emptied' ) );
		add_filter( 'woocommerce_cart_totals_coupon_label', array( self::class, 'label' ), 20, 2 );

		add_action( 'woocommerce_after_checkout_validation', array( self::class, 'checkout_validation' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'block_checkout_validation' ), 20, 2 );

		add_action( 'template_redirect', array( self::class, 'link' ), 1 );
		add_action( 'woocommerce_before_cart_table', array( self::class, 'progress' ) );
		add_action( 'woocommerce_before_checkout_form', array( self::class, 'progress' ), 12 );
		add_shortcode( 'smartdeal_progress', array( self::class, 'progress_html' ) );
	}

	/* ---------- creation ---------- */

	/** «SD-######»: # letter or digit, * digit. Short patterns are extended so codes cannot be guessed. */
	public static function make_code( string $pattern ): string {
		$random = substr_count( $pattern, '#' ) + 0.65 * substr_count( $pattern, '*' );
		if ( $random < 5 ) {
			$pattern .= str_repeat( '#', (int) ceil( 6 - $random ) );
		}
		for ( $try = 0; $try < 20; $try++ ) {
			$code = '';
			foreach ( str_split( $pattern ) as $ch ) {
				$code .= '#' === $ch ? self::ALPHABET[ random_int( 0, strlen( self::ALPHABET ) - 1 ) ] : ( '*' === $ch ? (string) random_int( 0, 9 ) : $ch );
			}
			if ( ! wc_get_coupon_id_by_code( $code ) ) {
				return $code;
			}
		}
		return $code . self::ALPHABET[ random_int( 0, 30 ) ] . time();
	}

	private static function scoped( array $r ): bool {
		foreach ( array( 'products', 'ex_products', 'cats', 'ex_cats', 'tags', 'ex_tags', 'brands', 'ex_brands', 'attrs', 'ex_attrs', 'ex_sale', 'item_min', 'item_max', 'only_variable', 'ex_variable' ) as $k ) {
			if ( ! empty( $r[ $k ] ) ) {
				return true;
			}
		}
		return false;
	}

	private static function fill( \WC_Coupon $coupon, array $c, array $owner = array(), float $credit = 0.0 ): void {
		$cp     = $c['config']['coupon'];
		$r      = $c['config']['rules'];
		$scoped = self::scoped( $r );
		$amount = $cp['amount'];
		switch ( $cp['type'] ) {
			case 'percent':
				$type = 'bundle' === ( $c['kind'] ?? '' ) ? self::TYPE : 'percent'; // Sets are counted piece by piece.
				break;
			case 'fixed_product':
				$type = 'fixed_product';
				break;
			case 'fixed':
				$type = $scoped ? self::TYPE : 'fixed_cart';
				break;
			case 'credit':
				$type   = self::TYPE;
				$amount = $credit;
				break;
			case 'tiers':
				$type   = 'percent' === $cp['tiers']['kind'] ? 'percent' : self::TYPE;
				$amount = $cp['tiers']['rows'][0][1] ?? 0;
				break;
			default:
				$type   = 'fixed_cart';
				$amount = 0;
		}
		$words = array_filter( array( $c['config']['card']['occasion'], $c['config']['card']['message'] ) );
		$coupon->set_description( 'SmartDeal: ' . $c['name'] . ( $words ? ' (' . implode( '، ', $words ) . ')' : '' ) );
		$coupon->set_discount_type( $type );
		$coupon->set_amount( (string) $amount );
		$coupon->set_free_shipping( (bool) $cp['free_ship'] );
		$coupon->set_individual_use( ! $cp['stackable'] );
		$coupon->set_minimum_amount( $r['min_amount'] ? (string) $r['min_amount'] : '' );
		$coupon->set_maximum_amount( $r['max_amount'] ? (string) $r['max_amount'] : '' );
		$coupon->set_product_ids( $r['products'] );
		$coupon->set_excluded_product_ids( $r['ex_products'] );
		$coupon->set_product_categories( $r['cats'] );
		$coupon->set_excluded_product_categories( $r['ex_cats'] );
		$coupon->set_exclude_sale_items( (bool) $r['ex_sale'] );
		$coupon->update_meta_data( self::META_CAMPAIGN, $c['id'] );
		$coupon->update_meta_data(
			self::META_RULES,
			$r + array(
				'scoped'       => $scoped,
				'tiers'        => 'tiers' === $cp['type'] ? $cp['tiers'] : array(),
				'max_discount' => in_array( $cp['type'], array( 'none', 'credit' ), true ) ? 0 : $cp['max_discount'],
				'credit'       => $credit,
				'per_user'     => $cp['per_user'],
				'below_cost'   => $cp['below_cost'],
				'start'        => $c['config']['schedule']['start'],
				'owner'        => $owner,
			)
		);
	}

	/** The campaign's coupon, never saved: for asking which products it covers. */
	public static function probe( array $c ): \WC_Coupon {
		static $made = array();
		$key = md5( (string) wp_json_encode( array( $c['id'], $c['config']['coupon'], $c['config']['rules'] ) ) );
		if ( ! isset( $made[ $key ] ) ) {
			$made[ $key ] = new \WC_Coupon();
			self::fill( $made[ $key ], array( 'id' => (int) $c['id'] ) + $c );
		}
		return $made[ $key ];
	}

	/** One-time code for one person ($person may be empty for bulk codes). */
	public static function create_unique( array $c, array $person, int $issue_id, int $expires, float $credit = 0.0 ): \WC_Coupon {
		$owner = array();
		if ( $c['config']['coupon']['owner_only'] && 'v' !== substr( Customers::key( $person ), 0, 1 ) ) {
			$owner = array_filter( array( 'user_id' => (int) ( $person['user_id'] ?? 0 ), 'mobile' => $person['mobile'] ?? '', 'email' => $person['email'] ?? '' ) );
		}
		$coupon = new \WC_Coupon();
		$coupon->set_code( self::make_code( $c['config']['coupon']['pattern'] ) );
		self::fill( $coupon, $c, $owner, $credit );
		$coupon->set_usage_limit( $credit && $c['config']['coupon']['keep'] ? 0 : 1 ); // A kept balance is limited by the money itself.
		$coupon->set_date_expires( $expires ?: null );
		$coupon->update_meta_data( self::META_ISSUE, $issue_id );
		$coupon->save();
		return $coupon;
	}

	/** Create or refresh the one coupon behind a shared-code campaign. Returns its id. */
	public static function sync_shared( ?array $c ): int {
		global $wpdb;
		if ( ! $c || 'shared' !== $c['config']['coupon']['mode'] ) {
			return 0;
		}
		$cp     = $c['config']['coupon'];
		$code   = $cp['code'];
		if ( '' === $code ) {
			// Block cart, invoices and emails print the code itself, so make it readable.
			$code  = Campaigns::clean_code( (string) preg_replace( '/[\s_-]+/u', '-', $c['name'] ) ) ?: 'تخفیف-' . $c['id'];
			$other = (int) wc_get_coupon_id_by_code( $code );
			$code .= $other && $other !== $c['coupon_id'] ? '-' . $c['id'] : '';
		}
		$coupon = $c['coupon_id'] && 'publish' === get_post_status( $c['coupon_id'] ) ? new \WC_Coupon( $c['coupon_id'] ) : new \WC_Coupon();
		$coupon->set_code( $code );
		self::fill( $coupon, $c );
		$coupon->set_usage_limit( $cp['usage_limit'] );
		$coupon->set_usage_limit_per_user( $cp['auto'] ? 0 : $cp['per_user'] );
		$end = $c['config']['schedule']['end'];
		if ( ! $end && 'once' === $c['kind'] && $cp['valid_days'] ) {
			$from = Util::ts( $c['next_run'] ) ?: time();
			$end  = Util::day( $from, $cp['valid_days'] + 1 ) - 60;
		}
		$coupon->set_date_expires( $end ?: null );
		$coupon->save();
		if ( $coupon->get_id() !== $c['coupon_id'] ) {
			$wpdb->update( DB::t( 'campaigns' ), array( 'coupon_id' => $coupon->get_id() ), array( 'id' => $c['id'] ) );
			Campaigns::flush( $c['id'] );
		}
		return $coupon->get_id();
	}

	/* ---------- validation ---------- */

	private static function rules( $coupon ): array {
		$r = $coupon instanceof \WC_Coupon ? $coupon->get_meta( self::META_RULES, true ) : array();
		return is_array( $r ) ? $r : array();
	}

	/** Work out the cart as if only automatic discounts existed, then put everything back. */
	public static function without_codes( callable $work ) {
		$cart = WC()->cart;
		$was  = $cart->get_applied_coupons();
		$busy = self::$busy;
		self::$busy = true;
		$cart->set_applied_coupons( array_values( array_filter( $was, static fn( $code ) => (bool) self::auto_id( $code ) ) ) );
		$cart->calculate_totals();
		$out = $work( $cart );
		$cart->set_applied_coupons( $was );
		$cart->calculate_totals();
		self::$busy = $busy;
		return $out;
	}

	/** Remember which lines this coupon touches; amounts are worked out from them. */
	private static function set_context( \WC_Coupon $coupon, array $items, int $order_id = 0 ): array {
		$product_type = $coupon->is_type( wc_get_product_coupon_types() );
		$ctx          = array( 'total' => 0.0, 'qty' => 0, 'lines' => array() );
		$issue        = Credit::issue_of( $coupon );
		if ( $issue ) {
			$ctx['balance'] = Credit::balance( $issue, $order_id ?: Credit::waiting_order() );
		}
		foreach ( $items as $item ) {
			if ( ! $item->product || ( $product_type && ! $coupon->is_valid_for_product( $item->product, $item->object ) ) ) {
				continue;
			}
			$price         = (float) wc_remove_number_precision( $item->price );
			$ctx['total'] += $price;
			$ctx['qty']   += (int) $item->quantity;
			$ctx['lines'][ $item->key ] = $price;
		}
		self::$ctx[ $coupon->get_id() ] = $ctx;
		return $ctx;
	}

	/** Extra checks after WooCommerce's own ones. Throwing shows the message to the customer. */
	public static function validate( $valid, $coupon, $discounts = null ) {
		$r = self::rules( $coupon );
		if ( ! $valid || ! $r ) {
			return $valid;
		}
		$fail = static function ( string $message ): void {
			throw new \Exception( esc_html( $message ), 100 );
		};
		$c = Campaigns::get( (int) $coupon->get_meta( self::META_CAMPAIGN, true ) );
		$shared = ! $coupon->get_meta( self::META_ISSUE, true );
		if ( $c && ( in_array( $c['status'], array( 'cancelled', 'paused' ), true ) || ( $shared && 'active' !== $c['status'] && ! ( 'once' === $c['kind'] && 'finished' === $c['status'] ) ) ) ) {
			$fail( 'این تخفیف در حال حاضر فعال نیست.' );
		}
		if ( ! empty( $r['start'] ) && $r['start'] > time() ) {
			$fail( 'این تخفیف از ' . Util::date( (int) $r['start'], true ) . ' شروع می‌شود.' );
		}
		if ( $c && ! $shared && $c['config']['coupon']['usage_limit'] && self::used_count( $c['id'] ) >= $c['config']['coupon']['usage_limit'] ) {
			$fail( 'ظرفیت استفاده از این تخفیف تکمیل شده است.' );
		}
		if ( ! empty( $r['weekdays'] ) && ! in_array( (int) Util::raw_date( 'w', time() ), $r['weekdays'], true ) ) {
			$fail( 'این تخفیف امروز فعال نیست؛ روزهای فعال: ' . implode( '، ', array_map( static fn( $d ) => Jalali::WEEKDAYS[ $d ], $r['weekdays'] ) ) . '.' );
		}
		if ( $r['hour_from'] || $r['hour_to'] ) {
			$now  = Util::raw_date( 'H:i', time() );
			$from = $r['hour_from'] ?: '00:00';
			$to   = $r['hour_to'] ?: '24:00';
			$in   = $from <= $to ? ( $now >= $from && $now < $to ) : ( $now >= $from || $now < $to );
			if ( ! $in ) {
				$fail( 'این تخفیف فقط از ساعت ' . Util::fa( $from ) . ' تا ' . Util::fa( $to ) . ' فعال است.' );
			}
		}
		$object = is_object( $discounts ) && method_exists( $discounts, 'get_object' ) ? $discounts->get_object() : null;
		$who    = self::buyer( $object );
		if ( $r['logged_in'] && ! $who['user_id'] ) {
			$fail( 'برای استفاده از این تخفیف وارد حساب کاربری شوید.' );
		}
		$fault = self::person_fault( $r, $who, $coupon, false );
		if ( $fault ) {
			$fail( $fault );
		}
		if ( ! is_object( $discounts ) || ! method_exists( $discounts, 'get_items_to_validate' ) ) {
			return $valid;
		}
		$ctx = self::set_context( $coupon, $discounts->get_items_to_validate(), $object instanceof \WC_Order ? $object->get_id() : 0 );
		if ( isset( $ctx['balance'] ) && $ctx['balance'] <= 0 ) {
			$fail( 'اعتبار این کد به‌طور کامل استفاده شده است.' );
		}
		if ( ! $ctx['lines'] ) {
			$fail( 'این تخفیف شامل محصولات سبد شما نمی‌شود.' );
		}
		if ( $r['min_qty'] && $ctx['qty'] < $r['min_qty'] ) {
			$fail( 'حداقل تعداد برای این تخفیف ' . Util::num( $r['min_qty'] ) . ' عدد از محصولات مشمول است.' );
		}
		if ( $r['max_qty'] && $ctx['qty'] > $r['max_qty'] ) {
			$fail( 'این تخفیف برای حداکثر ' . Util::num( $r['max_qty'] ) . ' عدد از محصولات مشمول است.' );
		}
		if ( $r['tiers'] && null === self::tier( $r['tiers'], $ctx ) ) {
			$first = $r['tiers']['rows'][0][0] ?? 0;
			$fail( 'qty' === $r['tiers']['by'] ? 'این تخفیف از ' . Util::num( $first ) . ' عدد به بالا فعال می‌شود.' : 'این تخفیف از خرید ' . Util::price( $first ) . ' به بالا فعال می‌شود.' );
		}
		return $valid;
	}

	/** Who is buying: the order's customer, or the current visitor. */
	private static function buyer( $object ): array {
		if ( $object instanceof \WC_Order ) {
			return array( 'user_id' => (int) $object->get_customer_id(), 'mobile' => Util::mobile( $object->get_billing_phone() ), 'email' => Util::email( $object->get_billing_email() ), 'order_id' => $object->get_id() );
		}
		$uid = get_current_user_id();
		$p   = $uid ? Customers::person( $uid ) : array();
		return array( 'user_id' => $uid, 'mobile' => $p['mobile'] ?? '', 'email' => $p['email'] ?? '' );
	}

	/**
	 * Personal conditions: code owner, first purchase, uses per person (also across accounts sharing a mobile).
	 *
	 * @param bool $final At checkout the billing details are known, so guests are checked too.
	 */
	private static function person_fault( array $r, array $who, \WC_Coupon $coupon, bool $final ): string {
		global $wpdb;
		$known = $who['user_id'] || $who['mobile'] || $who['email'];
		$owner = $r['owner'] ?? array();
		if ( $owner && ( $known || $final ) ) {
			$mine = false;
			foreach ( array( 'user_id', 'mobile', 'email' ) as $k ) {
				$mine = $mine || ( ! empty( $owner[ $k ] ) && (string) $owner[ $k ] === (string) $who[ $k ] );
			}
			if ( ! $mine ) {
				return $final ? 'این کد اختصاصی است؛ آن را با همان شماره موبایلی استفاده کنید که کد برایش ارسال شده.' : 'این کد تخفیف برای حساب دیگری صادر شده است.';
			}
		}
		if ( ! empty( $r['lists'] ) ) { // Only a number proven by SMS login counts; anybody can type one in the address.
			$mobile = $who['user_id'] ? Customers::verified_mobile( (int) $who['user_id'] ) : '';
			if ( '' === $mobile || ! Lists::contains( $r['lists'], array( 'mobile' => $mobile ) ) ) {
				return 'این تخفیف ویژهٔ گروه مشخصی از مشتریان است.';
			}
		}
		if ( ! $known ) {
			return '';
		}
		if ( empty( $r['credit'] ) && Abuse::blocked( $who ) ) { // Bought credit is their own money.
			return 'این تخفیف برای حساب شما فعال نیست. برای پیگیری با فروشگاه تماس بگیرید.';
		}
		if ( ! empty( $r['first_order'] ) && Customers::paid_orders( $who['user_id'], $who['mobile'], $who['email'] ) > 0 ) {
			return 'این تخفیف فقط برای اولین خرید است.';
		}
		if ( ! empty( $r['per_user'] ) && ! $coupon->get_meta( self::META_ISSUE, true ) && $who['mobile'] ) {
			$n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DB::t( 'usages' ) . ' WHERE coupon_id = %d AND mobile = %s AND order_id <> %d', $coupon->get_id(), $who['mobile'], $who['order_id'] ?? 0 ) ); // phpcs:ignore
			if ( $n >= $r['per_user'] ) {
				return 'شما قبلاً از این تخفیف استفاده کرده‌اید.';
			}
		}
		return '';
	}

	public static function valid_for_product( $valid, $product, $coupon, $values = array() ) {
		$r = $valid ? self::rules( $coupon ) : array();
		if ( ! $r || ! $product instanceof \WC_Product ) {
			return $valid;
		}
		$is_variation = $product->is_type( 'variation' );
		$parent       = $is_variation ? $product->get_parent_id() : $product->get_id();
		if ( ( $r['only_variable'] && ! $is_variation ) || ( $r['ex_variable'] && $is_variation ) ) {
			return false;
		}
		if ( $r['item_min'] || $r['item_max'] ) {
			$price = (float) $product->get_price();
			if ( $price < $r['item_min'] || ( $r['item_max'] && $price > $r['item_max'] ) ) {
				return false;
			}
		}
		foreach ( array( 'tags' => array( 'product_tag' ), 'brands' => self::brand_taxonomies() ) as $key => $taxes ) {
			if ( $r[ $key ] && ! self::has_terms( $parent, $taxes, $r[ $key ] ) ) {
				return false;
			}
			if ( $r[ 'ex_' . $key ] && self::has_terms( $parent, $taxes, $r[ 'ex_' . $key ] ) ) {
				return false;
			}
		}
		if ( $r['attrs'] && ! self::has_attribute( $product, $parent, $r['attrs'] ) ) {
			return false;
		}
		if ( $r['ex_attrs'] && self::has_attribute( $product, $parent, $r['ex_attrs'] ) ) {
			return false;
		}
		return $valid;
	}

	/** @return string[] */
	public static function brand_taxonomies(): array {
		return array_values( array_filter( array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'brand' ), 'taxonomy_exists' ) );
	}

	private static function has_terms( int $product_id, array $taxonomies, array $terms ): bool {
		foreach ( $taxonomies as $tax ) {
			$mine = wc_get_product_term_ids( $product_id, $tax );
			foreach ( $mine as $id ) {
				if ( in_array( (int) $id, $terms, true ) || array_intersect( get_ancestors( (int) $id, $tax, 'taxonomy' ), $terms ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** A variation is matched by its own value («رنگ: قرمز»); «any» falls back to the parent's values. */
	private static function has_attribute( \WC_Product $product, int $parent, array $terms ): bool {
		foreach ( $terms as $id ) {
			$term = get_term( $id );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			if ( $product->is_type( 'variation' ) ) {
				$own = (string) ( $product->get_attributes()[ $term->taxonomy ] ?? '' );
				if ( '' !== $own ) {
					if ( $own === $term->slug || rawurldecode( $own ) === rawurldecode( $term->slug ) ) {
						return true;
					}
					continue;
				}
			}
			if ( has_term( $id, $term->taxonomy, $parent ) ) {
				return true;
			}
		}
		return false;
	}

	/* ---------- amounts ---------- */

	/** Value of the highest tier reached, or null. */
	private static function tier( array $tiers, array $ctx ): ?float {
		$basis = 'qty' === $tiers['by'] ? $ctx['qty'] : $ctx['total'];
		$value = null;
		foreach ( $tiers['rows'] as [ $from, $v ] ) {
			if ( $basis + 0.0001 >= $from ) {
				$value = (float) $v;
			}
		}
		return $value;
	}

	/** Live amount of a coupon: tier, cap, and zero while the wrong payment/shipping method is chosen. */
	public static function amount( $amount, $coupon ) {
		$r = self::rules( $coupon );
		if ( ! $r || ( ! $r['tiers'] && ! $r['max_discount'] && ! $r['payments'] && ! $r['shippings'] && empty( $r['credit'] ) ) ) {
			return $amount;
		}
		$ctx = self::$ctx[ $coupon->get_id() ] ?? null;
		if ( ! $ctx ) {
			return $amount;
		}
		if ( self::method_fault( $r, true ) ) {
			return 0;
		}
		$amount = $ctx['balance'] ?? (float) $amount;
		if ( $r['tiers'] ) {
			$amount = self::tier( $r['tiers'], $ctx ) ?? 0.0;
		}
		$cap = (float) $r['max_discount'];
		if ( $cap > 0 && $ctx['total'] > 0 ) {
			if ( $coupon->is_type( 'percent' ) ) {
				$amount = min( $amount, $cap / $ctx['total'] * 100 );
			} elseif ( $coupon->is_type( 'fixed_product' ) ) {
				$amount = min( $amount, $cap / max( 1, $ctx['qty'] ) );
			} else {
				$amount = min( $amount, $cap );
			}
		}
		return $amount;
	}

	/** Share of the fixed amount that falls on one item. */
	public static function item_discount( $discount, $price, $item, $single, $coupon ) {
		if ( ! $coupon instanceof \WC_Coupon || ! $coupon->is_type( self::TYPE ) ) {
			return $discount;
		}
		$ctx = self::$ctx[ $coupon->get_id() ] ?? array( 'total' => 0 );
		return $ctx['total'] > 0 ? min( (float) $price, (float) $coupon->get_amount() * (float) $price / $ctx['total'] ) : 0;
	}

	/** Remove rounding leftovers so «۵۰٬۰۰۰ تومان» is exactly that. Values are in cents. */
	public static function exact_total( $discounts, $coupon ) {
		if ( ! $coupon instanceof \WC_Coupon || ! $coupon->is_type( self::TYPE ) || Bundles::is( $coupon ) || 'yes' === get_option( 'woocommerce_calc_discounts_sequentially', 'no' ) ) {
			return $discounts;
		}
		$ctx  = self::$ctx[ $coupon->get_id() ] ?? array( 'total' => 0, 'lines' => array() );
		$diff = (int) round( wc_add_number_precision( min( (float) $coupon->get_amount(), $ctx['total'] ) ) - array_sum( $discounts ) );
		foreach ( $discounts as $key => $value ) {
			if ( 0 === $diff ) {
				break;
			}
			$room               = (int) round( wc_add_number_precision( $ctx['lines'][ $key ] ?? 0 ) - $value );
			$item               = $diff > 0 ? Shield::item( (string) $key ) : null;
			$left               = $item ? Shield::room( $item, $coupon ) : null; // What was already given here is counted in it.
			$room               = null === $left ? $room : min( $room, (int) floor( wc_add_number_precision( $left ) ) );
			$add                = $diff > 0 ? min( $diff, $room ) : max( $diff, -(int) $value );
			$discounts[ $key ] += $add;
			$diff              -= $add;
		}
		return $discounts;
	}

	/** «Recalculate» on an order skips validation, so give the amount filter its lines here. */
	public static function order_context( $coupon, $code, $item, $order ) {
		if ( $coupon instanceof \WC_Coupon && $order instanceof \WC_Order ) {
			$id = (int) wc_get_coupon_id_by_code( $code );
			if ( $id && ! self::rules( $coupon ) ) {
				$full = new \WC_Coupon( $id );
				$coupon = self::rules( $full ) ? $full : $coupon;
			}
			if ( self::rules( $coupon ) ) {
				self::set_context( $coupon, ( new \WC_Discounts( $order ) )->get_items(), $order->get_id() );
			}
		}
		return $coupon;
	}

	/* ---------- payment / shipping conditions ---------- */

	/** @param bool $soft Only complain when a method is actually chosen on the checkout page. */
	private static function method_fault( array $r, bool $soft, string $payment = '', array $shipping = array() ): string {
		if ( ! $r['payments'] && ! $r['shippings'] ) {
			return '';
		}
		if ( $soft ) {
			if ( ! is_checkout() || ! WC()->session ) {
				return '';
			}
			$payment  = (string) WC()->session->get( 'chosen_payment_method' );
			$shipping = (array) WC()->session->get( 'chosen_shipping_methods' );
		}
		if ( $r['payments'] && ! in_array( $payment, $r['payments'], true ) && ( '' !== $payment || ! $soft ) ) {
			$names = array();
			foreach ( WC()->payment_gateways()->payment_gateways() as $g ) {
				if ( in_array( $g->id, $r['payments'], true ) ) {
					$names[] = wp_strip_all_tags( $g->get_title() );
				}
			}
			return 'این تخفیف فقط با این روش پرداخت فعال است: ' . implode( '، ', $names );
		}
		$shipping = array_filter( $shipping );
		if ( $r['shippings'] && ( $shipping || ! $soft ) ) {
			foreach ( $shipping as $rate ) {
				if ( in_array( strtok( (string) $rate, ':' ), $r['shippings'], true ) ) {
					return '';
				}
			}
			return 'این تخفیف برای روش ارسال انتخاب‌شده فعال نیست.';
		}
		return '';
	}

	/** Does the current cart hold a coupon limited to payment methods? (checkout script refreshes totals then) */
	public static function needs_payment_refresh(): bool {
		foreach ( WC()->cart ? WC()->cart->get_applied_coupons() : array() as $code ) {
			if ( ! empty( self::rules( new \WC_Coupon( $code ) )['payments'] ) ) {
				return true;
			}
		}
		return false;
	}

	private static function final_faults( array $who, string $payment, array $shipping ): array {
		$out = array();
		foreach ( WC()->cart ? WC()->cart->get_applied_coupons() : array() as $code ) {
			$coupon = new \WC_Coupon( $code );
			$r      = self::rules( $coupon );
			if ( ! $r ) {
				continue;
			}
			$fault = self::person_fault( $r, $who, $coupon, true ) ?: self::method_fault( $r, false, $payment, $shipping );
			if ( $fault ) {
				$out[] = 'کد «' . self::label_text( $coupon ) . '»: ' . $fault;
			}
		}
		return $out;
	}

	/** Classic checkout. @param \WP_Error $errors */
	public static function checkout_validation( $data, $errors ): void {
		$who = array( 'user_id' => get_current_user_id(), 'mobile' => Util::mobile( $data['billing_phone'] ?? '' ), 'email' => Util::email( $data['billing_email'] ?? '' ) );
		foreach ( self::final_faults( $who, (string) ( $data['payment_method'] ?? '' ), (array) ( $data['shipping_method'] ?? array() ) ) as $i => $message ) {
			$errors->add( 'smartdeal_' . $i, esc_html( $message ) );
		}
	}

	/** Block checkout. */
	public static function block_checkout_validation( $order, $request ): void {
		if ( ! $order instanceof \WC_Order || ( $request instanceof \WP_REST_Request && 'POST' !== $request->get_method() ) ) {
			return;
		}
		$payment = $request instanceof \WP_REST_Request ? (string) $request['payment_method'] : $order->get_payment_method();
		$faults  = self::final_faults( self::buyer( $order ), $payment, WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods' ) : array() );
		if ( $faults ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'smartdeal_coupon', esc_html( $faults[0] ), 400 );
		}
	}

	/* ---------- automatic discounts ---------- */

	private static function auto_id( string $code ): int {
		foreach ( array_merge( Campaigns::live( 'public' ), Campaigns::live( 'bundle' ) ) as $c ) {
			if ( $c['config']['coupon']['auto'] && $c['coupon_id'] && wc_is_same_coupon( $code, get_the_title( $c['coupon_id'] ) ) ) {
				return $c['id'];
			}
		}
		return 0;
	}

	/** Typing a code always works, even while a non-combinable automatic discount is on the cart. */
	public static function manual_beats_auto( $allow, $new, $applied ) {
		return $allow || ( $applied instanceof \WC_Coupon && self::auto_id( $applied->get_code() ) );
	}

	/**
	 * After every totals run: drop automatic discounts that no longer fit, add the best ones that do,
	 * and apply a code waiting from a coupon link.
	 */
	public static function reconcile( $cart ): void {
		if ( self::$busy || ! $cart instanceof \WC_Cart || ! WC()->session || ! wc_coupons_enabled() || ( is_admin() && ! wp_doing_ajax() ) || WC()->cart !== $cart ) {
			return;
		}
		if ( $cart->is_empty() ) {
			return;
		}
		self::$busy = true;
		$before     = $cart->get_applied_coupons();
		$manual     = array_values( array_filter( $before, static fn( $code ) => ! self::auto_id( $code ) ) );
		$solo       = static fn( array $codes ): bool => (bool) array_filter( $codes, static fn( $code ) => ( new \WC_Coupon( $code ) )->get_individual_use() );

		$pending = self::pending();
		if ( '' !== $pending && ! in_array( wc_format_coupon_code( $pending ), $manual, true ) ) {
			$coupon = new \WC_Coupon( $pending );
			if ( ! $coupon->get_id() ) {
				self::set_pending( '' );
			} elseif ( ! $solo( $manual ) && ( ! $manual || ! $coupon->get_individual_use() ) && true === ( new \WC_Discounts( $cart ) )->is_coupon_valid( $coupon ) ) {
				$manual[] = wc_format_coupon_code( $pending );
				self::set_pending( '' );
				if ( ! wc_has_notice( 'کد تخفیف شما روی سبد اعمال شد.' ) ) {
					wc_add_notice( 'کد تخفیف شما روی سبد اعمال شد.' );
				}
			}
		} elseif ( '' !== $pending ) {
			self::set_pending( '' );
		}

		$manual   = self::add_owned( $cart, $manual, $solo );
		$auto     = array();
		$declined = (array) WC()->session->get( 'smartdeal_declined', array() );
		if ( ! $solo( $manual ) ) {
			$best = array( 0.0, '' );
			$sum  = 0.0;
			foreach ( array_merge( Campaigns::live( 'public' ), Campaigns::live( 'bundle' ) ) as $c ) {
				if ( ! $c['config']['coupon']['auto'] || ! $c['coupon_id'] || in_array( $c['id'], $declined, true ) ) {
					continue;
				}
				$coupon    = new \WC_Coupon( $c['coupon_id'] );
				$discounts = new \WC_Discounts( $cart );
				if ( ! $coupon->get_id() || true !== $discounts->apply_coupon( $coupon ) ) {
					continue;
				}
				$worth = (float) array_sum( $discounts->get_discounts_by_coupon() ) + ( $coupon->get_free_shipping() ? 0.01 : 0 );
				if ( $worth <= 0 ) {
					continue;
				}
				if ( ! $coupon->get_individual_use() ) {
					$auto[] = $coupon->get_code();
					$sum   += $worth;
				} elseif ( ! $manual && $worth > $best[0] ) {
					$best = array( $worth, $coupon->get_code() );
				}
			}
			if ( $best[0] > $sum ) {
				$auto = array( $best[1] );
			}
		}
		$after = array_values( array_unique( array_merge( $manual, $auto ) ) );
		if ( $after !== array_values( $before ) && ( array_diff( $after, $before ) || array_diff( $before, $after ) ) ) {
			$cart->set_applied_coupons( $after );
			$cart->calculate_totals();
		}
		self::$busy = false;
	}

	/**
	 * «با همین شماره وارد شد، کد خودش اعمال شود»: codes of campaigns with that option, for an account whose
	 * mobile was proven by SMS login (or whose own account received the code).
	 */
	private static function add_owned( \WC_Cart $cart, array $manual, callable $solo ): array {
		global $wpdb;
		$uid = get_current_user_id();
		if ( ! $uid || $solo( $manual ) ) {
			return $manual;
		}
		static $rows = array();
		if ( ! isset( $rows[ $uid ] ) ) {
			$rows[ $uid ] = $wpdb->get_results( $wpdb->prepare( 'SELECT i.coupon_id, i.campaign_id FROM ' . DB::t( 'issues' ) . ' i WHERE ' . Account::mine_sql( $uid ) . " AND i.status IN ('issued','used') AND i.coupon_id > 0 AND (i.expires_at IS NULL OR i.expires_at > %s) ORDER BY i.id DESC LIMIT 20", Util::now() ) ); // phpcs:ignore
		}
		$declined = (array) WC()->session->get( 'smartdeal_declined', array() );
		$best     = array( 0.0, '' );
		foreach ( $rows[ $uid ] as $row ) {
			$c = Campaigns::get( (int) $row->campaign_id );
			if ( ! $c || ! $c['config']['coupon']['auto_owner'] || in_array( -(int) $row->coupon_id, $declined, true ) ) {
				continue;
			}
			$coupon = new \WC_Coupon( (int) $row->coupon_id );
			$code   = $coupon->get_id() ? $coupon->get_code() : '';
			if ( '' === $code || in_array( $code, $manual, true ) || ( $manual && $coupon->get_individual_use() ) ) {
				continue;
			}
			$discounts = new \WC_Discounts( $cart );
			$worth     = true === $discounts->apply_coupon( $coupon ) ? (float) array_sum( $discounts->get_discounts_by_coupon() ) : 0.0;
			if ( $worth > $best[0] ) {
				$best = array( $worth, $code );
			}
		}
		if ( '' !== $best[1] ) {
			$manual[] = $best[1];
		}
		return $manual;
	}

	/** Only an explicit click on «حذف» switches an automatic discount off for this visit. */
	public static function on_removed( $code ): void {
		$uri      = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$explicit = isset( $_GET['remove_coupon'] ) || false !== strpos( $uri, 'remove_coupon' ) || false !== strpos( $uri, 'remove-coupon' ) || false !== strpos( $uri, 'cart/coupons' ); // phpcs:ignore
		$id       = $explicit ? self::auto_id( (string) $code ) : 0;
		if ( $explicit && ! $id && WC()->session ) {
			$coupon = (int) wc_get_coupon_id_by_code( $code );
			$id     = $coupon && get_post_meta( $coupon, self::META_ISSUE, true ) ? -$coupon : 0; // Negative = a personal code.
		}
		if ( $id && WC()->session ) {
			WC()->session->set( 'smartdeal_declined', array_unique( array_merge( (array) WC()->session->get( 'smartdeal_declined', array() ), array( $id ) ) ) );
		}
	}

	public static function on_emptied(): void {
		if ( WC()->session ) {
			WC()->session->set( 'smartdeal_declined', null );
		}
	}

	private static function label_text( \WC_Coupon $coupon ): string {
		if ( self::auto_id( $coupon->get_code() ) ) {
			$c = Campaigns::get( (int) $coupon->get_meta( self::META_CAMPAIGN, true ) );
			return $c ? $c['name'] : $coupon->get_code();
		}
		return strtoupper( $coupon->get_code() );
	}

	public static function label( $label, $coupon ) {
		if ( ! $coupon instanceof \WC_Coupon ) {
			return $label;
		}
		$label = self::auto_id( $coupon->get_code() ) ? esc_html( self::label_text( $coupon ) ) : $label;
		$r     = self::rules( $coupon );
		$fault = $r ? self::method_fault( $r, true ) : ''; // Explains a zero discount on the checkout page.
		return $fault ? $label . '<br><small>' . esc_html( $fault ) . '</small>' : $label;
	}

	/* ---------- «only X left» bar ---------- */

	public static function progress(): void {
		if ( Util::get( 'progress_bar' ) ) {
			echo self::progress_html(); // phpcs:ignore -- escaped inside.
		}
	}

	public static function progress_html(): string {
		if ( ! WC()->cart || WC()->cart->is_empty() ) {
			return '';
		}
		$best = null;
		foreach ( Campaigns::live( 'public' ) as $c ) {
			$cfg = $c['config'];
			if ( ! $cfg['coupon']['auto'] ) {
				continue;
			}
			$scoped = self::scoped( $cfg['rules'] );
			$coupon = $c['coupon_id'] ? new \WC_Coupon( $c['coupon_id'] ) : null;
			if ( ! $coupon || ! $coupon->get_id() ) {
				continue;
			}
			$ctx   = self::set_context( $coupon, ( new \WC_Discounts( WC()->cart ) )->get_items() );
			$all   = (float) WC()->cart->get_displayed_subtotal();
			$steps = array();
			if ( 'tiers' === $cfg['coupon']['type'] && 'amount' === $cfg['coupon']['tiers']['by'] ) {
				foreach ( $cfg['coupon']['tiers']['rows'] as [ $from, $v ] ) {
					$steps[] = array( max( $from, $cfg['rules']['min_amount'] ), 'percent' === $cfg['coupon']['tiers']['kind'] ? Util::fa( (string) ( $v + 0 ) ) . '٪' : Util::price( $v ) );
				}
			} elseif ( $cfg['rules']['min_amount'] ) {
				$steps[] = array( $cfg['rules']['min_amount'], Campaigns::discount_text( $cfg ) );
			}
			$have = $scoped && 'tiers' === $cfg['coupon']['type'] ? $ctx['total'] : $all;
			if ( $scoped && ! $ctx['lines'] ) {
				continue;
			}
			foreach ( $steps as [ $need, $text ] ) {
				$left = $need - $have;
				if ( $left > 0 && ( ! $best || $left < $best[0] ) ) {
					$best = array( $left, $text, (int) min( 99, floor( $have / $need * 100 ) ), $scoped );
				}
			}
		}
		if ( ! $best ) {
			return '';
		}
		return sprintf(
			'<div class="smartdeal-progress" role="status"><p>%s</p><div class="smartdeal-progress__bar"><span style="width:%d%%"></span></div></div>',
			sprintf( 'فقط <strong>%s</strong> %s تا <strong>%s تخفیف</strong> مانده است.', esc_html( Util::price( $best[0] ) ), $best[3] ? 'از محصولات مشمول' : 'دیگر', esc_html( $best[1] ) ),
			$best[2]
		);
	}

	/* ---------- coupon links ---------- */

	public static function url( string $code ): string {
		return add_query_arg( 'sd', rawurlencode( $code ), home_url( '/' ) );
	}

	private static function pending(): string {
		$v = WC()->session ? (string) WC()->session->get( 'smartdeal_pending', '' ) : '';
		if ( '' === $v && isset( $_COOKIE[ self::COOKIE ] ) ) {
			$v = Campaigns::clean_code( sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) );
		}
		return $v;
	}

	public static function set_pending( string $code ): void {
		if ( WC()->session ) {
			WC()->session->set( 'smartdeal_pending', $code ?: null );
		}
		if ( ! headers_sent() ) {
			wc_setcookie( self::COOKIE, $code, '' === $code ? time() - DAY_IN_SECONDS : time() + WEEK_IN_SECONDS, is_ssl(), true );
		}
		if ( '' === $code ) {
			unset( $_COOKIE[ self::COOKIE ] );
		}
	}

	/** «site/?sd=CODE»: keep the code for this visitor and go to the campaign's page. */
	public static function link(): void {
		global $wpdb;
		if ( empty( $_GET['sd'] ) || ! is_string( $_GET['sd'] ) ) { // phpcs:ignore
			return;
		}
		nocache_headers();
		$code   = Campaigns::clean_code( sanitize_text_field( wp_unslash( $_GET['sd'] ) ) ); // phpcs:ignore
		$target = wc_get_page_permalink( 'shop' );
		$id     = '' !== $code && Util::rate_limit( 'link|' . Util::ip(), 60, HOUR_IN_SECONDS ) ? (int) wc_get_coupon_id_by_code( $code ) : 0;
		$c      = $id ? Campaigns::get( (int) get_post_meta( $id, self::META_CAMPAIGN, true ) ) : null;
		if ( $c ) {
			$issue = (int) get_post_meta( $id, self::META_ISSUE, true );
			if ( $issue ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB::t( 'issues' ) . ' SET clicks = clicks + 1 WHERE id = %d', $issue ) ); // phpcs:ignore
			}
			self::set_pending( $code );
			$target = $c['config']['landing'] ?: $target;
			if ( WC()->cart && ! WC()->cart->is_empty() ) {
				WC()->cart->calculate_totals();
				$target = $c['config']['landing'] ?: wc_get_cart_url();
			} else {
				if ( WC()->session && ! WC()->session->has_session() ) {
					WC()->session->set_customer_session_cookie( true );
				}
				wc_add_notice( 'کد تخفیف شما ذخیره شد و با انتخاب محصول روی سبد اعمال می‌شود.' );
			}
		}
		wp_safe_redirect( $target );
		exit;
	}

	/* ---------- accounting ---------- */

	public static function used_count( int $campaign_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DB::t( 'usages' ) . ' WHERE campaign_id = %d', $campaign_id ) ); // phpcs:ignore
	}

	/** Count (or un-count) an order for the campaigns whose codes it used. */
	public static function record_order( \WC_Order $order ): void {
		global $wpdb;
		$t    = DB::t( 'usages' );
		$paid = $order->has_status( wc_get_is_paid_statuses() );
		if ( ! $paid ) {
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT issue_id FROM $t WHERE order_id = %d", $order->get_id() ) );
			if ( $rows ) {
				$wpdb->delete( $t, array( 'order_id' => $order->get_id() ) );
				foreach ( array_filter( $rows ) as $issue ) {
					if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $t WHERE issue_id = %d LIMIT 1", $issue ) ) ) { // A credit may still be used on another order.
						$wpdb->update( DB::t( 'issues' ), array( 'status' => 'issued' ), array( 'id' => $issue, 'status' => 'used' ) );
					}
				}
			}
			return;
		}
		foreach ( $order->get_items( 'coupon' ) as $item ) {
			$id  = (int) wc_get_coupon_id_by_code( $item->get_code() );
			$cid = $id ? (int) get_post_meta( $id, self::META_CAMPAIGN, true ) : 0;
			if ( ! $cid ) {
				continue;
			}
			$issue = (int) get_post_meta( $id, self::META_ISSUE, true );
			$paid_at = $order->get_date_paid() ?: $order->get_date_created();
			$data  = array(
				'order_id'    => $order->get_id(),
				'coupon_id'   => $id,
				'campaign_id' => $cid,
				'issue_id'    => $issue,
				'user_id'     => $order->get_customer_id(),
				'mobile'      => Util::mobile( $order->get_billing_phone() ),
				'revenue'     => max( 0, Wallet::gross( $order ) - (float) $order->get_total_refunded() ),
				'discount'    => (float) $item->get_discount(),
				'used_at'     => Util::gmt( $paid_at ? $paid_at->getTimestamp() : time() ),
			);
			$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE order_id = %d AND coupon_id = %d", $order->get_id(), $id ) );
			if ( $exists ) {
				$wpdb->update( $t, $data, array( 'id' => $exists ) );
				continue;
			}
			$wpdb->insert( $t, $data );
			if ( $issue ) {
				$wpdb->update( DB::t( 'issues' ), array( 'status' => 'used' ), array( 'id' => $issue ) );
			}
			DB::log( 'code', $issue ?: $id, 'used', $item->get_code() . ' · سفارش ' . $order->get_order_number() );
			$c     = Campaigns::get( $cid );
			$limit = $c ? $c['config']['coupon']['usage_limit'] : 0;
			if ( $limit && 'active' === $c['status'] && self::used_count( $cid ) >= $limit ) {
				Campaigns::set_status( $cid, 'finished', 'سقف استفاده پر شد' );
			}
		}
	}

	/** Expired one-time codes nobody used only bloat the database. */
	public static function cleanup(): void {
		global $wpdb;
		$days = (int) Util::get( 'cleanup_days' );
		if ( $days < 1 ) {
			return;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, coupon_id FROM ' . DB::t( 'issues' ) . " WHERE status = 'issued' AND expires_at IS NOT NULL AND expires_at < %s LIMIT 300", Util::now( -$days * DAY_IN_SECONDS ) ) ); // phpcs:ignore
		foreach ( $rows as $r ) {
			if ( $r->coupon_id && (int) get_post_meta( (int) $r->coupon_id, self::META_ISSUE, true ) === (int) $r->id ) {
				wp_delete_post( (int) $r->coupon_id, true );
			}
			$wpdb->update( DB::t( 'issues' ), array( 'status' => 'expired' ), array( 'id' => $r->id ) );
		}
	}
}
