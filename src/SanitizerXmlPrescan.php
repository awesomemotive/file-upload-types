<?php

namespace FileUploadTypes;

/**
 * Scans the ASCII projection of an XML document chunk by chunk for what libxml before 2.12 parses in superlinear time.
 *
 * @since 1.6.1
 */
class SanitizerXmlPrescan {

	/**
	 * Most attributes allowed on one tag, as libxml before 2.12 checks them for duplicates in quadratic time.
	 *
	 * @since 1.6.1
	 */
	const LIMIT = 512;

	/**
	 * Most namespace declarations allowed in a document, as libxml before 2.12 walks every one in scope for each prefixed name.
	 *
	 * @since 1.6.1
	 */
	const NAMESPACE_LIMIT = 128;

	/**
	 * Longest attribute name start carried into the next chunk, enough to tell an xmlns declaration.
	 *
	 * @since 1.6.1
	 */
	const CARRY_LIMIT = 64;

	/**
	 * Whitespace characters of XML, the only ones the projection keeps below a space.
	 *
	 * @since 1.6.1
	 */
	const WHITESPACE = " \t\n\r";

	/**
	 * Mode a start tag moves to on each character that ends its run of names and "=" signs.
	 *
	 * @since 1.6.1
	 */
	const TAG_TRANSITIONS = [
		'<' => 'open',
		'>' => 'text',
		'"' => 'quote',
		"'" => 'quote',
	];

	/**
	 * Mode the character after a "<" opens, other than a start tag.
	 *
	 * @since 1.6.1
	 */
	const OPEN_TRANSITIONS = [
		'!' => 'text',
		'?' => 'text',
		'/' => 'text',
		'<' => 'open',
	];

	/**
	 * Mode the character after a "<" opens before the root element, other than a start tag or text.
	 *
	 * @since 1.6.1
	 */
	const PROLOG_TRANSITIONS = [
		'!' => 'declaration',
		'?' => 'instruction',
		'<' => 'open',
	];

	/**
	 * Where the scan stands: "text", "open" right after a "<", "tag" inside a start tag, "quote" inside a value,
	 * or, before the root element, "declaration" after "<!", "comment", "instruction" or "doctype".
	 *
	 * @since 1.6.1
	 *
	 * @var string
	 */
	private $mode = 'text';

	/**
	 * Quote character of the attribute value or DOCTYPE literal the scan is in.
	 *
	 * @since 1.6.1
	 *
	 * @var string
	 */
	private $quote = '';

	/**
	 * "=" signs counted in the current start tag, one per attribute.
	 *
	 * @since 1.6.1
	 *
	 * @var int
	 */
	private $count = 0;

	/**
	 * Namespace declarations counted in the document so far.
	 *
	 * @since 1.6.1
	 *
	 * @var int
	 */
	private $namespaces = 0;

	/**
	 * Text a chunk ended in that the next chunk completes: an attribute name, a declaration keyword or a closing delimiter.
	 *
	 * @since 1.6.1
	 *
	 * @var string
	 */
	private $carry = '';

	/**
	 * Whether the scan is still before the start tag of the root element, where libxml parses a DOCTYPE.
	 *
	 * @since 1.6.1
	 *
	 * @var bool
	 */
	private $prolog = true;

	/**
	 * Whether the document passed a limit or has an internal DTD subset.
	 *
	 * @since 1.6.1
	 *
	 * @var bool
	 */
	private $refused = false;

	/**
	 * Set where the scan starts.
	 *
	 * @since 1.6.1
	 *
	 * @param bool $prolog Whether the document starts with a prolog, or every "<" may open a tag.
	 */
	public function __construct( bool $prolog = true ) {

		$this->prolog = $prolog;
	}

	/**
	 * Whether the document read so far, this chunk included, has a tag with more attributes than LIMIT,
	 * more namespace declarations than NAMESPACE_LIMIT, or an internal DTD subset.
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk Next chunk of the ASCII projection.
	 *
	 * @return bool
	 */
	public function is_refused( string $chunk ): bool {

		// The prolog is walked whole, as a "<" inside a DOCTYPE literal does not end it the way it ends a tag.
		$from = $this->prolog ? $this->walk( $chunk, 0, strlen( $chunk ), true ) : 0;

		return $this->refused || $this->walk_rest( $chunk, $from );
	}

