<?php
/**
 * Orchestrates full site import.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Import;

use SiteMigrator\Util\Logger;

class Importer {

	/**
	 * Validate a package without importing. Returns a report of what would happen.
	 *
	 * @param array $package Export package.
	 * @return array|\WP_Error Validation report or error.
	 */
	public function dry_run( array $package ) {
		if ( empty( $package['meta']['version'] ) || version_compare( $package['meta']['version'], '1.0.0', '<' ) ) {
			return new \WP_Error( 'unsupported_version', __( 'Unsupported package version.', 'site-migrator' ) );
		}

		$mapping_id = $package['meta']['mapping_id'] ?? null;
		$warnings   = [];

		// Validate destination resolution.
		$destination = $this->preview_destination( $package, $mapping_id );

		if ( is_wp_error( $destination ) ) {
			return $destination;
		}

		// Validate terms.
		$term_report = $this->validate_terms( $package['terms'] ?? [] );

		// Validate posts.
		$post_report = $this->validate_posts( $package['posts'] ?? [] );

		// Validate options.
		$options_report = $this->validate_options( $package['options'] ?? [] );

		// Validate users.
		$user_report = $this->validate_users( $package['users'] ?? [] );

		// Validate media.
		$media_report = $this->validate_media( $package['media_manifest'] ?? [] );

		return [
			'valid'       => true,
			'destination' => $destination,
			'summary'     => [
				'terms'   => $term_report,
				'posts'   => $post_report,
				'options' => $options_report,
				'users'   => $user_report,
				'media'   => $media_report,
			],
		];
	}

	/**
	 * Preview where the destination site would be created/resolved.
	 *
	 * @param array       $package    Export package.
	 * @param string|null $mapping_id Mapping UUID.
	 * @return array|\WP_Error Destination info or error.
	 */
	private function preview_destination( array $package, ?string $mapping_id ) {
		$mapping  = null;
		$mappings = get_site_option( 'site_migrator_site_maps', [] );

		if ( $mapping_id ) {
			foreach ( $mappings as $m ) {
				if ( $m['id'] === $mapping_id ) {
					$mapping = $m;
					break;
				}
			}
		}

		$strategy = $mapping['conflict_strategy'] ?? 'create_new';
		$domain   = ! empty( $mapping['destination_domain'] ) ? $mapping['destination_domain'] : wp_parse_url( $package['meta']['source_url'], PHP_URL_HOST );
		$path     = ! empty( $mapping['destination_path'] ) ? $mapping['destination_path'] : '/';

		$existing = get_blog_id_from_url( $domain, $path );

		if ( $existing && 'skip' === $strategy ) {
			return new \WP_Error( 'site_exists', __( 'Destination site already exists and conflict strategy is "skip". Import would be skipped.', 'site-migrator' ) );
		}

		return [
			'domain'        => $domain,
			'path'          => $path,
			'strategy'      => $strategy,
			'existing_site' => $existing ? (int) $existing : null,
			'action'        => $existing ? 'overwrite' : 'create_new',
		];
	}

	/**
	 * Validate terms data.
	 *
	 * @param array $terms Terms from package.
	 * @return array Report.
	 */
	private function validate_terms( array $terms ): array {
		$report = [
			'total'              => count( $terms ),
			'existing'           => 0,
			'new'                => 0,
			'missing_taxonomies' => [],
		];

		$seen_taxonomies = [];

		foreach ( $terms as $entry ) {
			$term_data = $entry['term'];
			$taxonomy  = $term_data['taxonomy'];

			if ( ! taxonomy_exists( $taxonomy ) && ! in_array( $taxonomy, $seen_taxonomies, true ) ) {
				$report['missing_taxonomies'][] = $taxonomy;
				$seen_taxonomies[]              = $taxonomy;
			}

			$existing = term_exists( $term_data['slug'], $taxonomy );
			if ( $existing ) {
				$report['existing']++;
			} else {
				$report['new']++;
			}
		}

		return $report;
	}

	/**
	 * Validate posts data.
	 *
	 * @param array $posts Posts from package.
	 * @return array Report.
	 */
	private function validate_posts( array $posts ): array {
		$report = [
			'total'      => count( $posts ),
			'by_type'    => [],
			'by_status'  => [],
			'with_media' => 0,
		];

		foreach ( $posts as $entry ) {
			$post_data = $entry['post_data'];
			$type      = $post_data['post_type'] ?? 'post';
			$status    = $post_data['post_status'] ?? 'publish';

			$report['by_type'][ $type ]     = ( $report['by_type'][ $type ] ?? 0 ) + 1;
			$report['by_status'][ $status ] = ( $report['by_status'][ $status ] ?? 0 ) + 1;

			if ( ! empty( $entry['post_meta']['_thumbnail_id'] ) ) {
				$report['with_media']++;
			}
		}

		return $report;
	}

	/**
	 * Validate options data against the allowlist.
	 *
	 * @param array $options Options from package.
	 * @return array Report.
	 */
	private function validate_options( array $options ): array {
		$allowed = [
			'blogname', 'blogdescription', 'template', 'stylesheet',
			'posts_per_page', 'default_category', 'default_post_format',
			'show_on_front', 'page_on_front', 'page_for_posts',
			'nav_menus', 'sidebars_widgets',
		];

		$included = [];
		$skipped  = [];

		foreach ( array_keys( $options ) as $key ) {
			if ( in_array( $key, $allowed, true ) || 0 === strpos( $key, 'theme_mods_' ) ) {
				$included[] = $key;
			} else {
				$skipped[] = $key;
			}
		}

		return [
			'total'    => count( $options ),
			'included' => $included,
			'skipped'  => $skipped,
		];
	}

	/**
	 * Validate users against the current network.
	 *
	 * @param array $users Users from package.
	 * @return array Report.
	 */
	private function validate_users( array $users ): array {
		$report = [
			'total'    => count( $users ),
			'found'    => 0,
			'missing'  => [],
		];

		foreach ( $users as $user_data ) {
			$existing = get_user_by( 'login', $user_data['user_login'] );

			if ( ! $existing ) {
				$existing = get_user_by( 'email', $user_data['user_email'] );
			}

			if ( $existing ) {
				$report['found']++;
			} else {
				$report['missing'][] = $user_data['user_login'];
			}
		}

		return $report;
	}

	/**
	 * Validate media manifest entries.
	 *
	 * @param array $manifest Media manifest from package.
	 * @return array Report.
	 */
	private function validate_media( array $manifest ): array {
		$report = [
			'total'         => count( $manifest ),
			'missing_urls'  => 0,
		];

		foreach ( $manifest as $media ) {
			if ( empty( $media['source_url'] ) ) {
				$report['missing_urls']++;
			}
		}

		return $report;
	}

	/**
	 * Start an import from a package. Returns job info immediately.
	 *
	 * @param array $package Export package.
	 * @return array|\WP_Error Job info or error.
	 */
	public function start( array $package ) {
		if ( empty( $package['meta']['version'] ) || version_compare( $package['meta']['version'], '1.0.0', '<' ) ) {
			return new \WP_Error( 'unsupported_version', __( 'Unsupported package version.', 'site-migrator' ) );
		}

		$mapping_id = $package['meta']['mapping_id'] ?? null;
		$job_id     = wp_generate_uuid4();

		// Determine destination site.
		$site_id = $this->resolve_destination( $package, $mapping_id );

		if ( is_wp_error( $site_id ) ) {
			return $site_id;
		}

		// Initialize job status.
		$job_status = [
			'job_id'       => $job_id,
			'mapping_id'   => $mapping_id,
			'status'       => 'queued',
			'site_id'      => $site_id,
			'progress'     => [
				'terms' => [
					'total' => count( $package['terms'] ?? [] ),
					'done'  => 0,
				],
				'posts' => [
					'total' => count( $package['posts'] ?? [] ),
					'done'  => 0,
				],
				'media' => [
					'total' => count( $package['media_manifest'] ?? [] ),
					'done'  => 0,
				],
			],
			'errors'       => [],
			'started_at'   => gmdate( 'c' ),
			'completed_at' => null,
		];

		update_site_option( "site_migrator_import_{$job_id}", $job_status );

		// Store the package temporarily for async processing.
		update_site_option( "site_migrator_package_{$job_id}", $package );

		Logger::log( $job_id, 'info', __( 'Import job created.', 'site-migrator' ), [
			'site_id' => $site_id,
		] );

		// Schedule import via Action Scheduler or wp-cron fallback.
		$queue = new Queue();
		$queue->schedule( $job_id, $site_id );

		return [
			'job_id'  => $job_id,
			'site_id' => $site_id,
			'status'  => 'queued',
		];
	}

	/**
	 * Process the import (called by the queue).
	 *
	 * @param string $job_id  Job UUID.
	 * @param int    $site_id Destination blog ID.
	 */
	public function process( string $job_id, int $site_id ) {
		$package = get_site_option( "site_migrator_package_{$job_id}" );

		if ( ! $package ) {
			$this->update_status( $job_id, 'failed' );
			Logger::log( $job_id, 'error', __( 'Package data not found.', 'site-migrator' ) );
			return;
		}

		$this->update_status( $job_id, 'running' );

		switch_to_blog( $site_id );

		// 1. Import terms.
		if ( ! $this->is_cancelled( $job_id ) && ! empty( $package['terms'] ) ) {
			Logger::log( $job_id, 'info', __( 'Importing terms...', 'site-migrator' ) );
			$term_importer = new TermImporter();
			$term_importer->import( $package['terms'], $job_id );
		}

		// 2. Import posts.
		if ( ! $this->is_cancelled( $job_id ) && ! empty( $package['posts'] ) ) {
			Logger::log( $job_id, 'info', __( 'Importing posts...', 'site-migrator' ) );
			$post_importer = new PostImporter();
			$post_importer->import( $package['posts'], $job_id );
		}

		// 3. Import options.
		if ( ! $this->is_cancelled( $job_id ) && ! empty( $package['options'] ) ) {
			Logger::log( $job_id, 'info', __( 'Importing options...', 'site-migrator' ) );
			$options_importer = new OptionsImporter();
			$options_importer->import( $package['options'], $job_id );
		}

		// 4. Import users.
		if ( ! $this->is_cancelled( $job_id ) && ! empty( $package['users'] ) ) {
			Logger::log( $job_id, 'info', __( 'Importing users...', 'site-migrator' ) );
			$this->import_users( $package['users'], $site_id, $job_id );
		}

		// 5. Import media.
		if ( ! $this->is_cancelled( $job_id ) && ! empty( $package['media_manifest'] ) ) {
			Logger::log( $job_id, 'info', __( 'Importing media...', 'site-migrator' ) );
			$media_handler = new MediaHandler();
			$media_handler->import( $package['media_manifest'], $package['meta']['source_url'] ?? '', $job_id );
		}

		restore_current_blog();

		// Clean up package data.
		delete_site_option( "site_migrator_package_{$job_id}" );

		if ( $this->is_cancelled( $job_id ) ) {
			$this->update_status( $job_id, 'cancelled' );
			Logger::log( $job_id, 'info', __( 'Import cancelled by user.', 'site-migrator' ) );
		} else {
			$this->update_status( $job_id, 'complete' );
			Logger::log( $job_id, 'info', __( 'Import completed successfully.', 'site-migrator' ) );
		}
	}

	/**
	 * Resolve the destination blog ID based on mapping config.
	 *
	 * @param array       $package    Export package.
	 * @param string|null $mapping_id Mapping UUID.
	 * @return int|\WP_Error Blog ID or error.
	 */
	private function resolve_destination( array $package, ?string $mapping_id ) {
		$mapping  = null;
		$mappings = get_site_option( 'site_migrator_site_maps', [] );

		if ( $mapping_id ) {
			foreach ( $mappings as $m ) {
				if ( $m['id'] === $mapping_id ) {
					$mapping = $m;
					break;
				}
			}
		}

		$strategy = $mapping['conflict_strategy'] ?? 'create_new';
		$domain   = ! empty( $mapping['destination_domain'] ) ? $mapping['destination_domain'] : wp_parse_url( $package['meta']['source_url'], PHP_URL_HOST );
		$path     = ! empty( $mapping['destination_path'] ) ? $mapping['destination_path'] : '/';

		// Check if site already exists.
		$existing = get_blog_id_from_url( $domain, $path );

		if ( $existing && 'skip' === $strategy ) {
			return new \WP_Error( 'site_exists', __( 'Destination site already exists. Skipping.', 'site-migrator' ) );
		}

		if ( $existing && 'overwrite' === $strategy ) {
			return (int) $existing;
		}

		// Create new site.
		$network = get_network();
		$user_id = get_current_user_id() ?: 1;

		$blog_id = wpmu_create_blog(
			$domain,
			$path,
			$package['options']['blogname'] ?? __( 'Migrated Site', 'site-migrator' ),
			$user_id,
			[ 'public' => 1 ],
			$network->id
		);

		if ( is_wp_error( $blog_id ) ) {
			return $blog_id;
		}

		return (int) $blog_id;
	}

	/**
	 * Import users to the destination site.
	 *
	 * @param array  $users   Users data.
	 * @param int    $site_id Blog ID.
	 * @param string $job_id  Job UUID.
	 */
	private function import_users( array $users, int $site_id, string $job_id ) {
		foreach ( $users as $user_data ) {
			$existing = get_user_by( 'login', $user_data['user_login'] );

			if ( ! $existing ) {
				$existing = get_user_by( 'email', $user_data['user_email'] );
			}

			if ( $existing ) {
				add_user_to_blog( $site_id, $existing->ID, $user_data['role'] );
				Logger::log( $job_id, 'info', sprintf(
					/* translators: %s: user login */
					__( 'Added existing user "%s" to site.', 'site-migrator' ),
					$user_data['user_login']
				) );
			} else {
				Logger::log( $job_id, 'warning', sprintf(
					/* translators: %s: user login */
					__( 'User "%s" not found on this network. Skipped.', 'site-migrator' ),
					$user_data['user_login']
				) );
			}
		}
	}

	/**
	 * Check if the job has been cancelled.
	 *
	 * @param string $job_id Job UUID.
	 * @return bool
	 */
	private function is_cancelled( string $job_id ): bool {
		return (bool) get_site_transient( "site_migrator_cancel_{$job_id}" );
	}

	/**
	 * Update job status.
	 *
	 * @param string $job_id Job UUID.
	 * @param string $status New status.
	 */
	public function update_status( string $job_id, string $status ) {
		$job = get_site_option( "site_migrator_import_{$job_id}", [] );

		if ( empty( $job ) ) {
			return;
		}

		$job['status'] = $status;

		if ( in_array( $status, [ 'complete', 'failed', 'cancelled' ], true ) ) {
			$job['completed_at'] = gmdate( 'c' );
		}

		update_site_option( "site_migrator_import_{$job_id}", $job );
	}

	/**
	 * Update progress for a specific step.
	 *
	 * @param string $job_id Job UUID.
	 * @param string $step   Step name (terms, posts, media).
	 * @param int    $done   Number completed.
	 */
	public static function update_progress( string $job_id, string $step, int $done ) {
		$job = get_site_option( "site_migrator_import_{$job_id}", [] );

		if ( ! empty( $job['progress'][ $step ] ) ) {
			$job['progress'][ $step ]['done'] = $done;
			update_site_option( "site_migrator_import_{$job_id}", $job );
		}
	}
}
