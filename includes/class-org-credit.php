<?php
/**
 * Credit of an organization: bought or taken on account by its manager, then divided between the staff.
 *
 * The pool is a ledger like the wallet. Money in a person's wallet is one balance, so the share that came
 * from an organization is worked out from the wallet's history: organization money is spent first.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Org_Credit {
	public const KINDS  = array( 'buy' => 'خرید آنلاین', 'account' => 'اعتبار به حساب', 'cash' => 'واریز دستی', 'gift' => 'هدیهٔ فروشگاه', 'refund' => 'برگشت خرید', 'give' => 'تقسیم بین کارکنان', 'take' => 'برگشت از کارکنان' );
	public const STATUS = array( 'pending' => 'در انتظار تأیید فروشگاه', 'done' => 'انجام شد', 'rejected' => 'رد شد' );
	/** Kinds that add to the pool from outside. */
	private const PREPAID = "'buy','cash','gift','refund'";

	private static array $walks = array();

	public static function init(): void {
		add_action( 'smartdeal_wallet_batch', array( self::class, 'on_batch' ), 5 );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_order' ), 25 );
		add_action( 'woocommerce_payment_complete', array( self::class, 'on_order' ), 25 );
		add_filter( 'woocommerce_available_payment_gateways', array( self::class, 'gateways' ), 90 );
		add_filter( 'woocommerce_get_return_url', array( self::class, 'return_url' ), 20, 2 );
	}

	public static function locked( int $org, callable $work ) {
		return Wallet::locked( 'org' . $org, $work );
	}

	/* ---------- pool ---------- */

	public static function balance( int $org ): float {
		global $wpdb;
		return round( (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount),0) FROM ' . DB::t( 'org_credit' ) . " WHERE org_id = %d AND status = 'done'", $org ) ), 4 ); // phpcs:ignore
	}

	/** Undivided credit of all organizations; the accounting plugin compares it with its ledger. */
	public static function pool(): float {
		global $wpdb;
		return (float) $wpdb->get_var( 'SELECT COALESCE(SUM(amount),0) FROM ' . DB::t( 'org_credit' ) . " WHERE status = 'done'" ); // phpcs:ignore
	}

	/** Sum of some kinds, optionally up to or from a moment. */
	public static function sum( int $org, string $kinds, int $from = 0, int $to = 0 ): float {
		global $wpdb;
		$w = $wpdb->prepare( "org_id = %d AND status = 'done'", $org ) . " AND kind IN ($kinds)";
		$w .= $from ? $wpdb->prepare( ' AND created_at >= %s', Util::gmt( $from ) ) : '';
		$w .= $to ? $wpdb->prepare( ' AND created_at < %s', Util::gmt( $to ) ) : '';
		return (float) $wpdb->get_var( 'SELECT COALESCE(SUM(amount),0) FROM ' . DB::t( 'org_credit' ) . " WHERE $w" ); // phpcs:ignore
	}

	public static function add( int $org, float $amount, string $kind, string $dedupe, array $more = array() ): int {
		global $wpdb;
		$row  = $more + array( 'status' => 'done', 'order_id' => 0, 'batch_id' => 0, 'note' => '', 'actor' => get_current_user_id(), 'created_at' => Util::now() ) + array( 'org_id' => $org, 'amount' => $amount, 'kind' => $kind, 'dedupe' => $dedupe );
		$cols = array_keys( $row );
		$ok   = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . DB::t( 'org_credit' ) . ' (' . implode( ',', $cols ) . ') VALUES (' . implode( ',', array_fill( 0, count( $cols ), '%s' ) ) . ')', array_values( $row ) ) ); // phpcs:ignore
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/** @return array[] */
	public static function history( int $org, int $limit = 50, int $offset = 0 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT c.*, b.done people FROM ' . DB::t( 'org_credit' ) . ' c LEFT JOIN ' . DB::t( 'wallet_batches' ) . ' b ON b.id = c.batch_id WHERE c.org_id = %d ORDER BY c.id DESC LIMIT %d OFFSET %d', $org, $limit, $offset ), ARRAY_A ); // phpcs:ignore
	}

	/** The shop's own change: money received by hand, a gift, or credit on account. Negative takes it back. @return true|\WP_Error */
	public static function by_shop( array $org, string $kind, float $amount, string $note ) {
		if ( ! in_array( $kind, array( 'cash', 'gift', 'account' ), true ) || 0.0 === $amount ) {
			return new \WP_Error( 'org', 'مبلغ را وارد کنید.' );
		}
		$id = self::locked(
			$org['id'],
			static fn() => $amount < 0 && self::balance( $org['id'] ) + $amount < -0.01 ? 0 : self::add( $org['id'], $amount, $kind, 'shop-' . wp_generate_password( 16, false ), array( 'note' => $note ) )
		);
		if ( ! $id ) {
			return new \WP_Error( 'org', 'اعتبار تقسیم‌نشدهٔ سازمان کمتر از این مبلغ است.' );
		}
		self::announce( $org, $id, $kind, $amount );
		Orgs::log( $org['id'], 'credit', self::KINDS[ $kind ] . ' ' . Util::price( $amount ) );
		return true;
	}

	private static function announce( array $org, int $row, string $kind, float $amount, int $order = 0 ): void {
		Orgs::event( $org, 'grant-' . $row, 'grant', $amount, array( 'kind' => $kind, 'order_id' => $order ) );
	}

	/* ---------- buying ---------- */

	/** @return true|\WP_Error */
	private static function check_buy( array $org, float $amount ) {
		$min   = Orgs::limit( $org, 'buy_min' );
		$max   = Orgs::limit( $org, 'buy_max' );
		$month = Orgs::limit( $org, 'buy_month' );
		if ( $amount <= 0 ) {
			return new \WP_Error( 'org', 'مبلغ را وارد کنید.' );
		}
		if ( $min && $amount < $min ) {
			return new \WP_Error( 'org', 'حداقل هر خرید ' . Util::price( $min ) . ' است.' );
		}
		if ( $max && $amount > $max ) {
			return new \WP_Error( 'org', 'حداکثر هر خرید ' . Util::price( $max ) . ' است.' );
		}
		if ( $month ) {
			$left = $month - self::sum( $org['id'], "'buy','account'", Orgs::bounds( Orgs::period() )[0] );
			if ( $amount > $left ) {
				return new \WP_Error( 'org', 'سقف خرید این ماه پر می‌شود؛ تا ' . Util::price( max( 0, $left ) ) . ' دیگر می‌توانید بخرید.' );
			}
		}
		return true;
	}

	/** An order that is paid like any other; the credit arrives when the money does. @return string|\WP_Error payment address */
	public static function checkout( array $org, float $amount, int $bill = 0 ) {
		if ( ! $bill ) {
			$ok = self::check_buy( $org, $amount );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		}
		$order = wc_create_order( array( 'customer_id' => get_current_user_id(), 'created_via' => 'smartdeal_org' ) );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$user = wp_get_current_user();
		$fee  = new \WC_Order_Item_Fee();
		$fee->set_name( $bill ? 'پرداخت صورت‌حساب ' . $org['name'] : 'خرید اعتبار سازمانی ' . $org['name'] );
		$fee->set_tax_status( 'none' );
		$fee->set_amount( (string) $amount );
		$fee->set_total( (string) $amount );
		$order->add_item( $fee );
		$order->set_billing_company( $org['info']['legal'] ?: $org['name'] );
		$order->set_billing_first_name( $user->first_name ?: $user->display_name );
		$order->set_billing_last_name( $user->last_name );
		$order->set_billing_email( $user->user_email );
		$order->set_billing_phone( $org['info']['phone'] ?: Customers::user_mobile( $user->ID ) );
		$order->set_billing_address_1( $org['info']['address'] );
		$order->set_billing_postcode( $org['info']['postcode'] );
		$order->set_billing_country( WC()->countries->get_base_country() );
		$order->update_meta_data( Orgs::META, $org['id'] );
		$order->update_meta_data( '_smartdeal_org_bill', $bill );
		$order->calculate_totals( false );
		$order->save();
		return $order->get_checkout_payment_url();
	}

	/** Methods that would hand out credit without money, or pay credit with credit, are not offered. */
	public static function gateways( $list ) {
		if ( is_array( $list ) && function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) && Orgs::is_money_order( wc_get_order( absint( get_query_var( 'order-pay' ) ) ) ) ) {
			unset( $list['cod'], $list[ Org_Salary::GATEWAY ] );
		}
		return $list;
	}

	public static function return_url( $url, $order = null ) {
		return Orgs::is_org_order( $order ) ? add_query_arg( 'done', $order->get_id(), Org_Panel::url( Orgs::get( (int) $order->get_meta( Orgs::META ) ), (int) $order->get_meta( '_smartdeal_org_bill' ) ? 'bills' : 'credit' ) ) : $url;
	}

	public static function on_order( $order_id ): void {
		global $wpdb;
		$order = wc_get_order( $order_id );
		$org   = Orgs::is_org_order( $order ) ? Orgs::get( (int) $order->get_meta( Orgs::META ) ) : null;
		if ( ! $org ) {
			return;
		}
		$paid = $order->has_status( wc_get_is_paid_statuses() ) && $order->get_date_paid() && 'cod' !== $order->get_payment_method();
		$bill = (int) $order->get_meta( '_smartdeal_org_bill' );
		if ( $bill ) {
			if ( $paid ) {
				$ok = Org_Bills::paid( $bill, 'پرداخت آنلاین، سفارش ' . $order->get_order_number(), $order->get_id(), (float) $order->get_total() );
				if ( ! $ok && (int) ( Org_Bills::get( $bill )['order_id'] ?? 0 ) !== $order->get_id() ) {
					$order->add_order_note( 'SmartDeal: این صورت‌حساب پیش از رسیدن پول باطل یا پرداخت شده بود. پول را برگردانید یا دستی به اعتبار سازمان اضافه کنید.' );
				}
			}
			return;
		}
		if ( $paid ) {
			$row = self::add( $org['id'], (float) $order->get_total(), 'buy', 'order-' . $order->get_id(), array( 'order_id' => $order->get_id() ) );
			if ( $row ) {
				self::announce( $org, $row, 'buy', (float) $order->get_total(), $order->get_id() );
				Orgs::log( $org['id'], 'credit', 'خرید آنلاین ' . Util::price( $order->get_total() ) );
			}
		} elseif ( $order->has_status( array( 'refunded', 'cancelled' ) ) && $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . DB::t( 'org_credit' ) . ' WHERE dedupe = %s', 'order-' . $order->get_id() ) ) ) { // phpcs:ignore
			$row = self::add( $org['id'], -(float) $order->get_total(), 'refund', 'order-back-' . $order->get_id(), array( 'order_id' => $order->get_id() ) );
			if ( $row ) {
				self::announce( $org, $row, 'refund', -(float) $order->get_total(), $order->get_id() );
				Orgs::log( $org['id'], 'credit', 'برگشت خرید ' . Util::price( $order->get_total() ) );
			}
		}
	}

	/** Credit taken on account that the organization has not paid for yet. */
	public static function owed( int $org ): float {
		global $wpdb;
		return self::sum( $org, "'account'" ) - (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(credit_amount),0) FROM ' . DB::t( 'org_bills' ) . " WHERE org_id = %d AND status = 'paid'", $org ) ); // phpcs:ignore
	}

	/** @return int|\WP_Error 1 = given at once, 0 = waits for the shop */
	public static function request( array $org, float $amount, string $note ) {
		$ok = self::check_buy( $org, $amount );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( $org['config']['overdue'] && Org_Bills::overdue( $org['id'] ) ) {
			return new \WP_Error( 'org', 'صورت‌حساب سررسیدگذشته دارید؛ اول آن را پرداخت کنید.' );
		}
		return self::locked(
			$org['id'],
			static function () use ( $org, $amount, $note ) {
				global $wpdb;
				$wait = (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount),0) FROM ' . DB::t( 'org_credit' ) . " WHERE org_id = %d AND status = 'pending'", $org['id'] ) ); // phpcs:ignore
				$left = Orgs::limit( $org, 'credit_line' ) - self::owed( $org['id'] ) - $wait;
				if ( $amount > $left + 0.01 ) {
					return new \WP_Error( 'org', 'از سقف اعتبار به حساب شما ' . Util::price( max( 0, $left ) ) . ' مانده است.' );
				}
				$auto = (bool) $org['config']['auto_ok'];
				$id   = self::add( $org['id'], $amount, 'account', 'ask-' . wp_generate_password( 16, false ), array( 'status' => $auto ? 'done' : 'pending', 'note' => $note ) );
				if ( $auto ) {
					self::announce( $org, $id, 'account', $amount );
				}
				Orgs::log( $org['id'], 'ask', Util::price( $amount ) );
				return $auto ? 1 : 0;
			}
		) ?? new \WP_Error( 'org', 'دوباره امتحان کنید.' );
	}

	/** The shop answers an on-account request. */
	public static function answer( int $id, bool $yes ): bool {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'org_credit' ) . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore
		$o = $r ? Orgs::get( (int) $r['org_id'] ) : null;
		if ( ! $o || ! $wpdb->update( DB::t( 'org_credit' ), array( 'status' => $yes ? 'done' : 'rejected', 'created_at' => Util::now() ), array( 'id' => $id, 'status' => 'pending' ) ) ) {
			return false;
		}
		if ( $yes ) {
			self::announce( $o, $id, 'account', (float) $r['amount'] );
		}
		Orgs::log( $o['id'], $yes ? 'accept' : 'reject', Util::price( $r['amount'] ) );
		return true;
	}

	/* ---------- dividing ---------- */

	/**
	 * Turn the manager's choice into amounts per person.
	 *
	 * @param array $plan to: all|dept|some, dept, mobiles[], mode: each|split|custom, amount, custom[mobile=>amount]
	 * @return array<string,float>|\WP_Error
	 */
	public static function plan( array $org, array $plan ) {
		$people = Orgs::members( $org, '', 'dept' === ( $plan['to'] ?? '' ) ? sanitize_text_field( (string) ( $plan['dept'] ?? '' ) ) : '', true );
		$rows   = array_column( $people, 'mobile', 'value' );
		if ( 'some' === ( $plan['to'] ?? '' ) ) {
			$rows = array_intersect_key( $rows, array_flip( array_map( 'strval', array_filter( (array) ( $plan['mobiles'] ?? array() ), 'is_scalar' ) ) ) );
		}
		$out    = array();
		$unit   = 10 ** wc_get_price_decimals();
		$amount = floor( Util::amount( $plan['amount'] ?? 0 ) * $unit ) / $unit;
		$mode   = $plan['mode'] ?? 'each';
		$n      = count( $rows );
		if ( 'custom' === $mode ) {
			foreach ( (array) ( $plan['custom'] ?? array() ) as $mobile => $v ) {
				$v = floor( Util::amount( $v ) * $unit ) / $unit;
				if ( isset( $rows[ $mobile ] ) && $v > 0 ) {
					$out[ (string) $mobile ] = $v;
				}
			}
		} elseif ( $n && $amount > 0 ) {
			$share = 'split' === $mode ? floor( $amount * $unit / $n ) / $unit : $amount;
			$out   = $share > 0 ? array_fill_keys( array_map( 'strval', array_keys( $rows ) ), $share ) : array();
		}
		return $out ?: new \WP_Error( 'org', $n ? 'مبلغ را وارد کنید.' : 'کسی انتخاب نشده است.' );
	}

	/** @param array<string,float> $rows @return int|\WP_Error batch id */
	public static function give( array $org, array $rows, string $note = '', bool $sms = false ) {
		if ( ! Wallet::own() ) {
			return new \WP_Error( 'org', 'کیف پول این فروشگاه در حال حاضر برای اعتبار سازمانی آماده نیست.' );
		}
		$total = array_sum( $rows );
		$bad   = self::over_limits( $org, $rows );
		if ( $bad ) {
			return new \WP_Error( 'org', $bad );
		}
		$free = null;
		// The money leaves the pool first; whatever could not be delivered comes back in on_batch().
		$id = self::locked(
			$org['id'],
			static function () use ( $org, $total, &$free ): string {
				$free = self::balance( $org['id'] );
				$key  = 'give-' . wp_generate_password( 16, false );
				return $free + 0.01 >= $total && self::add( $org['id'], -$total, 'give', $key ) ? $key : '';
			}
		);
		if ( ! $id ) {
			return new \WP_Error( 'org', null === $free ? 'دوباره امتحان کنید.' : 'اعتبار سازمان کافی نیست؛ ' . Util::price( $total ) . ' لازم است و ' . Util::price( max( 0, $free ) ) . ' دارید.' );
		}
		$batch = Wallet_Batch::start_org(
			$org,
			'add',
			$rows,
			$note ?: 'اعتبار ' . $org['name'],
			$sms,
			static function ( int $batch ) use ( $id, $note ): void {
				global $wpdb;
				$wpdb->update( DB::t( 'org_credit' ), array( 'batch_id' => $batch, 'note' => $note ), array( 'dedupe' => $id ) );
			}
		);
		Orgs::log( $org['id'], 'give', Util::num( count( $rows ) ) . ' نفر، ' . Util::price( $total ) );
		return $batch;
	}

	/**
	 * Undivided credit → one account's wallet, only to pay something at once. @return true|\WP_Error
	 */
	public static function spend( array $org, float $amount, int $uid, string $note ) {
		if ( ! Wallet::own() ) {
			return new \WP_Error( 'org', 'کیف پول این فروشگاه در حال حاضر برای اعتبار سازمانی آماده نیست.' );
		}
		$free = null;
		$key  = self::locked(
			$org['id'],
			static function () use ( $org, $amount, $note, &$free ): string {
				$free = self::balance( $org['id'] );
				$key  = 'spend-' . wp_generate_password( 16, false );
				return $free + 0.01 >= $amount && self::add( $org['id'], -$amount, 'give', $key, array( 'note' => $note ) ) ? $key : '';
			}
		);
		if ( ! $key ) {
			return new \WP_Error( 'org', null === $free ? 'دوباره امتحان کنید.' : 'اعتبار سازمان کافی نیست؛ ' . Util::price( $amount - max( 0, $free ) ) . ' کم دارید. اول اعتبار بخرید یا آنلاین بپردازید.' );
		}
		$moved = Wallet_Batch::org_single(
			$org,
			$uid,
			$amount,
			$note,
			static function ( int $batch ) use ( $key ): void {
				global $wpdb;
				$wpdb->update( DB::t( 'org_credit' ), array( 'batch_id' => $batch ), array( 'dedupe' => $key ) );
			}
		);
		return $moved + 0.01 >= $amount ? true : new \WP_Error( 'org', 'اعتبار جابه‌جا نشد. دوباره امتحان کنید.' );
	}

	/** The way back; on_batch() returns it to the pool. */
	public static function unspend( array $org, float $amount, int $uid, string $note ): void {
		Wallet_Batch::org_single( $org, $uid, -$amount, $note );
	}

	/** Reason why this division breaks a limit, or ''. */
	private static function over_limits( array $org, array $rows ): string {
		$cap   = Orgs::limit( $org, 'person' );
		$month = Orgs::limit( $org, 'person_month' );
		$all   = Orgs::limit( $org, 'give_month' );
		$from  = Orgs::bounds( Orgs::period() )[0];
		if ( $all ) {
			$left = $all + self::sum( $org['id'], "'give','take'", $from );
			if ( array_sum( $rows ) > $left + 0.01 ) {
				return 'سقف تقسیم این ماه پر می‌شود؛ تا ' . Util::price( max( 0, $left ) ) . ' دیگر می‌توانید تقسیم کنید.';
			}
		}
		$bad = array();
		if ( $cap || $month ) {
			$s = self::people( $org );
			$g = $month ? self::given( $org['id'], $from ) : array();
			foreach ( $rows as $mobile => $v ) {
				if ( ( $cap && ( $s[ $mobile ]['left'] ?? 0 ) + $v > $cap + 0.01 ) || ( $month && ( $g[ $mobile ] ?? 0 ) + $v > $month + 0.01 ) ) {
					$bad[] = Util::fa( $mobile );
				}
			}
		}
		return $bad ? 'این مبلغ برای ' . Util::num( count( $bad ) ) . ' نفر از سقف هر نفر می‌گذرد: ' . implode( '، ', array_slice( $bad, 0, 5 ) ) . ( count( $bad ) > 5 ? ' و …' : '' ) . '. ' . ( $cap ? 'سقف موجودی هر نفر ' . Util::price( $cap ) . ' است. ' : '' ) . ( $month ? 'سقف شارژ ماهانهٔ هر نفر ' . Util::price( $month ) . ' است.' : '' ) : '';
	}

	/** Net credit handed to each number since a moment. @return array<string,float> */
	private static function given( int $org, int $from ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT w.mobile, SUM(w.amount) s FROM ' . DB::t( 'wallet' ) . ' w JOIN ' . DB::t( 'wallet_batches' ) . " b ON b.id = w.batch_id WHERE b.org_id = %d AND b.op = 'add' AND w.status IN ('done','queued') AND w.created_at >= %s GROUP BY w.mobile", $org, Util::gmt( $from ) ) ) as $r ) { // phpcs:ignore
			$out[ (string) $r->mobile ] = (float) $r->s;
		}
		return $out;
	}

	/** Take unspent organization money back. @param array<string,float> $rows 0 = everything. @return int|\WP_Error */
	public static function take( array $org, array $rows, string $note = '' ) {
		$have = self::people( $org );
		$do   = array();
		foreach ( $rows as $mobile => $v ) {
			$left = (float) ( $have[ $mobile ]['left'] ?? 0 );
			$v    = $v > 0 ? min( $v, $left ) : $left;
			if ( $v > 0.009 ) {
				$do[ (string) $mobile ] = $v;
			}
		}
		if ( ! $do ) {
			return new \WP_Error( 'org', 'اعتبار خرج‌نشده‌ای برای پس گرفتن نیست.' );
		}
		$id = Wallet_Batch::start_org( $org, 'sub', $do, $note ?: 'برگشت اعتبار به ' . $org['name'], false );
		Orgs::log( $org['id'], 'take', Util::num( count( $do ) ) . ' نفر، ' . Util::price( array_sum( $do ) ) );
		return $id;
	}

	/** Pool change of a finished batch must mirror what really reached the wallets. */
	public static function on_batch( $record ): void {
		global $wpdb;
		$b = is_array( $record ) ? Wallet_Batch::get( (int) $record['id'] ) : null;
		if ( ! $b || ! (int) $b['org_id'] ) {
			return;
		}
		self::$walks = array();
		$booked      = (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount),0) FROM ' . DB::t( 'org_credit' ) . ' WHERE batch_id = %d', $b['id'] ) ); // phpcs:ignore
		$diff        = -(float) $b['own_total'] - $booked;
		if ( abs( $diff ) > 0.009 ) {
			self::add( (int) $b['org_id'], $diff, $diff > 0 ? 'take' : 'give', 'batch-' . $b['id'], array( 'batch_id' => $b['id'], 'note' => $b['note'] ) );
		}
	}

	/* ---------- whose money was spent ---------- */

	/**
	 * Follow one wallet from its first row: organization money goes out first, and a cancelled order gives
	 * it back in the same way.
	 *
	 * @param array[] $rows done rows, oldest first, with org_id of their batch
	 * @return array{left:array<int,float>,uses:array[]} money left per organization, and every use of it
	 */
	private static function walk( array $rows ): array {
		$left   = array();
		$other  = 0.0;
		$orders = array();
		$uses   = array();
		foreach ( $rows as $r ) {
			$a   = (float) $r['amount'];
			$org = (int) $r['org_id'];
			if ( in_array( $r['type'], array( 'charge', 'deduct', 'move' ), true ) ) {
				if ( $org ) {
					$left[ $org ] = max( 0.0, ( $left[ $org ] ?? 0 ) + $a );
					continue;
				}
				$other += $a;
				if ( $other < 0 ) { // The shop took more than its own share.
					foreach ( $left as $id => $v ) {
						$x            = min( $v, -$other );
						$left[ $id ] -= $x;
						$other       += $x;
					}
					$other = max( 0.0, $other );
				}
				continue;
			}
			$oid = (int) $r['order_id'];
			if ( $a < 0 ) {
				$need = -$a;
				$caps = '' !== ( $r['caps'] ?? '' ) ? (array) json_decode( $r['caps'], true ) : array();
				if ( $caps ) { // Money that may only buy some categories never pays for the rest of the cart.
					$free = $need - $other;
					foreach ( $left as $id => $v ) {
						$free -= isset( $caps[ $id ] ) ? min( $v, $caps[ $id ] ) : $v;
					}
					$caps = $free > 0.01 ? array() : $caps; // Rules changed since; follow the plain order.
				}
				foreach ( $left as $id => $v ) {
					$x = min( $v, $need, $caps[ $id ] ?? $need );
					if ( $x > 0 ) {
						$left[ $id ]           -= $x;
						$need                  -= $x;
						$orders[ $oid ][ $id ]  = ( $orders[ $oid ][ $id ] ?? 0 ) + $x;
						$uses[]                 = array( 'org' => $id, 'order' => $oid, 'amount' => $x, 'ts' => Util::ts( $r['updated_at'] ) );
					}
				}
				$other = max( 0.0, $other - $need );
			} else {
				foreach ( $orders[ $oid ] ?? array() as $id => $v ) {
					$x = min( $v, $a );
					if ( $x > 0 ) {
						$left[ $id ]            = ( $left[ $id ] ?? 0 ) + $x;
						$orders[ $oid ][ $id ] -= $x;
						$a                     -= $x;
						$uses[]                 = array( 'org' => $id, 'order' => $oid, 'amount' => -$x, 'ts' => Util::ts( $r['updated_at'] ) );
					}
				}
				$other += $a;
			}
		}
		return array( 'left' => $left, 'uses' => $uses );
	}

	/** Unspent money of organizations with category rules in this account's wallet. @return array<int,float> */
	public static function restricted_money( int $uid ): array {
		$out = array();
		foreach ( Orgs::all() as $org ) {
			$left = Orgs::restricted( $org ) ? self::held_by( Wallet::holder( $uid ), $org['id'] ) : 0.0;
			if ( $left > 0 ) {
				$out[ $org['id'] ] = $left;
			}
		}
		return $out;
	}

	/** Organization money still in one wallet (money waiting in an unpaid order is not free). */
	public static function held_by( string $holder, int $org ): float {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT w.type, w.amount, w.order_id, w.caps, w.updated_at, COALESCE(b.org_id,0) org_id FROM ' . DB::t( 'wallet' ) . ' w LEFT JOIN ' . DB::t( 'wallet_batches' ) . ' b ON b.id = w.batch_id WHERE ' . Wallet::where( $holder ) . ' AND w.' . "status = 'done' ORDER BY w.id", ARRAY_A ); // phpcs:ignore
		return self::walk( (array) $rows )['left'][ $org ] ?? 0.0;
	}

	/**
	 * Everybody who ever got this organization's money.
	 *
	 * @return array<string,array{given:float,left:float,used:float,uses:array[]}> by mobile
	 */
	public static function people( array $org ): array {
		global $wpdb;
		$id = $org['id'];
		if ( isset( self::$walks[ $id ] ) ) {
			return self::$walks[ $id ];
		}
		$w    = DB::t( 'wallet' );
		$b    = DB::t( 'wallet_batches' );
		$out  = array();
		$keys = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT x.user_id, x.mobile, SUM(x.amount) s FROM $w x JOIN $b y ON y.id = x.batch_id WHERE y.org_id = %d AND x.status = 'done' GROUP BY x.user_id, x.mobile", $id ), ARRAY_A ) as $r ) { // phpcs:ignore
			$holder = Wallet::holder( (int) $r['user_id'], $r['mobile'] );
			// One account can have received money on an old and a new number: count its wallet once.
			$m                  = $keys[ $holder ] ?? (string) $r['mobile'];
			$keys[ $holder ]    = $m;
			$out[ $m ]        ??= array( 'given' => 0.0, 'left' => 0.0, 'used' => 0.0, 'uses' => array() );
			$out[ $m ]['given'] += (float) $r['s'];
		}
		foreach ( array_chunk( array_keys( $keys ), 300 ) as $chunk ) {
			$or = array();
			foreach ( array_map( 'strval', $chunk ) as $h ) {
				$or[] = '(' . str_replace( array( 'user_id', 'mobile' ), array( 'x.user_id', 'x.mobile' ), Wallet::where( $h ) ) . ')';
			}
			$by = array();
			foreach ( (array) $wpdb->get_results( "SELECT x.user_id, x.mobile, x.type, x.amount, x.order_id, x.caps, x.updated_at, COALESCE(y.org_id,0) org_id FROM $w x LEFT JOIN $b y ON y.id = x.batch_id WHERE x.status = 'done' AND (" . implode( ' OR ', $or ) . ') ORDER BY x.id', ARRAY_A ) as $r ) { // phpcs:ignore
				$by[ Wallet::holder( (int) $r['user_id'], $r['mobile'] ) ][] = $r;
			}
			foreach ( $by as $h => $rows ) {
				$walk = self::walk( $rows );
				$m    = $keys[ $h ];
				$uses = array_values( array_filter( $walk['uses'], static fn( $u ) => $u['org'] === $id ) );
				$out[ $m ]['left'] += $walk['left'][ $id ] ?? 0;
				$out[ $m ]['used'] += array_sum( array_column( $uses, 'amount' ) );
				$out[ $m ]['uses']  = array_merge( $out[ $m ]['uses'], $uses );
			}
		}
		self::$walks[ $id ] = $out;
		return $out;
	}

	public static function forget(): void {
		self::$walks = array();
	}

	/** Every use inside a time range, newest first. @return array[] */
	public static function uses( array $org, int $from = 0, int $to = 0 ): array {
		$out = array();
		foreach ( self::people( $org ) as $mobile => $p ) {
			foreach ( $p['uses'] as $u ) {
				if ( $u['ts'] >= $from && ( ! $to || $u['ts'] < $to ) ) {
					$out[] = $u + array( 'mobile' => (string) $mobile );
				}
			}
		}
		usort( $out, static fn( $a, $b ) => $b['ts'] <=> $a['ts'] );
		return $out;
	}

	/** On-account credit that belongs on the next bill, for everything before $to. */
	public static function billable( array $org, int $to ): float {
		global $wpdb;
		$account = self::sum( $org['id'], "'account'", 0, $to );
		if ( 'use' === $org['config']['billing'] ) {
			$used    = array_sum( array_column( self::uses( $org, 0, $to ), 'amount' ) );
			$account = min( $account, max( 0.0, $used - self::sum( $org['id'], self::PREPAID, 0, $to ) ) );
		}
		$billed = (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(credit_amount),0) FROM ' . DB::t( 'org_bills' ) . " WHERE org_id = %d AND status <> 'void'", $org['id'] ) ); // phpcs:ignore
		return round( $account - $billed, 4 );
	}
}
