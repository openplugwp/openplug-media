<?php
/**
 * Removes the settings, the folders, the last search and the old files kept. The files of the library stay, each at its address.
 *
 * @package OpenPlug\Media
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require __DIR__ . '/includes/leave.php';

( static function () {
	global $wpdb;
	// phpcs:disable WordPress.DB -- Our own data, all at once.
	foreach ( is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 ) as $site ) {
		$site && switch_to_blog( $site );

		// Files set aside go back to their place: deleting a plugin must not delete them.
		$base = wp_get_upload_dir()['basedir'];
		$back = true;
		foreach ( $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_openplug_media_kept'" ) as $row ) {
			$kept = maybe_unserialize( $row->meta_value );
			$last = is_array( $kept ) ? end( $kept ) : null;
			if ( ! is_array( $last ) || 'away' !== $last['kind'] || ! is_array( $last['files'] ) || array_filter( $last['files'], 'validate_file' ) ) {
				continue;
			}
			$from  = "$base/openplug-media-old/" . basename( $last['folder'] );
			$taken = 'trash' !== get_post_status( $row->post_id ) ? array() : array_filter( // One still in the library only gets back what it lost.
				$last['files'],
				static function ( $file ) use ( $from, $base ) {
					$old = "$from/" . basename( $file );
					return is_file( $old ) && is_file( "$base/$file" ) && ( filesize( $old ) !== filesize( "$base/$file" ) || md5_file( $old ) !== md5_file( "$base/$file" ) );
				}
			);
			$other = $taken ? 'put-back/' . (int) $row->post_id : ''; // A new file has its name by now: it goes in a folder of its own.
			foreach ( $last['files'] as $file ) {
				$to = $base . '/' . ( $taken ? $other . '/' . basename( $file ) : $file );
				if ( ! is_file( "$from/" . basename( $file ) ) || is_file( $to ) ) {
					continue;
				}
				wp_mkdir_p( dirname( $to ) );
				$back = rename( "$from/" . basename( $file ), $to ) && $back; // phpcs:ignore WordPress.WP.AlternativeFunctions -- In the same folder of the uploads.
			}
			if ( $taken ) {
				$main = $other . '/' . basename( (string) get_post_meta( $row->post_id, '_wp_attached_file', true ) );
				$meta = get_post_meta( $row->post_id, '_wp_attachment_metadata', true );
				update_post_meta( $row->post_id, '_wp_attached_file', wp_slash( $main ) );
				is_array( $meta ) && update_post_meta( $row->post_id, '_wp_attachment_metadata', wp_slash( array( 'file' => $main ) + $meta ) );
			}
			if ( 'trash' === get_post_status( $row->post_id ) ) {
				$wpdb->update( $wpdb->posts, array( 'post_status' => 'inherit' ), array( 'ID' => $row->post_id ) );
				clean_post_cache( (int) $row->post_id );
			}
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( $back && WP_Filesystem() && 'direct' === $GLOBALS['wp_filesystem']->method ) { // If one could not go back, the only copy is there.
			$GLOBALS['wp_filesystem']->delete( "$base/openplug-media-old", true );
		}

		// The plugin is off, so WordPress no longer knows its folders.
		$wpdb->query( "DELETE r FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE t.taxonomy = 'openplug_folder'" );
		$wpdb->query( "DELETE n, t FROM {$wpdb->term_taxonomy} t JOIN {$wpdb->terms} n ON n.term_id = t.term_id WHERE t.taxonomy = 'openplug_folder'" );
		delete_option( 'openplug_folder_children' );

		// '_openplug_media_more' stays: it is the list of files that WordPress does not know of.
		foreach ( array( '_openplug_media_kept', '_openplug_media_changed', '_openplug_media_cleaned' ) as $key ) {
			delete_post_meta_by_key( $key );
		}
		foreach ( array( '', '_job', '_scan', '_form' ) as $name ) {
			delete_option( 'openplug_media' . $name );
		}
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient%openplug\\_media\\_%'" );
		wp_clear_scheduled_hook( 'openplug_media_go_on' );
		wp_clear_scheduled_hook( 'openplug_media_tidy' );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}openplug_media_uses" );
		$site && restore_current_blog();
	}
	// phpcs:enable
} )();
