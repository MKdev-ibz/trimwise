<?php
/**
 * Test mode: rules in "testing" only apply to administrators who switch it on,
 * and any JavaScript error they hit while browsing is recorded next to the
 * page and its rules. Visitors never see testing rules.
 *
 * @package Trimwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Test mode.
 */
class Trimwise_Test_Mode {

	const USER_META  = 'trimwise_test_mode';
	const MAX_ERRORS = 200;

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'print_error_listener' ), 0 );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 999 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
	}

	/**
	 * Whether testing rules apply to the current request.
	 *
	 * @return bool
	 */
	public static function is_active() {
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preview switch, limited to administrators.
		if ( isset( $_GET['trimwise_preview'] ) ) {
			return true;
		}
		return (bool) get_user_meta( get_current_user_id(), self::USER_META, true );
	}

	/**
	 * Switch test mode for the current user.
	 *
	 * @param bool $enabled On or off.
	 * @return bool New state.
	 */
	public static function set( $enabled ) {
		if ( $enabled ) {
			update_user_meta( get_current_user_id(), self::USER_META, 1 );
		} else {
			delete_user_meta( get_current_user_id(), self::USER_META );
		}
		return (bool) $enabled;
	}

	/**
	 * Whether the current user has test mode on (ignores the preview switch).
	 *
	 * @return bool
	 */
	public static function is_enabled_for_user() {
		return (bool) get_user_meta( get_current_user_id(), self::USER_META, true );
	}

	/**
	 * Tiny listener that reports JavaScript errors while testing.
	 */
	public static function print_error_listener() {
		if ( is_admin() || ! self::is_active() || Trimwise_Rules::disabled_for_request() ) {
			return;
		}
		$config = array(
			'endpoint' => esc_url_raw( rest_url( 'trimwise/v1/test-error' ) ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'context'  => Trimwise_Context::current(),
		);
		$script = 'window.trimwiseTest=' . wp_json_encode( $config ) . ';(function(c){var s={};function send(m,src,l){var k=m+"|"+src+"|"+l;if(s[k])return;s[k]=1;try{fetch(c.endpoint,{method:"POST",keepalive:true,credentials:"same-origin",headers:{"Content-Type":"application/json","X-WP-Nonce":c.nonce},body:JSON.stringify({message:String(m).slice(0,500),source:String(src||"").slice(0,300),line:l||0,url:location.href,context:c.context})});}catch(e){}}window.addEventListener("error",function(e){if(e&&e.message){send(e.message,e.filename,e.lineno);}});window.addEventListener("unhandledrejection",function(e){var r=e&&e.reason;send("Unhandled promise rejection: "+(r&&r.message?r.message:r),"",0);});})(window.trimwiseTest);';
		wp_print_inline_script_tag( $script, array( 'id' => 'trimwise-test-listener' ) );
	}

	/**
	 * Admin bar indicator.
	 *
	 * @param WP_Admin_Bar $bar Admin bar.
	 */
	public static function admin_bar( $bar ) {
		if ( is_admin() || ! self::is_active() ) {
			return;
		}
		$testing = count( wp_list_filter( Trimwise_Rules::all(), array( 'status' => 'testing' ) ) );
		$bar->add_node(
			array(
				'id'    => 'trimwise-test',
				/* translators: %d: number of rules being tested. */
				'title' => esc_html( sprintf( __( 'Trimwise test mode: %d rules', 'trimwise' ), $testing ) ),
				'href'  => admin_url( 'tools.php?page=trimwise' ),
			)
		);
		$errors = count( Trimwise_Store::get( Trimwise_Store::TEST_ERRORS ) );
		$bar->add_node(
			array(
				'parent' => 'trimwise-test',
				'id'     => 'trimwise-test-errors',
				/* translators: %d: number of JavaScript errors recorded. */
				'title'  => esc_html( sprintf( __( 'JavaScript errors recorded: %d', 'trimwise' ), $errors ) ),
				'href'   => admin_url( 'tools.php?page=trimwise#trimwise-test' ),
			)
		);
		$bar->add_node(
			array(
				'parent' => 'trimwise-test',
				'id'     => 'trimwise-test-off',
				'title'  => esc_html__( 'View this page without testing rules', 'trimwise' ),
				'href'   => esc_url( add_query_arg( 'trimwise_off', '1' ) ),
			)
		);
	}

	/**
	 * REST route for the listener.
	 */
	public static function register_route() {
		register_rest_route(
			'trimwise/v1',
			'/test-error',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'record_error' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					'message' => array(
						'type'     => 'string',
						'required' => true,
					),
					'source'  => array( 'type' => 'string' ),
					'line'    => array( 'type' => 'integer' ),
					'url'     => array(
						'type'   => 'string',
						'format' => 'uri',
					),
					'context' => array( 'type' => 'string' ),
				),
			)
		);
	}

	/**
	 * Store a reported error.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function record_error( $request ) {
		$context = (string) $request['context'];
		$error   = array(
			'message' => sanitize_text_field( (string) $request['message'] ),
			'source'  => esc_url_raw( (string) $request['source'] ),
			'line'    => absint( $request['line'] ),
			'url'     => esc_url_raw( (string) $request['url'] ),
			'context' => Trimwise_Context::is_valid_key( $context ) ? $context : 'other',
			'time'    => time(),
		);
		$errors = Trimwise_Store::get( Trimwise_Store::TEST_ERRORS );
		$key    = md5( $error['message'] . '|' . $error['source'] . '|' . $error['line'] . '|' . $error['url'] );
		if ( ! isset( $errors[ $key ] ) ) {
			$errors[ $key ] = $error;
			$errors         = array_slice( $errors, -self::MAX_ERRORS, null, true );
			Trimwise_Store::set( Trimwise_Store::TEST_ERRORS, $errors );
		}
		return new WP_REST_Response( array( 'recorded' => true ), 201 );
	}

	/**
	 * Recorded errors, newest first.
	 *
	 * @return array
	 */
	public static function errors() {
		$errors = array_values( Trimwise_Store::get( Trimwise_Store::TEST_ERRORS ) );
		usort(
			$errors,
			static function ( $a, $b ) {
				return $b['time'] <=> $a['time'];
			}
		);
		return $errors;
	}
}
