<?php
/**
 * Popup list and editor.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Admin_Popups {
	public static function render(): void {
		global $wpdb;
		if ( '' !== Admin::q( 'edit' ) || '' !== Admin::q( 'new' ) ) {
			$p = Popups::get( absint( Admin::q( 'edit' ) ) );
			self::editor( $p ?: array( 'id' => 0, 'name' => 'پاپ‌آپ جدید', 'status' => 'draft', 'priority' => 10, 'config' => Popups::defaults() ) );
			return;
		}
		$rows = $wpdb->get_results( 'SELECT * FROM ' . DB::t( 'popups' ) . ' ORDER BY id DESC', ARRAY_A ); // phpcs:ignore
		// phpcs:disable WordPress.Security.EscapeOutput
		echo '<div class="sd-head"><h2>پاپ‌آپ‌ها</h2><a class="sd-btn is-main" href="' . esc_url( Admin::url( array( 'tab' => 'popups', 'new' => 1 ) ) ) . '">پاپ‌آپ جدید</a></div>' . ( $rows ? Admin_Pages::export_buttons( 'popups' ) : '' );
		if ( ! Util::get( 'popups_on' ) ) {
			echo '<div class="sd-note">پاپ‌آپ‌ها در تنظیمات خاموش هستند و در سایت نمایش داده نمی‌شوند.</div>';
		}
		if ( ! $rows ) {
			echo '<div class="sd-empty"><p>پاپ‌آپ کد تخفیف می‌دهد، شماره یا ایمیل می‌گیرد، یا یک پیشنهاد را نشان می‌دهد.</p><p>برای دادن کد، اول یک کمپین «کد برای پاپ‌آپ» بسازید و اینجا انتخابش کنید.</p></div>';
			return;
		}
		echo '<div class="sd-tablewrap"><table class="sd-table"><thead><tr><th>پاپ‌آپ</th><th>وضعیت</th><th>طرح</th><th>نمایش</th><th>دریافت کد</th><th>نرخ</th><th>خرید</th><th>فروش</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$p     = Popups::hydrate( $row );
			$sales = Popups::sales( $p['id'] );
			$vs    = $p['config']['ab'] ? array( 'a', 'b' ) : array( 'a' );
			$rate  = static fn( string $v ): float => $p[ "views_$v" ] ? $p[ "claims_$v" ] / $p[ "views_$v" ] : 0.0;
			foreach ( $vs as $i => $v ) {
				echo '<tr>';
				if ( 0 === $i ) {
					$span = ' rowspan="' . count( $vs ) . '"';
					echo '<td' . $span . '><a class="sd-strong" href="' . esc_url( Admin::url( array( 'tab' => 'popups', 'edit' => $p['id'] ) ) ) . '">' . esc_html( $p['name'] ) . '</a></td><td' . $span . '>' . Ui::badge( $p['status'], array( 'active' => 'فعال', 'paused' => 'متوقف', 'draft' => 'پیش‌نویس' )[ $p['status'] ] ?? '' ) . '</td>';
				}
				echo '<td>' . strtoupper( $v ) . '</td><td>' . Util::num( $p[ "views_$v" ] ) . '</td><td>' . Util::num( $p[ "claims_$v" ] ) . '</td><td>' . Util::fa( number_format( $rate( $v ) * 100, 1 ) ) . '٪</td><td>' . Util::num( $sales[ $v ][0] ) . '</td><td>' . esc_html( Util::price( $sales[ $v ][1] ) ) . '</td>';
				if ( 0 === $i ) {
					echo '<td class="sd-acts"' . $span . '>' . ( 'active' === $p['status'] ? Ui::action( 'popup_status', array( 'id' => $p['id'], 'to' => 'paused' ), 'توقف' ) : Ui::action( 'popup_status', array( 'id' => $p['id'], 'to' => 'active' ), 'فعال‌سازی' ) ) . Ui::action( 'popup_delete', array( 'id' => $p['id'] ), 'حذف', 'sd-btn is-small is-danger', 'این پاپ‌آپ و آمارش حذف شود؟' ) . '</td>';
				}
				echo '</tr>';
			}
			if ( $p['config']['ab'] ) {
				echo '<tr class="sd-verdict"><td colspan="9">' . esc_html( self::verdict( $p ) ) . '</td></tr>';
			}
		}
		echo '</tbody></table></div>';
		// phpcs:enable
	}

	/** Two-proportion z-test, in plain words. */
	private static function verdict( array $p ): string {
		$na = (int) $p['views_a'];
		$nb = (int) $p['views_b'];
		if ( min( $na, $nb ) < 100 ) {
			return 'تست A/B: برای نتیجه‌گیری، هر طرح حداقل ۱۰۰ نمایش لازم دارد.';
		}
		$pool = ( $p['claims_a'] + $p['claims_b'] ) / ( $na + $nb );
		$se   = sqrt( $pool * ( 1 - $pool ) * ( 1 / $na + 1 / $nb ) );
		$z    = $se > 0 ? ( $p['claims_b'] / $nb - $p['claims_a'] / $na ) / $se : 0;
		if ( abs( $z ) < 1.96 ) {
			return 'تست A/B: اختلاف دو طرح هنوز معنادار نیست.';
		}
		return 'تست A/B: طرح ' . ( $z > 0 ? 'B' : 'A' ) . ' با اطمینان ۹۵٪ بهتر است.';
	}

	private static function face( string $k, array $f ): string {
		return Ui::field( 'عنوان', Ui::text( "p[$k][title]", $f['title'], array( 'data-face' => 'title' ) ) ) . Ui::field( 'متن', Ui::area( "p[$k][text]", $f['text'], 3, array( 'data-face' => 'text' ) ) ) . '<div class="sd-row">' . Ui::field( 'نوشتهٔ دکمه', Ui::text( "p[$k][button]", $f['button'], array( 'data-face' => 'button' ) ) ) . Ui::field( 'رنگ', Ui::text( "p[$k][color]", $f['color'] ?: '#8f1748', array( 'type' => 'color', 'data-face' => 'color' ) ) ) . '</div>' . Ui::field( 'تصویر', '<span class="sd-media">' . Ui::text( "p[$k][image]", $f['image'], array( 'dir' => 'ltr', 'data-face' => 'image' ) ) . '<button type="button" class="sd-btn is-small" data-media>انتخاب از رسانه</button></span>' );
	}

	private static function editor( array $p ): void {
		$c     = $p['config'];
		$camps = array( 0 => 'بدون کد تخفیف' );
		foreach ( Reports::campaigns() as $id => $r ) {
			if ( in_array( $r['kind'], array( 'popup', 'public' ), true ) ) {
				$camps[ $id ] = $r['name'] . ( 'active' === $r['status'] ? '' : ' (غیرفعال)' );
			}
		}
		$lists = array( 0 => 'ذخیره نشود' ) + Lists::options();
		// phpcs:disable WordPress.Security.EscapeOutput
		echo '<form class="sd-editor" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( 'popup_save' ) . '<input type="hidden" name="id" value="' . (int) $p['id'] . '"><div class="sd-main">';
		echo '<section class="sd-card"><div class="sd-row">' . Ui::field( 'نام', Ui::text( 'name', $p['name'], array( 'required' => 'required' ) ), 'فقط شما می‌بینید.', '', 'is-wide' ) . Ui::field( 'اولویت', Ui::num( 'priority', $p['priority'] ), 'عدد کمتر زودتر نمایش داده می‌شود.' ) . '</div></section>';

		echo '<section class="sd-card"><h3>محتوا</h3>' . Ui::seg( 'p[layout]', array( 'modal' => 'وسط صفحه', 'corner' => 'کارت گوشه', 'bar' => 'نوار پایین' ), $c['layout'] ) . '<div data-variant="a">' . self::face( 'a', $c['a'] ) . '</div>' . Ui::toggle( 'p[ab]', $c['ab'], 'تست A/B', 'نیمی از بازدیدکننده‌ها طرح B را می‌بینند. هر فیلد خالی در B از طرح A گرفته می‌شود.' ) . '<div class="sd-sub" data-variant="b"' . Ui::when( 'p[ab]=1' ) . '><h4>طرح B</h4>' . self::face( 'b', $c['b'] ) . '</div></section>';

		echo '<section class="sd-card"><h3>کد تخفیف و فرم</h3><div class="sd-row">' . Ui::field( 'کد از کدام کمپین', Ui::select( 'p[campaign]', $camps, $c['campaign'] ), 'کمپین‌های «کد پاپ‌آپ» و «تخفیف سایت»' ) . Ui::field( 'فرم', Ui::select( 'p[form]', array( 'none' => 'بدون فرم', 'mobile' => 'شماره موبایل', 'email' => 'ایمیل' ), $c['form'] ) ) . Ui::field( 'تحویل کد', Ui::select( 'p[delivery]', array( 'show' => 'نمایش در همان پاپ‌آپ', 'message' => 'فقط با پیامک یا ایمیل' ), $c['delivery'] ), 'ارسال با پیامک یعنی شماره واقعاً مال خود بازدیدکننده است.', 'p[form]=mobile|email' ) . Ui::field( 'ذخیرهٔ مخاطب در گروه', Ui::select( 'p[list]', $lists, $c['list'] ), '', 'p[form]=mobile|email' ) . '</div>' . Ui::field( 'پیام پس از دریافت', Ui::area( 'p[success]', $c['success'], 2 ) ) . Ui::field( 'لینک دکمه', Ui::text( 'p[link]', $c['link'], array( 'type' => 'url', 'dir' => 'ltr' ) ), 'مقصد دکمه وقتی کدی در کار نیست، یا دکمهٔ «مشاهدهٔ محصولات» پس از دریافت کد.' ) . Ui::toggle( 'p[countdown]', $c['countdown'], 'شمارش معکوس', 'تا پایان پاپ‌آپ یا پایان کمپین.' ) . '</section>';

		echo '<section class="sd-card"><h3>چه کسانی ببینند</h3>' . Ui::seg( 'p[who]', array( 'all' => 'همه', 'guests' => 'مهمان‌ها', 'users' => 'کاربران واردشده', 'segment' => 'مشتریان خاص' ), $c['who'] ) . '<div' . Ui::when( 'p[who]=segment' ) . '>' . Ui::seg( 'p[audience][mode]', array( 'conditions' => 'با شرط', 'lists' => 'گروه', 'both' => 'گروه و شرط' ), $c['audience']['mode'] ) . '<div' . Ui::when( 'p[audience][mode]=lists|both' ) . '>' . Ui::checks( 'p[audience][lists]', Lists::options(), $c['audience']['lists'] ) . '</div><div' . Ui::when( 'p[audience][mode]=conditions|both' ) . '>' . Ui::builder( 'p[audience][groups]', $c['audience']['groups'] ) . '</div><p class="sd-hint">این گروه فقط وقتی شناخته می‌شود که مشتری وارد حسابش شده باشد.</p></div></section>';

		$w = $c['where'];
		echo '<section class="sd-card"><h3>کجا</h3>' . Ui::seg( 'p[where][mode]', array( 'all' => 'همهٔ صفحه‌ها', 'some' => 'فقط بعضی صفحه‌ها' ), $w['mode'] ) . '<div' . Ui::when( 'p[where][mode]=some' ) . '>' . Ui::checks( 'p[where][types]', Popups::page_types(), $w['types'] ) . '<div class="sd-pairs">' . Ui::field( 'محصول‌ها', Ui::picker( 'p[where][products]', 'product', $w['products'] ) ) . Ui::field( 'دسته‌ها و محصولات داخلشان', Ui::picker( 'p[where][cats]', 'product_cat', $w['cats'] ) ) . '</div>' . Ui::field( 'نشانی‌هایی که شامل این متن‌اند', Ui::area( 'p[where][urls]', $w['urls'], 2, array( 'dir' => 'ltr' ) ), 'هر سطر یک مورد، مثل ‎/blog/' ) . '</div>' . Ui::field( 'در این نشانی‌ها نمایش داده نشود', Ui::area( 'p[where][ex_urls]', $w['ex_urls'], 2, array( 'dir' => 'ltr' ) ) ) . Ui::toggle( 'p[where][ex_checkout]', $w['ex_checkout'], 'در صفحهٔ پرداخت نمایش داده نشود', 'پیشنهاد می‌شود روشن بماند تا خرید نیمه‌کاره نماند.' ) . '</section>';

		echo '<section class="sd-card"><h3>چه زمانی</h3><div class="sd-row">' . Ui::field( 'نمایش', Ui::select( 'p[trigger][type]', array( 'delay' => 'بعد از چند ثانیه', 'scroll' => 'بعد از اسکرول', 'exit' => 'هنگام خروج از صفحه' ), $c['trigger']['type'] ) ) . Ui::field( 'مقدار', Ui::num( 'p[trigger][value]', $c['trigger']['value'], 'ثانیه یا ٪' ), 'ثانیه برای تأخیر، درصد صفحه برای اسکرول', 'p[trigger][type]=delay|scroll' ) . Ui::field( 'دستگاه', Ui::select( 'p[device]', array( 'all' => 'موبایل و دسکتاپ', 'mobile' => 'فقط موبایل', 'desktop' => 'فقط دسکتاپ' ), $c['device'] ) ) . Ui::field( 'تکرار برای هر نفر', Ui::select( 'p[freq][per]', array( 'days' => 'هر چند روز یک‌بار', 'session' => 'هر بازدید یک‌بار', 'always' => 'هر بار' ), $c['freq']['per'] ) ) . Ui::field( 'فاصله', Ui::num( 'p[freq][days]', $c['freq']['days'], 'روز' ), '', 'p[freq][per]=days' ) . Ui::field( 'حداکثر نمایش', Ui::num( 'p[freq][max]', $c['freq']['max'], 'بار' ), 'خالی = بدون سقف', 'p[freq][per]=days|session' ) . '</div><div class="sd-row">' . Ui::field( 'شروع', Ui::date( 'p[start]', $c['start'], true, '00:00' ) ) . Ui::field( 'پایان', Ui::date( 'p[end]', $c['end'], true, '23:59' ) ) . '</div></section></div>';

		echo '<aside class="sd-side"><div class="sd-card"><div class="sd-between"><b>وضعیت</b>' . Ui::badge( $p['status'], array( 'active' => 'فعال', 'paused' => 'متوقف', 'draft' => 'پیش‌نویس' )[ $p['status'] ] ?? '' ) . '</div>' . ( 'active' === $p['status'] ? '<button class="sd-btn is-main is-block" name="then" value="save">ذخیرهٔ تغییرات</button>' : '<button class="sd-btn is-main is-block" name="then" value="activate">ذخیره و فعال‌سازی</button><button class="sd-btn is-block" name="then" value="save">فقط ذخیره</button>' ) . '<a class="sd-back" href="' . esc_url( Admin::url( array( 'tab' => 'popups' ) ) ) . '">بازگشت به پاپ‌آپ‌ها</a></div><div class="sd-card"><b>پیش‌نمایش</b><div class="sd-popview" data-popview><img alt="" hidden><b></b><p></p><span></span></div></div></aside></form>';
		// phpcs:enable
	}
}
