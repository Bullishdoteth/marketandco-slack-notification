<?php
/**
 * Daily consolidated dispatch REST pipeline.
 *
 * @package WC_Slack_Order_Alerts
 */

namespace WCSOA;

defined( 'ABSPATH' ) || exit;

/**
 * Exposes authenticated daily-batch read and batch-confirmation endpoints.
 */
final class WC_Slack_Dispatch_API {

	/**
	 * Order meta key marking inclusion in a daily dispatch batch.
	 */
	const META_BATCH_DATE = '_dispatch_batch_date';

	/**
	 * REST namespace for the dispatch pipeline.
	 */
	const ROUTE_NAMESPACE = 'dispatch/v1';

	/**
	 * Exact Google Sheets column headers.
	 */
	const HEADERS = array(
		'Order ID',
		'Order Date',
		'Customer Name',
		'Phone',
		'Items & Qty',
		'Delivery Area',
		'Delivery Fee (NGN)',
		'Order Total (NGN)',
		'Delivery Address',
		'Status',
	);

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
	 * Attach REST hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the authenticated dispatch routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/daily-batch',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_daily_batch' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/confirm-batch',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'confirm_batch' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);
	}

	/**
	 * Authenticate the DISPATCH_API_TOKEN bearer token in constant time.
	 *
	 * Fails closed when the constant is missing or empty in wp-config.php.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return bool|\WP_Error
	 */
	public function check_permission( \WP_REST_Request $request ) {
		if ( ! defined( 'DISPATCH_API_TOKEN' ) || ! is_string( DISPATCH_API_TOKEN ) || '' === trim( DISPATCH_API_TOKEN ) ) {
			return new \WP_Error(
				'dispatch_token_not_configured',
				__( 'DISPATCH_API_TOKEN is not configured in wp-config.php.', 'wc-slack-order-alerts' ),
				array( 'status' => 403 )
			);
		}

		$header = (string) $request->get_header( 'authorization' );

		if ( '' === trim( $header ) || ! preg_match( '/^Bearer\s+(.+)$/i', trim( $header ), $matches ) ) {
			return new \WP_Error(
				'dispatch_unauthorized',
				__( 'Missing or malformed Authorization: Bearer header.', 'wc-slack-order-alerts' ),
				array( 'status' => 401 )
			);
		}

		$provided = trim( $matches[1] );
		$expected = trim( DISPATCH_API_TOKEN );

		if ( ! hash_equals( $expected, $provided ) ) {
			return new \WP_Error(
				'dispatch_forbidden',
				__( 'Invalid dispatch API token.', 'wc-slack-order-alerts' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Read-only, idempotent collection of pending processing orders.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response
	 */
	public function get_daily_batch( \WP_REST_Request $request ): \WP_REST_Response {
		unset( $request );

		$orders = wc_get_orders(
			array(
				'status'     => 'processing',
				'limit'      => -1,
				'orderby'    => 'ID',
				'order'      => 'ASC',
				'meta_query' => array(
					array(
						'key'     => self::META_BATCH_DATE,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		$rows           = array();
		$order_ids      = array();
		$items_total    = 0.0;
		$delivery_total = 0.0;
		$grand_total    = 0.0;

		foreach ( (array) $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}

			$fee         = WC_Slack_Order_Fields::get_delivery_fee( $order );
			$total       = (float) $order->get_total();
			$address     = WC_Slack_Order_Fields::get_delivery_address( $order );
			$address     = trim( (string) preg_replace( '/\s*[\r\n]+\s*/', ', ', $address ) );

			$rows[] = array(
				(int) $order->get_id(),
				WC_Slack_Order_Fields::format_lagos_datetime( $order->get_date_created(), 'Y-m-d H:i' ),
				WC_Slack_Order_Fields::get_customer_name( $order ),
				WC_Slack_Order_Fields::get_customer_phone( $order ),
				WC_Slack_Order_Fields::get_items_summary( $order ),
				WC_Slack_Order_Fields::get_delivery_area( $order ),
				WC_Slack_Order_Fields::to_number( $fee ),
				WC_Slack_Order_Fields::to_number( $total ),
				'' !== $address ? $address : __( 'N/A', 'wc-slack-order-alerts' ),
				(string) $order->get_status(),
			);

			$order_ids[]    = (int) $order->get_id();
			$items_total   += $total - $fee;
			$delivery_total += $fee;
			$grand_total   += $total;
		}

		return new \WP_REST_Response(
			array(
				'headers'   => self::HEADERS,
				'order_ids' => $order_ids,
				'rows'      => $rows,
				'summary'   => array(
					'order_count'    => count( $rows ),
					'items_total'    => WC_Slack_Order_Fields::to_number( $items_total ),
					'delivery_total' => WC_Slack_Order_Fields::to_number( $delivery_total ),
					'grand_total'    => WC_Slack_Order_Fields::to_number( $grand_total ),
				),
			),
			200
		);
	}

	/**
	 * Confirm a dispatched batch, stamp orders idempotently, and post one Slack summary.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function confirm_batch( \WP_REST_Request $request ) {
		$params = $request->get_json_params();

		if ( ! is_array( $params ) ) {
			$params = $request->get_params();
		}

		if ( ! is_array( $params ) ) {
			return new \WP_Error( 'dispatch_invalid_body', __( 'Invalid JSON request body.', 'wc-slack-order-alerts' ), array( 'status' => 400 ) );
		}

		$batch_date = $this->validate_batch_date( isset( $params['batch_date'] ) ? $params['batch_date'] : null );
		if ( is_wp_error( $batch_date ) ) {
			return $batch_date;
		}

		$sheet_url = $this->validate_sheet_url( isset( $params['sheet_url'] ) ? $params['sheet_url'] : null );
		if ( is_wp_error( $sheet_url ) ) {
			return $sheet_url;
		}

		$order_ids = $this->validate_order_ids( isset( $params['order_ids'] ) ? $params['order_ids'] : null );
		if ( is_wp_error( $order_ids ) ) {
			return $order_ids;
		}

		$summary = $this->validate_summary( isset( $params['summary'] ) ? $params['summary'] : null );
		if ( is_wp_error( $summary ) ) {
			return $summary;
		}

		$confirmed_ids = array();
		$skipped_ids   = array();

		if ( ! empty( $order_ids ) ) {
			$orders = wc_get_orders(
				array(
					'include' => $order_ids,
					'limit'   => -1,
					'status'  => 'any',
				)
			);

			$orders_by_id = array();
			foreach ( (array) $orders as $order ) {
				if ( $order instanceof \WC_Order ) {
					$orders_by_id[ (int) $order->get_id() ] = $order;
				}
			}

			foreach ( $order_ids as $order_id ) {
				if ( ! isset( $orders_by_id[ $order_id ] ) ) {
					$skipped_ids[] = $order_id;
					$this->client->log_error( sprintf( 'Dispatch confirm-batch: order #%d could not be loaded.', $order_id ) );
					continue;
				}

				$order    = $orders_by_id[ $order_id ];
				$existing = trim( (string) $order->get_meta( self::META_BATCH_DATE, true ) );

				if ( '' !== $existing ) {
					$skipped_ids[] = $order_id;
					continue;
				}

				$order->update_meta_data( self::META_BATCH_DATE, $batch_date );
				$order->add_order_note(
					sprintf(
						/* translators: %s: dispatch batch date (YYYY-MM-DD). */
						__( 'Included in the %s daily dispatch batch (1:00 PM WAT).', 'wc-slack-order-alerts' ),
						$batch_date
					),
					0,
					false
				);
				$order->save();

				$confirmed_ids[] = $order_id;
			}
		}

		$target  = $this->client->get_dispatch_target();
		$payload = $this->build_slack_payload( $batch_date, $order_ids, $summary, $sheet_url );
		$result  = $this->client->send_to_target( $target, $payload );
		$sent    = ! empty( $result['success'] );

		$response = array(
			'confirmed_ids' => $confirmed_ids,
			'skipped_ids'   => $skipped_ids,
			'slack_sent'    => $sent,
		);

		if ( ! $sent ) {
			$error_message = $this->client->describe_error( $result );
			$this->client->log_error( sprintf( 'Dispatch batch Slack delivery failed: %s', $error_message ) );
			$response['slack_error']         = isset( $result['error'] ) ? (string) $result['error'] : 'unknown_error';
			$response['slack_error_message'] = $error_message;
		}

		return new \WP_REST_Response( $response, 200 );
	}

	/**
	 * Validate a YYYY-MM-DD batch date.
	 *
	 * @param mixed $value Raw value.
	 * @return string|\WP_Error
	 */
	private function validate_batch_date( $value ) {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return new \WP_Error( 'dispatch_invalid_batch_date', __( 'batch_date is required in YYYY-MM-DD format.', 'wc-slack-order-alerts' ), array( 'status' => 400 ) );
		}

		$date = trim( $value );
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new \DateTimeZone( 'Africa/Lagos' ) );

		if ( false === $parsed || $parsed->format( 'Y-m-d' ) !== $date ) {
			return new \WP_Error( 'dispatch_invalid_batch_date', __( 'batch_date must be a valid YYYY-MM-DD date.', 'wc-slack-order-alerts' ), array( 'status' => 400 ) );
		}

		return $date;
	}

	/**
	 * Validate and sanitize the Google Sheets URL (HTTPS, google.com hosts only).
	 *
	 * @param mixed $value Raw value.
	 * @return string|\WP_Error
	 */
	private function validate_sheet_url( $value ) {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return new \WP_Error( 'dispatch_invalid_sheet_url', __( 'sheet_url is required and must be an https://google.com URL.', 'wc-slack-order-alerts' ), array( 'status' => 400 ) );
		}

		$url   = esc_url_raw( trim( $value ) );
		$parts = wp_parse_url( $url );

		if (
			'' === $url
			|| ! is_array( $parts )
			|| empty( $parts['scheme'] )
			|| 'https' !== strtolower( $parts['scheme'] )
			|| empty( $parts['host'] )
			|| ! empty( $parts['user'] )
			|| ! empty( $parts['pass'] )
		) {
			return new \WP_Error( 'dispatch_invalid_sheet_url', __( 'sheet_url must be a valid https://google.com URL.', 'wc-slack-order-alerts' ), array( 'status' => 400 ) );
		}

		$host = strtolower( $parts['host'] );

		if ( ! preg_match( '/(^|\.)google\.com$/', $host ) ) {
			return new \WP_Error( 'dispatch_invalid_sheet_url', __( 'sheet_url must belong to https://google.com.', 'wc-slack-order-alerts' ), array( 'status' => 400 ) );
		}

		return $url;
	}

	/**
	 * Validate an array of positive integer order IDs.
	 *
	 * @param mixed $value Raw value.
	 * @return int[]|\WP_Error
	 */
	private function validate_order_ids( $value ) {
		if ( ! is_array( $value ) ) {
			return new \WP_Error( 'dispatch_invalid_order_ids', __( 'order_ids must be an array of positive integers.', 'wc-slack-order-alerts' ), array( 'status' => 400 ) );
		}

		$ids = array();

		foreach ( $value as $id ) {
			if ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) {
				$int_id = (int) $id;
			} else {
				return new \WP_Error( 'dispatch_invalid_order_ids', __( 'order_ids must contain only positive integers.', 'wc-slack-order-alerts' ), array( 'status' => 400 ) );
			}

			if ( $int_id <= 0 ) {
				return new \WP_Error( 'dispatch_invalid_order_ids', __( 'order_ids must contain only positive integers.', 'wc-slack-order-alerts' ), array( 'status' => 400 ) );
			}

			$ids[] = $int_id;
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Validate the numeric summary object.
	 *
	 * @param mixed $value Raw value.
	 * @return array|\WP_Error
	 */
	private function validate_summary( $value ) {
		if ( ! is_array( $value ) ) {
			return new \WP_Error( 'dispatch_invalid_summary', __( 'summary must contain numeric totals.', 'wc-slack-order-alerts' ), array( 'status' => 400 ) );
		}

		$keys = array( 'order_count', 'items_total', 'delivery_total', 'grand_total' );
		$clean = array();

		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $value ) || ! is_numeric( $value[ $key ] ) || ! is_finite( (float) $value[ $key ] ) || (float) $value[ $key ] < 0 ) {
				return new \WP_Error( 'dispatch_invalid_summary', __( 'summary must include non-negative numeric order_count, items_total, delivery_total, and grand_total.', 'wc-slack-order-alerts' ), array( 'status' => 400 ) );
			}

			$clean[ $key ] = WC_Slack_Order_Fields::to_number( (float) $value[ $key ] );
		}

		return $clean;
	}

	/**
	 * Build the consolidated Slack Block Kit message for a confirmed dispatch batch.
	 *
	 * @param string   $batch_date Batch date (YYYY-MM-DD).
	 * @param int[]    $order_ids  Order IDs in the batch.
	 * @param array    $summary    Validated numeric summary.
	 * @param string   $sheet_url  Validated Google Sheets URL.
	 * @return array
	 */
	public function build_slack_payload( string $batch_date, array $order_ids, array $summary, string $sheet_url ): array {
		$count   = count( $order_ids );
		$is_zero = 0 === $count;
		$blocks  = array();

		$heading = $is_zero
			? __( 'Daily Dispatch Run - 0 Pending Orders', 'wc-slack-order-alerts' )
			: __( 'Daily Dispatch Batch Summary', 'wc-slack-order-alerts' );

		$blocks[] = array(
			'type' => 'section',
			'text' => array(
				'type' => 'mrkdwn',
				'text' => sprintf( '*%s*', WC_Slack_Client::escape_mrkdwn( $heading ) ),
			),
		);

		if ( $is_zero ) {
			$blocks[] = array(
				'type' => 'section',
				'text' => array(
					'type' => 'mrkdwn',
					'text' => sprintf(
						/* translators: 1: batch date, 2: order count. */
						__( 'The 1:00 PM WAT dispatch run for *%1$s* completed with *%2$d* pending orders.', 'wc-slack-order-alerts' ),
						WC_Slack_Client::escape_mrkdwn( $batch_date ),
						$count
					),
				),
			);
		} else {
			$blocks[] = array(
				'type'   => 'section',
				'fields' => array(
					$this->make_field( __( 'Batch Date', 'wc-slack-order-alerts' ), $batch_date ),
					$this->make_field( __( 'Total Orders', 'wc-slack-order-alerts' ), (string) $count ),
					$this->make_field( __( 'Items Subtotal (NGN)', 'wc-slack-order-alerts' ), WC_Slack_Order_Fields::format_naira( (float) $summary['items_total'] ) ),
					$this->make_field( __( 'Delivery Fee Total (NGN)', 'wc-slack-order-alerts' ), WC_Slack_Order_Fields::format_naira( (float) $summary['delivery_total'] ) ),
					$this->make_field( __( 'Grand Total (NGN)', 'wc-slack-order-alerts' ), WC_Slack_Order_Fields::format_naira( (float) $summary['grand_total'] ) ),
				),
			);
		}

		$sheet_link = esc_url_raw( $sheet_url );
		if ( '' !== $sheet_link ) {
			$blocks[] = array(
				'type'     => 'context',
				'elements' => array(
					array(
						'type' => 'mrkdwn',
						'text' => sprintf(
							'<%1$s|%2$s>',
							$sheet_link,
							WC_Slack_Client::escape_mrkdwn( __( 'Open Google Sheet', 'wc-slack-order-alerts' ) )
						),
					),
				),
			);
		}

		$fallback = $is_zero
			? sprintf(
				/* translators: %s: batch date. */
				__( 'Daily dispatch run %s: 0 pending orders', 'wc-slack-order-alerts' ),
				$batch_date
			)
			: sprintf(
				/* translators: 1: batch date, 2: order count, 3: grand total. */
				__( 'Daily dispatch batch %1$s: %2$d orders, %3$s', 'wc-slack-order-alerts' ),
				$batch_date,
				$count,
				WC_Slack_Order_Fields::format_naira( (float) $summary['grand_total'] )
			);

		return array(
			'text'        => $this->client->truncate( $fallback, 3000 ),
			'attachments' => array(
				array(
					'color'  => $is_zero ? '#64748b' : '#36a64f',
					'blocks' => $blocks,
				),
			),
		);
	}

	/**
	 * Build a small Block Kit payload used by the dispatch channel connection test.
	 *
	 * @param string $target Target channel ID or webhook URL.
	 * @return array
	 */
	public function build_test_payload( string $target ): array {
		$timestamp = WC_Slack_Order_Fields::format_lagos_datetime( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Africa/Lagos' ) ), 'Y-m-d H:i' );

		return array(
			'text'        => __( 'Daily dispatch channel - connection test', 'wc-slack-order-alerts' ),
			'attachments' => array(
				array(
					'color'  => '#2b7de9',
					'blocks' => array(
						array(
							'type' => 'section',
							'text' => array(
								'type' => 'mrkdwn',
								'text' => '*📦 Daily Dispatch - Connection Test*',
							),
						),
						array(
							'type' => 'section',
							'text' => array(
								'type' => 'mrkdwn',
								'text' => sprintf(
									/* translators: 1: target channel/webhook, 2: date and time in WAT. */
									__( 'The bot successfully posted a dispatch test to *%1$s* at %2$s WAT.', 'wc-slack-order-alerts' ),
									WC_Slack_Client::escape_mrkdwn( $target ),
									WC_Slack_Client::escape_mrkdwn( $timestamp )
								),
							),
						),
					),
				),
			),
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
			'text' => sprintf( '*%s*', WC_Slack_Client::escape_mrkdwn( $label ) )
				. "\n"
				. WC_Slack_Client::escape_mrkdwn( $value ),
		);
	}
}
