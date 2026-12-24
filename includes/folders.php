<?php
/**
 * The folders of the media library. A file is in one folder, or in none. Its address never changes.
 *
 * @package OpenPlug\Media
 */

namespace OpenPlug\Media;

defined( 'ABSPATH' ) || exit;

const LOOSE = -1; // Instead of a folder: the files that are in none.

add_action( 'init', __NAMESPACE__ . '\\register_folders' );
add_action( 'add_attachment', __NAMESPACE__ . '\\put_new' );
add_filter( 'ajax_query_attachments_args', __NAMESPACE__ . '\\filter_grid' );
add_action( 'pre_get_posts', __NAMESPACE__ . '\\filter_list' );

/**
 * Tells WordPress about the folders.
 */
function register_folders() {
	register_taxonomy(
		FOLDER,
		'attachment',
		array(
			'labels'                => array(
				'name'          => __( 'Folders', 'openplug-media' ),
				'singular_name' => __( 'Folder', 'openplug-media' ),
			),
			'hierarchical'          => true,
			'public'                => false,
			'rewrite'               => false,
			'query_var'             => false,
			'show_ui'               => false,
			'show_in_rest'          => false,
			'update_count_callback' => '_update_generic_term_count', // The usual one counts only what is published.
			'capabilities'          => array(
				'manage_terms' => 'edit_others_posts',
				'edit_terms'   => 'edit_others_posts',
				'delete_terms' => 'edit_others_posts',
				'assign_terms' => 'upload_files',
			),
		)
	);
}

/**
 * Whether who is signed in may make, rename and delete folders.
 *
 * @return bool
 */
function may_arrange() {
	return current_user_can( 'upload_files' ) && current_user_can( 'edit_others_posts' );
}

/**
 * All the folders, each after the one it is in, from A to Z.
 *
 * @return array[] id, name, parent, level, count.
 */
function folders() {
	$terms = get_terms(
		array(
			'taxonomy'   => FOLDER,
			'hide_empty' => false,
			'orderby'    => 'name',
		)
	);
	$in    = array();
	foreach ( is_array( $terms ) ? $terms : array() as $term ) {
		$in[ $term->parent ][] = $term;
	}
	foreach ( $in as $parent => $ones ) {
		usort(
			$in[ $parent ],
			static function ( $a, $b ) {
				return strnatcasecmp( remove_accents( $a->name ), remove_accents( $b->name ) );
			}
		);
	}
	$list = array();
	$walk = static function ( $parent, $level ) use ( &$walk, &$list, $in ) {
		foreach ( isset( $in[ $parent ] ) ? $in[ $parent ] : array() as $term ) {
			$list[] = array(
				'id'     => $term->term_id,
				'name'   => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
				'parent' => $term->parent,
				'level'  => $level,
				'count'  => $term->count,
			);
			$walk( $term->term_id, $level + 1 );
		}
	};
	$walk( 0, 0 );
	return $list;
}

/**
 * How many files are in the library, and how many in no folder.
 *
 * @return int[] all, loose.
 */
function count_files() {
	global $wpdb;
	// phpcs:disable WordPress.DB -- Two counts, always fresh.
	$all    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status IN ( 'inherit', 'private' )" );
	$inside = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT( DISTINCT p.ID ) FROM {$wpdb->posts} p JOIN {$wpdb->term_relationships} r ON r.object_id = p.ID JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE t.taxonomy = %s AND p.post_type = 'attachment' AND p.post_status IN ( 'inherit', 'private' )", FOLDER ) );
	// phpcs:enable
	return array(
		'all'   => $all,
		'loose' => $all - $inside,
	);
}

/**
 * Makes a folder.
 *
 * @param string $name   Name.
 * @param int    $parent Folder it goes in, or 0.
 * @return int|\WP_Error Its ID.
 */
function add_folder( $name, $parent = 0 ) {
	$name = trim( sanitize_text_field( $name ) );
	if ( '' === $name ) {
		return new \WP_Error( 'openplug_name', __( 'Write a name for the folder.', 'openplug-media' ), array( 'status' => 400 ) );
	}
	if ( $parent && ! term_exists( (int) $parent, FOLDER ) ) {
		return no_folder();
	}
	$made = wp_insert_term( wp_slash( $name ), FOLDER, array( 'parent' => (int) $parent ) );
	if ( is_wp_error( $made ) ) {
		return folder_error( $made );
	}
	History::way( 'openplug-media/delete-folder', array( 'id' => (int) $made['term_id'] ), array(), array( 'folder-' . $made['term_id'] => $name ) );
	return (int) $made['term_id'];
}

