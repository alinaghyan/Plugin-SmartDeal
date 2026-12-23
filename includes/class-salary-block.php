<?php
/**
 * «کسر از حقوق» in the block checkout.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Salary_Block extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
	protected $name = Org_Salary::GATEWAY;

	public function initialize() {}

	public function is_active() {
		return Orgs::on() && is_user_logged_in() && null !== Org_Salary::offer( get_current_user_id() );
	}

	public function get_payment_method_script_handles() {
		wp_register_script( 'smartdeal-salary', SMARTDEAL_URL . 'assets/salary-block.js', array( 'wc-blocks-registry', 'wc-settings', 'wp-element' ), SMARTDEAL_VERSION . '.' . (int) @filemtime( SMARTDEAL_DIR . 'assets/salary-block.js' ), true ); // phpcs:ignore
		return array( 'smartdeal-salary' );
	}

	public function get_payment_method_data() {
		$offer = is_user_logged_in() ? Org_Salary::offer( get_current_user_id() ) : null;
		return array( 'title' => 'کسر از حقوق', 'text' => $offer ? Salary_Gateway::text( $offer ) : '', 'parts' => $offer['parts'] ?? 1, 'sign' => $offer ? Consent::mode( $offer['org'] ) : 'off', 'words' => $offer ? Consent::text( $offer, 0.0, 0 ) : '', 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => $offer ? wp_create_nonce( 'smartdeal_salary' ) : '', 'supports' => array( 'products' ) );
	}
}
