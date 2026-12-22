<?php
/**
 * Plugin Name:       Trimwise
 * Plugin URI:        https://desarrollowebdigital.com/plugins/trimwise/
 * Description:       Audits which scripts and styles each type of page really uses, proposes what to unload, lets you test it safely and writes the result to a small standalone file. You can delete Trimwise afterwards.
 * Version:           1.0.0
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            Desarrollo Web Digital
 * Author URI:        https://desarrollowebdigital.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       trimwise
 * Domain Path:       /languages
 *
 * @package Trimwise
 */

defined( 'ABSPATH' ) || exit;

define( 'TRIMWISE_VERSION', '1.0.0' );
define( 'TRIMWISE_FILE', __FILE__ );
define( 'TRIMWISE_DIR', plugin_dir_path( __FILE__ ) );
define( 'TRIMWISE_URL', plugin_dir_url( __FILE__ ) );

require_once TRIMWISE_DIR . 'includes/class-trimwise-context.php';
require_once TRIMWISE_DIR . 'includes/class-trimwise-store.php';
require_once TRIMWISE_DIR . 'includes/class-trimwise-collector.php';
require_once TRIMWISE_DIR . 'includes/class-trimwise-scanner.php';
require_once TRIMWISE_DIR . 'includes/class-trimwise-analyzer.php';
require_once TRIMWISE_DIR . 'includes/class-trimwise-plugin-usage.php';
require_once TRIMWISE_DIR . 'includes/class-trimwise-rules.php';
require_once TRIMWISE_DIR . 'includes/class-trimwise-generator.php';
require_once TRIMWISE_DIR . 'includes/class-trimwise-test-mode.php';
require_once TRIMWISE_DIR . 'includes/class-trimwise-measure.php';
require_once TRIMWISE_DIR . 'includes/class-trimwise-changes.php';
require_once TRIMWISE_DIR . 'includes/class-trimwise-abilities.php';
require_once TRIMWISE_DIR . 'includes/class-trimwise-admin.php';

/**
 * Bundled translations. Translations from translate.wordpress.org, when they
 * exist, are loaded first by WordPress and take precedence.
 */
function trimwise_load_textdomain() {
	load_plugin_textdomain( 'trimwise', false, dirname( plugin_basename( TRIMWISE_FILE ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Ships translations not yet on translate.wordpress.org.
}
add_action( 'init', 'trimwise_load_textdomain' );

Trimwise_Collector::init();
Trimwise_Rules::init();
Trimwise_Test_Mode::init();
Trimwise_Abilities::init();

if ( is_admin() ) {
	Trimwise_Admin::init();
	Trimwise_Changes::init();
}
