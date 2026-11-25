<?php
/**
 * Uninstall: removes everything Trimwise stored, except the rules file in
 * wp-content/mu-plugins/, which is meant to stay.
 *
 * @package Trimwise
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

foreach ( array( 'trimwise_scan', 'trimwise_hints', 'trimwise_analysis', 'trimwise_rules', 'trimwise_test_errors' ) as $trimwise_option ) {
	delete_option( $trimwise_option );
}

delete_metadata( 'user', 0, 'trimwise_test_mode', '', true );

// Cached hints and pending captures.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup of our own transients.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_trimwise\\_%' OR option_name LIKE '\\_transient\\_timeout\\_trimwise\\_%'" );
