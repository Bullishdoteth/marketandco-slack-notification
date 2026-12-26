<?php
/**
 * Slack notification dispatcher for failed and cancelled orders.
 *
 * @package WC_Slack_Order_Alerts
 */

namespace WCSOA;

defined( 'ABSPATH' ) || exit;

/**
 * Listens for failed/cancelled orders and broadcasts them to Slack via the bot API.
 */
final class WC_Slack_Order_Status_Notifier {

	/**
	 * Order meta flag written once a failed-order alert is delivered.
	 */
	const META_FAILED_SENT = '_wc_slack_alert_failed_sent';

	/**
	 * Order meta flag written once a cancelled-order alert is delivered.
	 */
	const META_CANCELLED_SENT = '_wc_slack_alert_cancelled_sent';

	/**
	 * Lock lifetime in seconds.
	 */
	const LOCK_TTL = 60;

	/**
	 * Shared Slack transport client.
	 *
	 * @var WC_Slack_Client
	 */
	private WC_Slack_Client $client;

	/**
	 * Constructor.
	 *
	 * @param WC_Slack_Client|null $client Optional shared client (created when omitted).
	 */
	public function __construct( ?WC_Slack_Client $client = null ) {
		$this->client = $client ?? new WC_Slack_Client();
	}

	/**
	 * Attach WooCommerce order hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'woocommerce_order_status_failed', array( $this, 'handle_failed_order' ), 10, 1 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'handle_cancelled_order' ), 10, 1 );
	}

	/**
	 * Handle a failed order event.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function handle_failed_order( $order_id ): void {
		$this->handle_order( $order_id, 'failed' );
	}

	/**
	 * Handle a cancelled order event.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function handle_cancelled_order( $order_id ): void {
		$this->handle_order( $order_id, 'cancelled' );
	}

	/**
	 * Handle an order status event with duplicate and race-condition protection.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $status   Order status context (failed|cancelled).
	 * @return void
	 */
	private function handle_order( $order_id, string $status ): void {
		$order_id = absint( $order_id );

		if ( ! $order_id ) {
			$this->client->log_debug( 'Slack order status alert skipped: an invalid order ID was received.' );
			return;
		}

		if ( ! $this->is_enabled() ) {
			$this->client->log_debug(
				sprintf(
					'Slack %1$s order alert skipped for order ID %2$d: notifications are disabled in the settings.',
					$status,
					$order_id
				)
			);
			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order ) {
			$this->client->log_debug(
				sprintf(
					'Slack %1$s order alert skipped: WooCommerce order %2$d could not be loaded.',
					$status,
					$order_id
				)
			);
			return;
		}

		$meta_key = $this->get_meta_key( $status );

		if ( 'yes' === $order->get_meta( $meta_key, true ) ) {
			$this->client->log_debug(
				sprintf(
					'Slack %1$s order alert skipped for order #%2$s: already delivered (%3$s = yes).',
					$status,
					$order->get_order_number(),
					$meta_key
				)
			);
			return;
		}

		$lock_key = 'wc_slack_status_lock_' . $status . '_' . $order_id;

		if ( false !== get_transient( $lock_key ) ) {
			$this->client->log_debug(
				sprintf(
					'Slack %1$s order alert skipped for order #%2$s: a dispatch lock is already active.',
					$status,
					$order->get_order_number()
				)
			);
			return;
		}

		$this->client->log_debug(
			sprintf(
				'Slack %1$s order alert triggered for order #%2$s.',
				$status,
				$order->get_order_number()
			)
		);

		set_transient( $lock_key, time(), self::LOCK_TTL );

		try {
			$this->dispatch( $order, $status );
		} finally {
			delete_transient( $lock_key );
		}
	}

	/**
	 * Send the order status alert to every configured channel.
	 *
	 * @param \WC_Order $order  Order object.
	 * @param string    $status Order status context (failed|cancelled).
	 * @return void
	 */
	private function dispatch( \WC_Order $order, string $status ): void {
		$channels = $this->get_channels();

		if ( empty( $channels ) ) {
			$this->client->log_error(
				sprintf(
					'%1$s order #%2$s: no Slack channels configured, alert skipped.',
					ucfirst( $status ),
					$order->get_order_number()
				)
			);

			$order->add_order_note(
				sprintf(
					/* translators: %s: order status. */
					__( 'Slack %s order alert not sent: no Slack channel IDs are configured.', 'wc-slack-order-alerts' ),
					$status
				),
				0,
				false
			);

			return;
		}

		$payload   = $this->build_payload( $order, $status );
		$delivered = array();
		$failed    = array();

		foreach ( $channels as $channel ) {
			$result = $this->client->send_message( $channel, $payload );

			if ( ! empty( $result['success'] ) ) {
				$delivered[] = $channel;
			} else {
				$failed[] = $channel . ' (' . $result['error'] . ')';
			}
		}

		if ( ! empty( $delivered ) ) {
			$order->update_meta_data( $this->get_meta_key( $status ), 'yes' );
			$order->save();

			$note = sprintf(
				/* translators: 1: order status, 2: comma separated Slack channel IDs. */
				__( 'Slack %1$s order alert delivered to: %2$s', 'wc-slack-order-alerts' ),
				$status,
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
				/* translators: 1: order status, 2: semicolon separated failed channel IDs and error codes. */
				__( 'Slack %1$s order alert failed. %2$s', 'wc-slack-order-alerts' ),
				$status,
				implode( '; ', $failed )
			),
			0,
			false
		);
	}

