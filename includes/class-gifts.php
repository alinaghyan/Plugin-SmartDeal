<?php
/**
 * Gift cards: money for somebody else. Bought by a customer or made by the shop, printed or sent by SMS,
 * and turned into wallet credit once, by the person who has the code.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Gifts {
	public const META   = '_smartdeal_gift'; // Order → card id.
	public const SMS    = 'smartdeal_gift_sms';
	public const STATUS = array( 'wait' => 'در انتظار پرداخت', 'active' => 'استفاده نشده', 'used' => 'استفاده شده', 'void' => 'باطل' );
	private const MAX   = 1000; // Cards made at once.

	public static function init(): void {
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_order' ), 25 );
		add_action( 'woocommerce_payment_complete', array( self::class, 'on_order' ), 25 );
		add_action( self::SMS, array( self::class, 'notify' ) );
		add_filter( 'woocommerce_get_return_url', array( self::class, 'return_url' ), 20, 2 );
	}

	/** Cards become wallet money, so they need the wallet. */
	public static function on(): bool {
		return Util::get( 'gifts_on' ) && Wallet::on();
	}

	public static function is_gift_order( $order ): bool {
		return $order instanceof \WC_Order && (int) $order->get_meta( self::META ) > 0;
	}

	/* ---------- data ---------- */

	public static function get( int $id ): ?array {
		global $wpdb;
		return $id ? ( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'gifts' ) . ' WHERE id = %d', $id ), ARRAY_A ) ?: null ) : null; // phpcs:ignore
	}

	private static function find( string $column, string $value ): ?array {
		global $wpdb;
		return '' !== $value ? ( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'gifts' ) . " WHERE $column = %s", $value ), ARRAY_A ) ?: null ) : null; // phpcs:ignore -- fixed names.
	}

	public static function by_token( string $token ): ?array {
		return self::find( 'token', $token );
	}

	/** People type codes with spaces, small letters and without dashes. */
	public static function by_code( string $code ): ?array {
		$code = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', Util::digits( $code ) ) );
		return 12 === strlen( $code ) ? self::find( 'code', implode( '-', str_split( $code, 4 ) ) ) : null;
	}

	/** Address of the online card. Whoever has it has the card, like the printed one. */
	public static function url( array $g ): string {
		return add_query_arg( 'sd_card', $g['token'], home_url( '/' ) );
	}

	private static function clean( array $d ): array {
		$s = static fn( string $k, int $max ): string => mb_substr( trim( Util::text( sanitize_text_field( is_scalar( $d[ $k ] ?? '' ) ? (string) ( $d[ $k ] ?? '' ) : '' ) ) ), 0, $max );
		return array( 'name' => $s( 'name', 100 ), 'mobile' => Util::mobile( $d['mobile'] ?? '' ), 'from_name' => $s( 'from_name', 80 ), 'occasion' => $s( 'occasion', 60 ), 'message' => $s( 'message', 220 ) );
	}

	/** @return int card id */
	private static function insert( array $d ): int {
		global $wpdb;
		$row = $d + array( 'status' => 'active', 'source' => 'shop', 'order_id' => 0, 'buyer_id' => 0, 'pack' => '', 'send_at' => null, 'expires_at' => null, 'notify' => 0, 'created_at' => Util::now() );
		for ( $try = 0; $try < 5; $try++ ) {
			$code = '';
			for ( $i = 0; $i < 12; $i++ ) {
				$code .= 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'[ random_int( 0, 30 ) ] . ( 3 === $i || 7 === $i ? '-' : '' );
			}
			if ( $wpdb->insert( DB::t( 'gifts' ), array( 'code' => $code, 'token' => wp_generate_password( 32, false ) ) + $row ) ) {
				return (int) $wpdb->insert_id;
			}
		}
		return 0;
	}

	private static function expiry(): ?string {
		$days = (int) Util::get( 'gift_days' );
		return $days ? Util::gmt( Util::day( time(), $days + 1 ) - 60 ) : null;
	}

	/**
	 * Cards from the shop itself: one person, a whole group, or a number of nameless ones.
	 *
	 * @return string|\WP_Error pack id
	 */
	public static function make( array $in ) {
		global $wpdb;
		$amount = round( Util::amount( $in['amount'] ?? 0 ), wc_get_price_decimals() );
		if ( $amount <= 0 && 'column' !== ( $in['by'] ?? '' ) ) {
			return new \WP_Error( 'gift', 'مبلغ کارت را وارد کنید.' );
		}
		$base   = self::clean( $in );
		$people = array();
		switch ( $in['target'] ?? '' ) {
			case 'list':
				$column = 'column' === ( $in['by'] ?? '' );
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT mobile, name, last_name, amount FROM ' . DB::t( 'list_members' ) . ' WHERE list_id = %d AND active = 1 ORDER BY id LIMIT %d', absint( $in['list'] ?? 0 ), self::MAX + 1 ), ARRAY_A ) as $m ) { // phpcs:ignore
					$v = $column ? (float) $m['amount'] : $amount;
					if ( $v > 0 ) {
						$people[] = array( 'name' => trim( $m['name'] . ' ' . $m['last_name'] ), 'mobile' => $m['mobile'], 'amount' => $v );
					}
				}
				break;
			case 'many':
				$people = array_fill( 0, min( self::MAX + 1, (int) Util::amount( $in['count'] ?? 0 ) ), array( 'name' => '', 'mobile' => '', 'amount' => $amount ) );
				break;
			default:
				if ( '' === $base['name'] && '' === $base['mobile'] ) {
					return new \WP_Error( 'gift', 'نام یا شماره موبایل گیرنده را بنویسید.' );
				}
				$people[] = array( 'name' => $base['name'], 'mobile' => $base['mobile'], 'amount' => $amount );
		}
		if ( ! $people ) {
			return new \WP_Error( 'gift', 'list' === ( $in['target'] ?? '' ) ? 'این گروه خالی است یا مبلغی در ستون «اعتبار» ندارد.' : 'تعداد کارت را بنویسید.' );
		}
		if ( count( $people ) > self::MAX ) {
			return new \WP_Error( 'gift', 'هر بار حداکثر ' . Util::num( self::MAX ) . ' کارت ساخته می‌شود.' );
		}
		$pack = strtolower( wp_generate_password( 12, false ) );
		$sms  = ! empty( $in['sms'] );
		foreach ( $people as $p ) {
			self::insert( $p + $base + array( 'pack' => $pack, 'expires_at' => self::expiry(), 'notify' => $sms && '' !== $p['mobile'] ? 1 : 0 ) );
		}
		DB::log( 'gift', 0, 'create', Util::num( count( $people ) ) . ' کارت' );
		self::kick();
		return $pack;
	}

	/** Nameless pack of ready rows (invoice plugin's quick print). @return array[] cards in the same order */
	public static function make_rows( array $rows, ?int $end = null ): array {
		$pack = strtolower( wp_generate_password( 12, false ) );
		$out  = array();
		foreach ( $rows as $r ) {
			$out[] = self::get( self::insert( array( 'amount' => round( (float) $r['amount'], wc_get_price_decimals() ) ) + self::clean( $r ) + array( 'pack' => $pack, 'expires_at' => $end ? Util::gmt( $end ) : self::expiry() ) ) );
		}
		return array_values( array_filter( $out ) );
	}

	/** @return true|\WP_Error */
	public static function void( int $id ) {
		global $wpdb;
		$g = self::get( $id );
		if ( ! $g || 'shop' !== $g['source'] ) {
			return new \WP_Error( 'gift', 'کارتی که مشتری خریده با لغو یا استرداد سفارشش باطل می‌شود.' );
		}
		if ( ! $wpdb->update( DB::t( 'gifts' ), array( 'status' => 'void' ), array( 'id' => $id, 'status' => 'active' ) ) ) {
			return new \WP_Error( 'gift', 'این کارت قبلاً استفاده یا باطل شده است.' );
		}
		DB::log( 'gift', $id, 'revoke', $g['code'] );
		return true;
	}

	/* ---------- buying ---------- */

	/** @return float[] ready amounts on the form */
	public static function amounts(): array {
		return array_slice( array_values( array_filter( array_map( array( Util::class, 'amount' ), preg_split( '#[\r\n/|]+#', (string) Util::get( 'gift_amounts' ) ) ?: array() ) ) ), 0, 8 );
	}

	/** @return string|\WP_Error payment address */
	public static function buy( array $in ) {
		$uid = get_current_user_id();
		$v   = round( Util::amount( $in['amount'] ?? 0 ), wc_get_price_decimals() );
		$min = (float) Util::get( 'gift_min' );
		$max = (float) Util::get( 'gift_max' );
		$d   = self::clean( $in );
		if ( ! $uid || ! self::on() || ! Util::get( 'gift_sell' ) ) {
			return new \WP_Error( 'gift', 'برای خرید کارت هدیه وارد حساب خود شوید.' );
		}
		if ( $v <= 0 || ( $min && $v < $min ) || ( $max && $v > $max ) ) {
			return new \WP_Error( 'gift', 'مبلغ کارت ' . ( $min ? 'از ' . Util::price( $min ) . ' ' : '' ) . ( $max ? 'تا ' . Util::price( $max ) . ' ' : '' ) . 'باید باشد.' );
		}
		if ( '' !== trim( (string) ( $in['mobile'] ?? '' ) ) && '' === $d['mobile'] ) {
			return new \WP_Error( 'gift', 'شماره موبایل گیرنده درست نیست.' );
		}
		$at = '' !== trim( (string) ( $in['send_at'] ?? '' ) ) ? Util::parse_date( sanitize_text_field( $in['send_at'] ), '10:00' ) : 0;
		if ( '' !== trim( (string) ( $in['send_at'] ?? '' ) ) && ( ! $at || $at > time() + YEAR_IN_SECONDS ) ) {
			return new \WP_Error( 'gift', 'تاریخ ارسال درست نیست. نمونه: ' . Util::date( time() + WEEK_IN_SECONDS ) );
		}
		$order = wc_create_order( array( 'customer_id' => $uid, 'created_via' => 'smartdeal_gift' ) );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$p  = Customers::person( $uid );
		$id = self::insert( $d + array( 'amount' => $v, 'status' => 'wait', 'source' => 'buy', 'order_id' => $order->get_id(), 'buyer_id' => $uid, 'send_at' => $at > time() ? Util::gmt( $at ) : null, 'notify' => '' !== $d['mobile'] ? 1 : 0 ) );
		$fee = new \WC_Order_Item_Fee();
		$fee->set_name( 'کارت هدیه' . ( '' !== $d['name'] ? ' برای ' . $d['name'] : '' ) );
		$fee->set_tax_status( 'none' );
		$fee->set_amount( (string) $v );
		$fee->set_total( (string) $v );
		$order->add_item( $fee );
		$order->set_billing_first_name( $p['first_name'] ?? '' );
		$order->set_billing_last_name( $p['last_name'] ?? '' );
		$order->set_billing_email( $p['email'] ?? '' );
		$order->set_billing_phone( $p['mobile'] ?? '' );
		$order->set_billing_country( WC()->countries->get_base_country() );
		$order->update_meta_data( self::META, $id );
		$order->calculate_totals( false );
		$order->save();
		return $order->get_checkout_payment_url();
	}

	public static function return_url( $url, $order = null ) {
		return self::is_gift_order( $order ) ? wc_get_account_endpoint_url( Wallet_Front::ENDPOINT ) . '#smartdeal-gifts' : $url;
	}

	/** The card lives and dies with the money of its order. */
	public static function on_order( $order_id ): void {
		global $wpdb;
		$order = wc_get_order( $order_id );
		$g     = self::is_gift_order( $order ) ? self::get( (int) $order->get_meta( self::META ) ) : null;
		if ( ! $g ) {
			return;
		}
		$t = DB::t( 'gifts' );
		if ( $order->has_status( wc_get_is_paid_statuses() ) && $order->get_date_paid() && 'cod' !== $order->get_payment_method() ) {
			if ( $wpdb->update( $t, array( 'status' => 'active', 'expires_at' => self::expiry() ), array( 'id' => $g['id'], 'status' => 'wait' ) ) ) {
				self::event( $g, 'sale', (float) $g['amount'] );
				$order->add_order_note( 'SmartDeal: کارت هدیه فعال شد.' );
				self::kick();
				if ( 'completed' !== $order->get_status() ) {
					$order->update_status( 'completed' ); // Nothing to ship.
				}
			}
		} elseif ( $order->has_status( array( 'cancelled', 'refunded', 'failed' ) ) ) {
			if ( $wpdb->update( $t, array( 'status' => 'void' ), array( 'id' => $g['id'], 'status' => 'active' ) ) ) {
				self::event( $g, 'back', -(float) $g['amount'] );
			} elseif ( 'used' === $g['status'] ) {
				$order->add_order_note( 'SmartDeal: این کارت هدیه قبلاً استفاده شده و مبلغ آن در کیف پول گیرنده است. در صورت نیاز از «کیف پول» کم کنید.' );
			}
		}
	}

	private static function event( array $g, string $what, float $amount ): void {
		Orgs::record( array( 'key' => 'gift-' . substr( $g['token'], 0, 12 ) . '-' . $what, 'type' => 'card', 'org_id' => 0, 'org' => '', 'amount' => $amount, 'order_id' => (int) $g['order_id'] ) );
	}

	/* ---------- using ---------- */

	/** Turn a card into wallet money. @return float|\WP_Error amount */
	private static function redeem( array $g, int $uid ) {
		global $wpdb;
		$t = DB::t( 'gifts' );
		if ( 'active' !== $g['status'] ) {
			return new \WP_Error( 'gift', 'used' === $g['status'] ? 'این کارت قبلاً استفاده شده است.' : 'این کارت فعال نیست.' );
		}
		if ( $g['expires_at'] && Util::ts( $g['expires_at'] ) < time() ) {
			return new \WP_Error( 'gift', 'مهلت استفاده از این کارت گذشته است.' );
		}
		// One request wins; the wallet row then carries the card's own key, so it cannot be paid twice.
		if ( ! $wpdb->query( $wpdb->prepare( "UPDATE $t SET status = 'used', used_by = %d, used_at = %s WHERE id = %d AND status = 'active'", $uid, Util::now(), $g['id'] ) ) ) { // phpcs:ignore
			return new \WP_Error( 'gift', 'این کارت قبلاً استفاده شده است.' );
		}
		$batch = Wallet_Batch::start( array( 'op' => 'add', 'target' => 'holder', 'holder' => 'u' . $uid, 'by' => 'same', 'amount' => (float) $g['amount'], 'short' => 'zero', 'source' => 'buy' === $g['source'] ? 'card' : 'gift', 'company' => '', 'note' => 'کارت هدیه ' . ( $g['occasion'] ?: $g['code'] ), 'sms' => 0 ) );
		$b     = $batch ? Wallet_Batch::get( $batch ) : null;
		if ( ! $b || ! (int) $b['done'] ) { // For example the other wallet plugin refused.
			$wpdb->update( $t, array( 'status' => 'active', 'used_by' => 0, 'used_at' => null ), array( 'id' => $g['id'] ) );
			return new \WP_Error( 'gift', 'واریز انجام نشد؛ کمی بعد دوباره امتحان کنید.' );
		}
		$wpdb->update( $t, array( 'batch_id' => $batch ), array( 'id' => $g['id'] ) );
		return (float) $g['amount'];
	}

	/** Somebody typed a code. @return float|\WP_Error */
	public static function redeem_code( string $code, int $uid ) {
		if ( ! $uid || ! self::on() ) {
			return new \WP_Error( 'gift', 'برای استفاده از کارت وارد حساب خود شوید.' );
		}
		if ( ! Util::rate_limit( 'gift_u' . $uid, 10, HOUR_IN_SECONDS ) || ! Util::rate_limit( 'gift_' . Util::ip(), 30, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'gift', 'تعداد تلاش زیاد بود؛ یک ساعت دیگر امتحان کنید.' );
		}
		$g = self::by_code( $code );
		if ( ! $g || 'wait' === $g['status'] ) {
			return new \WP_Error( 'gift', 'کارتی با این کد پیدا نشد. کد ۱۲ حرف و عدد دارد.' );
		}
		return self::redeem( $g, $uid );
	}

	/** Cards sent to a number go into the wallet when its owner signs in with that number. */
	public static function claim( int $uid ): void {
		global $wpdb;
		static $seen = array();
		$mobile = $uid && self::on() && ! isset( $seen[ $uid ] ) ? Customers::verified_mobile( $uid ) : '';
		if ( '' === $mobile ) {
			return;
		}
		$seen[ $uid ] = true;
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'gifts' ) . " WHERE mobile = %s AND status = 'active' AND (send_at IS NULL OR send_at <= %s) AND (expires_at IS NULL OR expires_at > %s) LIMIT 20", $mobile, Util::now(), Util::now() ), ARRAY_A ) as $g ) { // phpcs:ignore
			if ( Wallet::owner( $mobile ) === $uid ) {
				self::redeem( $g, $uid );
			}
		}
	}

	/* ---------- SMS ---------- */

	public static function kick(): void {
		global $wpdb;
		$next = $wpdb->get_var( 'SELECT MIN(COALESCE(send_at, created_at)) FROM ' . DB::t( 'gifts' ) . " WHERE notify = 1 AND status = 'active'" ); // phpcs:ignore
		if ( $next && Sms::ready() && ! as_has_scheduled_action( self::SMS, array(), Runner::GROUP ) ) {
			as_schedule_single_action( Messages::window( max( time(), min( Util::ts( $next ), time() + HOUR_IN_SECONDS ) ) ), self::SMS, array(), Runner::GROUP );
		}
	}

	public static function notify(): void {
		global $wpdb;
		$t     = DB::t( 'gifts' );
		$start = microtime( true );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE notify = 1 AND status = 'active' AND mobile <> '' AND (send_at IS NULL OR send_at <= %s) ORDER BY id LIMIT 40", Util::now() ), ARRAY_A ) as $g ) { // phpcs:ignore
			if ( microtime( true ) - $start > 20 || ! $wpdb->update( $t, array( 'notify' => 2 ), array( 'id' => $g['id'], 'notify' => 1 ) ) ) {
				continue;
			}
			$ok = self::text( $g );
			if ( is_wp_error( $ok ) ) {
				$again = 'temporary' === $ok->get_error_code() && Util::ts( $g['send_at'] ?: $g['created_at'] ) > time() - DAY_IN_SECONDS;
				$wpdb->update( $t, array( 'notify' => $again ? 1 : 3 ), array( 'id' => $g['id'] ) );
				wc_get_logger()->warning( 'gift #' . $g['id'] . ': ' . $ok->get_error_message(), array( 'source' => 'smartdeal' ) );
			}
		}
		if ( $wpdb->get_var( "SELECT 1 FROM $t WHERE notify = 1 AND status = 'active' LIMIT 1" ) ) { // phpcs:ignore
			as_schedule_single_action( time() + 10 * MINUTE_IN_SECONDS, self::SMS, array(), Runner::GROUP );
		}
	}

	/** @return string|\WP_Error */
	private static function text( array $g ) {
		$shop = html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' );
		$vars = array( 'name' => $g['name'] ?: 'دوست', 'from' => $g['from_name'] ?: $shop, 'amount' => Util::price( $g['amount'] ), 'occasion' => $g['occasion'] ?: 'کارت هدیه', 'code' => $g['code'], 'link' => self::url( $g ), 'shop_name' => $shop );
		if ( '' !== (string) Util::get( 'gift_template' ) ) {
			return Sms::pattern( $g['mobile'], (string) Util::get( 'gift_template' ), array( 'token' => $g['code'], 'token2' => $vars['amount'], 'token3' => $vars['occasion'], 'token10' => $vars['from'], 'token20' => $vars['name'] ) );
		}
		return Sms::text( $g['mobile'], Messages::render( (string) Util::get( 'gift_sms' ), $vars ) );
	}

	/** @return array{sold:float,open:float,used:float,n:int} */
	public static function totals(): array {
		global $wpdb;
		$r = (array) $wpdb->get_row( $wpdb->prepare( "SELECT COALESCE(SUM(IF(source='buy' AND status IN ('active','used'),amount,0)),0) sold, COALESCE(SUM(IF(status='active' AND (expires_at IS NULL OR expires_at > %s),amount,0)),0) open, COALESCE(SUM(IF(status='used',amount,0)),0) used, COUNT(*) n FROM " . DB::t( 'gifts' ) . " WHERE status <> 'wait'", Util::now() ), ARRAY_A ); // phpcs:ignore
		return array( 'sold' => (float) $r['sold'], 'open' => (float) $r['open'], 'used' => (float) $r['used'], 'n' => (int) $r['n'] );
	}

	/** Money of sold cards nobody has used yet; the accounting plugin compares it with its ledger. */
	public static function outstanding(): float {
		global $wpdb;
		return (float) $wpdb->get_var( 'SELECT COALESCE(SUM(amount),0) FROM ' . DB::t( 'gifts' ) . " WHERE source = 'buy' AND status = 'active'" ); // phpcs:ignore
	}
}
