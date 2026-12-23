<?php
/**
 * Wallet ledger: money a customer can spend on any order.
 *
 * The balance is never stored; it is the sum of the ledger. Rows belong to an account, or to a mobile
 * number until its owner signs in with an SMS code. Every change happens under a per-owner lock.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Wallet {
	public const TYPES  = array( 'charge' => 'شارژ', 'deduct' => 'کسر', 'purchase' => 'خرید', 'cancel' => 'برگشت سفارش', 'refund' => 'برگشت بخشی از سفارش', 'move' => 'انتقال به کیف پول دیگر' );
	public const STATUS = array( 'queued' => 'در صف', 'sending' => 'نامشخص', 'done' => 'انجام شد', 'external' => 'انجام شد', 'held' => 'در انتظار پرداخت', 'void' => 'آزاد شد', 'skipped' => 'انجام نشد' );
	public const META   = '_smartdeal_wallet'; // On the order's fee line: how much the wallet paid.
	public const CAPS   = '_smartdeal_caps';   // Next to it: how much of that each organization with category rules may have paid.
	/** An unpaid order (customer left the bank page) holds money this long. */
	private const HOLD = HOUR_IN_SECONDS;

	public static function init(): void {
		// Orders already paid with the wallet must be settled even after the shop switches the wallet off.
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'on_checkout' ), 6, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'on_checkout' ), 6 );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_status' ), 16 );
		add_action( 'woocommerce_trash_order', array( self::class, 'unhold' ) );
		add_action( 'woocommerce_delete_order', array( self::class, 'unhold' ) );
		add_filter( 'woocommerce_payment_complete_order_status', array( self::class, 'on_paid' ), 51, 3 );
		add_action( 'woocommerce_before_pay_action', array( self::class, 'before_pay' ) );
	}

	/* ---------- which wallet ---------- */

	public static function on(): bool {
		return (bool) Util::get( 'wallet_on' );
	}

	/** «external» = another wallet plugin holds the money. */
	public static function engine(): string {
		$set = (string) Util::get( 'wallet_engine' );
		if ( 'own' === $set || ! Wallets::active() ) {
			return 'own';
		}
		return 'external' === $set || ! self::has_money() ? 'external' : 'own';
	}

	/** SmartDeal's own wallet is offered at checkout. */
	public static function own(): bool {
		return self::on() && 'own' === self::engine();
	}

	private static function has_money(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( 'SELECT 1 FROM ' . DB::t( 'wallet' ) . " WHERE status IN ('done','held') LIMIT 1" ); // phpcs:ignore
	}

	/* ---------- owners ---------- */

	/** Account that proved this mobile by SMS login; 0 when nobody or more than one did. */
	public static function owner( string $mobile ): int {
		$forms = array( $mobile, substr( $mobile, 1 ), '98' . substr( $mobile, 1 ), '+98' . substr( $mobile, 1 ) );
		$ids   = array();
		foreach ( array( '_smswt_login_mobile', 'malidev_mobile', 'digits_phone', 'digits_phone_no' ) as $key ) {
			foreach ( get_users( array( 'meta_key' => $key, 'meta_value' => $forms, 'meta_compare' => 'IN', 'fields' => 'ID', 'number' => 5 ) ) as $id ) { // phpcs:ignore
				if ( Customers::verified_mobile( (int) $id ) === $mobile ) {
					$ids[ (int) $id ] = true;
				}
			}
			if ( $ids ) {
				break;
			}
		}
		return 1 === count( $ids ) ? (int) key( $ids ) : 0;
	}

	/** «u12» for an account, «m0912…» for a number nobody has signed in with yet. */
	public static function holder( int $user_id, string $mobile = '' ): string {
		return $user_id ? 'u' . $user_id : ( '' !== $mobile ? 'm' . $mobile : '' );
	}

	public static function where( string $holder ): string {
		global $wpdb;
		return 'u' === substr( $holder, 0, 1 ) ? $wpdb->prepare( 'user_id = %d', substr( $holder, 1 ) ) : $wpdb->prepare( 'user_id = 0 AND mobile = %s', substr( $holder, 1 ) );
	}

	/** Money that waited on the customer's number moves to the account once the number is proven. */
	public static function claim( int $user_id ): void {
		global $wpdb;
		static $seen = array();
		$mobile = $user_id ? Customers::verified_mobile( $user_id ) : '';
		if ( '' === $mobile || isset( $seen[ $user_id . $mobile ] ) ) {
			return;
		}
		$seen[ $user_id . $mobile ] = true;
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . DB::t( 'wallet' ) . ' WHERE user_id = 0 AND mobile = %s LIMIT 1', $mobile ) ) && self::owner( $mobile ) === $user_id ) { // phpcs:ignore
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB::t( 'wallet' ) . ' SET user_id = %d WHERE user_id = 0 AND mobile = %s', $user_id, $mobile ) ); // phpcs:ignore
		}
	}

	/* ---------- ledger ---------- */

	/** Rows that count towards the balance. */
	public static function live_sql(): string {
		global $wpdb;
		return $wpdb->prepare( "(status = 'done' OR (status = 'held' AND updated_at > %s))", Util::now( -self::HOLD ) );
	}

	/** @param int $except_order Money held for this unpaid order counts as available. */
	public static function balance( string $holder, int $except_order = 0 ): float {
		global $wpdb;
		if ( '' === $holder ) {
			return 0.0;
		}
		$except = $except_order ? $wpdb->prepare( " AND NOT (status = 'held' AND order_id = %d)", $except_order ) : '';
		return round( (float) $wpdb->get_var( 'SELECT COALESCE(SUM(amount),0) FROM ' . DB::t( 'wallet' ) . ' WHERE ' . self::where( $holder ) . ' AND ' . self::live_sql() . $except ), 4 ); // phpcs:ignore
	}

	/** Balance the customer sees, whichever wallet holds it. */
	public static function user_balance( int $user_id ): float {
		if ( 'external' === self::engine() ) {
			return (float) ( Wallets::active()['balance'] )( $user_id );
		}
		self::claim( $user_id );
		return max( 0.0, self::balance( self::holder( $user_id ) ) );
	}

	/** Run $work while nobody else can change this owner's money. Null when the lock was not free. */
	public static function locked( string $holder, callable $work ) {
		global $wpdb;
		$lock = 'smartdeal_wallet_' . $wpdb->prefix . $holder;
		if ( ! (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
			return null;
		}
		try {
			return $work();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** Append a row; a repeated $dedupe is ignored. */
	private static function add( array $row ): int {
		global $wpdb;
		$row += array( 'user_id' => 0, 'mobile' => '', 'batch_id' => 0, 'order_id' => 0, 'note' => '', 'actor' => get_current_user_id(), 'created_at' => Util::now(), 'updated_at' => Util::now() );
		$cols = array_keys( $row );
		$ok   = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . DB::t( 'wallet' ) . ' (' . implode( ',', $cols ) . ') VALUES (' . implode( ',', array_fill( 0, count( $cols ), '%s' ) ) . ')', array_values( $row ) ) ); // phpcs:ignore
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/* ---------- orders ---------- */

	/** What the wallet paid for on this order. */
	public static function on_order( \WC_Order $order ): float {
		$sum = 0.0;
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			$sum += $fee->get_meta( self::META ) ? abs( (float) $fee->get_total() ) : 0;
		}
		return $sum;
	}

	private static function caps( \WC_Order $order ): string {
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			if ( $fee->get_meta( self::META ) ) {
				return (string) $fee->get_meta( self::CAPS );
			}
		}
		return '';
	}

	/** Order value for sales reports: the wallet is a way to pay, not a discount. */
	public static function gross( \WC_Order $order ): float {
		$wallet = self::on_order( $order );
		return (float) $order->get_total() + ( $wallet ? max( 0.0, $wallet - self::parts( $order->get_id() )['refund'] ) : 0.0 );
	}

	/** @return array{purchase:float,cancel:float,refund:float,n:int} settled money of an order, by kind */
	private static function parts( int $order_id ): array {
		global $wpdb;
		$out = array( 'purchase' => 0.0, 'cancel' => 0.0, 'refund' => 0.0, 'n' => 0 );
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT type, status, SUM(amount) s, COUNT(*) n FROM ' . DB::t( 'wallet' ) . ' WHERE order_id = %d GROUP BY type, status', $order_id ) ) as $r ) { // phpcs:ignore
			$out['n'] += (int) $r->n;
			if ( 'done' === $r->status ) {
				$out[ $r->type ] = abs( (float) $r->s );
			}
		}
		return $out;
	}

	/**
	 * Make the ledger agree with the order.
	 *
	 * @param bool      $strict Refuse when the balance is not enough (customer actions). The shop's own decisions always count.
	 * @param bool|null $dead   Order is not going to be delivered; null = decide by its status.
	 */
	private static function settle( \WC_Order $order, bool $strict, ?bool $dead = null ): bool {
		global $wpdb;
		$id     = $order->get_id();
		$amount = self::on_order( $order );
		$dead   = $dead ?? $order->has_status( array( 'cancelled', 'failed', 'refunded', 'trash', 'checkout-draft' ) );
		$uid    = (int) $order->get_customer_id();
		if ( $amount <= 0 && ! self::parts( $id )['n'] ) {
			return true;
		}
		if ( ! $uid ) {
			// The account was removed or the shop turned the order into a guest order: use the owner on the ledger.
			$uid = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM ' . DB::t( 'wallet' ) . ' WHERE order_id = %d LIMIT 1', $id ) ); // phpcs:ignore
			if ( ! $uid ) {
				return ! $strict;
			}
		}
		$back = 0.0;
		$ok   = self::locked(
			self::holder( $uid ),
			static function () use ( $order, $id, $uid, $amount, $dead, $strict, &$back ): bool {
				global $wpdb;
				$t     = DB::t( 'wallet' );
				$p     = self::parts( $id );
				$spent = $p['purchase'] - $p['cancel'];
				$held  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE order_id = %d AND status = 'held' LIMIT 1", $id ) ); // phpcs:ignore
				$need  = ( $dead ? 0.0 : $amount ) - $spent;
				if ( $need < 0.01 ) {
					if ( $held ) {
						$wpdb->update( $t, array( 'status' => 'void', 'updated_at' => Util::now() ), array( 'id' => $held ) );
					}
					$back = min( -$need, $spent - $p['refund'] );
					if ( $back > 0.009 ) {
						self::add( array( 'user_id' => $uid, 'type' => 'cancel', 'amount' => $back, 'status' => 'done', 'order_id' => $id, 'dedupe' => 'back-' . $id . '-' . $p['n'] ) );
					}
					return true;
				}
				if ( $strict && $need > self::balance( self::holder( $uid ), $id ) + 0.01 ) {
					return false;
				}
				$row = array( 'caps' => self::caps( $order ), 'amount' => -$need, 'status' => $order->has_status( 'pending' ) || $strict ? 'held' : 'done', 'updated_at' => Util::now() );
				if ( $held ) {
					$wpdb->update( $t, $row, array( 'id' => $held ) );
				} else {
					self::add( $row + array( 'user_id' => $uid, 'type' => 'purchase', 'order_id' => $id, 'dedupe' => 'pay-' . $id . '-' . $p['n'] ) );
				}
				return true;
			}
		);
		if ( $back > 0.009 ) {
			self::announce( $order, $back );
		}
		return (bool) $ok;
	}

	/** Accounting and other plugins listen here. */
	private static function announce( \WC_Order $order, float $amount ): void {
		global $wpdb;
		$row = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM ' . DB::t( 'wallet' ) . " WHERE order_id = %d AND type IN ('cancel','refund')", $order->get_id() ) ); // phpcs:ignore
		$order->add_order_note( 'SmartDeal: ' . Util::price( $amount ) . ' به کیف پول مشتری برگشت.' );
		do_action( 'smartdeal_wallet_returned', $order->get_id(), $amount, $row );
	}

	/** The shop gives part of an order back to the wallet. @return true|\WP_Error */
	public static function give_back( \WC_Order $order, float $amount ) {
		$uid  = (int) $order->get_customer_id();
		$done = $uid ? self::locked(
			self::holder( $uid ),
			static function () use ( $order, $uid, $amount ): bool {
				$p = self::parts( $order->get_id() );
				if ( $amount <= 0 || $amount > $p['purchase'] - $p['cancel'] - $p['refund'] + 0.01 ) {
					return false;
				}
				return (bool) self::add( array( 'user_id' => $uid, 'type' => 'refund', 'amount' => $amount, 'status' => 'done', 'order_id' => $order->get_id(), 'dedupe' => 'part-' . $order->get_id() . '-' . $p['n'] ) );
			}
		) : false;
		if ( ! $done ) {
			return new \WP_Error( 'wallet', 'مبلغ از پرداخت کیف پول در این سفارش بیشتر است.' );
		}
		self::announce( $order, $amount );
		return true;
	}

	/** Still refundable to the wallet for this order. */
	public static function returnable( int $order_id ): float {
		$p = self::parts( $order_id );
		return max( 0.0, $p['purchase'] - $p['cancel'] - $p['refund'] );
	}

	/** Runs before payment starts; throwing shows the message and stops the checkout. */
	public static function on_checkout( $order, $data = null, $object = null ): void {
		$order = $object instanceof \WC_Order ? $object : ( $order instanceof \WC_Order ? $order : wc_get_order( $order ) );
		if ( ! $order instanceof \WC_Order || self::on_order( $order ) <= 0 ) {
			return;
		}
		$old = Credit::waiting_order();
		$old = $old && $old !== $order->get_id() ? wc_get_order( $old ) : null;
		if ( $old instanceof \WC_Order && $old->has_status( 'pending' ) && (int) $old->get_customer_id() === (int) $order->get_customer_id() && self::on_order( $old ) > 0 ) {
			$old->update_status( 'cancelled', 'SmartDeal: مشتری سفارش دیگری با موجودی همین کیف پول ثبت کرد.' );
		}
		if ( self::settle( $order, true, false ) ) {
			return;
		}
		$message = 'موجودی کیف پول شما هم‌زمان تغییر کرده است. صفحه را تازه کنید تا موجودی جدید محاسبه شود.';
		if ( doing_action( 'woocommerce_store_api_checkout_order_processed' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'smartdeal_wallet', esc_html( $message ), 400 );
		}
		throw new \Exception( esc_html( $message ) );
	}

	public static function on_status( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			self::settle( $order, false );
		}
	}

	/** Trashing an order is housekeeping: only money still waiting for payment is freed. */
	public static function unhold( $order_id ): void {
		global $wpdb;
		$wpdb->update( DB::t( 'wallet' ), array( 'status' => 'void' ), array( 'order_id' => (int) $order_id, 'status' => 'held' ) );
	}

	/** Bank money arrived but the wallet part was meanwhile spent elsewhere: the shop decides. */
	public static function on_paid( $status, $order_id = 0, $order = null ) {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || self::settle( $order, true, false ) ) {
			return $status;
		}
		$order->add_order_note( 'SmartDeal: موجودی کیف پول که در این سفارش حساب شده بود، پیش‌تر در سفارش دیگری مصرف شده است. پیش از ارسال بررسی کنید.' );
		return 'on-hold';
	}

	public static function before_pay( $order ): void {
		if ( $order instanceof \WC_Order && ! self::settle( $order, true, false ) ) {
			wc_add_notice( 'موجودی کیف پول شما برای این سفارش کافی نیست. لطفاً سفارش تازه‌ای ثبت کنید.', 'error' );
		}
	}

	/* ---------- lists ---------- */

	/** @return array[] newest first */
	public static function history( string $holder, int $limit = 100, int $offset = 0 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'wallet' ) . ' WHERE ' . self::where( $holder ) . " AND status NOT IN ('void') ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset ), ARRAY_A ); // phpcs:ignore
	}

	/** People with any wallet activity. @return array[] */
	public static function people( string $search = '', int $limit = 51, int $offset = 0 ): array {
		global $wpdb;
		$t     = DB::t( 'wallet' );
		$where = "status NOT IN ('void','queued')";
		$q     = trim( Util::text( Util::digits( $search ) ) );
		if ( '' !== $q ) {
			$like   = '%' . $wpdb->esc_like( $q ) . '%';
			$c      = DB::t( 'customers' );
			$l      = DB::t( 'list_members' );
			$where .= $wpdb->prepare( " AND (mobile LIKE %s OR user_id IN (SELECT user_id FROM $c WHERE user_id > 0 AND (mobile LIKE %s OR CONCAT(first_name,' ',last_name) LIKE %s)) OR mobile IN (SELECT mobile FROM $l WHERE mobile <> '' AND CONCAT(name,' ',last_name) LIKE %s))", $like, $like, $like, $like ); // phpcs:ignore
		}
		$live = self::live_sql();
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT user_id, MAX(mobile) mobile, SUM(IF($live, amount, 0)) balance, SUM(IF(type = 'charge' AND status IN ('done','external'), amount, 0)) charged, SUM(IF($live AND type IN ('purchase','cancel','refund'), -amount, 0)) spent, MAX(updated_at) last FROM $t WHERE $where GROUP BY user_id, IF(user_id = 0, mobile, '') ORDER BY last DESC, user_id LIMIT %d OFFSET %d", $limit, $offset ), ARRAY_A ); // phpcs:ignore
		$ext  = 'external' === self::engine() ? Wallets::active() : null;
		foreach ( $rows as &$r ) {
			$r['holder'] = self::holder( (int) $r['user_id'], $r['mobile'] );
			$r          += self::card( $r['holder'] );
			$r['mobile'] = $r['mobile'] ?: $r['phone'];
			if ( $ext ) {
				$r['balance'] = $r['user_id'] ? ( $ext['balance'] )( (int) $r['user_id'] ) : 0;
			}
		}
		return $rows;
	}

	/** @return array{name:string,phone:string} */
	public static function card( string $holder ): array {
		global $wpdb;
		if ( 'u' === substr( $holder, 0, 1 ) ) {
			$p = Customers::person( (int) substr( $holder, 1 ) );
			return array( 'name' => trim( ( $p['first_name'] ?? '' ) . ' ' . ( $p['last_name'] ?? '' ) ), 'phone' => Customers::verified_mobile( (int) substr( $holder, 1 ) ) ?: (string) ( $p['mobile'] ?? '' ) );
		}
		$m = substr( $holder, 1 );
		return array( 'name' => trim( (string) $wpdb->get_var( $wpdb->prepare( "SELECT CONCAT(name,' ',last_name) FROM " . DB::t( 'list_members' ) . ' WHERE mobile = %s ORDER BY id DESC LIMIT 1', $m ) ) ), 'phone' => $m ); // phpcs:ignore
	}

	/** @return array{balance:float,people:int,charged:float,deducted:float,spent:float} */
	public static function totals(): array {
		global $wpdb;
		$t    = DB::t( 'wallet' );
		$live = self::live_sql();
		$r    = (array) $wpdb->get_row( "SELECT COALESCE(SUM(IF($live, amount, 0)),0) balance, COALESCE(SUM(IF(type='charge' AND status IN ('done','external'), amount, 0)),0) charged, COALESCE(-SUM(IF(type='deduct' AND status IN ('done','external'), amount, 0)),0) deducted, COALESCE(-SUM(IF($live AND type IN ('purchase','cancel','refund'), amount, 0)),0) spent FROM $t", ARRAY_A ); // phpcs:ignore
		$r['people'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT 1 FROM $t WHERE $live GROUP BY user_id, IF(user_id = 0, mobile, '') HAVING SUM(amount) > 0) x" ); // phpcs:ignore
		return $r;
	}
}
