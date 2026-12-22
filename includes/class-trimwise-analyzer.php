<?php
/**
 * Analyzer: decides, page by page, whether each asset is used, and turns the
 * results of a scan into proposals.
 *
 * How "used" is decided:
 * - Each script and stylesheet is read from disk and the ids, classes, data
 *   attributes and rare tags it looks for are extracted ("hints").
 * - On a page, an asset is USED if at least one hint exists in the HTML,
 *   UNUSED if it has hints and none exists, UNKNOWN if it has no readable
 *   hints (external file, nothing recognisable).
 * - Anything another used script depends on is used.
 * - A stylesheet is kept when a used script of the same plugin/theme is on the
 *   page (it may style elements that script creates later, e.g. a date picker).
 *
 * The approach is deliberately conservative: a false "used" only costs a
 * missed saving, a false "unused" breaks a page.
 *
 * @package Trimwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Asset usage analyzer.
 */
class Trimwise_Analyzer {

	const USED    = 1;
	const UNUSED  = 0;
	const UNKNOWN = -1;

	/**
	 * Hints needed to call a proposal "high confidence".
	 */
	const MIN_HINTS_HIGH = 3;

	/**
	 * Pages to analyze before trusting a sample that is not the whole set.
	 */
	const MIN_PAGES = 5;

	/**
	 * Largest file Trimwise will read to extract hints (bytes).
	 */
	const MAX_FILE_SIZE = 2097152;

	/**
	 * Tags rare enough to be a useful hint when a script selects them.
	 *
	 * @var string[]
	 */
	private static $rare_tags = array( 'canvas', 'video', 'audio', 'iframe', 'select', 'textarea', 'table', 'svg', 'dialog', 'details', 'template', 'picture', 'progress', 'meter', 'object', 'embed' );

	/**
	 * Evaluate one captured page.
	 *
	 * @param array  $capture Data stored by the collector.
	 * @param string $html    Page HTML.
	 * @return array { scripts: handle => verdict, styles: handle => verdict, catalog: key => info }
	 */
	public static function evaluate_page( array $capture, $html ) {
		$dom     = self::dom_tokens( $html );
		$catalog = array();
		$result  = array();

		// Safety net: if the page could not be read, nothing may be judged unused.
		if ( count( $dom['tags'] ) < 3 || ( ! $dom['classes'] && ! $dom['ids'] ) ) {
			return array( 'error' => __( 'Trimwise could not read the HTML of this page, so it was not analyzed.', 'trimwise' ) );
		}

		foreach ( array( 'scripts' => 'script', 'styles' => 'style' ) as $group => $type ) {
			$result[ $group ] = array();
			foreach ( $capture[ $group ] as $handle => $info ) {
				$owner = self::owner( $info['src'] );
				$hints = self::hints( $type, $info['src'] );
				$path  = self::local_path( $info['src'] );

				$strong = $hints ? self::count_strong_hints( $hints ) : 0;

				$catalog[ $type . ':' . $handle ] = array(
					'src'    => $info['src'],
					'deps'   => $info['deps'],
					'owner'  => $owner,
					'size'   => $path ? (int) filesize( $path ) : 0,
					'hints'  => $hints ? self::count_hints( $hints ) : 0,
					'strong' => $strong,
				);

				$verdict = $hints ? self::match( $hints, $dom ) : self::UNKNOWN;

				// Few clues (typical of minified bundles that build selectors at
				// runtime) and the page contains markup of the same plugin/theme:
				// do not trust the "unused".
				if ( self::UNUSED === $verdict && $strong < self::MIN_HINTS_HIGH && self::owner_present( $owner, $dom ) ) {
					$verdict = self::UNKNOWN;
				}
				$result[ $group ][ $handle ] = $verdict;
			}
		}

		// Dependencies inherit from what depends on them: used → used,
		// unknown → at least unknown (never "unused" under a script we could
		// not judge, e.g. a tracking library required by an analytics script).
		// Repeat until stable.
		foreach ( array( 'scripts', 'styles' ) as $group ) {
			$changed = true;
			while ( $changed ) {
				$changed = false;
				foreach ( $result[ $group ] as $handle => $verdict ) {
					if ( self::UNUSED === $verdict ) {
						continue;
					}
					foreach ( $capture[ $group ][ $handle ]['deps'] as $dep ) {
						if ( ! isset( $result[ $group ][ $dep ] ) ) {
							continue;
						}
						$current = $result[ $group ][ $dep ];
						if ( self::USED === $verdict && self::USED !== $current ) {
							$result[ $group ][ $dep ] = self::USED;
							$changed                  = true;
						} elseif ( self::UNKNOWN === $verdict && self::UNUSED === $current ) {
							$result[ $group ][ $dep ] = self::UNKNOWN;
							$changed                  = true;
						}
					}
				}
			}
		}

		// Owners with a used script on this page keep their stylesheets.
		$owners_in_use = array();
		foreach ( $result['scripts'] as $handle => $verdict ) {
			if ( self::USED === $verdict ) {
				$owners_in_use[ $catalog[ 'script:' . $handle ]['owner'] ] = true;
			}
		}
		foreach ( $result['styles'] as $handle => $verdict ) {
			$owner = $catalog[ 'style:' . $handle ]['owner'];
			if ( self::UNUSED === $verdict && isset( $owners_in_use[ $owner ] ) ) {
				$result['styles'][ $handle ] = self::USED;
			}
		}

		return array(
			'scripts' => $result['scripts'],
			'styles'  => $result['styles'],
			'catalog' => $catalog,
		);
	}

