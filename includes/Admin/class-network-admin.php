<?php
/**
 * Registers all Network Admin menu pages.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Admin;

class NetworkAdmin {

	/** @var SettingsPage */
	private $settings_page;

	/** @var SiteMapPage */
	private $site_map_page;

	/** @var MigratePage */
	private $migrate_page;

	public function init() {
		$this->settings_page = new SettingsPage();
		$this->site_map_page = new SiteMapPage();
		$this->migrate_page  = new MigratePage();

		add_action( 'network_admin_menu', [ $this, 'register_menus' ] );
		add_action( 'wp_ajax_site_migrator_test_connection', [ $this->settings_page, 'ajax_test_connection' ] );
		add_action( 'wp_ajax_site_migrator_run_migration', [ $this->migrate_page, 'ajax_run_migration' ] );
		add_action( 'wp_ajax_site_migrator_poll_job', [ $this->migrate_page, 'ajax_poll_job' ] );
		add_action( 'wp_ajax_site_migrator_dry_run', [ $this->migrate_page, 'ajax_dry_run' ] );
	}

	public function register_menus() {
		$parent_slug = 'site-migrator';

		add_menu_page(
			__( 'Site Migrator', 'site-migrator' ),
			__( 'Site Migrator', 'site-migrator' ),
			'manage_network',
			$parent_slug,
			[ $this->settings_page, 'render' ],
			'dashicons-migrate',
			30
		);

		add_submenu_page(
			$parent_slug,
			__( 'Settings', 'site-migrator' ),
			__( 'Settings', 'site-migrator' ),
			'manage_network',
			$parent_slug,
			[ $this->settings_page, 'render' ]
		);

		add_submenu_page(
			$parent_slug,
			__( 'Site Mappings', 'site-migrator' ),
			__( 'Site Mappings', 'site-migrator' ),
			'manage_network',
			'site-migrator-mappings',
			[ $this->site_map_page, 'render' ]
		);

		add_submenu_page(
			$parent_slug,
			__( 'Migrate', 'site-migrator' ),
			__( 'Migrate', 'site-migrator' ),
			'manage_network',
			'site-migrator-migrate',
			[ $this->migrate_page, 'render' ]
		);
	}
}
