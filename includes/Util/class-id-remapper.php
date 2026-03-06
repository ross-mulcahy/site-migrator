<?php
/**
 * Maps old post/term/media IDs to new ones. Singleton per request.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Util;

class IdRemapper {

	/** @var self|null */
	private static $instance = null;

	/** @var array<int, int> */
	private $post_map = [];

	/** @var array<int, int> */
	private $term_map = [];

	private function __construct() {}

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Reset the singleton (useful between jobs).
	 */
	public static function reset() {
		self::$instance = null;
	}

	public function add_post( int $old_id, int $new_id ) {
		$this->post_map[ $old_id ] = $new_id;
	}

	public function get_post( int $old_id ): ?int {
		return $this->post_map[ $old_id ] ?? null;
	}

	/** @return array<int, int> */
	public function get_all_posts(): array {
		return $this->post_map;
	}

	public function add_term( int $old_id, int $new_id ) {
		$this->term_map[ $old_id ] = $new_id;
	}

	public function get_term( int $old_id ): ?int {
		return $this->term_map[ $old_id ] ?? null;
	}

	/** @return array<int, int> */
	public function get_all_terms(): array {
		return $this->term_map;
	}

	/**
	 * Remap IDs in Gutenberg block attributes within content.
	 *
	 * Handles patterns like: <!-- wp:image {"id":42} -->
	 *
	 * @param string         $content Content string.
	 * @param array<int,int> $id_map  Old ID => New ID map.
	 * @return string Updated content.
	 */
	public function remap_block_ids( string $content, array $id_map ): string {
		if ( empty( $id_map ) || empty( $content ) ) {
			return $content;
		}

		// Match Gutenberg block comment attributes: {"id":123}
		$content = preg_replace_callback(
			'/<!-- wp:(\w+) (\{[^}]*\}) -->/',
			function ( $matches ) use ( $id_map ) {
				$attrs = json_decode( $matches[2], true );

				if ( ! is_array( $attrs ) ) {
					return $matches[0];
				}

				$changed = false;

				if ( isset( $attrs['id'] ) && isset( $id_map[ $attrs['id'] ] ) ) {
					$attrs['id'] = $id_map[ $attrs['id'] ];
					$changed     = true;
				}

				if ( isset( $attrs['mediaId'] ) && isset( $id_map[ $attrs['mediaId'] ] ) ) {
					$attrs['mediaId'] = $id_map[ $attrs['mediaId'] ];
					$changed          = true;
				}

				if ( ! $changed ) {
					return $matches[0];
				}

				return '<!-- wp:' . $matches[1] . ' ' . wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES ) . ' -->';
			},
			$content
		);

		return $content;
	}

	/**
	 * Remap IDs within potentially serialized data.
	 *
	 * @param mixed          $data   Data to remap.
	 * @param array<int,int> $id_map Old => New ID map.
	 * @return mixed Remapped data.
	 */
	public function remap_serialized( $data, array $id_map ) {
		$unserialized = maybe_unserialize( $data );

		if ( is_array( $unserialized ) ) {
			$unserialized = $this->remap_array( $unserialized, $id_map );
			return maybe_serialize( $unserialized );
		}

		if ( is_int( $unserialized ) && isset( $id_map[ $unserialized ] ) ) {
			return maybe_serialize( $id_map[ $unserialized ] );
		}

		return $data;
	}

	/**
	 * Recursively remap IDs in an array.
	 */
	private function remap_array( array $data, array $id_map ): array {
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = $this->remap_array( $value, $id_map );
			} elseif ( is_int( $value ) && isset( $id_map[ $value ] ) ) {
				$data[ $key ] = $id_map[ $value ];
			}
		}

		return $data;
	}
}
