<?php
/**
 * Integration tests on a throw-away WordPress + WooCommerce site:
 *   wp eval-file wp-content/plugins/plugin-smartdeal/tests/run.php
 * It creates users, products and orders. Never run it on a live shop.
 */

use SmartDeal\{Account, Points, Wheel, Bundles, Accounts, Admin_Import, Campaigns, Carts, Coupons, Credit, Customers, DB, Export, Jalali, Lists, Messages, Cards, Consent, Gifts, Org_Auto, Org_Bills, Org_Credit, Org_Panel, Org_Signup, Org_Quotes, Shield, Lift, Rewards, Refill, Abuse, Org_Salary, Orgs, Popups, Referrals, Reports, Runner, Segments, Sheet, Util, Wallet, Wallet_Batch, Wallets};

if ( 'local' !== wp_get_environment_type() && ! defined( 'SMARTDEAL_TEST' ) ) {
	exit( "Set WP_ENVIRONMENT_TYPE=local first.\n" );
}
global $pass, $fail; // wp eval-file runs inside a function.
$pass = 0;
$fail = 0;
function ok( $cond, string $name, $got = null ): void {
	global $pass, $fail;
	if ( $cond ) {
		++$pass;
	} else {
		++$fail;
		echo "FAIL  $name" . ( null !== $got ? '  → ' . wp_json_encode( $got, JSON_UNESCAPED_UNICODE ) : '' ) . "\n";
	}
}
global $wpdb;
foreach ( DB::TABLES as $t ) {
	$wpdb->query( 'TRUNCATE ' . DB::t( $t ) );
}
update_option( 'woocommerce_default_country', 'IR:ESF' );
delete_option( Util::OPTION );
Util::save_settings( Util::defaults() ); // The cached copy of this request too.
foreach ( array( array( 'woocommerce_coupon_is_valid', 'watch', 999 ), array( 'woocommerce_coupon_get_discount_amount', 'cap', 90 ) ) as $h ) {
	remove_filter( $h[0], array( Shield::class, $h[1] ), $h[2] );
}
delete_metadata( 'user', 0, 'otino_national_code', '', true ); // Left by an earlier run.
delete_metadata( 'user', 0, '_smswt_login_mobile', '', true );
delete_metadata( 'user', 0, 'malidev_mobile', '', true );
delete_metadata( 'user', 0, '_smartdeal_org', '', true ); // Organization ids start over.
Util::save_settings( array( 'sms_provider' => 'kavenegar', 'sms_key' => Util::encrypt( 'KEY' ), 'window_from' => 0, 'window_to' => 24 ) );
$sent = array();
$http = 'ok';
add_filter(
	'pre_http_request',
	static function ( $r, $args, $url ) use ( &$sent, &$http ) {
		if ( false === strpos( $url, 'kavenegar' ) ) {
			return $r;
		}
		if ( strpos( $url, 'sms/status' ) ) {
			$e = array_map( static fn( $id ) => array( 'messageid' => (int) $id, 'status' => 10 ), explode( ',', $args['body']['messageid'] ) );
			return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'return' => array( 'status' => 200 ), 'entries' => $e ) ) );
		}
		if ( 'down' === $http ) {
			return new WP_Error( 'http', 'timeout' );
		}
		if ( 'reject' === $http ) {
			return array( 'response' => array( 'code' => 411 ), 'body' => '{"return":{"status":411,"message":"receptor"}}' );
		}
		$sent[] = $args['body'] + array( 'url' => $url );
		return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'return' => array( 'status' => 200 ), 'entries' => array( array( 'messageid' => 1000 + count( $sent ) ) ) ) ) );
	},
	10,
	3
);
$mails = array();
add_filter( 'pre_wp_mail', static function ( $n, $a ) use ( &$mails ) { $mails[] = $a; return true; }, 10, 2 );
function mob(): string { return '0912' . random_int( 1000000, 9999999 ); }
function user( array $meta = array(), string $registered = '' ): int {
	$id = wp_insert_user( array( 'user_login' => 'u' . wp_generate_password( 10, false ), 'user_pass' => 'x', 'role' => 'customer', 'first_name' => $meta['first_name'] ?? 'علی' ) + ( $registered ? array( 'user_registered' => $registered ) : array() ) );
	foreach ( $meta as $k => $v ) {
		update_user_meta( $id, $k, $v );
	}
	Customers::sync_user( $id );
	return $id;
}
function product( float $price, array $o = array() ): int {
	$p = new WC_Product_Simple();
	$p->set_name( 'محصول ' . $price );
	$p->set_regular_price( $price );
	if ( isset( $o['sale'] ) ) {
		$p->set_sale_price( $o['sale'] );
	}
	if ( isset( $o['cats'] ) ) {
		$p->set_category_ids( $o['cats'] );
	}
	if ( isset( $o['tags'] ) ) {
		$p->set_tag_ids( $o['tags'] );
	}
	return $p->save();
}
function order( int $uid, string $mobile, array $items, string $when = '', string $status = 'completed', array $codes = array() ): WC_Order {
	$o = wc_create_order( array( 'customer_id' => $uid ) );
	foreach ( $items as $pid => $q ) {
		$o->add_product( wc_get_product( $pid ), $q );
	}
	$o->set_billing_phone( $mobile );
	$o->set_billing_first_name( 'رضا' );
	$o->calculate_totals();
	foreach ( $codes as $c ) {
		$o->apply_coupon( $c );
	}
	if ( $when ) {
		$o->set_date_created( $when );
		$o->set_date_paid( $when );
	}
	$o->save();
	$o->update_status( $status );
	return wc_get_order( $o->get_id() );
}
function camp( string $kind, array $cfg, string $status = 'active' ): array {
	$id = Campaigns::save( 0, 'T ' . $kind, $kind, Campaigns::merge( Campaigns::defaults(), $cfg ) );
	if ( $status ) {
		Campaigns::set_status( $id, $status );
	}
	return Campaigns::get( $id );
}
function stop( array $c ): void { Campaigns::set_status( $c['id'], 'cancelled' ); }
function issues( int $cid ): array { global $wpdb; return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'issues' ) . ' WHERE campaign_id=%d ORDER BY id', $cid ), ARRAY_A ); }
function run_batch( array $c ): void { Runner::batch( $c['id'], 'r1', 0 ); }
wc_load_cart();
function cart( array $items, array $codes = array() ): float {
	WC()->cart->empty_cart();
	wc_clear_notices();
	foreach ( $items as $p => $q ) {
		WC()->cart->add_to_cart( $p, $q );
	}
	foreach ( $codes as $c ) {
		WC()->cart->apply_coupon( $c );
	}
	WC()->cart->calculate_totals();
	return (float) WC()->cart->get_discount_total();
}
function shared( array $coupon, array $rules = array(), array $more = array() ): array {
	static $n = 0;
	return camp( 'public', array_merge( array( 'coupon' => $coupon + array( 'mode' => 'shared', 'code' => 'T' . ++$n . 'X', 'per_user' => 0 ), 'rules' => $rules ), $more ) );
}

/* ---- helpers ---- */
ok( '09121234567' === Util::mobile( '+98 912 123 4567' ) && '09121234567' === Util::mobile( '۰۹۱۲۱۲۳۴۵۶۷' ) && '09121234567' === Util::mobile( '9121234567' ) && '' === Util::mobile( '02133445566' ), 'mobile spellings' );
ok( '0499370899' === Util::national_id( '499370899' ) && '' === Util::national_id( '1111111111' ) && '' === Util::national_id( '0499370898' ), 'national id checksum + lost zero' );
$bad = 0;
for ( $i = 0; $i < 20000; $i += 13 ) {
	$ts = strtotime( '1990-01-01 12:00 UTC' ) + $i * DAY_IN_SECONDS;
	[ $y, $m, $d ] = Jalali::from_gregorian( ...array_map( 'intval', explode( '-', gmdate( 'Y-n-j', $ts ) ) ) );
	$bad += gmdate( 'Y-n-j', $ts ) !== implode( '-', Jalali::to_gregorian( $y, $m, $d ) ) ? 1 : 0;
}
ok( 0 === $bad && array( 1405, 10, 2 ) === Jalali::from_gregorian( 2026, 12, 23 ), 'Jalali round trip' );
ok( 0 === Util::parse_date( '1404/12/30' ) && Util::parse_date( '1403/12/30' ) > 0, 'leap Esfand' );
ok( 'KEY' === Util::secret( 'sms_key' ) && false === strpos( wp_json_encode( get_option( Util::OPTION ) ), '"KEY"' ), 'key encrypted at rest' );

/* ---- customers, segments, lists ---- */
$cat   = wp_insert_term( 'سنگ' . wp_rand(), 'product_cat' )['term_id'];
$child = wp_insert_term( 'مرمر' . wp_rand(), 'product_cat', array( 'parent' => $cat ) )['term_id'];
$tag   = wp_insert_term( 'ویژه' . wp_rand(), 'product_tag' )['term_id'];
$p1    = product( 100000 );
$p2    = product( 250000, array( 'cats' => array( $child ) ) );
$ps    = product( 200000, array( 'sale' => 150000 ) );
$pt    = product( 50000, array( 'tags' => array( $tag ) ) );
$m1    = mob();
$m2    = mob();
$m3    = mob();
$u1    = user( array( 'billing_phone' => $m1, 'billing_city' => 'اصفهان', 'billing_state' => 'ESF', 'otino_national_code' => '0499370899' ), '2024-01-01 00:00:00' );
$u2    = user( array( 'billing_phone' => $m2 ) );
order( $u1, $m1, array( $p2 => 10 ), '2025-01-10' );
order( $u1, $m1, array( $p2 => 10 ), '2025-02-10' );
order( $u1, $m1, array( $p1 => 10 ), '2025-03-10' );
order( 0, $m3, array( $p1 => 2 ) );
$c1 = Customers::find( $u1 );
ok( 3 === (int) $c1['orders'] && 6000000.0 === (float) $c1['spent'] && 1000000.0 === (float) $c1['last_total'], 'purchase totals', $c1 );
ok( 1 === (int) Customers::find( 0, $m3 )['orders'], 'guest customer by mobile' );
$who = static function ( array $groups ): array {
	return array_column( Segments::page( array( 'mode' => 'conditions', 'lists' => array(), 'groups' => Segments::sanitize( $groups ) ), 0, 100 )[0], 'mobile' );
};
$r = static fn( $f, $op, $v, $v2 = '' ) => array( 'f' => $f, 'op' => $op, 'v' => $v, 'v2' => $v2 );
ok( array( $m1 ) === $who( array( array( $r( 'spent', 'gte', '5,000,000' ), $r( 'orders', 'gte', 3 ), $r( 'last_order', 'older', 90 ) ) ) ), 'AND: the win-back example' );
$x = $who( array( array( $r( 'spent', 'gte', 5000000 ) ), array( $r( 'orders', 'lte', 0 ) ) ) );
ok( in_array( $m1, $x, true ) && in_array( $m2, $x, true ) && ! in_array( $m3, $x, true ), 'OR groups' );
ok( array( $m1 ) === $who( array( array( $r( 'category', 'in', array( $cat ) ) ) ) ), 'bought from parent category' );
ok( ! in_array( $m1, $who( array( array( $r( 'product', 'not_in', array( $p1 ) ) ) ) ), true ), 'did not buy product' );
ok( array( $m1 ) === $who( array( array( $r( 'registered', 'between', '1402/01/01', '1403/01/01' ) ) ) ), 'registered between Jalali dates' );
ok( array( $m1 ) === $who( array( array( $r( 'state', 'in', array( 'ESF' ) ), $r( 'city', 'has', 'اصفهان' ) ) ) ), 'state and city' );
ok( array( $m1 ) === $who( array( array( $r( 'status', 'in', array( 'inactive' ) ) ) ) ), 'inactive status' );
ok( array( $m1 ) === $who( array( array( $r( 'spent', 'between', 5000000, 7000000 ) ) ) ), 'between' );
ok( array( $m1 ) === $who( array( array( $r( 'bought_dates', 'between', '1403/10/01', '1403/11/30' ) ) ) ), 'bought in date range' );
ok( array() === Segments::sanitize( array( array( $r( 'spent; DROP', 'gte', 1 ), $r( 'city', 'has', '' ) ) ) ), 'unknown and empty conditions dropped' );
$list = Lists::create( 'L' );
$res  = Lists::import( $list, "نام,موبایل\nسارا,$m2\n" . Util::fa( $m1 ) . "\n499370899\n0012345679\nabc\n$m2" );
ok( 4 === $res['added'] && 1 === $res['duplicate'] && 1 === $res['unmatched'], 'list import', $res );
$nid = $wpdb->get_row( 'SELECT * FROM ' . DB::t( 'list_members' ) . " WHERE type='nid' AND mobile<>''", ARRAY_A );
ok( $nid && $nid['mobile'] === $m1 && (int) $nid['user_id'] === $u1 && false === strpos( wp_json_encode( $nid ), '0499370899' ), 'national id resolved, not stored', $nid );
$m4 = mob();
$u4 = user( array( 'billing_phone' => $m4 ) );
update_user_meta( $u4, 'otino_national_code', '0012345679' );
ok( $m4 === $wpdb->get_var( 'SELECT mobile FROM ' . DB::t( 'list_members' ) . " WHERE type='nid' AND user_id=$u4" ), 'waiting national id attaches later' );

/* ---- discounts ---- */
$c = shared( array( 'type' => 'percent', 'amount' => 10 ), array( 'min_amount' => 300000 ) );
$k = $c['config']['coupon']['code'];
ok( 0.0 === cart( array( $p1 => 2 ), array( $k ) ) && 40000.0 === cart( array( $p1 => 4 ), array( $k ) ), 'percent over minimum' );
$c = shared( array( 'type' => 'percent', 'amount' => 10 ), array( 'min_amount' => 200000, 'max_amount' => 400000 ) );
$k = $c['config']['coupon']['code'];
ok( 30000.0 === cart( array( $p1 => 3 ), array( $k ) ) && 0.0 === cart( array( $p1 => 5 ), array( $k ) ), 'price range' );
$c = shared( array( 'type' => 'percent', 'amount' => 50, 'max_discount' => 70000 ) );
ok( 70000.0 === cart( array( $p1 => 3, $p2 => 1 ), array( $c['config']['coupon']['code'] ) ), 'capped percent', WC()->cart->get_discount_total() );
ok( 50000.0 === cart( array( $p1 => 1 ), array( $c['config']['coupon']['code'] ) ), 'below the cap' );
$c = shared( array( 'type' => 'tiers', 'tiers' => array( 'by' => 'amount', 'kind' => 'percent', 'rows' => array( array( 200000, 5 ), array( 500000, 10 ) ) ) ) );
$k = $c['config']['coupon']['code'];
ok( 0.0 === cart( array( $p1 => 1 ), array( $k ) ) && 10000.0 === cart( array( $p1 => 2 ), array( $k ) ) && 50000.0 === cart( array( $p1 => 5 ), array( $k ) ), 'tiers by amount' );
$c = shared( array( 'type' => 'tiers', 'tiers' => array( 'by' => 'qty', 'kind' => 'fixed', 'rows' => array( array( 2, 10000 ), array( 3, 33333 ) ) ) ) );
$k = $c['config']['coupon']['code'];
ok( 10000.0 === cart( array( $p1 => 2 ), array( $k ) ) && 33333.0 === cart( array( $p1 => 1, $p2 => 1, $pt => 1 ), array( $k ) ), 'fixed tiers by quantity, exact', WC()->cart->get_discount_total() );
$c = shared( array( 'type' => 'percent', 'amount' => 10 ), array( 'ex_sale' => 1 ) );
ok( 10000.0 === cart( array( $p1 => 1, $ps => 1 ), array( $c['config']['coupon']['code'] ) ), 'sale items left out' );
$c = shared( array( 'type' => 'fixed', 'amount' => 30000 ), array( 'ex_sale' => 1 ) );
ok( 30000.0 === cart( array( $p1 => 1, $ps => 1 ), array( $c['config']['coupon']['code'] ) ) && 0.0 === cart( array( $ps => 1 ), array( $c['config']['coupon']['code'] ) ), 'fixed amount, sale items left out' );
$c = shared( array( 'type' => 'percent', 'amount' => 10 ), array( 'cats' => array( $cat ) ) );
ok( 25000.0 === cart( array( $p1 => 1, $p2 => 1 ), array( $c['config']['coupon']['code'] ) ), 'category incl. children' );
$c = shared( array( 'type' => 'percent', 'amount' => 10 ), array( 'ex_products' => array( $p2 ) ) );
ok( 10000.0 === cart( array( $p1 => 1, $p2 => 1 ), array( $c['config']['coupon']['code'] ) ), 'excluded product' );
$c = shared( array( 'type' => 'percent', 'amount' => 10 ), array( 'tags' => array( $tag ) ) );
ok( 5000.0 === cart( array( $p1 => 1, $pt => 1 ), array( $c['config']['coupon']['code'] ) ) && 0.0 === cart( array( $p1 => 1 ), array( $c['config']['coupon']['code'] ) ), 'tag' );
$c = shared( array( 'type' => 'percent', 'amount' => 10 ), array( 'item_min' => 200000 ) );
ok( 25000.0 === cart( array( $p1 => 1, $p2 => 1 ), array( $c['config']['coupon']['code'] ) ), 'item price range' );
if ( taxonomy_exists( 'product_brand' ) ) {
	$brand = wp_insert_term( 'برند' . wp_rand(), 'product_brand' )['term_id'];
	wp_set_object_terms( $p1, array( $brand ), 'product_brand' );
	$c = shared( array( 'type' => 'percent', 'amount' => 10 ), array( 'ex_brands' => array( $brand ) ) );
	ok( 25000.0 === cart( array( $p1 => 1, $p2 => 1 ), array( $c['config']['coupon']['code'] ) ), 'excluded brand' );
}
// Variable product with a colour.
$aid = wc_create_attribute( array( 'name' => 'رنگ', 'slug' => 'rang' . wp_rand( 100, 999 ) ) );
$tax = wc_get_attribute( $aid )->slug;
register_taxonomy( $tax, 'product' );
$red  = wp_insert_term( 'قرمز', $tax, array( 'slug' => 'red' ) )['term_id'];
$blue = wp_insert_term( 'آبی', $tax, array( 'slug' => 'blue' ) )['term_id'];
$vp   = new WC_Product_Variable();
$vp->set_name( 'متغیر' );
$at = new WC_Product_Attribute();
$at->set_id( $aid );
$at->set_name( $tax );
$at->set_options( array( $red, $blue ) );
$at->set_visible( true );
$at->set_variation( true );
$vp->set_attributes( array( $at ) );
$vid = $vp->save();
$var = array();
foreach ( array( 'red', 'blue' ) as $slug ) {
	$v = new WC_Product_Variation();
	$v->set_parent_id( $vid );
	$v->set_attributes( array( $tax => $slug ) );
	$v->set_regular_price( 80000 );
	$var[ $slug ] = $v->save();
}
WC_Product_Variable::sync( $vid );
$vcart = static function ( array $codes ) use ( $vid, $var, $tax, $p1 ): float {
	WC()->cart->empty_cart();
	WC()->cart->add_to_cart( $vid, 1, $var['red'], array( "attribute_$tax" => 'red' ) );
	WC()->cart->add_to_cart( $vid, 1, $var['blue'], array( "attribute_$tax" => 'blue' ) );
	WC()->cart->add_to_cart( $p1, 1 );
	foreach ( $codes as $c ) {
		WC()->cart->apply_coupon( $c );
	}
	WC()->cart->calculate_totals();
	return (float) WC()->cart->get_discount_total();
};
$c = shared( array( 'type' => 'percent', 'amount' => 10 ), array( 'attrs' => array( $red ) ) );
ok( 8000.0 === $vcart( array( $c['config']['coupon']['code'] ) ), 'attribute hits one variation', WC()->cart->get_discount_total() );
$c = shared( array( 'type' => 'percent', 'amount' => 10 ), array( 'products' => array( $var['blue'] ) ) );
ok( 8000.0 === $vcart( array( $c['config']['coupon']['code'] ) ), 'single variation' );
$c = shared( array( 'type' => 'percent', 'amount' => 10 ), array( 'ex_variable' => 1 ) );
ok( 10000.0 === $vcart( array( $c['config']['coupon']['code'] ) ), 'variable products left out' );
$c = shared( array( 'type' => 'percent', 'amount' => 10 ), array( 'weekdays' => array( ( (int) Util::raw_date( 'w', time() ) + 1 ) % 7 ) ) );
ok( 0.0 === cart( array( $p1 => 1 ), array( $c['config']['coupon']['code'] ) ), 'wrong weekday' );
$c = shared( array( 'type' => 'percent', 'amount' => 10 ), array(), array( 'schedule' => array( 'start' => time() + 3600 ) ) );
ok( 0.0 === cart( array( $p1 => 1 ), array( $c['config']['coupon']['code'] ) ), 'not started yet' );
$c = shared( array( 'type' => 'percent', 'amount' => 10 ) );
$k = $c['config']['coupon']['code'];
Campaigns::set_status( $c['id'], 'paused' );
$off = cart( array( $p1 => 1 ), array( $k ) );
Campaigns::set_status( $c['id'], 'active' );
ok( 0.0 === $off && 10000.0 === cart( array( $p1 => 1 ), array( $k ) ), 'pause and resume' );
// Order edited in wp-admin keeps the tier.
$c = shared( array( 'type' => 'tiers', 'tiers' => array( 'by' => 'amount', 'kind' => 'fixed', 'rows' => array( array( 100000, 7777 ) ) ) ) );
$o = order( 0, mob(), array( $p1 => 1, $p2 => 1 ), '', 'pending', array( $c['config']['coupon']['code'] ) );
ok( 7777.0 === (float) $o->get_discount_total(), 'coupon on an admin order', $o->get_discount_total() );
$o->recalculate_coupons();
ok( 7777.0 === (float) $o->get_discount_total(), 'recalculated admin order', $o->get_discount_total() );

