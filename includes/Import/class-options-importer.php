<?php
/**
 * Restores allowlisted options on the destination site.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Import;

use SiteMigrator\Util\Logger;

class OptionsImporter {

	/**
	 * Allowlisted option keys that can be imported.
	 */
	private function get_allowed_keys(): array {
		return [
			'blogname',
			'blogdescription',
			'template',
			'stylesheet',
			'posts_per_page',
			'default_category',
			'default_post_format',
			'show_on_front',
			'page_on_front',
			'page_for_posts',
			'nav_menus',
			'sidebars_widgets',
		];
	}

	/**
	 * Import options from export data.
	 *
	 * @param array  $options Exported options.
	 * @param string $job_id  Job UUID.
	 */
	public function import( array $options, string $job_id ) {
		$allowed = $this->get_allowed_keys();

		// Also allow theme_mods_ prefixed keys.
		foreach ( array_keys( $options ) as $key ) {
			if ( 0 === strpos( $key, 'theme_mods_' ) ) {
				$allowed[] = $key;
			}
		}

		foreach ( $options as $key => $value ) {
			if ( ! in_array( $key, $allowed, true ) ) {
				continue;
			}

			update_option( $key, $value );
			Logger::log( $job_id, 'info', sprintf(
				/* translators: %s: option key */
				__( 'Updated option "%s".', 'site-migrator' ),
				$key
			) );
		}

		wp_cache_flush();
	}
}
