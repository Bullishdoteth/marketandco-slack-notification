<?php
/**
 * Shared Slack transport, settings access, and diagnostics.
 *
 * @package WC_Slack_Order_Alerts
 */

namespace WCSOA;

defined( 'ABSPATH' ) || exit;

/**
 * Low-level Slack Web API client used by the order and product-request notifiers.
 */
final class WC_Slack_Client {

	/**
	 * Slack chat.postMessage endpoint.
	 */
	const API_ENDPOINT = 'https://slack.com/api/chat.postMessage';

	/**
	 * WooCommerce logger source.
	 */
	const LOG_SOURCE = 'wc-slack-order-alerts';

	/**
	 * Legacy option name read as a fallback for pre-refactor installs.
	 */
	const LEGACY_OPTION = 'wc_slack_order_alerts_settings';

	/**
	 * Post a raw payload to a single Slack channel.
	 *
	 * Slack returns HTTP 200 even for logical failures, so the JSON "ok" flag is
	 * authoritative and is always inspected.
	 *
	 * @param string $channel Target Slack channel ID.
	 * @param array  $payload Message payload (without channel).
	 * @return array{success:bool,http:int,error:string,response:string}
	 */
	public function send_message( string $channel, array $payload ): array {
		$token = $this->get_bot_token();

		if ( '' === $token ) {
			$this->log_error( 'Cannot send Slack message: the bot token is empty.' );

			return array(
				'success'  => false,
				'http'     => 0,
				'error'    => 'missing_token',
				'response' => __( 'Bot token is not configured.', 'wc-slack-order-alerts' ),
			);
		}

		$payload['channel'] = $channel;
		$body               = wp_json_encode( $payload );

		if ( false === $body ) {
			$this->log_error( 'Cannot JSON-encode the Slack payload.' );

			return array(
				'success'  => false,
				'http'     => 0,
				'error'    => 'invalid_payload',
				'response' => 'Unable to JSON-encode payload.',
			);
		}

		$response = wp_remote_post(
			self::API_ENDPOINT,
			array(
				'timeout'  => 8,
				'blocking' => true,
				'headers'  => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json; charset=utf-8',
				),
				'body'     => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();
			$this->log_error(
				sprintf(
					'Slack request for channel %1$s failed (WP_Error): %2$s',
					$channel,
					$message
				)
			);

			return array(
				'success'  => false,
				'http'     => 0,
				'error'    => 'wp_error',
				'response' => $message,
			);
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$raw_body  = (string) wp_remote_retrieve_body( $response );
		$decoded   = json_decode( $raw_body, true );

		if ( ! is_array( $decoded ) || ! array_key_exists( 'ok', $decoded ) ) {
			$snippet = $this->truncate( $raw_body, 500 );
			$this->log_error(
				sprintf(
					'Slack returned an invalid response for channel %1$s (HTTP %2$d): %3$s',
					$channel,
					$http_code,
					$snippet
				)
			);

			return array(
				'success'  => false,
				'http'     => $http_code,
				'error'    => 'invalid_response',
				'response' => $snippet,
			);
		}

		if ( true !== $decoded['ok'] ) {
			$error   = isset( $decoded['error'] ) ? (string) $decoded['error'] : 'unknown_error';
			$snippet = $this->truncate( $raw_body, 500 );
			$this->log_error(
				sprintf(
					'Slack API error for channel %1$s (HTTP %2$d): %3$s - %4$s',
					$channel,
					$http_code,
					$error,
					$snippet
				)
			);

			return array(
				'success'  => false,
				'http'     => $http_code,
				'error'    => $error,
				'response' => $snippet,
			);
		}

		return array(
			'success'  => true,
			'http'     => $http_code,
			'error'    => '',
			'response' => $raw_body,
		);
	}

	/**
	 * Send one payload to every channel in a list.
	 *
	 * @param string[] $channels Target channel IDs.
	 * @param array    $payload  Message payload (without channel).
	 * @return array{delivered:string[],failed:string[]}
	 */
	public function send_to_channels( array $channels, array $payload ): array {
		$delivered = array();
		$failed    = array();

		foreach ( $channels as $channel ) {
			$result = $this->send_message( (string) $channel, $payload );

			if ( ! empty( $result['success'] ) ) {
				$delivered[] = (string) $channel;
			} else {
				$failed[] = (string) $channel . ' (' . ( isset( $result['error'] ) ? (string) $result['error'] : '' ) . ')';
			}
		}

		return array(
			'delivered' => $delivered,
			'failed'    => $failed,
		);
	}

	/**
	 * Send a payload to an explicitly supplied channel ID or Slack incoming webhook URL.
	 *
	 * @param string $target Target channel ID or https://hooks.slack.com/... webhook URL.
	 * @param array  $payload Message payload (without channel).
	 * @return array{success:bool,http:int,error:string,response:string}
	 */
	public function send_to_target( string $target, array $payload ): array {
		$target = trim( $target );

		if ( '' === $target ) {
			$this->log_error( 'Cannot send Slack message: the target channel or webhook is empty.' );

			return array(
				'success'  => false,
				'http'     => 0,
				'error'    => 'missing_target',
				'response' => __( 'Target channel or webhook is not configured.', 'wc-slack-order-alerts' ),
			);
		}

		if ( 0 === stripos( $target, 'https://hooks.slack.com/' ) ) {
			return $this->send_webhook( $target, $payload );
		}

		return $this->send_message( $target, $payload );
	}

	/**
	 * Post a payload to a Slack incoming webhook URL.
	 *
	 * @param string $url     Webhook URL.
	 * @param array  $payload Message payload.
	 * @return array{success:bool,http:int,error:string,response:string}
	 */
	private function send_webhook( string $url, array $payload ): array {
		$body = wp_json_encode( $payload );

		if ( false === $body ) {
			$this->log_error( 'Cannot JSON-encode the Slack webhook payload.' );

			return array(
				'success'  => false,
				'http'     => 0,
				'error'    => 'invalid_payload',
				'response' => 'Unable to JSON-encode payload.',
			);
		}

		$response = wp_remote_post(
			$url,
			array(
				'timeout'  => 8,
				'blocking' => true,
				'headers'  => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'     => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();
			$this->log_error( sprintf( 'Slack webhook request failed (WP_Error): %s', $message ) );

			return array(
				'success'  => false,
				'http'     => 0,
				'error'    => 'wp_error',
				'response' => $message,
			);
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$raw_body  = trim( (string) wp_remote_retrieve_body( $response ) );
		$snippet   = $this->truncate( $raw_body, 500 );

		if ( 200 !== $http_code || 'ok' !== strtolower( $raw_body ) ) {
			$error = 200 !== $http_code ? 'webhook_http_error' : 'webhook_error';
			$this->log_error(
				sprintf(
					'Slack webhook error (HTTP %1$d): %2$s',
					$http_code,
					$snippet
				)
			);

			return array(
				'success'  => false,
				'http'     => $http_code,
				'error'    => $error,
				'response' => $snippet,
			);
		}

		return array(
			'success'  => true,
			'http'     => $http_code,
			'error'    => '',
			'response' => $raw_body,
		);
	}

	/**
	 * Retrieve a stored plugin setting, falling back to the legacy option name.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback value.
	 * @return mixed
	 */
	public function get_option( string $key, $default = '' ) {
		$settings = get_option( WCSOA_OPTION, array() );

		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		if ( ! array_key_exists( $key, $settings ) ) {
			$legacy = get_option( self::LEGACY_OPTION, array() );

			if ( is_array( $legacy ) && array_key_exists( $key, $legacy ) ) {
				$settings[ $key ] = $legacy[ $key ];
			}
		}

		if ( ! array_key_exists( $key, $settings ) ) {
			return $default;
		}

		return $settings[ $key ];
	}

	/**
	 * Read the configured bot token.
	 *
	 * @return string
	 */
	public function get_bot_token(): string {
		return trim( (string) $this->get_option( 'bot_token', '' ) );
	}

	/**
	 * Read the dedicated daily dispatch channel ID or webhook URL.
	 *
	 * @return string
	 */
	public function get_dispatch_target(): string {
		return trim( (string) $this->get_option( 'dispatch_channel', '' ) );
	}

	/**
	 * Determine whether a feature flag is enabled.
	 *
	 * @param string $key Setting key holding "yes"/"no".
	 * @return bool
	 */
	public function is_enabled( string $key = 'enable' ): bool {
		return 'yes' === $this->get_option( $key, 'no' );
	}

	/**
	 * Read a multi-line channel setting as a clean, unique list.
	 *
	 * @param string $key Setting key holding newline-separated channel IDs.
	 * @return string[]
	 */
	public function get_channels( string $key = 'channels' ): array {
		$raw = (string) $this->get_option( $key, '' );

		if ( '' === trim( $raw ) ) {
			return array();
		}

		$lines    = preg_split( '/\r\n|\r|\n/', $raw );
		$channels = array();

		foreach ( (array) $lines as $line ) {
			$line = trim( sanitize_text_field( (string) $line ) );

			if ( '' !== $line ) {
				$channels[] = $line;
			}
		}

		return array_values( array_unique( $channels ) );
	}

	/**
	 * Escape user-controlled text for Slack mrkdwn control characters.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	public static function escape_mrkdwn( string $text ): string {
		return str_replace(
			array( '&', '<', '>' ),
			array( '&amp;', '&lt;', '&gt;' ),
			$text
		);
	}

	/**
	 * Truncate a string to a maximum length.
	 *
	 * @param string $text  Text to trim.
	 * @param int    $limit Maximum length.
	 * @return string
	 */
	public function truncate( string $text, int $limit ): string {
		if ( function_exists( 'mb_strlen' ) ) {
			if ( mb_strlen( $text ) <= $limit ) {
				return $text;
			}

			return mb_substr( $text, 0, $limit - 1 ) . '…';
		}

		if ( strlen( $text ) <= $limit ) {
			return $text;
		}

		return substr( $text, 0, $limit - 1 ) . '…';
	}

	/**
	 * Turn a Slack result array into an actionable admin message.
	 *
	 * @param array $result Result array from send_message()/send_to_channels().
	 * @return string
	 */
	public function describe_error( array $result ): string {
		$code = isset( $result['error'] ) ? (string) $result['error'] : '';
		$http = isset( $result['http'] ) ? (int) $result['http'] : 0;

		$messages = array(
			'invalid_auth'           => __( 'Slack rejected the bot token (invalid_auth). Double-check the xoxb- token.', 'wc-slack-order-alerts' ),
			'not_authed'             => __( 'No valid token was provided (not_authed).', 'wc-slack-order-alerts' ),
			'account_inactive'       => __( 'The Slack bot account is inactive (account_inactive).', 'wc-slack-order-alerts' ),
			'not_in_channel'         => __( 'The bot is not a member of this channel (not_in_channel). Invite the bot to the channel.', 'wc-slack-order-alerts' ),
			'channel_not_found'      => __( 'Slack could not find that channel ID (channel_not_found). Verify the ID.', 'wc-slack-order-alerts' ),
			'is_archived'            => __( 'That channel is archived (is_archived). Unarchive it or choose another channel.', 'wc-slack-order-alerts' ),
			'missing_scope'          => __( 'The bot token lacks the required scope (missing_scope). Add chat:write and reinstall the app.', 'wc-slack-order-alerts' ),
			'not_allowed_token_type' => __( 'This token type cannot post messages (not_allowed_token_type). Use a Bot User OAuth token.', 'wc-slack-order-alerts' ),
			'missing_token'          => __( 'No bot token is saved. Add your xoxb- token and save the settings.', 'wc-slack-order-alerts' ),
			'missing_target'         => __( 'No dispatch channel or webhook is saved. Configure it in the plugin settings.', 'wc-slack-order-alerts' ),
			'webhook_http_error'     => __( 'The Slack incoming webhook returned a non-200 HTTP response.', 'wc-slack-order-alerts' ),
			'webhook_error'          => __( 'The Slack incoming webhook rejected the message.', 'wc-slack-order-alerts' ),
			'wp_error'               => __( 'The HTTP request could not be completed (network or WordPress HTTP API error).', 'wc-slack-order-alerts' ),
			'invalid_response'       => __( 'Slack returned a response that was not valid JSON.', 'wc-slack-order-alerts' ),
			'invalid_payload'        => __( 'The alert payload could not be JSON-encoded.', 'wc-slack-order-alerts' ),
		);

		if ( isset( $messages[ $code ] ) ) {
			$text = $messages[ $code ];
		} elseif ( '' !== $code ) {
			$text = sprintf(
				/* translators: %s: Slack API error code. */
				__( 'Slack returned an error: %s', 'wc-slack-order-alerts' ),
				$code
			);
		} else {
			$text = __( 'Slack did not confirm delivery.', 'wc-slack-order-alerts' );
		}

		$details = isset( $result['response'] ) ? trim( (string) $result['response'] ) : '';

		if ( '' !== $details && ! in_array( $code, array( 'missing_token', 'missing_target' ), true ) ) {
			$text .= ' ' . sprintf(
				/* translators: %s: raw Slack API response snippet. */
				__( 'Slack response: %s', 'wc-slack-order-alerts' ),
				$this->truncate( $details, 300 )
			);
		}

		return sprintf(
			/* translators: 1: error explanation, 2: HTTP status code. */
			__( '%1$s (HTTP %2$d)', 'wc-slack-order-alerts' ),
			$text,
			$http
		);
	}

	/**
	 * Log an error-level message to WooCommerce → Status → Logs.
	 *
	 * @param string $message Message to log.
	 * @return void
	 */
	public function log_error( string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error(
				$message,
				array( 'source' => self::LOG_SOURCE )
			);
		}
	}

	/**
	 * Log a debug-level trace message to WooCommerce → Status → Logs.
	 *
	 * @param string $message Message to log.
	 * @return void
	 */
	public function log_debug( string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->debug(
				$message,
				array( 'source' => self::LOG_SOURCE )
			);
		}
	}
}
