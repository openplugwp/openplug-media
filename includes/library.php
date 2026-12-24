<?php
/**
 * The folders beside the media library, and in the window that chooses a picture.
 *
 * @package OpenPlug\Media
 */

namespace OpenPlug\Media;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_library' );
add_action( 'wp_enqueue_media', __NAMESPACE__ . '\\enqueue_window' );
add_action( 'restrict_manage_posts', __NAMESPACE__ . '\\print_choice' );
add_action( 'post-upload-ui', __NAMESPACE__ . '\\print_target' );
add_filter( 'bulk_actions-upload', __NAMESPACE__ . '\\add_bulk' );
add_filter( 'handle_bulk_actions-upload', __NAMESPACE__ . '\\handle_bulk', 10, 3 );
add_action( 'admin_notices', __NAMESPACE__ . '\\tell_bulk' );

/**
 * The folder chosen in the address of the page.
 *
 * @return int
 */
function open_folder() {
	// phpcs:ignore WordPress.Security.NonceVerification -- Only chooses what to show.
	return isset( $_GET['openplug_folder'] ) ? (int) $_GET['openplug_folder'] : 0;
}

/**
 * Loads the folders beside the library.
 *
 * @param string $screen Page.
 */
function enqueue_library( $screen ) {
	if ( in_array( $screen, array( 'upload.php', 'media-new.php' ), true ) && settings()->get( 'folders' ) && current_user_can( 'upload_files' ) ) {
		load_folders();
	}
}

/**
 * Loads the folders in the window that chooses a picture.
 */
function enqueue_window() {
	if ( is_admin() && settings()->get( 'folders' ) && current_user_can( 'upload_files' ) ) {
		load_folders();
	}
}

/**
 * Loads the script and the style, once.
 */
function load_folders() {
	if ( wp_script_is( 'openplug-media-folders' ) ) {
		return;
	}
	wp_enqueue_style( 'openplug-media', plugins_url( 'assets/media.css', __DIR__ ), array(), VERSION );
	wp_enqueue_script( 'openplug-media-folders', plugins_url( 'assets/folders.js', __DIR__ ), array( 'jquery', 'wp-a11y' ), VERSION, true );
	wp_add_inline_script(
		'openplug-media-folders',
		'var openplugMedia = ' . wp_json_encode(
			tree() + array(
				'url'     => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'openplug_media' ),
				'library' => admin_url( 'upload.php' ),
				'open'    => open_folder(),
				'arrange' => may_arrange(),
				'words'   => array(
					'folders'  => __( 'Folders', 'openplug-media' ),
					'all'      => __( 'All files', 'openplug-media' ),
					'loose'    => __( 'In no folder', 'openplug-media' ),
					'add'      => __( 'New folder', 'openplug-media' ),
					'rename'   => __( 'Rename', 'openplug-media' ),
					'delete'   => __( 'Delete', 'openplug-media' ),
					'name'     => __( 'Name of the folder', 'openplug-media' ),
					'inside'   => __( 'Inside', 'openplug-media' ),
					'top'      => __( 'No other folder', 'openplug-media' ),
					'save'     => __( 'Save', 'openplug-media' ),
					'cancel'   => __( 'Cancel', 'openplug-media' ),
					/* translators: %s: name of a folder. */
					'question' => __( 'Delete the folder “%s”? Its files stay in the library, in no folder. The folders inside it move one level up.', 'openplug-media' ),
					'show'     => __( 'Show the folders inside', 'openplug-media' ),
					'hint'     => __( 'Drag files here. Or choose the folder in the details of a file.', 'openplug-media' ),
					/* translators: %s: name of a folder. */
					'moved'    => __( 'Moved to %s.', 'openplug-media' ),
					'failed'   => __( 'Not saved. Check the connection and try again.', 'openplug-media' ),
					/* translators: %s: number of files. */
					'files'    => __( '%s files', 'openplug-media' ),
				),
			),
			JSON_HEX_TAG
		) . ';',
		'before'
	);
}

