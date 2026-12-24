<?php
/**
 * The files on the server: which ones a file of the library has, putting them away, putting them back.
 *
 * What is put away goes in a folder of the uploads with a name nobody can guess, and stays there for the time chosen.
 *
 * @package OpenPlug\Media
 */

namespace OpenPlug\Media;

defined( 'ABSPATH' ) || exit;

const OLD = 'openplug-media-old'; // Folder of the uploads.

add_action( TIDY, __NAMESPACE__ . '\\tidy' );
add_filter( 'pre_delete_attachment', __NAMESPACE__ . '\\before_delete', 10, 2 );
add_action( 'delete_attachment', __NAMESPACE__ . '\\forget_files' );
add_action( 'untrashed_post', __NAMESPACE__ . '\\after_bin' );
add_filter( 'wp_content_img_tag', __NAMESPACE__ . '\\fresh_tag', 99, 3 );
add_filter( 'wp_get_attachment_image_attributes', __NAMESPACE__ . '\\fresh_attributes', 99, 2 );

/**
 * Names of the files of one in the library, with their measures: the main one, the original, every size, those of before a
 * change made in WordPress, and those we made to keep old addresses alive.
 *
 * @param int $id File.
 * @return array[] By name (without folder): width, height.
 */
function names_of( $id ) {
	$file = get_attached_file( $id, true );
	if ( ! $file ) {
		return array();
	}
	$meta  = wp_get_attachment_metadata( $id, true );
	$meta  = is_array( $meta ) ? $meta : array();
	$names = array(
		wp_basename( $file ) => array( isset( $meta['width'] ) ? (int) $meta['width'] : 0, isset( $meta['height'] ) ? (int) $meta['height'] : 0 ),
	);
	if ( ! empty( $meta['original_image'] ) && is_string( $meta['original_image'] ) ) {
		$names += array( wp_basename( $meta['original_image'] ) => array( 0, 0 ) );
	}
	$backup = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
	foreach ( array( isset( $meta['sizes'] ) ? $meta['sizes'] : array(), $backup ) as $sizes ) {
		foreach ( is_array( $sizes ) ? $sizes : array() as $size ) {
			if ( ! empty( $size['file'] ) && is_string( $size['file'] ) ) {
				$names += array( wp_basename( $size['file'] ) => array( isset( $size['width'] ) ? (int) $size['width'] : 0, isset( $size['height'] ) ? (int) $size['height'] : 0 ) );
			}
		}
	}
	$more = get_post_meta( $id, MORE, true );
	return $names + ( is_array( $more ) ? $more : array() );
}

/**
 * The lighter copies that a plugin for pictures leaves beside each file: photo.jpg.webp.
 *
 * @param string   $folder Folder.
 * @param string[] $names  Names of the files.
 * @return string[] Names of the copies there are.
 */
