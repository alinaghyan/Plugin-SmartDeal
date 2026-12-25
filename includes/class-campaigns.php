<?php
/**
 * Campaign model: storage, form sanitising, ready-made templates and scheduling maths.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Campaigns {
	public const STATUSES = array( 'draft' => 'پیش‌نویس', 'active' => 'فعال', 'paused' => 'متوقف', 'finished' => 'پایان‌یافته', 'cancelled' => 'لغوشده' );

	private static array $cache = array();

	/** @return array<string,array{label:string,desc:string}> */
	public static function kinds(): array {
		return array(
			'public'          => array( 'label' => 'تخفیف سایت', 'desc' => 'کد عمومی، یا تخفیف خودکار سبد بدون نیاز به کد' ),
			'once'            => array( 'label' => 'ارسال زمان‌بندی‌شده', 'desc' => 'ارسال کد به گروهی از مشتریان، یک‌بار یا تکرارشونده' ),
			'birthday'        => array( 'label' => 'تولد مشتری', 'desc' => 'هر سال، چند روز مانده به تولد' ),
			'welcome'         => array( 'label' => 'خوشامدگویی', 'desc' => 'بعد از عضویت مشتری جدید' ),
			'segment'         => array( 'label' => 'گروه خودکار مشتریان', 'desc' => 'هر روز بررسی می‌شود و هرکس وارد شرایط شد پیام می‌گیرد' ),
			'refill'          => array( 'label' => 'یادآوری خرید دوباره', 'desc' => 'نزدیک تمام شدن کالای مصرفی که مشتری خریده' ),
			'purchase'        => array( 'label' => 'بعد از خرید', 'desc' => 'چند روز پس از تکمیل سفارش' ),
			'cart'            => array( 'label' => 'سبد رهاشده', 'desc' => 'وقتی مشتری سبد را رها می‌کند' ),
			'referral_friend' => array( 'label' => 'هدیهٔ دوست معرفی‌شده', 'desc' => 'کد خرید اول برای کسی که با لینک معرفی می‌آید' ),
			'referral_reward' => array( 'label' => 'جایزهٔ معرف', 'desc' => 'وقتی دوستِ معرفی‌شده اولین خریدش را کامل کرد' ),
			'popup'           => array( 'label' => 'کد پاپ‌آپ', 'desc' => 'کدی که بازدیدکننده از پاپ‌آپ می‌گیرد' ),
			'thanks'          => array( 'label' => 'کارت تشکر داخل بسته', 'desc' => 'کدهای کارت تشکر افزونهٔ فاکتور؛ مقدارش از همان افزونه می‌آید' ),
			'wheel'           => array( 'label' => 'گردونهٔ شانس', 'desc' => 'کدهای جایزهٔ گردونه؛ مقدار هر کد از همان جایزه می‌آید' ),
			'bundle'          => array( 'label' => 'خرید یک‌جا', 'desc' => 'تخفیف خودکار کالاهایی که با یک دکمه با هم به سبد رفته‌اند؛ درصدش در افزونهٔ پیشنهادگر است' ),
			'bulk'            => array( 'label' => 'تولید انبوه کد', 'desc' => 'ساخت چند کد یک‌بارمصرف برای چاپ یا توزیع' ),
		);
	}

	public static function defaults(): array {
		return array(
			'schedule' => array( 'start' => 0, 'end' => 0, 'send_at' => 0, 'repeat' => 'none', 'hour' => 10 ),
			'trig'     => array( 'days_before' => 3, 'delay' => 60, 'cooldown' => 90, 'min_order' => 0, 'min_cart' => 0 ),
			'audience' => array( 'mode' => 'all', 'lists' => array(), 'groups' => array() ),
			'coupon'   => array(
				'mode'         => 'unique', // unique|shared|none.
				'code'         => '',
				'pattern'      => 'SD-######',
				'type'         => 'percent', // percent|fixed|fixed_product|tiers|credit|none.
				'amount'       => 10,
				'max_discount' => 0,
				'tiers'        => array( 'by' => 'amount', 'kind' => 'percent', 'rows' => array() ),
				'free_ship'    => 0,
				'valid_days'   => 7,
				'usage_limit'  => 0,
				'per_user'     => 1,
				'max_codes'    => 0,
				'stackable'    => 0,
				'auto'         => 0,
				'owner_only'   => 1,
				'auto_owner'   => 0,
				'popup_owner'  => 0,
				'keep'         => 1,
				'below_cost'   => 0,
				'holdout'      => 0, // Percent of the audience that gets nothing, to measure the campaign.
			),
			'rules'    => array(
				'min_amount'  => 0,
				'max_amount'  => 0,
				'min_qty'     => 0,
				'max_qty'     => 0,
				'item_min'    => 0,
				'item_max'    => 0,
				'products'    => array(),
				'ex_products' => array(),
				'cats'        => array(),
				'ex_cats'     => array(),
				'tags'        => array(),
				'ex_tags'     => array(),
				'brands'      => array(),
				'ex_brands'   => array(),
				'attrs'       => array(),
				'ex_attrs'    => array(),
				'lists'       => array(),
				'ex_sale'     => 0,
				'only_variable' => 0,
				'ex_variable' => 0,
				'first_order' => 0,
				'logged_in'   => 0,
				'payments'    => array(),
				'shippings'   => array(),
				'weekdays'    => array(),
				'hour_from'   => '',
				'hour_to'     => '',
			),
			'card'     => array( 'occasion' => '', 'message' => '', 'from' => '' ),
			'landing'  => '',
			'sms'      => array( 'on' => 0, 'mode' => 'text', 'text' => '', 'template' => '', 'tokens' => array( 'token' => 'coupon_code', 'token2' => '', 'token3' => '', 'token10' => 'first_name', 'token20' => '' ) ),
			'email'    => array( 'on' => 0, 'subject' => '', 'heading' => '', 'body' => '' ),
		);
	}

	/* ---------- templates ---------- */

	/** @return array<string,array> name, kind, icon, desc, config overrides. */
	public static function templates(): array {
		$sms = static fn( string $t ): array => array( 'on' => 1, 'text' => $t . "\n{unsubscribe_link}" );
		$inactive = max( 1, (int) Util::get( 'inactive_days' ) );
		return array(
			'cart_auto' => array( 'name' => 'تخفیف خرید بالای یک مبلغ', 'kind' => 'public', 'icon' => 'cart', 'desc' => 'بدون کد، خودکار روی سبد', 'config' => array( 'coupon' => array( 'mode' => 'shared', 'auto' => 1, 'amount' => 10, 'per_user' => 0 ), 'rules' => array( 'min_amount' => 1000000 ) ) ),
			'tiers'     => array( 'name' => 'تخفیف پلکانی', 'kind' => 'public', 'icon' => 'steps', 'desc' => 'هرچه سبد بزرگ‌تر، تخفیف بیشتر', 'config' => array( 'coupon' => array( 'mode' => 'shared', 'auto' => 1, 'type' => 'tiers', 'per_user' => 0, 'tiers' => array( 'by' => 'amount', 'kind' => 'percent', 'rows' => array( array( 1000000, 5 ), array( 3000000, 10 ), array( 5000000, 15 ) ) ) ) ) ),
			'public'    => array( 'name' => 'کد عمومی', 'kind' => 'public', 'icon' => 'tag', 'desc' => 'یک کد برای همه', 'config' => array( 'coupon' => array( 'mode' => 'shared', 'code' => 'OFF10' ) ) ),
			'list'      => array( 'name' => 'ارسال به گروه موبایل یا کد ملی', 'kind' => 'once', 'icon' => 'list', 'desc' => 'کد اختصاصی برای هر نفرِ گروه', 'config' => array( 'audience' => array( 'mode' => 'lists' ), 'sms' => $sms( "{first_name} عزیز، کد تخفیف {discount_amount} شما: {coupon_code}\nاعتبار تا {expiry_date}\n{coupon_link}" ) ) ),
			'corporate' => array( 'name' => 'اعتبار سازمانی', 'kind' => 'once', 'icon' => 'building', 'desc' => 'شرکتی برای کارکنانش اعتبار خرید می‌دهد؛ با اکسل', 'config' => array( 'audience' => array( 'mode' => 'lists' ), 'coupon' => array( 'type' => 'credit', 'amount' => 20000000, 'pattern' => 'ORG-########', 'valid_days' => 60, 'auto_owner' => 1, 'popup_owner' => 1, 'keep' => 1 ), 'email' => array( 'on' => 1, 'subject' => '{discount_amount} اعتبار خرید برای شما فعال شد', 'heading' => '{first_name} عزیز، اعتبار خرید شما آماده است', 'body' => 'با {discount_amount} اعتبار می‌توانید از {shop_name} خرید کنید. کافی است با شماره موبایل خودتان وارد سایت شوید؛ اعتبار خودکار روی سبد خرید اعمال می‌شود.' ), 'sms' => $sms( "{first_name} عزیز، {discount_amount} اعتبار خرید از {shop_name} برای شما فعال شد.\nکد: {coupon_code}\nتا {expiry_date}\nبا همین شماره وارد شوید تا خودکار اعمال شود:\n{coupon_link}" ) ) ),
			'filter'    => array( 'name' => 'ارسال به مشتریان فیلترشده', 'kind' => 'once', 'icon' => 'filter', 'desc' => 'مثلاً عضوهای یک بازهٔ تاریخ یا خریدهای بالای یک مبلغ', 'config' => array( 'audience' => array( 'mode' => 'conditions', 'groups' => array( array( array( 'f' => 'spent', 'op' => 'gte', 'v' => 5000000, 'v2' => 0 ) ) ) ), 'sms' => $sms( "{first_name} عزیز، به پاس همراهی شما {discount_amount} تخفیف: {coupon_code}\nتا {expiry_date}" ) ) ),
			'birthday'  => array( 'name' => 'تخفیف تولد', 'kind' => 'birthday', 'icon' => 'cake', 'desc' => '۳ روز قبل تا ۷ روز بعد از تولد', 'config' => array( 'coupon' => array( 'pattern' => 'TV-######', 'amount' => 15, 'valid_days' => 7 ), 'sms' => $sms( "{first_name} عزیز، تولدت مبارک! هدیهٔ {shop_name}: {discount_amount} تخفیف با کد {coupon_code}\nتا {expiry_date}" ) ) ),
			'welcome'   => array( 'name' => 'خوشامد عضو جدید', 'kind' => 'welcome', 'icon' => 'hand', 'desc' => 'کد خرید اول بعد از ثبت‌نام', 'config' => array( 'trig' => array( 'delay' => 5 ), 'coupon' => array( 'pattern' => 'HI-######', 'valid_days' => 14 ), 'rules' => array( 'first_order' => 1 ), 'sms' => $sms( "به {shop_name} خوش آمدید! {discount_amount} تخفیف خرید اول: {coupon_code}\nتا {expiry_date}" ) ) ),
			'winback'   => array( 'name' => 'بازگشت مشتری', 'kind' => 'segment', 'icon' => 'back', 'desc' => 'مشتری خوبی که مدتی خرید نکرده', 'config' => array( 'trig' => array( 'cooldown' => 120 ), 'audience' => array( 'mode' => 'conditions', 'groups' => array( array( array( 'f' => 'spent', 'op' => 'gte', 'v' => 5000000, 'v2' => 0 ), array( 'f' => 'orders', 'op' => 'gte', 'v' => 3, 'v2' => 0 ), array( 'f' => 'last_order', 'op' => 'older', 'v' => $inactive, 'v2' => 0 ) ) ) ), 'coupon' => array( 'pattern' => 'BACK-######', 'amount' => 20 ), 'sms' => $sms( "{first_name} عزیز، دلمان برایتان تنگ شده! {discount_amount} تخفیف ویژهٔ شما: {coupon_code}\nتا {expiry_date}\n{coupon_link}" ) ) ),
			'vip'       => array( 'name' => 'مشتریان ویژه', 'kind' => 'segment', 'icon' => 'crown', 'desc' => 'هرکس از سقف خرید گذشت', 'config' => array( 'trig' => array( 'cooldown' => 365 ), 'audience' => array( 'mode' => 'conditions', 'groups' => array( array( array( 'f' => 'spent', 'op' => 'gte', 'v' => 20000000, 'v2' => 0 ) ) ) ), 'coupon' => array( 'pattern' => 'VIP-######', 'amount' => 25, 'valid_days' => 30 ), 'sms' => $sms( "{first_name} عزیز، شما مشتری ویژهٔ {shop_name} هستید. {discount_amount} تخفیف اختصاصی: {coupon_code}\nتا {expiry_date}" ) ) ),
			'cart'      => array( 'name' => 'بازیابی سبد رهاشده', 'kind' => 'cart', 'icon' => 'cart', 'desc' => 'پیام یک ساعت بعد از رها شدن سبد', 'config' => array( 'coupon' => array( 'pattern' => 'CART-######', 'valid_days' => 2 ), 'sms' => $sms( "{first_name} عزیز، سبد خریدتان هنوز منتظر شماست. با کد {coupon_code} {discount_amount} تخفیف بگیرید:\n{cart_link}" ) ) ),
			'purchase'  => array( 'name' => 'تشکر بعد از خرید', 'kind' => 'purchase', 'icon' => 'bag', 'desc' => 'کد خرید بعدی، ۳ روز پس از تکمیل سفارش', 'config' => array( 'trig' => array( 'delay' => 4320, 'cooldown' => 30 ), 'coupon' => array( 'pattern' => 'NEXT-######', 'valid_days' => 30 ), 'sms' => $sms( "{first_name} عزیز، از خرید شما ممنونیم. {discount_amount} تخفیف خرید بعدی: {coupon_code}\nتا {expiry_date}" ) ) ),
			'refill'    => array( 'name' => 'یادآوری خرید دوباره', 'kind' => 'refill', 'icon' => 'back', 'desc' => 'برای کالای مصرفی، چند روز پیش از تمام شدن', 'config' => array( 'trig' => array( 'days_before' => 3, 'cooldown' => 7 ), 'coupon' => array( 'mode' => 'none', 'type' => 'percent', 'amount' => 5, 'pattern' => 'BACK-######', 'valid_days' => 7 ), 'sms' => $sms( "{first_name} عزیز، {product_name} رو به تمام شدن است؟ خرید دوباره:\n{product_link}" ), 'email' => array( 'subject' => 'وقت خرید دوبارهٔ {product_name}', 'heading' => 'رو به تمام شدن است؟', 'body' => '{first_name} عزیز، {product_name} را مدتی پیش خریدید. برای خرید دوباره: {product_link}' ) ) ),
			'friend'    => array( 'name' => 'معرفی دوستان: هدیهٔ دوست', 'kind' => 'referral_friend', 'icon' => 'users', 'desc' => 'تخفیف خرید اول برای دوست', 'config' => array( 'coupon' => array( 'pattern' => 'DOST-######', 'valid_days' => 14 ), 'rules' => array( 'first_order' => 1 ) ) ),
			'reward'    => array( 'name' => 'معرفی دوستان: جایزهٔ معرف', 'kind' => 'referral_reward', 'icon' => 'gift', 'desc' => 'بعد از اولین خرید دوست', 'config' => array( 'coupon' => array( 'pattern' => 'GIFT-######', 'valid_days' => 60 ), 'sms' => $sms( "{first_name} عزیز، دوستی که معرفی کردید خرید کرد. جایزهٔ شما {discount_amount} تخفیف: {coupon_code}\nتا {expiry_date}" ) ) ),
			'popup'     => array( 'name' => 'کد برای پاپ‌آپ', 'kind' => 'popup', 'icon' => 'window', 'desc' => 'بعد از ساخت، در پاپ‌آپ انتخابش کنید', 'config' => array( 'coupon' => array( 'pattern' => 'POP-######', 'valid_days' => 3 ) ) ),
			'seasonal'  => array( 'name' => 'مناسبتی (یلدا، نوروز، …)', 'kind' => 'once', 'icon' => 'calendar', 'desc' => 'یک کد مشترک، ارسال در روز مناسبت', 'config' => array( 'coupon' => array( 'mode' => 'shared', 'code' => 'YALDA', 'amount' => 20, 'valid_days' => 3 ), 'schedule' => array( 'repeat' => 'none' ), 'sms' => $sms( "{shop_name}: {discount_amount} تخفیف با کد {coupon_code}\nتا {expiry_date}\n{coupon_link}" ) ) ),
			'bulk'      => array( 'name' => 'تولید انبوه کد', 'kind' => 'bulk', 'icon' => 'stack', 'desc' => 'کدهای یک‌بارمصرف با خروجی CSV', 'config' => array( 'coupon' => array( 'pattern' => 'CARD-########', 'valid_days' => 90, 'owner_only' => 0 ) ) ),
		);
	}

	/* ---------- storage ---------- */

	public static function hydrate( ?array $row ): ?array {
		if ( ! $row ) {
			return null;
		}
		$cfg = json_decode( (string) $row['config'], true );
		$row['config'] = self::merge( self::defaults(), is_array( $cfg ) ? $cfg : array() );
		foreach ( array( 'id', 'coupon_id' ) as $k ) {
			$row[ $k ] = (int) $row[ $k ];
		}
		return $row;
	}

	/** Deep merge that replaces plain lists as a whole. */
	public static function merge( array $base, array $over ): array {
		foreach ( $over as $k => $v ) {
			$base[ $k ] = is_array( $v ) && isset( $base[ $k ] ) && is_array( $base[ $k ] ) && $base[ $k ] && ! isset( $base[ $k ][0] ) ? self::merge( $base[ $k ], $v ) : $v;
		}
		return $base;
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		if ( ! array_key_exists( $id, self::$cache ) ) {
			self::$cache[ $id ] = self::hydrate( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'campaigns' ) . ' WHERE id = %d', $id ), ARRAY_A ) ); // phpcs:ignore
		}
		return self::$cache[ $id ];
	}

	/** Active campaigns of one kind whose dates allow running now. @return array[] */
	public static function live( string $kind ): array {
		return array_values( array_filter( self::active()[ $kind ] ?? array(), array( self::class, 'in_dates' ) ) );
	}

	/** All active campaigns by kind, cached because the storefront asks on every page. */
	private static function active(): array {
		global $wpdb;
		$all = wp_cache_get( 'active', 'smartdeal' );
		if ( ! is_array( $all ) ) {
			$all = array();
			foreach ( $wpdb->get_results( 'SELECT * FROM ' . DB::t( 'campaigns' ) . " WHERE status = 'active' ORDER BY id", ARRAY_A ) as $row ) { // phpcs:ignore
				$c                   = self::hydrate( $row );
				$all[ $c['kind'] ][] = $c;
			}
			wp_cache_set( 'active', $all, 'smartdeal', 300 );
		}
		return $all;
	}

	public static function in_dates( array $c ): bool {
		$s = $c['config']['schedule'];
		return ( ! $s['start'] || $s['start'] <= time() ) && ( ! $s['end'] || $s['end'] > time() );
	}

	public static function flush( int $id = 0 ): void {
		unset( self::$cache[ $id ] );
		wp_cache_delete( 'active', 'smartdeal' );
		wp_cache_delete( 'owner_popups', 'smartdeal' );
	}

	public static function save( int $id, string $name, string $kind, array $config ): int {
		global $wpdb;
		$data = array(
			'name'       => $name ?: 'کمپین بدون نام',
			'kind'       => isset( self::kinds()[ $kind ] ) ? $kind : 'once',
			'config'     => wp_json_encode( $config, JSON_UNESCAPED_UNICODE ),
			'updated_at' => Util::now(),
		);
		if ( $id ) {
			$wpdb->update( DB::t( 'campaigns' ), $data, array( 'id' => $id ) );
			DB::log( 'campaign', $id, 'edit', $name );
		} else {
			$wpdb->insert( DB::t( 'campaigns' ), $data + array( 'created_at' => Util::now(), 'created_by' => get_current_user_id() ) );
			$id = (int) $wpdb->insert_id;
			DB::log( 'campaign', $id, 'create', $name );
		}
		self::flush( $id );
		return $id;
	}

	public static function set_status( int $id, string $status, string $note = '' ): void {
		global $wpdb;
		$c = self::get( $id );
		if ( ! $c || ! isset( self::STATUSES[ $status ] ) ) {
			return;
		}
		$data = array( 'status' => $status, 'updated_at' => Util::now() );
		if ( 'active' === $status ) {
			$next             = self::first_run( $c );
			$data['next_run'] = $next ? Util::gmt( $next ) : null;
		}
		$wpdb->update( DB::t( 'campaigns' ), $data, array( 'id' => $id ) );
		if ( 'cancelled' === $status ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB::t( 'messages' ) . " SET status = 'cancelled' WHERE campaign_id = %d AND status = 'queued'", $id ) ); // phpcs:ignore
		}
		DB::log( 'campaign', $id, $status, $note );
		self::flush( $id );
		if ( 'active' === $status ) {
			Coupons::sync_shared( self::get( $id ) );
			Runner::wake();
		}
	}

	public static function delete( int $id ): void {
		global $wpdb;
		$c = self::get( $id );
		if ( ! $c ) {
			return;
		}
		foreach ( array( 'issues', 'messages', 'usages' ) as $t ) {
			if ( 'issues' === $t ) {
				$wpdb->query( $wpdb->prepare( 'DELETE cr FROM ' . DB::t( 'credit' ) . ' cr JOIN ' . DB::t( 'issues' ) . ' i ON i.id = cr.issue_id WHERE i.campaign_id = %d', $id ) ); // phpcs:ignore
			}
			$wpdb->delete( DB::t( $t ), array( 'campaign_id' => $id ) );
		}
		$wpdb->delete( DB::t( 'campaigns' ), array( 'id' => $id ) );
		DB::log( 'campaign', $id, 'delete', $c['name'] );
		self::flush( $id );
	}

	/* ---------- form ---------- */

	/** Whitelist a posted config (already unslashed). */
	public static function sanitize( array $in, string $kind ): array {
		$d   = self::defaults();
		$g   = static fn( string $a, string $b ) => $in[ $a ][ $b ] ?? '';
		$n   = static fn( $v, int $min = 0, int $max = PHP_INT_MAX ): int => (int) min( $max, max( $min, (int) Util::amount( $v ) ) );
		$one = static fn( $v, array $allowed, string $def ): string => in_array( $v, $allowed, true ) ? $v : $def;
		$date = static fn( string $k, string $time ): int => Util::parse_date( (string) $g( 'schedule', $k ), (string) ( $g( 'schedule', $k . '_t' ) ?: $time ) );

		$out             = $d;
		$out['schedule'] = array(
			'start'   => $date( 'start', '00:00' ),
			'end'     => $date( 'end', '23:59' ),
			'send_at' => $date( 'send_at', '10:00' ),
			'repeat'  => $one( $g( 'schedule', 'repeat' ), array( 'none', 'daily', 'weekly', 'monthly', 'yearly' ), 'none' ),
			'hour'    => $n( $g( 'schedule', 'hour' ), 0, 23 ),
		);
		$delay       = Util::amount( $g( 'trig', 'delay' ) ) * array( 'min' => 1, 'hour' => 60, 'day' => 1440 )[ $one( $g( 'trig', 'delay_unit' ), array( 'min', 'hour', 'day' ), 'min' ) ];
		$out['trig'] = array(
			'days_before' => $n( $g( 'trig', 'days_before' ), 0, 60 ),
			'delay'       => (int) min( 525600, $delay ),
			'cooldown'    => $n( $g( 'trig', 'cooldown' ), 0, 3650 ),
			'min_order'   => Util::amount( $g( 'trig', 'min_order' ) ),
			'min_cart'    => Util::amount( $g( 'trig', 'min_cart' ) ),
		);
		$groups          = $g( 'audience', 'groups' );
		$groups          = is_string( $groups ) ? json_decode( $groups, true ) : $groups;
		$out['audience'] = array(
			'mode'   => $one( $g( 'audience', 'mode' ), array( 'all', 'lists', 'conditions', 'both' ), 'all' ),
			'lists'  => Util::ids( $g( 'audience', 'lists' ) ?: array() ),
			'groups' => Segments::sanitize( $groups ),
		);
		$mode = $one( $g( 'coupon', 'mode' ), array( 'unique', 'shared', 'none' ), 'unique' );
		$mode = in_array( $kind, array( 'public', 'bundle' ), true ) ? 'shared' : ( 'bulk' === $kind ? 'unique' : $mode );
		$rows = array();
		$from = (array) ( $in['coupon']['tier_from'] ?? array() );
		$val  = (array) ( $in['coupon']['tier_val'] ?? array() );
		foreach ( $from as $i => $f ) {
			$v = Util::amount( $val[ $i ] ?? 0 );
			if ( $v > 0 ) {
				$rows[] = array( Util::amount( $f ), $v );
			}
		}
		usort( $rows, static fn( $a, $b ) => $a[0] <=> $b[0] );
		$type      = $one( $g( 'coupon', 'type' ), array( 'percent', 'fixed', 'fixed_product', 'tiers', 'credit', 'none' ), 'percent' );
		$tier_kind = $one( $g( 'coupon', 'tier_kind' ), array( 'percent', 'fixed' ), 'percent' );
		if ( 'percent' === $tier_kind ) {
			$rows = array_map( static fn( $r ) => array( $r[0], min( 100, $r[1] ) ), $rows );
		}
		$amount        = Util::amount( $g( 'coupon', 'amount' ) );
		$out['coupon'] = array(
			'mode'         => $mode,
			'code'         => self::clean_code( (string) $g( 'coupon', 'code' ) ),
			'pattern'      => mb_substr( (string) preg_replace( '/[^A-Za-z0-9#*_-]/', '', (string) $g( 'coupon', 'pattern' ) ), 0, 40 ) ?: 'SD-######',
			'type'         => $type,
			'amount'       => 'percent' === $type ? min( 100, $amount ) : $amount,
			'max_discount' => Util::amount( $g( 'coupon', 'max_discount' ) ),
			'tiers'        => array( 'by' => $one( $g( 'coupon', 'tier_by' ), array( 'amount', 'qty' ), 'amount' ), 'kind' => $tier_kind, 'rows' => array_slice( $rows, 0, 20 ) ),
			'free_ship'    => empty( $in['coupon']['free_ship'] ) ? 0 : 1,
			'valid_days'   => $n( $g( 'coupon', 'valid_days' ), 0, 3650 ),
			'usage_limit'  => $n( $g( 'coupon', 'usage_limit' ) ),
			'per_user'     => $n( $g( 'coupon', 'per_user' ) ),
			'max_codes'    => $n( $g( 'coupon', 'max_codes' ) ),
			'stackable'    => empty( $in['coupon']['stackable'] ) ? 0 : 1,
			'auto'         => 'bundle' === $kind || ( 'public' === $kind && ! empty( $in['coupon']['auto'] ) ) ? 1 : 0,
			'owner_only'   => empty( $in['coupon']['owner_only'] ) ? 0 : 1,
			'auto_owner'   => 'unique' === $mode && 'bulk' !== $kind && ! empty( $in['coupon']['auto_owner'] ) ? 1 : 0,
			'popup_owner'  => 'unique' === $mode && 'bulk' !== $kind && ! empty( $in['coupon']['popup_owner'] ) ? 1 : 0,
			'keep'         => empty( $in['coupon']['keep'] ) ? 0 : 1,
			'below_cost'   => empty( $in['coupon']['below_cost'] ) ? 0 : 1,
			'holdout'      => in_array( $kind, Lift::KINDS, true ) ? $n( $g( 'coupon', 'holdout' ), 0, 50 ) : 0,
		);
		$r = is_array( $in['rules'] ?? null ) ? $in['rules'] : array();
		foreach ( $d['rules'] as $k => $def ) {
			$v = $r[ $k ] ?? ( is_array( $def ) ? array() : '' );
			if ( in_array( $k, array( 'products', 'ex_products', 'cats', 'ex_cats', 'tags', 'ex_tags', 'brands', 'ex_brands', 'attrs', 'ex_attrs', 'lists' ), true ) ) {
				$v = Util::ids( $v );
			} elseif ( in_array( $k, array( 'payments', 'shippings' ), true ) ) {
				$v = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', array_filter( (array) $v, 'is_string' ) ) ) ) );
			} elseif ( 'weekdays' === $k ) {
				$v = array_values( array_intersect( range( 0, 6 ), array_map( 'intval', (array) $v ) ) );
			} elseif ( in_array( $k, array( 'hour_from', 'hour_to' ), true ) ) {
				$v = is_scalar( $v ) && preg_match( '/^\d{1,2}:\d{2}$/', Util::digits( (string) $v ) ) ? str_pad( Util::digits( (string) $v ), 5, '0', STR_PAD_LEFT ) : '';
			} elseif ( in_array( $k, array( 'min_qty', 'max_qty' ), true ) ) {
				$v = $n( $v );
			} elseif ( in_array( $k, array( 'min_amount', 'max_amount', 'item_min', 'item_max' ), true ) ) {
				$v = Util::amount( $v );
			} else {
				$v = $v ? 1 : 0;
			}
			$out['rules'][ $k ] = $v;
		}
		foreach ( array( 'occasion' => 60, 'message' => 220, 'from' => 80 ) as $k => $max ) {
			$out['card'][ $k ] = mb_substr( trim( Util::text( sanitize_text_field( (string) $g( 'card', $k ) ) ) ), 0, $max );
		}
		$landing        = esc_url_raw( (string) ( $in['landing'] ?? '' ) );
		$out['landing'] = $landing && wp_validate_redirect( $landing, '' ) ? $landing : '';
		$tokens         = array();
		foreach ( array_keys( $d['sms']['tokens'] ) as $t ) {
			$v            = $in['sms']['tokens'][ $t ] ?? '';
			$tokens[ $t ] = isset( Messages::variables()[ $v ] ) ? $v : '';
		}
		$out['sms']   = array(
			'on'       => empty( $in['sms']['on'] ) ? 0 : 1,
			'mode'     => $one( $g( 'sms', 'mode' ), array( 'text', 'pattern' ), 'text' ),
			'text'     => mb_substr( sanitize_textarea_field( (string) $g( 'sms', 'text' ) ), 0, 900 ),
			'template' => (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $g( 'sms', 'template' ) ),
			'tokens'   => $tokens,
		);
		$out['email'] = array(
			'on'      => empty( $in['email']['on'] ) ? 0 : 1,
			'subject' => sanitize_text_field( (string) $g( 'email', 'subject' ) ),
			'heading' => sanitize_text_field( (string) $g( 'email', 'heading' ) ),
			'body'    => wp_kses_post( (string) $g( 'email', 'body' ) ),
		);
		return $out;
	}

	public static function clean_code( string $code ): string {
		return mb_substr( (string) preg_replace( '/[^\p{L}\p{N}_-]/u', '', Util::digits( $code ) ), 0, 40 );
	}

	/** Reasons this campaign cannot be activated yet. @return string[] */
	public static function problems( array $c ): array {
		$cfg = $c['config'];
		$cp  = $cfg['coupon'];
		$out = array();
		if ( 'none' !== $cp['mode'] ) {
			if ( 'tiers' === $cp['type'] && ! $cp['tiers']['rows'] ) {
				$out[] = 'برای تخفیف پلکانی حداقل یک پله وارد کنید.';
			}
			if ( in_array( $cp['type'], array( 'percent', 'fixed', 'fixed_product', 'credit' ), true ) && $cp['amount'] <= 0 ) {
				$out[] = 'مقدار تخفیف را وارد کنید.';
			}
			if ( 'credit' === $cp['type'] && 'unique' !== $cp['mode'] ) {
				$out[] = 'اعتبار خرید باید «کد اختصاصی برای هر نفر» باشد.';
			}
			if ( 'none' === $cp['type'] && ! $cp['free_ship'] ) {
				$out[] = 'نوع تخفیف «فقط ارسال رایگان» است ولی ارسال رایگان روشن نیست.';
			}
			if ( 'shared' === $cp['mode'] && ! $cp['auto'] && '' === $cp['code'] ) {
				$out[] = 'کد عمومی را وارد کنید.';
			}
			if ( 'shared' === $cp['mode'] && '' !== $cp['code'] ) {
				$other = (int) wc_get_coupon_id_by_code( $cp['code'] );
				if ( $other && $other !== $c['coupon_id'] ) {
					$out[] = 'کد «' . $cp['code'] . '» قبلاً در فروشگاه ساخته شده است؛ کد دیگری انتخاب کنید.';
				}
			}
		}
		$r = $cfg['rules'];
		if ( $r['max_amount'] && $r['max_amount'] < $r['min_amount'] ) {
			$out[] = 'حداکثر مبلغ سبد از حداقل آن کمتر است.';
		}
		if ( $cfg['schedule']['end'] && $cfg['schedule']['end'] <= time() ) {
			$out[] = 'تاریخ پایان کمپین گذشته است.';
		}
		if ( in_array( $cfg['audience']['mode'], array( 'lists', 'both' ), true ) && ! $cfg['audience']['lists'] ) {
			$out[] = 'حداقل یک گروه مشتری انتخاب کنید.';
		}
		if ( in_array( $cfg['audience']['mode'], array( 'conditions', 'both' ), true ) && ! $cfg['audience']['groups'] ) {
			$out[] = 'حداقل یک شرط برای مشتریان بگذارید، وگرنه پیام برای همه می‌رود.';
		}
		if ( in_array( $c['kind'], array( 'once', 'birthday', 'welcome', 'segment', 'refill', 'cart', 'purchase', 'referral_reward' ), true ) && ! $cfg['sms']['on'] && ! $cfg['email']['on'] ) {
			$out[] = 'پیامک یا ایمیل را روشن کنید تا کد به دست مشتری برسد.';
		}
		if ( $cfg['sms']['on'] ) {
			if ( 'text' === $cfg['sms']['mode'] && '' === trim( $cfg['sms']['text'] ) ) {
				$out[] = 'متن پیامک خالی است.';
			}
			if ( 'pattern' === $cfg['sms']['mode'] && ( '' === $cfg['sms']['template'] || '' === $cfg['sms']['tokens']['token'] ) ) {
				$out[] = 'نام الگو و متغیر token را برای پیامک الگویی مشخص کنید.';
			}
			if ( ! Sms::ready() ) {
				$out[] = 'سرویس پیامک در تنظیمات وصل نشده است.';
			}
		}
		if ( $cfg['email']['on'] && ( '' === $cfg['email']['subject'] || '' === trim( $cfg['email']['body'] ) ) ) {
			$out[] = 'موضوع و متن ایمیل را بنویسید.';
		}
		return $out;
	}

	/* ---------- scheduling ---------- */

	private static function first_run( array $c ): int {
		$s = $c['config']['schedule'];
		if ( 'once' === $c['kind'] ) {
			$at = $s['send_at'] ?: max( time(), $s['start'] );
			// Resuming a one-off that already went out must not send it again.
			if ( 'none' === $s['repeat'] ) {
				return $c['last_run'] && Util::ts( $c['last_run'] ) >= $at ? 0 : $at;
			}
			return $at >= time() - HOUR_IN_SECONDS && ! $c['last_run'] ? $at : self::next_run( $c, $at );
		}
		if ( in_array( $c['kind'], array( 'birthday', 'segment', 'refill' ), true ) ) {
			return max( time(), $s['start'] );
		}
		return 0;
	}

	/** The run after $from, always in the future; 0 = no more runs. */
	public static function next_run( array $c, int $from ): int {
		$s = $c['config']['schedule'];
		if ( in_array( $c['kind'], array( 'birthday', 'segment', 'refill' ), true ) ) {
			return Util::day( time(), 1, (int) $s['hour'] );
		}
		if ( 'none' === $s['repeat'] ) {
			return 0;
		}
		$at = $s['send_at'] ?: $from;
		$i  = 0;
		do {
			++$i;
			$next = self::shift( $at, $s['repeat'], $i );
		} while ( $next <= time() && $i < 5000 );
		return $s['end'] && $next > $s['end'] ? 0 : $next;
	}

	/** Planned send times inside [from, to), for the calendar. @return int[] */
	public static function occurrences( array $c, int $from, int $to ): array {
		$at = Util::ts( $c['next_run'] );
		if ( 'once' !== $c['kind'] || ! $at || 'active' !== $c['status'] ) {
			return array();
		}
		$s    = $c['config']['schedule'];
		$base = $s['send_at'] ?: $at;
		$out  = $at >= $from && $at < $to ? array( $at ) : array();
		for ( $i = 1; 'none' !== $s['repeat'] && $i < 2000; $i++ ) {
			$next = self::shift( $base, $s['repeat'], $i );
			if ( $next >= $to || ( $s['end'] && $next > $s['end'] ) ) {
				break;
			}
			if ( $next > $at && $next >= $from ) {
				$out[] = $next;
			}
		}
		return $out;
	}

	/** $ts moved by $n periods; months and years follow the chosen calendar (site time kept). */
	private static function shift( int $ts, string $repeat, int $n ): int {
		if ( 'daily' === $repeat || 'weekly' === $repeat ) {
			$dt = ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( wp_timezone() );
			return $dt->modify( '+' . ( 'weekly' === $repeat ? 7 * $n : $n ) . ' days' )->getTimestamp();
		}
		$time   = Util::raw_date( 'H:i', $ts );
		$months = 'yearly' === $repeat ? 12 * $n : $n;
		if ( Util::is_jalali() ) {
			[ $y, $m, $d ] = Jalali::parts( $ts );
			$total = $y * 12 + $m - 1 + $months;
			$y     = intdiv( $total, 12 );
			$m     = $total % 12 + 1;
			return Util::parse_date( sprintf( '%04d/%02d/%02d', $y, $m, min( $d, Jalali::days_in_month( $y, $m ) ) ), $time );
		}
		[ $y, $m, $d ] = array_map( 'intval', explode( '-', Util::raw_date( 'Y-n-j', $ts ) ) );
		$total = $y * 12 + $m - 1 + $months;
		$y     = intdiv( $total, 12 );
		$m     = $total % 12 + 1;
		return Util::parse_date( sprintf( '%04d-%02d-%02d', $y, $m, min( $d, (int) gmdate( 't', gmmktime( 0, 0, 0, $m, 1, $y ) ) ) ), $time );
	}

	/** Human text of the discount, e.g. «۱۰٪» or «۵۰٬۰۰۰ تومان». */
	public static function discount_text( array $cfg ): string {
		$c = $cfg['coupon'];
		switch ( $c['type'] ) {
			case 'percent':
				$t = Util::fa( (string) ( $c['amount'] + 0 ) ) . '٪';
				break;
			case 'fixed':
			case 'fixed_product':
			case 'credit':
				$t = Util::price( $c['amount'] );
				break;
			case 'tiers':
				$last = $c['tiers']['rows'] ? end( $c['tiers']['rows'] )[1] : 0;
				$t    = 'تا ' . ( 'percent' === $c['tiers']['kind'] ? Util::fa( (string) ( $last + 0 ) ) . '٪' : Util::price( $last ) );
				break;
			default:
				return 'ارسال رایگان';
		}
		return $c['free_ship'] ? $t . ' و ارسال رایگان' : $t;
	}
}
