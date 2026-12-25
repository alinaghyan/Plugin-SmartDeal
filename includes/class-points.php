<?php
/**
 * Loyalty points: a signed ledger per account. Points become money only when the customer moves them to the wallet.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Points {
	public const TYPES = array( 'order' => 'خرید', 'return' => 'برگشت خرید', 'signup' => 'عضویت', 'review' => 'ثبت نظر', 'wheel' => 'گردونهٔ شانس', 'spin' => 'چرخاندن گردونه', 'redeem' => 'تبدیل به کیف پول', 'manual' => 'فروشگاه', 'expire' => 'تمام شدن مهلت' );

	public static function init(): void {
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_order' ), 75 );
		add_action( 'woocommerce_order_refunded', array( self::class, 'on_order' ), 75 );
		add_action( 'user_register', array( self::class, 'on_signup' ), 60 );
		add_action( 'comment_post', static function ( $id, $approved ): void {
			if ( 1 === $approved || '1' === $approved ) {
				self::on_review( get_comment( $id ) );
			}
		}, 30, 2 );
		add_action( 'comment_unapproved_to_approved', array( self::class, 'on_review' ) );
		add_action( 'comment_spam_to_approved', array( self::class, 'on_review' ) );
		add_action( 'template_redirect', array( self::class, 'handle' ), 5 );
		add_action( 'deleted_user', array( self::class, 'forget_user' ) );
	}

	public static function on(): bool {
		return (bool) Util::get( 'pt_on' );
	}

	/* ---------- ledger ---------- */

	public static function balance( int $uid ): int {
		global $wpdb;
		return $uid ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(delta),0) FROM ' . DB::t( 'points' ) . ' WHERE user_id = %d AND due_at <= %s', $uid, Util::now() ) ) : 0; // phpcs:ignore
	}

	/** Points of finished orders that wait for the return period. */
	public static function coming( int $uid ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(delta),0) FROM ' . DB::t( 'points' ) . ' WHERE user_id = %d AND due_at > %s', $uid, Util::now() ) ); // phpcs:ignore
	}

	/** One row; a repeated key changes nothing. @return int row id, 0 = already there */
	private static function add( int $uid, int $delta, string $type, string $key, string $note = '', int $order = 0, string $due = '' ): int {
		global $wpdb;
		if ( ! $uid || 0 === $delta ) {
			return 0;
		}
		$n = (int) $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . DB::t( 'points' ) . ' (user_id, delta, type, dedupe, note, order_id, actor, due_at, created_at) VALUES (%d, %d, %s, %s, %s, %d, %d, %s, %s)', $uid, $delta, $type, $key, mb_substr( $note, 0, 180 ), $order, get_current_user_id(), $due ?: Util::now(), Util::now() ) ); // phpcs:ignore
		return $n ? (int) $wpdb->insert_id : 0;
	}

	/** @return mixed */
	private static function locked( int $uid, callable $work ) {
		return Wallet::locked( 'points' . $uid, $work );
	}

	public static function give( int $uid, int $n, string $type, string $key, string $note = '' ): bool {
		return $n > 0 && self::add( $uid, $n, $type, $key, $note ) > 0;
	}

	/** Take points if there are enough of them. */
	public static function spend( int $uid, int $n, string $type, string $key, string $note = '' ): bool {
		return $n > 0 && (bool) self::locked( $uid, static fn(): bool => self::balance( $uid ) >= $n && self::add( $uid, -$n, $type, $key, $note ) > 0 );
	}

	/** The shop's own change; never below zero. @return int what really moved */
	public static function manual( int $uid, int $n, string $note ): int {
		return (int) self::locked(
			$uid,
			static function () use ( $uid, $n, $note ): int {
				$n = $n < 0 ? -min( -$n, max( 0, self::balance( $uid ) ) ) : $n;
				return $n && self::add( $uid, $n, 'manual', 'manual-' . wp_generate_uuid4(), $note ) ? $n : 0;
			}
		);
	}

	/* ---------- earning ---------- */

	/** Points for this much money. */
	public static function worth( float $base ): int {
		$per = (float) Util::get( 'pt_per' );
		return self::on() && $per > 0 ? (int) floor( $base / $per + 0.000001 ) : 0;
	}

	public static function on_order( $order_id ): void {
		global $wpdb;
		$order = wc_get_order( $order_id );
		$uid   = $order instanceof \WC_Order && 'shop_order' === $order->get_type() ? (int) $order->get_customer_id() : 0;
		if ( ! $uid ) {
			return;
		}
		self::locked(
			$uid,
			static function () use ( $order, $uid, $wpdb ): void {
				$t    = DB::t( 'points' );
				$id   = $order->get_id();
				$row  = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, COALESCE(SUM(delta),0) s, MAX(due_at) due FROM $t WHERE order_id = %d AND type IN ('order','return')", $id ) ); // phpcs:ignore
				$have  = (int) $row->s;
				$first = (int) $wpdb->get_var( $wpdb->prepare( "SELECT delta FROM $t WHERE order_id = %d AND type = 'order' ORDER BY id LIMIT 1", $id ) ); // phpcs:ignore
				$paid = $order->has_status( wc_get_is_paid_statuses() );
				if ( ! $row->n && ( ! self::on() || ! $order->has_status( 'completed' ) || Abuse::blocked( Runner::order_person( $order ) ) ) ) {
					return;
				}
				$want = 0;
				if ( $paid ) { // New rates are for new orders; only a refund changes an old one.
					$want = $first && ( ! self::on() || ! (float) $order->get_total_refunded() ) ? $first : self::worth( Rewards::base( $order )['base'] );
					$want = $first ? min( $first, $want ) : $want;
				}
				$key  = 'order-' . $id . '-' . ( 1 + (int) $row->n );
				$name = 'سفارش ' . Util::fa( '#' . $order->get_order_number() );
				if ( $want > $have ) {
					self::add( $uid, $want - $have, 'order', $key, $name, $id, Util::now( DAY_IN_SECONDS * (int) Util::get( 'cb_delay' ) ) );
				} elseif ( $want < $have ) {
					$soon = $row->due && $row->due > Util::now(); // Not usable yet: cancel it on its own day.
					$back = $soon ? $have - $want : min( $have - $want, max( 0, self::balance( $uid ) ) );
					self::add( $uid, -$back, 'return', $key, $name, $id, $soon ? (string) $row->due : '' );
				}
			}
		);
		Rewards::forget();
	}

	/** Only people who registered themselves; accounts made by staff or by an import get nothing. */
	public static function on_signup( $uid ): void {
		$n = (int) Util::get( 'pt_signup' );
		if ( self::on() && $n > 0 && ! is_user_logged_in() && ! wp_doing_cron() && ( ! is_admin() || wp_doing_ajax() ) ) {
			self::give( (int) $uid, $n, 'signup', 'signup-' . (int) $uid );
		}
	}

	/** One approved review per product, from somebody who bought it. */
	public static function on_review( $c ): void {
		$n = (int) Util::get( 'pt_review' );
		if ( ! self::on() || $n < 1 || ! $c instanceof \WP_Comment || ! $c->user_id || $c->comment_parent || 'product' !== get_post_type( (int) $c->comment_post_ID ) ) {
			return;
		}
		$user = get_userdata( (int) $c->user_id );
		if ( $user && wc_customer_bought_product( $user->user_email, $user->ID, (int) $c->comment_post_ID ) && ! Abuse::blocked( Customers::person( $user->ID ) ) ) {
			self::give( $user->ID, $n, 'review', 'review-' . $user->ID . '-' . (int) $c->comment_post_ID, html_entity_decode( get_the_title( (int) $c->comment_post_ID ), ENT_QUOTES, 'UTF-8' ) );
		}
	}

	/* ---------- to the wallet ---------- */

	/** Money for these points. */
	public static function money( int $points ): float {
		$unit = 10 ** wc_get_price_decimals();
		return floor( $points * (float) Util::get( 'pt_value' ) * $unit + 0.0001 ) / $unit;
	}

	public static function can_redeem(): bool {
		return self::on() && Wallet::on() && (float) Util::get( 'pt_value' ) > 0;
	}

	/** @return float|\WP_Error money that reached the wallet */
	public static function redeem( int $uid, int $n ) {
		$min = max( 1, (int) Util::get( 'pt_min' ) );
		if ( ! self::can_redeem() || Abuse::blocked( Customers::person( $uid ) ) ) {
			return new \WP_Error( 'points', 'تبدیل امتیاز برای این حساب باز نیست.' );
		}
		if ( $n < $min ) {
			return new \WP_Error( 'points', 'حداقل ' . Util::num( $min ) . ' امتیاز را می‌شود تبدیل کرد.' );
		}
		if ( self::money( $n ) <= 0 ) {
			return new \WP_Error( 'points', 'این تعداد امتیاز ارزش پولی ندارد.' );
		}
		$key = 'redeem-' . wp_generate_uuid4();
		if ( ! self::spend( $uid, $n, 'redeem', $key, Util::price( self::money( $n ) ) ) ) {
			return new \WP_Error( 'points', 'امتیاز شما کافی نیست.' );
		}
		$got = Wallet_Batch::single( $uid, '', self::money( $n ), $key, 'تبدیل ' . Util::num( $n ) . ' امتیاز', false, 'points' );
		if ( $got <= 0 ) {
			self::add( $uid, $n, 'redeem', $key . '-back', 'تبدیل انجام نشد' );
			return new \WP_Error( 'points', 'واریز به کیف پول انجام نشد و امتیازتان برگشت. دوباره امتحان کنید.' );
		}
		return $got;
	}

	public static function handle(): void {
		if ( empty( $_POST['smartdeal_redeem'] ) || ! is_user_logged_in() || ! wp_verify_nonce( sanitize_key( $_POST['_sdp'] ?? '' ), 'smartdeal_redeem' ) ) {
			return;
		}
		$n   = (int) Util::amount( sanitize_text_field( wp_unslash( (string) ( is_scalar( $_POST['points'] ?? '' ) ? $_POST['points'] ?? '' : '' ) ) ) );
		$got = self::redeem( get_current_user_id(), $n );
		is_wp_error( $got ) ? wc_add_notice( $got->get_error_message(), 'error' ) : wc_add_notice( Util::price( $got ) . ' به کیف پولتان اضافه شد.' );
		wp_safe_redirect( wc_get_account_endpoint_url( Rewards::ENDPOINT ) );
		exit;
	}

	/* ---------- end of life ---------- */

	/** Points earned before $before that nothing has used yet; the oldest are always used first. */
	private static function stale( string $before, int $uid = 0 ): array {
		global $wpdb;
		$one = $uid ? $wpdb->prepare( ' WHERE user_id = %d', $uid ) : '';
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, SUM(IF(delta > 0 AND due_at < %s, delta, 0)) - SUM(IF(delta < 0, -delta, 0)) n FROM ' . DB::t( 'points' ) . $one . ' GROUP BY user_id HAVING n > 0 LIMIT 2000', $before ) ); // phpcs:ignore
	}

	private static function cut( int $ahead = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', (int) strtotime( '-' . (int) Util::get( 'pt_months' ) . ' months', time() + $ahead ) );
	}

	public static function expire(): void {
		if ( ! self::on() || ! (int) Util::get( 'pt_months' ) ) {
			return;
		}
		$cut = self::cut();
		foreach ( self::stale( $cut ) as $r ) {
			self::locked(
				(int) $r->user_id,
				static function () use ( $r, $cut ): void {
					$n = (int) ( self::stale( $cut, (int) $r->user_id )[0]->n ?? 0 );
					$n = min( $n, self::balance( (int) $r->user_id ) );
					if ( $n > 0 ) {
						self::add( (int) $r->user_id, -$n, 'expire', 'expire-' . (int) $r->user_id . '-' . Util::raw_date( 'Ymd', time() ) );
					}
				}
			);
		}
	}

	/** Points that end in the next 30 days. */
	public static function ending( int $uid ): int {
		return (int) Util::get( 'pt_months' ) ? min( self::balance( $uid ), (int) ( self::stale( self::cut( 30 * DAY_IN_SECONDS ), $uid )[0]->n ?? 0 ) ) : 0;
	}

	public static function forget_user( $uid ): void {
		global $wpdb;
		$wpdb->delete( DB::t( 'points' ), array( 'user_id' => (int) $uid ) );
		$wpdb->delete( DB::t( 'spins' ), array( 'user_id' => (int) $uid ) );
	}

	/* ---------- lists ---------- */

	/** @return array{points:int,money:float,people:int,redeemed:float} */
	public static function totals(): array {
		global $wpdb;
		$r = $wpdb->get_row( 'SELECT COALESCE(SUM(delta),0) s, COUNT(DISTINCT user_id) n FROM ' . DB::t( 'points' ) ); // phpcs:ignore
		$m = (float) $wpdb->get_var( 'SELECT COALESCE(SUM(total),0) FROM ' . DB::t( 'wallet_batches' ) . " WHERE source = 'points' AND status = 'done'" ); // phpcs:ignore
		return array( 'points' => (int) $r->s, 'money' => self::money( max( 0, (int) $r->s ) ), 'people' => (int) $r->n, 'redeemed' => $m );
	}

	/** @return array<int,array{user_id:int,n:int}> */
	public static function top( int $limit = 10 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, SUM(delta) n FROM ' . DB::t( 'points' ) . ' WHERE due_at <= %s GROUP BY user_id HAVING n > 0 ORDER BY n DESC LIMIT %d', Util::now(), $limit ), ARRAY_A ); // phpcs:ignore
	}

	/** Customer's part of the club page. */
	public static function section( int $uid ): void {
		global $wpdb;
		$have = self::balance( $uid );
		$soon = self::coming( $uid );
		$end  = self::ending( $uid );
		$min  = max( 1, (int) Util::get( 'pt_min' ) );
		echo '<section class="smartdeal-club"><p class="smartdeal-club__now"><span>امتیاز شما</span><strong>' . esc_html( Util::num( $have ) ) . '</strong>' . ( self::can_redeem() && $have ? '<span>' . esc_html( 'برابر ' . Util::price( self::money( $have ) ) ) . '</span>' : '' ) . '</p>';
		if ( $soon > 0 ) {
			echo '<p>' . esc_html( Util::num( $soon ) . ' امتیاز خرید اخیرتان بعد از پایان مهلت مرجوعی اضافه می‌شود.' ) . '</p>';
		}
		if ( $end > 0 ) {
			echo '<p>' . esc_html( Util::num( $end ) . ' امتیاز تا ۳۰ روز دیگر تمام می‌شود.' ) . '</p>';
		}
		if ( self::can_redeem() ) {
			if ( $have >= $min ) {
				echo '<form method="post" class="smartdeal-redeem"><label for="sd-points">چند امتیاز به پول تبدیل شود؟</label><div><input class="input-text" id="sd-points" name="points" inputmode="numeric" value="' . (int) $have . '"><button class="button" name="smartdeal_redeem" value="1">به کیف پولم برود</button></div>' . wp_nonce_field( 'smartdeal_redeem', '_sdp', true, false ) . '</form>'; // phpcs:ignore
			} else {
				echo '<p>' . esc_html( Util::num( $min - $have ) . ' امتیاز دیگر جمع کنید تا بتوانید به پول تبدیلش کنید.' ) . '</p>';
			}
		}
		$ways = array();
		if ( (float) Util::get( 'pt_per' ) > 0 ) {
			$ways[] = 'هر ' . Util::price( Util::get( 'pt_per' ) ) . ' خرید: ۱ امتیاز';
		}
		if ( (int) Util::get( 'pt_review' ) ) {
			$ways[] = 'نظر برای کالایی که خریده‌اید: ' . Util::num( Util::get( 'pt_review' ) ) . ' امتیاز';
		}
		echo '<ul class="smartdeal-ways"><li>' . implode( '</li><li>', array_map( 'esc_html', $ways ) ) . '</li></ul></section>';
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'points' ) . ' WHERE user_id = %d ORDER BY id DESC LIMIT 20', $uid ), ARRAY_A ); // phpcs:ignore
		if ( $rows ) {
			echo '<h3>گردش امتیاز</h3><table class="shop_table shop_table_responsive"><thead><tr><th>تاریخ</th><th>بابت</th><th>امتیاز</th></tr></thead><tbody>';
			foreach ( $rows as $r ) {
				echo '<tr><td data-title="تاریخ">' . esc_html( Util::date( Util::ts( $r['created_at'] ) ) ) . '</td><td data-title="بابت">' . esc_html( ( self::TYPES[ $r['type'] ] ?? '' ) . ( '' !== $r['note'] ? '، ' . $r['note'] : '' ) ) . '</td><td data-title="امتیاز">' . esc_html( ( $r['delta'] < 0 ? '− ' : '+ ' ) . Util::num( abs( (int) $r['delta'] ) ) ) . ( $r['due_at'] > Util::now() ? '<small> از ' . esc_html( Util::date( Util::ts( $r['due_at'] ) ) ) . '</small>' : '' ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
	}
}
