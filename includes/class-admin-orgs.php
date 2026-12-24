<?php
/**
 * «سازمان‌ها» for the shop: create organizations, give access, set limits, credit, requests and statements.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput -- Ui helpers and Util::num/price output is escaped or numeric.
final class Admin_Orgs {
	private static function form( string $do, int $org = 0 ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( $do ) . ( $org ? '<input type="hidden" name="org" value="' . $org . '">' : '' );
	}

	public static function render(): void {
		if ( ! Orgs::on() ) {
			echo '<section class="sd-card"><h3>پنل سازمانی خاموش است</h3><p class="sd-lead">برای فروش به شرکت‌ها و اداره‌ها: مدیر هر سازمان پنل جدای خودش را دارد، اعتبار می‌خرد، بین کارکنانش تقسیم می‌کند و گزارش و صورت‌حساب ماهانه می‌گیرد. با روشن شدن آن، کیف پول هم روشن می‌شود.</p>' . self::form( 'settings_orgs' ) . '<input type="hidden" name="on" value="1"><button class="sd-btn is-main">روشن کردن پنل سازمانی</button></form></section>';
			return;
		}
		if ( ! Wallet::own() ) {
			echo '<div class="sd-note">' . ( Wallet::on() ? 'پول کیف پول‌ها در «' . esc_html( Wallets::active()['name'] ?? '' ) . '» است. تقسیم اعتبار سازمانی به کیف پول خود SmartDeal نیاز دارد؛ در تنظیمات «کیف پول SmartDeal» را انتخاب کنید.' : 'کیف پول خاموش است؛ تا روشن نشود، مدیر سازمان نمی‌تواند اعتبار تقسیم کند.' ) . '</div>';
		}
		$org = Orgs::get( absint( Admin::q( 'org' ) ) );
		if ( $org ) {
			self::one( $org );
			return;
		}
		$rows = Orgs::all();
		$ask  = self::make( $rows ) . self::joins( $rows ) . self::requests();
		echo '<div class="sd-head"><h2>سازمان‌ها</h2>' . self::form( 'org_new' ) . '<div class="sd-filter"><input type="text" name="name" required maxlength="150" placeholder="نام شرکت یا سازمان" aria-label="نام شرکت یا سازمان"><button class="sd-btn is-main">سازمان جدید</button></div></form></div>' . $ask;
		self::join_link();
		if ( ! $rows ) {
			echo '<div class="sd-empty"><p>هنوز سازمانی نساخته‌اید.</p><p>نام اولین شرکت را بنویسید؛ بعد مدیرش را معرفی و دسترسی‌هایش را مشخص می‌کنید.</p></div>';
			return;
		}
		echo '<div class="sd-tablewrap"><table class="sd-table"><thead><tr><th>سازمان</th><th>مدیر</th><th>کارکنان</th><th>اعتبار تقسیم‌نشده</th><th>نزد کارکنان</th><th>مصرف این ماه</th><th>صورت‌حساب باز</th><th>وضعیت</th></tr></thead><tbody>';
		$from = Orgs::bounds( Orgs::period() )[0];
		foreach ( $rows as $o ) {
			$m = array_map( static fn( $u ) => $u->display_name, Orgs::managers( $o['id'] ) );
			echo '<tr><td><a class="sd-strong" href="' . esc_url( Admin::url( array( 'tab' => 'orgs', 'org' => $o['id'] ) ) ) . '">' . esc_html( $o['name'] ) . '</a></td><td>' . esc_html( implode( '، ', $m ) ?: '—' ) . '</td><td>' . Util::num( Orgs::count( $o ) ) . '</td><td>' . esc_html( Util::price( Org_Credit::balance( $o['id'] ) ) ) . '</td><td>' . esc_html( Util::price( array_sum( array_column( Org_Credit::people( $o ), 'left' ) ) ) ) . '</td><td>' . esc_html( Util::price( array_sum( array_column( Org_Credit::uses( $o, $from ), 'amount' ) ) ) ) . '</td><td>' . esc_html( Util::price( Org_Bills::unpaid( $o['id'] ) ) ) . '</td><td>' . Ui::badge( 'active' === $o['status'] ? 'active' : 'paused', 'active' === $o['status'] ? 'فعال' : 'متوقف' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/** Turn one customer into a manager; reached from «کاربران». */
	private static function make( array $orgs ): string {
		$uid  = absint( Admin::q( 'make' ) );
		$user = $uid ? get_userdata( $uid ) : false;
		if ( ! $user || Org_Signup::is_staff( $uid ) || Orgs::of_manager( $uid ) || ! current_user_can( 'promote_users' ) ) {
			return '';
		}
		$options = array( 0 => 'سازمان تازه' ) + array_combine( array_column( $orgs, 'id' ), array_column( $orgs, 'name' ) );
		return '<section class="sd-card"><h3>' . esc_html( $user->display_name ) . ' مدیر کدام سازمان شود؟</h3>' . self::form( 'org_make' ) . '<input type="hidden" name="user" value="' . $uid . '"><div class="sd-row">' . Ui::field( 'سازمان', Ui::select( 'org', $options, 0 ) ) . Ui::field( 'نام سازمان تازه', Ui::text( 'name', Org_Signup::of( $uid )['name'] ?? '', array( 'maxlength' => 150 ) ), '', 'org=0' ) . Ui::field( 'سطح', Ui::select( 'level', Orgs::LEVELS, 'full' ) ) . '</div><button class="sd-btn is-main">باز کردن پنل</button></form></section><br>';
	}

	/** Organizations that registered on the site and wait for an answer. */
	private static function joins( array $orgs ): string {
		$html = '';
		foreach ( Org_Signup::waiting() as $uid => $a ) {
			$same    = Orgs::by_name( $a['name'] );
			$proven  = Customers::verified_mobile( $uid ) === $a['mobile'];
			$options = array( 0 => 'سازمان تازه ساخته شود' ) + array_combine( array_map( static fn( $o ) => $o['id'], $orgs ), array_map( static fn( $o ) => 'مدیر «' . $o['name'] . '» شود', $orgs ) );
			$facts   = array_filter( array( $a['person'], Util::fa( $a['mobile'] ) . ( $proven ? '' : ' (تأیید نشده)' ), get_userdata( $uid )->user_email, $a['people'] ? Util::num( $a['people'] ) . ' نفر' : '', $a['info']['national_id'] ? 'شناسهٔ ملی ' . Util::fa( $a['info']['national_id'] ) : '', Util::date( Util::ts( $a['at'] ), true ) ) );
			$html   .= '<li><span><b>' . esc_html( $a['name'] ) . '</b><small>' . esc_html( implode( ' · ', $facts ) ) . '</small>' . ( '' !== $a['note'] ? '<small>' . esc_html( $a['note'] ) . '</small>' : '' ) . ( $same ? '<small>سازمانی با همین نام دارید. اگر همان است، از فهرست انتخابش کنید.</small>' : '' ) . '</span><span>' . self::form( 'org_join' ) . '<input type="hidden" name="user" value="' . $uid . '"><div class="sd-filter">' . ( $orgs ? str_replace( '<select ', '<select aria-label="سازمان" ', Ui::select( 'org', $options, 0 ) ) : '' ) . '<button class="sd-btn is-small is-main" name="yes" value="1">تأیید</button></div></form>' . self::form( 'org_join' ) . '<input type="hidden" name="user" value="' . $uid . '"><div class="sd-filter"><input type="text" name="reason" maxlength="200" placeholder="دلیل رد (متقاضی می‌بیند)" aria-label="دلیل رد"><button class="sd-btn is-small is-danger">رد</button></div></form></span></li>';
		}
		return '' !== $html ? '<section class="sd-card"><h3>درخواست پنل سازمانی</h3><p class="sd-hint">با تأیید، نقش این حساب «مدیر سازمان» می‌شود و پنلش باز می‌شود.</p><ul class="sd-list">' . $html . '</ul></section><br>' : '';
	}

	private static function join_link(): void {
		$set = ' <a href="' . esc_url( Admin::url( array( 'tab' => 'settings' ) ) ) . '">تغییر در تنظیمات</a>';
		echo '<section class="sd-card"><h3>ثبت سازمان از سایت</h3>';
		if ( Org_Signup::open() ) {
			echo Ui::field( Org_Signup::MODES[ Org_Signup::mode() ], Ui::text( '', Org_Signup::url(), array( 'readonly' => 'readonly', 'dir' => 'ltr', 'onclick' => 'this.select()' ) ), 'این نشانی را در منو یا صفحهٔ «خرید سازمانی» بگذارید. دکمهٔ آماده: [smartdeal_org_join]' ) . '<p class="sd-hint">' . $set . '</p>'; // phpcs:ignore
		} else {
			echo '<p class="sd-hint">بسته است؛ فقط خودتان سازمان می‌سازید.' . $set . '</p>'; // phpcs:ignore
		}
		echo '</section><br>';
	}

	/** On-account requests waiting for an answer. */
	private static function requests( int $org = 0 ): string {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT c.*, o.name FROM ' . DB::t( 'org_credit' ) . ' c JOIN ' . DB::t( 'orgs' ) . " o ON o.id = c.org_id WHERE c.status = 'pending'" . ( $org ? $wpdb->prepare( ' AND c.org_id = %d', $org ) : '' ) . ' ORDER BY c.id', ARRAY_A ); // phpcs:ignore
		if ( ! $rows ) {
			return '';
		}
		$html = '<section class="sd-card"><h3>درخواست اعتبار به حساب</h3><ul class="sd-list">';
		foreach ( $rows as $r ) {
			$html .= '<li><span><b>' . esc_html( $r['name'] . ' · ' . Util::price( $r['amount'] ) ) . '</b><small>' . esc_html( Util::date( Util::ts( $r['created_at'] ), true ) . ( '' !== $r['note'] ? ' · ' . $r['note'] : '' ) . ' · بدهی فعلی به حساب ' . Util::price( Org_Credit::owed( (int) $r['org_id'] ) ) ) . '</small></span><span>' . Ui::action( 'org_answer', array( 'id' => $r['id'], 'yes' => 1 ), 'تأیید', 'sd-btn is-small is-main' ) . ' ' . Ui::action( 'org_answer', array( 'id' => $r['id'] ), 'رد', 'sd-btn is-small is-danger' ) . '</span></li>';
		}
		return $html . '</ul></section>';
	}

	private static function one( array $org ): void {
		$c    = $org['config'];
		$id   = $org['id'];
		$ppl  = Org_Credit::people( $org );
		$self = static fn( string $f, string $label, string $hint = '', string $if = '' ): string => Ui::toggle( "c[$f]", $c[ $f ], $label, $hint, $if );
		echo '<div class="sd-head"><h2>' . esc_html( $org['name'] ) . '</h2><div class="sd-exports"><a class="sd-btn is-small is-main" target="_blank" href="' . esc_url( Org_Panel::url( $org ) ) . '">دیدن پنل</a><a class="sd-btn is-small" href="' . esc_url( Admin::url( array( 'tab' => 'customers', 'list' => $org['list_id'] ) ) ) . '">گروه کارکنان</a>' . Ui::action( 'org_status', array( 'org' => $id, 'to' => 'active' === $org['status'] ? 'paused' : 'active' ), 'active' === $org['status'] ? 'توقف پنل' : 'فعال کردن پنل', 'sd-btn is-small', 'active' === $org['status'] ? 'مدیر سازمان دیگر وارد پنل نمی‌شود و خرید از حقوق بسته می‌شود. موجودی کارکنان دست نمی‌خورد. ادامه؟' : '' ) . '<a class="sd-btn is-small" href="' . esc_url( Admin::url( array( 'tab' => 'orgs' ) ) ) . '">همهٔ سازمان‌ها</a></div></div>' . self::requests( $id );
		echo '<div class="sd-stats"><div><span>اعتبار تقسیم‌نشده</span><strong>' . esc_html( Util::price( Org_Credit::balance( $id ) ) ) . '</strong></div><div><span>نزد کارکنان</span><strong>' . esc_html( Util::price( array_sum( array_column( $ppl, 'left' ) ) ) ) . '</strong></div><div><span>مصرف از ابتدا</span><strong>' . esc_html( Util::price( array_sum( array_column( $ppl, 'used' ) ) ) ) . '</strong></div><div><span>بدهی اعتبار به حساب</span><strong>' . esc_html( Util::price( Org_Credit::owed( $id ) ) ) . '</strong></div><div><span>بدهی کسر از حقوق</span><strong>' . esc_html( Util::price( Org_Salary::debt( $id ) ) ) . '</strong></div></div>';

		echo '<div class="sd-dash is-even"><section class="sd-card"><h3>مدیران سازمان</h3><ul class="sd-list">';
		$managers = Orgs::managers( $id );
		foreach ( $managers as $u ) {
			echo '<li><span><a class="sd-strong" href="' . esc_url( (string) get_edit_user_link( $u->ID ) ) . '">' . esc_html( $u->display_name ) . '</a><small>' . esc_html( ( Customers::verified_mobile( $u->ID ) ?: $u->user_login ) . ' · ' . ( Orgs::LEVELS[ get_user_meta( $u->ID, Orgs::LEVEL, true ) ?: 'full' ] ?? '' ) ) . '</small></span>' . Ui::action( 'org_unlink', array( 'org' => $id, 'user' => $u->ID ), 'قطع دسترسی', 'sd-btn is-small is-danger', 'این شخص دیگر وارد پنل نمی‌شود. حساب کاربری‌اش می‌ماند.' ) . '</li>';
		}
		echo '</ul>' . ( $managers ? '' : '<p class="sd-hint">هنوز مدیری ندارد.</p>' ) . self::form( 'org_manager', $id ) . '<div class="sd-row">' . Ui::field( 'شماره موبایل مدیر', Ui::text( 'mobile', '', array( 'dir' => 'ltr', 'inputmode' => 'tel', 'required' => 'required' ) ), 'اگر حساب ندارد ساخته می‌شود؛ با کد پیامکی یا «فراموشی رمز» وارد می‌شود.' ) . Ui::field( 'نام و نام خانوادگی', Ui::text( 'name', '' ) ) . Ui::field( 'ایمیل', Ui::text( 'email', '', array( 'type' => 'email', 'dir' => 'ltr' ) ) ) . Ui::field( 'سطح', Ui::select( 'level', Orgs::LEVELS, 'full' ) ) . '</div><button class="sd-btn is-main">افزودن مدیر</button></form></section>';

		echo '<section class="sd-card"><h3>لینک‌ها</h3>' . Ui::field( 'نشانی اختصاصی پنل (با ورود)', Ui::text( '', Org_Panel::url( $org ), array( 'readonly' => 'readonly', 'dir' => 'ltr', 'onclick' => 'this.select()' ) ), 'برای مدیر سازمان بفرستید.' );
		if ( '' !== $org['share'] ) {
			echo Ui::field( 'لینک گزارش (بدون ورود، فقط دیدن)', Ui::text( '', Org_Panel::share_url( $org ), array( 'readonly' => 'readonly', 'dir' => 'ltr', 'onclick' => 'this.select()' ) ), 'هرکس این لینک را داشته باشد نام کارکنان و مصرفشان را می‌بیند. ' . ( $org['share_until'] ? 'تا ' . Util::date( Util::ts( $org['share_until'] ) ) . ' کار می‌کند.' : 'تاریخ پایان ندارد.' ) ) . Ui::action( 'org_share', array( 'org' => $id ), 'خاموش کردن لینک', 'sd-btn is-small is-danger' );
		} else {
			echo self::form( 'org_share', $id ) . '<div class="sd-row">' . Ui::field( 'لینک گزارش بدون ورود', Ui::select( 'days', array( 7 => 'یک هفته کار کند', 30 => 'یک ماه کار کند', 90 => 'سه ماه کار کند', 0 => 'بدون تاریخ پایان' ), 30 ), 'فقط مصرف را نشان می‌دهد؛ شماره‌ها نیمه‌پنهان است و کاری نمی‌شود کرد.' ) . '</div><input type="hidden" name="on" value="1"><button class="sd-btn">ساخت لینک گزارش</button></form>';
		}
		echo '</section></div><br>';

		echo '<div class="sd-dash is-even"><section class="sd-card"><h3>تغییر اعتبار سازمان</h3>' . self::form( 'org_credit', $id ) . Ui::seg( 'sign', array( 'plus' => 'افزودن', 'minus' => 'کم کردن' ), 'plus' ) . '<div class="sd-row">' . Ui::field( 'مبلغ', Ui::money( 'amount', 0 ) ) . Ui::field( 'از چه بابت', Ui::select( 'kind', array( 'cash' => 'پولش دریافت شده', 'account' => 'به حساب سازمان (در صورت‌حساب می‌آید)', 'gift' => 'هدیهٔ فروشگاه' ), 'cash' ) ) . Ui::field( 'توضیح', Ui::text( 'note', '', array( 'maxlength' => 120 ) ), 'مدیر سازمان می‌بیند.' ) . '</div><button class="sd-btn is-main">ثبت</button></form></section><section class="sd-card"><h3>صورت‌حساب‌ها</h3>';
		self::bills( $org );
		echo '</section></div><br>';

		echo '<form class="sd-editor" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( 'org_save' ) . '<input type="hidden" name="org" value="' . $id . '"><div class="sd-main"><section class="sd-card"><h3>دسترسی مدیر سازمان</h3><p><button type="button" class="sd-btn is-small" data-perms="1">دسترسی کامل</button> <button type="button" class="sd-btn is-small" data-perms="view">فقط گزارش</button></p><br>';
		foreach ( Orgs::PERMS as $group => $perms ) {
			echo '<h4>' . esc_html( $group ) . '</h4><div class="sd-toggles">';
			foreach ( $perms as $k => $label ) {
				echo str_replace( 'type="checkbox"', 'type="checkbox" data-perm="' . esc_attr( $k ) . '"', Ui::toggle( "c[perms][$k]", $c['perms'][ $k ] ?? 0, $label ) );
			}
			echo '</div>';
		}
		echo '</section><section class="sd-card"><h3>سقف‌ها و محدودیت‌ها</h3><p class="sd-hint">خالی = بدون محدودیت، مگر جایی که نوشته شده.</p><div class="sd-row">';
		foreach ( Orgs::LIMITS as $k => $l ) {
			echo Ui::field( $l[0], 'm' === $l[1] ? Ui::money( "c[limits][$k]", $c['limits'][ $k ] ) : Ui::num( "c[limits][$k]", $c['limits'][ $k ], 'parts' === $k ? 'قسط' : 'نفر' ), $l[2] );
		}
		echo '</div></section><section class="sd-card"><h3>صورت‌حساب و اعتبار به حساب</h3><div class="sd-row">' . Ui::field( 'اعتبار به حساب چطور صورت‌حساب شود', Ui::select( 'c[billing]', array( 'buy' => 'همان ماه، کل مبلغ گرفته‌شده', 'use' => 'هر ماه، فقط به اندازهٔ مصرف کارکنان' ), $c['billing'] ) ) . Ui::field( 'مهلت پرداخت', Ui::num( 'c[due_days]', $c['due_days'], 'روز' ) ) . '</div><div class="sd-toggles">' . $self( 'auto_bill', 'اول هر ماه خودکار صادر شود' ) . $self( 'auto_ok', 'درخواست اعتبار به حساب بدون تأیید من پذیرفته شود', 'تا سقف بدهی «به حساب»' ) . $self( 'overdue', 'با صورت‌حساب سررسیدگذشته، اعتبار به حساب و خرید از حقوق بسته شود' ) . '</div></section><section class="sd-card"><h3>خرید با کسر از حقوق</h3>' . $self( 'salary_on', 'کارکنان این سازمان بتوانند از حقوق خرید کنند', 'در صفحهٔ پرداخت روش «کسر از حقوق» را می‌بینند و باقی‌ماندهٔ سفارش را قسطی می‌کنند. پولش را سازمان با صورت‌حساب ماهانه می‌دهد.' ) . '<div class="sd-sub"' . Ui::when( 'c[salary_on]=1' ) . '>' . $self( 'salary_ok', 'هر خرید را اول مدیر سازمان تأیید کند' ) . Ui::field( 'خریدهای بعد از روز', Ui::num( 'c[salary_day]', $c['salary_day'], 'ماه' ), 'از حقوق ماه بعد کم می‌شود.' ) . Ui::field( 'رضایت‌نامهٔ کارمند', Ui::select( 'c[sign]', Consent::MODES, Consent::mode( $org ) ), 'متن با تاریخ، شماره و مبلغ ذخیره می‌شود و سازمان، شما و خود کارمند می‌توانند چاپش کنند.' . ( Sms::ready() ? '' : ' سرویس پیامک وصل نیست؛ تا وصل نشود، با گزینهٔ «کد پیامکی» روش کسر از حقوق نشان داده نمی‌شود.' ) ) . Ui::field( 'متن رضایت‌نامه', Ui::area( 'c[sign_text]', $c['sign_text'] ?: Consent::TEXT, 5 ), 'این متن نمونه است؛ پیش از استفاده یک حقوق‌دان آن را ببیند. {name} {mobile} {code} {org} {amount} {parts} {order} {shop} {date}', 'c[sign]=sms|tick' ) . '</div></section><section class="sd-card"><h3>کالا و قیمت برای این سازمان</h3>' . Ui::field( 'اعتبار فقط در این دسته‌ها خرج شود', Ui::picker( 'c[cats]', 'product_cat', (array) $c['cats'] ), 'خالی = همهٔ کالاها. زیردسته‌ها هم حساب می‌شوند. برای خرید از حقوق هم همین است.' ) . Ui::field( 'اعتبار در این دسته‌ها خرج نشود', Ui::picker( 'c[ex_cats]', 'product_cat', (array) $c['ex_cats'] ) ) . Ui::field( 'تخفیف ویژهٔ کارکنان', Ui::num( 'c[off]', $c['off'], '٪' ), 'روی همان دسته‌ها، خودکار و بدون کد، برای کارمندی که با شمارهٔ خودش وارد شده. خالی = بدون تخفیف.' . ( $c['off_id'] ? ' گزارش آن در «کمپین‌ها» با نام «تخفیف کارکنان ' . $org['name'] . '» است.' : '' ) ) . '</section><section class="sd-card"><h3>ظاهر و مشخصات</h3><div class="sd-row">' . Ui::field( 'نام سازمان', Ui::text( 'name', $org['name'], array( 'required' => 'required' ) ) ) . Ui::field( 'رنگ پنل', Ui::text( 'c[color]', $c['color'], array( 'type' => 'color' ) ) ) . Ui::field( 'لوگو', '<span class="sd-media">' . Ui::text( 'c[logo]', $c['logo'], array( 'type' => 'url', 'dir' => 'ltr' ) ) . '<button type="button" class="sd-btn is-small" data-media>انتخاب</button></span>' ) . Ui::field( 'نام ثبتی', Ui::text( 'info[legal]', $org['info']['legal'] ) ) . Ui::field( 'شناسهٔ ملی', Ui::text( 'info[national_id]', $org['info']['national_id'], array( 'dir' => 'ltr' ) ) ) . Ui::field( 'کد اقتصادی', Ui::text( 'info[economic]', $org['info']['economic'], array( 'dir' => 'ltr' ) ) ) . Ui::field( 'تلفن', Ui::text( 'info[phone]', $org['info']['phone'], array( 'dir' => 'ltr' ) ) ) . Ui::field( 'کد پستی', Ui::text( 'info[postcode]', $org['info']['postcode'], array( 'dir' => 'ltr' ) ) ) . Ui::field( 'نشانی', Ui::text( 'info[address]', $org['info']['address'] ) ) . '</div>' . $self( 'accounts', 'برای کارکنان تازه حساب کاربری ساخته شود', 'تا با کد پیامکی وارد شوند و اعتبارشان را ببینند.' ) . '</section></div><aside class="sd-side"><div class="sd-card"><button class="sd-btn is-main is-block">ذخیره</button></div></aside></form>';

		$quotes = Org_Quotes::all( $id, 10 );
		if ( $quotes ) {
			echo '<section class="sd-card"><h3>پیش‌فاکتورها</h3><ul class="sd-list">';
			foreach ( $quotes as $q ) {
				$o = $q['order_id'] ? wc_get_order( $q['order_id'] ) : null;
				echo '<li><span><a class="sd-strong" target="_blank" href="' . esc_url( Org_Panel::url( $org, 'quote', array( 'id' => $q['id'] ) ) ) . '">' . esc_html( $q['number'] . ' · ' . Util::price( $q['total'] ) ) . '</a><small>' . esc_html( Util::date( Util::ts( $q['created_at'] ) ) . ' · ' . ( $q['data']['by'] ?? '' ) ) . ( $o ? ' · <a href="' . esc_url( $o->get_edit_order_url() ) . '">سفارش ' . esc_html( Util::fa( (string) $o->get_order_number() ) ) . '</a>' : '' ) . '</small></span>' . Ui::badge( 'paid' === $q['state'] ? 'active' : ( in_array( $q['state'], array( 'void', 'expired' ), true ) ? 'cancelled' : 'queued' ), Org_Quotes::STATUS[ $q['state'] ] ?? '' ) . '</li>'; // phpcs:ignore
			}
			echo '</ul></section>';
		}
		echo '<section class="sd-card"><h3>کارهای اخیر</h3><ul class="sd-list">';
		foreach ( Orgs_Log::rows( $id, 15 ) as $r ) {
			echo '<li><span>' . esc_html( $r['text'] ) . '<small>' . esc_html( $r['who'] . ' · ' . $r['when'] ) . '</small></span></li>';
		}
		echo '</ul></section>';
	}

	private static function bills( array $org ): void {
		$months = array();
		for ( $i = 0; $i > -6; $i-- ) {
			$p            = Orgs::period( null, $i );
			$months[ $p ] = Orgs::period_label( $p ) . ( 0 === $i ? ' (تا امروز)' : '' );
		}
		echo self::form( 'org_bill', $org['id'] ) . '<div class="sd-filter">' . Ui::select( 'period', $months, Orgs::period( null, -1 ), array( 'aria-label' => 'ماه' ) ) . '<button class="sd-btn">صدور صورت‌حساب</button></div></form>';
		$rows = Org_Bills::all( $org['id'] );
		echo $rows ? '<ul class="sd-list">' : '<p class="sd-empty">هنوز صورت‌حسابی صادر نشده است.</p>';
		foreach ( array_slice( $rows, 0, 12 ) as $b ) {
			echo '<li><span><a class="sd-strong" target="_blank" href="' . esc_url( Org_Panel::url( $org, 'print', array( 'id' => $b['id'] ) ) ) . '">' . esc_html( Orgs::period_label( $b['period'] ) . ' · ' . Util::price( $b['total'] ) ) . '</a><small>' . esc_html( $b['number'] . ' · ' . ( $b['late'] ? 'سررسید گذشته' : Org_Bills::STATUS[ $b['status'] ] ) . ( $b['paid_note'] ? ' · ' . $b['paid_note'] : '' ) ) . '</small></span><span>' . ( 'open' === $b['status'] ? Ui::action( 'org_bill_paid', array( 'id' => $b['id'] ), 'پول رسید', 'sd-btn is-small is-main', 'این صورت‌حساب پرداخت‌شده ثبت شود؟' ) . ' ' : '' ) . ( in_array( $b['status'], array( 'open', 'none' ), true ) ? Ui::action( 'org_bill_void', array( 'id' => $b['id'] ), 'ابطال', 'sd-btn is-small is-danger', 'باطل شود؟ اقلام آن به صورت‌حساب بعدی می‌رود.' ) : '' ) . '</span></li>';
		}
		echo $rows ? '</ul>' : '';
	}
}
