<?php
/**
 * Plugin Name: Site Migrator
 * Description: Migrate sites between WordPress Multisite networks via REST API.
 * Version: 1.0.0
 * Network: true
 * Text Domain: site-migrator
 *
 * @package SiteMigrator
 */

namespace SiteMigrator;

defined( 'ABSPATH' ) || exit;

define( 'SITE_MIGRATOR_VERSION', '1.0.0' );
define( 'SITE_MIGRATOR_FILE', __FILE__ );
define( 'SITE_MIGRATOR_DIR', plugin_dir_path( __FILE__ ) );
define( 'SITE_MIGRATOR_URL', plugin_dir_url( __FILE__ ) );

/**
 * PSR-4 style autoloader for the SiteMigrator namespace.
 */
spl_autoload_register( function ( $class ) {
	$prefix = 'SiteMigrator\\';

	if ( 0 !== strpos( $class, $prefix ) ) {
		return;
	}

	$relative = substr( $class, strlen( $prefix ) );

	// Convert namespace separators to directory separators.
	$path = str_replace( '\\', '/', $relative );

	// Convert class name to file name: FooBar -> class-foo-bar.php
	$parts    = explode( '/', $path );
	$filename = array_pop( $parts );
	$filename = 'class-' . strtolower( preg_replace( '/([a-z])([A-Z])/', '$1-$2', $filename ) ) . '.php';

	$dir = implode( '/', $parts );

	$file = SITE_MIGRATOR_DIR . 'includes/' . ( $dir ? $dir . '/' : '' ) . $filename;

	if ( file_exists( $file ) ) {
		require_once $file;
	}
} );

/**
 * Bootstrap the plugin on appropriate hooks.
 */
function bootstrap() {
	if ( ! is_multisite() ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p>';
			esc_html_e( 'Site Migrator requires WordPress Multisite.', 'site-migrator' );
			echo '</p></div>';
		} );
		return;
	}

	// REST API routes.
	add_action( 'rest_api_init', function () {
		$router = new API\Router();
		$router->register_routes();
	} );

	// Network Admin pages.
	if ( is_network_admin() || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
		$network_admin = new Admin\NetworkAdmin();
		$network_admin->init();
	}

	// Register queue processing hook.
	Import\Queue::register();
}

add_action( 'plugins_loaded', __NAMESPACE__ . '\\bootstrap' );

// WP-CLI commands — registered outside plugins_loaded so they're available early.
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'site-migrator', CLI\Command::class );
}
