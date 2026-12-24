<?php
/**
 * What a campaign really added: a random part of its audience gets nothing, and both groups are compared.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Lift {
	/** Campaigns the shop itself sends; a code somebody asked for is never withheld. */
	public const KINDS = array( 'once', 'birthday', 'welcome', 'segment', 'refill', 'purchase', 'cart' );
	private const MIN_CONTROL = 30;

	/** Does this person belong to the control group? The same person always gets the same answer in a campaign. */
	public static function control( array $c, string $key ): bool {
		$part = (int) $c['config']['coupon']['holdout'];
		return $part > 0 && in_array( $c['kind'], self::KINDS, true ) && hexdec( substr( md5( 'sd' . $c['id'] . '|' . $key ), 0, 7 ) ) % 100 < $part;
	}

	/** Days after the message in which a purchase counts. */
	public static function window( array $c ): int {
		return (int) $c['config']['coupon']['valid_days'] ?: 30;
	}

	/**
	 * Both groups side by side; null when the campaign has no control group.
	 *
	 * @return array{days:int,on:array,off:array,rate:float,extra:float,profit:?float,sure:bool,small:bool}|null
	 */
	public static function compare( array $c ): ?array {
		global $wpdb;
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . DB::t( 'issues' ) . " WHERE campaign_id = %d AND status = 'control' LIMIT 1", $c['id'] ) ) ) { // phpcs:ignore
			return null;
		}
		$days = self::window( $c );
		$cu   = DB::t( 'customers' );
		$o    = DB::t( 'orders' );
		$i    = DB::t( 'issues' );
		// One row per person first, so people with several orders do not count twice.
		$rows = $wpdb->get_results( // phpcs:ignore
			$wpdb->prepare(
				"SELECT g, COUNT(*) n, SUM(k > 0) buyers, SUM(s) s, SUM(s * s) s2, SUM(p) p, SUM(k) k, SUM(u) u FROM (
					SELECT x.id, x.g, COUNT(o.order_id) k, COALESCE(SUM(o.total),0) s, COALESCE(SUM(o.profit),0) p, COALESCE(SUM(o.order_id IS NOT NULL AND o.profit IS NULL),0) u FROM (
						SELECT i.id, i.created_at, (i.status = 'control') g, COALESCE(
							IF(i.user_id > 0, (SELECT MIN(id) FROM $cu WHERE user_id = i.user_id), NULL),
							IF(i.mobile <> '', (SELECT MIN(id) FROM $cu WHERE mobile = i.mobile), NULL),
							IF(i.email <> '', (SELECT MIN(id) FROM $cu WHERE email = i.email), NULL), 0) cid
						FROM $i i WHERE i.campaign_id = %d AND i.status <> 'pending'
					) x LEFT JOIN $o o ON o.customer_id = x.cid AND o.paid_at > x.created_at AND o.paid_at <= DATE_ADD(x.created_at, INTERVAL %d DAY) GROUP BY x.id, x.g
				) y GROUP BY g",
				$c['id'],
				$days
			),
			ARRAY_A
		);
		$blank = array( 'n' => 0, 'buyers' => 0, 's' => 0, 's2' => 0, 'p' => 0, 'k' => 0, 'u' => 0 );
		$g     = array( $blank, $blank );
		foreach ( $rows as $r ) {
			$g[ (int) $r['g'] ] = array_map( 'floatval', $r );
		}
		[ $on, $off ] = $g;
		if ( ! $on['n'] || ! $off['n'] ) {
			return null;
		}
		foreach ( array( &$on, &$off ) as &$x ) {
			$x['rate'] = $x['buyers'] / $x['n'];
			$x['head'] = $x['s'] / $x['n'];
			$x['var']  = $x['n'] > 1 ? max( 0.0, ( $x['s2'] - $x['n'] * $x['head'] ** 2 ) / ( $x['n'] - 1 ) ) : 0.0;
		}
		unset( $x );
		$err   = sqrt( $on['var'] / $on['n'] + $off['var'] / $off['n'] );
		$known = 0.0 === $on['u'] + $off['u'];
		return array(
			'days'   => $days,
			'on'     => $on,
			'off'    => $off,
			'rate'   => $on['rate'] - $off['rate'],
			'extra'  => ( $on['head'] - $off['head'] ) * $on['n'],
			'profit' => $known ? ( $on['p'] / $on['n'] - $off['p'] / $off['n'] ) * $on['n'] : null,
			'sure'   => $off['n'] >= self::MIN_CONTROL && $on['buyers'] + $off['buyers'] >= 10 && $err > 0 && abs( $on['head'] - $off['head'] ) / $err >= 1.96,
			'small'  => $off['n'] < self::MIN_CONTROL || $on['buyers'] + $off['buyers'] < 10,
		);
	}

	/** Verdict in plain words. */
	public static function words( array $l ): string {
		if ( $l['small'] ) {
			return 'هنوز برای نتیجه گرفتن زود است؛ گروه شاهد یا تعداد خریدها کم است.';
		}
		if ( ! $l['sure'] ) {
			return 'فرق دو گروه می‌تواند اتفاقی باشد. از این عددها هنوز نتیجهٔ قطعی نگیرید.';
		}
		if ( $l['extra'] <= 0 ) {
			return 'کسانی که پیام و کد گرفتند بیشتر از بقیه خرید نکردند؛ این کمپین فروشی اضافه نکرده است.';
		}
		if ( null !== $l['profit'] && $l['profit'] <= 0 ) {
			return 'فروش بیشتر شد، ولی بعد از کم کردن تخفیف سودی اضافه نشد.';
		}
		return 'این کمپین واقعاً فروش اضافه آورده است.';
	}
}
