<?php
/**
 * Data is removed only when the owner asked for it in the settings.
 *
 * @package SmartDeal
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'smartdeal' );
}
$smartdeal_settings = get_option( 'smartdeal_settings', array() );
if ( empty( $smartdeal_settings['delete_data'] ) ) {
	return;
}
global $wpdb;
foreach ( array( 'campaigns', 'popups', 'lists', 'list_members', 'customers', 'orders', 'order_items', 'issues', 'usages', 'credit', 'wallet', 'wallet_batches', 'orgs', 'org_credit', 'org_dues', 'org_bills', 'org_events', 'org_consents', 'gifts', 'rewards', 'points', 'spins', 'flags', 'org_quotes', 'messages', 'carts', 'optout', 'log' ) as $smartdeal_table ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}smartdeal_{$smartdeal_table}" ); // phpcs:ignore
}
foreach ( array( 'smartdeal_settings', 'smartdeal_db', 'smartdeal_sync', 'smartdeal_last_tick', 'smartdeal_flush', 'smartdeal_setup', 'smartdeal_thanks_campaign', 'smartdeal_wheel_campaign', 'smartdeal_bundle_campaign' ) as $smartdeal_option ) {
	delete_option( $smartdeal_option );
}
$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE 'smartdeal\\_auto\\_%'" ); // phpcs:ignore
$wpdb->query( "DELETE FROM $wpdb->usermeta WHERE meta_key LIKE '\\_smartdeal\\_org\\_ask%' OR meta_key = 'smartdeal_level'" ); // phpcs:ignore
// Birth dates and consent belong to the customers, so user meta stays.
foreach ( array( 'administrator', 'shop_manager' ) as $smartdeal_role ) {
	$smartdeal_role = get_role( $smartdeal_role );
	if ( $smartdeal_role ) {
		$smartdeal_role->remove_cap( 'smartdeal_manage' );
		$smartdeal_role->remove_cap( 'smartdeal_settings' );
	}
}
remove_role( 'smartdeal_manager' );
remove_role( 'smartdeal_org' );
