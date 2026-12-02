<?php
/**
 * Parse post/term/user/option meta values for attachment usage (ACF-agnostic).
 *
 * @package Oli_Media_Cleaner
 */

defined( 'ABSPATH' ) || exit;

/**
 * Extract attachment IDs from stored meta values.
 */
class OLIMC_Media_Usage_Parser {

	/**
	 * Optional marker list for tests. Null uses wp_upload_dir().
	 *
	 * @var string[]|null
	 */
	private static $marker_override = null;

	/**
	 * @param string[]|null $markers Upload base URLs or directories. Null restores wp_upload_dir().
	 */
	public static function set_upload_markers( $markers ) {
		self::$marker_override = is_array( $markers ) ? array_values( $markers ) : null;
	}

	/**
	 * Base URL, protocol-less URL, URL path, and basedir for the current site.
	 *
	 * Multisite bases that end in /sites/{id} also contribute the network upload root.
	 * Nothing here is a fixed wp-content path.
	 *
	 * @param array $uploads Keys baseurl and basedir, as returned by wp_upload_dir().
	 * @return string[]
	 */
	public static function markers_from_upload_dir( array $uploads ) {
		$markers = [];
		foreach ( [ 'baseurl', 'basedir' ] as $key ) {
			if ( empty( $uploads[ $key ] ) || ! is_string( $uploads[ $key ] ) ) {
				continue;
			}
			$value = rtrim( $uploads[ $key ], '/\\' );
			if ( $value === '' ) {
				continue;
			}
			$markers[] = $value;
			if ( $key === 'baseurl' ) {
				$protocol_less = preg_replace( '#^https?:#', '', $value );
				if ( is_string( $protocol_less ) && $protocol_less !== '' && $protocol_less !== $value ) {
					$markers[] = $protocol_less;
				}
				$path = wp_parse_url( $value, PHP_URL_PATH );
				if ( is_string( $path ) && $path !== '' && $path !== '/' ) {
					$markers[] = rtrim( $path, '/' );
				}
			}
		}
		foreach ( $markers as $marker ) {
			if ( preg_match( '#^(.*?)/sites/\d+$#', rtrim( $marker, '/' ), $match ) && $match[1] !== '' ) {
				$markers[] = $match[1];
			}
		}
		return array_values( array_unique( $markers ) );
	}

	/**
	 * @return string[]
	 */
	public static function upload_location_markers() {
		if ( is_array( self::$marker_override ) ) {
			return self::$marker_override;
		}
		if ( ! function_exists( 'wp_upload_dir' ) ) {
			return [];
		}
		$uploads = wp_upload_dir( null, false );
		if ( ! is_array( $uploads ) ) {
			return [];
		}
		return self::markers_from_upload_dir( $uploads );
	}

	/**
	 * Shortest upload path, for a single LIKE that matches http, https, and protocol-less URLs.
	 *
	 * @return string
	 */
	public static function upload_search_fragment() {
		$best = '';
		foreach ( self::upload_location_markers() as $marker ) {
			$path = $marker;
			if ( preg_match( '#^https?:#', $marker ) || strpos( $marker, '//' ) === 0 ) {
				$parsed = wp_parse_url( strpos( $marker, '//' ) === 0 ? 'http:' . $marker : $marker, PHP_URL_PATH );
				$path   = is_string( $parsed ) ? $parsed : '';
			}
			$path = rtrim( (string) $path, '/\\' );
			if ( $path !== '' && ( $best === '' || strlen( $path ) < strlen( $best ) ) ) {
				$best = $path;
			}
		}
		return $best;
	}

	/**
	 * @param string $text Text that may contain an upload URL or path.
	 * @return string[] Paths relative to the uploads directory.
	 */
	public static function relative_upload_paths( $text ) {
		if ( ! is_string( $text ) || $text === '' ) {
			return [];
		}
		$markers = self::upload_location_markers();
		usort(
			$markers,
			function ( $left, $right ) {
				return strlen( (string) $right ) - strlen( (string) $left );
			}
		);
		$found = [];
		foreach ( $markers as $marker ) {
			$marker = rtrim( (string) $marker, '/' );
			if ( $marker === '' ) {
				continue;
			}
			// Stop at the first quote, tag, parenthesis, query, or fragment.
			// A run of non-whitespace keeps the rest of the HTML (href="file.pdf">text).
			$pattern = '~' . preg_quote( $marker, '~' ) . '/([^\s"\'<>)?#,;}]+)~';
			if ( ! preg_match_all( $pattern, $text, $matches ) ) {
				continue;
			}
			foreach ( $matches[1] as $path ) {
				$path = rawurldecode( (string) $path );
				$path = ltrim( $path, '/' );
				if ( $path !== '' ) {
					$found[] = $path;
				}
			}
		}
		return array_values( array_unique( $found ) );
	}

