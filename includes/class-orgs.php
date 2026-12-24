<?php
/**
 * Client organizations: who they are, what their managers may do, and within which limits.
 *
 * The people of an organization are the members of one group (class Lists), so campaigns, codes and the
 * Excel import work for them unchanged.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Orgs {
	public const ROLE   = 'smartdeal_org';
	public const META   = '_smartdeal_org';       // User → organization id; order → organization id.
	public const LEVEL  = '_smartdeal_org_level'; // full|view.
	public const LEVELS = array( 'full' => 'مدیر (طبق دسترسی‌های سازمان)', 'view' => 'فقط مشاهده و گزارش' );

	/** What the shop can allow, grouped for the form. */
	public const PERMS = array(
		'کارکنان'       => array( 'members' => 'افزودن، ویرایش و حذف کارکنان', 'import' => 'ورود کارکنان با اکسل' ),
		'اعتبار'        => array( 'buy' => 'خرید اعتبار با پرداخت آنلاین', 'account' => 'درخواست اعتبار به حساب (پرداخت بعدی)', 'give' => 'تقسیم اعتبار بین کارکنان', 'take' => 'پس گرفتن اعتبار خرج‌نشده', 'auto' => 'شارژ خودکار ماهانه', 'sms' => 'ارسال پیامک هنگام شارژ' ),
		'پیش‌فاکتور'    => array( 'quote' => 'گرفتن پیش‌فاکتور و پرداخت آن با اعتبار یا آنلاین' ),
		'کسر از حقوق'   => array( 'salary' => 'تعیین سقف خرید از حقوق هر نفر', 'approve' => 'تأیید یا رد خریدهای از حقوق' ),
		'گزارش و مالی'  => array( 'reports' => 'دیدن گزارش مصرف', 'orders' => 'دیدن شماره و کالاهای هر خرید', 'export' => 'خروجی اکسل', 'bills' => 'دیدن و پرداخت صورت‌حساب', 'info' => 'ویرایش مشخصات حقوقی سازمان' ),
	);
	private const READ = array( 'reports', 'orders', 'export', 'bills' );

	/** 0 = no limit, except the two marked «off». */
	public const LIMITS = array(
		'members'       => array( 'حداکثر تعداد کارکنان', 'n', '' ),
		'person'        => array( 'سقف موجودی هر نفر', 'm', 'اعتبار سازمانی خرج‌نشدهٔ هر نفر از این بیشتر نمی‌شود.' ),
		'person_month'  => array( 'سقف شارژ هر نفر در ماه', 'm', '' ),
		'give_month'    => array( 'سقف کل تقسیم در ماه', 'm', '' ),
		'buy_min'       => array( 'حداقل هر خرید اعتبار', 'm', '' ),
		'buy_max'       => array( 'حداکثر هر خرید اعتبار', 'm', '' ),
		'buy_month'     => array( 'سقف خرید اعتبار در ماه', 'm', '' ),
		'credit_line'   => array( 'سقف بدهی «به حساب»', 'm', 'خالی یا صفر = خرید به حساب ممکن نیست.' ),
		'salary_person' => array( 'سقف بدهی هر نفر از حقوق', 'm', 'پیش‌فرض همهٔ کارکنان. خالی یا صفر = فقط کسانی که سقف جدا دارند.' ),
		'salary_total'  => array( 'سقف کل بدهی از حقوق', 'm', '' ),
		'salary_order'  => array( 'حداکثر هر خرید از حقوق', 'm', '' ),
		'parts'         => array( 'حداکثر تعداد قسط', 'n', 'خالی = یک قسط' ),
	);

	public static function init(): void {
		add_action( 'user_new_form', array( self::class, 'user_field' ) );
		add_action( 'show_user_profile', array( self::class, 'user_field' ) );
		add_action( 'edit_user_profile', array( self::class, 'user_field' ) );
		add_action( 'user_register', array( self::class, 'user_save' ), 20 );
		add_action( 'edit_user_profile_update', array( self::class, 'user_save' ) );
		add_action( 'set_user_role', array( self::class, 'on_role' ), 10, 2 );
	}

	public static function on(): bool {
		return (bool) Util::get( 'orgs_on' );
	}

	/** Orders that sell money and no goods: organization credit, bills and gift cards. */
	public static function is_money_order( $order ): bool {
		return self::is_org_order( $order ) || Gifts::is_gift_order( $order );
	}

	/** Orders that buy credit or settle a bill; they are not sales. */
	public static function is_org_order( $order ): bool {
		return $order instanceof \WC_Order && (int) $order->get_meta( self::META ) > 0;
	}

	/* ---------- data ---------- */

	public static function default_config(): array {
		return array(
			'perms'      => array_fill_keys( array( 'members', 'import', 'buy', 'quote', 'give', 'take', 'auto', 'approve', 'reports', 'export', 'bills', 'info' ), 1 ),
			'limits'     => array_fill_keys( array_keys( self::LIMITS ), 0 ),
			'billing'    => 'buy', // buy = credit taken on account; use = only what the staff spent of it.
			'auto_ok'    => 0,     // On-account requests inside the line need no approval.
			'salary_on'  => 0,
			'salary_ok'  => 1,     // The organization approves every purchase from salary.
			'salary_day' => 25,    // Purchases after this day of the month start with next month's salary.
			'sign'       => 'sms', // sms|tick|off: consent of the employee.
			'sign_text'  => '',
			'cats'       => array(), // Organization credit pays only for these categories; empty = everything.
			'ex_cats'    => array(),
			'off'        => 0,       // Staff discount, percent.
			'off_id'     => 0,       // The campaign behind it.
			'auto'       => array(), // Org_Auto.
			'auto_bill'  => 1,
			'due_days'   => 10,
			'overdue'    => 1,     // An overdue bill stops new on-account credit and salary purchases.
			'accounts'   => 1,
			'color'      => '#14532d',
			'logo'       => '',
		);
	}

	public static function default_info(): array {
		return array( 'legal' => '', 'national_id' => '', 'economic' => '', 'phone' => '', 'postcode' => '', 'address' => '' );
	}

	public static function hydrate( array $r ): array {
		$c             = json_decode( (string) $r['config'], true );
		$c             = is_array( $c ) ? $c : array();
		$d             = self::default_config();
		$r['config']   = array_merge( $d, $c );
		$r['config']['limits'] = array_merge( $d['limits'], (array) ( $c['limits'] ?? array() ) );
		$r['config']['perms']  = array_filter( (array) ( $c['perms'] ?? $d['perms'] ) );
		$info          = json_decode( (string) $r['info'], true );
		$r['info']     = array_merge( self::default_info(), is_array( $info ) ? $info : array() );
		$r['id']       = (int) $r['id'];
		$r['list_id']  = (int) $r['list_id'];
		return $r;
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		$r = $id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'orgs' ) . ' WHERE id = %d', $id ), ARRAY_A ) : null; // phpcs:ignore
		return $r ? self::hydrate( $r ) : null;
	}

	public static function by_slug( string $slug ): ?array {
		global $wpdb;
		$r = '' !== $slug ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'orgs' ) . ' WHERE slug = %s', $slug ), ARRAY_A ) : null; // phpcs:ignore
		return $r ? self::hydrate( $r ) : null;
	}

	/** @return array[] */
	public static function all(): array {
		global $wpdb;
		return array_map( array( self::class, 'hydrate' ), (array) $wpdb->get_results( 'SELECT * FROM ' . DB::t( 'orgs' ) . ' ORDER BY name, id', ARRAY_A ) ); // phpcs:ignore
	}

	public static function create( string $name ): int {
		global $wpdb;
		$name = mb_substr( trim( Util::text( sanitize_text_field( $name ) ) ), 0, 150 );
		if ( '' === $name ) {
			return 0;
		}
		// An unguessable address: it is not a password, but it should not be a list of clients either.
		$wpdb->insert(
			DB::t( 'orgs' ),
			array(
				'uid'        => strtolower( wp_generate_password( 12, false ) ),
				'name'       => $name,
				'slug'       => strtolower( wp_generate_password( 10, false ) ),
				'list_id'    => Lists::create( $name ),
				'info'       => wp_json_encode( self::default_info() ),
				'config'     => wp_json_encode( self::default_config() ),
				'created_at' => Util::now(),
			)
		);
		$id = (int) $wpdb->insert_id;
		self::log( $id, 'create', $name );
		return $id;
	}

	public static function update( int $id, array $data ): void {
		global $wpdb;
		foreach ( array( 'info', 'config' ) as $k ) {
			if ( isset( $data[ $k ] ) ) {
				$data[ $k ] = wp_json_encode( $data[ $k ], JSON_UNESCAPED_UNICODE );
			}
		}
		$wpdb->update( DB::t( 'orgs' ), $data, array( 'id' => $id ) );
	}

	public static function clean_info( array $in ): array {
		$out = array();
		foreach ( array_keys( self::default_info() ) as $k ) {
			$v         = is_scalar( $in[ $k ] ?? '' ) ? (string) ( $in[ $k ] ?? '' ) : '';
			$out[ $k ] = in_array( $k, array( 'legal', 'address' ), true ) ? mb_substr( Util::text( sanitize_text_field( $v ) ), 0, 400 ) : substr( (string) preg_replace( '/[^\d\-]/', '', Util::digits( $v ) ), 0, 20 );
		}
		return $out;
	}

	public static function clean_config( array $in ): array {
		$d   = self::default_config();
		$out = array( 'perms' => array(), 'limits' => array() );
		foreach ( self::PERMS as $group ) {
			foreach ( array_keys( $group ) as $k ) {
				$out['perms'][ $k ] = empty( $in['perms'][ $k ] ) ? 0 : 1;
			}
		}
		foreach ( array_keys( self::LIMITS ) as $k ) {
			$out['limits'][ $k ] = Util::amount( $in['limits'][ $k ] ?? 0 );
		}
		$out['limits']['parts'] = min( 24, (int) $out['limits']['parts'] );
		foreach ( array( 'auto_ok', 'salary_on', 'salary_ok', 'auto_bill', 'overdue', 'accounts' ) as $k ) {
			$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		$out['sign']      = isset( Consent::MODES[ $in['sign'] ?? '' ] ) ? $in['sign'] : 'sms';
		$out['sign_text'] = mb_substr( trim( Util::text( sanitize_textarea_field( is_scalar( $in['sign_text'] ?? '' ) ? (string) ( $in['sign_text'] ?? '' ) : '' ) ) ), 0, 2000 );
		$out['cats']      = Util::ids( $in['cats'] ?? array() );
		$out['ex_cats']   = Util::ids( $in['ex_cats'] ?? array() );
		$out['off']       = min( 100, Util::amount( $in['off'] ?? 0 ) );
		$out['billing']    = 'use' === ( $in['billing'] ?? '' ) ? 'use' : 'buy';
		$out['salary_day'] = min( 31, max( 1, (int) Util::amount( $in['salary_day'] ?? 25 ) ) );
		$out['due_days']   = min( 180, (int) Util::amount( $in['due_days'] ?? 10 ) );
		$out['color']      = sanitize_hex_color( (string) ( $in['color'] ?? '' ) ) ?: $d['color'];
		$out['logo']       = esc_url_raw( (string) ( $in['logo'] ?? '' ), array( 'http', 'https' ) );
		return $out;
	}

	public static function log( int $org, string $action, string $note = '' ): void {
		DB::log( 'org', $org, $action, $note );
	}

	/* ---------- managers ---------- */

	/** Organization this account manages; null for everybody else. */
	public static function of_manager( int $user_id ): ?array {
		$user = $user_id ? get_userdata( $user_id ) : false;
		if ( ! $user || ! in_array( self::ROLE, (array) $user->roles, true ) ) {
			return null;
		}
		return self::get( (int) get_user_meta( $user_id, self::META, true ) );
	}

	/** @return \WP_User[] */
	public static function managers( int $org ): array {
		return get_users( array( 'role' => self::ROLE, 'meta_key' => self::META, 'meta_value' => $org, 'number' => 50 ) ); // phpcs:ignore
	}

	/** May the current visitor do this in this organization? */
	public static function can( array $org, string $perm, ?int $user_id = null ): bool {
		$user_id = $user_id ?? get_current_user_id();
		if ( empty( $org['config']['perms'][ $perm ] ) ) {
			return false;
		}
		if ( in_array( $perm, self::READ, true ) ) {
			return true;
		}
		return 'active' === $org['status'] && ( user_can( $user_id, Plugin::CAP_SETTINGS ) || 'view' !== get_user_meta( $user_id, self::LEVEL, true ) );
	}

	public static function limit( array $org, string $key ): float {
		return (float) ( $org['config']['limits'][ $key ] ?? 0 );
	}

	public static function assign( int $user_id, int $org, string $level = 'full' ): void {
		Org_Signup::forget( $user_id );
		update_user_meta( $user_id, self::META, $org );
		update_user_meta( $user_id, self::LEVEL, isset( self::LEVELS[ $level ] ) ? $level : 'full' );
	}

	/** Losing the role also ends access; keeping the link would bring it back by surprise later. */
	public static function on_role( $user_id, $role ): void {
		if ( self::ROLE !== $role ) {
			delete_user_meta( (int) $user_id, self::META );
			delete_user_meta( (int) $user_id, self::LEVEL );
		}
	}

	/** «نام شرکت یا سازمان» under the role box; shown only while «مدیر سازمان» is chosen. */
	public static function user_field( $user ): void {
		if ( ! current_user_can( 'promote_users' ) || ! current_user_can( Plugin::CAP_SETTINGS ) ) {
			return;
		}
		$uid = $user instanceof \WP_User ? $user->ID : 0;
		if ( $uid && get_current_user_id() === $uid ) {
			return;
		}
		$org = $uid ? self::get( (int) get_user_meta( $uid, self::META, true ) ) : null;
		wp_nonce_field( 'smartdeal_org_user', 'smartdeal_org_nonce' );
		echo '<div id="smartdeal-org-field" dir="rtl"><h2>مدیر سازمان</h2><table class="form-table"><tr><th><label for="smartdeal_org">نام شرکت یا سازمان</label></th><td><input type="text" class="regular-text" id="smartdeal_org" name="smartdeal_org" list="smartdeal-orgs" autocomplete="off" value="' . esc_attr( $org['name'] ?? '' ) . '"><datalist id="smartdeal-orgs">';
		foreach ( self::all() as $o ) {
			echo '<option value="' . esc_attr( $o['name'] ) . '"></option>';
		}
		echo '</datalist><p class="description">از فهرست انتخاب کنید یا نام تازه بنویسید تا سازمان ساخته شود. دسترسی‌ها و سقف‌ها در «تخفیف هوشمند ← سازمان‌ها» است.</p></td></tr><tr><th><label for="smartdeal_org_level">سطح دسترسی این شخص</label></th><td><select id="smartdeal_org_level" name="smartdeal_org_level">';
		$level = $uid ? (string) get_user_meta( $uid, self::LEVEL, true ) : 'full';
		foreach ( self::LEVELS as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $k, $level ?: 'full', false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr></table></div><script>(function(){var b=document.getElementById("smartdeal-org-field"),r=document.getElementById("role");function s(){if(r){b.hidden=r.value!=="' . esc_js( self::ROLE ) . '";}}if(r){r.addEventListener("change",s);var t=r.closest("table");if(t){t.after(b);}s();}}());</script>';
	}

	public static function user_save( $user_id ): void {
		if ( ! isset( $_POST['smartdeal_org'], $_POST['smartdeal_org_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['smartdeal_org_nonce'] ), 'smartdeal_org_user' ) || ! current_user_can( 'promote_users' ) || ! current_user_can( Plugin::CAP_SETTINGS ) ) {
			return;
		}
		$role = isset( $_POST['role'] ) ? sanitize_key( $_POST['role'] ) : '';
		$name = trim( Util::text( sanitize_text_field( wp_unslash( $_POST['smartdeal_org'] ) ) ) );
		if ( self::ROLE !== $role || '' === $name ) {
			return;
		}
		$id = self::by_name( $name ) ?: self::create( $name );
		self::assign( (int) $user_id, $id, sanitize_key( $_POST['smartdeal_org_level'] ?? 'full' ) );
	}

	public static function by_name( string $name ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . DB::t( 'orgs' ) . ' WHERE name = %s ORDER BY id LIMIT 1', $name ) ); // phpcs:ignore
	}

	/* ---------- people ---------- */

	/** Rows of the organization's staff. Only numbers typed by the organization or the shop count. */
	public static function members( array $org, string $search = '', string $dept = '', bool $active = false ): array {
		global $wpdb;
		$w = $wpdb->prepare( "list_id = %d AND type = 'mobile'", $org['list_id'] ) . ( $active ? ' AND active = 1' : '' );
		$q = trim( Util::text( Util::digits( $search ) ) );
		if ( '' !== $q ) {
			$like = '%' . $wpdb->esc_like( $q ) . '%';
			$w   .= $wpdb->prepare( " AND (mobile LIKE %s OR CONCAT(name,' ',last_name) LIKE %s OR code = %s)", $like, $like, $q );
		}
		if ( '' !== $dept ) {
			$w .= $wpdb->prepare( ' AND dept = %s', $dept );
		}
		return (array) $wpdb->get_results( 'SELECT * FROM ' . DB::t( 'list_members' ) . " WHERE $w ORDER BY last_name, name, id LIMIT 20000", ARRAY_A ); // phpcs:ignore
	}

	public static function count( array $org ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DB::t( 'list_members' ) . " WHERE list_id = %d AND type = 'mobile' AND active = 1", $org['list_id'] ) ); // phpcs:ignore
	}

	/** @return string[] */
	public static function depts( array $org ): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT dept FROM ' . DB::t( 'list_members' ) . " WHERE list_id = %d AND dept <> '' ORDER BY dept", $org['list_id'] ) ); // phpcs:ignore
	}

	public static function name( array $m ): string {
		return trim( ( $m['name'] ?? '' ) . ' ' . ( $m['last_name'] ?? '' ) ) ?: 'بدون نام';
	}

	/** Active organizations whose staff include this account (by its SMS-proven number). @return array[] org + member */
	public static function of_employee( int $user_id ): array {
		global $wpdb;
		$mobile = self::on() && $user_id ? Customers::verified_mobile( $user_id ) : '';
		if ( '' === $mobile ) {
			return array();
		}
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT o.id oid, m.* FROM ' . DB::t( 'orgs' ) . ' o JOIN ' . DB::t( 'list_members' ) . " m ON m.list_id = o.list_id WHERE o.status = 'active' AND m.active = 1 AND m.type = 'mobile' AND m.value = %s ORDER BY o.id", $mobile ), ARRAY_A ) as $m ) { // phpcs:ignore
			$out[] = array( 'org' => self::get( (int) $m['oid'] ), 'member' => $m );
		}
		return $out;
	}

	/* ---------- months ---------- */

	/** «1405-10» in the shop's calendar. */
	public static function period( ?int $ts = null, int $add = 0 ): string {
		$ts         = $ts ?? time();
		[ $y, $m ]  = Util::is_jalali() ? Jalali::parts( $ts ) : array_map( 'intval', explode( '-', Util::raw_date( 'Y-n', $ts ) ) );
		$i          = $y * 12 + $m - 1 + $add;
		return sprintf( '%04d-%02d', intdiv( $i, 12 ), $i % 12 + 1 );
	}

	/** @return array{0:int,1:int} first second of the month, first second of the next one */
	public static function bounds( string $period ): array {
		[ $y, $m ] = array_map( 'intval', explode( '-', $period ) );
		$i         = $y * 12 + $m;
		return array( Util::parse_date( sprintf( '%04d/%02d/01', $y, $m ) ), Util::parse_date( sprintf( '%04d/%02d/01', intdiv( $i, 12 ), $i % 12 + 1 ) ) );
	}

	/**
	 * Up to 1.4.0 a Persian-date plugin made this plugin convert dates twice, so months were saved as «0784-07».
	 * The distance between the wrong and the right month of the saving day puts every row back.
	 */
	public static function repair_periods(): void {
		global $wpdb;
		$index = static fn( array $p ): int => $p[0] * 12 + $p[1] - 1;
		$fix   = static function ( string $period, int $saved ) use ( $index ): string {
			$real = Jalali::parts( $saved );
			$i    = $index( array_map( 'intval', explode( '-', $period ) ) ) + $index( $real ) - $index( Jalali::from_gregorian( ...$real ) );
			return sprintf( '%04d-%02d', intdiv( $i, 12 ), $i % 12 + 1 );
		};
		foreach ( array( 'org_dues', 'org_bills' ) as $t ) {
			foreach ( (array) $wpdb->get_results( 'SELECT id, period, created_at FROM ' . DB::t( $t ) . " WHERE period < '1000'" ) as $r ) { // phpcs:ignore
				$wpdb->update( DB::t( $t ), array( 'period' => $fix( $r->period, Util::ts( $r->created_at ) ) ), array( 'id' => $r->id ) );
			}
		}
		// Without this, a month that has already been charged would be charged again under its right name.
		foreach ( (array) $wpdb->get_col( "SELECT option_name FROM $wpdb->options WHERE option_name LIKE 'smartdeal\\_auto\\_%'" ) as $name ) { // phpcs:ignore
			$s = get_option( $name );
			if ( is_array( $s ) && preg_match( '/^(smartdeal_auto_\d+_)(0\d{3}-\d{2})$/', $name, $m ) ) {
				add_option( $m[1] . $fix( $m[2], (int) $s['at'] ), $s, '', false );
				delete_option( $name );
			}
		}
		foreach ( self::all() as $org ) {
			$a = (array) ( $org['config']['auto'] ?? array() );
			if ( '' !== ( $a['from'] ?? '' ) && $a['from'] < '1000' ) {
				$a['from'] = $fix( $a['from'], time() );
				self::update( $org['id'], array( 'config' => array( 'auto' => $a ) + $org['config'] ) );
			}
		}
	}

	public static function period_label( string $period ): string {
		[ $y, $m ] = array_map( 'intval', explode( '-', $period ) );
		return ( Util::is_jalali() ? ( Jalali::MONTHS[ $m ] ?? $m ) : date_i18n( 'F', gmmktime( 0, 0, 0, $m, 1 ) ) ) . ' ' . Util::fa( (string) $y );
	}

	/* ---------- events for the accounting plugin ---------- */

	/** Every money fact is stored once and announced once; a late accounting install can read them all. */
	public static function event( array $org, string $key, string $type, float $amount, array $more = array() ): void {
		self::record( $more + array( 'key' => $org['uid'] . '-' . $key, 'type' => $type, 'org_id' => $org['id'], 'org' => $org['info']['legal'] ?: $org['name'], 'amount' => $amount ) );
	}

	/** Keep one money fact for the accounting plugin and announce it. */
	public static function record( array $data ): void {
		global $wpdb;
		if ( abs( $data['amount'] ) < 0.01 ) {
			return;
		}
		$data += array( 'date' => Util::raw_date( 'Y-m-d', time() ), 'currency' => get_woocommerce_currency() );
		$new  = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . DB::t( 'org_events' ) . ' (ekey, data, created_at) VALUES (%s, %s, %s)', $data['key'], wp_json_encode( $data, JSON_UNESCAPED_UNICODE ), Util::now() ) ); // phpcs:ignore
		if ( $new ) {
			do_action( 'smartdeal_org_event', $data );
		}
	}

	/** @return array[] */
	public static function events( int $after = 0, int $limit = 200 ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, data FROM ' . DB::t( 'org_events' ) . ' WHERE id > %d ORDER BY id LIMIT %d', $after, $limit ), ARRAY_A ) as $r ) { // phpcs:ignore
			$out[] = array( 'id' => (int) $r['id'] ) + (array) json_decode( $r['data'], true );
		}
		return $out;
	}

	/* ---------- staff rules ---------- */

	public static function restricted( array $org ): bool {
		return (bool) ( $org['config']['cats'] || $org['config']['ex_cats'] );
	}

	/** May this organization's money pay for the product? */
	public static function allows( array $org, int $product_id ): bool {
		if ( ! self::restricted( $org ) ) {
			return true;
		}
		$mine = array();
		foreach ( wc_get_product_term_ids( $product_id, 'product_cat' ) as $id ) {
			$mine = array_merge( $mine, array( (int) $id ), get_ancestors( (int) $id, 'product_cat', 'taxonomy' ) );
		}
		return ( ! $org['config']['cats'] || array_intersect( $mine, $org['config']['cats'] ) ) && ! array_intersect( $mine, $org['config']['ex_cats'] );
	}

	/** The staff discount is an ordinary automatic campaign that only this group can use. */
	public static function sync_discount( array $org ): void {
		$c   = $org['config'];
		$old = $c['off_id'] ? Campaigns::get( (int) $c['off_id'] ) : null;
		$on  = $c['off'] > 0 && 'active' === $org['status'] && self::on();
		if ( ! $on && ! $old ) {
			return;
		}
		if ( ! $on ) {
			if ( 'active' === $old['status'] ) {
				Campaigns::set_status( $old['id'], 'paused', 'تخفیف سازمان خاموش شد' );
			}
			return;
		}
		$cfg = Campaigns::merge(
			$old ? $old['config'] : Campaigns::defaults(),
			array(
				'coupon' => array( 'mode' => 'shared', 'type' => 'percent', 'amount' => $c['off'], 'auto' => 1, 'per_user' => 0, 'code' => $old['config']['coupon']['code'] ?? '' ),
				'rules'  => array( 'lists' => array( $org['list_id'] ), 'cats' => $c['cats'], 'ex_cats' => $c['ex_cats'], 'logged_in' => 1 ),
			)
		);
		$id = Campaigns::save( $old['id'] ?? 0, 'تخفیف کارکنان ' . $org['name'], 'public', $cfg );
		Campaigns::set_status( $id, 'active' );
		if ( $id !== (int) $c['off_id'] ) {
			$c['off_id'] = $id;
			self::update( $org['id'], array( 'config' => $c ) );
		}
	}
}
