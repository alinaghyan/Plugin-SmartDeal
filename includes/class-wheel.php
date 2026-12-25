<?php
/**
 * Lucky wheel. The server picks the prize; the page only shows where it stops.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Wheel {
	public const TYPES  = array( 'percent' => 'کد تخفیف درصدی', 'fixed' => 'کد تخفیف مبلغی', 'wallet' => 'پول در کیف پول', 'points' => 'امتیاز', 'none' => 'پوچ' );
	public const WHO    = array( 'mobile' => 'هر کس موبایلش تأیید شده', 'buyer' => 'فقط کسی که قبلاً خرید کرده', 'any' => 'هر کس حساب دارد' );
	private const CAMPAIGN = 'smartdeal_wheel_campaign';
	/** An order gives its chance for this many days. */
	private const ORDER_DAYS = 30;

	public static function init(): void {
		add_action( 'wp_ajax_smartdeal_wheel', array( self::class, 'ajax_state' ) );
		add_action( 'wp_ajax_nopriv_smartdeal_wheel', array( self::class, 'ajax_state' ) );
		add_action( 'wp_ajax_smartdeal_spin', array( self::class, 'ajax_spin' ) );
		add_shortcode( 'smartdeal_wheel', array( self::class, 'shortcode' ) );
		if ( self::open() ) {
			add_action( 'wp_enqueue_scripts', array( self::class, 'assets' ), 20 );
			add_action( 'woocommerce_account_dashboard', array( self::class, 'invite' ), 25 );
		}
	}

	/** @return array<int,array{k:string,label:string,type:string,value:float,weight:float,stock:int}> */
	public static function prizes(): array {
		return array_values( array_filter( (array) json_decode( (string) Util::get( 'wh_rows' ), true ), static fn( $r ) => is_array( $r ) && isset( $r['k'], $r['type'], self::TYPES[ $r['type'] ] ) ) );
	}

	/** Posted rows → stored JSON. A prize keeps its key, so what was already won still counts. */
	public static function clean( array $in ): string {
		$out  = array();
		$seen = array();
		$old  = array_column( self::prizes(), null, 'k' );
		foreach ( (array) ( $in['wh_type'] ?? array() ) as $i => $type ) {
			$v     = static fn( string $f ) => is_scalar( $in[ $f ][ $i ] ?? '' ) ? (string) ( $in[ $f ][ $i ] ?? '' ) : '';
			$type  = isset( self::TYPES[ $type ] ) ? $type : 'none';
			$value = 'percent' === $type ? min( 100, Util::amount( $v( 'wh_value' ) ) ) : ( 'points' === $type ? floor( Util::amount( $v( 'wh_value' ) ) ) : Util::amount( $v( 'wh_value' ) ) );
			$label = mb_substr( trim( Util::text( sanitize_text_field( $v( 'wh_label' ) ) ) ), 0, 24 );
			if ( 'none' !== $type && $value <= 0 ) {
				continue;
			}
			$k = sanitize_key( $v( 'wh_k' ) );
			$k = '' === $k || isset( $seen[ $k ] ) ? strtolower( wp_generate_password( 8, false ) ) : $k;

			if ( isset( $old[ $k ] ) && $label === $old[ $k ]['label'] && $label === self::label( $old[ $k ]['type'], (float) $old[ $k ]['value'] ) ) {
				$label = ''; // Our own wording follows the new value.
			}
			$seen[ $k ] = 1;
			$out[]      = array( 'k' => $k, 'label' => $label ?: self::label( $type, $value ), 'type' => $type, 'value' => 'none' === $type ? 0 : $value, 'weight' => min( 10000, Util::amount( $v( 'wh_weight' ) ) ), 'stock' => (int) Util::amount( $v( 'wh_stock' ) ) );
		}
		return (string) wp_json_encode( array_slice( $out, 0, 12 ), JSON_UNESCAPED_UNICODE );
	}

	private static function label( string $type, float $value ): string {
		return array( 'percent' => Util::fa( (string) ( 0 + $value ) ) . '٪ تخفیف', 'fixed' => Util::price( $value ) . ' تخفیف', 'wallet' => Util::price( $value ), 'points' => Util::num( $value ) . ' امتیاز', 'none' => 'پوچ' )[ $type ];
	}

	/** Prizes that can be won now: they have a chance, some are left, and their feature is on. */
	private static function live(): array {
		$won = self::won();
		$c   = Campaigns::get( (int) get_option( self::CAMPAIGN ) );
		$dry = $c && 'active' !== $c['status']; // The shop stopped the campaign behind the codes.
		return array_filter(
			self::prizes(),
			static fn( $p ) => $p['weight'] > 0 && ( ! $p['stock'] || ( $won[ $p['k'] ] ?? 0 ) < $p['stock'] ) && ( ! $dry || ! in_array( $p['type'], array( 'percent', 'fixed' ), true ) ) && ( 'wallet' !== $p['type'] || Wallet::on() ) && ( 'points' !== $p['type'] || Points::on() )
		);
	}

	/** @return array<string,int> prize key => times won */
	public static function won(): array {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( 'SELECT prize, COUNT(*) n FROM ' . DB::t( 'spins' ) . ' GROUP BY prize' ) as $r ) { // phpcs:ignore
			$out[ $r->prize ] = (int) $r->n;
		}
		return $out;
	}

	public static function open(): bool {
		$from = (int) Util::get( 'wh_from' );
		$to   = (int) Util::get( 'wh_to' );
		return Util::get( 'wh_on' ) && count( self::prizes() ) >= 2 && ( ! $from || $from <= time() ) && ( ! $to || $to > time() );
	}

	/* ---------- chances ---------- */

	/** Why this account may not play, '' = it may. */
	private static function barred( int $uid ): string {
		if ( Abuse::blocked( Customers::person( $uid ) ) ) {
			return 'گردونه برای این حساب باز نیست.';
		}
		$who = Util::get( 'wh_who' );
		if ( 'buyer' === $who && ! Customers::paid_orders( $uid ) ) {
			return 'گردونه برای کسانی است که قبلاً خرید کرده‌اند.';
		}
		if ( 'mobile' === $who && self::can_verify() && '' === Customers::verified_mobile( $uid ) ) {
			return 'اول با کد پیامکی وارد شوید تا موبایلتان تأیید شود.';
		}
		return '';
	}

	/** Some shops have no SMS login; there nobody could ever prove a number. */
	public static function can_verify(): bool {
		return class_exists( '\\SMSWT_Authentication' ) || shortcode_exists( 'smswt_login' );
	}

	/** Free turn: ts of the next one, 0 = now, null = never again. */
	private static function free_at( int $uid ): ?int {
		global $wpdb;
		if ( ! Util::get( 'wh_free' ) ) {
			return null;
		}
		$last = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(created_at) FROM ' . DB::t( 'spins' ) . " WHERE user_id = %d AND via = 'free'", $uid ) ); // phpcs:ignore
		if ( ! $last ) {
			return 0;
		}
		$days = (int) Util::get( 'wh_days' );
		$next = Util::ts( $last ) + $days * DAY_IN_SECONDS;
		return $days ? ( $next <= time() ? 0 : $next ) : null;
	}

	/** Paid orders that still have a turn. @return int[] */
	private static function orders( int $uid ): array {
		global $wpdb;
		$min = (float) Util::get( 'wh_order' );
		if ( $min <= 0 ) {
			return array();
		}
		// Orders from before this rule was switched on give nothing.
		$since = max( (int) Util::get( 'wh_since' ), (int) Util::get( 'wh_from' ), time() - self::ORDER_DAYS * DAY_IN_SECONDS );
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT o.order_id FROM ' . DB::t( 'orders' ) . ' o JOIN ' . DB::t( 'customers' ) . ' c ON c.id = o.customer_id WHERE c.user_id = %d AND o.total >= %f AND o.paid_at >= %s AND NOT EXISTS (SELECT 1 FROM ' . DB::t( 'spins' ) . " s WHERE s.dedupe = CONCAT('order-', o.order_id)) ORDER BY o.paid_at LIMIT 20", $uid, $min, Util::gmt( $since ) ) ) ); // phpcs:ignore
	}

	/** @return array{turns:int,next:?int,cost:int,points:int,barred:string} */
	public static function chances( int $uid ): array {
		$free = self::free_at( $uid );
		$cost = Points::on() ? (int) Util::get( 'wh_cost' ) : 0;
		return array( 'turns' => ( 0 === $free ? 1 : 0 ) + count( self::orders( $uid ) ), 'next' => $free ?: null, 'cost' => $cost, 'points' => $cost ? Points::balance( $uid ) : 0, 'barred' => self::barred( $uid ) );
	}

	/* ---------- a turn ---------- */

	/** @return array|null one of the live prizes, by weight */
	private static function draw(): ?array {
		$live = self::live();
		$sum  = 0;
		foreach ( $live as $p ) {
			$sum += (int) round( $p['weight'] * 100 );
		}
		if ( $sum < 1 ) {
			return null;
		}
		$hit = random_int( 1, $sum );
		foreach ( $live as $i => $p ) {
			$hit -= (int) round( $p['weight'] * 100 );
			if ( $hit <= 0 ) {
				return $p + array( 'index' => $i );
			}
		}
		return null;
	}

	/**
	 * Play once. $pay = use points when no other turn is left.
	 *
	 * @return array{index:int,label:string,type:string,text:string,code:string,expiry:string}|\WP_Error
	 */
	public static function spin( int $uid, bool $pay = false ) {
		if ( ! self::open() ) {
			return new \WP_Error( 'wheel', 'گردونه الان باز نیست.' );
		}
		$no = self::barred( $uid );
		if ( '' !== $no ) {
			return new \WP_Error( 'wheel', $no );
		}
		// Choosing and booking happen in one shop-wide lock, so the last piece of a prize is never won twice.
		$r = Wallet::locked( 'wheel', static fn() => self::book( $uid, $pay ) );
		if ( null === $r ) {
			return new \WP_Error( 'wheel', 'الان شلوغ است؛ چند لحظه دیگر دوباره بزنید.' );
		}
		return is_wp_error( $r ) ? $r : self::deliver( $uid, $r );
	}

	/** @return array|\WP_Error */
	private static function book( int $uid, bool $pay ) {
		global $wpdb;
		$prize = self::draw();
		if ( ! $prize ) {
			return new \WP_Error( 'wheel', 'جایزه‌ها تمام شده است.' );
		}
		$order = 0 === self::free_at( $uid ) ? 0 : ( self::orders( $uid )[0] ?? null );
		$via   = 0 === $order ? 'free' : ( $order ? 'order' : 'points' );
		$key   = 'order' === $via ? 'order-' . $order : $via . '-' . $uid . '-' . wp_generate_password( 16, false );
		if ( 'points' === $via ) {
			$cost = Points::on() ? (int) Util::get( 'wh_cost' ) : 0;
			if ( ! $pay || $cost < 1 ) {
				return new \WP_Error( 'wheel', 'الان نوبتی ندارید.' );
			}
			if ( ! Points::spend( $uid, $cost, 'spin', $key ) ) {
				return new \WP_Error( 'wheel', 'امتیاز شما برای چرخاندن کافی نیست.' );
			}
		}
		if ( ! $wpdb->insert( DB::t( 'spins' ), array( 'user_id' => $uid, 'prize' => $prize['k'], 'label' => $prize['label'], 'type' => $prize['type'], 'value' => $prize['value'], 'via' => $via, 'dedupe' => $key, 'created_at' => Util::now() ) ) ) {
			return new \WP_Error( 'wheel', 'الان نوبتی ندارید.' );
		}
		return $prize + array( 'id' => (int) $wpdb->insert_id, 'key' => $key, 'via' => $via );
	}

	/** Hand the prize over; if that fails the turn is given back. @return array|\WP_Error */
	private static function deliver( int $uid, array $p ) {
		global $wpdb;
		$t    = DB::t( 'spins' );
		$code = '';
		$end  = '';
		$text = 'این بار چیزی نبردید.';
		$ok   = true;
		switch ( $p['type'] ) {
			case 'wallet':
				$ok   = Wallet_Batch::single( $uid, '', (float) $p['value'], 'wheel-' . $p['id'], 'جایزهٔ گردونهٔ شانس', false, 'wheel' ) > 0;
				$text = Util::price( $p['value'] ) . ' به کیف پولتان رفت.';
				break;
			case 'points':
				$ok   = Points::give( $uid, (int) $p['value'], 'wheel', 'wheel-' . $p['id'] );
				$text = Util::num( $p['value'] ) . ' امتیاز گرفتید.';
				break;
			case 'percent':
			case 'fixed':
				$issue = self::coupon( $uid, $p );
				$ok    = '' !== (string) ( $issue['code'] ?? '' );
				$code  = (string) ( $issue['code'] ?? '' );
				$end   = ! empty( $issue['expires_at'] ) ? Util::date( Util::ts( $issue['expires_at'] ) ) : '';
				$min   = (float) Util::get( 'wh_min' );
				$text  = 'این کد فقط برای حساب شماست' . ( $min > 0 ? ' و برای خرید بالای ' . Util::price( $min ) . ' کار می‌کند' : '' ) . '.';
				break;
		}
		if ( ! $ok ) {
			$wpdb->delete( $t, array( 'id' => $p['id'] ) );
			if ( 'points' === $p['via'] ) {
				Points::give( $uid, (int) Util::get( 'wh_cost' ), 'spin', $p['key'] . '-back', 'برگشت نوبت' );
			}
			return new \WP_Error( 'wheel', 'جایزه ثبت نشد و نوبتتان سر جایش است. دوباره بزنید.' );
		}
		if ( '' !== $code ) {
			$wpdb->update( $t, array( 'code' => $code ), array( 'id' => $p['id'] ) );
		}
		return array( 'index' => (int) $p['index'], 'label' => $p['label'], 'type' => $p['type'], 'text' => $text, 'code' => $code, 'expiry' => $end );
	}

	private static function coupon( int $uid, array $p ): array {
		$c = Studio::campaign( self::CAMPAIGN, 'گردونهٔ شانس', 'wheel', array( 'mode' => 'unique', 'pattern' => 'LUCK-######', 'owner_only' => 1, 'valid_days' => max( 1, (int) Util::get( 'wh_valid' ) ) ), array( 'min_amount' => (float) Util::get( 'wh_min' ) ) );
		if ( ! $c ) {
			return array();
		}
		$c['config'] = Campaigns::merge( $c['config'], array( 'coupon' => array( 'type' => $p['type'], 'amount' => (float) $p['value'] ) ) ); // Rules are copied into each code.
		return (array) ( Runner::issue( $c, Customers::person( $uid ), 'w' . $p['id'], array( 'contactless' => true, 'context' => 'wheel' ) )['issue'] ?? array() );
	}

	/* ---------- page ---------- */

	private static function state(): array {
		$uid  = get_current_user_id();
		$out  = array( 'title' => (string) Util::get( 'wh_title' ) ?: 'گردونهٔ شانس', 'prizes' => array_column( self::prizes(), 'label' ), 'login' => '', 'nonce' => '', 'turns' => 0, 'hint' => '', 'cost' => 0 );
		if ( ! $uid ) {
			$out['login'] = add_query_arg( 'sd_wheel', 1, wc_get_page_permalink( 'myaccount' ) );
			$out['hint']  = 'برای چرخاندن گردونه وارد حساب خود شوید.';
			return $out;
		}
		$c            = self::chances( $uid );
		$out['nonce'] = wp_create_nonce( 'smartdeal_spin' );
		if ( '' !== $c['barred'] ) {
			$out['hint'] = $c['barred'];
			return $out;
		}
		$out['turns'] = $c['turns'];
		$order        = (float) Util::get( 'wh_order' );
		if ( $c['turns'] > 0 ) {
			$out['hint'] = Util::num( $c['turns'] ) . ' نوبت دارید.';
		} else {
			$out['hint'] = $c['next'] ? 'نوبت بعدی رایگان: ' . Util::date( $c['next'], true ) . '.' : 'نوبتتان تمام شده است.';
			$out['hint'] .= $order > 0 ? ' با هر خرید بالای ' . Util::price( $order ) . ' یک نوبت می‌گیرید.' : '';
			if ( $c['cost'] && $c['points'] >= $c['cost'] ) {
				$out['cost']     = $c['cost'];
				$out['costText'] = 'چرخاندن با ' . Util::num( $c['cost'] ) . ' امتیاز';
			}
		}
		return $out;
	}

	public static function ajax_state(): void {
		nocache_headers();
		self::open() ? wp_send_json_success( self::state() ) : wp_send_json_error();
	}

	public static function ajax_spin(): void {
		$uid = get_current_user_id();
		if ( ! check_ajax_referer( 'smartdeal_spin', 'nonce', false ) || ! Util::rate_limit( 'spin|' . $uid, 30, HOUR_IN_SECONDS ) ) {
			wp_send_json_error( 'صفحه را تازه کنید و دوباره بزنید.' );
		}
		$r = self::spin( $uid, ! empty( $_POST['pay'] ) );
		is_wp_error( $r ) ? wp_send_json_error( $r->get_error_message() ) : wp_send_json_success( $r + array( 'state' => self::state() ) );
	}

	public static function assets(): void {
		$ver = static fn( string $f ): string => SMARTDEAL_VERSION . '-' . (int) @filemtime( SMARTDEAL_DIR . $f ); // phpcs:ignore
		if ( ! wp_style_is( 'smartdeal', 'enqueued' ) ) {
			wp_enqueue_style( 'smartdeal', SMARTDEAL_URL . 'assets/front.css', array(), $ver( 'assets/front.css' ) );
		}
		// Not on pages where people pay.
		$float = Util::get( 'wh_float' ) && ! is_cart() && ! is_checkout();
		wp_enqueue_script( 'smartdeal-wheel', SMARTDEAL_URL . 'assets/wheel.js', array(), $ver( 'assets/wheel.js' ), array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_localize_script( 'smartdeal-wheel', 'SmartDealWheel', array( 'ajax' => admin_url( 'admin-ajax.php' ), 'float' => $float ? ( 'left' === Util::get( 'wh_side' ) ? 'left' : 'right' ) : '', 'open' => isset( $_GET['sd_wheel'] ) && is_user_logged_in() ? 1 : 0, 'label' => (string) Util::get( 'wh_title' ) ?: 'گردونهٔ شانس' ) ); // phpcs:ignore
	}

	/** [smartdeal_wheel] */
	public static function shortcode(): string {
		return self::open() ? '<div class="smartdeal-wheel" data-smartdeal-wheel></div>' : '';
	}

	public static function invite(): void {
		$c = self::chances( get_current_user_id() );
		if ( '' === $c['barred'] && $c['turns'] ) {
			echo '<p class="smartdeal-spin-invite"><button type="button" class="button" data-smartdeal-wheel-open>' . esc_html( Util::num( $c['turns'] ) . ' نوبت گردونهٔ شانس دارید' ) . '</button></p>';
		}
	}

	/** @return array[] */
	public static function recent( int $limit ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'spins' ) . ' ORDER BY id DESC LIMIT %d', $limit ), ARRAY_A ); // phpcs:ignore
	}
}
