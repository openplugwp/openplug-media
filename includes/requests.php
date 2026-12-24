<?php
/**
 * What the pages ask for.
 *
 * @package OpenPlug\Media
 */

namespace OpenPlug\Media;

defined( 'ABSPATH' ) || exit;

add_action( 'wp_ajax_openplug_media_folder', __NAMESPACE__ . '\\ajax_folder' );
add_action( 'wp_ajax_openplug_media_step', __NAMESPACE__ . '\\ajax_step' );
add_action( 'admin_post_openplug_media_replace', __NAMESPACE__ . '\\handle_replace' );
add_action( 'admin_post_openplug_media_back', __NAMESPACE__ . '\\handle_back' );
foreach ( array( 'search', 'stop', 'aside', 'return', 'delete', 'import', 'clean' ) as $openplug_media_act ) {
	add_action( 'admin_post_openplug_media_' . $openplug_media_act, __NAMESPACE__ . '\\handle_' . $openplug_media_act );
}
unset( $openplug_media_act );

// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Every handler checks first; numbers go through absint(), names through the functions that save them.

/**
 * The files ticked on the page.
 *
 * @return int[]
 */
function sent_files() {
	return isset( $_POST['files'] ) ? array_filter( array_map( 'absint', (array) $_POST['files'] ) ) : array();
}

/**
 * Makes, renames, moves and deletes folders, and puts files in them.
 */
function ajax_folder() {
	check_ajax_referer( 'openplug_media' );
	$do     = isset( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : '';
	$id     = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
	$name   = isset( $_POST['name'] ) && is_string( $_POST['name'] ) ? wp_unslash( $_POST['name'] ) : '';
	$parent = isset( $_POST['parent'] ) ? absint( $_POST['parent'] ) : 0;
	if ( ! settings()->get( 'folders' ) || ! ( 'put' === $do ? current_user_can( 'upload_files' ) : may_arrange() ) ) {
		wp_send_json_error( __( 'Your role may not do this. Nothing has changed.', 'openplug-media' ), 403 );
	}
	switch ( $do ) {
		case 'put':
			$done = put_in( sent_files(), $id );
			$done = 0 === $done ? new \WP_Error( 'openplug_none', __( 'Your role may not move these files. Nothing has changed.', 'openplug-media' ) ) : $done;
			break;
		case 'add':
			$done = add_folder( $name, $parent );
			break;
		case 'change':
			$done = change_folder( $id, $name, $parent );
			break;
		case 'move':
			$done = change_folder( $id, null, $parent );
			break;
		case 'delete':
			$done = delete_folder( $id );
			break;
		default:
			$done = new \WP_Error( 'openplug_what', __( 'Load the page again. Nothing has changed.', 'openplug-media' ) );
	}
	if ( is_wp_error( $done ) ) {
		wp_send_json_error( $done->get_error_message(), 400 );
	}
	$says = array(
		'put'    => __( 'Files put in another folder', 'openplug-media' ),
		'add'    => __( 'Folder made', 'openplug-media' ),
		'change' => __( 'Folder changed', 'openplug-media' ),
		'move'   => __( 'Folder moved', 'openplug-media' ),
		'delete' => __( 'Folder deleted', 'openplug-media' ),
	);
	History::note_message( $says[ $do ], admin_url( 'upload.php' ) );
	wp_send_json_success( tree() + array( 'done' => $done ) );
}

/**
 * Goes on with the search, while the page is open.
 */
function ajax_step() {
	check_ajax_referer( 'openplug_media_step' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error(
			array(
				'progress' => 0,
				'message'  => __( 'You are not allowed to do this.', 'openplug-media' ),
				'done'     => false,
			),
			403
		);
	}
	wp_send_json_success( progress( step() ) );
}

/**
 * Checks who asks something about one file, and says which.
 *
 * @param string $action Name of the request.
 * @return int
 */
function checked_file( $action ) {
	$id = isset( $_POST['file'] ) ? absint( $_POST['file'] ) : 0;
	check_admin_referer( $action . '_' . $id );
	if ( ! may_replace( $id ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'openplug-media' ), '', array( 'response' => 403 ) );
	}
	return $id;
}

/**
 * Goes back to the page of a file, with what happened.
 *
 * @param int            $id   File.
 * @param true|\WP_Error $done What happened.
 * @param string         $word Name of what was done.
 */
