<?php
/**
 * Tests for the PostImporter class.
 *
 * @package SiteMigrator
 */

namespace SiteMigrator\Tests;

use SiteMigrator\Import\PostImporter;
use SiteMigrator\Import\Importer;
use SiteMigrator\Util\IdRemapper;
use SiteMigrator\Util\Logger;
use WP_UnitTestCase;

class Test_Post_Importer extends WP_UnitTestCase {

	/** @var PostImporter */
	private $importer;

	/** @var string */
	private $job_id;

	public function set_up() {
		parent::set_up();

		IdRemapper::reset();
		$this->importer = new PostImporter();
		$this->job_id   = wp_generate_uuid4();

		// Initialize job status so update_progress doesn't bail.
		update_site_option( "site_migrator_import_{$this->job_id}", [
			'job_id'   => $this->job_id,
			'status'   => 'running',
			'progress' => [
				'posts' => [ 'total' => 0, 'done' => 0 ],
			],
		] );
	}

	public function tear_down() {
		delete_site_option( "site_migrator_import_{$this->job_id}" );
		delete_site_option( "site_migrator_log_{$this->job_id}" );
		delete_site_transient( "site_migrator_cancel_{$this->job_id}" );
		IdRemapper::reset();

		parent::tear_down();
	}

	/**
	 * Helper to build a minimal post entry for the import payload.
	 */
	private function make_post_entry( array $overrides = [], array $meta = [], array $terms = [] ): array {
		$defaults = [
			'ID'           => 100,
			'post_title'   => 'Test Post',
			'post_content' => 'Hello world.',
			'post_status'  => 'publish',
			'post_type'    => 'post',
			'post_parent'  => 0,
		];

		return [
			'post_data' => array_merge( $defaults, $overrides ),
			'post_meta' => $meta,
			'terms'     => $terms,
		];
	}

	public function test_imports_single_post() {
		$posts = [ $this->make_post_entry() ];

		$this->importer->import( $posts, $this->job_id );

		$remapper = IdRemapper::instance();
		$new_id   = $remapper->get_post( 100 );

		$this->assertNotNull( $new_id, 'Old ID 100 should be remapped.' );
		$this->assertNotEquals( 100, $new_id, 'New ID should differ from old ID.' );

		$post = get_post( $new_id );
		$this->assertInstanceOf( \WP_Post::class, $post );
		$this->assertSame( 'Test Post', $post->post_title );
		$this->assertSame( 'Hello world.', $post->post_content );
		$this->assertSame( 'publish', $post->post_status );
	}

	public function test_imports_multiple_posts() {
		$posts = [
			$this->make_post_entry( [ 'ID' => 10, 'post_title' => 'First' ] ),
			$this->make_post_entry( [ 'ID' => 20, 'post_title' => 'Second' ] ),
			$this->make_post_entry( [ 'ID' => 30, 'post_title' => 'Third' ] ),
		];

		$this->importer->import( $posts, $this->job_id );

		$remapper = IdRemapper::instance();

		$this->assertNotNull( $remapper->get_post( 10 ) );
		$this->assertNotNull( $remapper->get_post( 20 ) );
		$this->assertNotNull( $remapper->get_post( 30 ) );

		$this->assertSame( 'First', get_post( $remapper->get_post( 10 ) )->post_title );
		$this->assertSame( 'Second', get_post( $remapper->get_post( 20 ) )->post_title );
		$this->assertSame( 'Third', get_post( $remapper->get_post( 30 ) )->post_title );
	}

	public function test_imports_draft_and_private_posts() {
		$posts = [
			$this->make_post_entry( [ 'ID' => 10, 'post_status' => 'draft', 'post_title' => 'Draft' ] ),
			$this->make_post_entry( [ 'ID' => 20, 'post_status' => 'private', 'post_title' => 'Private' ] ),
		];

		$this->importer->import( $posts, $this->job_id );

		$remapper = IdRemapper::instance();

		$this->assertSame( 'draft', get_post( $remapper->get_post( 10 ) )->post_status );
		$this->assertSame( 'private', get_post( $remapper->get_post( 20 ) )->post_status );
	}

	public function test_imports_post_meta() {
		$posts = [
			$this->make_post_entry(
				[ 'ID' => 100 ],
				[
					'custom_key'   => [ 'custom_value' ],
					'another_meta' => [ 'value_one', 'value_two' ],
				]
			),
		];

		$this->importer->import( $posts, $this->job_id );

		$new_id = IdRemapper::instance()->get_post( 100 );

		$this->assertSame( 'custom_value', get_post_meta( $new_id, 'custom_key', true ) );

		$multi = get_post_meta( $new_id, 'another_meta', false );
		$this->assertCount( 2, $multi );
		$this->assertContains( 'value_one', $multi );
		$this->assertContains( 'value_two', $multi );
	}

