<?php
/**
 * Collector: runs inside the front-end requests that the scanner makes to the
 * site itself and records which scripts and styles were printed.
 *
 * It only activates when the request carries the current scan token, so normal
 * visitors are never affected.
 *
 * @package Trimwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Asset collector.
 */
class Trimwise_Collector {

	const QUERY_VAR  = 'trimwise_scan';
	const TARGET_VAR = 'trimwise_target';

	/**
	 * Whether the captured data has already been stored for this request.
	 *
	 * @var bool
	 */
	private static $stored = false;

	/**
	 * Hook in.
	 */
	public static function init() {
		if ( ! self::is_scan_request() ) {
			return;
		}
		if ( ! defined( 'TRIMWISE_SCANNING' ) ) {
			define( 'TRIMWISE_SCANNING', true );
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// Standard constant page cache plugins check: do not serve or store this request.
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		}
		add_filter( 'show_admin_bar', '__return_false' );
		add_action( 'wp_footer', array( __CLASS__, 'capture' ), PHP_INT_MAX );
		add_action( 'shutdown', array( __CLASS__, 'capture' ), 0 );
	}

	/**
	 * Whether this request is a scan request with a valid token.
	 *
	 * @return bool
	 */
	public static function is_scan_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authenticated by the scan token below, not by a user session.
		if ( empty( $_GET[ self::QUERY_VAR ] ) || is_admin() ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) );
		$scan  = Trimwise_Store::get( Trimwise_Store::SCAN );
		if ( empty( $scan['token'] ) || empty( $scan['token_expires'] ) || time() > (int) $scan['token_expires'] ) {
			return false;
		}
		return hash_equals( (string) $scan['token'], $token );
	}

	/**
	 * Transient key where the capture for a token + target id is stored.
	 *
	 * @param string $token  Scan token.
	 * @param string $target Target id (survives redirects as a query arg).
	 * @return string
	 */
	public static function transient_key( $token, $target ) {
		return 'trimwise_cap_' . md5( $token . '|' . $target );
	}

	/**
	 * Store what was printed in this request.
	 */
	public static function capture() {
		if ( self::$stored || is_admin() || wp_doing_ajax() ) {
			return;
		}
		self::$stored = true;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token  = isset( $_GET[ self::QUERY_VAR ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$target = isset( $_GET[ self::TARGET_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ self::TARGET_VAR ] ) ) : '';
		if ( '' === $target ) {
			return;
		}

		$data = array(
			'context'   => Trimwise_Context::current(),
			'final_url' => remove_query_arg( array( self::QUERY_VAR, self::TARGET_VAR ), self::current_url() ),
			'scripts'   => self::describe( wp_scripts() ),
			'styles'    => self::describe( wp_styles() ),
			'time'      => time(),
		);

		set_transient( self::transient_key( $token, $target ), $data, HOUR_IN_SECONDS );
	}

	/**
	 * Describe the printed handles of a dependency collection.
	 *
	 * @param WP_Dependencies $deps Scripts or styles.
	 * @return array
	 */
	private static function describe( $deps ) {
		$out = array();
		foreach ( (array) $deps->done as $handle ) {
			if ( ! isset( $deps->registered[ $handle ] ) ) {
				continue;
			}
			$item = $deps->registered[ $handle ];
			$src  = $item->src;
			if ( $src && ! preg_match( '#^(https?:)?//#', $src ) && 0 === strpos( $src, '/' ) ) {
				$src = $deps->base_url . $src;
			}
			$out[ $handle ] = array(
				'src'    => $src ? (string) $src : '',
				'deps'   => array_values( (array) $item->deps ),
				'queued' => in_array( $handle, (array) $deps->queue, true ),
			);
		}
		return $out;
	}

	/**
	 * Current request URL.
	 *
	 * @return string
	 */
	private static function current_url() {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$home        = wp_parse_url( home_url() );
		$origin      = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		return $origin . $request_uri;
	}
}
