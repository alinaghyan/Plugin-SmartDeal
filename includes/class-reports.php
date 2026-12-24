<?php
/**
 * Campaign numbers.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Reports {
	/** Per-campaign results since a GMT date ('' = all time). @return array<int,array> */
	public static function campaigns( string $since = '' ): array {
		global $wpdb;
		$w   = static fn( string $col ): string => '' === $since ? '1=1' : $wpdb->prepare( "$col >= %s", $since ); // phpcs:ignore
		$out = array();
		foreach ( $wpdb->get_results( 'SELECT id, name, kind, status FROM ' . DB::t( 'campaigns' ) . ' ORDER BY id DESC', ARRAY_A ) as $c ) { // phpcs:ignore
			$out[ (int) $c['id'] ] = $c + array( 'codes' => 0, 'clicks' => 0, 'sent' => 0, 'delivered' => 0, 'failed' => 0, 'queued' => 0, 'used' => 0, 'revenue' => 0.0, 'discount' => 0.0 );
		}
		$merge = static function ( array $rows ) use ( &$out ): void {
			foreach ( $rows as $r ) {
				$id = (int) $r['campaign_id'];
				unset( $r['campaign_id'] );
				if ( isset( $out[ $id ] ) ) {
					$out[ $id ] = array_merge( $out[ $id ], $r );
				}
			}
		};
		// phpcs:disable WordPress.DB
		$merge( $wpdb->get_results( 'SELECT campaign_id, COUNT(*) codes, SUM(clicks) clicks FROM ' . DB::t( 'issues' ) . " WHERE status <> 'control' AND " . $w( 'created_at' ) . ' GROUP BY campaign_id', ARRAY_A ) );
		$merge( $wpdb->get_results( 'SELECT campaign_id, SUM(status=\'sent\') sent, SUM(delivery=\'delivered\') delivered, SUM(status=\'failed\') failed, SUM(status=\'queued\') queued FROM ' . DB::t( 'messages' ) . ' WHERE ' . $w( 'due_at' ) . ' GROUP BY campaign_id', ARRAY_A ) );
		$merge( $wpdb->get_results( 'SELECT campaign_id, COUNT(*) used, SUM(revenue) revenue, SUM(discount) discount FROM ' . DB::t( 'usages' ) . ' WHERE ' . $w( 'used_at' ) . ' GROUP BY campaign_id', ARRAY_A ) );
		// phpcs:enable
		return $out;
	}

	/** Filters of the per-person report. */
	public const PEOPLE = array( '' => 'همه', 'used' => 'استفاده کرده‌اند', 'unused' => 'استفاده نکرده‌اند', 'clicked' => 'لینک را باز کرده ولی نخریده‌اند', 'problem' => 'پیام نرسیده' );

	private static function people_where( int $campaign, string $filter ): string {
		global $wpdb;
		$w = $wpdb->prepare( "i.campaign_id = %d AND i.status <> 'control'", $campaign );
		switch ( $filter ) {
			case 'used':
				return $w . ' AND u.n > 0';
			case 'unused':
				return $w . ' AND u.n IS NULL';
			case 'clicked':
				return $w . ' AND u.n IS NULL AND i.clicks > 0';
			case 'problem':
				return $w . " AND (m.status IN ('failed','skipped') OR m.delivery IN ('undelivered','blocked','failed'))";
		}
		return $w;
	}

	private static function people_from( int $campaign ): string {
		global $wpdb;
		return ' FROM ' . DB::t( 'issues' ) . ' i LEFT JOIN (SELECT issue_id, COUNT(*) n, SUM(revenue) revenue, SUM(discount) discount, MAX(used_at) last_use, GROUP_CONCAT(order_id ORDER BY order_id) orders FROM ' . DB::t( 'usages' ) . $wpdb->prepare( ' WHERE campaign_id = %d AND issue_id > 0 GROUP BY issue_id) u ON u.issue_id = i.id', $campaign ) . ' LEFT JOIN ' . DB::t( 'messages' ) . " m ON m.id = (SELECT MIN(m2.id) FROM " . DB::t( 'messages' ) . ' m2 WHERE m2.issue_id = i.id)'; // phpcs:ignore
	}

	/** One row per person who got a code. @return array[] */
	public static function people( int $campaign, string $filter, int $limit, int $offset = 0 ): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT i.*, u.n uses, u.revenue, u.discount, u.last_use, u.orders, m.status m_status, m.delivery m_delivery, m.error m_error, ' . Credit::used_sql() . ' credit_used' . self::people_from( $campaign ) . ' WHERE ' . self::people_where( $campaign, $filter ) . $wpdb->prepare( ' ORDER BY i.id LIMIT %d OFFSET %d', $limit, $offset ), ARRAY_A ); // phpcs:ignore
	}

	/** Totals of the same report. */
	public static function people_sum( int $campaign ): array {
		global $wpdb;
		$row = $wpdb->get_row( 'SELECT COUNT(*) people, SUM(u.n > 0) used, SUM(i.clicks > 0) clicked, SUM(m.status = \'sent\') sent, SUM(m.status = \'failed\') failed, COALESCE(SUM(u.n),0) orders, COALESCE(SUM(u.revenue),0) revenue, COALESCE(SUM(u.discount),0) discount, COALESCE(SUM(i.credit),0) credit, COALESCE(SUM(LEAST(i.credit,' . Credit::used_sql() . ')),0) credit_used' . self::people_from( $campaign ) . ' WHERE ' . self::people_where( $campaign, '' ), ARRAY_A ); // phpcs:ignore
		return array_map( 'floatval', (array) $row );
	}

	public static function sum( array $rows ): array {
		$t = array();
		foreach ( array( 'codes', 'clicks', 'sent', 'delivered', 'failed', 'queued', 'used', 'revenue', 'discount' ) as $k ) {
			$t[ $k ] = array_sum( array_column( $rows, $k ) );
		}
		return $t;
	}

	/** Campaign sales per local day, oldest first. @return array<int,array{ts:int,revenue:float,orders:int}> */
	public static function daily( int $days = 30 ): array {
		global $wpdb;
		$out = array();
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$ts = Util::day( time(), -$i );
			$out[ Util::raw_date( 'Y-m-d', $ts ) ] = array( 'ts' => $ts, 'revenue' => 0.0, 'orders' => 0 );
		}
		// One order may carry two codes; its total counts once.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT order_id, MAX(revenue) r, MAX(used_at) t FROM ' . DB::t( 'usages' ) . ' WHERE used_at >= %s GROUP BY order_id', Util::gmt( Util::day( time(), 1 - $days ) ) ) ); // phpcs:ignore
		foreach ( $rows as $r ) {
			$k = Util::raw_date( 'Y-m-d', Util::ts( $r->t ) );
			if ( isset( $out[ $k ] ) ) {
				$out[ $k ]['revenue'] += (float) $r->r;
				++$out[ $k ]['orders'];
			}
		}
		return array_values( $out );
	}
}
