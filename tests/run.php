<?php
/**
 * Integration tests on a throw-away WordPress + WooCommerce site:
 *   wp eval-file wp-content/plugins/plugin-smartdeal/tests/run.php
 * It creates users, products and orders. Never run it on a live shop.
 */

use SmartDeal\{Account, Accounts, Admin_Import, Campaigns, Carts, Coupons, Credit, Customers, DB, Export, Jalali, Lists, Messages, Cards, Consent, Gifts, Org_Auto, Org_Bills, Org_Credit, Org_Panel, Org_Signup, Org_Salary, Orgs, Popups, Referrals, Reports, Runner, Segments, Sheet, Util, Wallet, Wallet_Batch, Wallets};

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
