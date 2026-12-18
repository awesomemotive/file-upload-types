<?php

namespace FileUploadTypes;

/**
 * Sanitize uploaded SVG and HTML files, and reject XML active content in any upload.
 *
 * @since 1.5.0
 */
class Sanitizer {

	/**
	 * SVG file, sanitized with the SVG allow-list.
	 *
	 * @since 1.6.1
	 */
	const KIND_SVG = 'svg';

	/**
	 * HTML file, sanitized with the HTML allow-list.
	 *
	 * @since 1.6.1
	 */
	const KIND_HTML = 'html';

	/**
	 * Extensions every web server serves with an XML media type, where the HTML sniff would strip a data file's own tags.
	 *
	 * @since 1.6.1
	 */
	const LABELLED_EXTENSIONS = [ 'xml' ];

	/**
	 * Modern uploader files rejected in this request, so the type check WPForms runs next refuses them.
	 *
	 * @since 1.6.1
	 *
	 * @var array
	 */
	private $rejected_paths = [];

	/**
	 * Hooks.
	 *
	 * @since 1.5.0
	 */
	public function hooks() {

		add_action( 'wpforms_pro_forms_fields_file_upload_chunk_finalize_saved', [ $this, 'sanitize_chunk' ], 10, 2 );
		add_action( 'wpforms_process_before', [ $this, 'before_wpforms_processing' ] );
		add_filter( 'wp_handle_sideload_prefilter', [ $this, 'handle_upload' ] );
		add_filter( 'wp_handle_upload_prefilter', [ $this, 'handle_upload' ] );
		add_filter( 'wp_upload_bits', [ $this, 'handle_upload_bits' ] );
		add_filter( 'wp_check_filetype_and_ext', [ $this, 'reject_unsafe_path' ], PHP_INT_MAX, 2 );

		add_filter( 'ext2type', [ $this, 'include_svg' ] );
		add_filter( 'safe_style_css', [ $this, 'safe_style_css' ] );
	}

