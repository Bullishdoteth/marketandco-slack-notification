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
	 * Slack notifier component.
	 *
	 * @var Slack_Notifier|null
	 */
	private ?Slack_Notifier $notifier = null;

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
		require_once WCSOA_PLUGIN_DIR . 'includes/class-slack-notifier.php';
		require_once WCSOA_PLUGIN_DIR . 'includes/class-admin-settings.php';
	}

	/**
	 * Register the plugin components and shared hooks.
	 *
	 * @return void
	 */
	private function init(): void {
		$this->notifier = new Slack_Notifier();
		$this->notifier->register_hooks();

		if ( is_admin() ) {
			$this->admin_settings = new Admin_Settings( $this->notifier );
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
	 * Access the Slack notifier component.
	 *
	 * @return Slack_Notifier
	 */
	public function notifier(): Slack_Notifier {
		return $this->notifier;
	}
}
