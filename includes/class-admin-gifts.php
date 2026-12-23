<?php
/**
 * «کارت هدیه» for the shop: making, listing, voiding and printing cards; also the print form of codes.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput -- Ui helpers and Util::num/price output is escaped or numeric.
final class Admin_Gifts {
	public static function render(): void {
		if ( ! Gifts::on() ) {
			echo '<section class="sd-card"><h3>کارت هدیه خاموش است</h3><p class="sd-lead">کارت هدیه پولی است که یک نفر به دیگری می‌دهد. مشتری آن را می‌خرد یا شما می‌سازید؛ گیرنده با کد کارت یا شمارهٔ خودش آن را به کیف پولش اضافه می‌کند. با روشن شدن آن، کیف پول هم روشن می‌شود.</p>' . Ui::action( 'settings_gifts', array( 'on' => 1 ), 'روشن کردن کارت هدیه', 'sd-btn is-main' ) . '</section>';
			return;
		}
		if ( '' !== Admin::q( 'cards' ) ) {
			self::printer( array( 'what' => 'gifts', 'ids' => Admin::q( 'ids' ), 'pack' => Admin::q( 'pack' ) ), array( 'tab' => 'gifts' ) );
			return;
		}
		if ( '' !== Admin::q( 'pack' ) ) {
			self::table();
			return;
		}
		$t = Gifts::totals();
		echo '<div class="sd-head"><h2>کارت هدیه</h2><div class="sd-exports">' . Admin_Pages::export_buttons( 'gifts' ) . '</div></div><div class="sd-stats"><div><span>استفاده‌نشده</span><strong>' . esc_html( Util::price( $t['open'] ) ) . '</strong></div><div><span>استفاده‌شده</span><strong>' . esc_html( Util::price( $t['used'] ) ) . '</strong></div><div><span>فروخته‌شده به مشتری</span><strong>' . esc_html( Util::price( $t['sold'] ) ) . '</strong></div><div><span>تعداد کارت</span><strong>' . Util::num( $t['n'] ) . '</strong></div></div>';
		if ( ! Cards::ready() ) {
			echo '<div class="sd-note">برای چاپ کارت، افزونهٔ «استودیو فاکتور» نسخهٔ ۰٫۹٫۸ به بالا را نصب کنید. بدون آن، کد کارت با پیامک و خروجی اکسل در دسترس است.</div>';
		}
		$lists = Lists::options();
		echo '<div class="sd-dash is-even"><section class="sd-card"><h3>ساخت کارت</h3><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( 'gifts_make' )
			. Ui::seg( 'target', array( 'one' => 'یک نفر', 'list' => 'یک گروه', 'many' => 'چند کارت بی‌نام' ), 'one' )
			. '<div class="sd-row">' . Ui::field( 'نام و نام خانوادگی', Ui::text( 'name', '', array( 'maxlength' => 100 ) ), '', 'target=one' ) . Ui::field( 'شماره موبایل', Ui::text( 'mobile', '', array( 'dir' => 'ltr', 'inputmode' => 'tel' ) ), 'اختیاری. با این شماره که وارد شود، خودکار به کیف پولش می‌رود.', 'target=one' )
			. Ui::field( 'گروه', Ui::select( 'list', $lists ?: array( 0 => 'هنوز گروهی ندارید' ), 0 ), 'برای هر نفرِ گروه یک کارت.', 'target=list' ) . Ui::field( 'مبلغ هر نفر', Ui::select( 'by', array( 'same' => 'برای همه یکسان', 'column' => 'از ستون «اعتبار» اکسل' ), 'same' ), '', 'target=list' )
			. Ui::field( 'تعداد کارت', Ui::num( 'count', 10, 'کارت' ), 'هرکس کد را داشته باشد استفاده می‌کند؛ مثل پول نقد نگه دارید.', 'target=many' ) . Ui::field( 'مبلغ', Ui::money( 'amount', 0 ), '', 'by=same' ) . '</div>'
			. self::words( array( 'occasion' => '', 'message' => '', 'from' => '' ), 'from_name' )
			. Ui::toggle( 'sms', 0, 'پیامک به گیرنده بفرست', Sms::ready() ? 'با لینک کارت. فقط به کسانی که شماره دارند.' : 'سرویس پیامک هنوز وصل نیست.' )
			. '<button class="sd-btn is-main">ساخت کارت</button></form></section>';

		$s = Util::settings();
		echo '<section class="sd-card"><h3>فروش به مشتری</h3><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( 'settings_gifts' ) . '<input type="hidden" name="save" value="1">' . Ui::toggle( 'gift_sell', $s['gift_sell'], 'مشتری بتواند کارت هدیه بخرد', 'در «حساب کاربری ← کیف پول». برای صفحهٔ جدا، کد کوتاه [smartdeal_gift] را بگذارید.' )
			. Ui::field( 'مبلغ‌های آماده', Ui::area( 'gift_amounts', (string) $s['gift_amounts'], 3, array( 'dir' => 'ltr', 'placeholder' => "500000\n1000000\n2000000" ) ), 'هر مبلغ در یک سطر.' ) . '<div class="sd-row">' . Ui::field( 'حداقل مبلغ', Ui::money( 'gift_min', $s['gift_min'] ) ) . Ui::field( 'حداکثر مبلغ', Ui::money( 'gift_max', $s['gift_max'] ) ) . Ui::field( 'مهلت استفاده', Ui::num( 'gift_days', $s['gift_days'], 'روز' ), 'از روز فعال شدن. خالی = بدون مهلت. برای کارت‌های بعدی.' ) . '</div>'
			. Ui::field( 'متن پیامک', Ui::area( 'gift_sms', (string) $s['gift_sms'], 3 ), '{name} گیرنده، {from} فرستنده، {occasion}، {amount}، {code}، {link}، {shop_name}' ) . Ui::field( 'نام الگوی پیامک (اختیاری)', Ui::text( 'gift_template', $s['gift_template'], array( 'dir' => 'ltr' ) ), 'token کد، token2 مبلغ، token3 مناسبت، token10 فرستنده، token20 گیرنده' )
			. '<button class="sd-btn">ذخیره</button></form></section></div>';
		self::table();
	}

	/** Occasion, message and giver; choosing a known occasion fills its message. */
	public static function words( array $w, string $from = 'from', string $wrap = '%s' ): string {
		$all  = Cards::options()['occasions'];
		$list = '';
		foreach ( $all as $name => $text ) {
			$list .= '<option value="' . esc_attr( $name ) . '" data-text="' . esc_attr( $text ) . '"></option>';
		}
		$n = static fn( string $k ): string => sprintf( $wrap, $k );
		return '<div class="sd-row" data-words>' . Ui::field( 'مناسبت (عنوان کارت)', Ui::text( $n( 'occasion' ), $w['occasion'], array( 'list' => 'sd-occ', 'maxlength' => 60, 'placeholder' => 'هدیهٔ روز پدر', 'data-occ' => 1 ) ) . '<datalist id="sd-occ">' . $list . '</datalist>' ) . Ui::field( 'از طرف', Ui::text( $n( $from ), $w['from'], array( 'maxlength' => 80 ) ) ) . Ui::field( 'پیام روی کارت', Ui::text( $n( 'message' ), $w['message'], array( 'maxlength' => 220, 'data-occ-text' => 1 ) ), '', '', 'is-wide' ) . '</div>';
	}

	private static function table(): void {
		global $wpdb;
		$st   = isset( Gifts::STATUS[ Admin::q( 'status' ) ] ) ? Admin::q( 'status' ) : '';
		$s    = Admin::q( 's' );
		$pack = sanitize_key( Admin::q( 'pack' ) );
		$page = max( 1, absint( Admin::q( 'p', '1' ) ) );
		$rows = self::rows( $st, $s, $pack, 51, 50 * ( $page - 1 ) );
		echo '<div class="sd-head"><h2>' . ( '' !== $pack ? 'کارت‌های همین دسته' : 'کارت‌ها' ) . '</h2>' . ( '' !== $pack ? '<div class="sd-exports">' . ( Cards::ready() ? '<a class="sd-btn is-main" href="' . esc_url( Admin::url( array( 'tab' => 'gifts', 'cards' => 1, 'pack' => $pack ) ) ) . '">چاپ همهٔ این دسته</a>' : '' ) . '<a class="sd-btn is-small" href="' . esc_url( Admin::url( array( 'tab' => 'gifts' ) ) ) . '">همهٔ کارت‌ها</a></div>' : '' ) . '</div><form class="sd-filter" method="get"><input type="hidden" name="page" value="' . esc_attr( Admin::PAGE ) . '"><input type="hidden" name="tab" value="gifts">' . Ui::select( 'status', array( '' => 'همهٔ وضعیت‌ها' ) + Gifts::STATUS, $st, array( 'aria-label' => 'وضعیت' ) ) . Ui::text( 's', $s, array( 'type' => 'search', 'placeholder' => 'کد، نام یا موبایل', 'aria-label' => 'جستجو' ) ) . '<button class="sd-btn">جستجو</button></form>';
		if ( ! $rows ) {
			echo '<p class="sd-empty">' . ( '' !== $s . $st ? 'کارتی با این مشخصات نیست.' : 'هنوز کارتی ساخته نشده است.' ) . '</p>';
			return;
		}
		self::pick_open( 'gifts' );
		echo '<div class="sd-tablewrap"><table class="sd-table"><thead><tr>' . self::pick_head() . '<th>کد</th><th>گیرنده</th><th>مبلغ</th><th>مناسبت</th><th>منبع</th><th>وضعیت</th><th>مهلت</th><th></th></tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, 50 ) as $g ) {
			$open  = 'active' === $g['status'];
			$order = (int) $g['order_id'] ? wc_get_order( (int) $g['order_id'] ) : null;
			$from  = 'buy' === $g['source'] ? 'خرید مشتری' . ( $order && current_user_can( 'edit_shop_orders' ) ? '<small><a href="' . esc_url( $order->get_edit_order_url() ) . '">سفارش ' . esc_html( Util::fa( $order->get_order_number() ) ) . '</a></small>' : '' ) : 'فروشگاه<small><a href="' . esc_url( Admin::url( array( 'tab' => 'gifts', 'pack' => $g['pack'] ) ) ) . '">همین دسته</a></small>';
			$used  = 'used' === $g['status'] ? get_userdata( (int) $g['used_by'] ) : null;
			echo '<tr>' . self::pick_cell( (int) $g['id'], $open ) . '<td><code dir="ltr">' . esc_html( $g['code'] ) . '</code></td><td>' . esc_html( $g['name'] ?: '—' ) . '<small dir="ltr">' . esc_html( $g['mobile'] ) . '</small></td><td>' . esc_html( Util::price( $g['amount'] ) ) . '</td><td>' . esc_html( $g['occasion'] ?: '—' ) . '</td><td>' . $from . '</td><td>' . Ui::badge( array( 'wait' => 'queued', 'active' => 'active', 'used' => 'used', 'void' => 'cancelled' )[ $g['status'] ], Gifts::STATUS[ $g['status'] ] ) . ( $used ? '<small>' . esc_html( $used->display_name . '، ' . Util::date( Util::ts( $g['used_at'] ) ) ) . ( (int) $g['batch_id'] ? '' : ' · واریز ناتمام؛ کیف پول او را بررسی کنید' ) . '</small>' : '' ) . ( $open && 3 === (int) $g['notify'] ? '<small class="is-bad">پیامک نرفت</small>' : '' ) . '</td><td>' . esc_html( $g['expires_at'] ? Util::date( Util::ts( $g['expires_at'] ) ) : '—' ) . '</td><td class="sd-acts">' . ( $open && Cards::ready() ? '<a class="sd-btn is-small" href="' . esc_url( Admin::url( array( 'tab' => 'gifts', 'cards' => 1, 'ids' => $g['id'] ) ) ) . '">چاپ</a> ' : '' ) . ( $open && 'shop' === $g['source'] ? Ui::action( 'gifts_void', array( 'id' => $g['id'] ), 'باطل', 'sd-btn is-small is-danger', 'این کارت باطل شود؟ کد آن دیگر کار نمی‌کند.' ) : '' ) . '</td></tr>';
		}
		echo '</tbody></table></div>' . Ui::pager( $page, count( $rows ) > 50, array( 'tab' => 'gifts', 'status' => $st, 's' => $s, 'pack' => $pack ) );
	}

	/** @return array[] */
	public static function rows( string $status, string $search, string $pack, int $limit, int $offset = 0 ): array {
		global $wpdb;
		$w = '' !== $status ? $wpdb->prepare( 'status = %s', $status ) : "status <> 'wait'";
		$w .= '' !== $pack ? $wpdb->prepare( ' AND pack = %s', $pack ) : '';
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( Util::text( Util::digits( $search ) ) ) . '%';
			$w   .= $wpdb->prepare( ' AND (code LIKE %s OR name LIKE %s OR mobile LIKE %s)', $like, $like, $like );
		}
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'gifts' ) . " WHERE $w ORDER BY id DESC LIMIT %d OFFSET %d", $limit, $offset ), ARRAY_A ); // phpcs:ignore
	}

	/* ---------- choosing rows ---------- */

	/** A tiny form outside the table: the checkboxes belong to it by «form», so row buttons keep their own forms. */
	public static function pick_open( string $tab ): void {
		if ( Cards::ready() ) {
			echo '<form id="sd-pick" class="sd-exports sd-pickbar" method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( Admin::PAGE ) . '"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '"><input type="hidden" name="cards" value="1"><input type="hidden" name="ids" data-pick-ids><button class="sd-btn is-small" disabled data-pick-go>چاپ کارت انتخاب‌شده‌ها</button></form>';
		}
	}

	public static function pick_head(): string {
		return Cards::ready() ? '<th><input type="checkbox" data-pick-all aria-label="انتخاب همه"></th>' : '';
	}

	public static function pick_cell( int $id, bool $can ): string {
		return Cards::ready() ? '<td>' . ( $can ? '<input type="checkbox" data-pick value="' . $id . '" aria-label="انتخاب">' : '' ) . '</td>' : '';
	}

	/* ---------- print form ---------- */

	/** @param array $q what to print @param array $back address of the list */
	public static function printer( array $q, array $back ): void {
		if ( ! Cards::ready() ) {
			echo '<div class="sd-note">برای چاپ کارت، افزونهٔ «استودیو فاکتور» نسخهٔ ۰٫۹٫۸ به بالا را نصب و فعال کنید.</div>';
			return;
		}
		$cards = Cards::collect( $q );
		$o     = Cards::options();
		$c     = absint( $q['campaign'] ?? 0 ) ? Campaigns::get( absint( $q['campaign'] ) ) : null;
		$link  = '<a class="sd-btn is-small" href="' . esc_url( Admin::url( $back ) ) . '">بازگشت</a>';
		echo '<div class="sd-head"><h2>چاپ کارت هدیه' . ( $c ? '، ' . esc_html( $c['name'] ) : '' ) . '</h2>' . $link . '</div>';
		if ( $c ) { // A group narrows personal codes, and gives names to a shared one.
			echo '<form class="sd-filter" method="get"><input type="hidden" name="page" value="' . esc_attr( Admin::PAGE ) . '"><input type="hidden" name="tab" value="codes"><input type="hidden" name="cards" value="1"><input type="hidden" name="campaign" value="' . (int) $c['id'] . '">' . Ui::select( 'list', array( 0 => 'shared' === $c['config']['coupon']['mode'] ? 'یک کارت بی‌نام' : 'همهٔ گیرندگان' ) + Lists::options(), absint( $q['list'] ?? 0 ), array( 'aria-label' => 'گروه' ) ) . '<button class="sd-btn">فقط این گروه</button></form>';
		}
		if ( ! $cards ) {
			echo '<p class="sd-empty">کارتی برای چاپ نیست. کدهای استفاده‌شده، باطل یا بدون گیرنده چاپ نمی‌شوند.</p>';
			return;
		}
		$first = $cards[0];
		$same  = static fn( string $k ): string => 1 === count( array_unique( array_column( $cards, $k ) ) ) ? $first[ $k ] : '';
		$words = array( 'occasion' => $same( 'occasion' ), 'message' => $same( 'message' ), 'from' => $same( 'from' ) );
		echo '<form class="sd-editor" method="post" target="sd-card-view" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-print>' . Ui::hidden( 'gifts' === ( $q['what'] ?? '' ) ? 'gifts_print' : 'cards_print' );
		foreach ( array( 'what', 'ids', 'pack', 'campaign', 'list' ) as $k ) {
			echo '<input type="hidden" name="' . $k . '" value="' . esc_attr( (string) ( $q[ $k ] ?? '' ) ) . '">';
		}
		echo '<div class="sd-main"><section class="sd-card"><p class="sd-lead"><b>' . Util::num( count( $cards ) ) . ' کارت</b>' . ( 1000 === count( $cards ) ? ' (هر بار حداکثر ۱۰۰۰ کارت)' : '' ) . '. اینجا هر چه بنویسید روی همهٔ این کارت‌ها چاپ می‌شود؛ خالی = متن خود هر کارت.</p>' . self::words( $words ) . '<div class="sd-row">' . Ui::field( 'طرح', Ui::select( 'design', $o['designs'], $o['now']['design'] ), 'رنگ، لوگو و مناسبت‌ها در «استودیو فاکتور ← کارت هدیه» است.' ) . Ui::field( 'اندازه', Ui::select( 'size', $o['sizes'], $o['now']['size'] ) ) . Ui::field( 'کاغذ', Ui::select( 'sheet', array( 'a4' => 'چند کارت روی A4', 'single' => 'هر کارت یک صفحه' ), $o['now']['sheet'] ) ) . '</div></section><iframe name="sd-card-view" class="sd-cardview" title="پیش‌نمایش کارت‌ها"></iframe></div><aside class="sd-side"><div class="sd-card"><button class="sd-btn is-main is-block" formtarget="_blank">باز کردن صفحهٔ چاپ</button><button class="sd-btn is-block">تازه کردن پیش‌نمایش</button></div></aside></form>';
	}
}