function light_copies( $folder, array $names ) {
	global $wpdb;
	$copies = array();
	foreach ( $names as $name ) {
		foreach ( array( 'webp', 'avif' ) as $kind ) {
			is_file( "$folder/$name.$kind" ) && $copies[ _wp_relative_upload_path( "$folder/$name.$kind" ) ] = "$name.$kind";
		}
	}
	// One that somebody put in the library is a file like the others.
	$own = $copies ? $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN (" . implode( ',', array_fill( 0, count( $copies ), '%s' ) ) . ')', array_keys( $copies ) ) ) : array(); // phpcs:ignore WordPress.DB
	return array_values( array_diff_key( $copies, array_flip( $own ) ) );
}

/**
 * Other things of the library with the same file: plugins for languages make one for each language.
 *
 * @param int $id File.
 * @return int[]
 */
function twins( $id ) {
	global $wpdb;
	$file = get_post_meta( $id, '_wp_attached_file', true );
	if ( ! is_string( $file ) || '' === $file ) {
		return array();
	}
	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_wp_attached_file' AND m.meta_value = %s AND m.post_id <> %d AND p.post_type = 'attachment'", $file, $id ) ) ); // phpcs:ignore WordPress.DB -- Always fresh: files depend on it.
}

/**
 * How much the files of one weigh.
 *
 * @param int $id File.
 * @return int Bytes.
 */
function weight_of( $id ) {
	$folder = dirname( (string) get_attached_file( $id, true ) );
	$bytes  = 0;
	foreach ( array_keys( names_of( $id ) ) as $name ) {
		$bytes += is_file( "$folder/$name" ) ? (int) filesize( "$folder/$name" ) : 0;
	}
	return $bytes;
}

/**
 * The folder where old files are, closed to who looks for a list.
 *
 * @return string|\WP_Error
 */
function old_folder() {
	$folder = wp_get_upload_dir()['basedir'] . '/' . OLD;
	if ( ! wp_mkdir_p( $folder ) || ! wp_is_writable( $folder ) ) {
		/* translators: %s: folder. */
		return new \WP_Error( 'openplug_folder', sprintf( __( 'The server does not let us write in %s, so the old file could not be kept. Nothing has changed.', 'openplug-media' ), $folder ), array( 'status' => 500 ) );
	}
	if ( ! is_file( "$folder/index.php" ) ) {
		file_put_contents( "$folder/index.php", "<?php // Nothing to see here.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
	return $folder;
}

/**
 * Keeps a copy of the files of one, and all WordPress knows about them.
 *
 * @param int    $id   File.
 * @param string $kind replaced or away.
 * @return array|\WP_Error What was kept. It is not saved on the file yet.
 */
function keep_copy( $id, $kind ) {
	$file = get_attached_file( $id, true );
	$old  = old_folder();
	if ( is_wp_error( $old ) ) {
		return $old;
	}
	if ( ! $file || ! is_file( $file ) ) {
		return new \WP_Error( 'openplug_gone', __( 'The file is not on this server: it may have been deleted, or another plugin keeps it elsewhere. Nothing has changed.', 'openplug-media' ), array( 'status' => 409 ) );
	}
	$name = $id . '-' . strtolower( wp_generate_password( 20, false ) );
	$here = dirname( $file );
	$base = wp_get_upload_dir()['basedir'];
	if ( 0 !== strpos( wp_normalize_path( $file ), wp_normalize_path( $base ) . '/' ) ) {
		return new \WP_Error( 'openplug_outside', __( 'This file is outside the folder of the uploads: we don\'t touch it. Nothing has changed.', 'openplug-media' ), array( 'status' => 409 ) );
	}
	wp_mkdir_p( "$old/$name" );
	$files = array();
	$names = array_map( 'strval', array_keys( names_of( $id ) ) );
	foreach ( array_merge( $names, 'away' === $kind ? light_copies( $here, $names ) : array() ) as $one ) {
		if ( ! is_file( "$here/$one" ) ) {
			continue;
		}
		if ( ! copy( "$here/$one", "$old/$name/$one" ) || filesize( "$here/$one" ) !== filesize( "$old/$name/$one" ) ) {
			delete_old( $name );
			return new \WP_Error( 'openplug_copy', __( 'The old file could not be kept: the disk may be full. Nothing has changed.', 'openplug-media' ), array( 'status' => 500 ) );
		}
		$files[] = _wp_relative_upload_path( "$here/$one" );
	}
	return array(
		'kind'   => $kind,
		'folder' => $name,
		'files'  => $files,
		'time'   => time(),
		'user'   => get_current_user_id(),
		'meta'   => wp_get_attachment_metadata( $id, true ),
		'sizes'  => get_post_meta( $id, '_wp_attachment_backup_sizes', true ),
		'more'   => get_post_meta( $id, MORE, true ),
		'mime'   => get_post_mime_type( $id ),
	);
}

/**
 * What was kept of a file, the oldest first.
 *
 * @param int $id File.
 * @return array[]
 */
function kept( $id ) {
	$kept = get_post_meta( $id, KEPT, true );
	return is_array( $kept ) ? $kept : array();
}

/**
 * Remembers what was kept of a file.
 *
 * @param int     $id   File.
 * @param array[] $kept What was kept.
 */
function save_kept( $id, array $kept ) {
	if ( ! $kept ) {
		delete_post_meta( $id, KEPT );
		return;
	}
	update_post_meta( $id, KEPT, wp_slash( array_values( $kept ) ) );
	if ( ! wp_next_scheduled( TIDY ) ) {
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', TIDY );
	}
}

/**
 * Deletes a folder of old files.
 *
 * @param string $name Its name.
 */
function delete_old( $name ) {
	$name   = basename( $name );
	$folder = wp_get_upload_dir()['basedir'] . '/' . OLD . '/' . $name;
	if ( ! preg_match( '/^\d+-[a-z0-9]{20}$/D', $name ) || ! is_dir( $folder ) ) {
		return;
	}
	foreach ( (array) scandir( $folder ) as $file ) {
		is_file( "$folder/$file" ) && unlink( "$folder/$file" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Our own copies.
	}
	rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions
}

/**
 * Puts back what was kept last, and forgets it.
 *
 * @param int $id File.
 * @return true|\WP_Error
 */
function put_back( $id ) {
	$kept = kept( $id );
	$last = end( $kept );
	if ( ! $last ) {
		return new \WP_Error( 'openplug_nothing', __( 'The old file is no longer kept, so it can\'t come back. Nothing has changed.', 'openplug-media' ), array( 'status' => 409 ) );
	}
	$base = wp_get_upload_dir()['basedir'];
	$from = $base . '/' . OLD . '/' . $last['folder'];
	$away = 'away' === $last['kind'];
	foreach ( $last['files'] as $file ) {
		if ( ! is_file( $from . '/' . wp_basename( $file ) ) ) {
			return new \WP_Error( 'openplug_nothing', __( 'Some of the old files are missing on the server, so they can\'t come back. Nothing has changed.', 'openplug-media' ), array( 'status' => 409 ) );
		}
		if ( $away && file_exists( "$base/$file" ) && ! is_same( $from . '/' . wp_basename( $file ), "$base/$file" ) ) {
			/* translators: %s: name of a file. */
			return new \WP_Error( 'openplug_taken', sprintf( __( 'Another file has taken its place: %s. Delete or set aside that one first. Nothing has changed.', 'openplug-media' ), $file ), array( 'status' => 409 ) );
		}
	}
	$here = $away ? array() : array_keys( names_of( $id ) );
	$done = array();
	foreach ( $last['files'] as $file ) {
		wp_mkdir_p( dirname( "$base/$file" ) );
		if ( ! copy( $from . '/' . wp_basename( $file ), "$base/$file" ) ) {
			return new \WP_Error( 'openplug_copy', __( 'The server did not let us write all the old files: some may be back and others not. The copies are still kept: check the disk, then try again.', 'openplug-media' ), array( 'status' => 500 ) );
		}
		$done[] = wp_basename( $file );
	}
	if ( ! $away ) {
		$folder = dirname( (string) get_attached_file( $id, true ) );
		foreach ( array_diff( $here, $done ) as $name ) { // Sizes that only the new one had.
			wp_delete_file( "$folder/$name" );
		}
		foreach ( light_copies( $folder, array_merge( $here, $done ) ) as $name ) { // They show the other one. Who made them makes them again.
			wp_delete_file( "$folder/$name" );
		}
	}
	array_pop( $kept );
	save_kept( $id, $kept );
	foreach ( array_merge( array( $id ), $away ? array() : twins( $id ) ) as $one ) {
		is_array( $last['meta'] ) ? wp_update_attachment_metadata( $one, wp_slash( $last['meta'] ) ) : delete_post_meta( $one, '_wp_attachment_metadata' );
		is_array( $last['sizes'] ) ? update_post_meta( $one, '_wp_attachment_backup_sizes', wp_slash( $last['sizes'] ) ) : delete_post_meta( $one, '_wp_attachment_backup_sizes' );
		if ( ! $away ) {
			update_post_meta( $one, CHANGED, time() );
			delete_post_meta( $one, CLEANED ); // It may be one that we had cleaned.
		}
	}
	is_array( $last['more'] ) ? update_post_meta( $id, MORE, wp_slash( $last['more'] ) ) : delete_post_meta( $id, MORE );
	if ( $away ) {
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'inherit',
			)
		);
	}
	delete_old( $last['folder'] );
	tell_all( $id );
	return true;
}

/**
 * Whether two files are the same, byte by byte.
 *
 * @param string $one   Path.
 * @param string $other Path.
 * @return bool
 */
function is_same( $one, $other ) {
	return is_file( $one ) && is_file( $other ) && filesize( $one ) === filesize( $other ) && md5_file( $one ) === md5_file( $other );
}

/**
 * Where the library has a bin of its own, a file set aside can be taken out of it from there: its files come back too.
 *
 * @param int $id File.
 */
function after_bin( $id ) {
	$kept = 'attachment' === get_post_type( $id ) ? kept( $id ) : array();
	$last = end( $kept );
	if ( $last && 'away' === $last['kind'] && is_wp_error( put_back( $id ) ) ) {
		wp_update_post( // Without its files it would be an empty frame: it waits with the others.
			array(
				'ID'          => $id,
				'post_status' => 'trash',
			)
		);
	}
}

/**
 * Sets a file aside: it leaves the library and its addresses stop opening, but it can come back.
 *
 * @param int $id File.
 * @return true|\WP_Error
 */
function set_aside( $id ) {
	if ( 'attachment' !== get_post_type( $id ) || 'trash' === get_post_status( $id ) ) {
		return new \WP_Error( 'openplug_no_file', __( 'This file is no longer in the library. Nothing has changed.', 'openplug-media' ), array( 'status' => 404 ) );
	}
	$shared = array_filter(
		twins( $id ),
		static function ( $twin ) {
			return 'trash' !== get_post_status( $twin );
		}
	);
	$entry  = keep_copy( $id, 'away' );
	if ( is_wp_error( $entry ) ) {
		return $entry;
	}
	if ( $shared ) { // Somebody else shows the same files: they stay.
		delete_old( $entry['folder'] );
		$entry['files'] = array();
	}
	save_kept( $id, array_merge( kept( $id ), array( $entry ) ) );
	$done = wp_update_post( // Not wp_trash_post(): where the bin is off, it would delete for good.
		array(
			'ID'          => $id,
			'post_status' => 'trash',
		),
		true
	);
	if ( is_wp_error( $done ) ) {
		$kept = kept( $id );
		array_pop( $kept );
		save_kept( $id, $kept );
		delete_old( $entry['folder'] );
		return $done;
	}
	$base = wp_get_upload_dir()['basedir'];
	foreach ( $entry['files'] as $file ) {
		wp_delete_file( "$base/$file" );
	}
	tell_all( $id );
	return true;
}

/**
 * Whether a file has been set aside.
 *
 * @param int $id File.
 * @return bool
 */
function is_aside( $id ) {
	$kept = kept( $id );
	$last = end( $kept );
	return $last && 'away' === $last['kind'] && 'trash' === get_post_status( $id );
}

/**
 * The files set aside, the last first.
 *
 * @param int $most How many.
 * @return int[]
 */
function aside( $most = 200 ) {
	return get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'trash',
			'posts_per_page' => $most,
			'orderby'        => 'modified',
			'fields'         => 'ids',
			'meta_key'       => KEPT, // phpcs:ignore WordPress.DB.SlowDBQuery -- Only among those in the bin.
		)
	);
}

