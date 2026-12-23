<?php
/**
 * First steps after installing: what is the plugin for, is SMS connected, what to do next.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput -- Ui helpers return escaped markup.
final class Setup {
	public const OPTION = 'smartdeal_setup'; // '' = never seen, «open» = started, «done».

	/** choice => title, words, switches */
	public const USES = array(
		'deals'  => array( 'فقط تخفیف و کمپین', 'کد تخفیف، پیامک و ایمیل، پاپ‌آپ، تخفیف خودکار، تولد و بازگشت مشتری.', array( 'popups_on' => 1, 'wallet_on' => 0, 'gifts_on' => 0, 'orgs_on' => 0 ) ),
		'wallet' => array( 'تخفیف، کیف پول و کارت هدیه', 'مشتری موجودی دارد و خرج می‌کند؛ کارت هدیه می‌فروشید یا چاپ می‌کنید.', array( 'popups_on' => 1, 'wallet_on' => 1, 'gifts_on' => 1, 'orgs_on' => 0 ) ),
		'orgs'   => array( 'فروش به شرکت‌ها و اداره‌ها هم', 'همهٔ بالایی‌ها، به‌علاوهٔ پنل سازمان، تقسیم اعتبار، صورت‌حساب ماهانه و کسر از حقوق.', array( 'popups_on' => 1, 'wallet_on' => 1, 'gifts_on' => 1, 'orgs_on' => 1 ) ),
	);

	public static function init(): void {
		add_action( 'admin_init', array( self::class, 'first_visit' ) );
	}

	/** A shop that already works with the plugin is not asked again. */
	public static function upgraded(): void {
		global $wpdb;
		if ( false === get_option( self::OPTION ) && ( get_option( Util::OPTION ) || $wpdb->get_var( 'SELECT 1 FROM ' . DB::t( 'campaigns' ) . ' LIMIT 1' ) ) ) { // phpcs:ignore
			update_option( self::OPTION, 'done', false );
		}
	}

	public static function first_visit(): void {
		if ( ! get_transient( 'smartdeal_welcome' ) || wp_doing_ajax() || isset( $_GET['activate-multi'] ) || ! current_user_can( Plugin::CAP_SETTINGS ) ) { // phpcs:ignore
			return;
		}
		delete_transient( 'smartdeal_welcome' );
		if ( false === get_option( self::OPTION ) ) {
			wp_safe_redirect( Admin::url( array( 'tab' => 'setup' ) ) );
			exit;
		}
	}

	public static function waiting(): bool {
		return 'done' !== get_option( self::OPTION ) && current_user_can( Plugin::CAP_SETTINGS );
	}

	private static function current(): string {
		return Util::get( 'orgs_on' ) ? 'orgs' : ( Util::get( 'wallet_on' ) ? 'wallet' : 'deals' );
	}

	private static function form( string $step ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( 'settings_setup' ) . '<input type="hidden" name="step" value="' . $step . '">';
	}

	/** @return int next step */
	public static function save( array $in ): int {
		$step = sanitize_key( $in['step'] ?? '' );
		if ( 'use' === $step ) {
			$use = isset( self::USES[ $in['use'] ?? '' ] ) ? $in['use'] : 'deals';
			Util::save_settings( self::USES[ $use ][2] );
			update_option( 'smartdeal_flush', 1, false );
			update_option( self::OPTION, 'open', false );
			return 2;
		}
		if ( 'sms' === $step ) {
			$p   = in_array( $in['sms_provider'] ?? '', array( 'auto', 'kavenegar', 'smsir', 'melipayamak', 'off' ), true ) ? $in['sms_provider'] : 'auto';
			$set = array( 'sms_provider' => $p, 'sms_line' => (string) preg_replace( '/\D/', '', Util::digits( sanitize_text_field( (string) ( $in['sms_line'] ?? '' ) ) ) ), 'sms_user' => sanitize_text_field( (string) ( $in['sms_user'] ?? '' ) ) );
			$key = trim( sanitize_text_field( (string) ( $in['sms_key'] ?? '' ) ) );
			Util::save_settings( $set + ( '' !== $key ? array( 'sms_key' => Util::encrypt( $key ) ) : array() ) );
		}
		update_option( self::OPTION, 'done', false );
		return 3;
	}

	public static function render(): void {
		$step = min( 3, max( 1, absint( Admin::q( 'step', '1' ) ) ) );
		echo '<div class="sd-setup"><ol class="sd-setup__steps">';
		foreach ( array( 1 => 'کاربرد', 2 => 'پیامک', 3 => 'شروع کار' ) as $n => $l ) {
			echo '<li' . ( $n === $step ? ' class="is-on" aria-current="step"' : ( $n < $step ? ' class="is-done"' : '' ) ) . '>' . esc_html( $l ) . '</li>';
		}
		echo '</ol>';
		if ( 1 === $step ) {
			$now = self::current();
			echo '<h2>از تخفیف هوشمند چه می‌خواهید؟</h2><p class="sd-lead">بخش‌هایی که لازم ندارید از منو پنهان می‌شوند. هر وقت خواستید از «تنظیمات» روشنشان کنید؛ چیزی پاک نمی‌شود.</p>' . self::form( 'use' ) . '<div class="sd-setup__uses">';
			foreach ( self::USES as $k => $u ) {
				echo '<label><input type="radio" name="use" value="' . $k . '"' . checked( $k, $now, false ) . '><span><b>' . esc_html( $u[0] ) . '</b><small>' . esc_html( $u[1] ) . '</small></span></label>';
			}
			echo '</div><button class="sd-btn is-main">ادامه</button></form>';
		} elseif ( 2 === $step ) {
			echo '<h2>پیامک</h2>';
			if ( Sms::shared() ) {
				echo '<div class="sd-note is-ok">افزونهٔ «پیامک ورود، رهگیری پست» وصل است و از همان سرویس استفاده می‌شود. کاری لازم نیست.</div>' . self::form( 'skip' ) . '<button class="sd-btn is-main">ادامه</button></form>';
			} else {
				$s = Util::settings();
				echo '<p class="sd-lead">برای فرستادن کد به مشتری و خبر شارژ کیف پول لازم است. بدون آن هم تخفیف خودکار، پاپ‌آپ و ایمیل کار می‌کند.</p>' . self::form( 'sms' ) . '<section class="sd-card"><div class="sd-row">' . Ui::field( 'سرویس پیامک', Ui::select( 'sms_provider', array( 'kavenegar' => 'کاوه‌نگار', 'smsir' => 'sms.ir', 'melipayamak' => 'ملی‌پیامک', 'off' => 'فعلاً نه' ), 'auto' === $s['sms_provider'] ? 'kavenegar' : $s['sms_provider'] ) ) . Ui::field( 'کلید API یا رمز', Ui::text( 'sms_key', '', array( 'type' => 'password', 'dir' => 'ltr', 'autocomplete' => 'new-password' ) ), '', 'sms_provider=kavenegar|smsir|melipayamak' ) . Ui::field( 'نام کاربری', Ui::text( 'sms_user', $s['sms_user'], array( 'dir' => 'ltr' ) ), '', 'sms_provider=melipayamak' ) . Ui::field( 'شماره خط', Ui::text( 'sms_line', $s['sms_line'], array( 'dir' => 'ltr' ) ), '', 'sms_provider=kavenegar|smsir|melipayamak' ) . '</div></section><button class="sd-btn is-main">ذخیره و ادامه</button></form>';
			}
		} else {
			$go = array( array( 'campaigns', 'اولین تخفیف را بسازید', 'یک الگوی آماده انتخاب کنید؛ مثلاً «تخفیف خرید بالای یک مبلغ».', array( 'new' => 1 ) ), array( 'customers', 'مشتریان را گروه کنید', 'فایل اکسل شماره‌ها را بارگذاری کنید.', array() ) );
			if ( Gifts::on() ) {
				$go[] = array( 'gifts', 'کارت هدیه بسازید', 'تکی، برای یک گروه، یا چند کارت بی‌نام برای چاپ.', array() );
			}
			if ( Orgs::on() ) {
				$go[] = array( 'orgs', 'اولین سازمان را بسازید', 'مدیرش را معرفی کنید و سقف‌ها را بگذارید.', array() );
			}
			echo '<h2>آماده است</h2><p class="sd-lead">از یکی از این‌ها شروع کنید. هر صفحه بالای خودش راهنما دارد.</p><section class="sd-card"><ul class="sd-list">';
			foreach ( $go as [ $tab, $title, $text, $args ] ) {
				echo '<li><span><b>' . esc_html( $title ) . '</b><small>' . esc_html( $text ) . '</small></span><a class="sd-btn is-small" href="' . esc_url( Admin::url( array( 'tab' => $tab ) + $args ) ) . '">باز کردن</a></li>';
			}
			echo '</ul></section>';
		}
		if ( $step < 3 ) {
			echo self::form( 'skip' ) . '<button class="sd-back">رد کردن راه‌اندازی</button></form>';
		}
		echo '</div>';
	}
}
