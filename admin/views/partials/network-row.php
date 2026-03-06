<?php
/**
 * Single connected network row partial.
 *
 * @package SiteMigrator
 * @var array $net Network entry.
 */

defined( 'ABSPATH' ) || exit;

$status_icons = [
	'connected'  => '<span style="color: green;">&#x1F7E2;</span>',
	'unreachable' => '<span style="color: red;">&#x1F534;</span>',
	'unverified' => '<span style="color: orange;">&#x1F7E1;</span>',
];

$status_icon  = $status_icons[ $net['status'] ] ?? $status_icons['unverified'];
$status_label = ucfirst( $net['status'] );

$last_verified = $net['last_verified_at']
	? human_time_diff( strtotime( $net['last_verified_at'] ), time() ) . ' ' . esc_html__( 'ago', 'site-migrator' )
	: esc_html__( 'Never', 'site-migrator' );
?>
<tr id="sm-network-<?php echo esc_attr( $net['id'] ); ?>">
	<td><?php echo esc_html( $net['label'] ); ?></td>
	<td><code><?php echo esc_html( $net['rest_base_url'] ); ?></code></td>
	<td class="sm-status">
		<?php
		echo wp_kses( $status_icon, [ 'span' => [ 'style' => [] ] ] );
		echo ' ' . esc_html( $status_label );
		?>
	</td>
	<td class="sm-last-verified"><?php echo esc_html( $last_verified ); ?></td>
	<td>
		<button type="button" class="button sm-test-connection"
			data-network-id="<?php echo esc_attr( $net['id'] ); ?>">
			<?php esc_html_e( 'Test', 'site-migrator' ); ?>
		</button>

		<a href="#" class="sm-edit-network" data-network-id="<?php echo esc_attr( $net['id'] ); ?>"
			data-label="<?php echo esc_attr( $net['label'] ); ?>"
			data-url="<?php echo esc_attr( $net['rest_base_url'] ); ?>">
			<?php esc_html_e( 'Edit', 'site-migrator' ); ?>
		</a>

		<form method="post" style="display: inline;"
			onsubmit="return confirm('<?php echo esc_js( __( 'Remove this network? Dependent mappings will be marked orphaned.', 'site-migrator' ) ); ?>');">
			<?php wp_nonce_field( 'site_migrator_settings', 'site_migrator_settings_nonce' ); ?>
			<input type="hidden" name="sm_action" value="remove_network">
			<input type="hidden" name="network_id" value="<?php echo esc_attr( $net['id'] ); ?>">
			<button type="submit" class="button-link-delete">
				<?php esc_html_e( 'Remove', 'site-migrator' ); ?>
			</button>
		</form>
	</td>
</tr>
