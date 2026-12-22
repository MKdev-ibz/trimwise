<?php
/**
 * Abilities: every action of Trimwise is registered with the WordPress
 * Abilities API. The admin screen uses them through the REST API, and any
 * agent (through the MCP adapter) or script can use exactly the same ones.
 *
 * Flow: start-scan → scan-next (repeat until finished) → analyze →
 * set-rule-status (testing) → browse with test mode → get-test-errors →
 * set-rule-status (applied) → write-rules-file.
 *
 * @package Trimwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Abilities registration.
 */
class Trimwise_Abilities {

	const CATEGORY = 'trimwise';

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Category.
	 */
	public static function register_category() {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Trimwise', 'trimwise' ),
				'description' => __( 'Audit which scripts and styles each kind of page uses and unload the rest.', 'trimwise' ),
			)
		);
	}

	/**
	 * Permission shared by all abilities.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Common ability arguments.
	 *
	 * @param string $label       Label.
	 * @param string $description Description for humans and agents.
	 * @param array  $annotations readonly / destructive / idempotent.
	 * @return array
	 */
	private static function base( $label, $description, array $annotations ) {
		return array(
			'label'               => $label,
			'description'         => $description,
			'category'            => self::CATEGORY,
			'permission_callback' => array( __CLASS__, 'can_manage' ),
			'meta'                => array(
				'annotations'  => $annotations,
				'public'       => true,
				'show_in_rest' => true,
			),
		);
	}

	/**
	 * Register abilities.
	 */
	public static function register() {
		$ro = array(
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
		);
		$rw = array(
			'readonly'    => false,
			'destructive' => false,
			'idempotent'  => false,
		);

		$object = array( 'type' => 'object' );

		wp_register_ability(
			'trimwise/get-status',
			array_merge(
				self::base(
					__( 'Get Trimwise status', 'trimwise' ),
					__( 'Returns the scan progress, how many proposals and rules exist, whether test mode is on for the current user, whether the rules file exists and which plugins or themes changed since the last analysis (if any did, scan again). Call this first.', 'trimwise' ),
					$ro
				),
				array(
					'execute_callback' => array( __CLASS__, 'get_status' ),
					'output_schema'    => $object,
				)
			)
		);

		wp_register_ability(
			'trimwise/start-scan',
			array_merge(
				self::base(
					__( 'Start a scan', 'trimwise' ),
					__( 'Builds a list of sample URLs (front page, posts and pages of every template, archives, search, 404) and resets previous scan results. Then call trimwise/scan-next until it returns finished=true.', 'trimwise' ),
					$rw
				),
				array(
					'execute_callback' => array( __CLASS__, 'start_scan' ),
					'output_schema'    => $object,
				)
			)
		);

		wp_register_ability(
			'trimwise/scan-next',
			array_merge(
				self::base(
					__( 'Scan the next URL', 'trimwise' ),
					__( 'Requests the next pending sample URL as an anonymous visitor and records which scripts and styles it loaded and whether the page contains what each one looks for. Returns finished=true when nothing is pending. Optionally pass target_id to rescan one URL.', 'trimwise' ),
					$rw
				),
				array(
					'execute_callback' => array( __CLASS__, 'scan_next' ),
					'input_schema'     => array(
						'type'                 => 'object',
						'properties'           => array(
							'target_id' => array(
								'type'        => 'string',
								'description' => __( 'Target id from the scan list (t0, t1...). Empty for the next pending one.', 'trimwise' ),
							),
						),
						'additionalProperties' => false,
						'default'              => array(),
					),
					'output_schema'    => $object,
				)
			)
		);

		wp_register_ability(
			'trimwise/analyze',
			array_merge(
				self::base(
					__( 'Analyze the scan', 'trimwise' ),
					__( 'Turns scan results into proposals: assets that are loaded but not used on every sampled page of a page type. Confidence is high when the file has at least 3 recognisable selectors and no other script depends on it. Also lists doubtful assets whose usage could not be determined.', 'trimwise' ),
					$rw
				),
				array(
					'execute_callback' => array( __CLASS__, 'analyze' ),
					'output_schema'    => $object,
				)
			)
		);

		wp_register_ability(
			'trimwise/get-report',
			array_merge(
				self::base(
					__( 'Get the report', 'trimwise' ),
					__( 'Returns the last analysis (page types with their sample URLs, proposals, doubtful assets, scan errors), the stored rules with their status and the previous sets of applied rules.', 'trimwise' ),
					$ro
				),
				array(
					'execute_callback' => array( __CLASS__, 'get_report' ),
					'output_schema'    => $object,
				)
			)
		);

		wp_register_ability(
			'trimwise/get-plugin-usage',
			array_merge(
				self::base(
					__( 'Get plugin usage', 'trimwise' ),
					__( 'For each active plugin, lists traces of use: its shortcodes, blocks and widgets in content; its own database tables with rows and its post/term/user meta; its front-end files used by sampled pages; HTML comments that mention it; active plugins that require it. Verdicts: in_use (some trace found), no_evidence (no trace found: it may still be needed for settings, admin tools or background tasks) or pending (not finished yet). Reading plugin code takes time: call again while complete is false.', 'trimwise' ),
					$ro
				),
				array(
					'execute_callback' => array( __CLASS__, 'get_plugin_usage' ),
					'output_schema'    => $object,
				)
			)
		);

		wp_register_ability(
			'trimwise/set-rule-status',
			array_merge(
				self::base(
					__( 'Set rule status', 'trimwise' ),
					__( 'Moves proposals or rules to a status: testing (applies only for administrators in test mode), applied (kept for the rules file), rejected (keep the asset) or none (forget the rule). If the rules file exists it is rewritten automatically.', 'trimwise' ),
					$rw
				),
				array(
					'execute_callback' => array( __CLASS__, 'set_rule_status' ),
					'input_schema'     => array(
						'type'                 => 'object',
						'properties'           => array(
							'ids'    => array(
								'type'     => 'array',
								'items'    => array( 'type' => 'string' ),
								'minItems' => 1,
							),
							'status' => array(
								'type' => 'string',
								'enum' => array( 'testing', 'applied', 'rejected', 'none' ),
							),
						),
						'required'             => array( 'ids', 'status' ),
						'additionalProperties' => false,
					),
					'output_schema'    => $object,
				)
			)
		);

		wp_register_ability(
			'trimwise/set-test-mode',
			array_merge(
				self::base(
					__( 'Switch test mode', 'trimwise' ),
					__( 'Turns test mode on or off for the current user. In test mode, rules in "testing" apply to that user only and JavaScript errors are recorded. A browser logged in as an administrator can also preview testing rules on any URL with ?trimwise_preview=1.', 'trimwise' ),
					array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					)
				),
				array(
					'execute_callback' => array( __CLASS__, 'set_test_mode' ),
					'input_schema'     => array(
						'type'                 => 'object',
						'properties'           => array(
							'enabled' => array( 'type' => 'boolean' ),
						),
						'required'             => array( 'enabled' ),
						'additionalProperties' => false,
					),
					'output_schema'    => $object,
				)
			)
		);

		wp_register_ability(
			'trimwise/get-test-errors',
			array_merge(
				self::base(
					__( 'Get test errors', 'trimwise' ),
					__( 'JavaScript errors recorded while browsing in test mode, newest first, with the URL and page type. An error on a page type means some testing rule for that type is probably wrong.', 'trimwise' ),
					$ro
				),
				array(
					'execute_callback' => array( __CLASS__, 'get_test_errors' ),
					'output_schema'    => array( 'type' => 'array' ),
				)
			)
		);

		wp_register_ability(
			'trimwise/clear-test-errors',
			array_merge(
				self::base(
					__( 'Clear test errors', 'trimwise' ),
					__( 'Deletes the recorded JavaScript errors, e.g. after fixing the testing rules.', 'trimwise' ),
					array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => true,
					)
				),
				array(
					'execute_callback' => array( __CLASS__, 'clear_test_errors' ),
					'output_schema'    => $object,
				)
			)
		);

		wp_register_ability(
			'trimwise/write-rules-file',
			array_merge(
				self::base(
					__( 'Write the rules file', 'trimwise' ),
					__( 'Writes the applied rules to wp-content/mu-plugins/trimwise-rules.php, a standalone file that keeps working after Trimwise is deleted. Deletes the file when no rule is applied. If the server does not allow writing files, returns the code to upload manually.', 'trimwise' ),
					array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					)
				),
				array(
					'execute_callback' => array( __CLASS__, 'write_rules_file' ),
					'output_schema'    => $object,
				)
			)
		);

		wp_register_ability(
			'trimwise/restore-rules',
			array_merge(
				self::base(
					__( 'Restore previous rules', 'trimwise' ),
					__( 'Applies again a previous set of rules from the history that trimwise/get-report returns. Rules that were not in that set go back to testing. The current set is kept in the history, so this can be undone. Rewrites the rules file if there was one.', 'trimwise' ),
					$rw
				),
				array(
					'execute_callback' => array( __CLASS__, 'restore_rules' ),
					'input_schema'     => array(
						'type'                 => 'object',
						'properties'           => array(
							'id' => array(
								'type'        => 'string',
								'description' => __( 'Id of the history entry.', 'trimwise' ),
							),
						),
						'required'             => array( 'id' ),
						'additionalProperties' => false,
					),
					'output_schema'    => $object,
				)
			)
		);

		wp_register_ability(
			'trimwise/start-measure',
			array_merge(
				self::base(
					__( 'Start a measurement', 'trimwise' ),
					__( 'Prepares the before and after measurement: one sampled page for each page type with rules. Then call trimwise/measure-next until it returns finished=true.', 'trimwise' ),
					$rw
				),
				array(
					'execute_callback' => array( 'Trimwise_Measure', 'start' ),
					'output_schema'    => $object,
				)
			)
		);

		wp_register_ability(
			'trimwise/measure-next',
			array_merge(
				self::base(
					__( 'Measure the next page', 'trimwise' ),
					__( 'Requests the next page without rules, with the applied rules and, if there are any, also with the rules under test. Returns the number of scripts and styles it loads and their size in each case.', 'trimwise' ),
					$rw
				),
				array(
					'execute_callback' => array( 'Trimwise_Measure', 'next' ),
					'output_schema'    => $object,
				)
			)
		);

		wp_register_ability(
			'trimwise/get-measure',
			array_merge(
				self::base(
					__( 'Get the measurement', 'trimwise' ),
					__( 'Returns the last before and after measurement. outdated is true when the rules have changed since then.', 'trimwise' ),
					$ro
				),
				array(
					'execute_callback' => array( 'Trimwise_Measure', 'report' ),
					'output_schema'    => $object,
				)
			)
		);

		wp_register_ability(
			'trimwise/get-rules-file',
			array_merge(
				self::base(
					__( 'Get the rules file code', 'trimwise' ),
					__( 'Returns the PHP code of the rules file for the applied rules, without writing it.', 'trimwise' ),
					$ro
				),
				array(
					'execute_callback' => array( __CLASS__, 'get_rules_file' ),
					'output_schema'    => $object,
				)
			)
		);
	}

	/**
	 * Status.
	 *
	 * @return array
	 */
	public static function get_status() {
		$scan     = Trimwise_Scanner::summary();
		$analysis = Trimwise_Store::get( Trimwise_Store::ANALYSIS );
		$counts   = array(
			'testing'  => 0,
			'applied'  => 0,
			'rejected' => 0,
		);
		foreach ( Trimwise_Rules::all() as $rule ) {
			if ( isset( $counts[ $rule['status'] ] ) ) {
				++$counts[ $rule['status'] ];
			}
		}
		return array(
			'version'    => TRIMWISE_VERSION,
			'scan'       => array(
				'started' => $scan['started'],
				'total'   => $scan['total'],
				'done'    => $scan['done'],
			),
			'analysis'   => array(
				'generated' => isset( $analysis['generated'] ) ? $analysis['generated'] : null,
				'proposals' => isset( $analysis['proposals'] ) ? count( $analysis['proposals'] ) : 0,
				'doubtful'  => isset( $analysis['doubtful'] ) ? count( $analysis['doubtful'] ) : 0,
			),
			'changes'    => Trimwise_Changes::since_analysis(),
			'rules'      => $counts,
			'test_mode'  => Trimwise_Test_Mode::is_enabled_for_user(),
			'test_errors' => count( Trimwise_Store::get( Trimwise_Store::TEST_ERRORS ) ),
			'rules_file' => array(
				'exists' => Trimwise_Generator::exists(),
				'path'   => Trimwise_Generator::path(),
			),
		);
	}

	/**
	 * Start scan.
	 *
	 * @return array
	 */
	public static function start_scan() {
		return Trimwise_Scanner::start();
	}

	/**
	 * Scan next.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function scan_next( $input = array() ) {
		$target = isset( $input['target_id'] ) ? sanitize_key( $input['target_id'] ) : '';
		return Trimwise_Scanner::scan_target( $target );
	}

	/**
	 * Analyze.
	 *
	 * @return array
	 */
	public static function analyze() {
		$analysis = Trimwise_Analyzer::analyze();
		return self::with_rules( $analysis );
	}

	/**
	 * Report.
	 *
	 * @return array
	 */
	public static function get_report() {
		return self::with_rules( Trimwise_Store::get( Trimwise_Store::ANALYSIS ) );
	}

	/**
	 * Attach stored rules and each proposal's current status.
	 *
	 * @param array $analysis Analysis.
	 * @return array
	 */
	private static function with_rules( array $analysis ) {
		$rules = Trimwise_Rules::all();
		if ( ! empty( $analysis['proposals'] ) ) {
			foreach ( $analysis['proposals'] as &$proposal ) {
				$proposal['status'] = isset( $rules[ $proposal['id'] ] ) ? $rules[ $proposal['id'] ]['status'] : 'proposed';
			}
			unset( $proposal );
		}
		unset( $analysis['environment'] );
		$analysis['rules']   = array_values( $rules );
		$analysis['history'] = Trimwise_Rules::history();
		return $analysis;
	}

	/**
	 * Plugin usage.
	 *
	 * @return array
	 */
	public static function get_plugin_usage() {
		return Trimwise_Plugin_Usage::report();
	}

	/**
	 * Set rule status.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function set_rule_status( $input ) {
		$had_applied = (bool) Trimwise_Rules::grouped( 'applied' );
		$rules       = Trimwise_Rules::set_status( (array) $input['ids'], $input['status'] );
		if ( is_wp_error( $rules ) ) {
			return $rules;
		}
		$response = array( 'rules' => array_values( $rules ) );
		if ( Trimwise_Generator::exists() && ( $had_applied || Trimwise_Rules::grouped( 'applied' ) ) ) {
			$response['rules_file'] = self::write_rules_file();
		}
		return $response;
	}

	/**
	 * Restore previous rules.
	 *
	 * @param array $input Input.
	 * @return array|WP_Error
	 */
	public static function restore_rules( $input ) {
		$result = Trimwise_Rules::restore( sanitize_key( $input['id'] ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response = array( 'rules' => array_values( Trimwise_Rules::all() ) );
		if ( $result['file'] ) {
			$response['rules_file'] = self::write_rules_file();
		}
		return $response;
	}

	/**
	 * Test mode.
	 *
	 * @param array $input Input.
	 * @return array
	 */
	public static function set_test_mode( $input ) {
		return array( 'test_mode' => Trimwise_Test_Mode::set( ! empty( $input['enabled'] ) ) );
	}

	/**
	 * Errors.
	 *
	 * @return array
	 */
	public static function get_test_errors() {
		return Trimwise_Test_Mode::errors();
	}

	/**
	 * Clear errors.
	 *
	 * @return array
	 */
	public static function clear_test_errors() {
		Trimwise_Store::delete( Trimwise_Store::TEST_ERRORS );
		return array( 'cleared' => true );
	}

	/**
	 * Write file. A failure to write is returned as data (with the code to
	 * upload by hand), not as an error, so callers can offer the download.
	 *
	 * @return array
	 */
	public static function write_rules_file() {
		$result = Trimwise_Generator::write();
		if ( is_wp_error( $result ) ) {
			$data = (array) $result->get_error_data();
			return array(
				'written' => false,
				'error'   => $result->get_error_message(),
				'path'    => Trimwise_Generator::path(),
				'code'    => isset( $data['code'] ) ? $data['code'] : Trimwise_Generator::build(),
			);
		}
		return $result;
	}

	/**
	 * File code.
	 *
	 * @return array
	 */
	public static function get_rules_file() {
		return array(
			'path' => Trimwise_Generator::path(),
			'code' => Trimwise_Generator::build(),
		);
	}
}
