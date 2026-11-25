<?php
/**
 * Scanner: builds the list of sample URLs and requests each one from the
 * site itself, as an anonymous visitor, to see what it loads.
 *
 * The scan is split in one request per URL so it never hits PHP time limits.
 * The admin screen (or any agent through the abilities) walks the list.
 *
 * @package Trimwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * URL scanner.
 */
class Trimwise_Scanner {

	/**
	 * Maximum number of URLs per scan.
	 */
	const MAX_TARGETS = 150;

	/**
	 * Start a new scan: new token, fresh target list, previous results dropped.
	 *
	 * @return array Scan summary.
	 */
	public static function start() {
		$scan = array(
			'token'         => wp_generate_password( 32, false ),
			'token_expires' => time() + 3 * HOUR_IN_SECONDS,
			'started'       => time(),
			'targets'       => self::build_targets(),
			'results'       => array(),
			'catalog'       => array(),
		);
		Trimwise_Store::set( Trimwise_Store::SCAN, $scan );
		return self::summary();
	}

	/**
	 * Current scan summary (without heavy data).
	 *
	 * @return array
	 */
	public static function summary() {
		$scan    = Trimwise_Store::get( Trimwise_Store::SCAN );
		$targets = isset( $scan['targets'] ) ? $scan['targets'] : array();
		$results = isset( $scan['results'] ) ? $scan['results'] : array();
		$list    = array();
		foreach ( $targets as $target ) {
			$result = isset( $results[ $target['id'] ] ) ? $results[ $target['id'] ] : null;
			$list[] = array(
				'id'      => $target['id'],
				'url'     => $target['url'],
				'label'   => $target['label'],
				'status'  => $result ? $result['status'] : 'pending',
				'context' => $result && isset( $result['context'] ) ? $result['context'] : null,
				'error'   => $result && isset( $result['error'] ) ? $result['error'] : null,
			);
		}
		return array(
			'started' => isset( $scan['started'] ) ? (int) $scan['started'] : null,
			'total'   => count( $targets ),
			'done'    => count( $results ),
			'targets' => $list,
		);
	}

	/**
	 * Sample URLs covering every kind of page the site has.
	 *
	 * @return array[] List of { id, url, label }.
	 */
	public static function build_targets() {
		$urls = array();
		$add  = static function ( $url, $label ) use ( &$urls ) {
			if ( $url && ! isset( $urls[ $url ] ) ) {
				$urls[ $url ] = $label;
			}
		};

		$add( home_url( '/' ), __( 'Front page', 'trimwise' ) );

		$posts_page = (int) get_option( 'page_for_posts' );
		if ( $posts_page ) {
			$add( get_permalink( $posts_page ), __( 'Blog page', 'trimwise' ) );
		}

		$post_types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $post_types['attachment'] );

		foreach ( $post_types as $post_type ) {
			if ( 'page' === $post_type->name || $post_type->hierarchical ) {
				// Pages differ a lot from each other: sample up to 25 per template.
				$ids = get_posts(
					array(
						'post_type'      => $post_type->name,
						'post_status'    => 'publish',
						'posts_per_page' => 300,
						'orderby'        => 'menu_order date',
						'fields'         => 'ids',
						'no_found_rows'  => true,
					)
				);
				$per_template = array();
				foreach ( $ids as $id ) {
					$template = get_page_template_slug( $id );
					$template = $template ? $template : 'default';
					if ( ! isset( $per_template[ $template ] ) ) {
						$per_template[ $template ] = 0;
					}
					if ( $per_template[ $template ] >= 25 ) {
						continue;
					}
					++$per_template[ $template ];
					$add( get_permalink( $id ), get_the_title( $id ) );
				}
			} else {
				$ids = get_posts(
					array(
						'post_type'      => $post_type->name,
						'post_status'    => 'publish',
						'posts_per_page' => 5,
						'fields'         => 'ids',
						'no_found_rows'  => true,
					)
				);
				foreach ( $ids as $id ) {
					$add( get_permalink( $id ), get_the_title( $id ) );
				}
			}
			if ( $post_type->has_archive ) {
				/* translators: %s: name of a post type or a taxonomy. */
				$add( get_post_type_archive_link( $post_type->name ), sprintf( __( '%s archive', 'trimwise' ), $post_type->labels->name ) );
			}
		}