/**
 * Deletes for good what was put away before the time chosen.
 */
function tidy() {
	global $wpdb;
	$days = (int) settings()->get( 'keep' );
	if ( ! $days ) {
		return;
	}
	$edge = time() - $days * DAY_IN_SECONDS;
	foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 5000", KEPT ) ) as $id ) { // phpcs:ignore WordPress.DB -- Once a day.
		$id   = (int) $id;
		$kept = kept( $id );
		$last = end( $kept );
		if ( $last && $last['time'] < $edge && is_aside( $id ) ) {
			wp_delete_attachment( $id, true );
			continue;
		}
		foreach ( $kept as $i => $entry ) {
			if ( 'replaced' === $entry['kind'] && $entry['time'] < $edge ) {
				delete_old( $entry['folder'] );
				unset( $kept[ $i ] );
			} elseif ( 'away' === $entry['kind'] && $entry['time'] < time() - DAY_IN_SECONDS && ! is_aside( $id ) && ! missing( $entry['files'] ) ) {
				delete_old( $entry['folder'] ); // PHP was stopped before the file left its place.
				unset( $kept[ $i ] );
			}
		}
		save_kept( $id, $kept );
	}
}

/**
 * Which files are not in their place.
 *
 * @param string[] $files Paths, from the folder of the uploads.
 * @return string[]
 */
