<?php
/**
 * Puts a new file in the place of another. Every address of the old one opens the new: the main file, its sizes, the original.
 *
 * @package OpenPlug\Media
 */

namespace OpenPlug\Media;

defined( 'ABSPATH' ) || exit;

/**
 * Pictures that can be turned into one another.
 *
 * @return string[] Kind => ending.
 */
function pictures() {
	return array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/gif'  => 'gif',
		'image/webp' => 'webp',
		'image/avif' => 'avif',
	);
}

/**
 * Whether a new file can take the place of an old one.
 *
 * @param int    $id   Old one.
 * @param string $mime Kind of the new one.
 * @return true|\WP_Error
 */
function can_take( $id, $mime ) {
	$old = (string) get_post_mime_type( $id );
	if ( $old === $mime ) {
		return true;
	}
	$pictures = pictures();
	if ( isset( $pictures[ $old ], $pictures[ $mime ] ) && wp_image_editor_supports( array( 'mime_type' => $mime ) ) && wp_image_editor_supports( array( 'mime_type' => $old ) ) ) {
		return true; // It is turned into the kind of the old one.
	}
	return new \WP_Error(
		'openplug_kind',
		sprintf(
			/* translators: 1: kind of the old file, such as PDF, 2: kind of the new one. */
			__( 'The old file is %1$s and the new one is %2$s: with another ending the address would change. Send a file of the same kind. Nothing has changed.', 'openplug-media' ),
			kind_name( $old, get_attached_file( $id, true ) ),
			kind_name( $mime )
		),
		array( 'status' => 400 )
	);
}

/**
 * Name of a kind of file.
 *
 * @param string $mime Kind.
 * @param string $file Path, if there is one.
 * @return string
 */
function kind_name( $mime, $file = '' ) {
	$ending = $file ? pathinfo( $file, PATHINFO_EXTENSION ) : wp_get_default_extension_for_mime_type( $mime );
	return strtoupper( $ending ? $ending : $mime );
}

/**
 * Replaces a file.
 *
 * @param int    $id   Old one.
 * @param string $path The new file, checked already as one that may be uploaded. It is not deleted.
 * @param string $mime Its kind.
 * @return true|\WP_Error
 */