function back_to( $id, $done, $word ) {
	if ( ! is_wp_error( $done ) ) {
		History::way( 'replaced' === $word ? 'openplug-media/put-back' : '', array( 'files' => array( $id ) ), array(), array( 'file-' . $id => get_the_title( $id ) ) );
		History::note( 'replaced' === $word ? __( 'File replaced', 'openplug-media' ) : __( 'Old file put back', 'openplug-media' ), null, array( 'url' => replace_url( $id ) ) );
	}
	if ( is_wp_error( $done ) ) {
		set_transient( 'openplug_media_error_' . get_current_user_id(), $done->get_error_message(), 5 * MINUTE_IN_SECONDS );
	}
	wp_safe_redirect( replace_url( $id, is_wp_error( $done ) ? array() : array( 'done' => $word ) ) );
	exit;
}

/**
 * Replaces a file.
 */
function handle_replace() {
	if ( ! $_POST && ! $_FILES ) { // PHP throws away all of what is too large.
		wp_die( esc_html__( 'The file is larger than this server accepts. Nothing has changed.', 'openplug-media' ), '', array( 'response' => 413, 'back_link' => true ) );
	}
	$id = checked_file( 'openplug_media_replace' );
	back_to( $id, isset( $_FILES['new']['tmp_name'] ) && is_string( $_FILES['new']['tmp_name'] ) ? replace_with_sent( $id, $_FILES['new'] ) : new \WP_Error( 'openplug_none', __( 'Choose the new file first.', 'openplug-media' ) ), 'replaced' );
}

/**
 * Puts back the file of before.
 */
function handle_back() {
	$id   = checked_file( 'openplug_media_back' );
	$kept = kept( $id );
	$last = end( $kept );
	back_to( $id, $last && 'replaced' === $last['kind'] ? put_back( $id ) : new \WP_Error( 'openplug_nothing', __( 'The old file is no longer kept, so it can\'t come back. Nothing has changed.', 'openplug-media' ) ), 'back' );
}

/**
 * Starts the search for files nobody uses.
 */
function handle_search() {
	settings()->verify( 'openplug_media_search' );
	start_search();
	settings()->finish( 'unused' );
}

/**
 * Stops it.
 */
function handle_stop() {
	settings()->verify( 'openplug_media_stop' );
	stop();
	settings()->finish( 'unused', __( 'Stopped. Nothing has changed.', 'openplug-media' ) );
}

/**
 * Sets aside the files ticked.
 */
function handle_aside() {
	settings()->verify( 'openplug_media_aside' );
	$show = isset( $_POST['show'] ) && 'doubtful' === $_POST['show'] ? array( 'show' => 'doubtful' ) : array();
	$done = set_aside_many( sent_files() );
	if ( is_wp_error( $done ) ) {
		settings()->finish( 'unused', $done->get_error_message(), 'error', $show );
	}
	$count = count( $done['done'] );
	if ( $count ) {
		History::way( 'openplug-media/put-back', array( 'files' => array_map( 'intval', $done['done'] ) ), array(), names_for_history( $done['done'] ) );
	}
	/* translators: %s: number of files. */
	$text = sprintf( _n( '%s file set aside. Look at the site: if something is missing, put it back.', '%s files set aside. Look at the site: if something is missing, put them back.', $count, 'openplug-media' ), number_format_i18n( $count ) );
	foreach ( array_slice( $done['kept'], 0, 5, true ) as $id => $why ) {
		$text .= ' ' . get_the_title( $id ) . ': ' . $why;
	}
	settings()->finish( 'unused', $count || $done['kept'] ? $text : __( 'Tick at least one file.', 'openplug-media' ), $count && ! $done['kept'] ? 'success' : 'warning', $show );
}

/**
 * Puts back the files ticked.
 */