	/**
	 * Build proposals from the stored scan and save them.
	 *
	 * @return array Analysis.
	 */
	public static function analyze() {
		$scan    = Trimwise_Store::get( Trimwise_Store::SCAN );
		$results = isset( $scan['results'] ) ? $scan['results'] : array();
		$catalog = isset( $scan['catalog'] ) ? $scan['catalog'] : array();
		$targets = array();
		foreach ( isset( $scan['targets'] ) ? $scan['targets'] : array() as $target ) {
			$targets[ $target['id'] ] = $target;
		}

		// Who depends on whom, to flag libraries.
		$dependents = array();
		foreach ( $catalog as $key => $info ) {
			list( $type ) = explode( ':', $key, 2 );
			foreach ( $info['deps'] as $dep ) {
				$dependents[ $type . ':' . $dep ] = true;
			}
		}

		// context => type:handle => list of verdicts.
		$matrix   = array();
		$contexts = array();
		$covered  = array();
		foreach ( $results as $target_id => $result ) {
			if ( 'done' !== $result['status'] ) {
				continue;
			}
			$context = $result['context'];
			if ( ! Trimwise_Context::is_valid_key( $context ) ) {
				continue;
			}
			$contexts[ $context ][] = isset( $targets[ $target_id ] ) ? $targets[ $target_id ]['url'] : $result['final_url'];
			$covered[ $context ]    = array_merge(
				isset( $covered[ $context ] ) ? $covered[ $context ] : array(),
				isset( $targets[ $target_id ]['features'] ) ? $targets[ $target_id ]['features'] : array()
			);
			foreach ( array( 'scripts' => 'script', 'styles' => 'style' ) as $group => $type ) {
				foreach ( $result[ $group ] as $handle => $verdict ) {
					$matrix[ $context ][ $type . ':' . $handle ][] = $verdict;
				}
			}
		}

		$partial = array();
		foreach ( $contexts as $context => $urls ) {
			$known               = isset( $scan['coverage'][ $context ] ) ? $scan['coverage'][ $context ] : null;
			$partial[ $context ] = ! self::is_representative( (string) $context, count( array_unique( $urls ) ), $covered[ $context ], $known );
		}

		$proposals = array();
		$doubtful  = array();
		$loaded_in = array();
		foreach ( $matrix as $context => $assets ) {
			$context = (string) $context;
			foreach ( $assets as $key => $verdicts ) {
				$loaded_in[ $key ][ $context ] = true;
				list( $type, $handle ) = explode( ':', $key, 2 );
				$info = isset( $catalog[ $key ] ) ? $catalog[ $key ] : null;
				if ( ! $info || ! self::is_candidate_owner( $info['owner'] ) || ! Trimwise_Rules::is_valid_handle( $handle ) ) {
					continue;
				}
				if ( in_array( self::USED, $verdicts, true ) ) {
					continue;
				}
				if ( in_array( self::UNKNOWN, $verdicts, true ) ) {
					$doubtful[ $key ]['type']       = $type;
					$doubtful[ $key ]['handle']     = $handle;
					$doubtful[ $key ]['owner']      = $info['owner'];
					$doubtful[ $key ]['src']        = $info['src'];
					$doubtful[ $key ]['size']       = $info['size'];
					$doubtful[ $key ]['contexts'][] = $context;
					continue;
				}
				$is_library  = isset( $dependents[ $key ] );
				$strong      = isset( $info['strong'] ) ? $info['strong'] : 0;
				$confidence  = ( $strong >= self::MIN_HINTS_HIGH && ! $is_library && ! $partial[ $context ] ) ? 'high' : 'medium';
				$proposals[] = array(
					'id'            => Trimwise_Rules::rule_id( $type, $handle, $context ),
					'type'          => $type,
					'handle'        => $handle,
					'context'       => $context,
					'context_label' => Trimwise_Context::label( $context ),
					'owner'         => $info['owner'],
					'src'           => $info['src'],
					'size'          => $info['size'],
					'samples'       => count( $verdicts ),
					'hints'         => $info['hints'],
					'library'       => $is_library,
					'partial'       => $partial[ $context ],
					'confidence'    => $confidence,
				);
			}
		}

		// Mark assets that can go on every kind of page where they load.
		$candidate_contexts = array();
		foreach ( $proposals as $proposal ) {
			$candidate_contexts[ $proposal['type'] . ':' . $proposal['handle'] ][ $proposal['context'] ] = true;
		}
		foreach ( $proposals as &$proposal ) {
			$key                     = $proposal['type'] . ':' . $proposal['handle'];
			$proposal['everywhere'] = count( $candidate_contexts[ $key ] ) === count( $loaded_in[ $key ] );
		}
		unset( $proposal );

		usort(
			$proposals,
			static function ( $a, $b ) {
				return array( $a['context'], $b['size'] ) <=> array( $b['context'], $a['size'] );
			}
		);

		$context_list = array();
		foreach ( $contexts as $key => $urls ) {
			$context_list[ $key ] = array(
				'label'   => Trimwise_Context::label( $key ),
				'urls'    => array_values( array_unique( $urls ) ),
				'partial' => $partial[ $key ],
			);
		}
		ksort( $context_list );

		$analysis = array(
			'generated'   => time(),
			'environment' => isset( $scan['environment'] ) ? $scan['environment'] : array(),
			'contexts'  => $context_list,
			'proposals' => $proposals,
			'doubtful'  => array_values( $doubtful ),
			'errors'    => array_values(
				array_filter(
					array_map(
						static function ( $id, $result ) use ( $targets ) {
							return 'error' === $result['status'] ? array(
								'url'   => isset( $targets[ $id ] ) ? $targets[ $id ]['url'] : '',
								'error' => $result['error'],
							) : null;
						},
						array_keys( $results ),
						$results
					)
				)
			),
		);
		Trimwise_Store::set( Trimwise_Store::ANALYSIS, $analysis );
		return $analysis;
	}