/* ---- automatic discounts ---- */
$a1 = shared( array( 'type' => 'percent', 'amount' => 5, 'auto' => 1, 'code' => '' ), array( 'min_amount' => 200000 ) );
$a2 = shared( array( 'type' => 'fixed', 'amount' => 20000, 'auto' => 1, 'code' => '' ), array( 'min_amount' => 200000 ) );
ok( 0.0 === cart( array( $p1 => 1 ) ) && 20000.0 === cart( array( $p1 => 2 ) ) && 50000.0 === cart( array( $p1 => 10 ) ), 'best automatic discount wins', WC()->cart->get_applied_coupons() );
$key = array_key_first( WC()->cart->get_cart() );
WC()->cart->set_quantity( $key, 1 );
ok( 0.0 === (float) WC()->cart->get_discount_total() && ! WC()->cart->get_applied_coupons(), 'automatic discount removed when it no longer fits' );
$c = shared( array( 'type' => 'percent', 'amount' => 1 ) );
ok( 2000.0 === cart( array( $p1 => 2 ), array( $c['config']['coupon']['code'] ) ), 'typed code replaces the automatic one', WC()->cart->get_applied_coupons() );
$_SERVER['REQUEST_URI'] = '/cart/?remove_coupon=x';
cart( array( $p1 => 2 ) );
WC()->cart->remove_coupon( WC()->cart->get_applied_coupons()[0] );
WC()->cart->calculate_totals();
ok( 10000.0 === (float) WC()->cart->get_discount_total(), 'declined automatic discount stays off, next best applies', WC()->cart->get_discount_total() );
$_SERVER['REQUEST_URI'] = '/';
cart( array( $p1 => 1 ) );
ok( false !== strpos( Coupons::progress_html(), 'فقط' ), 'progress bar text' );
stop( $a1 );
stop( $a2 );

/* ---- one-time codes ---- */
$sms = array( 'on' => 1, 'text' => '{first_name} {coupon_code} {discount_amount} {expiry_date} {coupon_link}' );
$c   = camp( 'once', array( 'audience' => array( 'mode' => 'lists', 'lists' => array( $list ) ), 'sms' => $sms ) );
Runner::tick();
Runner::tick();
run_batch( $c );
run_batch( $c );
ok( count( issues( $c['id'] ) ) === (int) $wpdb->get_var( 'SELECT COUNT(DISTINCT mobile) FROM ' . DB::t( 'list_members' ) . " WHERE list_id=$list AND mobile<>''" ), 'one code per person even when cron repeats', count( issues( $c['id'] ) ) );
ok( 'finished' === Campaigns::get( $c['id'] )['status'], 'one-off finishes' );
Messages::process();
ok( count( $sent ) === count( issues( $c['id'] ) ) && 0 === preg_match( '/\{\w+\}/', $sent[0]['message'] ), 'SMS sent, variables filled', $sent[0]['message'] ?? null );
Messages::process();
ok( count( $sent ) === count( issues( $c['id'] ) ), 'nothing sent twice' );
$wpdb->query( 'UPDATE ' . DB::t( 'messages' ) . " SET sent_at='" . Util::now( -600 ) . "'" );
Messages::check_delivery();
ok( 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DB::t( 'messages' ) . " WHERE status='sent' AND delivery<>'delivered'" ), 'delivery report' );
$mine = null;
foreach ( issues( $c['id'] ) as $i ) {
	$mine = $i['mobile'] === $m2 ? $i : $mine;
}
wp_set_current_user( $u2 );
ok( 10000.0 === cart( array( $p1 => 1 ), array( $mine['code'] ) ), 'owner uses the code' );
wp_set_current_user( $u1 );
ok( 0.0 === cart( array( $p1 => 1 ), array( $mine['code'] ) ), 'another account cannot' );
wp_set_current_user( 0 );
cart( array( $p1 => 1 ), array( $mine['code'] ) );
$e = new WP_Error();
Coupons::checkout_validation( array( 'billing_phone' => $m1, 'payment_method' => 'cod' ), $e );
$e2 = new WP_Error();
Coupons::checkout_validation( array( 'billing_phone' => $m2, 'payment_method' => 'cod' ), $e2 );
ok( $e->has_errors() && ! $e2->has_errors(), 'guest checkout checks the mobile' );
$o = order( $u2, $m2, array( $p1 => 1 ), '', 'completed', array( $mine['code'] ) );
$rep = Reports::campaigns()[ $c['id'] ];
ok( 1 === (int) $rep['used'] && 90000.0 === (float) $rep['revenue'] && 10000.0 === (float) $rep['discount'], 'report', $rep );
ok( 0.0 === cart( array( $p1 => 1 ), array( $mine['code'] ) ), 'one-time code is spent' );
$o->update_status( 'cancelled' );
ok( 0 === (int) Reports::campaigns()[ $c['id'] ]['used'], 'cancelled order leaves the report' );
$c = shared( array( 'type' => 'percent', 'amount' => 10, 'usage_limit' => 1 ) );
order( 0, mob(), array( $p1 => 1 ), '', 'completed', array( $c['config']['coupon']['code'] ) );
ok( 'finished' === Campaigns::get( $c['id'] )['status'], 'campaign stops at its usage limit' );
$c = shared( array( 'type' => 'percent', 'amount' => 10, 'per_user' => 1 ) );
$mm = mob();
order( 0, $mm, array( $p1 => 1 ), '', 'completed', array( $c['config']['coupon']['code'] ) );
cart( array( $p1 => 1 ), array( $c['config']['coupon']['code'] ) );
$e = new WP_Error();
Coupons::checkout_validation( array( 'billing_phone' => $mm, 'payment_method' => 'cod' ), $e );
ok( $e->has_errors(), 'same mobile, second account: refused' );
$c = shared( array( 'type' => 'percent', 'amount' => 10 ), array( 'payments' => array( 'bacs' ) ) );
cart( array( $p1 => 1 ), array( $c['config']['coupon']['code'] ) );
$e = new WP_Error();
Coupons::checkout_validation( array( 'billing_phone' => mob(), 'payment_method' => 'cod' ), $e );
ok( $e->has_errors(), 'payment method condition' );

/* ---- purchase credit ---- */
$xl = Export::xlsx( array( array( 'ردیف', 'نام', 'موبایل', 'اعتبار' ), array( 1, 'مریم', 9120000101, 300000 ), array( 2, 'کاوه', '۰۹۱۲۰۰۰۰۱۰۲', '' ), array( 3, 'بی‌شماره', '', '' ) ) );
$sheet = SmartDeal\Sheet::read( $xl );
$org   = Lists::create( 'Org' );
$res   = Lists::import_rows( $org, $sheet );
ok( 2 === $res['added'] && 1 === count( $res['invalid'] ), 'xlsx import by headings', array( $res, $sheet ) );
ok( 300000.0 === (float) $wpdb->get_var( 'SELECT amount FROM ' . DB::t( 'list_members' ) . " WHERE mobile='09120000101'" ), 'personal credit column' );
ok( is_wp_error( SmartDeal\Sheet::read( __FILE__ ) ), 'not a workbook' );
$c = camp( 'once', array( 'audience' => array( 'mode' => 'lists', 'lists' => array( $org ) ), 'coupon' => array( 'type' => 'credit', 'amount' => 200000, 'auto_owner' => 1, 'keep' => 1 ), 'sms' => $sms ) );
run_batch( $c );
$i1 = issues( $c['id'] )[0];
$i2 = issues( $c['id'] )[1];
ok( 300000.0 === (float) $i1['credit'] && 200000.0 === (float) $i2['credit'], 'credit per person, default for the rest' );
Messages::process();
ok( false !== strpos( implode( ' ', array_column( $sent, 'message' ) ), '۳۰۰٬۰۰۰' ), 'SMS shows the personal amount' );
$thief = user( array( 'billing_phone' => '09120000101' ) );
wp_set_current_user( $thief );
ok( 0.0 === cart( array( $p1 => 1 ) ), 'typing a colleague\'s number in the profile gives nothing' );
$uo = user( array( 'billing_phone' => '09120000101', '_smswt_login_mobile' => '09120000101' ) );
wp_set_current_user( $uo );
ok( 100000.0 === cart( array( $p1 => 1 ) ), 'SMS-verified owner: applied by itself', WC()->cart->get_applied_coupons() );
ok( 300000.0 === cart( array( $p1 => 5 ) ) && 200000.0 === (float) WC()->cart->get_total( 'edit' ), 'credit covers 300, customer pays 200' );
$o1 = order( $uo, '09120000101', array( $p1 => 1 ), '', 'processing', array( $i1['code'] ) );
ok( 0.0 === (float) $o1->get_total() && 200000.0 === Credit::balance( (int) $i1['id'] ), 'first order: fully covered, 200 left', Credit::balance( (int) $i1['id'] ) );
ok( 200000.0 === cart( array( $p1 => 5 ) ), 'second order gets the rest' );
$o2 = wc_create_order( array( 'customer_id' => $uo ) );
$o2->add_product( wc_get_product( $p1 ), 5 );
$o2->set_billing_phone( '09120000101' );
$o2->calculate_totals();
$o2->apply_coupon( $i1['code'] );
$o2->save();
$o3 = wc_create_order( array( 'customer_id' => $uo ) );
$o3->add_product( wc_get_product( $p1 ), 5 );
$o3->set_billing_phone( '09120000101' );
$o3->calculate_totals();
$o3->apply_coupon( $i1['code'] );
$o3->save();
Credit::on_checkout( $o2 );
$blocked = false;
try {
	Credit::on_checkout( $o3 );
} catch ( Exception $x ) {
	$blocked = true;
}
ok( $blocked && 0.0 === Credit::balance( (int) $i1['id'] ), 'two checkouts at once cannot double-spend' );
$o3->payment_complete();
ok( 'on-hold' === wc_get_order( $o3->get_id() )->get_status(), 'late payment without credit waits for the shop', wc_get_order( $o3->get_id() )->get_status() );
wc_get_order( $o3->get_id() )->update_status( 'cancelled' );
$wpdb->update( DB::t( 'credit' ), array( 'updated_at' => Util::now( -7200 ) ), array( 'order_id' => $o2->get_id() ) );
ok( 200000.0 === Credit::balance( (int) $i1['id'] ), 'unpaid order frees its credit after an hour' );
$o1->update_status( 'cancelled' );
ok( 300000.0 === Credit::balance( (int) $i1['id'] ), 'cancelled order gives the credit back' );
$o1 = order( $uo, '09120000101', array( $p1 => 4 ), '', 'completed', array( $i1['code'] ) );
ok( 0.0 === cart( array( $p1 => 1 ) ), 'spent credit no longer applies' );
$t = Reports::people_sum( $c['id'] );
ok( 2.0 === $t['people'] && 1.0 === $t['used'] && 500000.0 === $t['credit'] && 300000.0 === $t['credit_used'] && 100000.0 === $t['revenue'], 'company report totals', $t );
ok( array( '09120000102' ) === array_column( Reports::people( $c['id'], 'unused', 50 ), 'mobile' ) && array( '09120000101' ) === array_column( Reports::people( $c['id'], 'used', 50 ), 'mobile' ), 'who used it and who did not' );
ok( 0 === Messages::remind( $c['id'] ), 'no reminder within a day' );
$wpdb->query( 'UPDATE ' . DB::t( 'messages' ) . " SET sent_at='" . Util::now( -2 * DAY_IN_SECONDS ) . "' WHERE campaign_id=" . $c['id'] );
$n0 = count( $sent );
ok( 1 === Messages::remind( $c['id'] ), 'reminder only to who has not used it' );
Messages::process();
ok( count( $sent ) === $n0 + 1 && '09120000102' === end( $sent )['receptor'], 'reminder sent' );
$c = camp( 'once', array( 'audience' => array( 'mode' => 'lists', 'lists' => array( $org ) ), 'coupon' => array( 'type' => 'credit', 'amount' => 200000, 'keep' => 0 ), 'sms' => $sms ) );
run_batch( $c );
$k = issues( $c['id'] )[1]['code'];
order( 0, '09120000102', array( $p1 => 1 ), '', 'completed', array( $k ) );
wp_set_current_user( 0 );
ok( 0.0 === cart( array( $p1 => 1 ), array( $k ) ), 'single-purchase credit' );

/* ---- groups and accounts ---- */
$na = mob();
$nb = mob();
$nc = mob();
$g1 = Lists::create( 'اداره کار' );
$old = user( array( 'billing_phone' => $nb, 'malidev_mobile' => $nb, 'billing_address_1' => 'قدیمی', 'billing_city' => 'یزد' ) );
$sq = user( array( 'billing_phone' => $nc ) );
$w0 = camp( 'welcome', array( 'sms' => $sms ) );
$res = Lists::import_rows( $g1, array( array( 'شماره', 'کدملی', 'نام', 'نام خانوادگی', 'نام پدر', 'استان', 'شهر', 'آدرس', 'کد پستی', 'ایمیل' ), array( substr( $na, 1 ), '499370899', 'نسترن', 'کاظمی', 'علی', 'استان اصفهان', 'کاشان', 'خ. امام، پ ۱۲', '۸۷۱۳۶-۱۲۳۴۵', "n$na@example.test" ), array( $nb, '', 'بهرام', 'ی', '', 'تهران', 'تهران', 'جدید', '1111111111', '' ), array( $nc, '0012345679', 'مهدی', 'ز', '', '', '', 'محرمانه', '', '' ) ), 'auto', true );
$raw = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'list_members' ) . ' WHERE mobile = %s AND list_id = %d', $na, $g1 ), ARRAY_A );
ok( 3 === $res['added'] && 'نسترن' === $raw['name'] && 'کاظمی' === $raw['last_name'] && false === strpos( wp_json_encode( $raw, JSON_UNESCAPED_UNICODE ), '0499370899' ) && false === strpos( wp_json_encode( $raw, JSON_UNESCAPED_UNICODE ), 'امام' ), 'group row; details encrypted while waiting', $raw );
Accounts::queue( $g1 );
Accounts::batch( $g1 );
$un = get_user_by( 'login', $na );
ok( $un && 'ESF' === get_user_meta( $un->ID, 'billing_state', true ) && 'کاشان' === get_user_meta( $un->ID, 'billing_city', true ) && 'خ. امام، پ ۱۲' === get_user_meta( $un->ID, 'billing_address_1', true ) && '8713612345' === get_user_meta( $un->ID, 'billing_postcode', true ) && '0499370899' === get_user_meta( $un->ID, 'otino_national_code', true ) && 'کاظمی' === get_user_meta( $un->ID, 'last_name', true ), 'account ready for an order', $un ? array_map( 'current', get_user_meta( $un->ID ) ) : null );
ok( $na === Customers::verified_mobile( $un->ID ) && in_array( 'customer', $un->roles, true ), 'account belongs to the number' );
ok( 'قدیمی' === get_user_meta( $old, 'billing_address_1', true ) && 'یزد' === get_user_meta( $old, 'billing_city', true ), 'existing account keeps its own address' );
ok( '' === get_user_meta( $sq, 'billing_address_1', true ) && '' === get_user_meta( $sq, 'otino_national_code', true ) && ! get_user_by( 'login', $nc ), 'unproven number: no private data written, no second account' );
$st = $wpdb->get_col( 'SELECT account FROM ' . DB::t( 'list_members' ) . " WHERE list_id=$g1 ORDER BY id" );
ok( array( '2', '3', '3' ) === $st && 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DB::t( 'list_members' ) . " WHERE profile <> ''" ), 'states shown, waiting details dropped', $st );
ok( ! as_has_scheduled_action( 'smartdeal_delayed', array( $w0['id'], 'welcome', $un->ID ), 'smartdeal' ), 'imported people get no welcome campaign' );
stop( $w0 );
ok( 0 === Accounts::queue( $g1 ), 'nobody queued twice' );
$c = camp( 'once', array( 'audience' => array( 'mode' => 'lists', 'lists' => array( $g1 ) ), 'coupon' => array( 'type' => 'credit', 'amount' => 200000, 'auto_owner' => 1, 'popup_owner' => 1 ), 'sms' => $sms ) );
run_batch( $c );
$pp = Popups::owner_popup( $un->ID );
ok( $pp && 0 === strpos( $pp['title'], 'نسترن عزیز' ) && false !== strpos( $pp['title'], '۲۰۰٬۰۰۰' ) && $pp['code'], 'popup after login', $pp );
ok( null === Popups::owner_popup( $sq ) && null === Popups::owner_popup( 0 ), 'popup hidden from others' );
wp_set_current_user( $un->ID );
ok( 100000.0 === cart( array( $p1 => 1 ) ), 'credit applied in the new account' );
wp_set_current_user( 0 );
Campaigns::set_status( $c['id'], 'finished' );
$nd = mob();
Lists::import_rows( $g1, array( array( 'موبایل', 'نام' ), array( $nd, 'تازه' ) ) );
Runner::batch( $c['id'], explode( '|', issues( $c['id'] )[0]['dedupe'] )[1], 0 );
ok( 4 === count( issues( $c['id'] ) ), 'late joiner gets a code, the others do not get a second one', count( issues( $c['id'] ) ) );

/* ---- automations ---- */
[ $jy, $jm, $jd ] = Jalali::parts( Util::day( time(), 2 ) );
$bd = implode( '-', Jalali::to_gregorian( 1370, $jm, min( $jd, 29 ) ) );
$mb = mob();
$ub = user( array( 'billing_phone' => $mb, 'smartdeal_birthdate' => $bd ) );
$c  = camp( 'birthday', array( 'trig' => array( 'days_before' => 3 ), 'coupon' => array( 'valid_days' => 7 ), 'sms' => $sms ) );
run_batch( $c );
Runner::batch( $c['id'], 'r2', 0 );
$i = issues( $c['id'] );
ok( 1 === count( $i ) && $i[0]['mobile'] === $mb, 'birthday: once a year', $i );
ok( abs( Util::ts( $i[0]['expires_at'] ) - Util::day( time(), 2 + 8 ) ) < 2 * DAY_IN_SECONDS, 'birthday code lives 7 days past the birthday', $i[0]['expires_at'] );
$c = camp( 'welcome', array( 'sms' => $sms, 'rules' => array( 'first_order' => 1 ) ) );
Runner::on_register( $u2 );
ok( as_has_scheduled_action( 'smartdeal_delayed', array( $c['id'], 'welcome', $u2 ), 'smartdeal' ), 'welcome scheduled' );
Runner::delayed( $c['id'], 'welcome', $u2 );
Runner::delayed( $c['id'], 'welcome', $u2 );
ok( 1 === count( issues( $c['id'] ) ), 'welcome once' );
wp_set_current_user( $u1 );
$code = shared( array( 'type' => 'percent', 'amount' => 10 ), array( 'first_order' => 1 ) )['config']['coupon']['code'];
ok( 0.0 === cart( array( $p1 => 1 ), array( $code ) ), 'first-order code refused for a returning customer' );
wp_set_current_user( 0 );
$c = camp( 'segment', array( 'trig' => array( 'cooldown' => 90 ), 'audience' => array( 'mode' => 'conditions', 'groups' => array( array( $r( 'last_order', 'older', 90 ) ) ) ), 'sms' => $sms ) );
run_batch( $c );
run_batch( $c );
ok( array( $m1 ) === array_column( issues( $c['id'] ), 'mobile' ), 'win-back with cooldown' );
$o = order( 0, $m3, array( $p1 => 5 ) );
$c = camp( 'purchase', array( 'trig' => array( 'min_order' => 400000, 'cooldown' => 30 ), 'sms' => $sms ) );
Runner::delayed( $c['id'], 'purchase', $o->get_id() );
ok( 1 === count( issues( $c['id'] ) ), 'after purchase' );
$c = camp( 'bulk', array( 'coupon' => array( 'pattern' => 'CARD-########', 'owner_only' => 0, 'max_codes' => 30 ) ) );
Runner::bulk( $c['id'], 50 );
ok( 30 === count( issues( $c['id'] ) ) && 30 === count( array_unique( array_column( issues( $c['id'] ), 'code' ) ) ), 'bulk codes with a cap', count( issues( $c['id'] ) ) );
ok( 10000.0 === cart( array( $p1 => 1 ), array( issues( $c['id'] )[0]['code'] ) ), 'bulk code works for anyone' );

