<?php
/**
 * Removes the data of ReturnFlow for WooCommerce on uninstall.
 *
 * Only data with the prefix returnflow_ is removed (options, transients, dismissed-notice
 * user meta) and the scheduled actions of the plugin. The plugin has no custom tables.
 * Second-chance products, their variations and order meta and notes are deliberately left
 * alone: they are the merchant's products and orders. Data of the older
 * plugin is deliberately left alone: that plugin may still be in use.
 *
 * @package ReturnFlow_For_WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$returnflow_cleanup = function () {
	global $wpdb;

	// Scheduled actions of the plugin (Action Scheduler, ships with WooCommerce).
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		foreach ( array( 'returnflow_second_chance_sync', 'returnflow_second_chance_sync_continue', 'returnflow_second_chance_send_order', 'returnflow_second_chance_cancel_order', 'returnflow_second_chance_poll' ) as $returnflow_hook ) {
			as_unschedule_all_actions( $returnflow_hook );
		}
	}

	$names = array( 'api_key', 'webhook_secret', 'webhook_id', 'api_url', 'portal_url', 'portal_slug', 'enable_portal', 'last_webhook', 'sc_enabled', 'sc_publish', 'sc_last_sync', 'sc_run', 'sc_pending' );
	foreach ( $names as $name ) {
		delete_option( 'returnflow_' . $name );
	}
	delete_option( 'returnflow_legacy_migrated' );

	// Transients with a variable part (settings notices, webhook deliveries, sent orders).
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_returnflow_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_returnflow_' ) . '%'
		)
	);
	// phpcs:enable
};

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $returnflow_site_id ) {
		switch_to_blog( $returnflow_site_id );
		$returnflow_cleanup();
		restore_current_blog();
	}
} else {
	$returnflow_cleanup();
}

// User meta is shared by all sites of a network: remove the dismissed-notice flags once.
foreach ( array( 'conflict', 'woocommerce' ) as $returnflow_notice_key ) {
	delete_metadata( 'user', 0, 'returnflow_dismissed_' . $returnflow_notice_key, '', true );
}
