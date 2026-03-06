<?php
/**
 * Job progress card partial.
 *
 * @package SiteMigrator
 * @var array $job Job status data.
 */

defined( 'ABSPATH' ) || exit;

$job_id      = $job['job_id'] ?? '';
$status      = $job['status'] ?? 'unknown';
$progress    = $job['progress'] ?? [];
$started_at  = $job['started_at'] ?? '';
$mapping_id  = $job['mapping_id'] ?? '';

// Find mapping label.
$mapping_label = '';
if ( $mapping_id ) {
	$mappings = get_site_option( 'site_migrator_site_maps', [] );
	foreach ( $mappings as $m ) {
		if ( $m['id'] === $mapping_id ) {
			$mapping_label = $m['label'];
			break;
		}
	}
}

// Calculate overall progress.
$total_items = 0;
$done_items  = 0;
foreach ( $progress as $step => $counts ) {
	$total_items += $counts['total'] ?? 0;
	$done_items  += $counts['done'] ?? 0;
}
$percent = $total_items > 0 ? round( ( $done_items / $total_items ) * 100 ) : 0;

$time_ago = $started_at ? human_time_diff( strtotime( $started_at ), time() ) . ' ' . esc_html__( 'ago', 'site-migrator' ) : '';
?>
<div class="card sm-job-card" data-job-id="<?php echo esc_attr( $job_id ); ?>" style="max-width: 800px; margin-bottom: 15px;">
	<h3>
		<?php echo esc_html( $mapping_label ?: $job_id ); ?>
		<span style="float: right; font-size: 12px; font-weight: normal;">
			<?php echo esc_html( ucfirst( $status ) ); ?>
			<?php if ( $time_ago ) : ?>
				&mdash; <?php printf( esc_html__( 'started %s', 'site-migrator' ), esc_html( $time_ago ) ); ?>
			<?php endif; ?>
		</span>
	</h3>

	<!-- Overall progress bar -->
	<div style="background: #ddd; border-radius: 4px; height: 20px; margin-bottom: 10px;">
		<div style="background: #0073aa; height: 100%; border-radius: 4px; width: <?php echo esc_attr( $percent ); ?>%; transition: width 0.3s;">
			<span style="color: #fff; font-size: 11px; padding-left: 8px; line-height: 20px;">
				<?php echo esc_html( $percent . '%' ); ?>
			</span>
		</div>
	</div>

	<!-- Per-step progress -->
	<table class="widefat" style="margin-bottom: 10px;">
		<?php foreach ( $progress as $step_name => $counts ) :
			$step_total   = $counts['total'] ?? 0;
			$step_done    = $counts['done'] ?? 0;
			$step_percent = $step_total > 0 ? round( ( $step_done / $step_total ) * 100 ) : 0;

			if ( $step_done >= $step_total && $step_total > 0 ) {
				$step_status = '&#10003; ' . esc_html__( 'Done', 'site-migrator' );
			} elseif ( $step_done > 0 ) {
				$step_status = '&#8635; ' . esc_html__( 'Running', 'site-migrator' );
			} else {
				$step_status = '&#9203; ' . esc_html__( 'Queued', 'site-migrator' );
			}
		?>
		<tr>
			<td style="width: 80px;"><strong><?php echo esc_html( ucfirst( $step_name ) ); ?></strong></td>
			<td style="width: 200px;">
				<div style="background: #ddd; border-radius: 3px; height: 12px;">
					<div style="background: #0073aa; height: 100%; border-radius: 3px; width: <?php echo esc_attr( $step_percent ); ?>%;"></div>
				</div>
			</td>
			<td><?php echo esc_html( "{$step_done}/{$step_total}" ); ?></td>
			<td><?php echo wp_kses_post( $step_status ); ?></td>
		</tr>
		<?php endforeach; ?>
	</table>

	<p>
		<button type="button" class="button button-small sm-view-logs" data-job-id="<?php echo esc_attr( $job_id ); ?>">
			<?php esc_html_e( 'View Logs', 'site-migrator' ); ?>
		</button>
		<?php if ( in_array( $status, [ 'queued', 'running' ], true ) ) : ?>
			<button type="button" class="button button-small sm-cancel-job" data-job-id="<?php echo esc_attr( $job_id ); ?>">
				<?php esc_html_e( 'Cancel', 'site-migrator' ); ?>
			</button>
		<?php endif; ?>
	</p>
</div>
