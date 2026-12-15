<?php

namespace FileUploadTypes;

/**
 * HTML sanitizer data.
 *
 * @since 1.5.0
 */
class SanitizerHtml {

	/**
	 * Get allowed tags for HTML.
	 *
	 * @since 1.5.0
	 *
	 * @return array
	 */
	// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.ArrayItemNoNewLine, NormalizedArrays.Arrays.CommaAfterLast.MissingMultiLine, WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned
	const ALLOWED = [
		'a' => [
			'href', 'target', 'rel', 'download', 'hreflang', 'type', 'referrerpolicy'
		],
		'abbr' => [
			'title'
		],
		'address' => [],
		'area' => [
			'alt', 'coords', 'shape', 'href', 'target', 'download', 'ping', 'rel', 'referrerpolicy'
		],
		'article' => [],
		'aside' => [],
		'audio' => [
			'src', 'crossorigin', 'preload', 'autoplay', 'loop', 'muted', 'controls'
		],
		'b' => [],
		'bdi' => [
			'dir'
		],
		'bdo' => [
			'dir'
		],
		'blockquote' => [
			'cite'
		],
		'body' => [],
		'br' => [],
		'canvas' => [
			'width', 'height'
		],
		'caption' => [],
		'cite' => [],
		'code' => [],
		'col' => [
			'span'
		],
		'colgroup' => [
			'span'
		],
		'data' => [
			'value'
		],
		'dd' => [],
		'del' => [
			'cite', 'datetime'
		],
		'details' => [
			'open'
		],
		'dfn' => [],
		'dialog' => [
			'open'
		],
		'div' => [],
		'dl' => [],
		'dt' => [],
		'em' => [],
		'fieldset' => [
			'disabled', 'form', 'name'
		],
		'figcaption' => [],
		'figure' => [],
		'footer' => [],
		'h1' => [],
		'h2' => [],
		'h3' => [],
		'h4' => [],
		'h5' => [],
		'h6' => [],
		'head' => [],
		'header' => [],
		'hr' => [],
		'html' => [
			'lang', 'dir'
		],
		'i' => [],
		'img' => [
			'alt', 'src', 'srcset', 'sizes', 'crossorigin', 'usemap', 'ismap', 'width', 'height', 'referrerpolicy', 'decoding', 'loading'
		],
		'ins' => [
			'cite', 'datetime'
		],
		'kbd' => [],
		'label' => [
			'for'
		],
		'legend' => [],
		'li' => [
			'value'
		],
		'main' => [],
		'map' => [
			'name'
		],
		'mark' => [],
		'meter' => [
			'value', 'min', 'max', 'low', 'high', 'optimum'
		],
		'nav' => [],
		'noframes' => [],
		'noscript' => [],
		'ol' => [
			'reversed', 'start', 'type'
		],
		'output' => [
			'for', 'form', 'name'
		],
		'p' => [],
		'picture' => [],
		'pre' => [],
		'progress' => [
			'value', 'max'
		],
		'q' => [
			'cite'
		],
		'rp' => [],
		'rt' => [],
		'rtc' => [],
		'ruby' => [],
		's' => [],
		'samp' => [],
		'section' => [],
		'small' => [],
		'source' => [
			'src', 'type', 'srcset', 'sizes', 'media'
		],
		'span' => [],
		'strong' => [],
		'style' => [
			'media', 'nonce', 'type'
		],
		'sub' => [],
		'summary' => [],
		'sup' => [],
		'table' => [],
		'tbody' => [],
		'td' => [
			'colspan', 'rowspan', 'headers'
		],
		'template' => [],
		'tfoot' => [],
		'th' => [
			'colspan', 'rowspan', 'headers', 'scope', 'abbr'
		],
		'thead' => [],
		'time' => [
			'datetime'
		],
		'title' => [],
		'tr' => [],
		'track' => [
			'default', 'kind', 'label', 'src', 'srclang'
		],
		'u' => [],
		'ul' => [],
		'var' => [],
		'video' => [
			'src', 'crossorigin', 'poster', 'preload', 'autoplay', 'playsinline', 'loop', 'muted', 'controls', 'width', 'height'
		],
		'wbr' => []
	];
	// phpcs:enable WordPress.Arrays.ArrayDeclarationSpacing.ArrayItemNoNewLine, NormalizedArrays.Arrays.CommaAfterLast.MissingMultiLine, WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned

	/**
	 * Get type declaration.
	 *
	 * @since 1.5.0
	 *
	 * @param string $content File content.
	 *
	 * @return string
	 */
	public static function get_type_declaration( string $content ): string {

		if ( preg_match( '/^(?:\xEF\xBB\xBF)?\s*<!DOCTYPE\s+html\b[^<>\[]*>/i', $content, $matches ) ) {
			return $matches[0];
		}

		return '';
	}

	/**
	 * Whether a browser sniffing a file served without a media type would render it as HTML.
	 *
	 * @since 1.6.1
	 *
	 * @link https://source.chromium.org/chromium/chromium/src/+/main:net/base/mime_sniffer.cc
	 *
	 * @param string $head The first bytes of the file.
	 *
	 * @return bool
	 */
	public static function is_sniffed_as_html( string $head ): bool {

		// Chrome matches the tag names as prefixes, so "<books>" and "<p/>" are HTML to it as well.
		return (bool) preg_match( '/^[\t\n\x0B\x0C\r ]*<(?:!doctype html|html|head|script|iframe|h1|div|font|table|a|style|title|b|body|br|p|!--)/i', $head );
	}
}
