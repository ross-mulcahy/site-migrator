<?php
/**
 * Imports terms, builds old-to-new ID map.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Import;

use SiteMigrator\Util\IdRemapper;
use SiteMigrator\Util\Logger;

class TermImporter {

	/**
	 * Import terms from export data.
	 *
	 * @param array  $terms  Exported terms array.
	 * @param string $job_id Job UUID.
	 */
	public function import( array $terms, string $job_id ) {
		$remapper = IdRemapper::instance();
		$done     = 0;

		// First pass: insert terms without parents.
		$deferred_parents = [];

		foreach ( $terms as $entry ) {
			$term_data = $entry['term'];
			$term_meta = $entry['term_meta'] ?? [];

			$taxonomy = $term_data['taxonomy'];

			if ( ! taxonomy_exists( $taxonomy ) ) {
				Logger::log( $job_id, 'warning', sprintf(
					/* translators: %s: taxonomy name */
					__( 'Taxonomy "%s" does not exist. Skipping term.', 'site-migrator' ),
					$taxonomy
				) );
				$done++;
				Importer::update_progress( $job_id, 'terms', $done );
				continue;
			}

			// Check if term already exists.
			$existing = term_exists( $term_data['slug'], $taxonomy );

			if ( $existing ) {
				$new_term_id = is_array( $existing ) ? (int) $existing['term_id'] : (int) $existing;
				$remapper->add_term( $term_data['term_id'], $new_term_id );
				$done++;
				Importer::update_progress( $job_id, 'terms', $done );
				continue;
			}

			$args = [
				'slug'        => $term_data['slug'],
				'description' => $term_data['description'] ?? '',
			];

			$result = wp_insert_term( $term_data['name'], $taxonomy, $args );

			if ( is_wp_error( $result ) ) {
				Logger::log( $job_id, 'error', sprintf(
					/* translators: %1$s: term name, %2$s: error message */
					__( 'Failed to insert term "%1$s": %2$s', 'site-migrator' ),
					$term_data['name'],
					$result->get_error_message()
				) );
				$done++;
				Importer::update_progress( $job_id, 'terms', $done );
				continue;
			}

			$new_term_id = $result['term_id'];
			$remapper->add_term( $term_data['term_id'], $new_term_id );

			// Store for parent assignment.
			if ( ! empty( $term_data['parent'] ) ) {
				$deferred_parents[] = [
					'new_term_id'  => $new_term_id,
					'old_parent'   => $term_data['parent'],
					'parent_slug'  => $term_data['parent_slug'] ?? '',
					'taxonomy'     => $taxonomy,
				];
			}

			// Import term meta.
			foreach ( $term_meta as $key => $values ) {
				foreach ( $values as $value ) {
					add_term_meta( $new_term_id, $key, $value );
				}
			}

			$done++;
			Importer::update_progress( $job_id, 'terms', $done );
		}

		// Second pass: assign parents.
		foreach ( $deferred_parents as $dp ) {
			$new_parent = $remapper->get_term( $dp['old_parent'] );

			if ( ! $new_parent && ! empty( $dp['parent_slug'] ) ) {
				$parent_term = get_term_by( 'slug', $dp['parent_slug'], $dp['taxonomy'] );
				if ( $parent_term ) {
					$new_parent = $parent_term->term_id;
				}
			}

			if ( $new_parent ) {
				wp_update_term( $dp['new_term_id'], $dp['taxonomy'], [ 'parent' => $new_parent ] );
			}
		}
	}
}
