<?php
/**
 * Settings page view — connected networks and shared secret.
 *
 * @package SiteMigrator
 * @var string $network_label
 * @var bool   $has_secret
 * @var array  $networks
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap">
	<h1><?php esc_html_e( 'Site Migrator Settings', 'site-migrator' ); ?></h1>

	<!-- Section A: This Network -->
	<h2><?php esc_html_e( 'This Network', 'site-migrator' ); ?></h2>

	<form method="post">
		<?php wp_nonce_field( 'site_migrator_settings', 'site_migrator_settings_nonce' ); ?>
		<input type="hidden" name="sm_action" value="save_identity">

		<table class="form-table">
			<tr>
				<th scope="row">
					<label for="network_label"><?php esc_html_e( 'Network Label', 'site-migrator' ); ?></label>
				</th>
				<td>
					<input type="text" id="network_label" name="network_label"
						value="<?php echo esc_attr( $network_label ); ?>" class="regular-text">
					<p class="description">
						<?php esc_html_e( 'Human-readable name shown to remote networks.', 'site-migrator' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="shared_secret"><?php esc_html_e( 'Shared Secret', 'site-migrator' ); ?></label>
				</th>
				<td>
					<?php if ( $has_secret ) : ?>
						<input type="password" id="shared_secret" name="shared_secret"
							value="" class="regular-text" placeholder="&#x2022;&#x2022;&#x2022;&#x2022;&#x2022;&#x2022;&#x2022;&#x2022;">
						<p class="description">
							<?php esc_html_e( 'Leave blank to keep existing secret. Enter a new value to change.', 'site-migrator' ); ?>
						</p>
					<?php else : ?>
						<input type="text" id="shared_secret" name="shared_secret"
							value="" class="regular-text" placeholder="<?php esc_attr_e( 'Enter a shared secret', 'site-migrator' ); ?>">
					<?php endif; ?>
				</td>
			</tr>
		</table>

		<?php submit_button( __( 'Save Settings', 'site-migrator' ) ); ?>
	</form>

	<!-- Regenerate Secret -->
	<form method="post" style="margin-top: -10px;">
		<?php wp_nonce_field( 'site_migrator_settings', 'site_migrator_settings_nonce' ); ?>
		<input type="hidden" name="sm_action" value="regenerate_secret">
		<?php submit_button( __( 'Regenerate Secret', 'site-migrator' ), 'secondary', 'regenerate', false ); ?>
		<p class="description">
			<?php esc_html_e( 'After changing your secret, update it on all networks that connect to this one.', 'site-migrator' ); ?>
		</p>
	</form>

	<hr>

	<!-- Section B: Connected Networks -->
	<h2><?php esc_html_e( 'Connected Networks', 'site-migrator' ); ?></h2>

	<table class="wp-list-table widefat fixed striped" id="sm-networks-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Label', 'site-migrator' ); ?></th>
				<th><?php esc_html_e( 'REST Base URL', 'site-migrator' ); ?></th>
				<th><?php esc_html_e( 'Status', 'site-migrator' ); ?></th>
				<th><?php esc_html_e( 'Last Verified', 'site-migrator' ); ?></th>
				<th><?php esc_html_e( 'Actions', 'site-migrator' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $networks ) ) : ?>
				<tr>
					<td colspan="5"><?php esc_html_e( 'No connected networks yet.', 'site-migrator' ); ?></td>
				</tr>
			<?php else : ?>
				<?php foreach ( $networks as $net ) : ?>
					<?php include SITE_MIGRATOR_DIR . 'admin/views/partials/network-row.php'; ?>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>

	<!-- Add Network Form -->
	<div id="sm-add-network" style="margin-top: 20px;">
		<h3>
			<a href="#" onclick="document.getElementById('sm-add-network-form').style.display = document.getElementById('sm-add-network-form').style.display === 'none' ? 'block' : 'none'; return false;">
				<?php esc_html_e( '+ Add Network', 'site-migrator' ); ?>
			</a>
		</h3>

		<div id="sm-add-network-form" style="display: none;">
			<form method="post">
				<?php wp_nonce_field( 'site_migrator_settings', 'site_migrator_settings_nonce' ); ?>
				<input type="hidden" name="sm_action" value="add_network">

				<table class="form-table">
					<tr>
						<th><label for="net_label"><?php esc_html_e( 'Label', 'site-migrator' ); ?></label></th>
						<td><input type="text" id="net_label" name="net_label" class="regular-text" required></td>
					</tr>
					<tr>
						<th><label for="net_url"><?php esc_html_e( 'REST Base URL', 'site-migrator' ); ?></label></th>
						<td>
							<input type="url" id="net_url" name="net_url" class="regular-text"
								placeholder="https://network-b.com/wp-json/site-migrator/v1" required>
						</td>
					</tr>
					<tr>
						<th><label for="net_secret"><?php esc_html_e( 'Their Shared Secret', 'site-migrator' ); ?></label></th>
						<td>
							<input type="password" id="net_secret" name="net_secret" class="regular-text" required>
							<p class="description">
								<?php esc_html_e( 'The secret configured on the remote network.', 'site-migrator' ); ?>
							</p>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Add & Verify Connection', 'site-migrator' ), 'primary', 'add_network' ); ?>
			</form>
		</div>
	</div>
</div>

<script>
	var siteMigratorAdmin = <?php echo wp_json_encode( [
		'ajaxUrl' => admin_url( 'admin-ajax.php' ),
		'nonce'   => wp_create_nonce( 'site_migrator_admin' ),
	] ); ?>;
</script>
