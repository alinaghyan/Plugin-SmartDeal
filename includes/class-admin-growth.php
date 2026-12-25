<?php
/**
 * Two admin tabs: «باشگاه و کش‌بک» (money back, levels, repeat purchases) and «سود و هشدارها».
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Admin_Growth {
	private static function form( string $do ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( $do );
	}

	private static function stats( array $rows ): void {
		echo '<div class="sd-stats">';
		foreach ( $rows as [ $label, $value, $note ] ) {
			echo '<div><span>' . esc_html( $label ) . '</span><strong>' . esc_html( $value ) . '</strong><small>' . esc_html( $note ) . '</small></div>';
		}
		echo '</div>';
	}

	/* ---------- loyalty ---------- */

	public static function loyalty(): void {
		$s = Util::settings();
		if ( Rewards::on() ) {
			$t = Rewards::totals();
			self::stats( array( array( 'به کیف پول‌ها رفته', Util::price( $t['given'] ), '۳۰ روز گذشته ' . Util::price( $t['month'] ) ), array( 'در راه', Util::price( $t['wait'] ), 'بعد از تکمیل سفارش و مهلت انتظار' ), array( 'سفارش‌های پاداش‌دار', Util::num( $t['n'] ), '' ) ) );
		}
		// phpcs:disable WordPress.Security.EscapeOutput -- Ui helpers return escaped markup.
		echo self::form( 'settings_loyalty' );
		echo '<section class="sd-card"><h3>کش‌بک</h3>' . Ui::toggle( 'cb_on', $s['cb_on'], 'بخشی از پول خرید به کیف پول مشتری برگردد', 'با روشن شدنش کیف پول هم روشن می‌شود.' ) . '<div class="sd-tiers"' . Ui::when( 'cb_on=1' ) . '><div class="sd-tierrows">';
		foreach ( Rewards::steps() ?: array( array( 0, 'percent', 0, 0 ) ) as $r ) {
			echo '<div class="sd-tier"><span>خرید از</span>' . Ui::num( 'cb_from[]', $r[0], '', array( 'aria-label' => 'خرید از', 'data-money' => 1 ) ) . '<span>به بالا،</span>' . Ui::num( 'cb_value[]', $r[2], '', array( 'aria-label' => 'مقدار برگشت', 'data-money' => 1 ) ) . Ui::select( 'cb_kind[]', array( 'percent' => 'درصد', 'fixed' => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) ), $r[1], array( 'aria-label' => 'نوع' ) ) . '<span>حداکثر</span>' . Ui::num( 'cb_max[]', $r[3], '', array( 'aria-label' => 'حداکثر برگشت', 'data-money' => 1, 'placeholder' => 'بدون سقف' ) ) . '<button type="button" class="sd-x" aria-label="حذف پله">×</button></div>';
		}
		echo '</div><button type="button" class="sd-btn is-small" data-add-tier>افزودن پله</button><p class="sd-hint">بالاترین پله‌ای که خرید به آن برسد حساب می‌شود. مبلغ خرید یعنی جمع کالاها بعد از تخفیف، بدون هزینهٔ ارسال.</p></div></section>';

		echo '<section class="sd-card"><h3>باشگاه مشتریان</h3>' . Ui::toggle( 'club_on', $s['club_on'], 'مشتری با خرید بیشتر به سطح بالاتر برود' ) . '<div class="sd-tiers"' . Ui::when( 'club_on=1' ) . '><div class="sd-tierrows">';
		$heads = Rewards::tiers() ? Rewards::heads() : array();
		foreach ( Rewards::tiers() ?: array( array( 'برنزی', 1000000, 1 ), array( 'نقره‌ای', 5000000, 2 ), array( 'طلایی', 15000000, 4 ) ) as $i => $r ) {
			echo '<div class="sd-tier"><span>سطح</span>' . Ui::text( 'club_name[]', $r[0], array( 'aria-label' => 'نام سطح', 'maxlength' => 40 ) ) . '<span>از خرید</span>' . Ui::num( 'club_from[]', $r[1], '', array( 'aria-label' => 'جمع خرید', 'data-money' => 1 ) ) . '<span>، برگشت</span>' . Ui::num( 'club_percent[]', $r[2], '٪', array( 'aria-label' => 'درصد برگشت' ) ) . '<button type="button" class="sd-x" aria-label="حذف سطح">×</button>' . ( isset( $heads[ $i ] ) ? '<small>' . esc_html( Util::num( $heads[ $i ] ) ) . ' نفر در این سطح</small>' : '' ) . '</div>';
		}
		echo '</div><button type="button" class="sd-btn is-small" data-add-tier>افزودن سطح</button><br><br><div class="sd-row">' . Ui::field( 'خرید کدام مدت حساب شود', Ui::num( 'club_months', $s['club_months'], 'ماه گذشته' ), 'خالی = از ابتدا. با مدت محدود، سطح کسی که خرید نکند پایین می‌آید.' ) . Ui::field( 'اگر کش‌بک هم روشن باشد', Ui::select( 'club_mode', array( 'max' => 'هرکدام بیشتر بود', 'sum' => 'هر دو با هم' ), $s['club_mode'] ) ) . Ui::field( 'پیامک رسیدن به سطح تازه', Ui::area( 'club_sms', $s['club_sms'], 2, array( 'placeholder' => '{first_name} عزیز، به سطح {level} رسیدید. از این به بعد {percent}٪ هر خرید به کیف پولتان برمی‌گردد. {shop_name}' ) ), 'خالی = پیامکی نمی‌رود. متغیرها: {first_name} {level} {percent} {shop_name}', '', 'is-wide' ) . '</div></div></section>';

		Admin_Points::fields( $s );
		echo '<section class="sd-card"><h3>قاعده‌های مشترک</h3><div class="sd-row">' . Ui::field( 'چند روز بعد از تکمیل سفارش واریز شود', Ui::num( 'cb_delay', $s['cb_delay'], 'روز' ), 'به اندازهٔ مهلت مرجوعی بگذارید. خالی = همان لحظه.' ) . Ui::field( 'این دسته‌ها حساب نشوند', Ui::picker( 'cb_ex_cats', 'product_cat', (array) json_decode( (string) $s['cb_ex_cats'], true ) ), 'مثلاً کالای کم‌سود' ) . '</div><div class="sd-toggles">' . Ui::toggle( 'cb_coupon', $s['cb_coupon'], 'خریدی که کد تخفیف دارد هم پاداش بگیرد' ) . Ui::toggle( 'cb_wallet', $s['cb_wallet'], 'بخشی که با کیف پول پرداخت شده هم پاداش بگیرد', 'خاموش بماند تا از پاداش، پاداش ساخته نشود.' ) . Ui::toggle( 'cb_sms', $s['cb_sms'], 'بعد از واریز پیامک برود', 'متنش همان «پیامک شارژ و کسر» در تنظیمات کیف پول است.' ) . '</div><p class="sd-hint">با لغو یا استرداد سفارش، پاداش آن هم از کیف پول کم می‌شود. واریز فقط برای سفارش «تکمیل‌شده» انجام می‌شود.</p><button class="sd-btn is-main">ذخیره</button></section></form>';

		if ( Points::on() ) {
			Admin_Points::points();
		}
		self::refill();
		self::recent();
		// phpcs:enable
	}

	private static function refill(): void {
		$cats  = Refill::categories();
		$goods = Refill::products();
		$live  = Campaigns::live( 'refill' );
		// phpcs:disable WordPress.Security.EscapeOutput
		echo '<section class="sd-card"><div class="sd-between"><h3>یادآوری خرید دوباره</h3>' . ( $live ? Ui::badge( 'active', 'فعال' ) : '<a class="sd-btn is-small is-main" href="' . esc_url( Admin::url( array( 'tab' => 'campaigns', 'template' => 'refill' ) ) ) . '">ساخت پیام یادآوری</a>' ) . '</div><p class="sd-hint">بنویسید هر کالا چند روز مصرف می‌شود؛ چند روز پیش از تمام شدن، پیامک می‌رود. دو عدد بخرد، دو برابر حساب می‌شود. برای یک محصول، عدد را در صفحهٔ ویرایش همان محصول بنویسید.</p>' . self::form( 'settings_refill' ) . '<div class="sd-tiers"><div class="sd-tierrows">';
		$terms = array( 0 => 'انتخاب دسته' );
		foreach ( (array) get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 500 ) ) as $t ) {
			$terms[ $t->term_id ] = html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' );
		}
		foreach ( $cats ?: array( 0 => 0 ) as $id => $days ) {
			echo '<div class="sd-tier"><span>هر عدد از دستهٔ</span>' . Ui::select( 'cat[]', $terms, $id, array( 'aria-label' => 'دسته' ) ) . Ui::num( 'days[]', $days, 'روز', array( 'aria-label' => 'چند روز' ) ) . '<button type="button" class="sd-x" aria-label="حذف">×</button></div>';
		}
		echo '</div><button type="button" class="sd-btn is-small" data-add-tier>افزودن دسته</button></div><button class="sd-btn is-main">ذخیره</button></form>';
		if ( $goods ) {
			$due = Refill::due( $live ? (int) $live[0]['config']['trig']['days_before'] : 3 );
			echo '<p class="sd-hint">' . esc_html( Util::num( count( $goods ) ) . ' کالا مدت مصرف دارد و امروز نوبت یادآوری ' . Util::num( count( $due ) ) . ' نفر است.' ) . '</p>';
		}
		echo '</section>';
		// phpcs:enable
	}

	private static function recent(): void {
		global $wpdb;
		$rows = (array) $wpdb->get_results( 'SELECT * FROM ' . DB::t( 'rewards' ) . ' WHERE amount > 0 ORDER BY id DESC LIMIT 20', ARRAY_A ); // phpcs:ignore
		if ( ! $rows ) {
			return;
		}
		echo '<div class="sd-head"><h2>آخرین پاداش‌ها</h2>' . Admin_Pages::export_buttons( 'rewards' ) . '</div><div class="sd-tablewrap"><table class="sd-table"><thead><tr><th>سفارش</th><th>مشتری</th><th>بابت</th><th>مبلغ</th><th>وضعیت</th></tr></thead><tbody>'; // phpcs:ignore
		foreach ( $rows as $r ) {
			$o = wc_get_order( (int) $r['order_id'] );
			echo '<tr><td>' . ( $o ? '<a href="' . esc_url( $o->get_edit_order_url() ) . '">' . esc_html( Util::fa( '#' . $o->get_order_number() ) ) . '</a>' : esc_html( Util::fa( '#' . $r['order_id'] ) ) ) . '</td><td>' . esc_html( $o ? $o->get_formatted_billing_full_name() : '' ) . '<small dir="ltr">' . esc_html( $r['mobile'] ) . '</small></td><td>' . esc_html( $r['why'] ) . '</td><td>' . esc_html( Util::price( 'paid' === $r['status'] ? $r['given'] : $r['amount'] ) ) . '</td><td>' . Ui::badge( 'paid' === $r['status'] ? 'active' : ( 'void' === $r['status'] ? 'cancelled' : 'queued' ), Rewards::STATUS[ $r['status'] ] ?? '' ) . ( 'wait' === $r['status'] ? '<small>' . esc_html( $r['due_at'] ? 'از ' . Util::date( Util::ts( $r['due_at'] ) ) : 'بعد از تکمیل سفارش' ) . '</small>' : '' ) . '</td></tr>'; // phpcs:ignore
		}
		echo '</tbody></table></div>';
	}

	public static function save_loyalty( array $in ): void {
		[ $steps, $tiers ] = Rewards::clean( $in );
		$on   = static fn( string $k ): int => empty( $in[ $k ] ) ? 0 : 1;
		$data = array(
			'cb_on'       => $on( 'cb_on' ),
			'cb_rows'     => $steps,
			'cb_delay'    => min( 180, (int) Util::amount( $in['cb_delay'] ?? 0 ) ),
			'cb_ex_cats'  => (string) wp_json_encode( Util::ids( $in['cb_ex_cats'] ?? array() ) ),
			'cb_wallet'   => $on( 'cb_wallet' ),
			'cb_coupon'   => $on( 'cb_coupon' ),
			'cb_sms'      => $on( 'cb_sms' ),
			'club_on'     => $on( 'club_on' ),
			'club_rows'   => $tiers,
			'club_months' => min( 120, (int) Util::amount( $in['club_months'] ?? 0 ) ),
			'club_mode'   => 'sum' === ( $in['club_mode'] ?? '' ) ? 'sum' : 'max',
			'club_sms'    => mb_substr( sanitize_textarea_field( is_string( $in['club_sms'] ?? null ) ? $in['club_sms'] : '' ), 0, 500 ),
		);
		$data += Admin_Points::posted( $in );
		if ( $data['cb_on'] || $data['club_on'] || ( $data['pt_on'] && $data['pt_value'] > 0 ) ) {
			$data['wallet_on'] = 1;
		}
		Util::save_settings( $data );
		update_option( 'smartdeal_flush', 1, false );
		DB::log( 'settings', 0, 'edit', 'باشگاه و کش‌بک' );
		if ( $data['cb_on'] && ! Rewards::steps() ) {
			Admin::flash( 'ذخیره شد، ولی کش‌بک هیچ پله‌ای ندارد و کاری نمی‌کند.', 'bad' );
			return;
		}
		Admin::flash( 'ذخیره شد.' );
	}

	public static function save_refill( array $in ): void {
		$rows = array();
		foreach ( (array) ( $in['cat'] ?? array() ) as $i => $id ) {
			$days = min( 1095, (int) Util::amount( $in['days'][ $i ] ?? 0 ) );
			if ( absint( $id ) && $days ) {
				$rows[ absint( $id ) ] = array( absint( $id ), $days );
			}
		}
		Util::save_settings( array( 'refill_cats' => (string) wp_json_encode( array_values( $rows ) ) ) );
		Admin::flash( 'ذخیره شد.' );
	}

	/* ---------- profit and warnings ---------- */

	public static function guard(): void {
		$s = Util::settings();
		// phpcs:disable WordPress.Security.EscapeOutput
		echo '<div class="sd-dash is-even"><section class="sd-card"><h3>سپر سود</h3>' . self::form( 'settings_guard' ) . Ui::seg( 'shield', array( 'off' => 'خاموش', 'warn' => 'فقط هشدار', 'block' => 'جلوگیری از ضرر' ), $s['shield'] ) . '<p class="sd-hint"' . Ui::when( 'shield=warn' ) . '>موقع ساخت کمپین می‌گوید چند کالا زیر قیمت خرید می‌رود. به سبد مشتری دست نمی‌زند.</p><p class="sd-hint"' . Ui::when( 'shield=block' ) . '>جمع همهٔ کدها و تخفیف‌های خودکار روی هر کالا تا مرز سود کم می‌شود؛ حتی کدهایی که قبلاً داده‌اید. مشتری کنار کد می‌بیند که روی بعضی کالاها کامل حساب نشده است.</p><div class="sd-row"' . Ui::when( 'shield=warn|block' ) . '>' . Ui::field( 'حداقل سود روی قیمت خرید', Ui::num( 'shield_margin', $s['shield_margin'], '٪' ), 'خالی = تا خود قیمت خرید' ) . Ui::field( 'کدام قیمت خرید', Ui::select( 'shield_basis', Shield::BASIS, $s['shield_basis'] ), 'از افزونهٔ حسابداری خوانده می‌شود؛ اگر نبود، از فیلد «بهای تمام‌شده» ووکامرس.' ) . '</div><h3>هشدار سوءاستفاده</h3>' . Ui::toggle( 'abuse_on', $s['abuse_on'], 'حساب‌های مشکوک را علامت بزن', 'کد پستی، نشانی و مرورگر سفارش‌ها به شکل رمزشده مقایسه می‌شود. این را در صفحهٔ حریم خصوصی سایت بنویسید.' ) . '<div class="sd-row"' . Ui::when( 'abuse_on=1' ) . '>' . Ui::field( 'از چند حساب به بالا', Ui::num( 'abuse_min', $s['abuse_min'], 'حساب' ), 'حساب‌هایی که با یک نشانی، کد «خرید اول»، خوشامد، معرفی یا پاپ‌آپ گرفته‌اند.' ) . '</div><div class="sd-toggles"' . Ui::when( 'abuse_on=1' ) . '>' . Ui::toggle( 'abuse_hold', $s['abuse_hold'], 'جایزهٔ معرفیِ مشکوک تا تصمیم من نگه داشته شود' ) . '</div><br><button class="sd-btn is-main">ذخیره</button></form></section>';
		self::goods();
		echo '</div><br>';
		self::flags();
		// phpcs:enable
	}

	private static function goods(): void {
		$l = Shield::losing( 12 );
		echo '<section class="sd-card"><h3>قیمت خرید کالاها</h3>';
		if ( ! $l['all'] ) {
			echo '<p class="sd-empty">هنوز کالای قیمت‌داری ندارید.</p></section>';
			return;
		}
		echo '<p>' . esc_html( Util::num( $l['known'] ) . ' کالا از ' . Util::num( $l['all'] ) . ' کالا قیمت خرید دارد.' . ( $l['known'] < $l['all'] ? ' سپر سود کالای بدون قیمت خرید را نمی‌شناسد و کاری به آن ندارد.' : '' ) ) . '</p>';
		if ( $l['n'] ) {
			echo '<p><b>' . esc_html( Util::num( $l['n'] ) . ' کالا همین حالا، بدون هیچ کدی، زیر مرز سود فروخته می‌شود:' ) . '</b></p><ul class="sd-list">';
			foreach ( $l['rows'] as $r ) {
				$p = wc_get_product( $r['id'] );
				echo '<li><span><a class="sd-strong" href="' . esc_url( (string) get_edit_post_link( $p && $p->get_parent_id() ? $p->get_parent_id() : $r['id'] ) ) . '">' . esc_html( $p ? wp_strip_all_tags( $p->get_name() ) : '#' . $r['id'] ) . '</a><small>' . esc_html( 'فروش ' . Util::price( $r['price'] ) . ' · خرید ' . Util::price( $r['cost'] ) ) . '</small></span></li>';
			}
			echo '</ul>' . ( $l['n'] > count( $l['rows'] ) ? '<p class="sd-hint">و ' . esc_html( Util::num( $l['n'] - count( $l['rows'] ) ) ) . ' کالای دیگر.</p>' : '' );
		}
		$bad = array();
		foreach ( Shield::on() ? array_merge( ...array_map( static fn( $k ) => Campaigns::live( $k ), array_keys( Campaigns::kinds() ) ) ) : array() as $c ) {
			$w = Shield::words( $c );
			if ( '' !== $w ) {
				$bad[] = '<li><span><a class="sd-strong" href="' . esc_url( Admin::url( array( 'tab' => 'campaigns', 'edit' => $c['id'] ) ) ) . '">' . esc_html( $c['name'] ) . '</a><small>' . esc_html( $w ) . '</small></span></li>';
			}
		}
		if ( $bad && $l['known'] ) {
			echo '<p><b>کمپین‌های فعالی که کالایی را زیر مرز می‌برند:</b></p><ul class="sd-list">' . implode( '', array_slice( $bad, 0, 10 ) ) . '</ul>'; // phpcs:ignore
		}
		echo '</section>';
	}

	private static function flags(): void {
		$new = Abuse::all( true );
		$old = Abuse::all( false, 15 );
		if ( ! Util::get( 'abuse_on' ) && ! $new && ! $old ) {
			return;
		}
		echo '<section class="sd-card"><h3>حساب‌های مشکوک</h3>';
		if ( ! $new ) {
			echo '<p class="sd-empty">مورد بررسی‌نشده‌ای نیست.</p>';
		}
		foreach ( $new as $f ) {
			$why = Abuse::KINDS[ $f['kind'] ] ?? '';
			$why .= 'refer' === $f['kind'] ? '؛ ' . ( array( 'post' => 'کد پستی', 'addr' => 'نشانی', 'dev' => 'مرورگر' )[ $f['data']['sign'] ?? '' ] ?? 'نشانی' ) . ' معرف و دوست یکی است' . ( ! empty( $f['data']['held'] ) ? ' و جایزه نگه داشته شده' : '' ) : '';
			echo '<div class="sd-flagged"><p><b>' . esc_html( $why ) . '</b> <small>' . esc_html( Util::date( Util::ts( $f['updated_at'] ) ) ) . '</small></p>' . self::people( $f ) . '<div class="sd-exports">' . Ui::action( 'settings_flag', array( 'id' => $f['id'], 'to' => 'ok' ), 'مشکلی نیست', 'sd-btn is-small' ) . Ui::action( 'settings_flag', array( 'id' => $f['id'], 'to' => 'blocked' ), 'بستن تخفیف این حساب‌ها', 'sd-btn is-small is-danger', 'این حساب‌ها دیگر کد، کش‌بک و جایزه نمی‌گیرند. خرید معمولی و موجودی کیف پولشان دست نمی‌خورد. ادامه؟' ) . '</div></div>'; // phpcs:ignore
		}
		if ( $old ) {
			echo '<details class="sd-fold"><summary>بررسی‌شده‌ها</summary><ul class="sd-list">';
			foreach ( $old as $f ) {
				echo '<li><span><b>' . esc_html( Abuse::KINDS[ $f['kind'] ] ?? '' ) . '</b>' . self::people( $f ) . '</span><span>' . Ui::badge( 'blocked' === $f['status'] ? 'blocked' : 'active', Abuse::STATUS[ $f['status'] ] ?? '' ) . ( 'blocked' === $f['status'] ? ' ' . Ui::action( 'settings_flag', array( 'id' => $f['id'], 'to' => 'ok' ), 'باز کردن', 'sd-btn is-small' ) : '' ) . '</span></li>'; // phpcs:ignore
			}
			echo '</ul></details>';
		}
		echo '<p class="sd-hint">این‌ها نشانه است، نه مدرک. خانواده یا همکارها هم می‌توانند یک نشانی داشته باشند.</p></section>';
	}

	private static function people( array $f ): string {
		global $wpdb;
		$ids  = array_map( 'intval', array_keys( $f['data']['people'] ) );
		$rows = $ids ? (array) $wpdb->get_results( 'SELECT * FROM ' . DB::t( 'customers' ) . ' WHERE id IN (' . implode( ',', $ids ) . ')', ARRAY_A ) : array(); // phpcs:ignore
		$out  = array();
		foreach ( $rows as $r ) {
			$oid   = (int) ( $f['data']['people'][ $r['id'] ] ?? 0 );
			$order = $oid ? wc_get_order( $oid ) : null;
			$out[] = esc_html( trim( $r['first_name'] . ' ' . $r['last_name'] ) ?: 'بدون نام' ) . ' <bdi dir="ltr">' . esc_html( Util::fa( $r['mobile'] ) ?: $r['email'] ) . '</bdi>' . ( $order ? ' (<a href="' . esc_url( $order->get_edit_order_url() ) . '">سفارش ' . esc_html( Util::fa( (string) $order->get_order_number() ) ) . '</a>)' : ( 'refer' === $f['kind'] ? ' (معرف)' : '' ) );
		}
		return '<small>' . implode( '، ', $out ) . '</small>';
	}

	public static function save_guard( array $in ): void {
		Util::save_settings(
			array(
				'shield'        => isset( Shield::MODES[ $in['shield'] ?? '' ] ) ? $in['shield'] : 'warn',
				'shield_margin' => min( 500, Util::amount( $in['shield_margin'] ?? 0 ) ),
				'shield_basis'  => isset( Shield::BASIS[ $in['shield_basis'] ?? '' ] ) ? $in['shield_basis'] : 'max',
				'abuse_on'      => empty( $in['abuse_on'] ) ? 0 : 1,
				'abuse_min'     => max( 2, min( 50, (int) Util::amount( $in['abuse_min'] ?? 3 ) ) ),
				'abuse_hold'    => empty( $in['abuse_hold'] ) ? 0 : 1,
			)
		);
		DB::log( 'settings', 0, 'edit', 'سپر سود و هشدارها' );
		Admin::flash( 'ذخیره شد.' );
	}

	/* ---------- control group in a campaign report ---------- */

	public static function lift( array $c ): void {
		$l = Lift::compare( $c );
		if ( ! $l ) {
			if ( (int) $c['config']['coupon']['holdout'] ) {
				echo '<p class="sd-note">گروه شاهد این کمپین هنوز خالی است.</p>';
			}
			return;
		}
		$pct = static fn( float $v ): string => Util::fa( number_format( $v * 100, 1 ) ) . '٪';
		echo '<section class="sd-card"><h3>این کمپین واقعاً چه کرد؟</h3><p>' . esc_html( Lift::words( $l ) ) . '</p><div class="sd-tablewrap"><table class="sd-table"><thead><tr><th></th><th>نفر</th><th>خرید کردند</th><th>فروش به ازای هر نفر</th></tr></thead><tbody><tr><td><b>پیام گرفتند</b></td><td>' . Util::num( $l['on']['n'] ) . '</td><td>' . esc_html( $pct( $l['on']['rate'] ) ) . '</td><td>' . esc_html( Util::price( $l['on']['head'] ) ) . '</td></tr><tr><td><b>گروه شاهد</b></td><td>' . Util::num( $l['off']['n'] ) . '</td><td>' . esc_html( $pct( $l['off']['rate'] ) ) . '</td><td>' . esc_html( Util::price( $l['off']['head'] ) ) . '</td></tr></tbody></table></div>';
		$sign = static fn( float $v ): string => ( $v < 0 ? '− ' : '+ ' ) . Util::price( abs( $v ) );
		self::stats( array( array( 'فروش اضافه', $sign( $l['extra'] ), $l['sure'] ? '' : 'تخمین؛ قطعی نیست' ), array( 'سود اضافه بعد از تخفیف', null === $l['profit'] ? '—' : $sign( $l['profit'] ), null === $l['profit'] ? 'قیمت خرید بعضی کالاها ثبت نشده' : ( $l['sure'] ? 'بدون هزینهٔ پیامک' : 'تخمین؛ قطعی نیست' ) ) ) );
		echo '<p class="sd-hint">خریدهای هر دو گروه تا ' . esc_html( Util::num( $l['days'] ) ) . ' روز بعد از تاریخ ارسال، با کد یا بدون کد، حساب شده است.</p></section>';
	}
}