	/**
	 * @param string $text Text.
	 * @return bool
	 */
	public static function text_references_uploads( $text ) {
		return self::relative_upload_paths( $text ) !== [];
	}

	private static $non_acf_reference_keys = [
		'_thumbnail_id',
		'_wp_page_template',
		'_wp_attached_file',
		'_wp_attachment_metadata',
		'_wp_attachment_image_alt',
		'_edit_lock',
		'_edit_last',
		'_encloseme',
		'_pingme',
		'_elementor_data',
		'_elementor_css',
		'_product_image_gallery',
	];

	/**
	 * Whether a meta row is an ACF field reference (_fieldname => field_xxx).
	 *
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 * @return bool
	 */
	public static function is_acf_field_reference( $meta_key, $meta_value ) {
		if ( ! is_string( $meta_key ) || strlen( $meta_key ) < 2 || $meta_key[0] !== '_' ) {
			return false;
		}
		if ( in_array( $meta_key, self::$non_acf_reference_keys, true ) ) {
			return false;
		}
		if ( ! is_string( $meta_value ) ) {
			return false;
		}
		return strncmp( $meta_value, 'field_', 6 ) === 0;
	}

	/**
	 * Value meta key paired with an ACF reference key (_image => image).
	 *
	 * @param string $reference_key Meta key starting with underscore.
	 * @return string
	 */
	public static function acf_value_key_from_reference( $reference_key ) {
		return substr( $reference_key, 1 );
	}

	/**
	 * Extract attachment IDs from a single meta value.
	 *
	 * @param mixed    $value            Raw meta value.
	 * @param callable $resolve_path     function( string $upload_relative_path ): int attachment ID or 0.
	 * @param callable $is_attachment_id function( int $id ): bool.
	 * @param bool     $count_keys       Also count a numeric array key that is an attachment ID.
	 * @return int[]
	 */
	public static function extract_attachment_ids_from_value( $value, callable $resolve_path, callable $is_attachment_id, $count_keys = false ) {
		$found = [];

		if ( is_numeric( $value ) ) {
			$id = (int) $value;
			if ( $id > 0 && $is_attachment_id( $id ) ) {
				$found[] = $id;
			}
			return $found;
		}

		if ( ! is_string( $value ) || $value === '' ) {
			return $found;
		}

		// Comma-separated IDs (galleries stored as plain string).
		if ( preg_match( '/^[0-9]+(,[0-9]+)*$/', $value ) ) {
			foreach ( explode( ',', $value ) as $part ) {
				$id = (int) $part;
				if ( $id > 0 && $is_attachment_id( $id ) ) {
					$found[] = $id;
				}
			}
			return $found;
		}

		// URL string return format (site upload base, not a fixed directory).
		if ( self::text_references_uploads( $value ) ) {
			$found = array_merge( $found, self::extract_ids_from_uploads_string( $value, $resolve_path ) );
		}

		// Serialized PHP.
		if ( self::looks_serialized( $value ) ) {
			$data = self::safe_unserialize( $value );
			if ( is_array( $data ) ) {
				$found = array_merge( $found, self::extract_attachment_ids_from_array( $data, $resolve_path, $is_attachment_id, $count_keys, true ) );
			}
			return array_values( array_unique( array_map( 'intval', $found ) ) );
		}

		// JSON (some exports / plugins).
		if ( strlen( $value ) > 0 && ( $value[0] === '[' || $value[0] === '{' ) ) {
			$data = json_decode( $value, true );
			if ( is_array( $data ) ) {
				$found = array_merge( $found, self::extract_attachment_ids_from_array( $data, $resolve_path, $is_attachment_id, $count_keys, true ) );
			}
		}

		return array_values( array_unique( array_map( 'intval', $found ) ) );
	}