/**
 * Renames a folder, or moves it into another.
 *
 * @param int         $id     Folder.
 * @param string|null $name   New name, or null.
 * @param int|null    $parent Folder it goes in, 0 for none, or null.
 * @return true|\WP_Error
 */
function change_folder( $id, $name = null, $parent = null ) {
	if ( ! term_exists( (int) $id, FOLDER ) || ( $parent && ! term_exists( (int) $parent, FOLDER ) ) ) {
		return no_folder();
	}
	$new = array();
	if ( null !== $name ) {
		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name ) {
			return new \WP_Error( 'openplug_name', __( 'Write a name for the folder.', 'openplug-media' ), array( 'status' => 400 ) );
		}
		$new['name'] = wp_slash( $name );
		$new['slug'] = ''; // Made again from the name, or two folders that swap names would clash.
	}
	if ( null !== $parent ) {
		if ( $parent && ( (int) $parent === (int) $id || in_array( (int) $id, get_ancestors( (int) $parent, FOLDER, 'taxonomy' ), true ) ) ) {
			return new \WP_Error( 'openplug_inside', __( 'A folder can\'t go inside itself. Nothing has changed.', 'openplug-media' ), array( 'status' => 400 ) );
		}
		$new['parent'] = (int) $parent;
	}
	$was  = get_term( (int) $id, FOLDER );
	$done = $new ? wp_update_term( (int) $id, FOLDER, $new ) : true;
	if ( $new && ! is_wp_error( $done ) ) {
		$old = wp_specialchars_decode( $was->name, ENT_QUOTES );
		History::way( 'openplug-media/change-folders', array( 'id' => (int) $id, 'name' => $old, 'parent' => (int) $was->parent ), null === $name || $old === $name ? array() : array( array( __( 'Name', 'openplug-media' ), $old, $name ) ), array( 'folder-' . $id => null === $name ? $old : $name ) );
	}
	return is_wp_error( $done ) ? folder_error( $done ) : true;
}

/**
 * Deletes a folder. Its files stay in the library, in no folder; the folders inside move one level up.
 *
 * @param int $id Folder.
 * @return true|\WP_Error
 */
function delete_folder( $id ) {
	$was = get_term( (int) $id, FOLDER );
	if ( $was instanceof \WP_Term ) {
		$back = array(
			'name'    => wp_specialchars_decode( $was->name, ENT_QUOTES ),
			'parent'  => (int) $was->parent,
			'files'   => array_map( 'intval', (array) get_objects_in_term( (int) $id, FOLDER ) ),
			'folders' => array_map( 'intval', (array) get_terms( array( 'taxonomy' => FOLDER, 'parent' => (int) $id, 'fields' => 'ids', 'hide_empty' => false ) ) ),
		);
	}
	$done = wp_delete_term( (int) $id, FOLDER );
	if ( true === $done && isset( $back ) ) {
		History::way( 'openplug-media/make-folder-again', $back, array(), array( 'folder-' . $id => $back['name'] ) );
	}
	return true === $done ? true : no_folder();
}

/**
 * What went wrong with a folder, in our words.
 *
 * @param \WP_Error $error Of WordPress.
 * @return \WP_Error
 */
function folder_error( \WP_Error $error ) {
	return 'term_exists' === $error->get_error_code()
		? new \WP_Error( 'openplug_same', __( 'There is already a folder with this name in the same place. Nothing has changed.', 'openplug-media' ), array( 'status' => 409 ) )
		: new \WP_Error( 'openplug_folder', $error->get_error_message(), array( 'status' => 400 ) );
}

/**
 * The answer when a folder is not there.
 *
 * @return \WP_Error
 */
function no_folder() {
	return new \WP_Error( 'openplug_no_folder', __( 'This folder is no longer there. Load the page again. Nothing has changed.', 'openplug-media' ), array( 'status' => 404 ) );
}

/**
 * Puts files in a folder, taking them out of the one where they were.
 *
 * @param int[] $files  Files.
 * @param int   $folder Folder, or 0 for none.
 * @return int|\WP_Error How many.
 */