	/**
	 * Whether the analyzed pages are enough to speak for all the pages of
	 * their kind.
	 *
	 * @param string     $context  Context key.
	 * @param int        $pages    Pages analyzed.
	 * @param string[]   $features Content features those pages have.
	 * @param array|null $known    What the scanner knows of that kind: { total, complete, features }.
	 * @return bool
	 */
	public static function is_representative( $context, $pages, array $features, $known ) {
		if ( 0 !== strpos( $context, 'singular:' ) && 0 !== strpos( $context, 'archive:tax:' ) ) {
			return true; // One page speaks for all: front page, search, 404...
		}
		if ( ! $known || ! $known['complete'] ) {
			return false;
		}
		return $pages >= $known['total'] || ( $pages >= self::MIN_PAGES && ! array_diff( $known['features'], $features ) );
	}

	/**
	 * Whether assets of this owner may ever be proposed.
	 *
	 * @param string $owner Owner key.
	 * @return bool
	 */
	public static function is_candidate_owner( $owner ) {
		return 0 === strpos( $owner, 'plugin:' ) || 0 === strpos( $owner, 'theme:' ) || 0 === strpos( $owner, 'uploads' );
	}

	/**
	 * Who ships a file, from its URL.
	 *
	 * @param string $src Asset URL.
	 * @return string core | inline | external:host | plugin:slug | theme:slug | uploads[:dir]
	 */
	public static function owner( $src ) {
		if ( '' === $src ) {
			return 'inline';
		}
		$path = self::local_path( $src );
		if ( ! $path ) {
			$host = wp_parse_url( $src, PHP_URL_HOST );
			return 'external:' . ( $host ? $host : 'unknown' );
		}
		$path = wp_normalize_path( $path );
		$map  = array(
			'plugin:' => wp_normalize_path( WP_PLUGIN_DIR ) . '/',
			'mu:'     => wp_normalize_path( WPMU_PLUGIN_DIR ) . '/',
			'theme:'  => wp_normalize_path( get_theme_root() ) . '/',
		);
		foreach ( $map as $prefix => $dir ) {
			if ( 0 === strpos( $path, $dir ) ) {
				$slug = strtok( substr( $path, strlen( $dir ) ), '/' );
				if ( 'plugin:' === $prefix && 'trimwise' === $slug ) {
					return 'self';
				}
				return 'mu:' === $prefix ? 'mu' : $prefix . $slug;
			}
		}
		$uploads = wp_get_upload_dir();
		$updir   = wp_normalize_path( $uploads['basedir'] ) . '/';
		if ( 0 === strpos( $path, $updir ) ) {
			// Generated files, e.g. uploads/elementor/css/post-12.css.
			$dir = strtok( substr( $path, strlen( $updir ) ), '/' );
			if ( $dir && is_dir( WP_PLUGIN_DIR . '/' . $dir ) ) {
				return 'plugin:' . $dir;
			}
			return 'uploads';
		}
		return 'core';
	}

