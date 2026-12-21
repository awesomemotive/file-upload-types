<?php

namespace FileUploadTypes;

/**
 * Main Plugin Class.
 *
 * @since 1.0.0
 */
final class Plugin {

	/**
	 * Instance of this class.
	 *
	 * @since 1.0.0
	 *
	 * @var Plugin
	 */
	protected static $instance;

	/**
	 * Script extensions core withholds from users without `unfiltered_html`.
	 *
	 * @since 1.6.1
	 */
	const SCRIPT_EXTENSIONS = [ 'js', 'mjs', 'cjs', 'es', 'ecma' ];

	/**
	 * SVG extensions, which a browser renders as a document that can run script.
	 *
	 * @since 1.6.1
	 */
	const SVG_EXTENSIONS = [ 'svg', 'svgz' ];

	/**
	 * HTML extensions, which a browser renders as a document that can run script.
	 *
	 * @since 1.6.1
	 */
	const HTML_EXTENSIONS = [ 'html', 'htm', 'xhtml', 'xht', 'ehtml' ];

	/**
	 * Extensions Apache's stock AddCharset lines map to a charset, which then overrides the one the content declares.
	 *
	 * @since 1.6.1
	 */
	// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.ArrayItemNoNewLine
	const CHARSET_EXTENSIONS = [
		'arabic', 'arb', 'ascii', 'b5', 'big5', 'cen', 'cis', 'cn-big5', 'cp-1251', 'cp866', 'cyr', 'euc-cn', 'euc-gb', 'euc-jp', 'euc-kr',
		'euc-tw', 'gb', 'gb2312', 'greek', 'grk', 'heb', 'hebrew', 'iso-10646-ucs-2', 'iso-10646-ucs-4', 'iso-ru', 'iso2022-cn', 'iso2022-jp',
		'iso2022-kr', 'iso8859-1', 'iso8859-10', 'iso8859-13', 'iso8859-14', 'iso8859-15', 'iso8859-16', 'iso8859-2', 'iso8859-3', 'iso8859-4',
		'iso8859-5', 'iso8859-6', 'iso8859-7', 'iso8859-8', 'iso8859-9', 'jis', 'kis', 'koi8', 'koi8-e', 'koi8-r', 'koi8-ru', 'koi8-u',
		'koi8-uk', 'latin1', 'latin10', 'latin2', 'latin3', 'latin4', 'latin5', 'latin6', 'latin8', 'latin9', 'shift_jis', 'sjis', 'trk', 'ua',
		'ucs-2', 'ucs-4', 'ucs2', 'ucs4', 'us-ascii', 'utf16', 'utf16be', 'utf16le', 'utf32', 'utf32be', 'utf32le', 'utf7', 'utf8', 'win-1251',
	];
	// phpcs:enable WordPress.Arrays.ArrayDeclarationSpacing.ArrayItemNoNewLine

	/**
	 * Enabled types, keyed by a hash of the options they were built from.
	 *
	 * @since 1.6.1
	 *
	 * @var array
	 */
	private $enabled_types_cache = [];

	/**
	 * Get a single instance of the class.
	 *
	 * @since 1.0.0
	 *
	 * @return Plugin
	 */
	public static function get_instance(): Plugin {

		static $instance = null;

		if ( ! $instance instanceof self ) {
			$instance = new self();

			$instance->init();
		}

		return $instance;
	}

	/**
	 * Initialize.
	 *
	 * @since 1.1.0
	 */
	public function init() {

		$this->hooks();

		( new Sanitizer() )->hooks();
	}

