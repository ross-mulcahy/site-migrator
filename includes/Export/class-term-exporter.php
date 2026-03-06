<?php
/**
 * Exports all taxonomies and terms with metadata.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Export;

class TermExporter {

	/**
	 * Export all terms across all taxonomies.
	 *
	 * @return array
	 */
	public function export(): array {
		$taxonomies = get_taxonomies( [], 'names' );
		$results    = [];

		foreach ( $taxonomies as $taxonomy ) {
			$terms = get_terms( [
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			] );

			if ( is_wp_error( $terms ) || empty( $terms ) ) {
				continue;
			}

			foreach ( $terms as $term ) {
				$term_meta = get_term_meta( $term->term_id );

				foreach ( $term_meta as $key => $values ) {
					$term_meta[ $key ] = array_map( 'maybe_unserialize', $values );
				}

				$results[] = [
					'term' => [
						'term_id'     => $term->term_id,
						'name'        => $term->name,
						'slug'        => $term->slug,
						'taxonomy'    => $term->taxonomy,
						'description' => $term->description,
						'parent'      => $term->parent,
						'parent_slug' => $term->parent ? get_term( $term->parent, $taxonomy )->slug ?? '' : '',
					],
					'term_meta' => $term_meta,
				];
			}
		}

		return $results;
	}
}