function missing( array $files ) {
	$base = wp_get_upload_dir()['basedir'];
	return array_filter(
		$files,
		static function ( $file ) use ( $base ) {
			return ! is_file( "$base/$file" );
		}
	);
}

/**
 * Before a file set aside is deleted for good: its old names may belong to a new file by now, and must not be touched.
 *
 * @param mixed    $done Null.
 * @param \WP_Post $post File.
 * @return mixed
 */
function before_delete( $done, $post ) {
	if ( null === $done && is_aside( $post->ID ) ) {
		delete_post_meta( $post->ID, '_wp_attached_file' );
		delete_post_meta( $post->ID, '_wp_attachment_metadata' );
		delete_post_meta( $post->ID, '_wp_attachment_backup_sizes' );
		delete_post_meta( $post->ID, MORE );
	}
	return $done;
}

/**
 * Deletes what we keep of a file that is being deleted.
 *
 * @param int $id File.
 */
function forget_files( $id ) {
	foreach ( kept( $id ) as $entry ) {
		delete_old( $entry['folder'] );
	}
	$more   = get_post_meta( $id, MORE, true );
	$folder = dirname( (string) get_attached_file( $id, true ) );
	if ( is_array( $more ) && ! twins( $id ) ) {
		foreach ( array_keys( $more ) as $name ) {
			wp_delete_file( $folder . '/' . wp_basename( $name ) );
		}
	}
	forget_uses( $id );
}