	/**
	 * Register hooks.
	 *
	 * @since 1.3.0
	 */
	private function hooks() {

		add_action( 'init', [ $this, 'register_admin_area' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( FILE_UPLOAD_TYPES_PLUGIN_FILE ), [ $this, 'plugin_action_links' ], 10, 4 );
		add_filter( 'upload_mimes', [ $this, 'allowed_types' ], 10, 2 );
		add_filter( 'wp_check_filetype_and_ext', [ $this, 'real_file_type' ], 999, 5 );
		add_filter( 'sanitize_file_name', [ $this, 'break_inner_extensions' ] );
	}

	/**
	 * Register admin area.
	 *
	 * @since 1.1.0
	 */
	public function register_admin_area() {

		( new Settings() )->init();
	}

	/**
	 * Add plugin settings page link.
	 *
	 * @since        1.0.0
	 *
	 * @param array|mixed $actions     Plugin Action links.
	 * @param string      $plugin_file Path to the plugin file relative to the plugins' directory.
	 * @param array       $plugin_data An array of plugin data. See `get_plugin_data()`.
	 * @param string      $context     The plugin context.
	 *
	 * @return array
	 * @noinspection PhpMissingParamTypeInspection
	 * @noinspection PhpUnusedParameterInspection
	 * @noinspection HtmlUnknownTarget
	 */
	public function plugin_action_links( $actions, $plugin_file, $plugin_data, $context ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed

		if ( ! current_user_can( Settings::get_capability() ) ) {
			return (array) $actions;
		}

		$new_actions = [
			'settings' => sprintf(
				'<a href="%s" aria-label="%s">%s</a>',
				esc_url( admin_url( 'options-general.php?page=file-upload-types' ) ),
				esc_attr__( 'File Upload Types Settings', 'file-upload-types' ),
				esc_html__( 'Settings', 'file-upload-types' )
			),
		];

		return array_merge( $new_actions, (array) $actions );
	}

	/**
	 * Format mime types stored in the database in the 'ext => mime' format.
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public function enabled_types(): array {

		$stored_types = get_option( 'file_upload_types', [] );
		$cache_key    = md5( (string) wp_json_encode( [ $stored_types, get_option( 'file_upload_types_multiple_mimes' ) ] ) );

		// upload_mimes and real_file_type() run many times per request.
		if ( ! isset( $this->enabled_types_cache[ $cache_key ] ) ) {
			$this->enabled_types_cache = [ $cache_key => $this->build_enabled_types( (array) $stored_types ) ];
		}

		return $this->enabled_types_cache[ $cache_key ];
	}

	/**
	 * Build the 'ext => mime' list from the stored option.
	 *
	 * @since 1.6.1
	 *
	 * @param array $stored_types Value of the file_upload_types option.
	 *
	 * @return array
	 */
	private function build_enabled_types( array $stored_types ): array {

		$enabled_types    = isset( $stored_types['enabled'] ) ? (array) $stored_types['enabled'] : [];
		$custom_types_raw = isset( $stored_types['custom'] ) ? (array) $stored_types['custom'] : [];
		$available_types  = fut_get_available_file_types();
		$return_types     = $this->add_available_types( $available_types, $enabled_types );

		foreach ( $custom_types_raw as $type ) {

			if ( empty( $type['ext'] ) || empty( $type['mime'] ) ) {
				continue;
			}

			$return_types[ fut_get_extensions_pattern( (string) $type['ext'] ) ] = $type['mime'];
		}

		// Drop the types whose every extension was rejected.
		unset( $return_types[''] );

		return $return_types;
	}

	/**
	 * Add available types to return types.
	 *
	 * @since 1.3.0
	 *
	 * @param array $available_types Available types.
	 * @param array $enabled_types   Enabled types.
	 *
	 * @return array
	 */
	private function add_available_types( array $available_types, array $enabled_types ): array {

		$return_types = [];

		foreach ( $available_types as $type ) {
			if ( in_array( $type['ext'], $enabled_types, true ) ) {

				$return_types[ fut_get_extensions_pattern( (string) $type['ext'] ) ] = $type['mime'];
			}
		}

		return $return_types;
	}

	/**
	 * File types allowed uploading.
	 *
	 * @link https://developer.wordpress.org/reference/functions/wp_get_mime_types/
	 *
	 * @since 1.0.0
	 * @since 1.6.1 Added the `$user` parameter.
	 *
	 * @param array|mixed       $mime_types List of all allowed in WordPress mime types.
	 * @param int|\WP_User|null $user       User the list is built for, null for the current user.
	 *
	 * @return array
	 */
	public function allowed_types( $mime_types, $user = null ): array {

		$mime_types = (array) $mime_types;

		// Only add the first mime type to the allowed list. Aliases will be dynamically added when required.
		$enabled_types = array_map(
			static function ( $enabled_types ) {

				return sanitize_mime_type( ! is_array( $enabled_types ) ? $enabled_types : $enabled_types[0] );
			},
			$this->get_user_enabled_types( $user )
		);

		return array_replace( $mime_types, $enabled_types );
	}

	/**
	 * Enabled types the user may upload, with script types kept for `unfiltered_html` holders as in core.
	 *
	 * @since 1.6.1
	 *
	 * @param int|\WP_User|null $user User to check, null for the current user.
	 *
	 * @return array
	 */
	private function get_user_enabled_types( $user = null ): array {

		$enabled_types = $this->enabled_types();

		if ( $this->can_unfiltered_html( $user ) ) {
			return $enabled_types;
		}

		return array_filter(
			$enabled_types,
			static function ( $ext ) {

				// A dotted key like "min\.js" names a file that still ends in ".js".
				return ! array_intersect( explode( '.', implode( '.', self::get_key_extensions( (string) $ext ) ) ), self::SCRIPT_EXTENSIONS );
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Whether the user holds `unfiltered_html`, false before the capability API is loaded.
	 *
	 * @since 1.6.1
	 *
	 * @param int|\WP_User|null $user User to check, null for the current user.
	 *
	 * @return bool
	 */
	private function can_unfiltered_html( $user ): bool {

		if ( ! function_exists( 'current_user_can' ) ) {
			return false;
		}

		return $user ? user_can( $user, 'unfiltered_html' ) : current_user_can( 'unfiltered_html' );
	}

	/**
	 * Break handler, document, script and charset extensions inside a file name.
	 *
	 * @since 1.6.1
	 *
	 * @param string|mixed $filename Sanitized file name.
	 *
	 * @return string
	 */
	public function break_inner_extensions( $filename ): string {

		$filename = (string) $filename;
		$parts    = explode( '.', $filename );

		// Apache applies inner extensions too: "x.html.foo" is served as HTML, "x.utf16le.xml" as UTF-16.
		if ( count( $parts ) < 3 ) {
			return $filename;
		}

		$last   = array_pop( $parts );
		$active = $this->can_unfiltered_html( null )
			? []
			: array_merge( self::SVG_EXTENSIONS, self::HTML_EXTENSIONS, self::SCRIPT_EXTENSIONS, self::CHARSET_EXTENSIONS );
		$inner  = array_map(
			static function ( $part ) use ( $active ) {

				return fut_is_denied_extension( $part ) || in_array( strtolower( $part ), $active, true ) ? $part . '_' : $part;
			},
			array_slice( $parts, 1 )
		);

		return implode( '.', array_merge( [ $parts[0] ], $inner, [ $last ] ) );
	}

	/**
	 * Filters the "real" file type of the given file.
	 *
	 * @since 1.0.0
	 *
	 * @param array|mixed   $file_data File data array containing 'ext', 'type', and 'proper_filename' keys.
	 * @param string        $file      Full path to the file.
	 * @param string        $filename  The name of the file
	 *                                 (may differ from $file due to $file being in a tmp directory).
	 * @param string[]|null $mimes     Key is the file extension with value as the mime type.
	 * @param string|false  $real_mime The actual mime type or false if the type cannot be determined.
	 *
	 * @return array
	 * @noinspection PhpUnusedParameterInspection
	 * @noinspection PhpMissingParamTypeInspection
	 * @noinspection DisconnectedForeachInstructionInspection
	 */
	public function real_file_type( $file_data, $file, $filename, $mimes, $real_mime ): array { // phpcs:ignore WPForms.PHP.HooksMethod.InvalidPlaceForAddingHooks, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed

		$file_data = (array) $file_data;

		// We don't need to do anything if the file uploads normally.
		if ( ! empty( $file_data['ext'] ) || ! empty( $file_data['type'] ) ) {
			return $file_data;
		}

		$enabled_types = $this->get_user_enabled_types();

		// Core tried only the first key that matches, so "rss|xml" would hide every mime of "xml".
		foreach ( $this->get_enabled_keys( $enabled_types, (string) $filename, $mimes ) as $type_key ) {

			$aliases = array_map( 'sanitize_mime_type', (array) $enabled_types[ $type_key ] );

			foreach ( $aliases as $mime ) {
				// Remove filter to avoid infinite redirection.
				remove_filter( 'wp_check_filetype_and_ext', [ $this, 'real_file_type' ], 999 );

				$mime_filter = static function ( $mime_types ) use ( $mime, $type_key ) {

					$mime_types[ $type_key ] = $mime;

					return $mime_types;
				};

				// Add alias mime to the allowed mime types.
				add_filter( 'upload_mimes', $mime_filter );

				// Validate the new mime/extension pair.
				$file_data = wp_check_filetype_and_ext( $file, $filename, [ $type_key => $mime ] );

				// Remove filter to add another mime type.
				remove_filter( 'upload_mimes', $mime_filter );

				// Continue the process.
				add_filter( 'wp_check_filetype_and_ext', [ $this, 'real_file_type' ], 999, 5 );

				if ( ! empty( $file_data['ext'] ) || ! empty( $file_data['type'] ) ) {
					return $file_data;
				}
			}
		}

		return $file_data;
	}

	/**
	 * Whether an extension, like "foo" or "tar.gz", belongs to a type this plugin enabled.
	 *
	 * @since 1.6.1
	 *
	 * @param string $ext File extension.
	 *
	 * @return bool
	 */
	public function is_enabled_extension( string $ext ): bool {

		foreach ( array_keys( $this->enabled_types() ) as $key ) {
			if ( in_array( strtolower( $ext ), self::get_key_extensions( (string) $key ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the extensions an enabled type key names, like "atom" and "xml" for "atom|xml", or "tar.gz" for "tar\.gz".
	 *
	 * @since 1.6.1
	 *
	 * @param string $key Enabled type key, built by fut_get_extensions_pattern().
	 *
	 * @return array
	 */
	private static function get_key_extensions( string $key ): array {

		return explode( '|', str_replace( '\.', '.', $key ) );
	}

	/**
	 * Get the enabled type keys, like "atom|xml" and "xml", that match the file name the way wp_check_filetype() matches it.
	 *
	 * @since 1.6.1
	 *
	 * @param array       $enabled_types Enabled types in the 'ext => mime' format.
	 * @param string      $filename      File name.
	 * @param array|mixed $mimes         Mime map the caller passed to wp_check_filetype_and_ext(), if any.
	 *
	 * @return array
	 */
	private function get_enabled_keys( array $enabled_types, string $filename, $mimes ): array {

		$keys = array_map( 'strval', array_keys( $enabled_types ) );

		// A caller that passes its own map, like the font upload endpoint, allows only the types in it.
		if ( is_array( $mimes ) && $mimes ) {
			$keys = array_intersect( $keys, array_map( 'strval', array_keys( $mimes ) ) );
		}

		return array_values(
			array_filter(
				$keys,
				static function ( $key ) use ( $filename ) {

					return (bool) preg_match( '!\.(' . $key . ')$!i', $filename );
				}
			)
		);
	}
}
