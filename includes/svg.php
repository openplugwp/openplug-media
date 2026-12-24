<?php
/**
 * SVG files: who may upload them, and what is taken out before they enter.
 *
 * An SVG is a page: it can hold scripts, that would run with the permissions of who opens it. We do not look for what is
 * bad, there is always one more: we rewrite the file with only what a drawing needs.
 *
 * @package OpenPlug\Media
 */

namespace OpenPlug\Media;

defined( 'ABSPATH' ) || exit;

add_filter( 'upload_mimes', __NAMESPACE__ . '\\allow_svg', 99, 2 );
add_filter( 'wp_check_filetype_and_ext', __NAMESPACE__ . '\\recognize_svg', 99, 4 );
add_filter( 'wp_handle_upload_prefilter', __NAMESPACE__ . '\\clean_upload', 99 );
add_filter( 'wp_handle_sideload_prefilter', __NAMESPACE__ . '\\clean_upload', 99 );
add_filter( 'wp_handle_upload', __NAMESPACE__ . '\\clean_arrived', 1 );
add_filter( 'wp_generate_attachment_metadata', __NAMESPACE__ . '\\measure_svg', 10, 2 );

/**
 * Whether a person may upload SVGs.
 *
 * @param int|\WP_User|null $user Person, or null for who is signed in.
 * @return bool
 */
function may_svg( $user = null ) {
	if ( ! settings()->get( 'svg' ) || ! class_exists( 'DOMDocument' ) ) {
		return false;
	}
	$user = null === $user ? wp_get_current_user() : ( $user instanceof \WP_User ? $user : get_userdata( (int) $user ) );
	return $user && $user->exists() && ( is_super_admin( $user->ID ) || array_intersect( $user->roles, (array) settings()->get( 'svg_roles' ) ) );
}

/**
 * Adds SVG to the kinds of file that can be uploaded.
 *
 * @param string[]               $mimes Kinds.
 * @param int|\WP_User|null|mixed $user  Person.
 * @return string[]
 */
function allow_svg( $mimes, $user = null ) {
	if ( may_svg( $user ) ) {
		$mimes['svg'] = 'image/svg+xml';
	}
	return $mimes;
}

/**
 * Says that an SVG is one: servers call it in many ways.
 *
 * @param array  $data  ext, type, proper_filename.
 * @param string $file  Path.
 * @param string $name  Name.
 * @param mixed  $mimes Kinds allowed.
 * @return array
 */
function recognize_svg( $data, $file, $name, $mimes ) {
	if ( 'svg' === strtolower( pathinfo( (string) $name, PATHINFO_EXTENSION ) ) && may_svg() && ( ! is_array( $mimes ) || in_array( 'image/svg+xml', $mimes, true ) ) ) {
		$data['ext']  = 'svg';
		$data['type'] = 'image/svg+xml';
	}
	return $data;
}

/**
 * Cleans a file that is being uploaded. What can't be cleaned does not enter.
 *
 * @param array $file name, tmp_name, error…
 * @return array
 */
function clean_upload( $file ) {
	if ( empty( $file['tmp_name'] ) || empty( $file['name'] ) || 'svg' !== strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) ) || ! empty( $file['error'] ) || ! settings()->get( 'svg' ) ) {
		return $file;
	}
	if ( ! may_svg() ) {
		$file['error'] = __( 'Your role may not upload SVG files.', 'openplug-media' );
		return $file;
	}
	$done = clean_file( $file['tmp_name'] );
	if ( is_wp_error( $done ) ) {
		$file['error'] = $done->get_error_message();
	} else {
		$file['size'] = $done;
	}
	return $file;
}

/**
 * Cleans a file that is on the server by now. Not every upload asks before writing: that of the apps does not.
 *
 * @param mixed $file file, url, type.
 * @return mixed With only error, when it can't be cleaned.
 */
function clean_arrived( $file ) {
	if ( ! is_array( $file ) || empty( $file['file'] ) || 'svg' !== strtolower( pathinfo( $file['file'], PATHINFO_EXTENSION ) ) || ! settings()->get( 'svg' ) ) {
		return $file;
	}
	$done = clean_file( $file['file'] );
	if ( ! is_wp_error( $done ) ) {
		return $file;
	}
	wp_delete_file( $file['file'] );
	return array( 'error' => $done->get_error_message() );
}