		$taxonomies = get_taxonomies( array( 'public' => true ), 'objects' );
		unset( $taxonomies['post_format'] );
		foreach ( $taxonomies as $taxonomy ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy->name,
					'number'     => 2,
					'orderby'    => 'count',
					'order'      => 'DESC',
					'hide_empty' => true,
				)
			);
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				$link = get_term_link( $term );
				if ( ! is_wp_error( $link ) ) {
					/* translators: 1: taxonomy name, 2: term name. */
					$add( $link, sprintf( __( '%1$s: %2$s', 'trimwise' ), $taxonomy->labels->singular_name, $term->name ) );
				}
			}
		}

		$authors = get_users(
			array(
				'has_published_posts' => array( 'post' ),
				'number'              => 1,
				'fields'              => 'ID',
			)
		);
		if ( $authors ) {
			$add( get_author_posts_url( (int) $authors[0] ), __( 'Author archive', 'trimwise' ) );
		}

		$add( add_query_arg( 's', 'trimwise', home_url( '/' ) ), __( 'Search results', 'trimwise' ) );
		$add( home_url( '/trimwise-not-found-' . wp_generate_password( 6, false ) . '/' ), __( 'Not found (404)', 'trimwise' ) );

		/**
		 * Filters the URLs Trimwise samples. Keys are URLs, values are labels.
		 *
		 * @param array $urls URL => label.
		 */
		$urls = apply_filters( 'trimwise_scan_urls', $urls );

		$targets = array();
		$index   = 0;
		foreach ( array_slice( $urls, 0, self::MAX_TARGETS, true ) as $url => $label ) {
			$targets[] = array(
				'id'    => 't' . $index++,
				'url'   => esc_url_raw( $url ),
				'label' => wp_strip_all_tags( (string) $label ),
			);
		}
		return $targets;
	}

	/**
	 * Scan one target.
	 *
	 * @param string $target_id Target id (t0, t1...). Empty = next pending target.
	 * @return array|WP_Error Result for that target.
	 */
	public static function scan_target( $target_id = '' ) {
		$scan = Trimwise_Store::get( Trimwise_Store::SCAN );
		if ( empty( $scan['targets'] ) ) {
			return new WP_Error( 'trimwise_no_scan', __( 'There is no scan in progress. Start one first.', 'trimwise' ) );
		}
		if ( time() > (int) $scan['token_expires'] ) {
			return new WP_Error( 'trimwise_scan_expired', __( 'The scan expired. Start a new one.', 'trimwise' ) );
		}

		$target = null;
		foreach ( $scan['targets'] as $candidate ) {
			if ( '' === $target_id ? ! isset( $scan['results'][ $candidate['id'] ] ) : $candidate['id'] === $target_id ) {
				$target = $candidate;
				break;
			}
		}
		if ( ! $target ) {
			return '' === $target_id
				? array( 'finished' => true )
				: new WP_Error( 'trimwise_unknown_target', __( 'Unknown target.', 'trimwise' ) );
		}

		$result = self::fetch( $scan, $target );

		// Re-read: another request may have written meanwhile.
		$scan = Trimwise_Store::get( Trimwise_Store::SCAN );
		if ( ! empty( $result['catalog'] ) ) {
			$scan['catalog'] = array_merge( isset( $scan['catalog'] ) ? $scan['catalog'] : array(), $result['catalog'] );
		}
		unset( $result['catalog'] );
		if ( ! empty( $result['comments'] ) ) {
			$signatures         = isset( $scan['signatures'] ) ? (array) $scan['signatures'] : array();
			$scan['signatures'] = array_slice( array_values( array_unique( array_merge( $signatures, $result['comments'] ) ) ), 0, 300 );
		}
		unset( $result['comments'] );
		$scan['results'][ $target['id'] ] = $result;
		Trimwise_Store::set( Trimwise_Store::SCAN, $scan );

		return array_merge(
			array(
				'id'    => $target['id'],
				'url'   => $target['url'],
				'label' => $target['label'],
			),
			$result,
			array(
				'done'  => count( $scan['results'] ),
				'total' => count( $scan['targets'] ),
			)
		);
	}

	/**
	 * Request a target and evaluate what it loaded.
	 *
	 * @param array $scan   Scan data.
	 * @param array $target Target.
	 * @return array
	 */
	private static function fetch( array $scan, array $target ) {
		$url = add_query_arg(
			array(
				Trimwise_Collector::QUERY_VAR  => $scan['token'],
				Trimwise_Collector::TARGET_VAR => $target['id'],
			),
			$target['url']
		);

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 30,
				'redirection' => 3,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter for loopback requests.
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
				'user-agent'  => 'Trimwise/' . TRIMWISE_VERSION . '; ' . home_url( '/' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'error',
				'error'  => $response->get_error_message(),
			);
		}

		$transient = Trimwise_Collector::transient_key( $scan['token'], $target['id'] );
		$capture   = get_transient( $transient );
		delete_transient( $transient );

		if ( ! is_array( $capture ) ) {
			return array(
				'status' => 'error',
				/* translators: %d: HTTP status code. */
				'error'  => sprintf( __( 'The page answered (HTTP %d) but WordPress did not report its assets. It may be served by a cache or by another application.', 'trimwise' ), (int) wp_remote_retrieve_response_code( $response ) ),
			);
		}

		$body       = wp_remote_retrieve_body( $response );
		$evaluation = Trimwise_Analyzer::evaluate_page( $capture, $body );
		if ( isset( $evaluation['error'] ) ) {
			return array(
				'status' => 'error',
				'error'  => $evaluation['error'],
			);
		}

		return array(
			'status'    => 'done',
			'http'      => (int) wp_remote_retrieve_response_code( $response ),
			'context'   => $capture['context'],
			'final_url' => $capture['final_url'],
			'scripts'   => $evaluation['scripts'],
			'styles'    => $evaluation['styles'],
			'catalog'   => $evaluation['catalog'],
			'comments'  => self::html_comments( $body ),
		);
	}

	/**
	 * Short HTML comments of a page (plugins often sign their output in them).
	 *
	 * @param string $html HTML.
	 * @return string[]
	 */
	private static function html_comments( $html ) {
		$comments = array();
		$offset   = 0;
		while ( count( $comments ) < 100 && false !== ( $start = strpos( $html, '<!--', $offset ) ) ) {
			$end = strpos( $html, '-->', $start + 4 );
			if ( false === $end ) {
				break;
			}
			$text   = trim( substr( $html, $start + 4, min( $end - $start - 4, 300 ) ) );
			$offset = $end + 3;
			// Skip block delimiters, conditional comments and empty ones.
			if ( strlen( $text ) < 8 || 0 === strpos( $text, 'wp:' ) || 0 === strpos( $text, '/wp:' ) || 0 === strpos( $text, '[if' ) ) {
				continue;
			}
			$comments[ md5( $text ) ] = wp_strip_all_tags( $text );
		}
		return array_values( $comments );
	}
}
