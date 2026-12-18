<?php

namespace FileUploadTypes;

use DOMDocument;
use DOMXPath;
use XMLReader;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM and XMLReader properties are camelCase.

/**
 * XML active content check.
 *
 * @since 1.6.1
 */
class SanitizerXml {

	/**
	 * Namespaces a browser renders as live markup inside any XML document.
	 *
	 * @since 1.6.1
	 */
	const DENIED_NAMESPACES = [
		'http://www.w3.org/1999/xhtml',
		'http://www.w3.org/2000/svg',
		'http://www.w3.org/1998/Math/MathML',
		'http://www.w3.org/1999/XSL/Transform',
		'http://www.w3.org/1999/xlink',
		'http://www.w3.org/2001/xml-events',
		'http://www.mozilla.org/keymaster/gatekeeper/there.is.only.xul',
	];

	/**
	 * Errors after which a parse may hide markup: a libxml size, depth or entity limit, or an attribute redefined, as the projection can merge distinct names.
	 *
	 * @since 1.6.1
	 */
	const HIDING_ERRORS = '/excessive depth|too long|huge|entity reference loop|amplification|redefined/i';

	/**
	 * The encoding label of an XML declaration.
	 *
	 * @since 1.6.1
	 */
	const DECLARED_ENCODING = '/^\s*<\?xml\b[^>]*?\bencoding\s*=\s*(["\'])\s*([^"\']*?)\s*\1/i';

	/**
	 * Encodings in which every byte below 0x80 is that ASCII character, unlike Shift_JIS, Big5, GBK or ISO-2022-JP, so a browser reads what the projection shows.
	 *
	 * @since 1.6.1
	 */
	const ASCII_ENCODINGS = '/^(?:utf-?8|utf-?16(?:le|be)?|us-ascii|ascii|iso[-_]?8859[-_]?\d{1,2}|latin-?\d|windows-125\d|cp125\d|koi8-[ru]|macintosh|ibm866|euc-jp)$/i';

	/**
	 * Parser options: no network access, and the declared encoding ignored, as libxml reads the ASCII projection.
	 *
	 * 2097152 is XML_PARSE_IGNORE_ENC (libxml 2.9), which PHP does not name.
	 *
	 * @since 1.6.1
	 */
	const PARSE_OPTIONS = LIBXML_NONET | 2097152;

	/**
	 * Size above which a malformed document is refused rather than recovered, as recovering builds its whole tree.
	 *
	 * @since 1.6.1
	 */
	const RECOVER_LIMIT = 1048576;

	/**
	 * Size above which libxml before 2.11 does not read a document, as its push parser rescans an unfinished construct on every chunk.
	 *
	 * @since 1.6.1
	 */
	const SLOW_PARSER_LIMIT = 1048576;

	/**
	 * First libxml version whose push parser reads in linear time, 2.11.0.
	 *
	 * @since 1.6.1
	 */
	const LINEAR_PARSER_VERSION = 21100;

	/**
	 * Stream result: the document was read to its end and carries nothing active.
	 *
	 * @since 1.6.1
	 */
	const CLEAN = 'clean';

	/**
	 * Stream result: the document carries active content, or the parse met an error that may hide markup.
	 *
	 * @since 1.6.1
	 */
	const ACTIVE = 'active';

	/**
	 * Stream result: the document is malformed, so the stream stopped before its end.
	 *
	 * @since 1.6.1
	 */
	const BROKEN = 'broken';

	/**
	 * Whether content of any type stays harmless if a server serves it as XML.
	 *
	 * @since 1.6.1
	 *
	 * @param string $content File content.
	 *
	 * @return bool
	 */
	public static function is_inert( string $content ): bool {

		return self::is_inert_source( substr( $content, 0, 2048 ), $content, false );
	}

