<?php

namespace FileUploadTypes;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader properties are camelCase.

use XMLReader;

/**
 * Compare an SVG with its sanitized copy as XML trees, so formatting that wp_kses() rewrites does not count.
 *
 * @since 1.6.1
 */
class SanitizerSvgTree {

	/**
	 * Elements whose camelCase attributes stay exact, as a lowercased attributeName is inert while the original is not.
	 *
	 * @since 1.6.1
	 */
	const ANIMATION_ELEMENTS = [ 'animate', 'animateTransform' ];

	/**
	 * Declared encodings read the same by libxml and a browser, whatever charset the server adds.
	 *
	 * @since 1.6.1
	 */
	const ENCODINGS = '/^(?:utf-?8|us-ascii)$/i';

	/**
	 * Node types read as text, merged when adjacent.
	 *
	 * @since 1.6.1
	 */
	const TEXT_NODES = [ XMLReader::TEXT, XMLReader::CDATA, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE ];

	/**
	 * Whether the original SVG has the same tree as its sanitized copy.
	 *
	 * @since 1.6.1
	 *
	 * @param string $original  SVG content, decompressed.
	 * @param string $sanitized Its sanitized copy.
	 *
	 * @return bool
	 */
	public static function is_same( string $original, string $sanitized ): bool {

		if ( ! self::can_read( $original ) ) {
			return false;
		}

		$tree = self::read( $original );

		return $tree !== null && $tree === self::read( $sanitized );
	}

	/**
	 * Whether the content is UTF-8, small enough for libxml to read in linear time, and passes the prescan limits.
	 *
	 * @since 1.6.1
	 *
	 * @param string $content SVG content.
	 *
	 * @return bool
	 */
	private static function can_read( string $content ): bool {

		if ( ! class_exists( 'XMLReader' ) ) {
			return false;
		}

		if ( LIBXML_VERSION < SanitizerXml::LINEAR_PARSER_VERSION && strlen( $content ) > SanitizerXml::SLOW_PARSER_LIMIT ) {
			return false;
		}

		// A UTF-16 document starts with a byte order mark or a NUL byte.
		if ( preg_match( '/^(?:\xFF\xFE|\xFE\xFF|\x00|.\x00)/s', $content ) ) {
			return false;
		}

		$declaration = (string) preg_replace( '/^\xEF\xBB\xBF/', '', substr( $content, 0, 1024 ) );

		if ( preg_match( SanitizerXml::DECLARED_ENCODING, $declaration, $label ) && ! preg_match( self::ENCODINGS, $label[2] ) ) {
			return false;
		}

		return ! ( new SanitizerXmlPrescan() )->is_refused( $content );
	}

	/**
	 * Read the content into a list of node tokens.
	 *
	 * @since 1.6.1
	 *
	 * @param string $content SVG content.
	 *
	 * @return array|null Null when libxml reports an error or a warning.
	 */
	private static function read( string $content ) {

		$reader          = new XMLReader();
		$internal_errors = libxml_use_internal_errors( true );

		libxml_clear_errors();

		$tokens = $reader->XML( $content, null, LIBXML_NONET ) ? self::read_tokens( $reader ) : [];
		$failed = ! $tokens || libxml_get_errors();

		$reader->close();
		libxml_clear_errors();
		libxml_use_internal_errors( $internal_errors );

		return $failed ? null : $tokens;
	}

	/**
	 * Read the nodes of an opened reader, adjacent text merged and every element closed explicitly.
	 *
	 * @since 1.6.1
	 *
	 * @param XMLReader $reader Opened reader.
	 *
	 * @return array
	 */
	private static function read_tokens( XMLReader $reader ): array {

		$tokens = [];
		$text   = null;

		while ( $reader->read() ) {
			if ( in_array( $reader->nodeType, self::TEXT_NODES, true ) ) {
				$text .= $reader->value;

				continue;
			}

			if ( $text !== null ) {
				$tokens[] = [ 'text', $text ];
				$text     = null;
			}

			array_push( $tokens, ...self::read_node( $reader ) );
		}

		if ( $text !== null ) {
			$tokens[] = [ 'text', $text ];
		}

		return $tokens;
	}

	/**
	 * Read the current node other than text, a self-closing element followed by its end.
	 *
	 * @since 1.6.1
	 *
	 * @param XMLReader $reader Reader on a node.
	 *
	 * @return array
	 */
	private static function read_node( XMLReader $reader ): array {

		if ( $reader->nodeType === XMLReader::END_ELEMENT ) {
			return [ [ 'end' ] ];
		}

		if ( $reader->nodeType !== XMLReader::ELEMENT ) {
			return [ [ $reader->nodeType, $reader->name, $reader->value ] ];
		}

		$element = [ 'element', $reader->namespaceURI, $reader->name, self::read_attributes( $reader ) ];

		return $reader->isEmptyElement ? [ $element, [ 'end' ] ] : [ $element ];
	}

	/**
	 * Read the attributes of the current element, namespace declarations included, sorted by name.
	 *
	 * @since 1.6.1
	 *
	 * @param XMLReader $reader Reader on an element.
	 *
	 * @return array
	 */
	private static function read_attributes( XMLReader $reader ): array {

		$folded     = self::get_case_folded()[ $reader->name ] ?? [];
		$attributes = [];

		while ( $reader->moveToNextAttribute() ) {
			$name = $reader->name;

			if ( in_array( $name, $folded, true ) ) {
				$name = strtolower( $name );
			}

			$attributes[] = [ $name, $reader->namespaceURI, $reader->value ];
		}

		$reader->moveToElement();
		sort( $attributes );

		return $attributes;
	}

	/**
	 * Get the camelCase attributes of the SVG allow-list, which wp_kses() lowercases, by element.
	 *
	 * @since 1.6.1
	 *
	 * @return array
	 */
	private static function get_case_folded(): array {

		static $folded = null;

		if ( $folded === null ) {
			$camel_case = array_map(
				static function ( $names ) {

					return preg_grep( '/[A-Z]/', $names );
				},
				SanitizerSvg::ALLOWED
			);

			$folded = array_diff_key( array_filter( $camel_case ), array_flip( self::ANIMATION_ELEMENTS ) );
		}

		return $folded;
	}
}
