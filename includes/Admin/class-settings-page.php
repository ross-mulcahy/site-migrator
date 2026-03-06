<?php
/**
 * Network Admin Settings page — connected networks and shared secret.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Admin;

class SettingsPage {

	public function render() {
		if ( ! current_user_can( 'manage_network' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'site-migrator' ) );
		}

		$this->handle_post();

		$network_label = get_site_option( 'site_migrator_network_label', get_network()->site_name );
		$has_secret    = (bool) get_site_option( 'site_migrator_shared_secret', '' );
		$networks      = get_site_option( 'site_migrator_networks', [] );

		include SITE_MIGRATOR_DIR . 'admin/views/settings.php';
	}

	private function handle_post() {
		if ( ! isset( $_POST['site_migrator_settings_nonce'] ) ) {
			return;
		}

		check_admin_referer( 'site_migrator_settings', 'site_migrator_settings_nonce' );

		$action = isset( $_POST['sm_action'] ) ? sanitize_text_field( wp_unslash( $_POST['sm_action'] ) ) : '';

		switch ( $action ) {
			case 'save_identity':
				$this->save_identity();
				break;
			case 'regenerate_secret':
				$this->regenerate_secret();
				break;
			case 'add_network':
				$this->add_network();
				break;
			case 'edit_network':
				$this->edit_network();
				break;
			case 'remove_network':
				$this->remove_network();
				break;
		}
	}

	private function save_identity() {
		$label = isset( $_POST['network_label'] ) ? sanitize_text_field( wp_unslash( $_POST['network_label'] ) ) : '';

		if ( ! empty( $label ) ) {
			update_site_option( 'site_migrator_network_label', $label );
		}

		$secret = isset( $_POST['shared_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['shared_secret'] ) ) : '';

		if ( ! empty( $secret ) ) {
			update_site_option( 'site_migrator_shared_secret', wp_hash( $secret ) );
		}

		add_action( 'network_admin_notices', function () {
			echo '<div class="notice notice-success is-dismissible"><p>';
			esc_html_e( 'Settings saved.', 'site-migrator' );
			echo '</p></div>';
		} );
	}

	private function regenerate_secret() {
		$secret = wp_generate_password( 32, false );
		update_site_option( 'site_migrator_shared_secret', wp_hash( $secret ) );

		add_action( 'network_admin_notices', function () use ( $secret ) {
			echo '<div class="notice notice-warning is-dismissible"><p>';
			printf(
				/* translators: %s: the new shared secret */
				esc_html__( 'New secret generated: %s — Copy it now, it will not be shown again. Update this secret on all networks that connect to this one.', 'site-migrator' ),
				'<code>' . esc_html( $secret ) . '</code>'
			);
			echo '</p></div>';
		} );
	}

	private function add_network() {
		$label    = isset( $_POST['net_label'] ) ? sanitize_text_field( wp_unslash( $_POST['net_label'] ) ) : '';
		$url      = isset( $_POST['net_url'] ) ? sanitize_url( wp_unslash( $_POST['net_url'] ) ) : '';
		$secret   = isset( $_POST['net_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['net_secret'] ) ) : '';

		if ( empty( $label ) || empty( $url ) || empty( $secret ) ) {
			add_action( 'network_admin_notices', function () {
				echo '<div class="notice notice-error is-dismissible"><p>';
				esc_html_e( 'All fields are required.', 'site-migrator' );
				echo '</p></div>';
			} );
			return;
		}

		$networks = get_site_option( 'site_migrator_networks', [] );
		$id       = wp_generate_uuid4();

		$entry = [
			'id'               => $id,
			'label'            => $label,
			'rest_base_url'    => untrailingslashit( $url ),
			'shared_secret'    => wp_hash( $secret ),
			'status'           => 'unverified',
			'last_verified_at' => null,
		];

		// Store plaintext secret in transient for verification.
		set_site_transient( "site_migrator_secret_{$id}", $secret, 60 );

		// Attempt verification.
		$verify = $this->verify_connection( $entry, $secret );

		if ( is_wp_error( $verify ) ) {
			$entry['status'] = 'unreachable';
			add_action( 'network_admin_notices', function () use ( $verify ) {
				echo '<div class="notice notice-error is-dismissible"><p>';
				printf(
					/* translators: %s: error message */
					esc_html__( 'Network added but connection failed: %s', 'site-migrator' ),
					esc_html( $verify->get_error_message() )
				);
				echo '</p></div>';
			} );
		} else {
			$entry['status']           = 'connected';
			$entry['last_verified_at'] = gmdate( 'c' );
			add_action( 'network_admin_notices', function () {
				echo '<div class="notice notice-success is-dismissible"><p>';
				esc_html_e( 'Network added and connection verified.', 'site-migrator' );
				echo '</p></div>';
			} );
		}

		delete_site_transient( "site_migrator_secret_{$id}" );

		$networks[] = $entry;
		update_site_option( 'site_migrator_networks', $networks );
	}

	private function edit_network() {
		$network_id = isset( $_POST['network_id'] ) ? sanitize_text_field( wp_unslash( $_POST['network_id'] ) ) : '';
		$label      = isset( $_POST['net_label'] ) ? sanitize_text_field( wp_unslash( $_POST['net_label'] ) ) : '';
		$url        = isset( $_POST['net_url'] ) ? sanitize_url( wp_unslash( $_POST['net_url'] ) ) : '';
		$secret     = isset( $_POST['net_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['net_secret'] ) ) : '';

		$networks = get_site_option( 'site_migrator_networks', [] );

		foreach ( $networks as &$network ) {
			if ( $network['id'] !== $network_id ) {
				continue;
			}

			if ( ! empty( $label ) ) {
				$network['label'] = $label;
			}
			if ( ! empty( $url ) ) {
				$network['rest_base_url'] = untrailingslashit( $url );
			}
			if ( ! empty( $secret ) ) {
				$network['shared_secret'] = wp_hash( $secret );
			}

			break;
		}
		unset( $network );

		update_site_option( 'site_migrator_networks', $networks );

		add_action( 'network_admin_notices', function () {
			echo '<div class="notice notice-success is-dismissible"><p>';
			esc_html_e( 'Network updated.', 'site-migrator' );
			echo '</p></div>';
		} );
	}

	private function remove_network() {
		$network_id = isset( $_POST['network_id'] ) ? sanitize_text_field( wp_unslash( $_POST['network_id'] ) ) : '';
		$networks   = get_site_option( 'site_migrator_networks', [] );

		$networks = array_values(
			array_filter(
				$networks,
				function ( $n ) use ( $network_id ) {
					return $n['id'] !== $network_id;
				}
			)
		);

		update_site_option( 'site_migrator_networks', $networks );

		// Mark dependent site mappings as orphaned.
		$mappings = get_site_option( 'site_migrator_site_maps', [] );
		$changed  = false;

		foreach ( $mappings as &$mapping ) {
			if ( $mapping['destination_network_id'] === $network_id && 'orphaned' !== $mapping['status'] ) {
				$mapping['status'] = 'orphaned';
				$changed           = true;
			}
		}
		unset( $mapping );

		if ( $changed ) {
			update_site_option( 'site_migrator_site_maps', $mappings );
		}

		add_action( 'network_admin_notices', function () {
			echo '<div class="notice notice-success is-dismissible"><p>';
			esc_html_e( 'Network removed.', 'site-migrator' );
			echo '</p></div>';
		} );
	}

	/**
	 * Ping a remote network to verify the connection.
	 *
	 * @param array  $network Network entry.
	 * @param string $secret  Plaintext secret to send.
	 * @return true|\WP_Error
	 */
	public function verify_connection( array $network, string $secret ) {
		$response = wp_remote_get(
			$network['rest_base_url'] . '/ping',
			[
				'headers' => [
					'X-Site-Migrator-Secret' => $secret,
				],
				'timeout' => 15,
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );

		if ( 200 !== $code ) {
			return new \WP_Error(
				'ping_failed',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Ping returned HTTP %d.', 'site-migrator' ),
					$code
				)
			);
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( empty( $body['plugin_version'] ) ) {
			return new \WP_Error( 'invalid_response', __( 'Remote did not return a valid ping response.', 'site-migrator' ) );
		}

		return true;
	}

	/**
	 * AJAX handler: test connection to a network.
	 */
	public function ajax_test_connection() {
		check_ajax_referer( 'site_migrator_admin', '_nonce' );

		if ( ! current_user_can( 'manage_network' ) ) {
			wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'site-migrator' ) ], 403 );
		}

		$network_id = isset( $_POST['network_id'] ) ? sanitize_text_field( wp_unslash( $_POST['network_id'] ) ) : '';
		$networks   = get_site_option( 'site_migrator_networks', [] );
		$target     = null;

		foreach ( $networks as &$network ) {
			if ( $network['id'] === $network_id ) {
				$target = &$network;
				break;
			}
		}
		unset( $network );

		if ( ! $target ) {
			wp_send_json_error( [ 'message' => __( 'Network not found.', 'site-migrator' ) ] );
		}

		// Retrieve stored secret from transient or ask for re-entry.
		$secret = get_site_transient( "site_migrator_secret_{$network_id}" );

		if ( ! $secret && isset( $_POST['secret'] ) ) {
			$secret = sanitize_text_field( wp_unslash( $_POST['secret'] ) );
		}

		if ( ! $secret ) {
			wp_send_json_error( [ 'message' => __( 'Secret not available. Please edit the network and re-enter the secret.', 'site-migrator' ) ] );
		}

		$result = $this->verify_connection( $target, $secret );

		if ( is_wp_error( $result ) ) {
			$target['status'] = 'unreachable';
			update_site_option( 'site_migrator_networks', $networks );
			wp_send_json_error( [ 'message' => $result->get_error_message() ] );
		}

		$target['status']           = 'connected';
		$target['last_verified_at'] = gmdate( 'c' );
		update_site_option( 'site_migrator_networks', $networks );

		wp_send_json_success( [
			'message' => __( 'Connection verified.', 'site-migrator' ),
			'status'  => 'connected',
		] );
	}
}
