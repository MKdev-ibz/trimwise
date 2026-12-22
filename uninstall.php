<?php
/**
 * Uninstall: removes everything Trimwise stored, except the rules file in
 * wp-content/mu-plugins/, which is meant to stay.
 *
 * @package Trimwise
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$trimwise_clean = static function () {
	global $wpdb;

	foreach ( array( 'trimwise_scan', 'trimwise_hints', 'trimwise_analysis', 'trimwise_rules', 'trimwise_test_errors', 'trimwise_measure', 'trimwise_history', 'trimwise_dismissed' ) as $option ) {
		delete_option( $option );
	}

	// Cached hints and pending captures.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup of our own transients.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_trimwise\\_%' OR option_name LIKE '\\_transient\\_timeout\\_trimwise\\_%'" );
};

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $trimwise_site ) {
		switch_to_blog( $trimwise_site );
		$trimwise_clean();
		restore_current_blog();
	}
} else {
	$trimwise_clean();
}

delete_metadata( 'user', 0, 'trimwise_test_mode', '', true );
