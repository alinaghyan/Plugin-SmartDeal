<?php
/**
 * Customer accounts for the people of a group, keyed by mobile. The owner signs in with an SMS code
 * (MaliDev SMS plugin or any OTP plugin); nobody receives a password.
 *
 * Accounts are found in the same order of trust the MaliDev SMS plugin uses at login, so a person never
 * ends up with two accounts.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Accounts {
	public const HOOK   = 'smartdeal_accounts';
	public const STATES = array( 0 => 'بدون حساب', 1 => 'در صف ساخت', 2 => 'ساخته شد', 3 => 'از قبل داشت', 4 => 'ساخته نشد' );
	private const BATCH = 40;

	/** True while accounts are being made: imported people are not «new members», so no welcome campaign. */
	public static bool $busy = false;

	public static function init(): void {
		add_action( self::HOOK, array( self::class, 'batch' ) );
	}

	/** Queue everyone in a list who has a mobile and no account yet. */
	public static function queue( int $list_id ): int {
		global $wpdb;
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . DB::t( 'list_members' ) . " SET account = 1 WHERE list_id = %d AND mobile <> '' AND account IN (0,4)", $list_id ) ); // phpcs:ignore
		if ( $n ) {
			as_enqueue_async_action( self::HOOK, array( $list_id ), Runner::GROUP );
			DB::log( 'list', $list_id, 'accounts', $n . ' نفر' );
		}
		return $n;
	}

	public static function batch( $list_id ): void {
		global $wpdb;
		$t    = DB::t( 'list_members' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE list_id = %d AND account = 1 ORDER BY id LIMIT %d", $list_id, self::BATCH ), ARRAY_A ); // phpcs:ignore
		foreach ( $rows as $r ) {
			$profile = json_decode( Util::decrypt( (string) $r['profile'] ), true );
			[ $state, $user_id ] = self::ensure( $r['mobile'], array( 'first_name' => $r['name'], 'last_name' => $r['last_name'], 'email' => $r['email'] ) + ( is_array( $profile ) ? $profile : array() ) );
			// The address and national code now live in the account; the list does not keep a copy.
			$wpdb->update( $t, array( 'account' => $state, 'user_id' => $user_id ?: $r['user_id'], 'profile' => '' ), array( 'id' => $r['id'] ) );
		}
		if ( count( $rows ) === self::BATCH ) {
			as_enqueue_async_action( self::HOOK, array( (int) $list_id ), Runner::GROUP );
		}
	}

	private static function by_meta( string $key, string $mobile ): array {
		return array_map( 'intval', get_users( array( 'meta_query' => array( array( 'key' => $key, 'value' => array( $mobile, substr( $mobile, 1 ), '98' . substr( $mobile, 1 ), '+98' . substr( $mobile, 1 ) ), 'compare' => 'IN' ) ), 'fields' => 'ID', 'number' => 5 ) ) ); // phpcs:ignore
	}

	/** @return array{0:int,1:int} state, and the account id when the number is known to be its own. */
	public static function ensure( string $mobile, array $d ): array {
		$mobile = Util::mobile( $mobile );
		if ( '' === $mobile ) {
			return array( 4, 0 );
		}
		$own = self::by_meta( '_smswt_login_mobile', $mobile );
		if ( ! $own ) {
			foreach ( array( $mobile, substr( $mobile, 1 ), '98' . substr( $mobile, 1 ) ) as $login ) {
				$u = get_user_by( 'login', $login );
				if ( $u ) {
					$own[] = (int) $u->ID;
				}
			}
		}
		$own = $own ?: self::by_meta( 'malidev_mobile', $mobile );
		$own = $own ?: self::by_meta( 'digits_phone', $mobile );
		if ( $own ) {
			$id = $own[0];
			if ( count( array_unique( $own ) ) > 1 || user_can( $id, 'edit_posts' ) ) {
				return array( 3, 0 ); // Staff, or a duplicate the shop must sort out.
			}
			$proven = Customers::verified_mobile( $id ) === $mobile;
			if ( $proven ) {
				self::fill( $id, $mobile, $d );
			}
			return array( 3, $proven ? $id : 0 );
		}
		// Somebody's profile merely mentions this number: SMS login will open that account, but it has not
		// proven the number, so no personal data is written into it.
		if ( self::by_meta( 'billing_phone', $mobile ) ) {
			return array( 3, 0 );
		}
		$email = Util::email( $d['email'] ?? '' );
		$name  = trim( ( $d['first_name'] ?? '' ) . ' ' . ( $d['last_name'] ?? '' ) );
		self::$busy = true;
		$id         = wp_insert_user(
			wp_slash(
				array(
					'user_login'   => $mobile,
					'user_pass'    => wp_generate_password( 32 ),
					'user_email'   => $email && ! email_exists( $email ) ? $email : '',
					'first_name'   => $d['first_name'] ?? '',
					'last_name'    => $d['last_name'] ?? '',
					'display_name' => $name ?: $mobile,
					'role'         => 'customer',
				)
			)
		);
		self::$busy = false;
		if ( is_wp_error( $id ) ) {
			return array( 4, 0 );
		}
		update_user_meta( $id, 'malidev_mobile', $mobile );
		self::fill( $id, $mobile, $d );
		return array( 2, (int) $id );
	}

	/** Complete the checkout details; anything the customer already filled in is left alone. */
	private static function fill( int $id, string $mobile, array $d ): void {
		$c    = new \WC_Customer( $id );
		$data = array(
			'first_name' => $d['first_name'] ?? '',
			'last_name'  => $d['last_name'] ?? '',
			'company'    => $d['company'] ?? '',
			'address_1'  => $d['address'] ?? '',
			'city'       => $d['city'] ?? '',
			'state'      => $d['state'] ?? '',
			'postcode'   => $d['postcode'] ?? '',
			'phone'      => $mobile,
		);
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$fresh = '' === $c->{"get_{$type}_address_1"}();
			foreach ( $data as $k => $v ) {
				// Address parts belong together: do not mix a new city into an old address.
				if ( '' !== $v && '' === (string) $c->{"get_{$type}_{$k}"}() && ( $fresh || ! in_array( $k, array( 'address_1', 'city', 'state', 'postcode' ), true ) ) ) {
					$c->{"set_{$type}_{$k}"}( $v );
				}
			}
			if ( $fresh && '' !== $data['address_1'] ) {
				$c->{"set_{$type}_country"}( WC()->countries->get_base_country() );
			}
		}
		$email = Util::email( $d['email'] ?? '' );
		if ( $email && '' === $c->get_billing_email() ) {
			$c->set_billing_email( $email );
		}
		$c->save();
		foreach ( array( 'first_name', 'last_name' ) as $k ) {
			if ( ! empty( $d[ $k ] ) && '' === (string) get_user_meta( $id, $k, true ) ) {
				update_user_meta( $id, $k, $d[ $k ] );
			}
		}
		if ( ! empty( $d['nid'] ) && '' === (string) get_user_meta( $id, Util::nid_meta(), true ) ) {
			update_user_meta( $id, Util::nid_meta(), $d['nid'] );
		}
		if ( ! empty( $d['birth'] ) && '' === Account::birth_date( $id ) ) {
			update_user_meta( $id, sanitize_key( (string) Util::get( 'birth_meta' ) ), $d['birth'] );
		}
		Customers::sync_user( $id );
	}
}
