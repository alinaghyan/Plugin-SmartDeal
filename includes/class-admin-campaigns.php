<?php
/**
 * Campaign list, template gallery and editor.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Admin_Campaigns {
	public static function render(): void {
		if ( '' !== Admin::q( 'edit' ) ) {
			$c = Campaigns::get( absint( Admin::q( 'edit' ) ) );
			if ( $c ) {
				self::editor( $c );
				return;
			}
		}
		$tpl = Campaigns::templates()[ Admin::q( 'template' ) ] ?? null;
		if ( $tpl ) {
			$cfg = Campaigns::merge( Campaigns::defaults(), $tpl['config'] );
			$at  = Util::parse_date( Admin::q( 'date' ), '10:00' );
			if ( $at ) {
				$cfg['schedule']['send_at'] = $at;
			}
			self::editor( array( 'id' => 0, 'name' => $tpl['name'], 'kind' => $tpl['kind'], 'status' => 'draft', 'config' => $cfg, 'coupon_id' => 0, 'next_run' => null, 'last_run' => null ) );
			return;
		}
		if ( '' !== Admin::q( 'new' ) ) {
			self::gallery();
			return;
		}
		self::index();
	}

	private static function gallery(): void {
		echo '<div class="sd-head"><h2>چه کمپینی می‌سازید؟</h2></div><div class="sd-gallery">';
		foreach ( Campaigns::templates() as $k => $t ) {
			echo '<a href="' . esc_url( Admin::url( array( 'tab' => 'campaigns', 'template' => $k ) + ( Admin::q( 'date' ) ? array( 'date' => Admin::q( 'date' ) ) : array() ) ) ) . '">' . Ui::icon( $t['icon'] ) . '<b>' . esc_html( $t['name'] ) . '</b><span>' . esc_html( $t['desc'] ) . '</span></a>'; // phpcs:ignore
		}
		echo '</div>';
	}

	private static function index(): void {
		$rows = Reports::campaigns();
		echo '<div class="sd-head"><h2>کمپین‌ها</h2>' . ( $rows ? Admin_Pages::export_buttons( 'campaigns', array( 'period' => 'all' ) ) : '' ) . '<a class="sd-btn is-main" href="' . esc_url( Admin::url( array( 'tab' => 'campaigns', 'new' => 1 ) ) ) . '">کمپین جدید</a></div>';
		if ( ! $rows ) {
			echo '<p class="sd-lead">هنوز کمپینی ندارید. یکی از الگوها را انتخاب کنید و جزئیاتش را تغییر دهید.</p>';
			self::gallery();
			return;
		}
		$kinds = Campaigns::kinds();
		echo '<div class="sd-tablewrap"><table class="sd-table"><thead><tr><th>کمپین</th><th>وضعیت</th><th>ارسال بعدی</th><th>کد</th><th>ارسال</th><th>خرید</th><th>فروش</th><th><span class="screen-reader-text">عملیات</span></th></tr></thead><tbody>';
		foreach ( $rows as $id => $r ) {
			$c = Campaigns::get( $id );
			echo '<tr><td><a class="sd-strong" href="' . esc_url( Admin::url( array( 'tab' => 'campaigns', 'edit' => $id ) ) ) . '">' . esc_html( $r['name'] ) . '</a><small>' . esc_html( $kinds[ $r['kind'] ]['label'] ?? '' ) . ( 'none' !== $c['config']['coupon']['mode'] ? ' · ' . esc_html( Campaigns::discount_text( $c['config'] ) ) : '' ) . '</small></td>';
			echo '<td>' . Ui::badge( $r['status'], Campaigns::STATUSES[ $r['status'] ] ?? $r['status'] ) . '</td>'; // phpcs:ignore
			echo '<td>' . esc_html( 'active' === $r['status'] && $c['next_run'] ? Util::date( Util::ts( $c['next_run'] ), true ) : '—' ) . '</td>';
			echo '<td>' . esc_html( Util::num( $r['codes'] ) ) . '</td><td>' . esc_html( Util::num( $r['sent'] ) ) . ( $r['failed'] ? '<small class="is-bad">' . esc_html( Util::num( $r['failed'] ) ) . ' ناموفق</small>' : '' ) . '</td><td>' . esc_html( Util::num( $r['used'] ) ) . '</td><td>' . esc_html( Util::price( $r['revenue'] ) ) . '</td><td class="sd-acts">';
			// phpcs:disable WordPress.Security.EscapeOutput
			if ( 'active' === $r['status'] ) {
				echo Ui::action( 'campaign_status', array( 'id' => $id, 'to' => 'paused' ), 'توقف', 'sd-btn is-small', 'با توقف کمپین، ارسال‌ها می‌ایستند و کدهایش تا فعال‌سازی دوباره کار نمی‌کنند. متوقف شود؟' );
			} else {
				echo Ui::action( 'campaign_status', array( 'id' => $id, 'to' => 'active' ), 'paused' === $r['status'] ? 'ادامه' : 'فعال‌سازی' );
			}
			echo '<details class="sd-more"><summary aria-label="کارهای بیشتر">⋯</summary><div>';
			echo '<a class="sd-btn is-small" href="' . esc_url( Admin::url( array( 'tab' => 'reports', 'campaign' => $id ) ) ) . '">گزارش</a><a class="sd-btn is-small" href="' . esc_url( Admin::url( array( 'tab' => 'codes', 'campaign' => $id ) ) ) . '">کدها</a>';
			echo Ui::action( 'campaign_copy', array( 'id' => $id ), 'ساخت کپی' );
			if ( in_array( $r['status'], array( 'active', 'paused', 'finished' ), true ) ) {
				echo Ui::action( 'campaign_status', array( 'id' => $id, 'to' => 'cancelled' ), 'لغو', 'sd-btn is-small is-danger', 'همهٔ کدهای استفاده‌نشدهٔ این کمپین باطل و پیام‌های در صف حذف می‌شوند. لغو شود؟' );
			}
			if ( in_array( $r['status'], array( 'draft', 'cancelled', 'finished' ), true ) ) {
				echo Ui::action( 'campaign_delete', array( 'id' => $id ), 'حذف', 'sd-btn is-small is-danger', 'کمپین و همهٔ گزارش‌های آن برای همیشه حذف شود؟' );
			}
			// phpcs:enable
			echo '</div></details></td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/* ---------- editor ---------- */

	private static function editor( array $c ): void {
		$cfg   = $c['config'];
		$s     = $cfg['schedule'];
		$t     = $cfg['trig'];
		$cp    = $cfg['coupon'];
		$r     = $cfg['rules'];
		$kinds = Campaigns::kinds();
		$fixed = 'draft' !== $c['status'];
		$delay = array( $t['delay'], 'min' );
		if ( $t['delay'] && 0 === $t['delay'] % 1440 ) {
			$delay = array( $t['delay'] / 1440, 'day' );
		} elseif ( $t['delay'] && 0 === $t['delay'] % 60 ) {
			$delay = array( $t['delay'] / 60, 'hour' );
		}
		$hours = array();
		foreach ( range( 0, 23 ) as $h ) {
			$hours[ $h ] = Util::fa( sprintf( '%02d:00', $h ) );
		}
		// phpcs:disable WordPress.Security.EscapeOutput -- Ui helpers return escaped markup.
		echo '<form class="sd-editor" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-campaign="' . (int) $c['id'] . '">' . Ui::hidden( 'campaign_save' ) . '<input type="hidden" name="id" value="' . (int) $c['id'] . '"><div class="sd-main">';

		echo '<section class="sd-card"><div class="sd-row">' . Ui::field( 'نام کمپین', Ui::text( 'name', $c['name'], array( 'required' => 'required', 'maxlength' => 150 ) ), 'فقط شما می‌بینید، مگر تخفیف خودکار باشد.', '', 'is-wide' );
		if ( $fixed ) {
			echo Ui::field( 'نوع', '<input type="hidden" name="kind" value="' . esc_attr( $c['kind'] ) . '"><p class="sd-static">' . esc_html( $kinds[ $c['kind'] ]['label'] ) . '</p>' );
		} else {
			echo Ui::field( 'نوع', Ui::select( 'kind', array_map( static fn( $k ) => $k['label'], in_array( $c['kind'], array( 'thanks', 'wheel', 'bundle' ), true ) ? $kinds : array_diff_key( $kinds, array( 'thanks' => 1, 'wheel' => 1, 'bundle' => 1 ) ) ), $c['kind'] ) );
		}
		echo '</div></section>';

		/* When */
		echo '<section class="sd-card"><h3>زمان</h3><div class="sd-row">';
		$occ = array( '' => 'انتخاب مناسبت…' );
		foreach ( Occasions::upcoming() as $o ) {
			$occ[ Util::date( $o['ts'], false, true ) ] = $o['name'] . '، ' . Util::date( $o['ts'] ) . ( $o['approx'] ? ' (تقریبی)' : '' );
		}
		echo Ui::field( 'تاریخ و ساعت ارسال', Ui::date( 'c[schedule][send_at]', $s['send_at'], true, '10:00' ), 'خالی = بلافاصله پس از فعال‌سازی.', 'kind=once' );
		echo Ui::field( 'مناسبت', Ui::select( '', $occ, '', array( 'data-occasion' => 'c[schedule][send_at]' ) ), 'تاریخ ارسال را پر می‌کند. مناسبت‌های قمری ممکن است یک روز جابه‌جا باشند.', 'kind=once' );
		echo Ui::field( 'تکرار', Ui::select( 'c[schedule][repeat]', array( 'none' => 'فقط یک‌بار', 'daily' => 'هر روز', 'weekly' => 'هر هفته', 'monthly' => 'هر ماه', 'yearly' => 'هر سال' ), $s['repeat'] ), '', 'kind=once' );
		echo Ui::field( 'چند روز قبل', Ui::num( 'c[trig][days_before]', $t['days_before'], 'روز' ), 'تولد: قبل از روز تولد. خرید دوباره: قبل از تمام شدن کالا؛ مدت مصرف هر کالا در «باشگاه و کش‌بک» است.', 'kind=birthday|refill' );
		echo Ui::field( 'ساعت بررسی روزانه', Ui::select( 'c[schedule][hour]', $hours, $s['hour'] ), '', 'kind=birthday|segment|refill' );
		echo Ui::field( 'ارسال با تأخیر', '<span class="sd-combo">' . Ui::num( 'c[trig][delay]', $delay[0] ) . Ui::select( 'c[trig][delay_unit]', array( 'min' => 'دقیقه', 'hour' => 'ساعت', 'day' => 'روز' ), $delay[1], array( 'aria-label' => 'واحد' ) ) . '</span>', '', 'kind=welcome|cart|purchase' );
		echo Ui::field( 'فاصلهٔ ارسال دوباره به همان مشتری', Ui::num( 'c[trig][cooldown]', $t['cooldown'], 'روز' ), 'خالی: در «گروه خودکار» فقط یک‌بار؛ در بقیه بدون محدودیت.', 'kind=segment|refill|cart|purchase' );
		echo Ui::field( 'حداقل مبلغ سبد', Ui::money( 'c[trig][min_cart]', $t['min_cart'] ), '', 'kind=cart' );
		echo Ui::field( 'حداقل مبلغ سفارش', Ui::money( 'c[trig][min_order]', $t['min_order'] ), '', 'kind=purchase|referral_reward' );
		echo '</div><div class="sd-row">' . Ui::field( 'شروع کمپین', Ui::date( 'c[schedule][start]', $s['start'], true, '00:00' ), 'خالی = از همین حالا' ) . Ui::field( 'پایان کمپین', Ui::date( 'c[schedule][end]', $s['end'], true, '23:59' ), 'خالی = بدون پایان' ) . '</div></section>';

		/* Who */
		echo '<section class="sd-card" data-if="kind=once|birthday|segment|refill|welcome|cart|purchase"><h3>چه کسانی</h3>' . Ui::seg( 'c[audience][mode]', array( 'all' => 'همهٔ مشتریان', 'lists' => 'گروه موبایل، ایمیل یا کد ملی', 'conditions' => 'با شرط', 'both' => 'گروه و شرط' ), $cfg['audience']['mode'] );
		$lists = Lists::options();
		echo '<div' . Ui::when( 'c[audience][mode]=lists|both' ) . '>' . Ui::field( '', '<p class="sd-hint">اگر فایل ستون «اعتبار» داشته باشد، مبلغ هر نفر از همان خوانده می‌شود و مبلغ پایین فقط برای بقیه است.</p>', '', 'c[coupon][type]=credit' ) . ( $lists ? Ui::checks( 'c[audience][lists]', $lists, $cfg['audience']['lists'] ) : '<p class="sd-hint">هنوز گروهی نساخته‌اید.</p>' ) . '<p><a href="' . esc_url( Admin::url( array( 'tab' => 'customers' ) ) ) . '" target="_blank">ساخت گروه جدید</a></p></div>';
		echo '<div' . Ui::when( 'c[audience][mode]=conditions|both' ) . '>' . Ui::builder( 'c[audience][groups]', $cfg['audience']['groups'] ) . '</div></section>';

		/* Discount */
		echo '<section class="sd-card"><h3>تخفیف</h3>';
		echo '<div data-if="kind=once|birthday|segment|refill|welcome|cart|purchase|referral_friend|referral_reward|popup">' . Ui::seg( 'c[coupon][mode]', array( 'unique' => 'کد اختصاصی برای هر نفر', 'shared' => 'یک کد مشترک', 'none' => 'بدون کد، فقط پیام' ), $cp['mode'] ) . '</div>';
		echo Ui::toggle( 'c[coupon][auto]', $cp['auto'], 'اعمال خودکار روی سبد، بدون وارد کردن کد', 'اگر چند تخفیف خودکار هم‌زمان ممکن باشد، بهترینِ آن‌ها برای مشتری اعمال می‌شود.', 'kind=public' );
		echo '<div class="sd-row"' . Ui::when( '_code=1' ) . '>';
		echo Ui::field( 'کد', Ui::text( 'c[coupon][code]', $cp['code'], array( 'dir' => 'ltr', 'maxlength' => 40, 'placeholder' => 'YALDA20' ) ), 'برای تخفیف خودکار می‌تواند خالی باشد.', '_mode=shared' );
		echo Ui::field( 'الگوی کد', Ui::text( 'c[coupon][pattern]', $cp['pattern'], array( 'dir' => 'ltr', 'maxlength' => 40 ) ), '# حرف یا رقم تصادفی، * رقم تصادفی', '_mode=unique' );
		echo Ui::field( 'نوع تخفیف', Ui::select( 'c[coupon][type]', array( 'percent' => 'درصدی', 'fixed' => 'مبلغ ثابت از سبد', 'fixed_product' => 'مبلغ ثابت از هر محصول', 'tiers' => 'پلکانی', 'credit' => 'اعتبار خرید (بقیه را خود مشتری می‌پردازد)', 'none' => 'فقط ارسال رایگان' ), $cp['type'] ) );
		echo Ui::field( 'درصد', Ui::num( 'c[coupon][amount]', $cp['amount'], '٪', array( 'data-amount' => 'percent' ) ), '', 'c[coupon][type]=percent' );
		echo Ui::field( 'مبلغ', Ui::money( 'c[coupon][amount]', $cp['amount'], array( 'data-amount' => 'fixed' ) ), '', 'c[coupon][type]=fixed|fixed_product|credit' );
		echo Ui::field( 'سقف مبلغ تخفیف', Ui::money( 'c[coupon][max_discount]', $cp['max_discount'] ), 'خالی = بدون سقف', 'c[coupon][type]=percent|fixed_product|tiers' );
		echo '</div><div class="sd-tiers"' . Ui::when( '_code=1;c[coupon][type]=tiers' ) . '><div class="sd-row">' . Ui::field( 'پله بر اساس', Ui::select( 'c[coupon][tier_by]', array( 'amount' => 'مبلغ خرید', 'qty' => 'تعداد کالا' ), $cp['tiers']['by'] ) ) . Ui::field( 'تخفیف هر پله', Ui::select( 'c[coupon][tier_kind]', array( 'percent' => 'درصدی', 'fixed' => 'مبلغ ثابت' ), $cp['tiers']['kind'] ) ) . '</div><div class="sd-tierrows">';
		foreach ( $cp['tiers']['rows'] ?: array( array( 0, 0 ) ) as $row ) {
			echo '<div class="sd-tier"><span>از</span>' . Ui::num( 'c[coupon][tier_from][]', $row[0], '', array( 'aria-label' => 'از مقدار', 'data-money' => 1 ) ) . '<span>به بالا، تخفیف</span>' . Ui::num( 'c[coupon][tier_val][]', $row[1], '', array( 'aria-label' => 'مقدار تخفیف', 'data-money' => 1 ) ) . '<button type="button" class="sd-x" aria-label="حذف پله">×</button></div>';
		}
		echo '</div><button type="button" class="sd-btn is-small" data-add-tier>افزودن پله</button></div>';
		echo '<div class="sd-row"' . Ui::when( '_code=1' ) . '>';
		echo Ui::field( 'مدت اعتبار کد', Ui::num( 'c[coupon][valid_days]', $cp['valid_days'], 'روز' ), 'خالی = تا پایان کمپین', 'kind=once|birthday|segment|refill|welcome|cart|purchase|referral_friend|referral_reward|popup|bulk' );
		echo Ui::field( 'سقف کل استفاده', Ui::num( 'c[coupon][usage_limit]', $cp['usage_limit'], 'بار' ), 'با پر شدن سقف، کمپین خودکار تمام می‌شود.' );
		echo Ui::field( 'سقف استفادهٔ هر نفر', Ui::num( 'c[coupon][per_user]', $cp['per_user'], 'بار' ), 'با شماره موبایل هم کنترل می‌شود، پس چند حساب با یک شماره یک نفر حساب می‌شوند.', '_mode=shared' );
		echo Ui::field( 'حداکثر تعداد کد', Ui::num( 'c[coupon][max_codes]', $cp['max_codes'], 'کد' ), '', '_mode=unique' );
		echo '</div><div class="sd-toggles"' . Ui::when( '_code=1' ) . '>' . Ui::toggle( 'c[coupon][free_ship]', $cp['free_ship'], 'ارسال رایگان هم بدهد', 'روش «ارسال رایگان» ووکامرس باید با شرط «کوپن معتبر» تعریف شده باشد.' ) . Ui::toggle( 'c[coupon][stackable]', $cp['stackable'], 'قابل ترکیب با کدهای دیگر' ) . ( Shield::on() ? Ui::toggle( 'c[coupon][below_cost]', $cp['below_cost'], 'اجازهٔ فروش زیر قیمت خرید', 'برای حراج عمدی؛ سپر سود به این کمپین کاری ندارد.' ) : '' ) . Ui::toggle( 'c[coupon][owner_only]', $cp['owner_only'], 'فقط صاحب کد بتواند استفاده کند', 'با حساب کاربری، موبایل یا ایمیل صاحب کد سنجیده می‌شود.', '_mode=unique' ) . Ui::toggle( 'c[coupon][auto_owner]', $cp['auto_owner'], 'با ورود صاحب کد، خودکار روی سبدش اعمال شود', 'برای امنیت، شماره باید با ورود پیامکی تأیید شده باشد؛ نوشتن شماره در پروفایل کافی نیست.', '_mode=unique;kind=once|birthday|segment|refill|welcome|cart|purchase|referral_friend|referral_reward|popup' ) . Ui::toggle( 'c[coupon][popup_owner]', $cp['popup_owner'], 'با ورود صاحب کد، پاپ‌آپ کد و اعتبارش نمایش داده شود', 'در هر بازدید یک‌بار؛ در سبد و صفحهٔ پرداخت نمایش داده نمی‌شود.', '_mode=unique;kind=once|birthday|segment|refill|welcome|cart|purchase|referral_friend|referral_reward|popup' ) . Ui::toggle( 'c[coupon][keep]', $cp['keep'], 'ماندهٔ اعتبار برای خریدهای بعدی بماند', 'خاموش: فقط یک خرید؛ مانده می‌سوزد.', 'c[coupon][type]=credit' ) . '</div></section>';

		if ( Shield::on() ) {
			echo '<div class="sd-note is-shield" data-shield' . ( '' === ( $w = $c['id'] ? Shield::words( $c ) : '' ) ? ' hidden' : '' ) . ' role="status">' . esc_html( $w ) . '</div>';
		}
		echo '<section class="sd-card" data-if="kind=' . implode( '|', Lift::KINDS ) . '"><h3>اندازه‌گیری سود واقعی</h3><div class="sd-row">' . Ui::field( 'گروه شاهد', Ui::num( 'c[coupon][holdout]', $cp['holdout'], '٪' ), 'این درصد از مخاطبان، تصادفی، نه پیام می‌گیرند نه کد. در گزارش، خریدشان با بقیه مقایسه می‌شود تا معلوم شود کمپین چقدر فروش اضافه آورده. برای جواب روشن، گروه شاهد دست‌کم ۱۰۰ نفر باشد.' ) . '</div></section>';

		/* Rules */
		$open = array_filter( $r );
		echo '<section class="sd-card"' . Ui::when( '_code=1' ) . '><h3>شرط‌های سبد خرید</h3><div class="sd-row">' . Ui::field( 'حداقل مبلغ سبد', Ui::money( 'c[rules][min_amount]', $r['min_amount'] ) ) . Ui::field( 'حداکثر مبلغ سبد', Ui::money( 'c[rules][max_amount]', $r['max_amount'] ), 'با حداقل، یک بازه می‌سازد.' ) . Ui::field( 'حداقل تعداد کالا', Ui::num( 'c[rules][min_qty]', $r['min_qty'], 'عدد' ) ) . Ui::field( 'حداکثر تعداد کالا', Ui::num( 'c[rules][max_qty]', $r['max_qty'], 'عدد' ) ) . '</div><div class="sd-toggles">' . Ui::toggle( 'c[rules][first_order]', $r['first_order'], 'فقط برای اولین خرید' ) . Ui::toggle( 'c[rules][logged_in]', $r['logged_in'], 'فقط برای کاربران واردشده' ) . Ui::toggle( 'c[rules][ex_sale]', $r['ex_sale'], 'محصولات حراج‌خورده حساب نشوند' ) . '</div>';
		$prod = array_intersect_key( $r, array_flip( array( 'products', 'ex_products', 'cats', 'ex_cats', 'tags', 'ex_tags', 'brands', 'ex_brands', 'attrs', 'ex_attrs', 'only_variable', 'ex_variable', 'item_min', 'item_max' ) ) );
		echo '<details class="sd-fold"' . ( array_filter( $prod ) ? ' open' : '' ) . '><summary>محصولات مشمول و مستثنا</summary><div class="sd-pairs">';
		foreach ( array( 'products' => array( 'محصول یا تنوع', 'product' ), 'cats' => array( 'دسته', 'product_cat' ), 'tags' => array( 'برچسب', 'product_tag' ), 'brands' => array( 'برند', 'brand' ), 'attrs' => array( 'ویژگی', 'attribute' ) ) as $k => [ $label, $source ] ) {
			if ( 'brands' === $k && ! Coupons::brand_taxonomies() ) {
				continue;
			}
			echo Ui::field( 'فقط این ' . $label . '‌ها', Ui::picker( "c[rules][$k]", $source, $r[ $k ] ) ) . Ui::field( 'به‌جز این ' . $label . '‌ها', Ui::picker( "c[rules][ex_$k]", $source, $r[ "ex_$k" ] ) );
		}
		echo Ui::field( 'قیمت هر کالا از', Ui::money( 'c[rules][item_min]', $r['item_min'] ) ) . Ui::field( 'قیمت هر کالا تا', Ui::money( 'c[rules][item_max]', $r['item_max'] ) );
		echo '</div><div class="sd-toggles">' . Ui::toggle( 'c[rules][only_variable]', $r['only_variable'], 'فقط محصولات متغیر' ) . Ui::toggle( 'c[rules][ex_variable]', $r['ex_variable'], 'محصولات متغیر حساب نشوند' ) . '</div></details>';
		$more  = $r['lists'] || $r['payments'] || $r['shippings'] || $r['weekdays'] || $r['hour_from'] || $r['hour_to'];
		$gates = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $g ) {
			if ( 'yes' === $g->enabled || in_array( $g->id, $r['payments'], true ) ) {
				$gates[ $g->id ] = wp_strip_all_tags( $g->get_title() ?: $g->get_method_title() );
			}
		}
		$ships = array();
		foreach ( WC()->shipping()->get_shipping_methods() as $m ) {
			$ships[ $m->id ] = wp_strip_all_tags( $m->get_method_title() );
		}
		$days = array();
		foreach ( array( 6, 0, 1, 2, 3, 4, 5 ) as $d ) {
			$days[ $d ] = Jalali::WEEKDAYS[ $d ];
		}
		echo '<details class="sd-fold"' . ( $more ? ' open' : '' ) . '><summary>گروه مشتری، روش پرداخت، روش ارسال، روز و ساعت</summary>' . Ui::field( 'فقط اعضای این گروه‌ها', Lists::options() ? Ui::checks( 'c[rules][lists]', Lists::options(), $r['lists'] ) : '<p class="sd-hint">هنوز گروهی ندارید.</p>', 'با شماره‌ای که با ورود پیامکی تأیید شده سنجیده می‌شود.' ) . Ui::field( 'فقط با این روش‌های پرداخت', $gates ? Ui::checks( 'c[rules][payments]', $gates, $r['payments'] ) : '<p class="sd-hint">روش پرداخت فعالی نیست.</p>' ) . Ui::field( 'فقط با این روش‌های ارسال', Ui::checks( 'c[rules][shippings]', $ships, $r['shippings'] ) ) . Ui::field( 'فقط این روزهای هفته', Ui::checks( 'c[rules][weekdays]', $days, $r['weekdays'] ) ) . '<div class="sd-row">' . Ui::field( 'از ساعت', Ui::text( 'c[rules][hour_from]', $r['hour_from'], array( 'type' => 'time', 'dir' => 'ltr' ) ) ) . Ui::field( 'تا ساعت', Ui::text( 'c[rules][hour_to]', $r['hour_to'], array( 'type' => 'time', 'dir' => 'ltr' ) ) ) . '</div></details></section>';

		echo self::card( $c );
		self::messages( $c );
		echo '</div>';

		/* Side */
		echo '<aside class="sd-side"><div class="sd-card"><div class="sd-between"><b>وضعیت</b>' . Ui::badge( $c['status'], Campaigns::STATUSES[ $c['status'] ] ) . '</div>';
		if ( 'active' === $c['status'] && $c['next_run'] ) {
			echo '<div class="sd-between"><span>اجرای بعدی</span><span>' . esc_html( Util::date( Util::ts( $c['next_run'] ), true ) ) . '</span></div>';
		}
		echo '<div class="sd-count" data-if="kind=once|birthday|segment"><span data-count-label>مخاطبان فعلی</span><strong data-count aria-live="polite">…</strong><small data-count-detail></small></div>';
		echo 'active' === $c['status'] ? '<button class="sd-btn is-main is-block" name="then" value="save">ذخیرهٔ تغییرات</button>' : '<button class="sd-btn is-main is-block" name="then" value="activate" data-activate>ذخیره و فعال‌سازی</button><button class="sd-btn is-block" name="then" value="save">فقط ذخیره</button>';
		echo '<a class="sd-back" href="' . esc_url( Admin::url( array( 'tab' => 'campaigns' ) ) ) . '">بازگشت به کمپین‌ها</a></div>';
		if ( 'bulk' === $c['kind'] && 'active' === $c['status'] ) {
			echo '<div class="sd-card"><b>تولید کد</b>' . Ui::num( 'count', 0, 'کد', array( 'form' => 'sd-bulk', 'aria-label' => 'تعداد کد' ) ) . '<button class="sd-btn is-block" form="sd-bulk">تولید</button></div>';
		}
		echo '</aside></form>';
		if ( 'bulk' === $c['kind'] ) {
			echo '<form id="sd-bulk" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( 'campaign_bulk' ) . '<input type="hidden" name="id" value="' . (int) $c['id'] . '"></form>';
		}
		// phpcs:enable
	}

	private static function chips(): string {
		$html = '<div class="sd-chips" aria-label="متغیرها">';
		foreach ( Messages::variables() as $k => $label ) {
			$html .= '<button type="button" data-var="{' . esc_attr( $k ) . '}">' . esc_html( $label ) . '</button>';
		}
		return $html . '</div>';
	}

	/** Words that go with the code when it is printed as a gift card. */
	private static function card( array $c ): string {
		$w = $c['config']['card'];
		return '<section class="sd-card"' . Ui::when( '_code=1' ) . '><details class="sd-fold"' . ( array_filter( $w ) ? ' open' : '' ) . '><summary>کارت هدیه: مناسبت و پیام</summary><p class="sd-hint">روی کارت چاپی می‌آید و در پیامک و ایمیل با {occasion} و {card_message} نوشته می‌شود.' . ( $c['id'] && Cards::ready() ? ' <a href="' . esc_url( Admin::url( array( 'tab' => 'codes', 'cards' => 1, 'campaign' => $c['id'] ) ) ) . '">چاپ کارت‌های این کمپین</a>' : '' ) . '</p>' . Admin_Gifts::words( $w, 'from', 'c[card][%s]' ) . '</details></section>';
	}

	private static function messages( array $c ): void {
		$sms   = $c['config']['sms'];
		$email = $c['config']['email'];
		$kinds = 'kind=once|birthday|segment|refill|welcome|cart|purchase|referral_friend|referral_reward|popup';
		// phpcs:disable WordPress.Security.EscapeOutput
		echo '<section class="sd-card" data-if="' . $kinds . '">' . Ui::toggle( 'c[sms][on]', $sms['on'], 'پیامک', Sms::ready() ? '' : 'سرویس پیامک هنوز وصل نیست؛ از «تنظیمات» وصلش کنید.' ) . '<div' . Ui::when( 'c[sms][on]=1' ) . '>' . Ui::seg( 'c[sms][mode]', array( 'text' => 'متن آزاد', 'pattern' => 'الگوی پنل پیامک' ), $sms['mode'] );
		echo '<div class="sd-compose"' . Ui::when( 'c[sms][mode]=text' ) . '><div>' . Ui::area( 'c[sms][text]', $sms['text'], 6, array( 'data-sms' => 1, 'aria-label' => 'متن پیامک' ) ) . self::chips() . '</div><div class="sd-phone"><div class="sd-bubble" data-preview></div><small data-parts></small></div></div>';
		echo '<div' . Ui::when( 'c[sms][mode]=pattern' ) . '><div class="sd-row">' . Ui::field( 'نام یا شمارهٔ الگو', Ui::text( 'c[sms][template]', $sms['template'], array( 'dir' => 'ltr' ) ), 'همان نامی که در پنل پیامک تأیید شده است.' );
		foreach ( $sms['tokens'] as $token => $var ) {
			echo Ui::field( '%' . $token, Ui::select( "c[sms][tokens][$token]", array( '' => '—' ) + Messages::variables(), $var ) );
		}
		echo '</div></div>' . self::test( $c, 'sms', 'شماره موبایل خودتان' ) . '</div></section>';

		echo '<section class="sd-card" data-if="' . $kinds . '">' . Ui::toggle( 'c[email][on]', $email['on'], 'ایمیل' ) . '<div' . Ui::when( 'c[email][on]=1' ) . '>' . Ui::field( 'موضوع', Ui::text( 'c[email][subject]', $email['subject'] ) ) . Ui::field( 'تیتر داخل ایمیل', Ui::text( 'c[email][heading]', $email['heading'] ) ) . Ui::field( 'متن', '<div>' . Ui::area( 'c[email][body]', $email['body'], 7 ) . self::chips() . '</div>', 'کد، تاریخ انقضا، دکمهٔ استفاده و لینک لغو دریافت خودکار زیر متن می‌آیند. HTML ساده هم مجاز است.' ) . self::test( $c, 'email', 'ایمیل خودتان' ) . '</div></section>';

		echo '<section class="sd-card"' . Ui::when( '_code=1' ) . '>' . Ui::field( 'صفحهٔ مقصد لینک کد', Ui::text( 'c[landing]', $c['config']['landing'], array( 'dir' => 'ltr', 'type' => 'url', 'placeholder' => home_url( '/shop/' ) ) ), 'مشتری با زدن لینک، کد را روی سبدش می‌گیرد و به این صفحه می‌رود. خالی = فروشگاه.' ) . '</section>';
		// phpcs:enable
	}

	private static function test( array $c, string $channel, string $label ): string {
		if ( ! $c['id'] ) {
			return '<p class="sd-hint">بعد از اولین ذخیره می‌توانید پیام آزمایشی بفرستید.</p>';
		}
		return '<div class="sd-test" data-test="' . $channel . '">' . Ui::text( '', '', array( 'dir' => 'ltr', 'placeholder' => 'sms' === $channel ? '09123456789' : 'you@example.com', 'aria-label' => $label ) ) . '<button type="button" class="sd-btn is-small">ارسال آزمایشی</button><span role="status"></span><small class="sd-hint">آخرین نسخهٔ ذخیره‌شده فرستاده می‌شود.</small></div>';
	}
}
