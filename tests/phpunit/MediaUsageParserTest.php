<?php
/**
 * Unit tests for ID-context parsing (2.0.2).
 *
 * @package Oli_Media_Cleaner
 */

class OLIMC_Media_Usage_Parser_Test extends PHPUnit\Framework\TestCase {

	/** @var callable */
	private $resolve_path;

	/** @var callable */
	private $is_attachment;

	protected function setUp(): void {
		OLIMC_Media_Usage_Parser::set_upload_markers(
			[
				'https://example.com/wp-content/uploads',
				'//example.com/wp-content/uploads',
				'/wp-content/uploads',
			]
		);
		$known                = [ 61273 => true, 61309 => true, 99 => true, 37455 => true ];
		$this->resolve_path   = static function ( $path ) {
			return ( strpos( $path, 'event-poster' ) !== false ) ? 61273 : 0;
		};
		$this->is_attachment  = static function ( $id ) use ( $known ) {
			return isset( $known[ (int) $id ] );
		};
	}

	private function extract( $value, $count_keys = false ) {
		return OLIMC_Media_Usage_Parser::extract_attachment_ids_from_value( $value, $this->resolve_path, $this->is_attachment, $count_keys );
	}

	public function test_scalar_id_still_counts() {
		$this->assertSame( [ 61273 ], $this->extract( '61273' ) );
	}

	public function test_gallery_list_still_counts() {
		$ids = $this->extract( serialize( [ 61273, 61309 ] ) );
		sort( $ids );
		$this->assertSame( [ 61273, 61309 ], $ids );
	}

	public function test_optimizer_payload_filesize_is_not_an_id() {
		$value = serialize(
			[
				'sizes' => [
					'full' => [
						'success'        => true,
						'original_size'  => 61273,
						'optimized_size' => 61309,
					],
				],
				'stats' => [
					'original_size'  => 61273,
					'optimized_size' => 99,
					'percent'        => 48,
				],
			]
		);
		$this->assertSame( [], $this->extract( $value ) );
	}

	public function test_attachment_metadata_filesize_is_not_an_id() {
		$value = serialize(
			[
				'width'    => 1707,
				'height'   => 2560,
				'filesize' => 99,
				'sizes'    => [
					'medium' => [
						'file'     => 'poster-300x169.jpg',
						'width'    => 300,
						'height'   => 169,
						'filesize' => 61273,
					],
				],
			]
		);
		$this->assertSame( [], $this->extract( $value ) );
	}

	public function test_acf_image_array_ignores_coincidental_filesize() {
		$value = serialize(
			[
				'ID'       => 61273,
				'id'       => 61273,
				'filesize' => 99,
				'url'      => 'https://example.com/wp-content/uploads/2026/02/event-poster-1080-fr.jpg',
			]
		);
		$this->assertSame( [ 61273 ], $this->extract( $value ) );
	}

	public function test_repeater_image_keys() {
		$value = serialize( [ [ 'image' => 61273, 'image_mobile' => 61309, 'width' => 99 ] ] );
		$ids   = $this->extract( $value );
		sort( $ids );
		$this->assertSame( [ 61273, 61309 ], $ids );
	}

	public function test_packed_list_under_non_gallery_key_is_ignored() {
		$this->assertSame( [], $this->extract( serialize( [ 'size' => [ 61273, 99 ] ] ) ) );
	}

	public function test_packed_list_under_photos_key() {
		$ids = $this->extract( serialize( [ 'photos' => [ 61273, 61309 ] ] ) );
		sort( $ids );
		$this->assertSame( [ 61273, 61309 ], $ids );
	}

	public function test_id_context_keys() {
		$this->assertTrue( OLIMC_Media_Usage_Parser::is_id_context_key( 'image' ) );
		$this->assertTrue( OLIMC_Media_Usage_Parser::is_id_context_key( 'components_0_cards_1_image' ) );
		$this->assertFalse( OLIMC_Media_Usage_Parser::is_id_context_key( 'filesize' ) );
		$this->assertFalse( OLIMC_Media_Usage_Parser::is_id_context_key( 'original_size' ) );
		$this->assertFalse( OLIMC_Media_Usage_Parser::is_id_context_key( 'post_id' ) );
	}

	public function test_count_keys_flag() {
		$keyed = serialize( [ 61273 => 'used' ] );
		$this->assertSame( [ 61273 ], $this->extract( $keyed, true ) );
		$this->assertSame( [], $this->extract( $keyed, false ) );
	}
}
