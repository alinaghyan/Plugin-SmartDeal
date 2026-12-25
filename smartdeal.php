<?php
/*
Plugin Name: SmartDeal | تخفیف هوشمند ووکامرس
Plugin URI:  https://malidev.ir/
Description: موتور تخفیف و کمپین فروش ووکامرس: کد تخفیف عمومی و اختصاصی، هدف‌گذاری مشتری، پیامک و ایمیل، پاپ‌آپ هوشمند، کمپین تولد، خوشامد، اعتبار سازمانی، کیف پول، پنل سازمانی، بازگشت مشتری، سبد رهاشده و معرفی دوستان، با تقویم شمسی و گزارش فروش.
Version: 1.8.0
Requires at least: 6.2
Requires PHP: 8.0
Requires Plugins: woocommerce
WC requires at least: 8.2
WC tested up to: 11.4
Author: malidev.ir
Author URI:  https://malidev.ir/
Update URI: https://malidev.ir/
Text Domain: smartdeal
*/

defined( 'ABSPATH' ) || exit;

define( 'SMARTDEAL_VERSION', '1.8.0' ); // Keep equal to the "Version:" header.
define( 'SMARTDEAL_FILE', __FILE__ );
define( 'SMARTDEAL_DIR', plugin_dir_path( __FILE__ ) );
define( 'SMARTDEAL_URL', plugin_dir_url( __FILE__ ) );

// MaliDev license + updates (shared SDK; the newest bundled copy wins).
require_once __DIR__ . '/includes/malidev-client/loader.php';
malidev_client_register(
	array(
		'slug'    => 'plugin-smartdeal',
		'type'    => 'plugin',
		'file'    => __FILE__,
		'version' => SMARTDEAL_VERSION,
		'name'    => 'SmartDeal | تخفیف هوشمند',
	)
);

spl_autoload_register(
	static function ( string $class ): void {
		if ( 0 !== strpos( $class, 'SmartDeal\\' ) ) {
			return;
		}
		$file = __DIR__ . '/includes/class-' . strtolower( str_replace( '_', '-', substr( $class, 10 ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'SmartDeal\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SmartDeal\\Plugin', 'deactivate' ) );
add_action( 'before_woocommerce_init', array( 'SmartDeal\\Plugin', 'declare_compat' ) );
add_action( 'plugins_loaded', array( 'SmartDeal\\Plugin', 'boot' ), 25 ); // After the MaliDev SMS plugin (20).