	/**
	 * Sanitize files uploaded via WPForms Pro classic uploader.
	 *
	 * @since 1.5.0
	 */
	public function before_wpforms_processing() {

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( empty( $_FILES ) ) {
			return;
		}

		foreach ( $_FILES as $key => $file ) {
			if ( $file['error'] !== UPLOAD_ERR_OK ) {
				continue;
			}

			// WPForms reports an upload error code as a field error and never stores the file.
			if ( ! $this->sanitize( (string) $file['tmp_name'], (string) $file['name'] ) ) {
				$_FILES[ $key ]['error'] = UPLOAD_ERR_EXTENSION;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Sanitize a file assembled by the WPForms Pro modern uploader.
	 *
	 * @since 1.6.1
	 *
	 * @param string|mixed $path      Assembled file path.
	 * @param string|mixed $file_name File name.
	 */
	public function sanitize_chunk( $path, $file_name ) {

		$path = (string) $path;

		if ( $this->sanitize( $path, (string) $file_name ) ) {
			return;
		}

		// Chunk::finalize() still removes its chunks, then the WPForms type check rejects and deletes the emptied file.
		file_put_contents( $path, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$this->rejected_paths[] = wp_normalize_path( $path );
	}

	/**
	 * Report a modern uploader file rejected by the sanitizer as a disallowed type.
	 *
	 * @since 1.6.1
	 *
	 * @param array|mixed  $file_data File data with 'ext', 'type' and 'proper_filename' keys.
	 * @param string|mixed $file      Full path to the file.
	 *
	 * @return array
	 */
	public function reject_unsafe_path( $file_data, $file ): array {

		if ( ! in_array( wp_normalize_path( (string) $file ), $this->rejected_paths, true ) ) {
			return (array) $file_data;
		}

		return [
			'ext'             => false,
			'type'            => false,
			'proper_filename' => false,
		];
	}

	/**
	 * Reject unsafe content written through wp_upload_bits(), used by XML-RPC media uploads.
	 *
	 * @since 1.6.1
	 *
	 * @param array|string|mixed $upload Pending upload with 'name' and 'bits', or an error message.
	 *
	 * @return array|string|mixed Upload to proceed, error message to abort.
	 */
	public function handle_upload_bits( $upload ) {

		// An empty file is a placeholder, like the one the WordPress importer writes before streaming the content into it.
		if ( ! is_array( $upload ) || ! isset( $upload['name'], $upload['bits'] ) || $upload['bits'] === '' ) {
			return $upload;
		}

		$bits = (string) $upload['bits'];
		$kind = $this->get_kind( wp_check_filetype( (string) $upload['name'] ), substr( $bits, 0, 1024 ) );

		if ( $kind === '' ) {
			return SanitizerXml::is_inert( $bits ) ? $upload : $this->get_error_message();
		}

		// wp_upload_bits() writes the original bits whatever the filter returns, so a file the sanitizer would change is rejected.
		$sanitized = $this->sanitize_content( $bits, $kind );

		return $sanitized !== false && $this->is_only_reformatted( $bits, $sanitized, $kind ) ? $upload : $this->get_error_message();
	}

	/**
	 * Whether the sanitizer only reformatted the content, so the original can be stored as it is.
	 *
	 * @since 1.6.1
	 *
	 * @param string $bits      Original content.
	 * @param string $sanitized Its sanitized copy.
	 * @param string $kind      KIND_SVG or KIND_HTML.
	 *
	 * @return bool
	 */
	private function is_only_reformatted( string $bits, string $sanitized, string $kind ): bool {

		// Recompressing never reproduces another tool's gzip bytes, so a gzipped SVG is compared decompressed.
		if ( $this->is_gzipped( $bits ) ) {
			$bits      = $this->gzdecode_whole( $bits );
			$sanitized = $this->gzdecode_whole( $sanitized );

			if ( $bits === false || $sanitized === false ) {
				return false;
			}
		}

		if ( $sanitized === $bits ) {
			return true;
		}

		// wp_kses() rewrites quotes, "/>" and the case of some names, which leaves an SVG tree as it was.
		return $kind === self::KIND_SVG && SanitizerSvgTree::is_same( $bits, $sanitized );
	}

	/**
	 * Sanitize SVG/HTML files from malicious tags (PHP and JavaScript), and reject files with XML active content.
	 *
	 * @since 1.5.0
	 *
	 * @param array|mixed $file File data.
	 *
	 * @return array
	 */
	public function handle_upload( $file ): array {

		$file = (array) $file;

		if ( ! isset( $file['tmp_name'] ) ) {
			return $file;
		}

		if ( ! $this->sanitize( (string) $file['tmp_name'], (string) ( $file['name'] ?? '' ) ) ) {
			$file['error'] = $this->get_error_message();
		}

		return $file;
	}

	/**
	 * Sanitize data.
	 *
	 * @since 1.5.0
	 *
	 * @param string $file      File path.
	 * @param string $file_name File name.
	 *
	 * @return bool
	 */
	public function sanitize( string $file, string $file_name ): bool {

		$head = (string) file_get_contents( $file, false, null, 0, 1024 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$kind = $this->get_kind( wp_check_filetype_and_ext( $file, $file_name !== '' ? $file_name : wp_basename( $file ) ), $head );

		if ( $kind === '' ) {
			return SanitizerXml::is_inert_file( $file );
		}

		$original = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$content  = $this->sanitize_content( $original, $kind );

		if ( ! $content ) {
			return false;
		}

		// Keeping the original keeps the case of names like viewBox and stdDeviation, which wp_kses() lowercases.
		if ( ! $this->is_only_reformatted( $original, $content, $kind ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $file, $content );
		}

		return true;
	}

	/**
	 * Add SVG to wp_get_ext_types results when it's enabled.
	 *
	 * @since 1.6.0
	 *
	 * @param array|mixed $types Array of allowed file types.
	 *
	 * @return array
	 */
	public function include_svg( $types ): array {

		$types = (array) $types;

		if ( ! $this->is_svg_allowed() ) {
			return $types;
		}

		$types['image'][] = 'svg';

		return $types;
	}

	/**
	 * Add allowed CSS properties.
	 *
	 * Add 'fill' to the list of allowed CSS properties if SVG is enabled.
	 *
	 * @since 1.6.0
	 *
	 * @param array|mixed $css CSS properties.
	 *
	 * @return array
	 */
	public function safe_style_css( $css ): array {

		$css = (array) $css;

		if ( ! $this->is_svg_allowed() ) {
			return $css;
		}

		$css[] = 'fill';

		return $css;
	}

	/**
	 * Sanitize content.
	 *
	 * @since 1.5.0
	 *
	 * @param string $content File content.
	 * @param string $type    File type, 'svg' or 'html'.
	 *
	 * @return string|false
	 * @noinspection CallableParameterUseCaseInTypeContextInspection
	 */
	private function sanitize_content( string $content, string $type ) {

		$is_zipped = $this->is_gzipped( $content );

		// Maybe unzip.
		if ( $is_zipped ) {
			$content = $this->gzdecode_whole( $content );

			if ( $content === false ) {
				return false;
			}
		}

		$content = $this->kses_content( $content, $type );

		if ( ! $content ) { // Error while removing tags.
			return false;
		}

		// Maybe gzip.
		if ( $is_zipped ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$content = @gzencode( $content );
		}

		return $content;
	}

	/**
	 * Strip what the allow-list of the type does not permit, keeping the XML declaration or doctype in front.
	 *
	 * @since 1.6.1
	 *
	 * @param string $content File content, decompressed.
	 * @param string $type    KIND_SVG or KIND_HTML.
	 *
	 * @return string
	 */
	private function kses_content( string $content, string $type ): string {

		$content          = $this->remove_js_tags( $content );
		$is_svg           = $type === self::KIND_SVG;
		$allowed_tags     = $this->reformat_allowed_tags( $is_svg ? SanitizerSvg::ALLOWED : SanitizerHtml::ALLOWED );
		$type_declaration = $is_svg ? SanitizerSvg::get_type_declaration( $content ) : SanitizerHtml::get_type_declaration( $content );

		return $type_declaration . wp_kses( (string) substr( $content, strlen( $type_declaration ) ), $allowed_tags );
	}

	/**
	 * Check if the file is a risky file type.
	 *
	 * @since 1.5.0
	 * @since 1.6.1 Added the `$segments` parameter.
	 *
	 * @param array $file     File data.
	 * @param array $segments Dot-separated segments of the extension, as "foo.html" names an HTML file.
	 */
	private function is_risky( array $file, array $segments ): bool {

		/**
		 * Filter to allow adding risky file extensions.
		 *
		 * @since 1.5.0
		 *
		 * @param array $risky_extensions Risky file extensions.
		 * @param array $file             File data.
		 */
		$risky_extensions = apply_filters(
			'file_upload_types_sanitizer_is_risky_extensions',
			array_merge( Plugin::SVG_EXTENSIONS, Plugin::HTML_EXTENSIONS ),
			$file
		);

		return (bool) array_intersect( $segments, $risky_extensions );
	}

	/**
	 * Get how a file is sanitized, from its extension, the media type it was registered with and its first bytes.
	 *
	 * @since 1.6.1
	 *
	 * @param array|mixed $file File data with 'ext' and 'type' keys.
	 * @param string      $head The first bytes of the file.
	 *
	 * @return string KIND_SVG or KIND_HTML, empty for a file only checked for XML active content.
	 */
	private function get_kind( $file, string $head ): string {

		$file     = (array) $file;
		$ext      = strtolower( (string) ( $file['ext'] ?? '' ) );
		$type     = strtolower( (string) ( $file['type'] ?? '' ) );
		$file     = array_merge( $file, [ 'ext' => $ext ] );
		$segments = explode( '.', $ext );

		$kinds = [
			self::KIND_SVG  => array_intersect( $segments, Plugin::SVG_EXTENSIONS ) || $type === 'image/svg+xml',
			self::KIND_HTML => $this->is_risky( $file, $segments ) || in_array( $type, [ 'text/html', 'application/xhtml+xml' ], true ) || $this->is_sniffed_html( $ext, $head ),
		];

		return (string) array_search( true, $kinds, true );
	}

	/**
	 * Whether a file of a type this plugin added starts the way a browser sniffs as HTML when the server sends no media type.
	 *
	 * @since 1.6.1
	 *
	 * @param string $ext  File extension.
	 * @param string $head The first bytes of the file.
	 *
	 * @return bool
	 */
	private function is_sniffed_html( string $ext, string $head ): bool {

		// Servers send a media type for core extensions and for XML, so only other types this plugin added reach a browser unlabelled.
		return SanitizerHtml::is_sniffed_as_html( $head ) && ! in_array( $ext, self::LABELLED_EXTENSIONS, true ) && Plugin::get_instance()->is_enabled_extension( $ext );
	}

	/**
	 * Get the error shown when an upload is rejected.
	 *
	 * @since 1.6.1
	 *
	 * @return string
	 */
	private function get_error_message(): string {

		return esc_html__( 'This file may contain unsafe content and cannot be uploaded.', 'file-upload-types' );
	}

	/**
	 * Check if the file is gzipped.
	 *
	 * @since 1.5.0
	 *
	 * @param string $file File data.
	 *
	 * @return bool
	 */
	private function is_gzipped( string $file ): bool {

		return 0 === strpos( $file, "\x1f\x8b" );
	}

	/**
	 * Decompress gzip content, refusing one that holds more than the first member, the only one gzdecode() reads.
	 *
	 * @since 1.6.1
	 *
	 * @param string $content Gzip content.
	 *
	 * @return string|false False for a broken stream, a second member or trailing bytes.
	 */
	private function gzdecode_whole( string $content ) {

		// PHP before 7.2 cannot tell where the first member ends.
		if ( ! function_exists( 'inflate_get_read_len' ) ) {
			return false;
		}

		$context = inflate_init( ZLIB_ENCODING_GZIP );
		$decoded = @inflate_add( $context, $content, ZLIB_FINISH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( $decoded === false || inflate_get_status( $context ) !== ZLIB_STREAM_END || inflate_get_read_len( $context ) !== strlen( $content ) ) {
			return false;
		}

		return $decoded;
	}

	/**
	 * Remove JS tags.
	 *
	 * @since 1.5.0
	 *
	 * @param string $content File content.
	 *
	 * @return string
	 */
	private function remove_js_tags( string $content ): string {

		return (string) preg_replace( '/<script[^>]*>.*?<\/script>/sm', '', $content );
	}

	/**
	 * Get allowed tags for HTML.
	 *
	 * @since 1.5.0
	 *
	 * @param array $allowed Preloaded allowed tags.
	 *
	 * @return array
	 */
	private function reformat_allowed_tags( array $allowed ): array {

		$reformatted = [];

		// wp_kses() looks tags up in lowercase, while SVG keys like "linearGradient" are camelCase.
		foreach ( $allowed as $element => $attributes ) {
			$attributes                            = array_map( 'strtolower', $attributes );
			$attributes[]                          = 'id';
			$attributes[]                          = 'class';
			$reformatted[ strtolower( $element ) ] = array_fill_keys( $attributes, [] );
		}

		return $reformatted;
	}

	/**
	 * Check if SVG is allowed.
	 *
	 * @since 1.6.0
	 *
	 * @return bool
	 */
	private function is_svg_allowed(): bool {

		$enabled_types = Plugin::get_instance()->enabled_types();

		return isset( $enabled_types['svg'] );
	}
}
