<?php
/**
 * Exports selective wp_options.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Export;

class OptionsExporter {

	/**
	 * Allowlisted option keys to export.
	 *
	 * @return array
	 */
	private function get_allowed_keys(): array {
		$stylesheet = get_option( 'stylesheet', '' );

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
			"theme_mods_{$stylesheet}",
		];
	}

	/**
	 * Export allowlisted options.
	 *
	 * @return array
	 */
	public function export(): array {
		$allowed = $this->get_allowed_keys();
		$options = [];

		foreach ( $allowed as $key ) {
			$value = get_option( $key );

			if ( false !== $value ) {
				$options[ $key ] = $value;
			}
		}

		return $options;
	}
}
