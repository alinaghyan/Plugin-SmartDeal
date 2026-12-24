<?php
/**
 * One row per real person (account, or guest identified by mobile/email) with purchase totals.
 * Kept in sync by hooks; the first import runs in the background.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Customers {
	public const SYNC_HOOK    = 'smartdeal_sync';
	public const CONSENT_META = 'smartdeal_consent';

	public static function init(): void {
		add_action( 'user_register', array( self::class, 'sync_user' ), 50 );
		add_action( 'profile_update', array( self::class, 'sync_user' ), 50 );
		add_action( 'woocommerce_created_customer', array( self::class, 'sync_user' ), 50 );
		add_action( 'woocommerce_customer_save_address', array( self::class, 'sync_user' ), 50 );
		add_action( 'woocommerce_save_account_details', array( self::class, 'sync_user' ), 50 );
		add_action( 'smswt_customer_registered', array( self::class, 'sync_user' ), 50 );
		add_action( 'deleted_user', array( self::class, 'forget_user' ) );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_order' ), 20 );
		add_action( 'woocommerce_order_refunded', array( self::class, 'on_order' ), 20 );
		add_action( 'woocommerce_delete_order', array( self::class, 'forget_order' ) );
		add_action( 'woocommerce_trash_order', array( self::class, 'forget_order' ) );
		add_action( 'woocommerce_untrash_order', array( self::class, 'on_order' ) );
		add_action( self::SYNC_HOOK, array( self::class, 'sync_batch' ) );
		add_action( 'init', array( self::class, 'ensure_sync' ), 30 );
	}

	/* ---------- lookup ---------- */

	/** Stable identity used for "once per person": mobile first, because one person may own several accounts. */
	public static function key( array $p ): string {
		if ( ! empty( $p['mobile'] ) ) {
			return 'm' . $p['mobile'];
		}
		if ( ! empty( $p['user_id'] ) ) {
			return 'u' . (int) $p['user_id'];
		}
		if ( ! empty( $p['email'] ) ) {
			return 'e' . $p['email'];
		}
		return empty( $p['visitor'] ) ? '' : 'v' . $p['visitor'];
	}

	public static function user_mobile( int $user_id ): string {
		foreach ( array( '_smswt_login_mobile', 'malidev_mobile', 'billing_phone', 'digits_phone', 'digits_phone_no' ) as $key ) {
			$m = Util::mobile( get_user_meta( $user_id, $key, true ) );
			if ( '' !== $m ) {
				return $m;
			}
		}
		$user = get_userdata( $user_id );
		return $user ? Util::mobile( $user->user_login ) : '';
	}

	/**
	 * Mobile proven by an SMS login. A billing phone can be edited to anybody's number, so it must never
	 * be enough to see or receive somebody's codes.
	 */
	public static function verified_mobile( int $user_id ): string {
		$m = '';
		foreach ( array( '_smswt_login_mobile', 'malidev_mobile', 'digits_phone', 'digits_phone_no' ) as $key ) {
			$m = $m ?: Util::mobile( get_user_meta( $user_id, $key, true ) );
		}
		return (string) apply_filters( 'smartdeal_verified_mobile', $m, $user_id );
	}

	/** Contact card of an account. */
	public static function person( int $user_id ): array {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return array();
		}
		return array(
			'user_id'    => $user_id,
			'mobile'     => self::user_mobile( $user_id ),
			'email'      => Util::email( get_user_meta( $user_id, 'billing_email', true ) ) ?: Util::email( $user->user_email ),
			'first_name' => (string) ( $user->first_name ?: get_user_meta( $user_id, 'billing_first_name', true ) ),
			'last_name'  => (string) ( $user->last_name ?: get_user_meta( $user_id, 'billing_last_name', true ) ),
		);
	}

	/** Row for a person, matching account → mobile → email. */
	public static function find( int $user_id, string $mobile = '', string $email = '' ): ?array {
		global $wpdb;
		$t = DB::t( 'customers' );
		if ( $user_id ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE user_id = %d LIMIT 1", $user_id ), ARRAY_A );
			if ( $row ) {
				return $row;
			}
		}
		foreach ( array( 'mobile' => $mobile, 'email' => $email ) as $col => $value ) {
			if ( '' === $value ) {
				continue;
			}
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE $col = %s ORDER BY orders DESC, user_id DESC LIMIT 1", $value ), ARRAY_A );
			// Never hand one account's row to a different account.
			if ( $row && ( ! $user_id || ! (int) $row['user_id'] ) ) {
				return $row;
			}
		}
		return null;
	}

	/** Paid orders of the person behind any of these identifiers (several accounts, one mobile). */
	public static function paid_orders( int $user_id, string $mobile = '', string $email = '' ): int {
		global $wpdb;
		$where = array();
		if ( $user_id ) {
			$where[] = $wpdb->prepare( 'user_id = %d', $user_id );
		}
		if ( '' !== $mobile ) {
			$where[] = $wpdb->prepare( 'mobile = %s', $mobile );
		}
		if ( '' !== $email ) {
			$where[] = $wpdb->prepare( 'email = %s', $email );
		}
		return $where ? (int) $wpdb->get_var( 'SELECT SUM(orders) FROM ' . DB::t( 'customers' ) . ' WHERE ' . implode( ' OR ', $where ) ) : 0; // phpcs:ignore
	}

	private static function upsert( array $data ): int {
		global $wpdb;
		$t   = DB::t( 'customers' );
		$uid = (int) ( $data['user_id'] ?? 0 );
		$row = self::find( $uid, (string) ( $data['mobile'] ?? '' ), (string) ( $data['email'] ?? '' ) );
		if ( ! $row ) {
			if ( ! $uid && empty( $data['mobile'] ) && empty( $data['email'] ) ) {
				return 0;
			}
			$wpdb->insert( $t, $data );
			return (int) $wpdb->insert_id;
		}
		// Keep known values when the new source has nothing better; a guest order never renames an account.
		$owned = (int) $row['user_id'] && ! $uid;
		foreach ( $data as $k => $v ) {
			if ( null === $v || '' === $v || ( $owned && '' !== (string) $row[ $k ] ) ) {
				unset( $data[ $k ] );
			}
		}
		if ( $owned ) {
			unset( $data['user_id'] );
		}
		if ( $data ) {
			$wpdb->update( $t, $data, array( 'id' => $row['id'] ) );
		}
		return (int) $row['id'];
	}

	/* ---------- sync ---------- */

	public static function sync_user( $user_id ): void {
		global $wpdb;
		$user_id = (int) $user_id;
		$p       = self::person( $user_id );
		$user    = get_userdata( $user_id );
		if ( ! $p || user_can( $user_id, 'edit_posts' ) && ! user_can( $user_id, 'customer' ) && ! wc_get_customer_order_count( $user_id ) ) {
			return; // Staff accounts are not customers until they buy.
		}
		$birth = Account::birth_date( $user_id );
		$id    = self::upsert(
			array_merge(
				$p,
				array(
					'state'         => (string) get_user_meta( $user_id, 'billing_state', true ),
					'city'          => Util::text( (string) get_user_meta( $user_id, 'billing_city', true ) ),
					'registered_at' => $user->user_registered,
				)
			)
		);
		if ( ! $id ) {
			return;
		}
		$wpdb->update(
			DB::t( 'customers' ),
			array(
				'birth_date' => $birth ?: null,
				'birth_md'   => $birth ? self::md( $birth ) : 0,
				'consent'    => get_user_meta( $user_id, self::CONSENT_META, true ) ? 1 : 0,
			),
			array( 'id' => $id )
		);
		self::absorb_guest( $id, $user_id, (string) $p['mobile'] );
		Lists::attach_user( $user_id, $p );
	}

	/** Jalali month*100+day of a Gregorian «Y-m-d». */
	public static function md( string $gregorian ): int {
		[ , $m, $d ] = Jalali::from_gregorian( ...array_map( 'intval', explode( '-', $gregorian ) ) );
		return $m * 100 + $d;
	}

	/** Orders placed as a guest with this mobile belong to the account that now owns it. */
	private static function absorb_guest( int $id, int $user_id, string $mobile ): void {
		global $wpdb;
		if ( '' === $mobile ) {
			return;
		}
		$t      = DB::t( 'customers' );
		$guests = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $t WHERE mobile = %s AND user_id = 0 AND id <> %d", $mobile, $id ) );
		foreach ( $guests as $guest ) {
			$wpdb->update( DB::t( 'orders' ), array( 'customer_id' => $id ), array( 'customer_id' => $guest ) );
			$wpdb->update( DB::t( 'order_items' ), array( 'customer_id' => $id ), array( 'customer_id' => $guest ) );
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT blocked FROM $t WHERE id = %d", $guest ) ) ) {
				$wpdb->update( $t, array( 'blocked' => 1 ), array( 'id' => $id ) );
			}
			$wpdb->delete( $t, array( 'id' => $guest ) );
		}
		if ( $guests ) {
			self::totals( $id );
		}
	}

	public static function forget_user( $user_id ): void {
		global $wpdb;
		$wpdb->update( DB::t( 'customers' ), array( 'user_id' => 0 ), array( 'user_id' => (int) $user_id ) );
	}

	public static function on_order( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order && 'shop_order' === $order->get_type() ) {
			self::sync_order( $order, true );
			Coupons::record_order( $order );
			if ( $order->has_status( wc_get_is_paid_statuses() ) ) {
				Abuse::check( $order );
			}
		}
	}

	public static function sync_order( \WC_Order $order, bool $live = false ): void {
		global $wpdb;
		if ( Orgs::is_money_order( $order ) || ! $order->has_status( wc_get_is_paid_statuses() ) ) {
			self::forget_order( $order->get_id() );
			return;
		}
		$uid    = (int) $order->get_customer_id();
		$mobile = Util::mobile( $order->get_billing_phone() );
		if ( $uid && ! $mobile ) {
			$mobile = self::user_mobile( $uid );
		}
		$id = self::upsert(
			array(
				'user_id'    => $uid,
				'mobile'     => $mobile,
				'email'      => Util::email( $order->get_billing_email() ),
				'first_name' => $order->get_billing_first_name(),
				'last_name'  => $order->get_billing_last_name(),
				'state'      => $order->get_billing_state(),
				'city'       => Util::text( $order->get_billing_city() ),
			)
		);
		if ( ! $id ) {
			return;
		}
		$paid  = $order->get_date_paid() ?: $order->get_date_created();
		$total = max( 0, Wallet::gross( $order ) - (float) $order->get_total_refunded() );
		$old   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT customer_id FROM ' . DB::t( 'orders' ) . ' WHERE order_id = %d', $order->get_id() ) ); // phpcs:ignore
		$wpdb->replace( DB::t( 'orders' ), array( 'order_id' => $order->get_id(), 'customer_id' => $id, 'total' => $total, 'profit' => Shield::profit( $order, $live ), 'paid_at' => Util::gmt( $paid ? $paid->getTimestamp() : time() ) ) + Abuse::traces( $order ) );
		$wpdb->delete( DB::t( 'order_items' ), array( 'order_id' => $order->get_id() ) );
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product && $item->get_product_id() ) {
				$wpdb->insert( DB::t( 'order_items' ), array( 'order_id' => $order->get_id(), 'customer_id' => $id, 'product_id' => $item->get_product_id(), 'variation_id' => $item->get_variation_id(), 'qty' => $item->get_quantity() ) );
			}
		}
		if ( $old && $old !== $id ) {
			self::totals( $old );
		}
		self::totals( $id );
	}

	public static function forget_order( $order_id ): void {
		global $wpdb;
		$cid = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT customer_id FROM ' . DB::t( 'orders' ) . ' WHERE order_id = %d', (int) $order_id ) ); // phpcs:ignore
		if ( ! $cid ) {
			return;
		}
		$wpdb->delete( DB::t( 'orders' ), array( 'order_id' => (int) $order_id ) );
		$wpdb->delete( DB::t( 'order_items' ), array( 'order_id' => (int) $order_id ) );
		self::totals( $cid );
	}

	private static function totals( int $id ): void {
		global $wpdb;
		$o   = DB::t( 'orders' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, COALESCE(SUM(total),0) s, MIN(paid_at) f, MAX(paid_at) l FROM $o WHERE customer_id = %d", $id ), ARRAY_A );
		$wpdb->update(
			DB::t( 'customers' ),
			array(
				'orders'      => $row['n'],
				'spent'       => $row['s'],
				'first_order' => $row['f'],
				'last_order'  => $row['l'],
				'last_total'  => (float) $wpdb->get_var( $wpdb->prepare( "SELECT total FROM $o WHERE customer_id = %d ORDER BY paid_at DESC, order_id DESC LIMIT 1", $id ) ),
			),
			array( 'id' => $id )
		);
	}

	/* ---------- first import ---------- */

	public static function syncing(): bool {
		return is_array( get_option( 'smartdeal_sync' ) );
	}

	public static function ensure_sync(): void {
		if ( self::syncing() && function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::SYNC_HOOK ) ) {
			as_schedule_single_action( time() + 5, self::SYNC_HOOK, array(), Runner::GROUP, true );
		}
	}

	public static function restart_sync(): void {
		update_option( 'smartdeal_sync', array( 'stage' => 'users', 'cursor' => 0 ), false );
	}

	public static function sync_batch(): void {
		global $wpdb;
		$s = get_option( 'smartdeal_sync' );
		if ( ! is_array( $s ) ) {
			return;
		}
		$limit = 100;
		if ( 'users' === $s['stage'] ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID > %d ORDER BY ID LIMIT %d", $s['cursor'], $limit ) );
			foreach ( $ids as $id ) {
				self::sync_user( (int) $id );
			}
			$s = count( $ids ) < $limit ? array( 'stage' => 'orders', 'cursor' => 1 ) : array( 'stage' => 'users', 'cursor' => (int) end( $ids ) );
		} else {
			$orders = wc_get_orders( array( 'type' => 'shop_order', 'status' => wc_get_is_paid_statuses(), 'limit' => $limit, 'page' => max( 1, (int) $s['cursor'] ), 'orderby' => 'ID', 'order' => 'ASC' ) );
			foreach ( $orders as $order ) {
				self::sync_order( $order );
			}
			if ( count( $orders ) < $limit ) {
				update_option( 'smartdeal_sync', 'done', false );
				return;
			}
			++$s['cursor'];
		}
		update_option( 'smartdeal_sync', $s, false );
		as_schedule_single_action( time() + 2, self::SYNC_HOOK, array(), Runner::GROUP );
	}
}
