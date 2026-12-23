<?php
/**
 * Buying from salary: the organization's staff pay an order in monthly parts that their employer withholds
 * and settles with the shop on the monthly bill.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Org_Salary {
	public const GATEWAY = 'smartdeal_salary';
	public const STATUS  = array( 'wait' => 'در انتظار تأیید سازمان', 'open' => 'در نوبت کسر', 'billed' => 'در صورت‌حساب', 'paid' => 'تسویه شد', 'void' => 'لغو شد' );
	private const LIVE   = "'wait','open','billed'";

	public static function init(): void {
		if ( ! Orgs::on() ) {
			add_action( 'woocommerce_order_status_changed', array( self::class, 'on_status' ), 27 );
			add_action( 'woocommerce_order_refunded', array( self::class, 'on_status' ), 27 );
			return; // Existing debts still follow their orders; no new purchases.
		}
		add_filter( 'woocommerce_payment_gateways', static function ( $list ) {
			$list[] = Salary_Gateway::class;
			return $list;
		} );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_status' ), 27 );
		add_action( 'woocommerce_order_refunded', array( self::class, 'on_status' ), 27 );
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ): void {
				$registry->register( new Salary_Block() );
			}
		);
	}

	/* ---------- what is allowed ---------- */

	/** Debt of a person to one organization. */
	public static function debt( int $org, string $mobile = '' ): float {
		global $wpdb;
		$w = '' !== $mobile ? $wpdb->prepare( ' AND mobile = %s', $mobile ) : '';
		return (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount),0) FROM ' . DB::t( 'org_dues' ) . ' WHERE org_id = %d AND status IN (' . self::LIVE . ')', $org ) . $w ); // phpcs:ignore
	}

	public static function cap( array $org, array $member ): float {
		return (float) $member['salary_cap'] >= 0 ? (float) $member['salary_cap'] : Orgs::limit( $org, 'salary_person' );
	}

	/** @return array{org:array,member:array,left:float,parts:int}|null best offer for this account, whatever the order costs */
	public static function offer( int $user_id ): ?array {
		$best = null;
		foreach ( Orgs::of_employee( $user_id ) as $e ) {
			$org = $e['org'];
			if ( ! $org['config']['salary_on'] || ( 'sms' === Consent::mode( $org ) && ! Sms::ready() ) || ( $org['config']['overdue'] && Org_Bills::overdue( $org['id'] ) ) ) {
				continue;
			}
			$left  = self::cap( $org, $e['member'] ) - self::debt( $org['id'], $e['member']['mobile'] );
			$total = Orgs::limit( $org, 'salary_total' );
			$one   = Orgs::limit( $org, 'salary_order' );
			$left  = $total ? min( $left, $total - self::debt( $org['id'] ) ) : $left;
			$left  = $one ? min( $left, $one ) : $left;
			if ( $left > 0 && ( ! $best || $left > $best['left'] ) ) {
				$best = $e + array( 'left' => $left, 'parts' => max( 1, (int) Orgs::limit( $org, 'parts' ) ) );
			}
		}
		return $best;
	}

	/* ---------- an order ---------- */

	/** @return true|\WP_Error */
	public static function charge( \WC_Order $order, int $parts, array $sign = array() ) {
		$uid   = (int) $order->get_customer_id();
		$total = (float) $order->get_total();
		$offer = $uid && get_current_user_id() === $uid ? self::offer( $uid ) : null;
		$fail  = new \WP_Error( 'salary', 'سقف خرید از حقوق شما برای این سفارش کافی نیست. روش پرداخت دیگری انتخاب کنید.' );
		if ( ! $offer || $total <= 0 || Orgs::is_money_order( $order ) ) {
			return $fail;
		}
		$org   = $offer['org'];
		foreach ( Orgs::restricted( $org ) ? $order->get_items() : array() as $item ) {
			if ( ! Orgs::allows( $org, (int) $item->get_product_id() ) ) {
				return new \WP_Error( 'salary', '«' . $item->get_name() . '» را نمی‌شود از حقوق خرید. آن را از سبد بردارید یا روش پرداخت دیگری انتخاب کنید.' );
			}
		}
		$signed = Consent::check( $org, $uid, $total, $sign );
		if ( is_wp_error( $signed ) ) {
			return $signed;
		}
		$parts = min( $offer['parts'], max( 1, $parts ) );
		$ok    = Org_Credit::locked(
			$org['id'],
			static function () use ( $order, $uid, $total, $org, $parts, $offer ): bool {
				global $wpdb;
				$now = self::offer( $uid ); // Again, now that nobody else can add debt.
				if ( ! $now || $now['org']['id'] !== $org['id'] || $total > $now['left'] + 0.01 ) {
					return false;
				}
				// The customer may retry the same order.
				$wpdb->delete( DB::t( 'org_dues' ), array( 'order_id' => $order->get_id(), 'status' => 'wait' ) );
				$unit  = 10 ** wc_get_price_decimals();
				$each  = floor( $total * $unit / $parts ) / $unit;
				$late  = (int) ( Util::is_jalali() ? Jalali::parts()[2] : Util::raw_date( 'j', time() ) ) > (int) $org['config']['salary_day'] ? 1 : 0;
				for ( $i = 1; $i <= $parts; $i++ ) {
					$wpdb->insert(
						DB::t( 'org_dues' ),
						array(
							'org_id'     => $org['id'],
							'mobile'     => $offer['member']['mobile'],
							'user_id'    => $uid,
							'order_id'   => $order->get_id(),
							'n'          => $i,
							'parts'      => $parts,
							'amount'     => 1 === $i ? $total - $each * ( $parts - 1 ) : $each,
							'period'     => Orgs::period( null, $late + $i - 1 ),
							'status'     => 'wait',
							'created_at' => Util::now(),
						)
					);
				}
				return true;
			}
		);
		if ( ! $ok ) {
			return $fail;
		}
		Consent::store( $order, $offer, $parts );
		$order->update_meta_data( '_smartdeal_salary_org', $org['id'] );
		$order->update_meta_data( '_smartdeal_salary_parts', $parts );
		$order->save();
		if ( $org['config']['salary_ok'] ) {
			$order->update_status( 'on-hold', 'در انتظار تأیید ' . $org['name'] . ' برای کسر از حقوق (' . Util::num( $parts ) . ' قسط).' );
			Org_Bills::tell_managers( $org, 'approve', 'یک خرید از حقوق به مبلغ ' . Util::price( $total ) . ' منتظر تأیید شماست.' );
		} else {
			self::accept( $order );
		}
		return true;
	}

	/** Debts of a waiting order become real and the shop may ship it. */
	public static function accept( \WC_Order $order ): bool {
		global $wpdb;
		$n = (int) $wpdb->update( DB::t( 'org_dues' ), array( 'status' => 'open' ), array( 'order_id' => $order->get_id(), 'status' => 'wait' ) );
		if ( ! $n ) {
			return false;
		}
		$org = Orgs::get( (int) $order->get_meta( '_smartdeal_salary_org' ) );
		Orgs::event( $org, 'salary-' . $order->get_id(), 'salary', self::of_order( $order->get_id() ), array( 'order_id' => $order->get_id() ) );
		$order->add_order_note( 'کسر از حقوق تأیید شد: ' . $org['name'] );
		if ( ! $order->is_paid() ) {
			$order->payment_complete();
		}
		return true;
	}

	/** @return true|\WP_Error */
	public static function decide( array $org, int $order_id, bool $yes ) {
		global $wpdb;
		$order = wc_get_order( $order_id );
		$own   = $order instanceof \WC_Order && $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . DB::t( 'org_dues' ) . " WHERE order_id = %d AND org_id = %d AND status = 'wait' LIMIT 1", $order_id, $org['id'] ) ); // phpcs:ignore
		if ( ! $own || ! $order->has_status( array( 'on-hold', 'pending' ) ) ) {
			return new \WP_Error( 'org', 'این درخواست پیدا نشد یا قبلاً پاسخ داده شده است.' );
		}
		if ( $yes ) {
			self::accept( $order );
		} else {
			$order->update_status( 'cancelled', 'سازمان کسر از حقوق را رد کرد.' );
		}
		Orgs::log( $org['id'], $yes ? 'salary_yes' : 'salary_no', 'سفارش ' . $order->get_order_number() );
		return true;
	}

	public static function of_order( int $order_id ): float {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount),0) FROM ' . DB::t( 'org_dues' ) . " WHERE order_id = %d AND status <> 'void'", $order_id ) ); // phpcs:ignore
	}

	/** Keep the debt equal to what the order is still worth. */
	public static function on_status( $order_id ): void {
		global $wpdb;
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! $order->get_meta( '_smartdeal_salary_org' ) ) {
			return;
		}
		$t    = DB::t( 'org_dues' );
		$dead = $order->has_status( array( 'cancelled', 'refunded', 'failed' ) );
		if ( self::GATEWAY !== $order->get_payment_method() ) {
			return; // Paid in another way before anything was withheld.
		}
		if ( $order->is_paid() ) {
			self::accept( $order ); // The shop released it by hand.
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE order_id = %d AND status <> 'void' ORDER BY n DESC, id DESC", $order_id ), ARRAY_A ); // phpcs:ignore
		if ( ! $rows ) {
			return;
		}
		$want  = $dead ? 0.0 : max( 0.0, (float) $order->get_total() - (float) $order->get_total_refunded() );
		$cut   = array_sum( array_column( $rows, 'amount' ) ) - $want;
		$real  = in_array( $rows[0]['status'], array( 'open', 'billed', 'paid' ), true );
		$total = $cut;
		if ( $cut < 0.01 ) {
			return;
		}
		foreach ( $rows as $r ) { // Last parts disappear first.
			if ( $cut > 0.009 && in_array( $r['status'], array( 'wait', 'open' ), true ) && (float) $r['amount'] > 0 ) {
				$x    = min( $cut, (float) $r['amount'] );
				$rest = (float) $r['amount'] - $x;
				$wpdb->update( $t, $rest > 0.009 ? array( 'amount' => $rest ) : array( 'status' => 'void' ), array( 'id' => $r['id'] ) );
				$cut -= $x;
			}
		}
		$org = Orgs::get( (int) $rows[0]['org_id'] );
		if ( $cut > 0.009 ) { // Already billed: the next bill gives it back.
			$wpdb->insert( $t, array( 'org_id' => $org['id'], 'mobile' => $rows[0]['mobile'], 'user_id' => $rows[0]['user_id'], 'order_id' => $order_id, 'n' => 0, 'parts' => $rows[0]['parts'], 'amount' => -$cut, 'period' => Orgs::period(), 'status' => 'open', 'created_at' => Util::now() ) );
		}
		if ( $real ) {
			Orgs::event( $org, 'salary-back-' . $order_id . '-' . count( $order->get_refunds() ) . ( $dead ? 'x' : '' ), 'salary_back', $total, array( 'order_id' => (int) $order_id ) );
		}
	}

	/** Somebody leaves: waiting purchases are cancelled, all later parts move to the next bill. @return array{moved:float,cancelled:int} */
	public static function leave( array $org, string $mobile ): array {
		global $wpdb;
		$out = array( 'moved' => 0.0, 'cancelled' => 0 );
		foreach ( self::waiting( $org['id'] ) as $w ) {
			if ( $w['mobile'] === $mobile && true === self::decide( $org, (int) $w['order_id'], false ) ) {
				++$out['cancelled'];
			}
		}
		$t            = DB::t( 'org_dues' );
		$now          = Orgs::period();
		$out['moved'] = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM $t WHERE org_id = %d AND mobile = %s AND status = 'open' AND period > %s", $org['id'], $mobile, $now ) ); // phpcs:ignore
		$wpdb->query( $wpdb->prepare( "UPDATE $t SET period = %s WHERE org_id = %d AND mobile = %s AND status = 'open' AND period > %s", $now, $org['id'], $mobile, $now ) ); // phpcs:ignore
		if ( $out['moved'] > 0 ) {
			Orgs::log( $org['id'], 'settle', Util::fa( $mobile ) . '، ' . Util::price( $out['moved'] ) );
		}
		return $out;
	}

	/* ---------- lists ---------- */

	/** @return array[] */
	public static function dues( int $org, string $where = '1=1' ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT d.* FROM ' . DB::t( 'org_dues' ) . ' d WHERE d.org_id = %d', $org ) . " AND $where ORDER BY d.period, d.id LIMIT 20000", ARRAY_A ); // phpcs:ignore
	}

	/** Waiting purchases, one row per order. @return array[] */
	public static function waiting( int $org ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT order_id, mobile, MAX(parts) parts, SUM(amount) total, MIN(created_at) created_at FROM ' . DB::t( 'org_dues' ) . " WHERE org_id = %d AND status = 'wait' GROUP BY order_id, mobile ORDER BY order_id", $org ), ARRAY_A ); // phpcs:ignore
	}

	/** @return array[] of one customer */
	public static function mine( int $user_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'org_dues' ) . " WHERE user_id = %d AND status <> 'void' ORDER BY order_id DESC, id LIMIT 60", $user_id ), ARRAY_A ); // phpcs:ignore
	}
}
