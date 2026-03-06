<?php
/**
 * REST API route registration.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\API;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

class Router {

	const NAMESPACE = 'site-migrator/v1';

	public function register_routes() {
		// Ping — connection verification.
		register_rest_route(
			self::NAMESPACE,
			'/ping',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_ping' ],
				'permission_callback' => [ $this, 'authenticate_shared_secret' ],
			]
		);

		// Export endpoints (source network).
		register_rest_route(
			self::NAMESPACE,
			'/export/(?P<site_id>\d+)',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_export' ],
				'permission_callback' => [ $this, 'authenticate_request' ],
				'args'                => [
					'site_id' => [
						'required'          => true,
						'validate_callback' => function ( $param ) {
							return absint( $param ) > 0;
						},
						'sanitize_callback' => 'absint',
					],
				],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/export/(?P<site_id>\d+)/status',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_export_status' ],
				'permission_callback' => [ $this, 'authenticate_request' ],
				'args'                => [
					'site_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);

		// Import endpoints (destination network).
		register_rest_route(
			self::NAMESPACE,
			'/import',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle_import' ],
				'permission_callback' => [ $this, 'authenticate_request' ],
				'args'                => [
					'dry_run' => [
						'type'              => 'boolean',
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					],
				],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/import/(?P<job_id>[a-f0-9-]+)',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_import_status' ],
				'permission_callback' => [ $this, 'authenticate_request' ],
				'args'                => [
					'job_id' => [
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);
	}

	/**
	 * Authenticate via shared secret header or logged-in network admin.
	 */
	public function authenticate_request( WP_REST_Request $request ) {
		// Check network admin capability first.
		if ( current_user_can( 'manage_network' ) ) {
			return true;
		}

		return $this->authenticate_shared_secret( $request );
	}

	/**
	 * Validate the X-Site-Migrator-Secret header against stored hash.
	 */
	public function authenticate_shared_secret( WP_REST_Request $request ) {
		if ( current_user_can( 'manage_network' ) ) {
			return true;
		}

		$secret = $request->get_header( 'X-Site-Migrator-Secret' );

		if ( empty( $secret ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Missing authentication header.', 'site-migrator' ),
				[ 'status' => 401 ]
			);
		}

		$stored_hash = get_site_option( 'site_migrator_shared_secret', '' );

		if ( empty( $stored_hash ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Shared secret not configured on this network.', 'site-migrator' ),
				[ 'status' => 403 ]
			);
		}

		if ( ! hash_equals( $stored_hash, wp_hash( $secret ) ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Invalid shared secret.', 'site-migrator' ),
				[ 'status' => 403 ]
			);
		}

		return true;
	}

	/**
	 * GET /ping — returns network identity.
	 */
	public function handle_ping( WP_REST_Request $request ) {
		$label = get_site_option( 'site_migrator_network_label', get_network()->site_name );

		return new WP_REST_Response(
			[
				'network_name'   => $label,
				'network_url'    => network_home_url(),
				'plugin_version' => SITE_MIGRATOR_VERSION,
				'timestamp'      => gmdate( 'c' ),
			],
			200
		);
	}

	/**
	 * GET /export/{site_id} — trigger export and return package.
	 */
	public function handle_export( WP_REST_Request $request ) {
		$site_id = $request->get_param( 'site_id' );
		$site    = get_site( $site_id );

		if ( ! $site ) {
			return new WP_Error(
				'site_not_found',
				__( 'Site not found.', 'site-migrator' ),
				[ 'status' => 404 ]
			);
		}

		$exporter = new \SiteMigrator\Export\Exporter();
		$package  = $exporter->export( $site_id, $request->get_param( 'mapping_id' ) );

		if ( is_wp_error( $package ) ) {
			return $package;
		}

		return new WP_REST_Response( $package, 200 );
	}

	/**
	 * GET /export/{site_id}/status — poll export status.
	 */
	public function handle_export_status( WP_REST_Request $request ) {
		$site_id = $request->get_param( 'site_id' );
		$status  = get_site_option( "site_migrator_export_{$site_id}", null );

		if ( null === $status ) {
			return new WP_Error(
				'no_export',
				__( 'No export found for this site.', 'site-migrator' ),
				[ 'status' => 404 ]
			);
		}

		return new WP_REST_Response( $status, 200 );
	}

	/**
	 * POST /import — accept package and queue import job (or dry-run validate).
	 */
	public function handle_import( WP_REST_Request $request ) {
		$package = $request->get_json_params();

		if ( empty( $package['meta'] ) || empty( $package['meta']['version'] ) ) {
			return new WP_Error(
				'invalid_package',
				__( 'Invalid or missing export package.', 'site-migrator' ),
				[ 'status' => 400 ]
			);
		}

		$importer = new \SiteMigrator\Import\Importer();

		if ( $request->get_param( 'dry_run' ) ) {
			$result = $importer->dry_run( $package );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			return new WP_REST_Response( $result, 200 );
		}

		$result = $importer->start( $package );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 202 );
	}

	/**
	 * GET /import/{job_id} — poll import job progress.
	 */
	public function handle_import_status( WP_REST_Request $request ) {
		$job_id = $request->get_param( 'job_id' );
		$status = get_site_option( "site_migrator_import_{$job_id}", null );

		if ( null === $status ) {
			return new WP_Error(
				'job_not_found',
				__( 'Import job not found.', 'site-migrator' ),
				[ 'status' => 404 ]
			);
		}

		return new WP_REST_Response( $status, 200 );
	}
}
