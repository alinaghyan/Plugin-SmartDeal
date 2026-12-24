<?php
/**
 * «وقت خرید دوباره»: goods that run out, and a reminder a few days before they do.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Refill {
	public const META = '_smartdeal_refill'; // Days one piece lasts.
	/** A reminder is worth sending only this many days after its time. */
	private const LATE = 5;

	public static function init(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( self::class, 'field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'save' ) );
	}

	public static function field(): void {
		global $post;
		$id   = (int) ( $post->ID ?? 0 );
		$own  = (int) get_post_meta( $id, self::META, true );
		$cat  = $own ? 0 : self::days( $id );
		$seen = self::learned( $id );
		echo '<div class="options_group">';
		woocommerce_wp_text_input(
			array(
				'id'                => self::META,
				'value'             => $own ?: '',
				'label'             => 'هر عدد چند روز مصرف می‌شود',
				'placeholder'       => $cat ? $cat . ' (از دسته)' : '',
				'description'       => 'برای «یادآوری خرید دوباره» در تخفیف هوشمند. برای کالای غیرمصرفی خالی بگذارید.' . ( $seen ? ' مشتریان این کالا را به‌طور میانگین هر ' . Util::num( $seen ) . ' روز دوباره خریده‌اند.' : '' ),
				'type'              => 'number',
				'custom_attributes' => array( 'min' => 0, 'max' => 1095 ),
			)
		);
		echo '</div>';
	}

	/** @param \WC_Product $product */
	public static function save( $product ): void {
		if ( $product instanceof \WC_Product && isset( $_POST[ self::META ] ) ) { // phpcs:ignore -- WooCommerce checked the nonce.
			$days = min( 1095, absint( Util::digits( sanitize_text_field( wp_unslash( $_POST[ self::META ] ) ) ) ) ); // phpcs:ignore
			$days ? $product->update_meta_data( self::META, $days ) : $product->delete_meta_data( self::META );
		}
	}

	/** @return array<int,int> category => days */
	public static function categories(): array {
		$out = array();
		foreach ( (array) json_decode( (string) Util::get( 'refill_cats' ), true ) as $r ) {
			if ( is_array( $r ) && (int) ( $r[0] ?? 0 ) && (int) ( $r[1] ?? 0 ) ) {
				$out[ (int) $r[0] ] = (int) $r[1];
			}
		}
		return $out;
	}

	/** Days one piece of this product lasts; its own number wins, then the nearest category. */
	public static function days( int $product ): int {
		$own = (int) get_post_meta( $product, self::META, true );
		if ( $own ) {
			return $own;
		}
		$cats = self::categories();
		if ( ! $cats ) {
			return 0;
		}
		foreach ( wc_get_product_term_ids( $product, 'product_cat' ) as $id ) {
			foreach ( array_merge( array( (int) $id ), get_ancestors( (int) $id, 'product_cat', 'taxonomy' ) ) as $c ) {
				if ( isset( $cats[ $c ] ) ) {
					return $cats[ $c ];
				}
			}
		}
		return 0;
	}

	/** All goods that run out. @return array<int,int> product => days */
	public static function products(): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM $wpdb->postmeta WHERE meta_key = %s AND meta_value > 0", self::META ) );
		foreach ( array_keys( self::categories() ) as $cat ) {
			$ids = array_merge( $ids, get_posts( array( 'post_type' => 'product', 'post_status' => 'publish', 'fields' => 'ids', 'posts_per_page' => 5000, 'tax_query' => array( array( 'taxonomy' => 'product_cat', 'terms' => $cat ) ) ) ) ); // phpcs:ignore
		}
		$out = array();
		foreach ( Util::ids( $ids ) as $id ) {
			$days = self::days( $id );
			if ( $days ) {
				$out[ $id ] = $days;
			}
		}
		return $out;
	}

	/** Average days between two purchases of the same person; 0 = not enough of them. */
	public static function learned( int $product ): int {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) n, AVG(gap) g FROM (SELECT DATEDIFF(MAX(o.paid_at), MIN(o.paid_at)) / (COUNT(DISTINCT o.order_id) - 1) gap FROM ' . DB::t( 'order_items' ) . ' i JOIN ' . DB::t( 'orders' ) . ' o ON o.order_id = i.order_id WHERE i.product_id = %d GROUP BY i.customer_id HAVING COUNT(DISTINCT o.order_id) > 1) x WHERE gap >= 1', $product ) ); // phpcs:ignore
		return $r && (int) $r->n >= 5 ? (int) round( (float) $r->g ) : 0;
	}

	/**
	 * Who needs which goods again today. A later purchase of the same thing moves its date.
	 *
	 * @return array<int,array{order:int,products:int[]}> customer row id => what to say
	 */
	public static function due( int $before ): array {
		global $wpdb;
		$goods = self::products();
		$out   = array();
		if ( ! $goods ) {
			return $out;
		}
		$now = time();
		foreach ( array_chunk( $goods, 300, true ) as $chunk ) {
			$in   = implode( ',', array_keys( $chunk ) );
			$rows = $wpdb->get_results( 'SELECT i.customer_id, i.product_id, o.order_id, o.paid_at, SUM(i.qty) qty FROM ' . DB::t( 'order_items' ) . ' i JOIN ' . DB::t( 'orders' ) . " o ON o.order_id = i.order_id WHERE i.product_id IN ($in) AND NOT EXISTS (SELECT 1 FROM " . DB::t( 'order_items' ) . ' i2 JOIN ' . DB::t( 'orders' ) . ' o2 ON o2.order_id = i2.order_id WHERE i2.customer_id = i.customer_id AND i2.product_id = i.product_id AND o2.paid_at > o.paid_at) GROUP BY i.customer_id, i.product_id, o.order_id, o.paid_at' ); // phpcs:ignore
			foreach ( $rows as $r ) {
				$at = Util::ts( $r->paid_at ) + (int) round( $chunk[ (int) $r->product_id ] * max( 1, (float) $r->qty ) - $before ) * DAY_IN_SECONDS;
				if ( $at <= $now && $at > $now - self::LATE * DAY_IN_SECONDS && Util::ts( $r->paid_at ) < $now - DAY_IN_SECONDS ) {
					$p = wc_get_product( (int) $r->product_id );
					if ( $p && 'publish' === $p->get_status() && $p->is_in_stock() ) {
						$cid                       = (int) $r->customer_id;
						$out[ $cid ]['order']      = max( (int) $r->order_id, $out[ $cid ]['order'] ?? 0 );
						$out[ $cid ]['products'][] = (int) $r->product_id;
					}
				}
			}
		}
		return $out;
	}

	/** Daily run of one reminder campaign. */
	public static function run( array $c ): int {
		global $wpdb;
		$n = 0;
		foreach ( self::due( (int) $c['config']['trig']['days_before'] ) as $cid => $what ) {
			$p = $wpdb->get_row( $wpdb->prepare( 'SELECT user_id, mobile, email, first_name, last_name FROM ' . DB::t( 'customers' ) . ' WHERE id = %d', $cid ), ARRAY_A ); // phpcs:ignore
			if ( ! $p || Runner::in_cooldown( $c, $p ) || ! Segments::matches( $c['config']['audience'], $p ) ) {
				continue;
			}
			sort( $what['products'] );
			$r  = Runner::issue( $c, $p, 'f' . $what['order'] . '-' . $what['products'][0], array( 'context' => 'refill:' . implode( ',', array_slice( $what['products'], 0, 10 ) ) ) );
			$n += 'new' === $r['state'] ? 1 : 0;
		}
		return $n;
	}

	/** Words of a reminder. @return array{0:string,1:string} names, link */
	public static function words( string $context ): array {
		$ids   = 0 === strpos( $context, 'refill:' ) ? Util::ids( explode( ',', substr( $context, 7 ) ) ) : array();
		$names = array();
		$link  = '';
		foreach ( $ids as $id ) {
			$p = wc_get_product( $id );
			if ( $p ) {
				$names[] = html_entity_decode( wp_strip_all_tags( $p->get_name() ), ENT_QUOTES, 'UTF-8' );
				$link    = $link ?: wp_get_shortlink( $id ) ?: (string) $p->get_permalink();
			}
		}
		$more = count( $names ) - 1;
		return array( $names ? $names[0] . ( $more > 0 ? ' و ' . Util::num( $more ) . ' کالای دیگر' : '' ) : '', $link );
	}
}
