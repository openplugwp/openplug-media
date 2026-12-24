<?php
/**
 * One file: its folder, where it is used, and the page that replaces it.
 *
 * @package OpenPlug\Media
 */

namespace OpenPlug\Media;

defined( 'ABSPATH' ) || exit;

const REPLACE_PAGE = 'openplug-media-replace';

add_filter( 'attachment_fields_to_edit', __NAMESPACE__ . '\\add_fields', 20, 2 );
add_filter( 'attachment_fields_to_save', __NAMESPACE__ . '\\save_fields', 10, 2 );
add_filter( 'media_row_actions', __NAMESPACE__ . '\\add_row_action', 10, 2 );
add_action( 'admin_menu', __NAMESPACE__ . '\\add_replace_page' );
add_action( 'admin_head', __NAMESPACE__ . '\\hide_replace_page' );
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_replace' );

/**
 * Address of the page that replaces a file.
 *
 * @param int   $id   File.
 * @param array $more Other arguments.
 * @return string
 */
function replace_url( $id, array $more = array() ) {
	return add_query_arg(
		array(
			'page' => REPLACE_PAGE,
			'file' => $id,
		) + $more,
		admin_url( 'upload.php' )
	);
}

/**
 * Whether who is signed in may replace a file.
 *
 * @param int $id File.
 * @return bool
 */
function may_replace( $id ) {
	return current_user_can( 'upload_files' ) && 'attachment' === get_post_type( $id ) && current_user_can( 'edit_post', $id );
}

/**
 * Adds our lines to the details of a file.
 *
 * @param array    $fields Fields.
 * @param \WP_Post $post   File.
 * @return array
 */
function add_fields( $fields, $post ) {
	$id = $post->ID;
	if ( settings()->get( 'folders' ) && current_user_can( 'edit_post', $id ) ) {
		$chosen = folder_of( $id );
		ob_start();
		echo '<select name="attachments[' . (int) $id . '][openplug_folder]" id="attachments-' . (int) $id . '-openplug_folder"><option value="0">' . esc_html__( 'No folder', 'openplug-media' ) . '</option>';
		print_options( $chosen );
		echo '</select>';
		$fields['openplug_folder'] = array(
			'label' => __( 'Folder', 'openplug-media' ),
			'input' => 'html',
			'html'  => ob_get_clean(),
		);
	}
	if ( may_replace( $id ) ) {
		$fields['openplug_replace'] = array(
			'label' => __( 'File', 'openplug-media' ),
			'input' => 'html',
			'html'  => '<a class="button button-small" href="' . esc_url( replace_url( $id ) ) . '">' . esc_html__( 'Replace the file', 'openplug-media' ) . '</a>',
			'helps' => __( 'The address stays the same.', 'openplug-media' ),
		);
	}
	$scan = get_option( SCAN );
	if ( is_array( $scan ) && $id <= $scan['last'] ) {
		$fields['openplug_uses'] = array(
			'label' => __( 'Used in', 'openplug-media' ),
			'input' => 'html',
			'html'  => uses_html( $id, $scan['time'] ),
		);
	}
	return $fields;
}

/**
 * The places where a file is used.
 *
 * @param int $id   File.
 * @param int $time When we looked.
 * @return string
 */
function uses_html( $id, $time ) {
	$places = places_of( $id );
	$html   = $places ? '' : esc_html__( 'Nowhere we looked.', 'openplug-media' );
	foreach ( $places as $place ) {
		$name  = esc_html( $place['name'] );
		$name  = '' !== $place['url'] ? '<a href="' . esc_url( $place['url'] ) . '" target="_blank">' . $name . '<span class="screen-reader-text"> ' . esc_html__( '(in a new tab)', 'openplug-media' ) . '</span></a>' : $name;
		$html .= '<li>' . $name . ( $place['sure'] ? '' : ' ' . esc_html__( '(maybe)', 'openplug-media' ) ) . '</li>';
	}
	/* translators: %s: how long ago, such as 2 hours. */
	return ( $places ? '<ul class="openplug-media-uses">' . $html . '</ul>' : $html . ' ' ) . '<span class="description">' . esc_html( sprintf( __( 'We looked %s ago.', 'openplug-media' ), human_time_diff( $time ) ) ) . '</span>';
}

/**
 * Saves the folder chosen in the details. WordPress has checked who asks.
 *
 * @param array $post Post.
 * @param array $sent What was sent.
 * @return array
 */
