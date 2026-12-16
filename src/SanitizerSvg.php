<?php

namespace FileUploadTypes;

/**
 * SVG sanitizer data.
 *
 * @since 1.5.0
 */
class SanitizerSvg {

	/**
	 * Get allowed tags for SVG.
	 *
	 * @since 1.5.0
	 *
	 * @return array
	 */
	// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.ArrayItemNoNewLine, NormalizedArrays.Arrays.CommaAfterLast.MissingMultiLine, WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned
	const ALLOWED = [
		'svg' => [
			'width', 'height', 'viewBox', 'xmlns', 'version', 'preserveAspectRatio', 'fill'
		],
		'rect' => [
			'x', 'y', 'width', 'height', 'rx', 'ry', 'fill', 'stroke', 'stroke-width', 'style', 'filter'
		],
		'circle' => [
			'cx', 'cy', 'r', 'fill', 'stroke', 'stroke-width', 'style', 'filter'
		],
		'ellipse' => [
			'cx', 'cy', 'rx', 'ry', 'fill', 'stroke', 'stroke-width', 'style', 'filter'
		],
		'line' => [
			'x1', 'y1', 'x2', 'y2', 'stroke', 'stroke-width', 'style', 'filter'
		],
		'polyline' => [
			'points', 'fill', 'stroke', 'stroke-width', 'style', 'filter'
		],
		'polygon' => [
			'points', 'fill', 'stroke', 'stroke-width', 'style', 'filter'
		],
		'path' => [
			'd', 'fill', 'stroke', 'stroke-width', 'style', 'filter'
		],
		'text' => [
			'x', 'y', 'font-family', 'font-size', 'fill', 'style', 'filter'
		],
		'tspan' => [
			'x', 'y', 'dx', 'dy', 'style'
		],
		'g' => [
			'transform', 'fill', 'stroke', 'stroke-width', 'style', 'filter'
		],
		'defs' => [],
		'use' => [
			'href', 'x', 'y', 'width', 'height'
		],
		'image' => [
			'href', 'x', 'y', 'width', 'height', 'preserveAspectRatio', 'style'
		],
		'linearGradient' => [
			'id', 'x1', 'y1', 'x2', 'y2', 'gradientUnits', 'gradientTransform', 'spreadMethod'
		],
		'radialGradient' => [
			'id', 'cx', 'cy', 'r', 'fx', 'fy', 'fr', 'gradientUnits', 'gradientTransform', 'spreadMethod'
		],
		'stop' => [
			'offset', 'stop-color', 'stop-opacity'
		],
		'clipPath' => [
			'id'
		],
		'mask' => [
			'id'
		],
		'filter' => [
			'id', 'x', 'y', 'width', 'height', 'filterUnits', 'primitiveUnits', 'color-interpolation-filters'
		],
		'feGaussianBlur' => [
			'in', 'stdDeviation', 'edgeMode', 'result'
		],
		'feOffset' => [
			'in', 'dx', 'dy', 'result'
		],
		'feBlend' => [
			'in', 'in2', 'mode', 'result'
		],
		'feFlood' => [
			'flood-color', 'flood-opacity', 'result'
		],
		'feColorMatrix' => [
			'in', 'type', 'values', 'result'
		],
		'feComposite' => [
			'in', 'in2', 'operator', 'k1', 'k2', 'k3', 'k4', 'result'
		],
		'feMerge' => [
			'result'
		],
		'feMergeNode' => [
			'in'
		],
		'feDropShadow' => [
			'in', 'dx', 'dy', 'stdDeviation', 'flood-color', 'flood-opacity', 'result'
		],
		'animate' => [
			'attributeName', 'from', 'to', 'dur', 'repeatCount'
		],
		'animateTransform' => [
			'attributeName', 'type', 'from', 'to', 'dur', 'repeatCount'
		]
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

		if ( preg_match( '/^(?:\xEF\xBB\xBF)?\s*<\?xml\s[^<>?]*\?>/', $content, $matches ) ) {
			return $matches[0];
		}

		return '';
	}
}
