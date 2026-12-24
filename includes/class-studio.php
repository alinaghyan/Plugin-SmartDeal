<?php
/**
 * Codes that the invoice plugin prints (thank-you card, quick gift cards) are made and tracked here.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Studio {
	private const THANKS = 'smartdeal_thanks_campaign';
	private const QUICK  = 'smartdeal_quick_campaign';

	public static function init(): void {
		add_filter( 'pis_thanks_coupon', array( self::class, 'thanks' ), 10, 3 );
		add_filter( 'pis_giftcard_register', array( self::class, 'register' ), 10, 2 );
		add_filter( 'pis_giftcard_packs', array( self::class, 'packs' ) );
	}

	/** Campaign that collects these codes, made on first use and kept equal to the given numbers. */
	private static function campaign( string $option, string $name, string $kind, array $coupon, array $rules = array() ): ?array {
		$c = Campaigns::get( (int) get_option( $option ) );
		if ( ! $c ) {
			$cfg = Campaigns::merge( Campaigns::defaults(), array( 'coupon' => $coupon, 'rules' => $rules ) );
			$id  = Campaigns::save( 0, $name, $kind, $cfg );
			Campaigns::set_status( $id, 'active' );
			update_option( $option, $id, false );
			return Campaigns::get( $id );
		}
		if ( 'active' !== $c['status'] ) {
			return null; // The shop stopped it.
		}
		$new = Campaigns::merge( $c['config'], array( 'coupon' => $coupon, 'rules' => $rules ) );
		if ( wp_json_encode( $new ) !== wp_json_encode( $c['config'] ) ) {
			Campaigns::save( $c['id'], $c['name'], $c['kind'], $new );
			$c = Campaigns::get( $c['id'] );
		}
		return $c;
	}

	/**
	 * Personal code of a thank-you card.
	 *
	 * @param mixed $code null = the invoice plugin makes its own
	 * @param array $t    its settings: coupon_kind, coupon_amount, coupon_days, coupon_min
	 */
	public static function thanks( $code, $order, $t ) {
		if ( null !== $code || ! $order instanceof \WC_Order || ! is_array( $t ) || Util::amount( $t['coupon_amount'] ?? 0 ) <= 0 ) {
			return $code;
		}
		$c = self::campaign(
			self::THANKS,
			'کارت تشکر داخل بسته',
			'thanks',
			array( 'mode' => 'unique', 'pattern' => 'TY-######', 'type' => 'percent' === ( $t['coupon_kind'] ?? '' ) ? 'percent' : 'fixed', 'amount' => (float) $t['coupon_amount'], 'valid_days' => (int) ( $t['coupon_days'] ?? 0 ), 'owner_only' => 1 ),
			array( 'min_amount' => (float) ( $t['coupon_min'] ?? 0 ) )
		);
		if ( ! $c ) {
			return '';
		}
		$p = Runner::order_person( $order );
		$r = Runner::issue( $c, '' !== Customers::key( $p ) ? $p : array( 'visitor' => 'order-' . $order->get_id() ), 'o' . $order->get_id(), array( 'contactless' => true, 'context' => 'thanks:' . $order->get_id() ) );
		return (string) ( $r['issue']['code'] ?? '' );
	}

	/**
	 * Quick gift cards: lines without a code get a real one; typed codes must exist.
	 *
	 * @param array $cards cards as the invoice plugin prints them
	 * @param array $q     key (one form + its lines), until (typed date)
	 * @return array|\WP_Error
	 */
	public static function register( $cards, $q ) {
		if ( ! is_array( $cards ) || ! current_user_can( Plugin::CAP_SETTINGS ) ) {
			return new \WP_Error( 'card', 'اجازهٔ ساخت کد در «تخفیف هوشمند» را ندارید.' );
		}
		if ( count( $cards ) > 300 ) {
			return new \WP_Error( 'card', 'هر بار حداکثر ۳۰۰ کارت.' );
		}
		$key  = 'smartdeal_quick_' . md5( get_current_user_id() . '|' . ( $q['key'] ?? '' ) );
		$done = get_transient( $key );
		if ( is_array( $done ) ) {
			return $done; // The print page was refreshed: same cards, no second money.
		}
		$until = trim( (string) ( $q['until'] ?? '' ) );
		$end   = '' !== $until ? Util::parse_date( $until, '23:59' ) : 0;
		if ( '' !== $until && $end <= time() ) {
			return new \WP_Error( 'card', 'تاریخ «اعتبار تا» درست نیست یا گذشته است.' );
		}
		$make = array();
		$bad  = array();
		foreach ( $cards as $i => $card ) {
			$typed = trim( (string) $card['code'] );
			if ( '' !== $typed ) {
				if ( Gifts::by_code( $typed ) || wc_get_coupon_id_by_code( $typed ) ) {
					$cards[ $i ]['url'] = Gifts::by_code( $typed ) ? Gifts::url( Gifts::by_code( $typed ) ) : Coupons::url( $typed );
				} else {
					$bad[] = $typed;
				}
				continue;
			}
			$n = self::number( (string) $card['value'] );
			if ( $n <= 0 ) {
				return new \WP_Error( 'card', 'مبلغ یا درصد کارت «' . $card['name'] . '» روشن نیست. با رقم بنویسید؛ مثلاً ۵۰۰٬۰۰۰ یا ۲۰٪.' );
			}
			$make[ $i ] = array( preg_match( '/[%٪]/u', $card['value'] ) ? 'percent' : 'fixed', $n );
			if ( 'percent' === $make[ $i ][0] && $n > 100 ) {
				return new \WP_Error( 'card', 'درصد کارت «' . $card['name'] . '» از ۱۰۰ بیشتر است.' );
			}
		}
		if ( $bad ) {
			return new \WP_Error( 'card', 'این کدها در فروشگاه وجود ندارند: ' . implode( '، ', $bad ) . '. جای کد را خالی بگذارید تا ساخته شود.' );
		}
		$money = Gifts::on() ? array_filter( $make, static fn( $m ) => 'fixed' === $m[0] ) : array();
		if ( $money ) {
			$rows = array();
			foreach ( $money as $i => $m ) {
				$c      = $cards[ $i ];
				$rows[] = array( 'name' => $c['name'], 'amount' => $m[1], 'occasion' => $c['occasion'], 'message' => $c['message'], 'from_name' => $c['from'] );
			}
			$gifts = Gifts::make_rows( $rows, $end ?: null );
			foreach ( array_keys( $money ) as $n => $i ) {
				if ( empty( $gifts[ $n ] ) ) {
					return new \WP_Error( 'card', 'ساخت کارت‌ها کامل نشد. تب «کارت هدیه» تخفیف هوشمند را ببینید.' );
				}
				$cards[ $i ] = array_merge( $cards[ $i ], array_filter( Cards::from_gift( $gifts[ $n ] ) ) );
			}
		}
		foreach ( array_diff_key( $make, $money ) as $i => $m ) {
			$c = self::campaign( self::QUICK, 'چاپ سریع کارت هدیه', 'bulk', array( 'mode' => 'unique', 'pattern' => 'GIFT-########', 'owner_only' => 0, 'valid_days' => 0 ) );
			if ( ! $c ) {
				return new \WP_Error( 'card', 'کمپین «چاپ سریع کارت هدیه» متوقف است؛ اول فعالش کنید.' );
			}
			$c['config'] = Campaigns::merge( $c['config'], array( 'coupon' => array( 'type' => $m[0], 'amount' => $m[1] ) ) ); // Rules are copied into each code.
			$name        = explode( ' ', $cards[ $i ]['name'], 2 );
			$r           = Runner::issue( $c, array( 'visitor' => wp_generate_uuid4(), 'first_name' => $name[0], 'last_name' => $name[1] ?? '' ), 'quick', array( 'contactless' => true, 'context' => 'quick', 'expires' => $end ) );
			if ( empty( $r['issue']['code'] ) ) {
				return new \WP_Error( 'card', 'ساخت کد انجام نشد. دوباره امتحان کنید.' );
			}
			$cards[ $i ]['code']    = $r['issue']['code'];
			$cards[ $i ]['url']     = Coupons::url( $r['issue']['code'] );
			$cards[ $i ]['expires'] = $end ? Util::date( $end ) : $cards[ $i ]['expires'];
		}
		if ( $make ) {
			DB::log( 'gift', 0, 'create', Util::num( count( $make ) ) . ' کارت، چاپ سریع افزونهٔ فاکتور' );
		}
		set_transient( $key, $cards, DAY_IN_SECONDS );
		return $cards;
	}

	/** «۵۰۰٬۰۰۰ تومان», «۵۰۰ هزار تومان», «۲۰٪» → number; 0 when it is not certain. */
	private static function number( string $value ): float {
		$v    = Util::text( Util::digits( $value ) );
		$rial = in_array( get_woocommerce_currency(), array( 'IRR' ), true );
		if ( ( false !== mb_strpos( $v, 'ریال' ) && ! $rial ) || ( false !== mb_strpos( $v, 'تومان' ) && $rial ) ) {
			return 0.0; // Not the shop's currency: do not guess.
		}
		$times = 1;
		foreach ( array( 'میلیون' => 1000000, 'هزار' => 1000 ) as $word => $x ) {
			if ( false !== mb_strpos( $v, $word ) ) {
				$times *= $x;
				$v      = str_replace( $word, '', $v );
			}
		}
		return Util::amount( str_replace( array( 'تومان', 'ریال', '%', '٪', "\xE2\x80\x8C" ), '', $v ) ) * $times;
	}

	/** Cards already made here, ready to print from the invoice plugin. @return array<int,array{label:string,url:string}> */
	public static function packs( $out ) {
		global $wpdb;
		if ( ! current_user_can( Plugin::CAP_SETTINGS ) ) {
			return $out;
		}
		$url = static fn( array $a ): string => Admin::url( $a );
		foreach ( Gifts::on() ? (array) $wpdb->get_results( 'SELECT pack, COUNT(*) n, MIN(name) name, MIN(occasion) occasion, SUM(amount) s, MAX(created_at) t FROM ' . DB::t( 'gifts' ) . " WHERE pack <> '' AND status = 'active' GROUP BY pack ORDER BY MAX(id) DESC LIMIT 6", ARRAY_A ) : array() as $r ) { // phpcs:ignore
			$out[] = array( 'label' => ( $r['occasion'] ?: 'کارت هدیه' ) . '، ' . ( (int) $r['n'] > 1 ? Util::num( $r['n'] ) . ' کارت' : ( $r['name'] ?: 'بی‌نام' ) ) . '، ' . Util::price( $r['s'] ) . '، ' . Util::date( Util::ts( $r['t'] ) ), 'url' => $url( array( 'tab' => 'gifts', 'pack' => $r['pack'] ) ) );
		}
		foreach ( (array) $wpdb->get_results( 'SELECT c.id, c.name, COUNT(*) n FROM ' . DB::t( 'campaigns' ) . ' c JOIN ' . DB::t( 'issues' ) . " i ON i.campaign_id = c.id WHERE i.status = 'issued' AND i.code <> '' AND c.status IN ('active','finished') AND c.kind IN ('once','bulk') GROUP BY c.id, c.name ORDER BY c.id DESC LIMIT 6", ARRAY_A ) as $r ) { // phpcs:ignore
			$out[] = array( 'label' => 'کمپین ' . $r['name'] . '، ' . Util::num( $r['n'] ) . ' کد', 'url' => $url( array( 'tab' => 'codes', 'cards' => 1, 'campaign' => $r['id'] ) ) );
		}
		return $out;
	}
}