function save_fields( $post, $sent ) {
	if ( isset( $sent['openplug_folder'] ) && settings()->get( 'folders' ) && absint( $sent['openplug_folder'] ) !== folder_of( $post['ID'] ) ) {
		put_in( array( $post['ID'] ), absint( $sent['openplug_folder'] ) );
	}
	return $post;
}

/**
 * Adds our action under each file of the list.
 *
 * @param string[] $actions Actions.
 * @param \WP_Post $post    File.
 * @return string[]
 */
function add_row_action( $actions, $post ) {
	if ( may_replace( $post->ID ) && 'trash' !== $post->post_status ) {
		$actions['openplug_replace'] = '<a href="' . esc_url( replace_url( $post->ID ) ) . '">' . esc_html__( 'Replace the file', 'openplug-media' ) . '</a>';
	}
	if ( is_aside( $post->ID ) ) { // "Restore" of WordPress would bring back a name without its files.
		unset( $actions['untrash'] );
	}
	return $actions;
}

/**
 * Adds the page that replaces a file.
 */
function add_replace_page() {
	add_submenu_page( 'upload.php', __( 'Replace the file', 'openplug-media' ), __( 'Replace the file', 'openplug-media' ), 'upload_files', REPLACE_PAGE, __NAMESPACE__ . '\\render_replace' );
}

/**
 * Takes it out of the menu: it is opened from a file.
 */
function hide_replace_page() {
	remove_submenu_page( 'upload.php', REPLACE_PAGE );
}

/**
 * Loads its script and its style.
 *
 * @param string $screen Page.
 */
function enqueue_replace( $screen ) {
	if ( 'media_page_' . REPLACE_PAGE === $screen ) {
		wp_enqueue_style( 'openplug-media', plugins_url( 'assets/media.css', __DIR__ ), array(), VERSION );
		wp_enqueue_script( 'openplug-media-replace', plugins_url( 'assets/replace.js', __DIR__ ), array(), VERSION, true );
	}
}

/**
 * Prints the page.
 */