/* ---- abandoned cart ---- */
$c = camp( 'cart', array( 'trig' => array( 'delay' => 60 ), 'sms' => array( 'on' => 1, 'text' => '{coupon_code} {cart_link}' ) ) );
wp_set_current_user( $u4 );
cart( array( $p1 => 2 ) );
$row = $wpdb->get_row( 'SELECT * FROM ' . DB::t( 'carts' ) . ' ORDER BY id DESC LIMIT 1', ARRAY_A );
ok( $row && $row['mobile'] === $m4 && 200000.0 === (float) $row['total'], 'cart remembered', $row );
Carts::scan();
ok( ! issues( $c['id'] ), 'not too early' );
$wpdb->update( DB::t( 'carts' ), array( 'updated_at' => Util::now( -7200 ) ), array( 'id' => $row['id'] ) );
Carts::scan();
Carts::scan();
ok( 1 === count( issues( $c['id'] ) ), 'abandoned cart messaged once' );
Messages::process();
ok( false !== strpos( end( $sent )['message'], 'sdc=' ), 'cart link in SMS' );
Carts::on_order( order( $u4, $m4, array( $p1 => 1 ), '', 'pending' ) );
ok( 'recovered' === $wpdb->get_var( 'SELECT status FROM ' . DB::t( 'carts' ) . ' WHERE id=' . $row['id'] ), 'recovered cart' );
wp_set_current_user( 0 );

/* ---- referral ---- */
$f  = camp( 'referral_friend', array( 'rules' => array( 'first_order' => 1 ) ) );
$rw = camp( 'referral_reward', array( 'sms' => $sms ) );
parse_str( (string) wp_parse_url( Referrals::link( $u1 ), PHP_URL_QUERY ), $q );
$_COOKIE['smartdeal_ref'] = $q['sdr'];
WC()->session->set( 'smartdeal_gifted', null );
ok( 10000.0 === cart( array( $p1 => 1 ) ), 'friend gets the gift with the first product', WC()->cart->get_applied_coupons() );
$self = order( 0, $m1, array( $p1 => 1 ), '', 'pending' );
Referrals::attach( $self );
ok( ! $self->get_meta( Referrals::ORDER ), 'no reward for buying with your own link' );
$fo = order( 0, mob(), array( $p1 => 1 ), '', 'pending' );
Referrals::attach( $fo );
$fo->save();
$fo->update_status( 'completed' );
Referrals::reward( $fo->get_id() );
ok( 1 === count( issues( $rw['id'] ) ) && $m1 === issues( $rw['id'] )[0]['mobile'], 'referrer rewarded once' );
unset( $_COOKIE['smartdeal_ref'] );

/* ---- queue behaviour ---- */
$http = 'down';
$c    = camp( 'once', array( 'audience' => array( 'mode' => 'conditions', 'groups' => array( array( $r( 'mobile', 'has', $m1 ) ) ) ), 'sms' => $sms ) );
run_batch( $c );
Messages::process();
$msg = static fn() => $wpdb->get_row( 'SELECT * FROM ' . DB::t( 'messages' ) . ' WHERE campaign_id=' . $c['id'], ARRAY_A );
ok( 'queued' === $msg()['status'] && 1 === (int) $msg()['attempts'], 'network failure retries', $msg() );
$http = 'reject';
$wpdb->query( 'UPDATE ' . DB::t( 'messages' ) . " SET due_at='2020-01-01' WHERE campaign_id=" . $c['id'] );
Messages::process();
ok( 'failed' === $msg()['status'] && '' !== $msg()['error'], 'rejection is final and explained', $msg() );
$http = 'ok';
Messages::retry( array( 'campaign_id' => $c['id'] ) );
Messages::process();
ok( 'sent' === $msg()['status'], 'manual resend' );
Messages::set_optout( $m1, true );
$c = camp( 'once', array( 'audience' => array( 'mode' => 'conditions', 'groups' => array( array( $r( 'mobile', 'has', $m1 ) ) ) ), 'sms' => $sms ) );
run_batch( $c );
ok( ! issues( $c['id'] ), 'opted-out customers are skipped' );
Messages::set_optout( $m1, false );
Util::save_settings( array( 'window_from' => 9, 'window_to' => 21 ) );
$w = Messages::window( Util::day( time(), 0, 23 ) );
ok( '09:00' === Util::raw_date( 'H:i', $w ) && $w > Util::day( time(), 0, 23 ), 'quiet hours' );
Util::save_settings( array( 'window_from' => 0, 'window_to' => 24 ) );
$c = camp( 'once', array( 'audience' => array( 'mode' => 'conditions', 'groups' => array( array( $r( 'mobile', 'has', $m1 ) ) ) ), 'sms' => array( 'on' => 1, 'mode' => 'pattern', 'template' => 'off', 'tokens' => array( 'token' => 'coupon_code', 'token2' => 'discount_amount', 'token10' => 'first_name' ) ), 'coupon' => array( 'type' => 'fixed', 'amount' => 50000 ) ) );
run_batch( $c );
Messages::process();
$last = end( $sent );
ok( 'off' === $last['template'] && false === strpos( $last['token2'], ' ' ) && strpos( $last['url'], 'verify/lookup' ), 'pattern SMS', $last );
update_user_meta( $u1, 'billing_email', 'u1@example.test' );
Customers::sync_user( $u1 );
$c = camp( 'once', array( 'audience' => array( 'mode' => 'conditions', 'groups' => array( array( $r( 'email', 'has', 'u1@' ) ) ) ), 'email' => array( 'on' => 1, 'subject' => 'کد {first_name}', 'heading' => 'سلام', 'body' => '<b>{discount_amount}</b>' ) ) );
run_batch( $c );
Messages::process();
ok( $mails && strpos( end( $mails )['message'], issues( $c['id'] )[0]['code'] ) && strpos( end( $mails )['message'], 'sdx=' ), 'email with code and opt-out link' );

$GLOBALS['smswt_kavenegar_sms'] = new class() {
	public array $calls = array();
	public function api_key(): string { return 'SHARED'; }
	public function kavenegar_send( $to, $message, $line = '' ) { $this->calls[] = array( $to, $message ); return array( 'entries' => array( array( 'messageid' => 77 ) ) ); }
	public function kavenegar_lookup( $to, $template, $tokens ) { $this->calls[] = array( $to, $template, $tokens ); return new WP_Error( 'kavenegar_error', 'x' ); }
};
Util::save_settings( array( 'sms_provider' => 'auto' ) );
ok( 'shared' === SmartDeal\Sms::provider() && '77' === SmartDeal\Sms::text( $m1, 'hi' ) && is_wp_error( SmartDeal\Sms::pattern( $m1, 't', array( 'token' => 'a b' ) ) ), 'uses the MaliDev SMS plugin when present' );
unset( $GLOBALS['smswt_kavenegar_sms'] );

/* ---- wallet ---- */
Util::save_settings( array( 'wallet_on' => 1, 'wallet_engine' => 'own' ) );
SmartDeal\Wallet_Front::init();
$pay = static fn( array $o ): int => Wallet_Batch::start( Wallet_Batch::sanitize( $o ) );
$ledger = static fn( int $id ): array => $wpdb->get_results( 'SELECT * FROM ' . DB::t( 'wallet' ) . " WHERE batch_id=$id ORDER BY id", ARRAY_A );
$w1 = mob();
$w2 = mob();
$w3 = mob();
$a1 = user( array( 'malidev_mobile' => $w1 ) );
$gl = Lists::create( 'اداره کار' );
Lists::import_rows( $gl, array( array( 'موبایل', 'نام', 'اعتبار' ), array( $w1, 'مریم', '300000' ), array( $w2, 'حسن', '۵۰۰,۰۰۰' ), array( $w3, 'نرگس', '' ), array( 'x@y.com', '', '900000' ) ) );
$events = array();
add_action( 'smartdeal_wallet_batch', static function ( $b ) use ( &$events ) { $events[] = $b; } );
add_action( 'smartdeal_wallet_returned', static function ( $o, $a ) use ( &$events ) { $events[] = array( 'order' => $o, 'amount' => $a ); }, 10, 2 );
$prev = Wallet_Batch::preview( Wallet_Batch::sanitize( array( 'target' => 'list', 'list' => $gl, 'by' => 'column', 'op' => 'add' ) ) );
ok( 2 === $prev['n'] && 800000.0 === $prev['sum'] && 2 === $prev['left'], 'wallet preview by column', $prev );
$b1 = $pay( array( 'target' => 'list', 'list' => $gl, 'by' => 'column', 'op' => 'add', 'source' => 'company' ) );
ok( 300000.0 === Wallet::user_balance( $a1 ) && 500000.0 === Wallet::balance( 'm' . $w2 ) && 'اداره کار' === $events[0]['company'] && 800000.0 === $events[0]['amount'], 'group charge from the credit column', $events );
Wallet_Batch::process( $b1 );
ok( 300000.0 === Wallet::user_balance( $a1 ) && 1 === count( $events ), 'running a batch again changes nothing' );
$pay( array( 'target' => 'list', 'list' => $gl, 'by' => 'same', 'amount' => '۱۰۰,۰۰۰', 'op' => 'add' ) );
ok( 400000.0 === Wallet::user_balance( $a1 ) && 100000.0 === Wallet::balance( 'm' . $w3 ), 'same amount for a group' );
$x = $pay( array( 'target' => 'list', 'list' => $gl, 'by' => 'same', 'amount' => 150000, 'op' => 'sub', 'short' => 'skip' ) );
ok( 250000.0 === Wallet::user_balance( $a1 ) && 100000.0 === Wallet::balance( 'm' . $w3 ) && 1 === (int) Wallet_Batch::get( $x )['skipped'], 'deduct, skip who has less' );
$x = $pay( array( 'target' => 'one', 'mobile' => $w3, 'amount' => 150000, 'op' => 'sub' ) );
ok( 0.0 === Wallet::balance( 'm' . $w3 ) && -100000.0 === (float) Wallet_Batch::get( $x )['total'], 'deduct down to zero' );
$u = Wallet_Batch::undo( $x );
ok( $u && 100000.0 === Wallet::balance( 'm' . $w3 ) && 0 === Wallet_Batch::undo( $x ) && 0 === Wallet_Batch::undo( $u ), 'undo once' );
$pay( array( 'target' => 'holder', 'holder' => 'u' . $a1, 'amount' => 180000, 'op' => 'set' ) );
ok( 180000.0 === Wallet::user_balance( $a1 ), 'set the balance' );
ok( is_wp_error( Wallet_Batch::sanitize( array( 'target' => 'one', 'mobile' => '12', 'amount' => 5 ) ) ) && is_wp_error( Wallet_Batch::sanitize( array( 'target' => 'list', 'list' => $gl, 'amount' => 0 ) ) ) && is_wp_error( Wallet_Batch::sanitize( array( 'target' => 'holder', 'holder' => "u1' OR 1", 'amount' => 5 ) ) ), 'bad wallet requests refused' );
// Somebody else's number typed as billing phone opens nothing.
$thief = user( array( 'billing_phone' => $w2 ) );
ok( 0.0 === Wallet::user_balance( $thief ) && 0 === Wallet::owner( $w2 ), 'billing phone does not open a wallet' );
$a2 = user( array( '_smswt_login_mobile' => $w2 ) );
ok( 450000.0 === Wallet::user_balance( $a2 ) && 0.0 === Wallet::balance( 'm' . $w2 ), 'money waits for the SMS login', Wallet::user_balance( $a2 ) );
// Checkout.
wp_set_current_user( $a1 );
WC()->session->set( 'smartdeal_wallet', null );
$fee = static function (): float {
	foreach ( WC()->cart->get_fees() as $f ) {
		if ( 'smartdeal_wallet' === $f->id ) {
			return (float) $f->total;
		}
	}
	return 0.0;
};
cart( array( $p1 => 1 ) );
ok( -100000.0 === $fee() && 0.0 === (float) WC()->cart->get_total( 'edit' ), 'wallet covers a small cart', $fee() );
cart( array( $p1 => 3 ) );
ok( -180000.0 === $fee() && 120000.0 === (float) WC()->cart->get_total( 'edit' ), 'wallet pays part, the rest is due' );
$c = shared( array( 'type' => 'percent', 'amount' => 50 ) );
cart( array( $p1 => 3 ), array( $c['config']['coupon']['code'] ) );
ok( -150000.0 === $fee() && 0.0 === (float) WC()->cart->get_total( 'edit' ), 'coupon first, then the wallet', $fee() );
WC()->session->set( 'smartdeal_wallet', 'no' );
cart( array( $p1 => 1 ) );
ok( 0.0 === $fee(), 'customer unticked the wallet' );
WC()->session->set( 'smartdeal_wallet', 'yes' );
$place = static function ( int $qty ) use ( $p1, $w1 ): WC_Order {
	cart( array( $p1 => $qty ) );
	WC()->session->set( 'order_awaiting_payment', null );
	$id = WC()->checkout()->create_order( array( 'payment_method' => 'cod', 'billing_phone' => $w1, 'billing_first_name' => 'م', 'billing_email' => 'a@b.co' ) );
	$o  = wc_get_order( $id );
	do_action( 'woocommerce_checkout_order_processed', $id, array(), $o );
	return wc_get_order( $id );
};
$o1 = $place( 3 );
ok( 180000.0 === Wallet::on_order( $o1 ) && 120000.0 === (float) $o1->get_total() && 0.0 === Wallet::user_balance( $a1 ), 'money is held while the customer pays', Wallet::user_balance( $a1 ) );
$o1->payment_complete();
ok( 'done' === $wpdb->get_var( 'SELECT status FROM ' . DB::t( 'wallet' ) . ' WHERE order_id=' . $o1->get_id() ) && 300000.0 === (float) Customers::find( $a1 )['spent'], 'paid: settled, and counts as full sales', Customers::find( $a1 ) );
ok( true === Wallet::give_back( $o1, 30000 ) && is_wp_error( Wallet::give_back( $o1, 160000 ) ) && 30000.0 === Wallet::user_balance( $a1 ), 'part goes back, never more than was paid' );
wc_get_order( $o1->get_id() )->update_status( 'completed' );
ok( 30000.0 === Wallet::user_balance( $a1 ), 'later statuses do not charge again' );
$events = array();
wc_get_order( $o1->get_id() )->update_status( 'cancelled' );
ok( 180000.0 === Wallet::user_balance( $a1 ) && 150000.0 === $events[0]['amount'], 'cancel returns the rest', array( Wallet::user_balance( $a1 ), $events ) );
wc_get_order( $o1->get_id() )->update_status( 'refunded' );
ok( 180000.0 === Wallet::user_balance( $a1 ), 'returned once' );
wc_get_order( $o1->get_id() )->update_status( 'processing' );
ok( 30000.0 === Wallet::user_balance( $a1 ), 'reactivated order takes it again', Wallet::user_balance( $a1 ) );
wc_get_order( $o1->get_id() )->update_status( 'cancelled' );
// Two orders racing for the same money.
$oa = $place( 3 );
$lost = null;
try {
	$ob = wc_create_order( array( 'customer_id' => $a1 ) );
	$ob->add_product( wc_get_product( $p1 ), 3 );
	$it = new WC_Order_Item_Fee();
	$it->set_name( 'w' );
	$it->set_total( -180000 );
	$it->update_meta_data( Wallet::META, 1 );
	$ob->add_item( $it );
	$ob->calculate_totals( false );
	$ob->save();
	WC()->session->set( 'order_awaiting_payment', null );
	Wallet::on_checkout( $ob );
} catch ( Exception $e ) {
	$lost = $e->getMessage();
}
ok( null !== $lost && 0.0 === Wallet::user_balance( $a1 ), 'the same money cannot pay two orders', $lost );
$ob->payment_complete();
ok( wc_get_order( $ob->get_id() )->has_status( 'on-hold' ), 'bank paid but wallet spent elsewhere: on hold' );
$wpdb->query( 'DELETE FROM ' . DB::t( 'wallet' ) . ' WHERE order_id=' . $ob->get_id() );
$wpdb->update( DB::t( 'wallet' ), array( 'updated_at' => Util::now( -2 * HOUR_IN_SECONDS ) ), array( 'order_id' => $oa->get_id() ) );
ok( 180000.0 === Wallet::user_balance( $a1 ), 'an abandoned bank page frees the money' );
$oa->update_status( 'cancelled' );
ok( 180000.0 === Wallet::user_balance( $a1 ), 'cancelling an unpaid order gives nothing extra' );
$b = $pay( array( 'target' => 'one', 'mobile' => $w1, 'amount' => 50000, 'op' => 'add' ) );
$ofull = $place( 2 );
$ofull->payment_complete();
ok( 0.0 === (float) $ofull->get_total() && 30000.0 === Wallet::user_balance( $a1 ), 'order fully paid by the wallet', Wallet::user_balance( $a1 ) );
Wallet_Batch::undo( $b );
ok( 0.0 === Wallet::user_balance( $a1 ), 'undo takes only what is left' );
$sum = Wallet::totals();
$ppl = Wallet::people( $w2 );
ok( 1 === count( $ppl ) && (int) $ppl[0]['user_id'] === $a2 && 450000.0 === (float) $ppl[0]['balance'] && 550000.0 === (float) $sum['balance'] && 2 === $sum['people'], 'search and totals', array( $sum, $ppl ) );
// SMS.
$sent = array();
$pay( array( 'target' => 'one', 'mobile' => $w2, 'amount' => 1000, 'op' => 'add', 'sms' => 1 ) );
Wallet_Batch::notify();
Wallet_Batch::notify();
ok( 1 === count( $sent ) && false !== strpos( $sent[0]['message'], 'شارژ شد' ) && false !== strpos( $sent[0]['message'], '۴۵۱٬۰۰۰' ) && $w2 === $sent[0]['receptor'], 'one SMS with the new balance', $sent );
// Another wallet on the site.
$other = array( $a1 => 0.0, $a2 => 0.0 );
$ad    = static function ( $a ) use ( &$other ) {
	return array( 'x' => array( 'name' => 'X', 'balance' => static function ( $id ) use ( &$other ) { return $other[ $id ] ?? 0.0; }, 'add' => static function ( $id, $amt ) use ( &$other ) { $other[ $id ] = ( $other[ $id ] ?? 0 ) + $amt; return true; } ) );
};
Util::save_settings( array( 'wallet_engine' => 'auto' ) );
add_filter( 'smartdeal_wallet_adapters', $ad );
ok( 'own' === Wallet::engine(), 'auto keeps the wallet that already has money' );
Util::save_settings( array( 'wallet_engine' => 'external' ) );
ok( 'external' === Wallet::engine() && ! Wallet::own() && 0.0 === Wallet::user_balance( $a2 ), 'external wallet is the only one' );
Wallet_Batch::move();
ok( 451000.0 === $other[ $a2 ] && 0.0 === Wallet::balance( 'u' . $a2 ) && 100000.0 === Wallet::balance( 'm' . $w3 ), 'balances moved; people without an account wait', $other );
$events = array();
$x = $pay( array( 'target' => 'list', 'list' => $gl, 'by' => 'same', 'amount' => 1000, 'op' => 'add' ) );
ok( 452000.0 === $other[ $a2 ] && 1000.0 === $other[ $a1 ] && 1 === (int) Wallet_Batch::get( $x )['skipped'] && 0.0 === $events[0]['amount'], 'group charge goes to the other wallet', array( $other, Wallet_Batch::get( $x ) ) );
Wallet_Batch::undo( $x );
ok( 451000.0 === $other[ $a2 ] && 0.0 === $other[ $a1 ], 'undo in the other wallet' );
wp_set_current_user( $a2 );
cart( array( $p1 => 1 ) );
ok( 0.0 === $fee(), 'no second wallet at checkout' );
remove_filter( 'smartdeal_wallet_adapters', $ad );
Util::save_settings( array( 'wallet_on' => 0, 'wallet_engine' => 'auto' ) );
cart( array( $p1 => 1 ) );
ok( 0.0 === $fee(), 'wallet switched off' );
wp_set_current_user( 0 );