	/**
	 * Map an asset URL to a file on disk, if it is local.
	 *
	 * @param string $src Asset URL.
	 * @return string|null
	 */
	public static function local_path( $src ) {
		if ( '' === $src ) {
			return null;
		}
		$src = strtok( $src, '?#' );
		if ( 0 === strpos( $src, '//' ) ) {
			$src = ( is_ssl() ? 'https:' : 'http:' ) . $src;
		}
		$bases = array(
			content_url()  => WP_CONTENT_DIR,
			includes_url() => ABSPATH . WPINC . '/',
			site_url( '/' ) => ABSPATH,
		);
		foreach ( $bases as $url => $dir ) {
			$url_no_scheme = preg_replace( '#^https?:#', '', $url );
			$src_no_scheme = preg_replace( '#^https?:#', '', $src );
			if ( 0 === strpos( $src_no_scheme, $url_no_scheme ) ) {
				$relative = ltrim( substr( $src_no_scheme, strlen( $url_no_scheme ) ), '/' );
				if ( false !== strpos( $relative, '..' ) ) {
					return null;
				}
				$path = trailingslashit( $dir ) . rawurldecode( $relative );
				return is_file( $path ) ? $path : null;
			}
		}
		return null;
	}

	/**
	 * Hints of a file, cached for a day per file version.
	 *
	 * @param string $type script|style.
	 * @param string $src  Asset URL.
	 * @return array|null { ids, classes, attrs, tags } or null when unreadable.
	 */
	public static function hints( $type, $src ) {
		$path = self::local_path( $src );
		if ( ! $path ) {
			return null;
		}
		$size = filesize( $path );
		if ( ! $size || $size > self::MAX_FILE_SIZE ) {
			return null;
		}
		$cache_key = 'trimwise_h_' . md5( $type . '|' . $path . '|' . filemtime( $path ) . '|' . $size );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached ? $cached : null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file, already validated.
		$code  = (string) file_get_contents( $path );
		$hints = 'script' === $type ? self::script_hints( $code ) : self::style_hints( $code );
		$hints = self::count_hints( $hints ) ? $hints : array();

		set_transient( $cache_key, $hints, DAY_IN_SECONDS );
		return $hints ? $hints : null;
	}

	/**
	 * Extract what a script looks for in the page.
	 *
	 * @param string $code JavaScript.
	 * @return array
	 */
	public static function script_hints( $code ) {
		$hints = array(
			'ids'     => array(),
			'classes' => array(),
			'attrs'   => array(),
			'tags'    => array(),
		);

		if ( preg_match_all( '/getElementById\(\s*[\'"]([A-Za-z][\w:-]*)[\'"]/', $code, $m ) ) {
			$hints['ids'] = array_merge( $hints['ids'], $m[1] );
		}
		if ( preg_match_all( '/(?:getElementsByClassName|classList\.contains|hasClass)\(\s*[\'"]([A-Za-z_][\w-]*)[\'"]/', $code, $m ) ) {
			$hints['classes'] = array_merge( $hints['classes'], $m[1] );
		}
		if ( preg_match_all( '/getElementsByTagName\(\s*[\'"]([a-z]+)[\'"]/i', $code, $m ) ) {
			$hints['tags'] = array_merge( $hints['tags'], array_map( 'strtolower', $m[1] ) );
		}

		// Any string literal that looks like a CSS selector: query calls, jQuery, constants...
		if ( preg_match_all( '/[\'"]((?:[a-z]+)?[.#\[][^\'"\n]{1,200})[\'"]/i', $code, $m ) ) {
			foreach ( $m[1] as $selector ) {
				if ( '<' === $selector[0] || preg_match( '/\.(js|css|png|jpe?g|gif|svg|webp|php|html?)$/i', $selector ) ) {
					continue;
				}
				self::add_selector_tokens( $selector, $hints, true );
			}
		}

		return self::unique_hints( $hints );
	}