	/**
	 * Recursively walk arrays (ACF image array, gallery, repeater rows).
	 *
	 * @param array    $data             Data.
	 * @param callable $resolve_path     Path resolver.
	 * @param callable $is_attachment_id Attachment validator.
	 * @param bool     $count_keys       Also count a numeric array key that is an attachment ID.
	 * @return int[]
	 */
	/**
	 * Is this array key a place that stores a media ID (an ACF image/file/gallery
	 * field, a logo, a thumbnail…), rather than a size, a flag or a timestamp?
	 *
	 * @param mixed $key Array key.
	 * @return bool
	 */
	public static function is_id_context_key( $key ) {
		if ( ! is_string( $key ) || $key === '' ) {
			return false;
		}
		$normalized = strtolower( str_replace( '-', '_', $key ) );
		$normalized = ltrim( $normalized, '_' );
		$parts      = array_values( array_filter( explode( '_', $normalized ), 'strlen' ) );
		if ( $parts === [] ) {
			return false;
		}
		$last = $parts[ count( $parts ) - 1 ];
		// Dimensions, filesizes and optimizer stats are never an ID context.
		static $stats = [
			'width' => true, 'height' => true, 'size' => true, 'filesize' => true,
			'alt' => true, 'caption' => true, 'title' => true, 'meta' => true,
			'mime' => true, 'type' => true, 'url' => true, 'sizes' => true,
			'srcset' => true, 'percent' => true, 'success' => true, 'error' => true,
			'stats' => true, 'original' => true, 'optimized' => true, 'quality' => true,
			'bits' => true, 'aperture' => true, 'credit' => true, 'camera' => true,
			'copyright' => true, 'orientation' => true, 'keywords' => true,
		];
		if ( isset( $stats[ $last ] ) ) {
			return false;
		}
		static $media = [
			'id' => true, 'attachment' => true, 'attachmentid' => true, 'thumbnail' => true,
			'thumb' => true, 'image' => true, 'img' => true, 'file' => true, 'photo' => true,
			'picture' => true, 'media' => true, 'logo' => true, 'icon' => true, 'poster' => true,
			'background' => true, 'featured' => true, 'hero' => true, 'cover' => true,
			'avatar' => true, 'banner' => true, 'gallery' => true,
		];
		// "id" / "ids" only counts after a media token (attachment_id, image_id), not after post/user/term.
		if ( $last === 'id' || $last === 'ids' ) {
			if ( count( $parts ) === 1 ) {
				return true;
			}
			return isset( $media[ $parts[ count( $parts ) - 2 ] ] );
		}
		if ( isset( $media[ $last ] ) ) {
			return true;
		}
		// image_mobile, hero_desktop, logo_dark and other common ACF suffixes.
		static $qualifiers = [
			'mobile' => true, 'desktop' => true, 'tablet' => true, 'portrait' => true,
			'landscape' => true, 'square' => true, 'small' => true, 'large' => true,
			'hover' => true, 'dark' => true, 'light' => true, 'retina' => true,
			'featured' => true, 'background' => true, 'bg' => true,
		];
		if ( isset( $qualifiers[ $last ] ) ) {
			foreach ( $parts as $part ) {
				if ( isset( $media[ $part ] ) ) {
					return true;
				}
			}
		}
		// Exact names that are not a single media token (custom_logo, site_icon, header_image is already covered).
		static $exact = [
			'custom_logo' => true,
			'site_icon'   => true,
			'header_image'=> true,
		];
		return isset( $exact[ $normalized ] );
	}