	/**
	 * Walk a chunk after the prolog, skipping the part between its first and last "<" when no tag there can pass a limit.
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk Chunk of the projection.
	 * @param int    $from  Offset the walk starts at.
	 *
	 * @return bool Whether the document is refused.
	 */
	private function walk_rest( string $chunk, int $from ): bool {

		$first = strpos( $chunk, '<', $from );

		if ( $first === false ) {
			$this->walk( $chunk, $from, strlen( $chunk ) );

			return $this->refused;
		}

		$last = (int) strrpos( $chunk, '<' );

		$this->walk( $chunk, $from, $first );

		if ( $this->needs_walk( $chunk, $first, $last ) ) {
			$this->walk_from_open( $chunk, $first + 1, $last );
		}

		$this->walk_from_open( $chunk, $last + 1, strlen( $chunk ) );

		return $this->refused;
	}

	/**
	 * Whether the part between the first and the last "<" of a chunk can hold a tag past a limit.
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk Chunk of the projection.
	 * @param int    $first Offset of the first "<".
	 * @param int    $last  Offset of the last "<".
	 *
	 * @return bool
	 */
	private function needs_walk( string $chunk, int $first, int $last ): bool {

		// PHP 7.0 warns on a zero length.
		if ( $last <= $first ) {
			return false;
		}

		$part = substr( $chunk, $first, $last - $first );

		// Every "<" resets the tag count, so only a run between two of them with more "=" signs than LIMIT needs the walk.
		return strpos( $part, 'xmlns' ) !== false
			|| ( substr_count( $part, '=' ) > self::LIMIT && preg_match( '/<(?:[^<=]*+=){' . ( self::LIMIT + 1 ) . '}/', $part ) !== 0 );
	}

	/**
	 * Walk part of a chunk that starts right after a "<".
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk Chunk of the projection.
	 * @param int    $from  Offset after the "<".
	 * @param int    $end   Offset the walk stops at.
	 */
	private function walk_from_open( string $chunk, int $from, int $end ) {

		$this->mode  = 'open';
		$this->count = 0;

		$this->walk( $chunk, $from, $end );
	}

	/**
	 * Run the scan over part of a chunk from the state the previous part left.
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk       Chunk of the projection.
	 * @param int    $from        Offset the walk starts at.
	 * @param int    $end         Offset the walk stops at.
	 * @param bool   $prolog_only Whether to stop at the start tag of the root element.
	 *
	 * @return int Offset the walk stopped at.
	 */
	private function walk( string $chunk, int $from, int $end, bool $prolog_only = false ): int {

		while ( $from < $end && ! $this->refused && ( $this->prolog || ! $prolog_only ) ) {
			$from = $this->{'scan_' . $this->mode}( $chunk, $from, $end );
		}

		// A scan steps one past the end when the chunk ends in its text.
		return min( $from, $end );
	}

	/**
	 * Skip text up to the next "<".
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk  Chunk of the projection.
	 * @param int    $offset Where to start.
	 * @param int    $end    Where to stop.
	 *
	 * @return int Where the next scan starts.
	 */
	private function scan_text( string $chunk, int $offset, int $end ): int {

		$next = $offset + strcspn( $chunk, '<', $offset, $end - $offset );

		if ( $next < $end ) {
			$this->mode = 'open';
		}

		return $next + 1;
	}

	/**
	 * Tell a start tag from a comment, CDATA section, declaration, processing instruction or end tag.
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk  Chunk of the projection.
	 * @param int    $offset Offset of the character after "<".
	 *
	 * @return int Where the next scan starts.
	 */
	private function scan_open( string $chunk, int $offset ): int {

		$char        = $chunk[ $offset ];
		$this->count = 0;
		$this->carry = '';

		// Text inside "<!", "<?" and "</" is not attributes, so its "=" signs never count.
		$this->mode = $this->prolog ? $this->get_prolog_mode( $char ) : ( self::OPEN_TRANSITIONS[ $char ] ?? 'tag' );

		return $offset + 1;
	}

