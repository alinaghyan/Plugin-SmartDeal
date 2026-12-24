<?php
/**
 * What happened in an organization, in words.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Orgs_Log {
	private const TEXT = array( 'auto' => 'شارژ خودکار ماهانه', 'auto_set' => 'تنظیم شارژ خودکار', 'settle' => 'تسویهٔ اقساط هنگام خروج', 'create' => 'سازمان ساخته شد', 'quote' => 'پیش‌فاکتور', 'quote_paid' => 'پرداخت پیش‌فاکتور', 'join' => 'مدیر سازمان با ثبت‌نام از سایت', 'credit' => 'اعتبار سازمان', 'ask' => 'درخواست اعتبار به حساب', 'accept' => 'تأیید درخواست اعتبار', 'reject' => 'رد درخواست اعتبار', 'give' => 'تقسیم اعتبار', 'take' => 'پس گرفتن اعتبار', 'member_add' => 'افزودن کارمند', 'member_out' => 'خروج کارمند', 'import' => 'ورود اکسل', 'caps' => 'تغییر سقف خرید از حقوق', 'salary_yes' => 'تأیید خرید از حقوق', 'salary_no' => 'رد خرید از حقوق', 'bill' => 'صدور صورت‌حساب', 'bill_paid' => 'پرداخت صورت‌حساب', 'bill_void' => 'ابطال صورت‌حساب', 'info' => 'ویرایش مشخصات سازمان', 'edit' => 'تغییر دسترسی‌ها', 'share' => 'لینک گزارش' );

	/** @return array[] */
	public static function rows( int $org, int $limit ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'log' ) . " WHERE object = 'org' AND object_id = %d ORDER BY id DESC LIMIT %d", $org, $limit ), ARRAY_A ) as $r ) { // phpcs:ignore
			$u     = (int) $r['actor'] ? get_userdata( (int) $r['actor'] ) : null;
			$out[] = array( 'text' => ( self::TEXT[ $r['action'] ] ?? $r['action'] ) . ( '' !== $r['note'] ? ': ' . $r['note'] : '' ), 'who' => $u ? $u->display_name : 'خودکار', 'when' => Util::date( Util::ts( $r['created_at'] ), true ) );
		}
		return $out;
	}
}