/* ---- organizations ---- */
$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '%smartdeal\\_rl\\_%'" ); // Earlier runs must not use up the hourly limits.
$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE 'smartdeal\\_auto\\_%'" );
wp_cache_flush();
Util::save_settings( array( 'orgs_on' => 1, 'wallet_on' => 1, 'wallet_engine' => 'own' ) );
$evs = array();
add_action( 'smartdeal_org_event', static function ( $e ) use ( &$evs ) { $evs[] = $e; } );
$oid  = Orgs::create( 'اداره کار' );
$cfg  = static function ( array $x ) use ( &$oid ): array {
	$o = Orgs::get( $oid );
	$c = $o['config'];
	foreach ( $x as $k => $v ) {
		$c[ $k ] = is_array( $v ) ? array_merge( $c[ $k ], $v ) : $v;
	}
	Orgs::update( $oid, array( 'config' => $c ) );
	Org_Credit::forget();
	return Orgs::get( $oid );
};
$org  = $cfg( array( 'limits' => array( 'credit_line' => 5000000, 'salary_person' => 600000, 'parts' => 3 ), 'perms' => array( 'account' => 1, 'salary' => 1, 'orders' => 1 ) ) );
$boss = user( array( '_smswt_login_mobile' => mob() ) );
( new WP_User( $boss ) )->set_role( Orgs::ROLE );
Orgs::assign( $boss, $oid );
ok( $oid === Orgs::of_manager( $boss )['id'] && null === Orgs::of_manager( $a1 ) && ! user_can( $boss, 'edit_posts' ), 'role and organization' );
update_user_meta( $a1, Orgs::META, $oid );
ok( null === Orgs::of_manager( $a1 ), 'the link without the role opens nothing' );
delete_user_meta( $a1, Orgs::META );
update_user_meta( $boss, Orgs::LEVEL, 'view' );
ok( Orgs::can( $org, 'reports', $boss ) && ! Orgs::can( $org, 'give', $boss ) && ! Orgs::can( $org, 'buy', $boss ), 'view-only manager' );
update_user_meta( $boss, Orgs::LEVEL, 'full' );
ok( Orgs::can( $org, 'give', $boss ) && ! Orgs::can( $org, 'sms', $boss ), 'full manager stays inside the permissions' );
$e1 = mob();
$e2 = mob();
$e3 = mob();
$ue = user( array( '_smswt_login_mobile' => $e1 ) );
Lists::import_rows( $org['list_id'], array( array( 'موبایل', 'نام', 'نام خانوادگی', 'کد پرسنلی', 'واحد' ), array( $e1, 'آرش', 'م', 'K11', 'مالی' ), array( $e2, 'بهار', 'ن', '12', 'مالی' ), array( $e3, 'پویا', 'ک', '13', 'فنی' ) ) );
ok( 3 === Orgs::count( $org ) && array( 'فنی', 'مالی' ) === Orgs::depts( $org ) && 'K11' === Orgs::members( $org, 'K11' )[0]['code'], 'staff with code and department', Orgs::members( $org ) );
wp_set_current_user( $boss );
// Buying: money first, credit after.
$url = Org_Credit::checkout( $org, 1000000 );
$bo  = wc_get_orders( array( 'customer' => $boss, 'limit' => 1 ) )[0];
ok( is_string( $url ) && 1000000.0 === (float) $bo->get_total() && 0.0 === Org_Credit::balance( $oid ) && Orgs::is_org_order( $bo ), 'credit order waits for payment' );
$bo->set_payment_method( 'cod' );
$bo->update_status( 'processing' );
ok( 0.0 === Org_Credit::balance( $oid ), 'an unpaid order gives nothing' );
$bo->update_status( 'pending' );
$bo->set_payment_method( 'bacs' );
$bo->payment_complete();
$bo = wc_get_order( $bo->get_id() );
$bo->update_status( 'processing' );
$bo->update_status( 'completed' );
ok( 1000000.0 === Org_Credit::balance( $oid ) && null === Customers::find( $boss )['last_order'] && 1 === count( $evs ), 'paid once, credited once, not a sale', array( Org_Credit::balance( $oid ), $evs ) );
$org = $cfg( array( 'limits' => array( 'buy_min' => 50000, 'buy_max' => 2000000, 'buy_month' => 2500000 ) ) );
ok( is_wp_error( Org_Credit::checkout( $org, 10 ) ) && is_wp_error( Org_Credit::checkout( $org, 3000000 ) ) && is_wp_error( Org_Credit::checkout( $org, 1600000 ) ), 'buying limits' );
// On account.
ok( 0 === Org_Credit::request( $org, 500000, '' ) && 1000000.0 === Org_Credit::balance( $oid ), 'on-account request waits' );
$ask = (int) $wpdb->get_var( 'SELECT id FROM ' . DB::t( 'org_credit' ) . " WHERE status='pending'" );
ok( Org_Credit::answer( $ask, true ) && ! Org_Credit::answer( $ask, true ) && 1500000.0 === Org_Credit::balance( $oid ) && 500000.0 === Org_Credit::owed( $oid ), 'accepted once' );
$org = $cfg( array( 'limits' => array( 'credit_line' => 600000, 'buy_min' => 0, 'buy_max' => 0, 'buy_month' => 0 ) ) );
ok( is_wp_error( Org_Credit::request( $org, 200000, '' ) ), 'credit line holds' );
// Dividing.
$p = Org_Credit::plan( $org, array( 'to' => 'dept', 'dept' => 'مالی', 'mode' => 'split', 'amount' => '۱۰۰٬۰۰۰' ) );
ok( array( $e1 => 50000.0, $e2 => 50000.0 ) == $p, 'split between a department', $p );
ok( is_wp_error( Org_Credit::plan( $org, array( 'to' => 'some', 'mobiles' => array( $w1 ), 'mode' => 'each', 'amount' => 5 ) ) ), 'nobody from outside the organization' );
$p = Org_Credit::plan( $org, array( 'to' => 'all', 'mode' => 'custom', 'custom' => array( $e1 => '300000', $e2 => '200,000', $w1 => 999 ) ) );
$b = Org_Credit::give( $org, $p );
Org_Credit::forget();
ok( 300000.0 === Wallet::user_balance( $ue ) && 200000.0 === Wallet::balance( 'm' . $e2 ) && 1000000.0 === Org_Credit::balance( $oid ), 'amount per person', array( $p, Org_Credit::balance( $oid ) ) );
ok( is_wp_error( Org_Credit::give( $org, array( $e1 => 5000000.0 ) ) ) && 1000000.0 === Org_Credit::balance( $oid ), 'never more than the pool' );
$org = $cfg( array( 'limits' => array( 'person' => 350000 ) ) );
ok( is_wp_error( Org_Credit::give( $org, array( $e1 => 60000.0 ) ) ) && ! is_wp_error( Org_Credit::give( $org, array( $e1 => 50000.0 ) ) ), 'limit per person' );
$org = $cfg( array( 'limits' => array( 'person' => 0, 'person_month' => 360000 ) ) );
ok( is_wp_error( Org_Credit::give( $org, array( $e1 => 20000.0 ) ) ), 'monthly limit per person' );
$org = $cfg( array( 'limits' => array( 'person_month' => 0, 'give_month' => 600000 ) ) );
ok( is_wp_error( Org_Credit::give( $org, array( $e1 => 60000.0 ) ) ), 'monthly limit of the organization' );
$org = $cfg( array( 'limits' => array( 'give_month' => 0 ) ) );
// The shop's own gift to the same person is not the organization's.
$pay( array( 'target' => 'one', 'mobile' => $e1, 'amount' => 70000, 'op' => 'add' ) );
Org_Credit::forget();
ok( 350000.0 === Org_Credit::people( $org )[ $e1 ]['left'] && 420000.0 === Wallet::user_balance( $ue ), 'gift kept apart' );
wp_set_current_user( $ue );
WC()->session->set( 'smartdeal_wallet', 'yes' );
$place2 = static function ( int $qty ) use ( $p1 ): WC_Order {
	cart( array( $p1 => $qty ) );
	WC()->session->set( 'order_awaiting_payment', null );
	$id = WC()->checkout()->create_order( array( 'payment_method' => 'bacs', 'billing_first_name' => 'آ', 'billing_email' => 'e@b.co' ) );
	do_action( 'woocommerce_checkout_order_processed', $id, array(), wc_get_order( $id ) );
	return wc_get_order( $id );
};
$o = $place2( 4 );
$o->payment_complete();
Org_Credit::forget();
$pp = Org_Credit::people( $org )[ $e1 ];
ok( 0.0 === $pp['left'] && 350000.0 === $pp['used'] && 20000.0 === Wallet::user_balance( $ue ), 'organization money is spent first', $pp );
wc_get_order( $o->get_id() )->update_status( 'cancelled' );
Org_Credit::forget();
$pp = Org_Credit::people( $org )[ $e1 ];
ok( 350000.0 === $pp['left'] && 0.0 === $pp['used'], 'a cancelled order gives it back to the same share', $pp );
wp_set_current_user( $boss );
$t0 = Org_Credit::take( $org, array( $e1 => 0 ) );
Org_Credit::forget();
ok( 70000.0 === Wallet::user_balance( $ue ) && 1300000.0 === Org_Credit::balance( $oid ), 'taking back leaves the gift', array( Wallet::user_balance( $ue ), Org_Credit::balance( $oid ) ) );
ok( is_wp_error( Org_Credit::take( $org, array( $e1 => 0 ) ) ), 'nothing left to take' );
$g = Org_Credit::give( $org, array( $e1 => 100000.0 ) );
Wallet_Batch::undo( $g );
Org_Credit::forget();
ok( 1300000.0 === Org_Credit::balance( $oid ) && 70000.0 === Wallet::user_balance( $ue ), 'undo by the shop returns to the pool', Org_Credit::balance( $oid ) );
// Buying from salary.
$org = $cfg( array( 'salary_on' => 1, 'salary_ok' => 1, 'salary_day' => 31, 'sign' => 'off' ) );
wp_set_current_user( $ue );
ok( 600000.0 === Org_Salary::offer( $ue )['left'] && null === Org_Salary::offer( $a1 ), 'salary offer only for staff', Org_Salary::offer( $ue ) );
$o = $place2( 4 ); // 400,000 − 70,000 wallet.
$o->set_payment_method( Org_Salary::GATEWAY );
$o->save();
ok( true === Org_Salary::charge( $o, 9 ) && wc_get_order( $o->get_id() )->has_status( 'on-hold' ), 'waits for the organization' );
$du = Org_Salary::dues( $oid );
ok( 3 === count( $du ) && 330000.0 === array_sum( array_column( $du, 'amount' ) ) && Orgs::period() === $du[0]['period'] && Orgs::period( null, 2 ) === $du[2]['period'], 'three monthly parts', $du );
$o2 = $place2( 3 );
$o2->set_payment_method( Org_Salary::GATEWAY );
ok( is_wp_error( Org_Salary::charge( $o2, 1 ) ), 'cap counts waiting purchases too' );
wp_set_current_user( $boss );
$n = count( $evs );
ok( true === Org_Salary::decide( $org, $o->get_id(), true ) && is_wp_error( Org_Salary::decide( $org, $o->get_id(), true ) ) && wc_get_order( $o->get_id() )->is_paid() && $n + 1 === count( $evs ) && 330000.0 === $evs[ $n ]['amount'], 'approved once', $evs );
// Statement.
ok( is_wp_error( Org_Bills::issue( $org, '9999-01' ) ), 'no bill for the future' );
$bid = Org_Bills::issue( $org, Orgs::period() );
$bl  = Org_Bills::get( $bid );
ok( 500000.0 === (float) $bl['credit_amount'] && 110000.0 === (float) $bl['salary_amount'] && 'open' === $bl['status'], 'bill = credit on account + this month\'s part', $bl );
ok( is_wp_error( Org_Bills::issue( $org, Orgs::period() ) ), 'one bill a month' );
ok( Org_Bills::void( $bid ) && 330000.0 === array_sum( array_column( Org_Salary::dues( $oid, "d.status='open'" ), 'amount' ) ), 'void returns its items' );
$bid = Org_Bills::issue( $org, Orgs::period() );
ok( ! is_wp_error( $bid ) && 610000.0 === Org_Bills::get( $bid )['total'], 'issued again after void', $bid );
// The order shrinks after billing.
$rf = wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 300000, 'reason' => 't' ) );
$op = Org_Salary::dues( $oid, "d.status='open'" );
ok( ! is_wp_error( $rf ) && -80000.0 === array_sum( array_column( $op, 'amount' ) ) && 30000.0 === Org_Salary::debt( $oid, $e1 ), 'refund cancels open parts, the billed part comes back next month', $op );
Org_Credit::checkout( $org, 610000, $bid );
$bo = wc_get_orders( array( 'customer' => $boss, 'limit' => 1, 'orderby' => 'ID', 'order' => 'DESC' ) )[0];
$bo->set_payment_method( 'bacs' );
$bo->payment_complete();
ok( 'paid' === Org_Bills::get( $bid )['status'] && 0.0 === Org_Credit::owed( $oid ) && 1300000.0 === Org_Credit::balance( $oid ) && ! Org_Bills::void( $bid ), 'paying a bill clears the debt and adds no credit', Org_Bills::get( $bid ) );
// Billing by use.
$oid = Orgs::create( 'شرکت دو' );
$org = $cfg( array( 'billing' => 'use', 'limits' => array( 'credit_line' => 900000 ), 'auto_ok' => 1, 'perms' => array( 'account' => 1 ) ) );
Lists::import_rows( $org['list_id'], array( array( $e2 ) ) );
$ue2 = user( array( '_smswt_login_mobile' => $e2 ) );
Org_Credit::request( $org, 800000, '' );
Org_Credit::give( $org, array( $e2 => 300000.0 ) );
wp_set_current_user( $ue2 );
$o = $place2( 4 ); // First 200,000 of the first organization, then 200,000 of this one.
$o->payment_complete();
Org_Credit::forget();
ok( 200000.0 === Org_Credit::billable( $org, time() + 60 ) && 200000.0 === Org_Credit::people( Orgs::get( $oid - 1 ) )[ $e2 ]['used'], 'only what was spent is billed, each organization its own', Org_Credit::billable( $org, time() + 60 ) );
$bid = Org_Bills::issue( $org, Orgs::period() );
ok( 200000.0 === Org_Bills::get( $bid )['total'] && abs( Org_Credit::billable( $org, time() + 60 ) ) < 0.01, 'billed once' );
$wpdb->update( DB::t( 'org_bills' ), array( 'due_at' => Util::now( -DAY_IN_SECONDS ) ), array( 'id' => $bid ) );
ok( is_wp_error( Org_Credit::request( $org, 1000, '' ) ), 'an overdue bill stops credit on account' );
$wpdb->update( DB::t( 'list_members' ), array( 'active' => 0 ), array( 'list_id' => $org['list_id'] ) );
ok( 0 === Orgs::count( $org ) && array() === array_filter( Orgs::of_employee( $ue2 ), static fn( $x ) => $x['org']['id'] === $oid ), 'former staff have no rights' );
Lists::import_rows( $org['list_id'], array( array( $e2 ) ) );
ok( 1 === Orgs::count( $org ), 'and can come back' );
$bn = Orgs::bounds( '1405-12' );
ok( '1406-01' === Orgs::period( $bn[1] ) && '1405-12' === Orgs::period( $bn[0] ) && '1405-12' === Orgs::period( $bn[1] - 1 ), 'month borders' );
( new WP_User( $boss ) )->set_role( 'customer' );
ok( null === Orgs::of_manager( $boss ) && '' === get_user_meta( $boss, Orgs::META, true ), 'losing the role ends access' );
$cl = Orgs::clean_config( array( 'perms' => array( 'buy' => '1', 'evil' => 1 ), 'limits' => array( 'parts' => '99', 'person' => '۱۰۰' ), 'color' => 'red;x', 'logo' => 'javascript:alert(1)' ) );
ok( ! isset( $cl['perms']['evil'] ) && 24 === $cl['limits']['parts'] && 100.0 === $cl['limits']['person'] && '#14532d' === $cl['color'] && '' === $cl['logo'], 'hostile organization form', $cl );
( new WP_User( $boss ) )->set_role( Orgs::ROLE );
$got = array_unique( array_column( Orgs::events( 0, 500 ), 'key' ) );
ok( count( $got ) === count( $evs ), 'every event stored once' );
wp_set_current_user( 0 );

