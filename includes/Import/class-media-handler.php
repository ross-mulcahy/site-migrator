<?php
/**
 * Re-fetches media from source and creates attachments.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Import;

use SiteMigrator\Util\IdRemapper;
use SiteMigrator\Util\Logger;

class MediaHandler {

	const BATCH_SIZE = 20;

	/**
	 * Import media from manifest.
	 *
	 * @param array  $manifest   Media manifest entries.
	 * @param string $source_url Source site URL for resolving relative paths.
	 * @param string $job_id     Job UUID.
	 */
	public function import( array $manifest, string $source_url, string $job_id ) {
		$remapper = IdRemapper::instance();
		$done     = 0;

		// Ensure required functions are available.
		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		foreach ( $manifest as $media ) {
			if ( (bool) get_site_transient( "site_migrator_cancel_{$job_id}" ) ) {
				return;
			}

			$old_id     = $media['old_id'];
			$url        = $media['source_url'];
			$filename   = $media['filename'];
			$alt        = $media['alt'] ?? '';
			$caption    = $media['caption'] ?? '';

			// Fetch the file.
			$response = wp_remote_get( $url, [ 'timeout' => 30 ] );

			if ( is_wp_error( $response ) ) {
				Logger::log( $job_id, 'error', sprintf(
					/* translators: %s: media URL */
					__( 'Failed to fetch media: %s', 'site-migrator' ),
					$url
				), [ 'error' => $response->get_error_message() ] );
				$done++;
				Importer::update_progress( $job_id, 'media', $done );
				continue;
			}

			$code = wp_remote_retrieve_response_code( $response );
			if ( 200 !== $code ) {
				Logger::log( $job_id, 'error', sprintf(
					/* translators: %1$s: URL, %2$d: HTTP status code */
					__( 'Media fetch returned HTTP %2$d for %1$s', 'site-migrator' ),
					$url,
					$code
				) );
				$done++;
				Importer::update_progress( $job_id, 'media', $done );
				continue;
			}

			$body = wp_remote_retrieve_body( $response );

			// Create a temp file for sideloading.
			$tmp = wp_tempnam( $filename );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $tmp, $body );

			$file_array = [
				'name'     => $filename,
				'tmp_name' => $tmp,
			];

			$new_id = media_handle_sideload( $file_array, 0, $caption );

			if ( is_wp_error( $new_id ) ) {
				Logger::log( $job_id, 'error', sprintf(
					/* translators: %1$s: filename, %2$s: error message */
					__( 'Failed to sideload "%1$s": %2$s', 'site-migrator' ),
					$filename,
					$new_id->get_error_message()
				) );
				// Clean up temp file if still exists.
				if ( file_exists( $tmp ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
					unlink( $tmp );
				}
				$done++;
				Importer::update_progress( $job_id, 'media', $done );
				continue;
			}

			$remapper->add_post( $old_id, $new_id );

			// Set alt text.
			if ( ! empty( $alt ) ) {
				update_post_meta( $new_id, '_wp_alt_text', $alt );
			}

			$done++;
			Importer::update_progress( $job_id, 'media', $done );
		}

		// Second pass: remap media IDs in post content and meta.
		$this->remap_media_references( $remapper, $source_url );
	}

	/**
	 * Update references to old media URLs and IDs in post content.
	 */
	private function remap_media_references( IdRemapper $remapper, string $source_url ) {
		$post_map = $remapper->get_all_posts();

		if ( empty( $post_map ) ) {
			return;
		}

		// Get all non-attachment posts that were imported.
		foreach ( $post_map as $old_id => $new_id ) {
			$post = get_post( $new_id );

			if ( ! $post || 'attachment' === $post->post_type ) {
				continue;
			}

			$content = $post->post_content;

			// Replace old media URLs with new ones.
			foreach ( $post_map as $old_media_id => $new_media_id ) {
				$new_post = get_post( $new_media_id );
				if ( ! $new_post || 'attachment' !== $new_post->post_type ) {
					continue;
				}

				$new_url = wp_get_attachment_url( $new_media_id );
				if ( ! $new_url ) {
					continue;
				}

				// Remap Gutenberg block attributes.
				$content = $remapper->remap_block_ids( $content, [ $old_media_id => $new_media_id ] );
			}

			if ( $content !== $post->post_content ) {
				wp_update_post( [
					'ID'           => $new_id,
					'post_content' => $content,
				] );
			}
		}
	}
}
