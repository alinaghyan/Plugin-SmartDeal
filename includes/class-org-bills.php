<?php
/**
 * Monthly statement of an organization: what its staff spent, and what it has to pay the shop
 * (credit taken on account and purchases from salary). Numbered and printed by the MaliDev invoice
 * plugin when that is active.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Org_Bills {
	public const STATUS = array( 'open' => 'پرداخت‌نشده', 'paid' => 'پرداخت شد', 'void' => 'باطل', 'none' => 'بدون بدهی' );
	private const DOC   = 'org_statement';

	public static function init(): void {
		add_action( 'smartdeal_tick', array( self::class, 'monthly' ), 20 );
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'org_bills' ) . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore
		return $r ? self::hydrate( $r ) : null;
	}

	private static function hydrate( array $r ): array {
		$r['data']  = (array) json_decode( (string) $r['data'], true );
		$r['total'] = (float) $r['credit_amount'] + (float) $r['salary_amount'];
		$r['late']  = 'open' === $r['status'] && $r['due_at'] && Util::ts( $r['due_at'] ) < time();
		return $r;
	}

	/** @return array[] */
	public static function all( int $org ): array {
		global $wpdb;
		return array_map( array( self::class, 'hydrate' ), (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'org_bills' ) . ' WHERE org_id = %d ORDER BY id DESC LIMIT 240', $org ), ARRAY_A ) ); // phpcs:ignore
	}

	public static function unpaid( int $org ): float {
		global $wpdb;
		return (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(credit_amount + salary_amount),0) FROM ' . DB::t( 'org_bills' ) . " WHERE org_id = %d AND status = 'open'", $org ) ); // phpcs:ignore
	}

	public static function overdue( int $org ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . DB::t( 'org_bills' ) . " WHERE org_id = %d AND status = 'open' AND due_at < %s LIMIT 1", $org, Util::now() ) ); // phpcs:ignore
	}

	/** What a statement for this month would say now. */
	public static function draft( array $org, string $period ): array {
		[ $from, $to ] = Orgs::bounds( $period );
		$people        = array();
		foreach ( Orgs::members( $org ) as $m ) {
			$people[ $m['mobile'] ] = array( 'name' => Orgs::name( $m ), 'code' => $m['code'], 'dept' => $m['dept'], 'used' => 0.0, 'orders' => 0, 'salary' => 0.0 );
		}
		foreach ( Orgs::managers( $org['id'] ) as $u ) { // Paid pre-invoices are booked on the manager.
			$people[ Customers::user_mobile( $u->ID ) ] ??= array( 'name' => $u->display_name, 'code' => '', 'dept' => 'مدیر سازمان', 'used' => 0.0, 'orders' => 0, 'salary' => 0.0 );
		}
		$blank = array( 'name' => 'خارج‌شده از فهرست', 'code' => '', 'dept' => '', 'used' => 0.0, 'orders' => 0, 'salary' => 0.0 );
		foreach ( Org_Credit::uses( $org, $from, $to ) as $u ) {
			$people[ $u['mobile'] ]           ??= $blank;
			$people[ $u['mobile'] ]['used']    += $u['amount'];
			$people[ $u['mobile'] ]['orders']  += $u['amount'] > 0 ? 1 : 0;
		}
		$dues = array();
		foreach ( Org_Salary::dues( $org['id'], "d.status = 'open' AND d.period <= '" . esc_sql( $period ) . "'" ) as $d ) {
			$people[ $d['mobile'] ]           ??= $blank;
			$people[ $d['mobile'] ]['salary']  += (float) $d['amount'];
			$dues[]                             = (int) $d['id'];
		}
		$people = array_filter( $people, static fn( $p ) => abs( $p['used'] ) > 0.009 || abs( $p['salary'] ) > 0.009 || $p['orders'] );
		$salary = array_sum( array_column( $people, 'salary' ) );
		$credit = Org_Credit::billable( $org, $to );
		return array(
			'people' => $people,
			'used'   => array_sum( array_column( $people, 'used' ) ),
			'credit' => $credit,
			'salary' => $salary,
			'dues'   => $dues,
			'bought' => Org_Credit::sum( $org['id'], "'buy','cash','gift','account','refund'", $from, $to ),
			'given'  => -Org_Credit::sum( $org['id'], "'give','take'", $from, $to ),
			'left'   => Org_Credit::balance( $org['id'] ),
			'mode'   => $org['config']['billing'],
			'info'   => $org['info'] + array( 'name' => $org['name'] ),
		);
	}

	/** @return int|\WP_Error */
	public static function issue( array $org, string $period ) {
		if ( ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $period ) || $period > Orgs::period() ) {
			return new \WP_Error( 'org', 'ماه درست نیست.' );
		}
		Org_Credit::forget();
		$id = Org_Credit::locked(
			$org['id'],
			static function () use ( $org, $period ) {
				global $wpdb;
				$d = self::draft( $org, $period );
				if ( ! $d['people'] && abs( $d['credit'] ) < 0.01 ) {
					return new \WP_Error( 'org', 'در این ماه مصرف یا بدهی‌ای نبوده است.' );
				}
				$dues = $d['dues'];
				unset( $d['dues'] );
				if ( $d['credit'] + $d['salary'] < -0.009 ) { // The shop owes them: it waits for the next bill.
					$dues        = array();
					$d['salary'] = 0.0;
					$d['credit'] = 0.0;
				}
				$total = $d['credit'] + $d['salary'];
				$ok    = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . DB::t( 'org_bills' ) . ' (org_id, period, slot, data, credit_amount, salary_amount, status, due_at, created_at) VALUES (%d, %s, 0, %s, %f, %f, %s, %s, %s)', $org['id'], $period, wp_json_encode( $d, JSON_UNESCAPED_UNICODE ), $d['credit'], $d['salary'], $total > 0.009 ? 'open' : 'none', Util::gmt( Util::day( time(), (int) $org['config']['due_days'] + 1 ) - 1 ), Util::now() ) ); // phpcs:ignore
				if ( ! $ok ) {
					return new \WP_Error( 'org', 'صورت‌حساب این ماه قبلاً صادر شده است.' );
				}
				$id = (int) $wpdb->insert_id;
				$wpdb->update( DB::t( 'org_bills' ), array( 'number' => 'ORG-' . str_replace( '-', '', $period ) . '-' . $id ), array( 'id' => $id ) );
				if ( $dues ) {
					$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB::t( 'org_dues' ) . " SET status = 'billed', bill_id = %d WHERE status = 'open' AND id IN (" . implode( ',', $dues ) . ')', $id ) ); // phpcs:ignore
				}
				return $id;
			}
		) ?? new \WP_Error( 'org', 'دوباره امتحان کنید.' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		self::document( $org, $id );
		$b = self::get( $id );
		Orgs::event( $org, 'bill-' . $id, 'bill', $b['total'], array( 'credit' => (float) $b['credit_amount'], 'salary' => (float) $b['salary_amount'], 'number' => $b['number'] ) );
		Orgs::log( $org['id'], 'bill', $b['number'] . '، ' . Util::price( $b['total'] ) );
		self::tell_managers( $org, 'bills', 'صورت‌حساب ' . Orgs::period_label( $period ) . ' صادر شد. ' . ( $b['total'] > 0 ? 'مبلغ قابل پرداخت: ' . Util::price( $b['total'] ) : 'بدهی ندارید.' ) );
		return $id;
	}

	/** Previous month, once, for every organization that wants it. */
	public static function monthly(): void {
		global $wpdb;
		$period = Orgs::period( null, -1 );
		if ( ! Orgs::on() || get_transient( 'smartdeal_bills_' . $period ) ) {
			return;
		}
		$to = Orgs::bounds( $period )[1];
		foreach ( Orgs::all() as $org ) {
			if ( ! $org['config']['auto_bill'] || Util::ts( $org['created_at'] ) >= $to || $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . DB::t( 'org_bills' ) . ' WHERE org_id = %d AND period = %s LIMIT 1', $org['id'], $period ) ) ) { // phpcs:ignore
				continue;
			}
			self::issue( $org, $period );
		}
		set_transient( 'smartdeal_bills_' . $period, 1, 6 * HOUR_IN_SECONDS );
	}

	/** @param float|null $amount What arrived; less than the bill leaves it open. */
	public static function paid( int $id, string $note, int $order = 0, ?float $amount = null ): bool {
		global $wpdb;
		$b = self::get( $id );
		if ( ! $b || ( null !== $amount && $amount < $b['total'] - 0.01 ) || ! $wpdb->update( DB::t( 'org_bills' ), array( 'status' => 'paid', 'paid_at' => Util::now(), 'paid_note' => mb_substr( $note, 0, 180 ), 'order_id' => $order ), array( 'id' => $id, 'status' => 'open' ) ) ) {
			return false;
		}
		$wpdb->update( DB::t( 'org_dues' ), array( 'status' => 'paid' ), array( 'bill_id' => $id, 'status' => 'billed' ) );
		$org = Orgs::get( (int) $b['org_id'] );
		Orgs::event( $org, 'paid-' . $id, 'payment', $b['total'], array( 'number' => $b['number'], 'order_id' => $order ) );
		Orgs::log( $org['id'], 'bill_paid', $b['number'] );
		return true;
	}

	/** Only an unpaid statement can be cancelled; its items return to the next one. */
	public static function void( int $id ): bool {
		global $wpdb;
		$b = self::get( $id );
		if ( ! $b || ! in_array( $b['status'], array( 'open', 'none' ), true ) || ! $wpdb->query( $wpdb->prepare( 'UPDATE ' . DB::t( 'org_bills' ) . " SET status = 'void', slot = id WHERE id = %d AND status IN ('open','none')", $id ) ) ) { // phpcs:ignore
			return false;
		}
		$wpdb->update( DB::t( 'org_dues' ), array( 'status' => 'open', 'bill_id' => 0 ), array( 'bill_id' => $id, 'status' => 'billed' ) );
		$org = Orgs::get( (int) $b['org_id'] );
		Orgs::event( $org, 'bill-void-' . $id, 'bill', -$b['total'], array( 'credit' => -(float) $b['credit_amount'], 'salary' => -(float) $b['salary_amount'], 'number' => $b['number'] ) );
		Orgs::log( $org['id'], 'bill_void', $b['number'] );
		if ( '' !== $b['doc_id'] && self::studio() ) {
			try {
				( new \PersianInvoiceStudio\Documents\ManualDocuments() )->void( $b['doc_id'], get_current_user_id() );
			} catch ( \Throwable $e ) {
				wc_get_logger()->warning( 'statement void: ' . $e->getMessage(), array( 'source' => 'smartdeal' ) );
			}
		}
		return true;
	}

	/* ---------- the paper ---------- */

	/** Invoice plugin 0.9.7+ knows organization statements. */
	private static function studio(): bool {
		return class_exists( '\\PersianInvoiceStudio\\Documents\\ManualDocuments' ) && defined( '\\PersianInvoiceStudio\\Documents\\DocumentType::ORG_STATEMENT' );
	}

	private static function document( array $org, int $id ): void {
		global $wpdb;
		$b = self::get( $id );
		if ( ! self::studio() ) {
			return;
		}
		$label = Orgs::period_label( $b['period'] );
		$items = array();
		if ( abs( (float) $b['credit_amount'] ) > 0.009 ) {
			$items[] = array( 'name' => ( 'use' === $b['data']['mode'] ? 'اعتبار مصرف‌شدهٔ کارکنان تا پایان ' : 'اعتبار خریداری‌شده به حساب تا پایان ' ) . $label, 'quantity' => 1, 'price' => (float) $b['credit_amount'] );
		}
		if ( abs( (float) $b['salary_amount'] ) > 0.009 ) {
			$items[] = array( 'name' => 'اقساط خرید کارکنان (کسر از حقوق) ' . $label, 'quantity' => 1, 'price' => (float) $b['salary_amount'] );
		}
		if ( ! $items || min( array_column( $items, 'price' ) ) < 0 ) {
			return; // Nothing to pay, or a correction an invoice line cannot show: our own page prints it.
		}
		try {
			$doc = ( new \PersianInvoiceStudio\Documents\ManualDocuments() )->create(
				self::DOC,
				array(
					'customer' => array( 'name' => $org['info']['legal'] ?: $org['name'], 'phone' => $org['info']['phone'], 'national_id' => $org['info']['national_id'], 'economic_code' => $org['info']['economic'], 'postcode' => $org['info']['postcode'], 'address' => $org['info']['address'] ),
					'items'    => $items,
					'notes'    => 'مصرف کارکنان در ' . $label . ': ' . Util::price( $b['data']['used'] ) . ' (' . Util::num( count( $b['data']['people'] ) ) . ' نفر). مهلت پرداخت: ' . Util::date( Util::ts( $b['due_at'] ) ),
				),
				get_current_user_id()
			);
			$wpdb->update( DB::t( 'org_bills' ), array( 'doc_id' => (string) $doc['id'], 'number' => (string) $doc['number'] ), array( 'id' => $id ) );
		} catch ( \Throwable $e ) {
			wc_get_logger()->warning( 'statement: ' . $e->getMessage(), array( 'source' => 'smartdeal' ) );
		}
	}

	/** Printable HTML from the invoice plugin, '' when it has none. The caller has checked access. */
	public static function studio_html( array $b ): string {
		if ( '' === $b['doc_id'] || ! self::studio() ) {
			return '';
		}
		try {
			$manual = ( new \PersianInvoiceStudio\Documents\ManualDocuments() )->find( $b['doc_id'] );
			if ( ! $manual ) {
				return '';
			}
			$template = ( new \PersianInvoiceStudio\Templates\TemplateRepository() )->default_for( self::DOC );
			return ( new \PersianInvoiceStudio\Documents\DocumentRenderer() )->render( ( new \PersianInvoiceStudio\Documents\ManualContextFactory() )->build( $manual ), $template['definition'] ?? null, array( 'toolbar' => true ) );
		} catch ( \Throwable $e ) {
			wc_get_logger()->warning( 'statement print: ' . $e->getMessage(), array( 'source' => 'smartdeal' ) );
			return '';
		}
	}

	/** SMS (or email) to the managers who can act on it. */
	public static function tell_managers( array $org, string $perm, string $text ): void {
		foreach ( Orgs::managers( $org['id'] ) as $u ) {
			if ( ! Orgs::can( $org, $perm, $u->ID ) ) {
				continue;
			}
			$mobile = Customers::verified_mobile( $u->ID );
			$full   = html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) . ': ' . $text . "\n" . Org_Panel::url( $org );
			if ( '' !== $mobile && Sms::ready() && ! is_wp_error( Sms::text( $mobile, $full ) ) ) {
				continue;
			}
			if ( Util::email( $u->user_email ) ) {
				wp_mail( $u->user_email, 'پنل سازمانی ' . $org['name'], $full );
			}
		}
	}
}
