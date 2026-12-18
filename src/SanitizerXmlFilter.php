<?php

namespace FileUploadTypes;

use php_user_filter;

/**
 * Stream filter that hands libxml the ASCII projection of a file, as built by SanitizerXml::project().
 *
 * @since 1.6.1
 */
class SanitizerXmlFilter extends php_user_filter {

	/**
	 * Filter name prefix; the suffix is the UTF-16 byte order, "le", "be" or "none".
	 *
	 * @since 1.6.1
	 */
	const NAME = 'file-upload-types.xml-ascii';

	/**
	 * UTF-16 byte order of the stream, empty for a byte-oriented encoding.
	 *
	 * @since 1.6.1
	 *
	 * @var string
	 */
	private $order = '';

	/**
	 * Odd byte held back until the next bucket completes its UTF-16 code unit.
	 *
	 * @since 1.6.1
	 *
	 * @var string
	 */
	private $carry = '';

	/**
	 * Whether the first bucket, which may start with a byte order mark, is still to come.
	 *
	 * @since 1.6.1
	 *
	 * @var bool
	 */
	private $at_start = true;

	/**
	 * Prescan carried between buckets.
	 *
	 * @since 1.6.1
	 *
	 * @var SanitizerXmlPrescan|null
	 */
	private $prescan;

	/**
	 * Whether the prescan refused this stream, which passes nothing more.
	 *
	 * @since 1.6.1
	 *
	 * @var bool
	 */
	private $cut = false;

	/**
	 * Whether the prescan refused a stream read since the last reset.
	 *
	 * @since 1.6.1
	 *
	 * @var bool
	 */
	private static $refused = false;

	/**
	 * Forget a stream the prescan refused earlier.
	 *
	 * @since 1.6.1
	 */
	public static function reset_refused() {

		self::$refused = false;
	}

	/**
	 * Whether the prescan refused a stream read since the last reset, which was cut there.
	 *
	 * @since 1.6.1
	 *
	 * @return bool
	 */
	public static function is_refused(): bool {

		return self::$refused;
	}

	/**
	 * Get the php://filter URI that reads a file through this filter.
	 *
	 * @since 1.6.1
	 *
	 * @param string $path  File path.
	 * @param string $order UTF-16 byte order, "le" or "be", empty for a byte-oriented encoding.
	 *
	 * @return string
	 */
	public static function get_uri( string $path, string $order ): string {

		if ( ! in_array( self::NAME . '.*', stream_get_filters(), true ) ) {
			stream_filter_register( self::NAME . '.*', self::class );
		}

		return 'php://filter/read=' . self::NAME . '.' . ( $order !== '' ? $order : 'none' ) . '/resource=' . $path;
	}

	/**
	 * Read the byte order from the filter name.
	 *
	 * @since 1.6.1
	 *
	 * @return bool
	 */
	public function onCreate(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid

		$order         = substr( (string) $this->filtername, strlen( self::NAME ) + 1 );
		$this->order   = in_array( $order, [ 'le', 'be' ], true ) ? $order : '';
		$this->prescan = new SanitizerXmlPrescan();

		return true;
	}

	/**
	 * Replace each bucket with its ASCII projection.
	 *
	 * @since 1.6.1
	 *
	 * @param resource $in       Incoming bucket brigade.
	 * @param resource $out      Outgoing bucket brigade.
	 * @param int      $consumed Bytes consumed.
	 * @param bool     $closing  Whether the stream is closing.
	 *
	 * @return int
	 */
	public function filter( $in, $out, &$consumed, $closing ): int { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed

		$bucket = stream_bucket_make_writeable( $in );

		while ( $bucket ) {
			$consumed    += $bucket->datalen;
			$bucket->data = $this->project_bucket( (string) $bucket->data );

			stream_bucket_append( $out, $bucket );

			$bucket = stream_bucket_make_writeable( $in );
		}

		return PSFS_PASS_ON;
	}

	/**
	 * Project one bucket, keeping UTF-16 code units whole across buckets.
	 *
	 * @since 1.6.1
	 *
	 * @param string $data Bucket data.
	 *
	 * @return string
	 */
	private function project_bucket( string $data ): string {

		$data        = $this->carry . $data;
		$this->carry = '';

		if ( $this->order !== '' && strlen( $data ) % 2 ) {
			$this->carry = substr( $data, -1 );
			$data        = substr( $data, 0, -1 );
		}

		$projected      = SanitizerXml::project( $data, $this->order, $this->at_start );
		$this->at_start = $this->at_start && $data === '';

		// The stream ends where the prescan refuses it, so libxml never parses what costs it superlinear time.
		if ( $this->cut || $this->prescan->is_refused( $projected ) ) {
			$this->cut     = true;
			self::$refused = true;

			return '';
		}

		return $projected;
	}
}
