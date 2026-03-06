<?php
/**
 * Action Scheduler job management with wp-cron fallback.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Import;

class Queue {

	const HOOK = 'site_migrator_process_import';

	/**
	 * Register the processing hook.
	 */
	public static function register() {
		add_action( self::HOOK, [ __CLASS__, 'handle' ], 10, 2 );
	}

	/**
	 * Schedule an import job.
	 *
	 * @param string $job_id  Job UUID.
	 * @param int    $site_id Destination blog ID.
	 */
	public function schedule( string $job_id, int $site_id ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time(), self::HOOK, [ $job_id, $site_id ], 'site-migrator' );
		} else {
			wp_schedule_single_event( time(), self::HOOK, [ $job_id, $site_id ] );
		}
	}

	/**
	 * Handle the scheduled action.
	 *
	 * @param string $job_id  Job UUID.
	 * @param int    $site_id Destination blog ID.
	 */
	public static function handle( string $job_id, int $site_id ) {
		$importer = new Importer();
		$importer->process( $job_id, $site_id );
	}

	/**
	 * Cancel a running job by setting a transient.
	 *
	 * @param string $job_id Job UUID.
	 */
	public static function cancel( string $job_id ) {
		set_site_transient( "site_migrator_cancel_{$job_id}", true, HOUR_IN_SECONDS );
	}
}