/* ---- gift cards ---- */
Util::save_settings( array( 'gifts_on' => 1, 'gift_sell' => 1, 'gift_min' => 50000, 'gift_max' => 900000, 'gift_days' => 30, 'gift_amounts' => "۱۰۰٬۰۰۰\n200,000" ) );
$gm  = mob();
$gu  = user( array( '_smswt_login_mobile' => $gm ) );
$gu2 = user( array( '_smswt_login_mobile' => mob() ) );
ok( array( 100000.0, 200000.0 ) === Gifts::amounts(), 'ready amounts', Gifts::amounts() );
$pack = Gifts::make( array( 'target' => 'many', 'count' => '3', 'amount' => '100000', 'occasion' => 'هدیهٔ روز پدر' ) );
$gs   = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'gifts' ) . ' WHERE pack = %s', $pack ), ARRAY_A );
ok( 3 === count( $gs ) && 3 === count( array_unique( array_column( $gs, 'code' ) ) ) && preg_match( '/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $gs[0]['code'] ) && $gs[0]['expires_at'], 'nameless cards', $gs );
ok( 100000.0 === Gifts::redeem_code( strtolower( str_replace( '-', ' ', $gs[0]['code'] ) ), $gu2 ) && 100000.0 === Wallet::user_balance( $gu2 ), 'a code typed loosely works' );
ok( is_wp_error( Gifts::redeem_code( $gs[0]['code'], $gu ) ) && is_wp_error( Gifts::redeem_code( 'AAAA-BBBB-CCCC', $gu ) ) && 0.0 === Wallet::user_balance( $gu ), 'once only, and no guessing' );
ok( true === Gifts::void( (int) $gs[1]['id'] ) && is_wp_error( Gifts::void( (int) $gs[0]['id'] ) ) && is_wp_error( Gifts::redeem_code( $gs[1]['code'], $gu ) ), 'a void card is dead' );
$wpdb->update( DB::t( 'gifts' ), array( 'expires_at' => Util::now( -5 ) ), array( 'id' => $gs[2]['id'] ) );
ok( is_wp_error( Gifts::redeem_code( $gs[2]['code'], $gu ) ), 'an expired card is refused' );
ok( is_wp_error( Gifts::make( array( 'target' => 'many', 'count' => 5000, 'amount' => 5 ) ) ) && is_wp_error( Gifts::make( array( 'target' => 'one', 'amount' => 5 ) ) ) && is_wp_error( Gifts::make( array( 'target' => 'one', 'name' => 'x' ) ) ), 'bad requests' );
$gl = Lists::create( 'هدیه' );
Lists::import_rows( $gl, array( array( 'موبایل', 'نام', 'نام خانوادگی', 'اعتبار' ), array( $gm, 'سارا', 'محمدی', '70000' ), array( mob(), 'علی', 'ک', '' ) ) );
$pack = Gifts::make( array( 'target' => 'list', 'list' => $gl, 'by' => 'column', 'occasion' => 'هدیهٔ شب یلدا' ) );
$gcards = Cards::collect( array( 'what' => 'gifts', 'pack' => $pack ) );
ok( 1 === count( $gcards ) && 'سارا محمدی' === $gcards[0]['name'] && 'هدیهٔ شب یلدا' === $gcards[0]['occasion'], 'group with amounts from the sheet', $gcards );
Gifts::claim( $gu );
Gifts::claim( $gu );
ok( 70000.0 === Wallet::user_balance( $gu ), 'a card for a number waits for its owner', Wallet::user_balance( $gu ) );
wp_set_current_user( $gu2 );
ok( is_wp_error( Gifts::buy( array( 'amount' => 10 ) ) ) && is_wp_error( Gifts::buy( array( 'amount' => 1000000 ) ) ) && is_wp_error( Gifts::buy( array( 'amount' => 100000, 'mobile' => '12' ) ) ) && is_wp_error( Gifts::buy( array( 'amount' => 100000, 'send_at' => 'فردا' ) ) ), 'purchase limits' );
$n  = count( $evs );
$bu = static function ( array $x ) use ( $gu2 ): array {
	Gifts::buy( $x + array( 'amount' => '200000', 'name' => 'مادر' ) );
	$o = wc_get_orders( array( 'customer' => $gu2, 'limit' => 1, 'orderby' => 'ID', 'order' => 'DESC' ) )[0];
	return array( $o, Gifts::get( (int) $o->get_meta( Gifts::META ) ) );
};
[ $go, $g ] = $bu( array() );
ok( 'wait' === $g['status'] && is_wp_error( Gifts::redeem_code( $g['code'], $gu ) ) && 200000.0 === (float) $go->get_total(), 'unpaid card is not money' );
$go->set_payment_method( 'bacs' );
$go->payment_complete();
$g = Gifts::get( (int) $g['id'] );
ok( 'active' === $g['status'] && 'completed' === wc_get_order( $go->get_id() )->get_status() && $n + 1 === count( $evs ) && 'card' === $evs[ $n ]['type'] && 200000.0 === $evs[ $n ]['amount'] && null === Customers::find( $gu2 )['last_order'] && 200000.0 === Gifts::outstanding(), 'paid card works and is not a sale', array( $g, $evs[ $n ] ?? null ) );
$recs = array();
add_action( 'smartdeal_wallet_batch', static function ( $r ) use ( &$recs ) { $recs[] = $r; } );
ok( 200000.0 === Gifts::redeem_code( $g['code'], $gu ) && 'card' === end( $recs )['source'] && 0.0 === Gifts::outstanding() && 0 === Wallet_Batch::undo( end( $recs )['id'] ), 'the ledger learns it was a sold card', $recs );
wc_get_order( $go->get_id() )->update_status( 'refunded' );
ok( 'used' === Gifts::get( (int) $g['id'] )['status'] && $n + 1 === count( $evs ), 'refund after use leaves the money for the shop to decide' );
[ $go, $g ] = $bu( array( 'mobile' => mob(), 'send_at' => Util::date( time() + 3 * DAY_IN_SECONDS ) ) );
$go->set_payment_method( 'bacs' );
$go->payment_complete();
ok( Util::ts( Gifts::get( (int) $g['id'] )['send_at'] ) > time() + DAY_IN_SECONDS, 'sent on the chosen day' );
wc_get_order( $go->get_id() )->update_status( 'refunded' );
ok( 'void' === Gifts::get( (int) $g['id'] )['status'] && -200000.0 === end( $evs )['amount'] && 0.0 === array_sum( array_column( array_slice( $evs, $n + 1 ), 'amount' ) ), 'refund voids an unused card' );
// Codes as cards.
$cc = Campaigns::defaults();
$cc = Campaigns::sanitize( array( 'coupon' => array( 'mode' => 'shared', 'code' => 'PEDAR' . wp_rand( 100, 999 ), 'type' => 'percent', 'amount' => 20 ), 'card' => array( 'occasion' => 'هدیهٔ روز پدر', 'message' => 'مبارک', 'from' => 'ما' ), 'rules' => array( 'lists' => array( $gl ) ) ), 'public' );
$ci = Campaigns::save( 0, 'پدر', 'public', $cc );
Campaigns::set_status( $ci, 'active' );
$gcards = Cards::collect( array( 'what' => 'codes', 'campaign' => $ci, 'list' => $gl ) );
ok( 2 === count( $gcards ) && '۲۰٪' === $gcards[0]['value'] && 'تخفیف' === $gcards[0]['label'] && 'هدیهٔ روز پدر' === $gcards[0]['occasion'] && 'ما' === $gcards[1]['from'], 'a shared code printed for a group', $gcards );
ok( false !== strpos( ( new WC_Coupon( Campaigns::get( $ci )['coupon_id'] ) )->get_description(), 'هدیهٔ روز پدر' ), 'occasion is written on the coupon' );
if ( Cards::ready() ) {
	$h = Cards::html( $gcards, array( 'occasion' => 'هدیهٔ <b>', 'design' => 'letter' ) );
	ok( 2 === substr_count( $h, '<article' ) && false === strpos( $h, '<b>هدیه' ) && false !== strpos( $h, 'سارا محمدی' ), 'card page' );
}
$cx = new WC_Coupon( Campaigns::get( $ci )['coupon_id'] );
wp_set_current_user( $gu );
cart( array( $p1 => 1 ) );
$in = ( new WC_Discounts( WC()->cart ) )->is_coupon_valid( $cx );
wp_set_current_user( $gu2 );
$no = ( new WC_Discounts( WC()->cart ) )->is_coupon_valid( $cx );
ok( true === $in && is_wp_error( $no ), 'a code for the members of a group only', array( $in, $no ) );
Campaigns::set_status( $ci, 'cancelled' );

/* ---- organization rules, monthly credit, leaving, consent ---- */
$cat = wp_insert_term( 'کالای مجاز ' . wp_rand(), 'product_cat' )['term_id'];
$sub = wp_insert_term( 'زیردسته ' . wp_rand(), 'product_cat', array( 'parent' => $cat ) )['term_id'];
$pa  = wc_get_product( wc_get_product( $p1 )->get_id() );
$dup = new WC_Product_Simple();
$dup->set_name( 'مجاز' );
$dup->set_regular_price( '100000' );
$dup->set_category_ids( array( $sub ) );
$dup->save();
$oid = Orgs::create( 'شرکت سه' );
$org = $cfg( array( 'cats' => array( $cat ), 'perms' => array( 'auto' => 1, 'give' => 1 ) ) );
$m1  = mob();
$m2  = mob();
$u1  = user( array( '_smswt_login_mobile' => $m1 ) );
Lists::import_rows( $org['list_id'], array( array( 'موبایل', 'نام', 'نام خانوادگی', 'واحد' ), array( $m1, 'نیما', 'ص', 'مالی' ), array( $m2, 'رها', 'ب', 'فنی' ) ) );
ok( Orgs::allows( $org, $dup->get_id() ) && ! Orgs::allows( $org, $p1 ), 'a subcategory counts, others do not' );
Org_Credit::by_shop( $org, 'cash', 1000000, '' );
Org_Credit::give( $org, array( $m1 => 300000.0 ) );
$pay( array( 'target' => 'one', 'mobile' => $m1, 'amount' => 50000, 'op' => 'add' ) );
wp_set_current_user( $u1 );
WC()->session->set( 'smartdeal_wallet', 'yes' );
$mixed = static function ( array $items ): WC_Order {
	cart( $items );
	WC()->session->set( 'order_awaiting_payment', null );
	$id = WC()->checkout()->create_order( array( 'payment_method' => 'bacs', 'billing_first_name' => 'آ', 'billing_email' => 'e@b.co' ) );
	do_action( 'woocommerce_checkout_order_processed', $id, array(), wc_get_order( $id ) );
	return wc_get_order( $id );
};
$o = $mixed( array( $p1 => 1 ) );
ok( 50000.0 === Wallet::on_order( $o ), 'organization money does not pay for other categories', Wallet::on_order( $o ) );
$o->update_status( 'cancelled' );
$o = $mixed( array( $p1 => 1, $dup->get_id() => 1 ) );
ok( 150000.0 === Wallet::on_order( $o ), 'it pays for its own part, the gift for the rest', Wallet::on_order( $o ) );
$o->payment_complete();
Org_Credit::forget();
$pp = Org_Credit::people( $org )[ $m1 ];
ok( 200000.0 === $pp['left'] && 100000.0 === $pp['used'] && 200000.0 === Wallet::user_balance( $u1 ), 'and only that part counts as used', $pp );
wc_get_order( $o->get_id() )->update_status( 'cancelled' );
Org_Credit::forget();
$pp = Org_Credit::people( $org )[ $m1 ];
ok( 300000.0 === $pp['left'] && 350000.0 === Wallet::user_balance( $u1 ), 'cancelling restores both', $pp );
// Staff discount.
$org = $cfg( array( 'off' => 10 ) );
Orgs::sync_discount( $org );
$org = Orgs::get( $oid );
cart( array( $dup->get_id() => 1 ) );
WC()->cart->calculate_totals();
$mine = WC()->cart->get_discount_total();
wp_set_current_user( $gu2 );
cart( array( $dup->get_id() => 1 ) );
WC()->cart->calculate_totals();
ok( 10000.0 === (float) $mine && 0.0 === (float) WC()->cart->get_discount_total(), 'staff discount is only for staff', array( $mine, WC()->cart->get_discount_total() ) );
$org = $cfg( array( 'off' => 0 ) );
Orgs::sync_discount( $org );
ok( 'paused' === Campaigns::get( (int) $org['config']['off_id'] )['status'], 'and stops with the setting' );
// Monthly credit.
wp_set_current_user( $boss );
$day = (int) Jalali::parts()[2];
$au  = Org_Auto::clean( array( 'on' => 1, 'day' => (string) $day, 'amount' => '۲۰۰٬۰۰۰', 'back' => 1, 'dept' => array( 'فنی', 'ناشناس' ), 'dept_amount' => array( '50000', '5' ) ), $org );
ok( Orgs::period() === $au['from'] && array( 'فنی' => 50000.0 ) === $au['depts'], 'today still counts', $au );
$late = $day > 1 ? Org_Auto::clean( array( 'on' => 1, 'day' => $day - 1, 'amount' => 5 ), $org ) : array( 'from' => Orgs::period( null, 1 ) );
ok( Orgs::period( null, 1 ) === $late['from'], 'a passed day starts next month' );
$org = $cfg( array( 'auto' => $au ) );
wp_set_current_user( 0 );
Org_Auto::run();
Org_Auto::run();
Org_Credit::forget();
$pp = Org_Credit::people( $org );
ok( 200000.0 === $pp[ $m1 ]['left'] && 50000.0 === $pp[ $m2 ]['left'] && 750000.0 === Org_Credit::balance( $oid ) && 'done' === Org_Auto::state( $org )['step'], 'leftovers back, new credit once', array( $pp, Org_Credit::balance( $oid ), Org_Auto::state( $org ) ) );
delete_option( 'smartdeal_auto_' . $oid . '_' . Orgs::period() );
$org = $cfg( array( 'auto' => array_merge( $au, array( 'amount' => 9000000, 'back' => 0 ) ) ) );
Org_Auto::run();
ok( 'fail' === Org_Auto::state( $org )['step'] && 750000.0 === Org_Credit::balance( $oid ), 'not enough credit: nothing is given', Org_Auto::state( $org ) );
$org = $cfg( array( 'auto' => array_merge( $au, array( 'on' => 0 ) ) ) );
// Consent.
$sent = array();
$grab = static function ( $r, $to, $p ) use ( &$sent ) { $sent[] = array( $to, $p['message'] ?? '' ); return 'x'; };
add_filter( 'smartdeal_send_sms', $grab, 10, 3 );
ok( is_wp_error( Org_Salary::charge( $mixed( array( $p1 => 1 ) ), 1 ) ), 'salary follows the categories too' );
Orgs::update( $oid, array( 'config' => array( 'cats' => array() ) + $org['config'] ) );
$org = $cfg( array( 'salary_on' => 1, 'salary_ok' => 1, 'salary_day' => 31, 'sign' => 'sms', 'limits' => array( 'salary_person' => 900000, 'parts' => 4 ) ) );
wp_set_current_user( $u1 );
WC()->session->set( 'smartdeal_wallet', 'no' );
$so = $mixed( array( $p1 => 2 ) );
$so->set_payment_method( Org_Salary::GATEWAY );
$so->save();
$set = static function ( string $code, float $amount ) use ( $u1, $oid ): void {
	set_transient( 'smartdeal_sign_' . $u1, array( 'hash' => hash_hmac( 'sha256', $u1 . '|' . $code, wp_salt( 'nonce' ) ), 'amount' => $amount, 'org' => $oid, 'tries' => 0 ), 600 );
};
ok( is_wp_error( Org_Salary::charge( $so, 3 ) ) && is_wp_error( Org_Salary::charge( $so, 3, array( 'ok' => true, 'code' => '12345' ) ) ), 'no code, no purchase' );
$set( '12345', 5.0 );
ok( is_wp_error( Org_Salary::charge( $so, 3, array( 'ok' => true, 'code' => '12345' ) ) ), 'a code for another amount is refused' );
$set( '12345', 200000.0 );
$bad = 0;
for ( $i = 0; $i < 6; $i++ ) {
	$bad += is_wp_error( Org_Salary::charge( $so, 3, array( 'ok' => true, 'code' => '00000' ) ) ) ? 1 : 0;
}
ok( 6 === $bad && false === get_transient( 'smartdeal_sign_' . $u1 ), 'wrong codes burn it' );
$set( '12345', 200000.0 );
ok( true === Org_Salary::charge( $so, 3, array( 'ok' => true, 'code' => '۱۲۳۴۵' ) ), 'right code' );
$cs = Consent::of_order( $so->get_id() );
ok( $cs && $cs['whole'] && false !== strpos( $cs['words'], 'نیما ص' ) && false !== strpos( $cs['words'], Util::price( 200000 ) ) && 3 === (int) $cs['parts'] && false === get_transient( 'smartdeal_sign_' . $u1 ), 'the words are kept and the code is used up', $cs );
$wpdb->update( DB::t( 'org_consents' ), array( 'words' => 'چیز دیگر' ), array( 'order_id' => $so->get_id() ) );
ok( ! Consent::of_order( $so->get_id() )['whole'], 'a changed text shows' );
// Leaving.
wp_set_current_user( $boss );
Org_Salary::decide( $org, $so->get_id(), true );
wp_set_current_user( $u1 );
$so2 = $mixed( array( $p1 => 1 ) );
$so2->set_payment_method( Org_Salary::GATEWAY );
$set( '12345', 100000.0 );
Org_Salary::charge( $so2, 1, array( 'ok' => true, 'code' => '12345' ) );
wp_set_current_user( $boss );
$lv = Org_Salary::leave( $org, $m1 );
$du = Org_Salary::dues( $oid, "d.status='open'" );
ok( 1 === $lv['cancelled'] && $lv['moved'] > 130000 && 200000.0 === array_sum( array_column( $du, 'amount' ) ) && array( Orgs::period() ) === array_values( array_unique( array_column( $du, 'period' ) ) ) && 'cancelled' === wc_get_order( $so2->get_id() )->get_status(), 'leaving: everything lands on the next bill', array( $lv, $du ) );
remove_filter( 'smartdeal_send_sms', $grab, 10 );
wp_set_current_user( 0 );

/* ---- first steps ---- */
\SmartDeal\Setup::save( array( 'step' => 'use', 'use' => 'deals' ) );
ok( ! Util::get( 'wallet_on' ) && ! Util::get( 'orgs_on' ) && ! Gifts::on() && Util::get( 'popups_on' ), 'only discounts' );
\SmartDeal\Setup::save( array( 'step' => 'use', 'use' => 'orgs' ) );
ok( Orgs::on() && Gifts::on() && Wallet::on(), 'everything' );
update_option( 'smartdeal_setup', 'done', false );
Util::save_settings( array( 'wallet_on' => 0, 'orgs_on' => 0, 'gifts_on' => 0 ) );

/* ---- a Persian-date plugin changes wp_date() ---- */
$right = array( Jalali::parts( 1798026382 ), Orgs::period( 1798026382 ) );
$twice = static function ( $d, $format, $ts, $tz ) {
	return 'Y-n-j' === $format ? implode( '-', Jalali::from_gregorian( ...array_map( 'intval', explode( '-', ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz )->format( 'Y-n-j' ) ) ) ) ) : $d;
};
add_filter( 'wp_date', $twice, 100, 4 );
ok( array( array( 1405, 10, 2 ), '1405-10' ) === $right && array( Jalali::parts( 1798026382 ), Orgs::period( 1798026382 ) ) === $right, 'dates are converted once', array( $right, Jalali::parts( 1798026382 ) ) );
remove_filter( 'wp_date', $twice, 100 );
$oid = Orgs::create( 'سال اشتباه' );
foreach ( array( '0784-07', '0784-08', '0784-09' ) as $i => $pd ) {
	$wpdb->insert( DB::t( 'org_dues' ), array( 'org_id' => $oid, 'mobile' => mob(), 'order_id' => 1, 'n' => $i + 1, 'parts' => 3, 'amount' => 5, 'period' => $pd, 'status' => 'open', 'created_at' => '2026-12-23 11:47:00' ) );
}
add_option( 'smartdeal_auto_' . $oid . '_0784-07', array( 'step' => 'done', 'text' => '', 'batch' => 0, 'at' => 1798026382 ), '', false );
Orgs::repair_periods();
ok( array( '1405-10', '1405-11', '1405-12' ) === array_column( Org_Salary::dues( $oid ), 'period' ) && 'done' === ( get_option( 'smartdeal_auto_' . $oid . '_1405-10' )['step'] ?? '' ) && false === get_option( 'smartdeal_auto_' . $oid . '_0784-07' ), 'months saved with the wrong year are put back', Org_Salary::dues( $oid ) );

/* ---- import wizard ---- */
[ $sr, $sg ] = Admin_Import::sample();
$sf = Export::xlsx( $sr, array( 'text' => array( 0, 1, 7, 9 ), 'guide' => $sg ) );
$rd = Sheet::read( $sf );
ok( ! is_wp_error( $rd ) && 'شماره موبایل' === $rd[0][0] && '09120000001' === $rd[1][0], 'sample workbook reads back', $rd );
$g1 = Lists::guess( $rd );
ok( array( 'mobile', 'nid', 'name', 'last_name', 'state', 'city', 'address', 'postcode', 'email', 'birth', 'amount' ) === array_values( $g1 ), 'Persian titles guessed', $g1 );
$sl = Lists::create( 'S' );
$rs = Lists::import_rows( $sl, array_slice( $rd, 1 ), 'auto', false, $g1 );
ok( 0 === $rs['added'] && ! $rs['invalid'], 'sample rows are not imported', $rs );
$odd = array( array( 'ستون۱', 'ستون۲', 'ستون۳', 'ستون۴' ), array( 'کریمی', 'رضا', '9351234567', '20000' ), array( 'احمدی', 'زهرا', '09361234567', '' ) );
ok( array( 0 => 'name', 1 => 'last_name', 2 => 'mobile' ) == array_intersect_key( Lists::guess( $odd ), array( 0, 1, 2 ) ), 'guess without useful titles', Lists::guess( $odd ) );
$map = Admin_Import::map( array( 'last_name', 'name', 'mobile', 'amount' ), 4 );
$rs  = Lists::import_rows( $sl, array_slice( $odd, 1 ), 'auto', false, $map );
$row = $wpdb->get_row( 'SELECT * FROM ' . DB::t( 'list_members' ) . " WHERE list_id=$sl AND mobile='09351234567'", ARRAY_A );
ok( 2 === $rs['added'] && 'رضا' === $row['name'] && 'کریمی' === $row['last_name'] && 20000.0 === (float) $row['amount'], 'chosen columns win over the order of columns', $row );
ok( is_wp_error( Admin_Import::map( array( 'name', 'name', 'mobile' ), 3 ) ) && is_wp_error( Admin_Import::map( array( 'name', 'skip' ), 2 ) ) && array( 'skip', 'mobile' ) === Admin_Import::map( array( 'evil', 'mobile' ), 2 ), 'column choices checked' );
$cv = Sheet::csv( "\xEF\xBB\xBFنام;موبایل\n\"کریمی; رضا\";09351234567\n" );
ok( 'کریمی; رضا' === $cv[1][0] && '09351234567' === $cv[1][1] && is_wp_error( Sheet::csv( "\xC7\xE1\x81;1" ) ), 'CSV with quotes', $cv );
Admin_Import::hold( $odd, array( 'list' => 3 ) );
ok( $odd === Admin_Import::held()['rows'] && false === strpos( (string) get_transient( 'smartdeal_import_0' ), '9351234567' ), 'waiting file is encrypted' );
Admin_Import::drop();

/* ---- schedule ---- */
$at = Util::parse_date( '1404/10/30', '18:30' );
$c  = camp( 'once', array( 'schedule' => array( 'send_at' => $at, 'repeat' => 'yearly' ), 'sms' => $sms ), '' );
ok( '1405/10/30 18:30' === Util::date( Campaigns::next_run( $c, $at ), true, true ), 'yearly on the Jalali date', Util::date( Campaigns::next_run( $c, $at ), true, true ) );
$c['config']['schedule']['repeat'] = 'monthly';
ok( Campaigns::next_run( $c, $at ) > time() && '18:30' === Util::raw_date( 'H:i', Campaigns::next_run( $c, $at ) ), 'monthly' );

/* ---- an organization registers itself ---- */
Util::save_settings( array( 'orgs_on' => 1, 'wallet_on' => 1, 'wallet_engine' => 'own', 'org_join' => 'approve' ) );
$wpdb->query( "DELETE FROM $wpdb->usermeta WHERE meta_key LIKE '_smartdeal_org_ask%'" );
$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '_transient%smartdeal_rl_%'" );
wp_cache_flush();
$mk = static fn( string $r ) => (int) wp_insert_user( array( 'user_login' => 'j' . wp_generate_password( 8, false ), 'user_pass' => 'x', 'user_email' => strtolower( wp_generate_password( 10, false ) ) . '@t.test', 'role' => $r ) );
$ja = $mk( 'customer' );
$in = array( 'name' => 'شرکت آزمون ' . wp_generate_password( 5, false ), 'person' => 'سارا نوری', 'mobile' => '۰۹۱۲۰۰۰۷۷۰۱', 'people' => '۱۲۰', 'info' => array( 'national_id' => '۱۰۱۰۰' ) );
$n0 = count( Orgs::all() );
$l0 = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DB::t( 'lists' ) );
wp_set_current_user( $ja );
ok( 0 === Org_Signup::submit( $in ) && 'pending' === Org_Signup::of( $ja )['state'] && 1 === Org_Signup::count(), 'request waits' );
ok( $n0 === count( Orgs::all() ) && $l0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DB::t( 'lists' ) ) && null === Orgs::of_manager( $ja ), 'nothing exists before the answer' );
ok( is_wp_error( Org_Signup::submit( $in ) ), 'one request at a time' );
ok( Org_Signup::reject( $ja, 'x' ) && ! Org_Signup::reject( $ja, 'x' ), 'rejected once' );
Org_Signup::submit( $in );
Org_Signup::reject( $ja, 'ناقص' );
ok( 'rejected' === Org_Signup::of( $ja )['state'] && 'ناقص' === Org_Signup::of( $ja )['reason'] && 0 === Org_Signup::submit( $in ), 'reason is kept and a new try is possible' );
$jo = Org_Signup::approve( $ja );
$o  = is_int( $jo ) ? Orgs::get( $jo ) : array();
ok( is_int( $jo ) && $jo === ( Orgs::of_manager( $ja )['id'] ?? 0 ) && '10100' === $o['info']['national_id'] && '09120007701' === $o['info']['phone'] && null === Org_Signup::of( $ja ), 'approved: role, organization, details', $jo );
ok( Orgs::can( $o, 'buy', $ja ) && Orgs::can( $o, 'import', $ja ) && Orgs::can( $o, 'give', $ja ) && ! Orgs::can( $o, 'account', $ja ) && ! Orgs::can( $o, 'salary', $ja ), 'may buy, import and share, but not owe' );
ok( is_wp_error( Org_Signup::approve( $ja ) ) && is_wp_error( Org_Signup::submit( $in ) ), 'no second answer, no second organization' );
$jb = $mk( 'customer' );
wp_set_current_user( $jb );
Org_Signup::submit( $in );
ok( $jo === Org_Signup::approve( $jb, $jo ) && 2 === count( Orgs::managers( $jo ) ), 'joins an existing organization' );
foreach ( array( 'administrator', 'shop_manager', 'editor', 'smartdeal_manager' ) as $r ) {
	$js = $mk( $r );
	wp_set_current_user( $js );
	ok( is_wp_error( Org_Signup::submit( $in ) ) && in_array( $r, get_userdata( $js )->roles, true ), "staff keeps its role: $r" );
}
Util::save_settings( array( 'org_join' => 'auto' ) );
$jc = $mk( 'customer' );
wp_set_current_user( $jc );
$jo2 = Org_Signup::submit( $in );
ok( is_int( $jo2 ) && $jo2 > $jo && 200.0 === Orgs::limit( Orgs::get( $jo2 ), 'members' ), 'automatic: always its own organization, with a staff limit', $jo2 );
Util::save_settings( array( 'org_join' => 'off' ) );
$jd = $mk( 'customer' );
wp_set_current_user( $jd );
ok( is_wp_error( Org_Signup::submit( $in ) ) && null === Org_Signup::of( $jd ), 'closed' );
Util::save_settings( array( 'org_join' => 'approve' ) );
Org_Signup::submit( $in );
Orgs::assign( $jd, $jo );
ok( null === Org_Signup::of( $jd ), 'made a manager by hand: the request is gone' );
wp_set_current_user( 0 );
Util::save_settings( array( 'orgs_on' => 0, 'wallet_on' => 0 ) );

