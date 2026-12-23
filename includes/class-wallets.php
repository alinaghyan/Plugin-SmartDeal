<?php
/**
 * Wallet plugins already on the site. When one is active it stays the only place that holds money:
 * SmartDeal charges and deducts in it and never keeps a second balance.
 *
 * Another wallet can be connected with the filter «smartdeal_wallet_adapters»:
 *   $a['my_wallet'] = array( 'name' => '…', 'balance' => fn( int $user_id ): float, 'add' => fn( int $user_id, float $amount, string $note ) => true|WP_Error );
 * A negative $amount is a deduction.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Wallets {
	/** @return array<string,array{name:string,balance:callable,add:callable}> */
	public static function adapters(): array {
		$out = array();
		if ( function_exists( 'woo_wallet' ) && is_object( woo_wallet()->wallet ?? null ) && is_callable( array( woo_wallet()->wallet, 'credit' ) ) ) {
			$out['terawallet'] = array(
				'name'    => 'TeraWallet (کیف پول ووکامرس)',
				'balance' => static fn( int $uid ): float => (float) woo_wallet()->wallet->get_wallet_balance( $uid, 'edit' ),
				'add'     => static function ( int $uid, float $amount, string $note ) {
					$w = woo_wallet()->wallet;
					return ( $amount > 0 ? $w->credit( $uid, $amount, $note ) : $w->debit( $uid, -$amount, $note ) ) ? true : new \WP_Error( 'wallet', 'TeraWallet این تراکنش را نپذیرفت.' );
				},
			);
		}
		$malidev = '\\MaliDev\\License\\Models\\Wallet';
		if ( class_exists( $malidev ) ) {
			$out['malidev'] = array(
				'name'    => 'کیف پول MaliDev',
				'balance' => static fn( int $uid ): float => (float) $malidev::balance( $uid ),
				'add'     => static function ( int $uid, float $amount, string $note ) use ( $malidev ) {
					$r = $malidev::add( $uid, $amount, 'admin', $note );
					return is_wp_error( $r ) ? $r : true;
				},
			);
		}
		return array_filter( (array) apply_filters( 'smartdeal_wallet_adapters', $out ), static fn( $a ) => is_array( $a ) && isset( $a['name'] ) && is_callable( $a['balance'] ?? null ) && is_callable( $a['add'] ?? null ) );
	}

	public static function active(): ?array {
		$all = self::adapters();
		return $all ? reset( $all ) : null;
	}

	/** Wallets we can see but not drive. Both keep working, each with its own balance. @return string[] */
	public static function unsupported(): array {
		$known = array( 'YITH_Funds' => 'YITH Account Funds', 'YITH_YWF_Customer' => 'YITH Account Funds', 'WC_Account_Funds' => 'WooCommerce Account Funds', 'ACFWF' => 'Advanced Coupons Store Credit' );
		return array_values( array_unique( array_filter( $known, static fn( $c ) => class_exists( $c ), ARRAY_FILTER_USE_KEY ) ) );
	}
}
