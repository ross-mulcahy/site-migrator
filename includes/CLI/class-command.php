<?php
/**
 * WP-CLI commands for Site Migrator.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\CLI;

use SiteMigrator\Export\Exporter;
use SiteMigrator\Import\Importer;
use SiteMigrator\Import\Queue;
use SiteMigrator\Util\Logger;
use WP_CLI;
use WP_CLI\Formatter;

/**
 * Migrate sites between WordPress Multisite networks.
 *
 * ## EXAMPLES
 *
 *     # Export site 3 to a JSON file
 *     wp site-migrator export 3 --file=export.json
 *
 *     # Dry-run an import from a JSON file
 *     wp site-migrator import export.json --dry-run
 *
 *     # Run a full migration using a saved mapping
 *     wp site-migrator migrate <mapping-id>
 *
 *     # Check status of an import job
 *     wp site-migrator status <job-id>
 */
class Command extends \WP_CLI_Command {

	/**
	 * Export a site to a JSON package.
	 *
	 * ## OPTIONS
	 *
	 * <site-id>
	 * : The blog ID to export.
	 *
	 * [--file=<file>]
	 * : Write the package to a file instead of stdout.
	 *
	 * [--mapping-id=<uuid>]
	 * : Optional mapping UUID to embed in the package metadata.
	 *
	 * ## EXAMPLES
	 *
	 *     wp site-migrator export 3
	 *     wp site-migrator export 3 --file=site-3-export.json
	 *
	 * @subcommand export
	 */
	public function export( $args, $assoc_args ) {
		$site_id    = absint( $args[0] );
		$mapping_id = $assoc_args['mapping-id'] ?? null;

		$site = get_site( $site_id );
		if ( ! $site ) {
			WP_CLI::error( "Site {$site_id} not found." );
		}

		WP_CLI::log( "Exporting site {$site_id} ({$site->domain}{$site->path})..." );

		$exporter = new Exporter();
		$package  = $exporter->export( $site_id, $mapping_id );

		if ( is_wp_error( $package ) ) {
			WP_CLI::error( $package->get_error_message() );
		}

		$json = wp_json_encode( $package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		if ( ! empty( $assoc_args['file'] ) ) {
			$file = $assoc_args['file'];
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$bytes = file_put_contents( $file, $json );

			if ( false === $bytes ) {
				WP_CLI::error( "Failed to write to {$file}." );
			}

			$post_count  = count( $package['posts'] );
			$term_count  = count( $package['terms'] );
			$media_count = count( $package['media_manifest'] );

			WP_CLI::success( "Exported to {$file} ({$post_count} posts, {$term_count} terms, {$media_count} media)." );
		} else {
			// Output raw JSON to stdout.
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $json;
		}
	}

	/**
	 * Import a site from a JSON package file.
	 *
	 * Runs the import synchronously in the current process (no queue).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to the JSON export package file.
	 *
	 * [--dry-run]
	 * : Validate the package without importing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp site-migrator import export.json
	 *     wp site-migrator import export.json --dry-run
	 *
	 * @subcommand import
	 */
	public function import( $args, $assoc_args ) {
		$file = $args[0];

		if ( ! file_exists( $file ) ) {
			WP_CLI::error( "File not found: {$file}" );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$json = file_get_contents( $file );
		$package = json_decode( $json, true );

		if ( null === $package || empty( $package['meta']['version'] ) ) {
			WP_CLI::error( 'Invalid or corrupt export package.' );
		}

		$importer = new Importer();
		$dry_run  = \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		if ( $dry_run ) {
			WP_CLI::log( 'Running dry-run validation...' );

			$report = $importer->dry_run( $package );

			if ( is_wp_error( $report ) ) {
				WP_CLI::error( $report->get_error_message() );
			}

			$this->render_dry_run_report( $report );
			return;
		}

		// Synchronous import — start and immediately process.
		WP_CLI::log( 'Starting import...' );
		WP_CLI::log( sprintf(
			'Package: %d posts, %d terms, %d media from %s',
			count( $package['posts'] ?? [] ),
			count( $package['terms'] ?? [] ),
			count( $package['media_manifest'] ?? [] ),
			$package['meta']['source_url'] ?? 'unknown'
		) );

		$result = $importer->start( $package );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		$job_id  = $result['job_id'];
		$site_id = $result['site_id'];

		WP_CLI::log( "Job {$job_id} queued for site {$site_id}. Processing synchronously..." );

		$importer->process( $job_id, $site_id );

		$status = get_site_option( "site_migrator_import_{$job_id}", [] );
		$final  = $status['status'] ?? 'unknown';

		if ( 'complete' === $final ) {
			WP_CLI::success( "Import complete. Site ID: {$site_id}, Job: {$job_id}" );
		} else {
			WP_CLI::warning( "Import finished with status: {$final}. Check logs with: wp site-migrator logs {$job_id}" );
		}
	}

	/**
	 * Run a migration using a saved site mapping.
	 *
	 * Exports the source site and POSTs the package to the destination network.
	 *
	 * ## OPTIONS
	 *
	 * <mapping-id>
	 * : UUID of the site mapping to use.
	 *
	 * [--dry-run]
	 * : Export and send as dry-run to the destination (no changes made).
	 *
	 * [--secret=<secret>]
	 * : Shared secret for the destination network. Overrides the stored transient.
	 *
	 * ## EXAMPLES
	 *
	 *     wp site-migrator migrate abc-123-def
	 *     wp site-migrator migrate abc-123-def --dry-run
	 *
	 * @subcommand migrate
	 */
	public function migrate( $args, $assoc_args ) {
		$mapping_id = $args[0];
		$dry_run    = \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		$mappings = get_site_option( 'site_migrator_site_maps', [] );
		$mapping  = null;

		foreach ( $mappings as $m ) {
			if ( $m['id'] === $mapping_id ) {
				$mapping = $m;
				break;
			}
		}

		if ( ! $mapping ) {
			WP_CLI::error( "Mapping {$mapping_id} not found. Use 'wp site-migrator list mappings' to see available mappings." );
		}

		// Find destination network.
		$networks = get_site_option( 'site_migrator_networks', [] );
		$dest_net = null;

		foreach ( $networks as $net ) {
			if ( $net['id'] === $mapping['destination_network_id'] ) {
				$dest_net = $net;
				break;
			}
		}

		if ( ! $dest_net ) {
			WP_CLI::error( 'Destination network not found.' );
		}

		// Export source site.
		$source_site = get_site( $mapping['source_site_id'] );
		if ( ! $source_site ) {
			WP_CLI::error( "Source site {$mapping['source_site_id']} not found." );
		}

		WP_CLI::log( sprintf(
			'Mapping: %s (%s%s -> %s)',
			$mapping['label'],
			$source_site->domain,
			$source_site->path,
			$dest_net['label']
		) );

		WP_CLI::log( "Exporting site {$mapping['source_site_id']}..." );

		$exporter = new Exporter();
		$package  = $exporter->export( $mapping['source_site_id'], $mapping_id );

		if ( is_wp_error( $package ) ) {
			WP_CLI::error( $package->get_error_message() );
		}

		WP_CLI::log( sprintf(
			'Exported %d posts, %d terms, %d media.',
			count( $package['posts'] ),
			count( $package['terms'] ),
			count( $package['media_manifest'] )
		) );

		// Resolve secret.
		$secret = $assoc_args['secret'] ?? null;

		if ( ! $secret ) {
			$secret = get_site_transient( "site_migrator_secret_{$dest_net['id']}" );
		}

		if ( ! $secret ) {
			WP_CLI::error( 'No secret available for the destination network. Pass --secret=<secret> or re-save the network in Settings.' );
		}

		// Send to destination.
		$endpoint = $dest_net['rest_base_url'] . '/import';
		if ( $dry_run ) {
			$endpoint .= '?dry_run=1';
		}

		WP_CLI::log( sprintf( '%s package to %s...', $dry_run ? 'Validating' : 'Sending', $dest_net['rest_base_url'] ) );

		$response = wp_remote_post(
			$endpoint,
			[
				'headers' => [
					'Content-Type'           => 'application/json',
					'X-Site-Migrator-Secret' => $secret,
				],
				'body'    => wp_json_encode( $package ),
				'timeout' => 120,
			]
		);

		if ( is_wp_error( $response ) ) {
			WP_CLI::error( $response->get_error_message() );
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			$msg = $body['message'] ?? "HTTP {$code}";
			WP_CLI::error( "Remote responded: {$msg}" );
		}

		if ( $dry_run ) {
			$this->render_dry_run_report( $body );
			return;
		}

		$job_id = $body['job_id'] ?? 'unknown';
		WP_CLI::success( "Migration started. Remote job ID: {$job_id}" );
		WP_CLI::log( "Poll status with: wp site-migrator status {$job_id} --network-id={$dest_net['id']}" );
	}

	/**
	 * Check the status of an import job.
	 *
	 * ## OPTIONS
	 *
	 * <job-id>
	 * : The import job UUID.
	 *
	 * [--network-id=<uuid>]
	 * : If the job is on a remote network, specify its network UUID to poll remotely.
	 *
	 * [--secret=<secret>]
	 * : Shared secret for the remote network (if polling remotely).
	 *
	 * [--format=<format>]
	 * : Output format. Accepts: table, json, yaml. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp site-migrator status abc-job-id
	 *     wp site-migrator status abc-job-id --network-id=net-uuid --secret=s3cret
	 *
	 * @subcommand status
	 */
	public function status( $args, $assoc_args ) {
		$job_id     = $args[0];
		$network_id = $assoc_args['network-id'] ?? null;
		$format     = $assoc_args['format'] ?? 'table';

		// Check local first.
		$status = get_site_option( "site_migrator_import_{$job_id}" );

		if ( ! $status && $network_id ) {
			$status = $this->poll_remote_job( $job_id, $network_id, $assoc_args['secret'] ?? null );
		}

		if ( ! $status ) {
			// Check tracked jobs.
			$tracked = get_site_option( "site_migrator_tracked_job_{$job_id}" );
			if ( $tracked ) {
				$secret = $assoc_args['secret'] ?? get_site_transient( "site_migrator_secret_{$tracked['network_id']}" );
				$status = $this->poll_remote_job( $job_id, $tracked['network_id'], $secret );
			}
		}

		if ( ! $status ) {
			WP_CLI::error( "Job {$job_id} not found locally or remotely." );
		}

		if ( 'json' === $format ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo wp_json_encode( $status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
			return;
		}

		// Table output.
		WP_CLI::log( '' );
		WP_CLI::log( "Job:        {$status['job_id']}" );
		WP_CLI::log( "Status:     {$status['status']}" );
		WP_CLI::log( "Site ID:    " . ( $status['site_id'] ?? 'N/A' ) );
		WP_CLI::log( "Started:    " . ( $status['started_at'] ?? 'N/A' ) );
		WP_CLI::log( "Completed:  " . ( $status['completed_at'] ?? 'N/A' ) );

		if ( ! empty( $status['progress'] ) ) {
			WP_CLI::log( '' );
			WP_CLI::log( 'Progress:' );

			$rows = [];
			foreach ( $status['progress'] as $step => $counts ) {
				$total   = $counts['total'] ?? 0;
				$done    = $counts['done'] ?? 0;
				$percent = $total > 0 ? round( ( $done / $total ) * 100 ) : 0;

				$rows[] = [
					'step'     => ucfirst( $step ),
					'done'     => $done,
					'total'    => $total,
					'progress' => "{$percent}%",
				];
			}

			$formatter = new Formatter( $assoc_args, [ 'step', 'done', 'total', 'progress' ] );
			$formatter->display_items( $rows );
		}
	}

	/**
	 * View logs for an import job.
	 *
	 * ## OPTIONS
	 *
	 * <job-id>
	 * : The import job UUID.
	 *
	 * [--limit=<number>]
	 * : Number of log entries to show. Default: 50.
	 *
	 * [--level=<level>]
	 * : Filter by log level: info, warning, error.
	 *
	 * [--format=<format>]
	 * : Output format. Accepts: table, json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp site-migrator logs abc-job-id
	 *     wp site-migrator logs abc-job-id --limit=100 --level=error
	 *
	 * @subcommand logs
	 */
	public function logs( $args, $assoc_args ) {
		$job_id = $args[0];
		$limit  = absint( $assoc_args['limit'] ?? 50 );
		$level  = $assoc_args['level'] ?? null;
		$format = $assoc_args['format'] ?? 'table';

		$logs = Logger::get( $job_id, $limit );

		if ( empty( $logs ) ) {
			WP_CLI::warning( "No logs found for job {$job_id}." );
			return;
		}

		// Filter by level if specified.
		if ( $level ) {
			$logs = array_values( array_filter( $logs, function ( $entry ) use ( $level ) {
				return ( $entry[1] ?? '' ) === $level;
			} ) );
		}

		if ( 'json' === $format ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo wp_json_encode( $logs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
			return;
		}

		$rows = [];
		foreach ( $logs as $entry ) {
			$rows[] = [
				'timestamp' => $entry[0] ?? '',
				'level'     => strtoupper( $entry[1] ?? '' ),
				'message'   => $entry[2] ?? '',
			];
		}

		$formatter = new Formatter( $assoc_args, [ 'timestamp', 'level', 'message' ] );
		$formatter->display_items( $rows );
	}

	/**
	 * Cancel a running import job.
	 *
	 * ## OPTIONS
	 *
	 * <job-id>
	 * : The import job UUID to cancel.
	 *
	 * ## EXAMPLES
	 *
	 *     wp site-migrator cancel abc-job-id
	 *
	 * @subcommand cancel
	 */
	public function cancel( $args, $assoc_args ) {
		$job_id = $args[0];

		Queue::cancel( $job_id );
		WP_CLI::success( "Cancellation requested for job {$job_id}." );
	}

	/**
	 * List configured networks, site mappings, or jobs.
	 *
	 * ## OPTIONS
	 *
	 * <type>
	 * : What to list. Accepts: networks, mappings, jobs.
	 *
	 * [--format=<format>]
	 * : Output format. Accepts: table, json, csv, yaml. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp site-migrator list networks
	 *     wp site-migrator list mappings
	 *     wp site-migrator list jobs
	 *     wp site-migrator list networks --format=json
	 *
	 * @subcommand list
	 */
	public function list_( $args, $assoc_args ) {
		$type   = $args[0];
		$format = $assoc_args['format'] ?? 'table';

		switch ( $type ) {
			case 'networks':
				$this->list_networks( $assoc_args );
				break;
			case 'mappings':
				$this->list_mappings( $assoc_args );
				break;
			case 'jobs':
				$this->list_jobs( $assoc_args );
				break;
			default:
				WP_CLI::error( "Unknown type '{$type}'. Use: networks, mappings, or jobs." );
		}
	}

	/**
	 * List connected networks.
	 */
	private function list_networks( array $assoc_args ) {
		$networks = get_site_option( 'site_migrator_networks', [] );

		if ( empty( $networks ) ) {
			WP_CLI::warning( 'No connected networks.' );
			return;
		}

		$rows = [];
		foreach ( $networks as $net ) {
			$rows[] = [
				'id'            => $net['id'],
				'label'         => $net['label'],
				'rest_base_url' => $net['rest_base_url'],
				'status'        => $net['status'],
				'last_verified' => $net['last_verified_at'] ?? 'never',
			];
		}

		$formatter = new Formatter( $assoc_args, [ 'id', 'label', 'rest_base_url', 'status', 'last_verified' ] );
		$formatter->display_items( $rows );
	}

	/**
	 * List site mappings.
	 */
	private function list_mappings( array $assoc_args ) {
		$mappings = get_site_option( 'site_migrator_site_maps', [] );
		$networks = get_site_option( 'site_migrator_networks', [] );

		if ( empty( $mappings ) ) {
			WP_CLI::warning( 'No site mappings.' );
			return;
		}

		$net_labels = [];
		foreach ( $networks as $net ) {
			$net_labels[ $net['id'] ] = $net['label'];
		}

		$rows = [];
		foreach ( $mappings as $mapping ) {
			$source_site = get_site( $mapping['source_site_id'] );
			$source      = $source_site ? $source_site->domain . $source_site->path : 'unknown';

			$rows[] = [
				'id'              => $mapping['id'],
				'label'           => $mapping['label'],
				'source'          => $source,
				'dest_network'    => $net_labels[ $mapping['destination_network_id'] ] ?? 'unknown',
				'dest_domain'     => $mapping['destination_domain'] ?: '(source)',
				'dest_path'       => $mapping['destination_path'] ?: '(source)',
				'strategy'        => $mapping['conflict_strategy'],
				'status'          => $mapping['status'],
				'last_migrated'   => $mapping['last_migrated_at'] ?? 'never',
			];
		}

		$formatter = new Formatter( $assoc_args, [ 'id', 'label', 'source', 'dest_network', 'dest_domain', 'dest_path', 'strategy', 'status', 'last_migrated' ] );
		$formatter->display_items( $rows );
	}

	/**
	 * List tracked import jobs.
	 */
	private function list_jobs( array $assoc_args ) {
		$job_ids = get_site_option( 'site_migrator_active_jobs', [] );

		if ( empty( $job_ids ) ) {
			WP_CLI::warning( 'No tracked jobs.' );
			return;
		}

		$rows = [];
		foreach ( $job_ids as $job_id ) {
			$status = get_site_option( "site_migrator_import_{$job_id}" );

			if ( $status ) {
				$rows[] = [
					'job_id'     => $status['job_id'],
					'site_id'    => $status['site_id'] ?? 'N/A',
					'status'     => $status['status'],
					'started'    => $status['started_at'] ?? '',
					'completed'  => $status['completed_at'] ?? '',
				];
			} else {
				$tracked = get_site_option( "site_migrator_tracked_job_{$job_id}" );
				if ( $tracked ) {
					$rows[] = [
						'job_id'     => $tracked['job_id'],
						'site_id'    => 'remote',
						'status'     => 'tracked',
						'started'    => $tracked['started_at'] ?? '',
						'completed'  => '',
					];
				}
			}
		}

		$formatter = new Formatter( $assoc_args, [ 'job_id', 'site_id', 'status', 'started', 'completed' ] );
		$formatter->display_items( $rows );
	}

	/**
	 * Poll a remote network for job status.
	 *
	 * @param string      $job_id     Job UUID.
	 * @param string      $network_id Network UUID.
	 * @param string|null $secret     Shared secret.
	 * @return array|null Job status or null.
	 */
	private function poll_remote_job( string $job_id, string $network_id, ?string $secret = null ): ?array {
		$networks = get_site_option( 'site_migrator_networks', [] );
		$target   = null;

		foreach ( $networks as $net ) {
			if ( $net['id'] === $network_id ) {
				$target = $net;
				break;
			}
		}

		if ( ! $target ) {
			return null;
		}

		if ( ! $secret ) {
			$secret = get_site_transient( "site_migrator_secret_{$network_id}" );
		}

		$response = wp_remote_get(
			$target['rest_base_url'] . '/import/' . $job_id,
			[
				'headers' => $secret ? [ 'X-Site-Migrator-Secret' => $secret ] : [],
				'timeout' => 15,
			]
		);

		if ( is_wp_error( $response ) ) {
			WP_CLI::warning( 'Remote poll failed: ' . $response->get_error_message() );
			return null;
		}

		$code = wp_remote_retrieve_response_code( $response );

		if ( 200 !== $code ) {
			return null;
		}

		return json_decode( wp_remote_retrieve_body( $response ), true );
	}

	/**
	 * Render a dry-run validation report to the terminal.
	 *
	 * @param array $report Dry-run report from Importer::dry_run().
	 */
	private function render_dry_run_report( array $report ) {
		WP_CLI::log( '' );
		WP_CLI::success( 'Dry-run validation passed. No changes were made.' );
		WP_CLI::log( '' );

		// Destination.
		if ( ! empty( $report['destination'] ) ) {
			$dest = $report['destination'];
			WP_CLI::log( '--- Destination ---' );
			WP_CLI::log( "  Domain:   {$dest['domain']}" );
			WP_CLI::log( "  Path:     {$dest['path']}" );
			WP_CLI::log( "  Strategy: {$dest['strategy']}" );
			WP_CLI::log( "  Action:   {$dest['action']}" );

			if ( $dest['existing_site'] ) {
				WP_CLI::log( "  Existing: Site ID {$dest['existing_site']}" );
			}
		}

		$summary = $report['summary'] ?? [];

		// Posts.
		if ( ! empty( $summary['posts'] ) ) {
			$p = $summary['posts'];
			WP_CLI::log( '' );
			WP_CLI::log( "--- Posts ({$p['total']} total) ---" );

			if ( ! empty( $p['by_type'] ) ) {
				foreach ( $p['by_type'] as $type => $count ) {
					WP_CLI::log( "  {$type}: {$count}" );
				}
			}
			if ( ! empty( $p['by_status'] ) ) {
				foreach ( $p['by_status'] as $status => $count ) {
					WP_CLI::log( "  Status {$status}: {$count}" );
				}
			}
		}

		// Terms.
		if ( ! empty( $summary['terms'] ) ) {
			$t = $summary['terms'];
			WP_CLI::log( '' );
			WP_CLI::log( "--- Terms ({$t['total']} total) ---" );
			WP_CLI::log( "  New:      {$t['new']}" );
			WP_CLI::log( "  Existing: {$t['existing']}" );

			if ( ! empty( $t['missing_taxonomies'] ) ) {
				WP_CLI::warning( '  Missing taxonomies: ' . implode( ', ', $t['missing_taxonomies'] ) );
			}
		}

		// Options.
		if ( ! empty( $summary['options'] ) ) {
			$o = $summary['options'];
			WP_CLI::log( '' );
			WP_CLI::log( "--- Options ({$o['total']} total) ---" );

			if ( ! empty( $o['included'] ) ) {
				WP_CLI::log( '  Will import: ' . implode( ', ', $o['included'] ) );
			}
			if ( ! empty( $o['skipped'] ) ) {
				WP_CLI::warning( '  Skipped (not in allowlist): ' . implode( ', ', $o['skipped'] ) );
			}
		}

		// Users.
		if ( ! empty( $summary['users'] ) ) {
			$u = $summary['users'];
			WP_CLI::log( '' );
			WP_CLI::log( "--- Users ({$u['total']} total) ---" );
			WP_CLI::log( "  Found on network: {$u['found']}" );

			if ( ! empty( $u['missing'] ) ) {
				WP_CLI::warning( '  Not found (will skip): ' . implode( ', ', $u['missing'] ) );
			}
		}

		// Media.
		if ( ! empty( $summary['media'] ) ) {
			$m = $summary['media'];
			WP_CLI::log( '' );
			WP_CLI::log( "--- Media ({$m['total']} total) ---" );

			if ( $m['missing_urls'] > 0 ) {
				WP_CLI::warning( "  {$m['missing_urls']} item(s) missing source URL." );
			} else {
				WP_CLI::log( '  All entries have source URLs.' );
			}
		}

		WP_CLI::log( '' );
	}
}
