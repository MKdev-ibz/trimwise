<?php
/**
 * Admin screen (Tools → Trimwise). All actions go through the abilities REST
 * endpoints, so the screen does nothing an agent could not do.
 *
 * @package Trimwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screen.
 */
class Trimwise_Admin {

	const SLUG = 'trimwise';

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TRIMWISE_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Menu entry.
	 */
	public static function menu() {
		add_management_page(
			__( 'Trimwise', 'trimwise' ),
			__( 'Trimwise', 'trimwise' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Link from the plugins list.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Open', 'trimwise' ) . '</a>' );
		return $links;
	}

	/**
	 * Scripts and styles of the screen.
	 *
	 * @param string $hook Current screen hook.
	 */
	public static function assets( $hook ) {
		if ( 'tools_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'trimwise-admin', TRIMWISE_URL . 'assets/screen.css', array(), TRIMWISE_VERSION );
		wp_enqueue_script( 'trimwise-admin', TRIMWISE_URL . 'assets/screen.js', array( 'wp-api-fetch', 'wp-i18n' ), TRIMWISE_VERSION, true );
		wp_set_script_translations( 'trimwise-admin', 'trimwise', TRIMWISE_DIR . 'languages' );
		wp_localize_script(
			'trimwise-admin',
			'trimwiseAdmin',
			array(
				'homeUrl' => home_url( '/' ),
			)
		);
	}

	/**
	 * Screen markup. Content is rendered by assets/screen.js.
	 */
	public static function render() {
		?>
		<div class="wrap trimwise">
			<h1><?php esc_html_e( 'Trimwise', 'trimwise' ); ?></h1>
			<p class="trimwise-intro">
				<?php esc_html_e( 'Trimwise visits sample pages of your site, works out which scripts and styles each kind of page really uses and proposes unloading the rest. You test the proposals yourself, as an administrator, before visitors see them. The result is written to a small standalone file, so you can delete Trimwise when you are done.', 'trimwise' ); ?>
			</p>
			<noscript><p><?php esc_html_e( 'This screen needs JavaScript.', 'trimwise' ); ?></p></noscript>
			<div id="trimwise-app" aria-live="polite"></div>
		</div>
		<?php
	}
}
