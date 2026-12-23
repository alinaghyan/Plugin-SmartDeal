<?php
/**
 * An organization asks for its own panel: public form, the shop's answer, and the state the applicant sees.
 *
 * Until the shop says yes, the request lives only on the applicant's account: no organization, no staff
 * group and no access exist for it.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Org_Signup {
	private const DATA  = '_smartdeal_org_ask';
	private const STATE = '_smartdeal_org_ask_state'; // pending|rejected.
	public const MODES  = array( 'approve' => 'باز است، با تأیید من', 'auto' => 'باز است و پنل بی‌درنگ ساخته می‌شود', 'off' => 'بسته است؛ فقط خودم سازمان می‌سازم' );
	/** Staff limit of a panel nobody has looked at. The shop can raise it. */
	private const AUTO_MEMBERS = 200;

	public static function init(): void {
		add_action( 'woocommerce_after_customer_login_form', array( self::class, 'invite' ) );
		add_action( 'woocommerce_account_dashboard', array( self::class, 'invite' ), 30 );
		add_shortcode( 'smartdeal_org_join', array( self::class, 'shortcode' ) );
		add_filter( 'user_row_actions', array( self::class, 'row_action' ), 10, 2 );
	}

	public static function mode(): string {
		return Orgs::on() ? (string) Util::get( 'org_join' ) : 'off';
	}

	public static function open(): bool {
		return in_array( self::mode(), array( 'approve', 'auto' ), true );
	}

	public static function url(): string {
		return Org_Panel::url( null, 'join' );
	}

	/** Accounts of the shop's own people must never lose their role to a public form. */
	public static function is_staff( int $user_id ): bool {
		return user_can( $user_id, 'edit_posts' ) || user_can( $user_id, 'manage_woocommerce' ) || user_can( $user_id, Plugin::CAP ) || user_can( $user_id, Plugin::CAP_SETTINGS );
	}

	/* ---------- the request ---------- */

	/** @return array{state:string,name:string,person:string,mobile:string,people:int,note:string,info:array,reason:string,at:string}|null */
	public static function of( int $user_id ): ?array {
		$state = $user_id ? (string) get_user_meta( $user_id, self::STATE, true ) : '';
		$d     = get_user_meta( $user_id, self::DATA, true );
		return in_array( $state, array( 'pending', 'rejected' ), true ) && is_array( $d ) ? array( 'state' => $state ) + $d : null;
	}

	/** @return array<int,array> user id => request */
	public static function waiting(): array {
		$out = array();
		foreach ( get_users( array( 'meta_key' => self::STATE, 'meta_value' => 'pending', 'fields' => 'ID', 'number' => 100, 'orderby' => 'ID' ) ) as $id ) { // phpcs:ignore
			$ask = self::of( (int) $id );
			if ( $ask ) {
				$out[ (int) $id ] = $ask;
			}
		}
		return $out;
	}

	public static function count(): int {
		global $wpdb;
		return self::open() ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->usermeta WHERE meta_key = %s AND meta_value = 'pending'", self::STATE ) ) : 0;
	}

	public static function forget( int $user_id ): void {
		delete_user_meta( $user_id, self::STATE );
		delete_user_meta( $user_id, self::DATA );
	}

	/** What was typed, cleaned; also used to fill the form again after an error. */
	public static function clean( array $in ): array {
		$s = static fn( string $k, int $max ): string => mb_substr( trim( Util::text( sanitize_text_field( is_scalar( $in[ $k ] ?? '' ) ? (string) ( $in[ $k ] ?? '' ) : '' ) ) ), 0, $max );
		return array(
			'name'   => $s( 'name', 150 ),
			'person' => $s( 'person', 100 ),
			'mobile' => Util::mobile( $s( 'mobile', 20 ) ),
			'email'  => Util::email( $s( 'email', 100 ) ),
			'people' => min( 100000, (int) Util::amount( $s( 'people', 12 ) ) ),
			'note'   => $s( 'note', 300 ),
			'info'   => Orgs::clean_info( is_array( $in['info'] ?? null ) ? $in['info'] : array() ),
		);
	}

	/**
	 * Register the request, making an account first for a visitor who has none.
	 *
	 * @return int|\WP_Error Organization id when the panel is ready, 0 when it waits for the shop.
	 */
	public static function submit( array $in ) {
		if ( ! self::open() ) {
			return new \WP_Error( 'org', 'ثبت سازمان از سایت بسته است.' );
		}
		$d   = self::clean( $in );
		$uid = get_current_user_id();
		if ( '' === $d['name'] || '' === $d['person'] ) {
			return new \WP_Error( 'org', 'نام سازمان و نام خودتان را بنویسید.' );
		}
		if ( '' === $d['mobile'] ) {
			return new \WP_Error( 'org', 'شماره موبایل درست نیست.' );
		}
		if ( $uid && ( self::is_staff( $uid ) || Orgs::of_manager( $uid ) ) ) {
			return new \WP_Error( 'org', 'این حساب نمی‌تواند سازمان تازه ثبت کند.' );
		}
		if ( $uid && 'pending' === ( self::of( $uid )['state'] ?? '' ) ) {
			return new \WP_Error( 'org', 'درخواست قبلی شما هنوز در حال بررسی است.' );
		}
		if ( ! Util::rate_limit( 'org_join|' . Util::ip(), 8, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'org', 'تعداد تلاش‌ها زیاد بود. یک ساعت دیگر امتحان کنید.' );
		}
		if ( ! $uid ) {
			$uid = self::account( $d, is_string( $in['pass'] ?? null ) ? $in['pass'] : '' );
			if ( is_wp_error( $uid ) ) {
				return $uid;
			}
		}
		$d += array( 'reason' => '', 'at' => Util::now() );
		update_user_meta( $uid, self::DATA, wp_slash( $d ) );
		update_user_meta( $uid, self::STATE, 'pending' );
		if ( 'auto' === self::mode() ) {
			$org = self::approve( $uid, 0, true );
			self::tell_shop( $d, true );
			return $org;
		}
		self::tell_shop( $d, false );
		return 0;
	}

	/** @return int|\WP_Error */
	private static function account( array $d, string $pass ) {
		if ( '' === $d['email'] ) {
			return new \WP_Error( 'org', 'ایمیل درست نیست.' );
		}
		if ( email_exists( $d['email'] ) ) {
			return new \WP_Error( 'org', 'با این ایمیل قبلاً حساب ساخته شده است. اول وارد شوید، بعد سازمان را ثبت کنید.' );
		}
		if ( strlen( $pass ) < 8 ) {
			return new \WP_Error( 'org', 'رمز عبور باید دست‌کم ۸ نویسه باشد.' );
		}
		$name = explode( ' ', $d['person'], 2 );
		// The typed number is unproven, so it is not written to the profile: SMS login finds accounts by it.
		$uid = wc_create_new_customer( $d['email'], wc_create_new_customer_username( $d['email'] ), $pass, array( 'first_name' => $name[0], 'last_name' => $name[1] ?? '', 'display_name' => $d['person'] ) );
		if ( is_wp_error( $uid ) ) {
			return new \WP_Error( 'org', wp_strip_all_tags( $uid->get_error_message() ) );
		}
		wc_set_customer_auth_cookie( $uid );
		wp_set_current_user( $uid );
		return $uid;
	}

	/* ---------- the answer ---------- */

	/** @return int|\WP_Error Organization id. $org = an organization that already exists, 0 = make a new one. */
	public static function approve( int $user_id, int $org = 0, bool $auto = false ) {
		$ask = self::of( $user_id );
		if ( ! $ask || self::is_staff( $user_id ) || Orgs::of_manager( $user_id ) ) {
			return new \WP_Error( 'org', 'این درخواست دیگر باز نیست.' );
		}
		if ( $org && ! Orgs::get( $org ) ) {
			return new \WP_Error( 'org', 'سازمان پیدا نشد.' );
		}
		// Only one of two simultaneous clicks gets past this line.
		if ( ! delete_user_meta( $user_id, self::STATE, 'pending' ) ) {
			return new \WP_Error( 'org', 'این درخواست قبلاً پاسخ داده شده است.' );
		}
		if ( ! $org ) {
			$org = Orgs::create( $ask['name'] );
			$new = Orgs::get( $org );
			if ( ! $new ) {
				update_user_meta( $user_id, self::STATE, 'pending' );
				return new \WP_Error( 'org', 'سازمان ساخته نشد. دوباره امتحان کنید.' );
			}
			$info          = Orgs::clean_info( $ask['info'] );
			$info['phone'] = $info['phone'] ?: $ask['mobile'];
			$config        = $new['config'];
			if ( $auto ) {
				$config['limits']['members'] = self::AUTO_MEMBERS;
			}
			Orgs::update( $org, array( 'info' => $info, 'config' => $config ) );
		}
		( new \WP_User( $user_id ) )->set_role( Orgs::ROLE );
		Orgs::assign( $user_id, $org, 'full' );
		Orgs::log( $org, 'join', $ask['person'] );
		if ( ! $auto ) {
			self::tell( $user_id, 'پنل سازمانی شما فعال شد', 'پنل «' . Orgs::get( $org )['name'] . '» آماده است. وارد شوید، کارکنان را اضافه کنید و اعتبار بخرید.', Org_Panel::url( Orgs::get( $org ) ) );
		}
		return $org;
	}

	public static function reject( int $user_id, string $reason ): bool {
		$ask = self::of( $user_id );
		if ( ! $ask || ! update_user_meta( $user_id, self::STATE, 'rejected', 'pending' ) ) {
			return false;
		}
		unset( $ask['state'] );
		$ask['reason'] = mb_substr( trim( Util::text( sanitize_text_field( $reason ) ) ), 0, 200 );
		update_user_meta( $user_id, self::DATA, wp_slash( $ask ) );
		self::tell( $user_id, 'درخواست پنل سازمانی', 'درخواست ثبت «' . $ask['name'] . '» پذیرفته نشد.' . ( '' !== $ask['reason'] ? ' دلیل: ' . rtrim( $ask['reason'], '. ' ) . '.' : '' ), self::url() );
		return true;
	}

	/** SMS to a proven number, otherwise email. */
	private static function tell( int $user_id, string $subject, string $text, string $url ): void {
		$mobile = Customers::verified_mobile( $user_id );
		$shop   = html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' );
		if ( '' !== $mobile && Sms::ready() && ! is_wp_error( Sms::text( $mobile, $shop . ': ' . $text . "\n" . $url ) ) ) {
			return;
		}
		$email = Util::email( get_userdata( $user_id )->user_email ?? '' );
		if ( $email ) {
			wp_mail( $email, $subject . ' | ' . $shop, $text . "\n" . $url );
		}
	}

	private static function tell_shop( array $d, bool $done ): void {
		$to = Util::email( (string) get_option( 'admin_email' ) );
		if ( $to ) {
			wp_mail( $to, ( $done ? 'سازمان تازه: ' : 'درخواست پنل سازمانی: ' ) . $d['name'], $d['name'] . "\n" . $d['person'] . ' - ' . $d['mobile'] . ( $d['people'] ? "\n" . 'تعداد کارکنان: ' . $d['people'] : '' ) . "\n" . Admin::url( array( 'tab' => 'orgs' ) ) );
		}
	}

	/* ---------- the shop's pages ---------- */

	/** Quiet link on «حساب کاربری من», for people who would not find the address otherwise. */
	public static function invite(): void {
		$uid = get_current_user_id();
		if ( ! self::open() || ( $uid && ( Orgs::of_manager( $uid ) || self::is_staff( $uid ) ) ) ) {
			return;
		}
		$ask = self::of( $uid );
		echo '<p class="smartdeal-org-join" dir="rtl">' . ( $ask ? 'درخواست پنل سازمانی «' . esc_html( $ask['name'] ) . '»: <a href="' . esc_url( self::url() ) . '">' . ( 'pending' === $ask['state'] ? 'در حال بررسی' : 'پذیرفته نشد' ) . '</a>' : 'خرید سازمانی دارید؟ <a href="' . esc_url( self::url() ) . '">سازمانتان را ثبت کنید</a>' ) . '</p>';
	}

	/** [smartdeal_org_join text="…"] */
	public static function shortcode( $atts ): string {
		$a = shortcode_atts( array( 'text' => 'ثبت سازمان و دریافت پنل' ), (array) $atts, 'smartdeal_org_join' );
		return self::open() ? '<a class="button smartdeal-org-join" href="' . esc_url( self::url() ) . '">' . esc_html( $a['text'] ) . '</a>' : '';
	}

	/** «کاربران»: one click from a customer to «مدیر سازمان». */
	public static function row_action( $actions, $user ) {
		if ( ! Orgs::on() || ! $user instanceof \WP_User || ! current_user_can( 'promote_users' ) || ! current_user_can( Plugin::CAP_SETTINGS ) ) {
			return $actions;
		}
		$org = Orgs::of_manager( $user->ID );
		if ( $org ) {
			$actions['smartdeal_org'] = '<a href="' . esc_url( Admin::url( array( 'tab' => 'orgs', 'org' => $org['id'] ) ) ) . '">سازمان: ' . esc_html( $org['name'] ) . '</a>';
		} elseif ( ! self::is_staff( $user->ID ) ) {
			$actions['smartdeal_org'] = '<a href="' . esc_url( Admin::url( array( 'tab' => 'orgs', 'make' => $user->ID ) ) ) . '">مدیر سازمان شود</a>';
		}
		return $actions;
	}
}
