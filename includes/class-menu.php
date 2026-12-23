<?php
/**
 * The «افزونه اختصاصی» parent menu shared by all MaliDev plugins: whichever loads first registers it.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Menu {
	private const PARENT = 'woocamers-custom-plugin';

	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'register' ), 60 );
		add_filter( 'woocamers_custom_plugins', array( self::class, 'describe' ) );
	}

	public static function register(): void {
		global $admin_page_hooks;
		if ( empty( $admin_page_hooks[ self::PARENT ] ) ) {
			add_menu_page( 'افزونه اختصاصی', 'افزونه اختصاصی', 'manage_options', self::PARENT, array( self::class, 'landing' ), 'dashicons-screenoptions', 3 );
			add_submenu_page( self::PARENT, 'افزونه اختصاصی', 'همه افزونه‌ها', 'manage_options', self::PARENT, array( self::class, 'landing' ) );
		}
		add_submenu_page( self::PARENT, 'SmartDeal | تخفیف هوشمند', 'تخفیف هوشمند', Plugin::CAP, Admin::PAGE, array( Admin::class, 'render' ) );
	}

	/** Card on the shared page of the other MaliDev plugins. */
	public static function describe( $plugins ) {
		$plugins = is_array( $plugins ) ? $plugins : array();
		if ( current_user_can( Plugin::CAP ) ) {
			$plugins[ Admin::PAGE ] = array(
				'name'        => 'SmartDeal | تخفیف هوشمند',
				'description' => 'کد تخفیف، کمپین خودکار، پیامک، ایمیل و پاپ‌آپ برای ووکامرس.',
				'version'     => SMARTDEAL_VERSION,
				'icon'        => 'dashicons-tag',
				'url'         => Admin::url(),
				'malidev'     => 'plugin-smartdeal',
			);
		}
		return $plugins;
	}

	/** Used only when SmartDeal is the sole MaliDev plugin. */
	public static function landing(): void {
		echo '<div class="wrap" dir="rtl"><h1>افزونه اختصاصی</h1><ul>';
		foreach ( (array) apply_filters( 'woocamers_custom_plugins', array() ) as $p ) {
			echo '<li><a class="button button-primary" href="' . esc_url( $p['url'] ?? '' ) . '">' . esc_html( $p['name'] ?? '' ) . '</a></li>';
		}
		echo '</ul></div>';
	}
}
