<?php
/**
 * Uninstall cleanup for WooCommerce to Slack Bot Order Alerts.
 *
 * @package WC_Slack_Order_Alerts
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove every option and transient created by the plugin for the current site.
 *
 * @return void
 */
function wcsoa_uninstall_site(): void {
	delete_option( 'wcsoa_settings' );
	delete_option( 'wc_slack_order_alerts_settings' );

	global $wpdb;

	if ( isset( $wpdb->options ) ) {
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				'_transient_wc_slack_lock_%',
				'_transient_timeout_wc_slack_lock_%',
				'_transient_wc_slack_pr_%',
				'_transient_timeout_wc_slack_pr_%',
				'_transient_wc_slack_status_lock_%',
				'_transient_timeout_wc_slack_status_lock_%',
				'_transient_wc_slack_review_lock_%',
				'_transient_timeout_wc_slack_review_lock_%'
			)
		);
	}
}

if ( is_multisite() ) {
	$wcsoa_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $wcsoa_site_ids as $wcsoa_site_id ) {
		switch_to_blog( (int) $wcsoa_site_id );
		wcsoa_uninstall_site();
		restore_current_blog();
	}
} else {
	wcsoa_uninstall_site();
}