/* ---- 1.6: profit shield ---- */
Util::save_settings( array( 'orgs_on' => 1, 'wallet_on' => 1, 'wallet_engine' => 'own', 'shield' => 'block', 'shield_margin' => 0, 'shield_basis' => 'max' ) );
Shield::init();
$u16  = static fn( string $m ): int => user( array( '_smswt_login_mobile' => $m, 'billing_phone' => $m ) );
$cost = static function ( int $p, $v ) { update_post_meta( $p, '_mda_purchase_price', (string) $v ); Shield::forget(); };
$pa   = product( 100000 );
$pb   = product( 200000 );
$pc   = product( 50000 );
$cost( $pa, 90000 );
$cost( $pb, 100000 );
$c1 = shared( array( 'type' => 'percent', 'amount' => 20, 'stackable' => 1 ) );
$c2 = shared( array( 'type' => 'percent', 'amount' => 30, 'stackable' => 1 ) );
$cd = static fn( array $c ) => get_the_title( $c['coupon_id'] );
$near = static fn( float $a, float $b, float $e = 2 ) => abs( $a - $b ) <= $e;
wp_set_current_user( 0 );
ok( $near( 10000, $d = cart( array( $pa => 1 ), array( $cd( $c1 ) ) ) ), 'percent stops at the cost', $d );
ok( $near( 50000, $d = cart( array( $pa => 1, $pb => 1 ), array( $cd( $c1 ) ) ) ), 'other goods keep their full discount', $d );
ok( $near( 110000, $d = cart( array( $pa => 1, $pb => 1 ), array( $cd( $c1 ), $cd( $c2 ) ) ) ), 'two codes together never pass the cost', $d );
ok( $near( 25000, $d = cart( array( $pc => 1 ), array( $cd( $c1 ), $cd( $c2 ) ) ) ), 'unknown cost is left alone', $d );
ok( $near( 30000, $d = cart( array( $pa => 3 ), array( $cd( $c2 ) ) ) ), 'per piece', $d );
$c3 = shared( array( 'type' => 'fixed', 'amount' => 60000 ) );
ok( $near( 60000, $d = cart( array( $pa => 1, $pb => 1 ), array( $cd( $c3 ) ) ) ), 'fixed amount moves to goods that can carry it', $d );
ok( $near( 10000, $d = cart( array( $pa => 1 ), array( $cd( $c3 ) ) ) ), 'fixed amount capped when nothing else can', $d );
$c4 = shared( array( 'type' => 'fixed', 'amount' => 60000 ), array( 'products' => array( $pa, $pb ) ) );
ok( $near( 60000, $d = cart( array( $pa => 1, $pb => 1, $pc => 1 ), array( $cd( $c4 ) ) ) ), 'scoped fixed amount too', $d );
ok( $near( 10000, $d = cart( array( $pa => 1, $pc => 1 ), array( $cd( $c4 ) ) ) ), 'scoped and capped', $d );
$c5 = shared( array( 'type' => 'fixed_product', 'amount' => 30000 ) );
ok( $near( 40000, $d = cart( array( $pa => 1, $pb => 1 ), array( $cd( $c5 ) ) ) ), 'amount per product', $d );
$c6 = shared( array( 'type' => 'percent', 'amount' => 50, 'below_cost' => 1 ) );
ok( $near( 50000, $d = cart( array( $pa => 1 ), array( $cd( $c6 ) ) ) ), 'a sale at a loss on purpose', $d );
$wc = new WC_Coupon();
$wc->set_props( array( 'code' => 'plain' . wp_rand(), 'discount_type' => 'percent', 'amount' => 40 ) );
$wc->save();
ok( $near( 10000, $d = cart( array( $pa => 1 ), array( $wc->get_code() ) ) ), 'plain WooCommerce codes too', $d );
Util::save_settings( array( 'shield_margin' => 5 ) );
ok( $near( 5500, $d = cart( array( $pa => 1 ), array( $cd( $c1 ) ) ) ), 'with a margin', $d );
$cost( $pa, 120000 );
ok( $near( 0, $d = cart( array( $pa => 1 ), array( $cd( $c1 ) ) ) ), 'already below cost: no discount', $d );
$cost( $pa, 90000 );
$cu  = $u16( '09127770001' );
$cc  = camp( 'once', array( 'coupon' => array( 'type' => 'credit', 'amount' => 80000, 'keep' => 0 ), 'sms' => $sms ) );
$cr  = Runner::issue( $cc, Customers::person( $cu ), 'x', array( 'contactless' => true ) )['issue'];
wp_set_current_user( $cu );
ok( $near( 80000, $d = cart( array( $pa => 1 ), array( $cr['code'] ) ) ), 'bought credit is money, not a discount', $d );
wp_set_current_user( 0 );
Util::save_settings( array( 'shield_margin' => 0 ) );
$sc = Shield::scan( Campaigns::get( $c5['id'] ), 500 );
$sn = array_column( $sc['rows'], 'id' );
ok( in_array( $pa, $sn, true ) && ! in_array( $pb, $sn, true ) && false !== strpos( Shield::words( Campaigns::get( $c5['id'] ) ), 'زیر قیمت خرید' ), 'the campaign form warns', $sc );
$cx = Campaigns::get( $c5['id'] );
$cx['config']['rules']['products'] = array( $pb );
ok( 0 === Shield::scan( $cx )['n'], 'only goods the campaign covers' );
$cy = Campaigns::get( $c1['id'] );
$cy['config']['coupon']['amount'] = 8;
$cy['config']['coupon']['stackable'] = 0;
ok( 0 === count( array_intersect( array( $pa ), array_column( Shield::scan( $cy, 500 )['rows'], 'id' ) ) ), '8 percent alone is fine' );
$cy['config']['coupon']['stackable'] = 1;
Campaigns::save( $c2['id'], 'auto', 'public', Campaigns::merge( Campaigns::get( $c2['id'] )['config'], array( 'coupon' => array( 'amount' => 5, 'auto' => 1 ) ) ) );
Campaigns::set_status( $c2['id'], 'active' );
ok( in_array( $pa, array_column( Shield::scan( $cy, 500 )['rows'], 'id' ), true ), 'but not together with another one' );
$po = order( $cu, '09127770001', array( $pa => 2, $pb => 1 ) );
ok( 120000.0 === (float) $wpdb->get_var( 'SELECT profit FROM ' . DB::t( 'orders' ) . ' WHERE order_id=' . $po->get_id() ), 'profit of an order' );
$cost( $pa, 10 );
Customers::sync_order( wc_get_order( $po->get_id() ) );
ok( 120000.0 === (float) $wpdb->get_var( 'SELECT profit FROM ' . DB::t( 'orders' ) . ' WHERE order_id=' . $po->get_id() ), 'cost of that day stays' );
$cost( $pa, 90000 );
$po = order( $cu, '09127770001', array( $pc => 1 ) );
ok( null === $wpdb->get_var( 'SELECT profit FROM ' . DB::t( 'orders' ) . ' WHERE order_id=' . $po->get_id() ), 'unknown cost, unknown profit' );
array_map( 'stop', array( $c1, $c2, $c3, $c4, $c5, $c6, $cc ) );
Util::save_settings( array( 'shield' => 'warn' ) );
foreach ( array( array( 'woocommerce_coupon_is_valid', 'watch', 999 ), array( 'woocommerce_coupon_get_discount_amount', 'cap', 90 ) ) as $h ) {
	remove_filter( $h[0], array( Shield::class, $h[1] ), $h[2] );
}

/* ---- control group ---- */
$lc = camp( 'once', array( 'coupon' => array( 'holdout' => 30, 'valid_days' => 7 ), 'sms' => $sms ) );
$st = array( 'new' => 0, 'control' => 0 );
for ( $i = 0; $i < 200; $i++ ) {
	$r = Runner::issue( $lc, array( 'mobile' => sprintf( '0935%07d', $i ) ), 'r1' );
	++$st[ $r['state'] ];
}
ok( $st['control'] > 35 && $st['control'] < 85 && 200 === array_sum( $st ), 'about 30 percent held back', $st );
ok( 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DB::t( 'issues' ) . " WHERE campaign_id={$lc['id']} AND status='control' AND (code<>'' OR coupon_id>0)" ) && $st['new'] === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DB::t( 'messages' ) . " WHERE campaign_id={$lc['id']}" ), 'no code and no message for them' );
ok( $st['new'] === (int) Reports::people_sum( $lc['id'] )['people'] && $st['new'] === (int) Reports::campaigns()[ $lc['id'] ]['codes'], 'reports count only real codes' );
ok( 'exists' === Runner::issue( $lc, array( 'mobile' => '09350000001' ), 'r1' )['state'] && Lift::control( $lc, 'm09350000001' ) === Lift::control( $lc, 'm09350000001' ), 'the draw never changes' );
$wpdb->query( 'UPDATE ' . DB::t( 'issues' ) . " SET created_at='" . Util::now( -5 * DAY_IN_SECONDS ) . "' WHERE campaign_id=" . $lc['id'] );
$n1 = 0;
$n0 = 0;
foreach ( issues( $lc['id'] ) as $r ) { // Half of the treated buy, one in ten of the others.
	$ctl = 'control' === $r['status'];
	$buy = $ctl ? 0 === ++$n0 % 10 : 0 === ++$n1 % 2;
	if ( $buy ) {
		$wpdb->insert( DB::t( 'customers' ), array( 'mobile' => $r['mobile'] ) );
		$wpdb->insert( DB::t( 'orders' ), array( 'order_id' => 900000 + (int) $r['id'], 'customer_id' => $wpdb->insert_id, 'total' => $ctl ? 100000 : 80000, 'profit' => $ctl ? 40000 : 20000, 'paid_at' => Util::now( -2 * DAY_IN_SECONDS ) ) );
	}
}
$l  = Lift::compare( $lc );
$ex = ( floor( $n1 / 2 ) * 80000 / $n1 - floor( $n0 / 10 ) * 100000 / $n0 ) * $n1;
$pr = ( floor( $n1 / 2 ) * 20000 / $n1 - floor( $n0 / 10 ) * 40000 / $n0 ) * $n1;
ok( $l && $near( $ex, $l['extra'] ) && $near( $pr, $l['profit'] ) && $l['sure'] && ! $l['small'], 'extra sales and extra profit', $l );
ok( false !== strpos( Lift::words( $l ), 'واقعاً فروش اضافه' ), 'in words' );
$ls = camp( 'once', array( 'coupon' => array( 'holdout' => 50 ), 'sms' => $sms ) );
for ( $i = 0; $i < 12; $i++ ) {
	Runner::issue( $ls, array( 'mobile' => sprintf( '0936%07d', $i ) ), 'r1' );
}
$l = Lift::compare( $ls );
ok( $l && $l['small'] && ! $l['sure'], 'too few people: no verdict', $l );
stop( $lc );
stop( $ls );

