<?php
/**
 * Orchestrates full site export.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Export;

class Exporter {

	/**
	 * Export a full site package.
	 *
	 * @param int         $site_id    Blog ID to export.
	 * @param string|null $mapping_id Optional mapping UUID.
	 * @return array|\WP_Error Export package or error.
	 */
	public function export( int $site_id, ?string $mapping_id = null ) {
		$site = get_site( $site_id );

		if ( ! $site ) {
			return new \WP_Error( 'site_not_found', __( 'Site not found.', 'site-migrator' ) );
		}

		switch_to_blog( $site_id );

		$post_exporter    = new PostExporter();
		$term_exporter    = new TermExporter();
		$options_exporter = new OptionsExporter();

		$package = [
			'meta' => [
				'site_id'     => $site_id,
				'source_url'  => home_url(),
				'exported_at' => gmdate( 'c' ),
				'version'     => SITE_MIGRATOR_VERSION,
				'mapping_id'  => $mapping_id,
			],
			'posts'          => $post_exporter->export(),
			'terms'          => $term_exporter->export(),
			'options'        => $options_exporter->export(),
			'users'          => $this->export_users(),
			'media_manifest' => $this->export_media_manifest(),
		];

		restore_current_blog();

		return $package;
	}

	/**
	 * Export users with roles on the site.
	 *
	 * @return array
	 */
	private function export_users(): array {
		$users  = get_users( [ 'blog_id' => get_current_blog_id() ] );
		$result = [];

		foreach ( $users as $user ) {
			$result[] = [
				'user_login' => $user->user_login,
				'user_email' => $user->user_email,
				'role'       => ! empty( $user->roles ) ? $user->roles[0] : 'subscriber',
			];
		}

		return $result;
	}

	/**
	 * Build media manifest from attachment posts.
	 *
	 * @return array
	 */
	private function export_media_manifest(): array {
		$attachments = get_posts( [
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => -1,
		] );

		$manifest = [];

		foreach ( $attachments as $attachment ) {
			$manifest[] = [
				'old_id'     => $attachment->ID,
				'source_url' => wp_get_attachment_url( $attachment->ID ),
				'filename'   => basename( get_attached_file( $attachment->ID ) ),
				'alt'        => get_post_meta( $attachment->ID, '_wp_attachment_metadata', true ) ? get_post_meta( $attachment->ID, '_wp_alt_text', true ) : '',
				'caption'    => $attachment->post_excerpt,
			];
		}

		return $manifest;
	}
}