	/**
	 * Get the mode the character after a "<" opens before the root element, which ends at its start tag.
	 *
	 * @since 1.6.1
	 *
	 * @param string $char Character after "<".
	 *
	 * @return string
	 */
	private function get_prolog_mode( string $char ): string {

		if ( isset( self::PROLOG_TRANSITIONS[ $char ] ) ) {
			return self::PROLOG_TRANSITIONS[ $char ];
		}

		// Any other character is not a name start for libxml, which then reads no element.
		if ( ! preg_match( '/[A-Za-z_:]/', $char ) ) {
			return 'text';
		}

		$this->prolog = false;

		return 'tag';
	}

	/**
	 * Tell a comment and a DOCTYPE from other declarations after "<!" before the root element.
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk  Chunk of the projection.
	 * @param int    $offset Where to start.
	 * @param int    $end    Where to stop.
	 *
	 * @return int Where the next scan starts.
	 */
	private function scan_declaration( string $chunk, int $offset, int $end ): int {

		$length  = min( 7 - strlen( $this->carry ), strcspn( $chunk, '<', $offset, $end - $offset ) );
		$keyword = $this->carry . substr( $chunk, $offset, $length );

		if ( strncmp( $keyword, '--', 2 ) === 0 ) {
			$next        = $offset + 2 - strlen( $this->carry );
			$this->mode  = 'comment';
			$this->carry = '';

			return $next;
		}

		if ( strlen( $keyword ) < 7 && $offset + $length >= $end ) {
			$this->carry = $keyword;

			return $end;
		}

		$this->mode  = strcasecmp( $keyword, 'DOCTYPE' ) === 0 ? 'doctype' : 'text';
		$this->quote = '';
		$this->carry = '';

		return $offset + $length;
	}

	/**
	 * Skip a comment before the root element up to its "-->", as a "<" inside it opens no tag.
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk  Chunk of the projection.
	 * @param int    $offset Where to start.
	 * @param int    $end    Where to stop.
	 *
	 * @return int Where the next scan starts.
	 */
	private function scan_comment( string $chunk, int $offset, int $end ): int {

		return $this->scan_closing( $chunk, $offset, $end, '--' );
	}

	/**
	 * Skip a processing instruction before the root element up to its "?>", as a "<" inside it opens no tag.
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk  Chunk of the projection.
	 * @param int    $offset Where to start.
	 * @param int    $end    Where to stop.
	 *
	 * @return int Where the next scan starts.
	 */
	private function scan_instruction( string $chunk, int $offset, int $end ): int {

		return $this->scan_closing( $chunk, $offset, $end, '?' );
	}

	/**
	 * Skip up to a ">" right after the given delimiter.
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk     Chunk of the projection.
	 * @param int    $offset    Where to start.
	 * @param int    $end       Where to stop.
	 * @param string $delimiter Characters that precede the closing ">".
	 *
	 * @return int Where the next scan starts.
	 */
	private function scan_closing( string $chunk, int $offset, int $end, string $delimiter ): int {

		$next   = $offset + strcspn( $chunk, '>', $offset, $end - $offset );
		$before = substr( $this->carry . substr( $chunk, $offset, $next - $offset ), -strlen( $delimiter ) );

		if ( $next >= $end ) {
			$this->carry = $before;

			return $next;
		}

		$this->carry = '>';

		if ( $before === $delimiter ) {
			$this->mode  = 'text';
			$this->carry = '';
		}

		return $next + 1;
	}

