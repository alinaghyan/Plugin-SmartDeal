<?php
/**
 * Signs that one person collects discounts with several accounts. It only points; the shop decides.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Abuse {
	public const KINDS  = array( 'post' => 'یک کد پستی، چند حساب', 'addr' => 'یک نشانی، چند حساب', 'dev' => 'یک گوشی یا کامپیوتر، چند حساب', 'refer' => 'معرفی خودش با حساب دیگر' );
	public const STATUS = array( 'new' => 'بررسی نشده', 'ok' => 'مشکلی نبود', 'blocked' => 'تخفیف بسته شد' );
	private const COOKIE = 'smartdeal_dev';
	private const META   = '_smartdeal_dev';
	/** Codes meant for somebody's first purchase, or for one visitor. */
	private const ONCE = array( 'welcome', 'referral_friend', 'popup' );

	/** @var array<string,bool> */
	private static array $blocked = array();

	public static function init(): void {
		add_action( 'template_redirect', array( self::class, 'cookie' ), 2 );
		add_action( 'woocommerce_checkout_create_order', array( self::class, 'stamp' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( self::class, 'stamp' ) );
	}

	/** A random number of this browser, only on the checkout page. */
	public static function cookie(): void {
		if ( ! Util::get( 'abuse_on' ) || ! function_exists( 'is_checkout' ) || ! is_checkout() || isset( $_COOKIE[ self::COOKIE ] ) || headers_sent() ) {
			return;
		}
		$id = strtolower( wp_generate_password( 24, false ) );
		setcookie( self::COOKIE, $id, array( 'expires' => time() + YEAR_IN_SECONDS, 'path' => COOKIEPATH ?: '/', 'domain' => (string) COOKIE_DOMAIN, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		$_COOKIE[ self::COOKIE ] = $id;
	}

	public static function stamp( $order ): void {
		$id = isset( $_COOKIE[ self::COOKIE ] ) && is_string( $_COOKIE[ self::COOKIE ] ) ? sanitize_key( $_COOKIE[ self::COOKIE ] ) : '';
		if ( Util::get( 'abuse_on' ) && $order instanceof \WC_Order && 24 === strlen( $id ) && ! current_user_can( 'edit_posts' ) ) { // Staff order for many people on one computer.
			$order->update_meta_data( self::META, $id );
		}
	}

	/** Hashed traces of an order. @return array{post:string,addr:string,dev:string} */
	public static function traces( \WC_Order $order ): array {
		$post = (string) preg_replace( '/\D/', '', Util::digits( $order->get_shipping_postcode() ?: $order->get_billing_postcode() ) );
		$addr = $order->get_shipping_address_1() ? $order->get_shipping_city() . $order->get_shipping_address_1() . $order->get_shipping_address_2() : $order->get_billing_city() . $order->get_billing_address_1() . $order->get_billing_address_2();
		$addr = (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', Util::digits( Util::text( $addr ) ) );
		$addr = (string) preg_replace( '/(خیابان|خ|کوچه|ک|پلاک|پ|واحد|طبقه|بلوار|میدان)(?=\d)/u', '', $addr );
		$dev  = (string) $order->get_meta( self::META );
		$hash = static fn( string $v ): string => '' === $v ? '' : md5( wp_salt( 'nonce' ) . $v );
		return array(
			// Real Iranian postcodes have ten digits and are not one digit repeated.
			'post' => 10 === strlen( $post ) && count( array_unique( str_split( $post ) ) ) > 2 ? $hash( 'p' . $post ) : '',
			'addr' => mb_strlen( $addr ) >= 18 && preg_match( '/\d/', $addr ) ? $hash( 'a' . $addr ) : '',
			'dev'  => $hash( $dev ),
		);
	}

	/* ---------- looking ---------- */

	/** Runs when a paid order was read; raises a flag when too many accounts share a trace. */
	public static function check( \WC_Order $order ): void {
		global $wpdb;
		if ( ! Util::get( 'abuse_on' ) || Orgs::is_money_order( $order ) || $order->get_meta( Org_Quotes::META ) ) {
			return;
		}
		$once = false;
		foreach ( $order->get_items( 'coupon' ) as $item ) {
			$once = $once || self::is_once( (int) wc_get_coupon_id_by_code( $item->get_code() ) );
		}
		if ( ! $once ) {
			return;
		}
		$o    = DB::t( 'orders' );
		$need = max( 2, (int) Util::get( 'abuse_min' ) );
		foreach ( self::traces( $order ) as $kind => $hash ) {
			if ( '' === $hash ) {
				continue;
			}
			$orders = (array) $wpdb->get_results( $wpdb->prepare( "SELECT o.order_id, o.customer_id FROM $o o WHERE o.$kind = %s ORDER BY o.order_id", $hash ), ARRAY_A ); // phpcs:ignore -- $kind is one of three keys.
			$people = array();
			foreach ( $orders as $r ) {
				if ( isset( $people[ $r['customer_id'] ] ) && (int) $r['order_id'] !== $order->get_id() ) {
					continue;
				}
				foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT coupon_id FROM ' . DB::t( 'usages' ) . ' WHERE order_id = %d', $r['order_id'] ) ) as $coupon ) { // phpcs:ignore
					if ( self::is_once( (int) $coupon ) ) {
						$people[ $r['customer_id'] ] = (int) $r['order_id'];
					}
				}
			}
			if ( count( $people ) >= $need ) {
				self::flag( $kind, $kind . '-' . $hash, array( 'people' => $people ) );
			}
		}
	}

	private static function is_once( int $coupon ): bool {
		static $seen = array();
		if ( ! isset( $seen[ $coupon ] ) ) {
			$c    = Campaigns::get( (int) get_post_meta( $coupon, Coupons::META_CAMPAIGN, true ) );
			$r    = get_post_meta( $coupon, Coupons::META_RULES, true );
			$seen[ $coupon ] = $coupon && ( ( $c && in_array( $c['kind'], self::ONCE, true ) ) || ( is_array( $r ) && ! empty( $r['first_order'] ) ) );
		}
		return $seen[ $coupon ];
	}

	/** Referrer and friend look like the same person: same address, postcode or browser. @return string the sign, '' = none */
	public static function same_hands( int $referrer, \WC_Order $order ): string {
		global $wpdb;
		if ( ! Util::get( 'abuse_on' ) ) {
			return '';
		}
		$row = Customers::find( $referrer );
		foreach ( $row ? self::traces( $order ) : array() as $kind => $hash ) {
			if ( '' !== $hash && $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . DB::t( 'orders' ) . " WHERE customer_id = %d AND $kind = %s AND order_id <> %d LIMIT 1", $row['id'], $hash, $order->get_id() ) ) ) { // phpcs:ignore
				return $kind;
			}
		}
		return '';
	}

	/** May the referrer be rewarded for this order now? A doubtful one waits for the shop. */
	public static function reward_ok( int $referrer, \WC_Order $order ): bool {
		$key  = 'refer-' . $order->get_id();
		$flag = self::by_key( $key );
		if ( $flag ) {
			return 'ok' === $flag['status'] || ( 'new' === $flag['status'] && ! Util::get( 'abuse_hold' ) );
		}
		$sign = self::same_hands( $referrer, $order );
		if ( '' === $sign ) {
			return true;
		}
		$a = Customers::find( $referrer );
		$p = Runner::order_person( $order );
		$b = Customers::find( $p['user_id'], $p['mobile'], $p['email'] );
		self::flag( 'refer', $key, array( 'people' => array_filter( array( (int) ( $a['id'] ?? 0 ) => 0, (int) ( $b['id'] ?? 0 ) => $order->get_id() ), static fn( $k ) => $k > 0, ARRAY_FILTER_USE_KEY ), 'sign' => $sign, 'order' => $order->get_id(), 'held' => (bool) Util::get( 'abuse_hold' ) ) );
		return ! Util::get( 'abuse_hold' );
	}

	/* ---------- flags ---------- */

	private static function by_key( string $key ): ?array {
		global $wpdb;
		return self::read( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'flags' ) . ' WHERE fkey = %s', $key ), ARRAY_A ) ); // phpcs:ignore
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		return self::read( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'flags' ) . ' WHERE id = %d', $id ), ARRAY_A ) ); // phpcs:ignore
	}

	private static function read( ?array $r ): ?array {
		if ( $r ) {
			$r['data'] = (array) json_decode( (string) $r['data'], true );
			$r['data']['people'] = (array) ( $r['data']['people'] ?? array() );
		}
		return $r;
	}

	private static function flag( string $kind, string $key, array $data ): void {
		global $wpdb;
		$t   = DB::t( 'flags' );
		$old = self::by_key( $key );
		if ( ! $old ) {
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $t (fkey, kind, data, status, created_at, updated_at) VALUES (%s, %s, %s, 'new', %s, %s)", $key, $kind, wp_json_encode( $data ), Util::now(), Util::now() ) ); // phpcs:ignore
			return;
		}
		// «مشکلی نبود» holds for the people seen then; a new account opens it again.
		if ( array_diff_key( $data['people'], $old['data']['people'] ) ) {
			$wpdb->update( $t, array( 'data' => wp_json_encode( $data ), 'status' => 'new', 'updated_at' => Util::now() ), array( 'id' => $old['id'] ) );
		}
	}

	public static function count(): int {
		global $wpdb;
		return Util::get( 'abuse_on' ) ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DB::t( 'flags' ) . " WHERE status = 'new'" ) : 0; // phpcs:ignore
	}

	/** @return array[] */
	public static function all( bool $new, int $limit = 50 ): array {
		global $wpdb;
		return array_map( array( self::class, 'read' ), (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'flags' ) . ' WHERE status ' . ( $new ? '=' : '<>' ) . " 'new' ORDER BY updated_at DESC, id DESC LIMIT %d", $limit ), ARRAY_A ) ); // phpcs:ignore
	}

	/** The shop's decision. $to: ok|blocked. @param int[] $people customer rows to block */
	public static function decide( int $id, string $to, array $people = array() ): bool {
		global $wpdb;
		$f = self::get( $id );
		if ( ! $f || ! in_array( $to, array( 'ok', 'blocked' ), true ) ) {
			return false;
		}
		$mine = array_map( 'intval', array_keys( $f['data']['people'] ) );
		$wpdb->update( DB::t( 'flags' ), array( 'status' => $to, 'actor' => get_current_user_id(), 'updated_at' => Util::now() ), array( 'id' => $id ) );
		if ( 'blocked' === $to ) {
			self::block( array_intersect( $mine, $people ?: $mine ), true );
		} else {
			self::block( $mine, false );
			if ( 'refer' === $f['kind'] && ! empty( $f['data']['held'] ) ) {
				Referrals::reward( (int) ( $f['data']['order'] ?? 0 ) );
			}
		}
		DB::log( 'customer', $id, 'blocked' === $to ? 'block' : 'unblock', self::KINDS[ $f['kind'] ] ?? '' );
		return true;
	}

	/** @param int[] $rows customer row ids */
	private static function block( array $rows, bool $yes ): void {
		global $wpdb;
		foreach ( array_filter( $rows ) as $id ) {
			$wpdb->update( DB::t( 'customers' ), array( 'blocked' => $yes ? 1 : 0 ), array( 'id' => $id ) );
		}
		self::$blocked = array();
	}

	/** Has the shop closed discounts for this person? */
	public static function blocked( array $p ): bool {
		global $wpdb;
		$where = array();
		foreach ( array( 'user_id' => (int) ( $p['user_id'] ?? 0 ), 'mobile' => (string) ( $p['mobile'] ?? '' ), 'email' => (string) ( $p['email'] ?? '' ) ) as $k => $v ) {
			if ( $v ) {
				$where[] = $wpdb->prepare( "$k = %s", $v ); // phpcs:ignore
			}
		}
		$key = implode( '|', $where );
		if ( '' === $key ) {
			return false;
		}
		return self::$blocked[ $key ] ??= (bool) $wpdb->get_var( 'SELECT 1 FROM ' . DB::t( 'customers' ) . ' WHERE blocked = 1 AND (' . implode( ' OR ', $where ) . ') LIMIT 1' ); // phpcs:ignore
	}

	public static function forget(): void {
		self::$blocked = array();
	}
}
