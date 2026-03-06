<?php
/**
 * Imports posts, builds ID remap, reassigns terms.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Import;

use SiteMigrator\Util\IdRemapper;
use SiteMigrator\Util\Logger;

class PostImporter {

	/**
	 * Import posts from export data.
	 *
	 * @param array  $posts  Exported posts array.
	 * @param string $job_id Job UUID.
	 */
	public function import( array $posts, string $job_id ) {
		$remapper = IdRemapper::instance();
		$done     = 0;

		// First pass: insert all posts.
		foreach ( $posts as $entry ) {
			if ( (bool) get_site_transient( "site_migrator_cancel_{$job_id}" ) ) {
				return;
			}

			$post_data = $entry['post_data'];
			$post_meta = $entry['post_meta'] ?? [];
			$terms     = $entry['terms'] ?? [];

			// Store original ID for remapping.
			$old_id = $post_data['ID'] ?? null;

			// Remove ID so WordPress generates a new one.
			unset( $post_data['ID'], $post_data['guid'] );

			// Handle parent posts — defer if parent hasn't been imported yet.
			if ( ! empty( $post_data['post_parent'] ) ) {
				$new_parent = $remapper->get_post( $post_data['post_parent'] );
				$post_data['post_parent'] = $new_parent ?: 0;
			}

			$new_id = wp_insert_post( $post_data, true );

			if ( is_wp_error( $new_id ) ) {
				Logger::log( $job_id, 'error', sprintf(
					/* translators: %1$s: post title, %2$s: error message */
					__( 'Failed to insert post "%1$s": %2$s', 'site-migrator' ),
					$post_data['post_title'] ?? '(untitled)',
					$new_id->get_error_message()
				) );
				$done++;
				Importer::update_progress( $job_id, 'posts', $done );
				continue;
			}

			if ( $old_id ) {
				$remapper->add_post( $old_id, $new_id );
			}

			// Import post meta.
			foreach ( $post_meta as $key => $values ) {
				// Skip internal WordPress meta that gets auto-generated.
				if ( '_edit_lock' === $key || '_edit_last' === $key ) {
					continue;
				}

				foreach ( $values as $value ) {
					add_post_meta( $new_id, $key, $value );
				}
			}

			// Assign terms.
			foreach ( $terms as $taxonomy => $term_list ) {
				$new_term_ids = [];

				foreach ( $term_list as $term_info ) {
					$new_term_id = $remapper->get_term( $term_info['term_id'] );

					if ( ! $new_term_id ) {
						// Try finding by slug.
						$found = get_term_by( 'slug', $term_info['slug'], $taxonomy );
						if ( $found ) {
							$new_term_id = $found->term_id;
						}
					}

					if ( $new_term_id ) {
						$new_term_ids[] = (int) $new_term_id;
					}
				}

				if ( ! empty( $new_term_ids ) ) {
					wp_set_object_terms( $new_id, $new_term_ids, $taxonomy );
				}
			}

			$done++;
			Importer::update_progress( $job_id, 'posts', $done );
		}

		// Second pass: fix parent references for posts whose parents came later.
		$this->fix_parents( $posts, $remapper );

		// Third pass: search-replace old IDs in post content.
		$this->remap_content( $remapper );
	}

	/**
	 * Fix posts whose parents were imported after them.
	 */
	private function fix_parents( array $posts, IdRemapper $remapper ) {
		foreach ( $posts as $entry ) {
			$old_id     = $entry['post_data']['ID'] ?? null;
			$old_parent = $entry['post_data']['post_parent'] ?? 0;

			if ( ! $old_id || ! $old_parent ) {
				continue;
			}

			$new_id     = $remapper->get_post( $old_id );
			$new_parent = $remapper->get_post( $old_parent );

			if ( $new_id && $new_parent ) {
				$current = get_post( $new_id );
				if ( $current && (int) $current->post_parent !== (int) $new_parent ) {
					wp_update_post( [
						'ID'          => $new_id,
						'post_parent' => $new_parent,
					] );
				}
			}
		}
	}

	/**
	 * Remap old IDs in post_content for all imported posts.
	 */
	private function remap_content( IdRemapper $remapper ) {
		$post_map = $remapper->get_all_posts();

		if ( empty( $post_map ) ) {
			return;
		}

		foreach ( $post_map as $old_id => $new_id ) {
			$post = get_post( $new_id );
			if ( ! $post ) {
				continue;
			}

			$content = $remapper->remap_block_ids( $post->post_content, $post_map );

			if ( $content !== $post->post_content ) {
				wp_update_post( [
					'ID'           => $new_id,
					'post_content' => $content,
				] );
			}
		}
	}
}