	/**
	 * Skip a DOCTYPE up to its ">", refusing the document at the "[" of an internal subset.
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk  Chunk of the projection.
	 * @param int    $offset Where to start.
	 * @param int    $end    Where to stop.
	 *
	 * @return int Where the next scan starts.
	 */
	private function scan_doctype( string $chunk, int $offset, int $end ): int {

		$next = $offset + strcspn( $chunk, $this->quote !== '' ? $this->quote : '[<>"\'', $offset, $end - $offset );

		if ( $next >= $end ) {
			return $next;
		}

		$char = $chunk[ $next ];

		if ( $this->quote !== '' || $char === '"' || $char === "'" ) {
			$this->quote = $this->quote !== '' ? '' : $char;

			return $next + 1;
		}

		// Default attributes of an internal subset reach every element, and a "<" outside a literal cannot end a DOCTYPE.
		$this->refused = $char !== '>';
		$this->mode    = 'text';

		return $next + 1;
	}

	/**
	 * Count "=" signs inside a start tag up to its end, a quoted value or a new "<".
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk  Chunk of the projection.
	 * @param int    $offset Where to start.
	 * @param int    $end    Where to stop.
	 *
	 * @return int Where the next scan starts.
	 */
	private function scan_tag( string $chunk, int $offset, int $end ): int {

		$next = $offset + strcspn( $chunk, '<>"\'=', $offset, $end - $offset );
		$name = $this->carry . substr( $chunk, $offset, $next - $offset );

		$this->carry = '';

		if ( $next >= $end ) {
			$this->carry = $this->get_name_carry( $name );

			return $next;
		}

		if ( $chunk[ $next ] === '=' ) {
			$this->count_attribute( $name );

			return $next + 1;
		}

		$this->mode  = self::TAG_TRANSITIONS[ $chunk[ $next ] ];
		$this->quote = $chunk[ $next ];

		return $next + 1;
	}

	/**
	 * Get the start of the last name in tag text a chunk ended in, which the next chunk completes.
	 *
	 * @since 1.6.1
	 *
	 * @param string $name Tag text since its last "=", quote or name.
	 *
	 * @return string
	 */
	private function get_name_carry( string $name ): string {

		// The head of the name decides whether it declares a namespace, and whitespace after it ends it.
		return ' ' . substr( $this->get_last_name( $name ), 0, self::CARRY_LIMIT ) . ( rtrim( $name, self::WHITESPACE ) !== $name ? ' ' : '' );
	}

	/**
	 * Get the last whitespace-separated name in tag text.
	 *
	 * @since 1.6.1
	 *
	 * @param string $text Tag text.
	 *
	 * @return string
	 */
	private function get_last_name( string $text ): string {

		$trimmed = rtrim( $text, self::WHITESPACE );

		// String functions, as a PCRE pattern anchored at the end backtracks quadratically on PHP 7.
		return (string) substr( $trimmed, strlen( $trimmed ) - strcspn( strrev( $trimmed ), self::WHITESPACE ) );
	}

	/**
	 * Count an attribute, and a namespace declaration when its name is xmlns or xmlns:prefix.
	 *
	 * @since 1.6.1
	 *
	 * @param string $name Text of the tag since its last "=", quote or name, ending in the attribute name.
	 */
	private function count_attribute( string $name ) {

		++$this->count;

		$last = strpos( $name, 'xmlns' ) !== false ? $this->get_last_name( $name ) : '';

		if ( $last === 'xmlns' || strpos( $last, 'xmlns:' ) === 0 ) {
			++$this->namespaces;
		}

		$this->refused = $this->count > self::LIMIT || $this->namespaces > self::NAMESPACE_LIMIT;
	}

	/**
	 * Skip an attribute value up to its closing quote.
	 *
	 * @since 1.6.1
	 *
	 * @param string $chunk  Chunk of the projection.
	 * @param int    $offset Where to start.
	 * @param int    $end    Where to stop.
	 *
	 * @return int Where the next scan starts.
	 */
	private function scan_quote( string $chunk, int $offset, int $end ): int {

		$next = $offset + strcspn( $chunk, $this->quote . '<', $offset, $end - $offset );

		if ( $next >= $end ) {
			return $next;
		}

		// XML forbids "<" in a value, so one there ends the tag for the parser too and starts a new one here.
		$this->mode = $chunk[ $next ] === '<' ? 'open' : 'tag';

		return $next + 1;
	}
}
