<?php
/**
 * Migrate page — trigger migrations and monitor progress.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Admin;

use SiteMigrator\Export\Exporter;
use SiteMigrator\Import\Queue;
use SiteMigrator\Util\Logger;

class MigratePage {

	public function render() {
		if ( ! current_user_can( 'manage_network' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'site-migrator' ) );
		}

		$mappings      = get_site_option( 'site_migrator_site_maps', [] );
		$networks      = get_site_option( 'site_migrator_networks', [] );
		$pre_selected  = isset( $_GET['mapping_id'] ) ? sanitize_text_field( wp_unslash( $_GET['mapping_id'] ) ) : '';
		$active_jobs   = $this->get_active_jobs();
		$history       = $this->get_job_history();

		wp_enqueue_script(
			'site-migrator-admin',
			SITE_MIGRATOR_URL . 'admin/js/admin.js',
			[],
			SITE_MIGRATOR_VERSION,
			true
		);

		wp_localize_script( 'site-migrator-admin', 'siteMigratorAdmin', [
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'site_migrator_admin' ),
		] );

		include SITE_MIGRATOR_DIR . 'admin/views/migrate.php';
	}

	/**
	 * AJAX handler: run a migration.
	 */
	public function ajax_run_migration() {
		check_ajax_referer( 'site_migrator_admin', '_nonce' );

		if ( ! current_user_can( 'manage_network' ) ) {
			wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'site-migrator' ) ], 403 );
		}

		$mapping_id = isset( $_POST['mapping_id'] ) ? sanitize_text_field( wp_unslash( $_POST['mapping_id'] ) ) : '';

		if ( empty( $mapping_id ) ) {
			wp_send_json_error( [ 'message' => __( 'No mapping selected.', 'site-migrator' ) ] );
		}

		// Find the mapping.
		$mappings = get_site_option( 'site_migrator_site_maps', [] );
		$mapping  = null;

		foreach ( $mappings as &$m ) {
			if ( $m['id'] === $mapping_id ) {
				$mapping = &$m;
				break;
			}
		}
		unset( $m );

		if ( ! $mapping ) {
			wp_send_json_error( [ 'message' => __( 'Mapping not found.', 'site-migrator' ) ] );
		}

		// Find the destination network.
		$networks   = get_site_option( 'site_migrator_networks', [] );
		$dest_net   = null;

		foreach ( $networks as $net ) {
			if ( $net['id'] === $mapping['destination_network_id'] ) {
				$dest_net = $net;
				break;
			}
		}

		if ( ! $dest_net ) {
			wp_send_json_error( [ 'message' => __( 'Destination network not found.', 'site-migrator' ) ] );
		}

		// Export from source site.
		$exporter = new Exporter();
		$package  = $exporter->export( $mapping['source_site_id'], $mapping_id );

		if ( is_wp_error( $package ) ) {
			wp_send_json_error( [ 'message' => $package->get_error_message() ] );
		}

		// Get the secret for the destination network.
		$secret = get_site_transient( "site_migrator_secret_{$dest_net['id']}" );

		if ( ! $secret && isset( $_POST['secret'] ) ) {
			$secret = sanitize_text_field( wp_unslash( $_POST['secret'] ) );
		}

		if ( ! $secret ) {
			wp_send_json_error( [ 'message' => __( 'Secret not available for destination network. Please edit the network in Settings and re-enter the secret.', 'site-migrator' ) ] );
		}

		// POST package to destination network.
		$response = wp_remote_post(
			$dest_net['rest_base_url'] . '/import',
			[
				'headers' => [
					'Content-Type'           => 'application/json',
					'X-Site-Migrator-Secret' => $secret,
				],
				'body'    => wp_json_encode( $package ),
				'timeout' => 60,
			]
		);

		if ( is_wp_error( $response ) ) {
			wp_send_json_error( [ 'message' => $response->get_error_message() ] );
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			$msg = $body['message'] ?? __( 'Import request failed.', 'site-migrator' );
			wp_send_json_error( [ 'message' => $msg ] );
		}

		// Update mapping status.
		$mapping['status']          = 'running';
		$mapping['last_migrated_at'] = gmdate( 'c' );
		update_site_option( 'site_migrator_site_maps', $mappings );

		// Store job reference locally for tracking.
		$job_id = $body['job_id'] ?? '';
		$this->track_job( $job_id, $mapping_id, $dest_net );

		wp_send_json_success( [
			'message' => __( 'Migration started.', 'site-migrator' ),
			'job_id'  => $job_id,
		] );
	}

	/**
	 * AJAX handler: dry-run validation.
	 */
	public function ajax_dry_run() {
		check_ajax_referer( 'site_migrator_admin', '_nonce' );

		if ( ! current_user_can( 'manage_network' ) ) {
			wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'site-migrator' ) ], 403 );
		}

		$mapping_id = isset( $_POST['mapping_id'] ) ? sanitize_text_field( wp_unslash( $_POST['mapping_id'] ) ) : '';

		if ( empty( $mapping_id ) ) {
			wp_send_json_error( [ 'message' => __( 'No mapping selected.', 'site-migrator' ) ] );
		}

		// Find the mapping.
		$mappings = get_site_option( 'site_migrator_site_maps', [] );
		$mapping  = null;

		foreach ( $mappings as $m ) {
			if ( $m['id'] === $mapping_id ) {
				$mapping = $m;
				break;
			}
		}

		if ( ! $mapping ) {
			wp_send_json_error( [ 'message' => __( 'Mapping not found.', 'site-migrator' ) ] );
		}

		// Find the destination network.
		$networks = get_site_option( 'site_migrator_networks', [] );
		$dest_net = null;

		foreach ( $networks as $net ) {
			if ( $net['id'] === $mapping['destination_network_id'] ) {
				$dest_net = $net;
				break;
			}
		}

		if ( ! $dest_net ) {
			wp_send_json_error( [ 'message' => __( 'Destination network not found.', 'site-migrator' ) ] );
		}

		// Export from source site.
		$exporter = new Exporter();
		$package  = $exporter->export( $mapping['source_site_id'], $mapping_id );

		if ( is_wp_error( $package ) ) {
			wp_send_json_error( [ 'message' => $package->get_error_message() ] );
		}

		// Get the secret for the destination network.
		$secret = get_site_transient( "site_migrator_secret_{$dest_net['id']}" );

		if ( ! $secret && isset( $_POST['secret'] ) ) {
			$secret = sanitize_text_field( wp_unslash( $_POST['secret'] ) );
		}

		if ( ! $secret ) {
			wp_send_json_error( [ 'message' => __( 'Secret not available for destination network. Please edit the network in Settings and re-enter the secret.', 'site-migrator' ) ] );
		}

		// POST package with dry_run flag to destination network.
		$response = wp_remote_post(
			$dest_net['rest_base_url'] . '/import?dry_run=1',
			[
				'headers' => [
					'Content-Type'           => 'application/json',
					'X-Site-Migrator-Secret' => $secret,
				],
				'body'    => wp_json_encode( $package ),
				'timeout' => 60,
			]
		);

		if ( is_wp_error( $response ) ) {
			wp_send_json_error( [ 'message' => $response->get_error_message() ] );
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			$msg = $body['message'] ?? __( 'Dry-run request failed.', 'site-migrator' );
			wp_send_json_error( [ 'message' => $msg ] );
		}

		wp_send_json_success( [
			'message' => __( 'Dry-run validation complete. No changes were made.', 'site-migrator' ),
			'report'  => $body,
		] );
	}

	/**
	 * AJAX handler: poll job status from destination network.
	 */
	public function ajax_poll_job() {
		check_ajax_referer( 'site_migrator_admin', '_nonce' );

		if ( ! current_user_can( 'manage_network' ) ) {
			wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'site-migrator' ) ], 403 );
		}

		$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';

		if ( empty( $job_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Missing job ID.', 'site-migrator' ) ] );
		}

		// Check if this is a local job or a remote one.
		$local_status = get_site_option( "site_migrator_import_{$job_id}" );

		if ( $local_status ) {
			$logs = Logger::get( $job_id );
			wp_send_json_success( [
				'status' => $local_status,
				'logs'   => $logs,
			] );
			return;
		}

		// Try remote polling.
		$tracked = get_site_option( "site_migrator_tracked_job_{$job_id}" );

		if ( ! $tracked ) {
			wp_send_json_error( [ 'message' => __( 'Job not found.', 'site-migrator' ) ] );
		}

		$secret = get_site_transient( "site_migrator_secret_{$tracked['network_id']}" );

		$response = wp_remote_get(
			$tracked['status_url'],
			[
				'headers' => $secret ? [ 'X-Site-Migrator-Secret' => $secret ] : [],
				'timeout' => 15,
			]
		);

		if ( is_wp_error( $response ) ) {
			wp_send_json_error( [ 'message' => $response->get_error_message() ] );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		wp_send_json_success( [ 'status' => $body ] );
	}

	/**
	 * Store a tracked job reference for remote polling.
	 */
	private function track_job( string $job_id, string $mapping_id, array $network ) {
		$tracked = [
			'job_id'      => $job_id,
			'mapping_id'  => $mapping_id,
			'network_id'  => $network['id'],
			'status_url'  => $network['rest_base_url'] . '/import/' . $job_id,
			'started_at'  => gmdate( 'c' ),
		];

		update_site_option( "site_migrator_tracked_job_{$job_id}", $tracked );

		// Add to active jobs list.
		$active = get_site_option( 'site_migrator_active_jobs', [] );
		$active[] = $job_id;
		update_site_option( 'site_migrator_active_jobs', $active );
	}

	/**
	 * Get active (in-progress) jobs.
	 *
	 * @return array
	 */
	private function get_active_jobs(): array {
		$job_ids = get_site_option( 'site_migrator_active_jobs', [] );
		$jobs    = [];

		foreach ( $job_ids as $job_id ) {
			$local = get_site_option( "site_migrator_import_{$job_id}" );
			if ( $local ) {
				$jobs[] = $local;
				continue;
			}

			$tracked = get_site_option( "site_migrator_tracked_job_{$job_id}" );
			if ( $tracked ) {
				$jobs[] = $tracked;
			}
		}

		return $jobs;
	}

	/**
	 * Get completed/failed job history (last 30).
	 *
	 * @return array
	 */
	private function get_job_history(): array {
		$job_ids = get_site_option( 'site_migrator_active_jobs', [] );
		$history = [];

		foreach ( $job_ids as $job_id ) {
			$status = get_site_option( "site_migrator_import_{$job_id}" );

			if ( $status && in_array( $status['status'], [ 'complete', 'failed', 'cancelled' ], true ) ) {
				$history[] = $status;
			}
		}

		// Most recent first, limited to 30.
		usort( $history, function ( $a, $b ) {
			return strcmp( $b['completed_at'] ?? '', $a['completed_at'] ?? '' );
		} );

		return array_slice( $history, 0, 30 );
	}
}
