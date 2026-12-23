<?php
/**
 * Customer targeting: groups of conditions. Conditions inside a group are ANDed, groups are ORed.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Segments {
	/**
	 * Field registry. type: number|money|days|dates|choice|terms|text|month.
	 *
	 * @return array<string,array>
	 */
	public static function fields(): array {
		return array(
			'orders'        => array( 'label' => 'تعداد سفارش', 'type' => 'number', 'group' => 'خرید' ),
			'spent'         => array( 'label' => 'مجموع مبلغ خرید', 'type' => 'money', 'group' => 'خرید' ),
			'last_total'    => array( 'label' => 'مبلغ آخرین سفارش', 'type' => 'money', 'group' => 'خرید' ),
			'max_total'     => array( 'label' => 'بزرگ‌ترین سفارش', 'type' => 'money', 'group' => 'خرید' ),
			'bought_dates'  => array( 'label' => 'خرید در بازهٔ تاریخ', 'type' => 'dates', 'group' => 'خرید' ),
			'last_order'    => array( 'label' => 'آخرین خرید', 'type' => 'days', 'group' => 'خرید' ),
			'product'       => array( 'label' => 'محصول خریداری‌شده', 'type' => 'terms', 'source' => 'product', 'group' => 'خرید' ),
			'category'      => array( 'label' => 'دستهٔ خریداری‌شده', 'type' => 'terms', 'source' => 'product_cat', 'group' => 'خرید' ),
			'registered'    => array( 'label' => 'تاریخ عضویت', 'type' => 'dates', 'group' => 'مشتری' ),
			'registered_in' => array( 'label' => 'سابقهٔ عضویت', 'type' => 'days', 'group' => 'مشتری' ),
			'status'        => array(
				'label'   => 'وضعیت مشتری',
				'type'    => 'choice',
				'group'   => 'مشتری',
				'options' => array( 'new' => 'جدید', 'old' => 'قدیمی', 'loyal' => 'وفادار', 'inactive' => 'غیرفعال', 'never' => 'بدون خرید' ),
			),
			'birth_month'   => array( 'label' => 'ماه تولد', 'type' => 'choice', 'group' => 'مشتری', 'options' => Jalali::MONTHS ),
			'birth_day'     => array( 'label' => 'روز تولد (روز از ماه)', 'type' => 'number', 'group' => 'مشتری' ),
			'state'         => array( 'label' => 'استان', 'type' => 'choice', 'group' => 'مشتری', 'options' => self::states() ),
			'city'          => array( 'label' => 'شهر', 'type' => 'text', 'group' => 'مشتری' ),
			'mobile'        => array( 'label' => 'شماره موبایل', 'type' => 'text', 'group' => 'مشتری' ),
			'email'         => array( 'label' => 'ایمیل', 'type' => 'text', 'group' => 'مشتری' ),
			'list'          => array( 'label' => 'عضو گروه', 'type' => 'choice', 'group' => 'مشتری', 'options' => Lists::options() ),
		);
	}

	/** Operators per type. */
	public static function operators(): array {
		return array(
			'number' => array( 'gte' => 'حداقل', 'lte' => 'حداکثر', 'between' => 'بین' ),
			'money'  => array( 'gte' => 'حداقل', 'lte' => 'حداکثر', 'between' => 'بین' ),
			'days'   => array( 'within' => 'در این مدت اخیر', 'older' => 'پیش از این مدت' ),
			'dates'  => array( 'between' => 'از تاریخ تا تاریخ' ),
			'choice' => array( 'in' => 'یکی از', 'not_in' => 'هیچ‌کدام از' ),
			'terms'  => array( 'in' => 'خریده است', 'not_in' => 'نخریده است' ),
			'text'   => array( 'has' => 'شامل', 'starts' => 'شروع با', 'not_has' => 'شامل نباشد' ),
		);
	}

	private static function states(): array {
		$out = array();
		foreach ( (array) WC()->countries->get_states( 'IR' ) as $code => $name ) {
			$out[ $code ] = html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' );
		}
		return $out;
	}

	/** Clean a groups structure coming from the form. */
	public static function sanitize( $groups ): array {
		$fields = self::fields();
		$ops    = self::operators();
		$out    = array();
		foreach ( is_array( $groups ) ? $groups : array() as $group ) {
			$rows = array();
			foreach ( is_array( $group ) ? $group : array() as $row ) {
				$f = is_array( $row ) ? sanitize_key( $row['f'] ?? '' ) : '';
				if ( ! isset( $fields[ $f ] ) ) {
					continue;
				}
				$type = $fields[ $f ]['type'];
				$op   = sanitize_key( $row['op'] ?? '' );
				$op   = isset( $ops[ $type ][ $op ] ) ? $op : (string) array_key_first( $ops[ $type ] );
				$v    = $row['v'] ?? '';
				$v2   = is_scalar( $row['v2'] ?? '' ) ? (string) ( $row['v2'] ?? '' ) : '';
				switch ( $type ) {
					case 'number':
					case 'days':
						$v  = (int) Util::amount( $v );
						$v2 = (int) Util::amount( $v2 );
						break;
					case 'money':
						$v  = Util::amount( $v );
						$v2 = Util::amount( $v2 );
						break;
					case 'dates':
						$v  = is_scalar( $v ) ? Util::digits( sanitize_text_field( (string) $v ) ) : '';
						$v2 = Util::digits( sanitize_text_field( $v2 ) );
						$v  = Util::parse_date( $v ) ? $v : '';
						$v2 = Util::parse_date( $v2 ) ? $v2 : '';
						if ( '' === $v && '' === $v2 ) {
							continue 2;
						}
						break;
					case 'terms':
						$v = Util::ids( $v );
						if ( ! $v ) {
							continue 2;
						}
						break;
					case 'choice':
						$v = array_values( array_intersect( array_map( 'strval', (array) $v ), array_map( 'strval', array_keys( $fields[ $f ]['options'] ) ) ) );
						if ( ! $v ) {
							continue 2;
						}
						break;
					default:
						$v = Util::text( Util::digits( sanitize_text_field( is_scalar( $v ) ? (string) $v : '' ) ) );
						if ( '' === $v ) {
							continue 2;
						}
				}
				$rows[] = array( 'f' => $f, 'op' => $op, 'v' => $v, 'v2' => $v2 );
			}
			if ( $rows ) {
				$out[] = $rows;
			}
		}
		return $out;
	}

	/** WHERE fragment on the customers table (alias c). Empty groups = everyone. */
	public static function where( array $groups ): string {
		$or = array();
		foreach ( $groups as $group ) {
			$and = array_filter( array_map( array( self::class, 'condition' ), $group ) );
			if ( $and ) {
				$or[] = '(' . implode( ' AND ', $and ) . ')';
			}
		}
		return $or ? '(' . implode( ' OR ', $or ) . ')' : '1=1';
	}

	private static function condition( array $r ): string {
		global $wpdb;
		$v  = $r['v'];
		$v2 = $r['v2'];
		$op = $r['op'];
		switch ( $r['f'] ) {
			case 'orders':
				return self::range( 'c.orders', $op, $v, $v2 );
			case 'birth_day':
				return '(c.birth_md > 0 AND ' . self::range( 'MOD(c.birth_md,100)', $op, $v, $v2 ) . ')';
			case 'spent':
				return self::range( 'c.spent', $op, $v, $v2 );
			case 'last_total':
				return '(c.orders > 0 AND ' . self::range( 'c.last_total', $op, $v, $v2 ) . ')';
			case 'max_total':
				return '(c.orders > 0 AND ' . self::range( '(SELECT MAX(o.total) FROM ' . DB::t( 'orders' ) . ' o WHERE o.customer_id = c.id)', $op, $v, $v2 ) . ')';
			case 'bought_dates':
				return 'EXISTS (SELECT 1 FROM ' . DB::t( 'orders' ) . ' o WHERE o.customer_id = c.id AND ' . self::dates( 'o.paid_at', $v, $v2 ) . ')';
			case 'registered':
				return self::dates( 'c.registered_at', $v, $v2 );
			case 'last_order':
			case 'registered_in':
				$col = 'last_order' === $r['f'] ? 'c.last_order' : 'c.registered_at';
				return $wpdb->prepare( 'within' === $op ? "$col >= %s" : "$col < %s", Util::now( -DAY_IN_SECONDS * (int) $v ) ); // phpcs:ignore
			case 'product':
				$ids = implode( ',', Util::ids( $v ) );
				return ( 'not_in' === $op ? 'NOT ' : '' ) . 'EXISTS (SELECT 1 FROM ' . DB::t( 'order_items' ) . " i WHERE i.customer_id = c.id AND (i.product_id IN ($ids) OR i.variation_id IN ($ids)))";
			case 'category':
				$ids = array();
				foreach ( Util::ids( $v ) as $term ) {
					$ids[] = $term;
					$kids  = get_term_children( $term, 'product_cat' );
					$ids   = array_merge( $ids, is_array( $kids ) ? $kids : array() );
				}
				$ids = implode( ',', Util::ids( $ids ) );
				return ( 'not_in' === $op ? 'NOT ' : '' ) . 'EXISTS (SELECT 1 FROM ' . DB::t( 'order_items' ) . " i JOIN {$wpdb->term_relationships} tr ON tr.object_id = i.product_id JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE i.customer_id = c.id AND tt.taxonomy = 'product_cat' AND tt.term_id IN ($ids))";
			case 'status':
				$or = array_filter( array_map( array( self::class, 'status' ), (array) $v ) );
				return ( 'not_in' === $op ? 'NOT ' : '' ) . '(' . ( $or ? implode( ' OR ', $or ) : '1=0' ) . ')';
			case 'birth_month':
				$in = implode( ',', array_map( 'intval', (array) $v ) );
				return '(c.birth_md > 0 AND FLOOR(c.birth_md/100) ' . ( 'not_in' === $op ? 'NOT ' : '' ) . "IN ($in))";
			case 'state':
				$in = implode( ',', array_map( static fn( $s ) => $wpdb->prepare( '%s', $s ), (array) $v ) );
				return 'c.state ' . ( 'not_in' === $op ? 'NOT ' : '' ) . "IN ($in)";
			case 'list':
				return ( 'not_in' === $op ? 'NOT ' : '' ) . Lists::member_sql( Util::ids( $v ) );
			case 'city':
			case 'mobile':
			case 'email':
				$like = $wpdb->esc_like( (string) $v );
				$like = 'starts' === $op ? $like . '%' : '%' . $like . '%';
				return $wpdb->prepare( 'c.' . $r['f'] . ( 'not_has' === $op ? ' NOT' : '' ) . ' LIKE %s', $like ); // phpcs:ignore
		}
		return '';
	}

	private static function range( string $col, string $op, $v, $v2 ): string {
		$v  = (float) $v;
		$v2 = (float) $v2;
		if ( 'between' === $op ) {
			return sprintf( '(%1$s >= %2$F AND %1$s <= %3$F)', $col, min( $v, $v2 ), max( $v, $v2 ) );
		}
		return sprintf( '%s %s %F', $col, 'lte' === $op ? '<=' : '>=', $v );
	}

	private static function dates( string $col, string $from, string $to ): string {
		global $wpdb;
		$sql = array();
		if ( '' !== $from ) {
			$sql[] = $wpdb->prepare( "$col >= %s", Util::gmt( Util::parse_date( $from ) ) ); // phpcs:ignore
		}
		if ( '' !== $to ) {
			$sql[] = $wpdb->prepare( "$col < %s", Util::gmt( Util::day( Util::parse_date( $to ), 1 ) ) ); // phpcs:ignore
		}
		return $sql ? '(' . implode( ' AND ', $sql ) . ')' : '1=1';
	}

	private static function status( string $s ): string {
		global $wpdb;
		$new  = Util::now( -DAY_IN_SECONDS * max( 1, (int) Util::get( 'new_days' ) ) );
		$gone = Util::now( -DAY_IN_SECONDS * max( 1, (int) Util::get( 'inactive_days' ) ) );
		switch ( $s ) {
			case 'new':
				return $wpdb->prepare( '(COALESCE(c.registered_at, c.first_order) >= %s)', $new );
			case 'old':
				return $wpdb->prepare( '(COALESCE(c.registered_at, c.first_order) < %s)', $new );
			case 'loyal':
				return sprintf( '(c.orders >= %d)', max( 1, (int) Util::get( 'loyal_orders' ) ) );
			case 'inactive':
				return $wpdb->prepare( '(c.orders > 0 AND c.last_order < %s)', $gone );
			case 'never':
				return '(c.orders = 0)';
		}
		return '';
	}

	/**
	 * Page of recipients for a campaign audience.
	 *
	 * @param array $audience mode all|lists|conditions|both, lists, groups.
	 * @return array{0:array[],1:int} people and the next cursor (0 = finished).
	 */
	public static function page( array $audience, int $cursor, int $limit, string $extra = '' ): array {
		global $wpdb;
		if ( 'lists' === $audience['mode'] ) {
			$ids  = implode( ',', Util::ids( $audience['lists'] ) ?: array( 0 ) );
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'list_members' ) . " WHERE list_id IN ($ids) AND id > %d ORDER BY id LIMIT %d", $cursor, $limit ), ARRAY_A ); // phpcs:ignore
			$out  = array();
			foreach ( $rows as $r ) {
				$p = (int) $r['user_id'] ? Customers::person( (int) $r['user_id'] ) : array();
				$p = array(
					'user_id'    => $p ? (int) $r['user_id'] : 0,
					'mobile'     => $r['mobile'] ?: ( $p['mobile'] ?? '' ),
					'email'      => $r['email'] ?: ( $p['email'] ?? '' ),
					'first_name' => $r['name'] ?: ( $p['first_name'] ?? '' ),
					'last_name'  => '' !== $r['name'] . $r['last_name'] ? $r['last_name'] : ( $p['last_name'] ?? '' ),
					'amount'     => (float) $r['amount'],
				);
				if ( ! $p['user_id'] && '' === $p['first_name'] ) {
					$c = Customers::find( 0, $p['mobile'], $p['email'] );
					if ( $c ) {
						$p['first_name'] = $c['first_name'];
						$p['last_name']  = $c['last_name'];
					}
				}
				$out[] = $p;
			}
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT c.* FROM ' . DB::t( 'customers' ) . ' c WHERE c.id > %d AND ', $cursor ) . self::audience_sql( $audience ) . ( $extra ? " AND $extra" : '' ) . $wpdb->prepare( ' ORDER BY c.id LIMIT %d', $limit ), ARRAY_A ); // phpcs:ignore
			$out  = $rows;
		}
		$last = $rows ? (int) end( $rows )['id'] : 0;
		return array( $out, count( $rows ) < $limit ? 0 : $last );
	}

	public static function audience_sql( array $audience ): string {
		$sql = array();
		if ( in_array( $audience['mode'], array( 'lists', 'both' ), true ) ) {
			$sql[] = Lists::member_sql( Util::ids( $audience['lists'] ) );
		}
		if ( in_array( $audience['mode'], array( 'conditions', 'both' ), true ) ) {
			$sql[] = self::where( $audience['groups'] );
		}
		return $sql ? implode( ' AND ', $sql ) : '1=1';
	}

	/** How many people, and how many of them can be reached by SMS / email. */
	public static function count( array $audience, string $extra = '' ): array {
		global $wpdb;
		if ( 'lists' === $audience['mode'] ) {
			$ids = implode( ',', Util::ids( $audience['lists'] ) ?: array( 0 ) );
			$row = $wpdb->get_row( 'SELECT COUNT(*) n, SUM(mobile<>\'\') m, SUM(email<>\'\') e FROM ' . DB::t( 'list_members' ) . " WHERE list_id IN ($ids)", ARRAY_A ); // phpcs:ignore
		} else {
			$row = $wpdb->get_row( 'SELECT COUNT(*) n, SUM(c.mobile<>\'\') m, SUM(c.email<>\'\') e FROM ' . DB::t( 'customers' ) . ' c WHERE ' . self::audience_sql( $audience ) . ( $extra ? " AND $extra" : '' ), ARRAY_A ); // phpcs:ignore
		}
		return array( 'n' => (int) ( $row['n'] ?? 0 ), 'm' => (int) ( $row['m'] ?? 0 ), 'e' => (int) ( $row['e'] ?? 0 ) );
	}

	/** Does this person match the audience right now? */
	public static function matches( array $audience, array $person ): bool {
		global $wpdb;
		if ( 'all' === $audience['mode'] ) {
			return true;
		}
		if ( 'lists' === $audience['mode'] ) {
			return Lists::contains( Util::ids( $audience['lists'] ), $person );
		}
		$c = Customers::find( (int) ( $person['user_id'] ?? 0 ), (string) ( $person['mobile'] ?? '' ), (string) ( $person['email'] ?? '' ) );
		return $c && (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . DB::t( 'customers' ) . ' c WHERE c.id = %d AND ', $c['id'] ) . self::audience_sql( $audience ) ); // phpcs:ignore
	}
}