function put_in( array $files, $folder ) {
	if ( $folder && ! term_exists( (int) $folder, FOLDER ) ) {
		return no_folder();
	}
	$count = 0;
	wp_defer_term_counting( true );
	foreach ( array_unique( array_map( 'absint', $files ) ) as $id ) {
		if ( 'attachment' === get_post_type( $id ) && current_user_can( 'edit_post', $id ) ) {
			$was = wp_get_object_terms( $id, FOLDER, array( 'fields' => 'ids' ) );
			$was = is_array( $was ) && $was ? (int) $was[0] : 0;
			if ( ! is_wp_error( wp_set_object_terms( $id, $folder ? array( (int) $folder ) : array(), FOLDER ) ) ) {
				++$count;
				(int) $folder === $was || History::way( 'openplug-media/put-files', array( 'rows' => array( array( $id, $was ) ) ), array(), array( 'file-' . $id => get_the_title( $id ) ) );
			}
		}
	}
	wp_defer_term_counting( false );
	return $count;
}

/**
 * The folder of a file.
 *
 * @param int $id File.
 * @return int 0 when it is in none.
 */
function folder_of( $id ) {
	$terms = get_the_terms( $id, FOLDER );
	return is_array( $terms ) ? $terms[0]->term_id : 0;
}

/**
 * Puts a new file in the folder that is open while it is uploaded.
 *
 * @param int $id File.
 */
function put_new( $id ) {
	// phpcs:ignore WordPress.Security.NonceVerification -- WordPress has checked who uploads, just before.
	$folder = isset( $_REQUEST['openplug_folder'] ) ? (int) $_REQUEST['openplug_folder'] : 0;
	if ( $folder > 0 && settings()->get( 'folders' ) && term_exists( $folder, FOLDER ) ) {
		wp_set_object_terms( $id, array( $folder ), FOLDER );
	}
}

/**
 * Condition for the files of a folder.
 *
 * @param int $folder Folder, or LOOSE.
 * @return array
 */
function only_in( $folder ) {
	return LOOSE === $folder ? array(
		'taxonomy' => FOLDER,
		'operator' => 'NOT EXISTS',
	) : array(
		'taxonomy'         => FOLDER,
		'terms'            => array( $folder ),
		'include_children' => false,
	);
}

/**
 * Adds the condition to the others there may be.
 *
 * @param array $others Conditions.
 * @param int   $folder Folder, or LOOSE.
 * @return array
 */
function with_folder( $others, $folder ) {
	return $others ? array(
		'relation' => 'AND',
		$others,
		only_in( $folder ),
	) : array( only_in( $folder ) );
}

/**
 * Shows only one folder, in the grid and in the window that chooses a picture.
 *
 * @param array $query Query.
 * @return array
 */
function filter_grid( $query ) {
	// phpcs:ignore WordPress.Security.NonceVerification -- Only reads, and WordPress has checked who asks.
	$folder = isset( $_REQUEST['query']['openplug_folder'] ) ? (int) $_REQUEST['query']['openplug_folder'] : 0;
	unset( $query['openplug_folder'] );
	if ( $folder && settings()->get( 'folders' ) ) {
		$query['tax_query'] = with_folder( isset( $query['tax_query'] ) ? $query['tax_query'] : array(), $folder ); // phpcs:ignore WordPress.DB.SlowDBQuery -- It is what was asked.
	}
	return $query;
}

/**
 * Shows only one folder, in the list.
 *
 * @param \WP_Query $query Query.
 */
function filter_list( $query ) {
	global $pagenow;
	// phpcs:ignore WordPress.Security.NonceVerification -- Only chooses what to show.
	$folder = isset( $_GET['openplug_folder'] ) ? (int) $_GET['openplug_folder'] : 0;
	if ( $folder && is_admin() && 'upload.php' === $pagenow && $query->is_main_query() && settings()->get( 'folders' ) ) {
		$others = $query->get( 'tax_query' );
		$query->set( 'tax_query', with_folder( is_array( $others ) ? $others : array(), $folder ) );
	}
}

/**
 * Puts files back in the folders where they were.
 *
 * @param array $input rows: file and folder.
 * @return array
 */
function put_files( array $input ) {
	foreach ( array_reverse( $input['rows'] ) as $row ) {
		put_in( array( $row[0] ), $row[1] && term_exists( (int) $row[1], FOLDER ) ? $row[1] : 0 );
	}
	return array( 'done' => true );
}

/**
 * Makes a deleted folder again, with what was in it.
 *
 * @param array $input name, parent, files and folders.
 * @return array|\WP_Error
 */
function make_folder_again( array $input ) {
	$id = add_folder( $input['name'], $input['parent'] && term_exists( (int) $input['parent'], FOLDER ) ? $input['parent'] : 0 );
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	put_in( $input['files'], $id );
	foreach ( $input['folders'] as $folder ) {
		change_folder( $folder, null, $id );
	}
	return array( 'done' => true );
}
