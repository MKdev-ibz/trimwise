<?php
/**
 * Page context detection.
 *
 * A "context" is the kind of page being served (front page, a single post of a
 * post type, a page using a given template, a taxonomy archive...). Rules are
 * stored per context. The generated rules file contains an identical copy of
 * this logic, so keep both in sync (see Trimwise_Generator::context_function()).
 *
 * @package Trimwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Context helpers.
 */
class Trimwise_Context {

	/**
	 * Pattern every stored context key must match. Used before writing
	 * anything to the generated PHP file.
	 */
	const KEY_PATTERN = '#^(front|home|search|404|archive:(author|date)|archive:(post_type|tax):[a-z0-9_\-]+|singular:[a-z0-9_\-]+(:[A-Za-z0-9_.\-/]+)?)$#';

	/**
	 * Context key of the current front-end request.
	 *
	 * @return string
	 */
	public static function current() {
		if ( is_404() ) {
			return '404';
		}
		if ( is_search() ) {
			return 'search';
		}
		if ( is_front_page() ) {
			return 'front';
		}
		if ( is_home() ) {
			return 'home';
		}
		if ( is_singular() ) {
			$post_type = get_post_type();
			if ( is_post_type_hierarchical( $post_type ) || 'page' === $post_type ) {
				$template = get_page_template_slug( get_queried_object_id() );
				return 'singular:' . $post_type . ':' . ( $template ? $template : 'default' );
			}
			return 'singular:' . $post_type;
		}
		if ( is_post_type_archive() ) {
			$post_type = get_query_var( 'post_type' );
			if ( is_array( $post_type ) ) {
				$post_type = reset( $post_type );
			}
			return 'archive:post_type:' . $post_type;
		}
		if ( is_category() ) {
			return 'archive:tax:category';
		}
		if ( is_tag() ) {
			return 'archive:tax:post_tag';
		}
		if ( is_tax() ) {
			$term = get_queried_object();
			return 'archive:tax:' . ( isset( $term->taxonomy ) ? $term->taxonomy : 'unknown' );
		}
		if ( is_author() ) {
			return 'archive:author';
		}
		if ( is_date() ) {
			return 'archive:date';
		}
		return 'other';
	}

	/**
	 * Whether a context key is valid for storage and code generation.
	 *
	 * @param string $key Context key.
	 * @return bool
	 */
	public static function is_valid_key( $key ) {
		if ( is_int( $key ) ) {
			$key = (string) $key; // "404" becomes an integer when used as an array key.
		}
		return is_string( $key ) && 1 === preg_match( self::KEY_PATTERN, $key );
	}

	/**
	 * Human readable label for a context key.
	 *
	 * @param string $key Context key.
	 * @return string
	 */
	public static function label( $key ) {
		$parts = explode( ':', $key );
		switch ( $parts[0] ) {
			case 'front':
				return __( 'Front page', 'trimwise' );
			case 'home':
				return __( 'Blog page', 'trimwise' );
			case 'search':
				return __( 'Search results', 'trimwise' );
			case '404':
				return __( 'Not found (404)', 'trimwise' );
			case 'singular':
				$object = get_post_type_object( $parts[1] );
				$name   = $object ? $object->labels->singular_name : $parts[1];
				if ( isset( $parts[2] ) ) {
					$template = implode( ':', array_slice( $parts, 2 ) );
					/* translators: 1: post type name, 2: template file name. */
					return sprintf( __( '%1$s (template: %2$s)', 'trimwise' ), $name, $template );
				}
				/* translators: %s: post type name. */
				return sprintf( __( 'Single %s', 'trimwise' ), $name );
			case 'archive':
				if ( 'post_type' === $parts[1] ) {
					$object = get_post_type_object( $parts[2] );
					/* translators: %s: name of a post type or a taxonomy. */
					return sprintf( __( '%s archive', 'trimwise' ), $object ? $object->labels->name : $parts[2] );
				}
				if ( 'tax' === $parts[1] ) {
					$taxonomy = get_taxonomy( $parts[2] );
					/* translators: %s: name of a post type or a taxonomy. */
					return sprintf( __( '%s archive', 'trimwise' ), $taxonomy ? $taxonomy->labels->singular_name : $parts[2] );
				}
				if ( 'author' === $parts[1] ) {
					return __( 'Author archive', 'trimwise' );
				}
				return __( 'Date archive', 'trimwise' );
		}
		return $key;
	}
}