	public function test_skips_edit_lock_and_edit_last_meta() {
		$posts = [
			$this->make_post_entry(
				[ 'ID' => 100 ],
				[
					'_edit_lock'   => [ '1709715600:1' ],
					'_edit_last'   => [ '1' ],
					'keep_this'    => [ 'yes' ],
				]
			),
		];

		$this->importer->import( $posts, $this->job_id );

		$new_id = IdRemapper::instance()->get_post( 100 );

		$this->assertEmpty( get_post_meta( $new_id, '_edit_lock', true ) );
		$this->assertEmpty( get_post_meta( $new_id, '_edit_last', true ) );
		$this->assertSame( 'yes', get_post_meta( $new_id, 'keep_this', true ) );
	}

	public function test_assigns_terms_via_remapper() {
		// Pre-create a category and register it in the remapper.
		$cat_id = self::factory()->category->create( [ 'name' => 'Imported Cat', 'slug' => 'imported-cat' ] );
		IdRemapper::instance()->add_term( 500, $cat_id );

		$posts = [
			$this->make_post_entry(
				[ 'ID' => 100 ],
				[],
				[
					'category' => [
						[ 'term_id' => 500, 'name' => 'Imported Cat', 'slug' => 'imported-cat' ],
					],
				]
			),
		];

		$this->importer->import( $posts, $this->job_id );

		$new_id    = IdRemapper::instance()->get_post( 100 );
		$term_ids  = wp_get_object_terms( $new_id, 'category', [ 'fields' => 'ids' ] );

		$this->assertContains( $cat_id, $term_ids );
	}

	public function test_assigns_terms_by_slug_fallback() {
		// Create a tag but do NOT register it in the remapper.
		$tag_id = self::factory()->tag->create( [ 'name' => 'Existing Tag', 'slug' => 'existing-tag' ] );

		$posts = [
			$this->make_post_entry(
				[ 'ID' => 100 ],
				[],
				[
					'post_tag' => [
						[ 'term_id' => 999, 'name' => 'Existing Tag', 'slug' => 'existing-tag' ],
					],
				]
			),
		];

		$this->importer->import( $posts, $this->job_id );

		$new_id   = IdRemapper::instance()->get_post( 100 );
		$tag_ids  = wp_get_object_terms( $new_id, 'post_tag', [ 'fields' => 'ids' ] );

		$this->assertContains( $tag_id, $tag_ids );
	}

	public function test_resolves_parent_when_parent_imported_first() {
		// Parent is listed before child, so it gets imported first.
		$posts = [
			$this->make_post_entry( [ 'ID' => 50, 'post_title' => 'Parent', 'post_parent' => 0 ] ),
			$this->make_post_entry( [ 'ID' => 51, 'post_title' => 'Child', 'post_parent' => 50 ] ),
		];

		$this->importer->import( $posts, $this->job_id );

		$remapper   = IdRemapper::instance();
		$new_parent = $remapper->get_post( 50 );
		$new_child  = $remapper->get_post( 51 );

		$child_post = get_post( $new_child );
		$this->assertEquals( $new_parent, $child_post->post_parent );
	}

	public function test_fixes_parent_when_parent_imported_after_child() {
		// Child listed before parent — first pass sets parent to 0, second pass fixes it.
		$posts = [
			$this->make_post_entry( [ 'ID' => 51, 'post_title' => 'Child', 'post_parent' => 50 ] ),
			$this->make_post_entry( [ 'ID' => 50, 'post_title' => 'Parent', 'post_parent' => 0 ] ),
		];

		$this->importer->import( $posts, $this->job_id );

		$remapper   = IdRemapper::instance();
		$new_parent = $remapper->get_post( 50 );
		$new_child  = $remapper->get_post( 51 );

		$child_post = get_post( $new_child );
		$this->assertEquals( $new_parent, $child_post->post_parent );
	}

	public function test_remaps_gutenberg_block_ids_in_content() {
		// Import an image attachment entry first to populate the remapper.
		$posts = [
			$this->make_post_entry( [
				'ID'           => 42,
				'post_title'   => 'Image',
				'post_type'    => 'post',
				'post_content' => '',
			] ),
			$this->make_post_entry( [
				'ID'           => 200,
				'post_title'   => 'Post With Block',
				'post_content' => '<!-- wp:image {"id":42} --><figure></figure><!-- /wp:image -->',
			] ),
		];

		$this->importer->import( $posts, $this->job_id );

		$remapper    = IdRemapper::instance();
		$new_image   = $remapper->get_post( 42 );
		$new_post_id = $remapper->get_post( 200 );

		$post    = get_post( $new_post_id );
		$content = $post->post_content;

		$this->assertStringContainsString( '"id":' . $new_image, $content );
		$this->assertStringNotContainsString( '"id":42', $content );
	}

