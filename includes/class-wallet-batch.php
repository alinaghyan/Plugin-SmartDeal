<?php
/**
 * Charging and deducting wallets, for one person or a whole group. The people and amounts are fixed when
 * the shop confirms; the work then runs in the background, and running it twice changes nothing.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Wallet_Batch {
	public const HOOK    = 'smartdeal_wallet';
	public const SMS     = 'smartdeal_wallet_sms';
	public const OPS     = array( 'add' => 'شارژ (اضافه کردن)', 'sub' => 'کسر (کم کردن)', 'set' => 'رساندن موجودی به مبلغ مشخص' );
	public const SOURCES = array( 'gift' => 'هدیهٔ فروشگاه', 'company' => 'به حساب شرکت یا سازمان', 'paid' => 'پول آن دریافت شده' );
	private const CHUNK  = 40;

	public static function init(): void {
		add_action( self::HOOK, array( self::class, 'process' ) );
		add_action( self::SMS, array( self::class, 'notify' ) );
	}

	/**
	 * Clean the posted form.
	 *
	 * @return array|\WP_Error
	 */
	public static function sanitize( array $in ) {
		$g = static fn( string $k ): string => sanitize_text_field( is_scalar( $in[ $k ] ?? '' ) ? (string) ( $in[ $k ] ?? '' ) : '' );
		$a = array(
			'op'      => isset( self::OPS[ $g( 'op' ) ] ) ? $g( 'op' ) : 'add',
			'target'  => in_array( $g( 'target' ), array( 'list', 'one', 'holder' ), true ) ? $g( 'target' ) : 'list',
			'list'    => absint( $g( 'list' ) ),
			'mobile'  => Util::mobile( $g( 'mobile' ) ),
			'holder'  => preg_match( '/^(u[1-9]\d*|m09\d{9})$/', $g( 'holder' ) ) ? $g( 'holder' ) : '',
			'by'      => 'column' === $g( 'by' ) ? 'column' : 'same',
			'amount'  => round( Util::amount( $g( 'amount' ) ), wc_get_price_decimals() ),
			'short'   => 'skip' === $g( 'short' ) ? 'skip' : 'zero',
			'source'  => isset( self::SOURCES[ $g( 'source' ) ] ) ? $g( 'source' ) : 'gift',
			'company' => mb_substr( $g( 'company' ), 0, 150 ),
			'note'    => mb_substr( $g( 'note' ), 0, 190 ),
			'sms'     => ! empty( $in['sms'] ) ? 1 : 0,
		);
		if ( 'list' === $a['target'] && ! isset( Lists::options()[ $a['list'] ] ) ) {
			return new \WP_Error( 'wallet', 'یک گروه انتخاب کنید.' );
		}
		if ( 'one' === $a['target'] && '' === $a['mobile'] ) {
			return new \WP_Error( 'wallet', 'شماره موبایل درست نیست.' );
		}
		if ( 'holder' === $a['target'] && '' === $a['holder'] ) {
			return new \WP_Error( 'wallet', 'این شخص پیدا نشد.' );
		}
		if ( 'list' !== $a['target'] ) {
			$a['by'] = 'same';
		}
		if ( 'same' === $a['by'] && $a['amount'] <= 0 && 'set' !== $a['op'] ) {
			return new \WP_Error( 'wallet', 'مبلغ را وارد کنید.' );
		}
		if ( 'company' === $a['source'] && '' === $a['company'] ) {
			$a['company'] = 'list' === $a['target'] ? Lists::options()[ $a['list'] ] : '';
			if ( '' === $a['company'] ) {
				return new \WP_Error( 'wallet', 'نام شرکت یا سازمان را بنویسید.' );
			}
		}
		return $a;
	}

	/** People of a request. Only numbers the shop typed itself count; a list row with just an email or national code has none. */
	private static function people_sql( array $a ): string {
		global $wpdb;
		$amount = 'column' === $a['by'] ? 'amount' : $wpdb->prepare( '%f', $a['amount'] );
		return $wpdb->prepare( "SELECT mobile, TRIM(CONCAT(name,' ',last_name)) name, $amount AS amount FROM " . DB::t( 'list_members' ) . " WHERE list_id = %d AND type = 'mobile' AND active = 1" . ( 'column' === $a['by'] ? ' AND amount > 0' : '' ), $a['list'] ); // phpcs:ignore
	}

	/** Numbers for the confirmation screen. */
	public static function preview( array $a ): array {
		global $wpdb;
		if ( 'list' !== $a['target'] ) {
			$uid    = 'one' === $a['target'] ? Wallet::owner( $a['mobile'] ) : ( 'u' === $a['holder'][0] ? (int) substr( $a['holder'], 1 ) : 0 );
			$holder = 'one' === $a['target'] ? Wallet::holder( $uid, $a['mobile'] ) : $a['holder'];
			if ( $uid ) {
				Wallet::claim( $uid );
			}
			$c = Wallet::card( $holder );
			return array( 'n' => 1, 'sum' => $a['amount'], 'left' => 0, 'rows' => array( array( 'mobile' => $c['phone'] ?: $a['mobile'], 'name' => $c['name'], 'amount' => $a['amount'], 'balance' => self::now( $uid, $holder ) ) ) );
		}
		$sql  = self::people_sql( $a );
		$sum  = $wpdb->get_row( "SELECT COUNT(*) n, COALESCE(SUM(amount),0) s FROM ($sql) x", ARRAY_A ); // phpcs:ignore
		$rows = (array) $wpdb->get_results( $sql . ' ORDER BY id LIMIT 10', ARRAY_A ); // phpcs:ignore
		foreach ( $rows as &$r ) {
			$uid          = Wallet::owner( $r['mobile'] );
			$r['balance'] = self::now( $uid, Wallet::holder( $uid, $r['mobile'] ) );
		}
		$all = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DB::t( 'list_members' ) . ' WHERE list_id = %d', $a['list'] ) ); // phpcs:ignore
		return array( 'n' => (int) $sum['n'], 'sum' => (float) $sum['s'], 'left' => $all - (int) $sum['n'], 'rows' => $rows );
	}

	private static function now( int $uid, string $holder ): float {
		return $uid ? Wallet::user_balance( $uid ) : max( 0.0, Wallet::balance( $holder ) );
	}

	/** Fix the people and amounts, then start. @return int batch id, 0 when nobody qualifies */
	public static function start( array $a ): int {
		global $wpdb;
		$id = self::insert( $a );
		$t  = DB::t( 'wallet' );
		$ty = 'sub' === $a['op'] ? 'deduct' : 'charge';
		if ( 'list' === $a['target'] ) {
			$n = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $t (user_id, mobile, amount, type, status, batch_id, dedupe, note, actor, notify, created_at, updated_at) SELECT 0, p.mobile, p.amount, %s, 'queued', %d, CONCAT('b', %d, '-', p.mobile), %s, %d, %d, %s, %s FROM (", $ty, $id, $id, $a['note'], get_current_user_id(), $a['sms'], Util::now(), Util::now() ) . self::people_sql( $a ) . ') p' ); // phpcs:ignore
		} else {
			$uid    = 'holder' === $a['target'] && 'u' === $a['holder'][0] ? (int) substr( $a['holder'], 1 ) : 0;
			$mobile = 'one' === $a['target'] ? $a['mobile'] : ( $uid ? '' : substr( $a['holder'], 1 ) );
			$n      = (int) $wpdb->insert( $t, array( 'user_id' => $uid, 'mobile' => $mobile, 'amount' => $a['amount'], 'type' => $ty, 'status' => 'queued', 'batch_id' => $id, 'dedupe' => "b$id-1", 'note' => $a['note'], 'actor' => get_current_user_id(), 'notify' => $a['sms'], 'created_at' => Util::now(), 'updated_at' => Util::now() ) );
		}
		return self::launch( $id, $n );
	}

	private static function insert( array $a ): int {
		global $wpdb;
		$wpdb->insert(
			DB::t( 'wallet_batches' ),
			array(
				'uid'        => wp_generate_password( 16, false ), // Stays unique even after the tables are rebuilt.
				'op'         => $a['op'],
				'short'      => $a['short'] ?? 'zero',
				'source'     => $a['source'],
				'company'    => in_array( $a['source'], array( 'company', 'org' ), true ) ? $a['company'] : '',
				'org_id'     => $a['org_id'] ?? 0,
				'list_id'    => 'list' === ( $a['target'] ?? '' ) ? $a['list'] : 0,
				'note'       => $a['note'],
				'undo_of'    => $a['undo_of'] ?? null, // Unique, so a batch is undone once.
				'status'     => 'running',
				'created_by' => get_current_user_id(),
				'created_at' => Util::now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	private static function launch( int $id, int $n ): int {
		global $wpdb;
		if ( ! $n ) {
			$wpdb->delete( DB::t( 'wallet_batches' ), array( 'id' => $id ) );
			return 0;
		}
		$wpdb->update( DB::t( 'wallet_batches' ), array( 'people' => $n ), array( 'id' => $id ) );
		DB::log( 'wallet', $id, 'run', $n . ' نفر' );
		if ( $n <= self::CHUNK ) {
			self::process( $id ); // Small jobs finish while the admin waits.
		} else {
			as_enqueue_async_action( self::HOOK, array( $id ), Runner::GROUP );
		}
		return $id;
	}

	/**
	 * Give or take back an organization's credit. The caller has checked limits and reserved the money.
	 *
	 * @param array<string,float> $rows mobile => amount
	 */
	public static function start_org( array $org, string $op, array $rows, string $note, bool $sms, ?callable $before = null ): int {
		global $wpdb;
		$id   = self::insert( array( 'op' => $op, 'source' => 'org', 'company' => $org['info']['legal'] ?: $org['name'], 'org_id' => $org['id'], 'note' => $note ) );
		$type = 'sub' === $op ? 'deduct' : 'charge';
		$n    = 0;
		if ( $before ) {
			$before( $id );
		}
		foreach ( array_chunk( $rows, 300, true ) as $chunk ) {
			$sql = array();
			foreach ( $chunk as $mobile => $amount ) {
				$sql[] = $wpdb->prepare( "(0, %s, %f, %s, 'queued', %d, %s, %s, %d, %d, %s, %s)", $mobile, $amount, $type, $id, 'b' . $id . '-' . $mobile, $note, get_current_user_id(), $sms ? 1 : 0, Util::now(), Util::now() );
			}
			$n += (int) $wpdb->query( 'INSERT IGNORE INTO ' . DB::t( 'wallet' ) . ' (user_id, mobile, amount, type, status, batch_id, dedupe, note, actor, notify, created_at, updated_at) VALUES ' . implode( ',', $sql ) ); // phpcs:ignore
		}
		return self::launch( $id, $n );
	}

	/**
	 * One automatic change for one customer (a reward, or its return).
	 *
	 * @param float $amount negative = take back, never more than the balance
	 * @return float what really moved, signed
	 */
	public static function single( int $uid, string $mobile, float $amount, string $dedupe, string $note, bool $sms, string $source = 'reward' ): float {
		global $wpdb;
		if ( abs( $amount ) < 0.001 || ( ! $uid && '' === $mobile ) ) {
			return 0.0;
		}
		$op = $amount < 0 ? 'sub' : 'add';
		$id = self::insert( array( 'op' => $op, 'source' => $source, 'company' => '', 'note' => $note ) );
		$n  = (int) $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . DB::t( 'wallet' ) . " (user_id, mobile, amount, type, status, batch_id, dedupe, note, actor, notify, created_at, updated_at) VALUES (%d, %s, %f, %s, 'queued', %d, %s, %s, 0, %d, %s, %s)", $uid, $uid ? '' : $mobile, abs( $amount ), 'sub' === $op ? 'deduct' : 'charge', $id, $dedupe, mb_substr( $note, 0, 180 ), $sms && $amount > 0 ? 1 : 0, Util::now(), Util::now() ) ); // phpcs:ignore
		if ( ! $n ) {
			$wpdb->delete( DB::t( 'wallet_batches' ), array( 'id' => $id ) );
			return (float) $wpdb->get_var( $wpdb->prepare( 'SELECT amount FROM ' . DB::t( 'wallet' ) . " WHERE dedupe = %s AND status IN ('done','external')", $dedupe ) ); // phpcs:ignore -- done before.
		}
		$wpdb->update( DB::t( 'wallet_batches' ), array( 'people' => 1 ), array( 'id' => $id ) );
		self::process( $id );
		return (float) $wpdb->get_var( $wpdb->prepare( 'SELECT amount FROM ' . DB::t( 'wallet' ) . " WHERE batch_id = %d AND status IN ('done','external')", $id ) ); // phpcs:ignore
	}

	/** Organization credit in or out of one account's wallet. @return float what moved, signed */
	public static function org_single( array $org, int $uid, float $amount, string $note, ?callable $before = null ): float {
		global $wpdb;
		$op = $amount < 0 ? 'sub' : 'add';
		$id = self::insert( array( 'op' => $op, 'source' => 'org', 'company' => $org['info']['legal'] ?: $org['name'], 'org_id' => $org['id'], 'note' => $note ) );
		if ( $before ) {
			$before( $id );
		}
		$wpdb->insert( DB::t( 'wallet' ), array( 'user_id' => $uid, 'mobile' => Customers::user_mobile( $uid ), 'amount' => abs( $amount ), 'type' => 'sub' === $op ? 'deduct' : 'charge', 'status' => 'queued', 'batch_id' => $id, 'dedupe' => "b$id-1", 'note' => mb_substr( $note, 0, 180 ), 'actor' => get_current_user_id(), 'created_at' => Util::now(), 'updated_at' => Util::now() ) );
		$wpdb->update( DB::t( 'wallet_batches' ), array( 'people' => 1 ), array( 'id' => $id ) );
		self::process( $id );
		return (float) $wpdb->get_var( $wpdb->prepare( 'SELECT amount FROM ' . DB::t( 'wallet' ) . " WHERE batch_id = %d AND status = 'done'", $id ) ); // phpcs:ignore
	}

	/** Take back what a batch gave, or give back what it took. Money already spent cannot be taken back. */
	public static function undo( int $id ): int {
		global $wpdb;
		$b = self::get( $id );
		if ( ! $b || 'done' !== $b['status'] || $b['undo_of'] || 'move' === $b['op'] || 'card' === $b['source'] || $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . DB::t( 'wallet_batches' ) . ' WHERE undo_of = %d', $id ) ) ) { // phpcs:ignore
			return 0;
		}
		$new = self::insert( array( 'op' => 'undo', 'source' => $b['source'], 'company' => $b['company'], 'org_id' => (int) $b['org_id'], 'note' => 'برگرداندن عملیات #' . $id, 'undo_of' => $id ) );
		if ( ! $new ) {
			return 0; // A second click lost the race for the unique undo_of.
		}
		$n = (int) $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . DB::t( 'wallet' ) . " (user_id, mobile, amount, type, status, batch_id, dedupe, note, actor, notify, created_at, updated_at) SELECT user_id, mobile, -amount, IF(amount > 0, 'deduct', 'charge'), 'queued', %d, CONCAT('undo-', id), %s, %d, 0, %s, %s FROM " . DB::t( 'wallet' ) . " WHERE batch_id = %d AND status IN ('done','external') AND amount <> 0", $new, 'برگرداندن عملیات #' . $id, get_current_user_id(), Util::now(), Util::now(), $id ) ); // phpcs:ignore
		return self::launch( $new, $n );
	}

	/** SmartDeal balances → the site's other wallet, once per person. */
	public static function move(): int {
		global $wpdb;
		$t  = DB::t( 'wallet' );
		$id = self::insert( array( 'op' => 'move', 'source' => 'move', 'company' => '', 'note' => 'انتقال موجودی به ' . ( Wallets::active()['name'] ?? '' ) ) );
		$n  = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $t (user_id, mobile, amount, type, status, batch_id, dedupe, note, actor, notify, created_at, updated_at) SELECT x.user_id, x.mobile, x.b, 'move', 'queued', %d, CONCAT('b', %d, '-', x.user_id, '-', x.mobile), '', %d, 0, %s, %s FROM (SELECT user_id, IF(user_id = 0, mobile, '') mobile, SUM(amount) b FROM $t WHERE " . str_replace( '%', '%%', Wallet::live_sql() ) . " GROUP BY user_id, IF(user_id = 0, mobile, '') HAVING SUM(amount) > 0) x", $id, $id, get_current_user_id(), Util::now(), Util::now() ) ); // phpcs:ignore
		return self::launch( $id, $n );
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'wallet_batches' ) . ' WHERE id = %d', $id ), ARRAY_A ) ?: null; // phpcs:ignore
	}

	public static function process( $id ): void {
		global $wpdb;
		$b = self::get( (int) $id );
		if ( ! $b || 'running' !== $b['status'] ) {
			return;
		}
		$t     = DB::t( 'wallet' );
		$start = microtime( true );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE batch_id = %d AND status = 'queued' ORDER BY id LIMIT %d", $b['id'], self::CHUNK ), ARRAY_A ); // phpcs:ignore
		foreach ( $rows as $r ) {
			if ( microtime( true ) - $start > 20 ) {
				break;
			}
			self::apply( $b, $r );
		}
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $t WHERE batch_id = %d AND status = 'queued' LIMIT 1", $b['id'] ) ) ) { // phpcs:ignore
			as_schedule_single_action( time() + 5, self::HOOK, array( (int) $b['id'] ), Runner::GROUP );
			return;
		}
		$s    = $wpdb->get_row( $wpdb->prepare( "SELECT SUM(status IN ('done','external')) n, SUM(status IN ('skipped','sending')) bad, COALESCE(SUM(IF(status = 'done', amount, 0)),0) own, COALESCE(SUM(IF(status IN ('done','external'), amount, 0)),0) total FROM $t WHERE batch_id = %d", $b['id'] ), ARRAY_A ); // phpcs:ignore
		$last = $wpdb->update( DB::t( 'wallet_batches' ), array( 'status' => 'done', 'done' => (int) $s['n'], 'skipped' => (int) $s['bad'], 'total' => $s['total'], 'own_total' => $s['own'] ), array( 'id' => $b['id'], 'status' => 'running' ) );
		if ( $last ) {
			do_action( 'smartdeal_wallet_batch', self::record( self::get( (int) $b['id'] ) ) );
			self::kick();
		}
	}

	private static function apply( array $b, array $r ): void {
		global $wpdb;
		$t   = DB::t( 'wallet' );
		$uid = (int) $r['user_id'] ?: Wallet::owner( $r['mobile'] );
		$end = static function ( string $status, float $amount, string $note = '' ) use ( $wpdb, $t, $r, $uid ): void {
			$wpdb->update( $t, array( 'status' => $status, 'amount' => $amount, 'user_id' => $uid, 'updated_at' => Util::now() ) + ( '' !== $note ? array( 'note' => $note ) : array() ), array( 'id' => $r['id'] ) );
		};
		$ext = 'move' === $b['op'] || 'external' === Wallet::engine() ? Wallets::active() : null;
		if ( $ext && ! $uid ) {
			$end( 'skipped', (float) $r['amount'], 'هنوز حساب کاربری ندارد؛ کیف پول ' . $ext['name'] . ' حساب لازم دارد.' );
			return;
		}
		if ( $uid ) {
			Wallet::claim( $uid );
		}
		$holder = Wallet::holder( $uid, $r['mobile'] );
		Wallet::locked(
			$holder,
			static function () use ( $b, $r, $ext, $uid, $holder, $end, $wpdb, $t ): void {
				// Only one worker may take a row, and a crash in the middle never repeats it.
				if ( ! $wpdb->update( $t, array( 'status' => 'sending', 'updated_at' => Util::now() ), array( 'id' => $r['id'], 'status' => 'queued' ) ) ) {
					return;
				}
				$have = $ext && 'move' !== $b['op'] ? (float) ( $ext['balance'] )( $uid ) : Wallet::balance( $holder );
				$want = (float) $r['amount'];
				if ( (int) $b['org_id'] && ( 'sub' === $b['op'] || $want < 0 ) ) {
					// An organization can only take back its own money, never the shop's gifts to the same person.
					$have = min( $have, Org_Credit::held_by( $holder, (int) $b['org_id'] ) );
				}
				$plus = array( 'add' => $want, 'sub' => -$want, 'set' => $want - $have, 'undo' => $want, 'move' => -min( $want, $have ) )[ $b['op'] ] ?? 0.0;
				if ( $plus < 0 && $have + $plus < -0.001 ) {
					if ( 'skip' === $b['short'] || $have <= 0 ) {
						$end( 'skipped', $want, 'موجودی کافی نبود (' . Util::price( max( 0, $have ) ) . ').' );
						return;
					}
					$plus = -$have;
				}
				if ( abs( $plus ) < 0.001 ) {
					$end( 'skipped', 0.0, 'موجودی از قبل همین مقدار بود.' );
					return;
				}
				if ( $ext ) {
					$ok = ( $ext['add'] )( $uid, 'move' === $b['op'] ? -$plus : $plus, trim( 'SmartDeal #' . $b['id'] . ' ' . $r['note'] ) );
					if ( is_wp_error( $ok ) ) {
						$end( 'skipped', $want, mb_substr( $ok->get_error_message(), 0, 180 ) );
						return;
					}
				}
				if ( 'set' === $b['op'] ) {
					$wpdb->update( $t, array( 'type' => $plus > 0 ? 'charge' : 'deduct' ), array( 'id' => $r['id'] ) );
				}
				$end( $ext && 'move' !== $b['op'] ? 'external' : 'done', $plus );
			}
		);
	}

	/* ---------- for the accounting plugin ---------- */

	/** Stable description of a finished batch. «amount» is signed and covers only SmartDeal's own wallet. */
	public static function record( array $b ): array {
		return array( 'uid' => $b['uid'], 'id' => (int) $b['id'], 'amount' => (float) $b['own_total'], 'people' => (int) $b['done'], 'source' => $b['source'], 'company' => $b['company'], 'note' => $b['note'], 'date' => Util::raw_date( 'Y-m-d', Util::ts( $b['created_at'] ) ), 'currency' => get_woocommerce_currency() );
	}

	/** Finished batches, oldest first, for a late sync. @return array[] */
	public static function records( int $after = 0, int $limit = 200 ): array {
		global $wpdb;
		return array_map( array( self::class, 'record' ), (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'wallet_batches' ) . " WHERE status = 'done' AND id > %d ORDER BY id LIMIT %d", $after, $limit ), ARRAY_A ) ); // phpcs:ignore
	}

	/** Orders paid with a wallet. @return array[] */
	public static function orders( int $after = 0, int $limit = 200 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, order_id FROM ' . DB::t( 'wallet' ) . " WHERE status = 'done' AND type = 'purchase' AND id > %d ORDER BY id LIMIT %d", $after, $limit ), ARRAY_A ); // phpcs:ignore
	}

	/** Money that went back to wallets because of orders. @return array[] */
	public static function returns( int $after = 0, int $limit = 200 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, order_id, amount FROM ' . DB::t( 'wallet' ) . " WHERE status = 'done' AND type IN ('cancel','refund') AND id > %d ORDER BY id LIMIT %d", $after, $limit ), ARRAY_A ); // phpcs:ignore
	}

	/* ---------- SMS ---------- */

	public static function kick(): void {
		global $wpdb;
		if ( Sms::ready() && $wpdb->get_var( 'SELECT 1 FROM ' . DB::t( 'wallet' ) . " WHERE notify = 1 AND status IN ('done','external') LIMIT 1" ) && ! as_has_scheduled_action( self::SMS, array(), Runner::GROUP ) ) { // phpcs:ignore
			as_schedule_single_action( Messages::window( time() ), self::SMS, array(), Runner::GROUP );
		}
	}

	public static function notify(): void {
		global $wpdb;
		$at = Messages::window( time() );
		if ( $at > time() + 30 ) {
			as_schedule_single_action( $at, self::SMS, array(), Runner::GROUP );
			return;
		}
		$t     = DB::t( 'wallet' );
		$start = microtime( true );
		$retry = 0;
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE notify = 1 AND status IN ('done','external') ORDER BY id LIMIT %d", max( 1, (int) Util::get( 'batch' ) ) ), ARRAY_A ) as $r ) { // phpcs:ignore
			if ( microtime( true ) - $start > 20 || ! $wpdb->update( $t, array( 'notify' => 2 ), array( 'id' => $r['id'], 'notify' => 1 ) ) ) {
				continue;
			}
			$ok = self::text( $r );
			if ( is_wp_error( $ok ) ) {
				$again = 'temporary' === $ok->get_error_code() && Util::ts( $r['updated_at'] ) > time() - DAY_IN_SECONDS;
				$retry = $again ? 10 * MINUTE_IN_SECONDS : $retry;
				$wpdb->update( $t, array( 'notify' => $again ? 1 : 3 ), array( 'id' => $r['id'] ) );
				wc_get_logger()->warning( 'wallet #' . $r['id'] . ': ' . $ok->get_error_message(), array( 'source' => 'smartdeal' ) );
			}
		}
		if ( $wpdb->get_var( "SELECT 1 FROM $t WHERE notify = 1 AND status IN ('done','external') LIMIT 1" ) ) { // phpcs:ignore
			as_schedule_single_action( time() + max( MINUTE_IN_SECONDS, $retry ), self::SMS, array(), Runner::GROUP );
		}
	}

	/** @return string|\WP_Error */
	private static function text( array $r ) {
		$uid    = (int) $r['user_id'];
		$holder = Wallet::holder( $uid, $r['mobile'] );
		$card   = Wallet::card( $holder );
		$to     = $r['mobile'] ?: $card['phone'];
		$vars   = array(
			'name'      => $card['name'] ?: 'مشتری',
			'amount'    => Util::price( abs( (float) $r['amount'] ) ),
			'action'    => (float) $r['amount'] > 0 ? 'شارژ شد' : 'کم شد',
			'balance'   => Util::price( self::now( $uid, $holder ) ),
			'shop_name' => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
		);
		$template = (string) Util::get( 'wallet_template' );
		if ( '' !== $template ) {
			return Sms::pattern( $to, $template, array( 'token' => $vars['amount'], 'token2' => $vars['balance'], 'token3' => $vars['action'], 'token20' => $vars['name'] ) );
		}
		return Sms::text( $to, Messages::render( (string) Util::get( 'wallet_sms' ), $vars ) );
	}
}
