<?php
/**
 * Excel import in two steps: read the file, then let the shop say what each column is.
 * The rows wait encrypted for at most one hour.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput -- Ui helpers escape.
final class Admin_Import {
	public const FIELDS = array(
		'mobile'    => 'شماره موبایل',
		'nid'       => 'کد ملی',
		'name'      => 'نام',
		'last_name' => 'نام خانوادگی',
		'state'     => 'استان',
		'city'      => 'شهر',
		'address'   => 'آدرس',
		'postcode'  => 'کد پستی',
		'email'     => 'ایمیل',
		'birth'     => 'تاریخ تولد',
		'company'   => 'شرکت',
		'code'      => 'کد پرسنلی',
		'dept'      => 'واحد یا بخش',
		'amount'    => 'اعتبار (مبلغ)',
	);
	private const MAX_ROWS = 20000;

	private static function tmp(): string {
		return 'smartdeal_import_' . get_current_user_id();
	}

	/** @return true|\WP_Error */
	public static function hold( array $rows, array $options ) {
		$rows = array_values( array_filter( $rows, static fn( $r ) => array_filter( $r, 'strlen' ) ) );
		if ( ! $rows || count( $rows ) > self::MAX_ROWS + 1 ) {
			return new \WP_Error( 'import', $rows ? 'هر فایل حداکثر ' . Util::num( self::MAX_ROWS ) . ' نفر می‌تواند داشته باشد. فایل را دو قسمت کنید.' : 'این فایل خالی است.' );
		}
		$json = wp_json_encode( array( 'rows' => $rows ) + $options, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		set_transient( self::tmp(), Util::encrypt( base64_encode( (string) gzcompress( (string) $json ) ) ), HOUR_IN_SECONDS ); // phpcs:ignore
		return true;
	}

	public static function held(): ?array {
		$raw = (string) get_transient( self::tmp() );
		$raw = '' !== $raw ? base64_decode( Util::decrypt( $raw ), true ) : false; // phpcs:ignore
		$raw = $raw ? @gzuncompress( $raw ) : false; // phpcs:ignore
		$d   = $raw ? json_decode( $raw, true ) : null;
		return is_array( $d ) && ! empty( $d['rows'] ) ? $d : null;
	}

	public static function drop(): void {
		delete_transient( self::tmp() );
	}

	/** Posted column choices → map, or what is wrong with them. @return array<int,string>|\WP_Error */
	public static function map( array $in, int $columns ) {
		$map = array();
		for ( $i = 0; $i < $columns; $i++ ) {
			$f         = sanitize_key( is_scalar( $in[ $i ] ?? '' ) ? (string) ( $in[ $i ] ?? '' ) : '' );
			$map[ $i ] = isset( self::FIELDS[ $f ] ) ? $f : 'skip';
		}
		$used  = array_diff( $map, array( 'skip' ) );
		$twice = array_diff_assoc( $used, array_unique( $used ) );
		if ( $twice ) {
			return new \WP_Error( 'map', '«' . self::FIELDS[ reset( $twice ) ] . '» برای دو ستون انتخاب شده است. هر مورد را فقط برای یک ستون انتخاب کنید.' );
		}
		if ( ! array_intersect( $used, array( 'mobile', 'nid', 'email' ) ) ) {
			return new \WP_Error( 'map', 'مشخص کنید کدام ستون «شماره موبایل» است (یا کد ملی یا ایمیل).' );
		}
		return $map;
	}

	public static function columns( array $rows ): int {
		return min( 60, max( array_map( 'count', $rows ) ) );
	}

	public static function render(): void {
		$d = self::held();
		if ( ! $d ) {
			echo '<p class="sd-empty">فایلی در انتظار نیست. فایل را دوباره بارگذاری کنید.</p>';
			return;
		}
		$rows = $d['rows'];
		$n    = self::columns( $rows );
		$head = Lists::is_heading( $rows[0] );
		$map  = is_array( $d['map'] ?? null ) ? $d['map'] : Lists::guess( $rows );
		$opts = array( 'skip' => 'نادیده بگیر' ) + self::FIELDS;
		echo '<div class="sd-head"><h2>هر ستون چیست؟</h2></div><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( 'import_run' ) . '<section class="sd-card"><p class="sd-lead">' . Util::num( count( $rows ) - ( $head ? 1 : 0 ) ) . ' سطر خوانده شد. بالای هر ستون انتخاب کنید که چه چیزی در آن است. ما حدس زده‌ایم؛ فقط اشتباه‌ها را درست کنید.</p><div class="sd-tablewrap sd-map"><table class="sd-table"><thead><tr>';
		for ( $i = 0; $i < $n; $i++ ) {
			echo '<th>' . Ui::select( "map[$i]", $opts, $map[ $i ] ?? 'skip', array( 'aria-label' => 'ستون ' . Util::fa( (string) ( $i + 1 ) ) ) ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, 7 ) as $k => $r ) {
			echo '<tr' . ( 0 === $k && $head ? ' class="sd-verdict"' : '' ) . '>';
			for ( $i = 0; $i < $n; $i++ ) {
				echo '<td>' . esc_html( mb_substr( (string) ( $r[ $i ] ?? '' ), 0, 40 ) ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div><br>' . Ui::toggle( 'head', $head, 'سطر اول عنوان ستون‌هاست و وارد نشود' ) . '</section><section class="sd-card"><div class="sd-row">' . Ui::field( 'به کدام گروه', Ui::select( 'list', array( 0 => 'گروه جدید' ) + Lists::options(), $d['list'] ?? 0 ) ) . Ui::field( 'نام گروه جدید', Ui::text( 'name', $d['name'] ?? '' ), '', 'list=0' ) . '</div>' . Ui::toggle( 'accounts', $d['accounts'] ?? 1, 'برای هر نفر حساب کاربری روی شماره موبایلش بساز' ) . '<button class="sd-btn is-main">وارد کردن</button> <a class="sd-btn" href="' . esc_url( Admin::url( array( 'tab' => 'customers' ) ) ) . '">انصراف</a></section></form>';
	}

	/** Sample workbook: Persian headings, two marked example rows that import ignores, and a guide sheet. */
	public static function sample(): array {
		$rows = array(
			array( 'شماره موبایل', 'کد ملی', 'نام', 'نام خانوادگی', 'استان', 'شهر', 'آدرس', 'کد پستی', 'ایمیل', 'تاریخ تولد', 'اعتبار' ),
			array( '09120000001', '0012345679', 'نمونه (پاک کنید)', 'محمدی', 'اصفهان', 'اصفهان', 'خیابان نمونه، پلاک ۱۰', '8174673441', 'sample@example.com', '1370/05/12', 20000000 ),
			array( '09120000002', '', 'نمونه (پاک کنید)', 'کریمی', 'تهران', 'تهران', 'خیابان نمونه، پلاک ۲۰', '1234567890', '', '', 15000000 ),
		);
		$unit  = trim( html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) );
		$guide = array(
			array( 'ستون', 'توضیح', 'لازم است؟' ),
			array( 'شماره موبایل', 'مثل 09123456789. صفر اول اگر افتاده باشد خودمان اضافه می‌کنیم.', 'بله' ),
			array( 'کد ملی', 'ده رقم. فقط داخل حساب همان مشتری ذخیره می‌شود.', 'اختیاری' ),
			array( 'نام و نام خانوادگی', 'در دو ستون جدا بنویسید.', 'اختیاری' ),
			array( 'استان، شهر، آدرس، کد پستی', 'در حساب مشتری می‌نشیند تا سفارش را سریع ثبت کند.', 'اختیاری' ),
			array( 'ایمیل', 'برای ارسال کد با ایمیل.', 'اختیاری' ),
			array( 'تاریخ تولد', 'شمسی، مثل 1370/05/12. برای کمپین تولد.', 'اختیاری' ),
			array( 'اعتبار', 'مبلغ هر نفر به ' . $unit . '، فقط عدد. برای کیف پول و اعتبار سازمانی.', 'اختیاری' ),
			array( '', '', '' ),
			array( 'روش کار', '۱) سطرهای «نمونه» را پاک کنید. ۲) اطلاعات خودتان را بنویسید. ۳) فایل را ذخیره و بارگذاری کنید.', '' ),
			array( '', 'ستونی را لازم ندارید؟ پاکش کنید. ترتیب ستون‌ها مهم نیست؛ بعد از بارگذاری می‌پرسیم هر ستون چیست.', '' ),
		);
		return array( $rows, $guide );
	}
}
