<?php
/**
 * Money back to the wallet after a purchase: cashback steps, and customer levels with their own percent.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Rewards {
	public const ENDPOINT = 'smartdeal-club';
	public const STATUS   = array( 'wait' => 'در راه', 'paid' => 'به کیف پول رفت', 'void' => 'لغو شد', 'paying' => 'در حال واریز' );
	private const LEVEL   = 'smartdeal_level';

	/** @var array<int,array> */
	private static array $levels = array();

	public static function init(): void {
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_order' ), 70 );
		add_action( 'woocommerce_order_refunded', array( self::class, 'on_order' ), 70 );
		add_action( 'smartdeal_level_up', array( self::class, 'level_sms' ), 10, 2 );
		add_action( 'init', static fn() => add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES ) );
		add_filter( 'woocommerce_get_query_vars', static fn( $v ) => (array) $v + array( self::ENDPOINT => self::ENDPOINT ) );
		if ( ! self::visible() ) {
			return;
		}
		add_action( 'woocommerce_cart_totals_after_order_total', array( self::class, 'row' ) );
		add_action( 'woocommerce_review_order_after_order_total', array( self::class, 'row' ) );
		add_filter( 'render_block', array( self::class, 'block' ), 11, 2 );
		add_filter( 'woocommerce_account_menu_items', array( self::class, 'menu' ), 10 );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', array( self::class, 'title' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( self::class, 'page' ) );
	}

	public static function cashback(): bool {
		return Wallet::on() && Util::get( 'cb_on' ) && self::steps();
	}

	public static function club(): bool {
		return Wallet::on() && Util::get( 'club_on' ) && self::tiers();
	}

	public static function on(): bool {
		return self::cashback() || self::club();
	}

	/** The club page and the line under the cart total. */
	public static function visible(): bool {
		return self::on() || Points::on();
	}

	/* ---------- rules ---------- */

	/** @return array<int,array{0:float,1:string,2:float,3:float}> from, percent|fixed, value, cap; smallest first */
	public static function steps(): array {
		return array_values( array_filter( (array) json_decode( (string) Util::get( 'cb_rows' ), true ), static fn( $r ) => is_array( $r ) && 4 === count( $r ) ) );
	}

	/** @return array<int,array{0:string,1:float,2:float}> name, bought from, percent; smallest first */
	public static function tiers(): array {
		return array_values( array_filter( (array) json_decode( (string) Util::get( 'club_rows' ), true ), static fn( $r ) => is_array( $r ) && 3 === count( $r ) ) );
	}

	/** Posted rows of the form. @return array{0:string,1:string} JSON of the steps, JSON of the levels */
	public static function clean( array $in ): array {
		$steps = array();
		foreach ( (array) ( $in['cb_value'] ?? array() ) as $i => $v ) {
			$value = Util::amount( $v );
			$kind  = 'fixed' === ( $in['cb_kind'][ $i ] ?? '' ) ? 'fixed' : 'percent';
			if ( $value > 0 ) {
				$steps[] = array( Util::amount( $in['cb_from'][ $i ] ?? 0 ), $kind, 'percent' === $kind ? min( 100, $value ) : $value, Util::amount( $in['cb_max'][ $i ] ?? 0 ) );
			}
		}
		$tiers = array();
		foreach ( (array) ( $in['club_name'] ?? array() ) as $i => $v ) {
			$name = mb_substr( trim( Util::text( sanitize_text_field( is_scalar( $v ) ? (string) $v : '' ) ) ), 0, 40 );
			if ( '' !== $name ) {
				$tiers[] = array( $name, Util::amount( $in['club_from'][ $i ] ?? 0 ), min( 100, Util::amount( $in['club_percent'][ $i ] ?? 0 ) ) );
			}
		}
		usort( $steps, static fn( $a, $b ) => $a[0] <=> $b[0] );
		usort( $tiers, static fn( $a, $b ) => $a[1] <=> $b[1] );
		return array( (string) wp_json_encode( array_slice( $steps, 0, 10 ), JSON_UNESCAPED_UNICODE ), (string) wp_json_encode( array_slice( $tiers, 0, 10 ), JSON_UNESCAPED_UNICODE ) );
	}

	/* ---------- levels ---------- */

	/** Purchases that count towards the level. */
	private static function bought( int $uid, int $except = 0 ): float {
		global $wpdb;
		$months = (int) Util::get( 'club_months' );
		$since  = $months ? $wpdb->prepare( ' AND o.paid_at > DATE_SUB(%s, INTERVAL %d MONTH)', Util::now(), $months ) : '';
		return (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(o.total),0) FROM ' . DB::t( 'orders' ) . ' o JOIN ' . DB::t( 'customers' ) . ' c ON c.id = o.customer_id WHERE c.user_id = %d AND o.order_id <> %d', $uid, $except ) . $since ); // phpcs:ignore
	}

	/**
	 * Level of an account. index -1 = below the first one.
	 *
	 * @return array{index:int,name:string,percent:float,bought:float,next:?array{name:string,left:float,from:float}}
	 */
	public static function level( int $uid, int $except = 0 ): array {
		$key = $uid * 10 + ( $except ? 1 : 0 );
		if ( isset( self::$levels[ $key ] ) && ! $except ) {
			return self::$levels[ $key ];
		}
		$sum = $uid ? self::bought( $uid, $except ) : 0.0;
		$out = array( 'index' => -1, 'name' => '', 'percent' => 0.0, 'bought' => $sum, 'next' => null );
		foreach ( $uid && self::club() ? self::tiers() : array() as $i => [ $name, $from, $percent ] ) {
			if ( $sum >= $from ) {
				$out = array( 'index' => $i, 'name' => $name, 'percent' => (float) $percent ) + $out;
			} else {
				$out['next'] = array( 'name' => $name, 'left' => $from - $sum, 'from' => (float) $from );
				break;
			}
		}
		if ( ! $except ) {
			self::$levels[ $key ] = $out;
		}
		return $out;
	}

	public static function forget(): void {
		self::$levels = array();
	}

	/** People on each level now, for the shop. @return int[] */
	public static function heads(): array {
		global $wpdb;
		$tiers  = self::tiers();
		$months = (int) Util::get( 'club_months' );
		$since  = $months ? $wpdb->prepare( ' AND o.paid_at > DATE_SUB(%s, INTERVAL %d MONTH)', Util::now(), $months ) : '';
		$case   = '';
		foreach ( array_reverse( $tiers, true ) as $i => $t ) {
			$case .= $wpdb->prepare( ' WHEN s >= %f THEN %d', $t[1], $i );
		}
		$out = array_fill( 0, count( $tiers ), 0 );
		if ( $case ) {
			foreach ( $wpdb->get_results( "SELECT CASE $case ELSE -1 END l, COUNT(*) n FROM (SELECT c.user_id, COALESCE(SUM(o.total),0) s FROM " . DB::t( 'customers' ) . ' c LEFT JOIN ' . DB::t( 'orders' ) . " o ON o.customer_id = c.id$since WHERE c.user_id > 0 GROUP BY c.user_id) x GROUP BY l" ) as $r ) { // phpcs:ignore
				if ( (int) $r->l >= 0 ) {
					$out[ (int) $r->l ] = (int) $r->n;
				}
			}
		}
		return $out;
	}

	/* ---------- how much ---------- */

	/**
	 * Reward for goods worth $goods, of which $base earns.
	 *
	 * @return array{amount:float,why:string}
	 */
	public static function worth( float $goods, float $base, array $level ): array {
		$cash = 0.0;
		$why  = array();
		if ( self::cashback() ) {
			foreach ( self::steps() as [ $from, $kind, $value, $max ] ) {
				if ( $goods + 0.001 >= $from && $goods > 0 ) {
					$cash = 'percent' === $kind ? $base * $value / 100 : min( (float) $value, $base );
					$cash = $max > 0 ? min( $cash, (float) $max ) : $cash;
				}
			}
		}
		$club = self::club() ? $base * $level['percent'] / 100 : 0.0;
		$both = 'sum' === Util::get( 'club_mode' );
		if ( $cash > 0 && ( $both || $cash >= $club ) ) {
			$why[] = 'کش‌بک';
		}
		if ( $club > 0 && ( $both || $club > $cash ) ) {
			$why[] = 'سطح ' . $level['name'];
		}
		$unit = 10 ** wc_get_price_decimals();
		return array( 'amount' => floor( min( $base, $both ? $cash + $club : max( $cash, $club ) ) * $unit + 0.0001 ) / $unit, 'why' => implode( ' و ', $why ) );
	}

	private static function excluded( int $product ): bool {
		static $ids = null;
		if ( null === $ids ) {
			$ids = Util::ids( (array) json_decode( (string) Util::get( 'cb_ex_cats' ), true ) );
			foreach ( $ids as $id ) {
				$kids = get_term_children( $id, 'product_cat' );
				$ids  = array_merge( $ids, is_array( $kids ) ? $kids : array() );
			}
		}
		return $ids && array_intersect( $ids, wc_get_product_term_ids( $product, 'product_cat' ) );
	}

	/** @return array{0:float,1:float} goods, earning part */
	private static function split( float $all, float $goods, float $wallet ): array {
		// Money that came out of the wallet does not earn again; it is spread over everything in the order.
		$share = Util::get( 'cb_wallet' ) || $all <= 0 ? 0.0 : min( 1.0, $wallet / $all );
		return array( $goods, max( 0.0, $goods * ( 1 - $share ) ) );
	}

	private static function skips( \WC_Order $order ): bool {
		return Orgs::is_money_order( $order ) || $order->get_meta( Org_Quotes::META ) || ( ! Util::get( 'cb_coupon' ) && $order->get_coupon_codes() );
	}

	/** @return array{goods:float,base:float,amount:float,why:string} */
	public static function of_order( \WC_Order $order ): array {
		if ( ! self::on() ) {
			return array( 'goods' => 0.0, 'base' => 0.0, 'amount' => 0.0, 'why' => '' );
		}
		$b = self::base( $order );
		return $b + self::worth( $b['goods'], $b['base'], self::level( (int) $order->get_customer_id(), $order->get_id() ) );
	}

	/** What counts for cashback and points: goods after discounts and refunds. @return array{goods:float,base:float} */
	public static function base( \WC_Order $order ): array {
		if ( self::skips( $order ) ) {
			return array( 'goods' => 0.0, 'base' => 0.0 );
		}
		$goods = 0.0;
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product && ! self::excluded( $item->get_product_id() ) ) {
				$goods += (float) $item->get_total() - (float) $order->get_total_refunded_for_item( $item->get_id() );
			}
		}
		$paid = $order->get_total() + Wallet::on_order( $order );
		// A refund typed as one amount, without lines, still lowers what the customer paid.
		$loose = (float) $order->get_total_refunded();
		foreach ( $order->get_refunds() as $refund ) {
			foreach ( $refund->get_items( array( 'line_item', 'shipping', 'tax', 'fee' ) ) as $line ) {
				$loose -= abs( (float) $line->get_total() ) + ( is_callable( array( $line, 'get_total_tax' ) ) ? abs( (float) $line->get_total_tax() ) : 0 );
			}
		}
		[ $goods, $base ] = self::split( $paid, max( 0.0, $goods - max( 0.0, $loose ) ), Wallet::on_order( $order ) );
		return array( 'goods' => $goods, 'base' => $base );
	}

	/* ---------- the order's life ---------- */

	public static function row_of( int $order_id ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'rewards' ) . ' WHERE order_id = %d', $order_id ), ARRAY_A ) ?: null; // phpcs:ignore
	}

	public static function on_order( $order_id ): void {
		global $wpdb;
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() ) {
			return;
		}
		$t    = DB::t( 'rewards' );
		$id   = $order->get_id();
		$row  = self::row_of( $id );
		$live = $order->has_status( wc_get_is_paid_statuses() );
		self::forget();
		if ( $row && (float) $row['given'] > 0 ) {
			self::correct( $order, $row, $live );
			return;
		}
		if ( ! $live ) {
			if ( $row ) {
				$wpdb->update( $t, array( 'status' => 'void', 'due_at' => null, 'updated_at' => Util::now() ), array( 'id' => $row['id'], 'status' => 'wait' ) );
			}
			return;
		}
		if ( ! $row && ! self::on() ) {
			return;
		}
		// The level is fixed on the day of purchase; only refunds change the amount later.
		$r      = self::of_order( $order );
		$person = Runner::order_person( $order );
		if ( $r['amount'] <= 0 || Abuse::blocked( $person ) ) {
			if ( $row ) {
				$wpdb->update( $t, array( 'status' => 'void', 'amount' => 0, 'updated_at' => Util::now() ), array( 'id' => $row['id'], 'status' => 'wait' ) );
			}
			self::raise( $order );
			return;
		}
		$due  = $order->has_status( 'completed' ) ? ( $row['due_at'] ?? null ) ?: Util::now( DAY_IN_SECONDS * (int) Util::get( 'cb_delay' ) ) : null;
		$data = array( 'user_id' => $person['user_id'], 'mobile' => $person['mobile'], 'base' => $r['base'], 'amount' => $r['amount'], 'why' => $r['why'], 'status' => 'wait', 'due_at' => $due, 'updated_at' => Util::now() );
		if ( $row ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $t SET base = %f, amount = %f, why = %s, status = 'wait', due_at = " . ( $due ? "'" . esc_sql( $due ) . "'" : 'NULL' ) . ", updated_at = %s WHERE id = %d AND status IN ('wait','void')", $r['base'], $r['amount'], $r['why'], Util::now(), $row['id'] ) ); // phpcs:ignore
		} else {
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $t (order_id, user_id, mobile, base, amount, why, status, due_at, created_at, updated_at) VALUES (%d, %d, %s, %f, %f, %s, 'wait', " . ( $due ? "'" . esc_sql( $due ) . "'" : 'NULL' ) . ', %s, %s)', $id, $data['user_id'], $data['mobile'], $data['base'], $data['amount'], $data['why'], Util::now(), Util::now() ) ); // phpcs:ignore
		}
		self::raise( $order );
		if ( $due && $due <= Util::now() ) {
			self::pay_due();
		}
	}

	private static function next_key( int $order ): string {
		global $wpdb;
		return 'reward-' . $order . '-' . ( 1 + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DB::t( 'wallet' ) . ' WHERE dedupe LIKE %s', 'reward-' . $order . '-%' ) ) ); // phpcs:ignore
	}

	/** Pay everything whose waiting days are over. */
	public static function pay_due(): void {
		global $wpdb;
		$t = DB::t( 'rewards' );
		// A crash between taking and paying leaves «paying»; the wallet row tells whether money moved.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE status = 'paying' AND updated_at < %s LIMIT 20", Util::now( -10 * MINUTE_IN_SECONDS ) ), ARRAY_A ) as $r ) { // phpcs:ignore
			$sent = (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount),0) FROM ' . DB::t( 'wallet' ) . " WHERE dedupe LIKE %s AND status IN ('done','external')", 'reward-' . $r['order_id'] . '-%' ) ); // phpcs:ignore
			$wpdb->update( $t, $sent > 0 ? array( 'status' => 'paid', 'given' => $sent, 'updated_at' => Util::now() ) : array( 'status' => 'wait', 'updated_at' => Util::now() ), array( 'id' => $r['id'], 'status' => 'paying' ) );
		}
		if ( ! Wallet::on() ) {
			return;
		}
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE status = 'wait' AND due_at IS NOT NULL AND due_at <= %s ORDER BY due_at LIMIT 50", Util::now() ), ARRAY_A ) as $r ) { // phpcs:ignore
			if ( ! $wpdb->update( $t, array( 'status' => 'paying', 'updated_at' => Util::now() ), array( 'id' => $r['id'], 'status' => 'wait' ) ) ) {
				continue;
			}
			$order = wc_get_order( (int) $r['order_id'] );
			if ( ! $order instanceof \WC_Order || ! $order->has_status( 'completed' ) || Abuse::blocked( $r ) ) {
				$wpdb->update( $t, array( 'status' => $order instanceof \WC_Order && $order->has_status( wc_get_is_paid_statuses() ) && ! Abuse::blocked( $r ) ? 'wait' : 'void', 'due_at' => null ), array( 'id' => $r['id'] ) );
				continue;
			}
			$given = Wallet_Batch::single( (int) $r['user_id'], $r['mobile'], (float) $r['amount'], self::next_key( (int) $r['order_id'] ), $r['why'] . ' سفارش ' . Util::fa( '#' . $order->get_order_number() ), (bool) Util::get( 'cb_sms' ) );
			$wpdb->update( $t, array( 'status' => $given > 0 ? 'paid' : 'void', 'given' => $given, 'updated_at' => Util::now() ), array( 'id' => $r['id'] ) );
			if ( $given > 0 ) {
				$order->add_order_note( 'SmartDeal: ' . Util::price( $given ) . ' (' . $r['why'] . ') به کیف پول مشتری رفت.' );
			}
		}
	}

	/** The order was refunded or cancelled after its reward was paid: take back what it no longer earns. */
	private static function correct( \WC_Order $order, array $row, bool $live ): void {
		global $wpdb;
		$deserved = 0.0;
		if ( $live && (float) $row['base'] > 0 ) {
			$goods = 0.0;
			$all   = 0.0;
			foreach ( $order->get_items() as $item ) {
				$all   += (float) $item->get_total();
				$goods += (float) $item->get_total() - (float) $order->get_total_refunded_for_item( $item->get_id() );
			}
			$paid     = (float) $order->get_total() + Wallet::on_order( $order );
			$left     = min( $all > 0 ? $goods / $all : 0.0, $paid > 0 ? 1 - (float) $order->get_total_refunded() / $paid : 0.0 );
			$deserved = (float) $row['amount'] * max( 0.0, min( 1.0, $left ) );
		}
		$back = (float) $row['given'] - $deserved;
		if ( $back < 0.01 ) {
			return;
		}
		$taken = Wallet_Batch::single( (int) $row['user_id'], $row['mobile'], -$back, self::next_key( (int) $row['order_id'] ), 'برگشت ' . $row['why'] . ' سفارش ' . Util::fa( '#' . $order->get_order_number() ), false );
		$wpdb->update( DB::t( 'rewards' ), array( 'given' => $deserved, 'status' => $deserved > 0.009 ? 'paid' : 'void', 'updated_at' => Util::now() ), array( 'id' => $row['id'] ) );
		$order->add_order_note( 'SmartDeal: ' . Util::price( -$taken ) . ' از پاداش این سفارش از کیف پول مشتری کم شد' . ( -$taken < $back - 0.01 ? '؛ بقیه (' . Util::price( $back + $taken ) . ') قبلاً خرج شده بود' : '' ) . '.' );
	}

	/** Tell the customer once when an order lifts them to a new level. */
	private static function raise( \WC_Order $order ): void {
		$uid = (int) $order->get_customer_id();
		if ( ! $uid || ! self::club() ) {
			return;
		}
		$now = self::level( $uid )['index'];
		$old = get_user_meta( $uid, self::LEVEL, true );
		$old = '' === $old ? self::level( $uid, $order->get_id() )['index'] : (int) $old;
		if ( $now === $old && '' !== get_user_meta( $uid, self::LEVEL, true ) ) {
			return;
		}
		update_user_meta( $uid, self::LEVEL, $now );
		if ( $now > $old && '' !== trim( (string) Util::get( 'club_sms' ) ) ) {
			as_schedule_single_action( Messages::window( time() ), 'smartdeal_level_up', array( $uid, $now ), Runner::GROUP );
		}
	}

	public static function level_sms( $uid, $index ): void {
		$l = self::level( (int) $uid );
		$p = Customers::person( (int) $uid );
		if ( $l['index'] !== (int) $index || empty( $p['mobile'] ) || ! Messages::allowed( $p ) || ! Sms::ready() ) {
			return;
		}
		Sms::text( $p['mobile'], Messages::render( (string) Util::get( 'club_sms' ), array( 'first_name' => $p['first_name'] ?: 'دوست', 'level' => $l['name'], 'percent' => Util::fa( (string) ( 0 + $l['percent'] ) ), 'shop_name' => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) ) ) );
	}

	/** @return array{wait:float,given:float,back:float,n:int} */
	public static function totals(): array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT COALESCE(SUM(IF(status = 'wait', amount, 0)),0) w, COALESCE(SUM(given),0) g, COALESCE(SUM(IF(created_at > %s, given, 0)),0) m, COUNT(*) n FROM " . DB::t( 'rewards' ), Util::now( -30 * DAY_IN_SECONDS ) ), ARRAY_A ); // phpcs:ignore
		return array( 'wait' => (float) $r['w'], 'given' => (float) $r['g'], 'month' => (float) $r['m'], 'n' => (int) $r['n'] );
	}

	/* ---------- what the customer sees ---------- */

	private static function rate_text( array $s ): string {
		return 'percent' === $s[1] ? Util::fa( (string) ( 0 + $s[2] ) ) . '٪' : Util::price( $s[2] );
	}

	/** One sentence for the cart: what this order earns, or what is missing for the next step. */
	public static function sentence(): string {
		$cart = WC()->cart;
		$uid  = get_current_user_id();
		if ( ! $cart || $cart->is_empty() || ! self::visible() || ( ! Util::get( 'cb_coupon' ) && $cart->get_applied_coupons() ) || ( $uid && Abuse::blocked( Customers::person( $uid ) ) ) ) {
			return '';
		}
		$goods  = 0.0;
		$all    = (float) $cart->get_shipping_total();
		$wallet = 0.0;
		foreach ( $cart->get_cart() as $item ) {
			$all   += (float) ( $item['line_total'] ?? 0 );
			$goods += self::excluded( (int) $item['product_id'] ) ? 0 : (float) ( $item['line_total'] ?? 0 );
		}
		foreach ( $cart->get_fees() as $fee ) {
			if ( 'smartdeal_wallet' === $fee->id ) {
				$wallet = abs( (float) $fee->amount );
			} else {
				$all += (float) $fee->amount;
			}
		}
		[ $goods, $base ] = self::split( $all, $goods, $wallet );
		$now  = self::worth( $goods, $base, self::level( $uid ) );
		$pts  = $uid ? Points::worth( $base ) : 0;
		$text = $now['amount'] > 0 ? 'با این خرید ' . Util::price( $now['amount'] ) . ' به کیف پولتان برمی‌گردد' . ( $pts ? ' و ' . Util::num( $pts ) . ' امتیاز می‌گیرید' : '' ) . '.' : ( $pts ? 'با این خرید ' . Util::num( $pts ) . ' امتیاز می‌گیرید.' : '' );
		foreach ( self::cashback() ? self::steps() : array() as $s ) {
			if ( $goods > 0 && $s[0] > $goods ) {
				$next = self::worth( (float) $s[0], (float) $s[0], self::level( $uid ) );
				if ( $next['amount'] > $now['amount'] ) {
					$text .= ( $text ? ' ' : '' ) . Util::price( $s[0] - $goods ) . ' دیگر بخرید تا ' . self::rate_text( $s ) . ' برگردد.';
				}
				break;
			}
		}
		return $text;
	}

	public static function row(): void {
		$text = self::sentence();
		if ( '' !== $text ) {
			echo '<tr class="smartdeal-back"><td colspan="2">' . esc_html( $text ) . '</td></tr>';
		}
	}

	public static function block( $html, $block ) {
		if ( is_admin() || ! in_array( $block['blockName'] ?? '', array( 'woocommerce/checkout', 'woocommerce/cart' ), true ) || ! WC()->cart ) {
			return $html;
		}
		$text = self::sentence();
		return '' === $text ? $html : '<p class="smartdeal-back">' . esc_html( $text ) . '</p>' . $html;
	}

	public static function title(): string {
		return self::club() ? 'باشگاه مشتریان' : ( Points::on() ? 'امتیاز و پاداش' : 'کش‌بک' );
	}

	public static function menu( $items ) {
		$out = array();
		foreach ( (array) $items as $k => $v ) {
			if ( 'customer-logout' === $k ) {
				$out[ self::ENDPOINT ] = self::title();
			}
			$out[ $k ] = $v;
		}
		return $out + array( self::ENDPOINT => self::title() );
	}

	public static function page(): void {
		global $wpdb;
		$uid = get_current_user_id();
		if ( ! $uid ) {
			return;
		}
		if ( self::club() ) {
			$l = self::level( $uid );
			echo '<section class="smartdeal-club"><p class="smartdeal-club__now"><span>سطح شما</span><strong>' . esc_html( $l['name'] ?: 'هنوز وارد سطحی نشده‌اید' ) . '</strong>' . ( $l['percent'] > 0 ? '<span>' . esc_html( Util::fa( (string) ( 0 + $l['percent'] ) ) . '٪ از هر خرید به کیف پولتان برمی‌گردد.' ) . '</span>' : '' ) . '</p>';
			if ( $l['next'] ) {
				$start = $l['index'] >= 0 ? (float) self::tiers()[ $l['index'] ][1] : 0.0;
				$done  = max( 0, min( 100, ( $l['bought'] - $start ) / max( 1, $l['next']['from'] - $start ) * 100 ) );
				echo '<p>' . esc_html( 'تا سطح ' . $l['next']['name'] . ' ' . Util::price( $l['next']['left'] ) . ' مانده.' ) . '</p><div class="smartdeal-progress__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . (int) $done . '" aria-label="' . esc_attr( 'پیشرفت تا سطح ' . $l['next']['name'] ) . '"><span style="width:' . (int) $done . '%"></span></div>';
			} else {
				echo '<p>در بالاترین سطح هستید.</p>';
			}
			$months = (int) Util::get( 'club_months' );
			echo '<ol class="smartdeal-levels">';
			foreach ( self::tiers() as $i => $t ) {
				echo '<li' . ( $i === $l['index'] ? ' class="is-now" aria-current="true"' : '' ) . '><b>' . esc_html( $t[0] ) . '</b><span>' . esc_html( $t[1] > 0 ? 'از ' . Util::price( $t[1] ) . ' خرید' : 'با اولین عضویت' ) . '</span><span>' . esc_html( Util::fa( (string) ( 0 + $t[2] ) ) . '٪ برگشت' ) . '</span></li>';
			}
			echo '</ol><small>' . esc_html( $months ? 'خریدهای ' . Util::num( $months ) . ' ماه گذشته حساب می‌شود.' : 'همهٔ خریدهای شما حساب می‌شود.' ) . '</small></section>';
		}
		if ( Points::on() ) {
			Points::section( $uid );
		}
		if ( ! self::on() ) {
			return;
		}
		if ( self::cashback() ) {
			echo '<ul class="smartdeal-steps">';
			foreach ( self::steps() as $s ) {
				echo '<li>' . esc_html( ( $s[0] > 0 ? 'خرید از ' . Util::price( $s[0] ) . ' به بالا: ' : 'هر خرید: ' ) . self::rate_text( $s ) . ' به کیف پول' . ( $s[3] > 0 ? ' (تا ' . Util::price( $s[3] ) . ')' : '' ) ) . '</li>';
			}
			echo '</ul>';
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'rewards' ) . " WHERE user_id = %d AND (amount > 0) ORDER BY id DESC LIMIT 30", $uid ), ARRAY_A ); // phpcs:ignore
		if ( ! $rows && Points::on() ) {
			return;
		}
		if ( ! $rows ) {
			echo '<p class="woocommerce-info">هنوز پاداشی ندارید. بعد از اولین خرید اینجا دیده می‌شود.</p>';
			return;
		}
		echo '<table class="shop_table shop_table_responsive"><thead><tr><th>سفارش</th><th>بابت</th><th>مبلغ</th><th>وضعیت</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$when = 'wait' === $r['status'] ? ( $r['due_at'] ? 'واریز از ' . Util::date( Util::ts( $r['due_at'] ) ) : 'بعد از تکمیل سفارش' ) : self::STATUS[ $r['status'] ] ?? '';
			echo '<tr><td data-title="سفارش">' . esc_html( Util::fa( '#' . $r['order_id'] ) ) . '</td><td data-title="بابت">' . esc_html( $r['why'] ) . '</td><td data-title="مبلغ">' . esc_html( Util::price( 'paid' === $r['status'] ? $r['given'] : $r['amount'] ) ) . '</td><td data-title="وضعیت">' . esc_html( $when ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
