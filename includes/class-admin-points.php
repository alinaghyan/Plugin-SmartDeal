<?php
/**
 * Points (a part of «باشگاه و امتیاز») and the lucky wheel tab.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Admin_Points {
	private static function unit(): string {
		return html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' );
	}

	/** Part of the loyalty form. */
	public static function fields( array $s ): void {
		// phpcs:disable WordPress.Security.EscapeOutput -- Ui helpers return escaped markup.
		echo '<section class="sd-card"><h3>امتیاز</h3>' . Ui::toggle( 'pt_on', $s['pt_on'], 'مشتری با خرید امتیاز جمع کند', 'کنار کش‌بک یا به جای آن. مشتری امتیازش را خودش به پول کیف پول تبدیل می‌کند.' ) . '<div' . Ui::when( 'pt_on=1' ) . '><div class="sd-row">'
			. Ui::field( 'هر چند ' . self::unit() . ' خرید، ۱ امتیاز', Ui::num( 'pt_per', $s['pt_per'], self::unit(), array( 'data-money' => 1 ) ) )
			. Ui::field( 'هر امتیاز چند ' . self::unit() . ' می‌ارزد', Ui::num( 'pt_value', $s['pt_value'], self::unit(), array( 'data-money' => 1 ) ), 'خالی = امتیاز به پول تبدیل نمی‌شود و فقط خرج گردونه می‌شود.' )
			. Ui::field( 'حداقل برای تبدیل', Ui::num( 'pt_min', $s['pt_min'], 'امتیاز' ) )
			. Ui::field( 'امتیاز تا کی بماند', Ui::num( 'pt_months', $s['pt_months'], 'ماه' ), 'خالی = همیشه' ) . '</div><div class="sd-row">'
			. Ui::field( 'هدیهٔ عضویت', Ui::num( 'pt_signup', $s['pt_signup'], 'امتیاز' ), 'خالی = هیچ' )
			. Ui::field( 'نظر برای کالای خریداری‌شده', Ui::num( 'pt_review', $s['pt_review'], 'امتیاز' ), 'بعد از تأیید نظر؛ برای هر کالا یک بار' ) . '</div>';
		$rate = (float) $s['pt_per'] > 0 ? (float) $s['pt_value'] / (float) $s['pt_per'] * 100 : 0;
		if ( $s['pt_on'] && $rate > 0 ) {
			echo '<p class="sd-hint">' . esc_html( 'با این عددها حدود ' . Util::fa( (string) round( $rate, 2 ) ) . '٪ هر خرید به مشتری برمی‌گردد.' ) . '</p>';
		}
		echo '</div></section>';
		// phpcs:enable
	}

	public static function posted( array $in ): array {
		return array(
			'pt_on'     => empty( $in['pt_on'] ) ? 0 : 1,
			'pt_per'    => Util::amount( $in['pt_per'] ?? 0 ),
			'pt_value'  => Util::amount( $in['pt_value'] ?? 0 ),
			'pt_min'    => (int) Util::amount( $in['pt_min'] ?? 0 ),
			'pt_months' => min( 120, (int) Util::amount( $in['pt_months'] ?? 0 ) ),
			'pt_signup' => min( 1000000, (int) Util::amount( $in['pt_signup'] ?? 0 ) ),
			'pt_review' => min( 1000000, (int) Util::amount( $in['pt_review'] ?? 0 ) ),
		);
	}

	private static function who( int $uid ): string {
		$p = Customers::person( $uid );
		return trim( ( $p['first_name'] ?? '' ) . ' ' . ( $p['last_name'] ?? '' ) ) ?: (string) ( get_userdata( $uid )->display_name ?? '' );
	}

	public static function points(): void {
		$t   = Points::totals();
		$top = Points::top( 10 );
		// phpcs:disable WordPress.Security.EscapeOutput
		echo '<section class="sd-card"><div class="sd-between"><h3>امتیاز مشتریان</h3>' . Admin_Pages::export_buttons( 'points' ) . '</div><p>' . esc_html( Util::num( $t['points'] ) . ' امتیاز دست ' . Util::num( $t['people'] ) . ' نفر است' . ( $t['money'] > 0 ? ' که اگر همه تبدیل کنند ' . Util::price( $t['money'] ) . ' می‌شود' : '' ) . '. تا حالا ' . Util::price( $t['redeemed'] ) . ' به کیف پول‌ها رفته است.' ) . '</p>';
		if ( $top ) {
			echo '<div class="sd-tablewrap"><table class="sd-table"><thead><tr><th>مشتری</th><th>موبایل</th><th>امتیاز</th></tr></thead><tbody>';
			foreach ( $top as $r ) {
				echo '<tr><td>' . esc_html( self::who( (int) $r['user_id'] ) ) . '</td><td dir="ltr">' . esc_html( Customers::user_mobile( (int) $r['user_id'] ) ) . '</td><td>' . esc_html( Util::num( $r['n'] ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '<details class="sd-fold"><summary>دادن یا کم کردن امتیاز یک نفر</summary><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( 'settings_points' ) . Ui::seg( 'sign', array( 'plus' => 'دادن', 'minus' => 'کم کردن' ), 'plus' ) . '<div class="sd-row">' . Ui::field( 'موبایل یا ایمیل مشتری', Ui::text( 'who', '', array( 'dir' => 'ltr', 'required' => 'required' ) ) ) . Ui::field( 'چند امتیاز', Ui::num( 'n', 0, 'امتیاز' ) ) . Ui::field( 'بابت', Ui::text( 'note', '', array( 'maxlength' => 100 ) ), 'مشتری این را می‌بیند.' ) . '</div><button class="sd-btn is-main">ثبت</button></form></details></section>';
		// phpcs:enable
	}

	public static function give( array $in ): void {
		$who = trim( Util::digits( sanitize_text_field( is_string( $in['who'] ?? null ) ? $in['who'] : '' ) ) );
		$m   = Util::mobile( $who );
		$uid = '' !== $m ? Wallet::owner( $m ) : 0;
		if ( ! $uid && '' !== $m ) { // Not proven by SMS; still fine when only one account has it.
			global $wpdb;
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT user_id FROM ' . DB::t( 'customers' ) . ' WHERE mobile = %s AND user_id > 0 LIMIT 2', $m ) ); // phpcs:ignore
			$uid = 1 === count( $ids ) ? (int) $ids[0] : 0;
		}
		if ( ! $uid && is_email( $who ) ) {
			$uid = (int) ( get_user_by( 'email', $who )->ID ?? 0 );
		}
		if ( ! $uid ) {
			Admin::flash( 'حسابی با این موبایل یا ایمیل پیدا نشد. امتیاز فقط برای کسی است که در سایت حساب دارد.', 'bad' );
			return;
		}
		$n    = min( 100000000, (int) Util::amount( $in['n'] ?? 0 ) ) * ( 'minus' === ( $in['sign'] ?? '' ) ? -1 : 1 );
		$done = Points::manual( $uid, $n, sanitize_text_field( is_string( $in['note'] ?? null ) ? $in['note'] : '' ) );
		if ( ! $done ) {
			Admin::flash( $n < 0 ? 'این مشتری امتیازی ندارد که کم شود.' : 'تعداد امتیاز را بنویسید.', 'bad' );
			return;
		}
		DB::log( 'points', $uid, 'edit', ( $done > 0 ? '+' : '−' ) . abs( $done ) );
		Admin::flash( Util::num( abs( $done ) ) . ' امتیاز ' . ( $done > 0 ? 'به حساب ' . self::who( $uid ) . ' اضافه شد.' : 'از حساب ' . self::who( $uid ) . ' کم شد.' ) . ' موجودی: ' . Util::num( Points::balance( $uid ) ) . '.' );
	}

	/* ---------- wheel ---------- */

	public static function wheel(): void {
		$s    = Util::settings();
		$won  = Wheel::won();
		$rows = Wheel::prizes();
		$new  = ! $rows;
		if ( $new ) {
			$rows = array(
				array( 'k' => '', 'label' => '', 'type' => 'percent', 'value' => 5, 'weight' => 35, 'stock' => 0 ),
				array( 'k' => '', 'label' => '', 'type' => 'none', 'value' => 0, 'weight' => 40, 'stock' => 0 ),
				array( 'k' => '', 'label' => '', 'type' => 'percent', 'value' => 10, 'weight' => 15, 'stock' => 0 ),
				array( 'k' => '', 'label' => '', 'type' => 'wallet', 'value' => 50000, 'weight' => 8, 'stock' => 20 ),
				array( 'k' => '', 'label' => '', 'type' => 'percent', 'value' => 20, 'weight' => 2, 'stock' => 5 ),
			);
		}
		$sum = array_sum( array_column( $rows, 'weight' ) ) ?: 1;
		// phpcs:disable WordPress.Security.EscapeOutput
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( 'settings_wheel' );
		echo '<section class="sd-card"><h3>گردونهٔ شانس</h3>' . Ui::toggle( 'wh_on', $s['wh_on'], 'گردونه در سایت باز باشد', 'مشتری واردشده می‌چرخاند و جایزه همان لحظه به حسابش می‌رود.' ) . '<div class="sd-row">' . Ui::field( 'عنوان', Ui::text( 'wh_title', $s['wh_title'], array( 'maxlength' => 60 ) ) ) . Ui::field( 'از تاریخ', Ui::date( 'wh_from', (int) $s['wh_from'] ), 'خالی = از همین حالا' ) . Ui::field( 'تا پایان روز', Ui::date( 'wh_to', (int) $s['wh_to'] ? (int) $s['wh_to'] - 1 : 0 ), 'خالی = بدون پایان' ) . '</div></section>';

		echo '<section class="sd-card"><h3>جایزه‌ها</h3><div class="sd-tiers"><div class="sd-tierrows sd-prizes">';
		foreach ( $rows as $r ) {
			echo '<div class="sd-tier" data-prize><input type="hidden" name="wh_k[]" value="' . esc_attr( $r['k'] ) . '">' . Ui::select( 'wh_type[]', Wheel::TYPES, $r['type'], array( 'aria-label' => 'نوع جایزه' ) ) . Ui::num( 'wh_value[]', $r['value'], '', array( 'aria-label' => 'مقدار', 'placeholder' => 'مقدار', 'data-money' => 1 ) ) . Ui::text( 'wh_label[]', $r['label'], array( 'aria-label' => 'نوشتهٔ روی گردونه', 'placeholder' => 'نوشتهٔ روی گردونه', 'maxlength' => 24 ) ) . '<span>شانس</span>' . Ui::num( 'wh_weight[]', $r['weight'], '', array( 'aria-label' => 'شانس' ) ) . '<b class="sd-odds">' . esc_html( Util::fa( (string) round( $r['weight'] / $sum * 100, 1 ) ) ) . '٪</b><span>تعداد</span>' . Ui::num( 'wh_stock[]', $r['stock'], '', array( 'aria-label' => 'تعداد', 'placeholder' => 'بی‌پایان' ) ) . '<button type="button" class="sd-x" aria-label="حذف جایزه">×</button>' . ( ! empty( $won[ $r['k'] ] ) ? '<small>' . esc_html( Util::num( $won[ $r['k'] ] ) ) . ' بار برنده شده</small>' : '' ) . '</div>';
		}
		echo '</div><button type="button" class="sd-btn is-small" data-add-tier>افزودن جایزه</button><p class="sd-hint">۲ تا ۱۲ جایزه. درصد کنار «شانس» نسبت آن به جمع همه است. جایزه‌ای که تعدادش تمام شود دیگر درنمی‌آید و شانسش بین بقیه تقسیم می‌شود.</p></div><div class="sd-row">' . Ui::field( 'کد تخفیف چند روز اعتبار دارد', Ui::num( 'wh_valid', $s['wh_valid'], 'روز' ) ) . Ui::field( 'کد برای خرید بالای', Ui::num( 'wh_min', $s['wh_min'], self::unit(), array( 'data-money' => 1 ) ), 'خالی = هر خریدی' ) . '</div></section>';

		echo '<section class="sd-card"><h3>چه کسی و چند بار</h3><div class="sd-row">' . Ui::field( 'چه کسی می‌تواند بچرخاند', Ui::select( 'wh_who', Wheel::WHO, $s['wh_who'] ), Wheel::can_verify() ? '«هر کس حساب دارد» یعنی با چند ایمیل می‌شود چند بار چرخاند.' : 'ورود پیامکی روی سایت فعال نیست، پس موبایل کسی تأیید نمی‌شود و فعلاً «موبایل تأییدشده» با «هر کس حساب دارد» یکی است.' ) . '</div>' . Ui::toggle( 'wh_free', $s['wh_free'], 'نوبت رایگان' ) . '<div class="sd-row"' . Ui::when( 'wh_free=1' ) . '>' . Ui::field( 'هر چند روز یک بار', Ui::num( 'wh_days', $s['wh_days'], 'روز' ), 'خالی = فقط یک بار' ) . '</div><div class="sd-row">' . Ui::field( 'با هر خرید بالای', Ui::num( 'wh_order', $s['wh_order'], self::unit(), array( 'data-money' => 1 ) ), 'یک نوبت اضافه می‌دهد که تا ۳۰ روز می‌ماند. خالی = نمی‌دهد.' ) . Ui::field( 'خرید نوبت با امتیاز', Ui::num( 'wh_cost', $s['wh_cost'], 'امتیاز' ), Points::on() ? 'خالی = نمی‌شود خرید.' : 'اول امتیاز را در «باشگاه و امتیاز» روشن کنید.' ) . '</div></section>';

		echo '<section class="sd-card"><h3>نمایش</h3>' . Ui::toggle( 'wh_float', $s['wh_float'], 'دکمهٔ کوچک گوشهٔ همهٔ صفحه‌ها', 'در سبد و پرداخت دیده نمی‌شود.' ) . '<div class="sd-row"' . Ui::when( 'wh_float=1' ) . '>' . Ui::field( 'کدام گوشه', Ui::select( 'wh_side', array( 'right' => 'پایین راست', 'left' => 'پایین چپ' ), $s['wh_side'] ) ) . '</div><p class="sd-hint">برای گذاشتن خود گردونه در یک برگه، کد کوتاه <code dir="ltr">[smartdeal_wheel]</code> را بنویسید.</p></section><button class="sd-btn is-main">ذخیره</button></form>';

		$list = Wheel::recent( 20 );
		if ( $list ) {
			echo '<div class="sd-head"><h2>آخرین چرخش‌ها</h2>' . Admin_Pages::export_buttons( 'spins' ) . '</div><div class="sd-tablewrap"><table class="sd-table"><thead><tr><th>زمان</th><th>مشتری</th><th>جایزه</th><th>کد</th><th>نوبت</th></tr></thead><tbody>';
			foreach ( $list as $r ) {
				echo '<tr><td>' . esc_html( Util::date( Util::ts( $r['created_at'] ), true ) ) . '</td><td>' . esc_html( self::who( (int) $r['user_id'] ) ) . '<small dir="ltr">' . esc_html( Customers::user_mobile( (int) $r['user_id'] ) ) . '</small></td><td>' . esc_html( $r['label'] ) . '</td><td><bdi dir="ltr">' . esc_html( $r['code'] ) . '</bdi></td><td>' . esc_html( self::VIA[ $r['via'] ] ?? '' ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		// phpcs:enable
	}

	private const VIA = array( 'free' => 'رایگان', 'order' => 'با خرید', 'points' => 'با امتیاز' );

	public static function save_wheel( array $in ): void {
		$on   = static fn( string $k ): int => empty( $in[ $k ] ) ? 0 : 1;
		$text = static fn( string $k ): string => sanitize_text_field( is_string( $in[ $k ] ?? null ) ? $in[ $k ] : '' );
		$from = '' !== $text( 'wh_from' ) ? Util::parse_date( $text( 'wh_from' ) ) : 0;
		$to   = '' !== $text( 'wh_to' ) ? Util::parse_date( $text( 'wh_to' ) ) : 0;
		$min  = Util::amount( $in['wh_order'] ?? 0 );
		$data = array(
			'wh_on'    => $on( 'wh_on' ),
			'wh_title' => mb_substr( $text( 'wh_title' ), 0, 60 ),
			'wh_rows'  => Wheel::clean( $in ),
			'wh_who'   => isset( Wheel::WHO[ $in['wh_who'] ?? '' ] ) ? $in['wh_who'] : 'mobile',
			'wh_free'  => $on( 'wh_free' ),
			'wh_days'  => min( 365, (int) Util::amount( $in['wh_days'] ?? 0 ) ),
			'wh_order' => $min,
			'wh_since' => $min > 0 && ! (float) Util::get( 'wh_order' ) ? time() : (int) Util::get( 'wh_since' ),
			'wh_cost'  => (int) Util::amount( $in['wh_cost'] ?? 0 ),
			'wh_valid' => max( 1, min( 365, (int) Util::amount( $in['wh_valid'] ?? 7 ) ) ),
			'wh_min'   => Util::amount( $in['wh_min'] ?? 0 ),
			'wh_from'  => $from,
			'wh_to'    => $to ? Util::day( $to, 1 ) : 0,
			'wh_float' => $on( 'wh_float' ),
			'wh_side'  => 'left' === ( $in['wh_side'] ?? '' ) ? 'left' : 'right',
		);
		$types = array_column( (array) json_decode( $data['wh_rows'], true ), 'type' );
		if ( $data['wh_on'] && in_array( 'wallet', $types, true ) ) {
			$data['wallet_on'] = 1;
		}
		Util::save_settings( $data );
		DB::log( 'settings', 0, 'edit', 'گردونهٔ شانس' );
		if ( $data['wh_on'] && count( $types ) < 2 ) {
			Admin::flash( 'ذخیره شد، ولی گردونه با کمتر از ۲ جایزه باز نمی‌شود.', 'bad' );
			return;
		}
		if ( $data['wh_on'] && ! $data['wh_free'] && $min <= 0 && ! $data['wh_cost'] ) {
			Admin::flash( 'ذخیره شد، ولی هیچ راهی برای گرفتن نوبت نگذاشته‌اید.', 'bad' );
			return;
		}
		if ( in_array( 'points', $types, true ) && ! Points::on() ) {
			Admin::flash( 'ذخیره شد. تا امتیاز را در «باشگاه و امتیاز» روشن نکنید، جایزه‌های امتیازی درنمی‌آیند.', 'bad' );
			return;
		}
		Admin::flash( 'ذخیره شد.' );
	}

	/* ---------- Excel ---------- */

	public static function rows( string $what ): array {
		global $wpdb;
		$t    = DB::t( 'points' === $what ? 'points' : 'spins' );
		$date = static fn( string $v ): string => Util::date( Util::ts( $v ), true, true );
		$rows = array( 'points' === $what ? array( 'نام', 'موبایل', 'امتیاز', 'بابت', 'توضیح', 'سفارش', 'قابل استفاده از', 'زمان ثبت' ) : array( 'نام', 'موبایل', 'جایزه', 'نوع', 'مقدار', 'کد', 'نوبت', 'زمان' ) );
		$who  = array();
		foreach ( $wpdb->get_results( "SELECT * FROM $t ORDER BY id DESC LIMIT 50000", ARRAY_A ) as $r ) { // phpcs:ignore
			$uid         = (int) $r['user_id'];
			$who[ $uid ] = $who[ $uid ] ?? array( self::who( $uid ), Customers::user_mobile( $uid ) );
			$rows[]      = array_merge( $who[ $uid ], 'points' === $what ? array( (int) $r['delta'], Points::TYPES[ $r['type'] ] ?? '', $r['note'], (int) $r['order_id'] ?: '', $date( $r['due_at'] ), $date( $r['created_at'] ) ) : array( $r['label'], Wheel::TYPES[ $r['type'] ] ?? '', (float) $r['value'], $r['code'], self::VIA[ $r['via'] ] ?? '', $date( $r['created_at'] ) ) );
		}
		return $rows;
	}
}
