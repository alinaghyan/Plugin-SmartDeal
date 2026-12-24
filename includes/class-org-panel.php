<?php
/**
 * The organization's own panel at /org-panel/: a full page of its own, outside the theme and wp-admin.
 *
 * Who gets in: accounts with the role «مدیر سازمان» (their own organization only), the shop's managers, and,
 * read-only, whoever holds the organization's report link while the shop keeps it switched on.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Org_Panel {
	private const PATH = 'org-panel';

	public static function init(): void {
		add_action( 'init', array( self::class, 'rewrite' ) );
		add_filter( 'query_vars', static fn( $v ) => array_merge( (array) $v, array( 'smartdeal_panel', 'smartdeal_org' ) ) );
		add_action( 'template_redirect', array( self::class, 'serve' ), 0 );
		add_action( 'template_redirect', array( self::class, 'after_otp' ), 1 );
		add_filter( 'login_redirect', array( self::class, 'login_redirect' ), 50, 3 );
		add_filter( 'woocommerce_login_redirect', static fn( $to, $user ) => self::login_redirect( $to, '', $user ), 50, 2 );
		add_filter( 'woocommerce_account_menu_items', array( self::class, 'menu' ), 12 );
		add_filter( 'woocommerce_get_endpoint_url', static fn( $url, $e ) => 'smartdeal-panel' === $e ? self::url() : $url, 10, 2 );
	}

	public static function rewrite(): void {
		add_rewrite_rule( '^' . self::PATH . '/([a-z0-9]{6,20})/?$', 'index.php?smartdeal_panel=1&smartdeal_org=$matches[1]', 'top' );
		add_rewrite_rule( '^' . self::PATH . '/?$', 'index.php?smartdeal_panel=1', 'top' );
	}

	public static function url( ?array $org = null, string $view = '', array $args = array() ): string {
		$args = ( '' !== $view && 'home' !== $view ? array( 'v' => $view ) : array() ) + $args;
		if ( get_option( 'permalink_structure' ) ) {
			$url = home_url( '/' . self::PATH . '/' . ( $org ? $org['slug'] . '/' : '' ) );
		} else {
			$url = add_query_arg( array_filter( array( 'smartdeal_panel' => 1, 'smartdeal_org' => $org['slug'] ?? '' ) ), home_url( '/' ) );
		}
		return add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $args ) ), $url );
	}

	public static function share_url( array $org ): string {
		return self::url( $org, '', array( 'k' => $org['share'] ) );
	}

	public static function login_redirect( $to, $asked = '', $user = null ) {
		return $user instanceof \WP_User && Orgs::on() && Orgs::of_manager( $user->ID ) ? self::url( Orgs::of_manager( $user->ID ) ) : $to;
	}

	public static function menu( $items ) {
		return Orgs::on() && Orgs::of_manager( get_current_user_id() ) ? array( 'smartdeal-panel' => 'پنل سازمانی' ) + (array) $items : $items;
	}

	/** SMS login happens on the account page; bring the manager back here afterwards. */
	public static function after_otp(): void {
		if ( ! Orgs::on() || ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
			return;
		}
		if ( isset( $_GET['org_panel'] ) && ! is_user_logged_in() ) { // phpcs:ignore
			setcookie( 'smartdeal_panel', 'join' === $_GET['org_panel'] ? 'join' : '1', // phpcs:ignore
				 time() + 15 * MINUTE_IN_SECONDS, COOKIEPATH ?: '/', COOKIE_DOMAIN, is_ssl(), true );
		} elseif ( isset( $_COOKIE['smartdeal_panel'] ) && is_user_logged_in() ) {
			setcookie( 'smartdeal_panel', '', time() - 3600, COOKIEPATH ?: '/', COOKIE_DOMAIN, is_ssl(), true );
			$org = Orgs::of_manager( get_current_user_id() );
			if ( $org || ( 'join' === $_COOKIE['smartdeal_panel'] && Org_Signup::open() ) ) {
				wp_safe_redirect( $org ? self::url( $org ) : Org_Signup::url() );
				exit;
			}
		}
	}

	public static function q( string $key, string $default = '' ): string {
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : $default; // phpcs:ignore
	}

	/* ---------- entry ---------- */

	public static function serve(): void {
		if ( ! get_query_var( 'smartdeal_panel' ) ) {
			return;
		}
		if ( ! Orgs::on() ) {
			wp_die( 'پنل سازمانی این فروشگاه فعال نیست.', 'پنل سازمانی', array( 'response' => 404 ) );
		}
		defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true );
		nocache_headers();
		status_header( 200 );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( 'Referrer-Policy: same-origin' );
		$asked = Orgs::by_slug( sanitize_key( (string) get_query_var( 'smartdeal_org' ) ) );
		$token = self::q( 'k' );
		if ( '' !== $token ) {
			$ok = $asked && 'active' === $asked['status'] && '' !== $asked['share'] && hash_equals( $asked['share'], $token ) && ( ! $asked['share_until'] || Util::ts( $asked['share_until'] ) > time() );
			if ( ! $ok ) {
				Org_View::message( null, 'این لینک دیگر کار نمی‌کند', 'لینک گزارش تغییر کرده یا مدتش تمام شده است. لینک تازه را از فروشگاه بگیرید.', 410 );
			}
			Org_View::shared( $asked );
		}
		$uid = get_current_user_id();
		if ( ! $asked && ! Orgs::of_manager( $uid ) && Org_Signup::open() && ( 'join' === self::q( 'v' ) || ( $uid && ! Org_Signup::is_staff( $uid ) ) ) ) {
			self::join();
		}
		if ( ! $uid ) {
			Org_View::login( $asked );
		}
		$mine = Orgs::of_manager( $uid );
		$org  = $asked && user_can( $uid, Plugin::CAP_SETTINGS ) ? $asked : $mine;
		if ( ! $org || ( $asked && $asked['id'] !== $org['id'] ) ) {
			Org_View::message( null, 'این حساب به پنل دسترسی ندارد', 'با حسابی که فروشگاه برای سازمان شما ساخته است وارد شوید.', 403, true );
		}
		if ( 'active' !== $org['status'] ) {
			Org_View::message( $org, 'پنل موقتاً بسته است', 'فروشگاه دسترسی این سازمان را متوقف کرده است. برای پیگیری با فروشگاه تماس بگیرید.', 403, true );
		}
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			self::handle( $org );
		}
		if ( 'print' === self::q( 'v' ) ) {
			self::print_bill( $org );
		}
		if ( 'quoteprint' === self::q( 'v' ) ) {
			$q = self::quote( $org, absint( self::q( 'id' ) ) );
			if ( ! $q || 'ask' === $q['status'] ) {
				Org_View::message( $org, 'پیش‌فاکتور هنوز صادر نشده است', 'بعد از تأیید مدیر سازمان می‌توانید چاپش کنید.', 404 );
			}
			$html = Org_Quotes::studio_html( $q );
			if ( '' === $html ) {
				Org_View::quote_paper( $org, $q );
			}
			echo $html; // phpcs:ignore -- escaped inside the invoice plugin's renderer.
			exit;
		}
		if ( 'consent' === self::q( 'v' ) ) {
			$c = Consent::of_order( absint( self::q( 'id' ) ) );
			if ( ! $c || (int) $c['org_id'] !== $org['id'] || ! ( Orgs::can( $org, 'reports' ) || Orgs::can( $org, 'approve' ) ) ) {
				Org_View::message( $org, 'رضایت‌نامه پیدا نشد', 'این خرید پیش از فعال شدن رضایت‌نامه ثبت شده یا مال سازمان دیگری است.', 404 );
			}
			Org_View::consent( $org, $c );
		}
		Org_View::page( $org, sanitize_key( self::q( 'v', 'home' ) ) );
	}

	/** Registration of an organization; an account without a panel also lands here. @return never */
	private static function join(): void {
		$err = '';
		$old = array();
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			$in  = wp_unslash( $_POST ); // phpcs:ignore
			$old = Org_Signup::clean( $in );
			if ( ! wp_verify_nonce( sanitize_key( $in['_n'] ?? '' ), 'smartdeal_join' ) ) {
				$err = 'صفحه قدیمی شده بود؛ دوباره بفرستید.';
			} elseif ( ! empty( $in['website'] ) ) { // Hidden from people; robots fill it.
				$err = 'ارسال نشد. دوباره امتحان کنید.';
			} else {
				$org = Org_Signup::submit( $in );
				if ( ! is_wp_error( $org ) ) {
					if ( $org ) {
						self::flash( 'پنل سازمان شما آماده است. از «کارکنان» شروع کنید یا اعتبار بخرید.' );
					}
					wp_safe_redirect( $org ? self::url( Orgs::get( $org ) ) : Org_Signup::url() );
					exit;
				}
				$err = $org->get_error_message();
			}
		}
		Org_View::join( $old, $err );
	}

	public static function quote( array $org, int $id ): ?array {
		$q = Org_Quotes::get( $id );
		return $q && $q['org_id'] === $org['id'] && ! empty( $org['config']['perms']['quote'] ) ? $q : null;
	}

	private static function do_quote_ok( array $org, array $in ): array {
		$q  = self::quote( $org, absint( $in['id'] ?? 0 ) );
		$ok = $q && Org_Quotes::approve( $org, $q['id'], get_current_user_id() );
		return array( 'quote', array( 'id' => $q['id'] ?? 0 ), $ok ? 'پیش‌فاکتور صادر شد. حالا می‌توانید بپردازید.' : new \WP_Error( 'org', 'این درخواست دیگر منتظر تأیید نیست.' ) );
	}

	private static function do_quote_void( array $org, array $in ): array {
		$q = self::quote( $org, absint( $in['id'] ?? 0 ) );
		return array( 'quotes', array(), $q && Org_Quotes::void( $org, $q['id'] ) ? 'لغو شد.' : new \WP_Error( 'org', 'این پیش‌فاکتور قابل لغو نیست.' ) );
	}

	private static function do_quote_online( array $org, array $in ) {
		$q   = self::quote( $org, absint( $in['id'] ?? 0 ) );
		$url = $q ? Org_Quotes::pay_online( $org, $q, get_current_user_id() ) : new \WP_Error( 'org', 'پیش‌فاکتور پیدا نشد.' );
		return is_wp_error( $url ) ? array( 'quote', array( 'id' => $q['id'] ?? 0 ), $url ) : $url;
	}

	private static function do_quote_credit( array $org, array $in ): array {
		$q  = self::quote( $org, absint( $in['id'] ?? 0 ) );
		$ok = $q ? Org_Quotes::pay_credit( $org, $q, get_current_user_id() ) : new \WP_Error( 'org', 'پیش‌فاکتور پیدا نشد.' );
		return array( 'quote', array( 'id' => $q['id'] ?? 0 ), is_wp_error( $ok ) ? $ok : 'با اعتبار سازمان پرداخت شد و سفارش ثبت شد.' );
	}

	private static function do_quote_cart( array $org, array $in ) {
		$q = self::quote( $org, absint( $in['id'] ?? 0 ) );
		if ( $q && ! WC()->cart ) {
			wc_load_cart();
		}
		return $q && Org_Quotes::to_cart( $q ) ? wc_get_cart_url() : array( 'quote', array( 'id' => $q['id'] ?? 0 ), new \WP_Error( 'org', 'هیچ‌کدام از این کالاها الان موجود نیست.' ) );
	}

	private static function print_bill( array $org ): void {
		$b = Org_Bills::get( absint( self::q( 'id' ) ) );
		if ( ! $b || (int) $b['org_id'] !== $org['id'] || ! Orgs::can( $org, 'bills' ) ) {
			Org_View::message( $org, 'صورت‌حساب پیدا نشد', '', 404 );
		}
		$html = '' === self::q( 'detail' ) ? Org_Bills::studio_html( $b ) : '';
		if ( '' === $html ) {
			Org_View::paper( $org, $b );
		}
		echo $html; // phpcs:ignore -- escaped inside the invoice plugin's renderer.
		exit;
	}

	/* ---------- messages ---------- */

	private static function flash( string $text, string $type = 'ok' ): void {
		set_transient( 'smartdeal_panel_' . get_current_user_id(), array( $type, $text ), 120 );
	}

	public static function flashed(): array {
		$key = 'smartdeal_panel_' . get_current_user_id();
		$f   = get_transient( $key );
		delete_transient( $key );
		return is_array( $f ) ? $f : array();
	}

	/* ---------- actions ---------- */

	/** action => permission it needs */
	private const ACTIONS = array( 'member_save' => 'members', 'member_remove' => 'members', 'import_file' => 'import', 'import_run' => 'import', 'sample' => 'import', 'buy' => 'buy', 'ask' => 'account', 'give' => 'give', 'take' => 'take', 'auto' => 'auto', 'caps' => 'salary', 'decide' => 'approve', 'pay' => 'bills', 'info' => 'info', 'quote_ok' => 'quote', 'quote_void' => 'quote', 'quote_online' => 'quote', 'quote_credit' => 'quote', 'quote_cart' => 'quote', 'export' => 'export' );

	private static function handle( array $org ): void {
		$in = wp_unslash( $_POST ); // phpcs:ignore
		$do = sanitize_key( $in['do'] ?? '' );
		if ( ! isset( self::ACTIONS[ $do ] ) || ! wp_verify_nonce( sanitize_key( $in['_n'] ?? '' ), 'smartdeal_panel_' . $org['id'] ) ) {
			self::flash( 'صفحه قدیمی شده بود؛ دوباره امتحان کنید.', 'bad' );
			wp_safe_redirect( self::url( $org ) );
			exit;
		}
		if ( ! Orgs::can( $org, self::ACTIONS[ $do ] ) ) {
			Org_View::message( $org, 'اجازهٔ این کار را ندارید', 'فروشگاه این دسترسی را برای شما روشن نکرده است.', 403 );
		}
		$r = self::{'do_' . $do}( $org, $in );
		// [view, args, message|WP_Error] or an address to go to.
		if ( is_string( $r ) ) {
			wp_redirect( $r ); // phpcs:ignore -- our own checkout or panel address.
			exit;
		}
		[ $view, $args, $msg ] = $r;
		self::flash( is_wp_error( $msg ) ? $msg->get_error_message() : $msg, is_wp_error( $msg ) ? 'bad' : 'ok' );
		wp_safe_redirect( self::url( $org, $view, $args ) );
		exit;
	}

	private static function s( array $in, string $key, int $max = 190 ): string {
		return mb_substr( trim( Util::text( sanitize_text_field( is_scalar( $in[ $key ] ?? '' ) ? (string) ( $in[ $key ] ?? '' ) : '' ) ) ), 0, $max );
	}

	/** Places left for new staff; null = no limit. */
	private static function room( array $org ): ?int {
		$max = (int) Orgs::limit( $org, 'members' );
		return $max ? max( 0, $max - Orgs::count( $org ) ) : null;
	}

	private static function do_member_save( array $org, array $in ): array {
		global $wpdb;
		$t      = DB::t( 'list_members' );
		$id     = absint( $in['id'] ?? 0 );
		$mobile = Util::mobile( $in['mobile'] ?? '' );
		$data   = array( 'name' => self::s( $in, 'name', 100 ), 'last_name' => self::s( $in, 'last_name', 100 ), 'dept' => self::s( $in, 'dept', 100 ), 'code' => self::s( $in, 'code', 40 ) );
		if ( $id ) { // The number is the person: a new number means a new person.
			$wpdb->update( $t, $data, array( 'id' => $id, 'list_id' => $org['list_id'] ) );
			$mobile = (string) $wpdb->get_var( $wpdb->prepare( "SELECT mobile FROM $t WHERE id = %d AND list_id = %d", $id, $org['list_id'] ) );
			return array( 'person', array( 'm' => $mobile ), 'مشخصات ذخیره شد.' );
		}
		if ( '' === $mobile ) {
			return array( 'people', array(), new \WP_Error( 'org', 'شماره موبایل درست نیست.' ) );
		}
		if ( 0 === self::room( $org ) ) {
			return array( 'people', array(), new \WP_Error( 'org', 'ظرفیت کارکنان سازمان پر است (' . Util::num( Orgs::limit( $org, 'members' ) ) . ' نفر).' ) );
		}
		Lists::import_rows( $org['list_id'], array( array( $mobile, $data['name'], $data['last_name'], $data['dept'], $data['code'] ) ), 'auto', (bool) $org['config']['accounts'], array( 'mobile', 'name', 'last_name', 'dept', 'code' ) );
		if ( $org['config']['accounts'] ) {
			Accounts::queue( $org['list_id'] );
		}
		Orgs::log( $org['id'], 'member_add', Util::fa( $mobile ) );
		return array( 'people', array(), 'به فهرست کارکنان اضافه شد.' );
	}

	private static function do_member_remove( array $org, array $in ): array {
		global $wpdb;
		$mobile = Util::mobile( $in['mobile'] ?? '' );
		$note   = '';
		if ( ! empty( $in['take'] ) && Orgs::can( $org, 'take' ) ) {
			$note = is_wp_error( Org_Credit::take( $org, array( $mobile => 0 ), 'خروج از سازمان' ) ) ? '' : ' و اعتبار خرج‌نشده‌اش به سازمان برگشت';
		}
		// The row stays for old reports and statements.
		$left = Org_Salary::leave( $org, $mobile );
		$note .= $left['cancelled'] ? ' و ' . Util::num( $left['cancelled'] ) . ' خرید منتظر تأیید لغو شد' : '';
		$note .= $left['moved'] > 0 ? '. ' . Util::price( $left['moved'] ) . ' قسط ماه‌های بعد به صورت‌حساب همین ماه آمد' : '';
		$n = $wpdb->update( DB::t( 'list_members' ), array( 'active' => 0 ), array( 'list_id' => $org['list_id'], 'type' => 'mobile', 'value' => $mobile ) );
		Orgs::log( $org['id'], 'member_out', Util::fa( $mobile ) );
		return array( 'people', array(), $n ? 'از فهرست کارکنان خارج شد' . $note . '.' : new \WP_Error( 'org', 'این شخص پیدا نشد.' ) );
	}

	private static function do_sample(): void {
		Export::send(
			'staff',
			array(
				array( 'شماره موبایل', 'نام', 'نام خانوادگی', 'کد پرسنلی', 'واحد', 'کد ملی' ),
				array( '09120000001', 'نمونه (پاک کنید)', 'محمدی', '1001', 'مالی', '0012345679' ),
				array( '09120000002', 'نمونه (پاک کنید)', 'کریمی', '1002', 'فنی', '' ),
			),
			'xlsx',
			array( 'text' => array( 0, 3, 5 ) )
		);
	}

	private static function do_import_file( array $org ): array {
		$rows = Sheet::upload( $_FILES['file'] ?? array() ); // phpcs:ignore
		$ok   = is_wp_error( $rows ) ? $rows : Admin_Import::hold( $rows, array( 'org' => $org['id'] ) );
		return is_wp_error( $ok ) ? array( 'people', array(), $ok ) : array( 'import', array(), 'فایل خوانده شد؛ ستون‌ها را بررسی کنید.' );
	}

	private static function do_import_run( array $org, array $in ): array {
		$d = Admin_Import::held();
		if ( ! $d || (int) ( $d['org'] ?? 0 ) !== $org['id'] ) {
			return array( 'people', array(), new \WP_Error( 'org', 'فایل منقضی شده است؛ دوباره بارگذاری کنید.' ) );
		}
		$map = Admin_Import::map( is_array( $in['map'] ?? null ) ? $in['map'] : array(), Admin_Import::columns( $d['rows'] ) );
		$col = is_wp_error( $map ) ? false : array_search( 'mobile', $map, true );
		if ( false === $col ) {
			return array( 'import', array(), is_wp_error( $map ) ? $map : new \WP_Error( 'org', 'مشخص کنید کدام ستون شماره موبایل است.' ) );
		}
		$rows = array_slice( $d['rows'], empty( $in['head'] ) ? 0 : 1 );
		$room = self::room( $org );
		if ( null !== $room ) {
			$have = array_column( Orgs::members( $org, '', '', true ), 'mobile', 'mobile' );
			$new  = array_diff_key( array_flip( array_filter( array_map( static fn( $r ) => Util::mobile( $r[ $col ] ?? '' ), $rows ) ) ), $have );
			if ( count( $new ) > $room ) {
				return array( 'import', array(), new \WP_Error( 'org', 'این فایل ' . Util::num( count( $new ) ) . ' نفر تازه دارد ولی فقط برای ' . Util::num( $room ) . ' نفر جا مانده است.' ) );
			}
		}
		Admin_Import::drop();
		// A person without a mobile cannot hold credit; keep such rows out of the list.
		$rows = array_values( array_filter( $rows, static fn( $r ) => '' !== Util::mobile( $r[ $col ] ?? '' ) ) );
		$r    = Lists::import_rows( $org['list_id'], $rows, 'auto', (bool) $org['config']['accounts'], $map );
		if ( $org['config']['accounts'] ) {
			Accounts::queue( $org['list_id'] );
		}
		Orgs::log( $org['id'], 'import', Util::num( $r['added'] ) . ' نفر تازه' );
		return array( 'people', array(), Util::num( $r['added'] ) . ' نفر اضافه و مشخصات ' . Util::num( $r['updated'] ) . ' نفر به‌روز شد.' );
	}

	/** @return string|array */
	private static function do_buy( array $org, array $in ) {
		$url = Org_Credit::checkout( $org, Util::amount( $in['amount'] ?? 0 ) );
		return is_wp_error( $url ) ? array( 'credit', array(), $url ) : $url;
	}

	private static function do_ask( array $org, array $in ): array {
		$r = Org_Credit::request( $org, Util::amount( $in['amount'] ?? 0 ), self::s( $in, 'note', 120 ) );
		return array( 'credit', array(), is_wp_error( $r ) ? $r : ( $r ? 'اعتبار به موجودی سازمان اضافه شد.' : 'درخواست ثبت شد و پس از تأیید فروشگاه به موجودی اضافه می‌شود.' ) );
	}

	private static function do_give( array $org, array $in ): array {
		$rows  = Org_Credit::plan( $org, (array) json_decode( (string) ( $in['plan'] ?? '' ), true ) );
		$batch = is_wp_error( $rows ) ? $rows : Org_Credit::give( $org, $rows, self::s( $in, 'note', 120 ), ! empty( $in['sms'] ) && Orgs::can( $org, 'sms' ) );
		if ( is_wp_error( $batch ) ) {
			return array( 'give', array(), $batch );
		}
		$b = Wallet_Batch::get( $batch );
		return array( 'credit', array(), 'running' === $b['status'] ? 'تقسیم بین ' . Util::num( count( $rows ) ) . ' نفر شروع شد و تا چند دقیقهٔ دیگر کامل می‌شود.' : Util::price( (float) $b['total'] ) . ' بین ' . Util::num( $b['done'] ) . ' نفر تقسیم شد.' );
	}

	private static function do_auto( array $org, array $in ): array {
		$a   = Org_Auto::clean( $in, $org );
		$err = $a['on'] && $a['amount'] <= 0 && ! array_filter( $a['depts'] ) ? new \WP_Error( 'org', 'مبلغ ماهانه را وارد کنید.' ) : null;
		if ( ! $err ) {
			Orgs::update( $org['id'], array( 'config' => array( 'auto' => $a ) + $org['config'] ) );
			Orgs::log( $org['id'], 'auto_set', $a['on'] ? 'روز ' . Util::num( $a['day'] ) . ' هر ماه، ' . Util::price( $a['amount'] ) : 'خاموش' );
		}
		return array( 'credit', array(), $err ?? ( $a['on'] ? 'شارژ خودکار از ' . Orgs::period_label( $a['from'] ) . ' انجام می‌شود.' : 'شارژ خودکار خاموش است.' ) );
	}

	private static function do_take( array $org, array $in ): array {
		$mobile = Util::mobile( $in['mobile'] ?? '' );
		$rows   = '' !== $mobile ? array( $mobile => Util::amount( $in['amount'] ?? 0 ) ) : array_map( '__return_zero', Org_Credit::people( $org ) );
		$r      = Org_Credit::take( $org, $rows );
		$b      = is_wp_error( $r ) ? null : Wallet_Batch::get( $r );
		return array( '' !== $mobile ? 'person' : 'credit', '' !== $mobile ? array( 'm' => $mobile ) : array(), $b ? ( 'running' === $b['status'] ? 'پس گرفتن اعتبار شروع شد.' : Util::price( -(float) $b['total'] ) . ' به موجودی سازمان برگشت.' ) : $r );
	}

	/** Salary caps never pass the ceiling the shop set for one person. */
	private static function do_caps( array $org, array $in ): array {
		global $wpdb;
		$max = Orgs::limit( $org, 'salary_person' );
		$n   = 0;
		$cut = 0;
		foreach ( (array) json_decode( (string) ( $in['caps'] ?? '' ), true ) as $mobile => $v ) {
			$v = '' === trim( (string) $v ) ? -1.0 : Util::amount( $v );
			if ( $v > $max ) {
				$v = $max;
				++$cut;
			}
			$n += (int) $wpdb->update( DB::t( 'list_members' ), array( 'salary_cap' => $v ), array( 'list_id' => $org['list_id'], 'type' => 'mobile', 'value' => Util::mobile( (string) $mobile ) ) );
		}
		Orgs::log( $org['id'], 'caps', Util::num( $n ) . ' نفر' );
		return array( 'salary', array(), 'سقف ' . Util::num( $n ) . ' نفر ذخیره شد.' . ( $cut ? ' سقف مجاز هر نفر ' . Util::price( $max ) . ' است؛ مبلغ‌های بالاتر همین شد.' : '' ) );
	}

	private static function do_decide( array $org, array $in ): array {
		$yes = 'yes' === ( $in['answer'] ?? '' );
		$r   = Org_Salary::decide( $org, absint( $in['order'] ?? 0 ), $yes );
		return array( 'salary', array(), is_wp_error( $r ) ? $r : ( $yes ? 'خرید تأیید شد.' : 'خرید رد و سفارش لغو شد.' ) );
	}

	/** @return string|array */
	private static function do_pay( array $org, array $in ) {
		$b = Org_Bills::get( absint( $in['id'] ?? 0 ) );
		if ( ! $b || (int) $b['org_id'] !== $org['id'] || 'open' !== $b['status'] || 'view' === get_user_meta( get_current_user_id(), Orgs::LEVEL, true ) ) {
			return array( 'bills', array(), new \WP_Error( 'org', 'این صورت‌حساب قابل پرداخت نیست.' ) );
		}
		$url = Org_Credit::checkout( $org, $b['total'], (int) $b['id'] );
		return is_wp_error( $url ) ? array( 'bills', array(), $url ) : $url;
	}

	private static function do_info( array $org, array $in ): array {
		Orgs::update( $org['id'], array( 'info' => Orgs::clean_info( (array) ( $in['info'] ?? array() ) ) ) );
		Orgs::log( $org['id'], 'info' );
		return array( 'info', array(), 'مشخصات سازمان ذخیره شد.' );
	}

	private static function do_export( array $org, array $in ): array {
		$what   = sanitize_key( $in['what'] ?? '' );
		$period = preg_match( '/^\d{4}-\d{2}$/', (string) ( $in['period'] ?? '' ) ) ? $in['period'] : '';
		$need   = array( 'salary' => 'reports', 'bill' => 'bills' )[ $what ] ?? 'reports';
		if ( Orgs::can( $org, $need ) ) {
			$rows = Org_View::sheet( $org, $what, $period, absint( $in['id'] ?? 0 ) );
			if ( $rows ) {
				Export::send( 'org-' . $what . ( $period ? '-' . $period : '' ), $rows, 'xlsx' );
			}
		}
		return array( 'home', array(), new \WP_Error( 'org', 'چیزی برای خروجی نبود.' ) );
	}
}
