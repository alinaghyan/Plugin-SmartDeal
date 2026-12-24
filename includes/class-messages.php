<?php
/**
 * Outgoing SMS/email queue: quiet hours, throttling, retries, delivery reports, opt-out.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Messages {
	public const STATUSES = array( 'queued' => 'در صف', 'sending' => 'در حال ارسال', 'sent' => 'ارسال‌شده', 'failed' => 'ناموفق', 'skipped' => 'رد شد', 'cancelled' => 'لغوشده' );
	public const DELIVERY = array( 'delivered' => 'رسیده', 'undelivered' => 'نرسیده', 'blocked' => 'مسدود توسط گیرنده', 'failed' => 'خطای مخابرات' );

	public static function init(): void {
		add_action( 'smartdeal_queue', array( self::class, 'process' ) );
		add_action( 'template_redirect', array( self::class, 'optout_page' ), 0 );
	}

	/** @return array<string,string> variable => label */
	public static function variables(): array {
		return array(
			'first_name'       => 'نام',
			'last_name'        => 'نام خانوادگی',
			'coupon_code'      => 'کد تخفیف',
			'discount_amount'  => 'مقدار تخفیف',
			'expiry_date'      => 'تاریخ انقضا',
			'shop_name'        => 'نام فروشگاه',
			'coupon_link'      => 'لینک اعمال کد',
			'occasion'         => 'مناسبت',
			'card_message'     => 'پیام کارت',
			'cart_link'        => 'لینک سبد رهاشده',
			'product_name'     => 'کالای رو به اتمام',
			'product_link'     => 'لینک کالای رو به اتمام',
			'unsubscribe_link' => 'لینک لغو دریافت',
		);
	}

	/* ---------- queue ---------- */

	public static function enqueue( int $campaign_id, int $issue_id, string $channel, string $to, bool $instant = false ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . DB::t( 'messages' ) . ' (campaign_id, issue_id, channel, recipient, due_at) VALUES (%d, %d, %s, %s, %s)', $campaign_id, $issue_id, $channel, $to, Util::gmt( $instant ? time() : self::window( time() ) ) ) ); // phpcs:ignore
	}

	/** Push a time into the allowed sending hours. */
	public static function window( int $ts ): int {
		$from = (int) Util::get( 'window_from' );
		$to   = (int) Util::get( 'window_to' );
		if ( $from >= $to ) {
			return $ts;
		}
		$h = (int) Util::raw_date( 'G', $ts );
		if ( $h < $from ) {
			return Util::day( $ts, 0, $from );
		}
		return $h >= $to ? Util::day( $ts, 1, $from ) : $ts;
	}

	/** Start the sender when something is due. */
	public static function kick(): void {
		global $wpdb;
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		$due = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . DB::t( 'messages' ) . " WHERE status = 'queued' AND due_at <= %s LIMIT 1", Util::now() ) ); // phpcs:ignore
		if ( $due && ! as_has_scheduled_action( 'smartdeal_queue', array(), Runner::GROUP ) ) {
			as_enqueue_async_action( 'smartdeal_queue', array(), Runner::GROUP );
		}
	}

	public static function process(): void {
		global $wpdb;
		$t     = DB::t( 'messages' );
		$claim = md5( uniqid( '', true ) . wp_rand() );
		// Sender died mid-flight: we cannot know whether it went out, so a person decides about resending.
		$wpdb->query( $wpdb->prepare( "UPDATE $t SET status = 'failed', error = %s WHERE status = 'sending' AND sent_at < %s", 'ارسال نیمه‌کاره ماند؛ وضعیت نامشخص است.', Util::now( -15 * MINUTE_IN_SECONDS ) ) ); // phpcs:ignore

		$limit = max( 1, (int) Util::get( 'batch' ) );
		$cap   = (int) Util::get( 'daily_cap' );
		$only  = '';
		if ( $cap ) {
			$sent = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE channel = 'sms' AND status = 'sent' AND sent_at >= %s", Util::gmt( Util::day( time() ) ) ) ); // phpcs:ignore
			if ( $sent >= $cap ) {
				$only = " AND channel = 'email'";
			} else {
				$limit = min( $limit, $cap - $sent );
			}
		}
		// Paused campaigns keep their messages waiting.
		$paused = $wpdb->get_col( 'SELECT id FROM ' . DB::t( 'campaigns' ) . " WHERE status = 'paused'" ); // phpcs:ignore
		$only  .= $paused ? ' AND campaign_id NOT IN (' . implode( ',', array_map( 'intval', $paused ) ) . ')' : '';
		$wpdb->query( $wpdb->prepare( "UPDATE $t SET status = 'sending', claim = %s, attempts = attempts + 1, sent_at = %s WHERE status = 'queued' AND due_at <= %s $only ORDER BY id LIMIT %d", $claim, Util::now(), Util::now(), $limit ) ); // phpcs:ignore
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE claim = %s AND status = 'sending'", $claim ), ARRAY_A ); // phpcs:ignore
		$start = microtime( true );
		foreach ( $rows as $m ) {
			if ( microtime( true ) - $start > 22 ) {
				$wpdb->update( $t, array( 'status' => 'queued', 'claim' => '', 'attempts' => max( 0, (int) $m['attempts'] - 1 ) ), array( 'id' => $m['id'] ) );
				continue;
			}
			self::deliver( $m );
		}
		if ( $rows ) {
			$more = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $t WHERE status = 'queued' AND due_at <= %s $only LIMIT 1", Util::now() ) ); // phpcs:ignore
			if ( $more ) {
				as_schedule_single_action( time() + MINUTE_IN_SECONDS, 'smartdeal_queue', array(), Runner::GROUP );
			}
		}
	}

	private static function deliver( array $m ): void {
		global $wpdb;
		$t     = DB::t( 'messages' );
		$c     = Campaigns::get( (int) $m['campaign_id'] );
		$issue = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'issues' ) . ' WHERE id = %d', $m['issue_id'] ), ARRAY_A ); // phpcs:ignore
		$skip  = '';
		if ( ! $c || ! $issue || 'cancelled' === $c['status'] || 'revoked' === $issue['status'] ) {
			$skip = 'کمپین یا کد لغو شده است.';
		} elseif ( self::opted_out( $m['recipient'] ) ) {
			$skip = 'گیرنده دریافت پیام را لغو کرده است.';
		} elseif ( $issue['expires_at'] && Util::ts( $issue['expires_at'] ) < time() ) {
			$skip = 'کد پیش از ارسال منقضی شد.';
		}
		if ( $skip ) {
			$wpdb->update( $t, array( 'status' => 'skipped', 'error' => $skip ), array( 'id' => $m['id'] ) );
			return;
		}
		$result = self::send( $c, $issue, $m['channel'], $m['recipient'] );
		if ( ! is_wp_error( $result ) ) {
			$wpdb->update( $t, array( 'status' => 'sent', 'sent_at' => Util::now(), 'provider_id' => substr( (string) $result, 0, 60 ), 'error' => '' ), array( 'id' => $m['id'] ) );
			return;
		}
		$retry = 'temporary' === $result->get_error_code() && (int) $m['attempts'] < max( 1, (int) Util::get( 'attempts' ) );
		$wpdb->update(
			$t,
			array(
				'status' => $retry ? 'queued' : 'failed',
				'due_at' => Util::now( $retry ? 5 * MINUTE_IN_SECONDS * (int) $m['attempts'] : 0 ),
				'error'  => mb_substr( $result->get_error_message(), 0, 250 ),
			),
			array( 'id' => $m['id'] )
		);
		wc_get_logger()->warning( $m['channel'] . ' #' . $m['id'] . ': ' . $result->get_error_message(), array( 'source' => 'smartdeal' ) );
	}

	/** Render and send now. @return string|\WP_Error provider message id. */
	public static function send( array $c, array $issue, string $channel, string $to ) {
		$vars = self::values( $c, $issue, $to );
		if ( 'sms' === $channel ) {
			$sms = $c['config']['sms'];
			if ( 'pattern' === $sms['mode'] ) {
				$tokens = array();
				foreach ( $sms['tokens'] as $token => $var ) {
					if ( '' !== $var ) {
						$tokens[ $token ] = $vars[ $var ] ?? '';
					}
				}
				return Sms::pattern( $to, $sms['template'], $tokens );
			}
			return Sms::text( $to, self::render( $sms['text'], $vars ) );
		}
		$e = $c['config']['email'];
		return Mailer::send(
			$to,
			self::render( $e['subject'], $vars ),
			self::render( $e['heading'], $vars ),
			self::render( $e['body'], array_map( 'esc_html', $vars ) ),
			array( 'code' => $vars['coupon_code'], 'expiry' => $issue['expires_at'] ? $vars['expiry_date'] : '', 'link' => $vars['cart_link'] ?: ( '' === $vars['coupon_code'] && $vars['product_link'] ? $vars['product_link'] : $vars['coupon_link'] ), 'unsubscribe' => $vars['unsubscribe_link'] )
		);
	}

	public static function values( array $c, array $issue, string $to ): array {
		$goods = Refill::words( (string) $issue['context'] );
		$goods = 'refill' === $c['kind'] && '' === $goods[0] ? array( 'نام کالا', home_url( '/' ) ) : $goods; // Test message.
		return array(
			'first_name'       => $issue['first_name'] ?: 'دوست',
			'last_name'        => $issue['last_name'],
			'coupon_code'      => $issue['code'],
			'discount_amount'  => ! empty( $issue['credit'] ) && (float) $issue['credit'] > 0 ? Util::price( Credit::balance( (int) $issue['id'] ) ) : Campaigns::discount_text( $c['config'] ),
			'expiry_date'      => $issue['expires_at'] ? Util::date( Util::ts( $issue['expires_at'] ) ) : 'بدون محدودیت',
			'shop_name'        => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
			'coupon_link'      => $issue['code'] ? Coupons::url( $issue['code'] ) : home_url( '/' ),
			'occasion'         => $c['config']['card']['occasion'],
			'card_message'     => $c['config']['card']['message'],
			'cart_link'        => 0 === strpos( (string) $issue['context'], 'cart:' ) ? Carts::url( substr( $issue['context'], 5 ) ) : '',
			'product_name'     => $goods[0],
			'product_link'     => $goods[1],
			'unsubscribe_link' => self::optout_url( $to ),
		);
	}

	public static function render( string $text, array $vars ): string {
		$map = array();
		foreach ( $vars as $k => $v ) {
			$map[ '{' . $k . '}' ] = $v;
		}
		return trim( strtr( $text, $map ) );
	}

	/** Put failed messages back in the queue. */
	public static function retry( array $where ): int {
		global $wpdb;
		$n = $wpdb->update( DB::t( 'messages' ), array( 'status' => 'queued', 'attempts' => 0, 'claim' => '', 'error' => '', 'due_at' => Util::gmt( self::window( time() ) ) ), $where + array( 'status' => 'failed' ) );
		self::kick();
		return (int) $n;
	}

	/**
	 * Send the campaign's message again to everyone who has not used the code. Nobody is reminded twice in a day.
	 */
	public static function remind( int $campaign_id ): int {
		global $wpdb;
		$n = (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . DB::t( 'messages' ) . ' m JOIN ' . DB::t( 'issues' ) . " i ON i.id = m.issue_id SET m.status = 'queued', m.attempts = 0, m.claim = '', m.error = '', m.delivery = '', m.provider_id = '', m.due_at = %s WHERE m.campaign_id = %d AND i.status = 'issued' AND (i.expires_at IS NULL OR i.expires_at > %s) AND ((m.status = 'sent' AND m.sent_at < %s) OR m.status = 'failed')", // phpcs:ignore
				Util::gmt( self::window( time() ) ),
				$campaign_id,
				Util::now(),
				Util::now( -DAY_IN_SECONDS )
			)
		);
		DB::log( 'campaign', $campaign_id, 'remind', $n . ' پیام' );
		self::kick();
		return $n;
	}

	public static function check_delivery(): void {
		global $wpdb;
		$t   = DB::t( 'messages' );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT provider_id FROM $t WHERE channel = 'sms' AND status = 'sent' AND delivery = '' AND provider_id <> '' AND sent_at BETWEEN %s AND %s ORDER BY id LIMIT 200", Util::now( -2 * DAY_IN_SECONDS ), Util::now( -2 * MINUTE_IN_SECONDS ) ) ); // phpcs:ignore
		foreach ( $ids ? Sms::delivery( $ids ) : array() as $id => $state ) {
			$wpdb->update( $t, array( 'delivery' => $state ), array( 'provider_id' => $id, 'channel' => 'sms' ) );
		}
	}

	/* ---------- consent and opt-out ---------- */

	/** May marketing go to this person? */
	public static function allowed( array $p ): bool {
		$contacts = array_filter( array( $p['mobile'] ?? '', $p['email'] ?? '' ) );
		foreach ( $contacts as $k ) {
			if ( self::opted_out( $k ) ) {
				return false;
			}
		}
		if ( ! Util::get( 'consent_need' ) ) {
			return true;
		}
		$row = Customers::find( (int) ( $p['user_id'] ?? 0 ), (string) ( $p['mobile'] ?? '' ), (string) ( $p['email'] ?? '' ) );
		return $row && (int) $row['consent'];
	}

	public static function opted_out( string $contact ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . DB::t( 'optout' ) . ' WHERE contact = %s', $contact ) ); // phpcs:ignore
	}

	public static function set_optout( string $contact, bool $out ): void {
		global $wpdb;
		if ( '' === $contact ) {
			return;
		}
		if ( $out ) {
			$wpdb->replace( DB::t( 'optout' ), array( 'contact' => $contact, 'created_at' => Util::now() ) );
		} else {
			$wpdb->delete( DB::t( 'optout' ), array( 'contact' => $contact ) );
		}
	}

	private static function sign( string $contact ): string {
		return substr( hash_hmac( 'sha256', 'optout|' . $contact, wp_salt( 'auth' ) ), 0, 10 );
	}

	public static function optout_url( string $contact ): string {
		return home_url( '/?sdx=' . rtrim( strtr( base64_encode( $contact ), '+/', '-_' ), '=' ) . '.' . self::sign( $contact ) ); // phpcs:ignore
	}

	/** Confirmation page: link previews and scanners open links, so only the button unsubscribes. */
	public static function optout_page(): void {
		if ( empty( $_GET['sdx'] ) || ! is_string( $_GET['sdx'] ) ) { // phpcs:ignore
			return;
		}
		nocache_headers();
		$parts   = explode( '.', sanitize_text_field( wp_unslash( $_GET['sdx'] ) ) ); // phpcs:ignore
		$contact = (string) base64_decode( strtr( $parts[0], '-_', '+/' ), true ); // phpcs:ignore
		if ( 2 !== count( $parts ) || '' === $contact || ! hash_equals( self::sign( $contact ), $parts[1] ) ) {
			wp_die( 'این لینک معتبر نیست.', 'لغو دریافت پیام', array( 'response' => 400 ) );
		}
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			self::set_optout( $contact, true );
			wp_die( '<p>انجام شد. دیگر پیام تبلیغاتی از ' . esc_html( get_bloginfo( 'name' ) ) . ' دریافت نمی‌کنید.</p>', 'لغو دریافت پیام', array( 'response' => 200 ) );
		}
		wp_die( '<form method="post"><p>دریافت پیام‌های تخفیف ' . esc_html( get_bloginfo( 'name' ) ) . ' برای <bdi dir="ltr">' . esc_html( $contact ) . '</bdi> لغو شود؟</p><p><button class="button" type="submit">بله، لغو شود</button></p></form>', 'لغو دریافت پیام', array( 'response' => 200 ) );
	}
}