/**
 * Empties the caches of the pages, which show the old file, and tells who listens.
 *
 * @param int $id File, or 0 for many.
 */
function tell_all( $id ) {
	static $waiting = false;
	if ( $id ) {
		clean_attachment_cache( $id );

		/**
		 * Fires when a file was replaced, set aside or put back.
		 *
		 * @param int $id File.
		 */
		do_action( 'openplug_media_changed', $id );
	}
	if ( $waiting ) {
		return;
	}
	$waiting = true;
	add_action( // Once, however many they are.
		'shutdown',
		static function () {
			foreach ( array( '\\OpenPlug\\Cache\\purge_all', 'wp_cache_clear_cache', 'w3tc_flush_all', 'rocket_clean_domain', 'wpfc_clear_all_cache', 'sg_cachepress_purge_cache', 'wphb_clear_page_cache' ) as $function ) {
				if ( function_exists( $function ) ) {
					call_user_func( $function );
				}
			}
			foreach ( array( 'cache_enabler_clear_complete_cache', 'litespeed_purge_all', 'breeze_clear_all_cache' ) as $action ) {
				do_action( $action ); // phpcs:ignore WordPress.NamingConventions -- Actions the page caches listen to.
			}
		}
	);
}

/**
 * A short sign to add to the address of a replaced picture: browsers that remember the old one ask again.
 *
 * @param int $id File.
 * @return string Empty when it was not replaced in the last year.
 */
function sign_of( $id ) {
	$time = (int) get_post_meta( $id, CHANGED, true );
	return $time > time() - YEAR_IN_SECONDS ? base_convert( (string) $time, 10, 36 ) : '';
}

/**
 * Adds the sign to the addresses of a picture.
 *
 * @param string $text Address, or a list of addresses with their widths.
 * @param string $sign Sign.
 * @return string
 */
function with_sign( $text, $sign ) {
	return (string) preg_replace( '~(https?://|/)([^\s,?"\']+\.(?:jpe?g|png|gif|webp|avif|svg))(?=[\s,"\']|$)~i', '$1$2?v=' . $sign, $text );
}

/**
 * Adds the sign to a picture in a text.
 *
 * @param string $tag     Picture.
 * @param string $context Where it is.
 * @param int    $id      File.
 * @return string
 */
function fresh_tag( $tag, $context, $id ) {
	$sign = $id ? sign_of( $id ) : '';
	return '' === $sign ? $tag : (string) preg_replace_callback(
		'/(\s(?:src|srcset)=)("[^"]*"|\'[^\']*\')/i',
		static function ( $found ) use ( $sign ) {
			return $found[1] . with_sign( $found[2], $sign );
		},
		$tag
	);
}

/**
 * Adds the sign to a picture printed by a theme.
 *
 * @param string[] $attributes Attributes.
 * @param \WP_Post $post       File.
 * @return string[]
 */
function fresh_attributes( $attributes, $post ) {
	$sign = $post instanceof \WP_Post ? sign_of( $post->ID ) : '';
	foreach ( '' === $sign ? array() : array( 'src', 'srcset' ) as $name ) {
		if ( ! empty( $attributes[ $name ] ) && is_string( $attributes[ $name ] ) ) {
			$attributes[ $name ] = with_sign( $attributes[ $name ], $sign );
		}
	}
	return $attributes;
}
