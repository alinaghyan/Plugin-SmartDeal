<?php
/**
 * Smart popups: who sees what, where and when; coupon hand-out; A/B test.
 * Decided over AJAX after the page has loaded, so it works with full-page caching.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Popups {
	private const COOKIE = 'smartdeal_v';

	public static function init(): void {
		foreach ( array( 'popup' => 'ajax_get', 'view' => 'ajax_view', 'claim' => 'ajax_claim' ) as $action => $method ) {
			add_action( 'wp_ajax_smartdeal_' . $action, array( self::class, $method ) );
			add_action( 'wp_ajax_nopriv_smartdeal_' . $action, array( self::class, $method ) );
		}
	}

	public static function defaults(): array {
		return array(
			'layout'   => 'modal', // modal|corner|bar.
			'a'        => array( 'title' => 'یک هدیه برای شما', 'text' => 'کد تخفیف اختصاصی‌تان را بگیرید.', 'button' => 'دریافت کد تخفیف', 'image' => '', 'color' => '#8f1748' ),
			'ab'       => 0,
			'b'        => array( 'title' => '', 'text' => '', 'button' => '', 'image' => '', 'color' => '' ),
			'success'  => 'این کد را هنگام پرداخت وارد کنید؛ روی سبد فعلی خودکار اعمال می‌شود.',
			'campaign' => 0,
			'link'     => '',
			'form'     => 'none', // none|mobile|email.
			'delivery' => 'show', // show|message.
			'list'     => 0,
			'countdown' => 0,
			'who'      => 'all', // all|guests|users|segment.
			'audience' => array( 'mode' => 'conditions', 'lists' => array(), 'groups' => array() ),
			'where'    => array( 'mode' => 'all', 'types' => array(), 'products' => array(), 'cats' => array(), 'urls' => '', 'ex_urls' => '', 'ex_checkout' => 1 ),
			'trigger'  => array( 'type' => 'delay', 'value' => 5 ), // delay|scroll|exit.
			'device'   => 'all', // all|mobile|desktop.
			'freq'     => array( 'per' => 'days', 'days' => 3, 'max' => 3 ), // always|session|days.
			'start'    => 0,
			'end'      => 0,
		);
	}

	/* ---------- storage ---------- */

	public static function hydrate( ?array $row ): ?array {
		if ( ! $row ) {
			return null;
		}
		$cfg           = json_decode( (string) $row['config'], true );
		$row['id']     = (int) $row['id'];
		$row['config'] = Campaigns::merge( self::defaults(), is_array( $cfg ) ? $cfg : array() );
		return $row;
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		return self::hydrate( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'popups' ) . ' WHERE id = %d', $id ), ARRAY_A ) ); // phpcs:ignore
	}

	/** @return array[] */
	public static function live(): array {
		global $wpdb;
		$all = wp_cache_get( 'popups', 'smartdeal' );
		if ( ! is_array( $all ) ) {
			$all = array_map( array( self::class, 'hydrate' ), $wpdb->get_results( 'SELECT * FROM ' . DB::t( 'popups' ) . " WHERE status = 'active' ORDER BY priority, id", ARRAY_A ) ); // phpcs:ignore
			wp_cache_set( 'popups', $all, 'smartdeal', 300 );
		}
		return array_values( array_filter( $all, static fn( $p ) => ( ! $p['config']['start'] || $p['config']['start'] <= time() ) && ( ! $p['config']['end'] || $p['config']['end'] > time() ) ) );
	}

	/** Is there anything the page script should ask about? Printed into cached pages, so it ignores who is looking. */
	public static function any_live(): bool {
		return Util::get( 'popups_on' ) && ( self::live() || self::owner_campaigns() );
	}

	/** Campaigns that greet the owner of a code with a popup. @return int[] */
	private static function owner_campaigns(): array {
		global $wpdb;
		$ids = wp_cache_get( 'owner_popups', 'smartdeal' );
		if ( ! is_array( $ids ) ) {
			$ids = Util::ids( $wpdb->get_col( 'SELECT id FROM ' . DB::t( 'campaigns' ) . " WHERE status IN ('active','finished') AND config LIKE '%\"popup_owner\":1%'" ) ); // phpcs:ignore
			wp_cache_set( 'owner_popups', $ids, 'smartdeal', 300 );
		}
		return $ids;
	}

	/** «سارا عزیز، ۲۰ میلیون تومان اعتبار دارید»: the newest usable code of the signed-in customer. */
	public static function owner_popup( int $uid ): ?array {
		global $wpdb;
		$ids = $uid ? self::owner_campaigns() : array();
		if ( ! $ids ) {
			return null;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT i.* FROM ' . DB::t( 'issues' ) . ' i WHERE i.campaign_id IN (' . implode( ',', $ids ) . ') AND ' . Account::mine_sql( $uid ) . " AND i.code <> '' AND i.status IN ('issued','used') AND (i.expires_at IS NULL OR i.expires_at > %s) ORDER BY i.id DESC LIMIT 10", Util::now() ), ARRAY_A ); // phpcs:ignore
		foreach ( $rows as $i ) {
			$c    = Campaigns::get( (int) $i['campaign_id'] );
			$left = (float) $i['credit'] > 0 ? Credit::balance( (int) $i['id'] ) : 0.0;
			if ( ! $c || ( 'used' === $i['status'] && ( ! $left || ! $c['config']['coupon']['keep'] ) ) || ( (float) $i['credit'] > 0 && $left <= 0 ) ) {
				continue;
			}
			return array(
				'id'      => 'c' . (int) $i['id'],
				'v'       => 'a',
				'layout'  => 'modal',
				'title'   => ( $i['first_name'] ? $i['first_name'] . ' عزیز، ' : '' ) . ( $left ? Util::price( $left ) . ' اعتبار خرید دارید' : Campaigns::discount_text( $c['config'] ) . ' تخفیف دارید' ),
				'text'    => ( $c['config']['coupon']['auto_owner'] ? 'لازم نیست کد را وارد کنید؛ خودکار روی سبد خریدتان اعمال می‌شود.' : 'این کد را هنگام پرداخت وارد کنید.' ) . ( $i['expires_at'] ? ' مهلت: ' . Util::date( Util::ts( $i['expires_at'] ) ) : '' ),
				'code'    => $i['code'],
				'button'  => 'شروع خرید',
				'link'    => $c['config']['landing'] ?: wc_get_page_permalink( 'shop' ),
				'image'   => '',
				'color'   => '#8f1748',
				'trigger' => array( 'type' => 'delay', 'value' => 1 ),
				'device'  => 'all',
				'freq'    => array( 'per' => 'session', 'days' => 0, 'max' => 0 ),
			);
		}
		return null;
	}

	public static function save( int $id, string $name, int $priority, array $cfg ): int {
		global $wpdb;
		$data = array( 'name' => $name ?: 'پاپ‌آپ بدون نام', 'priority' => $priority, 'config' => wp_json_encode( $cfg, JSON_UNESCAPED_UNICODE ), 'updated_at' => Util::now() );
		if ( $id ) {
			$wpdb->update( DB::t( 'popups' ), $data, array( 'id' => $id ) );
		} else {
			$wpdb->insert( DB::t( 'popups' ), $data + array( 'created_at' => Util::now() ) );
			$id = (int) $wpdb->insert_id;
		}
		wp_cache_delete( 'popups', 'smartdeal' );
		DB::log( 'popup', $id, 'edit', $name );
		return $id;
	}

	public static function set_status( int $id, string $status ): void {
		global $wpdb;
		$wpdb->update( DB::t( 'popups' ), array( 'status' => 'active' === $status ? 'active' : 'paused' ), array( 'id' => $id ) );
		wp_cache_delete( 'popups', 'smartdeal' );
		DB::log( 'popup', $id, $status );
	}

	public static function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( DB::t( 'popups' ), array( 'id' => $id ) );
		wp_cache_delete( 'popups', 'smartdeal' );
		DB::log( 'popup', $id, 'delete' );
	}

	public static function sanitize( array $in ): array {
		$d    = self::defaults();
		$one  = static fn( $v, array $ok, string $def ): string => in_array( $v, $ok, true ) ? $v : $def;
		$face = static function ( $x ): array {
			$x = is_array( $x ) ? $x : array();
			return array(
				'title'  => sanitize_text_field( (string) ( $x['title'] ?? '' ) ),
				'text'   => sanitize_textarea_field( (string) ( $x['text'] ?? '' ) ),
				'button' => sanitize_text_field( (string) ( $x['button'] ?? '' ) ),
				'image'  => esc_url_raw( (string) ( $x['image'] ?? '' ) ),
				'color'  => (string) sanitize_hex_color( (string) ( $x['color'] ?? '' ) ),
			);
		};
		$groups = $in['audience']['groups'] ?? '';
		$groups = is_string( $groups ) ? json_decode( $groups, true ) : $groups;
		$w      = is_array( $in['where'] ?? null ) ? $in['where'] : array();
		return array(
			'layout'    => $one( $in['layout'] ?? '', array( 'modal', 'corner', 'bar' ), 'modal' ),
			'a'         => $face( $in['a'] ?? array() ),
			'ab'        => empty( $in['ab'] ) ? 0 : 1,
			'b'         => $face( $in['b'] ?? array() ),
			'success'   => sanitize_textarea_field( (string) ( $in['success'] ?? '' ) ),
			'campaign'  => absint( $in['campaign'] ?? 0 ),
			'link'      => esc_url_raw( (string) ( $in['link'] ?? '' ) ),
			'form'      => $one( $in['form'] ?? '', array( 'none', 'mobile', 'email' ), 'none' ),
			'delivery'  => $one( $in['delivery'] ?? '', array( 'show', 'message' ), 'show' ),
			'list'      => absint( $in['list'] ?? 0 ),
			'countdown' => empty( $in['countdown'] ) ? 0 : 1,
			'who'       => $one( $in['who'] ?? '', array( 'all', 'guests', 'users', 'segment' ), 'all' ),
			'audience'  => array( 'mode' => $one( $in['audience']['mode'] ?? '', array( 'lists', 'conditions', 'both' ), 'conditions' ), 'lists' => Util::ids( $in['audience']['lists'] ?? array() ), 'groups' => Segments::sanitize( $groups ) ),
			'where'     => array(
				'mode'        => $one( $w['mode'] ?? '', array( 'all', 'some' ), 'all' ),
				'types'       => array_values( array_intersect( array_keys( self::page_types() ), (array) ( $w['types'] ?? array() ) ) ),
				'products'    => Util::ids( $w['products'] ?? array() ),
				'cats'        => Util::ids( $w['cats'] ?? array() ),
				'urls'        => sanitize_textarea_field( (string) ( $w['urls'] ?? '' ) ),
				'ex_urls'     => sanitize_textarea_field( (string) ( $w['ex_urls'] ?? '' ) ),
				'ex_checkout' => empty( $w['ex_checkout'] ) ? 0 : 1,
			),
			'trigger'   => array( 'type' => $one( $in['trigger']['type'] ?? '', array( 'delay', 'scroll', 'exit' ), 'delay' ), 'value' => (int) min( 600, Util::amount( $in['trigger']['value'] ?? 5 ) ) ),
			'device'    => $one( $in['device'] ?? '', array( 'all', 'mobile', 'desktop' ), 'all' ),
			'freq'      => array( 'per' => $one( $in['freq']['per'] ?? '', array( 'always', 'session', 'days' ), 'days' ), 'days' => max( 1, (int) Util::amount( $in['freq']['days'] ?? 3 ) ), 'max' => (int) Util::amount( $in['freq']['max'] ?? 0 ) ),
			'start'     => Util::parse_date( (string) ( $in['start'] ?? '' ), (string) ( $in['start_t'] ?? '' ) ),
			'end'       => Util::parse_date( (string) ( $in['end'] ?? '' ), (string) ( ( $in['end_t'] ?? '' ) ?: '23:59' ) ),
		) + $d;
	}

	/** @return string[] */
	public static function problems( array $p ): array {
		$c   = $p['config'];
		$out = array();
		if ( '' === $c['a']['title'] && '' === $c['a']['text'] ) {
			$out[] = 'عنوان یا متن پاپ‌آپ را بنویسید.';
		}
		if ( $c['ab'] && '' === $c['b']['title'] && '' === $c['b']['text'] ) {
			$out[] = 'طرح B خالی است.';
		}
		$camp = $c['campaign'] ? Campaigns::get( $c['campaign'] ) : null;
		if ( $c['campaign'] && ( ! $camp || 'active' !== $camp['status'] ) ) {
			$out[] = 'کمپینِ کد این پاپ‌آپ فعال نیست.';
		}
		if ( 'message' === $c['delivery'] && $camp ) {
			if ( 'none' === $c['form'] ) {
				$out[] = 'برای ارسال کد با پیام، فرم موبایل یا ایمیل را روشن کنید.';
			} elseif ( empty( $camp['config'][ 'mobile' === $c['form'] ? 'sms' : 'email' ]['on'] ) ) {
				$out[] = 'در کمپینِ انتخاب‌شده، ' . ( 'mobile' === $c['form'] ? 'پیامک' : 'ایمیل' ) . ' روشن نیست؛ کد به بازدیدکننده نمی‌رسد.';
			}
		}
		if ( 'segment' === $c['who'] && ! $c['audience']['groups'] && ! $c['audience']['lists'] ) {
			$out[] = 'شرط یا گروه مشتریان را مشخص کنید.';
		}
		return $out;
	}

	public static function page_types(): array {
		return array( 'home' => 'صفحهٔ اصلی', 'shop' => 'فروشگاه', 'category' => 'دسته‌های محصول', 'product' => 'صفحهٔ محصول', 'cart' => 'سبد خرید', 'checkout' => 'تسویه حساب', 'account' => 'حساب کاربری', 'post' => 'نوشته و برگه' );
	}

	/* ---------- matching ---------- */

	/** What the current page is; printed into the page, so it is safe to cache. */
	public static function context(): array {
		$type = 'post';
		$cats = array();
		$id   = is_singular() ? (int) get_queried_object_id() : 0;
		if ( is_front_page() ) {
			$type = 'home';
		} elseif ( is_product() ) {
			$type = 'product';
			$cats = wc_get_product_cat_ids( $id );
		} elseif ( is_product_taxonomy() ) {
			$type = 'category';
			$term = get_queried_object();
			$cats = $term instanceof \WP_Term && 'product_cat' === $term->taxonomy ? array_merge( array( $term->term_id ), get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) ) : array();
		} elseif ( is_shop() ) {
			$type = 'shop';
		} elseif ( is_cart() ) {
			$type = 'cart';
		} elseif ( is_checkout() ) {
			$type = 'checkout';
		} elseif ( is_account_page() ) {
			$type = 'account';
		}
		return array( 'type' => $type, 'id' => $id, 'cats' => implode( ',', Util::ids( $cats ) ) );
	}

	public static function page_ok( array $w, string $type, int $id, array $cats, string $path ): bool {
		$hit = static function ( string $lines ) use ( $path ): bool {
			foreach ( preg_split( '/\R/', $lines ) ?: array() as $line ) {
				$line = rawurldecode( trim( (string) preg_replace( '#^https?://[^/]+#i', '', trim( $line ) ) ) );
				if ( '' !== $line && ( '/' === $line ? '/' === $path : false !== strpos( $path, $line ) ) ) {
					return true;
				}
			}
			return false;
		};
		if ( ( $w['ex_checkout'] && 'checkout' === $type ) || $hit( $w['ex_urls'] ) ) {
			return false;
		}
		if ( 'all' === $w['mode'] ) {
			return true;
		}
		return in_array( $type, $w['types'], true ) || ( $id && in_array( $id, $w['products'], true ) ) || array_intersect( $cats, $w['cats'] ) || $hit( $w['urls'] );
	}

	private static function visitor(): string {
		$v = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_key( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		if ( ! preg_match( '/^[a-z0-9]{20}$/', $v ) ) {
			$v = strtolower( wp_generate_password( 20, false ) );
			wc_setcookie( self::COOKIE, $v, time() + YEAR_IN_SECONDS, is_ssl(), true );
			$_COOKIE[ self::COOKIE ] = $v;
		}
		return $v;
	}

	private static function who_ok( array $c, array $person ): bool {
		switch ( $c['who'] ) {
			case 'guests':
				return ! $person;
			case 'users':
				return (bool) $person;
			case 'segment':
				return $person && Segments::matches( $c['audience'], $person );
		}
		return true;
	}

	private static function variant( array $p ): string {
		return $p['config']['ab'] && crc32( self::visitor() . '|' . $p['id'] ) % 2 ? 'b' : 'a';
	}

	/** Popups this visitor may see here. Device, timing and frequency are checked in the browser. */
	public static function ajax_get(): void {
		nocache_headers();
		// phpcs:disable WordPress.Security.NonceVerification -- read-only; pages may be cached.
		$type = sanitize_key( $_GET['type'] ?? '' );
		$id   = absint( $_GET['id'] ?? 0 );
		$cats = Util::ids( explode( ',', sanitize_text_field( wp_unslash( (string) ( $_GET['cats'] ?? '' ) ) ) ) );
		$path = rawurldecode( sanitize_text_field( wp_unslash( (string) ( $_GET['path'] ?? '/' ) ) ) );
		// phpcs:enable
		$uid    = get_current_user_id();
		$person = $uid ? Customers::person( $uid ) : array();
		$out    = array();
		$owner  = in_array( $type, array( 'cart', 'checkout' ), true ) ? null : self::owner_popup( $uid );
		if ( $owner ) {
			wp_send_json_success( array( $owner ) ); // Someone with a code in hand is not offered another one.
		}
		foreach ( self::live() as $p ) {
			$c = $p['config'];
			if ( ! self::page_ok( $c['where'], $type, $id, $cats, $path ) || ! self::who_ok( $c, $person ) ) {
				continue;
			}
			$camp = $c['campaign'] ? Campaigns::get( $c['campaign'] ) : null;
			if ( $c['campaign'] && ( ! $camp || 'active' !== $camp['status'] || ! Campaigns::in_dates( $camp ) ) ) {
				continue;
			}
			$v     = self::variant( $p );
			$face  = array_merge( $c['a'], 'b' === $v ? array_filter( $c['b'], 'strlen' ) : array() );
			$end   = $c['end'] ?: ( $camp ? $camp['config']['schedule']['end'] : 0 );
			$out[] = array(
				'id'        => $p['id'],
				'v'         => $v,
				'layout'    => $c['layout'],
				'title'     => $face['title'],
				'text'      => $face['text'],
				'button'    => $face['button'],
				'image'     => $face['image'],
				'color'     => $face['color'] ?: '#8f1748',
				'claim'     => $camp ? 1 : 0,
				'link'      => $c['link'],
				'form'      => $camp || $c['list'] ? $c['form'] : 'none',
				'consent'   => 'none' !== $c['form'] ? (string) Util::get( 'consent_label' ) : '',
				'left'      => $c['countdown'] && $end ? max( 0, $end - time() ) : 0,
				'trigger'   => $c['trigger'],
				'device'    => $c['device'],
				'freq'      => $c['freq'],
			);
			if ( count( $out ) >= 5 ) {
				break;
			}
		}
		if ( $out ) {
			self::visitor();
		}
		wp_send_json_success( $out );
	}

	public static function ajax_view(): void {
		global $wpdb;
		$id  = absint( $_POST['id'] ?? 0 ); // phpcs:ignore
		$col = 'b' === ( $_POST['v'] ?? '' ) ? 'views_b' : 'views_a'; // phpcs:ignore
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB::t( 'popups' ) . " SET $col = $col + 1 WHERE id = %d", $id ) ); // phpcs:ignore
		wp_die( '', '', array( 'response' => 204 ) );
	}

	/** Visitor pressed the button. No nonce (cached pages); limited per address and per contact instead. */
	public static function ajax_claim(): void {
		global $wpdb;
		nocache_headers();
		$fail = static function ( string $m ): void {
			wp_send_json_error( array( 'message' => $m ) );
		};
		// phpcs:disable WordPress.Security.NonceVerification
		$p = self::get( absint( $_POST['id'] ?? 0 ) );
		if ( ! $p || 'active' !== $p['status'] || ! empty( $_POST['website'] ) ) {
			$fail( 'این پیشنهاد دیگر فعال نیست.' );
		}
		$c = $p['config'];
		if ( ! Util::rate_limit( 'claim|' . Util::ip(), (int) apply_filters( 'smartdeal_claims_per_hour', 60 ), HOUR_IN_SECONDS ) ) {
			$fail( 'تعداد درخواست‌ها زیاد است؛ کمی بعد دوباره امتحان کنید.' );
		}
		$uid    = get_current_user_id();
		$person = $uid ? Customers::person( $uid ) : array();
		if ( ! self::who_ok( $c, $person ) ) {
			$fail( 'این پیشنهاد برای شما فعال نیست.' );
		}
		if ( 'none' !== $c['form'] ) {
			$raw     = sanitize_text_field( wp_unslash( (string) ( $_POST['contact'] ?? '' ) ) );
			$contact = 'mobile' === $c['form'] ? Util::mobile( $raw ) : Util::email( $raw );
			if ( '' === $contact ) {
				$fail( 'mobile' === $c['form'] ? 'شماره موبایل را درست وارد کنید؛ مثل ۰۹۱۲۳۴۵۶۷۸۹.' : 'نشانی ایمیل درست نیست.' );
			}
			if ( ! Util::rate_limit( 'claimto|' . $contact, 5, DAY_IN_SECONDS ) ) {
				$fail( 'برای این مشخصات امروز چند بار درخواست ثبت شده است.' );
			}
			$person[ $c['form'] ] = $contact;
			if ( ! empty( $_POST['consent'] ) ) {
				Account::guest_yes( $person['mobile'] ?? '', 'email' === $c['form'] ? $contact : '' );
			}
			if ( $c['list'] ) {
				Lists::import( $c['list'], $contact, $c['form'] );
			}
		}
		// phpcs:enable
		$person['visitor'] = self::visitor();
		$v    = self::variant( $p );
		$camp = $c['campaign'] ? Campaigns::get( $c['campaign'] ) : null;
		$done = static function ( bool $new ) use ( $p, $v ): void {
			global $wpdb;
			if ( $new ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB::t( 'popups' ) . " SET claims_$v = claims_$v + 1 WHERE id = %d", $p['id'] ) ); // phpcs:ignore
			}
		};
		if ( ! $camp ) {
			$done( true );
			wp_send_json_success( array( 'message' => $c['success'] ) );
		}
		if ( 'active' !== $camp['status'] || ! Campaigns::in_dates( $camp ) ) {
			$fail( 'این پیشنهاد به پایان رسیده است.' );
		}
		$by_message = 'message' === $c['delivery'];
		$r          = Runner::issue( $camp, $person, 'popup', array( 'contactless' => true, 'instant' => true, 'context' => 'popup:' . $p['id'] . ':' . $v ) );
		if ( empty( $r['issue'] ) ) {
			$fail( 'full' === $r['state'] ? 'ظرفیت این تخفیف تکمیل شد.' : 'صدور کد انجام نشد؛ دوباره امتحان کنید.' );
		}
		$issue = $r['issue'];
		if ( 'used' === $issue['status'] ) {
			$fail( 'شما قبلاً از این تخفیف استفاده کرده‌اید.' );
		}
		if ( 'revoked' === $issue['status'] || ( $issue['expires_at'] && Util::ts( $issue['expires_at'] ) < time() ) ) {
			$fail( 'مهلت استفاده از کد شما تمام شده است.' );
		}
		$done( 'new' === $r['state'] );
		Messages::kick();
		if ( $by_message ) {
			// The code itself is not shown: only the owner of the number receives it.
			wp_send_json_success( array( 'message' => 'new' === $r['state'] ? 'کد تخفیف برایتان ارسال شد.' : 'کد تخفیف قبلاً برای شما ارسال شده است.' ) );
		}
		if ( WC()->session ) {
			if ( ! WC()->session->has_session() ) {
				WC()->session->set_customer_session_cookie( true );
			}
			Coupons::set_pending( $issue['code'] );
		}
		wp_send_json_success( array( 'code' => $issue['code'], 'expiry' => $issue['expires_at'] ? Util::date( Util::ts( $issue['expires_at'] ) ) : '', 'message' => $c['success'] ) );
	}

	/** Orders and sales from codes handed out by each design of a popup. */
	public static function sales( int $id ): array {
		global $wpdb;
		$out = array( 'a' => array( 0, 0.0 ), 'b' => array( 0, 0.0 ) );
		foreach ( array( 'a', 'b' ) as $v ) {
			$row       = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) n, COALESCE(SUM(u.revenue),0) s FROM ' . DB::t( 'usages' ) . ' u JOIN ' . DB::t( 'issues' ) . ' i ON i.id = u.issue_id WHERE i.context = %s', "popup:$id:$v" ) ); // phpcs:ignore
			$out[ $v ] = array( (int) $row->n, (float) $row->s );
		}
		return $out;
	}
}
