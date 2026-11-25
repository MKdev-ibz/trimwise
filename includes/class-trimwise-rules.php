<?php
/**
 * Rules: what to unload where, and their state.
 *
 * States:
 * - testing: applied only for administrators who switched test mode on.
 * - applied: written to the rules file (or applied by Trimwise itself when the
 *            file could not be written).
 * - rejected: the user decided to keep the asset. Not proposed again.
 *
 * @package Trimwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rule storage and runtime.
 */
class Trimwise_Rules {

	const STATUSES = array( 'testing', 'applied', 'rejected' );

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'apply' ), PHP_INT_MAX );
		add_action( 'wp_head', array( __CLASS__, 'apply' ), 7 );
		add_action( 'wp_print_footer_scripts', array( __CLASS__, 'apply' ), 1 );
	}

	/**
	 * Valid script/style handle for storage and code generation.
	 *
	 * @param string $handle Handle.
	 * @return bool
	 */
	public static function is_valid_handle( $handle ) {
		return is_string( $handle ) && 1 === preg_match( '#^[A-Za-z0-9_.\-/:]{1,190}$#', $handle );
	}

	/**
	 * Stable rule id.
	 *
	 * @param string $type    script|style.
	 * @param string $handle  Handle.
	 * @param string $context Context key.
	 * @return string
	 */
	public static function rule_id( $type, $handle, $context ) {
		return substr( md5( $type . '|' . $handle . '|' . $context ), 0, 12 );
	}

	/**
	 * All stored rules, keyed by id.
	 *
	 * @return array
	 */
	public static function all() {
		return Trimwise_Store::get( Trimwise_Store::RULES );
	}

	/**
	 * Change the status of rules. Rules not stored yet are taken from the
	 * current analysis proposals.
	 *
	 * @param string[] $ids    Rule ids.
	 * @param string   $status testing|applied|rejected|none (none = forget the rule).
	 * @return array|WP_Error Updated rules.
	 */
	public static function set_status( array $ids, $status ) {
		if ( 'none' !== $status && ! in_array( $status, self::STATUSES, true ) ) {
			return new WP_Error( 'trimwise_bad_status', __( 'Unknown status.', 'trimwise' ) );
		}
		$rules     = self::all();
		$analysis  = Trimwise_Store::get( Trimwise_Store::ANALYSIS );
		$proposals = array();
		foreach ( isset( $analysis['proposals'] ) ? $analysis['proposals'] : array() as $proposal ) {
			$proposals[ $proposal['id'] ] = $proposal;
		}

		$unknown = array();
		foreach ( $ids as $id ) {
			$id = sanitize_key( $id );
			if ( 'none' === $status ) {
				unset( $rules[ $id ] );
				continue;
			}
			if ( isset( $rules[ $id ] ) ) {
				$rules[ $id ]['status']  = $status;
				$rules[ $id ]['changed'] = time();
				continue;
			}
			if ( ! isset( $proposals[ $id ] ) ) {
				$unknown[] = $id;
				continue;
			}
			$p            = $proposals[ $id ];
			$rules[ $id ] = array(
				'id'      => $id,
				'type'    => $p['type'],
				'handle'  => $p['handle'],
				'context' => (string) $p['context'],
				'owner'   => $p['owner'],
				'size'    => $p['size'],
				'status'  => $status,
				'changed' => time(),
			);
		}
		if ( $unknown ) {
			/* translators: %s: comma separated rule ids. */
			return new WP_Error( 'trimwise_unknown_rule', sprintf( __( 'Unknown rule ids: %s. Run an analysis first.', 'trimwise' ), implode( ', ', $unknown ) ) );
		}
		Trimwise_Store::set( Trimwise_Store::RULES, $rules );
		return $rules;
	}

	/**
	 * Rules in a status, grouped as context => type => handles. Only valid
	 * entries are returned, so the output is safe for code generation.
	 *
	 * @param string $status Status.
	 * @return array
	 */
	public static function grouped( $status ) {
		$out = array();
		foreach ( self::all() as $rule ) {
			if ( $status !== $rule['status'] || ! self::is_valid_handle( $rule['handle'] ) || ! Trimwise_Context::is_valid_key( $rule['context'] ) || ! in_array( $rule['type'], array( 'script', 'style' ), true ) ) {
				continue;
			}
			$out[ (string) $rule['context'] ][ $rule['type'] ][] = $rule['handle'];
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Whether rules must not run in this request.
	 *
	 * @return bool
	 */
	public static function disabled_for_request() {
		if ( defined( 'TRIMWISE_SCANNING' ) || ( defined( 'TRIMWISE_DISABLE_RULES' ) && TRIMWISE_DISABLE_RULES ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only switch, limited to administrators.
		return isset( $_GET['trimwise_off'] ) && current_user_can( 'manage_options' );
	}

	/**
	 * Unload what the active rules say for this page.
	 */
	public static function apply() {
		if ( is_admin() || self::disabled_for_request() ) {
			return;
		}
		$groups = array();
		if ( Trimwise_Test_Mode::is_active() ) {
			$groups[] = self::grouped( 'testing' );
		}
		if ( ! defined( 'TRIMWISE_RULES_FILE_LOADED' ) ) {
			// The rules file is missing (not written yet or not writable): apply them ourselves.
			$groups[] = self::grouped( 'applied' );
		}
		if ( ! $groups ) {
			return;
		}
		$context = Trimwise_Context::current();
		foreach ( $groups as $grouped ) {
			if ( empty( $grouped[ $context ] ) ) {
				continue;
			}
			foreach ( isset( $grouped[ $context ]['script'] ) ? $grouped[ $context ]['script'] : array() as $handle ) {
				wp_dequeue_script( $handle );
			}
			foreach ( isset( $grouped[ $context ]['style'] ) ? $grouped[ $context ]['style'] : array() as $handle ) {
				wp_dequeue_style( $handle );
			}
		}
	}
}