	/**
	 * Build the Slack Block Kit payload for a failed/cancelled order.
	 *
	 * @param \WC_Order $order  Order object.
	 * @param string    $status Order status context (failed|cancelled).
	 * @return array
	 */
	public function build_payload( \WC_Order $order, string $status = 'failed' ): array {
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

		$note = trim( (string) $order->get_customer_note() );
		if ( '' === $note ) {
			$note = __( 'None', 'wc-slack-order-alerts' );
		}

		$status_label = 'cancelled' === $status ? __( 'Cancelled Order', 'wc-slack-order-alerts' ) : __( 'Failed Order', 'wc-slack-order-alerts' );
		$color        = 'cancelled' === $status ? '#d97706' : '#dc2626';
		$emoji        = 'cancelled' === $status ? '⚠️' : '❌';

		$blocks = array();

		$blocks[] = array(
			'type' => 'section',
			'text' => array(
				'type' => 'mrkdwn',
				'text' => sprintf(
					'*%1$s %2$s* <%3$s|#%4$s>',
					$emoji,
					self::escape_mrkdwn( $status_label ),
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
				$this->make_field( __( 'Order Total', 'wc-slack-order-alerts' ), $total ),
				$this->make_field( __( 'Status', 'wc-slack-order-alerts' ), ucfirst( $status ) ),
			),
		);

		$address = $this->get_delivery_address( $order );
		$blocks[] = $this->make_section( __( 'Delivery Address', 'wc-slack-order-alerts' ), $address );
		$blocks[] = $this->make_section( __( 'Customer Order Notes', 'wc-slack-order-alerts' ), $note );
		$blocks[] = array( 'type' => 'divider' );
		$blocks[] = $this->make_section( __( 'Order Items', 'wc-slack-order-alerts' ), $this->build_items_list( $order ) );

		$fallback = sprintf(
			/* translators: 1: status, 2: order number, 3: customer name, 4: order total. */
			__( '%1$s order #%2$s for %3$s - %4$s', 'wc-slack-order-alerts' ),
			ucfirst( $status ),
			$number,
			$name,
			$total
		);

		return array(
			'text'        => $this->client->truncate( $fallback, 3000 ),
			'attachments' => array(
				array(
					'color'  => $color,
					'blocks' => $blocks,
				),
			),
		);
	}

	/**
	 * Build a small Block Kit payload used by the admin connection test.
	 *
	 * @param string $channel Target channel ID.
	 * @param string $status  Status context.
	 * @return array
	 */
	public function build_test_payload( string $channel, string $status = 'failed' ): array {
		$timestamp    = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );
		$status_label = 'cancelled' === $status ? __( 'Cancelled Order', 'wc-slack-order-alerts' ) : __( 'Failed Order', 'wc-slack-order-alerts' );
		$color        = 'cancelled' === $status ? '#d97706' : '#dc2626';

		return array(
			'text'        => sprintf( __( '%s alert - connection test', 'wc-slack-order-alerts' ), $status_label ),
			'attachments' => array(
				array(
					'color'  => $color,
					'blocks' => array(
						array(
							'type' => 'section',
							'text' => array(
								'type' => 'mrkdwn',
								'text' => sprintf(
									'*%s - Connection Test*',
									self::escape_mrkdwn( $status_label )
								),
							),
						),
						array(
							'type' => 'section',
							'text' => array(
								'type' => 'mrkdwn',
								'text' => sprintf(
									/* translators: 1: channel ID, 2: date and time. */
									__( 'The bot successfully posted a %3$s test to *%1$s* at %2$s.', 'wc-slack-order-alerts' ),
									self::escape_mrkdwn( $channel ),
									self::escape_mrkdwn( $timestamp ),
									self::escape_mrkdwn( strtolower( $status_label ) )
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Determine whether failed/cancelled order notifications are enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return $this->client->is_enabled( 'failed_cancelled_enable' );
	}

	/**
	 * Read the configured channel IDs as a clean list.
	 *
	 * @return string[]
	 */
	public function get_channels(): array {
		return $this->client->get_channels( 'failed_cancelled_channels' );
	}

	/**
	 * Resolve meta key for a status.
	 *
	 * @param string $status Order status.
	 * @return string
	 */
	private function get_meta_key( string $status ): string {
		return 'cancelled' === $status ? self::META_CANCELLED_SENT : self::META_FAILED_SENT;
	}

	/**
	 * Escape user-controlled text for Slack mrkdwn control characters.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private static function escape_mrkdwn( string $text ): string {
		return WC_Slack_Client::escape_mrkdwn( $text );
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
				. self::escape_mrkdwn( $this->client->truncate( $value, 1900 ) ),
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
				'text' => $this->client->truncate( $text, 2900 ),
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

			$name     = (string) $item->get_name();
			$quantity = (int) $item->get_quantity();
			$subtotal = $this->decode( (string) $order->get_formatted_line_subtotal( $item ) );

			$lines[] = sprintf( '• %1$s × %2$d — %3$s', $name, $quantity, $subtotal );
		}

		return ! empty( $lines ) ? implode( "\n", $lines ) : __( 'None', 'wc-slack-order-alerts' );
	}
}
