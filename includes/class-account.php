<?php
/**
 * Customer side: birth date and marketing consent fields, and the «کدهای تخفیف من» page.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Account {
	public const ENDPOINT = 'smartdeal-codes';

	public static function init(): void {
		add_action( 'woocommerce_edit_account_form', array( self::class, 'account_fields' ) );
		add_action( 'woocommerce_save_account_details_errors', array( self::class, 'account_errors' ) );
		add_action( 'woocommerce_save_account_details', array( self::class, 'save_posted' ), 20 );
		add_action( 'woocommerce_register_form', array( self::class, 'register_fields' ) );
		add_action( 'woocommerce_created_customer', array( self::class, 'save_posted' ), 20 );
		add_action( 'woocommerce_after_order_notes', array( self::class, 'checkout_fields' ) );
		add_action( 'woocommerce_checkout_update_user_meta', array( self::class, 'save_posted' ), 20 );
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'guest_consent' ), 60 );
		add_action( 'woocommerce_init', array( self::class, 'block_fields' ), 20 );
		add_action( 'show_user_profile', array( self::class, 'admin_field' ) );
		add_action( 'edit_user_profile', array( self::class, 'admin_field' ) );
		add_action( 'personal_options_update', array( self::class, 'admin_save' ) );
		add_action( 'edit_user_profile_update', array( self::class, 'admin_save' ) );
		add_action( 'init', array( self::class, 'endpoint' ) );
		add_filter( 'woocommerce_get_query_vars', static fn( $v ) => (array) $v + array( self::ENDPOINT => self::ENDPOINT ) );
		add_filter( 'woocommerce_account_menu_items', array( self::class, 'menu' ) );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', array( self::class, 'title' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( self::class, 'page' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'assets' ) );
	}

	/* ---------- birth date ---------- */

	private static function meta(): string {
		return sanitize_key( (string) Util::get( 'birth_meta' ) ) ?: 'smartdeal_birthdate';
	}

	/** Gregorian «Y-m-d», or ''. Values from other plugins may be Jalali or use slashes. */
	public static function birth_date( int $user_id ): string {
		return self::normalize( (string) get_user_meta( $user_id, self::meta(), true ) );
	}

	/** Any accepted spelling → Gregorian «Y-m-d» in a believable range. */
	public static function normalize( string $value ): string {
		if ( ! preg_match( '#^\s*(\d{4})[/-](\d{1,2})[/-](\d{1,2})#', Util::digits( $value ), $m ) ) {
			return '';
		}
		[ $y, $mo, $d ] = array( (int) $m[1], (int) $m[2], (int) $m[3] );
		if ( $y < 1700 ) {
			if ( $mo < 1 || $mo > 12 || $d < 1 || $d > Jalali::days_in_month( $y, $mo ) ) {
				return '';
			}
			[ $y, $mo, $d ] = Jalali::to_gregorian( $y, $mo, $d );
		}
		return checkdate( $mo, $d, $y ) && $y >= 1900 && sprintf( '%04d-%02d-%02d', $y, $mo, $d ) < gmdate( 'Y-m-d' ) ? sprintf( '%04d-%02d-%02d', $y, $mo, $d ) : '';
	}

	/** Posted day/month/year selects → Gregorian date; null when nothing was sent. */
	private static function posted_birth(): ?string {
		if ( ! isset( $_POST['smartdeal_by'], $_POST['smartdeal_bm'], $_POST['smartdeal_bd'] ) ) { // phpcs:ignore
			return null;
		}
		$v = array_map( static fn( $k ) => absint( wp_unslash( $_POST[ $k ] ) ), array( 'smartdeal_by', 'smartdeal_bm', 'smartdeal_bd' ) ); // phpcs:ignore
		return array_filter( $v ) ? ( self::normalize( implode( '/', $v ) ) ?: 'bad' ) : null;
	}

	/** Three selects need no script and work on every phone. */
	private static function birth_input( int $user_id ): string {
		$saved = $user_id ? self::birth_date( $user_id ) : '';
		if ( '' !== $saved ) {
			return '<p class="form-row form-row-wide"><label>تاریخ تولد</label><span>' . esc_html( Util::date( Util::parse_date( $saved ) ) ) . '</span> <small>برای اصلاح با فروشگاه تماس بگیرید.</small></p>';
		}
		$jalali = Util::is_jalali();
		$year   = $jalali ? Jalali::parts()[0] : (int) gmdate( 'Y' );
		$months = $jalali ? Jalali::MONTHS : array_combine( range( 1, 12 ), array_map( static fn( $m ) => Util::fa( (string) $m ), range( 1, 12 ) ) );
		$sel    = static function ( string $name, string $label, array $options ): string {
			$html = '<select name="' . $name . '" aria-label="' . $label . ' تولد"><option value="">' . $label . '</option>';
			foreach ( $options as $v => $t ) {
				$html .= '<option value="' . (int) $v . '">' . esc_html( $t ) . '</option>';
			}
			return $html . '</select>';
		};
		$days   = array();
		foreach ( range( 1, 31 ) as $d ) {
			$days[ $d ] = Util::fa( (string) $d );
		}
		$years = array();
		for ( $y = $year - 7; $y > $year - 100; $y-- ) {
			$years[ $y ] = Util::fa( (string) $y );
		}
		return '<fieldset class="form-row form-row-wide smartdeal-birth"><legend>تاریخ تولد <small>(اختیاری، برای هدیهٔ تولد؛ فقط یک‌بار ثبت می‌شود)</small></legend>' . $sel( 'smartdeal_bd', 'روز', $days ) . $sel( 'smartdeal_bm', 'ماه', $months ) . $sel( 'smartdeal_by', 'سال', $years ) . '</fieldset>';
	}

	private static function consent_input( int $user_id ): string {
		if ( ! Util::get( 'consent_show' ) ) {
			return '';
		}
		return '<p class="form-row form-row-wide"><input type="hidden" name="smartdeal_consent_shown" value="1"><label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox"><input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="smartdeal_consent" value="1" ' . checked( $user_id && get_user_meta( $user_id, Customers::CONSENT_META, true ), true, false ) . '> <span>' . esc_html( (string) Util::get( 'consent_label' ) ) . '</span></label></p>';
	}

	public static function account_fields(): void {
		echo ( Util::get( 'birth_account' ) ? self::birth_input( get_current_user_id() ) : '' ) . self::consent_input( get_current_user_id() ); // phpcs:ignore -- escaped parts.
	}

	public static function register_fields(): void {
		echo ( Util::get( 'birth_register' ) ? self::birth_input( 0 ) : '' ) . self::consent_input( 0 ); // phpcs:ignore
	}

	public static function checkout_fields(): void {
		$uid = get_current_user_id();
		echo '<div class="smartdeal-checkout">' . ( Util::get( 'birth_checkout' ) && ( ! $uid || '' === self::birth_date( $uid ) ) ? self::birth_input( $uid ) : '' ) . self::consent_input( $uid ) . '</div>'; // phpcs:ignore
	}

	public static function account_errors( $errors ): void {
		if ( 'bad' === self::posted_birth() ) {
			$errors->add( 'smartdeal_birth', 'تاریخ تولد معتبر نیست.' );
		}
	}

	/** WooCommerce has already verified the nonce of whichever form this is. */
	public static function save_posted( $user_id ): void {
		$user_id = (int) $user_id;
		if ( ! $user_id ) {
			return;
		}
		$birth = self::posted_birth();
		// Set once by the customer, so a birthday cannot be moved to collect more gifts.
		if ( $birth && 'bad' !== $birth && '' === self::birth_date( $user_id ) ) {
			update_user_meta( $user_id, self::meta(), $birth );
		}
		if ( isset( $_POST['smartdeal_consent_shown'] ) ) { // phpcs:ignore
			self::set_consent( $user_id, ! empty( $_POST['smartdeal_consent'] ) ); // phpcs:ignore
		}
		Customers::sync_user( $user_id );
	}

	public static function set_consent( int $user_id, bool $yes ): void {
		$had = (bool) get_user_meta( $user_id, Customers::CONSENT_META, true );
		update_user_meta( $user_id, Customers::CONSENT_META, $yes ? time() : 0 );
		$p = Customers::person( $user_id );
		if ( $yes !== $had ) {
			foreach ( array( 'mobile', 'email' ) as $k ) {
				Messages::set_optout( $p[ $k ] ?? '', ! $yes );
			}
		}
	}

	/** Guests: the tick is stored on the customer row found by mobile. */
	public static function guest_consent( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || $order->get_customer_id() || empty( $_POST['smartdeal_consent'] ) ) { // phpcs:ignore
			return;
		}
		self::guest_yes( Util::mobile( $order->get_billing_phone() ), Util::email( $order->get_billing_email() ), $order->get_billing_first_name() );
	}

	public static function guest_yes( string $mobile, string $email, string $name = '' ): void {
		global $wpdb;
		$row = Customers::find( 0, $mobile, $email );
		if ( $row ) {
			$wpdb->update( DB::t( 'customers' ), array( 'consent' => 1 ), array( 'id' => $row['id'] ) );
		} elseif ( '' !== $mobile || '' !== $email ) {
			$wpdb->insert( DB::t( 'customers' ), array( 'mobile' => $mobile, 'email' => $email, 'first_name' => $name, 'consent' => 1 ) );
		}
		foreach ( array( $mobile, $email ) as $k ) {
			Messages::set_optout( $k, false );
		}
	}

	/* ---------- block checkout ---------- */

	public static function block_fields(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		if ( Util::get( 'birth_checkout' ) ) {
			woocommerce_register_additional_checkout_field(
				array(
					'id'                => 'smartdeal/birth-date',
					'label'             => 'تاریخ تولد (مثال: ۱۳۷۰/۰۵/۱۲)',
					'optionalLabel'     => 'تاریخ تولد، مثال ۱۳۷۰/۰۵/۱۲ (اختیاری)',
					'location'          => 'contact',
					'type'              => 'text',
					'required'          => false,
					'validate_callback' => static fn( $v ) => '' === trim( (string) $v ) || '' !== self::normalize( (string) $v ) ? null : new \WP_Error( 'smartdeal_birth', 'تاریخ تولد معتبر نیست.' ),
				)
			);
		}
		if ( Util::get( 'consent_show' ) ) {
			woocommerce_register_additional_checkout_field( array( 'id' => 'smartdeal/consent', 'label' => (string) Util::get( 'consent_label' ), 'location' => 'contact', 'type' => 'checkbox' ) );
		}
		add_action(
			'woocommerce_set_additional_field_value',
			static function ( $key, $value, $group, $object ): void {
				$uid = $object instanceof \WC_Customer ? $object->get_id() : 0;
				if ( 'smartdeal/birth-date' === $key && $uid && '' === self::birth_date( $uid ) && self::normalize( (string) $value ) ) {
					update_user_meta( $uid, self::meta(), self::normalize( (string) $value ) );
				} elseif ( 'smartdeal/consent' === $key && $uid ) {
					self::set_consent( $uid, (bool) $value );
				} elseif ( 'smartdeal/consent' === $key && $value && $object instanceof \WC_Order && ! $object->get_customer_id() ) {
					self::guest_yes( Util::mobile( $object->get_billing_phone() ), Util::email( $object->get_billing_email() ), $object->get_billing_first_name() );
				}
			},
			10,
			4
		);
	}

	/* ---------- wp-admin user profile ---------- */

	public static function admin_field( $user ): void {
		$date = self::birth_date( (int) $user->ID );
		wp_nonce_field( 'smartdeal_birth_' . $user->ID, 'smartdeal_birth_nonce' );
		echo '<table class="form-table"><tr><th><label for="smartdeal_birth">تاریخ تولد (SmartDeal)</label></th><td><input type="text" dir="ltr" id="smartdeal_birth" name="smartdeal_birth" value="' . esc_attr( $date ? Util::date( Util::parse_date( $date ), false, true ) : '' ) . '" placeholder="1370/05/12"></td></tr></table>';
	}

	public static function admin_save( $user_id ): void {
		if ( ! current_user_can( 'edit_user', $user_id ) || ! isset( $_POST['smartdeal_birth'], $_POST['smartdeal_birth_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['smartdeal_birth_nonce'] ), 'smartdeal_birth_' . $user_id ) ) {
			return;
		}
		$value = sanitize_text_field( wp_unslash( $_POST['smartdeal_birth'] ) );
		$date  = self::normalize( $value );
		if ( '' === $value ) {
			delete_user_meta( $user_id, self::meta() );
		} elseif ( $date ) {
			update_user_meta( $user_id, self::meta(), $date );
		}
	}

	/* ---------- «کدهای تخفیف من» ---------- */

	public static function endpoint(): void {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
	}

	public static function title(): string {
		return Referrals::on() ? 'تخفیف‌ها و معرفی دوستان' : 'کدهای تخفیف من';
	}

	public static function menu( $items ) {
		if ( ! Util::get( 'my_codes' ) ) {
			return $items;
		}
		$out = array();
		foreach ( (array) $items as $k => $v ) {
			if ( 'customer-logout' === $k ) {
				$out[ self::ENDPOINT ] = self::title();
			}
			$out[ $k ] = $v;
		}
		return $out + array( self::ENDPOINT => self::title() );
	}

	/** SQL «issue i belongs to this account»: by proven mobile, or codes issued to the account itself. */
	public static function mine_sql( int $uid ): string {
		global $wpdb;
		$mobile = Customers::verified_mobile( $uid );
		return $wpdb->prepare( "(i.user_id = %d OR (%s <> '' AND i.mobile = %s))", $uid, $mobile, $mobile );
	}

	public static function page(): void {
		global $wpdb;
		$uid  = get_current_user_id();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT i.*, c.config, c.status c_status FROM ' . DB::t( 'issues' ) . ' i JOIN ' . DB::t( 'campaigns' ) . " c ON c.id = i.campaign_id WHERE i.code <> '' AND (i.status = 'issued' OR (i.status = 'used' AND i.credit > 0)) AND c.status IN ('active','finished') AND " . self::mine_sql( $uid ) . " AND (i.expires_at IS NULL OR i.expires_at > %s) ORDER BY i.id DESC LIMIT 50", Util::now() ), ARRAY_A ); // phpcs:ignore
		if ( ! $rows ) {
			echo '<p class="woocommerce-info">در حال حاضر کد تخفیف فعالی ندارید.</p>';
		} else {
			echo '<div class="smartdeal-codes">';
			foreach ( $rows as $r ) {
				$c    = Campaigns::hydrate( $r );
				$left = 0.0;
				if ( (float) $r['credit'] > 0 ) {
					$left = Credit::balance( (int) $r['id'] );
					if ( $left <= 0 || ( 'used' === $r['status'] && ! $c['config']['coupon']['keep'] ) ) {
						continue;
					}
				}
				printf(
					'<div class="smartdeal-code"><strong>%s</strong><code dir="ltr">%s</code><small>%s</small><a class="button" href="%s">استفاده</a></div>',
					esc_html( ( $left ? 'ماندهٔ اعتبار ' . Util::price( $left ) : Campaigns::discount_text( $c['config'] ) ) . ( $c['config']['rules']['min_amount'] ? '، خرید بالای ' . Util::price( $c['config']['rules']['min_amount'] ) : '' ) ),
					esc_html( $r['code'] ),
					$r['expires_at'] ? 'تا ' . esc_html( Util::date( Util::ts( $r['expires_at'] ) ) ) : 'بدون تاریخ انقضا',
					esc_url( Coupons::url( $r['code'] ) )
				);
			}
			echo '</div>';
		}
		if ( Referrals::on() ) {
			$friend = Campaigns::live( 'referral_friend' );
			$reward = Campaigns::live( 'referral_reward' );
			echo '<h3>معرفی دوستان</h3><p>' . ( $friend ? 'دوستتان با این لینک <strong>' . esc_html( Campaigns::discount_text( $friend[0]['config'] ) ) . ' تخفیف</strong> خرید اول می‌گیرد. ' : '' ) . ( $reward ? 'بعد از تکمیل اولین خریدش، کد <strong>' . esc_html( Campaigns::discount_text( $reward[0]['config'] ) ) . '</strong> برای شما صادر می‌شود.' : '' ) . '</p>';
			echo '<p><input type="text" readonly dir="ltr" class="input-text" onclick="this.select()" aria-label="لینک معرفی" value="' . esc_attr( Referrals::link( $uid ) ) . '"></p>';
		}
	}

	/* ---------- front assets ---------- */

	public static function assets(): void {
		$need = is_cart() || is_checkout() || is_account_page() || Popups::any_live();
		if ( ! $need ) {
			return;
		}
		$ver = static fn( string $f ): string => SMARTDEAL_VERSION . '.' . (int) @filemtime( SMARTDEAL_DIR . $f ); // phpcs:ignore
		wp_enqueue_style( 'smartdeal', SMARTDEAL_URL . 'assets/front.css', array(), $ver( 'assets/front.css' ) );
		wp_enqueue_script( 'smartdeal', SMARTDEAL_URL . 'assets/front.js', array(), $ver( 'assets/front.js' ), array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_localize_script(
			'smartdeal',
			'SmartDealFront',
			array(
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => is_checkout() ? wp_create_nonce( 'smartdeal_front' ) : '', // Checkout is never page-cached.
				'capture' => is_checkout() && ! is_user_logged_in() && Carts::on() ? 1 : 0,
				'refresh' => is_checkout() && Coupons::needs_payment_refresh() ? 1 : 0,
				'wallet'  => Wallet::own() && is_user_logged_in() && ( is_checkout() || is_cart() ) ? wp_create_nonce( 'smartdeal_wallet' ) : '',
				'sign'    => Orgs::on() && is_user_logged_in() && is_checkout() ? wp_create_nonce( 'smartdeal_salary' ) : '',
				'popups'  => Popups::any_live() ? Popups::context() : null,
			)
		);
	}
}
