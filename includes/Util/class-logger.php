<?php
/**
 * Structured logging to site option, per job.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Util;

class Logger {

	const MAX_ENTRIES = 500;

	/**
	 * Log an entry for a job.
	 *
	 * @param string $job_id  Job UUID.
	 * @param string $level   Log level: info, warning, error.
	 * @param string $message Log message.
	 * @param array  $context Optional context data.
	 */
	public static function log( string $job_id, string $level, string $message, array $context = [] ) {
		$option_key = "site_migrator_log_{$job_id}";
		$logs       = get_site_option( $option_key, [] );

		$logs[] = [
			gmdate( 'c' ),
			$level,
			$message,
			$context,
		];

		// Rotate oldest entries if over limit.
		if ( count( $logs ) > self::MAX_ENTRIES ) {
			$logs = array_slice( $logs, -self::MAX_ENTRIES );
		}

		update_site_option( $option_key, $logs );
	}

	/**
	 * Get log entries for a job.
	 *
	 * @param string $job_id Job UUID.
	 * @param int    $limit  Max entries to return.
	 * @return array
	 */
	public static function get( string $job_id, int $limit = 50 ): array {
		$logs = get_site_option( "site_migrator_log_{$job_id}", [] );

		return array_slice( $logs, -$limit );
	}
}
