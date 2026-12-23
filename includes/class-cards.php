<?php
/**
 * Printing gift cards and discount codes on the card design of the MaliDev invoice plugin (0.9.8+).
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Cards {
	private const STUDIO = '\\PersianInvoiceStudio\\GiftCards\\GiftCard';

	public static function ready(): bool {
		return class_exists( self::STUDIO . 'Renderer' ) && class_exists( self::STUDIO . 'Settings' );
	}

	/** Choices of the invoice plugin for the print form. @return array{occasions:array<string,string>,designs:array<string,string>,sizes:array<string,string>,now:array} */
	public static function options(): array {
		if ( ! self::ready() ) {
			return array( 'occasions' => array(), 'designs' => array(), 'sizes' => array(), 'now' => array( 'design' => '', 'size' => '', 'sheet' => 'a4' ) );
		}
		$now = ( new \PersianInvoiceStudio\GiftCards\GiftCardSettings() )->get();
		return array(
			'occasions' => array_column( $now['occasions'], 1, 0 ),
			'designs'   => array_map( static fn( $d ) => $d[0], \PersianInvoiceStudio\GiftCards\GiftCardSettings::DESIGNS ),
			'sizes'     => array_map( static fn( $d ) => $d[0], \PersianInvoiceStudio\GiftCards\GiftCardSettings::SIZES ),
			'now'       => $now,
		);
	}

	public static function from_gift( array $g ): array {
		return array( 'name' => $g['name'], 'value' => Util::price( $g['amount'] ), 'label' => 'اعتبار خرید', 'code' => $g['code'], 'occasion' => $g['occasion'], 'message' => $g['message'], 'from' => $g['from_name'], 'expires' => $g['expires_at'] ? Util::date( Util::ts( $g['expires_at'] ) ) : '', 'url' => Gifts::url( $g ), 'how' => 'QR را اسکن کنید، یا در سایت از «حساب کاربری ← کیف پول» این کد را وارد کنید.' );
	}

	/** @param array $r row of the issues table (or a person with a shared code) */
	public static function from_issue( array $r, ?array $c ): array {
		$credit = (float) ( $r['credit'] ?? 0 );
		$words  = $c['config']['card'] ?? array( 'occasion' => '', 'message' => '', 'from' => '' );
		return array(
			'name'     => trim( $r['first_name'] . ' ' . $r['last_name'] ),
			'value'    => $credit > 0 ? Util::price( $credit ) : ( $c ? Campaigns::discount_text( $c['config'] ) : '' ),
			'label'    => $credit > 0 ? 'اعتبار خرید' : 'تخفیف',
			'code'     => $r['code'],
			'occasion' => $words['occasion'],
			'message'  => $words['message'],
			'from'     => $words['from'],
			'expires'  => $r['expires_at'] ? Util::date( Util::ts( $r['expires_at'] ) ) : '',
			'url'      => '' !== $r['code'] ? Coupons::url( $r['code'] ) : '',
		);
	}

	/**
	 * Cards of a print request: gifts (ids or pack), codes (ids or campaign, optionally one group).
	 *
	 * @return array<int,array<string,string>>
	 */
	public static function collect( array $q ): array {
		global $wpdb;
		$ids = Util::ids( is_string( $q['ids'] ?? '' ) ? explode( ',', $q['ids'] ?? '' ) : $q['ids'] );
		$out = array();
		if ( 'gifts' === ( $q['what'] ?? '' ) ) {
			$pack  = sanitize_key( $q['pack'] ?? '' );
			$where = $ids ? 'id IN (' . implode( ',', $ids ) . ')' : $wpdb->prepare( 'pack = %s', $pack );
			if ( $ids || '' !== $pack ) {
				$out = array_map( array( self::class, 'from_gift' ), (array) $wpdb->get_results( 'SELECT * FROM ' . DB::t( 'gifts' ) . " WHERE $where AND status = 'active' ORDER BY id LIMIT 1000", ARRAY_A ) ); // phpcs:ignore
			}
			return $out;
		}
		$camp = absint( $q['campaign'] ?? 0 );
		$list = absint( $q['list'] ?? 0 );
		$c    = $camp ? Campaigns::get( $camp ) : null;
		if ( ! $ids && $c && 'shared' === $c['config']['coupon']['mode'] ) {
			// One code for everybody: a card for each person of the group, or a single nameless one.
			$coupon = $c['coupon_id'] ? new \WC_Coupon( $c['coupon_id'] ) : null;
			$end    = $coupon && $coupon->get_date_expires() ? Util::gmt( $coupon->get_date_expires()->getTimestamp() ) : null;
			$base   = array( 'code' => $coupon ? $coupon->get_code() : '', 'expires_at' => $end, 'credit' => 0 );
			$people = $list ? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT name first_name, last_name FROM ' . DB::t( 'list_members' ) . ' WHERE list_id = %d AND active = 1 ORDER BY id LIMIT 1000', $list ), ARRAY_A ) : array( array( 'first_name' => '', 'last_name' => '' ) ); // phpcs:ignore
			return '' !== $base['code'] ? array_map( static fn( $p ) => self::from_issue( $p + $base, $c ), $people ) : array();
		}
		if ( ! $ids && ! $c ) {
			return array();
		}
		$where = $ids ? 'i.id IN (' . implode( ',', $ids ) . ')' : $wpdb->prepare( 'i.campaign_id = %d', $camp );
		$where .= $list ? $wpdb->prepare( ' AND EXISTS (SELECT 1 FROM ' . DB::t( 'list_members' ) . " m WHERE m.list_id = %d AND m.active = 1 AND ((i.mobile <> '' AND m.mobile = i.mobile) OR (i.email <> '' AND m.email = i.email)))", $list ) : ''; // phpcs:ignore
		foreach ( (array) $wpdb->get_results( 'SELECT i.* FROM ' . DB::t( 'issues' ) . " i WHERE $where AND i.code <> '' AND i.status = 'issued' ORDER BY i.id LIMIT 1000", ARRAY_A ) as $r ) { // phpcs:ignore
			$out[] = self::from_issue( $r, Campaigns::get( (int) $r['campaign_id'] ) );
		}
		return $out;
	}

	/** Print page. Words typed for this print win over the stored ones; an occasion brings its own message. */
	public static function html( array $cards, array $q = array() ): string {
		$g   = static fn( string $k, int $max ): string => mb_substr( trim( sanitize_text_field( is_scalar( $q[ $k ] ?? '' ) ? (string) ( $q[ $k ] ?? '' ) : '' ) ), 0, $max );
		$all = self::options()['occasions'];
		foreach ( $cards as &$c ) {
			$c['occasion'] = $g( 'occasion', 60 ) ?: $c['occasion'];
			$c['message']  = $g( 'message', 220 ) ?: ( $c['message'] ?: ( $all[ $c['occasion'] ] ?? '' ) );
			$c['from']     = $g( 'from', 80 ) ?: $c['from'];
		}
		unset( $c );
		return \PersianInvoiceStudio\GiftCards\GiftCardRenderer::page( array_values( $cards ), array_filter( array( 'design' => sanitize_key( $q['design'] ?? '' ), 'size' => sanitize_key( $q['size'] ?? '' ), 'sheet' => sanitize_key( $q['sheet'] ?? '' ) ) ) );
	}

	/** @return never */
	public static function output( string $html ): void {
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		echo $html; // phpcs:ignore -- escaped in the invoice plugin's renderer.
		exit;
	}
}