	public static function is_id_list_context_key( $key ) {
		if ( self::is_id_context_key( $key ) ) {
			return true;
		}
		if ( ! is_string( $key ) || $key === '' ) {
			return false;
		}
		$normalized = strtolower( str_replace( '-', '_', $key ) );
		$normalized = ltrim( $normalized, '_' );
		static $lists = [
			'ids'         => true,
			'image_ids'   => true,
			'file_ids'    => true,
			'media_ids'   => true,
			'attachments' => true,
			'images'      => true,
			'photos'      => true,
			'files'       => true,
			'galleries'   => true,
		];
		if ( isset( $lists[ $normalized ] ) ) {
			return true;
		}
		static $suffixes = [ '_ids', '_images', '_photos', '_files', '_attachments', '_galleries' ];
		foreach ( $suffixes as $suffix ) {
			$len = strlen( $suffix );
			if ( strlen( $normalized ) > $len && substr( $normalized, -$len ) === $suffix ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A packed list of positive integers (keys 0..n-1): the usual storage for a gallery of IDs.
	 *
	 * @param array $data Array.
	 * @return bool
	 */
	public static function is_packed_id_list( array $data ) {
		if ( $data === [] ) {
			return false;
		}
		$i = 0;
		foreach ( $data as $key => $item ) {
			if ( $key !== $i ) {
				return false;
			}
			if ( is_array( $item ) || is_object( $item ) || ! is_numeric( $item ) || (int) $item <= 0 ) {
				return false;
			}
			++$i;
		}
		return true;
	}

	/**
	 * Recursively walk arrays (ACF image array, gallery, repeater rows).
	 *
	 * A number counts as a media ID only in an ID context: a known key (id, image,
	 * attachment_id, an ACF image/file/gallery field…), a packed list of IDs at the
	 * top level or under a gallery key, or (when $count_keys is on) a numeric array
	 * key that is itself an attachment ID. A coincidental number in a filesize, a
	 * width or an optimizer payload is not a use.
	 *
	 * @param array    $data             Data.
	 * @param callable $resolve_path     Path resolver.
	 * @param callable $is_attachment_id Attachment validator.
	 * @param bool     $count_keys       Also count a numeric array key that is an attachment ID.
	 * @param bool     $in_list_context  True when this array is a gallery (top-level packed list, or a list key).
	 * @return int[]
	 */
	public static function extract_attachment_ids_from_array( array $data, callable $resolve_path, callable $is_attachment_id, $count_keys = false, $in_list_context = false ) {
		$found  = [];
		$packed = $in_list_context && self::is_packed_id_list( $data );

		foreach ( $data as $key => $item ) {
			// Custom fields: a numeric array key that is an attachment ID counts as a use (same rule as the
			// live check, which looks for "i:N;" and so also matches keys). Off for generic option scans.
			if ( $count_keys && is_int( $key ) && $key > 0 && $is_attachment_id( $key ) ) {
				$found[] = $key;
			}
			if ( is_array( $item ) ) {
				$child_list = self::is_id_list_context_key( $key );
				$found      = array_merge( $found, self::extract_attachment_ids_from_array( $item, $resolve_path, $is_attachment_id, $count_keys, $child_list ) );
			} elseif ( is_numeric( $item ) ) {
				if ( $packed || self::is_id_context_key( $key ) ) {
					$id = (int) $item;
					if ( $id > 0 && $is_attachment_id( $id ) ) {
						$found[] = $id;
					}
				}
			} elseif ( is_string( $item ) ) {
				if ( ( $packed || self::is_id_context_key( $key ) ) && preg_match( '/^[0-9]+(,[0-9]+)*$/', $item ) ) {
					foreach ( explode( ',', $item ) as $part ) {
						$id = (int) $part;
						if ( $id > 0 && $is_attachment_id( $id ) ) {
							$found[] = $id;
						}
					}
				}
				if ( self::text_references_uploads( $item ) ) {
					$found = array_merge( $found, self::extract_ids_from_uploads_string( $item, $resolve_path ) );
				}
			}
		}

		return $found;
	}

	/**
	 * @param string   $text         Text containing upload URLs.
	 * @param callable $resolve_path Path resolver.
	 * @return int[]
	 */
	public static function extract_ids_from_uploads_string( $text, callable $resolve_path ) {
		$found = [];
		foreach ( self::relative_upload_paths( $text ) as $path ) {
			$id = self::resolve_upload_relative_path( $path, $resolve_path );
			if ( $id > 0 ) {
				$found[] = $id;
			}
		}
		return $found;
	}

	/**
	 * Resolve a path relative to the upload root. Also tries without a multisite sites/{id}/ prefix.
	 *
	 * @param string   $path         Relative path.
	 * @param callable $resolve_path Resolver.
	 * @return int
	 */
	private static function resolve_upload_relative_path( $path, callable $resolve_path ) {
		$id = (int) $resolve_path( $path );
		if ( $id <= 0 && preg_match( '#^sites/\d+/(.+)$#', $path, $match ) ) {
			$id = (int) $resolve_path( $match[1] );
		}
		return $id;
	}

	/**
	 * @param string $value Meta value.
	 * @return bool
	 */
	public static function looks_serialized( $value ) {
		return is_string( $value ) && strlen( $value ) > 1 && ( $value[0] === 'a' || $value[0] === 'O' ) && strpos( $value, ':' ) !== false;
	}

	/**
	 * Unserialize a value read from the site without ever instantiating a class: an object injected by
	 * another plugin becomes an inert placeholder, never a gadget chain. A value that does not
	 * unserialize is returned as it is (like maybe_unserialize()).
	 *
	 * @param mixed $value Raw value.
	 * @return mixed
	 */
	public static function safe_unserialize( $value ) {
		if ( ! is_string( $value ) ) {
			return $value;
		}
		$raw   = $value;
		$value = trim( $value );
		if ( 'b:0;' === $value ) {
			return false;
		}
		if ( ! preg_match( '/^(?:[aObisdCEN][:;])/', $value ) ) {
			return $raw;
		}
		$out = @unserialize( $value, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- classes are not allowed.
		return false === $out ? $raw : $out;
	}
}
