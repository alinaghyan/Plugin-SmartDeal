<?php
/**
 * SMS providers. «auto» uses the Kavenegar connection (and backup provider) of the MaliDev SMS plugin
 * when it is active, so the API key is entered once.
 *
 * Custom panels: add_filter( 'smartdeal_send_sms', fn( $result, $to, $payload ) => 'message-id' or WP_Error, 10, 3 );
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Sms {
	/** The MaliDev SMS plugin, when it can send. */
	public static function shared(): ?object {
		$main = $GLOBALS['smswt_kavenegar_sms'] ?? null;
		return is_object( $main ) && is_callable( array( $main, 'kavenegar_send' ) ) && is_callable( array( $main, 'kavenegar_lookup' ) ) && is_callable( array( $main, 'api_key' ) ) && '' !== (string) $main->api_key() ? $main : null;
	}

	/** Effective provider: shared|kavenegar|smsir|melipayamak|off. */
	public static function provider(): string {
		$p = (string) Util::get( 'sms_provider' );
		if ( 'auto' === $p ) {
			return self::shared() ? 'shared' : ( '' !== Util::secret( 'sms_key' ) ? 'kavenegar' : 'off' );
		}
		if ( 'melipayamak' === $p ) {
			return '' !== (string) Util::get( 'sms_user' ) && '' !== Util::secret( 'sms_key' ) ? $p : 'off';
		}
		return in_array( $p, array( 'kavenegar', 'smsir' ), true ) && '' !== Util::secret( 'sms_key' ) ? $p : 'off';
	}

	public static function ready(): bool {
		return 'off' !== self::provider() || has_filter( 'smartdeal_send_sms' );
	}

	/** @return string|\WP_Error */
	public static function text( string $to, string $message ) {
		return self::dispatch( $to, array( 'message' => $message ) );
	}

	/** @param array<string,string> $tokens @return string|\WP_Error */
	public static function pattern( string $to, string $template, array $tokens ) {
		$clean = array();
		foreach ( $tokens as $k => $v ) {
			$v = trim( (string) preg_replace( '/\s+/u', ' ', $v ) );
			// Kavenegar rejects spaces in token, token2, token3; token10 allows 5 and token20 allows 8.
			if ( 'token10' === $k || 'token20' === $k ) {
				$v = implode( ' ', array_slice( explode( ' ', $v ), 0, 'token10' === $k ? 6 : 9 ) );
			} else {
				$v = str_replace( ' ', "\u{200C}", $v );
			}
			if ( '' !== $v ) {
				$clean[ $k ] = mb_substr( $v, 0, 100 );
			}
		}
		if ( empty( $clean['token'] ) ) {
			return new \WP_Error( 'config', 'مقدار token برای الگو خالی است.' );
		}
		return self::dispatch( $to, array( 'template' => $template, 'tokens' => $clean ) );
	}

	/** @return string|\WP_Error */
	private static function dispatch( string $to, array $p ) {
		$to = Util::mobile( $to );
		if ( '' === $to ) {
			return new \WP_Error( 'config', 'شماره موبایل گیرنده معتبر نیست.' );
		}
		$custom = apply_filters( 'smartdeal_send_sms', null, $to, $p );
		if ( null !== $custom ) {
			return $custom;
		}
		$line    = (string) preg_replace( '/\D/', '', (string) Util::get( 'sms_line' ) );
		$pattern = isset( $p['template'] );
		switch ( self::provider() ) {
			case 'shared':
				$main = self::shared();
				if ( '' === $line && class_exists( '\\SMSWT_Order_SMS' ) && is_callable( array( '\\SMSWT_Order_SMS', 'settings' ) ) ) {
					$line = (string) ( \SMSWT_Order_SMS::settings()['sender'] ?? '' );
				}
				$r = $pattern ? $main->kavenegar_lookup( $to, $p['template'], $p['tokens'] ) : $main->kavenegar_send( $to, $p['message'], $line );
				if ( is_wp_error( $r ) ) {
					return new \WP_Error( 'connection_error' === $r->get_error_code() ? 'temporary' : 'rejected', $r->get_error_message() );
				}
				return self::kavenegar_id( $r );
			case 'kavenegar':
				$r = $pattern
					? self::kavenegar( 'verify/lookup', array( 'receptor' => $to, 'template' => $p['template'] ) + $p['tokens'] )
					: self::kavenegar( 'sms/send', array_filter( array( 'receptor' => $to, 'message' => $p['message'], 'sender' => $line ) ) );
				return is_wp_error( $r ) ? $r : self::kavenegar_id( $r );
			case 'smsir':
				if ( $pattern ) {
					$params = array();
					foreach ( $p['tokens'] as $name => $value ) {
						$params[] = array( 'name' => $name, 'value' => $value );
					}
					$r = self::http( 'https://api.sms.ir/v1/send/verify', array( 'mobile' => $to, 'templateId' => (int) $p['template'], 'parameters' => $params ), array( 'X-API-KEY' => Util::secret( 'sms_key' ) ) );
				} else {
					$r = self::http( 'https://api.sms.ir/v1/send/bulk', array( 'lineNumber' => (int) $line, 'messageText' => $p['message'], 'mobiles' => array( $to ), 'sendDateTime' => null ), array( 'X-API-KEY' => Util::secret( 'sms_key' ) ) );
				}
				if ( is_wp_error( $r ) ) {
					return $r;
				}
				return 1 === (int) ( $r['status'] ?? 0 ) ? (string) ( $r['data']['messageId'] ?? ( $r['data']['messageIds'][0] ?? '' ) ) : new \WP_Error( 'rejected', 'sms.ir: ' . sanitize_text_field( (string) ( $r['message'] ?? 'خطای نامشخص' ) ) );
			case 'melipayamak':
				$auth = array( 'username' => (string) Util::get( 'sms_user' ), 'password' => Util::secret( 'sms_key' ), 'to' => $to );
				$r    = $pattern
					? self::http( 'https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber', $auth + array( 'text' => implode( ';', str_replace( ';', '،', $p['tokens'] ) ), 'bodyId' => (int) $p['template'] ) )
					: self::http( 'https://rest.payamak-panel.com/api/SendSMS/SendSMS', $auth + array( 'from' => $line, 'text' => $p['message'], 'isFlash' => false ) );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
				return 1 === (int) ( $r['RetStatus'] ?? 0 ) ? (string) ( $r['Value'] ?? '' ) : new \WP_Error( 'rejected', 'ملی‌پیامک: ' . sanitize_text_field( (string) ( $r['StrRetStatus'] ?? 'خطای نامشخص' ) ) );
		}
		return new \WP_Error( 'config', 'سرویس پیامک وصل نشده است.' );
	}

	private static function kavenegar_id( $r ): string {
		$e = is_array( $r['entries'] ?? null ) ? $r['entries'] : array();
		$e = is_array( $e[0] ?? null ) ? $e[0] : $e;
		return (string) ( $e['messageid'] ?? '' );
	}

	/** @return array|\WP_Error */
	private static function kavenegar( string $endpoint, array $params ) {
		$main = 'shared' === self::provider() ? self::shared() : null;
		$key  = $main ? (string) $main->api_key() : Util::secret( 'sms_key' );
		$res  = wp_remote_post( 'https://api.kavenegar.com/v1/' . rawurlencode( $key ) . '/' . $endpoint . '.json', array( 'timeout' => 15, 'redirection' => 0, 'body' => $params ) );
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'temporary', 'ارتباط با کاوه‌نگار برقرار نشد.' );
		}
		$http = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		$code = (int) ( $data['return']['status'] ?? 0 );
		if ( 200 === $code ) {
			return $data;
		}
		$code = $code ?: $http;
		return new \WP_Error( $http >= 500 || in_array( $code, array( 409, 429 ), true ) ? 'temporary' : 'rejected', 'کاوه‌نگار: ' . sanitize_text_field( (string) ( $data['return']['message'] ?? 'خطای نامشخص' ) ) . ' (کد ' . $code . ')' );
	}

	/** @return array|\WP_Error */
	private static function http( string $url, array $body, array $headers = array() ) {
		$res = wp_remote_post( $url, array( 'timeout' => 15, 'redirection' => 0, 'headers' => $headers + array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ), 'body' => wp_json_encode( $body ) ) );
		if ( is_wp_error( $res ) || (int) wp_remote_retrieve_response_code( $res ) >= 500 ) {
			return new \WP_Error( 'temporary', 'ارتباط با سرویس پیامک برقرار نشد.' );
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return is_array( $data ) ? $data : new \WP_Error( 'rejected', 'پاسخ سرویس پیامک نامعتبر بود.' );
	}

	/** Delivery states from Kavenegar. @return array<string,string> message id => state */
	public static function delivery( array $ids ): array {
		if ( ! in_array( self::provider(), array( 'shared', 'kavenegar' ), true ) ) {
			return array();
		}
		$r   = self::kavenegar( 'sms/status', array( 'messageid' => implode( ',', $ids ) ) );
		$map = array( 6 => 'failed', 10 => 'delivered', 11 => 'undelivered', 13 => 'failed', 14 => 'blocked' );
		$out = array();
		foreach ( is_wp_error( $r ) ? array() : (array) ( $r['entries'] ?? array() ) as $e ) {
			if ( isset( $e['messageid'], $map[ (int) ( $e['status'] ?? 0 ) ] ) ) {
				$out[ (string) $e['messageid'] ] = $map[ (int) $e['status'] ];
			}
		}
		return $out;
	}
}
