<?php
/**
 * Gift cards for customers: buying, typing a code, the online card, and «[smartdeal_gift]».
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Gift_Front {
	public static function init(): void {
		add_shortcode( 'smartdeal_gift', array( self::class, 'shortcode' ) );
		add_action( 'template_redirect', array( self::class, 'card' ), 2 );
		add_action( 'template_redirect', array( self::class, 'post' ), 3 );
		add_filter( 'woocommerce_coupon_error', array( self::class, 'not_a_coupon' ), 10, 3 );
	}

	/** People try the code in the coupon box; say where it belongs. */
	public static function not_a_coupon( $text, $code = 0, $coupon = null ) {
		$g = $coupon instanceof \WC_Coupon && Gifts::on() && Util::rate_limit( 'gift_' . Util::ip(), 30, HOUR_IN_SECONDS ) ? Gifts::by_code( $coupon->get_code() ) : null;
		return $g && 'wait' !== $g['status'] ? 'این کد کارت هدیه است. آن را در «حساب کاربری ← کیف پول» وارد کنید تا مبلغش از همین سفارش کم شود.' : $text;
	}

	/* ---------- requests ---------- */

	public static function post(): void {
		$do = isset( $_POST['smartdeal_gift'] ) ? sanitize_key( $_POST['smartdeal_gift'] ) : ''; // phpcs:ignore -- checked below.
		if ( '' === $do || ! is_user_logged_in() || ! Gifts::on() ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['_sdg'] ?? '' ), 'smartdeal_gift' ) ) {
			wc_add_notice( 'صفحه قدیمی شده بود؛ دوباره امتحان کنید.', 'error' );
			return;
		}
		$in = wp_unslash( $_POST );
		if ( 'buy' === $do ) {
			$url = Gifts::buy( $in );
			if ( ! is_wp_error( $url ) ) {
				wp_safe_redirect( $url );
				exit;
			}
			wc_add_notice( $url->get_error_message(), 'error' ); // The form below keeps what was typed.
			return;
		}
		$v = Gifts::redeem_code( is_string( $in['code'] ?? null ) ? $in['code'] : '', get_current_user_id() );
		wc_add_notice( is_wp_error( $v ) ? $v->get_error_message() : Util::price( $v ) . ' به کیف پول شما اضافه شد.', is_wp_error( $v ) ? 'error' : 'success' );
		wp_safe_redirect( wc_get_account_endpoint_url( Wallet_Front::ENDPOINT ) );
		exit;
	}

	/** Online card behind the link in the SMS and the QR code; the buyer's print page with «p=1». */
	public static function card(): void {
		$token = isset( $_GET['sd_card'] ) && is_string( $_GET['sd_card'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', $_GET['sd_card'] ) : ''; // phpcs:ignore
		if ( '' === $token ) {
			return;
		}
		$g    = Util::rate_limit( 'card_' . Util::ip(), 120, HOUR_IN_SECONDS ) ? Gifts::by_token( $token ) : null;
		$home = add_query_arg( 'gift', rawurlencode( $g['code'] ?? '' ), wc_get_account_endpoint_url( Wallet_Front::ENDPOINT ) );
		if ( ! $g || ! in_array( $g['status'], array( 'active', 'used' ), true ) ) {
			wp_die( 'این کارت هدیه پیدا نشد یا دیگر معتبر نیست.', 'کارت هدیه', array( 'response' => 404 ) );
		}
		if ( 'used' === $g['status'] || ! Cards::ready() ) {
			wp_safe_redirect( 'used' === $g['status'] ? wc_get_account_endpoint_url( Wallet_Front::ENDPOINT ) : $home );
			exit;
		}
		$card = Cards::from_gift( $g );
		$mine = get_current_user_id() && (int) $g['buyer_id'] === get_current_user_id();
		$card['message'] = $card['message'] ?: ( Cards::options()['occasions'][ $card['occasion'] ] ?? '' );
		Cards::output( $mine && ! empty( $_GET['p'] ) ? Cards::html( array( $card ), array( 'sheet' => 'single' ) ) : \PersianInvoiceStudio\GiftCards\GiftCardRenderer::page( array( $card ), array( 'view' => 'screen', 'action' => array( 'افزودن به کیف پول', $home ) ) ) ); // phpcs:ignore
	}

	/* ---------- pages ---------- */

	private static function form( string $do ): string {
		return '<form method="post" class="smartdeal-giftform"><input type="hidden" name="smartdeal_gift" value="' . $do . '"><input type="hidden" name="_sdg" value="' . esc_attr( wp_create_nonce( 'smartdeal_gift' ) ) . '">';
	}

	private static function input( string $name, string $label, string $attr = '' ): string {
		$v = isset( $_POST['smartdeal_gift'], $_POST[ $name ] ) && 'buy' === $_POST['smartdeal_gift'] && is_string( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : ''; // phpcs:ignore
		return '<p class="form-row"><label for="sdg-' . $name . '">' . esc_html( $label ) . '</label><input class="input-text" id="sdg-' . $name . '" name="' . $name . '" value="' . esc_attr( $v ) . '" ' . $attr . '></p>';
	}

	private static function buy_form(): string {
		$html = self::form( 'buy' ) . '<div class="smartdeal-amounts" role="group" aria-label="مبلغ‌های آماده">';
		foreach ( Gifts::amounts() as $v ) {
			$html .= '<button type="button" class="button" data-gift-amount="' . esc_attr( (string) $v ) . '">' . esc_html( Util::price( $v ) ) . '</button>';
		}
		$html .= '</div><div class="smartdeal-giftgrid">' . self::input( 'amount', 'مبلغ (' . html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) . ')', 'inputmode="numeric" autocomplete="off" required' ) . self::input( 'name', 'نام و نام خانوادگی گیرنده', 'maxlength="100" required' ) . self::input( 'mobile', 'موبایل گیرنده (اختیاری)', 'dir="ltr" inputmode="tel" placeholder="09123456789"' ) . self::input( 'send_at', 'تاریخ ارسال پیامک (خالی = همین حالا)', 'placeholder="' . esc_attr( Util::date( time() + WEEK_IN_SECONDS ) ) . '"' ) . self::input( 'occasion', 'مناسبت', 'maxlength="60" list="sdg-occ" placeholder="هدیهٔ تولد"' ) . self::input( 'from_name', 'از طرف', 'maxlength="80"' ) . '</div><datalist id="sdg-occ">';
		foreach ( array_keys( Cards::options()['occasions'] ) as $o ) {
			$html .= '<option value="' . esc_attr( $o ) . '"></option>';
		}
		return $html . '</datalist>' . self::input( 'message', 'پیام شما روی کارت', 'maxlength="220"' ) . '<p class="smartdeal-note">بدون شماره موبایل هم می‌شود: کد کارت را بعد از پرداخت خودتان ' . ( Cards::ready() ? 'چاپ کنید یا بفرستید.' : 'می‌فرستید.' ) . '</p><button class="button alt">خرید کارت هدیه</button></form>';
	}

	public static function shortcode(): string {
		if ( ! Gifts::on() || ! Util::get( 'gift_sell' ) ) {
			return '';
		}
		wp_enqueue_style( 'smartdeal', SMARTDEAL_URL . 'assets/front.css', array(), SMARTDEAL_VERSION );
		if ( ! is_user_logged_in() ) {
			return '<p><a class="button" href="' . esc_url( wc_get_page_permalink( 'myaccount' ) ) . '">برای خرید کارت هدیه وارد شوید</a></p>';
		}
		return '<div class="smartdeal-gift" dir="rtl">' . ( function_exists( 'wc_print_notices' ) ? wc_print_notices( true ) : '' ) . self::buy_form() . '</div>' . self::script();
	}

	private static function script(): string {
		return '<script>document.querySelectorAll("[data-gift-amount]").forEach(function(b){b.addEventListener("click",function(){var i=b.closest("form").elements.amount;i.value=b.dataset.giftAmount;i.focus();});});</script>';
	}

	/** Part of «کیف پول» in the account. */
	public static function section( int $uid ): void {
		global $wpdb;
		if ( ! Gifts::on() ) {
			return;
		}
		$typed = isset( $_GET['gift'] ) && is_string( $_GET['gift'] ) ? sanitize_text_field( wp_unslash( $_GET['gift'] ) ) : ''; // phpcs:ignore
		echo '<section id="smartdeal-gifts" class="smartdeal-gift" dir="rtl"><h3>کارت هدیه</h3>' . self::form( 'use' ) . '<p class="form-row smartdeal-code-row"><label for="sdg-code">کد کارت هدیه</label><input class="input-text" id="sdg-code" name="code" dir="ltr" autocomplete="off" required placeholder="XXXX-XXXX-XXXX" value="' . esc_attr( $typed ) . '"><button class="button">افزودن به کیف پول</button></p></form>'; // phpcs:ignore -- escaped parts.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'gifts' ) . " WHERE buyer_id = %d AND status <> 'wait' ORDER BY id DESC LIMIT 30", $uid ), ARRAY_A ); // phpcs:ignore
		if ( $rows ) {
			echo '<h4>کارت‌هایی که خریده‌اید</h4><table class="shop_table shop_table_responsive"><thead><tr><th>برای</th><th>مبلغ</th><th>کد</th><th>وضعیت</th><th></th></tr></thead><tbody>';
			foreach ( $rows as $g ) {
				$open = 'active' === $g['status'];
				echo '<tr><td data-title="برای">' . esc_html( $g['name'] ?: '—' ) . '</td><td data-title="مبلغ">' . esc_html( Util::price( $g['amount'] ) ) . '</td><td data-title="کد"><code dir="ltr">' . esc_html( $g['code'] ) . '</code></td><td data-title="وضعیت">' . esc_html( Gifts::STATUS[ $g['status'] ] . ( $open && $g['send_at'] && Util::ts( $g['send_at'] ) > time() ? '، ارسال در ' . Util::date( Util::ts( $g['send_at'] ) ) : '' ) ) . '</td><td>' . ( $open && Cards::ready() ? '<a class="button" target="_blank" href="' . esc_url( add_query_arg( 'p', 1, Gifts::url( $g ) ) ) . '">چاپ کارت</a>' : '' ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( Util::get( 'gift_sell' ) ) {
			echo '<details' . ( isset( $_POST['smartdeal_gift'] ) ? ' open' : '' ) . '><summary>خرید کارت هدیه برای دیگری</summary>' . self::buy_form() . '</details>' . self::script(); // phpcs:ignore
		}
		echo '</section>';
	}
}
