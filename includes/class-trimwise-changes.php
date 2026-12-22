<?php
/**
 * Changes: compares the plugins and the theme with those of the last analysis.
 * An update can start using a file that was not used before, so the analysis
 * (and the rules that came from it) should be repeated.
 *
 * @package Trimwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Site changes since the last analysis.
 */
class Trimwise_Changes {

	const DISMISS = 'trimwise_dismiss_changes';

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_' . self::DISMISS, array( __CLASS__, 'dismiss' ) );
	}

	/**
	 * Active plugins and themes with their version, except Trimwise.
	 *
	 * @return array Key => { name, version }.
	 */
	public static function environment() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$out = array();
		foreach ( get_plugins() as $file => $data ) {
			if ( is_plugin_active( $file ) && plugin_basename( TRIMWISE_FILE ) !== $file ) {
				$out[ 'plugin:' . $file ] = array(
					'name'    => wp_strip_all_tags( $data['Name'] ),
					'version' => (string) $data['Version'],
				);
			}
		}
		foreach ( array_unique( array( get_stylesheet(), get_template() ) ) as $slug ) {
			$theme                   = wp_get_theme( $slug );
			$out[ 'theme:' . $slug ] = array(
				'name'    => wp_strip_all_tags( (string) $theme->get( 'Name' ) ),
				'version' => (string) $theme->get( 'Version' ),
			);
		}
		ksort( $out );
		return $out;
	}

	/**
	 * What changed since the last analysis. Empty if there is no analysis or it
	 * was made with a version of Trimwise that did not note it down.
	 *
	 * @return array[] List of { name, change: updated|added|removed, from, to }.
	 */
	public static function since_analysis() {
		$analysis = Trimwise_Store::get( Trimwise_Store::ANALYSIS );
		if ( empty( $analysis['environment'] ) ) {
			return array();
		}
		$old  = $analysis['environment'];
		$new  = self::environment();
		$list = array();
		foreach ( $new + $old as $key => $item ) {
			if ( ! isset( $new[ $key ] ) ) {
				$change = 'removed';
			} elseif ( ! isset( $old[ $key ] ) ) {
				$change = 'added';
			} elseif ( $old[ $key ]['version'] !== $new[ $key ]['version'] ) {
				$change = 'updated';
			} else {
				continue;
			}
			$list[] = array(
				'name'   => $item['name'],
				'change' => $change,
				'from'   => isset( $old[ $key ] ) ? $old[ $key ]['version'] : '',
				'to'     => isset( $new[ $key ] ) ? $new[ $key ]['version'] : '',
			);
		}
		return $list;
	}

	/**
	 * Reminder in the plugins and updates screens, only when there are rules
	 * working for visitors.
	 */
	public static function notice() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'update-core' ), true ) || ! current_user_can( 'manage_options' ) || ! Trimwise_Rules::grouped( 'applied' ) ) {
			return;
		}
		$changes = self::since_analysis();
		if ( ! $changes || get_option( Trimwise_Store::DISMISSED ) === self::hash( $changes ) ) {
			return;
		}
		?>
		<div class="notice notice-warning">
			<p>
				<?php
				/* translators: %s: list of plugin and theme names. */
				echo esc_html( sprintf( __( 'Trimwise: these plugins or themes have changed since the last scan: %s. Your site may now need a file that your rules unload. Scan again to check.', 'trimwise' ), implode( ', ', wp_list_pluck( $changes, 'name' ) ) ) );
				?>
			</p>
			<p>
				<a class="button" href="<?php echo esc_url( admin_url( 'tools.php?page=trimwise' ) ); ?>"><?php esc_html_e( 'Open Trimwise', 'trimwise' ); ?></a>
				<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS ), self::DISMISS ) ); ?>"><?php esc_html_e( 'Hide until something else changes', 'trimwise' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Hide the reminder for the current changes.
	 */
	public static function dismiss() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'trimwise' ), 403 );
		}
		check_admin_referer( self::DISMISS );
		update_option( Trimwise_Store::DISMISSED, self::hash( self::since_analysis() ), false );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * Identifies a list of changes.
	 *
	 * @param array $changes Changes.
	 * @return string
	 */
	private static function hash( array $changes ) {
		return md5( (string) wp_json_encode( $changes ) );
	}
}
