<?php
/**
 * Dashboard, codes, customers, calendar, reports and settings screens.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput -- Ui helpers and Util::num/price output is escaped or numeric.
final class Admin_Pages {
	private const CODE_STATUS = array( 'pending' => 'در حال ساخت', 'issued' => 'استفاده‌نشده', 'used' => 'استفاده‌شده', 'expired' => 'منقضی', 'revoked' => 'باطل‌شده', 'control' => 'گروه شاهد (بدون پیام و کد)' );

	/* ---------- dashboard ---------- */

	public static function dashboard(): void {
		global $wpdb;
		$all    = Reports::sum( Reports::campaigns( Util::gmt( Util::day( time(), -29 ) ) ) );
		$days   = Reports::daily( 30 );
		$sales  = array_sum( array_column( $days, 'revenue' ) );
		$orders = array_sum( array_column( $days, 'orders' ) );
		$active = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DB::t( 'campaigns' ) . " WHERE status = 'active'" ); // phpcs:ignore

		echo '<div class="sd-head"><h2>۳۰ روز گذشته</h2><a class="sd-btn is-main" href="' . esc_url( Admin::url( array( 'tab' => 'campaigns', 'new' => 1 ) ) ) . '">کمپین جدید</a></div>';
		echo '<div class="sd-dash"><section class="sd-card sd-sales"><div class="sd-between"><div><span>فروش با کدهای SmartDeal</span><strong class="sd-big">' . esc_html( Util::price( $sales ) ) . '</strong></div><small>' . Util::num( $orders ) . ' سفارش · ' . esc_html( Util::price( $all['discount'] ) ) . ' تخفیف داده‌شده</small></div>';
		self::chart( $days );
		echo '</section><section class="sd-card"><dl class="sd-kv"><div><dt>کمپین فعال</dt><dd>' . Util::num( $active ) . '</dd></div><div><dt>کد صادرشده</dt><dd>' . Util::num( $all['codes'] ) . '</dd></div><div><dt>پیام ارسال‌شده</dt><dd>' . Util::num( $all['sent'] ) . '</dd></div><div><dt>پیام ناموفق</dt><dd' . ( $all['failed'] ? ' class="is-bad"' : '' ) . '>' . Util::num( $all['failed'] ) . '</dd></div><div><dt>در صف ارسال</dt><dd>' . Util::num( $all['queued'] ) . '</dd></div></dl></section></div>';

		echo '<div class="sd-dash is-even"><section class="sd-card"><h3>مناسبت‌های پیش رو</h3><ul class="sd-list">';
		foreach ( array_slice( Occasions::upcoming( 150 ), 0, 5 ) as $o ) {
			$left = (int) round( ( $o['ts'] - Util::day( time() ) ) / DAY_IN_SECONDS );
			echo '<li><span><b>' . esc_html( $o['name'] ) . '</b><small>' . esc_html( Util::date( $o['ts'] ) . ( $o['approx'] ? ' (تقریبی)' : '' ) . ' · ' . ( $left ? Util::num( $left ) . ' روز دیگر' : 'امروز' ) ) . '</small></span><a class="sd-btn is-small" href="' . esc_url( Admin::url( array( 'tab' => 'campaigns', 'template' => 'seasonal', 'date' => Util::date( $o['ts'], false, true ) ) ) ) . '">ساخت کمپین</a></li>';
		}
		echo '</ul></section><section class="sd-card"><h3>وضعیت سیستم</h3><ul class="sd-list">';
		foreach ( self::health() as [ $ok, $label, $text ] ) {
			echo '<li><span><b>' . esc_html( $label ) . '</b><small>' . esc_html( $text ) . '</small></span>' . Ui::badge( $ok ? 'active' : 'paused', $ok ? 'خوب' : 'بررسی کنید' ) . '</li>';
		}
		echo '</ul></section></div>';
	}

	private static function health(): array {
		$tick     = (int) get_option( 'smartdeal_last_tick' );
		$age      = time() - $tick;
		$provider = array( 'shared' => 'از اتصال کاوه‌نگار افزونهٔ پیامک شما استفاده می‌شود.', 'kavenegar' => 'کاوه‌نگار وصل است.', 'smsir' => 'sms.ir وصل است.', 'melipayamak' => 'ملی‌پیامک وصل است.', 'off' => 'وصل نیست؛ از تنظیمات کلید را وارد کنید.' )[ Sms::provider() ];
		$birth    = self::birth_count();
		return array(
			array( $tick && $age < 1800, 'اجرای خودکار', $tick ? 'آخرین اجرا ' . Util::date( $tick, true ) . ( $age < 1800 ? '' : '. کمپین‌ها سر وقت اجرا نمی‌شوند؛ Cron هاست را فعال کنید.' ) : 'هنوز اجرا نشده است؛ چند دقیقه بعد دوباره ببینید.' ),
			array( Sms::ready(), 'پیامک', Sms::ready() && 'off' === Sms::provider() ? 'سرویس سفارشی وصل است.' : $provider ),
			array( (bool) Util::get( 'smtp_on' ), 'ایمیل', Util::get( 'smtp_on' ) ? 'با SMTP ارسال می‌شود.' : 'با تنظیم پیش‌فرض سایت ارسال می‌شود؛ برای نرسیدن به اسپم، SMTP را وصل کنید.' ),
			array( ! Customers::syncing(), 'مشتریان', Customers::syncing() ? 'در حال خواندن سفارش‌های قبلی.' : Util::num( Segments::count( array( 'mode' => 'all' ) )['n'] ) . ' مشتری، ' . Util::num( $birth ) . ' نفر با تاریخ تولد.' ),
		);
	}

	private static function birth_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DB::t( 'customers' ) . ' WHERE birth_md > 0' ); // phpcs:ignore
	}

	private static function chart( array $days ): void {
		$max = max( array_column( $days, 'revenue' ) );
		if ( $max <= 0 ) {
			echo '<p class="sd-empty">هنوز خریدی با کدهای SmartDeal ثبت نشده است. اولین فروش اینجا دیده می‌شود.</p>';
			return;
		}
		echo '<div class="sd-chart" role="img" aria-label="' . esc_attr( 'فروش روزانهٔ ۳۰ روز گذشته؛ بیشترین روز ' . Util::price( $max ) ) . '">';
		foreach ( $days as $d ) {
			$tip = Util::date( $d['ts'] ) . ': ' . Util::price( $d['revenue'] ) . '، ' . Util::num( $d['orders'] ) . ' سفارش';
			echo '<i data-tip="' . esc_attr( $tip ) . '"><b style="height:' . esc_attr( (string) round( $d['revenue'] / $max * 100, 1 ) ) . '%"></b></i>';
		}
		echo '</div><div class="sd-axis"><span>' . esc_html( Util::date( $days[0]['ts'] ) ) . '</span><span>بیشترین روز: ' . esc_html( Util::price( $max ) ) . '</span><span>امروز</span></div>';
	}

	/* ---------- codes ---------- */

	private static function codes_where( string $campaign, string $status, string $search ): string {
		global $wpdb;
		$w = array( '1=1' );
		if ( absint( $campaign ) ) {
			$w[] = $wpdb->prepare( 'i.campaign_id = %d', $campaign );
		}
		if ( isset( self::CODE_STATUS[ $status ] ) ) {
			$w[] = $wpdb->prepare( 'i.status = %s', $status );
		}
		if ( '' !== $search ) {
			$mobile = Util::mobile( $search );
			$like   = '%' . $wpdb->esc_like( Util::digits( $search ) ) . '%';
			$w[]    = $mobile ? $wpdb->prepare( 'i.mobile = %s', $mobile ) : $wpdb->prepare( '(i.code LIKE %s OR i.email LIKE %s OR i.mobile LIKE %s OR i.last_name LIKE %s)', $like, $like, $like, '%' . $wpdb->esc_like( Util::text( $search ) ) . '%' );
		}
		return implode( ' AND ', $w );
	}

	private static function campaign_names(): array {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( 'SELECT id, name FROM ' . DB::t( 'campaigns' ) . ' ORDER BY id DESC' ) as $r ) { // phpcs:ignore
			$out[ (int) $r->id ] = $r->name;
		}
		return $out;
	}

	public static function codes(): void {
		global $wpdb;
		if ( '' !== Admin::q( 'cards' ) ) {
			Admin_Gifts::printer( array( 'what' => 'codes', 'ids' => Admin::q( 'ids' ), 'campaign' => Admin::q( 'campaign' ), 'list' => Admin::q( 'list' ) ), array( 'tab' => 'codes', 'campaign' => Admin::q( 'campaign' ) ) );
			return;
		}
		$camp   = Admin::q( 'campaign' );
		$status = Admin::q( 'status' );
		$search = Admin::q( 's' );
		$page   = max( 1, absint( Admin::q( 'p', '1' ) ) );
		$names  = self::campaign_names();
		$rows   = $wpdb->get_results( 'SELECT i.*, m.status m_status, m.error m_error, m.delivery m_delivery FROM ' . DB::t( 'issues' ) . ' i LEFT JOIN ' . DB::t( 'messages' ) . " m ON m.issue_id = i.id AND m.channel = 'sms' WHERE " . self::codes_where( $camp, $status, $search ) . ' ORDER BY i.id DESC LIMIT 51 OFFSET ' . ( 50 * ( $page - 1 ) ), ARRAY_A ); // phpcs:ignore
		$more   = count( $rows ) > 50;
		$rows   = array_slice( $rows, 0, 50 );
		echo '<div class="sd-head"><h2>کدهای صادرشده</h2><div class="sd-exports">' . ( absint( $camp ) && Cards::ready() ? '<a class="sd-btn is-small is-main" href="' . esc_url( Admin::url( array( 'tab' => 'codes', 'cards' => 1, 'campaign' => $camp ) ) ) . '">چاپ کارت هدیهٔ این کمپین</a>' : '' ) . self::export_buttons( 'codes', array( 'campaign' => $camp, 'status' => $status, 's' => $search ) ) . '</div></div>';
		echo '<form class="sd-filter" method="get"><input type="hidden" name="page" value="' . esc_attr( Admin::PAGE ) . '"><input type="hidden" name="tab" value="codes">' . Ui::select( 'campaign', array( '' => 'همهٔ کمپین‌ها' ) + $names, $camp, array( 'aria-label' => 'کمپین' ) ) . Ui::select( 'status', array( '' => 'همهٔ وضعیت‌ها' ) + self::CODE_STATUS, $status, array( 'aria-label' => 'وضعیت' ) ) . Ui::text( 's', $search, array( 'type' => 'search', 'placeholder' => 'کد، موبایل، ایمیل یا نام خانوادگی', 'aria-label' => 'جستجو' ) ) . '<button class="sd-btn">جستجو</button></form>';
		if ( ! $rows ) {
			echo '<p class="sd-empty">کدی با این مشخصات نیست.</p>';
			return;
		}
		Admin_Gifts::pick_open( 'codes' );
		echo '<div class="sd-tablewrap"><table class="sd-table"><thead><tr>' . Admin_Gifts::pick_head() . '<th>کد</th><th>مشتری</th><th>کمپین</th><th>وضعیت</th><th>پیامک</th><th>صدور</th><th>انقضا</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$sms = $r['m_status'] ? ( $r['m_delivery'] ? Ui::badge( $r['m_delivery'], Messages::DELIVERY[ $r['m_delivery'] ] ?? '' ) : Ui::badge( $r['m_status'], Messages::STATUSES[ $r['m_status'] ] ?? '' ) ) . ( $r['m_error'] ? '<small>' . esc_html( $r['m_error'] ) . '</small>' : '' ) : '—';
			$who = trim( $r['first_name'] . ' ' . $r['last_name'] );
			echo '<tr>' . Admin_Gifts::pick_cell( (int) $r['id'], '' !== $r['code'] && 'issued' === $r['status'] ) . '<td><code dir="ltr">' . esc_html( $r['code'] ?: '—' ) . '</code></td><td>' . esc_html( $who ?: ( $r['mobile'] || $r['email'] ? '' : 'بدون نام' ) ) . '<small dir="ltr">' . esc_html( $r['mobile'] ?: $r['email'] ) . '</small></td><td>' . esc_html( $names[ (int) $r['campaign_id'] ] ?? '—' ) . '</td><td>' . Ui::badge( $r['status'], self::CODE_STATUS[ $r['status'] ] ?? $r['status'] ) . ( $r['clicks'] ? '<small>' . Util::num( $r['clicks'] ) . ' کلیک</small>' : '' ) . '</td><td>' . $sms . '</td><td>' . esc_html( Util::date( Util::ts( $r['created_at'] ), true ) ) . '</td><td>' . esc_html( $r['expires_at'] ? Util::date( Util::ts( $r['expires_at'] ) ) : '—' ) . '</td><td class="sd-acts">' . ( 'issued' === $r['status'] ? Ui::action( 'code_revoke', array( 'id' => $r['id'] ), 'باطل کردن', 'sd-btn is-small is-danger', 'این کد برای مشتری از کار می‌افتد. باطل شود؟' ) : '' ) . '</td></tr>';
		}
		echo '</tbody></table></div>' . Ui::pager( $page, $more, array( 'tab' => 'codes', 'campaign' => $camp, 'status' => $status, 's' => $search ) );
	}

	/* ---------- customers and lists ---------- */

	public static function customers(): void {
		global $wpdb;
		$list = absint( Admin::q( 'list' ) );
		if ( $list && isset( Lists::options()[ $list ] ) ) {
			self::list_members( $list );
			return;
		}
		if ( '' !== Admin::q( 'import' ) ) {
			Admin_Import::render();
			return;
		}
		$form   = '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( 'list_import' );
		$group  = '<div class="sd-row">' . Ui::field( 'به کدام گروه', Ui::select( 'list', array( 0 => 'گروه جدید' ) + Lists::options(), 0 ) ) . Ui::field( 'نام گروه جدید', Ui::text( 'name', '', array( 'placeholder' => 'مثلاً کارکنان ادارهٔ کار' ) ), '', 'list=0' ) . '</div>';
		$make   = Ui::toggle( 'accounts', 1, 'برای هر نفر حساب کاربری روی شماره موبایلش بساز', 'رمزی فرستاده نمی‌شود؛ با کد پیامکی وارد می‌شود. حساب‌های موجود دوباره ساخته نمی‌شوند.' );
		echo '<div class="sd-head"><h2>گروه‌های مشتریان</h2></div><div class="sd-dash is-even"><section class="sd-card"><h3>افزودن با فایل اکسل</h3><ol class="sd-steps"><li>فایل نمونه را بگیرید. <a class="sd-btn is-small" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=smartdeal&do=sample' ), 'smartdeal_sample' ) ) . '">دانلود فایل نمونه</a></li><li>سطرهای نمونه را پاک کنید، اطلاعات افراد را بنویسید و فایل را ذخیره کنید. راهنمای هر ستون در شیت دوم فایل هست.</li><li>همان فایل را اینجا بگذارید. در صفحهٔ بعد مشخص می‌کنید هر ستون چیست.</li></ol>' . $form . Ui::field( 'فایل اکسل', '<input type="file" name="file" accept=".xlsx,.csv,.txt" required>', 'xlsx یا CSV، حداکثر ۵ مگابایت' ) . $group . $make . '<button class="sd-btn is-main">بارگذاری و انتخاب ستون‌ها</button></form>';
		echo '<details class="sd-fold"><summary>بدون فایل: نوشتن یا چسباندن شماره‌ها</summary>' . $form . $group . '<div class="sd-row">' . Ui::field( 'نوع داده', Ui::select( 'kind', array( 'auto' => 'تشخیص خودکار', 'mobile' => 'موبایل', 'nid' => 'کد ملی', 'email' => 'ایمیل' ), 'auto' ) ) . '</div>' . Ui::field( 'هر نفر در یک سطر', Ui::area( 'rows', '', 5, array( 'dir' => 'ltr', 'placeholder' => "09121234567, سارا\n0012345679" ) ), 'نام اختیاری است. اعداد فارسی و ‎+98 هم درست خوانده می‌شود.' ) . $make . '<button class="sd-btn is-main">افزودن</button></form></details><p class="sd-hint">کد ملی و آدرس در گروه نمی‌مانند: فقط داخل حساب همان مشتری ذخیره می‌شوند و در گروه چهار رقم آخر کد ملی دیده می‌شود.</p></section>';
		echo '<section class="sd-card"><h3>گروه‌ها</h3>';
		$rows = $wpdb->get_results( 'SELECT l.id, l.name, l.created_at, COUNT(m.id) n, SUM(m.mobile<>\'\') mob FROM ' . DB::t( 'lists' ) . ' l LEFT JOIN ' . DB::t( 'list_members' ) . ' m ON m.list_id = l.id GROUP BY l.id ORDER BY l.id DESC', ARRAY_A ); // phpcs:ignore
		echo $rows ? '<ul class="sd-list">' : '<p class="sd-empty">هنوز گروهی نساخته‌اید.</p>';
		foreach ( $rows as $r ) {
			echo '<li><span><a class="sd-strong" href="' . esc_url( Admin::url( array( 'tab' => 'customers', 'list' => $r['id'] ) ) ) . '">' . esc_html( $r['name'] ) . '</a><small>' . Util::num( $r['n'] ) . ' نفر، ' . Util::num( $r['mob'] ) . ' شماره موبایل</small></span>' . Ui::action( 'list_delete', array( 'id' => $r['id'] ), 'حذف', 'sd-btn is-small is-danger', 'این گروه حذف شود؟ کدهایی که قبلاً صادر شده‌اند باقی می‌مانند.' ) . '</li>';
		}
		echo $rows ? '</ul>' : '';
		echo '</section></div>';

		echo '<div class="sd-head"><h2>جستجو در مشتریان فروشگاه</h2></div><section class="sd-card sd-explore" data-explore>' . Ui::builder( 'groups', array() ) . '<div class="sd-count"><strong data-count aria-live="polite">…</strong><small data-count-detail></small></div><div class="sd-tablewrap"><table class="sd-table"><thead><tr><th>نام</th><th>موبایل</th><th>سفارش</th><th>مجموع خرید</th><th>آخرین خرید</th></tr></thead><tbody data-rows></tbody></table></div><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( 'export' ) . '<input type="hidden" name="what" value="customers"><input type="hidden" name="groups" data-groups><button class="sd-btn is-small" name="format" value="xlsx">خروجی اکسل این گروه</button> <button class="sd-btn is-small" name="format" value="csv">CSV</button></form></section>';
	}

	private static function list_members( int $list ): void {
		global $wpdb;
		$page = max( 1, absint( Admin::q( 'p', '1' ) ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'list_members' ) . ' WHERE list_id = %d ORDER BY id DESC LIMIT 101 OFFSET %d', $list, 100 * ( $page - 1 ) ), ARRAY_A ); // phpcs:ignore
		$left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DB::t( 'list_members' ) . " WHERE list_id = %d AND mobile <> '' AND account IN (0,4)", $list ) ); // phpcs:ignore
		$wait = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DB::t( 'list_members' ) . ' WHERE list_id = %d AND account = 1', $list ) ); // phpcs:ignore
		echo '<div class="sd-head"><h2>' . esc_html( Lists::options()[ $list ] ) . '</h2><div class="sd-exports">' . ( $left ? Ui::action( 'list_accounts', array( 'id' => $list ), 'ساخت حساب برای ' . Util::num( $left ) . ' نفر بدون حساب' ) : '' ) . ( isset( Admin::tabs()['wallet'] ) ? '<a class="sd-btn is-small is-on" href="' . esc_url( Admin::url( array( 'tab' => 'wallet', 'list' => $list ) ) ) . '">شارژ یا کسر کیف پول</a>' : '' ) . self::export_buttons( 'members', array( 'list' => $list ) ) . '<a class="sd-btn is-small" href="' . esc_url( Admin::url( array( 'tab' => 'customers' ) ) ) . '">همهٔ گروه‌ها</a></div></div>';
		if ( $wait ) {
			echo '<div class="sd-note">' . Util::num( $wait ) . ' حساب در صف ساخت است. صفحه را کمی بعد تازه کنید.</div>';
		}
		$states = array( '' => '—' ) + Segments::fields()['state']['options'];
		echo '<details class="sd-card sd-fold"><summary>افزودن یک نفر</summary><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( 'member_add' ) . '<input type="hidden" name="list" value="' . (int) $list . '"><div class="sd-row">' . Ui::field( 'موبایل', Ui::text( 'mobile', '', array( 'dir' => 'ltr', 'required' => 'required', 'inputmode' => 'tel' ) ) ) . Ui::field( 'نام', Ui::text( 'first', '' ) ) . Ui::field( 'نام خانوادگی', Ui::text( 'last', '' ) ) . Ui::field( 'کد ملی', Ui::text( 'nid', '', array( 'dir' => 'ltr' ) ) ) . Ui::field( 'ایمیل', Ui::text( 'email', '', array( 'type' => 'email', 'dir' => 'ltr' ) ) ) . Ui::field( 'اعتبار جدا', Ui::money( 'amount', 0 ) ) . Ui::field( 'استان', Ui::select( 'state', $states, '' ) ) . Ui::field( 'شهر', Ui::text( 'city', '' ) ) . Ui::field( 'کد پستی', Ui::text( 'postcode', '', array( 'dir' => 'ltr' ) ) ) . '</div>' . Ui::field( 'آدرس', Ui::text( 'address', '' ) ) . Ui::toggle( 'accounts', 1, 'حساب کاربری هم ساخته شود' ) . '<button class="sd-btn is-main">افزودن</button></form></details>';
		if ( ! $rows ) {
			echo '<p class="sd-empty">این گروه خالی است.</p>';
			return;
		}
		echo '<div class="sd-tablewrap"><table class="sd-table"><thead><tr><th>نام</th><th>موبایل</th><th>ایمیل</th><th>کد ملی</th><th>اعتبار جدا</th><th>حساب کاربری</th><th></th></tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, 100 ) as $r ) {
			$state = $r['user_id'] && ! (int) $r['account'] ? 3 : (int) $r['account'];
			$label = Ui::badge( array( 1 => 'queued', 2 => 'active', 3 => 'active', 4 => 'failed' )[ $state ] ?? 'draft', Accounts::STATES[ $state ] );
			$label = $r['user_id'] && current_user_can( 'edit_user', $r['user_id'] ) ? '<a href="' . esc_url( get_edit_user_link( (int) $r['user_id'] ) ) . '">' . $label . '</a>' : $label;
			echo '<tr><td>' . esc_html( trim( $r['name'] . ' ' . $r['last_name'] ) ?: '—' ) . '</td><td dir="ltr">' . esc_html( $r['mobile'] ?: '—' ) . '</td><td dir="ltr">' . esc_html( $r['email'] ?: '—' ) . '</td><td dir="ltr">' . esc_html( $r['hint'] ?: '—' ) . '</td><td>' . esc_html( (float) $r['amount'] ? Util::price( $r['amount'] ) : '—' ) . '</td><td>' . $label . '</td><td class="sd-acts">' . Ui::action( 'member_delete', array( 'id' => $r['id'], 'list' => $list ), 'حذف', 'sd-btn is-small is-danger', 'از گروه حذف شود؟ حساب کاربری و کدهایش باقی می‌ماند.' ) . '</td></tr>';
		}
		echo '</tbody></table></div>' . Ui::pager( $page, count( $rows ) > 100, array( 'tab' => 'customers', 'list' => $list ) );
	}

	/* ---------- calendar ---------- */

	public static function calendar(): void {
		$jalali = Util::is_jalali();
		$now    = $jalali ? Jalali::parts() : array_map( 'intval', explode( '-', Util::raw_date( 'Y-n-j', time() ) ) );
		$y      = absint( Admin::q( 'y' ) ) ?: $now[0];
		$m      = min( 12, absint( Admin::q( 'm' ) ) ?: $now[1] );
		$y      = min( $now[0] + 5, max( $now[0] - 5, $y ) );
		$len    = $jalali ? Jalali::days_in_month( $y, $m ) : (int) gmdate( 't', gmmktime( 0, 0, 0, $m, 1, $y ) );
		$from   = Util::parse_date( "$y/$m/1" );
		$to     = Util::day( $from, $len );
		$days   = array_fill( 1, $len, array() );
		$put    = static function ( int $ts, string $class, string $text, string $url = '' ) use ( &$days, $from, $to ): void {
			if ( $ts >= $from && $ts < $to ) {
				$d = (int) round( ( Util::day( $ts ) - $from ) / DAY_IN_SECONDS ) + 1;
				$days[ $d ][] = $url ? '<a class="' . $class . '" href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a>' : '<span class="' . $class . '">' . esc_html( $text ) . '</span>';
			}
		};
		foreach ( Occasions::between( $from, $to ) as $o ) {
			$put( $o['ts'], 'is-occasion', $o['name'] . ( $o['approx'] ? ' ~' : '' ) );
		}
		foreach ( array_keys( self::campaign_names() ) as $id ) {
			$c   = Campaigns::get( $id );
			$s   = $c['config']['schedule'];
			$url = Admin::url( array( 'tab' => 'campaigns', 'edit' => $id ) );
			if ( in_array( $c['status'], array( 'draft', 'cancelled' ), true ) ) {
				continue;
			}
			foreach ( Campaigns::occurrences( $c, $from, $to ) as $ts ) {
				$put( $ts, 'is-send', Util::fa( Util::raw_date( 'H:i', $ts ) ) . ' ارسال ' . $c['name'], $url );
			}
			$put( $s['start'], 'is-span', 'شروع ' . $c['name'], $url );
			$put( $s['end'], 'is-span', 'پایان ' . $c['name'], $url );
			if ( 'once' === $c['kind'] && $c['last_run'] ) {
				$put( Util::ts( $c['last_run'] ), 'is-done', 'ارسال شد: ' . $c['name'], $url );
			}
		}
		foreach ( Popups::live() as $p ) {
			$url = Admin::url( array( 'tab' => 'popups', 'edit' => $p['id'] ) );
			$put( $p['config']['start'], 'is-span', 'شروع پاپ‌آپ ' . $p['name'], $url );
			$put( $p['config']['end'], 'is-span', 'پایان پاپ‌آپ ' . $p['name'], $url );
		}
		$nav   = static function ( int $add ) use ( $y, $m ): string {
			$t = $y * 12 + $m - 1 + $add;
			return esc_url( Admin::url( array( 'tab' => 'calendar', 'y' => intdiv( $t, 12 ), 'm' => $t % 12 + 1 ) ) );
		};
		$title = $jalali ? Jalali::MONTHS[ $m ] . ' ' . Util::fa( (string) $y ) : Util::fa( sprintf( '%04d/%02d', $y, $m ) );
		echo '<div class="sd-head"><h2>' . esc_html( $title ) . '</h2><nav class="sd-pager"><a class="sd-btn is-small" href="' . $nav( -1 ) . '">ماه قبل</a><a class="sd-btn is-small" href="' . esc_url( Admin::url( array( 'tab' => 'calendar' ) ) ) . '">امروز</a><a class="sd-btn is-small" href="' . $nav( 1 ) . '">ماه بعد</a></nav></div><div class="sd-cal"><div class="sd-cal__head">';
		foreach ( array( 'شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه' ) as $d ) {
			echo '<span>' . $d . '</span>';
		}
		echo '</div><div class="sd-cal__grid">';
		$offset = ( (int) Util::raw_date( 'w', $from ) + 1 ) % 7; // Weeks start on Saturday.
		echo str_repeat( '<div class="is-out"></div>', $offset );
		foreach ( $days as $d => $items ) {
			$ts    = Util::day( $from, $d - 1 );
			$today = $ts === Util::day( time() );
			echo '<div' . ( $today ? ' class="is-today"' : '' ) . '><header><b>' . Util::fa( (string) $d ) . '</b>' . ( $ts >= Util::day( time() ) ? '<a href="' . esc_url( Admin::url( array( 'tab' => 'campaigns', 'new' => 1, 'date' => Util::date( $ts, false, true ) ) ) ) . '" aria-label="' . esc_attr( 'کمپین جدید برای ' . Util::date( $ts ) ) . '">+</a>' : '' ) . '</header>' . implode( '', $items ) . '</div>';
		}
		echo str_repeat( '<div class="is-out"></div>', ( 7 - ( $offset + $len ) % 7 ) % 7 );
		echo '</div></div><p class="sd-hint">کمپین‌های تولد، خوشامد، سبد رهاشده و گروه خودکار هر روز بررسی می‌شوند و تاریخ ثابتی در تقویم ندارند. تاریخ‌های ~ قمری و تقریبی‌اند.</p>';
	}

	/* ---------- reports ---------- */

	public static function reports(): void {
		global $wpdb;
		$views = array( 'campaigns' => 'کمپین‌ها', 'messages' => 'پیام‌ها', 'log' => 'تاریخچه' );
		$view  = isset( $views[ Admin::q( 'view' ) ] ) ? Admin::q( 'view' ) : 'campaigns';
		if ( absint( Admin::q( 'campaign' ) ) && Campaigns::get( absint( Admin::q( 'campaign' ) ) ) ) {
			self::campaign_report( Campaigns::get( absint( Admin::q( 'campaign' ) ) ) );
			return;
		}
		echo '<nav class="sd-subtabs">';
		foreach ( $views as $k => $l ) {
			echo '<a href="' . esc_url( Admin::url( array( 'tab' => 'reports', 'view' => $k ) ) ) . '"' . ( $k === $view ? ' class="is-on" aria-current="page"' : '' ) . '>' . $l . '</a>';
		}
		echo '</nav>';
		$page = max( 1, absint( Admin::q( 'p', '1' ) ) );
		if ( 'messages' === $view ) {
			$status = Admin::q( 'status' );
			$where  = isset( Messages::STATUSES[ $status ] ) ? $wpdb->prepare( 'm.status = %s', $status ) : '1=1';
			$rows   = $wpdb->get_results( 'SELECT m.* FROM ' . DB::t( 'messages' ) . " m WHERE $where ORDER BY m.id DESC LIMIT 51 OFFSET " . ( 50 * ( $page - 1 ) ), ARRAY_A ); // phpcs:ignore
			$names  = self::campaign_names();
			echo '<div class="sd-head"><form class="sd-filter" method="get"><input type="hidden" name="page" value="' . esc_attr( Admin::PAGE ) . '"><input type="hidden" name="tab" value="reports"><input type="hidden" name="view" value="messages">' . Ui::select( 'status', array( '' => 'همهٔ وضعیت‌ها' ) + Messages::STATUSES, $status, array( 'aria-label' => 'وضعیت' ) ) . '<button class="sd-btn">نمایش</button></form><div>' . Ui::action( 'message_retry', array(), 'ارسال دوبارهٔ همهٔ ناموفق‌ها', 'sd-btn is-small', 'همهٔ پیام‌های ناموفق دوباره ارسال شوند؟' ) . '</div>' . self::export_buttons( 'messages', array( 'status' => $status ) ) . '</div>';
			if ( ! $rows ) {
				echo '<p class="sd-empty">پیامی با این وضعیت نیست.</p>';
				return;
			}
			echo '<div class="sd-tablewrap"><table class="sd-table"><thead><tr><th>گیرنده</th><th>کانال</th><th>کمپین</th><th>وضعیت</th><th>زمان</th><th></th></tr></thead><tbody>';
			foreach ( array_slice( $rows, 0, 50 ) as $r ) {
				echo '<tr><td dir="ltr">' . esc_html( $r['recipient'] ) . '</td><td>' . ( 'sms' === $r['channel'] ? 'پیامک' : 'ایمیل' ) . '</td><td>' . esc_html( $names[ (int) $r['campaign_id'] ] ?? '—' ) . '</td><td>' . Ui::badge( $r['status'], Messages::STATUSES[ $r['status'] ] ?? '' ) . ( $r['delivery'] ? ' ' . Ui::badge( $r['delivery'], Messages::DELIVERY[ $r['delivery'] ] ?? '' ) : '' ) . ( $r['error'] ? '<small>' . esc_html( $r['error'] ) . '</small>' : '' ) . '</td><td>' . esc_html( Util::date( Util::ts( $r['sent_at'] ?: $r['due_at'] ), true ) ) . '</td><td class="sd-acts">' . ( 'failed' === $r['status'] ? Ui::action( 'message_retry', array( 'id' => $r['id'] ), 'ارسال دوباره' ) : '' ) . '</td></tr>';
			}
			echo '</tbody></table></div>' . Ui::pager( $page, count( $rows ) > 50, array( 'tab' => 'reports', 'view' => 'messages', 'status' => $status ) );
			return;
		}
		if ( 'log' === $view ) {
			$rows = $wpdb->get_results( 'SELECT * FROM ' . DB::t( 'log' ) . ' ORDER BY id DESC LIMIT 101 OFFSET ' . ( 100 * ( $page - 1 ) ), ARRAY_A ); // phpcs:ignore
			echo '<div class="sd-head"><h2>تاریخچهٔ کارها</h2>' . self::export_buttons( 'log' ) . '</div><div class="sd-tablewrap"><table class="sd-table"><thead><tr><th>زمان</th><th>چه کسی</th><th>کار</th><th>توضیح</th></tr></thead><tbody>';
			foreach ( array_slice( $rows, 0, 100 ) as $r ) {
				echo '<tr><td>' . esc_html( Util::date( Util::ts( $r['created_at'] ), true ) ) . '</td><td>' . esc_html( self::actor( (int) $r['actor'] ) ) . '</td><td>' . esc_html( self::log_label( $r ) ) . '</td><td>' . esc_html( $r['note'] ) . '</td></tr>';
			}
			echo '</tbody></table></div>' . Ui::pager( $page, count( $rows ) > 100, array( 'tab' => 'reports', 'view' => 'log' ) );
			return;
		}
		$periods = array( '7' => '۷ روز', '30' => '۳۰ روز', '90' => '۹۰ روز', 'all' => 'از ابتدا' );
		$period  = isset( $periods[ Admin::q( 'period' ) ] ) ? Admin::q( 'period' ) : '30';
		$rows    = Reports::campaigns( self::since( (string) $period ) );
		echo '<div class="sd-head"><nav class="sd-pager">';
		foreach ( $periods as $k => $l ) {
			echo '<a class="sd-btn is-small' . ( (string) $k === (string) $period ? ' is-on' : '' ) . '" href="' . esc_url( Admin::url( array( 'tab' => 'reports', 'period' => $k ) ) ) . '">' . $l . '</a>';
		}
		echo '</nav>' . self::export_buttons( 'campaigns', array( 'period' => $period ) ) . '</div>';
		if ( ! $rows ) {
			echo '<p class="sd-empty">هنوز کمپینی نساخته‌اید.</p>';
			return;
		}
		echo '<div class="sd-tablewrap"><table class="sd-table"><thead><tr><th>کمپین</th><th>کد</th><th>ارسال</th><th>رسیده</th><th>کلیک</th><th>خرید</th><th>نرخ خرید</th><th>تخفیف داده‌شده</th><th>فروش</th></tr></thead><tbody>';
		foreach ( $rows as $id => $r ) {
			echo '<tr><td><a class="sd-strong" href="' . esc_url( Admin::url( array( 'tab' => 'reports', 'campaign' => $id ) ) ) . '">' . esc_html( $r['name'] ) . '</a></td><td>' . Util::num( $r['codes'] ) . '</td><td>' . Util::num( $r['sent'] ) . '</td><td>' . Util::num( $r['delivered'] ) . '</td><td>' . Util::num( $r['clicks'] ) . '</td><td>' . Util::num( $r['used'] ) . '</td><td>' . ( $r['codes'] ? Util::fa( number_format( min( 100, $r['used'] / $r['codes'] * 100 ), 1 ) ) . '٪' : '—' ) . '</td><td>' . esc_html( Util::price( $r['discount'] ) ) . '</td><td><b>' . esc_html( Util::price( $r['revenue'] ) ) . '</b></td></tr>';
		}
		echo '</tbody></table></div><p class="sd-hint">فروش یعنی مبلغ پرداخت‌شدهٔ سفارش‌هایی که کد همان کمپین را داشته‌اند، منهای مبالغ مسترد شده. سفارش لغوشده حساب نمی‌شود. ستون «رسیده» با گزارش تحویل کاوه‌نگار پر می‌شود.</p>';
	}

	/** Company-style report: who used the code, who did not, how much is left. */
	private static function campaign_report( array $c ): void {
		$id     = $c['id'];
		$filter = isset( Reports::PEOPLE[ Admin::q( 'who' ) ] ) ? Admin::q( 'who' ) : '';
		$page   = max( 1, absint( Admin::q( 'p', '1' ) ) );
		$credit = 'credit' === $c['config']['coupon']['type'];
		$t      = Reports::people_sum( $id );
		$rows   = Reports::people( $id, $filter, 51, 50 * ( $page - 1 ) );
		echo '<div class="sd-head"><h2>گزارش ' . esc_html( $c['name'] ) . '</h2><div class="sd-exports">' . ( Cards::ready() ? '<a class="sd-btn is-small" href="' . esc_url( Admin::url( array( 'tab' => 'codes', 'cards' => 1, 'campaign' => $id ) ) ) . '">چاپ کارت هدیه</a>' : '' ) . ( in_array( $c['status'], array( 'active', 'finished' ), true ) && ( $c['config']['sms']['on'] || $c['config']['email']['on'] ) ? Ui::action( 'remind', array( 'id' => $id ), 'یادآوری به استفاده‌نکرده‌ها', 'sd-btn is-small', 'همان پیام کمپین دوباره برای کسانی که کدشان را استفاده نکرده‌اند ارسال شود؟' ) : '' ) . Ui::action( 'export', array( 'what' => 'people', 'format' => 'xlsx', 'campaign' => $id, 'who' => $filter ), 'خروجی اکسل' ) . Ui::action( 'export', array( 'what' => 'people', 'format' => 'csv', 'campaign' => $id, 'who' => $filter ), 'CSV' ) . '<a class="sd-btn is-small" href="' . esc_url( Admin::url( array( 'tab' => 'reports' ) ) ) . '">همهٔ گزارش‌ها</a></div></div>';
		$stats = array(
			array( 'کد گرفته‌اند', Util::num( $t['people'] ) . ' نفر', Util::num( $t['sent'] ) . ' پیام ارسال‌شده' . ( $t['failed'] ? '، ' . Util::num( $t['failed'] ) . ' ناموفق' : '' ) ),
			array( 'استفاده کرده‌اند', Util::num( $t['used'] ) . ' نفر', Util::num( $t['orders'] ) . ' سفارش' ),
			array( 'استفاده نکرده‌اند', Util::num( $t['people'] - $t['used'] ) . ' نفر', Util::num( $t['clicked'] ) . ' نفر لینک را باز کرده‌اند' ),
		);
		if ( $credit ) {
			$stats[] = array( 'اعتبار مصرف‌شده', Util::price( $t['credit_used'] ), 'از ' . Util::price( $t['credit'] ) );
			$stats[] = array( 'ماندهٔ اعتبار', Util::price( max( 0, $t['credit'] - $t['credit_used'] ) ), '' );
			$stats[] = array( 'پرداخت از جیب مشتری', Util::price( $t['revenue'] ), 'مبلغ نهایی سفارش‌ها پس از کسر اعتبار' );
		} else {
			$stats[] = array( 'تخفیف داده‌شده', Util::price( $t['discount'] ), '' );
			$stats[] = array( 'فروش', Util::price( $t['revenue'] ), '' );
		}
		echo '<div class="sd-stats">';
		foreach ( $stats as [ $label, $value, $note ] ) {
			echo '<div><span>' . esc_html( $label ) . '</span><strong>' . esc_html( $value ) . '</strong><small>' . esc_html( $note ) . '</small></div>';
		}
		echo '</div>';
		Admin_Growth::lift( $c );
		self::without_code( $c );
		if ( 'shared' === $c['config']['coupon']['mode'] ) {
			echo '<p class="sd-note">این کمپین یک کد مشترک دارد، پس معلوم نیست هر خرید مال کدام گیرنده است. برای گزارش نفر‌به‌نفر، «کد اختصاصی برای هر نفر» را انتخاب کنید.</p>';
		}
		echo '<nav class="sd-subtabs">';
		foreach ( Reports::PEOPLE as $k => $l ) {
			echo '<a href="' . esc_url( Admin::url( array( 'tab' => 'reports', 'campaign' => $id, 'who' => $k ) ) ) . '"' . ( $k === $filter ? ' class="is-on" aria-current="page"' : '' ) . '>' . esc_html( $l ) . '</a>';
		}
		echo '</nav>';
		if ( ! $rows ) {
			echo '<p class="sd-empty">کسی در این گروه نیست.</p>';
			return;
		}
		echo '<div class="sd-tablewrap"><table class="sd-table"><thead><tr><th>نام</th><th>موبایل</th><th>کد</th><th>پیام</th><th>وضعیت</th><th>سفارش</th>' . ( $credit ? '<th>اعتبار</th><th>مصرف‌شده</th><th>مانده</th>' : '<th>تخفیف</th>' ) . '<th>پرداخت خودش</th></tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, 50 ) as $r ) {
			$links = array();
			foreach ( array_filter( explode( ',', (string) $r['orders'] ) ) as $oid ) {
				$order   = wc_get_order( (int) $oid );
				$links[] = $order && current_user_can( 'edit_shop_orders' ) ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html( Util::fa( $order->get_order_number() ) ) . '</a>' : Util::fa( $oid );
			}
			echo '<tr><td>' . esc_html( trim( $r['first_name'] . ' ' . $r['last_name'] ) ?: '—' ) . '</td><td dir="ltr">' . esc_html( $r['mobile'] ?: $r['email'] ?: '—' ) . '</td><td><code dir="ltr">' . esc_html( $r['code'] ) . '</code></td><td>' . ( $r['m_delivery'] ? Ui::badge( $r['m_delivery'], Messages::DELIVERY[ $r['m_delivery'] ] ?? '' ) : ( $r['m_status'] ? Ui::badge( $r['m_status'], Messages::STATUSES[ $r['m_status'] ] ?? '' ) : '—' ) ) . ( $r['m_error'] ? '<small>' . esc_html( $r['m_error'] ) . '</small>' : '' ) . '</td><td>' . Ui::badge( $r['uses'] ? 'used' : $r['status'], self::person_status( $r ) ) . ( $r['last_use'] ? '<small>' . esc_html( Util::date( Util::ts( $r['last_use'] ) ) ) . '</small>' : '' ) . '</td><td>' . ( $links ? implode( '، ', $links ) : '—' ) . '</td>' . ( $credit ? '<td>' . esc_html( Util::price( $r['credit'] ) ) . '</td><td>' . esc_html( Util::price( $r['credit_used'] ) ) . '</td><td>' . esc_html( Util::price( max( 0, $r['credit'] - $r['credit_used'] ) ) ) . '</td>' : '<td>' . esc_html( Util::price( $r['discount'] ) ) . '</td>' ) . '<td>' . esc_html( $r['uses'] ? Util::price( $r['revenue'] ) : '—' ) . '</td></tr>';
		}
		echo '</tbody></table></div>' . Ui::pager( $page, count( $rows ) > 50, array( 'tab' => 'reports', 'campaign' => $id, 'who' => $filter ) );
		echo '<p class="sd-hint">«استفاده کرده» یعنی سفارش پرداخت شده است.' . ( $credit ? ' اعتبار سفارشی که هنوز پرداخت نشده تا یک ساعت رزرو می‌ماند و با لغو یا استرداد کامل سفارش برمی‌گردد.' : '' ) . '</p>';
	}

	private static function person_status( array $r ): string {
		return $r['uses'] ? 'استفاده کرده' : ( 'issued' === $r['status'] ? ( $r['clicks'] ? 'دیده، نخریده' : 'استفاده نکرده' ) : ( self::CODE_STATUS[ $r['status'] ] ?? $r['status'] ) );
	}

	/** People of the chosen lists who could not get a code at all. */
	private static function without_code( array $c ): void {
		global $wpdb;
		$a = $c['config']['audience'];
		if ( 'once' !== $c['kind'] || 'lists' !== $a['mode'] || ! $a['lists'] || ! $c['last_run'] ) {
			return;
		}
		$in   = implode( ',', Util::ids( $a['lists'] ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT lm.name, lm.hint, lm.mobile, lm.email FROM ' . DB::t( 'list_members' ) . " lm WHERE lm.list_id IN ($in) AND NOT EXISTS (SELECT 1 FROM " . DB::t( 'issues' ) . " i WHERE i.campaign_id = %d AND ((lm.mobile <> '' AND i.mobile = lm.mobile) OR (lm.mobile = '' AND lm.email <> '' AND i.email = lm.email))) LIMIT 200", $c['id'] ), ARRAY_A ); // phpcs:ignore
		if ( $rows ) {
			$names = array_map( static fn( $r ) => $r['name'] ?: ( $r['mobile'] ?: ( $r['email'] ?: $r['hint'] ) ), array_slice( $rows, 0, 15 ) );
			echo '<div class="sd-note">' . Ui::action( 'campaign_rest', array( 'id' => $c['id'] ), 'ارسال به افراد جدید' ) . ' ' . Util::num( count( $rows ) ) . ' نفر از گروه کد نگرفته‌اند، چون موبایل یا ایمیل ندارند، دریافت پیام را لغو کرده‌اند یا بعد از ارسال به گروه اضافه شده‌اند: ' . esc_html( implode( '، ', $names ) ) . ( count( $rows ) > 15 ? ' و…' : '' ) . '</div>';
		}
	}

	private static function since( string $period ): string {
		return 'all' === $period ? '' : Util::gmt( Util::day( time(), 1 - max( 1, absint( $period ) ) ) );
	}

	private static function actor( int $id ): string {
		$u = $id ? get_userdata( $id ) : null;
		return $u ? $u->display_name : 'سیستم';
	}

	private static function log_label( array $r ): string {
		$obj = array( 'campaign' => 'کمپین', 'popup' => 'پاپ‌آپ', 'list' => 'گروه', 'code' => 'کد', 'wallet' => 'کیف پول', 'settings' => 'تنظیمات', 'gift' => 'کارت هدیه', 'org' => 'سازمان', 'customer' => 'تخفیف مشتری' )[ $r['object'] ] ?? $r['object'];
		$act = array( 'create' => 'ساخت', 'edit' => 'ویرایش', 'delete' => 'حذف', 'active' => 'فعال‌سازی', 'paused' => 'توقف', 'finished' => 'پایان', 'cancelled' => 'لغو', 'run' => 'اجرای', 'import' => 'افزودن به', 'undo' => 'برگرداندن', 'used' => 'استفاده از', 'revoke' => 'باطل کردن', 'remind' => 'یادآوری', 'accounts' => 'ساخت حساب برای', 'block' => 'بستن', 'unblock' => 'باز کردن' )[ $r['action'] ] ?? $r['action'];
		return $act . ' ' . $obj . ( $r['object_id'] ? ' #' . Util::fa( (string) $r['object_id'] ) : '' );
	}

	/* ---------- exports ---------- */

	public static function export_buttons( string $what, array $args = array() ): string {
		return '<div class="sd-exports">' . Ui::action( 'export', array( 'what' => $what, 'format' => 'xlsx' ) + $args, 'خروجی اکسل' ) . Ui::action( 'export', array( 'what' => $what, 'format' => 'csv' ) + $args, 'CSV' ) . '</div>';
	}

	public static function export( string $what, string $format, array $in ): void {
		global $wpdb;
		$g    = static fn( string $k ): string => sanitize_text_field( is_scalar( $in[ $k ] ?? '' ) ? (string) ( $in[ $k ] ?? '' ) : '' );
		$date = static fn( ?string $v ): string => $v ? Util::date( Util::ts( $v ), true, true ) : '';
		$rows = array();
		wp_raise_memory_limit( 'admin' );
		switch ( $what ) {
			case 'codes':
				$names  = self::campaign_names();
				$rows[] = array( 'کد', 'کمپین', 'نام', 'نام خانوادگی', 'موبایل', 'ایمیل', 'وضعیت', 'کلیک', 'صدور', 'انقضا' );
				foreach ( $wpdb->get_results( 'SELECT i.* FROM ' . DB::t( 'issues' ) . ' i WHERE ' . self::codes_where( $g( 'campaign' ), $g( 'status' ), $g( 's' ) ) . ' ORDER BY i.id DESC LIMIT 50000', ARRAY_A ) as $r ) { // phpcs:ignore
					$rows[] = array( $r['code'], $names[ (int) $r['campaign_id'] ] ?? '', $r['first_name'], $r['last_name'], $r['mobile'], $r['email'], self::CODE_STATUS[ $r['status'] ] ?? '', (int) $r['clicks'], $date( $r['created_at'] ), $date( $r['expires_at'] ) );
				}
				break;
			case 'people':
				$rows[] = array( 'نام', 'موبایل', 'ایمیل', 'کد', 'وضعیت پیام', 'وضعیت', 'کلیک', 'تعداد خرید', 'شماره سفارش', 'آخرین خرید', 'اعتبار', 'اعتبار مصرف‌شده', 'ماندهٔ اعتبار', 'تخفیف', 'پرداخت خودش' );
				foreach ( Reports::people( absint( $g( 'campaign' ) ), $g( 'who' ), 50000 ) as $r ) {
					$rows[] = array( trim( $r['first_name'] . ' ' . $r['last_name'] ), $r['mobile'], $r['email'], $r['code'], $r['m_delivery'] ? Messages::DELIVERY[ $r['m_delivery'] ] : ( Messages::STATUSES[ $r['m_status'] ] ?? '' ), self::person_status( $r ), (int) $r['clicks'], (int) $r['uses'], (string) $r['orders'], $date( $r['last_use'] ), (float) $r['credit'], (float) $r['credit_used'], max( 0.0, (float) $r['credit'] - (float) $r['credit_used'] ), (float) $r['discount'], (float) $r['revenue'] );
				}
				break;
			case 'members':
				$rows[] = array( 'نام', 'نام خانوادگی', 'موبایل', 'ایمیل', 'کد ملی (چهار رقم آخر)', 'اعتبار جدا', 'حساب کاربری', 'شهر', 'آدرس', 'کد پستی', 'تعداد سفارش', 'مجموع خرید', 'کدها', 'کدهای استفاده‌شده' );
				foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT lm.* FROM ' . DB::t( 'list_members' ) . ' lm WHERE lm.list_id = %d ORDER BY lm.id LIMIT 20000', absint( $g( 'list' ) ) ), ARRAY_A ) as $r ) { // phpcs:ignore
					$uid    = (int) $r['user_id'];
					$codes  = '' !== $r['mobile'] ? $wpdb->get_results( $wpdb->prepare( 'SELECT code, status FROM ' . DB::t( 'issues' ) . " WHERE mobile = %s AND code <> '' ORDER BY id DESC LIMIT 20", $r['mobile'] ), ARRAY_A ) : array(); // phpcs:ignore
					$known  = Customers::find( $uid, $r['mobile'], $r['email'] );
					$rows[] = array( $r['name'], $r['last_name'], $r['mobile'], $r['email'], $r['hint'], (float) $r['amount'], Accounts::STATES[ $uid && ! (int) $r['account'] ? 3 : (int) $r['account'] ] ?? '', $uid ? (string) get_user_meta( $uid, 'billing_city', true ) : '', $uid ? (string) get_user_meta( $uid, 'billing_address_1', true ) : '', $uid ? (string) get_user_meta( $uid, 'billing_postcode', true ) : '', (int) ( $known['orders'] ?? 0 ), (float) ( $known['spent'] ?? 0 ), implode( ' ', array_column( $codes, 'code' ) ), implode( ' ', array_column( array_filter( $codes, static fn( $x ) => 'used' === $x['status'] ), 'code' ) ) );
				}
				break;
			case 'wallet':
				if ( ! current_user_can( Plugin::CAP_SETTINGS ) ) {
					return;
				}
				$rows[] = array( 'نام', 'موبایل', 'حساب کاربری', 'موجودی', 'جمع شارژ', 'خرج‌شده', 'آخرین تغییر' );
				foreach ( Wallet::people( '', 50000 ) as $r ) {
					$rows[] = array( $r['name'], $r['mobile'], $r['user_id'] ? 'دارد' : 'ندارد', (float) $r['balance'], (float) $r['charged'], (float) $r['spent'], $date( $r['last'] ) );
				}
				break;
			case 'gifts':
				if ( ! current_user_can( Plugin::CAP_SETTINGS ) ) {
					return;
				}
				$rows[] = array( 'کد', 'مبلغ', 'گیرنده', 'موبایل', 'از طرف', 'مناسبت', 'پیام', 'منبع', 'وضعیت', 'مهلت', 'تاریخ استفاده', 'لینک کارت' );
				foreach ( Admin_Gifts::rows( '', '', '', 50000 ) as $r ) {
					$rows[] = array( $r['code'], (float) $r['amount'], $r['name'], $r['mobile'], $r['from_name'], $r['occasion'], $r['message'], 'buy' === $r['source'] ? 'خرید مشتری' : 'فروشگاه', Gifts::STATUS[ $r['status'] ] ?? '', $date( $r['expires_at'] ), $date( $r['used_at'] ), 'active' === $r['status'] ? Gifts::url( $r ) : '' );
				}
				break;
			case 'wallet_rows':
				if ( ! current_user_can( Plugin::CAP_SETTINGS ) ) {
					return;
				}
				$who    = preg_match( '/^(u[1-9]\d*|m09\d{9})$/', $g( 'who' ) ) ? $g( 'who' ) : '';
				$rows[] = array( 'زمان', 'نام', 'موبایل', 'شرح', 'مبلغ', 'وضعیت', 'شماره سفارش', 'توضیح' );
				$list   = '' !== $who ? Wallet::history( $who, 50000 ) : (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'wallet' ) . ' WHERE batch_id = %d ORDER BY id LIMIT 50000', absint( $g( 'batch' ) ) ), ARRAY_A ); // phpcs:ignore
				foreach ( $list as $r ) {
					$c      = Wallet::card( Wallet::holder( (int) $r['user_id'], $r['mobile'] ) );
					$rows[] = array( $date( $r['updated_at'] ), $c['name'], $r['mobile'] ?: $c['phone'], Wallet::TYPES[ $r['type'] ] ?? '', (float) $r['amount'], Wallet::STATUS[ $r['status'] ] ?? '', $r['order_id'] ? (string) $r['order_id'] : '', $r['note'] );
				}
				break;
			case 'points':
			case 'spins':
				if ( ! current_user_can( Plugin::CAP_SETTINGS ) ) {
					return;
				}
				$rows = Admin_Points::rows( $what );
				break;
			case 'rewards':
				if ( ! current_user_can( Plugin::CAP_SETTINGS ) ) {
					return;
				}
				$rows[] = array( 'سفارش', 'موبایل', 'بابت', 'مبلغ خرید', 'پاداش', 'واریزشده', 'وضعیت', 'زمان واریز' );
				foreach ( $wpdb->get_results( 'SELECT * FROM ' . DB::t( 'rewards' ) . ' ORDER BY id DESC LIMIT 50000', ARRAY_A ) as $r ) { // phpcs:ignore
					$rows[] = array( (int) $r['order_id'], $r['mobile'], $r['why'], (float) $r['base'], (float) $r['amount'], (float) $r['given'], Rewards::STATUS[ $r['status'] ] ?? '', $date( $r['due_at'] ) );
				}
				break;
			case 'messages':
				$names  = self::campaign_names();
				$rows[] = array( 'گیرنده', 'کانال', 'کمپین', 'وضعیت', 'تحویل', 'خطا', 'زمان' );
				$where  = isset( Messages::STATUSES[ $g( 'status' ) ] ) ? $wpdb->prepare( 'status = %s', $g( 'status' ) ) : '1=1';
				foreach ( $wpdb->get_results( 'SELECT * FROM ' . DB::t( 'messages' ) . " WHERE $where ORDER BY id DESC LIMIT 50000", ARRAY_A ) as $r ) { // phpcs:ignore
					$rows[] = array( $r['recipient'], 'sms' === $r['channel'] ? 'پیامک' : 'ایمیل', $names[ (int) $r['campaign_id'] ] ?? '', Messages::STATUSES[ $r['status'] ] ?? '', Messages::DELIVERY[ $r['delivery'] ] ?? '', $r['error'], $date( $r['sent_at'] ?: $r['due_at'] ) );
				}
				break;
			case 'popups':
				$rows[] = array( 'پاپ‌آپ', 'طرح', 'نمایش', 'دریافت کد', 'خرید', 'فروش' );
				foreach ( $wpdb->get_results( 'SELECT * FROM ' . DB::t( 'popups' ) . ' ORDER BY id DESC', ARRAY_A ) as $p ) { // phpcs:ignore
					$sales = Popups::sales( (int) $p['id'] );
					foreach ( array( 'a', 'b' ) as $v ) {
						$rows[] = array( $p['name'], strtoupper( $v ), (int) $p[ "views_$v" ], (int) $p[ "claims_$v" ], $sales[ $v ][0], $sales[ $v ][1] );
					}
				}
				break;
			case 'campaigns':
				$rows[] = array( 'کمپین', 'نوع', 'وضعیت', 'کد', 'ارسال', 'رسیده', 'ناموفق', 'کلیک', 'خرید', 'تخفیف', 'فروش' );
				foreach ( Reports::campaigns( self::since( $g( 'period' ) ) ) as $r ) {
					$rows[] = array( $r['name'], Campaigns::kinds()[ $r['kind'] ]['label'] ?? '', Campaigns::STATUSES[ $r['status'] ] ?? '', (int) $r['codes'], (int) $r['sent'], (int) $r['delivered'], (int) $r['failed'], (int) $r['clicks'], (int) $r['used'], (float) $r['discount'], (float) $r['revenue'] );
				}
				break;
			case 'customers':
				$rows[] = array( 'نام', 'نام خانوادگی', 'موبایل', 'ایمیل', 'استان', 'شهر', 'تعداد سفارش', 'مجموع خرید', 'آخرین خرید', 'عضویت' );
				$cursor = 0;
				$states = Segments::fields()['state']['options'];
				do {
					[ $people, $cursor ] = Segments::page( array( 'mode' => 'conditions', 'lists' => array(), 'groups' => Segments::sanitize( json_decode( (string) ( $in['groups'] ?? '' ), true ) ) ), $cursor, 1000 );
					foreach ( $people as $r ) {
						$rows[] = array( $r['first_name'], $r['last_name'], $r['mobile'], $r['email'], $states[ $r['state'] ] ?? $r['state'], $r['city'], (int) $r['orders'], (float) $r['spent'], $date( $r['last_order'] ), $date( $r['registered_at'] ) );
					}
				} while ( $cursor && count( $rows ) < 50000 );
				break;
			case 'log':
				$rows[] = array( 'زمان', 'چه کسی', 'کار', 'توضیح' );
				foreach ( $wpdb->get_results( 'SELECT * FROM ' . DB::t( 'log' ) . ' ORDER BY id DESC LIMIT 50000', ARRAY_A ) as $r ) { // phpcs:ignore
					$rows[] = array( $date( $r['created_at'] ), self::actor( (int) $r['actor'] ), self::log_label( $r ), $r['note'] );
				}
				break;
			default:
				return;
		}
		Export::send( $what, $rows, $format );
	}

	/* ---------- settings ---------- */

	private static function secret( string $key, string $label, string $hint = '', string $if = '' ): string {
		$has = '' !== (string) Util::get( $key );
		return Ui::field( $label, Ui::text( "s[$key]", '', array( 'type' => 'password', 'dir' => 'ltr', 'autocomplete' => 'new-password', 'placeholder' => $has ? '•••••••• (ذخیره شده)' : '' ) ) . ( $has ? '<label class="sd-mini"><input type="checkbox" name="s[' . esc_attr( $key ) . '_clear]" value="1"> پاک شود</label>' : '' ), $hint, $if );
	}

	public static function settings(): void {
		if ( ! current_user_can( Plugin::CAP_SETTINGS ) ) {
			return;
		}
		$s     = Util::settings();
		$hours = array();
		foreach ( range( 0, 24 ) as $h ) {
			$hours[ $h ] = Util::fa( sprintf( '%02d:00', $h ) );
		}
		echo '<form class="sd-editor" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( 'settings' ) . '<div class="sd-main">';

		$ext = Wallets::active();
		echo '<section class="sd-card"><h3>بخش‌های افزونه</h3><p class="sd-hint">هر بخش خاموش از منو هم پنهان می‌شود. <a href="' . esc_url( Admin::url( array( 'tab' => 'setup' ) ) ) . '">راه‌اندازی مرحله‌به‌مرحله</a></p><div class="sd-toggles">' . Ui::toggle( 's[wallet_on]', $s['wallet_on'], 'کیف پول', 'خاموش کردن، موجودی‌ها را پاک نمی‌کند.' ) . Ui::toggle( 's[gifts_on]', $s['gifts_on'], 'کارت هدیه', 'فروش و چاپ کارت هدیه؛ به کیف پول نیاز دارد.' ) . Ui::toggle( 's[orgs_on]', $s['orgs_on'], 'پنل سازمانی', 'سازمان‌ها، صورت‌حساب ماهانه و خرید از حقوق' ) . Ui::toggle( 's[popups_on]', $s['popups_on'], 'پاپ‌آپ‌ها', 'با خاموش شدن، هیچ پاپ‌آپی در سایت باز نمی‌شود.' ) . Ui::toggle( 's[my_codes]', $s['my_codes'], 'صفحهٔ «کدهای تخفیف من» در حساب کاربری' ) . Ui::toggle( 's[progress_bar]', $s['progress_bar'], 'نوار «تا تخفیف فقط … مانده» در سبد و پرداخت', 'در صفحه‌های بلوکی از کد کوتاه [smartdeal_progress] استفاده کنید.' ) . Ui::toggle( 's[cart_capture]', $s['cart_capture'], 'ثبت سبد رهاشدهٔ مهمان‌ها', 'وقتی کمپین سبد رهاشده فعال است، موبایل یا ایمیلی که مهمان در صفحهٔ پرداخت می‌نویسد نگه داشته می‌شود. این را در صفحهٔ حریم خصوصی سایت بنویسید.' ) . '</div><div class="sd-sub"' . Ui::when( 's[orgs_on]=1' ) . '>' . Ui::field( 'قیمت پیش‌فاکتور سازمانی چند روز بماند', Ui::num( 's[quote_days]', $s['quote_days'], 'روز' ), 'اگر عوضش کردید، متن پایین قالب «پیش‌فاکتور» در افزونهٔ فاکتور را هم درست کنید.' ) . Ui::field( 'ثبت سازمان از سایت', Ui::select( 's[org_join]', Org_Signup::MODES, $s['org_join'] ), 'نشانی صفحهٔ ثبت سازمان در تب «سازمان‌ها» است.' ) . '</div><div class="sd-sub"' . Ui::when( 's[wallet_on]=1' ) . '>' . Ui::field( 'پول کجا نگه‌داری شود', Ui::select( 's[wallet_engine]', array( 'auto' => 'خودکار', 'own' => 'کیف پول SmartDeal', 'external' => 'کیف پول دیگر سایت' . ( $ext ? ' (' . $ext['name'] . ')' : ' (پیدا نشد)' ) ), $s['wallet_engine'] ), 'خودکار: اگر سایت از قبل کیف پول قابل اتصال داشته باشد، از همان استفاده می‌شود.' ) . Ui::field( 'متن پیامک شارژ و کسر', Ui::area( 's[wallet_sms]', $s['wallet_sms'], 2 ), 'متغیرها: {name} نام، {amount} مبلغ، {action} «شارژ شد» یا «کم شد»، {balance} موجودی، {shop_name} نام فروشگاه' ) . Ui::field( 'یا نام الگوی پنل پیامک', Ui::text( 's[wallet_template]', $s['wallet_template'], array( 'dir' => 'ltr' ) ), 'اگر پر شود، به‌جای متن بالا فرستاده می‌شود. token مبلغ، token2 موجودی، token3 «شارژ شد/کم شد»، token20 نام.' ) . '</div></section>';

		echo '<section class="sd-card"><h3>پیامک</h3>';
		if ( Sms::shared() ) {
			echo '<div class="sd-note is-ok">افزونهٔ «پیامک ورود، رهگیری پست» وصل است. در حالت خودکار از کلید، خط و سرویس پشتیبان همان افزونه استفاده می‌شود و لازم نیست چیزی وارد کنید.</div>';
		}
		echo '<div class="sd-row">' . Ui::field( 'سرویس پیامک', Ui::select( 's[sms_provider]', array( 'auto' => 'خودکار (افزونهٔ پیامک MaliDev یا کاوه‌نگار)', 'kavenegar' => 'کاوه‌نگار با کلید جدا', 'smsir' => 'sms.ir', 'melipayamak' => 'ملی‌پیامک', 'off' => 'خاموش' ), $s['sms_provider'] ) ) . Ui::field( 'نام کاربری', Ui::text( 's[sms_user]', $s['sms_user'], array( 'dir' => 'ltr' ) ), '', 's[sms_provider]=melipayamak' ) . self::secret( 'sms_key', 'کلید API یا رمز وب‌سرویس', '', 's[sms_provider]=auto|kavenegar|smsir|melipayamak' ) . Ui::field( 'شمارهٔ خط', Ui::text( 's[sms_line]', $s['sms_line'], array( 'dir' => 'ltr' ) ), 'فقط برای متن آزاد لازم است.', 's[sms_provider]=auto|kavenegar|smsir|melipayamak' ) . '</div></section>';

		echo '<section class="sd-card"><h3>ایمیل</h3><div class="sd-row">' . Ui::field( 'نام فرستنده', Ui::text( 's[from_name]', $s['from_name'], array( 'placeholder' => get_bloginfo( 'name' ) ) ) ) . Ui::field( 'ایمیل فرستنده', Ui::text( 's[from_email]', $s['from_email'], array( 'type' => 'email', 'dir' => 'ltr' ) ) ) . Ui::field( 'رنگ قالب', Ui::text( 's[email_accent]', $s['email_accent'], array( 'type' => 'color' ) ) ) . '</div>' . Ui::field( 'متن پایین ایمیل', Ui::area( 's[email_footer]', $s['email_footer'], 2 ), 'مثلاً نشانی و تلفن فروشگاه' ) . Ui::toggle( 's[smtp_on]', $s['smtp_on'], 'ارسال با SMTP' ) . '<div class="sd-sub"' . Ui::when( 's[smtp_on]=1' ) . '><div class="sd-row">' . Ui::field( 'سرور', Ui::text( 's[smtp_host]', $s['smtp_host'], array( 'dir' => 'ltr', 'placeholder' => 'mail.example.com' ) ) ) . Ui::field( 'پورت', Ui::num( 's[smtp_port]', $s['smtp_port'] ) ) . Ui::field( 'امنیت', Ui::select( 's[smtp_secure]', array( 'tls' => 'TLS (۵۸۷)', 'ssl' => 'SSL (۴۶۵)', 'none' => 'بدون رمزنگاری' ), $s['smtp_secure'] ) ) . Ui::field( 'نام کاربری', Ui::text( 's[smtp_user]', $s['smtp_user'], array( 'dir' => 'ltr', 'autocomplete' => 'off' ) ) ) . self::secret( 'smtp_pass', 'رمز' ) . '</div>' . Ui::toggle( 's[smtp_site]', $s['smtp_site'], 'همهٔ ایمیل‌های سایت با همین SMTP ارسال شوند', 'اگر افزونهٔ SMTP دیگری دارید، خاموش بگذارید.' ) . '</div></section>';

		echo '<section class="sd-card"><h3>رضایت‌نامهٔ کسر از حقوق</h3>' . Ui::field( 'نام الگوی پیامک کد تأیید (اختیاری)', Ui::text( 's[sign_template]', $s['sign_template'], array( 'dir' => 'ltr' ) ), 'token کد، token2 مبلغ، token20 نام سازمان. خالی = متن ساده با خط شما. الگو سریع‌تر می‌رسد.' ) . '</section>';

		echo '<section class="sd-card"><h3>صف ارسال</h3><div class="sd-row">' . Ui::field( 'ارسال پیامک از ساعت', Ui::select( 's[window_from]', array_slice( $hours, 0, 24, true ), $s['window_from'] ), 'پیام‌های خارج از ساعت مجاز تا صبح می‌مانند.' ) . Ui::field( 'تا ساعت', Ui::select( 's[window_to]', $hours, $s['window_to'] ) ) . Ui::field( 'تعداد در هر دقیقه', Ui::num( 's[batch]', $s['batch'], 'پیام' ) ) . Ui::field( 'سقف پیامک در روز', Ui::num( 's[daily_cap]', $s['daily_cap'], 'پیامک' ), 'خالی = بدون سقف' ) . Ui::field( 'تلاش دوباره هنگام قطعی', Ui::num( 's[attempts]', $s['attempts'], 'بار' ) ) . '</div></section>';

		echo '<section class="sd-card"><h3>تاریخ تولد و رضایت مشتری</h3><div class="sd-toggles">' . Ui::toggle( 's[birth_account]', $s['birth_account'], 'تاریخ تولد در «حساب کاربری من»' ) . Ui::toggle( 's[birth_register]', $s['birth_register'], 'تاریخ تولد در فرم عضویت ووکامرس' ) . Ui::toggle( 's[birth_checkout]', $s['birth_checkout'], 'تاریخ تولد در صفحهٔ پرداخت' ) . Ui::toggle( 's[consent_show]', $s['consent_show'], 'نمایش تیک رضایت دریافت پیام تبلیغاتی' ) . Ui::toggle( 's[consent_need]', $s['consent_need'], 'فقط به کسانی پیام برود که رضایت داده‌اند', 'مشتریان قدیمی که تیک نزده‌اند دیگر پیام نمی‌گیرند.' ) . '</div>' . Ui::field( 'متن رضایت', Ui::text( 's[consent_label]', $s['consent_label'] ) ) . '<details class="sd-fold"><summary>کلیدهای متا برای هماهنگی با افزونه‌های دیگر</summary><div class="sd-row">' . Ui::field( 'کلید متای تاریخ تولد', Ui::text( 's[birth_meta]', $s['birth_meta'], array( 'dir' => 'ltr' ) ), 'اگر افزونهٔ دیگری تاریخ تولد را ذخیره می‌کند، کلیدش را اینجا بگذارید.' ) . Ui::field( 'کلید متای کد ملی', Ui::text( 's[nid_meta]', $s['nid_meta'], array( 'dir' => 'ltr', 'placeholder' => Util::nid_meta() ) ), 'خالی = همان کلید افزونهٔ پیامک' ) . '</div></details></section>';

		echo '<section class="sd-card"><h3>تعریف مشتریان</h3><div class="sd-row">' . Ui::field( 'مشتری جدید تا', Ui::num( 's[new_days]', $s['new_days'], 'روز' ) ) . Ui::field( 'وفادار از', Ui::num( 's[loyal_orders]', $s['loyal_orders'], 'سفارش' ) ) . Ui::field( 'غیرفعال پس از', Ui::num( 's[inactive_days]', $s['inactive_days'], 'روز بدون خرید' ) ) . '</div></section>';

		echo '<section class="sd-card"><h3>فروشگاه و داده‌ها</h3><div class="sd-toggles">' . Ui::toggle( 's[delete_data]', $s['delete_data'], 'با حذف افزونه، همهٔ داده‌هایش هم پاک شود' ) . '</div><div class="sd-row">' . Ui::field( 'پاک‌سازی کدهای منقضی پس از', Ui::num( 's[cleanup_days]', $s['cleanup_days'], 'روز' ), 'کد استفاده‌نشده از کوپن‌های ووکامرس حذف می‌شود؛ گزارش می‌ماند.' ) . Ui::field( 'تقویم', Ui::select( 's[calendar]', array( 'jalali' => 'شمسی', 'gregorian' => 'میلادی' ), $s['calendar'] ) ) . '</div></section></div>';

		echo '<aside class="sd-side"><div class="sd-card"><button class="sd-btn is-main is-block">ذخیرهٔ تنظیمات</button></div></aside></form>' . Ui::action( 'settings_resync', array(), 'بازخوانی مشتریان و سفارش‌ها', 'sd-btn' );
	}
}
