<?php
/**
 * Exports posts, custom post types, and metadata.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Export;

class PostExporter {

	const BATCH_SIZE = 100;

	/**
	 * Export all public posts with meta and term assignments.
	 *
	 * @return array
	 */
	public function export(): array {
		$post_types = get_post_types( [ 'public' => true ], 'names' );

		// Exclude attachments — handled separately in media manifest.
		unset( $post_types['attachment'] );

		$results = [];
		$offset  = 0;

		while ( true ) {
			$query = new \WP_Query( [
				'post_type'      => array_values( $post_types ),
				'post_status'    => [ 'publish', 'draft', 'private' ],
				'posts_per_page' => self::BATCH_SIZE,
				'offset'         => $offset,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			] );

			if ( ! $query->have_posts() ) {
				break;
			}

			foreach ( $query->posts as $post ) {
				$post_data = $post->to_array();

				// Remove fields that should be regenerated on import.
				unset( $post_data['ID'], $post_data['guid'] );

				$post_meta = get_post_meta( $post->ID );

				// Clean up serialized meta.
				foreach ( $post_meta as $key => $values ) {
					$post_meta[ $key ] = array_map( 'maybe_unserialize', $values );
				}

				// Collect assigned terms.
				$taxonomies    = get_object_taxonomies( $post->post_type );
				$assigned_terms = [];

				foreach ( $taxonomies as $taxonomy ) {
					$terms = wp_get_object_terms( $post->ID, $taxonomy, [ 'fields' => 'all' ] );

					if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
						$assigned_terms[ $taxonomy ] = array_map( function ( $term ) {
							return [
								'term_id' => $term->term_id,
								'name'    => $term->name,
								'slug'    => $term->slug,
							];
						}, $terms );
					}
				}

				$results[] = [
					'post_data' => $post_data,
					'post_meta' => $post_meta,
					'terms'     => $assigned_terms,
				];
			}

			$offset += self::BATCH_SIZE;

			if ( $query->post_count < self::BATCH_SIZE ) {
				break;
			}
		}

		return $results;
	}
}