	/**
	 * Whether a file of any type stays harmless if a server serves it as XML, read from disk.
	 *
	 * @since 1.6.1
	 *
	 * @param string $path File path.
	 *
	 * @return bool
	 */
	public static function is_inert_file( string $path ): bool {

		return self::is_inert_source( (string) file_get_contents( $path, false, null, 0, 2048 ), $path, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * Whether content may start an XML document: markup or only whitespace so far, after an optional byte order mark.
	 *
	 * @since 1.6.1
	 *
	 * @param string $content File content, or its first bytes.
	 *
	 * @return bool
	 */
	public static function may_be_xml( string $content ): bool {

		return (bool) preg_match( '/^(?:\xEF\xBB\xBF)?\s*(?:<|$)|^\xFE\xFF|^\xFF\xFE|^\x00</D', $content );
	}

	/**
	 * Get the ASCII projection of XML bytes, the text every ASCII-compatible decoding a browser applies agrees on.
	 *
	 * @since 1.6.1
	 *
	 * @param string $bytes    Content.
	 * @param string $order    UTF-16 byte order, "le" or "be", empty for a byte-oriented encoding.
	 * @param bool   $at_start Whether the bytes start the document, where a byte order mark is dropped.
	 *
	 * @return string
	 */
	public static function project( string $bytes, string $order, bool $at_start = true ): string {

		if ( $at_start ) {
			$bytes = (string) preg_replace( '/^(?:\xEF\xBB\xBF|\xFF\xFE|\xFE\xFF)/', '', $bytes );
		}

		if ( $order !== '' ) {
			$bytes = self::project_utf16( $bytes, $order );
		}

		// Markup and namespace URIs are ASCII; a non-ASCII byte becomes "x", a name character as the browser reads it, and a control
		// byte XML forbids "?". DEL is a legal XML character, so it stays: as "?" it would close "<?pi \x7F>" early.
		return (string) preg_replace( [ '/[\x80-\xFF]/', '/[\x00-\x08\x0B\x0C\x0E-\x1F]/' ], [ 'x', '?' ], $bytes );
	}

	/**
	 * Get the ASCII characters of UTF-16 bytes, with one "x" for any other code unit.
	 *
	 * @since 1.6.1
	 *
	 * @param string $bytes UTF-16 content of even length.
	 * @param string $order Byte order, "le" or "be".
	 *
	 * @return string
	 */
	private static function project_utf16( string $bytes, string $order ): string {

		$projected = '';
		$length    = strlen( $bytes );

		// Short chunks keep every run well below the PCRE JIT stack limit, which about 27k code units exhaust.
		for ( $offset = 0; $offset < $length; $offset += 4096 ) {
			$projected .= self::project_utf16_chunk( substr( $bytes, $offset, 4096 ), $order );
		}

		return $projected;
	}

	/**
	 * Get the ASCII characters of a UTF-16 chunk, matching code units in runs.
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk UTF-16 content of even length.
	 * @param string $order Byte order, "le" or "be".
	 *
	 * @return string
	 */
	private static function project_utf16_chunk( string $chunk, string $order ): string {

		// A NUL code unit counts as non-ASCII, so it becomes "x" rather than vanishing with the high bytes.
		$ascii     = $order === 'le' ? '[\x01-\x7F]\x00' : '\x00[\x01-\x7F]';
		$projected = preg_replace_callback(
			'/(?:' . $ascii . ')+|(?:(?!' . $ascii . ')[\s\S]{2})+/',
			static function ( $run ) use ( $ascii ) {

				return preg_match( '/^' . $ascii . '/', $run[0] ) ? str_replace( "\x00", '', $run[0] ) : str_repeat( 'x', (int) ( strlen( $run[0] ) / 2 ) );
			},
			$chunk
		);

		return is_string( $projected ) ? $projected : self::project_utf16_units( $chunk, $order );
	}

	/**
	 * Get the ASCII characters of a UTF-16 chunk one code unit at a time, for when PCRE fails.
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk UTF-16 content of even length.
	 * @param string $order Byte order, "le" or "be".
	 *
	 * @return string
	 */
	private static function project_utf16_units( string $chunk, string $order ): string {

		$projected = '';

		foreach ( (array) unpack( ( $order === 'le' ? 'v' : 'n' ) . '*', $chunk ) as $unit ) {
			$projected .= $unit > 0 && $unit < 0x80 ? chr( $unit ) : 'x';
		}

		return $projected;
	}

	/**
	 * Whether content or a file stays harmless if a server serves it as XML.
	 *
	 * @since 1.6.1
	 *
	 * @param string $head    The first bytes of the content.
	 * @param string $source  Content, or a file path.
	 * @param bool   $is_path Whether the source is a file path.
	 *
	 * @return bool
	 */
	private static function is_inert_source( string $head, string $source, bool $is_path ): bool {

		if ( ! self::may_be_xml( $head ) ) {
			return true;
		}

		// Without the XML extensions, or a libxml that can ignore the declared encoding, the markup cannot be checked.
		if ( ! self::can_check() ) {
			return false;
		}

		$order = self::get_utf16_order( $head );

		return ! self::has_unsafe_declaration( self::project( $head, $order ) ) && ! self::has_active_content( $source, $is_path, $order );
	}

	/**
	 * Whether XMLReader, DOM and a libxml that supports XML_PARSE_IGNORE_ENC are available.
	 *
	 * @since 1.6.1
	 *
	 * @return bool
	 */
	private static function can_check(): bool {

		return class_exists( 'XMLReader' ) && class_exists( 'DOMDocument' ) && LIBXML_VERSION >= 20900;
	}

	/**
	 * Get the UTF-16 byte order a browser reads the document in, from a byte order mark or a leading "<".
	 *
	 * @since 1.6.1
	 *
	 * @param string $head The first bytes of the content.
	 *
	 * @return string "le", "be", or empty for a byte-oriented encoding.
	 */
	private static function get_utf16_order( string $head ): string {

		if ( preg_match( '/^(?:\xFF\xFE|<\x00)/', $head ) ) {
			return 'le';
		}

		return preg_match( '/^(?:\xFE\xFF|\x00<)/', $head ) ? 'be' : '';
	}

	/**
	 * Whether the XML declaration hides its encoding past the head or names an encoding that is not ASCII-transparent.
	 *
	 * @since 1.6.1
	 *
	 * @param string $prolog ASCII projection of the first bytes of the content.
	 *
	 * @return bool
	 */
	private static function has_unsafe_declaration( string $prolog ): bool {

		if ( ! preg_match( '/^\s*<\?xml\b/', $prolog ) ) {
			return false;
		}

		if ( strpos( $prolog, '?>' ) === false ) {
			return true;
		}

		return preg_match( self::DECLARED_ENCODING, $prolog, $label ) && ! preg_match( self::ASCII_ENCODINGS, $label[2] );
	}

	/**
	 * Whether the document has a construct that makes a browser render or run markup.
	 *
	 * @since 1.6.1
	 *
	 * @param string $source  Content, or a file path.
	 * @param bool   $is_path Whether the source is a file path.
	 * @param string $order   UTF-16 byte order, or empty.
	 *
	 * @return bool
	 */
	private static function has_active_content( string $source, bool $is_path, string $order ): bool {

		if ( LIBXML_VERSION < self::LINEAR_PARSER_VERSION && self::get_size( $source, $is_path ) > self::SLOW_PARSER_LIMIT ) {
			return true;
		}

		$result = self::stream( $source, $is_path, $order );

		// A browser renders a malformed document up to its first error, which the stream drops.
		return $result === self::BROKEN ? self::has_active_recovered( $source, $is_path, $order ) : $result === self::ACTIVE;
	}

	/**
	 * Whether what libxml recovers of a malformed document has a construct that makes a browser render or run markup.
	 *
	 * @since 1.6.1
	 *
	 * @param string $source  Content, or a file path.
	 * @param bool   $is_path Whether the source is a file path.
	 * @param string $order   UTF-16 byte order, or empty.
	 *
	 * @return bool
	 */
	private static function has_active_recovered( string $source, bool $is_path, string $order ): bool {

		$dom = self::recover( $source, $is_path, $order );

		// Without a root element a browser renders nothing.
		if ( ! $dom instanceof DOMDocument || ! $dom->documentElement ) {
			return $dom === false;
		}

		if ( self::has_active_prolog( $dom ) ) {
			return true;
		}

		return self::stream( (string) $dom->saveXML( $dom->documentElement ), false, '' ) !== self::CLEAN;
	}

	/**
	 * Whether a recovered document has an internal DTD subset or an xml-stylesheet instruction before its root.
	 *
	 * @since 1.6.1
	 *
	 * @param DOMDocument $dom Recovered document.
	 *
	 * @return bool
	 */
	private static function has_active_prolog( DOMDocument $dom ): bool {

		// Serializing the root alone drops the prolog, where an internal subset can declare entities that rebuild markup.
		if ( $dom->doctype && trim( (string) $dom->doctype->internalSubset ) !== '' ) {
			return true;
		}

		return (bool) ( new DOMXPath( $dom ) )->evaluate( "boolean(/processing-instruction('xml-stylesheet'))" );
	}

	/**
	 * Read the document node by node.
	 *
	 * @since 1.6.1
	 *
	 * @param string $source  Content, or a file path.
	 * @param bool   $is_path Whether the source is a file path.
	 * @param string $order   UTF-16 byte order, or empty.
	 *
	 * @return string CLEAN, ACTIVE or BROKEN.
	 */
	private static function stream( string $source, bool $is_path, string $order ): string {

		$reader          = new XMLReader();
		$internal_errors = libxml_use_internal_errors( true );

		libxml_clear_errors();

		SanitizerXmlFilter::reset_refused();

		// A source the reader cannot open cannot be checked, nor one the prescan cut.
		$active = ! self::open( $reader, $source, $is_path, $order ) || self::reads_active_node( $reader ) || SanitizerXmlFilter::is_refused();
		$errors = self::get_error_messages();

		libxml_clear_errors();
		libxml_use_internal_errors( $internal_errors );

		// A parse stopped at a limit may hide markup past it, and a redefined attribute may be two names the browser tells apart.
		if ( $active || preg_grep( self::HIDING_ERRORS, $errors ) ) {
			return self::ACTIVE;
		}

		return $errors ? self::BROKEN : self::CLEAN;
	}

	/**
	 * Point the reader at the ASCII projection of content or a file, a file read through a stream filter.
	 *
	 * @since 1.6.1
	 *
	 * @param XMLReader $reader  Reader.
	 * @param string    $source  Content, or a file path.
	 * @param bool      $is_path Whether the source is a file path.
	 * @param string    $order   UTF-16 byte order, or empty.
	 *
	 * @return bool
	 */
	private static function open( XMLReader $reader, string $source, bool $is_path, string $order ): bool {

		if ( ! $is_path ) {
			$content = self::project( $source, $order );

			// An empty projection reads as an empty document, not as a source that failed to open.
			return ! ( new SanitizerXmlPrescan() )->is_refused( $content ) && $reader->XML( $content !== '' ? $content : ' ', null, self::PARSE_OPTIONS );
		}

		if ( PHP_VERSION_ID >= 80000 ) {
			return $reader->open( SanitizerXmlFilter::get_uri( $source, $order ), null, self::PARSE_OPTIONS );
		}

		// PHP 7 opens no stream while another plugin has disabled the entity loader, and without DTD options nothing external loads.
		$disabled = libxml_disable_entity_loader( false ); // phpcs:ignore Generic.PHP.DeprecatedFunctions.Deprecated
		$opened   = $reader->open( SanitizerXmlFilter::get_uri( $source, $order ), null, self::PARSE_OPTIONS );

		libxml_disable_entity_loader( $disabled ); // phpcs:ignore Generic.PHP.DeprecatedFunctions.Deprecated

		return $opened;
	}

	/**
	 * Whether the reader reaches an active node before the end of the document or its first error.
	 *
	 * @since 1.6.1
	 *
	 * @param XMLReader $reader Opened reader.
	 *
	 * @return bool
	 */
	private static function reads_active_node( XMLReader $reader ): bool {

		// A broken document is recovered whole, so reading past an error would only pile up libxml errors in memory.
		while ( $reader->read() && ! self::has_error() ) {
			// Elements are most of the nodes, so they skip the other checks and walk attributes only when they have some.
			$active = $reader->nodeType === XMLReader::ELEMENT
				? in_array( $reader->namespaceURI, self::DENIED_NAMESPACES, true ) || ( $reader->hasAttributes && self::has_denied_attribute( $reader ) )
				: self::is_active_node( $reader );

			if ( $active ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether libxml raised an error, not only warnings, since its errors were last cleared.
	 *
	 * @since 1.6.1
	 *
	 * @return bool
	 */
	private static function has_error(): bool {

		if ( ! libxml_get_last_error() ) {
			return false;
		}

		if ( self::get_error_messages() ) {
			return true;
		}

		// A warning, such as for a relative namespace URI, leaves the document well-formed; dropping it keeps the list short.
		libxml_clear_errors();

		return false;
	}

	/**
	 * Get the messages of the libxml errors raised since they were last cleared, warnings left out.
	 *
	 * @since 1.6.1
	 *
	 * @return array
	 */
	private static function get_error_messages(): array {

		$errors = array_filter(
			libxml_get_errors(),
			static function ( $error ) {

				return $error->level >= LIBXML_ERR_ERROR;
			}
		);

		return array_column( $errors, 'message' );
	}

	/**
	 * Whether the current node, other than an element, is an internal DTD subset or an xml-stylesheet instruction.
	 *
	 * @since 1.6.1
	 *
	 * @param XMLReader $reader Reader on the node.
	 *
	 * @return bool
	 */
	private static function is_active_node( XMLReader $reader ): bool {

		// An internal subset can declare entities or default attributes that rebuild markup in the browser.
		// Its "[" is the first outside the quoted literals of the external identifier.
		if ( $reader->nodeType === XMLReader::DOC_TYPE ) {
			return strpos( (string) preg_replace( '/"[^"]*"|\'[^\']*\'/', '', (string) $reader->readOuterXml() ), '[' ) !== false;
		}

		return $reader->nodeType === XMLReader::PI && $reader->name === 'xml-stylesheet';
	}

	/**
	 * Whether any attribute of the current element belongs to a denied namespace or declares one.
	 *
	 * @since 1.6.1
	 *
	 * @param XMLReader $reader Reader on an element.
	 *
	 * @return bool
	 */
	private static function has_denied_attribute( XMLReader $reader ): bool {

		$denied = false;

		// The projection maps distinct non-ASCII prefixes to one, so libxml may bind a prefix the browser does not.
		while ( ! $denied && $reader->moveToNextAttribute() ) {
			$denied = in_array( $reader->namespaceURI, self::DENIED_NAMESPACES, true )
				|| ( $reader->namespaceURI === 'http://www.w3.org/2000/xmlns/' && in_array( $reader->value, self::DENIED_NAMESPACES, true ) );
		}

		$reader->moveToElement();

		return $denied;
	}

	/**
	 * Get what libxml recovers of a malformed document, without network access or entity substitution.
	 *
	 * @since 1.6.1
	 *
	 * @param string $source  Content, or a file path.
	 * @param bool   $is_path Whether the source is a file path.
	 * @param string $order   UTF-16 byte order, or empty.
	 *
	 * @return DOMDocument|false|null False when the document cannot be recovered whole or the parse met an error that may hide markup, null when nothing parses.
	 */
	private static function recover( string $source, bool $is_path, string $order ) {

		$content = self::read_recoverable( $source, $is_path, $order );

		if ( $content === false ) {
			return false;
		}

		$dom          = new DOMDocument();
		$dom->recover = true;
		$hidden       = false;

		// Errors pass through a handler as warnings and notices, since storing every one of a malformed megabyte takes hundreds of megabytes.
		$internal_errors = libxml_use_internal_errors( false );

		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function ( $level, $message ) use ( &$hidden ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed

				$hidden = $hidden || preg_match( self::HIDING_ERRORS, $message );

				return true;
			},
			E_WARNING | E_NOTICE
		);

		$loaded = $content !== '' && $dom->loadXML( $content, self::PARSE_OPTIONS );

		restore_error_handler();
		libxml_use_internal_errors( $internal_errors );

		if ( $hidden ) {
			return false;
		}

		return $loaded ? $dom : null;
	}

	/**
	 * Get the ASCII projection of a malformed document to recover, unless it is too large or the prescan refuses it.
	 *
	 * @since 1.6.1
	 *
	 * @param string $source  Content, or a file path.
	 * @param bool   $is_path Whether the source is a file path.
	 * @param string $order   UTF-16 byte order, or empty.
	 *
	 * @return string|false
	 */
	private static function read_recoverable( string $source, bool $is_path, string $order ) {

		if ( self::get_size( $source, $is_path ) > self::RECOVER_LIMIT ) {
			return false;
		}

		SanitizerXmlFilter::reset_refused();

		$content = self::read_projected( $source, $is_path, $order );

		// The prescan cuts the stream where it refuses it, which would leave the rest of the document unchecked.
		if ( SanitizerXmlFilter::is_refused() ) {
			return false;
		}

		// Recovery parses past prolog errors whose recovery the prescan does not model,
		// so the document is rescanned as if it had no prolog, and refused on any markup declaration.
		return preg_match( '/<!(?:ATTLIST|ENTITY|ELEMENT|NOTATION)/', $content ) || ( new SanitizerXmlPrescan( false ) )->is_refused( $content ) ? false : $content;
	}

	/**
	 * Get the size of a source in bytes.
	 *
	 * @since 1.6.1
	 *
	 * @param string $source  Content, or a file path.
	 * @param bool   $is_path Whether the source is a file path.
	 *
	 * @return int
	 */
	private static function get_size( string $source, bool $is_path ): int {

		if ( ! $is_path ) {
			return strlen( $source );
		}

		// A file written in chunks may have been sized earlier in the request, and PHP caches the stat.
		clearstatcache( true, $source );

		return (int) filesize( $source );
	}

	/**
	 * Get the ASCII projection of content or a file.
	 *
	 * @since 1.6.1
	 *
	 * @param string $source  Content, or a file path.
	 * @param bool   $is_path Whether the source is a file path.
	 * @param string $order   UTF-16 byte order, or empty.
	 *
	 * @return string
	 */
	private static function read_projected( string $source, bool $is_path, string $order ): string {

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return $is_path ? (string) file_get_contents( SanitizerXmlFilter::get_uri( $source, $order ) ) : self::project( $source, $order );
	}
}