/* ---- cashback and club ---- */
Util::save_settings( array( 'cb_on' => 1, 'cb_rows' => '[[100000,"percent",5,0],[500000,"percent",10,60000]]', 'cb_delay' => 0, 'cb_wallet' => 0, 'cb_coupon' => 1, 'club_on' => 0 ) );
[ $j1, $j2 ] = Rewards::clean( array( 'cb_from' => array( '۵۰۰,۰۰۰', '100000', '' ), 'cb_kind' => array( 'percent', 'evil', 'fixed' ), 'cb_value' => array( '۱۰', '5', '' ), 'cb_max' => array( '60000', '', '' ), 'club_name' => array( 'طلایی', '', 'برنزی' ), 'club_from' => array( '3000000', '1', '0' ), 'club_percent' => array( '900', '1', '1' ) ) );
ok( array( array( 100000, 'percent', 5, 0 ), array( 500000, 'percent', 10, 60000 ) ) == json_decode( $j1, true ) && array( array( 'برنزی', 0, 1 ), array( 'طلایی', 3000000, 100 ) ) == json_decode( $j2, true ), 'form rows are cleaned and sorted', array( $j1, $j2 ) );
$bal = static fn( int $u ): float => Wallet::balance( Wallet::holder( $u ) );
$ra  = $u16( '09127770002' );
$ev  = array();
add_action( 'smartdeal_wallet_batch', static function ( $b ) use ( &$ev ) { $ev[] = $b; } );
$o1 = order( $ra, '09127770002', array( $pc => 1 ) );
ok( 0.0 === $bal( $ra ) && null === Rewards::row_of( $o1->get_id() ), 'below the first step: nothing' );
$o1 = order( $ra, '09127770002', array( $pa => 2 ), '', 'processing' );
$r1 = Rewards::row_of( $o1->get_id() );
ok( 10000.0 === (float) $r1['amount'] && 'wait' === $r1['status'] && null === $r1['due_at'] && 0.0 === $bal( $ra ), 'promised, not paid before completion', $r1 );
$o1->update_status( 'completed' );
ok( 10000.0 === $bal( $ra ) && 'paid' === Rewards::row_of( $o1->get_id() )['status'] && 'reward' === end( $ev )['source'] && 10000.0 === end( $ev )['amount'], 'paid on completion, and accounting hears it', array( $bal( $ra ), Rewards::row_of( $o1->get_id() ) ) );
Rewards::on_order( $o1->get_id() );
Rewards::pay_due();
ok( 10000.0 === $bal( $ra ), 'only once' );
$o2 = order( $ra, '09127770002', array( $pb => 5 ) );
ok( 70000.0 === $bal( $ra ), 'higher step with its cap', $bal( $ra ) );
$it = array_values( $o1->get_items() )[0];
wc_create_refund( array( 'order_id' => $o1->get_id(), 'amount' => 100000, 'line_items' => array( $it->get_id() => array( 'qty' => 1, 'refund_total' => 100000 ) ) ) );
ok( 65000.0 === $bal( $ra ), 'half refunded, half of its reward returns', $bal( $ra ) );
wc_get_order( $o2->get_id() )->update_status( 'cancelled' );
ok( 5000.0 === $bal( $ra ) && 'void' === Rewards::row_of( $o2->get_id() )['status'], 'cancelled order takes its reward back', $bal( $ra ) );
wc_get_order( $o2->get_id() )->update_status( 'completed' );
ok( 65000.0 === $bal( $ra ), 'completed again: paid again, once', $bal( $ra ) );
Wallet_Batch::single( $ra, '', -60000, 'spent-test', 'x', false );
wc_get_order( $o2->get_id() )->update_status( 'refunded' );
ok( 0.0 === $bal( $ra ), 'never below zero when already spent', $bal( $ra ) );
Util::save_settings( array( 'cb_delay' => 3 ) );
$o3 = order( $ra, '09127770002', array( $pa => 2 ) );
ok( 0.0 === $bal( $ra ) && Util::ts( Rewards::row_of( $o3->get_id() )['due_at'] ) > time() + 2 * DAY_IN_SECONDS, 'waits for the return period' );
$wpdb->query( 'UPDATE ' . DB::t( 'rewards' ) . " SET due_at='2020-01-01' WHERE order_id=" . $o3->get_id() );
Rewards::pay_due();
ok( 10000.0 === $bal( $ra ), 'then arrives' );
Util::save_settings( array( 'cb_delay' => 0 ) );
// Wallet money earns nothing: 200000 of goods, 10000 from the wallet.
$o4 = wc_create_order( array( 'customer_id' => $ra ) );
$o4->add_product( wc_get_product( $pb ), 1 );
$fe = new WC_Order_Item_Fee();
$fe->set_props( array( 'name' => 'w', 'amount' => -10000, 'total' => -10000, 'tax_status' => 'none' ) );
$fe->update_meta_data( Wallet::META, 1 );
$o4->add_item( $fe );
$o4->calculate_totals( false );
$o4->save();
$x4 = Rewards::of_order( wc_get_order( $o4->get_id() ) );
ok( 9500.0 === $x4['amount'], 'the wallet part does not earn again', $x4 );
$gm = '09127770003';
$o5 = order( 0, $gm, array( $pa => 2 ) );
ok( 10000.0 === Wallet::balance( 'm' . $gm ), 'a guest finds it after proving the number' );
$cat = wp_insert_term( 'x' . wp_rand(), 'product_cat' )['term_id'];
$pd  = product( 300000, array( 'cats' => array( $cat ) ) );
Util::save_settings( array( 'club_on' => 1, 'cb_on' => 0, 'club_months' => 12, 'club_rows' => '[["برنزی",0,1],["نقره‌ای",500000,3],["طلایی",1300000,6]]' ) );
Rewards::forget();
$rb = $u16( '09127770004' );
Customers::sync_user( $rb );
order( $rb, '09127770004', array( $pb => 2 ) );
Rewards::forget();
$lv = Rewards::level( $rb );
ok( 'برنزی' === $lv['name'] && 100000.0 === $lv['next']['left'] && 'نقره‌ای' === $lv['next']['name'] && 4000.0 === $bal( $rb ), 'level, and what is left to the next', $lv );
order( $rb, '09127770004', array( $pb => 5 ) );
Rewards::forget();
ok( 14000.0 === $bal( $rb ) && 'طلایی' === Rewards::level( $rb )['name'] && null === Rewards::level( $rb )['next'], 'this order still earns by the old level', array( $bal( $rb ), Rewards::level( $rb ) ) );
order( $rb, '09127770004', array( $pa => 1 ) );
ok( 20000.0 === $bal( $rb ), 'the next one by the new level', $bal( $rb ) );
$wpdb->query( 'UPDATE ' . DB::t( 'orders' ) . " SET paid_at='2020-01-01' WHERE customer_id=" . Customers::find( $rb )['id'] );
Rewards::forget();
ok( 'برنزی' === Rewards::level( $rb )['name'], 'old purchases drop out' );
Util::save_settings( array( 'cb_on' => 1, 'club_mode' => 'max' ) );
$mx = Rewards::worth( 200000, 200000, array( 'percent' => 3, 'name' => 'n' ) );
Util::save_settings( array( 'club_mode' => 'sum' ) );
$sm = Rewards::worth( 200000, 200000, array( 'percent' => 3, 'name' => 'n' ) );
ok( 10000.0 === $mx['amount'] && 16000.0 === $sm['amount'] && 'کش‌بک و سطح n' === $sm['why'], 'larger one, or both', array( $mx, $sm ) );
wp_set_current_user( $rb );
Util::save_settings( array( 'club_mode' => 'max', 'cb_wallet' => 1 ) );
cart( array( $pa => 1 ) );
$tx = Rewards::sentence();
ok( false !== strpos( $tx, Util::price( 5000 ) ) && false !== strpos( $tx, Util::price( 400000 ) . ' دیگر' ), 'the cart says it', $tx );
Util::save_settings( array( 'cb_on' => 0, 'club_on' => 0, 'cb_wallet' => 0 ) );
wp_set_current_user( 0 );

/* ---- buying again ---- */
$rf = camp( 'refill', array( 'trig' => array( 'days_before' => 3, 'cooldown' => 7 ), 'coupon' => array( 'mode' => 'none' ), 'sms' => array( 'on' => 1, 'text' => '{product_name} {product_link}' ) ) );
Util::save_settings( array( 'refill_cats' => wp_json_encode( array( array( $cat, 30 ) ) ) ) );
update_post_meta( $pa, Refill::META, 20 );
ok( 20 === Refill::days( $pa ) && 30 === Refill::days( $pd ) && 0 === Refill::days( $pb ), 'days by product, then category' );
$ago = static fn( int $d ): string => gmdate( 'Y-m-d H:i:s', time() - $d * DAY_IN_SECONDS );
$f1  = $u16( '09127770011' );
$f2  = $u16( '09127770012' );
$f3  = $u16( '09127770013' );
order( $f1, '09127770011', array( $pa => 1 ), $ago( 18 ) );  // Runs out in 2 days.
order( $f2, '09127770012', array( $pa => 2 ), $ago( 18 ) );  // Two pieces: 40 days.
order( $f3, '09127770013', array( $pa => 1, $pd => 1 ), $ago( 18 ) );
order( $f3, '09127770013', array( $pa => 1 ), $ago( 5 ) );   // Bought again already.
Refill::run( $rf );
$is = issues( $rf['id'] );
ok( array( '09127770011' ) === array_column( $is, 'mobile' ) && 'refill:' . $pa === $is[0]['context'], 'only who really needs it', array_column( $is, 'mobile' ) );
Refill::run( $rf );
ok( 1 === count( issues( $rf['id'] ) ), 'not twice' );
$vv = Messages::values( $rf, $is[0], '09127770011' );
ok( '' !== $vv['product_name'] && false !== strpos( $vv['product_link'], 'http' ) && Campaigns::next_run( $rf, time() ) > time(), 'names the product, runs daily', $vv );
stop( $rf );

/* ---- several accounts, one person ---- */
Util::save_settings( array( 'abuse_on' => 1, 'abuse_min' => 3, 'abuse_hold' => 1 ) );
$wl = camp( 'welcome', array( 'coupon' => array( 'type' => 'percent', 'amount' => 10 ), 'rules' => array( 'first_order' => 1 ), 'sms' => $sms ) );
$ab = static function ( string $m, string $post, string $addr, string $dev = '' ) use ( $wl, $pb, $u16 ) {
	$u = $u16( $m );
	$i = Runner::issue( $wl, Customers::person( $u ), 'once' )['issue'];
	$o = wc_create_order( array( 'customer_id' => $u ) );
	$o->add_product( wc_get_product( $pb ), 1 );
	$o->set_billing_phone( $m );
	$o->set_billing_postcode( $post );
	$o->set_billing_address_1( $addr );
	$o->set_billing_city( 'اصفهان' );
	if ( $dev ) {
		$o->update_meta_data( '_smartdeal_dev', $dev );
	}
	$o->calculate_totals();
	$o->apply_coupon( $i['code'] );
	$o->save();
	$o->update_status( 'completed' );
	return $o;
};
$ab( '09127770021', '8174673441', 'خیابان هزار جریب، پلاک ۱۲' );
$ab( '09127770022', '۸۱۷۴۶-۷۳۴۴۱', 'هزارجریب کوچه ۴ پلاک ۱۲ واحد ۲' );
ok( 0 === Abuse::count(), 'two accounts are not suspicious yet' );
$ab( '09127770023', '8174673441', 'جای دیگر' );
$fl = Abuse::all( true );
ok( 1 === count( $fl ) && 'post' === $fl[0]['kind'] && 3 === count( $fl[0]['data']['people'] ), 'one postcode, three first purchases', $fl );
$ab( '09127770024', '1111111111', 'خ هزار جریب، کوچه 4، پلاک 12، واحد 2' );
ok( 1 === Abuse::count(), 'a filler postcode counts for nothing' );
Abuse::decide( (int) $fl[0]['id'], 'blocked' );
$bu = Wallet::owner( '09127770021' );
wp_set_current_user( $bu );
$bc = shared( array( 'type' => 'percent', 'amount' => 10 ) );
ok( Abuse::blocked( Customers::person( $bu ) ) && 0.0 === cart( array( $pb => 1 ), array( $cd( $bc ) ) ) && 'blocked' === Runner::issue( $wl, Customers::person( $bu ), 'again' )['state'], 'blocked: no codes' );
Abuse::decide( (int) $fl[0]['id'], 'ok' );
ok( ! Abuse::blocked( Customers::person( $bu ) ) && 20000.0 === cart( array( $pb => 1 ), array( $cd( $bc ) ) ), 'and open again' );
wp_set_current_user( 0 );
$ab( '09127770025', '8174673441', 'باز هم' );
ok( 1 === Abuse::count(), 'a new account opens the closed case again' );
$rw  = camp( 'referral_reward', array( 'coupon' => array( 'type' => 'fixed', 'amount' => 50000 ), 'sms' => $sms ) );
$ref = $u16( '09127770031' );
$dv  = strtolower( wp_generate_password( 24, false ) );
$oo  = order( $ref, '09127770031', array( $pc => 1 ), '', 'pending' );
$oo->update_meta_data( '_smartdeal_dev', $dv );
$oo->save();
$oo->update_status( 'completed' );
$fo = order( $u16( '09127770032' ), '09127770032', array( $pb => 1 ), '', 'pending' );
$fo->update_meta_data( '_smartdeal_dev', $dv );
$fo->update_meta_data( Referrals::ORDER, $ref );
$fo->save();
$fo->update_status( 'completed' );
$rl = array_values( array_filter( Abuse::all( true ), static fn( $f ) => 'refer' === $f['kind'] ) );
ok( 1 === count( $rl ) && 'dev' === $rl[0]['data']['sign'] && ! issues( $rw['id'] ), 'own second account: the reward waits', $rl );
Abuse::decide( (int) $rl[0]['id'], 'ok' );
ok( 1 === count( issues( $rw['id'] ) ), 'and is given when the shop says fine' );
$ho = order( $u16( '09127770033' ), '09127770033', array( $pb => 1 ), '', 'pending' );
$ho->update_meta_data( Referrals::ORDER, $ref );
$ho->save();
$ho->update_status( 'completed' );
ok( 2 === count( issues( $rw['id'] ) ), 'an honest friend is rewarded at once' );
array_map( 'stop', array( $wl, $bc, $rw ) );

/* ---- organization quotes ---- */
$qo  = Orgs::create( 'سازمان پیش‌فاکتور' );
$org = Orgs::get( $qo );
ok( ! empty( $org['config']['perms']['quote'] ), 'new organizations may ask for quotes' );
$qm = $u16( '09127770041' );
( new WP_User( $qm ) )->set_role( Orgs::ROLE );
Orgs::assign( $qm, $qo );
$qe = $u16( '09127770042' );
Lists::import_rows( $org['list_id'], array( array( '09127770042', 'کارمند', 'یک', '', '' ) ), 'auto', false, array( 'mobile', 'name', 'last_name', 'dept', 'code' ) );
$auto = shared( array( 'type' => 'percent', 'amount' => 10, 'auto' => 1, 'stackable' => 1 ) );
$pers = shared( array( 'type' => 'percent', 'amount' => 20, 'stackable' => 1 ) );
wp_set_current_user( $qm );
cart( array( $pb => 2 ), array( $cd( $pers ) ) );
$q1 = Org_Quotes::get( Org_Quotes::create( $org, $qm ) );
ok( 'open' === $q1['status'] && 360000.0 === $q1['total'] && in_array( wc_format_coupon_code( $cd( $pers ) ), WC()->cart->get_applied_coupons(), true ), 'automatic discount counts, a personal code does not, the cart is untouched', array( $q1['total'], $q1['status'], WC()->cart->get_applied_coupons() ) );
ok( '' !== $q1['doc_id'] && 'PQ-' . $q1['id'] !== $q1['number'] && false !== strpos( Org_Quotes::studio_html( $q1 ), '<' ), 'numbered proforma of the invoice plugin', $q1['number'] );
wc_get_product( $pb )->set_regular_price( '250000' );
$e = Org_Quotes::pay_credit( $org, $q1, $qm );
ok( is_wp_error( $e ) && 'open' === Org_Quotes::get( $q1['id'] )['status'], 'no credit: nothing happens', is_wp_error( $e ) ? $e->get_error_message() : $e );
Org_Credit::by_shop( $org, 'cash', 1000000, '' );
$q1 = Org_Quotes::get( $q1['id'] );
$pp = wc_get_product( $pb );
$pp->set_regular_price( '250000' );
$pp->save();
$e  = Org_Quotes::pay_credit( $org, $q1, $qm );
$q1 = Org_Quotes::get( $q1['id'] );
$qx = wc_get_order( $q1['order_id'] );
ok( true === $e && 'paid' === $q1['status'] && $qx->has_status( 'processing' ) && 0.0 === (float) $qx->get_total() && 360000.0 === Wallet::gross( $qx ) && 640000.0 === Org_Credit::balance( $qo ) && 0.0 === $bal( $qm ), 'paid from the pool at the promised price', array( $e, $q1['status'], $qx->get_status(), $qx->get_total(), Org_Credit::balance( $qo ), $bal( $qm ) ) );
ok( is_wp_error( Org_Quotes::pay_credit( $org, $q1, $qm ) ) && 640000.0 === Org_Credit::balance( $qo ), 'not twice' );
Org_Credit::forget();
$dr = Org_Bills::draft( Orgs::get( $qo ), Orgs::period() );
ok( 360000.0 === $dr['used'] && 1 === count( $dr['people'] ) && 'مدیر سازمان' === reset( $dr['people'] )['dept'], 'the month shows it on the manager', $dr['people'] );
$qx->update_status( 'cancelled' );
ok( 1000000.0 === Org_Credit::balance( $qo ) && 0.0 === $bal( $qm ) && 'open' === Org_Quotes::get( $q1['id'] )['status'], 'cancelled: credit goes back to the organization, not to the person', array( Org_Credit::balance( $qo ), $bal( $qm ) ) );
$ur = Org_Quotes::pay_online( $org, Org_Quotes::get( $q1['id'] ), $qm );
$q1 = Org_Quotes::get( $q1['id'] );
ok( is_string( $ur ) && 360000.0 === (float) wc_get_order( $q1['order_id'] )->get_total() && $ur === Org_Quotes::pay_online( $org, $q1, $qm ), 'online: one order, same price' );
wc_get_order( $q1['order_id'] )->payment_complete();
ok( 'paid' === Org_Quotes::get( $q1['id'] )['status'] && null === Rewards::row_of( $q1['order_id'] ), 'online payment closes it' );
wp_set_current_user( $qe );
cart( array( $pc => 2 ) );
ok( ( Org_Quotes::org_of( $qe )['id'] ?? 0 ) === $qo, 'staff may ask too' );
$q2 = Org_Quotes::get( Org_Quotes::create( $org, $qe ) );
ok( 'ask' === $q2['status'] && '' === $q2['doc_id'] && 1 === Org_Quotes::waiting( $qo ) && is_wp_error( Org_Quotes::pay_credit( $org, $q2, $qe ) ), 'but a manager must approve' );
Org_Quotes::approve( $org, $q2['id'], $qm );
$wpdb->query( 'UPDATE ' . DB::t( 'org_quotes' ) . " SET valid_until='2020-01-01' WHERE id=" . $q2['id'] );
$q2 = Org_Quotes::get( $q2['id'] );
ok( 'expired' === $q2['state'] && is_wp_error( Org_Quotes::pay_online( $org, $q2, $qm ) ), 'after its last day the price is gone' );
$q3 = Org_Quotes::get( Org_Quotes::create( $org, $qe ) );
ok( Org_Quotes::void( $org, $q3['id'] ) && ! Org_Quotes::void( $org, $q3['id'] ) && null === Org_Quotes::org_of( $cu ), 'cancel once; strangers have no organization' );
array_map( 'stop', array( $auto, $pers ) );
wp_set_current_user( 0 );

/* ---- codes printed by the invoice plugin ---- */
$to = order( $cu, '09127770001', array( $pb => 1 ) );
$ts = array( 'coupon_kind' => 'percent', 'coupon_amount' => 12, 'coupon_days' => 30, 'coupon_min' => 50000 );
$k1 = apply_filters( 'pis_thanks_coupon', null, $to, $ts );
$kc = new WC_Coupon( $k1 );
$kr = $kc->get_meta( Coupons::META_RULES );
ok( '' !== $k1 && $k1 === apply_filters( 'pis_thanks_coupon', null, $to, $ts ) && 12.0 === (float) $kc->get_amount() && '09127770001' === $kr['owner']['mobile'] && 1 === $kc->get_usage_limit() && 50000.0 === (float) $kc->get_minimum_amount() && $kc->get_date_expires(), 'thank-you code: one per order, for its buyer', $k1 );
$tc = Campaigns::get( (int) get_option( 'smartdeal_thanks_campaign' ) );
ok( 'thanks' === $tc['kind'] && 1 === (int) Reports::campaigns()[ $tc['id'] ]['codes'], 'and it is in the reports' );
$k2 = apply_filters( 'pis_thanks_coupon', null, order( $cu, '09127770001', array( $pb => 1 ) ), array( 'coupon_amount' => 15 ) + $ts );
ok( 15.0 === (float) ( new WC_Coupon( $k2 ) )->get_amount() && 12.0 === (float) ( new WC_Coupon( $k1 ) )->get_amount(), 'new numbers for new codes only' );
Campaigns::set_status( $tc['id'], 'paused' );
ok( '' === apply_filters( 'pis_thanks_coupon', null, order( $cu, '09127770001', array( $pb => 1 ) ), $ts ), 'stopped here: no code' );
Util::save_settings( array( 'gifts_on' => 1 ) );
$adm = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
wp_set_current_user( $adm );
$card = static fn( string $n, string $v, string $c = '' ): array => array( 'name' => $n, 'value' => $v, 'label' => '', 'code' => $c, 'occasion' => 'یلدا', 'message' => 'م', 'from' => 'ما', 'expires' => '', 'url' => '' );
$in = array( $card( 'سارا محمدی', '۵۰۰ هزار تومان' ), $card( 'علی', '۲۰٪' ), $card( 'دارد', '', $k1 ) );
$kk = array( 'key' => wp_generate_uuid4(), 'until' => '' );
$cs = apply_filters( 'pis_giftcard_register', $in, $kk );
$g1 = is_array( $cs ) ? Gifts::by_code( $cs[0]['code'] ) : null;
ok( $g1 && 500000.0 === (float) $g1['amount'] && 'سارا محمدی' === $g1['name'] && 20.0 === (float) ( new WC_Coupon( $cs[1]['code'] ) )->get_amount() && $k1 === $cs[2]['code'], 'quick cards become real', is_wp_error( $cs ) ? $cs->get_error_message() : $cs );
ok( $cs === apply_filters( 'pis_giftcard_register', $in, $kk ), 'a refresh prints the same cards' );
foreach ( array( array( $card( 'x', '100', 'NOPE-1' ) ), array( $card( 'x', 'زیاد' ) ), array( $card( 'x', '۱۲۰٪' ) ), array( $card( 'x', '۵۰۰۰ ریال' ) ) ) as $n => $bad ) {
	ok( is_wp_error( apply_filters( 'pis_giftcard_register', $bad, array( 'key' => wp_generate_uuid4() ) ) ), "wrong line $n is refused" );
}
ok( is_wp_error( apply_filters( 'pis_giftcard_register', array( $card( 'x', '100' ) ), array( 'key' => 'a', 'until' => '1390/01/01' ) ) ), 'past date refused' );
ok( count( apply_filters( 'pis_giftcard_packs', array() ) ) > 0, 'packs are offered for printing' );
wp_set_current_user( $cu );
ok( is_wp_error( apply_filters( 'pis_giftcard_register', $in, array( 'key' => 'b' ) ) ), 'customers cannot make cards' );
wp_set_current_user( 0 );
Util::save_settings( array( 'orgs_on' => 0, 'wallet_on' => 0, 'gifts_on' => 0 ) );

