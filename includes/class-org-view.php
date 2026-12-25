<?php
/**
 * Pages of the organization panel. Every function here only reads.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput -- every value goes through self::e(), Util::num() or Util::price()+esc_html.
final class Org_View {
	/** view => label, icon, permission ('' = everybody), short label for phones */
	private const NAV = array(
		'home'    => array( 'نمای کلی', 'home', '' ),
		'people'  => array( 'کارکنان', 'users', '' ),
		'credit'  => array( 'اعتبار', 'wallet', '' ),
		'quotes'  => array( 'پیش‌فاکتور', 'bag', '' ),
		'salary'  => array( 'کسر از حقوق', 'cut', '' ),
		'reports' => array( 'گزارش', 'chart', 'reports' ),
		'bills'   => array( 'صورت‌حساب', 'bill', 'bills' ),
		'info'    => array( 'سازمان', 'org', '' ),
	);
	private const ICONS = array(
		'home'   => '<path d="M4 11.500 12 5l8 6.500V20h-5.500v-5h-5v5H4z"/>',
		'users'  => '<circle cx="9" cy="8.500" r="3.200"/><path d="M3 19.500c.6-3.400 3-5.200 6-5.200s5.400 1.800 6 5.200M16 5.700a3.200 3.200 0 0 1 0 5.700M18 14.700c1.600.8 2.600 2.500 3 4.800"/>',
		'wallet' => '<path d="M4 7.500h14.500A1.500 1.500 0 0 1 20 9v9a1.500 1.500 0 0 1-1.500 1.500h-13A1.500 1.500 0 0 1 4 18zM4 7.500 15.500 4v3.500M15.500 13.500h4.500"/>',
		'cut'    => '<rect x="3.500" y="6" width="17" height="12" rx="1.500"/><circle cx="12" cy="12" r="2.600"/><path d="M6.500 9v.01M17.500 15v.01"/>',
		'chart'  => '<path d="M4 20h16M7 16.500v-5M12 16.500v-10M17 16.500V9"/>',
		'bill'   => '<path d="M6 3.500h12v17l-3-2-3 2-3-2-3 2zM9 8.500h6M9 12h6"/>',
		'org'    => '<path d="M5 20.500V4.500h9v16M14 9.500h5v11M3.500 20.500h17M8 8h3M8 11.500h3M8 15h3"/>',
		'bag'    => '<path d="M5 8.500h14l-1 11.500H6zM9 8.500V7a3 3 0 0 1 6 0v1.500"/>',
		'out'    => '<path d="M10 4.500H5v15h5M9 12h11M16.500 8.500 20 12l-3.500 3.500"/>',
	);

	private static bool $masked = false;

	private static function e( $v ): string {
		return esc_html( (string) $v );
	}

	private static function price( $v ): string {
		return esc_html( Util::price( $v ) );
	}

	private static function icon( string $k ): string {
		return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.600" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ( self::ICONS[ $k ] ?? '' ) . '</svg>';
	}

	private static function phone( string $m ): string {
		return '<bdi dir="ltr">' . self::e( Util::fa( self::$masked ? substr( $m, 0, 4 ) . '•••' . substr( $m, -3 ) : $m ) ) . '</bdi>';
	}

	/* ---------- shell ---------- */

	private static function head( ?array $org, string $title, string $class ): void {
		$c   = $org['config']['color'] ?? '#14532d';
		$ver = static fn( string $f ): string => SMARTDEAL_URL . 'assets/' . $f . '?v=' . SMARTDEAL_VERSION . '.' . (int) @filemtime( SMARTDEAL_DIR . 'assets/' . $f ); // phpcs:ignore
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="' . esc_attr( $c ) . '"><title>' . self::e( $title . ( $org ? ' | ' . $org['name'] : '' ) ) . '</title><link rel="stylesheet" href="' . esc_url( $ver( 'panel.css' ) ) . '"><script defer src="' . esc_url( $ver( 'panel.js' ) ) . '"></script></head><body class="' . esc_attr( $class ) . '" style="--ac:' . esc_attr( $c ) . '">';
	}

	private static function logo( array $org ): string {
		return '' !== $org['config']['logo'] ? '<img class="logo" src="' . esc_url( $org['config']['logo'] ) . '" alt="">' : '<span class="logo" aria-hidden="true">' . self::e( mb_substr( $org['name'], 0, 1 ) ) . '</span>';
	}

	/** @return never */
	public static function message( ?array $org, string $title, string $text, int $code = 200, bool $logout = false ): void {
		status_header( $code );
		self::head( $org, $title, 'gate' );
		echo '<main class="gate__box"><h1>' . self::e( $title ) . '</h1><p>' . self::e( $text ) . '</p><p class="acts">' . ( $org && ! $logout ? '<a class="btn is-main" href="' . esc_url( Org_Panel::url( $org ) ) . '">بازگشت به پنل</a>' : '' ) . ( $logout ? '<a class="btn is-main" href="' . esc_url( wp_logout_url( Org_Panel::url() ) ) . '">ورود با حساب دیگر</a>' : '' ) . '<a class="btn" href="' . esc_url( home_url( '/' ) ) . '">' . self::e( get_bloginfo( 'name' ) ) . '</a></p></main></body></html>';
		exit;
	}

	/** @return never */
	public static function login( ?array $org ): void {
		self::head( $org, 'ورود به پنل سازمانی', 'gate' );
		$to = Org_Panel::url( $org );
		echo '<main class="gate__box">' . ( $org ? self::logo( $org ) : '' ) . '<h1>' . self::e( $org ? 'پنل سازمانی ' . $org['name'] : 'پنل سازمانی' ) . '</h1><p>با حسابی که ' . self::e( get_bloginfo( 'name' ) ) . ' برای سازمان شما ساخته وارد شوید.</p>';
		if ( class_exists( '\\SMSWT_Authentication' ) || shortcode_exists( 'smswt_login' ) ) {
			echo '<a class="btn is-main is-wide" href="' . esc_url( add_query_arg( 'org_panel', 1, wc_get_page_permalink( 'myaccount' ) ) ) . '">ورود با کد پیامکی</a><div class="or">یا با رمز عبور</div>';
		}
		wp_login_form( array( 'redirect' => $to, 'label_username' => 'نام کاربری، موبایل یا ایمیل', 'label_password' => 'رمز عبور', 'label_remember' => 'مرا به خاطر بسپار', 'label_log_in' => 'ورود به پنل' ) );
		echo '<a class="quiet" href="' . esc_url( wp_lostpassword_url( $to ) ) . '">رمزم را فراموش کرده‌ام</a>' . ( ! $org && Org_Signup::open() ? '<p class="join">سازمان شما هنوز پنل ندارد؟ <a href="' . esc_url( Org_Signup::url() ) . '">ثبت سازمان</a></p>' : '' ) . '</main></body></html>';
		exit;
	}

	/** Registration form, or the state of a request already sent. @return never */
	public static function join( array $old, string $err ): void {
		$uid  = get_current_user_id();
		$ask  = Org_Signup::of( $uid );
		$shop = get_bloginfo( 'name' );
		if ( $uid && Org_Signup::is_staff( $uid ) ) {
			self::message( null, 'این حساب کارمند فروشگاه است', 'سازمان را از «تخفیف هوشمند ← سازمان‌ها» بسازید، یا برای دیدن فرم با پنجرهٔ ناشناس مرورگر بیایید.', 200, true );
		}
		if ( 'pending' === ( $ask['state'] ?? '' ) ) {
			self::message( null, 'درخواست شما در حال بررسی است', 'درخواست «' . $ask['name'] . '» به ' . $shop . ' رسید. با تأیید آن خبرتان می‌کنیم و پنل در همین نشانی باز می‌شود.', 200, true );
		}
		$user = wp_get_current_user();
		$v    = $old ?: ( $ask ?: array( 'person' => $uid ? trim( $user->first_name . ' ' . $user->last_name ) : '', 'mobile' => $uid ? Customers::user_mobile( $uid ) : '' ) );
		$v   += array( 'name' => '', 'person' => '', 'mobile' => '', 'email' => '', 'people' => 0, 'note' => '', 'info' => array() );
		self::head( null, 'ثبت سازمان', 'gate is-join' );
		echo '<main class="gate__box"><h1>ثبت سازمان</h1><p>با پنل سازمانی اعتبار می‌خرید، آن را بین کارکنان تقسیم می‌کنید و گزارش مصرف و صورت‌حساب می‌گیرید.</p>';
		if ( '' !== $err ) {
			echo '<div class="flash is-bad" role="alert">' . self::e( $err ) . '</div>';
		} elseif ( $ask ) {
			echo '<div class="flash is-bad" role="status">' . self::e( 'درخواست قبلی پذیرفته نشد.' . ( '' !== $ask['reason'] ? ' دلیل: ' . rtrim( $ask['reason'], '. ' ) . '.' : '' ) . ' می‌توانید اصلاح کنید و دوباره بفرستید.' ) . '</div>';
		}
		if ( ! $uid ) {
			if ( class_exists( '\\SMSWT_Authentication' ) || shortcode_exists( 'smswt_login' ) ) {
				echo '<a class="btn is-main is-wide" href="' . esc_url( add_query_arg( 'org_panel', 'join', wc_get_page_permalink( 'myaccount' ) ) ) . '">ادامه با کد پیامکی</a><div class="or">یا با ایمیل و رمز عبور</div>';
			}
			echo '<p class="join">حساب دارید؟ <a href="' . esc_url( wp_login_url( Org_Signup::url() ) ) . '">وارد شوید</a></p>';
		}
		echo '<form method="post" action="' . esc_url( Org_Signup::url() ) . '"><input type="hidden" name="_n" value="' . esc_attr( wp_create_nonce( 'smartdeal_join' ) ) . '"><div class="trap" aria-hidden="true"><input name="website" tabindex="-1" autocomplete="off"></div>'
			. self::text( 'name', 'نام شرکت یا سازمان', $v['name'], 'required maxlength="150" autocomplete="organization"' )
			. '<div class="pair">' . self::text( 'person', 'نام و نام خانوادگی شما', $v['person'], 'required maxlength="100" autocomplete="name"' ) . self::text( 'mobile', 'موبایل', $v['mobile'], 'required dir="ltr" inputmode="tel" autocomplete="tel"' ) . '</div>';
		if ( ! $uid ) {
			echo '<div class="pair">' . self::text( 'email', 'ایمیل', $v['email'], 'type="email" required dir="ltr" autocomplete="email"' ) . self::text( 'pass', 'رمز عبور (دست‌کم ۸ نویسه)', '', 'type="password" required minlength="8" dir="ltr" autocomplete="new-password"' ) . '</div>';
		}
		echo '<div class="pair">' . self::text( 'people', 'تعداد کارکنان (اختیاری)', $v['people'] ? (string) $v['people'] : '', 'dir="ltr" inputmode="numeric"' ) . self::text( 'info[national_id]', 'شناسهٔ ملی (اختیاری)', $v['info']['national_id'] ?? '', 'dir="ltr" inputmode="numeric"' ) . '</div>'
			. self::text( 'note', 'توضیح (اختیاری)', $v['note'], 'maxlength="300"' )
			. '<button class="btn is-main is-wide">' . ( 'auto' === Org_Signup::mode() ? 'ساخت پنل سازمان' : 'فرستادن درخواست' ) . '</button></form><a class="quiet" href="' . esc_url( home_url( '/' ) ) . '">' . self::e( $shop ) . '</a></main></body></html>';
		exit;
	}

	/** Views this visitor may open. */
	private static function nav( array $org ): array {
		$out = array();
		foreach ( self::NAV as $k => $n ) {
			if ( ( '' === $n[2] || Orgs::can( $org, $n[2] ) ) && ( 'salary' !== $k || $org['config']['salary_on'] ) && ( 'quotes' !== $k || ! empty( $org['config']['perms']['quote'] ) ) ) {
				$out[ $k ] = $n;
			}
		}
		// Another plugin's tab: key => array( label, icon, '' ), drawn by the action «smartdeal_org_view_{key}».
		foreach ( (array) apply_filters( 'smartdeal_org_tabs', array(), $org ) as $k => $n ) {
			$k = sanitize_key( $k );
			if ( ! isset( self::NAV[ $k ] ) && is_array( $n ) && isset( $n[0], $n[1] ) && has_action( 'smartdeal_org_view_' . $k ) ) {
				$out[ $k ] = array( (string) $n[0], (string) $n[1], '' );
			}
		}
		return $out;
	}

	/** @return never */
	public static function page( array $org, string $view ): void {
		$nav  = self::nav( $org );
		$sub  = array( 'person' => 'people', 'import' => 'people', 'give' => 'credit', 'bill' => 'bills', 'quote' => 'quotes' );
		$tab  = $sub[ $view ] ?? $view;
		if ( ! isset( $nav[ $tab ] ) || ( 'give' === $view && ! Orgs::can( $org, 'give' ) ) || ( 'import' === $view && ! Orgs::can( $org, 'import' ) ) ) {
			$view = 'home';
			$tab  = 'home';
		}
		$user = wp_get_current_user();
		$wait = $org['config']['salary_on'] && Orgs::can( $org, 'approve' ) ? count( Org_Salary::waiting( $org['id'] ) ) : 0;
		$dots = array( 'salary' => $wait, 'quotes' => isset( $nav['quotes'] ) && Orgs::can( $org, 'quote' ) ? Org_Quotes::waiting( $org['id'] ) : 0 );
		self::head( $org, $nav[ $tab ][0], 'panel' );
		echo '<a class="skip" href="#main">رفتن به محتوا</a><aside class="side"><div class="side__org">' . self::logo( $org ) . '<div><strong>' . self::e( $org['name'] ) . '</strong><span>پنل سازمانی ' . self::e( get_bloginfo( 'name' ) ) . '</span></div></div><nav aria-label="بخش‌های پنل">';
		foreach ( $nav as $k => $n ) {
			echo '<a href="' . esc_url( Org_Panel::url( $org, $k ) ) . '"' . ( $k === $tab ? ' aria-current="page"' : '' ) . '>' . self::icon( $n[1] ) . '<span>' . ( 'salary' === $k ? '<i>کسر از </i>حقوق' : self::e( $n[0] ) ) . '</span>' . ( ! empty( $dots[ $k ] ) ? '<b class="dot">' . Util::num( $dots[ $k ] ) . '</b>' : '' ) . '</a>';
		}
		echo '</nav><div class="side__me"><span>' . self::e( $user->display_name ) . '</span><a href="' . esc_url( wp_logout_url( Org_Panel::url( $org ) ) ) . '" title="خروج" aria-label="خروج">' . self::icon( 'out' ) . '</a></div></aside><main id="main">';
		$f = Org_Panel::flashed();
		if ( $f ) {
			echo '<div class="flash is-' . esc_attr( $f[0] ) . '" role="' . ( 'bad' === $f[0] ? 'alert' : 'status' ) . '">' . self::e( $f[1] ) . '</div>';
		}
		if ( user_can( $user, Plugin::CAP_SETTINGS ) ) {
			echo '<div class="note">شما مدیر فروشگاه هستید و پنل این سازمان را می‌بینید. هر کاری اینجا انجام دهید واقعی است. <a href="' . esc_url( Admin::url( array( 'tab' => 'orgs', 'org' => $org['id'] ) ) ) . '">تنظیمات این سازمان</a></div>';
		}
		if ( isset( $nav[ $view ] ) && ! isset( self::NAV[ $view ] ) ) {
			do_action( 'smartdeal_org_view_' . $view, $org );
		} else {
			self::{'v_' . $view}( $org );
		}
		echo '</main></body></html>';
		exit;
	}

	private static function form( array $org, string $do, string $attr = '' ): string {
		return '<form method="post" action="' . esc_url( Org_Panel::url( $org ) ) . '" ' . $attr . '><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="_n" value="' . esc_attr( wp_create_nonce( 'smartdeal_panel_' . $org['id'] ) ) . '">';
	}

	private static function money( string $name, string $label, string $hint = '', string $attr = '' ): string {
		$unit = trim( html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) );
		return '<label class="field"><span>' . self::e( $label ) . '</span><span class="money"><input name="' . esc_attr( $name ) . '" inputmode="numeric" autocomplete="off" data-money ' . $attr . '><i>' . self::e( $unit ) . '</i></span>' . ( '' !== $hint ? '<small>' . self::e( $hint ) . '</small>' : '' ) . '</label>';
	}

	private static function text( string $name, string $label, string $value = '', string $attr = '' ): string {
		return '<label class="field"><span>' . self::e( $label ) . '</span><input name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" ' . $attr . '></label>';
	}

	private static function export( array $org, string $what, string $period = '', int $id = 0, string $label = 'خروجی اکسل' ): string {
		return Orgs::can( $org, 'export' ) && ! self::$masked ? self::form( $org, 'export' ) . '<input type="hidden" name="what" value="' . esc_attr( $what ) . '"><input type="hidden" name="period" value="' . esc_attr( $period ) . '"><input type="hidden" name="id" value="' . $id . '"><button class="btn">' . self::e( $label ) . '</button></form>' : '';
	}

	private static function title( string $h, string $acts = '' ): void {
		echo '<header class="top"><h1>' . self::e( $h ) . '</h1><div class="acts">' . $acts . '</div></header>';
	}

	/** @param array<int,array{0:string,1:string,2?:string}> $facts label, ready html, note */
	private static function facts( array $facts ): void {
		echo '<dl class="facts">';
		foreach ( $facts as $f ) {
			echo '<div><dt>' . self::e( $f[0] ) . '</dt><dd>' . $f[1] . '</dd>' . ( empty( $f[2] ) ? '' : '<small>' . self::e( $f[2] ) . '</small>' ) . '</div>';
		}
		echo '</dl>';
	}

	/** Six months of staff spending. */
	private static function months( array $org ): array {
		$out = array();
		for ( $i = -5; $i <= 0; $i++ ) {
			$p           = Orgs::period( null, $i );
			[ $a, $b ]   = Orgs::bounds( $p );
			$out[ $p ]   = array_sum( array_column( Org_Credit::uses( $org, $a, $b ), 'amount' ) );
		}
		return $out;
	}

	private static function bars( array $months ): void {
		$max = max( 1, max( $months ) );
		echo '<div class="bars" role="img" aria-label="مصرف شش ماه گذشته">';
		foreach ( $months as $p => $v ) {
			echo '<div><span>' . ( $v > 0 ? self::e( self::short( $v ) ) : '' ) . '</span><i style="height:' . esc_attr( (string) max( 1, round( $v / $max * 100 ) ) ) . '%"></i><em>' . self::e( explode( ' ', Orgs::period_label( $p ) )[0] ) . '</em></div>';
		}
		echo '</div>';
	}

	/** ۱۲٫۵ میلیون */
	private static function short( float $v ): string {
		foreach ( array( 1e9 => ' میلیارد', 1e6 => ' میلیون', 1e3 => ' هزار' ) as $k => $u ) {
			if ( $v >= $k ) {
				return Util::fa( str_replace( '.', '٫', (string) round( $v / $k, 1 ) ) ) . $u;
			}
		}
		return Util::num( $v );
	}

	/** The banknote card: money the organization can still divide. */
	private static function card( array $org, string $acts = '' ): void {
		echo '<section class="card"><svg class="card__lines" viewBox="0 0 400 240" preserveAspectRatio="none" aria-hidden="true">';
		for ( $i = 0; $i < 9; $i++ ) {
			$y = 40 + $i * 20;
			echo '<path d="M-10 ' . $y . ' C 80 ' . ( $y - 70 + $i * 9 ) . ' 150 ' . ( $y + 80 - $i * 6 ) . ' 230 ' . $y . ' S 350 ' . ( $y - 60 ) . ' 410 ' . ( $y + 20 ) . '"/>';
		}
		echo '</svg><div class="card__top"><span>اعتبار آماده برای تقسیم</span><span>' . self::e( $org['name'] ) . '</span></div><strong>' . self::price( max( 0, Org_Credit::balance( $org['id'] ) ) ) . '</strong><div class="card__acts">' . $acts . '</div></section>';
	}

	private static function card_acts( array $org ): string {
		return ( Orgs::can( $org, 'give' ) ? '<a class="btn is-light" href="' . esc_url( Org_Panel::url( $org, 'give' ) ) . '">تقسیم بین کارکنان</a>' : '' ) . ( Orgs::can( $org, 'buy' ) || Orgs::can( $org, 'account' ) ? '<a class="btn is-line" href="' . esc_url( Org_Panel::url( $org, 'credit' ) ) . '#buy">افزایش اعتبار</a>' : '' );
	}

	/* ---------- home ---------- */

	private static function v_home( array $org ): void {
		$people = Org_Credit::people( $org );
		$left   = array_sum( array_column( $people, 'left' ) );
		$n      = Orgs::count( $org );
		$see    = Orgs::can( $org, 'reports' );
		$months = $see ? self::months( $org ) : array();
		$owe    = Org_Bills::unpaid( $org['id'] );
		self::title( 'نمای کلی' );
		if ( Orgs::can( $org, 'bills' ) && Org_Bills::overdue( $org['id'] ) ) {
			echo '<div class="note is-bad">صورت‌حساب سررسیدگذشته دارید. <a href="' . esc_url( Org_Panel::url( $org, 'bills' ) ) . '">دیدن و پرداخت</a></div>';
		}
		$wait = $org['config']['salary_on'] ? Org_Salary::waiting( $org['id'] ) : array();
		if ( $wait && Orgs::can( $org, 'approve' ) ) {
			echo '<div class="note">' . Util::num( count( $wait ) ) . ' خرید از حقوق منتظر تأیید شماست. <a href="' . esc_url( Org_Panel::url( $org, 'salary' ) ) . '">بررسی</a></div>';
		}
		echo '<div class="hero">';
		self::card( $org, self::card_acts( $org ) );
		$facts = array( array( 'نزد کارکنان', self::price( $left ), 'تقسیم شده و هنوز خرج نشده' ) );
		if ( $see ) {
			$facts[] = array( 'مصرف ' . Orgs::period_label( Orgs::period() ), self::price( end( $months ) ) );
		}
		$max     = (int) Orgs::limit( $org, 'members' );
		$facts[] = array( 'کارکنان', Util::num( $n ) . ( $max ? ' <small>از ' . Util::num( $max ) . '</small>' : '' ) );
		if ( Orgs::can( $org, 'bills' ) ) {
			$facts[] = array( 'صورت‌حساب پرداخت‌نشده', self::price( $owe ) );
		}
		if ( $org['config']['salary_on'] ) {
			$facts[] = array( 'بدهی کارکنان از حقوق', self::price( Org_Salary::debt( $org['id'] ) ) );
		}
		self::facts( $facts );
		echo '</div>';
		if ( ! $n ) {
			echo '<section class="box start"><h2>شروع کار</h2><ol><li><b>کارکنان را اضافه کنید.</b> تک‌تک یا با فایل اکسل. <a href="' . esc_url( Org_Panel::url( $org, 'people' ) ) . '">افزودن</a></li><li><b>اعتبار بگیرید.</b> مبلغی که می‌خواهید بین آن‌ها تقسیم شود.</li><li><b>تقسیم کنید.</b> یکسان، بر اساس واحد یا مبلغ جدا برای هر نفر. همان لحظه در کیف پولشان می‌نشیند.</li></ol></section>';
			return;
		}
		if ( ! $see ) {
			return;
		}
		echo '<div class="two"><section class="box"><h2>مصرف شش ماه گذشته</h2>';
		self::bars( $months );
		echo '</section><section class="box"><h2>آخرین خریدها</h2>';
		self::uses( $org, array_slice( Org_Credit::uses( $org ), 0, 6 ) );
		echo '</section></div>';
	}

	/** @return array<string,array> mobile => member row, everybody who was ever listed */
	private static function names( array $org ): array {
		static $c = array();
		return $c[ $org['id'] ] ??= array_column( Orgs::members( $org ), null, 'mobile' );
	}

	private static function who( array $org, string $mobile, bool $link = true ): string {
		$m = self::names( $org )[ $mobile ] ?? null;
		$n = self::e( $m ? Orgs::name( $m ) : 'خارج‌شده از فهرست' );
		if ( ! $m ) { // Paid pre-invoices are booked on the manager.
			foreach ( Orgs::managers( $org['id'] ) as $u ) {
				if ( Customers::user_mobile( $u->ID ) === $mobile ) {
					return self::e( $u->display_name ) . ' <small>مدیر سازمان</small>';
				}
			}
		}
		return $link && ! self::$masked ? '<a href="' . esc_url( Org_Panel::url( $org, 'person', array( 'm' => $mobile ) ) ) . '">' . $n . '</a>' : $n;
	}

	private static function uses( array $org, array $uses, bool $names = true ): void {
		if ( ! $uses ) {
			echo '<p class="empty">هنوز خریدی با اعتبار سازمان ثبت نشده است.</p>';
			return;
		}
		$see = Orgs::can( $org, 'orders' ) && ! self::$masked;
		echo '<div class="scroll"><table><thead><tr>' . ( $names ? '<th>نام</th>' : '' ) . '<th>تاریخ</th>' . ( $see ? '<th>سفارش</th>' : '' ) . '<th class="n">از اعتبار سازمان</th></tr></thead><tbody>';
		foreach ( $uses as $u ) {
			$o = $see ? wc_get_order( $u['order'] ) : null;
			echo '<tr>' . ( $names ? '<td>' . self::who( $org, $u['mobile'] ) . '</td>' : '' ) . '<td>' . self::e( Util::date( $u['ts'] ) ) . '</td>' . ( $see ? '<td>' . ( $o ? self::e( Util::fa( '#' . $o->get_order_number() ) ) . '<small>' . self::e( implode( '، ', array_map( static fn( $i ) => $i->get_name(), $o->get_items() ) ) ) . '</small>' : '—' ) . '</td>' : '' ) . '<td class="n">' . ( $u['amount'] < 0 ? '<em class="tag">برگشت</em> ' : '' ) . self::price( abs( $u['amount'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/* ---------- people ---------- */

	private static function depts( array $org, string $name, string $value, string $first = 'همهٔ واحدها' ): string {
		$html = '<select name="' . esc_attr( $name ) . '" aria-label="واحد"><option value="">' . self::e( $first ) . '</option>';
		foreach ( Orgs::depts( $org ) as $d ) {
			$html .= '<option' . selected( $d, $value, false ) . '>' . self::e( $d ) . '</option>';
		}
		return $html . '</select>';
	}

	private static function v_people( array $org ): void {
		$s    = Org_Panel::q( 's' );
		$dept = Org_Panel::q( 'dept' );
		$rows = Orgs::members( $org, $s, $dept, true );
		$have = Org_Credit::people( $org );
		$see  = Orgs::can( $org, 'reports' );
		$edit = Orgs::can( $org, 'members' );
		self::title( 'کارکنان', ( $edit ? '<button class="btn is-main" type="button" data-open="add">افزودن یک نفر</button>' : '' ) . ( Orgs::can( $org, 'import' ) ? '<button class="btn" type="button" data-open="excel">افزودن با اکسل</button>' : '' ) . ( $rows ? self::export( $org, 'people' ) : '' ) );
		echo '<form class="filter" method="get" action="' . esc_url( Org_Panel::url( $org ) ) . '"><input type="hidden" name="v" value="people">' . ( get_option( 'permalink_structure' ) ? '' : '<input type="hidden" name="smartdeal_panel" value="1"><input type="hidden" name="smartdeal_org" value="' . esc_attr( $org['slug'] ) . '">' ) . '<input type="search" name="s" value="' . esc_attr( $s ) . '" placeholder="نام، موبایل یا کد پرسنلی" aria-label="جستجو">' . ( Orgs::depts( $org ) ? self::depts( $org, 'dept', $dept ) : '' ) . '<button class="btn">جستجو</button></form>';
		if ( $rows ) {
			echo '<div class="box is-flush scroll"><table><thead><tr><th>نام</th><th>موبایل</th><th>واحد</th><th class="n">گرفته</th>' . ( $see ? '<th class="n">خرج کرده</th>' : '' ) . '<th class="n">مانده</th></tr></thead><tbody>';
			foreach ( $rows as $m ) {
				$h = $have[ $m['mobile'] ] ?? array( 'given' => 0, 'used' => 0, 'left' => 0 );
				echo '<tr><td><a href="' . esc_url( Org_Panel::url( $org, 'person', array( 'm' => $m['mobile'] ) ) ) . '">' . self::e( Orgs::name( $m ) ) . '</a>' . ( '' !== $m['code'] ? '<small>' . self::e( Util::fa( $m['code'] ) ) . '</small>' : '' ) . '</td><td>' . self::phone( $m['mobile'] ) . '</td><td>' . self::e( $m['dept'] ?: '—' ) . '</td><td class="n">' . self::price( $h['given'] ) . '</td>' . ( $see ? '<td class="n">' . self::price( $h['used'] ) . '</td>' : '' ) . '<td class="n"><b>' . self::price( $h['left'] ) . '</b></td></tr>';
			}
			echo '</tbody></table></div><p class="hint">' . Util::num( count( $rows ) ) . ' نفر</p>';
		} else {
			echo '<p class="empty">' . ( '' !== $s . $dept ? 'کسی با این مشخصات پیدا نشد.' : 'هنوز کسی اضافه نشده است.' ) . '</p>';
		}
		if ( $edit ) {
			echo '<dialog id="add"><h2>افزودن یک نفر</h2>' . self::form( $org, 'member_save' ) . self::text( 'mobile', 'شماره موبایل', '', 'dir="ltr" inputmode="tel" required placeholder="09123456789"' ) . '<div class="pair">' . self::text( 'name', 'نام' ) . self::text( 'last_name', 'نام خانوادگی' ) . self::text( 'code', 'کد پرسنلی' ) . self::text( 'dept', 'واحد', '', 'list="depts"' ) . '</div>' . self::datalist( $org ) . '<p class="hint">با همین شماره و کد پیامکی وارد فروشگاه می‌شود و اعتبارش را می‌بیند.</p><div class="acts"><button class="btn is-main">افزودن</button><button class="btn" type="button" data-close>انصراف</button></div></form></dialog>';
		}
		if ( Orgs::can( $org, 'import' ) ) {
			echo '<dialog id="excel"><h2>افزودن با اکسل</h2><p>فایل نمونه را بگیرید، سطرهای نمونه را پاک کنید و اطلاعات کارکنان را بنویسید.</p>' . self::form( $org, 'sample' ) . '<button class="btn">دانلود فایل نمونه</button></form>' . self::form( $org, 'import_file', 'enctype="multipart/form-data"' ) . '<label class="field"><span>فایل پرشده</span><input type="file" name="file" accept=".xlsx,.csv" required></label><p class="hint">در صفحهٔ بعد مشخص می‌کنید هر ستون چیست.</p><div class="acts"><button class="btn is-main">بارگذاری</button><button class="btn" type="button" data-close>انصراف</button></div></form></dialog>';
		}
	}

	private static function datalist( array $org ): string {
		$html = '<datalist id="depts">';
		foreach ( Orgs::depts( $org ) as $d ) {
			$html .= '<option value="' . esc_attr( $d ) . '"></option>';
		}
		return $html . '</datalist>';
	}

	private static function v_import( array $org ): void {
		$d = Admin_Import::held();
		self::title( 'هر ستون چیست؟' );
		if ( ! $d || (int) ( $d['org'] ?? 0 ) !== $org['id'] ) {
			echo '<p class="empty">فایلی در انتظار نیست.</p>';
			return;
		}
		$rows = $d['rows'];
		$head = Lists::is_heading( $rows[0] );
		$map  = Lists::guess( $rows );
		$opts = array_diff_key( array( 'skip' => 'نادیده بگیر' ) + Admin_Import::FIELDS, array( 'amount' => 1, 'company' => 1 ) );
		echo self::form( $org, 'import_run' ) . '<p>' . Util::num( count( $rows ) - ( $head ? 1 : 0 ) ) . ' سطر خوانده شد. اگر حدس ما اشتباه است، بالای ستون درستش کنید.</p><div class="box is-flush scroll"><table class="map"><thead><tr>';
		$n = Admin_Import::columns( $rows );
		for ( $i = 0; $i < $n; $i++ ) {
			echo '<th><select name="map[' . $i . ']" aria-label="ستون ' . Util::num( $i + 1 ) . '">';
			foreach ( $opts as $k => $l ) {
				echo '<option value="' . esc_attr( $k ) . '"' . selected( $k, $map[ $i ] ?? 'skip', false ) . '>' . self::e( $l ) . '</option>';
			}
			echo '</select></th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, 6 ) as $r ) {
			echo '<tr>';
			for ( $i = 0; $i < $n; $i++ ) {
				echo '<td>' . self::e( mb_substr( (string) ( $r[ $i ] ?? '' ), 0, 40 ) ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div><label class="check"><input type="checkbox" name="head" value="1"' . checked( $head, true, false ) . '> <span>سطر اول عنوان ستون‌هاست</span></label><div class="acts"><button class="btn is-main">وارد کردن</button><a class="btn" href="' . esc_url( Org_Panel::url( $org, 'people' ) ) . '">انصراف</a></div></form>';
	}

	private static function v_person( array $org ): void {
		$mobile = Util::mobile( Org_Panel::q( 'm' ) );
		$m      = self::names( $org )[ $mobile ] ?? null;
		$h      = Org_Credit::people( $org )[ $mobile ] ?? null;
		if ( ! $m && ! $h ) {
			self::title( 'کارکنان' );
			echo '<p class="empty">این شخص در فهرست سازمان شما نیست.</p>';
			return;
		}
		$h  ??= array( 'given' => 0, 'used' => 0, 'left' => 0, 'uses' => array() );
		$on   = $m && (int) $m['active'];
		$acts = ( $on && Orgs::can( $org, 'give' ) ? '<button class="btn is-main" type="button" data-open="give1">دادن اعتبار</button>' : '' ) . ( $h['left'] > 0 && Orgs::can( $org, 'take' ) ? '<button class="btn" type="button" data-open="take1">پس گرفتن</button>' : '' ) . ( $on && Orgs::can( $org, 'members' ) ? '<button class="btn" type="button" data-open="edit1">ویرایش</button><button class="btn is-bad" type="button" data-open="out1">خروج از سازمان</button>' : '' );
		self::title( $m ? Orgs::name( $m ) : 'خارج‌شده از فهرست', $acts );
		echo '<p class="hint">' . self::phone( $mobile ) . ( $m && '' !== $m['dept'] ? ' · ' . self::e( $m['dept'] ) : '' ) . ( $m && '' !== $m['code'] ? ' · کد پرسنلی ' . self::e( Util::fa( $m['code'] ) ) : '' ) . ( $on ? '' : ' · از سازمان خارج شده' ) . '</p>';
		$facts = array( array( 'مانده', self::price( $h['left'] ) ), array( 'گرفته', self::price( $h['given'] ) ) );
		if ( Orgs::can( $org, 'reports' ) ) {
			$facts[] = array( 'خرج کرده', self::price( $h['used'] ) );
		}
		if ( $m && $org['config']['salary_on'] ) {
			$facts[] = array( 'بدهی از حقوق', self::price( Org_Salary::debt( $org['id'], $mobile ) ), 'سقف ' . Util::price( Org_Salary::cap( $org, $m ) ) );
		}
		self::facts( $facts );
		if ( Orgs::can( $org, 'reports' ) ) {
			echo '<section class="box"><h2>خریدها با اعتبار سازمان</h2>';
			self::uses( $org, array_map( static fn( $u ) => $u + array( 'mobile' => $mobile ), array_reverse( $h['uses'] ) ), false );
			echo '</section>';
		}
		if ( $on && Orgs::can( $org, 'give' ) ) {
			echo '<dialog id="give1"><h2>دادن اعتبار به ' . self::e( Orgs::name( $m ) ) . '</h2>' . self::form( $org, 'give', 'data-one="' . esc_attr( $mobile ) . '"' ) . '<input type="hidden" name="plan">' . self::money( 'amount', 'مبلغ', 'موجودی سازمان: ' . Util::price( Org_Credit::balance( $org['id'] ) ), 'required' ) . self::text( 'note', 'توضیح (در کیف پول او دیده می‌شود)' ) . self::sms( $org ) . '<div class="acts"><button class="btn is-main">واریز به کیف پول</button><button class="btn" type="button" data-close>انصراف</button></div></form></dialog>';
		}
		if ( $h['left'] > 0 && Orgs::can( $org, 'take' ) ) {
			echo '<dialog id="take1"><h2>پس گرفتن اعتبار</h2>' . self::form( $org, 'take' ) . '<input type="hidden" name="mobile" value="' . esc_attr( $mobile ) . '">' . self::money( 'amount', 'مبلغ', 'خالی = همهٔ ماندهٔ ' . Util::price( $h['left'] ) ) . '<div class="acts"><button class="btn is-main">پس گرفتن</button><button class="btn" type="button" data-close>انصراف</button></div></form></dialog>';
		}
		if ( $on && Orgs::can( $org, 'members' ) ) {
			echo '<dialog id="edit1"><h2>ویرایش مشخصات</h2>' . self::form( $org, 'member_save' ) . '<input type="hidden" name="id" value="' . (int) $m['id'] . '"><div class="pair">' . self::text( 'name', 'نام', $m['name'] ) . self::text( 'last_name', 'نام خانوادگی', $m['last_name'] ) . self::text( 'code', 'کد پرسنلی', $m['code'] ) . self::text( 'dept', 'واحد', $m['dept'], 'list="depts"' ) . '</div>' . self::datalist( $org ) . '<div class="acts"><button class="btn is-main">ذخیره</button><button class="btn" type="button" data-close>انصراف</button></div></form></dialog>';
			echo '<dialog id="out1"><h2>خروج از سازمان</h2><p>دیگر اعتبار تازه نمی‌گیرد و نمی‌تواند از حقوق خرید کند. حساب کاربری و گزارش‌های قبلی‌اش باقی می‌ماند.</p>' . ( Org_Salary::debt( $org['id'], $mobile ) > 0 ? '<p class="note">' . self::price( Org_Salary::debt( $org['id'], $mobile ) ) . ' بدهی از حقوق دارد. قسط‌های ماه‌های بعد یک‌جا به صورت‌حساب همین ماه می‌آید؛ از تسویه‌حساب او کم کنید. خریدهای منتظر تأیید لغو می‌شود.</p>' : '' ) . self::form( $org, 'member_remove' ) . '<input type="hidden" name="mobile" value="' . esc_attr( $mobile ) . '">' . ( $h['left'] > 0 && Orgs::can( $org, 'take' ) ? '<label class="check"><input type="checkbox" name="take" value="1" checked> <span>' . self::price( $h['left'] ) . ' ماندهٔ او به سازمان برگردد</span></label>' : '' ) . '<div class="acts"><button class="btn is-bad">خارج شود</button><button class="btn" type="button" data-close>انصراف</button></div></form></dialog>';
		}
	}

	private static function sms( array $org ): string {
		return Orgs::can( $org, 'sms' ) && Sms::ready() ? '<label class="check"><input type="checkbox" name="sms" value="1"> <span>با پیامک خبر بده</span></label>' : '';
	}

	/* ---------- credit ---------- */

	private static function v_credit( array $org ): void {
		self::title( 'اعتبار', Orgs::can( $org, 'give' ) ? '<a class="btn is-main" href="' . esc_url( Org_Panel::url( $org, 'give' ) ) . '">تقسیم بین کارکنان</a>' : '' );
		$left = array_sum( array_column( Org_Credit::people( $org ), 'left' ) );
		$line = Orgs::limit( $org, 'credit_line' );
		$owed = Org_Credit::owed( $org['id'] );
		echo '<div class="hero">';
		self::card( $org );
		$facts = array( array( 'نزد کارکنان', self::price( $left ) ) );
		if ( $line > 0 && Orgs::can( $org, 'account' ) ) {
			$facts[] = array( 'اعتبار به حساب', self::price( max( 0, $line - $owed ) ), 'مانده از سقف ' . Util::price( $line ) );
		}
		if ( Orgs::limit( $org, 'give_month' ) ) {
			$facts[] = array( 'تقسیم مجاز این ماه', self::price( max( 0, Orgs::limit( $org, 'give_month' ) + Org_Credit::sum( $org['id'], "'give','take'", Orgs::bounds( Orgs::period() )[0] ) ) ) );
		}
		self::facts( $facts );
		echo '</div><div class="two" id="buy">';
		$range = array_filter( array( Orgs::limit( $org, 'buy_min' ) ? 'حداقل ' . Util::price( Orgs::limit( $org, 'buy_min' ) ) : '', Orgs::limit( $org, 'buy_max' ) ? 'حداکثر ' . Util::price( Orgs::limit( $org, 'buy_max' ) ) : '' ) );
		if ( Orgs::can( $org, 'buy' ) ) {
			echo '<section class="box"><h2>خرید با پرداخت آنلاین</h2>' . self::form( $org, 'buy' ) . self::money( 'amount', 'مبلغ', implode( '، ', $range ), 'required' ) . '<button class="btn is-main">رفتن به پرداخت</button><p class="hint">بعد از پرداخت، همان لحظه به موجودی سازمان اضافه می‌شود.</p></form></section>';
		}
		if ( Orgs::can( $org, 'account' ) && $line > 0 ) {
			echo '<section class="box"><h2>اعتبار به حساب</h2>' . self::form( $org, 'ask' ) . self::money( 'amount', 'مبلغ', implode( '، ', $range ), 'required' ) . self::text( 'note', 'توضیح' ) . '<button class="btn is-main">ثبت درخواست</button><p class="hint">' . ( $org['config']['auto_ok'] ? 'همان لحظه اضافه می‌شود. ' : 'پس از تأیید فروشگاه اضافه می‌شود. ' ) . ( 'use' === $org['config']['billing'] ? 'هر ماه فقط به اندازهٔ مصرف کارکنان صورت‌حساب می‌آید.' : 'مبلغ آن در صورت‌حساب پایان ماه می‌آید.' ) . '</p></form></section>';
		}
		if ( Orgs::can( $org, 'auto' ) && Orgs::can( $org, 'give' ) ) {
			echo self::auto( $org );
		}
		echo '</div><section class="box"><h2>گردش اعتبار سازمان</h2>';
		$rows = Org_Credit::history( $org['id'], 60 );
		if ( ! $rows ) {
			echo '<p class="empty">هنوز گردشی نیست.</p>';
		} else {
			echo '<div class="scroll"><table><thead><tr><th>تاریخ</th><th>شرح</th><th class="n">مبلغ</th></tr></thead><tbody>';
			foreach ( $rows as $r ) {
				echo '<tr><td>' . self::e( Util::date( Util::ts( $r['created_at'] ) ) ) . '</td><td>' . self::e( Org_Credit::KINDS[ $r['kind'] ] ?? '' ) . ( $r['people'] ? ' <small>' . Util::num( $r['people'] ) . ' نفر</small>' : '' ) . ( 'done' !== $r['status'] ? ' <em class="tag">' . self::e( Org_Credit::STATUS[ $r['status'] ] ?? '' ) . '</em>' : '' ) . ( '' !== $r['note'] ? '<small>' . self::e( $r['note'] ) . '</small>' : '' ) . '</td><td class="n ' . ( (float) $r['amount'] < 0 ? 'minus' : 'plus' ) . '">' . ( (float) $r['amount'] < 0 ? '− ' : '+ ' ) . self::price( abs( (float) $r['amount'] ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</section>';
		if ( $left > 0 && Orgs::can( $org, 'take' ) ) {
			echo '<section class="box is-quiet"><h2>پایان دوره</h2><p>همهٔ اعتبار خرج‌نشدهٔ کارکنان (' . self::price( $left ) . ') را به موجودی سازمان برگردانید.</p><button class="btn is-bad" type="button" data-open="takeall">پس گرفتن از همه</button></section><dialog id="takeall"><h2>پس گرفتن از همه</h2><p>' . self::price( $left ) . ' از کیف پول کارکنان کم می‌شود و به موجودی سازمان برمی‌گردد. اعتباری که خودِ فروشگاه به آن‌ها داده دست نمی‌خورد.</p>' . self::form( $org, 'take' ) . '<div class="acts"><button class="btn is-bad">پس گرفته شود</button><button class="btn" type="button" data-close>انصراف</button></div></form></dialog>';
		}
	}

	private static function v_give( array $org ): void {
		$rows = Orgs::members( $org, '', '', true );
		$have = Org_Credit::people( $org );
		$bal  = max( 0, Org_Credit::balance( $org['id'] ) );
		self::title( 'تقسیم اعتبار' );
		if ( ! $rows ) {
			echo '<p class="empty">اول کارکنان را اضافه کنید.</p>';
			return;
		}
		echo self::form( $org, 'give', 'class="give" data-pool="' . esc_attr( (string) $bal ) . '" data-unit="' . esc_attr( trim( html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) ) ) . '"' ) . '<input type="hidden" name="plan"><div class="give__main"><fieldset class="modes"><legend>چطور تقسیم شود؟</legend><label><input type="radio" name="mode" value="each" checked><span><b>به هر نفر یکسان</b><small>مبلغ هر نفر را می‌نویسید</small></span></label><label><input type="radio" name="mode" value="split"><span><b>تقسیم یک مبلغ کل</b><small>مساوی بین انتخاب‌شده‌ها</small></span></label><label><input type="radio" name="mode" value="custom"><span><b>مبلغ جدا برای هر نفر</b><small>در جدول پایین می‌نویسید</small></span></label></fieldset><div data-same>' . self::money( 'amount', 'مبلغ' ) . '</div><div class="filter"><input type="search" data-find placeholder="جستجوی نام یا موبایل" aria-label="جستجو">' . ( Orgs::depts( $org ) ? str_replace( '<select ', '<select data-dept ', self::depts( $org, 'd', '' ) ) : '' ) . '</div><div class="box is-flush scroll give__list"><table><thead><tr><th><input type="checkbox" data-all checked aria-label="انتخاب همه"></th><th>نام</th><th>واحد</th><th class="n">مانده</th><th class="n" data-custom hidden>مبلغ</th></tr></thead><tbody>';
		foreach ( $rows as $m ) {
			$name = Orgs::name( $m );
			echo '<tr data-row="' . esc_attr( $m['mobile'] ) . '" data-dept="' . esc_attr( $m['dept'] ) . '" data-key="' . esc_attr( $name . ' ' . $m['mobile'] . ' ' . $m['code'] ) . '"><td><input type="checkbox" checked aria-label="' . esc_attr( $name ) . '"></td><td>' . self::e( $name ) . '<small>' . self::phone( $m['mobile'] ) . '</small></td><td>' . self::e( $m['dept'] ?: '—' ) . '</td><td class="n">' . self::price( $have[ $m['mobile'] ]['left'] ?? 0 ) . '</td><td class="n" data-custom hidden><input class="cell" inputmode="numeric" data-money aria-label="مبلغ ' . esc_attr( $name ) . '"></td></tr>';
		}
		echo '</tbody></table></div></div><aside class="give__sum"><dl><div><dt>انتخاب‌شده</dt><dd data-n></dd></div><div><dt>هر نفر</dt><dd data-each></dd></div><div class="is-total"><dt>جمع</dt><dd data-sum></dd></div><div><dt>موجودی سازمان</dt><dd>' . self::price( $bal ) . '</dd></div><div><dt>بعد از تقسیم</dt><dd data-rest></dd></div></dl>' . self::text( 'note', 'توضیح برای کارکنان', '', 'placeholder="مثلاً هدیهٔ شب یلدا"' ) . self::sms( $org ) . '<p class="hint is-bad" data-warn role="alert"></p><button class="btn is-main is-wide" data-go>تقسیم اعتبار</button>' . ( Orgs::limit( $org, 'person' ) ? '<p class="hint">سقف موجودی هر نفر ' . self::price( Orgs::limit( $org, 'person' ) ) . ' است.</p>' : '' ) . '</aside></form>';
	}

	/** Monthly credit without anybody pressing a button. */
	private static function auto( array $org ): string {
		$a    = Org_Auto::of( $org );
		$sum  = array_sum( Org_Auto::rows( $org ) );
		$s    = Org_Auto::state( $org );
		$html = '<section class="box"><h2>شارژ خودکار ماهانه</h2>';
		if ( $a['on'] ) {
			$html .= '<p class="hint">' . ( $a['from'] > Orgs::period() ? 'شروع از ' . self::e( Orgs::period_label( $a['from'] ) ) . '. ' : '' ) . 'هر ماه ' . self::price( $sum ) . ' لازم است.' . ( $s ? ' این ماه: ' . self::e( array( 'done' => 'انجام شد، ', 'fail' => 'انجام نشد؛ ' )[ $s['step'] ] ?? 'در حال انجام' ) . self::e( $s['text'] ) : '' ) . '</p>';
		}
		$html .= self::form( $org, 'auto' ) . '<label class="check"><input type="checkbox" name="on" value="1"' . checked( $a['on'], 1, false ) . '> <span>هر ماه خودکار انجام شود</span></label><div class="pair">' . self::text( 'day', 'روز ماه', Util::fa( (string) $a['day'] ), 'inputmode="numeric" maxlength="2"' ) . self::money( 'amount', 'مبلغ هر نفر', '', 'value="' . ( $a['amount'] ? esc_attr( (string) (float) $a['amount'] ) : '' ) . '"' ) . '</div>';
		$depts = Orgs::depts( $org );
		if ( $depts ) {
			$html .= '<details class="depts"' . ( $a['depts'] ? ' open' : '' ) . '><summary>مبلغ جدا برای هر واحد</summary><div class="pair">';
			foreach ( array_values( $depts ) as $i => $d ) {
				$html .= '<input type="hidden" name="dept[' . $i . ']" value="' . esc_attr( $d ) . '">' . self::money( 'dept_amount[' . $i . ']', $d, '', 'value="' . ( isset( $a['depts'][ $d ] ) ? esc_attr( (string) (float) $a['depts'][ $d ] ) : '' ) . '"' );
			}
			$html .= '</div><p class="hint">خالی = همان مبلغ بالا. صفر = این واحد نگیرد.</p></details>';
		}
		$html .= '<label class="check"><input type="checkbox" name="back" value="1"' . checked( $a['back'], 1, false ) . '> <span>قبل از شارژ، ماندهٔ خرج‌نشدهٔ ماه قبل به سازمان برگردد</span></label>' . ( Orgs::can( $org, 'sms' ) && Sms::ready() ? '<label class="check"><input type="checkbox" name="sms" value="1"' . checked( $a['sms'], 1, false ) . '> <span>با پیامک خبر بده</span></label>' : '' ) . self::text( 'note', 'توضیح برای کارکنان', $a['note'] );
		return $html . '<button class="btn is-main">ذخیره</button></form></section>';
	}

	/* ---------- salary ---------- */

	private static function v_salary( array $org ): void {
		$see = Orgs::can( $org, 'reports' );
		$now = Orgs::period();
		self::title( 'کسر از حقوق', $see ? self::export( $org, 'salary', $now, 0, 'فهرست کسر ' . Orgs::period_label( $now ) ) : '' );
		echo '<p class="hint">کارکنان می‌توانند بخشی از خرید را که اعتبارشان نمی‌رسد، در چند قسط از حقوق بپردازند. شما هر ماه جمع قسط‌ها را از حقوق کم و با صورت‌حساب پرداخت می‌کنید.</p>';
		$max = max( 1, (int) Orgs::limit( $org, 'parts' ) );
		self::facts( array( array( 'بدهی کل کارکنان', self::price( Org_Salary::debt( $org['id'] ) ), Orgs::limit( $org, 'salary_total' ) ? 'سقف ' . Util::price( Orgs::limit( $org, 'salary_total' ) ) : '' ), array( 'سقف هر نفر', self::price( Orgs::limit( $org, 'salary_person' ) ) ), array( 'حداکثر قسط', Util::num( $max ) ) ) );
		$wait = Org_Salary::waiting( $org['id'] );
		if ( $wait ) {
			echo '<section class="box"><h2>منتظر تأیید</h2><div class="scroll"><table><thead><tr><th>نام</th><th>تاریخ</th><th class="n">مبلغ</th><th>قسط</th><th></th></tr></thead><tbody>';
			foreach ( $wait as $w ) {
				echo '<tr><td>' . self::who( $org, $w['mobile'] ) . '</td><td>' . self::e( Util::date( Util::ts( $w['created_at'] ) ) ) . '</td><td class="n">' . self::price( $w['total'] ) . '</td><td>' . Util::num( $w['parts'] ) . self::sign_link( $org, (int) $w['order_id'] ) . '</td><td class="acts">' . ( Orgs::can( $org, 'approve' ) ? self::form( $org, 'decide' ) . '<input type="hidden" name="order" value="' . (int) $w['order_id'] . '"><button class="btn is-main" name="answer" value="yes">تأیید</button> <button class="btn is-bad" name="answer" value="no">رد</button></form>' : '' ) . '</td></tr>';
			}
			echo '</tbody></table></div></section>';
		}
		if ( $see ) {
			$by = array();
			foreach ( Org_Salary::dues( $org['id'], "d.status IN ('open','billed')" ) as $d ) {
				$by[ $d['period'] ][] = $d;
			}
			ksort( $by );
			echo '<section class="box"><h2>قسط‌ها به تفکیک ماه</h2>';
			if ( ! $by ) {
				echo '<p class="empty">قسطی در جریان نیست.</p>';
			}
			foreach ( $by as $p => $list ) {
				echo '<details' . ( $p <= $now ? ' open' : '' ) . '><summary>' . self::e( Orgs::period_label( $p ) ) . '<b>' . self::price( array_sum( array_column( $list, 'amount' ) ) ) . '</b></summary><div class="scroll"><table><tbody>';
				foreach ( $list as $d ) {
					echo '<tr><td>' . self::who( $org, $d['mobile'] ) . '</td><td>' . ( (int) $d['n'] ? 'قسط ' . Util::num( $d['n'] ) . ' از ' . Util::num( $d['parts'] ) : 'برگشت خرید' ) . ( $d['n'] < 2 ? self::sign_link( $org, (int) $d['order_id'] ) : '' ) . '</td><td><em class="tag">' . self::e( Org_Salary::STATUS[ $d['status'] ] ) . '</em></td><td class="n">' . self::price( $d['amount'] ) . '</td></tr>';
				}
				echo '</tbody></table></div></details>';
			}
			echo '</section>';
		}
		if ( Orgs::can( $org, 'salary' ) ) {
			echo '<section class="box"><h2>سقف هر نفر</h2><p class="hint">خالی = سقف پیش‌فرض (' . self::price( Orgs::limit( $org, 'salary_person' ) ) . '). صفر = اجازهٔ خرید از حقوق ندارد.</p>' . self::form( $org, 'caps', 'data-caps' ) . '<input type="hidden" name="caps"><div class="scroll is-tall"><table><thead><tr><th>نام</th><th>واحد</th><th class="n">بدهی</th><th class="n">سقف</th></tr></thead><tbody>';
			$debt = array();
			foreach ( Org_Salary::dues( $org['id'], "d.status IN ('wait','open','billed')" ) as $d ) {
				$debt[ $d['mobile'] ] = ( $debt[ $d['mobile'] ] ?? 0 ) + (float) $d['amount'];
			}
			foreach ( Orgs::members( $org, '', '', true ) as $m ) {
				$cap = (float) $m['salary_cap'];
				echo '<tr><td>' . self::e( Orgs::name( $m ) ) . '</td><td>' . self::e( $m['dept'] ?: '—' ) . '</td><td class="n">' . self::price( $debt[ $m['mobile'] ] ?? 0 ) . '</td><td class="n"><input class="cell" inputmode="numeric" data-money data-cap="' . esc_attr( $m['mobile'] ) . '" value="' . ( $cap >= 0 ? esc_attr( (string) (int) $cap ) : '' ) . '" aria-label="سقف ' . esc_attr( Orgs::name( $m ) ) . '"></td></tr>';
			}
			echo '</tbody></table></div><button class="btn is-main">ذخیرهٔ سقف‌ها</button></form></section>';
		}
	}

	/* ---------- reports ---------- */

	/** @return string[] months since the organization joined, newest first (two years at most) */
	private static function periods( array $org ): array {
		$out   = array();
		$first = Orgs::period( Util::ts( $org['created_at'] ) );
		for ( $i = 0; $i > -24; $i-- ) {
			$p     = Orgs::period( null, $i );
			$out[] = $p;
			if ( $p <= $first ) {
				break;
			}
		}
		return $out;
	}

	/** Spending of a month (or of all time) per person. @return array<string,array{used:float,orders:int}> */
	private static function spent( array $org, string $period ): array {
		[ $a, $b ] = '' !== $period ? Orgs::bounds( $period ) : array( 0, 0 );
		$out       = array();
		foreach ( Org_Credit::uses( $org, $a, $b ) as $u ) {
			$out[ $u['mobile'] ]           ??= array( 'used' => 0.0, 'orders' => 0 );
			$out[ $u['mobile'] ]['used']    += $u['amount'];
			$out[ $u['mobile'] ]['orders']  += $u['amount'] > 0 ? 1 : 0;
		}
		return $out;
	}

	private static function report( array $org, string $period, string $base, array $keep = array() ): void {
		$spent = self::spent( $org, $period );
		$have  = Org_Credit::people( $org );
		$names = self::names( $org );
		$used  = array_sum( array_column( $spent, 'used' ) );
		$live  = array_filter( $names, static fn( $m ) => (int) $m['active'] );
		$got   = array_filter( $live, static fn( $m ) => ( $have[ $m['mobile'] ]['given'] ?? 0 ) > 0 );
		$idle  = array_filter( $got, static fn( $m ) => ( $have[ $m['mobile'] ]['used'] ?? 0 ) <= 0.009 );
		echo '<form class="filter" method="get" action="' . esc_url( $base ) . '">';
		foreach ( $keep as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		echo '<select name="p" aria-label="ماه" data-submit><option value="">از ابتدا تا امروز</option>';
		foreach ( self::periods( $org ) as $p ) {
			echo '<option value="' . esc_attr( $p ) . '"' . selected( $p, $period, false ) . '>' . self::e( Orgs::period_label( $p ) ) . '</option>';
		}
		echo '</select><button class="btn">نمایش</button></form>';
		self::facts( array( array( 'مصرف', self::price( $used ) ), array( 'تعداد خرید', Util::num( array_sum( array_column( $spent, 'orders' ) ) ) ), array( 'خریدار', Util::num( count( array_filter( $spent, static fn( $s ) => $s['used'] > 0 ) ) ) . ' <small>از ' . Util::num( count( $live ) ) . ' نفر</small>' ), array( 'اعتبار گرفته و خرج نکرده', Util::num( count( $idle ) ) . ' <small>نفر</small>' ), array( 'نزد کارکنان', self::price( array_sum( array_column( $have, 'left' ) ) ) ) ) );
		$dept = array();
		foreach ( $spent as $m => $s ) {
			$d          = $names[ $m ]['dept'] ?? '';
			$dept[ $d ] = ( $dept[ $d ] ?? 0 ) + $s['used'];
		}
		arsort( $dept );
		if ( count( $dept ) > 1 ) {
			$top = max( 1, max( $dept ) );
			echo '<section class="box"><h2>مصرف هر واحد</h2><div class="rows">';
			foreach ( $dept as $d => $v ) {
				echo '<div><span>' . self::e( '' !== (string) $d ? $d : 'بدون واحد' ) . '</span><i><b style="width:' . esc_attr( (string) max( 0, round( $v / $top * 100 ) ) ) . '%"></b></i><em>' . self::price( $v ) . '</em></div>';
			}
			echo '</div></section>';
		}
		uasort( $live, static fn( $a, $b ) => ( $spent[ $b['mobile'] ]['used'] ?? 0 ) <=> ( $spent[ $a['mobile'] ]['used'] ?? 0 ) );
		echo '<section class="box is-flush"><h2>نفر به نفر</h2><div class="scroll"><table><thead><tr><th>نام</th><th>واحد</th><th class="n">خرید</th><th class="n">مصرف</th><th class="n">مانده</th></tr></thead><tbody>';
		foreach ( $live + array_diff_key( $names, $live ) as $m => $r ) {
			$s = $spent[ $m ] ?? array( 'used' => 0, 'orders' => 0 );
			if ( ! (int) $r['active'] && ! $s['orders'] ) {
				continue;
			}
			echo '<tr><td>' . self::who( $org, (string) $m ) . ( self::$masked ? '<small>' . self::phone( (string) $m ) . '</small>' : '' ) . ( (int) $r['active'] ? '' : ' <em class="tag">خارج شده</em>' ) . '</td><td>' . self::e( $r['dept'] ?: '—' ) . '</td><td class="n">' . Util::num( $s['orders'] ) . '</td><td class="n">' . self::price( $s['used'] ) . '</td><td class="n">' . self::price( $have[ $m ]['left'] ?? 0 ) . '</td></tr>';
		}
		echo '</tbody></table></div></section>';
	}

	private static function period_q(): string {
		return preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', Org_Panel::q( 'p' ) ) ? Org_Panel::q( 'p' ) : ( isset( $_GET['p'] ) ? '' : Orgs::period() ); // phpcs:ignore
	}

	private static function v_reports( array $org ): void {
		$p = self::period_q();
		self::title( 'گزارش مصرف', self::export( $org, 'report', $p ) );
		self::report( $org, $p, Org_Panel::url( $org ), array( 'v' => 'reports' ) + ( get_option( 'permalink_structure' ) ? array() : array( 'smartdeal_panel' => 1, 'smartdeal_org' => $org['slug'] ) ) );
		[ $a, $b ] = '' !== $p ? Orgs::bounds( $p ) : array( 0, 0 );
		echo '<section class="box"><h2>خریدها</h2>';
		self::uses( $org, array_slice( Org_Credit::uses( $org, $a, $b ), 0, 100 ) );
		echo '</section>';
	}

	/** Read-only page behind the report link: no login, no actions, phone numbers half hidden. @return never */
	public static function shared( array $org ): void {
		self::$masked = true;
		self::head( $org, 'گزارش مصرف', 'panel is-shared' );
		echo '<main id="main"><div class="shared">' . self::logo( $org ) . '<div><strong>' . self::e( $org['name'] ) . '</strong><span>گزارش اعتبار سازمانی، ' . self::e( get_bloginfo( 'name' ) ) . '</span></div></div>';
		self::title( 'گزارش مصرف' );
		self::report( $org, self::period_q(), Org_Panel::url( $org ), array( 'k' => $org['share'] ) + ( get_option( 'permalink_structure' ) ? array() : array( 'smartdeal_panel' => 1, 'smartdeal_org' => $org['slug'] ) ) );
		echo '<p class="hint">این صفحه فقط برای دیدن است. لینک آن را فقط به کسی بدهید که باید گزارش را ببیند.</p></main></body></html>';
		exit;
	}

	/* ---------- bills ---------- */

	private static function quote_tag( array $q ): string {
		return '<em class="tag' . ( 'paid' === $q['state'] ? ' is-paid' : ( in_array( $q['state'], array( 'expired', 'void' ), true ) ? ' is-late' : ' is-open' ) ) . '">' . self::e( Org_Quotes::STATUS[ $q['state'] ] ?? '' ) . '</em>';
	}

	private static function v_quotes( array $org ): void {
		self::title( 'پیش‌فاکتور', '<a class="btn is-main" href="' . esc_url( wc_get_page_permalink( 'shop' ) ) . '">رفتن به فروشگاه</a>' );
		$rows = Org_Quotes::all( $org['id'] );
		if ( ! $rows ) {
			echo '<section class="box start"><h2>اولین پیش‌فاکتور</h2><ol><li>کالاها را در فروشگاه به سبد خرید اضافه کنید.</li><li>در صفحهٔ سبد، «پیش‌فاکتور برای ' . self::e( $org['name'] ) . '» را بزنید.</li><li>همین‌جا چاپ کنید و با اعتبار سازمان یا آنلاین بپردازید.</li></ol><p class="hint">کارکنان هم می‌توانند سبدشان را بفرستند؛ برای تأیید شما اینجا می‌آید.</p></section>';
			return;
		}
		echo '<div class="box is-flush scroll"><table><thead><tr><th>شماره</th><th>تاریخ</th><th>درخواست‌دهنده</th><th class="n">مبلغ</th><th>وضعیت</th></tr></thead><tbody>';
		foreach ( $rows as $q ) {
			echo '<tr><td><a href="' . esc_url( Org_Panel::url( $org, 'quote', array( 'id' => $q['id'] ) ) ) . '"><bdi dir="ltr">' . self::e( $q['number'] ) . '</bdi></a></td><td>' . self::e( Util::date( Util::ts( $q['created_at'] ) ) ) . '</td><td>' . self::e( $q['data']['by'] ?? '' ) . '</td><td class="n"><b>' . self::price( $q['total'] ) . '</b></td><td>' . self::quote_tag( $q ) . ( 'open' === $q['state'] ? '<small>تا ' . self::e( Util::date( Util::ts( $q['valid_until'] ) ) ) . '</small>' : '' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function quote_lines( array $q ): void {
		$d = $q['data'];
		echo '<table><thead><tr><th>کالا</th><th class="n">تعداد</th><th class="n">قیمت واحد</th><th class="n">جمع</th></tr></thead><tbody>';
		$tax = 0.0;
		foreach ( $d['items'] as $i ) {
			$tax += $i['tax'];
			echo '<tr><td>' . self::e( $i['name'] ) . '</td><td class="n">' . Util::num( $i['qty'] ) . '</td><td class="n">' . self::price( $i['total'] / max( 0.001, $i['qty'] ) ) . ( $i['subtotal'] > $i['total'] + 0.01 ? '<small><del>' . self::price( $i['subtotal'] / max( 0.001, $i['qty'] ) ) . '</del></small>' : '' ) . '</td><td class="n">' . self::price( $i['total'] ) . '</td></tr>';
		}
		foreach ( $d['ship'] as $s ) {
			$tax += array_sum( $s['taxes'] );
			echo '<tr><td colspan="3">' . self::e( $s['label'] ) . '</td><td class="n">' . self::price( $s['cost'] ) . '</td></tr>';
		}
		foreach ( $d['fees'] as $f ) {
			$tax += array_sum( array_filter( $f['taxes'], 'is_numeric' ) );
			echo '<tr><td colspan="3">' . self::e( $f['name'] ) . '</td><td class="n">' . self::price( $f['total'] ) . '</td></tr>';
		}
		echo ( $tax > 0 ? '<tr><td colspan="3">مالیات بر ارزش افزوده</td><td class="n">' . self::price( $tax ) . '</td></tr>' : '' ) . '<tr class="is-total"><td colspan="3"><b>قابل پرداخت</b></td><td class="n"><b>' . self::price( $q['total'] ) . '</b></td></tr></tbody></table>';
	}

	private static function v_quote( array $org ): void {
		$q = Org_Panel::quote( $org, absint( Org_Panel::q( 'id' ) ) );
		if ( ! $q ) {
			self::title( 'پیش‌فاکتور' );
			echo '<p class="empty">این پیش‌فاکتور پیدا نشد.</p>';
			return;
		}
		$id  = '<input type="hidden" name="id" value="' . $q['id'] . '">';
		$can = Orgs::can( $org, 'quote' );
		self::title( 'پیش‌فاکتور ' . $q['number'], 'ask' !== $q['status'] ? '<a class="btn" target="_blank" href="' . esc_url( Org_Panel::url( $org, 'quoteprint', array( 'id' => $q['id'] ) ) ) . '">چاپ</a>' : '' );
		echo '<p>' . self::quote_tag( $q ) . ' ' . self::e( ( $q['data']['by'] ?? '' ) . '، ' . Util::date( Util::ts( $q['created_at'] ) ) . ( $q['valid_until'] ? '؛ قیمت‌ها تا ' . Util::date( Util::ts( $q['valid_until'] ) ) . ' اعتبار دارد' : '' ) ) . '</p><div class="box is-flush scroll">';
		self::quote_lines( $q );
		echo '</div>';
		if ( ! $can ) {
			echo 'ask' === $q['state'] ? '<p class="hint">منتظر تأیید مدیر سازمان است.</p>' : '';
			return;
		}
		$void = self::form( $org, 'quote_void', 'data-sure="این پیش‌فاکتور لغو شود؟"' ) . $id . '<button class="btn is-bad">لغو</button></form>';
		if ( 'ask' === $q['state'] ) {
			echo '<div class="acts">' . self::form( $org, 'quote_ok' ) . $id . '<button class="btn is-main">تأیید و صدور پیش‌فاکتور</button></form>' . $void . '</div>';
		} elseif ( 'open' === $q['state'] ) {
			$have = Org_Credit::balance( $org['id'] );
			echo '<div class="acts">' . ( Wallet::own() ? self::form( $org, 'quote_credit', 'data-sure="' . esc_attr( Util::price( $q['total'] ) . ' از اعتبار سازمان کم می‌شود. پرداخت شود؟' ) . '"' ) . $id . '<button class="btn is-main"' . ( $have + 0.01 < $q['total'] ? ' disabled' : '' ) . '>پرداخت از اعتبار سازمان</button></form>' : '' ) . self::form( $org, 'quote_online' ) . $id . '<button class="btn">پرداخت آنلاین</button></form>' . $void . '</div>' . ( Wallet::own() ? '<p class="hint">اعتبار آمادهٔ سازمان: ' . self::price( $have ) . ( $have + 0.01 < $q['total'] ? '؛ ' . self::price( $q['total'] - $have ) . ' کم دارید.' : '' ) . '</p>' : '' );
		} elseif ( in_array( $q['state'], array( 'expired', 'void', 'paid' ), true ) ) {
			echo '<div class="acts">' . self::form( $org, 'quote_cart' ) . $id . '<button class="btn is-main">همین کالاها در سبد، با قیمت امروز</button></form></div>' . ( 'paid' === $q['state'] && $q['order_id'] ? '<p class="hint">سفارش ' . self::e( Util::fa( '#' . $q['order_id'] ) ) . '</p>' : '' );
		}
	}

	/** Our own page when the invoice plugin is not there. @return never */
	public static function quote_paper( array $org, array $q ): void {
		$i = $q['data']['info'];
		self::head( $org, 'پیش‌فاکتور ' . $q['number'], 'paper' );
		echo '<main><button class="btn is-main noprint" type="button" data-print>چاپ</button><header class="top"><div><h1>پیش‌فاکتور</h1><p>' . self::e( get_bloginfo( 'name' ) ) . '</p></div><div class="paper__no"><bdi dir="ltr">' . self::e( $q['number'] ) . '</bdi><span>تاریخ ' . self::e( Util::date( Util::ts( $q['created_at'] ) ) ) . '</span><span>اعتبار تا ' . self::e( Util::date( Util::ts( $q['valid_until'] ) ) ) . '</span></div></header><p><b>' . self::e( $i['legal'] ?: $i['name'] ) . '</b>' . self::e( ( $i['national_id'] ? ' · شناسهٔ ملی ' . Util::fa( $i['national_id'] ) : '' ) . ( $i['economic'] ? ' · کد اقتصادی ' . Util::fa( $i['economic'] ) : '' ) . ( $i['address'] ? ' · ' . $i['address'] : '' ) ) . '</p>';
		self::quote_lines( $q );
		echo '</main></body></html>';
		exit;
	}

	private static function v_bills( array $org ): void {
		$rows = Org_Bills::all( $org['id'] );
		$d    = Org_Bills::draft( $org, Orgs::period() );
		self::title( 'صورت‌حساب' );
		self::facts( array( array( 'پرداخت‌نشده', self::price( Org_Bills::unpaid( $org['id'] ) ) ), array( 'صورت‌حساب بعدی تا امروز', self::price( max( 0, $d['credit'] + $d['salary'] ) ), 'پایان ' . Orgs::period_label( Orgs::period() ) . ' صادر می‌شود' ) ) );
		$rows = array_filter( $rows, static fn( $b ) => 'void' !== $b['status'] );
		if ( ! $rows ) {
			echo '<p class="empty">هنوز صورت‌حسابی صادر نشده است.</p>';
			return;
		}
		echo '<div class="box is-flush scroll"><table><thead><tr><th>ماه</th><th>شماره</th><th class="n">مصرف کارکنان</th><th class="n">قابل پرداخت</th><th>وضعیت</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $b ) {
			echo '<tr><td><a href="' . esc_url( Org_Panel::url( $org, 'bill', array( 'id' => $b['id'] ) ) ) . '">' . self::e( Orgs::period_label( $b['period'] ) ) . '</a></td><td><bdi dir="ltr">' . self::e( $b['number'] ) . '</bdi></td><td class="n">' . self::price( $b['data']['used'] ?? 0 ) . '</td><td class="n"><b>' . self::price( $b['total'] ) . '</b></td><td>' . self::bill_tag( $b ) . '</td><td class="acts">' . self::pay( $org, $b ) . '<a class="btn" target="_blank" href="' . esc_url( Org_Panel::url( $org, 'print', array( 'id' => $b['id'] ) ) ) . '">چاپ</a></td></tr>';
		}
		echo '</tbody></table></div>';
	}

	public static function bill_tag( array $b ): string {
		return '<em class="tag is-' . esc_attr( $b['late'] ? 'late' : $b['status'] ) . '">' . self::e( $b['late'] ? 'سررسید گذشته' : Org_Bills::STATUS[ $b['status'] ] ) . '</em>';
	}

	private static function pay( array $org, array $b ): string {
		return 'open' === $b['status'] && 'view' !== get_user_meta( get_current_user_id(), Orgs::LEVEL, true ) ? self::form( $org, 'pay' ) . '<input type="hidden" name="id" value="' . (int) $b['id'] . '"><button class="btn is-main">پرداخت آنلاین</button></form>' : '';
	}

	private static function v_bill( array $org ): void {
		$b = Org_Bills::get( absint( Org_Panel::q( 'id' ) ) );
		if ( ! $b || (int) $b['org_id'] !== $org['id'] || 'void' === $b['status'] ) {
			self::title( 'صورت‌حساب' );
			echo '<p class="empty">این صورت‌حساب پیدا نشد.</p>';
			return;
		}
		self::title( 'صورت‌حساب ' . Orgs::period_label( $b['period'] ), self::pay( $org, $b ) . '<a class="btn" target="_blank" href="' . esc_url( Org_Panel::url( $org, 'print', array( 'id' => $b['id'] ) ) ) . '">چاپ</a>' . ( '' !== $b['doc_id'] ? '<a class="btn" target="_blank" href="' . esc_url( Org_Panel::url( $org, 'print', array( 'id' => $b['id'], 'detail' => 1 ) ) ) . '">چاپ با ریز افراد</a>' : '' ) . self::export( $org, 'bill', '', (int) $b['id'] ) );
		echo '<p class="hint"><bdi dir="ltr">' . self::e( $b['number'] ) . '</bdi> · ' . self::bill_tag( $b ) . ( 'open' === $b['status'] ? ' · مهلت ' . self::e( Util::date( Util::ts( $b['due_at'] ) ) ) : '' ) . ( $b['paid_at'] ? ' · پرداخت ' . self::e( Util::date( Util::ts( $b['paid_at'] ) ) . '، ' . $b['paid_note'] ) : '' ) . '</p>';
		self::bill_body( $b );
	}

	private static function bill_body( array $b ): void {
		$d = $b['data'];
		self::facts( array( array( 'قابل پرداخت', self::price( $b['total'] ) ), array( 'use' === $d['mode'] ? 'اعتبار مصرف‌شده به حساب' : 'اعتبار خریداری‌شده به حساب', self::price( $b['credit_amount'] ) ), array( 'اقساط کسر از حقوق', self::price( $b['salary_amount'] ) ), array( 'مصرف کارکنان در ماه', self::price( $d['used'] ) ) ) );
		echo '<section class="box is-flush"><h2>ریز افراد</h2><div class="scroll"><table><thead><tr><th>نام</th><th>کد پرسنلی</th><th>واحد</th><th class="n">خرید</th><th class="n">مصرف اعتبار</th><th class="n">کسر از حقوق</th></tr></thead><tbody>';
		foreach ( $d['people'] as $p ) {
			echo '<tr><td>' . self::e( $p['name'] ) . '</td><td>' . self::e( Util::fa( $p['code'] ?: '—' ) ) . '</td><td>' . self::e( $p['dept'] ?: '—' ) . '</td><td class="n">' . Util::num( $p['orders'] ) . '</td><td class="n">' . self::price( $p['used'] ) . '</td><td class="n">' . self::price( $p['salary'] ) . '</td></tr>';
		}
		echo '</tbody><tfoot><tr><th colspan="4">جمع</th><th class="n">' . self::price( $d['used'] ) . '</th><th class="n">' . self::price( $d['salary'] ) . '</th></tr></tfoot></table></div></section>';
	}

	/** Our own printable statement: used without the invoice plugin, and for the per-person appendix. @return never */
	public static function paper( array $org, array $b ): void {
		$i = $b['data']['info'];
		self::head( $org, 'صورت‌حساب ' . Orgs::period_label( $b['period'] ), 'paper' );
		echo '<main><button class="btn is-main noprint" type="button" data-print>چاپ</button><header class="top"><div><h1>صورت‌حساب ' . self::e( Orgs::period_label( $b['period'] ) ) . '</h1><p>' . self::e( get_bloginfo( 'name' ) ) . '</p></div><div class="paper__no"><bdi dir="ltr">' . self::e( $b['number'] ) . '</bdi><span>تاریخ ' . self::e( Util::date( Util::ts( $b['created_at'] ) ) ) . '</span>' . ( 'open' === $b['status'] ? '<span>مهلت ' . self::e( Util::date( Util::ts( $b['due_at'] ) ) ) . '</span>' : '' ) . '</div></header><p><b>' . self::e( $i['legal'] ?: $i['name'] ) . '</b>' . self::e( ( $i['national_id'] ? ' · شناسهٔ ملی ' . Util::fa( $i['national_id'] ) : '' ) . ( $i['economic'] ? ' · کد اقتصادی ' . Util::fa( $i['economic'] ) : '' ) . ( $i['phone'] ? ' · تلفن ' . Util::fa( $i['phone'] ) : '' ) ) . '<br>' . self::e( $i['address'] . ( $i['postcode'] ? ' · کد پستی ' . Util::fa( $i['postcode'] ) : '' ) ) . '</p>';
		self::bill_body( $b );
		echo '</main></body></html>';
		exit;
	}

	/* ---------- organization ---------- */

	private static function sign_link( array $org, int $order ): string {
		return Consent::of_order( $order ) ? '<small><a target="_blank" href="' . esc_url( Org_Panel::url( $org, 'consent', array( 'id' => $order ) ) ) . '">رضایت‌نامه</a></small>' : '';
	}

	/** Signed consent on paper; the caller has checked who may see it. @return never */
	public static function consent( ?array $org, array $c ): void {
		self::head( $org, 'رضایت‌نامهٔ کسر از حقوق', 'paper' );
		echo '<main><button class="btn is-main noprint" type="button" data-print>چاپ</button><header class="top"><div><h1>رضایت‌نامهٔ کسر از حقوق</h1><p>' . self::e( $org ? ( $org['info']['legal'] ?: $org['name'] ) : '' ) . '</p></div><div class="paper__no"><span>سفارش ' . self::e( Util::fa( (string) $c['order_id'] ) ) . '</span><span>' . self::e( Util::date( Util::ts( $c['created_at'] ), true ) ) . '</span></div></header>';
		if ( ! $c['whole'] ) {
			echo '<p class="note is-bad">محتوای این رضایت‌نامه بعد از ثبت تغییر کرده یا کلیدهای امنیتی سایت عوض شده است و اعتبار آن تأیید نمی‌شود.</p>';
		}
		echo '<p class="words">' . nl2br( self::e( $c['words'] ) ) . '</p><dl class="proof">';
		foreach ( array( 'نام' => $c['name'], 'شماره موبایل' => Util::fa( $c['mobile'] ), 'مبلغ' => Util::price( $c['amount'] ), 'تعداد قسط' => Util::num( $c['parts'] ), 'روش تأیید' => 'sms' === $c['method'] ? 'کد یک‌بارمصرف پیامک‌شده به همین شماره' : 'پذیرش در صفحهٔ پرداخت، پس از ورود به حساب', 'زمان' => Util::date( Util::ts( $c['created_at'] ), true ), 'نشانی اینترنتی (IP)' => $c['ip'], 'کد پیگیری' => $c['seal'] ) as $k => $v ) {
			echo '<div><dt>' . self::e( $k ) . '</dt><dd>' . ( preg_match( '/^[\x20-\x7E]+$/', $v ) ? '<code dir="ltr">' . self::e( $v ) . '</code>' : self::e( $v ) ) . '</dd></div>';
		}
		echo '</dl><div class="signs"><span>امضای کارمند</span><span>مهر و امضای سازمان</span></div></main></body></html>';
		exit;
	}

	private static function v_info( array $org ): void {
		self::title( 'سازمان' );
		$i    = $org['info'];
		$edit = Orgs::can( $org, 'info' );
		$ro   = $edit ? '' : 'readonly';
		echo '<div class="two"><section class="box"><h2>مشخصات برای صورت‌حساب</h2>' . self::form( $org, 'info' ) . self::text( 'info[legal]', 'نام ثبتی', $i['legal'], $ro . ' placeholder="' . esc_attr( $org['name'] ) . '"' ) . '<div class="pair">' . self::text( 'info[national_id]', 'شناسهٔ ملی', $i['national_id'], $ro . ' dir="ltr" inputmode="numeric"' ) . self::text( 'info[economic]', 'کد اقتصادی', $i['economic'], $ro . ' dir="ltr" inputmode="numeric"' ) . self::text( 'info[phone]', 'تلفن', $i['phone'], $ro . ' dir="ltr" inputmode="tel"' ) . self::text( 'info[postcode]', 'کد پستی', $i['postcode'], $ro . ' dir="ltr" inputmode="numeric"' ) . '</div>' . self::text( 'info[address]', 'نشانی', $i['address'], $ro ) . ( $edit ? '<button class="btn is-main">ذخیره</button>' : '' ) . '</form></section><section class="box"><h2>دسترسی‌ها و سقف‌ها</h2><dl class="kv">';
		foreach ( Orgs::LIMITS as $k => $l ) {
			$v = Orgs::limit( $org, $k );
			if ( $v > 0 && ( $org['config']['salary_on'] || ! in_array( $k, array( 'salary_person', 'salary_total', 'salary_order', 'parts' ), true ) ) ) {
				echo '<div><dt>' . self::e( $l[0] ) . '</dt><dd>' . ( 'm' === $l[1] ? self::price( $v ) : Util::num( $v ) ) . '</dd></div>';
			}
		}
		echo '</dl><ul class="can">';
		foreach ( Orgs::PERMS as $g ) {
			foreach ( $g as $k => $label ) {
				if ( Orgs::can( $org, $k ) ) {
					echo '<li>' . self::e( $label ) . '</li>';
				}
			}
		}
		echo '</ul><p class="hint">برای تغییر سقف‌ها و دسترسی‌ها با فروشگاه هماهنگ کنید.</p></section></div><section class="box"><h2>کارهای اخیر</h2><ul class="log">';
		foreach ( Orgs_Log::rows( $org['id'], 30 ) as $r ) {
			echo '<li><span>' . self::e( $r['text'] ) . '</span><small>' . self::e( $r['who'] . ' · ' . $r['when'] ) . '</small></li>';
		}
		echo '</ul></section>';
	}

	/* ---------- spreadsheets ---------- */

	/** @return array<int,array> */
	public static function sheet( array $org, string $what, string $period, int $id ): array {
		$have = Org_Credit::people( $org );
		$rows = array();
		switch ( $what ) {
			case 'people':
			case 'report':
				$spent  = self::spent( $org, 'report' === $what ? $period : '' );
				$rows[] = array( 'نام', 'نام خانوادگی', 'موبایل', 'کد پرسنلی', 'واحد', 'تعداد خرید', 'report' === $what && '' !== $period ? 'مصرف ' . Orgs::period_label( $period ) : 'مصرف', 'جمع گرفته', 'مانده' );
				foreach ( self::names( $org ) as $m => $r ) {
					$s = $spent[ $m ] ?? array( 'used' => 0, 'orders' => 0 );
					if ( (int) $r['active'] || $s['orders'] ) {
						$rows[] = array( $r['name'], $r['last_name'], (string) $m, $r['code'], $r['dept'], (int) $s['orders'], (float) $s['used'], (float) ( $have[ $m ]['given'] ?? 0 ), (float) ( $have[ $m ]['left'] ?? 0 ) );
					}
				}
				break;
			case 'salary':
				$sum = array();
				foreach ( Org_Salary::dues( $org['id'], "d.status IN ('open','billed','paid')" ) as $d ) {
					if ( $d['period'] === $period || ( $d['period'] < $period && 'open' === $d['status'] ) ) {
						$sum[ $d['mobile'] ] = ( $sum[ $d['mobile'] ] ?? 0 ) + (float) $d['amount'];
					}
				}
				$rows[] = array( 'کد پرسنلی', 'نام', 'نام خانوادگی', 'موبایل', 'واحد', 'مبلغ کسر از حقوق ' . Orgs::period_label( $period ?: Orgs::period() ) );
				foreach ( $sum as $m => $v ) {
					$r      = self::names( $org )[ $m ] ?? array( 'code' => '', 'name' => '', 'last_name' => '', 'dept' => '' );
					$rows[] = array( $r['code'], $r['name'], $r['last_name'], (string) $m, $r['dept'], $v );
				}
				break;
			case 'bill':
				$b = Org_Bills::get( $id );
				if ( ! $b || (int) $b['org_id'] !== $org['id'] ) {
					return array();
				}
				$rows[] = array( 'نام', 'کد پرسنلی', 'واحد', 'تعداد خرید', 'مصرف اعتبار', 'کسر از حقوق' );
				foreach ( $b['data']['people'] as $p ) {
					$rows[] = array( $p['name'], $p['code'], $p['dept'], (int) $p['orders'], (float) $p['used'], (float) $p['salary'] );
				}
				$rows[] = array( 'جمع', '', '', '', (float) $b['data']['used'], (float) $b['data']['salary'] );
				break;
		}
		return $rows;
	}
}