/**
 * The folders and their numbers, for the script.
 *
 * @return array
 */
function tree() {
	$count = count_files();
	return array(
		'folders' => folders(),
		'all'     => $count['all'],
		'loose'   => $count['loose'],
	);
}

/**
 * Prints the choices of a folder.
 *
 * @param int $chosen Folder.
 */
function print_options( $chosen ) {
	foreach ( folders() as $folder ) {
		echo '<option value="' . (int) $folder['id'] . '"' . selected( $folder['id'], $chosen, false ) . '>' . esc_html( str_repeat( '— ', $folder['level'] ) . $folder['name'] ) . '</option>';
	}
}

/**
 * Prints the choice of a folder above the list, for who has no JavaScript or a small screen.
 *
 * @param string $type Content type.
 */
function print_choice( $type ) {
	if ( 'attachment' !== $type || ! settings()->get( 'folders' ) ) {
		return;
	}
	$open = open_folder();
	echo '<label for="openplug-folder" class="screen-reader-text">' . esc_html__( 'Folder', 'openplug-media' ) . '</label><select name="openplug_folder" id="openplug-folder"><option value="0">' . esc_html__( 'All folders', 'openplug-media' ) . '</option><option value="' . (int) LOOSE . '"' . selected( LOOSE, $open, false ) . '>' . esc_html__( 'In no folder', 'openplug-media' ) . '</option>';
	print_options( $open );
	echo '</select>';
}

/**
 * Prints, where new files are uploaded, the folder they go in.
 */
function print_target() {
	global $pagenow;
	if ( 'media-new.php' !== $pagenow || ! settings()->get( 'folders' ) || ! folders() ) {
		return;
	}
	echo '<p><label>' . esc_html__( 'Put the new files in:', 'openplug-media' ) . ' <select name="openplug_folder" data-openplug-target><option value="0">' . esc_html__( 'No folder', 'openplug-media' ) . '</option>';
	print_options( open_folder() );
	echo '</select></label></p>';
}

/**
 * Adds the folders to what can be done with many files.
 *
 * @param array $actions Actions.
 * @return array
 */
function add_bulk( $actions ) {
	if ( settings()->get( 'folders' ) ) {
		$into = array( 'openplug-folder-0' => __( 'No folder', 'openplug-media' ) );
		foreach ( folders() as $folder ) {
			$into[ 'openplug-folder-' . $folder['id'] ] = str_repeat( '— ', $folder['level'] ) . $folder['name'];
		}
		$actions[ __( 'Move to', 'openplug-media' ) ] = $into;
	}
	return $actions;
}

/**
 * Moves many files. WordPress has checked the nonce.
 *
 * @param string $url    Where to go next.
 * @param string $action Action.
 * @param int[]  $ids    Files.
 * @return string
 */
function handle_bulk( $url, $action, $ids ) {
	if ( ! preg_match( '/^openplug-folder-(\d+)$/D', $action, $found ) ) {
		return $url;
	}
	$done = put_in( (array) $ids, (int) $found[1] );
	History::note_message( __( 'Files put in another folder', 'openplug-media' ), admin_url( 'upload.php' ) );
	return add_query_arg( 'openplug-moved', is_wp_error( $done ) ? 0 : $done, $url );
}

/**
 * Says how many were moved.
 */
function tell_bulk() {
	global $pagenow;
	// phpcs:ignore WordPress.Security.NonceVerification -- Only a number to show.
	if ( 'upload.php' === $pagenow && isset( $_GET['openplug-moved'] ) ) {
		$count = absint( $_GET['openplug-moved'] ); // phpcs:ignore WordPress.Security.NonceVerification
		/* translators: %s: number of files. */
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( _n( '%s file moved.', '%s files moved.', $count, 'openplug-media' ), number_format_i18n( $count ) ) ) . '</p></div>';
	}
}