	public function test_remaps_media_id_block_attribute() {
		$posts = [
			$this->make_post_entry( [
				'ID'           => 55,
				'post_title'   => 'Video',
				'post_content' => '',
			] ),
			$this->make_post_entry( [
				'ID'           => 300,
				'post_title'   => 'Cover Block Post',
				'post_content' => '<!-- wp:cover {"mediaId":55} --><div></div><!-- /wp:cover -->',
			] ),
		];

		$this->importer->import( $posts, $this->job_id );

		$remapper  = IdRemapper::instance();
		$new_media = $remapper->get_post( 55 );
		$new_post  = $remapper->get_post( 300 );

		$content = get_post( $new_post )->post_content;

		$this->assertStringContainsString( '"mediaId":' . $new_media, $content );
		$this->assertStringNotContainsString( '"mediaId":55', $content );
	}

	public function test_updates_progress() {
		$posts = [
			$this->make_post_entry( [ 'ID' => 1 ] ),
			$this->make_post_entry( [ 'ID' => 2 ] ),
			$this->make_post_entry( [ 'ID' => 3 ] ),
		];

		$this->importer->import( $posts, $this->job_id );

		$job = get_site_option( "site_migrator_import_{$this->job_id}" );
		$this->assertSame( 3, $job['progress']['posts']['done'] );
	}

	public function test_cancellation_stops_import() {
		$posts = [
			$this->make_post_entry( [ 'ID' => 1, 'post_title' => 'First' ] ),
			$this->make_post_entry( [ 'ID' => 2, 'post_title' => 'Second' ] ),
			$this->make_post_entry( [ 'ID' => 3, 'post_title' => 'Third' ] ),
		];

		// Set cancellation transient before running.
		set_site_transient( "site_migrator_cancel_{$this->job_id}", true, 60 );

		$this->importer->import( $posts, $this->job_id );

		$remapper = IdRemapper::instance();

		// No posts should have been imported since cancellation was set before start.
		$this->assertNull( $remapper->get_post( 1 ) );
		$this->assertNull( $remapper->get_post( 2 ) );
		$this->assertNull( $remapper->get_post( 3 ) );
	}

	public function test_imports_page_post_type() {
		$posts = [
			$this->make_post_entry( [
				'ID'         => 100,
				'post_title' => 'About Us',
				'post_type'  => 'page',
			] ),
		];

		$this->importer->import( $posts, $this->job_id );

		$new_id = IdRemapper::instance()->get_post( 100 );
		$post   = get_post( $new_id );

		$this->assertSame( 'page', $post->post_type );
		$this->assertSame( 'About Us', $post->post_title );
	}

	public function test_strips_id_and_guid_before_insert() {
		$posts = [
			$this->make_post_entry( [
				'ID'   => 999,
				'guid' => 'https://old-site.com/?p=999',
			] ),
		];

		$this->importer->import( $posts, $this->job_id );

		$new_id = IdRemapper::instance()->get_post( 999 );

		// New ID should not be 999 (WordPress assigns its own).
		$this->assertNotEquals( 999, $new_id );

		// GUID should not be the old one.
		$post = get_post( $new_id );
		$this->assertNotEquals( 'https://old-site.com/?p=999', $post->guid );
	}

	public function test_logs_error_on_failed_insert() {
		// Force a failure by passing an invalid post_status that triggers wp_insert_post error.
		// Actually, wp_insert_post is lenient. We'll test that errors are logged by
		// verifying the progress still advances even if something odd happens.
		// Use an empty title + empty content with a filter to force WP_Error.
		add_filter( 'wp_insert_post_empty_content', '__return_true' );

		$posts = [
			$this->make_post_entry( [
				'ID'           => 100,
				'post_title'   => '',
				'post_content' => '',
				'post_excerpt' => '',
			] ),
		];

		$this->importer->import( $posts, $this->job_id );

		remove_filter( 'wp_insert_post_empty_content', '__return_true' );

		// Post should not be in the remapper (insert failed).
		$this->assertNull( IdRemapper::instance()->get_post( 100 ) );

		// Progress should still have advanced.
		$job = get_site_option( "site_migrator_import_{$this->job_id}" );
		$this->assertSame( 1, $job['progress']['posts']['done'] );

		// Error should be logged.
		$logs = Logger::get( $this->job_id );
		$this->assertNotEmpty( $logs );

		$has_error = false;
		foreach ( $logs as $entry ) {
			if ( 'error' === $entry[1] ) {
				$has_error = true;
				break;
			}
		}
		$this->assertTrue( $has_error, 'An error log entry should exist for the failed insert.' );
	}

