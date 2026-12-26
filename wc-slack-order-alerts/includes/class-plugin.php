<?php
/**
 * Plugin orchestrator.
 *
 * @package WC_Slack_Order_Alerts
 */

namespace WCSOA;

defined( 'ABSPATH' ) || exit;

/**
 * Singleton that wires the plugin components together.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Shared Slack transport client.
	 *
	 * @var WC_Slack_Client|null
	 */
	private ?WC_Slack_Client $client = null;

	/**
	 * Order alert notifier.
	 *
	 * @var WC_Slack_Notifier|null
	 */
	private ?WC_Slack_Notifier $notifier = null;

	/**
	 * Product request notifier.
	 *
	 * @var WC_Slack_Product_Request_Notifier|null
	 */
	private ?WC_Slack_Product_Request_Notifier $product_notifier = null;

	/**
	 * Failed/cancelled order notifier.
	 *
	 * @var WC_Slack_Order_Status_Notifier|null
	 */
	private ?WC_Slack_Order_Status_Notifier $order_status_notifier = null;

	/**
	 * Review notifier.
	 *
	 * @var WC_Slack_Review_Notifier|null
	 */
	private ?WC_Slack_Review_Notifier $review_notifier = null;

	/**
	 * Daily dispatch REST API component.
	 *
	 * @var WC_Slack_Dispatch_API|null
	 */
	private ?WC_Slack_Dispatch_API $dispatch_api = null;

	/**
	 * Admin settings component.
	 *
	 * @var Admin_Settings|null
	 */
	private ?Admin_Settings $admin_settings = null;

	/**
	 * Retrieve the shared plugin instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->load_dependencies();
		$this->init();
	}

	/**
	 * Load required class files.
	 *
	 * @return void
	 */
	private function load_dependencies(): void {
		require_once WCSOA_PLUGIN_DIR . 'includes/class-slack-client.php';
		require_once WCSOA_PLUGIN_DIR . 'includes/class-order-fields.php';
		require_once WCSOA_PLUGIN_DIR . 'includes/class-slack-notifier.php';
		require_once WCSOA_PLUGIN_DIR . 'includes/class-product-request-notifier.php';
		require_once WCSOA_PLUGIN_DIR . 'includes/class-order-status-notifier.php';
		require_once WCSOA_PLUGIN_DIR . 'includes/class-review-notifier.php';
		require_once WCSOA_PLUGIN_DIR . 'includes/class-dispatch-api.php';
		require_once WCSOA_PLUGIN_DIR . 'includes/class-admin-settings.php';
	}

	/**
	 * Register the plugin components and shared hooks.
	 *
	 * @return void
	 */
	private function init(): void {
		$this->client = new WC_Slack_Client();

		$this->notifier = new WC_Slack_Notifier( $this->client );
		$this->notifier->register_hooks();

		$this->product_notifier = new WC_Slack_Product_Request_Notifier( $this->client );
		$this->product_notifier->register_hooks();

		$this->order_status_notifier = new WC_Slack_Order_Status_Notifier( $this->client );
		$this->order_status_notifier->register_hooks();

		$this->review_notifier = new WC_Slack_Review_Notifier( $this->client );
		$this->review_notifier->register_hooks();

		$this->dispatch_api = new WC_Slack_Dispatch_API( $this->client );
		$this->dispatch_api->register_hooks();

		if ( is_admin() ) {
			$this->admin_settings = new Admin_Settings( $this->client, $this->product_notifier, $this->order_status_notifier, $this->review_notifier, $this->dispatch_api );
			$this->admin_settings->register_hooks();
		}

		add_filter( 'plugin_action_links_' . WCSOA_PLUGIN_BASENAME, array( $this, 'add_settings_link' ) );
	}

	/**
	 * Add a direct Settings link on the Plugins screen.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function add_settings_link( array $links ): array {
		$settings_url = admin_url( 'admin.php?page=wc-slack-alerts' );
		$link         = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( $settings_url ),
			esc_html__( 'Settings', 'wc-slack-order-alerts' )
		);

		array_unshift( $links, $link );

		return $links;
	}

	/**
	 * Access the order alert notifier component.
	 *
	 * @return WC_Slack_Notifier
	 */
	public function notifier(): WC_Slack_Notifier {
		return $this->notifier;
	}

	/**
	 * Access the product request notifier component.
	 *
	 * @return WC_Slack_Product_Request_Notifier
	 */
	public function product_notifier(): WC_Slack_Product_Request_Notifier {
		return $this->product_notifier;
	}

	/**
	 * Access the daily dispatch REST API component.
	 *
	 * @return WC_Slack_Dispatch_API
	 */
	public function dispatch_api(): WC_Slack_Dispatch_API {
		return $this->dispatch_api;
	}
}
