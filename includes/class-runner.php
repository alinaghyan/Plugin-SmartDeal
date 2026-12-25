<?php
/**
 * Automation: decides who gets which code and when. Runs on Action Scheduler.
 *
 * Nothing here can hand the same person the same offer twice: every issue has a unique key in the
 * database, so repeated or overlapping cron runs are harmless.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Runner {
	public const GROUP = 'smartdeal';
	private const BATCH = 50;

	public static function init(): void {
		add_action( 'smartdeal_tick', array( self::class, 'tick' ) );
		add_action( 'smartdeal_wake', array( self::class, 'tick' ) );
		add_action( 'smartdeal_batch', array( self::class, 'batch' ), 10, 3 );
		add_action( 'smartdeal_delayed', array( self::class, 'delayed' ), 10, 3 );
		add_action( 'smartdeal_bulk', array( self::class, 'bulk' ), 10, 2 );
		add_action( 'action_scheduler_init', array( self::class, 'ensure_tick' ) );
		add_action( 'user_register', array( self::class, 'on_register' ), 60 );
		add_action( 'woocommerce_order_status_completed', array( self::class, 'on_completed' ), 40 );
	}

	public static function ensure_tick(): void {
		if ( get_transient( 'smartdeal_tick_ok' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( 'smartdeal_tick', array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + 30, 5 * MINUTE_IN_SECONDS, 'smartdeal_tick', array(), self::GROUP, true );
		}
		set_transient( 'smartdeal_tick_ok', 1, HOUR_IN_SECONDS );
	}

	public static function wake(): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'smartdeal_wake', array(), self::GROUP, true );
		}
	}

	/* ---------- clock ---------- */

	public static function tick(): void {
		global $wpdb;
		$t   = DB::t( 'campaigns' );
		$now = Util::now();
		update_option( 'smartdeal_last_tick', time(), false );

		foreach ( $wpdb->get_results( "SELECT * FROM $t WHERE status = 'active'", ARRAY_A ) as $row ) { // phpcs:ignore
			$c = Campaigns::hydrate( $row );
			if ( $c['config']['schedule']['end'] && $c['config']['schedule']['end'] <= time() ) {
				Campaigns::set_status( $c['id'], 'finished', 'تاریخ پایان رسید' );
				continue;
			}
			if ( ! $c['next_run'] || $c['next_run'] > $now ) {
				continue;
			}
			$due  = Util::ts( $c['next_run'] );
			$next = Campaigns::next_run( $c, $due );
			// Only one process can move next_run forward, so a run starts exactly once.
			$won = $wpdb->query( $wpdb->prepare( "UPDATE $t SET next_run = " . ( $next ? "'" . Util::gmt( $next ) . "'" : 'NULL' ) . ', last_run = %s WHERE id = %d AND next_run = %s', $now, $c['id'], $c['next_run'] ) ); // phpcs:ignore
			if ( $won ) {
				Campaigns::flush( $c['id'] );
				if ( 'shared' === $c['config']['coupon']['mode'] ) {
					Coupons::sync_shared( Campaigns::get( $c['id'] ) );
				}
				DB::log( 'campaign', $c['id'], 'run' );
				as_enqueue_async_action( 'smartdeal_batch', array( $c['id'], 'r' . $due, 0 ), self::GROUP );
			}
		}
		Org_Auto::run();
		Rewards::pay_due();
		Gifts::kick();
		Carts::scan();
		Messages::kick();
		if ( ! get_transient( 'smartdeal_daily' ) ) {
			set_transient( 'smartdeal_daily', 1, DAY_IN_SECONDS );
			Coupons::cleanup();
			Carts::cleanup();
			Points::expire();
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . DB::t( 'log' ) . ' WHERE created_at < %s', Util::now( -YEAR_IN_SECONDS ) ) ); // phpcs:ignore
		}
		Messages::check_delivery();
	}

	/* ---------- audience runs ---------- */

	/** SQL limits that belong to the campaign kind. */
	public static function kind_sql( array $c ): string {
		global $wpdb;
		$trig = $c['config']['trig'];
		if ( 'birthday' === $c['kind'] ) {
			return 'c.birth_md IN (' . implode( ',', array_keys( self::birthdays( (int) $trig['days_before'] ) ) ) . ')';
		}
		if ( 'segment' === $c['kind'] ) {
			$since = $trig['cooldown'] ? $wpdb->prepare( ' AND i.created_at > %s', Util::now( -DAY_IN_SECONDS * $trig['cooldown'] ) ) : '';
			return $wpdb->prepare( 'NOT EXISTS (SELECT 1 FROM ' . DB::t( 'issues' ) . " i WHERE i.campaign_id = %d AND ((c.mobile <> '' AND i.mobile = c.mobile) OR (c.user_id > 0 AND i.user_id = c.user_id) OR (c.mobile = '' AND c.email <> '' AND i.email = c.email))", $c['id'] ) . $since . ')'; // phpcs:ignore
		}
		return '';
	}

	/** Birthdays from today to N days ahead: md => [timestamp, Jalali year]. */
	private static function birthdays( int $before ): array {
		$out = array();
		for ( $i = 0; $i <= $before; $i++ ) {
			$ts            = Util::day( time(), $i );
			[ $y, $m, $d ] = Jalali::parts( $ts );
			$out[ $m * 100 + $d ] = array( $ts, $y );
			if ( 12 === $m && 29 === $d && 29 === Jalali::days_in_month( $y, 12 ) ) {
				$out[1230] = array( $ts, $y ); // Born on 30 Esfand, common year.
			}
		}
		return $out;
	}

	public static function audience( array $c ): array {
		$a = $c['config']['audience'];
		if ( in_array( $c['kind'], array( 'birthday', 'segment' ), true ) && 'lists' === $a['mode'] ) {
			$a['mode']   = 'both'; // These kinds always read the customer table.
			$a['groups'] = array();
		}
		return $a;
	}

	/** Run a one-off campaign again under the key of its last run, so only newcomers are new. */
	public static function send_rest( int $id ): void {
		global $wpdb;
		$key = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT dedupe FROM ' . DB::t( 'issues' ) . " WHERE campaign_id = %d AND dedupe LIKE %s ORDER BY id DESC LIMIT 1", $id, 'c' . $id . '|r%' ) ); // phpcs:ignore
		$run = explode( '|', $key )[1] ?? 'r' . time();
		DB::log( 'campaign', $id, 'run', 'افراد جدید' );
		as_enqueue_async_action( 'smartdeal_batch', array( $id, $run, 0 ), self::GROUP );
	}

	public static function batch( $id, $run, $cursor ): void {
		$c = Campaigns::get( (int) $id );
		if ( ! $c || ! ( 'active' === $c['status'] || ( 'once' === $c['kind'] && 'finished' === $c['status'] ) ) ) {
			return;
		}
		if ( 'refill' === $c['kind'] ) {
			Refill::run( $c );
			Messages::kick();
			return;
		}
		[ $people, $next ] = Segments::page( self::audience( $c ), (int) $cursor, self::BATCH, self::kind_sql( $c ) );
		$bdays             = 'birthday' === $c['kind'] ? self::birthdays( (int) $c['config']['trig']['days_before'] ) : array();
		foreach ( $people as $p ) {
			$suffix  = (string) $run;
			$expires = 0;
			if ( $bdays ) {
				$b = $bdays[ (int) $p['birth_md'] ] ?? null;
				if ( ! $b ) {
					continue;
				}
				$suffix  = 'y' . $b[1];
				$expires = $c['config']['coupon']['valid_days'] ? Util::day( $b[0], $c['config']['coupon']['valid_days'] + 1 ) - 60 : 0;
			} elseif ( 'segment' === $c['kind'] ) {
				$suffix = $c['config']['trig']['cooldown'] ? 'd' . Util::raw_date( 'Ymd', time() ) : 'once';
			}
			if ( 'full' === self::issue( $c, $p, $suffix, array( 'expires' => $expires ) )['state'] ) {
				return;
			}
		}
		if ( $next ) {
			as_enqueue_async_action( 'smartdeal_batch', array( $c['id'], $run, $next ), self::GROUP );
		} elseif ( 'once' === $c['kind'] && ! $c['next_run'] && 'active' === $c['status'] ) {
			Campaigns::set_status( $c['id'], 'finished', 'ارسال به همهٔ مخاطبان صف شد' );
		}
		Messages::kick();
	}

	/* ---------- issuing ---------- */

	/**
	 * Give one person this campaign's code and queue the messages.
	 *
	 * @param array $opt expires (ts), context, contactless (bool: no message channel required), instant (bool: ignore quiet hours).
	 * @return array{state:string,issue?:array} state: new|exists|unreachable|optout|full|error.
	 */
	public static function issue( array $c, array $person, string $suffix, array $opt = array() ): array {
		global $wpdb;
		$t      = DB::t( 'issues' );
		$cfg    = $c['config'];
		$person = array_merge( array( 'user_id' => 0, 'mobile' => '', 'email' => '', 'first_name' => '', 'last_name' => '' ), $person );
		$key    = Customers::key( $person );
		if ( '' === $key ) {
			return array( 'state' => 'unreachable' );
		}
		if ( empty( $opt['trusted'] ) && Abuse::blocked( $person ) ) {
			return array( 'state' => 'blocked' );
		}
		$sms   = $cfg['sms']['on'] && '' !== $person['mobile'];
		$email = $cfg['email']['on'] && '' !== $person['email'];
		if ( ! $sms && ! $email && empty( $opt['contactless'] ) ) {
			return array( 'state' => 'unreachable' );
		}
		if ( empty( $opt['contactless'] ) && ! Messages::allowed( $person ) ) {
			return array( 'state' => 'optout' );
		}
		$dedupe = substr( 'c' . $c['id'] . '|' . $suffix . '|' . $key, 0, 190 );
		$have   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE dedupe = %s", $dedupe ), ARRAY_A );
		$stale  = $have && 'pending' === $have['status'] && Util::ts( $have['created_at'] ) < time() - 10 * MINUTE_IN_SECONDS;
		if ( $have && ! $stale ) {
			return array( 'state' => 'exists', 'issue' => $have );
		}
		$max = (int) $cfg['coupon']['max_codes'];
		if ( ! $have && $max && (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE campaign_id = %d AND status <> 'control'", $c['id'] ) ) >= $max ) {
			if ( 'active' === $c['status'] && 'public' !== $c['kind'] ) {
				Campaigns::set_status( $c['id'], 'finished', 'سقف تعداد کد پر شد' ); // Codes already given stay valid.
			}
			return array( 'state' => 'full' );
		}
		if ( $stale ) {
			// A crashed attempt: whoever refreshes the timestamp first finishes it.
			if ( ! $wpdb->update( $t, array( 'created_at' => Util::now() ), array( 'id' => $have['id'], 'created_at' => $have['created_at'], 'status' => 'pending' ) ) ) {
				return array( 'state' => 'exists', 'issue' => $have );
			}
			$issue_id = (int) $have['id'];
		} else {
			$cols = array(
				'campaign_id' => $c['id'],
				'dedupe'      => $dedupe,
				'user_id'     => (int) $person['user_id'],
				'mobile'      => $person['mobile'],
				'email'       => $person['email'],
				'first_name'  => $person['first_name'],
				'last_name'   => $person['last_name'],
				'context'     => substr( (string) ( $opt['context'] ?? '' ), 0, 190 ),
				'created_at'  => Util::now(),
			);
			$ok   = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $t (" . implode( ',', array_keys( $cols ) ) . ') VALUES (' . implode( ',', array_fill( 0, count( $cols ), '%s' ) ) . ')', array_values( $cols ) ) ); // phpcs:ignore
			if ( ! $ok ) {
				$have = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE dedupe = %s", $dedupe ), ARRAY_A );
				return $have ? array( 'state' => 'exists', 'issue' => $have ) : array( 'state' => 'error' );
			}
			$issue_id = (int) $wpdb->insert_id;
		}
		if ( empty( $opt['contactless'] ) && Lift::control( $c, $key ) ) { // Measured, not messaged.
			$wpdb->update( $t, array( 'status' => 'control' ), array( 'id' => $issue_id ) );
			return array( 'state' => 'control' );
		}
		$credit = 'credit' === $cfg['coupon']['type'] ? ( (float) ( $person['amount'] ?? 0 ) ?: (float) $cfg['coupon']['amount'] ) : 0.0;
		$coupon_id = 0;
		$code      = '';
		$expires   = 0;
		if ( 'unique' === $cfg['coupon']['mode'] ) {
			$days    = (int) $cfg['coupon']['valid_days'];
			$expires = (int) ( $opt['expires'] ?? 0 ) ?: ( $days ? Util::day( time(), $days + 1 ) - 60 : 0 );
			$end     = (int) $cfg['schedule']['end'];
			$expires = $end && ! $days ? $end : $expires;
			$coupon    = Coupons::create_unique( $c, $person, $issue_id, $expires, $credit );
			$coupon_id = $coupon->get_id();
			$code      = strtoupper( $coupon->get_code() );
		} elseif ( 'shared' === $cfg['coupon']['mode'] ) {
			$coupon_id = $c['coupon_id'] ?: Coupons::sync_shared( $c );
			$coupon    = new \WC_Coupon( $coupon_id );
			$code      = strtoupper( $coupon->get_code() );
			$expires   = $coupon->get_date_expires() ? $coupon->get_date_expires()->getTimestamp() : 0;
		}
		$wpdb->update( $t, array( 'credit' => $credit, 'coupon_id' => $coupon_id, 'code' => $code, 'status' => 'issued', 'expires_at' => $expires ? Util::gmt( $expires ) : null ), array( 'id' => $issue_id ) );
		if ( $sms ) {
			Messages::enqueue( $c['id'], $issue_id, 'sms', $person['mobile'], ! empty( $opt['instant'] ) );
		}
		if ( $email ) {
			Messages::enqueue( $c['id'], $issue_id, 'email', $person['email'], true );
		}
		return array( 'state' => 'new', 'issue' => $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $issue_id ), ARRAY_A ) );
	}

	/** Was this person given a code of the campaign during the cooldown? */
	public static function in_cooldown( array $c, array $p ): bool {
		global $wpdb;
		$days = (int) $c['config']['trig']['cooldown'];
		if ( ! $days ) {
			return false;
		}
		$or = array();
		foreach ( array( 'mobile', 'user_id', 'email' ) as $k ) {
			if ( ! empty( $p[ $k ] ) ) {
				$or[] = $wpdb->prepare( "$k = %s", $p[ $k ] ); // phpcs:ignore
			}
		}
		return $or && (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . DB::t( 'issues' ) . ' WHERE campaign_id = %d AND created_at > %s AND (', $c['id'], Util::now( -DAY_IN_SECONDS * $days ) ) . implode( ' OR ', $or ) . ') LIMIT 1' ); // phpcs:ignore
	}

	/* ---------- event triggers ---------- */

	public static function on_register( $user_id ): void {
		if ( Accounts::$busy || user_can( (int) $user_id, 'edit_posts' ) ) {
			return;
		}
		foreach ( Campaigns::live( 'welcome' ) as $c ) {
			// At least a minute, so the mobile saved right after registration is there.
			as_schedule_single_action( time() + max( 1, (int) $c['config']['trig']['delay'] ) * MINUTE_IN_SECONDS, 'smartdeal_delayed', array( $c['id'], 'welcome', (int) $user_id ), self::GROUP );
		}
	}

	public static function on_completed( $order_id ): void {
		if ( Orgs::is_money_order( wc_get_order( $order_id ) ) ) {
			return;
		}
		foreach ( Campaigns::live( 'purchase' ) as $c ) {
			$args = array( $c['id'], 'purchase', (int) $order_id );
			if ( ! as_has_scheduled_action( 'smartdeal_delayed', $args, self::GROUP ) ) {
				as_schedule_single_action( time() + max( 1, (int) $c['config']['trig']['delay'] ) * MINUTE_IN_SECONDS, 'smartdeal_delayed', $args, self::GROUP );
			}
		}
	}

	public static function delayed( $campaign_id, $what, $object_id ): void {
		$c = Campaigns::get( (int) $campaign_id );
		if ( ! $c || 'active' !== $c['status'] || ! Campaigns::in_dates( $c ) ) {
			return;
		}
		if ( 'welcome' === $what ) {
			Customers::sync_user( (int) $object_id );
			$p = Customers::person( (int) $object_id );
			if ( $p && Segments::matches( $c['config']['audience'], $p ) ) {
				self::issue( $c, $p, 'once' );
			}
		} elseif ( 'purchase' === $what ) {
			$order = wc_get_order( (int) $object_id );
			if ( ! $order instanceof \WC_Order || ! $order->has_status( 'completed' ) || Wallet::gross( $order ) < (float) $c['config']['trig']['min_order'] ) {
				return;
			}
			$p = self::order_person( $order );
			if ( ! self::in_cooldown( $c, $p ) && Segments::matches( $c['config']['audience'], $p ) ) {
				self::issue( $c, $p, 'o' . $order->get_id() );
			}
		}
		Messages::kick();
	}

	public static function order_person( \WC_Order $order ): array {
		$uid = (int) $order->get_customer_id();
		$p   = $uid ? Customers::person( $uid ) : array();
		return array(
			'user_id'    => $uid,
			'mobile'     => Util::mobile( $order->get_billing_phone() ) ?: ( $p['mobile'] ?? '' ),
			'email'      => Util::email( $order->get_billing_email() ) ?: ( $p['email'] ?? '' ),
			'first_name' => $order->get_billing_first_name() ?: ( $p['first_name'] ?? '' ),
			'last_name'  => $order->get_billing_last_name() ?: ( $p['last_name'] ?? '' ),
		);
	}

	/* ---------- bulk codes ---------- */

	public static function start_bulk( int $campaign_id, int $count ): void {
		as_enqueue_async_action( 'smartdeal_bulk', array( $campaign_id, min( 20000, max( 1, $count ) ) ), self::GROUP );
	}

	public static function bulk( $campaign_id, $left ): void {
		$c = Campaigns::get( (int) $campaign_id );
		if ( ! $c || 'active' !== $c['status'] ) {
			return;
		}
		$n = min( 100, (int) $left );
		for ( $i = 0; $i < $n; $i++ ) {
			$r = self::issue( $c, array( 'visitor' => wp_generate_uuid4() ), 'bulk', array( 'contactless' => true, 'context' => 'bulk' ) );
			if ( 'full' === $r['state'] ) {
				return;
			}
		}
		if ( $left > $n ) {
			as_enqueue_async_action( 'smartdeal_bulk', array( (int) $campaign_id, (int) $left - $n ), self::GROUP );
		}
	}
}
