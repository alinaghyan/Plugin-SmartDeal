<?php
/**
 * Wallet screen: switch, charge/deduct form with a confirmation step, people, history and past operations.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput -- Ui helpers and Util::num/price output is escaped or numeric.
final class Admin_Wallet {
	private static function tmp(): string {
		return 'smartdeal_wallet_' . get_current_user_id();
	}

	/** Keep a checked request until the admin confirms it. */
	public static function hold( array $a ): void {
		set_transient( self::tmp(), $a + array( 'key' => wp_generate_password( 12, false ) ), HOUR_IN_SECONDS );
	}

	/** Take the waiting request; it works once. */
	public static function take( string $key ): ?array {
		$a = get_transient( self::tmp() );
		if ( ! is_array( $a ) || ! hash_equals( (string) $a['key'], $key ) || ! delete_transient( self::tmp() ) ) {
			return null;
		}
		return $a;
	}

	private static function form( string $do ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( $do );
	}

	private static function link( string $holder, string $label ): string {
		return '<a class="sd-strong" href="' . esc_url( Admin::url( array( 'tab' => 'wallet', 'who' => $holder ) ) ) . '">' . esc_html( $label ) . '</a>';
	}

	public static function render(): void {
		if ( ! Wallet::on() ) {
			$ext = Wallets::active();
			echo '<section class="sd-card"><h3>کیف پول خاموش است</h3><p class="sd-lead">با کیف پول می‌توانید به یک گروه یا یک نفر اعتبار پولی بدهید تا در هر خریدی خرج کند، و هر وقت خواستید از آن کم کنید.</p>' . ( $ext ? '<div class="sd-note is-ok">کیف پول «' . esc_html( $ext['name'] ) . '» روی سایت پیدا شد. شارژ و کسر در همان انجام می‌شود و کیف پول دومی ساخته نمی‌شود.</div>' : '' ) . self::form( 'settings_wallet' ) . '<input type="hidden" name="on" value="1"><button class="sd-btn is-main">روشن کردن کیف پول</button></form></section>';
			return;
		}
		$wait = get_transient( self::tmp() );
		if ( '' !== Admin::q( 'confirm' ) && is_array( $wait ) ) {
			self::confirm( $wait );
			return;
		}
		if ( preg_match( '/^(u[1-9]\d*|m09\d{9})$/', Admin::q( 'who' ) ) ) {
			self::person( Admin::q( 'who' ) );
			return;
		}
		if ( absint( Admin::q( 'batch' ) ) ) {
			self::batch( absint( Admin::q( 'batch' ) ) );
			return;
		}
		$ext = 'external' === Wallet::engine() ? Wallets::active() : null;
		$t   = Wallet::totals();
		echo '<div class="sd-head"><h2>کیف پول</h2><div class="sd-exports">' . Admin_Pages::export_buttons( 'wallet' ) . '</div></div>';
		self::notes( $ext, (float) $t['balance'] );
		if ( ! $ext ) {
			echo '<div class="sd-stats"><div><span>مانده نزد مشتریان</span><strong>' . esc_html( Util::price( $t['balance'] ) ) . '</strong></div><div><span>افراد دارای موجودی</span><strong>' . Util::num( $t['people'] ) . '</strong></div><div><span>جمع شارژ</span><strong>' . esc_html( Util::price( $t['charged'] ) ) . '</strong></div><div><span>خرج‌شده در سفارش‌ها</span><strong>' . esc_html( Util::price( $t['spent'] ) ) . '</strong></div><div><span>جمع کسر</span><strong>' . esc_html( Util::price( $t['deducted'] ) ) . '</strong></div></div>';
		}
		echo '<div class="sd-dash is-even"><section class="sd-card"><h3>شارژ یا کسر</h3>' . self::fields( absint( Admin::q( 'list' ) ) ) . '</section><section class="sd-card"><h3>عملیات اخیر</h3>';
		self::batches();
		echo '</section></div>';
		self::people();
	}

	private static function notes( ?array $ext, float $own ): void {
		if ( $ext ) {
			echo '<div class="sd-note is-ok">پول در «' . esc_html( $ext['name'] ) . '» نگه‌داری می‌شود. SmartDeal فقط در همان شارژ و کسر می‌کند و در صفحهٔ پرداخت، کیف پول دومی نشان نمی‌دهد. کسانی که هنوز حساب کاربری ندارند شارژ نمی‌شوند؛ اول از صفحهٔ گروه برایشان حساب بسازید.</div>';
			if ( $own > 0 ) {
				echo '<div class="sd-note">' . esc_html( Util::price( $own ) ) . ' موجودی هنوز در کیف پول خود SmartDeal مانده است و مشتری آن را نمی‌بیند. ' . Ui::action( 'wallet_move', array(), 'انتقال به ' . $ext['name'], 'sd-btn is-small', 'همهٔ موجودی‌ها به کیف پول دیگر منتقل شود؟' ) . '</div>';
			}
		} elseif ( Wallets::active() ) {
			echo '<div class="sd-note">کیف پول «' . esc_html( Wallets::active()['name'] ) . '» هم روی سایت فعال است. الان موجودی در کیف پول SmartDeal است و دو کیف پول جدا دارید. برای یکی شدن، در تنظیمات «کیف پول دیگر سایت» را انتخاب کنید و موجودی را منتقل کنید.</div>';
		}
		if ( Wallets::unsupported() ) {
			echo '<div class="sd-note">کیف پول «' . esc_html( implode( '، ', Wallets::unsupported() ) ) . '» اتصال آماده ندارد. تداخلی پیش نمی‌آید ولی موجودی دو کیف پول جدا می‌ماند.</div>';
		}
	}

	/** Charge/deduct form. $holder = one known person. */
	private static function fields( int $list = 0, string $holder = '' ): string {
		$lists = Lists::options();
		$html  = self::form( 'wallet_prepare' ) . Ui::seg( 'op', array( 'add' => 'شارژ', 'sub' => 'کسر', 'set' => 'تنظیم موجودی' ), 'add' );
		if ( '' !== $holder ) {
			$html .= '<input type="hidden" name="target" value="holder"><input type="hidden" name="holder" value="' . esc_attr( $holder ) . '">' . Ui::field( 'مبلغ', Ui::money( 'amount', 0 ) );
		} else {
			$html .= '<div class="sd-row">' . Ui::field( 'برای چه کسی', Ui::select( 'target', array( 'list' => 'یک گروه', 'one' => 'یک نفر' ), $lists ? 'list' : 'one' ) )
				. Ui::field( 'گروه', Ui::select( 'list', $lists ?: array( 0 => 'هنوز گروهی ندارید' ), $list ), 'گروه‌ها را در صفحهٔ «مشتریان» با اکسل بسازید.', 'target=list' )
				. Ui::field( 'شماره موبایل', Ui::text( 'mobile', '', array( 'dir' => 'ltr', 'inputmode' => 'tel', 'placeholder' => '09123456789' ) ), 'اگر حساب ندارد، پول می‌ماند تا با همین شماره وارد شود.', 'target=one' ) . '</div><div class="sd-row">'
				. Ui::field( 'مبلغ هر نفر', Ui::select( 'by', array( 'same' => 'برای همه یکسان', 'column' => 'از ستون «اعتبار» اکسل' ), 'same' ), '', 'target=list' )
				. '<div' . Ui::when( 'target=one' ) . '>' . '</div>' . Ui::field( 'مبلغ', Ui::money( 'amount', 0 ), '', 'by=same' ) . '</div>';
		}
		$html .= Ui::field( 'اگر موجودی کمتر از مبلغ کسر بود', Ui::select( 'short', array( 'zero' => 'تا صفر کم شود', 'skip' => 'از او کم نشود' ), 'zero' ), '', 'op=sub' );
		$html .= '<div class="sd-row">' . Ui::field( 'پول این اعتبار از کجاست', Ui::select( 'source', Wallet_Batch::SOURCES, 'gift' ), 'فقط برای حسابداری و گزارش است؛ مشتری نمی‌بیند.' ) . Ui::field( 'نام شرکت یا سازمان', Ui::text( 'company', '', array( 'placeholder' => 'خالی = نام گروه' ) ), 'در حسابداری بدهکار می‌شود تا پولش را بگیرید.', 'source=company' ) . Ui::field( 'توضیح', Ui::text( 'note', '', array( 'maxlength' => 120, 'placeholder' => 'مثلاً هدیهٔ عید نوروز' ) ), 'مشتری در کیف پولش می‌بیند.' ) . '</div>';
		$html .= Ui::toggle( 'sms', 0, 'پیامک به مشتری بفرست', Sms::ready() ? 'متن آن در تنظیمات است. در ساعت مجاز فرستاده می‌شود.' : 'سرویس پیامک هنوز وصل نیست.' );
		return $html . '<button class="sd-btn is-main">ادامه و بررسی</button></form>';
	}

	private static function confirm( array $a ): void {
		$p    = Wallet_Batch::preview( $a );
		$verb = array( 'add' => 'شارژ می‌شود', 'sub' => 'کم می‌شود', 'set' => 'می‌شود موجودی هر نفر' )[ $a['op'] ];
		echo '<section class="sd-card"><h3>بررسی و تأیید</h3><p class="sd-big">' . Util::num( $p['n'] ) . ' نفر، جمع ' . esc_html( Util::price( $p['sum'] ) ) . '</p><p class="sd-lead">' . esc_html( 'same' === $a['by'] ? Util::price( $a['amount'] ) . ' برای هر نفر ' . $verb . '.' : 'مبلغ ستون «اعتبار» هر نفر ' . $verb . '.' ) . ( 'sub' === $a['op'] ? ' ' . ( 'skip' === $a['short'] ? 'اگر موجودی کافی نباشد، از آن شخص چیزی کم نمی‌شود.' : 'اگر موجودی کمتر باشد، تا صفر کم می‌شود.' ) : '' ) . ' منبع: ' . esc_html( Wallet_Batch::SOURCES[ $a['source'] ] . ( 'company' === $a['source'] ? ' (' . $a['company'] . ')' : '' ) ) . '.</p>';
		if ( $p['left'] > 0 ) {
			echo '<div class="sd-note">' . Util::num( $p['left'] ) . ' نفر از گروه کنار گذاشته می‌شوند، چون ' . ( 'column' === $a['by'] ? 'شماره موبایل یا مبلغ «اعتبار» ندارند.' : 'شماره موبایل ندارند.' ) . '</div>';
		}
		if ( $p['n'] ) {
			echo '<div class="sd-tablewrap"><table class="sd-table"><thead><tr><th>نام</th><th>موبایل</th><th>موجودی الان</th><th>مبلغ</th></tr></thead><tbody>';
			foreach ( $p['rows'] as $r ) {
				echo '<tr><td>' . esc_html( $r['name'] ?: '—' ) . '</td><td dir="ltr">' . esc_html( $r['mobile'] ) . '</td><td>' . esc_html( Util::price( $r['balance'] ) ) . '</td><td>' . esc_html( Util::price( $r['amount'] ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>' . ( $p['n'] > count( $p['rows'] ) ? '<p class="sd-hint">و ' . Util::num( $p['n'] - count( $p['rows'] ) ) . ' نفر دیگر</p>' : '' );
			echo '<div class="sd-exports sd-confirm">' . Ui::action( 'wallet_run', array( 'key' => $a['key'] ), 'تأیید و انجام', 'sd-btn is-main' );
		} else {
			echo '<p class="sd-empty">کسی برای این کار پیدا نشد.</p><div class="sd-exports sd-confirm">';
		}
		echo '<a class="sd-btn" href="' . esc_url( Admin::url( array( 'tab' => 'wallet' ) ) ) . '">انصراف</a></div></section>';
	}

	private static function title( array $b ): string {
		$op = array( 'add' => 'شارژ', 'sub' => 'کسر', 'set' => 'تنظیم موجودی', 'undo' => 'برگرداندن عملیات #' . Util::fa( (string) $b['undo_of'] ), 'move' => 'انتقال موجودی' )[ $b['op'] ] ?? $b['op'];
		return ( (int) $b['org_id'] && 'undo' !== $b['op'] ? ( 'sub' === $b['op'] ? 'پس گرفتن' : 'تقسیم' ) . ' اعتبار ' . $b['company'] : $op ) . ( $b['list_id'] && isset( Lists::options()[ (int) $b['list_id'] ] ) ? '، ' . Lists::options()[ (int) $b['list_id'] ] : '' );
	}

	private static function batches(): void {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . DB::t( 'wallet_batches' ) . " WHERE source NOT IN ('reward','points','wheel','affiliate') ORDER BY id DESC LIMIT 12", ARRAY_A ); // phpcs:ignore
		if ( ! $rows ) {
			echo '<p class="sd-empty">هنوز شارژ یا کسری انجام نشده است.</p>';
			return;
		}
		$undone = array_map( 'intval', array_column( $rows, 'undo_of' ) );
		echo '<ul class="sd-list">';
		foreach ( $rows as $b ) {
			$run = 'running' === $b['status'];
			echo '<li><span><a class="sd-strong" href="' . esc_url( Admin::url( array( 'tab' => 'wallet', 'batch' => $b['id'] ) ) ) . '">' . esc_html( self::title( $b ) ) . '</a><small>' . esc_html( Util::date( Util::ts( $b['created_at'] ), true ) . ( $run ? ' · در حال انجام برای ' . Util::num( $b['people'] ) . ' نفر' : ' · ' . Util::num( $b['done'] ) . ' نفر · ' . Util::price( abs( (float) $b['total'] ) ) . ( (int) $b['skipped'] ? ' · ' . Util::num( $b['skipped'] ) . ' نفر انجام نشد' : '' ) ) ) . '</small></span>';
			if ( ! $run && ! $b['undo_of'] && 'move' !== $b['op'] && 'card' !== $b['source'] && (int) $b['done'] && ! in_array( (int) $b['id'], $undone, true ) ) {
				echo Ui::action( 'wallet_undo', array( 'id' => $b['id'] ), 'برگرداندن', 'sd-btn is-small', 'این عملیات برگردانده شود؟ پولی که خرج شده برنمی‌گردد.' );
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	private static function people(): void {
		$page = max( 1, absint( Admin::q( 'p', '1' ) ) );
		$s    = Admin::q( 's' );
		$rows = Wallet::people( $s, 51, 50 * ( $page - 1 ) );
		echo '<div class="sd-head"><h2>موجودی افراد</h2><form class="sd-filter" method="get"><input type="hidden" name="page" value="' . esc_attr( Admin::PAGE ) . '"><input type="hidden" name="tab" value="wallet"><input type="search" name="s" value="' . esc_attr( $s ) . '" placeholder="نام یا موبایل" aria-label="جستجو"><button class="sd-btn">جستجو</button></form></div>';
		if ( ! $rows ) {
			echo '<p class="sd-empty">' . ( '' !== $s ? 'کسی پیدا نشد.' : 'هنوز کسی شارژ نشده است.' ) . '</p>';
			return;
		}
		echo '<div class="sd-tablewrap"><table class="sd-table"><thead><tr><th>نام</th><th>موبایل</th><th>موجودی</th><th>جمع شارژ</th><th>خرج‌شده</th><th>آخرین تغییر</th></tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, 50 ) as $r ) {
			echo '<tr><td>' . self::link( $r['holder'], $r['name'] ?: 'بدون نام' ) . ( $r['user_id'] ? '' : '<small>منتظر ورود با این شماره</small>' ) . '</td><td dir="ltr">' . esc_html( $r['mobile'] ?: '—' ) . '</td><td><b>' . esc_html( Util::price( $r['balance'] ) ) . '</b></td><td>' . esc_html( Util::price( $r['charged'] ) ) . '</td><td>' . esc_html( Util::price( $r['spent'] ) ) . '</td><td>' . esc_html( Util::date( Util::ts( $r['last'] ) ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>' . Ui::pager( $page, count( $rows ) > 50, array( 'tab' => 'wallet', 's' => $s ) );
	}

	private static function rows( array $rows, bool $names ): void {
		echo '<div class="sd-tablewrap"><table class="sd-table"><thead><tr><th>زمان</th>' . ( $names ? '<th>نام</th><th>موبایل</th>' : '' ) . '<th>شرح</th><th>مبلغ</th><th>وضعیت</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$order = (int) $r['order_id'] ? wc_get_order( (int) $r['order_id'] ) : null;
			$what  = esc_html( Wallet::TYPES[ $r['type'] ] ?? $r['type'] ) . ( $order ? ' <a href="' . esc_url( $order->get_edit_order_url() ) . '">سفارش ' . esc_html( Util::fa( (string) $r['order_id'] ) ) . '</a>' : '' ) . ( '' !== $r['note'] ? '<small>' . esc_html( $r['note'] ) . '</small>' : '' );
			$ok    = in_array( $r['status'], array( 'done', 'external' ), true );
			$who   = '';
			if ( $names ) {
				$h   = Wallet::holder( (int) $r['user_id'], $r['mobile'] );
				$c   = Wallet::card( $h );
				$who = '<td>' . self::link( $h, $c['name'] ?: 'بدون نام' ) . '</td><td dir="ltr">' . esc_html( $r['mobile'] ?: $c['phone'] ) . '</td>';
			}
			echo '<tr><td>' . esc_html( Util::date( Util::ts( $r['updated_at'] ), true ) ) . '</td>' . $who . '<td>' . $what . '</td><td>' . esc_html( ( $ok || 'held' === $r['status'] ? ( (float) $r['amount'] > 0 ? '+ ' : '− ' ) : '' ) . Util::price( abs( (float) $r['amount'] ) ) ) . '</td><td>' . Ui::badge( $ok ? 'used' : ( 'skipped' === $r['status'] || 'sending' === $r['status'] ? 'failed' : 'queued' ), Wallet::STATUS[ $r['status'] ] ?? '' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function back(): string {
		return '<a class="sd-btn is-small" href="' . esc_url( Admin::url( array( 'tab' => 'wallet' ) ) ) . '">همهٔ کیف پول‌ها</a>';
	}

	private static function person( string $holder ): void {
		$uid = 'u' === $holder[0] ? (int) substr( $holder, 1 ) : 0;
		if ( $uid ) {
			Wallet::claim( $uid );
		}
		$c    = Wallet::card( $holder );
		$page = max( 1, absint( Admin::q( 'p', '1' ) ) );
		$rows = Wallet::history( $holder, 101, 100 * ( $page - 1 ) );
		echo '<div class="sd-head"><h2>کیف پول ' . esc_html( $c['name'] ?: Util::fa( $c['phone'] ) ) . '</h2><div class="sd-exports">' . Admin_Pages::export_buttons( 'wallet_rows', array( 'who' => $holder ) ) . self::back() . '</div></div><div class="sd-dash is-even"><section class="sd-card"><p>موجودی</p><strong class="sd-big">' . esc_html( Util::price( $uid ? Wallet::user_balance( $uid ) : Wallet::balance( $holder ) ) ) . '</strong><p dir="ltr" style="text-align:right">' . esc_html( $c['phone'] ) . '</p>' . ( $uid ? '' : '<p class="sd-hint">هنوز با این شماره وارد سایت نشده است؛ بعد از اولین ورود، این پول به حسابش می‌رود.</p>' ) . '</section><section class="sd-card"><h3>شارژ یا کسر</h3>' . self::fields( 0, $holder ) . '</section></div><div class="sd-head"><h2>گردش</h2></div>';
		if ( $rows ) {
			self::rows( array_slice( $rows, 0, 100 ), false );
			echo Ui::pager( $page, count( $rows ) > 100, array( 'tab' => 'wallet', 'who' => $holder ) );
		} else {
			echo '<p class="sd-empty">تراکنشی ندارد.</p>';
		}
	}

	private static function batch( int $id ): void {
		global $wpdb;
		$b = Wallet_Batch::get( $id );
		if ( ! $b ) {
			echo '<p class="sd-empty">این عملیات پیدا نشد.</p>';
			return;
		}
		$page = max( 1, absint( Admin::q( 'p', '1' ) ) );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . DB::t( 'wallet' ) . " WHERE batch_id = %d ORDER BY status IN ('done','external'), id LIMIT 101 OFFSET %d", $id, 100 * ( $page - 1 ) ), ARRAY_A ); // phpcs:ignore
		$by   = get_userdata( (int) $b['created_by'] );
		echo '<div class="sd-head"><h2>' . esc_html( self::title( $b ) ) . '</h2><div class="sd-exports">' . Admin_Pages::export_buttons( 'wallet_rows', array( 'batch' => $id ) ) . self::back() . '</div></div><p class="sd-lead">' . esc_html( Util::date( Util::ts( $b['created_at'] ), true ) . ' · ' . ( $by ? $by->display_name : 'سیستم' ) . ' · منبع: ' . ( ( array( 'org' => 'اعتبار سازمان', 'card' => 'کارت هدیهٔ فروخته‌شده' )[ $b['source'] ] ?? null ) ?? ( Wallet_Batch::SOURCES[ $b['source'] ] ?? 'انتقال' ) ) . ( $b['company'] ? ' (' . $b['company'] . ')' : '' ) . ( 'running' === $b['status'] ? ' · در حال انجام' : ' · ' . Util::num( $b['done'] ) . ' نفر، جمع ' . Util::price( abs( (float) $b['total'] ) ) ) ) . '</p>';
		self::rows( array_slice( $rows, 0, 100 ), true );
		echo Ui::pager( $page, count( $rows ) > 100, array( 'tab' => 'wallet', 'batch' => $id ) );
	}

	/* ---------- order screen ---------- */

	public static function meta_box( $screen, $post ): void {
		$order = $post instanceof \WC_Order ? $post : ( $post instanceof \WP_Post && 'shop_order' === $post->post_type ? wc_get_order( $post->ID ) : null );
		if ( $order instanceof \WC_Order && Wallet::on_order( $order ) > 0 ) {
			add_meta_box(
				'smartdeal-wallet',
				'کیف پول SmartDeal',
				static function () use ( $order ): void {
					$left = Wallet::returnable( $order->get_id() );
					echo '<p>پرداخت از کیف پول: <b>' . esc_html( Util::price( Wallet::on_order( $order ) ) ) . '</b></p>';
					if ( $left > 0 && current_user_can( Plugin::CAP_SETTINGS ) ) {
						// The order screen is one big form, so the fields point to a form printed in the footer.
						echo '<p><label>برگشت بخشی از آن (حداکثر ' . esc_html( Util::price( $left ) ) . ')<br><input type="text" name="amount" form="smartdeal-give-back" dir="ltr" style="width:100%"></label></p><p><button class="button" form="smartdeal-give-back">برگشت به کیف پول</button></p><p class="description">با لغو یا استرداد کامل سفارش، همهٔ آن خودکار برمی‌گردد.</p>';
						add_action( 'admin_footer', static function () use ( $order ): void {
							echo '<form id="smartdeal-give-back" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . Ui::hidden( 'wallet_back' ) . '<input type="hidden" name="order" value="' . (int) $order->get_id() . '"></form>';
						} );
					}
				},
				$screen,
				'side'
			);
		}
	}
}
