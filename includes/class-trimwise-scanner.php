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
	 * Maximum number of entries of a post type whose content is looked at to
	 * choose the sample (they are read from the database, not requested).
	 */
	const MAX_INSPECTED = 1000;

	/**
	 * Entries sampled per kind of page to cover different content.
	 */
	const MAX_VARIED = 20;

	/**
	 * Terms sampled per taxonomy.
	 */
	const TERMS = 3;

	/**
	 * Start a new scan: new token, fresh target list, previous results dropped.
	 *
	 * @return array Scan summary.
	 */
	public static function start() {
		$plan = self::plan();
		$scan = array(
			'token'         => wp_generate_password( 32, false ),
			'token_expires' => time() + 3 * HOUR_IN_SECONDS,
			'started'       => time(),
			'environment'   => Trimwise_Changes::environment(),
			'targets'       => $plan['targets'],
			'coverage'      => $plan['coverage'],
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
	 * @return array[] List of { id, url, label, features }.
	 */
	public static function build_targets() {
		$plan = self::plan();
		return $plan['targets'];
	}

	/**
	 * Choose the sample and note down how much of the site it represents.
	 *
	 * Single kinds of page (archives, search, 404...) go first, so a site with
	 * many entries never leaves them out. The rest of the places are shared
	 * among the kinds of entry.
	 *
	 * @return array { targets: array[], coverage: context => { total, complete, features } }
	 */
	private static function plan() {
		$urls     = array();
		$features = array();
		$coverage = array();
		$queues   = array();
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
			$by_template = 'page' === $post_type->name || $post_type->hierarchical;
			foreach ( self::inspect( $post_type->name, $by_template ) as $context => $group ) {
				$all = array();
				foreach ( $group['items'] as $item ) {
					$all += $item;
				}
				$coverage[ $context ] = array(
					'total'    => count( $group['items'] ),
					'complete' => $group['complete'],
					'features' => array_keys( $all ),
				);
				// Pages differ a lot from each other: sample more of them.
				foreach ( self::choose( $group['items'], $by_template ? 25 : 8 ) as $id ) {
					$queues[ $context ][ $id ] = array_keys( $group['items'][ $id ] );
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
					'number'     => self::TERMS,
					'orderby'    => 'count',
					'order'      => 'DESC',
					'hide_empty' => true,
				)
			);
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			$coverage[ 'archive:tax:' . $taxonomy->name ] = array(
				'total'    => count( $terms ),
				'complete' => true,
				'features' => array(),
			);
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

		// One of each kind of entry in turn, until there are no places left.
		while ( $queues && count( $urls ) < self::MAX_TARGETS ) {
			foreach ( array_keys( $queues ) as $context ) {
				$id  = key( $queues[ $context ] );
				$url = get_permalink( $id );
				$add( $url, get_the_title( $id ) );
				$features[ $url ] = $queues[ $context ][ $id ];
				unset( $queues[ $context ][ $id ] );
				if ( ! $queues[ $context ] ) {
					unset( $queues[ $context ] );
				}
			}
		}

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
				'id'       => 't' . $index++,
				'url'      => esc_url_raw( $url ),
				'label'    => wp_strip_all_tags( (string) $label ),
				'features' => isset( $features[ $url ] ) ? $features[ $url ] : array(),
			);
		}
		return array(
			'targets'  => $targets,
			'coverage' => $coverage,
		);
	}

	/**
	 * Look at the published entries of a post type and note what each one is
	 * made of: blocks, shortcodes, Elementor widgets, comment form...
	 *
	 * @param string $post_type   Post type.
	 * @param bool   $by_template Whether each template is a different kind of page.
	 * @return array Context => { items: post id => features (as keys), complete: bool }.
	 */
	private static function inspect( $post_type, $by_template ) {
		global $wpdb;

		// These pages are other kinds of page (front page, blog, shop archive).
		$special = array_filter(
			array(
				'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0,
				'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_for_posts' ) : 0,
				function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0,
			),
			static function ( $id ) {
				return $id > 0;
			}
		);

		$groups   = array();
		$seen     = 0;
		$page     = 0;
		$per_page = 100;
		do {
			$posts = get_posts(
				array(
					'post_type'              => $post_type,
					'post_status'            => 'publish',
					'posts_per_page'         => $per_page,
					'offset'                 => $per_page * $page++,
					'orderby'                => array(
						'date' => 'DESC',
						'ID'   => 'DESC',
					),
					'no_found_rows'          => true,
					'cache_results'          => false,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			if ( ! $posts ) {
				break;
			}
			$seen += count( $posts );
			$ids   = array_map( 'intval', wp_list_pluck( $posts, 'ID' ) );

			$meta = array();
			// Only two keys: loading all the metadata of hundreds of entries would take too much memory.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %d per id.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ( '_wp_page_template', '_elementor_data' ) AND post_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
					$ids
				)
			);
			// phpcs:enable
			foreach ( $rows as $row ) {
				$meta[ (int) $row->post_id ][ $row->meta_key ] = (string) $row->meta_value;
			}

			$product_types = array();
			if ( 'product' === $post_type && taxonomy_exists( 'product_type' ) ) {
				$terms = wp_get_object_terms( $ids, 'product_type', array( 'fields' => 'all_with_object_id' ) );
				foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
					$product_types[ (int) $term->object_id ] = $term->slug;
				}
			}

			foreach ( $posts as $post ) {
				if ( in_array( (int) $post->ID, $special, true ) ) {
					continue;
				}
				$own     = isset( $meta[ $post->ID ] ) ? $meta[ $post->ID ] : array();
				$context = 'singular:' . $post_type;
				if ( $by_template ) {
					$template = isset( $own['_wp_page_template'] ) ? $own['_wp_page_template'] : '';
					$context .= ':' . ( '' === $template ? 'default' : $template );
				}
				$found = self::features( $post, isset( $own['_elementor_data'] ) ? $own['_elementor_data'] : '' );
				if ( isset( $product_types[ $post->ID ] ) ) {
					$found[] = 'product:' . $product_types[ $post->ID ];
				}
				$groups[ $context ]['items'][ $post->ID ] = array_fill_keys( $found, true );
			}
		} while ( count( $posts ) === $per_page && $seen < self::MAX_INSPECTED );

		$counts = wp_count_posts( $post_type );
		$total  = isset( $counts->publish ) ? (int) $counts->publish : 0;
		foreach ( array_keys( $groups ) as $context ) {
			$groups[ $context ]['complete'] = $seen >= $total;
		}
		return $groups;
	}

	/**
	 * What an entry is made of, as far as its content tells.
	 *
	 * @param WP_Post $post      Entry.
	 * @param string  $elementor Elementor data (JSON), if any.
	 * @return string[]
	 */
	private static function features( $post, $elementor ) {
		$features = array();
		$content  = (string) $post->post_content;

		if ( preg_match_all( '/<!--\s+wp:([a-z][a-z0-9_-]*(?:\/[a-z][a-z0-9_-]*)?)(?:\s+\{"ref":(\d+))?/', $content, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $block ) {
				$features[] = 'block:' . $block[1] . ( isset( $block[2] ) ? ':' . $block[2] : '' );
			}
		}
		foreach ( array( $content, $elementor ) as $text ) {
			if ( preg_match_all( '/\[([a-zA-Z][\w-]*)/', $text, $m ) ) {
				foreach ( array_unique( $m[1] ) as $tag ) {
					if ( shortcode_exists( $tag ) ) {
						$features[] = 'shortcode:' . $tag;
					}
				}
			}
		}
		if ( '' !== $elementor && preg_match_all( '/"widgetType":"([^"]+)"/', $elementor, $m ) ) {
			foreach ( array_unique( $m[1] ) as $widget ) {
				$features[] = 'elementor:' . $widget;
			}
		}
		if ( 'open' === $post->comment_status && post_type_supports( $post->post_type, 'comments' ) ) {
			$features[] = 'comments';
		}

		/**
		 * Filters what an entry is made of. Trimwise samples entries until every
		 * feature is covered: add here what your entries load from custom fields.
		 *
		 * @param string[] $features Features, e.g. "shortcode:gallery".
		 * @param WP_Post  $post     Entry.
		 */
		$features = apply_filters( 'trimwise_entry_features', $features, $post );
		return array_values( array_unique( array_map( 'strval', (array) $features ) ) );
	}

	/**
	 * Choose the entries that cover the most different content, and then the
	 * most recent ones up to a minimum.
	 *
	 * @param array $items Post id => features (as keys), newest first.
	 * @param int   $fill  Entries to reach if there are enough.
	 * @return int[] Post ids, the most useful first.
	 */
	private static function choose( array $items, $fill ) {
		$chosen  = array();
		$pending = array();
		foreach ( $items as $features ) {
			$pending += $features;
		}
		while ( $pending && count( $chosen ) < self::MAX_VARIED ) {
			$best  = 0;
			$score = 0;
			foreach ( $items as $id => $features ) {
				$new = count( array_intersect_key( $features, $pending ) );
				if ( $new > $score ) {
					$best  = $id;
					$score = $new;
				}
			}
			$chosen[] = $best;
			$pending  = array_diff_key( $pending, $items[ $best ] );
		}
		foreach ( array_keys( $items ) as $id ) {
			if ( count( $chosen ) >= $fill ) {
				break;
			}
			if ( ! in_array( $id, $chosen, true ) ) {
				$chosen[] = $id;
			}
		}
		return $chosen;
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
	 * Request a page of the site as an anonymous visitor.
	 *
	 * @param string $url  URL.
	 * @param array  $args Query args for the collector.
	 * @return array|WP_Error Response.
	 */
	public static function request( $url, array $args ) {
		return wp_remote_get(
			add_query_arg( $args, $url ),
			array(
				'timeout'     => 30,
				'redirection' => 3,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter for loopback requests.
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
				'user-agent'  => 'Trimwise/' . TRIMWISE_VERSION . '; ' . home_url( '/' ),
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
		$response = self::request(
			$target['url'],
			array(
				Trimwise_Collector::QUERY_VAR  => $scan['token'],
				Trimwise_Collector::TARGET_VAR => $target['id'],
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'error',
				'error'  => $response->get_error_message(),
			);
		}

		$capture = Trimwise_Collector::take( $scan['token'], $target['id'] );
		if ( ! $capture ) {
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
