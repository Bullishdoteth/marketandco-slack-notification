<?php
/**
 * Plugin Name:       WooCommerce to Slack Bot Order Alerts
 * Description:       Sends richly formatted paid-order, product-request, failed-order, cancelled-order and review notifications to Slack channels, plus an authenticated daily dispatch REST pipeline, via the Slack Bot chat.postMessage Web API.
 * Version:           1.4.0
 * Author:            Market & Co
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wc-slack-order-alerts
 * Domain Path:       /languages
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * WC requires at least: 7.0
 * WC tested up to:   9.9
 *
 * @package WC_Slack_Order_Alerts
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WCSOA_VERSION' ) ) {
	define( 'WCSOA_VERSION', '1.4.0' );
}
if ( ! defined( 'WCSOA_PLUGIN_FILE' ) ) {
	define( 'WCSOA_PLUGIN_FILE', __FILE__ );
}
if ( ! defined( 'WCSOA_PLUGIN_DIR' ) ) {
	define( 'WCSOA_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'WCSOA_PLUGIN_URL' ) ) {
	define( 'WCSOA_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}
if ( ! defined( 'WCSOA_PLUGIN_BASENAME' ) ) {
	define( 'WCSOA_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
}
if ( ! defined( 'WCSOA_OPTION' ) ) {
	define( 'WCSOA_OPTION', 'wcsoa_settings' );
}

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage (HPOS).
 *
 * @return void
 */
function wcsoa_declare_hpos_compatibility(): void {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'custom_order_tables',
			WCSOA_PLUGIN_FILE,
			true
		);
	}
}
add_action( 'before_woocommerce_init', 'wcsoa_declare_hpos_compatibility' );

/**
 * Boot the plugin once WooCommerce is available.
 *
 * @return void
 */
function wcsoa_bootstrap(): void {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'wcsoa_missing_woocommerce_notice' );
		return;
	}

	require_once WCSOA_PLUGIN_DIR . 'includes/class-plugin.php';

	\WCSOA\Plugin::instance();
}
add_action( 'plugins_loaded', 'wcsoa_bootstrap', 20 );

/**
 * Render an admin notice when WooCommerce is not active.
 *
 * @return void
 */
function wcsoa_missing_woocommerce_notice(): void {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	echo '<div class="notice notice-error"><p>';
	echo esc_html__( 'WooCommerce to Slack Bot Order Alerts requires WooCommerce to be installed and active.', 'wc-slack-order-alerts' );
	echo '</p></div>';
}
