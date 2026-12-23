<?php
/**
 * Small form/markup helpers for the admin screens. Everything returned is escaped.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Ui {
	/** Conditional visibility: «coupon[type]=percent|tiers;kind=once». */
	public static function when( string $if ): string {
		return '' === $if ? '' : ' data-if="' . esc_attr( $if ) . '"';
	}

	public static function field( string $label, string $control, string $hint = '', string $if = '', string $class = '' ): string {
		return '<div class="sd-field ' . esc_attr( $class ) . '"' . self::when( $if ) . '><span class="sd-label">' . esc_html( $label ) . '</span>' . $control . ( '' !== $hint ? '<small class="sd-hint">' . esc_html( $hint ) . '</small>' : '' ) . '</div>';
	}

	public static function text( string $name, $value, array $attr = array() ): string {
		$html = '<input type="' . esc_attr( $attr['type'] ?? 'text' ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"';
		unset( $attr['type'] );
		foreach ( $attr as $k => $v ) {
			$html .= ' ' . esc_attr( $k ) . '="' . esc_attr( (string) $v ) . '"';
		}
		return $html . '>';
	}

	/** Number typed with Persian or Latin digits; empty when zero. */
	public static function num( string $name, $value, string $unit = '', array $attr = array() ): string {
		$value = (float) $value ? rtrim( rtrim( number_format( (float) $value, 2, '.', '' ), '0' ), '.' ) : '';
		$input = self::text( $name, $value, $attr + array( 'inputmode' => 'decimal', 'dir' => 'ltr', 'class' => 'sd-num', 'autocomplete' => 'off' ) );
		return '' === $unit ? $input : '<span class="sd-unit">' . $input . '<i>' . esc_html( $unit ) . '</i></span>';
	}

	public static function money( string $name, $value, array $attr = array() ): string {
		return self::num( $name, $value, html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ), $attr + array( 'data-money' => '1' ) );
	}

	public static function area( string $name, string $value, int $rows = 4, array $attr = array() ): string {
		$html = '<textarea name="' . esc_attr( $name ) . '" rows="' . $rows . '"';
		foreach ( $attr as $k => $v ) {
			$html .= ' ' . esc_attr( $k ) . '="' . esc_attr( (string) $v ) . '"';
		}
		return $html . '>' . esc_textarea( $value ) . '</textarea>';
	}

	public static function select( string $name, array $options, $value, array $attr = array() ): string {
		$html = '<select name="' . esc_attr( $name ) . '"';
		foreach ( $attr as $k => $v ) {
			$html .= ' ' . esc_attr( $k ) . '="' . esc_attr( (string) $v ) . '"';
		}
		$html .= '>';
		foreach ( $options as $k => $label ) {
			$html .= '<option value="' . esc_attr( (string) $k ) . '"' . selected( (string) $k, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html . '</select>';
	}

	public static function toggle( string $name, $on, string $label, string $hint = '', string $if = '' ): string {
		return '<label class="sd-toggle"' . self::when( $if ) . '><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( (bool) $on, true, false ) . '><span class="sd-switch" aria-hidden="true"></span><span><b>' . esc_html( $label ) . '</b>' . ( '' !== $hint ? '<small class="sd-hint">' . esc_html( $hint ) . '</small>' : '' ) . '</span></label>';
	}

	/** Radio buttons drawn as a segmented control. */
	public static function seg( string $name, array $options, $value ): string {
		$html = '<div class="sd-seg" role="radiogroup">';
		foreach ( $options as $k => $label ) {
			$html .= '<label><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $k ) . '"' . checked( (string) $k, (string) $value, false ) . '><span>' . esc_html( $label ) . '</span></label>';
		}
		return $html . '</div>';
	}

	public static function checks( string $name, array $options, array $values ): string {
		$html   = '<div class="sd-checks">';
		$values = array_map( 'strval', $values );
		foreach ( $options as $k => $label ) {
			$html .= '<label><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( (string) $k ) . '"' . checked( in_array( (string) $k, $values, true ), true, false ) . '><span>' . esc_html( $label ) . '</span></label>';
		}
		return $html . '</div>';
	}

	/** Date (chosen calendar) with an optional time box. */
	public static function date( string $name, int $ts, bool $time = false, string $default_time = '' ): string {
		$time_name = ']' === substr( $name, -1 ) ? substr( $name, 0, -1 ) . '_t]' : $name . '_t';
		$html      = '<span class="sd-date">' . self::text( $name, $ts ? Util::date( $ts, false, true ) : '', array( 'class' => 'sd-datepick', 'dir' => 'ltr', 'autocomplete' => 'off', 'placeholder' => Util::is_jalali() ? '1405/10/01' : '2026/12/22' ) );
		return $html . ( $time ? self::text( $time_name, $ts ? Util::raw_date( 'H:i', $ts ) : $default_time, array( 'type' => 'time', 'dir' => 'ltr', 'aria-label' => 'ساعت' ) ) : '' ) . '</span>';
	}

	/** Search box for products or terms. $source: product|product_cat|product_tag|brand|attribute. */
	public static function picker( string $name, string $source, array $ids, string $placeholder = 'جستجو…' ): string {
		$html = '<select multiple class="sd-pick" name="' . esc_attr( $name ) . '[]" data-source="' . esc_attr( $source ) . '" data-placeholder="' . esc_attr( $placeholder ) . '">';
		foreach ( self::labels( $source, $ids ) as $id => $label ) {
			$html .= '<option value="' . (int) $id . '" selected>' . esc_html( $label ) . '</option>';
		}
		return $html . '</select>';
	}

	/** @return array<int,string> */
	public static function labels( string $source, array $ids ): array {
		$out = array();
		foreach ( Util::ids( $ids ) as $id ) {
			if ( 'product' === $source ) {
				$p = wc_get_product( $id );
				$out[ $id ] = $p ? html_entity_decode( wp_strip_all_tags( $p->get_formatted_name() ), ENT_QUOTES, 'UTF-8' ) : 'محصول حذف‌شده #' . $id;
			} else {
				$t = get_term( $id );
				$out[ $id ] = $t instanceof \WP_Term ? self::term_label( $t ) : 'حذف‌شده #' . $id;
			}
		}
		return $out;
	}

	public static function term_label( \WP_Term $t ): string {
		$name = html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' );
		return 0 === strpos( $t->taxonomy, 'pa_' ) ? wc_attribute_label( $t->taxonomy ) . ': ' . $name : $name;
	}

	/** Audience builder; the script renders it and writes JSON into the hidden field. */
	public static function builder( string $name, array $groups ): string {
		foreach ( $groups as &$group ) {
			foreach ( $group as &$row ) {
				if ( in_array( $row['f'], array( 'product', 'category' ), true ) ) {
					$row['labels'] = self::labels( 'product' === $row['f'] ? 'product' : 'product_cat', (array) $row['v'] );
				}
			}
			unset( $row );
		}
		unset( $group );
		return '<div class="sd-builder"><input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) wp_json_encode( $groups, JSON_UNESCAPED_UNICODE ) ) . '"></div>';
	}

	/** One label per state, so colour is never the only signal. */
	public static function badge( string $status, string $label ): string {
		$tone = array( 'active' => 'ok', 'sent' => 'ok', 'used' => 'ok', 'delivered' => 'ok', 'paused' => 'warn', 'queued' => 'warn', 'sending' => 'warn', 'failed' => 'bad', 'cancelled' => 'bad', 'revoked' => 'bad', 'undelivered' => 'bad', 'blocked' => 'bad' );
		return '<span class="sd-badge is-' . ( $tone[ $status ] ?? 'mute' ) . '">' . esc_html( $label ) . '</span>';
	}

	/** Small POST button. */
	public static function action( string $do, array $fields, string $label, string $class = 'sd-btn is-small', string $confirm = '' ): string {
		$html = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sd-inline"' . ( $confirm ? ' data-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>' . self::hidden( $do );
		foreach ( $fields as $k => $v ) {
			$html .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( (string) $v ) . '">';
		}
		return $html . '<button class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	public static function hidden( string $do ): string {
		return '<input type="hidden" name="action" value="smartdeal"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">' . wp_nonce_field( 'smartdeal_' . $do, '_wpnonce', true, false );
	}

	public static function pager( int $page, bool $more, array $args ): string {
		if ( $page < 2 && ! $more ) {
			return '';
		}
		return '<nav class="sd-pager">' . ( $page > 1 ? '<a class="sd-btn is-small" href="' . esc_url( Admin::url( $args + array( 'p' => $page - 1 ) ) ) . '">قبلی</a>' : '' ) . '<span>صفحهٔ ' . Util::num( $page ) . '</span>' . ( $more ? '<a class="sd-btn is-small" href="' . esc_url( Admin::url( $args + array( 'p' => $page + 1 ) ) ) . '">بعدی</a>' : '' ) . '</nav>';
	}

	public static function icon( string $name ): string {
		$paths = array(
			'cart'     => '<path d="M3 4h2l2.4 11h10.2L20 7.5H6.2"/><circle cx="9" cy="19.5" r="1.3"/><circle cx="16.5" cy="19.5" r="1.3"/>',
			'steps'    => '<path d="M4 20v-5h5v-5h5V5h6"/>',
			'tag'      => '<path d="M3.5 12.5V4h8.5l8.5 8.5-8.5 8.5z"/><circle cx="8" cy="8.5" r="1.2"/>',
			'list'     => '<path d="M8 6h12M8 12h12M8 18h12M4 6h.01M4 12h.01M4 18h.01"/>',
			'filter'   => '<path d="M4 5h16l-6 7.5V19l-4 1.5v-8z"/>',
			'cake'     => '<path d="M4 20v-7h16v7zM4 16.5c2 0 2-1.2 4-1.2s2 1.2 4 1.2 2-1.2 4-1.2 2 1.2 4 1.2M12 13V9M12 6.5V5"/>',
			'hand'     => '<path d="M12 20.5C7 17 3.5 13.8 3.5 9.800A4.300 4.300 0 0 1 12 8a4.300 4.300 0 0 1 8.500 1.800c0 4-3.500 7.200-8.500 10.700z"/>',
			'back'     => '<path d="M9 7 4 12l5 5M4 12h11a5 5 0 0 1 0 0"/><path d="M20 6v12"/>',
			'crown'    => '<path d="m4 8 4 4 4-7 4 7 4-4-1.500 10h-13z"/>',
			'bag'      => '<path d="M5 8h14l-1 12H6zM9 8V6.500a3 3 0 0 1 6 0V8"/>',
			'users'    => '<circle cx="9" cy="8.500" r="3"/><path d="M3.500 19c.500-3.200 2.700-5 5.500-5s5 1.800 5.500 5M16 5.800a3 3 0 0 1 0 5.500M17.500 14.300c1.700.700 2.700 2.300 3 4.700"/>',
			'gift'     => '<path d="M4 10h16v10H4zM3 7h18v3H3zM12 7v13M12 7C9 7 8 5.800 8 4.800S9 3 10 3c1.500 0 2 2 2 4 0-2 .5-4 2-4 1 0 2 .8 2 1.800S15 7 12 7z"/>',
			'window'   => '<rect x="3.500" y="5" width="17" height="14" rx="2"/><path d="M3.500 9h17M7 13h6M7 16h4"/>',
			'calendar' => '<rect x="4" y="5.500" width="16" height="15" rx="2"/><path d="M4 10h16M8.500 3.500v4M15.500 3.500v4"/>',
			'building' => '<path d="M5 20.500V4.500h9v16M14 9.500h5v11M3.500 20.500h17M8 8h3M8 11.500h3M8 15h3"/>',
			'stack'    => '<path d="m12 4 8 4-8 4-8-4zM4 12l8 4 8-4M4 16l8 4 8-4"/>',
		);
		return '<svg class="sd-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ( $paths[ $name ] ?? $paths['tag'] ) . '</svg>';
	}
}
