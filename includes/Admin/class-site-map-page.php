<?php
/**
 * Site Mappings page — define source-to-destination migration configurations.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Admin;

class SiteMapPage {

	public function render() {
		if ( ! current_user_can( 'manage_network' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'site-migrator' ) );
		}

		$this->handle_post();

		$mappings = get_site_option( 'site_migrator_site_maps', [] );
		$networks = get_site_option( 'site_migrator_networks', [] );
		$sites    = get_sites( [
			'number'   => 500,
			'fields'   => 'ids',
		] );

		$connected_networks = array_filter( $networks, function ( $n ) {
			return 'connected' === $n['status'];
		} );

		include SITE_MIGRATOR_DIR . 'admin/views/site-map.php';
	}

	private function handle_post() {
		if ( ! isset( $_POST['site_migrator_mapping_nonce'] ) ) {
			return;
		}

		check_admin_referer( 'site_migrator_mapping', 'site_migrator_mapping_nonce' );

		$action = isset( $_POST['sm_action'] ) ? sanitize_text_field( wp_unslash( $_POST['sm_action'] ) ) : '';

		switch ( $action ) {
			case 'add_mapping':
				$this->add_mapping();
				break;
			case 'edit_mapping':
				$this->edit_mapping();
				break;
			case 'delete_mapping':
				$this->delete_mapping();
				break;
		}
	}

	private function add_mapping() {
		$label       = isset( $_POST['map_label'] ) ? sanitize_text_field( wp_unslash( $_POST['map_label'] ) ) : '';
		$source_id   = isset( $_POST['source_site_id'] ) ? absint( $_POST['source_site_id'] ) : 0;
		$dest_net    = isset( $_POST['destination_network_id'] ) ? sanitize_text_field( wp_unslash( $_POST['destination_network_id'] ) ) : '';
		$dest_domain = isset( $_POST['destination_domain'] ) ? sanitize_text_field( wp_unslash( $_POST['destination_domain'] ) ) : '';
		$dest_path   = isset( $_POST['destination_path'] ) ? sanitize_text_field( wp_unslash( $_POST['destination_path'] ) ) : '';
		$strategy    = isset( $_POST['conflict_strategy'] ) ? sanitize_text_field( wp_unslash( $_POST['conflict_strategy'] ) ) : 'create_new';

		if ( empty( $label ) || 0 === $source_id || empty( $dest_net ) ) {
			add_action( 'network_admin_notices', function () {
				echo '<div class="notice notice-error is-dismissible"><p>';
				esc_html_e( 'Label, source site, and destination network are required.', 'site-migrator' );
				echo '</p></div>';
			} );
			return;
		}

		$site = get_site( $source_id );
		if ( ! $site ) {
			add_action( 'network_admin_notices', function () {
				echo '<div class="notice notice-error is-dismissible"><p>';
				esc_html_e( 'Source site does not exist.', 'site-migrator' );
				echo '</p></div>';
			} );
			return;
		}

		$allowed_strategies = [ 'create_new', 'overwrite', 'skip' ];
		if ( ! in_array( $strategy, $allowed_strategies, true ) ) {
			$strategy = 'create_new';
		}

		$mappings   = get_site_option( 'site_migrator_site_maps', [] );
		$mappings[] = [
			'id'                     => wp_generate_uuid4(),
			'label'                  => $label,
			'source_site_id'         => $source_id,
			'destination_network_id' => $dest_net,
			'destination_path'       => $dest_path,
			'destination_domain'     => $dest_domain,
			'conflict_strategy'      => $strategy,
			'last_migrated_at'       => null,
			'status'                 => 'idle',
		];

		update_site_option( 'site_migrator_site_maps', $mappings );

		add_action( 'network_admin_notices', function () {
			echo '<div class="notice notice-success is-dismissible"><p>';
			esc_html_e( 'Mapping added.', 'site-migrator' );
			echo '</p></div>';
		} );
	}

	private function edit_mapping() {
		$mapping_id  = isset( $_POST['mapping_id'] ) ? sanitize_text_field( wp_unslash( $_POST['mapping_id'] ) ) : '';
		$label       = isset( $_POST['map_label'] ) ? sanitize_text_field( wp_unslash( $_POST['map_label'] ) ) : '';
		$source_id   = isset( $_POST['source_site_id'] ) ? absint( $_POST['source_site_id'] ) : 0;
		$dest_net    = isset( $_POST['destination_network_id'] ) ? sanitize_text_field( wp_unslash( $_POST['destination_network_id'] ) ) : '';
		$dest_domain = isset( $_POST['destination_domain'] ) ? sanitize_text_field( wp_unslash( $_POST['destination_domain'] ) ) : '';
		$dest_path   = isset( $_POST['destination_path'] ) ? sanitize_text_field( wp_unslash( $_POST['destination_path'] ) ) : '';
		$strategy    = isset( $_POST['conflict_strategy'] ) ? sanitize_text_field( wp_unslash( $_POST['conflict_strategy'] ) ) : 'create_new';

		$allowed_strategies = [ 'create_new', 'overwrite', 'skip' ];
		if ( ! in_array( $strategy, $allowed_strategies, true ) ) {
			$strategy = 'create_new';
		}

		$mappings = get_site_option( 'site_migrator_site_maps', [] );

		foreach ( $mappings as &$mapping ) {
			if ( $mapping['id'] !== $mapping_id ) {
				continue;
			}

			if ( ! empty( $label ) ) {
				$mapping['label'] = $label;
			}
			if ( $source_id > 0 ) {
				$mapping['source_site_id'] = $source_id;
			}
			if ( ! empty( $dest_net ) ) {
				$mapping['destination_network_id'] = $dest_net;
			}
			$mapping['destination_domain'] = $dest_domain;
			$mapping['destination_path']   = $dest_path;
			$mapping['conflict_strategy']  = $strategy;

			break;
		}
		unset( $mapping );

		update_site_option( 'site_migrator_site_maps', $mappings );

		add_action( 'network_admin_notices', function () {
			echo '<div class="notice notice-success is-dismissible"><p>';
			esc_html_e( 'Mapping updated.', 'site-migrator' );
			echo '</p></div>';
		} );
	}

	private function delete_mapping() {
		$mapping_id = isset( $_POST['mapping_id'] ) ? sanitize_text_field( wp_unslash( $_POST['mapping_id'] ) ) : '';

		$mappings = get_site_option( 'site_migrator_site_maps', [] );
		$mappings = array_values(
			array_filter(
				$mappings,
				function ( $m ) use ( $mapping_id ) {
					return $m['id'] !== $mapping_id;
				}
			)
		);

		update_site_option( 'site_migrator_site_maps', $mappings );

		add_action( 'network_admin_notices', function () {
			echo '<div class="notice notice-success is-dismissible"><p>';
			esc_html_e( 'Mapping deleted.', 'site-migrator' );
			echo '</p></div>';
		} );
	}
}
