<?php
/**
 * Migrate page view — launcher and progress monitoring.
 *
 * @package SiteMigrator
 * @var array  $mappings
 * @var array  $networks
 * @var string $pre_selected
 * @var array  $active_jobs
 * @var array  $history
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap">
	<h1><?php esc_html_e( 'Migrate', 'site-migrator' ); ?></h1>

	<!-- Migration Launcher -->
	<div class="card" style="max-width: 800px;">
		<h2><?php esc_html_e( 'Run Migration', 'site-migrator' ); ?></h2>

		<table class="form-table">
			<tr>
				<th><label for="sm-mapping-select"><?php esc_html_e( 'Site Mapping', 'site-migrator' ); ?></label></th>
				<td>
					<select id="sm-mapping-select">
						<option value=""><?php esc_html_e( '— Select Mapping —', 'site-migrator' ); ?></option>
						<?php foreach ( $mappings as $mapping ) :
							$source_site = get_site( $mapping['source_site_id'] );
							$source_label = $source_site ? $source_site->domain . $source_site->path : __( 'Unknown', 'site-migrator' );

							$dest_label = __( 'Unknown', 'site-migrator' );
							foreach ( $networks as $n ) {
								if ( $n['id'] === $mapping['destination_network_id'] ) {
									$dest_label = $n['label'];
									break;
								}
							}
						?>
							<option value="<?php echo esc_attr( $mapping['id'] ); ?>"
								<?php selected( $mapping['id'], $pre_selected ); ?>>
								<?php echo esc_html( '[' . $mapping['label'] . '] ' . $source_label . ' → ' . $dest_label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( "What's included", 'site-migrator' ); ?></th>
				<td>
					<fieldset>
						<label><input type="checkbox" name="include[]" value="posts" checked> <?php esc_html_e( 'Posts & Pages', 'site-migrator' ); ?></label><br>
						<label><input type="checkbox" name="include[]" value="cpt" checked> <?php esc_html_e( 'Custom Post Types', 'site-migrator' ); ?></label><br>
						<label><input type="checkbox" name="include[]" value="terms" checked> <?php esc_html_e( 'Terms & Taxonomies', 'site-migrator' ); ?></label><br>
						<label><input type="checkbox" name="include[]" value="options" checked> <?php esc_html_e( 'Site Options', 'site-migrator' ); ?></label><br>
						<label><input type="checkbox" name="include[]" value="users" checked> <?php esc_html_e( 'Users & Roles', 'site-migrator' ); ?></label><br>
						<label><input type="checkbox" name="include[]" value="media" checked> <?php esc_html_e( 'Media', 'site-migrator' ); ?></label>
					</fieldset>
				</td>
			</tr>
		</table>

		<p>
			<button type="button" id="sm-dry-run" class="button button-secondary button-hero" disabled>
				<?php esc_html_e( 'Dry Run', 'site-migrator' ); ?>
			</button>
			<button type="button" id="sm-run-migration" class="button button-primary button-hero" disabled>
				<?php esc_html_e( 'Run Migration', 'site-migrator' ); ?>
			</button>
		</p>
		<div id="sm-migration-notice" style="display: none;"></div>
		<div id="sm-dry-run-report" style="display: none; margin-top: 15px;">
			<h3><?php esc_html_e( 'Dry Run Report', 'site-migrator' ); ?></h3>
			<div id="sm-dry-run-content" style="background: #f0f0f1; border: 1px solid #c3c4c7; padding: 15px; max-height: 500px; overflow-y: auto;"></div>
		</div>
	</div>

	<!-- Active Jobs -->
	<h2><?php esc_html_e( 'Active Jobs', 'site-migrator' ); ?></h2>
	<div id="sm-active-jobs">
		<?php if ( empty( $active_jobs ) ) : ?>
			<p><?php esc_html_e( 'No active jobs.', 'site-migrator' ); ?></p>
		<?php else : ?>
			<?php foreach ( $active_jobs as $job ) : ?>
				<?php include SITE_MIGRATOR_DIR . 'admin/views/partials/job-status.php'; ?>
			<?php endforeach; ?>
		<?php endif; ?>
	</div>

	<!-- Migration History -->
	<h2><?php esc_html_e( 'Migration History', 'site-migrator' ); ?></h2>
	<table class="wp-list-table widefat fixed striped">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Job ID', 'site-migrator' ); ?></th>
				<th><?php esc_html_e( 'Started', 'site-migrator' ); ?></th>
				<th><?php esc_html_e( 'Completed', 'site-migrator' ); ?></th>
				<th><?php esc_html_e( 'Status', 'site-migrator' ); ?></th>
				<th><?php esc_html_e( 'Actions', 'site-migrator' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $history ) ) : ?>
				<tr>
					<td colspan="5"><?php esc_html_e( 'No migration history.', 'site-migrator' ); ?></td>
				</tr>
			<?php else : ?>
				<?php foreach ( $history as $h ) : ?>
				<tr>
					<td><code><?php echo esc_html( substr( $h['job_id'], 0, 8 ) ); ?></code></td>
					<td><?php echo esc_html( $h['started_at'] ?? '' ); ?></td>
					<td><?php echo esc_html( $h['completed_at'] ?? '' ); ?></td>
					<td><?php echo esc_html( ucfirst( $h['status'] ) ); ?></td>
					<td>
						<button type="button" class="button button-small sm-view-logs"
							data-job-id="<?php echo esc_attr( $h['job_id'] ); ?>">
							<?php esc_html_e( 'View Logs', 'site-migrator' ); ?>
						</button>
						<?php if ( ! empty( $h['mapping_id'] ) ) : ?>
							<button type="button" class="button button-small sm-rerun"
								data-mapping-id="<?php echo esc_attr( $h['mapping_id'] ); ?>">
								<?php esc_html_e( 'Re-run', 'site-migrator' ); ?>
							</button>
						<?php endif; ?>
					</td>
				</tr>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>

	<!-- Logs Modal -->
	<div id="sm-logs-panel" style="display: none; margin-top: 20px;">
		<h3><?php esc_html_e( 'Job Logs', 'site-migrator' ); ?></h3>
		<pre id="sm-logs-content" style="background: #23282d; color: #eee; padding: 15px; max-height: 400px; overflow-y: auto; font-size: 12px;"></pre>
	</div>
</div>
