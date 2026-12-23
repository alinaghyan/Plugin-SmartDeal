<?php
/**
 * Wallet for the customer: paying in the cart and checkout (classic and block), and «کیف پول» in the account.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Wallet_Front {
	public const ENDPOINT = 'smartdeal-wallet';

	public static function init(): void {
		add_action( 'woocommerce_checkout_create_order_fee_item', array( self::class, 'order_fee' ), 10, 3 );
		add_action( 'init', static fn() => add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES ) );
		add_filter( 'woocommerce_get_query_vars', static fn( $v ) => (array) $v + array( self::ENDPOINT => self::ENDPOINT ) );
		if ( ! Wallet::on() ) {
			return;
		}
		add_action( 'woocommerce_cart_calculate_fees', array( self::class, 'fee' ), 999 );
		add_action( 'woocommerce_before_cart_totals', array( self::class, 'box' ) );
		add_action( 'woocommerce_before_checkout_form', array( self::class, 'box' ), 15 );
		add_filter( 'render_block', array( self::class, 'block_box' ), 10, 2 );
		add_action( 'wp_ajax_smartdeal_wallet', array( self::class, 'ajax' ) );
		add_action( 'woocommerce_blocks_loaded', array( self::class, 'store_api' ) );
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::store_api();
		}
		add_filter( 'woocommerce_account_menu_items', array( self::class, 'menu' ), 11 );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', static fn() => 'کیف پول' );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( self::class, 'page' ) );
	}

	/* ---------- cart ---------- */

	/** Organization id → most it may pay of this cart, for organizations with category rules. */
	private static array $caps = array();

	private static function chosen(): bool {
		return ! WC()->session || 'no' !== WC()->session->get( 'smartdeal_wallet' );
	}

	/** Money this visitor could use right now. */
	private static function available(): float {
		$uid = get_current_user_id();
		if ( ! $uid || ! Wallet::own() ) {
			return 0.0;
		}
		Wallet::claim( $uid );
		Gifts::claim( $uid );
		return max( 0.0, Wallet::balance( Wallet::holder( $uid ), Credit::waiting_order() ) );
	}

	/** Last fee of the cart: everything after coupons, shipping and other fees; taxes stay for the gateway. */
	public static function fee( $cart ): void {
		if ( ( is_admin() && ! wp_doing_ajax() ) || ! self::chosen() ) {
			return;
		}
		self::$caps = array();
		$have       = self::usable( $cart, self::available() );
		if ( $have <= 0 ) {
			return;
		}
		$due = (float) $cart->get_shipping_total();
		foreach ( $cart->get_cart() as $item ) {
			$due += (float) ( $item['line_total'] ?? 0 );
		}
		foreach ( $cart->get_fees() as $f ) {
			$due += (float) $f->amount;
		}
		$unit = 10 ** wc_get_price_decimals();
		$pay  = floor( min( $have, $due ) * $unit + 0.0001 ) / $unit;
		if ( $pay > 0 ) {
			$cart->fees_api()->add_fee( array( 'id' => 'smartdeal_wallet', 'name' => 'پرداخت از کیف پول', 'amount' => -$pay, 'taxable' => false ) );
		}
	}

	public static function order_fee( $item, $key, $fee ): void {
		if ( 'smartdeal_wallet' === ( $fee->id ?? $key ) ) {
			$item->update_meta_data( Wallet::META, 1 );
			$item->update_meta_data( Wallet::CAPS, self::$caps ? wp_json_encode( self::$caps ) : '' );
		}
	}

	/** Balance minus organization money that is not allowed to pay for what is in the cart. */
	private static function usable( $cart, float $have ): float {
		if ( $have <= 0 || ! Orgs::on() ) {
			return $have;
		}
		$uid = get_current_user_id();
		foreach ( Org_Credit::restricted_money( $uid ) as $id => $left ) {
			$org = Orgs::get( $id );
			$sum = 0.0;
			foreach ( $cart->get_cart() as $item ) {
				$sum += Orgs::allows( $org, (int) $item['product_id'] ) ? (float) ( $item['line_total'] ?? 0 ) : 0;
			}
			self::$caps[ $id ] = min( $left, $sum );
			$have             -= max( 0.0, $left - $sum );
		}
		return max( 0.0, $have );
	}

	private static function html(): string {
		$have = self::available();
		if ( $have <= 0 ) {
			return '';
		}
		$cart = WC()->cart;
		$can  = $cart ? self::usable( $cart, $have ) : $have;
		$note = $can < $have - 0.01 ? '<small>' . esc_html( $can > 0 ? 'برای این سبد تا ' . Util::price( $can ) . ' قابل استفاده است؛ بقیه فقط برای دسته‌هایی است که سازمان شما تعیین کرده.' : 'این موجودی فقط برای دسته‌هایی است که سازمان شما تعیین کرده.' ) . '</small>' : '';
		return '<div class="smartdeal-wallet"><label><input type="checkbox" data-smartdeal-wallet' . checked( self::chosen(), true, false ) . '> <span>استفاده از کیف پول <b>(موجودی: ' . esc_html( Util::price( $have ) ) . ')</b>' . $note . '</span></label></div>';
	}

	public static function box(): void {
		echo self::html(); // phpcs:ignore -- escaped above.
	}

	public static function block_box( $html, $block ) {
		return in_array( $block['blockName'] ?? '', array( 'woocommerce/checkout', 'woocommerce/cart' ), true ) && ! is_admin() ? self::html() . $html : $html;
	}

	private static function choose( bool $yes ): void {
		if ( WC()->session ) {
			WC()->session->set( 'smartdeal_wallet', $yes ? 'yes' : 'no' );
		}
	}

	public static function ajax(): void {
		check_ajax_referer( 'smartdeal_wallet', 'nonce' );
		self::choose( ! empty( $_POST['on'] ) );
		wp_send_json_success();
	}

	public static function store_api(): void {
		static $done = false;
		if ( ! $done && function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			$done = true;
			woocommerce_store_api_register_update_callback( array( 'namespace' => 'smartdeal', 'callback' => static fn( $data ) => self::choose( ! empty( $data['wallet'] ) ) ) );
		}
	}

	/* ---------- account ---------- */

	public static function menu( $items ) {
		if ( ! Wallet::own() && ! Gifts::on() && ! Orgs::of_employee( get_current_user_id() ) && ! Org_Salary::mine( get_current_user_id() ) ) {
			return $items; // The other wallet plugin has its own page.
		}
		$out = array();
		foreach ( (array) $items as $k => $v ) {
			if ( 'customer-logout' === $k ) {
				$out[ self::ENDPOINT ] = 'کیف پول';
			}
			$out[ $k ] = $v;
		}
		return $out + array( self::ENDPOINT => 'کیف پول' );
	}

	public static function page(): void {
		$uid = get_current_user_id();
		if ( ! $uid ) {
			return;
		}
		self::org_box( $uid );
		Gifts::claim( $uid );
		if ( ! Wallet::own() ) {
			Gift_Front::section( $uid );
			return;
		}
		echo '<div class="smartdeal-balance"><span>موجودی کیف پول</span><strong>' . esc_html( Util::price( Wallet::user_balance( $uid ) ) ) . '</strong><small>در صفحهٔ پرداخت خودکار از مبلغ سفارش کم می‌شود.</small></div>';
		Gift_Front::section( $uid );
		$rows = array_filter( Wallet::history( Wallet::holder( $uid ), 60 ), static fn( $r ) => in_array( $r['status'], array( 'done', 'held' ), true ) );
		if ( ! $rows ) {
			echo '<p class="woocommerce-info">هنوز تراکنشی ندارید.</p>';
			return;
		}
		echo '<table class="shop_table shop_table_responsive"><thead><tr><th>تاریخ</th><th>شرح</th><th>مبلغ</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$what = Wallet::TYPES[ $r['type'] ] ?? '';
			$what = (int) $r['order_id'] ? $what . ' ' . Util::fa( '#' . $r['order_id'] ) . ( 'held' === $r['status'] ? ' (در انتظار پرداخت)' : '' ) : ( $r['note'] ?: $what );
			echo '<tr><td data-title="تاریخ">' . esc_html( Util::date( Util::ts( $r['created_at'] ) ) ) . '</td><td data-title="شرح">' . esc_html( $what ) . '</td><td data-title="مبلغ">' . esc_html( ( (float) $r['amount'] > 0 ? 'واریز ' : 'برداشت ' ) . Util::price( abs( (float) $r['amount'] ) ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** Credit from the employer and purchases withheld from salary. */
	private static function org_box( int $uid ): void {
		foreach ( Orgs::of_employee( $uid ) as $x ) {
			$p     = Org_Credit::people( $x['org'] )[ $x['member']['value'] ] ?? array( 'left' => 0 );
			$parts = array();
			if ( $p['left'] > 0 ) {
				$parts[] = 'اعتبار باقی‌مانده: ' . Util::price( $p['left'] );
			}
			$offer = Org_Salary::offer( $uid );
			if ( $offer && $offer['org']['id'] === $x['org']['id'] ) {
				$parts[] = 'سقف آزاد خرید از حقوق: ' . Util::price( $offer['left'] );
			}
			if ( $parts ) {
				echo '<p class="woocommerce-info">' . esc_html( $x['org']['name'] . ' | ' . implode( ' | ', $parts ) ) . '</p>';
			}
		}
		$dues = Org_Salary::mine( $uid );
		if ( ! $dues ) {
			return;
		}
		echo '<h3>اقساط کسر از حقوق</h3><table class="shop_table shop_table_responsive"><thead><tr><th>ماه کسر</th><th>سفارش</th><th>قسط</th><th>مبلغ</th><th>وضعیت</th></tr></thead><tbody>';
		$seen  = array();
		$state = array( 'wait' => 'در انتظار تأیید سازمان', 'open' => 'در نوبت کسر', 'billed' => 'به سازمان اعلام شد', 'paid' => 'تسویه شد' );
		foreach ( $dues as $d ) {
			$n = (int) $d['n'] > 0 ? Util::fa( $d['n'] . ' از ' . $d['parts'] ) : 'اصلاح';
			echo '<tr><td data-title="ماه کسر">' . esc_html( Orgs::period_label( $d['period'] ) ) . '</td><td data-title="سفارش">' . esc_html( Util::fa( '#' . $d['order_id'] ) ) . ( ! isset( $seen[ $d['order_id'] ] ) && Consent::of_order( (int) $d['order_id'] ) ? ' <a target="_blank" href="' . esc_url( add_query_arg( 'sd_consent', (int) $d['order_id'], home_url( '/' ) ) ) . '">رضایت‌نامه</a>' : '' ) . '</td><td data-title="قسط">' . esc_html( $n ) . '</td><td data-title="مبلغ">' . esc_html( ( (float) $d['amount'] < 0 ? 'برگشت ' : '' ) . Util::price( abs( (float) $d['amount'] ) ) ) . '</td><td data-title="وضعیت">' . esc_html( $state[ $d['status'] ] ?? '' ) . '</td></tr>';
			$seen[ $d['order_id'] ] = true;
		}
		echo '</tbody></table>';
	}
}