/* ---- points ---- */
delete_option( 'smartdeal_wheel_campaign' );
Util::save_settings( array( 'wallet_on' => 1, 'wallet_engine' => 'own', 'cb_on' => 0, 'club_on' => 0, 'cb_delay' => 0, 'cb_ex_cats' => '[]', 'pt_on' => 1, 'pt_per' => 1000, 'pt_value' => 50, 'pt_min' => 20, 'pt_months' => 12, 'pt_signup' => 0, 'pt_review' => 7 ) );
wp_set_current_user( 0 );
$pu = $u16( '09127771001' );
$q1 = order( $pu, '09127771001', array( $pa => 2 ), '', 'processing' );
ok( 0 === Points::balance( $pu ), 'no points before completion' );
$q1->update_status( 'completed' );
Points::on_order( $q1->get_id() );
ok( 200 === Points::balance( $pu ), 'points once, by money', Points::balance( $pu ) );
Util::save_settings( array( 'pt_per' => 4000 ) );
Points::on_order( $q1->get_id() );
ok( 200 === Points::balance( $pu ), 'a new rate does not touch old orders', Points::balance( $pu ) );
Util::save_settings( array( 'pt_per' => 1000 ) );
$it = array_values( wc_get_order( $q1->get_id() )->get_items() )[0];
wc_create_refund( array( 'order_id' => $q1->get_id(), 'amount' => $it->get_total() / 2, 'line_items' => array( $it->get_id() => array( 'qty' => 1, 'refund_total' => $it->get_total() / 2 ) ) ) );
ok( 100 === Points::balance( $pu ), 'half refunded, half the points', Points::balance( $pu ) );
ok( is_wp_error( Points::redeem( $pu, 10 ) ) && is_wp_error( Points::redeem( $pu, 101 ) ) && is_wp_error( Points::redeem( $pu, -5 ) ) && 100 === Points::balance( $pu ), 'too few, too many, negative' );
$ev = array();
$b0 = $bal( $pu );
ok( 3000.0 === Points::redeem( $pu, 60 ) && 40 === Points::balance( $pu ) && 3000.0 === $bal( $pu ) - $b0 && 'points' === end( $ev )['source'] && 3000.0 === end( $ev )['amount'], 'points become wallet money and accounting hears it', array( Points::balance( $pu ), $bal( $pu ), end( $ev ) ) );
wc_get_order( $q1->get_id() )->update_status( 'cancelled' );
ok( 0 === Points::balance( $pu ), 'cancelled: what is left goes back, never below zero', Points::balance( $pu ) );
Util::save_settings( array( 'cb_delay' => 3 ) );
$q2 = order( $pu, '09127771001', array( $pa => 1 ) );
ok( 0 === Points::balance( $pu ) && 100 === Points::coming( $pu ), 'wait for the return period', array( Points::balance( $pu ), Points::coming( $pu ) ) );
wc_get_order( $q2->get_id() )->update_status( 'cancelled' );
ok( 0 === Points::coming( $pu ) && 0 === Points::balance( $pu ), 'cancelled while waiting' );
Util::save_settings( array( 'cb_delay' => 0 ) );
ok( 50 === Points::manual( $pu, 50, 'x' ) && -50 === Points::manual( $pu, -80, 'x' ) && 0 === Points::manual( $pu, -1, 'x' ), 'manual change stops at zero' );
$pe = $u16( '09127771003' );
Points::give( $pe, 30, 'manual', 'old-1' );
$wpdb->query( 'UPDATE ' . DB::t( 'points' ) . " SET due_at='2020-01-01' WHERE dedupe='old-1'" );
Points::give( $pe, 5, 'manual', 'new-1' );
ok( 30 === Points::ending( $pe ), 'ending soon is told', Points::ending( $pe ) );
Points::spend( $pe, 10, 'spin', 'old-2' );
Points::expire();
Points::expire();
ok( 5 === Points::balance( $pe ), 'old ones end once, new ones stay', Points::balance( $pe ) );
order( $pu, '09127771001', array( $pa => 1 ) );
$rv = static fn( int $ok ): int => (int) wp_insert_comment( array( 'comment_post_ID' => $GLOBALS['sd_pa'], 'user_id' => $GLOBALS['sd_pu'], 'comment_content' => 'خوب', 'comment_approved' => $ok ) );
$GLOBALS['sd_pa'] = $pa;
$GLOBALS['sd_pu'] = $pu;
$n0 = Points::balance( $pu );
wp_set_comment_status( $rv( 0 ), 'approve' );
wp_set_comment_status( $rv( 0 ), 'approve' );
ok( 7 === Points::balance( $pu ) - $n0, 'one review of a bought product', Points::balance( $pu ) - $n0 );
$pn = $u16( '09127771002' );
$GLOBALS['sd_pu'] = $pn;
wp_set_comment_status( $rv( 0 ), 'approve' );
ok( 0 === Points::balance( $pn ), 'no purchase, no points for a review' );
Util::save_settings( array( 'pt_signup' => 25 ) );
$ps = user();
ok( 25 === Points::balance( $ps ), 'sign-up gift' );
wp_set_current_user( 1 );
ok( 0 === Points::balance( user() ), 'accounts made by staff get none' );
wp_set_current_user( $pu );
cart( array( $pa => 1 ) );
ok( false !== strpos( Rewards::sentence(), Util::num( 100 ) . ' امتیاز' ), 'the cart says the points', Rewards::sentence() );
ob_start();
Rewards::page();
$pg = ob_get_clean();
ok( false !== strpos( $pg, 'smartdeal_redeem' ) && false === strpos( $pg, 'هنوز پاداشی' ), 'club page works with points alone' );

/* ---- lucky wheel ---- */
$wj = Wheel::clean( array( 'wh_k' => array( 'aaa', 'aaa', '', '', '' ), 'wh_type' => array( 'percent', 'evil', 'wallet', 'points', 'fixed' ), 'wh_value' => array( '۲۵۰', '9', '10,000', '12.7', '' ), 'wh_label' => array( '', '<b>هیچ</b>', '', '', '' ), 'wh_weight' => array( '۱', '1', '1', '1', '1' ), 'wh_stock' => array( '', '', '۲', '', '' ) ) );
$wr = json_decode( $wj, true );
ok( 4 === count( $wr ) && 100 == $wr[0]['value'] && 'none' === $wr[1]['type'] && 'aaa' !== $wr[1]['k'] && 'هیچ' === $wr[1]['label'] && 2 === $wr[2]['stock'] && 12 == $wr[3]['value'], 'prize rows are cleaned', $wr );
$set = static function ( array $rows, array $more = array() ): void {
	Util::save_settings( array_merge( array( 'wh_on' => 1, 'wh_who' => 'any', 'wh_free' => 1, 'wh_days' => 7, 'wh_order' => 0, 'wh_cost' => 0, 'wh_min' => 0, 'wh_from' => 0, 'wh_to' => 0, 'wh_rows' => wp_json_encode( array_map( static fn( $r ) => array( 'k' => $r[0], 'label' => $r[0], 'type' => $r[1], 'value' => $r[2], 'weight' => $r[3], 'stock' => $r[4] ?? 0 ), $rows ) ) ), $more ) );
};
$set( array( array( 'w1', 'percent', 15, 1 ), array( 'w2', 'none', 0, 0 ) ), array( 'wh_who' => 'any', 'wh_min' => 50000 ) );
$wa = $u16( '09127772001' );
$s1 = Wheel::spin( $wa );
$cp = is_array( $s1 ) ? new WC_Coupon( $s1['code'] ) : null;
ok( is_array( $s1 ) && 0 === $s1['index'] && $cp->get_id() && 'percent' === $cp->get_discount_type() && 15.0 === (float) $cp->get_amount() && '' !== $s1['expiry'], 'a personal percent code', $s1 );
ok( is_wp_error( Wheel::spin( $wa ) ), 'one free turn per period' );
wp_set_current_user( $wa );
cart( array( $pa => 1 ), array( $s1['code'] ) );
ok( 85000.0 === (float) WC()->cart->get_total( 'edit' ), 'the code works for the winner', WC()->cart->get_total( 'edit' ) );
wp_set_current_user( $pn );
cart( array( $pa => 1 ), array( $s1['code'] ) );
ok( 100000.0 === (float) WC()->cart->get_total( 'edit' ), 'and for nobody else', WC()->cart->get_total( 'edit' ) );
wp_set_current_user( 0 );
wc_clear_notices();
$wpdb->query( 'UPDATE ' . DB::t( 'spins' ) . " SET created_at='2020-01-01' WHERE user_id=$wa" );
$set( array( array( 'w3', 'fixed', 12000, 1 ), array( 'w2', 'none', 0, 0 ) ) );
$s2 = Wheel::spin( $wa );
$cp = is_array( $s2 ) ? new WC_Coupon( $s2['code'] ) : null;
ok( $cp && 12000.0 === (float) $cp->get_amount() && 'percent' !== $cp->get_discount_type() && 15.0 === (float) ( new WC_Coupon( $s1['code'] ) )->get_amount(), 'each code keeps its own prize', $s2 );
$set( array( array( 'w4', 'wallet', 9000, 1, 1 ), array( 'w5', 'points', 11, 0 ) ) );
$wb = $u16( '09127772002' );
$s3 = Wheel::spin( $wb );
ok( is_array( $s3 ) && 9000.0 === $bal( $wb ) && 'wheel' === end( $ev )['source'], 'wallet prize, with its own name for accounting', $s3 );
$wc = $u16( '09127772003' );
ok( is_wp_error( Wheel::spin( $wc ) ) && 0.0 === $bal( $wc ), 'the last piece is gone' );
$set( array( array( 'w4', 'wallet', 9000, 1, 1 ), array( 'w5', 'points', 11, 1 ) ), array( 'wh_free' => 0, 'wh_order' => 80000, 'wh_since' => time() - 60 ) );
ok( is_wp_error( Wheel::spin( $wc ) ), 'no free turn' );
$wo = order( $wc, '09127772003', array( $pa => 1 ) );
$n0 = Points::balance( $wc );
ok( 1 === Wheel::chances( $wc )['turns'] && is_array( Wheel::spin( $wc ) ) && 11 === Points::balance( $wc ) - $n0 && is_wp_error( Wheel::spin( $wc ) ), 'an order gives one turn; points prize', array( Wheel::chances( $wc ), Points::balance( $wc ) - $n0 ) );
Util::save_settings( array( 'wh_cost' => 100, 'wh_order' => 0 ) );
$n0 = Points::balance( $wc );
ok( is_wp_error( Wheel::spin( $wc ) ) && is_array( Wheel::spin( $wc, true ) ) && $n0 - 100 + 11 === Points::balance( $wc ) && is_wp_error( Wheel::spin( $wc, true ) ), 'a turn bought with points, only when asked and affordable', array( $n0, Points::balance( $wc ) ) );
$set( array( array( 'w6', 'percent', 5, 1 ), array( 'w2', 'none', 0, 0 ) ), array( 'wh_who' => 'buyer' ) );
ok( is_wp_error( Wheel::spin( $wb ) ), 'buyers only' );
Util::save_settings( array( 'wh_who' => 'any' ) );
$wcamp = Campaigns::get( (int) get_option( 'smartdeal_wheel_campaign' ) );
Campaigns::set_status( $wcamp['id'], 'paused' );
$wd = $u16( '09127772004' );
$n0 = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DB::t( 'spins' ) );
ok( is_wp_error( Wheel::spin( $wd ) ) && $n0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DB::t( 'spins' ) ), 'stopped campaign: no turn is lost' );
Campaigns::set_status( $wcamp['id'], 'active' );
$set( array( array( 'a1', 'none', 0, 90 ), array( 'a2', 'none', 0, 10 ), array( 'a3', 'none', 0, 0 ) ) );
$dr = new ReflectionMethod( Wheel::class, 'draw' );
$dr->setAccessible( true );
$hits = array( 0, 0, 0 );
for ( $i = 0; $i < 2000; $i++ ) {
	++$hits[ $dr->invoke( null )['index'] ];
}
ok( $hits[0] > 1700 && $hits[1] > 120 && 0 === $hits[2], 'chances follow the weights', $hits );
Util::save_settings( array( 'wh_to' => time() - 5 ) );
ok( ! Wheel::open() && is_wp_error( Wheel::spin( $wd ) ), 'closed after its last day' );
Util::save_settings( array( 'wh_on' => 0, 'pt_on' => 0 ) );
stop( $wcamp );

/* ---- sets put in the cart with one button (recommendation plugin) ---- */
$b0 = get_option( Bundles::OPTION );
delete_option( Bundles::OPTION );
Util::save_settings( array( 'shield' => 'block', 'shield_margin' => 0 ) );
Shield::init();
$b1  = product( 100000 );
$b2  = product( 200000 );
$b3  = product( 50000 );
$set = static function ( array $items, array $ids, float $off = 10 ): float {
	WC()->session->set( 'smartdeal_declined', array() );
	cart( $items );
	do_action( 'pr_bundle_added', $ids, $off );
	return (float) WC()->cart->get_discount_total();
};
$tot = static function (): float { WC()->cart->calculate_totals(); return (float) WC()->cart->get_discount_total(); };
$qty = static function ( int $p, int $q ): void { foreach ( WC()->cart->get_cart() as $k => $i ) { if ( $p === $i['product_id'] ) { WC()->cart->set_quantity( $k, $q ); } } };
$worth = static fn( array $p, float $off = 10 ): float => (float) apply_filters( 'pr_bundle_saving', 0, array_map( 'wc_get_product', $p ), $off );
ok( $near( 35000, $worth( array( $b1, $b2, $b3 ) ) ), 'the page may promise the discount before the first sale' );
ok( $near( 35000, $d = $set( array( $b1 => 1, $b2 => 1, $b3 => 1 ), array( $b1, $b2, $b3 ) ) ), 'a complete set gets its percent', $d );
$bc = Campaigns::get( (int) get_option( Bundles::OPTION ) );
ok( $bc && 'bundle' === $bc['kind'] && 'active' === $bc['status'] && $bc['coupon_id'] > 0, 'reported under its own campaign', $bc );
$qty( $b1, 3 );
ok( $near( 35000, $d = $tot() ), 'extra pieces outside the set are full price', $d );
$qty( $b2, 2 ); $qty( $b3, 2 );
ok( $near( 70000, $d = $tot() ), 'two complete sets', $d );
$qty( $b3, 0 );
ok( 0.0 === $tot() && ! WC()->cart->get_applied_coupons(), 'an incomplete set loses the discount', WC()->cart->get_applied_coupons() );
WC()->cart->add_to_cart( $b3, 1 );
ok( $near( 35000, $d = $tot() ), 'complete again, discount again', $d );
cart( array( $b1 => 1, $b2 => 1, $b3 => 1 ) );
ok( 0.0 === $tot(), 'the same goods without the button: no discount; emptying the cart forgets the set' );
cart( array( $b1 => 1 ), array( $cd( $bc ) ) );
ok( ! WC()->cart->get_applied_coupons(), 'typing its code does not help' );
$cost( $b1, 98000 );
ok( $near( 27000, $worth( array( $b1, $b2, $b3 ) ) ) && $near( 27000, $d = $set( array( $b1 => 1, $b2 => 1, $b3 => 1 ), array( $b1, $b2, $b3 ) ) ), 'never below cost, and the page says the same', $d );
$cost( $b1, 0 );
$c5 = shared( array( 'type' => 'percent', 'amount' => 10, 'stackable' => 1 ) );
$set( array( $b1 => 1, $b2 => 1, $b3 => 1 ), array( $b1, $b2, $b3 ) );
WC()->cart->apply_coupon( $cd( $c5 ) );
ok( $near( 70000, $d = $tot() ), 'together with a code that may be combined', $d );
$set( array( $b1 => 1, $b2 => 1, $b3 => 1 ), array( $b1, $b2 ) );
do_action( 'pr_bundle_added', array( $b1, $b3 ), 10 );
ok( $near( 30000, $d = $tot() ), 'one piece belongs to one set', $d );
$set( array( $b1 => 1, $b2 => 1, $b3 => 1 ), array( $b1, $b2, $b3 ) );
$bo = wc_create_order();
foreach ( WC()->cart->get_cart() as $i ) {
	$bo->add_product( wc_get_product( $i['product_id'] ), $i['quantity'] );
}
do_action( 'woocommerce_checkout_create_order', $bo, array() );
$bo->save();
WC()->cart->empty_cart();
$bo->apply_coupon( $cd( $bc ) );
ok( $near( 35000, $d = (float) $bo->get_discount_total() ), 'the order keeps its set', $d );
$bo = wc_get_order( $bo->get_id() );
$bo->recalculate_coupons();
ok( $near( 35000, $d = (float) $bo->get_discount_total() ), 'recalculating it later changes nothing', $d );
do_action( 'pr_bundle_added', array( $b1 ), 10 );
ok( ! WC()->session->get( Bundles::KEY ), 'one product is not a set' );
ok( $near( 175000, $worth( array( $b1, $b2, $b3 ), 95 ) ), 'never more than half' );
wp_delete_post( $bc['coupon_id'], true );
ok( $near( 35000, $d = $set( array( $b1 => 1, $b2 => 1, $b3 => 1 ), array( $b1, $b2, $b3 ) ) ), 'its coupon deleted by hand: a new one is made', $d );
stop( $bc );
$bc = Campaigns::get( (int) get_option( Bundles::OPTION ) );
Campaigns::set_status( $bc['id'], 'paused' );
ok( 0.0 === $worth( array( $b1, $b2, $b3 ) ) && 0.0 === $set( array( $b1 => 1, $b2 => 1, $b3 => 1 ), array( $b1, $b2, $b3 ) ), 'stopped by the shop: no promise, no discount' );
update_option( Bundles::OPTION, $b0, false );
stop( $c5 );
stop( $bc );

/* ---- popups ---- */
$w = Popups::defaults()['where'];
ok( Popups::page_ok( $w, 'home', 0, array(), '/' ) && ! Popups::page_ok( $w, 'checkout', 0, array(), '/checkout/' ), 'popup everywhere but checkout' );
$w['mode'] = 'some';
$w['cats'] = array( 5 );
$w['urls'] = "https://x.test/blog/\n";
ok( Popups::page_ok( $w, 'product', 9, array( 5 ), '/p/' ) && Popups::page_ok( $w, 'post', 1, array(), '/blog/a/' ) && ! Popups::page_ok( $w, 'home', 0, array(), '/' ), 'popup by category and address' );

/* ---- form sanitising, export ---- */
$s = Campaigns::sanitize( array( 'coupon' => array( 'type' => 'percent', 'amount' => '۲۵۰', 'mode' => 'evil', 'tier_from' => array( '۵,۰۰۰', '1000' ), 'tier_val' => array( '20', '10' ) ), 'landing' => 'https://evil.example/', 'schedule' => array( 'end' => '1405/12/01', 'end_t' => '' ), 'email' => array( 'body' => '<script>x</script><b>a</b>' ) ), 'once' );
ok( 100.0 === (float) $s['coupon']['amount'] && 'unique' === $s['coupon']['mode'] && array( array( 1000.0, 10.0 ), array( 5000.0, 20.0 ) ) === $s['coupon']['tiers']['rows'] && '' === $s['landing'] && false === strpos( $s['email']['body'], '<script' ), 'hostile form input', $s['coupon'] );
ok( '23:59' === Util::raw_date( 'H:i', $s['schedule']['end'] ), 'end date means end of day' );
$file = Export::xlsx( array( array( 'الف', 'ب' ), array( '=1+1', 5 ) ) );
$z    = new ZipArchive();
ok( true === $z->open( $file ) && false !== simplexml_load_string( $z->getFromName( 'xl/worksheets/sheet1.xml' ) ), 'xlsx is well formed' );
ok( '1991-08-03' === Account::normalize( '۱۳۷۰/۰۵/۱۲' ) && '' === Account::normalize( '1370/13/01' ), 'birth date input' );
$wpdb->query( 'UPDATE ' . DB::t( 'issues' ) . " SET expires_at='2020-01-01' WHERE status='issued' LIMIT 5" );
Coupons::cleanup();
ok( 5 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DB::t( 'issues' ) . " WHERE status='expired'" ), 'expired codes cleaned' );
ok( '' === $wpdb->last_error, 'no SQL error', $wpdb->last_error );
echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
