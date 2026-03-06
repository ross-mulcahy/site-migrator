<?php
/**
 * Site Mappings page view.
 *
 * @package SiteMigrator
 * @var array $mappings
 * @var array $networks
 * @var array $sites
 * @var array $connected_networks
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap">
	<h1><?php esc_html_e( 'Site Mappings', 'site-migrator' ); ?></h1>

	<table class="wp-list-table widefat fixed striped">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Label', 'site-migrator' ); ?></th>
				<th><?php esc_html_e( 'Source Site', 'site-migrator' ); ?></th>
				<th><?php esc_html_e( 'Dest. Network', 'site-migrator' ); ?></th>
				<th><?php esc_html_e( 'Destination', 'site-migrator' ); ?></th>
				<th><?php esc_html_e( 'Conflict', 'site-migrator' ); ?></th>
				<th><?php esc_html_e( 'Last Migrated', 'site-migrator' ); ?></th>
				<th><?php esc_html_e( 'Status', 'site-migrator' ); ?></th>
				<th><?php esc_html_e( 'Actions', 'site-migrator' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $mappings ) ) : ?>
				<tr>
					<td colspan="8"><?php esc_html_e( 'No site mappings defined.', 'site-migrator' ); ?></td>
				</tr>
			<?php else : ?>
				<?php foreach ( $mappings as $mapping ) :
					$source_site = get_site( $mapping['source_site_id'] );
					$source_name = $source_site
						? get_blog_details( $mapping['source_site_id'] )->blogname . ' (' . $source_site->domain . $source_site->path . ')'
						: __( 'Unknown', 'site-migrator' );

					$dest_network_label = __( 'Unknown', 'site-migrator' );
					foreach ( $networks as $n ) {
						if ( $n['id'] === $mapping['destination_network_id'] ) {
							$dest_network_label = $n['label'];
							break;
						}
					}

					$dest_display = '';
					if ( ! empty( $mapping['destination_domain'] ) ) {
						$dest_display .= $mapping['destination_domain'];
					}
					if ( ! empty( $mapping['destination_path'] ) ) {
						$dest_display .= $mapping['destination_path'];
					}
					if ( empty( $dest_display ) ) {
						$dest_display = __( '(use source)', 'site-migrator' );
					}

					$strategy_labels = [
						'create_new' => __( 'Create New', 'site-migrator' ),
						'overwrite'  => __( 'Overwrite', 'site-migrator' ),
						'skip'       => __( 'Skip', 'site-migrator' ),
					];
					$strategy_label = $strategy_labels[ $mapping['conflict_strategy'] ] ?? $mapping['conflict_strategy'];

					$last_migrated = $mapping['last_migrated_at']
						? human_time_diff( strtotime( $mapping['last_migrated_at'] ), time() ) . ' ' . esc_html__( 'ago', 'site-migrator' )
						: esc_html__( 'Never', 'site-migrator' );
				?>
				<tr>
					<td><?php echo esc_html( $mapping['label'] ); ?></td>
					<td><?php echo esc_html( $source_name ); ?></td>
					<td><?php echo esc_html( $dest_network_label ); ?></td>
					<td><?php echo esc_html( $dest_display ); ?></td>
					<td><?php echo esc_html( $strategy_label ); ?></td>
					<td><?php echo esc_html( $last_migrated ); ?></td>
					<td><?php echo esc_html( ucfirst( $mapping['status'] ) ); ?></td>
					<td>
						<a href="<?php echo esc_url( network_admin_url( 'admin.php?page=site-migrator-migrate&mapping_id=' . $mapping['id'] ) ); ?>"
							class="button button-small">
							<?php esc_html_e( 'Migrate Now', 'site-migrator' ); ?>
						</a>

						<form method="post" style="display: inline;"
							onsubmit="return confirm('<?php echo esc_js( __( 'Delete this mapping?', 'site-migrator' ) ); ?>');">
							<?php wp_nonce_field( 'site_migrator_mapping', 'site_migrator_mapping_nonce' ); ?>
							<input type="hidden" name="sm_action" value="delete_mapping">
							<input type="hidden" name="mapping_id" value="<?php echo esc_attr( $mapping['id'] ); ?>">
							<button type="submit" class="button-link-delete button-small">
								<?php esc_html_e( 'Delete', 'site-migrator' ); ?>
							</button>
						</form>
					</td>
				</tr>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>

	<!-- Add Mapping Form -->
	<div style="margin-top: 20px;">
		<h3>
			<a href="#" onclick="document.getElementById('sm-add-mapping-form').style.display = document.getElementById('sm-add-mapping-form').style.display === 'none' ? 'block' : 'none'; return false;">
				<?php esc_html_e( '+ Add Mapping', 'site-migrator' ); ?>
			</a>
		</h3>

		<div id="sm-add-mapping-form" style="display: none;">
			<form method="post">
				<?php wp_nonce_field( 'site_migrator_mapping', 'site_migrator_mapping_nonce' ); ?>
				<input type="hidden" name="sm_action" value="add_mapping">

				<table class="form-table">
					<tr>
						<th><label for="map_label"><?php esc_html_e( 'Label', 'site-migrator' ); ?></label></th>
						<td><input type="text" id="map_label" name="map_label" class="regular-text" required></td>
					</tr>
					<tr>
						<th><label for="source_site_id"><?php esc_html_e( 'Source Site', 'site-migrator' ); ?></label></th>
						<td>
							<select id="source_site_id" name="source_site_id" required>
								<option value=""><?php esc_html_e( '— Select Site —', 'site-migrator' ); ?></option>
								<?php foreach ( $sites as $site_id ) :
									$details = get_blog_details( $site_id );
									if ( ! $details ) {
										continue;
									}
								?>
									<option value="<?php echo esc_attr( $site_id ); ?>">
										<?php echo esc_html( $details->blogname . ' (' . $details->domain . $details->path . ')' ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th><label for="destination_network_id"><?php esc_html_e( 'Destination Network', 'site-migrator' ); ?></label></th>
						<td>
							<select id="destination_network_id" name="destination_network_id" required>
								<option value=""><?php esc_html_e( '— Select Network —', 'site-migrator' ); ?></option>
								<?php foreach ( $connected_networks as $cn ) : ?>
									<option value="<?php echo esc_attr( $cn['id'] ); ?>">
										<?php echo esc_html( $cn['label'] ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th><label for="destination_domain"><?php esc_html_e( 'Destination Domain', 'site-migrator' ); ?></label></th>
						<td>
							<input type="text" id="destination_domain" name="destination_domain" class="regular-text"
								placeholder="newsite.network-b.com">
							<p class="description"><?php esc_html_e( 'Leave blank to use source domain.', 'site-migrator' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="destination_path"><?php esc_html_e( 'Destination Path', 'site-migrator' ); ?></label></th>
						<td>
							<input type="text" id="destination_path" name="destination_path" class="regular-text"
								placeholder="/new-path/">
							<p class="description"><?php esc_html_e( 'Leave blank to use source path.', 'site-migrator' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="conflict_strategy"><?php esc_html_e( 'Conflict Strategy', 'site-migrator' ); ?></label></th>
						<td>
							<select id="conflict_strategy" name="conflict_strategy">
								<option value="create_new"><?php esc_html_e( 'Create New Site', 'site-migrator' ); ?></option>
								<option value="overwrite"><?php esc_html_e( 'Overwrite Existing', 'site-migrator' ); ?></option>
								<option value="skip"><?php esc_html_e( 'Skip if Exists', 'site-migrator' ); ?></option>
							</select>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Add Mapping', 'site-migrator' ), 'primary' ); ?>
			</form>
		</div>
	</div>
</div>
