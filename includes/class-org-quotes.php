<?php
/**
 * Pre-invoices of an organization: the cart becomes a priced offer with a last day, a manager approves it,
 * and it is paid with the organization's credit or online.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Org_Quotes {
	public const META   = '_smartdeal_quote'; // Order → quote id.
	public const CREDIT = '_smartdeal_quote_credit';
	public const STATUS = array( 'ask' => 'منتظر مدیر سازمان', 'open' => 'آمادهٔ پرداخت', 'paying' => 'در حال پرداخت', 'paid' => 'پرداخت شد', 'expired' => 'مهلتش گذشت', 'void' => 'لغو شد' );

	public static function init(): void {
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_order' ), 80 );
		add_action( 'woocommerce_trash_order', array( self::class, 'on_order' ), 80 );
		add_action( 'smartdeal_wallet_returned', array( self::class, 'on_returned' ), 5, 2 );
		add_action( 'template_redirect', array( self::class, 'handle' ), 5 );
		add_action( 'woocommerce_proceed_to_checkout', array( self::class, 'button' ), 35 );
		add_filter( 'render_block', array( self::class, 'block' ), 12, 2 );
	}

	/** Organizations made before this feature get the new permission when they may buy at all. */
	public static function upgrade(): void {
		foreach ( Orgs::all() as $org ) {
			if ( ! empty( $org['config']['perms']['buy'] ) && ! isset( $org['config']['perms']['quote'] ) ) {
				$org['config']['perms']['quote'] = 1;
				Orgs::update( $org['id'], array( 'config' => $org['config'] ) );
			}
		}
	}

	/** Organization this account can ask a quote for: the one it manages, or its employer. */
	public static function org_of( int $uid ): ?array {
		if ( ! $uid || ! Orgs::on() ) {
			return null;
		}
		$org = Orgs::of_manager( $uid ) ?: ( Orgs::of_employee( $uid )[0]['org'] ?? null );
		return $org && 'active' === $org['status'] && ! empty( $org['config']['perms']['quote'] ) ? $org : null;
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		$r = $id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'org_quotes' ) . ' WHERE id = %d', $id ), ARRAY_A ) : null; // phpcs:ignore
		return $r ? self::read( $r ) : null;
	}

	private static function read( array $r ): array {
		$r['data'] = (array) json_decode( (string) $r['data'], true );
		foreach ( array( 'id', 'org_id', 'order_id', 'asked_by', 'approved_by' ) as $k ) {
			$r[ $k ] = (int) $r[ $k ];
		}
		$r['total'] = (float) $r['total'];
		$r['state'] = 'open' === $r['status'] && $r['valid_until'] && Util::ts( $r['valid_until'] ) < time() ? 'expired' : $r['status'];
		return $r;
	}

	/** @return array[] newest first */
	public static function all( int $org, int $limit = 100 ): array {
		global $wpdb;
		return array_map( array( self::class, 'read' ), (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'org_quotes' ) . ' WHERE org_id = %d ORDER BY id DESC LIMIT %d', $org, $limit ), ARRAY_A ) ); // phpcs:ignore
	}

	public static function waiting( int $org ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DB::t( 'org_quotes' ) . " WHERE org_id = %d AND status = 'ask'", $org ) ); // phpcs:ignore
	}

	private static function set( int $id, array $data ): void {
		global $wpdb;
		$wpdb->update( DB::t( 'org_quotes' ), $data + array( 'updated_at' => Util::now() ), array( 'id' => $id ) );
	}

	/* ---------- from the cart ---------- */

	/** What is in the cart now, with today's prices. Personal codes stay out: they would be used without being spent. */
	private static function snapshot(): array {
		return Coupons::without_codes(
			static function ( \WC_Cart $cart ): array {
				$out = array( 'items' => array(), 'ship' => array(), 'fees' => array(), 'total' => 0.0 );
				foreach ( $cart->get_cart() as $i ) {
					$p              = $i['data'];
					$out['items'][] = array(
						'product'   => (int) $i['product_id'],
						'variation' => (int) $i['variation_id'],
						'attrs'     => (array) ( $i['variation'] ?? array() ),
						'name'      => html_entity_decode( wp_strip_all_tags( $p->get_name() ), ENT_QUOTES, 'UTF-8' ),
						'sku'       => (string) $p->get_sku(),
						'qty'       => (float) $i['quantity'],
						'subtotal'  => (float) $i['line_subtotal'],
						'total'     => (float) $i['line_total'],
						'tax'       => (float) $i['line_tax'],
						'taxes'     => (array) ( $i['line_tax_data'] ?? array() ),
					);
					$out['total']  += (float) $i['line_total'] + (float) $i['line_tax'];
				}
				if ( $cart->needs_shipping() && $cart->show_shipping() ) {
					$chosen = (array) WC()->session->get( 'chosen_shipping_methods', array() );
					foreach ( WC()->shipping()->get_packages() as $n => $package ) {
						$rate = $package['rates'][ $chosen[ $n ] ?? '' ] ?? null;
						if ( $rate ) {
							$out['ship'][]  = array( 'id' => $rate->get_method_id(), 'instance' => (int) $rate->get_instance_id(), 'label' => wp_strip_all_tags( $rate->get_label() ), 'cost' => (float) $rate->get_cost(), 'taxes' => (array) $rate->get_taxes() );
							$out['total']  += (float) $rate->get_cost() + array_sum( (array) $rate->get_taxes() );
						}
					}
				}
				foreach ( $cart->get_fees() as $f ) {
					if ( 'smartdeal_wallet' !== $f->id ) {
						$out['fees'][]  = array( 'name' => (string) $f->name, 'total' => (float) $f->total, 'taxes' => (array) ( $f->tax_data ?? array() ) );
						$out['total']  += (float) $f->total + (float) $f->tax;
					}
				}
				return $out;
			}
		);
	}

	/** @return int|\WP_Error quote id */
	public static function create( array $org, int $uid ) {
		global $wpdb;
		if ( ! WC()->cart || WC()->cart->is_empty() ) {
			return new \WP_Error( 'org', 'سبد خرید خالی است.' );
		}
		if ( ! Util::rate_limit( 'quote|' . $uid, 30, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'org', 'تعداد پیش‌فاکتورها در این ساعت زیاد شد. کمی بعد امتحان کنید.' );
		}
		$data = self::snapshot();
		if ( $data['total'] <= 0 ) {
			return new \WP_Error( 'org', 'مبلغ سبد صفر است.' );
		}
		$data['by']   = get_userdata( $uid )->display_name ?? '';
		$data['info'] = $org['info'] + array( 'name' => $org['name'] );
		$wpdb->insert( DB::t( 'org_quotes' ), array( 'org_id' => $org['id'], 'data' => wp_json_encode( $data, JSON_UNESCAPED_UNICODE ), 'total' => round( $data['total'], wc_get_price_decimals() ), 'status' => 'ask', 'asked_by' => $uid, 'created_at' => Util::now(), 'updated_at' => Util::now() ) );
		$id = (int) $wpdb->insert_id;
		self::set( $id, array( 'number' => 'PQ-' . $id ) );
		$mine = Orgs::of_manager( $uid );
		if ( $mine && $mine['id'] === $org['id'] && Orgs::can( $org, 'quote', $uid ) ) {
			self::approve( $org, $id, $uid );
		} else {
			Org_Bills::tell_managers( $org, 'quote', $data['by'] . ' پیش‌فاکتوری به مبلغ ' . Util::price( $data['total'] ) . ' آماده کرده و منتظر تأیید شماست.' );
		}
		Orgs::log( $org['id'], 'quote', 'PQ-' . $id . '، ' . Util::price( $data['total'] ) );
		return $id;
	}

	/** Issue the paper; from here prices are held until the last day. */
	public static function approve( array $org, int $id, int $uid ): bool {
		global $wpdb;
		$until = Util::gmt( Util::day( time(), max( 1, (int) Util::get( 'quote_days' ) ) + 1 ) - 60 );
		if ( ! $wpdb->update( DB::t( 'org_quotes' ), array( 'status' => 'open', 'approved_by' => $uid, 'valid_until' => $until, 'updated_at' => Util::now() ), array( 'id' => $id, 'org_id' => $org['id'], 'status' => 'ask' ) ) ) {
			return false;
		}
		self::document( $org, self::get( $id ) );
		return true;
	}

	public static function void( array $org, int $id ): bool {
		global $wpdb;
		$q = self::get( $id );
		if ( ! $q || $q['org_id'] !== $org['id'] || ! in_array( $q['status'], array( 'ask', 'open' ), true ) || ! $wpdb->update( DB::t( 'org_quotes' ), array( 'status' => 'void', 'updated_at' => Util::now() ), array( 'id' => $id, 'status' => $q['status'] ) ) ) {
			return false;
		}
		$order = $q['order_id'] ? wc_get_order( $q['order_id'] ) : null;
		if ( $order instanceof \WC_Order && $order->has_status( 'pending' ) ) {
			$order->update_status( 'cancelled', 'SmartDeal: پیش‌فاکتور لغو شد.' );
		}
		if ( '' !== $q['doc_id'] && self::studio() ) {
			try {
				( new \PersianInvoiceStudio\Documents\ManualDocuments() )->void( $q['doc_id'], get_current_user_id() );
			} catch ( \Throwable $e ) {
				wc_get_logger()->warning( 'quote void: ' . $e->getMessage(), array( 'source' => 'smartdeal' ) );
			}
		}
		return true;
	}

	/** The same goods back in the cart, with today's prices. @return int goods that could be added */
	public static function to_cart( array $q ): int {
		$n = 0;
		foreach ( $q['data']['items'] as $i ) {
			$p = wc_get_product( $i['variation'] ?: $i['product'] );
			if ( $p && $p->is_purchasable() && $p->is_in_stock() ) {
				$n += WC()->cart->add_to_cart( $i['product'], $i['qty'], $i['variation'], $i['attrs'] ) ? 1 : 0;
			}
		}
		return $n;
	}

	/* ---------- paying ---------- */

	/** The unpaid order behind an approved quote; made once. @return \WC_Order|\WP_Error */
	private static function order( array $org, array $q, int $uid ) {
		$old = $q['order_id'] ? wc_get_order( $q['order_id'] ) : null;
		if ( $old instanceof \WC_Order && $old->has_status( array( 'pending', 'failed' ) ) ) {
			return $old;
		}
		$gone = array();
		foreach ( $q['data']['items'] as $i ) {
			$p = wc_get_product( $i['variation'] ?: $i['product'] );
			if ( ! $p || ! $p->is_in_stock() || ! $p->has_enough_stock( $i['qty'] ) ) {
				$gone[] = $i['name'];
			}
		}
		if ( $gone ) {
			return new \WP_Error( 'org', 'موجودی این کالاها کافی نیست: ' . implode( '، ', $gone ) . '. کالاها را به سبد برگردانید و پیش‌فاکتور تازه بگیرید.' );
		}
		$order = wc_create_order( array( 'customer_id' => $uid, 'created_via' => 'smartdeal_quote' ) );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		foreach ( $q['data']['items'] as $i ) {
			$item = new \WC_Order_Item_Product();
			$item->set_product( wc_get_product( $i['variation'] ?: $i['product'] ) );
			$item->set_props( array( 'name' => $i['name'], 'quantity' => $i['qty'], 'variation' => $i['attrs'], 'subtotal' => $i['subtotal'], 'total' => $i['total'], 'taxes' => $i['taxes'] ) );
			$order->add_item( $item );
		}
		foreach ( $q['data']['ship'] as $s ) {
			$item = new \WC_Order_Item_Shipping();
			$item->set_props( array( 'method_title' => $s['label'], 'method_id' => $s['id'], 'instance_id' => $s['instance'], 'total' => $s['cost'], 'taxes' => array( 'total' => $s['taxes'] ) ) );
			$order->add_item( $item );
		}
		foreach ( $q['data']['fees'] as $f ) {
			$item = new \WC_Order_Item_Fee();
			$item->set_props( array( 'name' => $f['name'], 'amount' => $f['total'], 'total' => $f['total'], 'taxes' => array( 'total' => $f['taxes'] ) ) );
			$order->add_item( $item );
		}
		$user = get_userdata( $uid );
		$info = $org['info'];
		$c    = new \WC_Customer( $uid );
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$order->{"set_{$type}_company"}( $info['legal'] ?: $org['name'] );
			$order->{"set_{$type}_first_name"}( $user->first_name ?: $user->display_name );
			$order->{"set_{$type}_last_name"}( $user->last_name );
			$order->{"set_{$type}_address_1"}( $info['address'] ?: $c->{"get_{$type}_address_1"}() );
			$order->{"set_{$type}_postcode"}( $info['postcode'] ?: $c->{"get_{$type}_postcode"}() );
			$order->{"set_{$type}_city"}( $c->{"get_{$type}_city"}() ?: $c->get_billing_city() );
			$order->{"set_{$type}_state"}( $c->{"get_{$type}_state"}() ?: $c->get_billing_state() );
			$order->{"set_{$type}_country"}( WC()->countries->get_base_country() );
		}
		$order->set_billing_email( $user->user_email );
		$order->set_billing_phone( $info['phone'] ?: Customers::user_mobile( $uid ) );
		$order->update_meta_data( self::META, $q['id'] );
		$order->update_taxes();
		$order->calculate_totals( false );
		$order->save();
		$order->add_order_note( 'SmartDeal: پیش‌فاکتور ' . $q['number'] . ' سازمان «' . $org['name'] . '».' );
		self::set( $q['id'], array( 'order_id' => $order->get_id() ) );
		return $order;
	}

	/** @return string|\WP_Error address of the payment page */
	public static function pay_online( array $org, array $q, int $uid ) {
		if ( 'open' !== $q['state'] ) {
			return new \WP_Error( 'org', 'این پیش‌فاکتور آمادهٔ پرداخت نیست.' );
		}
		$order = self::order( $org, $q, $uid );
		return is_wp_error( $order ) ? $order : $order->get_checkout_payment_url();
	}

	/** Pay all of it from the organization's undivided credit. @return true|\WP_Error */
	public static function pay_credit( array $org, array $q, int $uid ) {
		global $wpdb;
		if ( 'open' !== $q['state'] ) {
			return new \WP_Error( 'org', 'این پیش‌فاکتور آمادهٔ پرداخت نیست.' );
		}
		$bad = array_filter( $q['data']['items'], static fn( $i ) => ! Orgs::allows( $org, (int) $i['product'] ) );
		if ( $bad ) {
			return new \WP_Error( 'org', 'اعتبار این سازمان برای این کالاها قابل استفاده نیست: ' . implode( '، ', array_column( $bad, 'name' ) ) );
		}
		if ( ! $wpdb->update( DB::t( 'org_quotes' ), array( 'status' => 'paying', 'updated_at' => Util::now() ), array( 'id' => $q['id'], 'status' => 'open' ) ) ) {
			return new \WP_Error( 'org', 'این پیش‌فاکتور هم‌زمان در حال پرداخت است.' );
		}
		$order = self::order( $org, $q, $uid );
		$ok    = is_wp_error( $order ) ? $order : Org_Credit::spend( $org, (float) $order->get_total(), $uid, 'پیش‌فاکتور ' . $q['number'] );
		if ( is_wp_error( $ok ) ) {
			self::set( $q['id'], array( 'status' => 'open' ) );
			return $ok;
		}
		// The credit now sits in the manager's wallet for a moment and pays the order like any wallet money,
		// so accounting, reports and refunds follow their usual path.
		$total = (float) $order->get_total();
		$fee   = new \WC_Order_Item_Fee();
		$fee->set_props( array( 'name' => 'پرداخت از اعتبار سازمان', 'amount' => -$total, 'total' => -$total, 'tax_status' => 'none' ) );
		$fee->update_meta_data( Wallet::META, 1 );
		$fee->update_meta_data( Wallet::CAPS, '' );
		$order->add_item( $fee );
		$order->update_meta_data( self::CREDIT, $org['id'] );
		$order->set_payment_method_title( 'اعتبار سازمان' );
		$order->calculate_totals( false );
		$order->save();
		try {
			Wallet::on_checkout( $order );
			$order->payment_complete();
		} catch ( \Throwable $e ) {
			$order->update_status( 'cancelled', 'SmartDeal: ' . $e->getMessage() );
			Org_Credit::unspend( $org, $total, $uid, 'برگشت پیش‌فاکتور ' . $q['number'] );
			self::set( $q['id'], array( 'status' => 'open', 'order_id' => 0 ) );
			return new \WP_Error( 'org', 'پرداخت انجام نشد و اعتبار برگشت. دوباره امتحان کنید.' );
		}
		return true;
	}

	/** Paid, or given up. */
	public static function on_order( $order_id ): void {
		$order = wc_get_order( $order_id );
		$id    = $order instanceof \WC_Order ? (int) $order->get_meta( self::META ) : 0;
		$q     = $id ? self::get( $id ) : null;
		if ( ! $q || $q['order_id'] !== $order->get_id() ) {
			return;
		}
		if ( $order->has_status( wc_get_is_paid_statuses() ) ) {
			if ( 'paid' !== $q['status'] ) {
				self::set( $id, array( 'status' => 'paid' ) );
				Orgs::log( $q['org_id'], 'quote_paid', $q['number'] );
			}
		} elseif ( $order->has_status( array( 'cancelled', 'trash' ) ) && in_array( $q['status'], array( 'open', 'paid' ), true ) ) {
			self::set( $id, array( 'status' => 'open', 'order_id' => 0 ) );
		} elseif ( $order->has_status( 'refunded' ) ) {
			self::set( $id, array( 'status' => 'void' ) );
		}
	}

	/** Refunded credit belongs to the organization, not to whoever clicked «pay». */
	public static function on_returned( $order_id, $amount ): void {
		$order = wc_get_order( (int) $order_id );
		$org   = $order instanceof \WC_Order ? Orgs::get( (int) $order->get_meta( self::CREDIT ) ) : null;
		if ( $org ) {
			Org_Credit::unspend( $org, (float) $amount, (int) $order->get_customer_id(), 'برگشت سفارش ' . $order->get_order_number() );
		}
	}

	/* ---------- the paper ---------- */

	private static function studio(): bool {
		return class_exists( '\\PersianInvoiceStudio\\Documents\\ManualDocuments' ) && defined( '\\PersianInvoiceStudio\\Documents\\DocumentType::PROFORMA' );
	}

	private static function document( array $org, array $q ): void {
		if ( ! self::studio() ) {
			return;
		}
		$items = array();
		$off   = 0.0;
		$tax   = 0.0;
		foreach ( $q['data']['items'] as $i ) {
			$items[] = array( 'name' => $i['name'], 'sku' => $i['sku'], 'quantity' => $i['qty'], 'price' => $i['subtotal'] / max( 0.001, $i['qty'] ) );
			$off    += $i['subtotal'] - $i['total'];
			$tax    += $i['tax'];
		}
		foreach ( $q['data']['fees'] as $f ) {
			if ( $f['total'] > 0 ) {
				$items[] = array( 'name' => $f['name'], 'quantity' => 1, 'price' => $f['total'] );
			} else {
				$off -= $f['total'];
			}
			$tax += array_sum( array_filter( $f['taxes'], 'is_numeric' ) );
		}
		foreach ( $q['data']['ship'] as $s ) {
			$tax += array_sum( $s['taxes'] );
		}
		if ( $tax > 0 ) { // Exact amount: rates can differ per product, so it is a line of its own.
			$items[] = array( 'name' => 'مالیات بر ارزش افزوده', 'quantity' => 1, 'price' => $tax );
		}
		$info = $org['info'];
		try {
			$doc = ( new \PersianInvoiceStudio\Documents\ManualDocuments() )->create(
				\PersianInvoiceStudio\Documents\DocumentType::PROFORMA,
				array(
					'customer'  => array( 'name' => $info['legal'] ?: $org['name'], 'phone' => $info['phone'], 'national_id' => $info['national_id'], 'economic_code' => $info['economic'], 'postcode' => $info['postcode'], 'address' => $info['address'] ),
					'items'     => $items,
					'discount'  => $off,
					'shipping'  => array_sum( array_column( $q['data']['ship'], 'cost' ) ),
					'notes'     => 'این قیمت‌ها تا ' . Util::date( Util::ts( $q['valid_until'] ) ) . ' اعتبار دارد.',
				),
				get_current_user_id()
			);
			self::set( $q['id'], array( 'doc_id' => (string) $doc['id'], 'number' => (string) $doc['number'] ) );
		} catch ( \Throwable $e ) {
			wc_get_logger()->warning( 'quote: ' . $e->getMessage(), array( 'source' => 'smartdeal' ) );
		}
	}

	/** Printable HTML from the invoice plugin, '' when it has none. The caller has checked access. */
	public static function studio_html( array $q ): string {
		if ( '' === $q['doc_id'] || ! self::studio() ) {
			return '';
		}
		try {
			$manual = ( new \PersianInvoiceStudio\Documents\ManualDocuments() )->find( $q['doc_id'] );
			if ( ! $manual ) {
				return '';
			}
			$template = ( new \PersianInvoiceStudio\Templates\TemplateRepository() )->default_for( \PersianInvoiceStudio\Documents\DocumentType::PROFORMA );
			return ( new \PersianInvoiceStudio\Documents\DocumentRenderer() )->render( ( new \PersianInvoiceStudio\Documents\ManualContextFactory() )->build( $manual ), $template['definition'] ?? null, array( 'toolbar' => true ) );
		} catch ( \Throwable $e ) {
			wc_get_logger()->warning( 'quote print: ' . $e->getMessage(), array( 'source' => 'smartdeal' ) );
			return '';
		}
	}

	/* ---------- the shop's cart ---------- */

	private static function markup(): string {
		$uid = get_current_user_id();
		$org = $uid && WC()->cart && ! WC()->cart->is_empty() ? self::org_of( $uid ) : null;
		if ( ! $org ) {
			return '';
		}
		return '<form method="post" class="smartdeal-quote"><input type="hidden" name="smartdeal_quote" value="1">' . wp_nonce_field( 'smartdeal_quote', '_sdq', true, false ) . '<button class="button">پیش‌فاکتور برای ' . esc_html( $org['name'] ) . '</button><small>' . ( WC()->cart->get_applied_coupons() ? 'کد تخفیف شخصی در پیش‌فاکتور حساب نمی‌شود.' : 'قیمت‌ها ' . Util::num( max( 1, (int) Util::get( 'quote_days' ) ) ) . ' روز نگه داشته می‌شود.' ) . '</small></form>';
	}

	public static function button(): void {
		echo self::markup(); // phpcs:ignore -- escaped above.
	}

	public static function block( $html, $block ) {
		return 'woocommerce/cart' === ( $block['blockName'] ?? '' ) && ! is_admin() ? $html . self::markup() : $html;
	}

	public static function handle(): void {
		if ( empty( $_POST['smartdeal_quote'] ) || ! is_user_logged_in() || ! wp_verify_nonce( sanitize_key( $_POST['_sdq'] ?? '' ), 'smartdeal_quote' ) ) {
			return;
		}
		$uid = get_current_user_id();
		$org = self::org_of( $uid );
		$id  = $org ? self::create( $org, $uid ) : new \WP_Error( 'org', 'این حساب به سازمانی وصل نیست.' );
		if ( is_wp_error( $id ) ) {
			wc_add_notice( $id->get_error_message(), 'error' );
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}
		WC()->cart->empty_cart();
		if ( Orgs::of_manager( $uid ) ) {
			wp_safe_redirect( Org_Panel::url( $org, 'quote', array( 'id' => $id ) ) );
			exit;
		}
		wc_add_notice( 'درخواست شما برای مدیر «' . $org['name'] . '» فرستاده شد. بعد از تأیید او، پیش‌فاکتور صادر می‌شود.' );
		wp_safe_redirect( wc_get_cart_url() );
		exit;
	}
}