function render_replace() {
	// phpcs:disable WordPress.Security.NonceVerification -- Only chooses what to show.
	$id   = isset( $_GET['file'] ) ? absint( $_GET['file'] ) : 0;
	$done = isset( $_GET['done'] ) ? sanitize_key( $_GET['done'] ) : '';
	// phpcs:enable
	echo '<div class="wrap openplug-media-replace"><h1>' . esc_html__( 'Replace the file', 'openplug-media' ) . '</h1>';
	if ( ! $id || ! may_replace( $id ) || 'trash' === get_post_status( $id ) ) {
		echo '<p>' . esc_html__( 'This file is no longer in the library, or your role may not change it.', 'openplug-media' ) . ' <a href="' . esc_url( admin_url( 'upload.php' ) ) . '">' . esc_html__( 'Go to the library', 'openplug-media' ) . '</a></p></div>';
		return;
	}
	$error = get_transient( 'openplug_media_error_' . get_current_user_id() );
	if ( is_string( $error ) ) {
		delete_transient( 'openplug_media_error_' . get_current_user_id() );
		echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
	} elseif ( 'replaced' === $done || 'back' === $done ) {
		echo '<div class="notice notice-success"><p>' . esc_html( 'back' === $done ? __( 'The old file is back.', 'openplug-media' ) : __( 'Replaced. Every page that uses it shows the new one.', 'openplug-media' ) ) . '</p></div>';
	}
	$file  = (string) get_attached_file( $id, true );
	$mime  = (string) get_post_mime_type( $id );
	$meta  = wp_get_attachment_metadata( $id );
	$url   = (string) wp_get_attachment_url( $id );
	$sign  = sign_of( $id );
	$facts = array_filter(
		array(
			kind_name( $mime, $file ),
			/* translators: 1: width, 2: height, in pixels. */
			! empty( $meta['width'] ) && ! empty( $meta['height'] ) ? sprintf( __( '%1$s × %2$s pixels', 'openplug-media' ), number_format_i18n( $meta['width'] ), number_format_i18n( $meta['height'] ) ) : '',
			is_file( $file ) ? size_format( filesize( $file ) ) : '',
		)
	);
	$pictures = pictures();
	$accept   = isset( $pictures[ $mime ] ) ? array_keys( $pictures ) : array( $mime, '.' . pathinfo( $file, PATHINFO_EXTENSION ) );
	$kept     = kept( $id );
	$last     = end( $kept );
	echo '<div class="openplug-media-two"><section class="card"><h2>' . esc_html__( 'Now', 'openplug-media' ) . '</h2>';
	if ( wp_attachment_is_image( $id ) || 'image/svg+xml' === $mime ) {
		echo '<img src="' . esc_url( '' === $sign ? $url : add_query_arg( 'v', $sign, $url ) ) . '" alt="">';
	} else {
		echo wp_get_attachment_image( $id, 'medium', true, array( 'alt' => '' ) );
	}
	echo '<p><strong>' . esc_html( get_the_title( $id ) ) . '</strong><br>' . esc_html( implode( ', ', $facts ) ) . '<br><a href="' . esc_url( $url ) . '" target="_blank">' . esc_html( wp_basename( $url ) ) . '<span class="screen-reader-text"> ' . esc_html__( '(in a new tab)', 'openplug-media' ) . '</span></a></p></section>';
	echo '<section class="card"><h2>' . esc_html__( 'The new one', 'openplug-media' ) . '</h2><form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-openplug-replace><input type="hidden" name="action" value="openplug_media_replace"><input type="hidden" name="file" value="' . (int) $id . '">';
	wp_nonce_field( 'openplug_media_replace_' . $id );
	echo '<p class="openplug-media-drop"><label for="openplug-new">' . esc_html__( 'Choose a file, or drop it here', 'openplug-media' ) . '</label><input type="file" id="openplug-new" name="new" required accept="' . esc_attr( implode( ',', $accept ) ) . '"></p><p data-openplug-preview hidden><img alt=""><span></span></p>';
	/* translators: %s: size, such as 64 MB. */
	echo '<p class="description">' . esc_html( isset( $pictures[ $mime ] ) ? __( 'Any picture: if it is of another kind, it is turned into the one of now. With a transparent background and JPEG, the background becomes plain.', 'openplug-media' ) : __( 'Of the same kind as the one of now, or its address would change.', 'openplug-media' ) ) . ' ' . esc_html( sprintf( __( 'Up to %s.', 'openplug-media' ), size_format( wp_max_upload_size() ) ) ) . '</p><ul class="ul-disc"><li>' . esc_html__( 'All its addresses stay the same, those of the smaller sizes too.', 'openplug-media' ) . '</li><li>' . esc_html__( 'Title, alternative text and folder stay the same: check that they still suit it.', 'openplug-media' ) . '</li><li>' . esc_html( keep_words() ) . '</li></ul>';
	echo '<p><button type="submit" class="button button-primary" data-busy="' . esc_attr__( 'Replacing…', 'openplug-media' ) . '">' . esc_html__( 'Replace', 'openplug-media' ) . '</button> <a class="button" href="' . esc_url( (string) get_edit_post_link( $id, 'raw' ) ) . '">' . esc_html__( 'Back to the file', 'openplug-media' ) . '</a></p></form></section></div>';
	if ( $last && 'replaced' === $last['kind'] ) {
		/* translators: %s: date. */
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="card"><h2>' . esc_html__( 'The one of before', 'openplug-media' ) . '</h2><p>' . esc_html( sprintf( __( 'Replaced on %s.', 'openplug-media' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last['time'] ) ) ) . '</p><input type="hidden" name="action" value="openplug_media_back"><input type="hidden" name="file" value="' . (int) $id . '">';
		wp_nonce_field( 'openplug_media_back_' . $id );
		echo '<button type="submit" class="button">' . esc_html__( 'Put it back', 'openplug-media' ) . '</button></form>';
	}
	if ( '' !== $done ) { // The browser of who replaced it still remembers the old one.
		echo '<script type="application/json" id="openplug-media-fresh">' . wp_json_encode( addresses_of( $id ), JSON_HEX_TAG ) . '</script>';
	}
	echo '</div>';
}

/**
 * How long an old file is kept, in words.
 *
 * @return string
 */
function keep_words() {
	$days = (int) settings()->get( 'keep' );
	/* translators: %s: number of days. */
	return $days ? sprintf( __( 'The old one is kept for %s days, and you can put it back.', 'openplug-media' ), number_format_i18n( $days ) ) : __( 'The old one is kept, and you can put it back.', 'openplug-media' );
}
