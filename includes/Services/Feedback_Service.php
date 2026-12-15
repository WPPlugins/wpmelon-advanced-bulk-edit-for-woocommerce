<?php
/**
 * Relays a "Send feedback" message to WPMelon's Support Desk (#448).
 *
 * @package WCABE_G2
 */

namespace WCABE_G2\Services;

use WCABE_G2\Helpers\Feedback_Context;

defined( 'ABSPATH' ) || exit;

/**
 * Sends one feedback message from the window to the Support Desk, and only
 * when the person clicks Send. The request carries the message, the optional
 * email and, only when ticked, the technical details the window showed
 * (Helpers\Feedback_Context). Nothing is stored on the site.
 *
 * The request is made server-side so the browser loads nothing from another
 * host, with its own User-Agent: WordPress's default one carries the site URL.
 */
class Feedback_Service {

	/** The Support Desk's plugin-feedback route. Filter: `wpmelon_feedback_endpoint`. */
	public const DEFAULT_ENDPOINT = 'https://helpdesk.wpmelon.com/api/plugin-feedback';

	/** The plugin's slug, as the Desk knows it. */
	public const PLUGIN = 'wpmelon-advanced-bulk-edit-for-woocommerce';

	public const MESSAGE_MIN = 10;
	public const MESSAGE_MAX = 5000;

	/** The Desk refuses a body over 64 KB. */
	public const MAX_BODY_BYTES = 65536;

	public const TIMEOUT = 15;

	/**
	 * The Desk route, after `wpmelon_feedback_endpoint`; '' when the filter
	 * returned something that is not an http(s) URL.
	 */
	public static function endpoint(): string {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- One name shared by every WPMelon plugin's feedback window, on purpose (#448).
		$url = apply_filters( 'wpmelon_feedback_endpoint', self::DEFAULT_ENDPOINT );
		if ( ! is_string( $url ) ) {
			return '';
		}
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		return in_array( $scheme, [ 'http', 'https' ], true ) ? $url : '';
	}

	public static function user_agent(): string {
		return 'WPMelon-Feedback/' . WCABE_G2_VERSION;
	}

	/**
	 * The message's length as the Desk counts it: characters of the trimmed text.
	 *
	 * @param string $message Message.
	 */
	public static function message_length( string $message ): int {
		$message = trim( $message );
		return function_exists( 'mb_strlen' ) ? mb_strlen( $message, 'UTF-8' ) : strlen( $message );
	}

	/**
	 * Why the message or email can't be sent, or null.
	 *
	 * @param string $message Message.
	 * @param string $email   Email, '' for none.
	 */
	public static function validate( string $message, string $email ): ?\WP_Error {
		$length = self::message_length( $message );
		if ( $length < self::MESSAGE_MIN ) {
			return new \WP_Error(
				'wcabe_g2_feedback_too_short',
				/* translators: %d: the minimum number of characters (10). */
				sprintf( __( 'Please write at least %d characters.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), self::MESSAGE_MIN ),
				[ 'status' => 400 ]
			);
		}
		if ( $length > self::MESSAGE_MAX ) {
			return new \WP_Error(
				'wcabe_g2_feedback_too_long',
				/* translators: %d: the maximum number of characters (5000). */
				sprintf( __( 'Please keep it under %d characters.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ), self::MESSAGE_MAX ),
				[ 'status' => 400 ]
			);
		}
		if ( '' !== $email && ! is_email( $email ) ) {
			return new \WP_Error(
				'wcabe_g2_feedback_bad_email',
				__( 'That email address doesn’t look right. Fix it or leave it empty.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
				[ 'status' => 400 ]
			);
		}
		return null;
	}

	/**
	 * The JSON body the Desk receives. Mirrored by feedbackPayloadPreview() in
	 * utils/feedback.ts, which the window shows: change both together.
	 *
	 * @param string                    $message Message.
	 * @param string                    $email   Email, '' for none.
	 * @param array<string, mixed>|null $context Technical details, null for none.
	 * @return array<string, mixed>
	 */
	public static function payload( string $message, string $email, ?array $context ): array {
		$payload = [
			'plugin'         => self::PLUGIN,
			'plugin_version' => WCABE_G2_VERSION,
			'edition'        => Feedback_Context::edition(),
			'message'        => trim( $message ),
		];
		if ( '' !== $email ) {
			$payload['email'] = $email;
		}
		if ( null !== $context ) {
			$payload['context'] = Feedback_Context::sanitize( $context );
		}
		// The Desk's honeypot: always empty from a real form.
		$payload['website'] = '';
		return $payload;
	}

	/**
	 * Sends the message. Never stores anything.
	 *
	 * @param string                    $message Message.
	 * @param string                    $email   Email, '' for none.
	 * @param array<string, mixed>|null $context Technical details, null for none.
	 * @return true|\WP_Error
	 */
	public function send( string $message, string $email, ?array $context ) {
		$email   = trim( $email );
		$invalid = self::validate( $message, $email );
		if ( null !== $invalid ) {
			return $invalid;
		}

		// Unescaped, so the size checked is the size sent (an escaped non-ASCII character takes 6 bytes or more).
		$body = wp_json_encode( self::payload( $message, $email, $context ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $body ) {
			return self::error( 'wcabe_g2_feedback_failed', 400 );
		}
		if ( strlen( $body ) > self::MAX_BODY_BYTES ) {
			return self::error( 'wcabe_g2_feedback_too_large', 413 );
		}

		$endpoint = self::endpoint();
		if ( '' === $endpoint ) {
			return self::error( 'wcabe_g2_feedback_unreachable', 424 );
		}

		$response = wp_remote_post(
			$endpoint,
			[
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'user-agent'  => self::user_agent(),
				'cookies'     => [],
				'headers'     => [
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				],
				'body'        => $body,
				'data_format' => 'body',
			]
		);

		if ( is_wp_error( $response ) ) {
			return self::error( 'wcabe_g2_feedback_unreachable', 424 );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}
		switch ( $code ) {
			case 413:
				return self::error( 'wcabe_g2_feedback_too_large', 413 );
			case 422:
				return self::error( 'wcabe_g2_feedback_invalid', 400 );
			case 429:
				return self::error( 'wcabe_g2_feedback_throttled', 429 );
			default:
				return self::error( 'wcabe_g2_feedback_failed', 424 );
		}
	}

	/**
	 * A send failure in plain words. The window shows its own text for each code.
	 *
	 * @param string $code   Error code.
	 * @param int    $status HTTP status of our route. A failure of the Desk is 424, not a 5xx: some hosts and
	 *                       proxies replace 5xx bodies with their own page, and the window needs the code.
	 */
	private static function error( string $code, int $status ): \WP_Error {
		$messages = [
			'wcabe_g2_feedback_unreachable' => __( 'Couldn’t reach WPMelon. Check your connection and try again in a moment.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'wcabe_g2_feedback_too_large'   => __( 'This message is too large to send. Untick “Include technical details” or shorten it.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'wcabe_g2_feedback_invalid'     => __( 'WPMelon couldn’t accept this message. Check it and try again.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'wcabe_g2_feedback_throttled'   => __( 'Too many messages were sent from this site just now. Please try again later.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
			'wcabe_g2_feedback_failed'      => __( 'Your message couldn’t be sent. Please try again in a moment.', 'wpmelon-advanced-bulk-edit-for-woocommerce' ),
		];
		return new \WP_Error( $code, $messages[ $code ] ?? $messages['wcabe_g2_feedback_failed'], [ 'status' => $status ] );
	}
}