	/**
	 * Extract the selectors a stylesheet targets.
	 *
	 * @param string $code CSS.
	 * @return array
	 */
	public static function style_hints( $code ) {
		$hints = array(
			'ids'     => array(),
			'classes' => array(),
			'attrs'   => array(),
			'tags'    => array(),
		);
		$code = preg_replace( '#/\*.*?\*/#s', '', $code );
		// Drop declaration blocks (repeat for nested at-rules) so only selectors remain.
		$previous = null;
		$guard    = 0;
		while ( $previous !== $code && $guard++ < 10 ) {
			$previous = $code;
			$code     = preg_replace( '/\{[^{}]*\}/', ',', $code );
		}
		$code = preg_replace( '/@[a-z-]+[^,{;]*/i', ',', $code );
		self::add_selector_tokens( $code, $hints, false );
		return self::unique_hints( $hints );
	}

	/**
	 * Add the ids/classes/attributes/tags found in a selector string.
	 *
	 * @param string $selector  Selector text.
	 * @param array  $hints     Hints, by reference.
	 * @param bool   $with_tags Whether to collect rare tag names too.
	 */
	private static function add_selector_tokens( $selector, array &$hints, $with_tags ) {
		if ( preg_match_all( '/#(-?[A-Za-z_][\w-]*)/', $selector, $m ) ) {
			$hints['ids'] = array_merge( $hints['ids'], $m[1] );
		}
		if ( preg_match_all( '/\.(-?[A-Za-z_][\w-]*)/', $selector, $m ) ) {
			$hints['classes'] = array_merge( $hints['classes'], $m[1] );
		}
		if ( preg_match_all( '/\[\s*([a-z][\w-]*)/i', $selector, $m ) ) {
			foreach ( $m[1] as $attr ) {
				$attr = strtolower( $attr );
				if ( 0 === strpos( $attr, 'data-' ) || 0 === strpos( $attr, 'aria-' ) ) {
					$hints['attrs'][] = $attr;
				}
			}
		}
		if ( $with_tags && preg_match_all( '/(?:^|[\s,>+~])([a-z]+)(?=$|[\s,.#\[:>+~])/i', $selector, $m ) ) {
			foreach ( $m[1] as $tag ) {
				$tag = strtolower( $tag );
				if ( in_array( $tag, self::$rare_tags, true ) ) {
					$hints['tags'][] = $tag;
				}
			}
		}
	}

	/**
	 * Deduplicate and cap hint lists.
	 *
	 * @param array $hints Hints.
	 * @return array
	 */
	private static function unique_hints( array $hints ) {
		foreach ( $hints as $kind => $list ) {
			$hints[ $kind ] = array_slice( array_values( array_unique( $list ) ), 0, 5000 );
		}
		return $hints;
	}

	/**
	 * Total number of hints.
	 *
	 * @param array $hints Hints.
	 * @return int
	 */
	public static function count_hints( array $hints ) {
		$total = 0;
		foreach ( $hints as $list ) {
			$total += count( $list );
		}
		return $total;
	}

	/**
	 * Number of id, class and attribute hints (tags are weak evidence).
	 *
	 * @param array $hints Hints.
	 * @return int
	 */
	public static function count_strong_hints( array $hints ) {
		return count( $hints['ids'] ) + count( $hints['classes'] ) + count( $hints['attrs'] );
	}

