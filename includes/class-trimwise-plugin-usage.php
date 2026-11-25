<?php
/**
 * Plugin usage: for each active plugin, looks for traces that the site uses it:
 * - content: its shortcodes, blocks, classic widgets and Elementor widgets;
 * - data: its own database tables with rows and its post/term/user meta
 *   (attributed by finding the table or meta key name in the plugin's code);
 * - front end: its files used by sampled pages, its HTML comments;
 * - dependencies: other active plugins that declare they require it.
 *
 * It reports evidence, never "unused": a plugin without traces may still be
 * needed (admin tools, settings, background tasks...).
 *
 * @package Trimwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plugin usage report.
 */
class Trimwise_Plugin_Usage {

	/**
	 * Seconds one call may spend reading plugin code before returning a
	 * partial report (the caller calls again; finished plugins are cached).
	 */
	const TIME_BUDGET = 15;

	/**
	 * Largest amount of PHP code read per plugin (bytes).
	 */
	const MAX_CODE_BYTES = 41943040;

	/**
	 * Generic meta prefixes that say nothing about a plugin.
	 *
	 * @var string[]
	 */
	private static $generic_prefixes = array( '_wp_', '_edit_', '_thumbnail_', '_menu_item_', '_oembed_', '_encloseme', '_pingme', '_customize_', '_transient_', '_site_transient_' );

	/**
	 * Build the report.
	 *
	 * @return array { complete: bool, plugins: array[] }
	 */
	public static function report() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all     = get_plugins();
		$active  = (array) get_option( 'active_plugins', array() );
		$plugins = array();
		foreach ( $active as $file ) {
			$slug = dirname( $file );
			if ( '.' === $slug || 'trimwise' === $slug || ! isset( $all[ $file ] ) ) {
				continue;
			}
			$plugins[ $slug ] = array(
				'slug'        => $slug,
				'file'        => $file,
				'name'        => $all[ $file ]['Name'],
				'version'     => $all[ $file ]['Version'],
				'shortcodes'  => array(),
				'blocks'      => array(),
				'widgets'     => array(),
				'elementor'   => array(),
				'data'        => array(),
				'signatures'  => array(),
				'required_by' => array(),
				'pending'     => false,
				'frontend'    => array(
					'assets' => 0,
					'used'   => 0,
				),
			);
		}

		self::collect_shortcodes( $plugins );
		self::collect_blocks( $plugins );
		self::collect_widgets( $plugins );
		self::collect_elementor_widgets( $plugins );
		self::collect_frontend_assets( $plugins );
		self::collect_signatures( $plugins );
		self::collect_required_by( $plugins, $all );
		self::collect_options( $plugins );
		self::collect_payment_gateways( $plugins );
		$complete = self::collect_data( $plugins, microtime( true ) + self::TIME_BUDGET );

		foreach ( $plugins as &$plugin ) {
			$plugin['in_use']  = self::any_used( $plugin );
			$plugin['verdict'] = $plugin['in_use'] ? 'in_use' : ( $plugin['pending'] ? 'pending' : 'no_evidence' );
		}
		unset( $plugin );

