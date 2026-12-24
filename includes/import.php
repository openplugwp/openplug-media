<?php
/**
 * Folders made with another plugin: brings them here, with their files. The other plugin's stay as they are.
 *
 * @package OpenPlug\Media
 */

namespace OpenPlug\Media;

defined( 'ABSPATH' ) || exit;

/**
 * Where folders can come from: a taxonomy, or two tables of their own.
 *
 * @return array[] name; taxonomy, or folders (table, id, name, parent), files (table, folder, file) and only (a column and the value it must have).
 */
function other_plugins() {
	return array(
		'filebird' => array(
			'name'    => 'FileBird',
			'folders' => array( 'fbv', 'id', 'name', 'parent' ),
			'files'   => array( 'fbv_attachment_folder', 'folder_id', 'attachment_id' ),
		),
		'catfolders' => array(
			'name'    => 'CatFolders',
			'folders' => array( 'catfolders', 'id', 'title', 'parent' ),
			'files'   => array( 'catfolders_posts', 'folder_id', 'post_id' ),
			'only'    => array( 'type', 'attachment' ), // It makes folders for pages too.
		),
		'real-media' => array(
			'name'    => 'Real Media Library',
			'folders' => array( 'realmedialibrary', 'id', 'name', 'parent' ),
			'files'   => array( 'realmedialibrary_posts', 'fid', 'attachment' ),
		),
		'folders'  => array(
			'name'     => 'Folders (Premio)',
			'taxonomy' => 'media_folder',
		),
		'happyfiles' => array(
			'name'     => 'HappyFiles',
			'taxonomy' => 'happyfiles_category',
		),
		'wpmf'     => array(
			'name'     => 'WP Media Folder',
			'taxonomy' => 'wpmf-category',
		),
		'enhanced' => array(
			'name'     => 'Enhanced Media Library',
			'taxonomy' => 'media_category',
		),
	);
}

/**
 * The folders another plugin has left in the database.
 *
 * @param string $key See other_plugins().
 * @return array[] By ID: name, parent.
 */
function other_folders( $key ) {
	global $wpdb;
	$plugins = other_plugins();
	if ( ! isset( $plugins[ $key ] ) ) {
		return array();
	}
	$plugin = $plugins[ $key ];
	// phpcs:disable WordPress.DB -- Tables of others, with the names written above.
	if ( isset( $plugin['taxonomy'] ) ) { // Even if that plugin is off, and WordPress no longer knows them.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT t.term_id AS id, n.name, t.parent FROM {$wpdb->term_taxonomy} t JOIN {$wpdb->terms} n ON n.term_id = t.term_id WHERE t.taxonomy = %s ORDER BY t.term_id", $plugin['taxonomy'] ) );
	} else {
		list( $table, $id, $name, $parent ) = $plugin['folders'];
		$table                              = $wpdb->prefix . $table;
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return array();
		}
		$quiet = $wpdb->suppress_errors();
		$only  = isset( $plugin['only'] ) && $wpdb->get_var( "SHOW COLUMNS FROM `$table` LIKE '{$plugin['only'][0]}'" ) ? $wpdb->prepare( "WHERE `{$plugin['only'][0]}` = %s", $plugin['only'][1] ) : '';
		$rows  = $wpdb->get_results( "SELECT `$id` AS id, `$name` AS name, `$parent` AS parent FROM `$table` $only ORDER BY `$id`" );
		$wpdb->suppress_errors( $quiet );
	}
	// phpcs:enable
	$folders = array();
	foreach ( (array) $rows as $row ) {
		$folders[ (int) $row->id ] = array(
			'name'   => html_entity_decode( (string) $row->name, ENT_QUOTES, 'UTF-8' ),
			'parent' => max( 0, (int) $row->parent ),
		);
	}
	return $folders;
}

/**
 * The plugins that have left folders here.
 *
 * @return array[] By key: name, count.
 */
function importable() {
	$list = array();
	foreach ( other_plugins() as $key => $plugin ) {
		$count = count( other_folders( $key ) );
		if ( $count ) {
			$list[ $key ] = array(
				'name'  => $plugin['name'],
				'count' => $count,
			);
		}
	}
	return $list;
}

/**
 * Brings the folders of another plugin. One that is already here, with the same name in the same place, is not made twice;
 * a file that is already in a folder of ours stays there.
 *
 * @param string $key See other_plugins().
 * @return int[]|\WP_Error folders, files.
 */
function import_folders( $key ) {
	global $wpdb;
	$folders = other_folders( $key );
	if ( ! $folders ) {
		return new \WP_Error( 'openplug_import', __( 'There are no folders to bring. Nothing has changed.', 'openplug-media' ), array( 'status' => 404 ) );
	}
	$plugin = other_plugins()[ $key ];
	$ours   = array();
	$make   = static function ( $id ) use ( &$make, &$ours, $folders ) {
		if ( isset( $ours[ $id ] ) ) {
			return $ours[ $id ];
		}
		$ours[ $id ] = 0; // Two folders one inside the other would never end.
		$parent      = isset( $folders[ $folders[ $id ]['parent'] ] ) ? $make( $folders[ $id ]['parent'] ) : 0;
		$name        = trim( sanitize_text_field( $folders[ $id ]['name'] ) );
		$there       = '' === $name ? null : term_exists( wp_slash( $name ), FOLDER, $parent );
		$new         = $there ? (int) $there['term_id'] : add_folder( '' === $name ? '#' . $id : $name, $parent );
		$ours[ $id ] = is_wp_error( $new ) ? 0 : $new;
		return $ours[ $id ];
	};
	array_map( $make, array_keys( $folders ) );

	// phpcs:disable WordPress.DB -- Tables of others, with the names written above.
	if ( isset( $plugin['taxonomy'] ) ) {
		$files = $wpdb->get_results( $wpdb->prepare( "SELECT t.term_id AS folder, r.object_id AS file FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE t.taxonomy = %s", $plugin['taxonomy'] ) );
	} else {
		list( $table, $folder, $file ) = $plugin['files'];
		$quiet                         = $wpdb->suppress_errors();
		$files                         = $wpdb->get_results( "SELECT `$folder` AS folder, `$file` AS file FROM `{$wpdb->prefix}$table`" );
		$wpdb->suppress_errors( $quiet );
	}
	// phpcs:enable
	$count = 0;
	wp_defer_term_counting( true );
	foreach ( (array) $files as $row ) {
		$file = (int) $row->file;
		if ( ! empty( $ours[ (int) $row->folder ] ) && 'attachment' === get_post_type( $file ) && ! folder_of( $file ) ) {
			wp_set_object_terms( $file, array( $ours[ (int) $row->folder ] ), FOLDER );
			++$count;
		}
	}
	wp_defer_term_counting( false );
	return array(
		'folders' => count( array_filter( $ours ) ),
		'files'   => $count,
	);
}
