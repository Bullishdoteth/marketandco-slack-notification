<?php
/**
 * Slack notification dispatcher.
 *
 * @package WC_Slack_Order_Alerts
 */

namespace WCSOA;

defined( 'ABSPATH' ) || exit;

/**
 * Listens for confirmed paid orders and broadcasts them to Slack via the bot API.
 */
final class Slack_Notifier {

	/**
	 * Slack chat.postMessage endpoint.
	 */
	const API_ENDPOINT = 'https://slack.com/api/chat.postMessage';

	/**
	 * Order meta flag written once Slack confirms delivery.
	 */
	const META_SENT = '_wc_slack_alert_sent';

	/**
	 * WooCommerce logger source.
	 */
	const LOG_SOURCE = 'wc-slack-order-alerts';

	/**
	 * Lock lifetime in seconds.
	 */
	const LOCK_TTL = 60;

	/**
	 * Attach WooCommerce order hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'woocommerce_payment_complete', array( $this, 'handle_order' ), 10, 1 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'handle_order' ), 10, 1 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'handle_order' ), 10, 1 );
	}

	/**
	 * Handle a paid-order event with duplicate and race-condition protection.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function handle_order( $order_id ): void {
		$order_id = absint( $order_id );

		if ( ! $order_id ) {
			$this->log_debug( 'Slack alert skipped: an invalid order ID was received.' );
			return;
		}

		if ( ! $this->is_enabled() ) {
			$this->log_debug(
				sprintf(
					'Slack alert skipped for order ID %d: notifications are disabled in the settings.',
					$order_id
				)
			);
			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order ) {
			$this->log_debug(
				sprintf(
					'Slack alert skipped: WooCommerce order %d could not be loaded.',
					$order_id
				)
			);
			return;
		}

		if ( 'yes' === $order->get_meta( self::META_SENT, true ) ) {
			$this->log_debug(
				sprintf(
					'Slack alert skipped for order #%1$s: already delivered (%2$s = yes).',
					$order->get_order_number(),
					self::META_SENT
				)
			);
			return;
		}

		$lock_key = 'wc_slack_lock_' . $order_id;

		if ( false !== get_transient( $lock_key ) ) {
			$this->log_debug(
				sprintf(
					'Slack alert skipped for order #%s: a dispatch lock is already active.',
					$order->get_order_number()
				)
			);
			return;
		}

		$this->log_debug(
			sprintf(
				'Slack alert triggered for order #%s.',
				$order->get_order_number()
			)
		);

		set_transient( $lock_key, time(), self::LOCK_TTL );

		try {
			$this->dispatch( $order );
		} finally {
			delete_transient( $lock_key );
		}
	}

	/**
	 * Send the order alert to every configured channel.
	 *
	 * @param \WC_Order $order Order object.
	 * @return void
	 */
	private function dispatch( \WC_Order $order ): void {
		$channels = $this->get_channels();

		if ( empty( $channels ) ) {			$this->log_error(
				sprintf(
					'Order #%s: no Slack channels configured, alert skipped.',
					$order->get_order_number()
				)
			);

			$order->add_order_note(
				__( 'Slack alert not sent: no Slack channel IDs are configured.', 'wc-slack-order-alerts' ),
				0,
				false
			);

			return;
		}

		$this->log_debug(
			sprintf(
				'Dispatching Slack alert for order #%1$s to %2$d channel(s): %3$s',
				$order->get_order_number(),
				count( $channels ),
				implode( ', ', $channels )
			)
		);

		$payload   = $this->build_payload( $order );
		$delivered = array();
		$failed    = array();

		foreach ( $channels as $channel ) {
			$result = $this->send_payload( $channel, $payload );

			if ( ! empty( $result['success'] ) ) {
				$delivered[] = $channel;
			} else {
				$failed[] = $channel . ' (' . $result['error'] . ')';
			}
		}

		if ( ! empty( $delivered ) ) {
			$order->update_meta_data( self::META_SENT, 'yes' );
			$order->save();

			$note = sprintf(
				/* translators: %s: comma separated Slack channel IDs. */
				__( 'Slack order alert delivered to: %s', 'wc-slack-order-alerts' ),
				implode( ', ', $delivered )
			);

			if ( ! empty( $failed ) ) {
				$note .= ' ' . sprintf(
					/* translators: %s: semicolon separated failed channel IDs and error codes. */
					__( 'Failed channels: %s', 'wc-slack-order-alerts' ),
					implode( '; ', $failed )
				);
			}

			$order->add_order_note( $note, 0, false );

			return;
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: semicolon separated failed channel IDs and error codes. */
				__( 'Slack order alert failed. %s', 'wc-slack-order-alerts' ),
				implode( '; ', $failed )
			),
			0,
			false
		);
	}

	/**
	 * Build the Slack Block Kit payload for an order.
	 *
	 * @param \WC_Order $order Order object.
	 * @return array
	 */
	public function build_payload( \WC_Order $order ): array {
		$number   = $order->get_order_number();
		$edit_url = $order->get_edit_order_url();

		$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		if ( '' === $name ) {
			$name = (string) $order->get_formatted_billing_full_name();
		}
		if ( '' === $name ) {
			$name = __( 'N/A', 'wc-slack-order-alerts' );
		}

		$phone = (string) $order->get_billing_phone();
		if ( '' === trim( $phone ) ) {
			$phone = __( 'N/A', 'wc-slack-order-alerts' );
		}

		$email = (string) $order->get_billing_email();
		if ( '' === trim( $email ) ) {
			$email = __( 'N/A', 'wc-slack-order-alerts' );
		}

		$payment = (string) $order->get_payment_method_title();
		if ( '' === trim( $payment ) ) {
			$payment = __( 'N/A', 'wc-slack-order-alerts' );
		}

		$total = $this->decode( (string) $order->get_formatted_order_total() );
		if ( '' === trim( $total ) ) {
			$total = $this->format_money( $order, (float) $order->get_total() );
		}

		$marketco_fee = $this->get_numeric_meta( $order, '_marketco_delivery_fee' );
		if ( null !== $marketco_fee ) {
			$delivery = $this->format_money( $order, $marketco_fee );
		} else {
			$delivery_fee = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
			$delivery     = $this->format_money( $order, $delivery_fee );
		}

		$is_gift       = $this->is_gift_order( $order );
		$recipient     = $this->get_gift_recipient( $order );
		$delivery_mode = trim( (string) $order->get_meta( '_marketco_delivery_mode', true ) );

		$address = ( $is_gift && '' !== $recipient['address'] )
			? $this->clean_address_meta( $recipient['address'] )
			: $this->get_delivery_address( $order );

		$zone = $this->get_meta_value(
			$order,
			array(
				'_marketco_delivery_zone',
				'_billing_delivery_zone',
				'_shipping_delivery_zone',
				'delivery_zone',
				'_delivery_zone',
				'billing_delivery_zone',
				'shipping_delivery_zone',
			)
		);
		if ( '' === $zone ) {
			$zone = $this->get_shipping_method_title( $order );
		}
		if ( '' === $zone ) {
			$zone = __( 'N/A', 'wc-slack-order-alerts' );
		}

		$axis = $this->get_meta_value(
			$order,
			array(
				'_marketco_delivery_axis',
				'_billing_delivery_axis',
				'_shipping_delivery_axis',
				'delivery_axis',
				'_delivery_axis',
				'billing_delivery_axis',
				'shipping_delivery_axis',
			)
		);
		if ( '' === $axis ) {
			$axis = __( 'N/A', 'wc-slack-order-alerts' );
		}

		$note = trim( (string) $order->get_customer_note() );
		if ( '' === $note ) {
			$note = __( 'None', 'wc-slack-order-alerts' );
		}

		$blocks = array();

		$blocks[] = array(
			'type' => 'section',
			'text' => array(
				'type' => 'mrkdwn',
				'text' => sprintf(
					'*New Paid Order* <%1$s|#%2$s>',
					esc_url_raw( $edit_url ),
					self::escape_mrkdwn( (string) $number )
				),
			),
		);

		$blocks[] = array(
			'type'   => 'section',
			'fields' => array(
				$this->make_field( __( 'Customer', 'wc-slack-order-alerts' ), $name ),
				$this->make_field( __( 'Phone', 'wc-slack-order-alerts' ), $phone ),
				$this->make_field( __( 'Email', 'wc-slack-order-alerts' ), $email ),
				$this->make_field( __( 'Payment Method', 'wc-slack-order-alerts' ), $payment ),
				$this->make_field( __( 'Total Paid', 'wc-slack-order-alerts' ), $total ),
				$this->make_field( __( 'Delivery Fee', 'wc-slack-order-alerts' ), $delivery ),
			),
		);

		$logistics = array(
			$this->make_field( __( 'Delivery Zone', 'wc-slack-order-alerts' ), $zone ),
			$this->make_field( __( 'Delivery Axis', 'wc-slack-order-alerts' ), $axis ),
		);

		if ( '' !== $delivery_mode ) {
			$logistics[] = $this->make_field( __( 'Delivery Mode', 'wc-slack-order-alerts' ), $delivery_mode );
		}

		$blocks[] = array(
			'type'   => 'section',
			'fields' => $logistics,
		);

		if ( $is_gift ) {
			$recipient_fields = array();

			if ( '' !== $recipient['name'] ) {
				$recipient_fields[] = $this->make_field( __( 'Recipient Name', 'wc-slack-order-alerts' ), $recipient['name'] );
			}

			if ( '' !== $recipient['phone'] ) {
				$recipient_fields[] = $this->make_field( __( 'Recipient Phone', 'wc-slack-order-alerts' ), $recipient['phone'] );
			}

			if ( ! empty( $recipient_fields ) ) {
				$blocks[] = array(
					'type'   => 'section',
					'fields' => $recipient_fields,
				);
			}
		}

		$blocks[] = $this->make_section( __( 'Delivery Address', 'wc-slack-order-alerts' ), $address );
		$blocks[] = $this->make_section( __( 'Customer Order Notes', 'wc-slack-order-alerts' ), $note );
		$blocks[] = array( 'type' => 'divider' );
		$blocks[] = $this->make_section( __( 'Order Items', 'wc-slack-order-alerts' ), $this->build_items_list( $order ) );

		$fallback = sprintf(
			/* translators: 1: order number, 2: customer name, 3: order total. */
			__( 'New paid order #%1$s for %2$s - %3$s', 'wc-slack-order-alerts' ),
			$number,
			$name,
			$total
		);

		return array(
			'text'        => $this->truncate( $fallback, 3000 ),
			'attachments' => array(
				array(
					'color'  => '#36a64f',
					'blocks' => $blocks,
				),
			),
		);
	}

	/**
	 * Send a raw payload to one Slack channel.
	 *
	 * Slack returns HTTP 200 even for logical failures, so the JSON "ok" flag is
	 * authoritative and is always inspected.
	 *
	 * @param string $channel Target Slack channel ID.
	 * @param array  $payload Message payload (without channel).
	 * @return array{success:bool,http:int,error:string,response:string}
	 */
	public function send_payload( string $channel, array $payload ): array {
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
	 * Determine whether notifications are enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return 'yes' === $this->get_option( 'enable', 'no' );
	}

	/**
	 * Read the configured channel IDs as a clean list.
	 *
	 * @return string[]
	 */
	public function get_channels(): array {
		$raw = (string) $this->get_option( 'channels', '' );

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
	 * Retrieve a stored plugin setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback value.
	 * @return mixed
	 */
	public function get_option( string $key, $default = '' ) {
		$settings = get_option( WCSOA_OPTION, array() );

		if ( ! is_array( $settings ) || ! array_key_exists( $key, $settings ) ) {
			return $default;
		}

		return $settings[ $key ];
	}

	/**
	 * Read the configured bot token.
	 *
	 * @return string
	 */
	private function get_bot_token(): string {
		return trim( (string) $this->get_option( 'bot_token', '' ) );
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
	 * Build a two-column Slack field text object.
	 *
	 * @param string $label Field label.
	 * @param string $value Field value.
	 * @return array
	 */
	private function make_field( string $label, string $value ): array {
		return array(
			'type' => 'mrkdwn',
			'text' => sprintf( '*%s*', self::escape_mrkdwn( $label ) )
				. "\n"
				. self::escape_mrkdwn( $this->truncate( $value, 1900 ) ),
		);
	}

	/**
	 * Build a full-width Slack section block.
	 *
	 * @param string $label Section label.
	 * @param string $value Section value.
	 * @return array
	 */
	private function make_section( string $label, string $value ): array {
		$text = sprintf( '*%s*', self::escape_mrkdwn( $label ) )
			. "\n"
			. self::escape_mrkdwn( $value );

		return array(
			'type' => 'section',
			'text' => array(
				'type' => 'mrkdwn',
				'text' => $this->truncate( $text, 2900 ),
			),
		);
	}

	/**
	 * Decode formatted WooCommerce HTML into plain text.
	 *
	 * @param string $html HTML string.
	 * @return string
	 */
	private function decode( string $html ): string {
		return html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Format an amount using the order currency.
	 *
	 * @param \WC_Order $order  Order object.
	 * @param float     $amount Amount to format.
	 * @return string
	 */
	private function format_money( \WC_Order $order, float $amount ): string {
		if ( function_exists( 'wc_price' ) ) {
			return $this->decode(
				(string) wc_price(
					$amount,
					array( 'currency' => $order->get_currency() )
				)
			);
		}

		return number_format( $amount, 2 );
	}

	/**
	 * Resolve the delivery address, preferring shipping over billing.
	 *
	 * @param \WC_Order $order Order object.
	 * @return string
	 */
	private function get_delivery_address( \WC_Order $order ): string {
		$raw = $order->get_address( 'shipping' );

		if ( empty( $raw['address_1'] ) && empty( $raw['city'] ) && empty( $raw['postcode'] ) ) {
			$raw = $order->get_address( 'billing' );
		}

		$address = '';

		if ( function_exists( 'WC' ) && ! empty( WC()->countries ) ) {
			$formatted = WC()->countries->get_formatted_address( $raw );
			$address   = $this->decode(
				str_replace(
					array( '<br/>', '<br />', '<br>' ),
					"\n",
					(string) $formatted
				)
			);
		}

		if ( '' === trim( $address ) ) {
			$address_html = $order->get_formatted_shipping_address();

			if ( '' === trim( (string) $address_html ) ) {
				$address_html = $order->get_formatted_billing_address();
			}

			$address = $this->decode(
				str_replace(
					array( '<br/>', '<br />', '<br>' ),
					"\n",
					(string) $address_html
				)
			);
		}

		$address = trim( $address );

		return '' !== $address ? $address : __( 'N/A', 'wc-slack-order-alerts' );
	}

	/**
	 * Return the first non-empty custom meta value from a list of keys.
	 *
	 * @param \WC_Order $order Order object.
	 * @param string[]  $keys  Meta keys to test.
	 * @return string
	 */
	private function get_meta_value( \WC_Order $order, array $keys ): string {
		foreach ( $keys as $key ) {
			$value = $order->get_meta( $key, true );

			if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
				return (string) $value;
			}
		}

		return '';
	}

	/**
	 * Determine whether the order is a gift order.
	 *
	 * @param \WC_Order $order Order object.
	 * @return bool
	 */
	private function is_gift_order( \WC_Order $order ): bool {
		$flag = $order->get_meta( '_marketco_is_gift', true );

		if ( is_scalar( $flag ) && '' !== trim( (string) $flag ) ) {
			$normalized = strtolower( trim( (string) $flag ) );

			if ( in_array( $normalized, array( '1', 'yes', 'true', 'on' ), true ) ) {
				return true;
			}

			if ( in_array( $normalized, array( '0', 'no', 'false', 'off' ), true ) ) {
				return false;
			}
		}

		$mode = $order->get_meta( '_marketco_delivery_mode', true );

		if ( is_scalar( $mode ) && '' !== trim( (string) $mode ) ) {
			return false !== stripos( (string) $mode, 'gift' );
		}

		return '' !== trim( (string) $order->get_meta( '_marketco_recipient_name', true ) )
			|| '' !== trim( (string) $order->get_meta( '_marketco_recipient_address', true ) );
	}

	/**
	 * Read gift recipient details from order meta.
	 *
	 * @param \WC_Order $order Order object.
	 * @return array{name:string,phone:string,address:string}
	 */
	private function get_gift_recipient( \WC_Order $order ): array {
		return array(
			'name'    => trim( (string) $order->get_meta( '_marketco_recipient_name', true ) ),
			'phone'   => trim( (string) $order->get_meta( '_marketco_recipient_phone', true ) ),
			'address' => trim( (string) $order->get_meta( '_marketco_recipient_address', true ) ),
		);
	}

	/**
	 * Read a numeric order meta value, tolerating currency separators.
	 *
	 * @param \WC_Order $order Order object.
	 * @param string    $key   Meta key.
	 * @return float|null
	 */
	private function get_numeric_meta( \WC_Order $order, string $key ): ?float {
		$value = $order->get_meta( $key, true );

		if ( ! is_scalar( $value ) ) {
			return null;
		}

		$value = trim( (string) $value );

		if ( '' === $value ) {
			return null;
		}

		$normalized = preg_replace( '/[^0-9.\-]/', '', $value );

		if ( null === $normalized || '' === $normalized || ! is_numeric( $normalized ) ) {
			return null;
		}

		return (float) $normalized;
	}

	/**
	 * Normalize a plain-text or lightly formatted address meta value.
	 *
	 * @param string $value Raw address.
	 * @return string
	 */
	private function clean_address_meta( string $value ): string {
		$value = str_replace(
			array( '<br/>', '<br />', '<br>', "\r\n", "\r" ),
			array( "\n", "\n", "\n", "\n", "\n" ),
			$value
		);

		return trim( $this->decode( $value ) );
	}

	/**
	 * Fall back to the order's shipping method title(s).
	 *
	 * @param \WC_Order $order Order object.
	 * @return string
	 */
	private function get_shipping_method_title( \WC_Order $order ): string {
		$names = array();

		foreach ( $order->get_shipping_methods() as $method ) {
			$name = (string) $method->get_name();

			if ( '' !== trim( $name ) ) {
				$names[] = $name;
			}
		}

		return implode( ', ', $names );
	}

	/**
	 * Build the bulleted order line-item list.
	 *
	 * @param \WC_Order $order Order object.
	 * @return string
	 */
	private function build_items_list( \WC_Order $order ): string {
		$lines = array();

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}

			$name      = (string) $item->get_name();
			$quantity  = (int) $item->get_quantity();
			$variation = $this->get_variation_text( $item );
			$subtotal  = $this->decode( (string) $order->get_formatted_line_subtotal( $item ) );

			$line = '• ' . $name;

			if ( '' !== $variation ) {
				$line .= ' (' . $variation . ')';
			}

			$line .= sprintf( ' × %1$d — %2$s', $quantity, $subtotal );

			$lines[] = $line;
		}

		return ! empty( $lines ) ? implode( "\n", $lines ) : __( 'None', 'wc-slack-order-alerts' );
	}

	/**
	 * Extract formatted variation / item meta for a line item.
	 *
	 * @param \WC_Order_Item_Product $item Line item.
	 * @return string
	 */
	private function get_variation_text( \WC_Order_Item_Product $item ): string {
		$parts = array();

		foreach ( $item->get_formatted_meta_data( '' ) as $meta ) {
			if ( ! is_object( $meta ) || empty( $meta->display_key ) ) {
				continue;
			}

			$key   = $this->decode( wp_strip_all_tags( (string) $meta->display_key ) );
			$value = $this->decode( wp_strip_all_tags( (string) $meta->display_value ) );
			$pair  = trim( $key . ': ' . $value );

			if ( '' !== $pair ) {
				$parts[] = $pair;
			}
		}

		return implode( ', ', $parts );
	}

	/**
	 * Truncate a string to a maximum length.
	 *
	 * @param string $text  Text to trim.
	 * @param int    $limit Maximum length.
	 * @return string
	 */
	private function truncate( string $text, int $limit ): string {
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
	 * Log a diagnostic message to WooCommerce → Status → Logs.
	 *
	 * @param string $message Message to log.
	 * @return void
	 */
	private function log_error( string $message ): void {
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
	private function log_debug( string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->debug(
				$message,
				array( 'source' => self::LOG_SOURCE )
			);
		}
	}
}
