<?php
/**
 * Small wrapper around the options Trimwise keeps while it is installed.
 *
 * Nothing here is needed once the rules file has been written: deleting the
 * plugin removes all of it (see uninstall.php).
 *
 * @package Trimwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Option storage.
 */
class Trimwise_Store {

	const SCAN        = 'trimwise_scan';
	const HINTS       = 'trimwise_hints';
	const ANALYSIS    = 'trimwise_analysis';
	const RULES       = 'trimwise_rules';
	const TEST_ERRORS = 'trimwise_test_errors';
	const MEASURE     = 'trimwise_measure';
	const HISTORY     = 'trimwise_history';
	const DISMISSED   = 'trimwise_dismissed';

	/**
	 * All option names, for uninstall.
	 *
	 * @return string[]
	 */
	public static function all_keys() {
		return array( self::SCAN, self::HINTS, self::ANALYSIS, self::RULES, self::TEST_ERRORS, self::MEASURE, self::HISTORY, self::DISMISSED );
	}

	/**
	 * Read an option as array.
	 *
	 * @param string $key Option name.
	 * @return array
	 */
	public static function get( $key ) {
		$value = get_option( $key, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Write an option without autoloading it.
	 *
	 * @param string $key   Option name.
	 * @param array  $value Value.
	 */
	public static function set( $key, array $value ) {
		update_option( $key, $value, false );
	}

	/**
	 * Delete an option.
	 *
	 * @param string $key Option name.
	 */
	public static function delete( $key ) {
		delete_option( $key );
	}
}