	/**
	 * Whether the page has markup that looks like it comes from an owner
	 * (a class, id or attribute containing its slug).
	 *
	 * @param string $owner Owner key.
	 * @param array  $dom   Page tokens.
	 * @return bool
	 */
	public static function owner_present( $owner, array $dom ) {
		if ( ! preg_match( '/^(?:plugin|theme):(.+)$/', $owner, $m ) ) {
			return false;
		}
		$needles = array( strtolower( $m[1] ) );
		$first   = strtok( $needles[0], '-_' );
		if ( $first && strlen( $first ) >= 5 && $first !== $needles[0] ) {
			$needles[] = $first;
		}
		foreach ( array( 'classes', 'ids', 'attrs' ) as $kind ) {
			foreach ( $dom[ $kind ] as $token => $unused ) {
				$token = strtolower( (string) $token );
				foreach ( $needles as $needle ) {
					if ( false !== strpos( $token, $needle ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * Ids, classes, data/aria attributes and tags present in an HTML document.
	 *
	 * @param string $html HTML.
	 * @return array Sets (value => true).
	 */
	public static function dom_tokens( $html ) {
		$dom = array(
			'ids'     => array(),
			'classes' => array(),
			'attrs'   => array(),
			'tags'    => array(),
		);
		$html = self::strip_asset_tags( $html );

		// Minified HTML drops the quotes (class=menu) and the space after a quoted
		// value (href="/"class=menu), so both forms are read.
		if ( preg_match_all( '/(?<=[\s"\'\/])(id|class)\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/i', $html, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $attribute ) {
				$kind = 'id' === strtolower( $attribute[1] ) ? 'ids' : 'classes';
				foreach ( preg_split( '/\s+/', trim( $attribute[2] ) ) as $token ) {
					if ( '' !== $token ) {
						$dom[ $kind ][ $token ] = true;
					}
				}
			}
		}
		if ( preg_match_all( '/(?<=[\s"\'])((?:data|aria)-[a-z0-9_-]+)(?=[\s=>\/])/i', $html, $m ) ) {
			$dom['attrs'] = array_fill_keys( array_map( 'strtolower', $m[1] ), true );
		}
		if ( preg_match_all( '/<([a-z][a-z0-9-]*)/i', $html, $m ) ) {
			$dom['tags'] = array_fill_keys( array_map( 'strtolower', $m[1] ), true );
		}
		return $dom;
	}

	/**
	 * Remove <script>, <style> and <link> tags: the asset tags themselves are
	 * not page content. Client-side templates (<script type="text/template">)
	 * are kept, their markup is content.
	 *
	 * Done with plain string search, not a regex over the whole document:
	 * on large pages (1 MB+ of inline JSON) PCRE hits its backtrack limit and
	 * returns null, which would make every asset look unused.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function strip_asset_tags( $html ) {
		foreach ( array( 'script', 'style' ) as $tag ) {
			$out    = '';
			$offset = 0;
			$open   = '<' . $tag;
			$close  = '</' . $tag;
			while ( false !== ( $start = stripos( $html, $open, $offset ) ) ) {
				$next_char = substr( $html, $start + strlen( $open ), 1 );
				if ( '' !== $next_char && ! preg_match( '/[\s>\/]/', $next_char ) ) {
					// e.g. <scripts> or <styled-x>: not our tag.
					$out   .= substr( $html, $offset, $start + 1 - $offset );
					$offset = $start + 1;
					continue;
				}
				$tag_end = strpos( $html, '>', $start );
				$end     = false === $tag_end ? false : stripos( $html, $close, $tag_end );
				if ( false === $end ) {
					break;
				}
				$end_close = strpos( $html, '>', $end );
				$end_close = false === $end_close ? strlen( $html ) : $end_close + 1;

				$out .= substr( $html, $offset, $start - $offset );
				if ( 'script' === $tag ) {
					$attributes = substr( $html, $start, $tag_end - $start );
					if ( preg_match( '/type\s*=\s*["\']?[^"\'>]*(template|html)/i', $attributes ) ) {
						$out .= substr( $html, $start, $end_close - $start );
					}
				}
				$offset = $end_close;
			}
			$html = $out . substr( $html, $offset );
		}
		$without_links = preg_replace( '#<link\b[^>]*>#i', '', $html );
		return null === $without_links ? $html : $without_links;
	}

	/**
	 * Whether any hint is present in the page.
	 *
	 * @param array $hints Hints of the asset.
	 * @param array $dom   Tokens of the page.
	 * @return int USED or UNUSED.
	 */
	public static function match( array $hints, array $dom ) {
		foreach ( $hints as $kind => $list ) {
			foreach ( $list as $token ) {
				if ( isset( $dom[ $kind ][ $token ] ) ) {
					return self::USED;
				}
			}
		}
		return self::UNUSED;
	}
}
