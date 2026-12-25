<?php
/**
 * Bootstrap: activation, upgrades, module wiring.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	public const CAP          = 'smartdeal_manage';   // Campaigns, popups, lists, reports.
	public const CAP_SETTINGS = 'smartdeal_settings'; // Provider keys and plugin settings.
	public const ROLE         = 'smartdeal_manager';

	public static function activate(): void {
		DB::install();
		self::roles();
		update_option( 'smartdeal_flush', 1, false );
		Setup::upgraded();
		set_transient( 'smartdeal_welcome', 1, 5 * MINUTE_IN_SECONDS );
	}

	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Runner::GROUP );
		}
		flush_rewrite_rules( false );
	}

	public static function declare_compat(): void {
		if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SMARTDEAL_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', SMARTDEAL_FILE, true );
		}
	}

	public static function boot(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					echo '<div class="notice notice-error"><p>افزونهٔ SmartDeal برای کار به ووکامرس فعال نیاز دارد.</p></div>';
				}
			);
			return;
		}
		if ( DB::VERSION !== get_option( 'smartdeal_db' ) ) {
			$from = (string) get_option( 'smartdeal_db' );
			DB::install();
			if ( '' !== $from && version_compare( $from, '1.4.1', '<' ) ) {
				Orgs::repair_periods();
			}
			if ( '' !== $from && version_compare( $from, '1.6.0', '<' ) ) {
				Org_Quotes::upgrade();
				Customers::restart_sync(); // Old orders get their profit, quantities and traces.
			}
			self::roles();
			Setup::upgraded();
			update_option( 'smartdeal_flush', 1, false ); // New account pages need fresh rewrite rules.
		}
		Customers::init();
		Lists::init();
		Accounts::init();
		Coupons::init();
		Credit::init();
		Wallet::init();
		Wallet_Batch::init();
		Wallet_Front::init();
		Orgs::init();
		Org_Credit::init();
		Org_Salary::init();
		Org_Bills::init();
		Org_Panel::init();
		Org_Signup::init();
		Org_Quotes::init();
		Shield::init();
		Rewards::init();
		Points::init();
		Wheel::init();
		Bundles::init();
		Refill::init();
		Abuse::init();
		Studio::init();
		Consent::init();
		Gifts::init();
		Gift_Front::init();
		Runner::init();
		Messages::init();
		Mailer::init();
		Carts::init();
		Referrals::init();
		Popups::init();
		Account::init();
		if ( is_admin() ) {
			Menu::init();
			Admin::init();
			Setup::init();
		}
		add_action(
			'init',
			static function (): void {
				if ( get_option( 'smartdeal_flush' ) ) {
					delete_option( 'smartdeal_flush' );
					flush_rewrite_rules( false );
				}
			},
			99
		);
	}

	private static function roles(): void {
		foreach ( array( 'administrator', 'shop_manager' ) as $name ) {
			$role = get_role( $name );
			if ( $role ) {
				$role->add_cap( self::CAP );
				$role->add_cap( self::CAP_SETTINGS );
			}
		}
		// Campaign manager: only SmartDeal screens; view_admin_dashboard lets WooCommerce open wp-admin.
		if ( ! get_role( self::ROLE ) ) {
			add_role( self::ROLE, 'مدیر کمپین (SmartDeal)', array( 'read' => true, 'view_admin_dashboard' => true, self::CAP => true ) );
		}
		// Manager of a client organization: no wp-admin, only the organization panel.
		if ( ! get_role( Orgs::ROLE ) ) {
			add_role( Orgs::ROLE, 'مدیر سازمان', array( 'read' => true, Orgs::ROLE => true ) );
		}
	}
}