function handle_return() {
	settings()->verify( 'openplug_media_return' );
	$count = 0;
	$bad   = '';
	foreach ( sent_files() as $id ) {
		if ( ! empty( $_POST['forever'] ) || ! is_aside( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			continue;
		}
		$done = put_back( $id );
		$count += is_wp_error( $done ) ? 0 : 1;
		is_wp_error( $done ) || History::way( '', array(), array(), names_for_history( array( $id ) ) );
		$bad   .= is_wp_error( $done ) ? ' ' . get_the_title( $id ) . ': ' . $done->get_error_message() : '';
	}
	/* translators: %s: number of files. */
	settings()->finish( 'aside', sprintf( _n( '%s file is back in the library.', '%s files are back in the library.', $count, 'openplug-media' ), number_format_i18n( $count ) ) . $bad, '' === $bad ? 'success' : 'warning' );
}

/**
 * Deletes for good the files set aside.
 */
function handle_delete() {
	settings()->verify( 'openplug_media_delete' );
	$count = 0;
	foreach ( sent_files() ? sent_files() : aside() as $id ) {
		$name = names_for_history( array( $id ) );
		if ( is_aside( $id ) && current_user_can( 'delete_post', $id ) && wp_delete_attachment( $id, true ) ) {
			++$count;
			History::way( '', array(), array(), $name );
		}
	}
	/* translators: %s: number of files. */
	settings()->finish( 'aside', sprintf( _n( '%s file deleted for good.', '%s files deleted for good.', $count, 'openplug-media' ), number_format_i18n( $count ) ) );
}

/**
 * Brings the folders of another plugin.
 */
function handle_import() {
	settings()->verify( 'openplug_media_import' );
	$done = import_folders( isset( $_POST['from'] ) ? sanitize_key( $_POST['from'] ) : '' );
	if ( is_wp_error( $done ) ) {
		settings()->finish( 'settings', $done->get_error_message(), 'error' );
	}
	/* translators: 1: number of folders, 2: number of files. */
	settings()->finish( 'settings', sprintf( __( 'Folders: %1$s. Files put in them: %2$s. The other plugin\'s are still there: turn it off when you have checked.', 'openplug-media' ), number_format_i18n( $done['folders'] ), number_format_i18n( $done['files'] ) ) );
}

/**
 * Cleans the SVGs that were in the library before us.
 */
function handle_clean() {
	settings()->verify( 'openplug_media_clean' );
	$done = clean_library();
	$done['cleaned'] && History::way();
	/* translators: %s: number of files. */
	$text = sprintf( _n( '%s SVG cleaned.', '%s SVGs cleaned.', $done['cleaned'], 'openplug-media' ), number_format_i18n( $done['cleaned'] ) );
	if ( $done['bad'] ) {
		/* translators: %s: names of files. */
		$text .= ' ' . sprintf( __( 'These can\'t be cleaned, so open them only if you know who made them: %s.', 'openplug-media' ), implode( ', ', array_map( 'get_the_title', $done['bad'] ) ) );
	}
	settings()->finish( '', $text, $done['bad'] ? 'warning' : 'success' );
}

/**
 * Cleans them. The files of before are kept, as when one is replaced.
 *
 * @return array cleaned, bad (files).
 */
function clean_library() {
	$bad   = array();
	$count = 0;
	foreach ( unclean_svgs() as $id ) {
		if ( get_post_meta( $id, CLEANED, true ) ) {
			continue; // Just done, with its translation.
		}
		$file = (string) get_attached_file( $id, true );
		$new  = is_file( $file ) && filesize( $file ) <= 5 * MB_IN_BYTES ? clean_svg( (string) file_get_contents( $file ) ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions -- A file of this server.
		$copy = null === $new ? null : keep_copy( $id, 'replaced' );
		if ( null === $copy || is_wp_error( $copy ) || strlen( $new ) !== file_put_contents( $file, $new ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			$bad[] = $id;
			continue;
		}
		save_kept( $id, array_merge( kept( $id ), array( $copy ) ) );
		foreach ( array_merge( array( $id ), twins( $id ) ) as $one ) {
			update_post_meta( $one, CLEANED, time() );
			update_post_meta( $one, CHANGED, time() );
		}
		tell_all( $id );
		++$count;
	}
	return array(
		'cleaned' => $count,
		'bad'     => $bad,
	);
}

/**
 * Names of files, as the history wants them.
 *
 * @param int[] $ids Files.
 * @return string[]
 */
function names_for_history( array $ids ) {
	$names = array();
	foreach ( $ids as $id ) {
		$names[ 'file-' . $id ] = get_the_title( $id );
	}
	return $names;
}
