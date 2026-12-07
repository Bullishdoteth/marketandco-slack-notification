<?php
/**
 * Product request notification dispatcher.
 *
 * @package WC_Slack_Order_Alerts
 */

namespace WCSOA;

defined( 'ABSPATH' ) || exit;

/**
 * Captures product-request submissions from popular form plugins and posts them to Slack.
 */
final class WC_Slack_Product_Request_Notifier {

	/**
	 * Duplicate-submission lock lifetime in seconds.
	 */
	const LOCK_TTL = 15;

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
	 * Attach form-plugin hooks, public endpoints, and the custom action.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'wpcf7_mail_sent', array( $this, 'handle_cf7' ), 10, 1 );
		add_action( 'wpforms_process_complete', array( $this, 'handle_wpforms' ), 10, 4 );
		add_action( 'gform_after_submission', array( $this, 'handle_gravity' ), 10, 2 );
		add_action( 'fluentform_submission_inserted', array( $this, 'handle_fluent' ), 10, 3 );
		add_action( 'elementor_pro/forms/new_record', array( $this, 'handle_elementor' ), 10, 2 );

		add_action( 'wc_slack_product_request_submitted', array( $this, 'handle_custom' ), 10, 1 );

		add_action( 'wp_ajax_wcsoa_product_request', array( $this, 'ajax_submit' ) );
		add_action( 'wp_ajax_nopriv_wcsoa_product_request', array( $this, 'ajax_submit' ) );

		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Handle a Contact Form 7 submission.
	 *
	 * @param mixed $contact_form Contact form instance.
	 * @return void
	 */
	public function handle_cf7( $contact_form = null ): void {
		if ( ! class_exists( '\WPCF7_Submission' ) ) {
			return;
		}

		$submission = \WPCF7_Submission::get_instance();

		if ( ! $submission ) {
			return;
		}

		$data = $submission->get_posted_data();

		if ( is_array( $data ) ) {
			$this->send( $data, 'Contact Form 7' );
		}
	}

	/**
	 * Handle a WPForms submission.
	 *
	 * @param array $fields    Submitted fields.
	 * @param array $entry     Entry data.
	 * @param array $form_data Form configuration.
	 * @param int   $entry_id  Entry ID.
	 * @return void
	 */
	public function handle_wpforms( $fields, $entry, $form_data, $entry_id ): void {
		$data = array();

		foreach ( (array) $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$label = isset( $field['name'] ) ? (string) $field['name'] : '';
			$value = isset( $field['value'] ) ? $field['value'] : '';

			if ( '' === trim( $label ) ) {
				continue;
			}

			$data[ $label ] = $value;
		}

		$this->send( $data, 'WPForms' );
	}

	/**
	 * Handle a Gravity Forms submission.
	 *
	 * @param array $entry Entry data keyed by field ID.
	 * @param array $form  Form configuration.
	 * @return void
	 */
	public function handle_gravity( $entry, $form ): void {
		$data = array();

		if ( is_array( $form ) && ! empty( $form['fields'] ) ) {
			foreach ( $form['fields'] as $field ) {
				if ( is_object( $field ) ) {
					$id    = (string) $field->id;
					$label = (string) $field->label;
				} elseif ( is_array( $field ) ) {
					$id    = (string) ( $field['id'] ?? '' );
					$label = (string) ( $field['label'] ?? $id );
				} else {
					continue;
				}

				if ( '' === trim( $label ) ) {
					$label = $id;
				}

				$value = ( is_array( $entry ) && isset( $entry[ $id ] ) ) ? $entry[ $id ] : '';

				if ( '' !== $this->stringify( $value ) ) {
					$data[ $label ] = $value;
				}
			}
		}

		$this->send( $data, 'Gravity Forms' );
	}

	/**
	 * Handle a Fluent Forms submission.
	 *
	 * @param int   $entry_id  Entry ID.
	 * @param array $form_data Submitted field data.
	 * @param mixed $form      Form object.
	 * @return void
	 */
	public function handle_fluent( $entry_id, $form_data, $form ): void {
		if ( is_array( $form_data ) ) {
			$this->send( $form_data, 'Fluent Forms' );
		}
	}

	/**
	 * Handle an Elementor Pro form submission.
	 *
	 * @param mixed $record  Submission record.
	 * @param mixed $handler Form handler instance.
	 * @return void
	 */
	public function handle_elementor( $record, $handler = null ): void {
		if ( ! is_object( $record ) || ! method_exists( $record, 'get' ) ) {
			return;
		}

		$fields = $record->get( 'fields' );

		if ( ! is_array( $fields ) ) {
			return;
		}

		$data = array();

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$title = isset( $field['title'] ) ? (string) $field['title'] : '';
			$value = isset( $field['value'] ) ? $field['value'] : '';

			if ( '' === trim( $title ) ) {
				continue;
			}

			$data[ $title ] = $value;
		}

		$this->send( $data, 'Elementor Forms' );
	}

	/**
	 * Handle the public wc_slack_product_request_submitted action.
	 *
	 * @param mixed $data Submission data.
	 * @return void
	 */
	public function handle_custom( $data ): void {
		if ( is_object( $data ) ) {
			$data = (array) $data;
		}

		if ( is_array( $data ) ) {
			$this->send( $data, 'Custom integration' );
		}
	}

	/**
	 * AJAX endpoint for custom front-end forms.
	 *
	 * @return void
	 */
	public function ajax_submit(): void {
		check_ajax_referer( 'wcsoa_product_request', 'nonce' );

		$raw = isset( $_POST['data'] ) ? wp_unslash( $_POST['data'] ) : array();

		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : array();
		}

		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		$result = $this->send( $raw, 'AJAX' );

		if ( ! empty( $result['sent'] ) ) {
			wp_send_json_success( $result );
		}

		wp_send_json_error( $result, 400 );
	}

	/**
	 * Register the REST endpoint.
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		register_rest_route(
			'wc-slack-order-alerts/v1',
			'/product-request',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_submit' ),
				'permission_callback' => array( $this, 'rest_permission' ),
			)
		);
	}

	/**
	 * Verify the REST nonce supplied via the X-WP-Nonce header.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return bool
	 */
	public function rest_permission( \WP_REST_Request $request ): bool {
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );

		return '' !== $nonce && (bool) wp_verify_nonce( $nonce, 'wp_rest' );
	}

	/**
	 * REST endpoint for custom integrations.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response
	 */
	public function rest_submit( \WP_REST_Request $request ): \WP_REST_Response {
		$params = $request->get_json_params();

		if ( ! is_array( $params ) ) {
			$params = $request->get_params();
		}

		$data = ( isset( $params['data'] ) && is_array( $params['data'] ) ) ? $params['data'] : $params;

		$result = $this->send( (array) $data, 'REST' );

		return new \WP_REST_Response( $result, ! empty( $result['sent'] ) ? 200 : 400 );
	}

	/**
	 * Normalize, de-duplicate, and dispatch a product request.
	 *
	 * @param array  $raw    Raw submission data.
	 * @param string $source Human-readable source label.
	 * @return array{sent:bool,reason:string,delivered:string[],failed:string[]}
	 */
	public function send( array $raw, string $source = '' ): array {
		$result = array(
			'sent'      => false,
			'reason'    => '',
			'delivered' => array(),
			'failed'    => array(),
		);

		if ( ! $this->client->is_enabled( 'pr_enable' ) ) {
			$this->client->log_debug( 'Product request skipped: notifications are disabled in the settings.' );
			$result['reason'] = 'disabled';

			return $result;
		}

		$data = $this->normalize( $raw );

		if ( '' === trim( $data['product_name'] ) ) {
			$this->client->log_debug( 'Product request skipped: no product field was detected in the submission.' );
			$result['reason'] = 'not_product_request';

			return $result;
		}

		$lock = 'wc_slack_pr_' . md5( (string) wp_json_encode( $data ) );

		if ( false !== get_transient( $lock ) ) {
			$this->client->log_debug( 'Product request skipped: an identical submission was already handled.' );
			$result['reason'] = 'duplicate';

			return $result;
		}

		set_transient( $lock, time(), self::LOCK_TTL );

		$channels = $this->get_channels();

		if ( empty( $channels ) ) {
			delete_transient( $lock );
			$this->client->log_error( 'Product request: no Slack channels configured, notification skipped.' );
			$result['reason'] = 'no_channels';

			return $result;
		}

		$this->client->log_debug(
			sprintf(
				'Dispatching product request to %1$d channel(s): %2$s',
				count( $channels ),
				implode( ', ', $channels )
			)
		);

		$payload = $this->build_payload( $data, $source );
		$sent    = $this->client->send_to_channels( $channels, $payload );

		if ( empty( $sent['delivered'] ) ) {
			delete_transient( $lock );
		}

		return array(
			'sent'      => ! empty( $sent['delivered'] ),
			'reason'    => ! empty( $sent['delivered'] ) ? 'sent' : 'failed',
			'delivered' => $sent['delivered'],
			'failed'    => $sent['failed'],
		);
	}

	/**
	 * Resolve the target product-request channels based on the selected mode.
	 *
	 * @return string[]
	 */
	public function get_channels(): array {
		$mode = (string) $this->client->get_option( 'pr_mode', 'auto' );

		if ( 'custom' === $mode ) {
			$channels = $this->client->get_channels( 'pr_channels' );

			if ( ! empty( $channels ) ) {
				return $channels;
			}
		} else {
			$channels = $this->client->get_channels( 'channels' );

			if ( ! empty( $channels ) ) {
				return $channels;
			}
		}

		$target = trim( (string) $this->client->get_option( 'pr_target', '' ) );

		return '' !== $target ? array( $target ) : array();
	}

	/**
	 * Map a raw submission array onto canonical product-request fields.
	 *
	 * @param array $raw Raw submission data.
	 * @return array
	 */
	public function normalize( array $raw ): array {
		$map = array();

		foreach ( $raw as $key => $value ) {
			if ( $this->is_internal_key( (string) $key ) ) {
				continue;
			}

			$norm = $this->normalize_key( (string) $key );

			if ( '' === $norm || array_key_exists( $norm, $map ) ) {
				continue;
			}

			$map[ $norm ] = array(
				'label' => $this->humanize_key( (string) $key ),
				'value' => $this->stringify( $value ),
			);
		}

		$data = array(
			'name'           => '',
			'email'          => '',
			'phone'          => '',
			'product_name'   => '',
			'quantity'       => '',
			'brand'          => '',
			'notes'          => '',
			'reference_link' => '',
			'extras'         => array(),
		);

		$used = array();

		foreach ( $this->aliases() as $canonical => $keys ) {
			foreach ( $keys as $alias_key ) {
				$alias = $this->normalize_key( $alias_key );

				if ( ! array_key_exists( $alias, $map ) ) {
					continue;
				}

				$used[ $alias ] = true;

				if ( '' === $data[ $canonical ] ) {
					$data[ $canonical ] = $map[ $alias ]['value'];
				}
			}
		}

		if ( '' === $data['product_name'] ) {
			foreach ( $map as $norm => $entry ) {
				if ( isset( $used[ $norm ] ) || '' === $entry['value'] ) {
					continue;
				}

				if ( false !== strpos( $norm, 'url' ) || false !== strpos( $norm, 'link' ) || false !== strpos( $norm, 'reference' ) ) {
					continue;
				}

				if ( false !== strpos( $norm, 'product' ) || false !== strpos( $norm, 'item' ) ) {
					$data['product_name'] = $entry['value'];
					$used[ $norm ]        = true;
					break;
				}
			}
		}

		$ignored = array( 'action', 'nonce', 'submit', 'formid', 'entryid', 'postid', 'pageid', 'referer', 'honeypot', 'wpnonce' );

		foreach ( $map as $norm => $entry ) {
			if ( isset( $used[ $norm ] ) || '' === $entry['value'] || in_array( $norm, $ignored, true ) ) {
				continue;
			}

			$data['extras'][] = array(
				'label' => $entry['label'],
				'value' => $entry['value'],
			);
		}

		if ( '' === trim( $data['quantity'] ) ) {
			$data['quantity'] = '1';
		}

		return $data;
	}

	/**
	 * Build the Slack Block Kit payload for a product request.
	 *
	 * @param array  $data   Normalized request data.
	 * @param string $source Human-readable source label.
	 * @return array
	 */
	public function build_payload( array $data, string $source = '' ): array {
		$product  = '' !== trim( (string) $data['product_name'] ) ? (string) $data['product_name'] : __( 'Unspecified product', 'wc-slack-order-alerts' );
		$name     = trim( (string) $data['name'] );
		$customer = '' !== $name ? $name : __( 'Unknown customer', 'wc-slack-order-alerts' );
		$quantity = '' !== trim( (string) $data['quantity'] ) ? (string) $data['quantity'] : '1';

		$timestamp = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );

		$blocks = array();

		$head = '*🔎 New Product Request*';

		if ( '' !== $source ) {
			$head .= ' — ' . self::escape_mrkdwn( $source );
		}

		$blocks[] = array(
			'type' => 'section',
			'text' => array(
				'type' => 'mrkdwn',
				'text' => $head,
			),
		);

		$context = array();

		if ( '' !== $source ) {
			$context[] = array(
				'type' => 'mrkdwn',
				'text' => '*Source:* ' . self::escape_mrkdwn( $source ),
			);
		}

		$context[] = array(
			'type' => 'mrkdwn',
			'text' => '*Received:* ' . self::escape_mrkdwn( $timestamp ),
		);

		$blocks[] = array(
			'type'     => 'context',
			'elements' => $context,
		);

		$blocks[] = array( 'type' => 'divider' );

		$requester_fields = array(
			$this->make_field( __( 'Name', 'wc-slack-order-alerts' ), $customer ),
		);

		if ( '' !== trim( (string) $data['email'] ) ) {
			$requester_fields[] = $this->make_field( __( 'Email', 'wc-slack-order-alerts' ), (string) $data['email'] );
		}

		if ( '' !== trim( (string) $data['phone'] ) ) {
			$requester_fields[] = $this->make_field( __( 'Phone', 'wc-slack-order-alerts' ), (string) $data['phone'] );
		}

		$blocks[] = array(
			'type'   => 'section',
			'fields' => $requester_fields,
		);

		$blocks[] = array( 'type' => 'divider' );

		$product_fields = array(
			$this->make_field( __( 'Product', 'wc-slack-order-alerts' ), $product ),
			$this->make_field( __( 'Quantity', 'wc-slack-order-alerts' ), $quantity ),
		);

		if ( '' !== trim( (string) $data['brand'] ) ) {
			$product_fields[] = $this->make_field( __( 'Brand', 'wc-slack-order-alerts' ), (string) $data['brand'] );
		}

		if ( '' !== trim( (string) $data['reference_link'] ) ) {
			$link = esc_url_raw( trim( (string) $data['reference_link'] ) );

			if ( '' !== $link ) {
				$product_fields[] = $this->make_field( __( 'Reference', 'wc-slack-order-alerts' ), '<' . $link . '|Open reference>', false );
			} else {
				$product_fields[] = $this->make_field( __( 'Reference', 'wc-slack-order-alerts' ), (string) $data['reference_link'] );
			}
		}

		$blocks[] = array(
			'type'   => 'section',
			'fields' => $product_fields,
		);

		if ( '' !== trim( (string) $data['notes'] ) ) {
			$blocks[] = $this->make_section( __( 'Notes', 'wc-slack-order-alerts' ), (string) $data['notes'] );
		}

		if ( ! empty( $data['extras'] ) && is_array( $data['extras'] ) ) {
			$extra_fields = array();

			foreach ( $data['extras'] as $extra ) {
				if ( ! is_array( $extra ) || ! isset( $extra['label'], $extra['value'] ) ) {
					continue;
				}

				$extra_fields[] = $this->make_field( (string) $extra['label'], (string) $extra['value'] );
			}

			if ( ! empty( $extra_fields ) ) {
				$blocks[] = array(
					'type'   => 'section',
					'fields' => $extra_fields,
				);
			}
		}

		$fallback = sprintf(
			/* translators: 1: product name, 2: customer name. */
			__( '🔎 New Product Request: %1$s from %2$s', 'wc-slack-order-alerts' ),
			$product,
			$customer
		);

		return array(
			'text'        => $this->client->truncate( $fallback, 3000 ),
			'attachments' => array(
				array(
					'color'  => '#2b7de9',
					'blocks' => $blocks,
				),
			),
		);
	}

	/**
	 * Build a small Block Kit payload used by the admin connection test.
	 *
	 * @param string $channel Target channel ID.
	 * @return array
	 */
	public function build_test_payload( string $channel ): array {
		$timestamp = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );

		$blocks = array(
			array(
				'type' => 'section',
				'text' => array(
					'type' => 'mrkdwn',
					'text' => '*🔎 Product Request - Connection Test*',
				),
			),
			array(
				'type' => 'section',
				'text' => array(
					'type' => 'mrkdwn',
					'text' => sprintf(
						/* translators: 1: channel ID, 2: date and time. */
						__( 'The bot successfully posted a product request test to *%1$s* at %2$s.', 'wc-slack-order-alerts' ),
						self::escape_mrkdwn( $channel ),
						self::escape_mrkdwn( $timestamp )
					),
				),
			),
			array(
				'type'   => 'section',
				'fields' => array(
					$this->make_field( __( 'Product', 'wc-slack-order-alerts' ), __( 'Sample Product', 'wc-slack-order-alerts' ) ),
					$this->make_field( __( 'Quantity', 'wc-slack-order-alerts' ), '1' ),
					$this->make_field( __( 'Name', 'wc-slack-order-alerts' ), __( 'Test Customer', 'wc-slack-order-alerts' ) ),
					$this->make_field( __( 'Email', 'wc-slack-order-alerts' ), 'test@example.com' ),
				),
			),
		);

		return array(
			'text'        => __( 'Product request connection test', 'wc-slack-order-alerts' ),
			'attachments' => array(
				array(
					'color'  => '#2b7de9',
					'blocks' => $blocks,
				),
			),
		);
	}

	/**
	 * Escape user-controlled text for Slack mrkdwn control characters.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	public static function escape_mrkdwn( string $text ): string {
		return WC_Slack_Client::escape_mrkdwn( $text );
	}

	/**
	 * Build a two-column Slack field text object.
	 *
	 * @param string $label  Field label.
	 * @param string $value  Field value.
	 * @param bool   $escape Whether to escape mrkdwn control characters in the value.
	 * @return array
	 */
	private function make_field( string $label, string $value, bool $escape = true ): array {
		$value = $this->client->truncate( $value, 1900 );

		return array(
			'type' => 'mrkdwn',
			'text' => sprintf( '*%s*', self::escape_mrkdwn( $label ) )
				. "\n"
				. ( $escape ? self::escape_mrkdwn( $value ) : $value ),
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
			. self::escape_mrkdwn( $this->client->truncate( $value, 2900 ) );

		return array(
			'type' => 'section',
			'text' => array(
				'type' => 'mrkdwn',
				'text' => $this->client->truncate( $text, 2900 ),
			),
		);
	}

	/**
	 * Canonical field => list of accepted raw key names.
	 *
	 * @return array<string,string[]>
	 */
	private function aliases(): array {
		return array(
			'name'           => array( 'name', 'full_name', 'fullname', 'your_name', 'yourname', 'customer_name', 'customername', 'first_name', 'firstname', 'names' ),
			'email'          => array( 'email', 'e_mail', 'your_email', 'youremail', 'email_address', 'emailaddress' ),
			'phone'          => array( 'phone', 'telephone', 'tel', 'your_phone', 'yourphone', 'phone_number', 'phonenumber', 'mobile', 'whatsapp' ),
			'product_name'   => array( 'product_name', 'productname', 'product', 'item', 'your_product', 'yourproduct', 'requested_product', 'product_request' ),
			'quantity'       => array( 'quantity', 'qty', 'amount', 'pieces', 'count' ),
			'brand'          => array( 'brand', 'manufacturer', 'make' ),
			'notes'          => array( 'notes', 'note', 'description', 'specifications', 'specs', 'message', 'your_message', 'yourmessage', 'details', 'comments', 'additional_information', 'more_info' ),
			'reference_link' => array( 'reference_link', 'referencelink', 'reference_url', 'referenceurl', 'url', 'link', 'product_url', 'producturl', 'website' ),
		);
	}

	/**
	 * Determine whether a submitted key is form/plugin scaffolding to skip.
	 *
	 * @param string $key Raw key.
	 * @return bool
	 */
	private function is_internal_key( string $key ): bool {
		$key = trim( $key );

		if ( '' === $key ) {
			return true;
		}

		if ( '_' === $key[0] ) {
			return true;
		}

		return (bool) preg_match( '/^(action|nonce|submit|form_?id|entry_?id|post_?id|page_?id|wpnonce|referer|honeypot)$/i', $key );
	}

	/**
	 * Normalize a key for alias comparison.
	 *
	 * @param string $key Raw key.
	 * @return string
	 */
	private function normalize_key( string $key ): string {
		return (string) preg_replace( '/[^a-z0-9]/', '', strtolower( $key ) );
	}

	/**
	 * Turn a raw key into a human-readable label.
	 *
	 * @param string $key Raw key.
	 * @return string
	 */
	private function humanize_key( string $key ): string {
		$key = trim( (string) preg_replace( '/[\-_]+/', ' ', $key ) );
		$key = trim( (string) preg_replace( '/\s+/', ' ', $key ) );

		return '' !== $key ? ucwords( $key ) : __( 'Field', 'wc-slack-order-alerts' );
	}

	/**
	 * Convert an arbitrary submitted value into a trimmed string.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function stringify( $value ): string {
		if ( is_array( $value ) ) {
			$parts = array();

			foreach ( $value as $item ) {
				$part = $this->stringify( $item );

				if ( '' !== $part ) {
					$parts[] = $part;
				}
			}

			return implode( ', ', $parts );
		}

		if ( is_object( $value ) ) {
			return $this->stringify( (array) $value );
		}

		if ( null === $value ) {
			return '';
		}

		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}

		return trim( wp_strip_all_tags( (string) $value ) );
	}
}