function replace_file( $id, $path, $mime ) {
	$ok = 'attachment' === get_post_type( $id ) && 'trash' !== get_post_status( $id ) ? can_take( $id, $mime ) : new \WP_Error( 'openplug_no_file', __( 'This file is no longer in the library. Nothing has changed.', 'openplug-media' ), array( 'status' => 404 ) );
	if ( is_wp_error( $ok ) ) {
		return $ok;
	}
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions -- Some servers forbid it. A large picture has many sizes.
	}
	ignore_user_abort( true );
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';

	$old   = (string) get_post_mime_type( $id );
	$file  = (string) get_attached_file( $id, true );
	$ready = make_ready( $path, $mime, $old );
	if ( is_wp_error( $ready ) ) {
		return $ready;
	}
	$entry = keep_copy( $id, 'replaced' );
	if ( is_wp_error( $entry ) ) {
		$ready !== $path && wp_delete_file( $ready );
		return $entry;
	}
	$names = names_of( $id );
	$kept  = kept( $id );
	save_kept( $id, array_merge( $kept, array( $entry ) ) ); // First of all: from here on, it can come back.

	// Beside the old one, then in its place: at no moment the address is empty.
	$next = $file . '.' . strtolower( wp_generate_password( 8, false ) ) . '.new';
	if ( ! copy( $ready, $next ) || filesize( $next ) !== filesize( $ready ) || ! rename( $next, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- In one move.
		is_file( $next ) && wp_delete_file( $next );
		$ready !== $path && wp_delete_file( $ready );
		save_kept( $id, $kept );
		delete_old( $entry['folder'] );
		return new \WP_Error( 'openplug_write', __( 'The server did not let us write the new file. Nothing has changed.', 'openplug-media' ), array( 'status' => 500 ) );
	}
	$ready !== $path && wp_delete_file( $ready );
	chmod( $file, 0644 & ~umask() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- As WordPress does with what is uploaded.

	$folder = dirname( $file );
	foreach ( array_keys( $names ) as $name ) {
		if ( wp_basename( $file ) !== $name ) {
			wp_delete_file( "$folder/$name" ); // Made again below, all of them.
		}
	}
	foreach ( light_copies( $folder, array_map( 'strval', array_keys( $names ) ) ) as $name ) { // They show the old one. Who made them makes them again.
		wp_delete_file( "$folder/$name" );
	}
	delete_post_meta( $id, '_wp_attachment_backup_sizes' ); // "Restore original image" would bring back the old one.
	delete_post_meta( $id, MORE );
	// It is already as large as it can be. WordPress would give the smaller one another name, and so another address.
	$whole = '__return_false';
	add_filter( 'big_image_size_threshold', $whole, PHP_INT_MAX );
	$meta = wp_generate_attachment_metadata( $id, $file );
	remove_filter( 'big_image_size_threshold', $whole, PHP_INT_MAX );
	$meta = is_array( $meta ) ? $meta : array();
	$meta = keep_addresses( $id, $folder, $names, $meta );
	foreach ( array_merge( array( $id ), twins( $id ) ) as $one ) {
		wp_update_attachment_metadata( $one, wp_slash( $meta ) );
		update_post_meta( $one, CHANGED, time() );
		'image/svg+xml' === $old && update_post_meta( $one, CLEANED, time() );
	}
	wp_update_post( array( 'ID' => $id ) ); // Its date of change.
	tell_all( $id );
	return true;
}

/**
 * Prepares a new picture: of the kind of the old one, the right way up, no larger than WordPress wants.
 *
 * @param string $path New file.
 * @param string $mime Its kind.
 * @param string $old  Kind of the old one.
 * @return string|\WP_Error The same file, or another to delete afterwards.
 */
function make_ready( $path, $mime, $old ) {
	if ( 'image/svg+xml' === $mime ) { // It may be one of the library that was never cleaned.
		$clean = tempnam( get_temp_dir(), 'openplug' );
		$done  = $clean && copy( $path, $clean ) ? clean_file( $clean ) : null;
		if ( ! $done || is_wp_error( $done ) ) {
			$clean && wp_delete_file( $clean );
			return new \WP_Error( 'openplug_picture', __( 'This SVG can\'t be cleaned: it is not valid, or there is no drawing in it. Save it again from the program that made it. Nothing has changed.', 'openplug-media' ), array( 'status' => 400 ) );
		}
		return $clean;
	}
	$pictures = pictures();
	if ( ! isset( $pictures[ $old ], $pictures[ $mime ] ) || ( 'image/gif' === $mime && $mime === $old ) ) {
		return $path;
	}
	$bad    = new \WP_Error( 'openplug_picture', __( 'The server can\'t open this picture: it may be damaged or too large. Save it again, smaller, and try once more. Nothing has changed.', 'openplug-media' ), array( 'status' => 400 ) );
	$editor = wp_get_image_editor( $path );
	if ( is_wp_error( $editor ) ) {
		return $mime === $old && wp_getimagesize( $path ) ? $path : $bad;
	}
	$turned = 'image/jpeg' === $mime ? true === $editor->maybe_exif_rotate() : false;
	$size   = $editor->get_size();
	$most   = (int) apply_filters( 'big_image_size_threshold', 2560, array( $size['width'], $size['height'] ), $path, 0 ); // phpcs:ignore WordPress.NamingConventions -- The one of WordPress.
	$large  = $most && 'image/png' !== $old && max( $size ) > $most && ! is_wp_error( $editor->resize( $most, $most ) );
	if ( $mime === $old && ! $turned && ! $large ) {
		return $path; // As it is, without losing quality.
	}
	$as_is = static function () {
		return array(); // The kind of the old one, even where the site turns pictures into others.
	};
	add_filter( 'image_editor_output_format', $as_is, PHP_INT_MAX );
	$saved = $editor->save( wp_tempnam( 'openplug-media' ) . '.' . $pictures[ $old ], $old );
	remove_filter( 'image_editor_output_format', $as_is, PHP_INT_MAX );
	if ( is_wp_error( $saved ) || $old !== $saved['mime-type'] ) {
		return $bad;
	}
	$bare = preg_replace( '/\.[a-z]+$/', '', $saved['path'] );
	is_file( $bare ) && wp_delete_file( $bare ); // The empty one wp_tempnam() leaves.
	return $saved['path'];
}

/**
 * Makes every old address open the new file. Pages hold the addresses of the sizes, and a photo with other proportions
 * gives them other names.
 *
 * @param int     $id     File.
 * @param string  $folder Folder.
 * @param array[] $names  Old names, with their measures.
 * @param array   $meta   New metadata.
 * @return array Metadata.
 */
function keep_addresses( $id, $folder, array $names, array $meta ) {
	$main   = wp_basename( (string) get_attached_file( $id, true ) );
	$source = "$folder/$main";
	if ( ! wp_attachment_is( 'image', $id ) ) { // The preview of a document.
		if ( empty( $meta['sizes']['full']['file'] ) ) {
			return $meta;
		}
		$source = $folder . '/' . $meta['sizes']['full']['file'];
	}
	$more = array();
	foreach ( $names as $name => $size ) {
		$name = (string) $name;
		if ( is_file( "$folder/$name" ) ) {
			continue;
		}
		$same = null;
		foreach ( isset( $meta['sizes'] ) ? $meta['sizes'] : array() as $key => $new ) {
			if ( $size[0] && (int) $new['width'] === $size[0] && (int) $new['height'] === $size[1] && ! isset( $names[ $new['file'] ] ) && pathinfo( $new['file'], PATHINFO_EXTENSION ) === pathinfo( $name, PATHINFO_EXTENSION ) ) {
				$same = $key;
				break;
			}
		}
		if ( null !== $same && rename( $folder . '/' . $meta['sizes'][ $same ]['file'], "$folder/$name" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- The same size, only with another name.
			$was = $meta['sizes'][ $same ]['file'];
			foreach ( $meta['sizes'] as $key => $new ) {
				if ( $was === $new['file'] ) {
					$meta['sizes'][ $key ]['file'] = $name;
				}
			}
			continue;
		}
		if ( make_size( $source, "$folder/$name", $size ) ) {
			$more[ $name ] = $size;
		}
	}
	$more ? update_post_meta( $id, MORE, wp_slash( $more ) ) : delete_post_meta( $id, MORE );
	return $meta;
}

/**
 * Makes a picture of a given size.
 *
 * @param string $source Picture.
 * @param string $target Where to write it.
 * @param int[]  $size   Width and height, or zeros for as it is.
 * @return bool
 */
function make_size( $source, $target, array $size ) {
	$mime   = array_search( str_replace( 'jpeg', 'jpg', strtolower( pathinfo( $target, PATHINFO_EXTENSION ) ) ), pictures(), true );
	$editor = $mime ? wp_get_image_editor( $source ) : null;
	if ( ! $editor || is_wp_error( $editor ) ) {
		return pathinfo( $source, PATHINFO_EXTENSION ) === pathinfo( $target, PATHINFO_EXTENSION ) && copy( $source, $target );
	}
	if ( $size[0] && $size[1] ) {
		$editor->resize( $size[0], $size[1], true ); // A smaller new one stays as it is: the page gives it its room.
	}
	$as_is = static function () {
		return array();
	};
	add_filter( 'image_editor_output_format', $as_is, PHP_INT_MAX );
	$saved = $editor->save( $target, $mime );
	remove_filter( 'image_editor_output_format', $as_is, PHP_INT_MAX );
	return ! is_wp_error( $saved );
}

/**
 * Replaces a file with one sent by a form.
 *
 * @param int   $id   Old one.
 * @param array $sent One of $_FILES.
 * @return true|\WP_Error
 */
function replace_with_sent( $id, array $sent ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	$new = wp_handle_upload( $sent, array( 'test_form' => false ) ); // All the checks of an upload, those of other plugins too.
	if ( isset( $new['error'] ) ) {
		return new \WP_Error( 'openplug_upload', $new['error'] . ' ' . __( 'Nothing has changed.', 'openplug-media' ), array( 'status' => 400 ) );
	}
	$done = replace_file( $id, $new['file'], $new['type'] );
	wp_delete_file( $new['file'] );
	return $done;
}

/**
 * Every address of a file, to ask the browser of who replaced it to load them again.
 *
 * @param int $id File.
 * @return string[]
 */
function addresses_of( $id ) {
	$url  = (string) wp_get_attachment_url( $id );
	$base = substr( $url, 0, (int) strrpos( $url, '/' ) + 1 );
	return array_map(
		static function ( $name ) use ( $base ) {
			return $base . $name;
		},
		array_map( 'strval', array_keys( names_of( $id ) ) )
	);
}