/**
 * Cleans an SVG where it is.
 *
 * @param string $path Path.
 * @return int|\WP_Error Its new size.
 */
function clean_file( $path ) {
	$size = is_file( $path ) ? filesize( $path ) : 0;
	if ( $size > 5 * MB_IN_BYTES ) {
		return new \WP_Error( 'openplug_svg', __( 'This SVG is larger than 5 MB: it would be too slow for visitors. It was not uploaded.', 'openplug-media' ) );
	}
	$clean = $size ? clean_svg( (string) file_get_contents( $path ) ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions -- A file of this server.
	if ( null === $clean ) {
		return new \WP_Error( 'openplug_svg', __( 'This file is not a valid SVG, or there is no drawing in it. It was not uploaded. Save it again from the program that made it.', 'openplug-media' ) );
	}
	if ( strlen( $clean ) !== file_put_contents( $path, $clean ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
		return new \WP_Error( 'openplug_svg', __( 'The cleaned SVG could not be written on the server. It was not uploaded.', 'openplug-media' ) );
	}
	return strlen( $clean );
}

/**
 * Rewrites an SVG with only what a drawing needs.
 *
 * @param string $svg SVG.
 * @return string|null Null when it is not one.
 */
function clean_svg( $svg ) {
	if ( "\x1f\x8b" === substr( $svg, 0, 2 ) || ! preg_match( '//u', $svg ) ) {
		return null; // Compressed, or in letters that could hide something.
	}
	// Without its declarations: they can bring in files of the server.
	$svg = preg_replace( array( '/^\xEF\xBB\xBF/', '/<\?.*?\?>/s', '/<!--.*?-->/s' ), '', $svg );
	$svg = null === $svg ? null : write_out( $svg );
	$svg = null === $svg ? '' : preg_replace( '/<!DOCTYPE(?:[^\[>]|\[.*?\]\s*)*>/is', '', $svg );
	if ( ! is_string( $svg ) || '' === trim( $svg ) || false !== stripos( $svg, '<!DOCTYPE' ) || false !== stripos( $svg, '<!ENTITY' ) ) {
		return null;
	}
	$page  = new \DOMDocument();
	$quiet = libxml_use_internal_errors( true );
	$read  = $page->loadXML( trim( $svg ), LIBXML_NONET | LIBXML_COMPACT );
	libxml_clear_errors();
	libxml_use_internal_errors( $quiet );
	if ( ! $read || ! $page->documentElement || 'svg' !== $page->documentElement->localName ) {
		return null;
	}
	$new  = new \DOMDocument( '1.0', 'UTF-8' );
	$root = copy_clean( $page->documentElement, $new, 0 );
	if ( ! $root || ! $root->hasChildNodes() ) {
		return null;
	}
	$new->appendChild( $root );
	$text = $new->saveXML( $root );
	return is_string( $text ) ? $text : null;
}

/**
 * Writes in full the short names some programs, such as Illustrator, give to long addresses. Only plain words: a name for
 * a piece of the drawing, or for a file, stays as it is, and then the file is refused.
 *
 * @param string $svg SVG.
 * @return string Empty when it grows too much.
 */
function write_out( $svg ) {
	if ( ! preg_match( '/<!DOCTYPE[^\[>]*\[(.*?)\]\s*>/is', $svg, $type ) || ! preg_match_all( '/<!ENTITY\s+([\w.-]+)\s+(["\'])([^"\'<>&%]{1,200})\2\s*>/', $type[1], $found, PREG_SET_ORDER ) ) {
		return $svg;
	}
	$words = array();
	foreach ( array_slice( $found, 0, 50 ) as $one ) {
		$words += in_array( $one[1], array( 'amp', 'lt', 'gt', 'quot', 'apos' ), true ) ? array() : array( '&' . $one[1] . ';' => $one[3] );
	}
	$long = 0;
	foreach ( $words as $name => $word ) {
		$long += substr_count( $svg, $name ) * strlen( $word );
	}
	return strlen( $svg ) + $long > 5 * MB_IN_BYTES ? '' : strtr( $svg, $words );
}

const SVG_SPACE = 'http://www.w3.org/2000/svg';

/**
 * Copies an element into a new drawing, if it is one of those of a drawing.
 *
 * @param \DOMElement  $from  Element.
 * @param \DOMDocument $new   New drawing.
 * @param int          $depth How deep it is.
 * @return \DOMElement|null
 */
function copy_clean( \DOMElement $from, \DOMDocument $new, $depth ) {
	static $tags  = null;
	static $names = null;
	if ( null === $tags ) {
		$tags  = array_flip( explode( ' ', 'svg g defs symbol use title desc path rect circle ellipse line polyline polygon text tspan textPath linearGradient radialGradient stop pattern clipPath mask marker image style switch view filter feBlend feColorMatrix feComponentTransfer feComposite feConvolveMatrix feDiffuseLighting feDisplacementMap feDistantLight feDropShadow feFlood feFuncA feFuncB feFuncG feFuncR feGaussianBlur feMerge feMergeNode feMorphology feOffset fePointLight feSpecularLighting feSpotLight feTile feTurbulence animate animateTransform animateMotion mpath' ) );
		$names = array_flip( explode( ' ', strtolower( 'id class style lang role tabindex focusable aria-hidden aria-label aria-labelledby aria-describedby version viewBox preserveAspectRatio width height x y x1 x2 y1 y2 cx cy r rx ry fx fy fr dx dy d points pathLength rotate textLength lengthAdjust startOffset method spacing side transform transform-origin transform-box gradientUnits gradientTransform spreadMethod offset patternUnits patternContentUnits patternTransform clipPathUnits maskUnits maskContentUnits mask-type markerUnits markerWidth markerHeight refX refY orient media type filterUnits primitiveUnits in in2 result mode values operator k1 k2 k3 k4 order kernelMatrix divisor bias targetX targetY edgeMode kernelUnitLength preserveAlpha surfaceScale diffuseConstant specularConstant specularExponent limitingConeAngle scale xChannelSelector yChannelSelector azimuth elevation z pointsAtX pointsAtY pointsAtZ stdDeviation radius baseFrequency numOctaves seed stitchTiles tableValues slope intercept amplitude exponent flood-color flood-opacity lighting-color attributeName attributeType begin dur end min max restart repeatCount repeatDur fill calcMode keyTimes keySplines keyPoints from to by additive accumulate path origin requiredFeatures systemLanguage fill-opacity fill-rule stroke stroke-width stroke-opacity stroke-linecap stroke-linejoin stroke-miterlimit stroke-dasharray stroke-dashoffset opacity color color-interpolation color-interpolation-filters color-rendering shape-rendering text-rendering image-rendering vector-effect paint-order stop-color stop-opacity clip-path clip-rule clip mask filter marker marker-start marker-mid marker-end display visibility overflow enable-background mix-blend-mode isolation font font-family font-size font-size-adjust font-stretch font-style font-variant font-weight letter-spacing word-spacing text-anchor text-decoration text-align dominant-baseline alignment-baseline baseline-shift direction unicode-bidi writing-mode glyph-orientation-horizontal glyph-orientation-vertical kerning line-height white-space' ) ) );
	}
	$tag = $from->localName;
	if ( $depth > 200 || ! isset( $tags[ $tag ] ) || ! in_array( (string) $from->namespaceURI, array( '', SVG_SPACE ), true ) ) {
		return null;
	}
	$to = $new->createElementNS( SVG_SPACE, $tag );
	foreach ( iterator_to_array( $from->attributes ) as $attribute ) {
		$name  = $attribute->localName;
		$value = $attribute->value;
		if ( 'href' === strtolower( $name ) ) {
			$value = trim( $value );
			if ( preg_match( '/^#[^\s<>"\']+$/D', $value ) || ( 'image' === $tag && preg_match( '~^data:image/(?:png|jpe?g|gif|webp|avif);base64,[A-Za-z0-9+/=\s]+$~D', $value ) ) ) {
				$to->setAttribute( 'href', $value );
				$to->setAttributeNS( 'http://www.w3.org/1999/xlink', 'xlink:href', $value ); // For programs that know only the old way.
			}
			continue;
		}
		if ( '' !== (string) $attribute->prefix ) {
			if ( 'xml:space' === $attribute->nodeName && 'preserve' === $value ) {
				$to->setAttribute( 'xml:space', 'preserve' );
			}
			continue;
		}
		if ( ! isset( $names[ strtolower( $name ) ] ) ) {
			continue;
		}
		if ( 'attributename' === strtolower( $name ) && ( 'href' === strtolower( $value ) || ! isset( $names[ strtolower( $value ) ] ) ) ) {
			return null; // An animation that would write what we take out.
		}
		if ( ! is_safe_value( $value ) ) {
			continue;
		}
		$to->setAttribute( $name, $value );
	}
	if ( 'style' === $tag ) { // All at once: a word cut in two pieces is still a word for the browser.
		is_safe_value( $from->textContent ) && $to->appendChild( $new->createTextNode( $from->textContent ) );
		return $to;
	}
	foreach ( iterator_to_array( $from->childNodes ) as $child ) {
		if ( $child instanceof \DOMElement ) {
			$copy = copy_clean( $child, $new, $depth + 1 );
			$copy && $to->appendChild( $copy );
		} elseif ( $child instanceof \DOMText ) { // CDATA too.
			$to->appendChild( $new->createTextNode( $child->data ) );
		}
	}
	return $to;
}

/**
 * Whether a value, or a sheet of styles, asks for nothing outside the drawing.
 *
 * @param string $value Value.
 * @return bool
 */
function is_safe_value( $value ) {
	// With its comments and without: between quotes, what looks like one is not, and what is after it counts.
	foreach ( array( $value, (string) preg_replace( '~/\*.*?\*/~s', '', $value ) ) as $text ) {
		// In CSS a letter can be written with a backslash and a code: none is needed to draw.
		if ( preg_match( '/\\\\|@import|expression\s*\(|javascript\s*:|vbscript\s*:|-moz-binding|behavior\s*:|image-set|<|&#/i', $text ) ) {
			return false;
		}
		preg_match_all( '/(?:url|src)\s*\(\s*["\']?\s*(.)/is', $text, $found );
		if ( array_diff( $found[1], array( '#' ) ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Gives an SVG its measures, so that themes print it at the right size, and remembers that it is clean.
 *
 * @param mixed $meta Metadata.
 * @param int   $id   File.
 * @return mixed
 */
function measure_svg( $meta, $id ) {
	if ( 'image/svg+xml' !== get_post_mime_type( $id ) ) {
		return $meta;
	}
	$file = get_attached_file( $id );
	$size = $file && is_file( $file ) ? size_of_svg( (string) file_get_contents( $file ) ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions -- A file of this server.
	if ( $size ) {
		$meta = array_merge(
			is_array( $meta ) ? $meta : array(),
			array(
				'width'    => $size[0],
				'height'   => $size[1],
				'file'     => _wp_relative_upload_path( $file ),
				'sizes'    => array(),
				'filesize' => filesize( $file ),
			)
		);
	}
	return $meta;
}

/**
 * The measures of an SVG.
 *
 * @param string $svg SVG.
 * @return int[]|null
 */
function size_of_svg( $svg ) {
	if ( ! preg_match( '/<svg\b[^>]*>/is', $svg, $tag ) ) {
		return null;
	}
	$size = array();
	foreach ( array( 'width', 'height' ) as $side ) {
		if ( preg_match( '/\s' . $side . '\s*=\s*["\']\s*([\d.]+)\s*(?:px)?\s*["\']/i', $tag[0], $found ) ) {
			$size[] = (int) round( (float) $found[1] );
		}
	}
	if ( 2 !== count( array_filter( $size ) ) ) {
		$size = preg_match( '/\sviewBox\s*=\s*["\']\s*[-\d.e]+[\s,]+[-\d.e]+[\s,]+([\d.]+)[\s,]+([\d.]+)/i', $tag[0], $found ) ? array( (int) round( (float) $found[1] ), (int) round( (float) $found[2] ) ) : array();
	}
	return 2 === count( array_filter( $size ) ) ? $size : null;
}

/**
 * SVGs that were in the library before us, or came in while cleaning was off.
 *
 * @param int $most How many.
 * @return int[]
 */
function unclean_svgs( $most = 100 ) {
	return get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image/svg+xml',
			'posts_per_page' => $most,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- Only among the SVGs.
				array(
					'key'     => CLEANED,
					'compare' => 'NOT EXISTS',
				),
			),
		)
	);
}

add_action(
	'add_attachment',
	static function ( $id ) {
		if ( 'image/svg+xml' === get_post_mime_type( $id ) && settings()->get( 'svg' ) && ! twins( $id ) ) { // With a twin, the file was here before: clean_library() keeps the one of before.
			$file = get_attached_file( $id ); // It may have come another way: from an import, or a program.
			if ( $file && ! is_wp_error( clean_file( $file ) ) ) {
				update_post_meta( $id, CLEANED, time() );
			}
		}
	}
);
