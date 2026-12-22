<?php
/**
 * Measure: requests one sample page of each kind of page that has rules, with
 * and without them, and adds up the scripts and styles it really loads.
 *
 * Like the scan, it is split in one page per call to stay within PHP limits.
 *
 * @package Trimwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Before and after measurement.
 */
class Trimwise_Measure {

	/**
	 * Start a measurement: one page for each kind of page with rules.
	 *
	 * @return array|WP_Error Report.
	 */
	public static function start() {
		$applied  = Trimwise_Rules::grouped( 'applied' );
		$testing  = Trimwise_Rules::grouped( 'testing' );
		$analysis = Trimwise_Store::get( Trimwise_Store::ANALYSIS );
		$contexts = isset( $analysis['contexts'] ) ? $analysis['contexts'] : array();
		$items    = array();
		foreach ( array_keys( $applied + $testing ) as $context ) {
			$url     = isset( $contexts[ $context ]['urls'][0] ) ? $contexts[ $context ]['urls'][0] : '';
			$items[] = array(
				'context' => (string) $context,
				'label'   => Trimwise_Context::label( (string) $context ),
				'url'     => $url,
				'status'  => $url ? 'pending' : 'error',
				'error'   => $url ? null : __( 'No page of this type was sampled in the last scan. Scan again.', 'trimwise' ),
			);
		}
		if ( ! $items ) {
			return new WP_Error( 'trimwise_nothing_to_measure', __( 'There are no rules to measure. Test or apply some first.', 'trimwise' ) );
		}
		Trimwise_Store::set(
			Trimwise_Store::MEASURE,
			array(
				'token'         => wp_generate_password( 32, false ),
				'token_expires' => time() + HOUR_IN_SECONDS,
				'measured'      => time(),
				'testing'       => (bool) $testing,
				'rules'         => self::rules_hash(),
				'items'         => $items,
			)
		);
		return self::report();
	}

	/**
	 * Measure the next pending page.
	 *
	 * @return array|WP_Error Report.
	 */
	public static function next() {
		$data = Trimwise_Store::get( Trimwise_Store::MEASURE );
		if ( empty( $data['items'] ) || time() > (int) $data['token_expires'] ) {
			return new WP_Error( 'trimwise_no_measure', __( 'There is no measurement in progress. Start one first.', 'trimwise' ) );
		}
		foreach ( $data['items'] as $index => $item ) {
			if ( 'pending' === $item['status'] ) {
				$data['items'][ $index ] = self::measure( $item, $data['token'], $data['testing'] );
				Trimwise_Store::set( Trimwise_Store::MEASURE, $data );
				break;
			}
		}
		return self::report();
	}

	/**
	 * Last measurement.
	 *
	 * @return array { measured, testing, outdated, done, total, finished, items }
	 */
	public static function report() {
		$data = Trimwise_Store::get( Trimwise_Store::MEASURE );
		if ( empty( $data['items'] ) ) {
			return array(
				'measured' => null,
				'finished' => true,
				'items'    => array(),
			);
		}
		$pending = count( wp_list_filter( $data['items'], array( 'status' => 'pending' ) ) );
		return array(
			'measured' => (int) $data['measured'],
			'testing'  => (bool) $data['testing'],
			'outdated' => self::rules_hash() !== $data['rules'],
			'total'    => count( $data['items'] ),
			'done'     => count( $data['items'] ) - $pending,
			'finished' => 0 === $pending,
			'items'    => $data['items'],
		);
	}

	/**
	 * Request a page in each variant and add up what it loads.
	 *
	 * @param array  $item    Item.
	 * @param string $token   Measurement token.
	 * @param bool   $testing Whether to measure the rules under test too.
	 * @return array Item with its totals.
	 */
	private static function measure( array $item, $token, $testing ) {
		$variants = array( 'before', 'applied' );
		if ( $testing ) {
			$variants[] = 'testing';
		}
		foreach ( $variants as $variant ) {
			// A key of its own for each page: WordPress remembers the ones already deleted.
			$target   = substr( md5( $item['context'] ), 0, 8 ) . $variant;
			$response = Trimwise_Scanner::request(
				$item['url'],
				array(
					Trimwise_Collector::MEASURE_VAR => $token,
					Trimwise_Collector::VARIANT_VAR => $variant,
					Trimwise_Collector::TARGET_VAR  => $target,
				)
			);
			if ( is_wp_error( $response ) ) {
				$item['error'] = $response->get_error_message();
			} else {
				$capture = Trimwise_Collector::take( $token, $target );
				if ( ! $capture ) {
					$item['error'] = __( 'WordPress did not report the assets of this page. It may be served by a cache.', 'trimwise' );
				} elseif ( (string) $capture['context'] !== $item['context'] ) {
					$item['error'] = __( 'This page is no longer of this type. Scan again.', 'trimwise' );
				} else {
					$item[ $variant ] = self::totals( $capture );
				}
			}
			if ( $item['error'] ) {
				$item['status'] = 'error';
				return $item;
			}
		}
		$item['status'] = 'done';
		return $item;
	}

	/**
	 * Files and bytes of a capture. Files of other servers are counted, but
	 * their size is unknown.
	 *
	 * @param array $capture Capture of the collector.
	 * @return array { scripts, styles, size, compressed, unknown }
	 */
	private static function totals( array $capture ) {
		static $sizes = array();
		$out = array(
			'scripts'    => 0,
			'styles'     => 0,
			'size'       => 0,
			'compressed' => 0,
			'unknown'    => 0,
		);
		foreach ( array( 'scripts', 'styles' ) as $group ) {
			foreach ( $capture[ $group ] as $info ) {
				if ( '' === $info['src'] ) {
					continue; // Only groups other files.
				}
				++$out[ $group ];
				$path = Trimwise_Analyzer::local_path( $info['src'] );
				if ( ! $path ) {
					++$out['unknown'];
					continue;
				}
				if ( ! isset( $sizes[ $path ] ) ) {
					$code           = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
					$sizes[ $path ] = array( strlen( $code ), function_exists( 'gzencode' ) ? strlen( (string) gzencode( $code, 6 ) ) : 0 );
				}
				$out['size']       += $sizes[ $path ][0];
				$out['compressed'] += $sizes[ $path ][1];
			}
		}
		return $out;
	}

	/**
	 * Identifies the rules a measurement was made with.
	 *
	 * @return string
	 */
	private static function rules_hash() {
		return md5( (string) wp_json_encode( array( Trimwise_Rules::grouped( 'applied' ), Trimwise_Rules::grouped( 'testing' ) ) ) );
	}
}
