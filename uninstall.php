<?php
/**
 * Removes the data of ReturnFlow for WooCommerce on uninstall.
 *
 * Only data with the prefix returnflow_ is removed (options, transients, dismissed-notice
 * user meta). The plugin has no custom tables and no scheduled events. Data of the older
 * plugin is deliberately left alone: that plugin may still be in use.
 *
 * @package ReturnFlow_For_WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$returnflow_cleanup = function () {
	global $wpdb;

	$names = array( 'api_key', 'webhook_secret', 'webhook_id', 'api_url', 'portal_url', 'portal_slug', 'enable_portal', 'last_webhook' );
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