	public function test_import_with_no_posts_is_safe() {
		$this->importer->import( [], $this->job_id );

		$remapper = IdRemapper::instance();
		$this->assertEmpty( $remapper->get_all_posts() );
	}

	public function test_content_without_blocks_unchanged() {
		$content = '<p>Just some classic editor content with no blocks.</p>';

		$posts = [
			$this->make_post_entry( [
				'ID'           => 100,
				'post_content' => $content,
			] ),
		];

		$this->importer->import( $posts, $this->job_id );

		$new_id = IdRemapper::instance()->get_post( 100 );
		$post   = get_post( $new_id );

		$this->assertSame( $content, $post->post_content );
	}

	public function test_multiple_block_ids_in_one_post() {
		$posts = [
			$this->make_post_entry( [ 'ID' => 10, 'post_title' => 'Media 1', 'post_content' => '' ] ),
			$this->make_post_entry( [ 'ID' => 20, 'post_title' => 'Media 2', 'post_content' => '' ] ),
			$this->make_post_entry( [
				'ID'           => 100,
				'post_title'   => 'Gallery Post',
				'post_content' => '<!-- wp:image {"id":10} --><figure></figure><!-- /wp:image -->'
					. "\n"
					. '<!-- wp:image {"id":20} --><figure></figure><!-- /wp:image -->',
			] ),
		];

		$this->importer->import( $posts, $this->job_id );

		$remapper   = IdRemapper::instance();
		$new_10     = $remapper->get_post( 10 );
		$new_20     = $remapper->get_post( 20 );
		$new_100    = $remapper->get_post( 100 );

		$content = get_post( $new_100 )->post_content;

		$this->assertStringContainsString( '"id":' . $new_10, $content );
		$this->assertStringContainsString( '"id":' . $new_20, $content );
		$this->assertStringNotContainsString( '"id":10', $content );
		$this->assertStringNotContainsString( '"id":20', $content );
	}

	public function test_unresolvable_terms_are_skipped_gracefully() {
		// Term ID 888 is not in the remapper, and slug doesn't exist.
		$posts = [
			$this->make_post_entry(
				[ 'ID' => 100 ],
				[],
				[
					'category' => [
						[ 'term_id' => 888, 'name' => 'Ghost', 'slug' => 'ghost-nonexistent' ],
					],
				]
			),
		];

		$this->importer->import( $posts, $this->job_id );

		$new_id   = IdRemapper::instance()->get_post( 100 );
		$cat_ids  = wp_get_object_terms( $new_id, 'category', [ 'fields' => 'ids' ] );

		// Default category may be assigned, but ghost-nonexistent should not be.
		$ghost = get_term_by( 'slug', 'ghost-nonexistent', 'category' );
		$this->assertFalse( $ghost );
	}

	public function test_deeply_nested_parent_chain() {
		// Grandparent → Parent → Child, all in correct order.
		$posts = [
			$this->make_post_entry( [ 'ID' => 1, 'post_title' => 'Grandparent', 'post_parent' => 0, 'post_type' => 'page' ] ),
			$this->make_post_entry( [ 'ID' => 2, 'post_title' => 'Parent', 'post_parent' => 1, 'post_type' => 'page' ] ),
			$this->make_post_entry( [ 'ID' => 3, 'post_title' => 'Child', 'post_parent' => 2, 'post_type' => 'page' ] ),
		];

		$this->importer->import( $posts, $this->job_id );

		$remapper = IdRemapper::instance();
		$gp = $remapper->get_post( 1 );
		$p  = $remapper->get_post( 2 );
		$c  = $remapper->get_post( 3 );

		$this->assertEquals( $gp, get_post( $p )->post_parent );
		$this->assertEquals( $p, get_post( $c )->post_parent );
		$this->assertEquals( 0, get_post( $gp )->post_parent );
	}

	public function test_post_without_old_id_still_imports() {
		$entry = [
			'post_data' => [
				'post_title'   => 'No Old ID',
				'post_content' => 'Content',
				'post_status'  => 'publish',
				'post_type'    => 'post',
			],
			'post_meta' => [],
			'terms'     => [],
		];

		$this->importer->import( [ $entry ], $this->job_id );

		// Cannot check remapper (no old ID), but verify progress advanced.
		$job = get_site_option( "site_migrator_import_{$this->job_id}" );
		$this->assertSame( 1, $job['progress']['posts']['done'] );
	}
}
