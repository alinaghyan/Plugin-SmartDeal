<?php
/**
 * Hand-made customer lists: mobiles, emails or national codes, pasted or uploaded.
 * National codes are matched to customers at import and kept only as a keyed hash.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Lists {
	private static ?array $options = null;

	public static function init(): void {
		add_action( 'updated_user_meta', array( self::class, 'on_nid_meta' ), 10, 4 );
		add_action( 'added_user_meta', array( self::class, 'on_nid_meta' ), 10, 4 );
	}

	/** @return array<int,string> */
	public static function options(): array {
		global $wpdb;
		if ( null === self::$options ) {
			self::$options = array();
			foreach ( $wpdb->get_results( 'SELECT id, name FROM ' . DB::t( 'lists' ) . ' ORDER BY id DESC' ) as $r ) { // phpcs:ignore
				self::$options[ (int) $r->id ] = $r->name;
			}
		}
		return self::$options;
	}

	public static function create( string $name ): int {
		global $wpdb;
		$wpdb->insert( DB::t( 'lists' ), array( 'name' => $name ?: 'گروه بدون نام', 'created_at' => Util::now() ) );
		$id            = (int) $wpdb->insert_id;
		self::$options = null;
		DB::log( 'list', $id, 'create', $name );
		return $id;
	}

	public static function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( DB::t( 'list_members' ), array( 'list_id' => $id ) );
		$wpdb->delete( DB::t( 'lists' ), array( 'id' => $id ) );
		self::$options = null;
		DB::log( 'list', $id, 'delete' );
	}

	/**
	 * Import pasted or CSV text, one person per line.
	 *
	 * @return array{added:int,updated:int,duplicate:int,invalid:string[],unmatched:int}
	 */
	public static function import( int $list_id, string $raw, string $kind = 'auto', bool $keep_profile = false ): array {
		$rows = array();
		foreach ( preg_split( '/\R/u', trim( (string) preg_replace( '/^\xEF\xBB\xBF/', '', $raw ) ) ) ?: array() as $line ) {
			$cells  = array_map( static fn( $c ) => trim( $c, " \t\"'" ), preg_split( '/[,;\t،؛]/u', $line ) ?: array() );
			$rows[] = $cells;
		}
		return self::import_rows( $list_id, $rows, $kind, $keep_profile );
	}

	/**
	 * Import rows of cells. With a heading row, columns are read by their title («موبایل»، «نام»، «کد ملی»، «ایمیل»، «اعتبار»);
	 * without one, each value is recognised by its shape: 09… = mobile, @ = email, valid checksum = national code.
	 *
	 * @param array<int,string[]> $lines
	 * @param string              $kind  auto|mobile|email|nid.
	 * @param bool                $keep_profile Keep address and national code (encrypted) until the accounts are made.
	 * @param array<int,string>|null $fixed Columns chosen by the shop; nothing is guessed then and $lines has no heading.
	 */
	public static function import_rows( int $list_id, array $lines, string $kind = 'auto', bool $keep_profile = false, ?array $fixed = null ): array {
		$res  = array( 'added' => 0, 'updated' => 0, 'duplicate' => 0, 'invalid' => array(), 'unmatched' => 0 );
		$rows = array();
		$map  = $fixed ?? array();
		$seen = null !== $fixed;
		foreach ( $lines as $cells ) {
			if ( ! array_filter( $cells, 'strlen' ) || self::is_sample( $cells ) ) {
				continue;
			}
			if ( ! $seen ) {
				$seen = true;
				if ( self::is_heading( $cells ) ) {
					$map = self::headings( $cells );
					continue;
				}
			}
			[ $found, $name, $amount, $extra ] = self::read_row( $cells, $map, $kind );
			if ( ! $found && $map && null === $fixed ) {
				// The row ignores its headings (only a number typed in the first column): go by shape.
				[ $found, $name, $amount, $extra ] = self::read_row( $cells, array_diff( $map, array( 'name', 'mobile', 'nid', 'email' ) ), $kind );
			}
			if ( ! $found ) {
				if ( count( $res['invalid'] ) < 20 ) {
					$res['invalid'][] = mb_substr( sanitize_text_field( implode( ' ', array_filter( $cells, 'strlen' ) ) ), 0, 40 );
				}
				continue;
			}
			// «09…, 09…» on one line is several people; «name, 09…, a@b.c» is one.
			$types = array_column( $found, 0 );
			if ( count( array_unique( $types ) ) === count( $types ) ) {
				$rows[] = array( $found, mb_substr( $name, 0, 180 ), $amount, $extra );
			} else {
				foreach ( $found as $f ) {
					$rows[] = array( array( $f ), '', $amount, array() );
				}
			}
		}
		foreach ( array_chunk( $rows, 200 ) as $chunk ) {
			self::insert_chunk( $list_id, $chunk, $res, $keep_profile );
		}
		DB::log( 'list', $list_id, 'import', sprintf( '%d added, %d duplicate', $res['added'], $res['duplicate'] ) );
		return $res;
	}

	/** @return array{0:array,1:string,2:float,3:array<string,string>} contacts found, name, amount, order details */
	private static function read_row( array $cells, array $map, string $kind ): array {
		$found  = array();
		$name   = '';
		$amount = 0.0;
		$extra  = array();
		foreach ( $cells as $i => $cell ) {
			$col = $map[ $i ] ?? '';
			if ( '' === $cell || 'skip' === $col ) {
				continue;
			}
			if ( 'amount' === $col ) {
				$amount = Util::amount( $cell );
				continue;
			}
			if ( in_array( $col, array( 'last_name', 'address', 'city', 'company', 'dept', 'code' ), true ) ) {
				$extra[ $col ] = mb_substr( Util::text( sanitize_text_field( $cell ) ), 0, 'address' === $col ? 400 : 100 );
				continue;
			}
			if ( 'postcode' === $col ) {
				$extra[ $col ] = substr( (string) preg_replace( '/\D/', '', Util::digits( $cell ) ), 0, 10 );
				continue;
			}
			if ( 'state' === $col ) {
				$extra[ $col ] = self::state_code( $cell );
				continue;
			}
			if ( 'birth' === $col ) {
				$extra[ $col ] = Account::normalize( $cell );
				continue;
			}
			$hit = 'name' === $col ? null : self::detect( $cell, in_array( $col, array( 'mobile', 'nid', 'email' ), true ) ? $col : $kind );
			if ( $hit ) {
				$found[] = $hit;
			} elseif ( in_array( $col, array( '', 'name' ), true ) && preg_match( '/\p{L}/u', $cell ) ) {
				$name = trim( $name . ' ' . Util::text( sanitize_text_field( $cell ) ) );
			}
		}
		return array( $found, $name, $amount, $extra );
	}

	/** «اصفهان» or «استان اصفهان» → WooCommerce state code; unknown names are kept as typed. */
	private static function state_code( string $name ): string {
		$plain = static fn( string $v ): string => (string) preg_replace( '/استان|[\s\x{200C}()]|[A-Za-z]/u', '', Util::text( html_entity_decode( $v, ENT_QUOTES, 'UTF-8' ) ) );
		foreach ( (array) WC()->countries->get_states( WC()->countries->get_base_country() ) as $code => $label ) {
			if ( strtoupper( trim( $name ) ) === $code || ( '' !== $plain( $name ) && $plain( $name ) === $plain( (string) $label ) ) ) {
				return (string) $code;
			}
		}
		return mb_substr( sanitize_text_field( $name ), 0, 50 );
	}

	/** A title row has no digits and no email in it. */
	public static function is_heading( array $cells ): bool {
		return ! preg_match( '/[\d@]/', Util::digits( implode( '', $cells ) ) );
	}

	/** Example rows of our own sample file, left in by mistake. */
	private static function is_sample( array $cells ): bool {
		return in_array( 'نمونه (پاک کنید)', $cells, true );
	}

	/** Best guess for every column of an uploaded sheet: by its title, else by what most cells look like. */
	public static function guess( array $rows ): array {
		$map = self::is_heading( $rows[0] ) ? self::headings( $rows[0] ) : array();
		if ( $map ) {
			$seen = array();
			foreach ( $map as $i => $f ) { // Two similar titles: keep the first.
				$map[ $i ]  = isset( $seen[ $f ] ) ? 'skip' : $f;
				$seen[ $f ] = true;
			}
			return $map;
		}
		$body = array_slice( $rows, self::is_heading( $rows[0] ) ? 1 : 0, 30 );
		foreach ( $body as $r ) {
			foreach ( $r as $i => $cell ) {
				$hit = '' !== $cell ? self::detect( $cell, 'auto' ) : null;
				if ( $hit && ! isset( $map[ $i ] ) && ! in_array( $hit[0], $map, true ) ) {
					$map[ $i ] = $hit[0];
				}
			}
		}
		foreach ( $body as $r ) { // First and second plain-text columns are usually the names.
			foreach ( $r as $i => $cell ) {
				foreach ( array( 'name', 'last_name' ) as $f ) {
					if ( ! isset( $map[ $i ] ) && ! in_array( $f, $map, true ) && preg_match( '/^[\p{L}\s\x{200C}]{2,40}$/u', $cell ) ) {
						$map[ $i ] = $f;
					}
				}
			}
		}
		return $map;
	}

	/** Column index → field: name, last_name, mobile, nid, email, amount, address, postcode, state, city, company, birth, skip. */
	private static function headings( array $cells ): array {
		$map = array();
		foreach ( $cells as $i => $c ) {
			$c = Util::text( mb_strtolower( $c ) );
			if ( preg_match( '/پستی|post|zip/u', $c ) ) {
				$map[ $i ] = 'postcode';
			} elseif ( preg_match( '/پدر|ردیف|ثابت|father/u', $c ) ) {
				$map[ $i ] = 'skip';
			} elseif ( preg_match( '/پرسنل|personnel|employee.?(id|code|no)/u', $c ) ) {
				$map[ $i ] = 'code';
			} elseif ( preg_match( '/^(واحد|بخش|دپارتمان|معاونت)|department/u', $c ) ) {
				$map[ $i ] = 'dept';
			} elseif ( preg_match( '/آدرس|ادرس|نشانی|address/u', $c ) ) {
				$map[ $i ] = 'address';
			} elseif ( preg_match( '/تولد|birth/u', $c ) ) {
				$map[ $i ] = 'birth';
			} elseif ( preg_match( '/استان|state|province/u', $c ) ) {
				$map[ $i ] = 'state';
			} elseif ( preg_match( '/^شهر|city/u', $c ) ) {
				$map[ $i ] = 'city';
			} elseif ( preg_match( '/شرکت|سازمان|company/u', $c ) ) {
				$map[ $i ] = 'company';
			} elseif ( preg_match( '/موبایل|همراه|تلفن|شماره تماس|^شماره$|mobile|phone/u', $c ) ) {
				$map[ $i ] = 'mobile';
			} elseif ( preg_match( '/ملی|national/u', $c ) ) {
				$map[ $i ] = 'nid';
			} elseif ( preg_match( '/ایمیل|email|mail/u', $c ) ) {
				$map[ $i ] = 'email';
			} elseif ( preg_match( '/اعتبار|مبلغ|سقف|credit|amount/u', $c ) ) {
				$map[ $i ] = 'amount';
			} elseif ( preg_match( '/^(نام\s*)?(خانوادگی|فامیل)|last.?name|surname|family/u', $c ) ) {
				$map[ $i ] = 'last_name';
			} elseif ( preg_match( '/نام|اسم|name/u', $c ) ) {
				$map[ $i ] = 'name';
			} elseif ( '' !== $c ) {
				$map[ $i ] = 'skip'; // Row number, personnel code, department…
			}
		}
		return array_intersect( $map, array( 'mobile', 'nid', 'email' ) ) ? $map : array();
	}

	/** @return array{0:string,1:string}|null */
	private static function detect( string $cell, string $kind ): ?array {
		if ( in_array( $kind, array( 'auto', 'email' ), true ) && Util::email( $cell ) ) {
			return array( 'email', Util::email( $cell ) );
		}
		// «0912…» and «+98912…» are mobiles; ten digits starting with 9 are a mobile too unless national codes were chosen.
		if ( in_array( $kind, array( 'auto', 'mobile' ), true ) && Util::mobile( $cell ) ) {
			return array( 'mobile', Util::mobile( $cell ) );
		}
		if ( in_array( $kind, array( 'auto', 'nid' ), true ) && ! preg_match( '/\p{L}/u', $cell ) && Util::national_id( $cell ) ) {
			return array( 'nid', Util::national_id( $cell ) );
		}
		return null;
	}

	private static function insert_chunk( int $list_id, array $chunk, array &$res, bool $keep_profile = false ): void {
		global $wpdb;
		$nids = array();
		foreach ( $chunk as $row ) {
			foreach ( $row[0] as $f ) {
				if ( 'nid' === $f[0] ) {
					$nids[] = $f[1];
				}
			}
		}
		$owners = self::nid_owners( $nids );
		foreach ( $chunk as [ $found, $name, $amount, $extra ] ) {
			$by  = array_column( $found, 1, 0 );
			$row = array(
				'list_id' => $list_id,
				'name'    => $name,
				'mobile'  => $by['mobile'] ?? '',
				'email'   => $by['email'] ?? '',
				'user_id' => 0,
				'hint'    => '',
				'amount'  => $amount,
				'last_name' => $extra['last_name'] ?? '',
				'dept'    => $extra['dept'] ?? '',
				'code'    => mb_substr( $extra['code'] ?? '', 0, 40 ),
				'profile' => '',
			);
			if ( isset( $by['nid'] ) && ! isset( $by['mobile'] ) ) {
				$o             = $owners[ $by['nid'] ] ?? array();
				$row['type']   = 'nid';
				$row['value']  = Util::nid_hash( $by['nid'] );
				$row['hint']   = '•••' . substr( $by['nid'], -4 );
				$row['mobile'] = $row['mobile'] ?: ( $o['mobile'] ?? '' );
				$row['email']  = $row['email'] ?: ( $o['email'] ?? '' );
				$row['name']   = $row['name'] ?: ( $o['name'] ?? '' );
				$row['user_id'] = (int) ( $o['user_id'] ?? 0 );
			} else {
				$row['type']  = isset( $by['mobile'] ) ? 'mobile' : 'email';
				$row['value'] = $by[ $row['type'] ];
				$row['hint']  = isset( $by['nid'] ) ? '•••' . substr( $by['nid'], -4 ) : '';
				$c            = Customers::find( 0, $row['mobile'], $row['email'] );
				if ( $c ) {
					$row['user_id'] = self::proven( (int) $c['user_id'], $row['mobile'] );
					$row['mobile']  = $row['mobile'] ?: $c['mobile'];
					$row['email']   = $row['email'] ?: $c['email'];
				}
			}
			if ( $keep_profile && '' !== $row['mobile'] ) {
				unset( $extra['last_name'], $extra['dept'], $extra['code'] );
				$row['profile'] = Util::encrypt( (string) wp_json_encode( array_filter( $extra + array( 'nid' => $by['nid'] ?? '' ) ), JSON_UNESCAPED_UNICODE ) );
			}
			$cols = array_keys( $row );
			$ok   = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . DB::t( 'list_members' ) . ' (' . implode( ',', $cols ) . ') VALUES (' . implode( ',', array_fill( 0, count( $cols ), '%s' ) ) . ')', array_values( $row ) ) ); // phpcs:ignore
			if ( $ok ) {
				++$res['added'];
				if ( '' === $row['mobile'] && '' === $row['email'] ) {
					++$res['unmatched'];
				}
			} else {
				++$res['duplicate'];
				$new = array_filter( array( 'amount' => $amount, 'name' => $name, 'last_name' => $row['last_name'], 'profile' => $row['profile'], 'dept' => $row['dept'], 'code' => $row['code'] ) ) + array( 'active' => 1 ); // Back after leaving an organization.
				if ( isset( $new['profile'] ) ) {
					$new['account'] = 0; // Queue again: fills what the account still lacks, then drops the copy here.
				}
				if ( $new ) {
					$res['updated'] += (int) $wpdb->update( DB::t( 'list_members' ), $new, array( 'list_id' => $list_id, 'type' => $row['type'], 'value' => $row['value'] ) );
				}
			}
		}
	}

	/** The account, only when it proved this mobile by SMS login. */
	private static function proven( int $user_id, string $mobile ): int {
		return $user_id && '' !== $mobile && Customers::verified_mobile( $user_id ) === $mobile ? $user_id : 0;
	}

	/** National code → contact card, from accounts first and then from guest orders. */
	private static function nid_owners( array $nids ): array {
		global $wpdb;
		$out = array();
		if ( ! $nids ) {
			return $out;
		}
		$in   = implode( ',', array_fill( 0, count( $nids ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value IN ($in)", array_merge( array( Util::nid_meta() ), $nids ) ) ); // phpcs:ignore
		foreach ( $rows as $r ) {
			$p = Customers::person( (int) $r->user_id );
			if ( $p ) {
				$out[ $r->meta_value ] = array( 'user_id' => $p['user_id'], 'mobile' => $p['mobile'], 'email' => $p['email'], 'name' => $p['first_name'] );
			}
		}
		$rest = array_values( array_diff( $nids, array_map( 'strval', array_keys( $out ) ) ) );
		if ( $rest ) {
			$hpos = class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
			$tab  = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
			$col  = $hpos ? 'order_id' : 'post_id';
			$in   = implode( ',', array_fill( 0, count( $rest ), '%s' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT MAX($col) id, meta_value FROM $tab WHERE meta_key IN ('_smswt_national_code','_billing_national_code') AND meta_value IN ($in) GROUP BY meta_value", $rest ) ); // phpcs:ignore
			foreach ( $rows as $r ) {
				$order = wc_get_order( (int) $r->id );
				if ( $order instanceof \WC_Order ) {
					$out[ $r->meta_value ] = array( 'user_id' => $order->get_customer_id(), 'mobile' => Util::mobile( $order->get_billing_phone() ), 'email' => Util::email( $order->get_billing_email() ), 'name' => $order->get_billing_first_name() );
				}
			}
		}
		return $out;
	}

	/** A listed national code registers later: attach the account to the waiting rows. */
	public static function on_nid_meta( $meta_id, $user_id, $key, $value ): void {
		global $wpdb;
		if ( Util::nid_meta() !== $key ) {
			return;
		}
		$code = Util::national_id( $value );
		$p    = '' !== $code ? Customers::person( (int) $user_id ) : array();
		if ( $p ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB::t( 'list_members' ) . " SET user_id = %d, mobile = IF(mobile='',%s,mobile), email = IF(email='',%s,email) WHERE type = 'nid' AND value = %s", $user_id, $p['mobile'], $p['email'], Util::nid_hash( $code ) ) ); // phpcs:ignore
		}
	}

	/** Same for listed mobiles once their owner logs in with that number. */
	public static function attach_user( int $user_id, array $p ): void {
		global $wpdb;
		$mobile = Customers::verified_mobile( $user_id );
		if ( '' !== $mobile ) {
			Wallet::claim( $user_id );
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB::t( 'list_members' ) . " SET user_id = %d WHERE type = 'mobile' AND value = %s AND user_id = 0", $user_id, $mobile ) ); // phpcs:ignore
		}
	}

	/** SQL test «customer c is in one of these lists». */
	public static function member_sql( array $ids ): string {
		$in = implode( ',', Util::ids( $ids ) ?: array( 0 ) );
		return 'EXISTS (SELECT 1 FROM ' . DB::t( 'list_members' ) . " lm WHERE lm.list_id IN ($in) AND lm.active = 1 AND ((lm.user_id > 0 AND lm.user_id = c.user_id) OR (lm.mobile <> '' AND lm.mobile = c.mobile) OR (lm.email <> '' AND lm.email = c.email)))";
	}

	public static function contains( array $ids, array $p ): bool {
		global $wpdb;
		$or = array();
		foreach ( array( 'user_id', 'mobile', 'email' ) as $k ) {
			if ( ! empty( $p[ $k ] ) ) {
				$or[] = $wpdb->prepare( "$k = %s", $p[ $k ] ); // phpcs:ignore
			}
		}
		$in = implode( ',', Util::ids( $ids ) ?: array( 0 ) );
		return $or && (bool) $wpdb->get_var( 'SELECT 1 FROM ' . DB::t( 'list_members' ) . " WHERE list_id IN ($in) AND active = 1 AND (" . implode( ' OR ', $or ) . ') LIMIT 1' ); // phpcs:ignore
	}
}
