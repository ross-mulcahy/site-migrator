<?php
/**
 * Uninstall handler for Site Migrator.
 *
 * Removes all plugin data from network options and transients.
 *
 * @package SiteMigrator
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Remove network-level settings.
delete_site_option( 'site_migrator_network_label' );
delete_site_option( 'site_migrator_shared_secret' );
delete_site_option( 'site_migrator_networks' );
delete_site_option( 'site_migrator_site_maps' );
delete_site_option( 'site_migrator_active_jobs' );

// Remove all job-related options (import status, packages, logs, tracked jobs).
global $wpdb;

$job_options = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s",
		$wpdb->esc_like( 'site_migrator_import_' ) . '%',
		$wpdb->esc_like( 'site_migrator_package_' ) . '%',
		$wpdb->esc_like( 'site_migrator_log_' ) . '%',
		$wpdb->esc_like( 'site_migrator_tracked_job_' ) . '%'
	)
);

foreach ( $job_options as $key ) {
	delete_site_option( $key );
}

// Remove transients (secrets and cancellation flags).
$transient_options = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s",
		$wpdb->esc_like( '_site_transient_site_migrator_secret_' ) . '%',
		$wpdb->esc_like( '_site_transient_site_migrator_cancel_' ) . '%'
	)
);

foreach ( $transient_options as $key ) {
	// Strip the _site_transient_ prefix to use the API.
	$transient_name = preg_replace( '/^_site_transient_/', '', $key );
	delete_site_transient( $transient_name );
}