		$order = array(
			'no_evidence' => 0,
			'pending'     => 1,
			'in_use'      => 2,
		);
		uasort(
			$plugins,
			static function ( $a, $b ) use ( $order ) {
				return array( $order[ $a['verdict'] ], $a['name'] ) <=> array( $order[ $b['verdict'] ], $b['name'] );
			}
		);
		return array(
			'complete' => $complete,
			'plugins'  => array_values( $plugins ),
		);
	}

	/**
	 * Whether any trace of a plugin shows usage.
	 *
	 * @param array $plugin Plugin entry.
	 * @return bool
	 */
	private static function any_used( array $plugin ) {
		if ( $plugin['frontend']['used'] > 0 || $plugin['signatures'] || $plugin['required_by'] ) {
			return true;
		}
		foreach ( array( 'shortcodes', 'blocks', 'widgets', 'elementor', 'data' ) as $kind ) {
			foreach ( $plugin[ $kind ] as $item ) {
				if ( $item['uses'] > 0 ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Plugin slug that defines a callable, via reflection.
	 *
	 * @param mixed $callable Callable or class name.
	 * @return string|null
	 */
	private static function slug_of( $callable ) {
		try {
			if ( is_string( $callable ) && class_exists( $callable, false ) ) {
				$file = ( new ReflectionClass( $callable ) )->getFileName();
			} elseif ( is_string( $callable ) && false !== strpos( $callable, '::' ) ) {
				$file = ( new ReflectionMethod( $callable ) )->getFileName();
			} elseif ( is_string( $callable ) && function_exists( $callable ) ) {
				$file = ( new ReflectionFunction( $callable ) )->getFileName();
			} elseif ( is_array( $callable ) && 2 === count( $callable ) ) {
				$file = ( new ReflectionMethod( $callable[0], $callable[1] ) )->getFileName();
			} elseif ( $callable instanceof Closure ) {
				$file = ( new ReflectionFunction( $callable ) )->getFileName();
			} elseif ( is_object( $callable ) ) {
				$file = ( new ReflectionClass( $callable ) )->getFileName();
			} else {
				return null;
			}
		} catch ( ReflectionException $e ) {
			return null;
		}
		return $file ? self::slug_of_file( $file ) : null;
	}

	/**
	 * Plugin slug from a file path.
	 *
	 * @param string $file Path.
	 * @return string|null
	 */
	private static function slug_of_file( $file ) {
		$file = wp_normalize_path( $file );
		$dir  = wp_normalize_path( WP_PLUGIN_DIR ) . '/';
		if ( 0 !== strpos( $file, $dir ) ) {
			return null;
		}
		return strtok( substr( $file, strlen( $dir ) ), '/' );
	}

	/**
	 * Count published content containing a string (post content and Elementor data).
	 *
	 * @param string $needle Text to look for.
	 * @param bool   $meta   Also look in Elementor data.
	 * @return int
	 */
	private static function count_content( $needle, $meta = true ) {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $needle ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off report.
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status IN ('publish','private','future') AND post_type NOT IN ('revision','attachment') AND post_content LIKE %s", $like ) );
		if ( $meta ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$count += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_elementor_data' AND p.post_status IN ('publish','private','future') AND pm.meta_value LIKE %s", $like ) );
		}
		return $count;
	}

	/**
	 * Shortcodes.
	 *
	 * @param array $plugins Plugins, by reference.
	 */
	private static function collect_shortcodes( array &$plugins ) {
		global $shortcode_tags;
		foreach ( (array) $shortcode_tags as $tag => $callback ) {
			$slug = self::slug_of( $callback );
			if ( ! $slug || ! isset( $plugins[ $slug ] ) ) {
				continue;
			}
			$uses = self::count_content( '[' . $tag . ' ' ) + self::count_content( '[' . $tag . ']' );
			// Text widgets may hold shortcodes too.
			$uses += self::count_options( '[' . $tag );

			$plugins[ $slug ]['shortcodes'][] = array(
				'name' => '[' . $tag . ']',
				'uses' => $uses,
			);
		}
	}

	/**
	 * Widget options containing a string.
	 *
	 * @param string $needle Text.
	 * @return int
	 */
	private static function count_options( $needle ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value LIKE %s", $wpdb->esc_like( 'widget_' ) . '%', '%' . $wpdb->esc_like( $needle ) . '%' ) );
	}

	/**
	 * Blocks: namespaces declared in the plugin's block.json files.
	 *
	 * @param array $plugins Plugins, by reference.
	 */
	private static function collect_blocks( array &$plugins ) {
		$registry = WP_Block_Type_Registry::get_instance()->get_all_registered();
		foreach ( $plugins as $slug => &$plugin ) {
			$names = self::block_names_in_dir( WP_PLUGIN_DIR . '/' . $slug );
			foreach ( $names as $name ) {
				if ( ! isset( $registry[ $name ] ) ) {
					continue;
				}
				// Serialized blocks drop the "core/" prefix only for core blocks, so the full name is stored.
				$plugin['blocks'][] = array(
					'name' => $name,
					'uses' => self::count_content( '<!-- wp:' . $name . ' ', false ) + self::count_content( '<!-- wp:' . $name . ' -->', false ) + self::count_options( '<!-- wp:' . $name ),
				);
			}
		}
		unset( $plugin );
	}

	/**
	 * Block names declared in block.json files under a directory.
	 *
	 * @param string $dir Plugin directory.
	 * @return string[]
	 */
	private static function block_names_in_dir( $dir ) {
		$names = array();
		if ( ! is_dir( $dir ) ) {
			return $names;
		}
		$iterator = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				static function ( $file ) {
					return ! ( $file->isDir() && in_array( $file->getFilename(), array( 'node_modules', 'vendor', 'tests', '.git' ), true ) );
				}
			)
		);
		$iterator->setMaxDepth( 5 );
		$checked = 0;
		foreach ( $iterator as $file ) {
			if ( 'block.json' !== $file->getFilename() ) {
				continue;
			}
			if ( ++$checked > 300 ) {
				break;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
			$json = json_decode( (string) file_get_contents( $file->getPathname() ), true );
			if ( ! empty( $json['name'] ) && is_string( $json['name'] ) ) {
				$names[ $json['name'] ] = true;
			}
		}
		return array_keys( $names );
	}

	/**
	 * Classic widgets placed in sidebars.
	 *
	 * @param array $plugins Plugins, by reference.
	 */
	private static function collect_widgets( array &$plugins ) {
		global $wp_widget_factory;
		if ( empty( $wp_widget_factory->widgets ) ) {
			return;
		}
		$placed = array();
		foreach ( (array) get_option( 'sidebars_widgets', array() ) as $sidebar => $widgets ) {
			if ( 'wp_inactive_widgets' === $sidebar || ! is_array( $widgets ) ) {
				continue;
			}
			foreach ( $widgets as $widget_id ) {
				$base            = preg_replace( '/-\d+$/', '', $widget_id );
				$placed[ $base ] = isset( $placed[ $base ] ) ? $placed[ $base ] + 1 : 1;
			}
		}
		foreach ( $wp_widget_factory->widgets as $widget ) {
			$slug = self::slug_of( $widget );
			if ( ! $slug || ! isset( $plugins[ $slug ] ) ) {
				continue;
			}
			$plugins[ $slug ]['widgets'][] = array(
				'name' => $widget->name,
				'uses' => isset( $placed[ $widget->id_base ] ) ? $placed[ $widget->id_base ] : 0,
			);
		}
	}

	/**
	 * Elementor widgets provided by other plugins.
	 *
	 * @param array $plugins Plugins, by reference.
	 */
	private static function collect_elementor_widgets( array &$plugins ) {
		if ( ! class_exists( '\Elementor\Plugin' ) || ! did_action( 'elementor/loaded' ) ) {
			return;
		}
		$elementor = \Elementor\Plugin::instance();
		if ( empty( $elementor->widgets_manager ) ) {
			return;
		}
		if ( isset( $plugins['elementor'] ) ) {
			$plugins['elementor']['elementor'][] = array(
				'name' => __( 'Content built with Elementor', 'trimwise' ),
				'uses' => self::count_elementor_documents(),
			);
		}
		foreach ( (array) $elementor->widgets_manager->get_widget_types() as $name => $widget ) {
			$slug = self::slug_of( $widget );
			if ( ! $slug || ! isset( $plugins[ $slug ] ) ) {
				continue;
			}
			$plugins[ $slug ]['elementor'][] = array(
				'name' => method_exists( $widget, 'get_title' ) ? $widget->get_title() : $name,
				'uses' => self::count_elementor_widget( $name ),
			);
		}
	}

	/**
	 * Published Elementor documents using a widget type.
	 *
	 * @param string $name Widget type.
	 * @return int
	 */
	private static function count_elementor_widget( $name ) {
		global $wpdb;
		// Elementor stores JSON; some imports leave it serialized. Look for both.
		$json       = '%' . $wpdb->esc_like( '"widgetType":"' . $name . '"' ) . '%';
		$serialized = '%' . $wpdb->esc_like( 'widgetType";s:' . strlen( $name ) . ':"' . $name . '"' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_elementor_data' AND p.post_status IN ('publish','private','future') AND ( pm.meta_value LIKE %s OR pm.meta_value LIKE %s )", $json, $serialized ) );
	}

	/**
	 * Published content built with Elementor.
	 *
	 * @return int
	 */
	private static function count_elementor_documents() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_elementor_edit_mode' AND pm.meta_value = 'builder' AND p.post_status IN ('publish','private','future') AND p.post_type NOT IN ('revision','elementor_library')" );
	}

	/**
	 * Front-end assets of each plugin in the last scan.
	 *
	 * @param array $plugins Plugins, by reference.
	 */
	private static function collect_frontend_assets( array &$plugins ) {
		$scan = Trimwise_Store::get( Trimwise_Store::SCAN );
		if ( empty( $scan['catalog'] ) ) {
			return;
		}
		$used = array();
		foreach ( isset( $scan['results'] ) ? $scan['results'] : array() as $result ) {
			if ( 'done' !== $result['status'] ) {
				continue;
			}
			foreach ( array( 'scripts' => 'script', 'styles' => 'style' ) as $group => $type ) {
				foreach ( $result[ $group ] as $handle => $verdict ) {
					if ( Trimwise_Analyzer::USED === $verdict ) {
						$used[ $type . ':' . $handle ] = true;
					}
				}
			}
		}
		foreach ( $scan['catalog'] as $key => $info ) {
			if ( 0 !== strpos( $info['owner'], 'plugin:' ) ) {
				continue;
			}
			$slug = substr( $info['owner'], 7 );
			if ( ! isset( $plugins[ $slug ] ) ) {
				continue;
			}
			++$plugins[ $slug ]['frontend']['assets'];
			if ( isset( $used[ $key ] ) ) {
				++$plugins[ $slug ]['frontend']['used'];
			}
		}
	}

	/**
	 * HTML comments seen during the scan that mention a plugin by name
	 * (e.g. "This site is optimized with the Yoast SEO plugin").
	 *
	 * @param array $plugins Plugins, by reference.
	 */
	private static function collect_signatures( array &$plugins ) {
		$scan     = Trimwise_Store::get( Trimwise_Store::SCAN );
		$comments = isset( $scan['signatures'] ) ? (array) $scan['signatures'] : array();
		if ( ! $comments ) {
			return;
		}
		foreach ( $plugins as &$plugin ) {
			$name = strtolower( wp_strip_all_tags( $plugin['name'] ) );
			if ( strlen( $name ) < 5 ) {
				continue;
			}
			foreach ( $comments as $comment ) {
				if ( false !== strpos( strtolower( $comment ), $name ) ) {
					$plugin['signatures'][] = $comment;
					if ( count( $plugin['signatures'] ) >= 3 ) {
						break;
					}
				}
			}
		}
		unset( $plugin );
	}

	/**
	 * Active plugins that declare they require another one (Requires Plugins header).
	 *
	 * @param array $plugins Plugins, by reference.
	 * @param array $all     All installed plugins (get_plugins()).
	 */
	private static function collect_required_by( array &$plugins, array $all ) {
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( empty( $all[ $file ]['RequiresPlugins'] ) ) {
				continue;
			}
			foreach ( array_map( 'trim', explode( ',', $all[ $file ]['RequiresPlugins'] ) ) as $required ) {
				if ( isset( $plugins[ $required ] ) && dirname( $file ) !== $required ) {
					$plugins[ $required ]['required_by'][] = $all[ $file ]['Name'];
				}
			}
		}
	}

	/**
	 * Data traces: own tables with rows and meta keys, attributed to a plugin
	 * when their name appears in its code.
	 *
	 * @param array $plugins  Plugins, by reference.
	 * @param float $deadline microtime() after which no more code is read.
	 * @return bool Whether every plugin was processed.
	 */
	private static function collect_data( array &$plugins, $deadline ) {
		$needles  = self::data_needles();
		$complete = true;
		if ( ! $needles ) {
			return true;
		}

		// Meta prefixes are only evidence for a plugin whose name or slug they
		// contain (_yoast_wpseo_ → Yoast). Generic ones (duration_, length_)
		// and leftovers of removed plugins (rank_math_) would be misattributed.
		$tokens = array();
		foreach ( $plugins as $slug => $plugin ) {
			$tokens[ $slug ] = self::name_tokens( $plugin );
		}
		foreach ( $needles as $needle => $trace ) {
			if ( 'table' === $trace['kind'] ) {
				continue;
			}
			$owned = false;
			foreach ( $tokens as $list ) {
				if ( self::contains_token( $needle, $list ) ) {
					$owned = true;
					break;
				}
			}
			if ( ! $owned ) {
				unset( $needles[ $needle ] );
			}
		}
		$counts = array(); // slug => needle => mentions.
		foreach ( $plugins as $slug => &$plugin ) {
			$matches = self::code_matches( $plugin['slug'], $plugin['version'], array_keys( $needles ), $deadline );
			if ( null === $matches ) {
				$plugin['pending'] = true;
				$complete          = false;
				continue;
			}
			$counts[ $slug ] = $matches;
		}
		unset( $plugin );

		// Each table/meta prefix belongs to the plugin(s) that mention it most:
		// add-ons also mention the tables of the plugin they extend.
		$max = array();
		foreach ( $counts as $matches ) {
			foreach ( $matches as $needle => $mentions ) {
				$max[ $needle ] = max( isset( $max[ $needle ] ) ? $max[ $needle ] : 0, $mentions );
			}
		}
		foreach ( $counts as $slug => $matches ) {
			foreach ( $matches as $needle => $mentions ) {
				$trace = isset( $needles[ $needle ] ) ? $needles[ $needle ] : null;
				if ( ! $trace || $trace['count'] < 1 || $mentions < 0.5 * $max[ $needle ] ) {
					continue;
				}
				if ( 'table' !== $trace['kind'] && ! self::contains_token( $needle, $tokens[ $slug ] ) ) {
					continue;
				}
				// A table named after an active plugin (yoast_primary_term) belongs to it,
				// not to the integrations that read it.
				if ( 'table' === $trace['kind'] && ! self::contains_token( $needle, $tokens[ $slug ] ) ) {
					$named_after_other = false;
					foreach ( $tokens as $other_slug => $other_tokens ) {
						if ( $other_slug !== $slug && self::contains_token( $needle, $other_tokens ) ) {
							$named_after_other = true;
							break;
						}
					}
					if ( $named_after_other ) {
						continue;
					}
				}
				$plugins[ $slug ]['data'][] = array(
					'name' => $trace['label'],
					'kind' => $trace['kind'],
					'uses' => $trace['count'],
				);
			}
		}

		foreach ( $plugins as &$plugin ) {
			usort(
				$plugin['data'],
				static function ( $a, $b ) {
					return $b['uses'] <=> $a['uses'];
				}
			);
			$plugin['data'] = array_slice( $plugin['data'], 0, 12 );
		}
		unset( $plugin );
		return $complete;
	}

	/**
	 * Non-core tables and meta key prefixes in the database, with how much
	 * data they hold. Cached for an hour.
	 *
	 * @return array needle => { kind, label, count }
	 */
	private static function data_needles() {
		$cached = get_transient( 'trimwise_pu_needles' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$needles = array();

		// Own tables.
		$core = array_flip( $wpdb->tables( 'all', true ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off report.
		$tables = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME AS name, TABLE_ROWS AS rows_estimate FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
		foreach ( (array) $tables as $table ) {
			if ( isset( $core[ $table->name ] ) ) {
				continue;
			}
			$suffix = substr( $table->name, strlen( $wpdb->prefix ) );
			if ( strlen( $suffix ) < 5 || ! preg_match( '/^[A-Za-z0-9_]+$/', $suffix ) ) {
				continue;
			}
			$rows = (int) $table->rows_estimate;
			if ( $rows < 1000 ) {
				// Estimates are unreliable for small InnoDB tables: count them.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table->name ) );
			}
			$needles[ $suffix ] = array(
				'kind'  => 'table',
				'label' => $suffix,
				'count' => $rows,
			);
		}

		// Meta keys, grouped by prefix.
		$sources = array(
			'post' => array( $wpdb->postmeta, 'post_id' ),
			'term' => array( $wpdb->termmeta, 'term_id' ),
			'user' => array( $wpdb->usermeta, 'user_id' ),
		);
		foreach ( $sources as $kind => $source ) {
			list( $table, $column ) = $source;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$keys = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_key, COUNT(DISTINCT %i) AS objects FROM %i GROUP BY meta_key LIMIT 5000', $column, $table ) );
			foreach ( (array) $keys as $row ) {
				$prefix = self::meta_prefix( (string) $row->meta_key );
				if ( ! $prefix ) {
					continue;
				}
				$needle = $prefix;
				if ( ! isset( $needles[ $needle ] ) ) {
					$needles[ $needle ] = array(
						'kind'  => $kind . 'meta',
						'label' => $prefix . '*',
						'count' => 0,
					);
				}
				// Objects carrying at least one key with this prefix (max, not sum, to avoid double counting).
				$needles[ $needle ]['count'] = max( $needles[ $needle ]['count'], (int) $row->objects );
			}
		}

		set_transient( 'trimwise_pu_needles', $needles, HOUR_IN_SECONDS );
		return $needles;
	}

	/**
	 * Options named after a plugin that hold real data (over 2 KB: settings
	 * alone are usually smaller), e.g. permalink-manager-uris.
	 *
	 * @param array $plugins Plugins, by reference.
	 */
	private static function collect_options( array &$plugins ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off report.
		$options = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, LENGTH(option_value) AS size FROM {$wpdb->options} WHERE LENGTH(option_value) > 2048 AND option_name NOT LIKE %s AND option_name NOT LIKE %s LIMIT 2000", $wpdb->esc_like( '_transient' ) . '%', $wpdb->esc_like( '_site_transient' ) . '%' ) );
		foreach ( (array) $options as $option ) {
			if ( 0 === strpos( $option->option_name, 'trimwise' ) ) {
				continue;
			}
			// The option belongs to the plugin whose slug or name it starts with,
			// the longest match winning: permalink-manager-uris → Permalink Manager,
			// elementor_pro_* → Elementor Pro (not Elementor), jet-license-data → nobody.
			$name   = self::normalize( $option->option_name );
			$best   = 6;
			$owners = array();
			foreach ( $plugins as $slug => $plugin ) {
				$length = max(
					self::common_prefix( $name, self::normalize( $slug ) ),
					self::common_prefix( $name, self::normalize( wp_strip_all_tags( $plugin['name'] ) ) )
				);
				if ( $length > $best ) {
					$best   = $length;
					$owners = array( $slug );
				} elseif ( $length === $best && $length > 6 ) {
					$owners[] = $slug;
				}
			}
			foreach ( $owners as $slug ) {
				$plugins[ $slug ]['data'][] = array(
					'name' => $option->option_name,
					'kind' => 'option',
					'uses' => (int) ceil( $option->size / 1024 ),
				);
			}
		}
	}

	/**
	 * Lowercase, any separator as "_".
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function normalize( $text ) {
		return trim( preg_replace( '/[^a-z0-9]+/', '_', strtolower( $text ) ), '_' );
	}

	/**
	 * Length of the common prefix of two normalized names, cut at a word
	 * boundary ("permalink_manager_uris" / "permalink_manager_pro" → 17).
	 *
	 * @param string $a Name.
	 * @param string $b Name.
	 * @return int
	 */
	private static function common_prefix( $a, $b ) {
		$max = min( strlen( $a ), strlen( $b ) );
		$i   = 0;
		while ( $i < $max && $a[ $i ] === $b[ $i ] ) {
			++$i;
		}
		$a_ends = $i === strlen( $a ) || '_' === $a[ $i ];
		$b_ends = $i === strlen( $b ) || '_' === $b[ $i ];
		if ( $a_ends && $b_ends ) {
			return $i;
		}
		$cut = strrpos( substr( $a, 0, $i ), '_' );
		return false === $cut ? 0 : $cut;
	}

	/**
	 * WooCommerce payment gateways: orders paid with each plugin's gateways.
	 *
	 * @param array $plugins Plugins, by reference.
	 */
	private static function collect_payment_gateways( array &$plugins ) {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return;
		}
		global $wpdb;
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			$slug = self::slug_of( $gateway );
			if ( ! $slug || ! isset( $plugins[ $slug ] ) || 'woocommerce' === $slug ) {
				continue;
			}
			if ( $hpos ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$orders = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE payment_method = %s", $id ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$orders = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_payment_method' AND meta_value = %s", $id ) );
			}
			$plugins[ $slug ]['data'][] = array(
				'name' => $gateway->get_title() ? wp_strip_all_tags( $gateway->get_title() ) : $id,
				'kind' => 'gateway',
				'uses' => $orders,
			);
		}
	}

	/**
	 * Distinctive words of a plugin's slug and name (jet, yoast, elementor...).
	 *
	 * @param array $plugin Plugin entry.
	 * @return string[]
	 */
	private static function name_tokens( array $plugin ) {
		$stop  = array( 'the', 'for', 'and', 'pro', 'lite', 'free', 'premium', 'plugin', 'plugins', 'wordpress', 'seo', 'cms', 'custom', 'simple', 'media', 'image', 'images', 'post', 'posts', 'page', 'pages', 'order', 'after', 'upload', 'field', 'fields', 'editor', 'string', 'translation', 'multilingual', 'checkout', 'action', 'builder', 'form', 'forms', 'widget', 'widgets', 'google', 'reviews', 'review', 'converter', 'selector', 'country', 'code', 'conditions', 'visibility', 'bulk', 'seasons', 'booking', 'engine', 'elements', 'cart', 'deposits', 'manager', 'resize', 'translate', 'woo', 'conditions' );
		$words = preg_split( '/[^a-z0-9]+/', strtolower( $plugin['slug'] . ' ' . wp_strip_all_tags( $plugin['name'] ) ) );
		$out   = array();
		foreach ( $words as $word ) {
			if ( strlen( $word ) >= 3 && ! in_array( $word, $stop, true ) ) {
				$out[ $word ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Whether a meta prefix contains one of the tokens as a whole segment
	 * (so "jet" matches _jet_abaf_ but "art" does not match _cart_).
	 *
	 * @param string   $needle Meta prefix.
	 * @param string[] $tokens Tokens.
	 * @return bool
	 */
	private static function contains_token( $needle, array $tokens ) {
		$segments = preg_split( '/[^a-z0-9]+/', strtolower( $needle ), -1, PREG_SPLIT_NO_EMPTY );
		foreach ( $segments as $segment ) {
			foreach ( $tokens as $token ) {
				if ( $segment === $token || ( strlen( $token ) >= 5 && 0 === strpos( $segment, $token ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Prefix of a meta key that can identify a plugin, e.g.
	 * _yoast_wpseo_metadesc → _yoast_wpseo_ ; _elementor_data → _elementor_.
	 *
	 * @param string $key Meta key.
	 * @return string|null
	 */
	private static function meta_prefix( $key ) {
		global $wpdb;
		if ( 0 === strpos( $key, $wpdb->prefix ) || ! preg_match( '/^(_?)([a-z0-9]+)[_-]([a-z0-9]+)(?:[_-](.+))?$/i', $key, $m ) ) {
			return null;
		}
		$prefix = isset( $m[4] ) && '' !== $m[4] ? $m[1] . $m[2] . '_' . $m[3] . '_' : $m[1] . $m[2] . '_';
		if ( strlen( $prefix ) < 6 ) {
			return null;
		}
		foreach ( self::$generic_prefixes as $generic ) {
			if ( 0 === strpos( $prefix, $generic ) ) {
				return null;
			}
		}
		return $prefix;
	}

	/**
	 * Which needles appear in a plugin's PHP code. Cached per plugin version.
	 *
	 * @param string   $slug     Plugin directory.
	 * @param string   $version  Plugin version.
	 * @param string[] $needles  Strings to look for.
	 * @param float    $deadline microtime() limit.
	 * @return array|null needle => number of mentions, or null when out of time.
	 */
	private static function code_matches( $slug, $version, array $needles, $deadline ) {
		$cache_key = 'trimwise_pu_' . md5( $slug . '|' . $version . '|' . md5( implode( ',', $needles ) ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( microtime( true ) > $deadline ) {
			return null;
		}
		$dir = WP_PLUGIN_DIR . '/' . $slug;
		if ( ! is_dir( $dir ) || ! $needles ) {
			return array();
		}

		// Longest first, so "icl_string_translations" is not cut to "icl_strings".
		usort(
			$needles,
			static function ( $a, $b ) {
				return strlen( $b ) <=> strlen( $a );
			}
		);
		$chunks = array_chunk(
			array_map(
				static function ( $needle ) {
					return preg_quote( $needle, '/' );
				},
				$needles
			),
			300
		);
		$found = array();
		$bytes = 0;

		$iterator = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				static function ( $file ) {
					return ! ( $file->isDir() && in_array( $file->getFilename(), array( 'node_modules', 'tests', 'test', '.git', 'languages', 'assets' ), true ) );
				}
			)
		);
		foreach ( $iterator as $file ) {
			if ( 'php' !== strtolower( $file->getExtension() ) ) {
				continue;
			}
			$bytes += $file->getSize();
			if ( $bytes > self::MAX_CODE_BYTES ) {
				break;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
			$code = (string) file_get_contents( $file->getPathname() );
			foreach ( $chunks as $chunk ) {
				if ( preg_match_all( '/' . implode( '|', $chunk ) . '/', $code, $m ) ) {
					foreach ( $m[0] as $hit ) {
						$found[ $hit ] = isset( $found[ $hit ] ) ? $found[ $hit ] + 1 : 1;
					}
				}
			}
			if ( microtime( true ) > $deadline + 30 ) {
				// Hard stop for very large plugins: report what was found so far.
				break;
			}
		}

		set_transient( $cache_key, $found, DAY_IN_SECONDS );
		return $found;
	}
}
