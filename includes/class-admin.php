<?php
/**
 * Admin shell: routing, assets, form handlers and AJAX.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Admin {
	public const PAGE = 'smartdeal';

	public static function init(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ), 40 );
		add_action( 'admin_post_smartdeal', array( self::class, 'handle' ) );
		add_action( 'add_meta_boxes', array( Admin_Wallet::class, 'meta_box' ), 20, 2 );
		add_action( 'wp_ajax_smartdeal_search', array( self::class, 'ajax_search' ) );
		add_action( 'wp_ajax_smartdeal_audience', array( self::class, 'ajax_audience' ) );
		add_action( 'wp_ajax_smartdeal_shield', array( self::class, 'ajax_shield' ) );
		add_action( 'wp_ajax_smartdeal_test', array( self::class, 'ajax_test' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SMARTDEAL_FILE ), static fn( $l ) => array_merge( array( '<a href="' . esc_url( self::url() ) . '">مدیریت</a>' ), (array) $l ) );
	}

	public static function tabs(): array {
		$tabs = array(
			'dashboard' => 'پیشخوان',
			'campaigns' => 'کمپین‌ها',
			'popups'    => 'پاپ‌آپ‌ها',
			'codes'     => 'کدها',
			'customers' => 'مشتریان',
			'wallet'    => 'کیف پول',
			'gifts'     => 'کارت هدیه',
			'loyalty'   => 'باشگاه و امتیاز',
			'wheel'     => 'گردونهٔ شانس',
			'orgs'      => 'سازمان‌ها',
			'guard'     => 'سود و هشدارها',
			'calendar'  => 'تقویم',
			'reports'   => 'گزارش',
		);
		if ( current_user_can( Plugin::CAP_SETTINGS ) ) {
			$tabs['settings'] = 'تنظیمات';
		} else {
			unset( $tabs['wallet'], $tabs['orgs'], $tabs['gifts'], $tabs['loyalty'], $tabs['wheel'], $tabs['guard'] ); // Handing out money is for the shop's managers, not for campaign managers.
		}
		// Parts the shop does not use stay out of the way; «تنظیمات» brings them back.
		foreach ( array( 'popups' => 'popups_on', 'wallet' => 'wallet_on', 'gifts' => 'gifts_on', 'orgs' => 'orgs_on' ) as $tab => $key ) {
			if ( ! Util::get( $key ) && ( self::q( 'tab' ) !== $tab || ! isset( $tabs[ $tab ] ) ) ) {
				unset( $tabs[ $tab ] );
			}
		}
		return $tabs + array( 'help' => 'راهنما' ) + ( 'setup' === self::q( 'tab' ) && current_user_can( Plugin::CAP_SETTINGS ) ? array( 'setup' => 'راه‌اندازی' ) : array() );
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::PAGE ) + array_map( 'rawurlencode', array_map( 'strval', $args ) ), admin_url( 'admin.php' ) );
	}

	public static function q( string $key, string $default = '' ): string {
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : $default; // phpcs:ignore
	}

	public static function assets(): void {
		if ( self::PAGE !== self::q( 'page' ) ) {
			return;
		}
		$ver = static fn( string $f ): string => SMARTDEAL_VERSION . '.' . (int) @filemtime( SMARTDEAL_DIR . $f ); // phpcs:ignore
		wp_enqueue_media();
		wp_register_style( 'smartdeal-select2', WC()->plugin_url() . '/assets/css/select2.css', array(), WC_VERSION );
		if ( ! wp_script_is( 'selectWoo', 'registered' ) ) {
			wp_register_script( 'selectWoo', WC()->plugin_url() . '/assets/js/selectWoo/selectWoo.full.min.js', array( 'jquery' ), WC_VERSION, true );
		}
		wp_enqueue_style( 'smartdeal-admin', SMARTDEAL_URL . 'assets/admin.css', array( 'smartdeal-select2' ), $ver( 'assets/admin.css' ) );
		wp_enqueue_script( 'smartdeal-admin', SMARTDEAL_URL . 'assets/admin.js', array( 'jquery', 'selectWoo' ), $ver( 'assets/admin.js' ), true );
		$fields = array();
		foreach ( Segments::fields() as $k => $f ) {
			if ( isset( $f['options'] ) ) {
				$f['options'] = array_map( static fn( $id, $l ) => array( (string) $id, $l ), array_keys( $f['options'] ), $f['options'] );
			}
			$fields[ $k ] = $f;
		}
		wp_localize_script(
			'smartdeal-admin',
			'SmartDealAdmin',
			array(
				'ajax'     => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'smartdeal_admin' ),
				'fields'   => $fields,
				'ops'      => Segments::operators(),
				'jalali'   => Util::is_jalali(),
				'months'   => array_values( Jalali::MONTHS ),
				'today'    => Util::is_jalali() ? Jalali::parts() : array_map( 'intval', explode( '-', Util::raw_date( 'Y-n-j', time() ) ) ),
				'currency' => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
				'sample'   => array(
					'first_name' => 'سارا', 'last_name' => 'محمدی', 'coupon_code' => 'SD-7K2MXQ', 'expiry_date' => Util::date( time() + WEEK_IN_SECONDS ), 'shop_name' => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
					'coupon_link' => Coupons::url( 'SD-7K2MXQ' ), 'cart_link' => Carts::url( str_repeat( 'x', 20 ) ), 'unsubscribe_link' => Messages::optout_url( '09120000000' ), 'discount_amount' => '۱۰٪',
				),
			)
		);
	}

	/* ---------- page ---------- */

	public static function render(): void {
		if ( ! current_user_can( Plugin::CAP ) ) {
			wp_die( 'شما اجازهٔ دیدن این صفحه را ندارید.' );
		}
		$tabs = self::tabs();
		$tab  = self::q( 'tab', 'dashboard' );
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'dashboard';
		echo '<div class="sd" dir="rtl"><header class="sd-top"><div class="sd-brand">' . Ui::icon( 'tag' ) . '<div><h1>تخفیف هوشمند</h1><span>SmartDeal ' . esc_html( Util::fa( SMARTDEAL_VERSION ) ) . '</span></div></div><nav class="sd-tabs" aria-label="بخش‌های افزونه">'; // phpcs:ignore
		$n = array( 'orgs' => Org_Signup::count(), 'guard' => Abuse::count() );
		foreach ( $tabs as $k => $label ) {
			echo '<a href="' . esc_url( self::url( array( 'tab' => $k ) ) ) . '"' . ( $k === $tab ? ' class="is-on" aria-current="page"' : '' ) . '>' . esc_html( $label . ( ! empty( $n[ $k ] ) ? ' (' . Util::num( $n[ $k ] ) . ')' : '' ) ) . '</a>';
		}
		echo '</nav></header><hr class="wp-header-end">';
		self::flashes();
		if ( Customers::syncing() ) {
			echo '<div class="sd-note">در حال خواندن مشتریان و سفارش‌های قبلی در پس‌زمینه. تا پایان این کار، تعداد مشتریان در فیلترها کامل نیست.</div>';
		}
		if ( Setup::waiting() && 'setup' !== $tab ) {
			echo '<div class="sd-note">راه‌اندازی هنوز تمام نشده است. <a href="' . esc_url( self::url( array( 'tab' => 'setup' ) ) ) . '">ادامهٔ راه‌اندازی</a></div>';
		}
		Help::fold( $tab );
		switch ( $tab ) {
			case 'help':
				Help::page();
				break;
			case 'setup':
				Setup::render();
				break;
			case 'gifts':
				Admin_Gifts::render();
				break;
			case 'loyalty':
				Admin_Growth::loyalty();
				break;
			case 'wheel':
				Admin_Points::wheel();
				break;
			case 'guard':
				Admin_Growth::guard();
				break;
			case 'orgs':
				Admin_Orgs::render();
				break;
			case 'wallet':
				Admin_Wallet::render();
				break;
			case 'campaigns':
				Admin_Campaigns::render();
				break;
			case 'popups':
				Admin_Popups::render();
				break;
			case 'codes':
				Admin_Pages::codes();
				break;
			case 'customers':
				Admin_Pages::customers();
				break;
			case 'calendar':
				Admin_Pages::calendar();
				break;
			case 'reports':
				Admin_Pages::reports();
				break;
			case 'settings':
				Admin_Pages::settings();
				break;
			default:
				Admin_Pages::dashboard();
		}
		echo '</div>';
	}

	public static function flash( string $message, string $type = 'ok' ): void {
		$key   = 'smartdeal_flash_' . get_current_user_id();
		$all   = (array) ( get_transient( $key ) ?: array() );
		$all[] = array( $type, $message );
		set_transient( $key, $all, 120 );
	}

	private static function flashes(): void {
		$key = 'smartdeal_flash_' . get_current_user_id();
		foreach ( (array) ( get_transient( $key ) ?: array() ) as [ $type, $message ] ) {
			echo '<div class="sd-flash is-' . esc_attr( $type ) . '" role="' . ( 'bad' === $type ? 'alert' : 'status' ) . '">' . esc_html( $message ) . '</div>';
		}
		delete_transient( $key );
	}

	/* ---------- POST handler ---------- */

	public static function handle(): void {
		$do = sanitize_key( $_REQUEST['do'] ?? '' ); // phpcs:ignore
		if ( ! current_user_can( preg_match( '/^(settings|wallet|org|gifts)/', $do ) ? Plugin::CAP_SETTINGS : Plugin::CAP ) ) {
			wp_die( 'شما اجازهٔ این کار را ندارید.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'smartdeal_' . $do );
		$method = 'do_' . $do;
		$to     = method_exists( self::class, $method ) ? self::$method( wp_unslash( $_REQUEST ) ) : null; // phpcs:ignore
		wp_safe_redirect( is_array( $to ) ? self::url( $to ) : ( wp_get_referer() ?: self::url() ) );
		exit;
	}

	private static function do_campaign_save( array $in ): array {
		$id   = absint( $in['id'] ?? 0 );
		$old  = $id ? Campaigns::get( $id ) : null;
		$kind = sanitize_key( $in['kind'] ?? 'once' );
		$kind = $old && 'draft' !== $old['status'] ? $old['kind'] : $kind; // A running campaign keeps its type.
		$cfg  = Campaigns::sanitize( is_array( $in['c'] ?? null ) ? $in['c'] : array(), $kind );
		$id   = Campaigns::save( $old ? $id : 0, sanitize_text_field( $in['name'] ?? '' ), $kind, $cfg );
		$c    = Campaigns::get( $id );
		$bad  = Campaigns::problems( $c );
		if ( 'activate' === ( $in['then'] ?? '' ) ) {
			if ( $bad ) {
				self::flash( 'ذخیره شد ولی هنوز فعال نشد. ' . implode( ' ', $bad ), 'bad' );
			} else {
				Campaigns::set_status( $id, 'active' );
				self::flash( 'کمپین فعال شد.' );
				self::warn( $c );
				return array( 'tab' => 'campaigns' );
			}
		} elseif ( 'active' === $c['status'] ) {
			if ( $bad ) {
				Campaigns::set_status( $id, 'paused', 'تنظیمات ناقص شد' );
				self::flash( 'ذخیره شد و کمپین موقتاً متوقف شد. ' . implode( ' ', $bad ), 'bad' );
			} else {
				Campaigns::set_status( $id, 'active', 'ویرایش' ); // Refreshes the schedule and the shared coupon.
				self::flash( 'تغییرات ذخیره شد. کدهایی که قبلاً برای مشتریان صادر شده‌اند تغییر نمی‌کنند.' );
				self::warn( $c );
			}
		} else {
			self::flash( 'ذخیره شد.' );
			self::warn( $c );
		}
		return array( 'tab' => 'campaigns', 'edit' => $id );
	}

	private static function warn( array $c ): void {
		$w = Shield::words( $c );
		if ( '' !== $w ) {
			self::flash( $w, 'bad' );
		}
	}

	private static function do_settings_loyalty( array $in ): array {
		Admin_Growth::save_loyalty( $in );
		return array( 'tab' => 'loyalty' );
	}

	private static function do_settings_points( array $in ): array {
		Admin_Points::give( $in );
		return array( 'tab' => 'loyalty' );
	}

	private static function do_settings_wheel( array $in ): array {
		Admin_Points::save_wheel( $in );
		return array( 'tab' => 'wheel' );
	}

	private static function do_settings_refill( array $in ): array {
		Admin_Growth::save_refill( $in );
		return array( 'tab' => 'loyalty' );
	}

	private static function do_settings_guard( array $in ): array {
		Admin_Growth::save_guard( $in );
		return array( 'tab' => 'guard' );
	}

	private static function do_settings_flag( array $in ): array {
		$to = sanitize_key( $in['to'] ?? '' );
		self::flash( Abuse::decide( absint( $in['id'] ?? 0 ), $to ) ? ( 'blocked' === $to ? 'تخفیف این حساب‌ها بسته شد.' : 'ثبت شد. اگر جایزه‌ای نگه داشته شده بود، آزاد شد.' ) : 'پیدا نشد.' );
		return array( 'tab' => 'guard' );
	}

	/** Shield check of the form as it is typed, before saving. */
	public static function ajax_shield(): void {
		self::ajax_guard();
		parse_str( is_string( $_POST['form'] ?? null ) ? wp_unslash( $_POST['form'] ) : '', $in ); // phpcs:ignore -- cleaned by Campaigns::sanitize().
		$kind = sanitize_key( $in['kind'] ?? 'once' );
		wp_send_json_success( Shield::words( array( 'id' => absint( $in['id'] ?? 0 ), 'kind' => $kind, 'name' => '', 'coupon_id' => 0, 'config' => Campaigns::sanitize( is_array( $in['c'] ?? null ) ? $in['c'] : array(), $kind ) ) ) );
	}

	private static function do_campaign_status( array $in ): array {
		$c  = Campaigns::get( absint( $in['id'] ?? 0 ) );
		$to = sanitize_key( $in['to'] ?? '' );
		if ( $c && in_array( $to, array( 'active', 'paused', 'cancelled' ), true ) ) {
			$bad = 'active' === $to ? Campaigns::problems( $c ) : array();
			if ( $bad ) {
				self::flash( implode( ' ', $bad ), 'bad' );
				return array( 'tab' => 'campaigns', 'edit' => $c['id'] );
			}
			Campaigns::set_status( $c['id'], $to );
			self::flash( array( 'active' => 'کمپین فعال شد.', 'paused' => 'کمپین متوقف شد؛ تا فعال‌سازی دوباره، کدهایش هم کار نمی‌کنند.', 'cancelled' => 'کمپین لغو شد و کدهایش باطل شدند.' )[ $to ] );
		}
		return array( 'tab' => 'campaigns' );
	}

	private static function do_campaign_copy( array $in ): array {
		$c = Campaigns::get( absint( $in['id'] ?? 0 ) );
		if ( ! $c ) {
			return array( 'tab' => 'campaigns' );
		}
		if ( 'shared' === $c['config']['coupon']['mode'] ) {
			$c['config']['coupon']['code'] = ''; // Two campaigns cannot share one code.
		}
		$id = Campaigns::save( 0, $c['name'] . ' (کپی)', $c['kind'], $c['config'] );
		self::flash( 'یک کپی به‌صورت پیش‌نویس ساخته شد.' );
		return array( 'tab' => 'campaigns', 'edit' => $id );
	}

	private static function do_campaign_delete( array $in ): array {
		$c = Campaigns::get( absint( $in['id'] ?? 0 ) );
		if ( $c && in_array( $c['status'], array( 'draft', 'cancelled', 'finished' ), true ) ) {
			Campaigns::delete( $c['id'] );
			self::flash( 'کمپین و گزارش آن حذف شد.' );
		}
		return array( 'tab' => 'campaigns' );
	}

	private static function do_campaign_bulk( array $in ): array {
		$c = Campaigns::get( absint( $in['id'] ?? 0 ) );
		$n = (int) Util::amount( $in['count'] ?? 0 );
		if ( $c && 'bulk' === $c['kind'] && 'active' === $c['status'] && $n > 0 ) {
			Runner::start_bulk( $c['id'], $n );
			self::flash( 'ساخت ' . Util::num( min( 20000, $n ) ) . ' کد در پس‌زمینه شروع شد؛ کدها کم‌کم در صفحهٔ کدها دیده می‌شوند.' );
		}
		return array( 'tab' => 'codes', 'campaign' => $c['id'] ?? 0 );
	}

	private static function do_popup_save( array $in ): array {
		$cfg = Popups::sanitize( is_array( $in['p'] ?? null ) ? $in['p'] : array() );
		$id  = Popups::save( absint( $in['id'] ?? 0 ), sanitize_text_field( $in['name'] ?? '' ), (int) Util::amount( $in['priority'] ?? 10 ), $cfg );
		$p   = Popups::get( $id );
		$bad = Popups::problems( $p );
		if ( $bad ) {
			if ( 'active' === $p['status'] ) {
				Popups::set_status( $id, 'paused' );
			}
			self::flash( 'ذخیره شد ولی پاپ‌آپ فعال نیست. ' . implode( ' ', $bad ), 'bad' );
		} elseif ( 'activate' === ( $in['then'] ?? '' ) ) {
			Popups::set_status( $id, 'active' );
			self::flash( 'پاپ‌آپ فعال شد.' );
			return array( 'tab' => 'popups' );
		} else {
			self::flash( 'ذخیره شد.' );
		}
		return array( 'tab' => 'popups', 'edit' => $id );
	}

	private static function do_popup_status( array $in ): array {
		$p = Popups::get( absint( $in['id'] ?? 0 ) );
		if ( $p ) {
			$to  = 'active' === ( $in['to'] ?? '' ) ? 'active' : 'paused';
			$bad = 'active' === $to ? Popups::problems( $p ) : array();
			if ( $bad ) {
				self::flash( implode( ' ', $bad ), 'bad' );
				return array( 'tab' => 'popups', 'edit' => $p['id'] );
			}
			Popups::set_status( $p['id'], $to );
			self::flash( 'active' === $to ? 'پاپ‌آپ فعال شد.' : 'پاپ‌آپ متوقف شد.' );
		}
		return array( 'tab' => 'popups' );
	}

	private static function do_popup_delete( array $in ): array {
		Popups::delete( absint( $in['id'] ?? 0 ) );
		self::flash( 'پاپ‌آپ حذف شد.' );
		return array( 'tab' => 'popups' );
	}

	/** A pasted list goes in directly; a file first asks what each column is. */
	private static function do_list_import( array $in ): array {
		$name = sanitize_text_field( $in['name'] ?? '' );
		$make = ! empty( $in['accounts'] );
		$f    = $_FILES['file'] ?? null; // phpcs:ignore
		if ( is_array( $f ) && UPLOAD_ERR_NO_FILE !== (int) $f['error'] ) {
			$rows = Sheet::upload( $f );
			$held = is_wp_error( $rows ) ? $rows : Admin_Import::hold( $rows, array( 'list' => absint( $in['list'] ?? 0 ), 'name' => $name, 'accounts' => (int) $make ) );
			if ( is_wp_error( $held ) ) {
				self::flash( $held->get_error_message(), 'bad' );
				return array( 'tab' => 'customers' );
			}
			return array( 'tab' => 'customers', 'import' => 1 );
		}
		$raw = (string) ( $in['rows'] ?? '' );
		if ( '' === trim( $raw ) ) {
			self::flash( 'فایل را انتخاب کنید یا چند شماره بنویسید.', 'bad' );
			return array( 'tab' => 'customers' );
		}
		$kind = sanitize_key( $in['kind'] ?? 'auto' );
		$id   = self::list_id( absint( $in['list'] ?? 0 ), $name );
		return self::imported( $id, Lists::import( $id, $raw, in_array( $kind, array( 'auto', 'mobile', 'email', 'nid' ), true ) ? $kind : 'auto', $make ), $make );
	}

	private static function list_id( int $id, string $name ): int {
		return isset( Lists::options()[ $id ] ) ? $id : Lists::create( $name );
	}

	private static function do_import_run( array $in ): array {
		$d = Admin_Import::held();
		if ( ! $d ) {
			self::flash( 'فایل منقضی شده است؛ دوباره بارگذاری کنید.', 'bad' );
			return array( 'tab' => 'customers' );
		}
		$map  = Admin_Import::map( is_array( $in['map'] ?? null ) ? $in['map'] : array(), Admin_Import::columns( $d['rows'] ) );
		$name = sanitize_text_field( $in['name'] ?? '' );
		$make = ! empty( $in['accounts'] );
		if ( is_wp_error( $map ) ) {
			Admin_Import::hold( $d['rows'], array( 'list' => absint( $in['list'] ?? 0 ), 'name' => $name, 'accounts' => (int) $make, 'map' => array_map( 'sanitize_key', (array) ( $in['map'] ?? array() ) ) ) );
			self::flash( $map->get_error_message(), 'bad' );
			return array( 'tab' => 'customers', 'import' => 1 );
		}
		Admin_Import::drop();
		$id = self::list_id( absint( $in['list'] ?? 0 ), $name );
		return self::imported( $id, Lists::import_rows( $id, array_slice( $d['rows'], empty( $in['head'] ) ? 0 : 1 ), 'auto', $make, $map ), $make );
	}

	/** Tell the shop what happened and open the group. */
	private static function imported( int $id, array $r, bool $make ): array {
		self::flash( Util::num( $r['added'] ) . ' نفر اضافه شد' . ( $r['duplicate'] ? '، ' . Util::num( $r['duplicate'] ) . ' مورد تکراری بود' : '' ) . ( $r['updated'] ? ' و مشخصات ' . Util::num( $r['updated'] ) . ' نفر به‌روز شد' : '' ) . '.' );
		$n = $make ? Accounts::queue( $id ) : 0;
		if ( $n ) {
			self::flash( 'ساخت حساب کاربری برای ' . Util::num( $n ) . ' نفر در پس‌زمینه شروع شد؛ وضعیت هر نفر در همین صفحه دیده می‌شود.' );
		}
		if ( $r['unmatched'] ) {
			self::flash( Util::num( $r['unmatched'] ) . ' کد ملی در مشتریان فروشگاه پیدا نشد؛ شماره‌ای برای ارسال ندارند و به‌محض ثبت‌نام با همان کد ملی وصل می‌شوند.', 'warn' );
		}
		if ( $r['invalid'] ) {
			self::flash( 'این سطرها خوانده نشد: ' . implode( '، ', $r['invalid'] ), 'bad' );
		}
		return array( 'tab' => 'customers', 'list' => $id );
	}

	/* ---------- wallet ---------- */

	private static function do_wallet_prepare( array $in ): array {
		$a    = Wallet_Batch::sanitize( $in );
		$back = array( 'tab' => 'wallet' ) + ( 'holder' === ( $in['target'] ?? '' ) ? array( 'who' => sanitize_key( $in['holder'] ?? '' ) ) : array() );
		if ( ! Wallet::on() || is_wp_error( $a ) ) {
			self::flash( is_wp_error( $a ) ? $a->get_error_message() : 'کیف پول خاموش است.', 'bad' );
			return $back;
		}
		Admin_Wallet::hold( $a );
		return array( 'tab' => 'wallet', 'confirm' => 1 );
	}

	private static function do_wallet_run( array $in ): array {
		$a  = Wallet::on() ? Admin_Wallet::take( sanitize_text_field( $in['key'] ?? '' ) ) : null;
		$id = $a ? Wallet_Batch::start( $a ) : 0;
		if ( ! $id ) {
			self::flash( $a ? 'کسی برای این کار پیدا نشد.' : 'این درخواست قبلاً انجام شده یا منقضی شده است.', 'bad' );
			return array( 'tab' => 'wallet' );
		}
		self::wallet_done( $id );
		return array( 'tab' => 'wallet', 'batch' => $id );
	}

	private static function wallet_done( int $id ): void {
		$b = Wallet_Batch::get( $id );
		if ( 'running' === $b['status'] ) {
			self::flash( 'کار برای ' . Util::num( $b['people'] ) . ' نفر در پس‌زمینه شروع شد. صفحه را کمی بعد تازه کنید.' );
		} else {
			self::flash( 'برای ' . Util::num( $b['done'] ) . ' نفر انجام شد؛ جمع ' . Util::price( abs( (float) $b['total'] ) ) . '.' . ( (int) $b['skipped'] ? ' برای ' . Util::num( $b['skipped'] ) . ' نفر انجام نشد؛ دلیلش در جدول هست.' : '' ), (int) $b['done'] ? 'ok' : 'warn' );
		}
	}

	private static function do_wallet_undo( array $in ): array {
		$id = Wallet_Batch::undo( absint( $in['id'] ?? 0 ) );
		if ( ! $id ) {
			self::flash( 'این عملیات قابل برگرداندن نیست یا قبلاً برگردانده شده است.', 'bad' );
			return array( 'tab' => 'wallet' );
		}
		self::wallet_done( $id );
		return array( 'tab' => 'wallet', 'batch' => $id );
	}

	private static function do_wallet_move(): array {
		$id = Wallet::on() && Wallets::active() ? Wallet_Batch::move() : 0;
		if ( $id ) {
			self::wallet_done( $id );
		} else {
			self::flash( 'موجودی‌ای برای انتقال نبود.', 'warn' );
		}
		return array( 'tab' => 'wallet' );
	}

	private static function do_wallet_back( array $in ): ?array {
		$order = wc_get_order( absint( $in['order'] ?? 0 ) );
		$ok    = $order instanceof \WC_Order && current_user_can( 'edit_shop_orders' ) ? Wallet::give_back( $order, Util::amount( $in['amount'] ?? 0 ) ) : new \WP_Error( 'wallet', 'سفارش پیدا نشد.' );
		if ( is_wp_error( $ok ) ) {
			wp_die( esc_html( $ok->get_error_message() ), '', array( 'response' => 400, 'back_link' => true ) );
		}
		return null;
	}

	/* ---------- gift cards and setup ---------- */

	private static function do_settings_setup( array $in ): array {
		return array( 'tab' => 'setup', 'step' => Setup::save( $in ) );
	}

	private static function do_settings_gifts( array $in ): array {
		if ( empty( $in['save'] ) ) {
			Util::save_settings( array( 'gifts_on' => 1, 'wallet_on' => 1 ) );
			update_option( 'smartdeal_flush', 1, false );
			self::flash( 'کارت هدیه روشن شد.' );
			return array( 'tab' => 'gifts' );
		}
		$s = static fn( string $k ): string => is_scalar( $in[ $k ] ?? '' ) ? (string) ( $in[ $k ] ?? '' ) : '';
		Util::save_settings(
			array(
				'gift_sell'     => empty( $in['gift_sell'] ) ? 0 : 1,
				'gift_amounts'  => sanitize_textarea_field( $s( 'gift_amounts' ) ),
				'gift_min'      => (int) Util::amount( $s( 'gift_min' ) ),
				'gift_max'      => (int) Util::amount( $s( 'gift_max' ) ),
				'gift_days'     => min( 3650, (int) Util::amount( $s( 'gift_days' ) ) ),
				'gift_sms'      => mb_substr( sanitize_textarea_field( $s( 'gift_sms' ) ), 0, 600 ) ?: Util::defaults()['gift_sms'],
				'gift_template' => (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $s( 'gift_template' ) ),
			)
		);
		self::flash( 'ذخیره شد.' );
		return array( 'tab' => 'gifts' );
	}

	private static function do_gifts_make( array $in ): array {
		$pack = Gifts::on() ? Gifts::make( $in ) : new \WP_Error( 'gift', 'کارت هدیه خاموش است.' );
		if ( is_wp_error( $pack ) ) {
			self::flash( $pack->get_error_message(), 'bad' );
			return array( 'tab' => 'gifts' );
		}
		self::flash( 'کارت‌ها ساخته شد.' );
		return array( 'tab' => 'gifts', 'pack' => $pack );
	}

	private static function do_gifts_void( array $in ): ?array {
		$ok = Gifts::void( absint( $in['id'] ?? 0 ) );
		self::flash( is_wp_error( $ok ) ? $ok->get_error_message() : 'کارت باطل شد.', is_wp_error( $ok ) ? 'bad' : 'ok' );
		return null;
	}

	private static function do_gifts_print( array $in ): void {
		self::print_cards( array( 'what' => 'gifts' ) + $in );
	}

	private static function do_cards_print( array $in ): void {
		self::print_cards( array( 'what' => 'codes' ) + $in );
	}

	/** @return never */
	private static function print_cards( array $in ): void {
		$cards = Cards::ready() ? Cards::collect( $in ) : array();
		if ( ! $cards ) {
			wp_die( 'کارتی برای چاپ پیدا نشد.', '', array( 'response' => 404 ) );
		}
		Cards::output( Cards::html( $cards, $in ) );
	}

	/* ---------- organizations ---------- */

	private static function do_settings_orgs( array $in ): array {
		Util::save_settings( array( 'orgs_on' => empty( $in['on'] ) ? 0 : 1 ) + ( empty( $in['on'] ) ? array() : array( 'wallet_on' => 1 ) ) );
		update_option( 'smartdeal_flush', 1, false );
		DB::log( 'settings', 0, 'edit', 'پنل سازمانی' );
		self::flash( empty( $in['on'] ) ? 'پنل سازمانی خاموش شد.' : 'پنل سازمانی روشن شد. اولین سازمان را بسازید.' );
		return array( 'tab' => 'orgs' );
	}

	private static function org( array $in ): array {
		$org = Orgs::get( absint( $in['org'] ?? 0 ) );
		if ( ! $org ) {
			wp_die( 'سازمان پیدا نشد.', '', array( 'response' => 404, 'back_link' => true ) );
		}
		return $org;
	}

	private static function do_org_new( array $in ): array {
		$id = Orgs::create( (string) ( $in['name'] ?? '' ) );
		self::flash( $id ? 'سازمان ساخته شد. مدیرش را معرفی کنید و دسترسی‌ها را ببینید.' : 'نام سازمان را بنویسید.', $id ? 'ok' : 'bad' );
		return array( 'tab' => 'orgs' ) + ( $id ? array( 'org' => $id ) : array() );
	}

	private static function do_org_save( array $in ): array {
		$org  = self::org( $in );
		$name = mb_substr( trim( Util::text( sanitize_text_field( $in['name'] ?? '' ) ) ), 0, 150 );
		Orgs::update( $org['id'], array( 'name' => $name ?: $org['name'], 'config' => Orgs::clean_config( (array) ( $in['c'] ?? array() ) ) + array_intersect_key( $org['config'], array( 'auto' => 1, 'off_id' => 1 ) ), 'info' => Orgs::clean_info( (array) ( $in['info'] ?? array() ) ) ) );
		Orgs::sync_discount( Orgs::get( $org['id'] ) );
		Orgs::log( $org['id'], 'edit' );
		self::flash( 'ذخیره شد.' );
		return array( 'tab' => 'orgs', 'org' => $org['id'] );
	}

	private static function do_org_status( array $in ): array {
		$org = self::org( $in );
		Orgs::update( $org['id'], array( 'status' => 'paused' === ( $in['to'] ?? '' ) ? 'paused' : 'active' ) );
		Orgs::sync_discount( Orgs::get( $org['id'] ) );
		Orgs::log( $org['id'], 'edit', 'paused' === ( $in['to'] ?? '' ) ? 'توقف پنل' : 'فعال شدن پنل' );
		return array( 'tab' => 'orgs', 'org' => $org['id'] );
	}

	/** Find or make the manager's account. Staff accounts of the shop are never turned into one. */
	private static function do_org_manager( array $in ): array {
		$org    = self::org( $in );
		$to     = array( 'tab' => 'orgs', 'org' => $org['id'] );
		$mobile = Util::mobile( $in['mobile'] ?? '' );
		$parts  = preg_split( '/\s+/u', trim( Util::text( sanitize_text_field( $in['name'] ?? '' ) ) ), 2 );
		if ( ! current_user_can( 'promote_users' ) || '' === $mobile ) {
			self::flash( '' === $mobile ? 'شماره موبایل درست نیست.' : 'اجازهٔ تغییر نقش کاربران را ندارید.', 'bad' );
			return $to;
		}
		$uid = Wallet::owner( $mobile );
		if ( ! $uid ) {
			[ , $uid ] = Accounts::ensure( $mobile, array( 'first_name' => $parts[0] ?? '', 'last_name' => $parts[1] ?? '', 'email' => sanitize_email( $in['email'] ?? '' ) ) );
		}
		if ( ! $uid || user_can( $uid, 'edit_posts' ) || user_can( $uid, Plugin::CAP ) ) {
			self::flash( 'این شماره به حسابی تعلق دارد که نمی‌شود خودکار مدیر سازمان کرد (کارمند فروشگاه، یا شماره‌ای که تأیید نشده). از «کاربران ← ویرایش»، نقش «مدیر سازمان» را به حساب درست بدهید.', 'bad' );
			return $to;
		}
		$other = Orgs::of_manager( $uid );
		if ( $other && $other['id'] !== $org['id'] ) {
			self::flash( 'این شخص مدیر «' . $other['name'] . '» است. اول دسترسی آنجا را قطع کنید.', 'bad' );
			return $to;
		}
		( new \WP_User( $uid ) )->set_role( Orgs::ROLE );
		Orgs::assign( $uid, $org['id'], sanitize_key( $in['level'] ?? 'full' ) );
		Orgs::log( $org['id'], 'edit', 'مدیر تازه: ' . get_userdata( $uid )->display_name );
		self::flash( 'دسترسی داده شد. نشانی پنل را برایش بفرستید.' );
		return $to;
	}

	/** «کاربران ← مدیر سازمان شود»: works for accounts without an email too, which WordPress's own form refuses. */
	private static function do_org_make( array $in ): array {
		$uid  = absint( $in['user'] ?? 0 );
		$user = $uid ? get_userdata( $uid ) : false;
		$back = array( 'tab' => 'orgs' );
		if ( ! $user || ! current_user_can( 'promote_users' ) || Org_Signup::is_staff( $uid ) || Orgs::of_manager( $uid ) ) {
			self::flash( 'این حساب را نمی‌شود مدیر سازمان کرد.', 'bad' );
			return $back;
		}
		$org = absint( $in['org'] ?? 0 );
		$org = $org ? ( Orgs::get( $org )['id'] ?? 0 ) : Orgs::create( is_string( $in['name'] ?? null ) ? $in['name'] : '' );
		if ( ! $org ) {
			self::flash( 'نام سازمان را بنویسید یا از فهرست انتخاب کنید.', 'bad' );
			return $back + array( 'make' => $uid );
		}
		$user->set_role( Orgs::ROLE );
		Orgs::assign( $uid, $org, sanitize_key( $in['level'] ?? 'full' ) );
		Orgs::log( $org, 'edit', 'مدیر تازه: ' . $user->display_name );
		self::flash( 'پنل برای «' . $user->display_name . '» باز شد. دسترسی‌ها و سقف‌ها را ببینید.' );
		return $back + array( 'org' => $org );
	}

	/** Answer to an organization that registered itself on the site. */
	private static function do_org_join( array $in ): array {
		$uid = absint( $in['user'] ?? 0 );
		if ( ! current_user_can( 'promote_users' ) ) {
			self::flash( 'اجازهٔ تغییر نقش کاربران را ندارید.', 'bad' );
			return array( 'tab' => 'orgs' );
		}
		if ( empty( $in['yes'] ) ) {
			$ok = Org_Signup::reject( $uid, is_string( $in['reason'] ?? null ) ? $in['reason'] : '' );
			self::flash( $ok ? 'درخواست رد شد و به متقاضی خبر داده شد.' : 'این درخواست قبلاً پاسخ داده شده است.', $ok ? 'ok' : 'bad' );
			return array( 'tab' => 'orgs' );
		}
		$org = Org_Signup::approve( $uid, absint( $in['org'] ?? 0 ) );
		if ( is_wp_error( $org ) ) {
			self::flash( $org->get_error_message(), 'bad' );
			return array( 'tab' => 'orgs' );
		}
		self::flash( 'پنل باز شد و به مدیر سازمان خبر داده شد. دسترسی‌ها و سقف‌ها را ببینید.' );
		return array( 'tab' => 'orgs', 'org' => $org );
	}

	private static function do_org_unlink( array $in ): array {
		$org = self::org( $in );
		$uid = absint( $in['user'] ?? 0 );
		if ( current_user_can( 'promote_users' ) && ( Orgs::of_manager( $uid )['id'] ?? 0 ) === $org['id'] ) {
			( new \WP_User( $uid ) )->set_role( 'customer' );
			Orgs::log( $org['id'], 'edit', 'قطع دسترسی ' . get_userdata( $uid )->display_name );
			self::flash( 'دسترسی قطع شد.' );
		}
		return array( 'tab' => 'orgs', 'org' => $org['id'] );
	}

	private static function do_org_share( array $in ): array {
		$org  = self::org( $in );
		$on   = ! empty( $in['on'] );
		$days = absint( $in['days'] ?? 30 );
		Orgs::update( $org['id'], array( 'share' => $on ? wp_generate_password( 40, false ) : '', 'share_until' => $on && $days ? Util::now( $days * DAY_IN_SECONDS ) : null ) );
		Orgs::log( $org['id'], 'share', $on ? 'ساخته شد' : 'خاموش شد' );
		self::flash( $on ? 'لینک گزارش ساخته شد.' : 'لینک خاموش شد و دیگر باز نمی‌شود.' );
		return array( 'tab' => 'orgs', 'org' => $org['id'] );
	}

	private static function do_org_credit( array $in ): array {
		$org = self::org( $in );
		$ok  = Org_Credit::by_shop( $org, sanitize_key( $in['kind'] ?? '' ), Util::amount( $in['amount'] ?? 0 ) * ( 'minus' === ( $in['sign'] ?? '' ) ? -1 : 1 ), mb_substr( sanitize_text_field( $in['note'] ?? '' ), 0, 180 ) );
		self::flash( is_wp_error( $ok ) ? $ok->get_error_message() : 'ثبت شد.', is_wp_error( $ok ) ? 'bad' : 'ok' );
		return array( 'tab' => 'orgs', 'org' => $org['id'] );
	}

	private static function do_org_answer( array $in ): ?array {
		self::flash( Org_Credit::answer( absint( $in['id'] ?? 0 ), ! empty( $in['yes'] ) ) ? 'پاسخ ثبت شد.' : 'این درخواست قبلاً پاسخ داده شده است.' );
		return null;
	}

	private static function do_org_bill( array $in ): array {
		$org = self::org( $in );
		$id  = Org_Bills::issue( $org, sanitize_text_field( $in['period'] ?? '' ) );
		self::flash( is_wp_error( $id ) ? $id->get_error_message() : 'صورت‌حساب صادر شد.', is_wp_error( $id ) ? 'bad' : 'ok' );
		return array( 'tab' => 'orgs', 'org' => $org['id'] );
	}

	private static function do_org_bill_paid( array $in ): ?array {
		self::flash( Org_Bills::paid( absint( $in['id'] ?? 0 ), 'ثبت دستی توسط ' . wp_get_current_user()->display_name ) ? 'پرداخت ثبت شد.' : 'این صورت‌حساب باز نیست.' );
		return null;
	}

	private static function do_org_bill_void( array $in ): ?array {
		self::flash( Org_Bills::void( absint( $in['id'] ?? 0 ) ) ? 'صورت‌حساب باطل شد.' : 'فقط صورت‌حساب پرداخت‌نشده باطل می‌شود.' );
		return null;
	}

	private static function do_settings_wallet( array $in ): array {
		Util::save_settings( array( 'wallet_on' => empty( $in['on'] ) ? 0 : 1 ) );
		update_option( 'smartdeal_flush', 1, false );
		DB::log( 'settings', 0, 'edit', 'کیف پول' );
		self::flash( empty( $in['on'] ) ? 'کیف پول خاموش شد. موجودی‌ها محفوظ است.' : 'کیف پول روشن شد.' );
		return array( 'tab' => 'wallet' );
	}

	/** One person typed by hand; the same path as a one-row sheet. */
	private static function do_member_add( array $in ): array {
		$id   = absint( $in['list'] ?? 0 );
		$cols = array( 'mobile' => 'موبایل', 'first' => 'نام', 'last' => 'نام خانوادگی', 'nid' => 'کد ملی', 'email' => 'ایمیل', 'state' => 'استان', 'city' => 'شهر', 'address' => 'آدرس', 'postcode' => 'کد پستی', 'amount' => 'اعتبار' );
		$row  = array_map( static fn( $k ) => sanitize_text_field( is_scalar( $in[ $k ] ?? '' ) ? (string) ( $in[ $k ] ?? '' ) : '' ), array_keys( $cols ) );
		if ( ! isset( Lists::options()[ $id ] ) || '' === Util::mobile( $row[0] ) ) {
			self::flash( 'شماره موبایل درست نیست.', 'bad' );
		} else {
			$make = ! empty( $in['accounts'] );
			$r    = Lists::import_rows( $id, array( array_values( $cols ), $row ), 'auto', $make );
			if ( $make ) {
				Accounts::queue( $id );
			}
			self::flash( $r['added'] ? 'اضافه شد. اگر کمپین این گروه قبلاً ارسال شده، از صفحهٔ گزارش کمپین «ارسال به افراد جدید» را بزنید.' : 'این شماره از قبل در گروه بود؛ مشخصاتش به‌روز شد.' );
		}
		return array( 'tab' => 'customers', 'list' => $id );
	}

	private static function do_list_accounts( array $in ): array {
		$id = absint( $in['id'] ?? 0 );
		$n  = Accounts::queue( $id );
		self::flash( $n ? 'ساخت حساب برای ' . Util::num( $n ) . ' نفر در پس‌زمینه شروع شد.' : 'کسی بدون حساب نمانده است.' );
		return array( 'tab' => 'customers', 'list' => $id );
	}

	/** People added to the group after the campaign went out. Earlier recipients are skipped by their unique key. */
	private static function do_campaign_rest( array $in ): array {
		$c = Campaigns::get( absint( $in['id'] ?? 0 ) );
		if ( $c && 'once' === $c['kind'] && in_array( $c['status'], array( 'active', 'finished' ), true ) && $c['last_run'] ) {
			Runner::send_rest( $c['id'] );
			self::flash( 'ارسال به افراد جدید شروع شد؛ کسانی که قبلاً کد گرفته‌اند دوباره کد نمی‌گیرند.' );
		}
		return array( 'tab' => 'reports', 'campaign' => $c['id'] ?? 0 );
	}

	private static function do_sample(): void {
		[ $rows, $guide ] = Admin_Import::sample();
		Export::send( 'sample', $rows, 'xlsx', array( 'text' => array( 0, 1, 7, 9 ), 'guide' => $guide ) );
	}

	private static function do_list_delete( array $in ): array {
		Lists::delete( absint( $in['id'] ?? 0 ) );
		self::flash( 'گروه حذف شد.' );
		return array( 'tab' => 'customers' );
	}

	private static function do_member_delete( array $in ): array {
		global $wpdb;
		$m = $wpdb->get_row( $wpdb->prepare( 'SELECT m.mobile, o.id oid FROM ' . DB::t( 'list_members' ) . ' m JOIN ' . DB::t( 'orgs' ) . ' o ON o.list_id = m.list_id WHERE m.id = %d', absint( $in['id'] ?? 0 ) ) ); // phpcs:ignore
		if ( $m && '' !== $m->mobile && current_user_can( Plugin::CAP_SETTINGS ) ) {
			Org_Salary::leave( Orgs::get( (int) $m->oid ), $m->mobile );
		}
		$wpdb->delete( DB::t( 'list_members' ), array( 'id' => absint( $in['id'] ?? 0 ) ) );
		return array( 'tab' => 'customers', 'list' => absint( $in['list'] ?? 0 ) );
	}

	private static function do_code_revoke( array $in ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'issues' ) . ' WHERE id = %d', absint( $in['id'] ?? 0 ) ), ARRAY_A ); // phpcs:ignore
		if ( $row && 'issued' === $row['status'] ) {
			// Only a one-time code owns its coupon; a shared code must survive.
			if ( (int) get_post_meta( (int) $row['coupon_id'], Coupons::META_ISSUE, true ) === (int) $row['id'] ) {
				wp_trash_post( (int) $row['coupon_id'] );
			}
			$wpdb->update( DB::t( 'issues' ), array( 'status' => 'revoked' ), array( 'id' => $row['id'] ) );
			DB::log( 'code', (int) $row['id'], 'revoke', $row['code'] );
			self::flash( 'کد باطل شد.' );
		}
		return null;
	}

	private static function do_message_retry( array $in ): ?array {
		$where = array();
		if ( ! empty( $in['id'] ) ) {
			$where['id'] = absint( $in['id'] );
		} elseif ( ! empty( $in['campaign'] ) ) {
			$where['campaign_id'] = absint( $in['campaign'] );
		}
		self::flash( Util::num( Messages::retry( $where ) ) . ' پیام دوباره در صف ارسال قرار گرفت.' );
		return null;
	}

	private static function do_remind( array $in ): array {
		$c = Campaigns::get( absint( $in['id'] ?? 0 ) );
		if ( ! $c || in_array( $c['status'], array( 'cancelled', 'paused', 'draft' ), true ) ) {
			self::flash( 'این کمپین فعال نیست؛ یادآوری ارسال نشد.', 'bad' );
		} else {
			$n = Messages::remind( $c['id'] );
			self::flash( $n ? 'یادآوری برای ' . Util::num( $n ) . ' پیام در صف ارسال قرار گرفت.' : 'کسی برای یادآوری نبود. به هر نفر حداکثر روزی یک پیام یادآوری می‌رود.', $n ? 'ok' : 'warn' );
		}
		return array( 'tab' => 'reports', 'campaign' => absint( $in['id'] ?? 0 ) );
	}

	private static function do_export( array $in ): ?array {
		Admin_Pages::export( sanitize_key( $in['what'] ?? '' ), 'xlsx' === ( $in['format'] ?? '' ) ? 'xlsx' : 'csv', $in );
		return null;
	}

	private static function do_settings( array $in ): array {
		$d   = Util::defaults();
		$s   = is_array( $in['s'] ?? null ) ? $in['s'] : array();
		$out = array();
		foreach ( $d as $k => $def ) {
			if ( ! isset( $s[ $k ] ) && preg_match( '/^(gift|cb|club|pt|wh|shield|refill|abuse)_|^shield$/', $k ) ) {
				continue; // Lives on another page.
			}
			$v = $s[ $k ] ?? '';
			if ( in_array( $k, array( 'sms_key', 'smtp_pass' ), true ) ) {
				$v = trim( (string) $v );
				if ( '' !== $v ) { // Empty = keep the saved secret.
					$out[ $k ] = Util::encrypt( sanitize_text_field( $v ) );
				} elseif ( ! empty( $s[ $k . '_clear' ] ) ) {
					$out[ $k ] = '';
				}
			} elseif ( is_int( $def ) ) {
				$out[ $k ] = (int) Util::amount( $v );
			} else {
				$out[ $k ] = in_array( $k, array( 'email_footer', 'gift_amounts', 'gift_sms' ), true ) ? sanitize_textarea_field( (string) $v ) : sanitize_text_field( (string) $v );
			}
		}
		$allowed = array( 'sms_provider' => array( 'auto', 'kavenegar', 'smsir', 'melipayamak', 'off' ), 'smtp_secure' => array( 'tls', 'ssl', 'none' ), 'calendar' => array( 'jalali', 'gregorian' ), 'wallet_engine' => array( 'auto', 'own', 'external' ), 'org_join' => array_keys( Org_Signup::MODES ) );
		foreach ( $allowed as $k => $ok ) {
			$out[ $k ] = in_array( $out[ $k ], $ok, true ) ? $out[ $k ] : $d[ $k ];
		}
		$out['sms_line']     = (string) preg_replace( '/\D/', '', Util::digits( $out['sms_line'] ) );
		$out['from_email']   = Util::email( $out['from_email'] );
		$out['email_accent'] = sanitize_hex_color( $out['email_accent'] ) ?: $d['email_accent'];
		$out['window_from']  = min( 23, $out['window_from'] );
		$out['window_to']    = min( 24, $out['window_to'] );
		$out['batch']        = min( 200, max( 1, $out['batch'] ) );
		$out['attempts']     = min( 10, max( 1, $out['attempts'] ) );
		foreach ( array( 'birth_meta', 'nid_meta' ) as $k ) {
			$out[ $k ] = sanitize_key( $out[ $k ] );
		}
		$out['birth_meta'] = $out['birth_meta'] ?: $d['birth_meta'];
		$old               = Util::settings();
		$out['wallet_sms'] = '' !== $out['wallet_sms'] ? $out['wallet_sms'] : $d['wallet_sms'];
		if ( $out['gifts_on'] || $out['orgs_on'] ) {
			$out['wallet_on'] = 1; // Both hand out wallet money.
		}
		Util::save_settings( $out );
		array_map( array( Orgs::class, 'sync_discount' ), Orgs::all() );
		if ( $old['wallet_on'] !== $out['wallet_on'] || $old['my_codes'] !== $out['my_codes'] || $old['orgs_on'] !== $out['orgs_on'] ) {
			update_option( 'smartdeal_flush', 1, false );
		}
		if ( $old['birth_meta'] !== $out['birth_meta'] ) {
			Customers::restart_sync();
		}
		DB::log( 'settings', 0, 'edit' );
		self::flash( 'تنظیمات ذخیره شد.' );
		return array( 'tab' => 'settings' );
	}

	private static function do_settings_resync(): array {
		Customers::restart_sync();
		self::flash( 'بازخوانی مشتریان و سفارش‌ها در پس‌زمینه شروع شد.' );
		return array( 'tab' => 'settings' );
	}

	/* ---------- AJAX ---------- */

	private static function ajax_guard(): void {
		check_ajax_referer( 'smartdeal_admin', 'nonce' );
		if ( ! current_user_can( Plugin::CAP ) ) {
			wp_send_json_error( array( 'message' => 'اجازه ندارید.' ), 403 );
		}
	}

	public static function ajax_search(): void {
		self::ajax_guard();
		$q      = Util::text( Util::digits( self::q( 'q' ) ) );
		$source = sanitize_key( self::q( 'source' ) );
		$out    = array();
		if ( 'product' === $source ) {
			$ids = \WC_Data_Store::load( 'product' )->search_products( $q, '', true, false, 30 );
			foreach ( Ui::labels( 'product', $ids ) as $id => $label ) {
				$out[] = array( 'id' => $id, 'text' => $label );
			}
		} else {
			$tax = array( 'product_cat' => array( 'product_cat' ), 'product_tag' => array( 'product_tag' ), 'brand' => Coupons::brand_taxonomies(), 'attribute' => wc_get_attribute_taxonomy_names() )[ $source ] ?? array();
			$terms = $tax ? get_terms( array( 'taxonomy' => $tax, 'search' => $q, 'hide_empty' => false, 'number' => 40 ) ) : array();
			foreach ( is_array( $terms ) ? $terms : array() as $t ) {
				$out[] = array( 'id' => $t->term_id, 'text' => Ui::term_label( $t ) );
			}
		}
		wp_send_json( array( 'results' => $out ) );
	}

	/** Live «how many people» for the audience builder. */
	public static function ajax_audience(): void {
		self::ajax_guard();
		$in   = wp_unslash( $_POST ); // phpcs:ignore
		$mode = in_array( $in['mode'] ?? '', array( 'all', 'lists', 'conditions', 'both' ), true ) ? $in['mode'] : 'all';
		$a    = array( 'mode' => $mode, 'lists' => Util::ids( $in['lists'] ?? array() ), 'groups' => Segments::sanitize( json_decode( (string) ( $in['groups'] ?? '' ), true ) ) );
		$kind = sanitize_key( $in['kind'] ?? '' );
		$c    = array( 'id' => absint( $in['id'] ?? 0 ), 'kind' => $kind, 'config' => Campaigns::merge( Campaigns::defaults(), array( 'audience' => $a, 'trig' => array( 'days_before' => absint( $in['days_before'] ?? 3 ), 'cooldown' => absint( $in['cooldown'] ?? 0 ) ) ) ) );
		$a    = Runner::audience( $c );
		$sql  = Runner::kind_sql( $c );
		$n    = Segments::count( $a, $sql );
		$out  = array( 'text' => Util::num( $n['n'] ) . ' نفر', 'detail' => Util::num( $n['m'] ) . ' نفر موبایل و ' . Util::num( $n['e'] ) . ' نفر ایمیل دارند', 'rows' => array() );
		if ( ! empty( $in['preview'] ) ) {
			foreach ( Segments::page( $a, 0, 20, $sql )[0] as $p ) {
				$out['rows'][] = array(
					trim( $p['first_name'] . ' ' . $p['last_name'] ) ?: '—',
					Util::fa( $p['mobile'] ) ?: '—',
					Util::num( $p['orders'] ?? 0 ),
					Util::price( $p['spent'] ?? 0 ),
					! empty( $p['last_order'] ) ? Util::date( Util::ts( $p['last_order'] ) ) : '—',
				);
			}
		}
		wp_send_json_success( $out );
	}

	/** Send a saved campaign's message to the admin's own mobile/email with a sample code. */
	public static function ajax_test(): void {
		self::ajax_guard();
		$c       = Campaigns::get( absint( $_POST['id'] ?? 0 ) ); // phpcs:ignore
		$channel = 'email' === ( $_POST['channel'] ?? '' ) ? 'email' : 'sms'; // phpcs:ignore
		$raw     = sanitize_text_field( wp_unslash( (string) ( $_POST['to'] ?? '' ) ) ); // phpcs:ignore
		$to      = 'sms' === $channel ? Util::mobile( $raw ) : Util::email( $raw );
		if ( ! $c || '' === $to ) {
			wp_send_json_error( array( 'message' => 'sms' === $channel ? 'شماره موبایل درست نیست.' : 'ایمیل درست نیست.' ) );
		}
		$days = $c['config']['coupon']['valid_days'];
		$r    = Messages::send( $c, array( 'first_name' => 'سارا', 'last_name' => 'محمدی', 'code' => 'none' === $c['config']['coupon']['mode'] ? '' : 'TEST-123456', 'expires_at' => $days ? Util::now( $days * DAY_IN_SECONDS ) : null, 'context' => '' ), $channel, $to );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => 'ارسال شد. کد داخل پیام آزمایشی است و کار نمی‌کند.' ) );
	}
}
