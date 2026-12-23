<?php
/**
 * HTML email with an optional SMTP connection.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Mailer {
	private static bool $ours = false;
	private static string $error = '';

	public static function init(): void {
		add_action( 'phpmailer_init', array( self::class, 'smtp' ), 99 );
	}

	/** @param \PHPMailer\PHPMailer\PHPMailer $mailer */
	public static function smtp( $mailer ): void {
		if ( ! Util::get( 'smtp_on' ) || '' === Util::get( 'smtp_host' ) || ( ! self::$ours && ! Util::get( 'smtp_site' ) ) ) {
			return;
		}
		$secure = (string) Util::get( 'smtp_secure' );
		$mailer->isSMTP();
		$mailer->Host        = (string) Util::get( 'smtp_host' ); // phpcs:disable WordPress.NamingConventions
		$mailer->Port        = (int) Util::get( 'smtp_port' );
		$mailer->SMTPSecure  = in_array( $secure, array( 'tls', 'ssl' ), true ) ? $secure : '';
		$mailer->SMTPAutoTLS = 'none' !== $secure;
		$mailer->SMTPAuth    = '' !== Util::get( 'smtp_user' );
		$mailer->Username    = (string) Util::get( 'smtp_user' );
		$mailer->Password    = Util::secret( 'smtp_pass' );
		$mailer->Timeout     = 15; // phpcs:enable
	}

	/** @return string|\WP_Error Empty string on success (SMTP gives no delivery id). */
	public static function send( string $to, string $subject, string $heading, string $body, array $extra = array() ) {
		$name    = (string) Util::get( 'from_name' ) ?: html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' );
		$from    = (string) Util::get( 'from_email' ) ?: (string) get_option( 'woocommerce_email_from_address', get_option( 'admin_email' ) );
		$headers = array( 'Content-Type: text/html; charset=UTF-8', 'From: ' . str_replace( array( "\r", "\n", '<', '>', '"' ), '', $name ) . ' <' . $from . '>' );
		if ( ! empty( $extra['unsubscribe'] ) ) {
			$headers[] = 'List-Unsubscribe: <' . $extra['unsubscribe'] . '>';
		}
		$catch       = static function ( $e ): void {
			self::$error = $e instanceof \WP_Error ? $e->get_error_message() : '';
		};
		self::$ours  = true;
		self::$error = '';
		add_action( 'wp_mail_failed', $catch );
		$ok = wp_mail( $to, $subject, self::html( $heading, $body, $extra ), $headers );
		remove_action( 'wp_mail_failed', $catch );
		self::$ours = false;
		return $ok ? '' : new \WP_Error( 'temporary', 'ایمیل ارسال نشد: ' . ( self::$error ?: 'خطای نامشخص' ) );
	}

	/** Table layout with inline styles, for email clients. */
	public static function html( string $heading, string $body, array $extra = array() ): string {
		$accent = sanitize_hex_color( (string) Util::get( 'email_accent' ) ) ?: '#8f1748';
		$font   = 'font-family:Vazirmatn,Tahoma,Arial,sans-serif;';
		$code   = '';
		if ( ! empty( $extra['code'] ) ) {
			$code = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:24px 0"><tr><td align="center" style="padding:20px;border:2px dashed ' . $accent . ';border-radius:12px"><div style="' . $font . 'font-size:13px;color:#6b6880">کد تخفیف شما</div><div dir="ltr" style="font-family:Consolas,Menlo,monospace;font-size:26px;font-weight:bold;letter-spacing:2px;color:' . $accent . '">' . esc_html( $extra['code'] ) . '</div>' . ( ! empty( $extra['expiry'] ) ? '<div style="' . $font . 'font-size:13px;color:#6b6880">اعتبار تا ' . esc_html( $extra['expiry'] ) . '</div>' : '' ) . '</td></tr></table>';
			$code .= '<p style="text-align:center;margin:0 0 8px"><a href="' . esc_url( $extra['link'] ?? home_url( '/' ) ) . '" style="' . $font . 'display:inline-block;padding:12px 28px;border-radius:10px;background:' . $accent . ';color:#ffffff;text-decoration:none;font-weight:bold">استفاده از تخفیف</a></p>';
		}
		$footer = (string) Util::get( 'email_footer' );
		return '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width"></head><body style="margin:0;background:#f5f4f8"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f4f8"><tr><td align="center" style="padding:24px 12px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:16px"><tr><td dir="rtl" style="' . $font . 'padding:32px 28px;font-size:15px;line-height:2;color:#1f1d2b;text-align:right"><div style="font-size:14px;color:' . $accent . ';font-weight:bold">' . esc_html( get_bloginfo( 'name' ) ) . '</div>'
			. ( '' !== $heading ? '<h1 style="' . $font . 'margin:8px 0 12px;font-size:22px;line-height:1.7">' . esc_html( $heading ) . '</h1>' : '' )
			. wpautop( wp_kses_post( $body ) ) . $code
			. '</td></tr></table><p dir="rtl" style="' . $font . 'max-width:560px;font-size:12px;line-height:2;color:#6b6880">' . nl2br( esc_html( $footer ) )
			. ( ! empty( $extra['unsubscribe'] ) ? '<br><a href="' . esc_url( $extra['unsubscribe'] ) . '" style="color:#6b6880">لغو دریافت این پیام‌ها</a>' : '' ) . '</p></td></tr></table></body></html>';
	}
}
