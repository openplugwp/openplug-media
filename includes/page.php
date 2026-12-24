<?php
/**
 * The page of the plugin: files nobody uses, files set aside, and the settings.
 *
 * @package OpenPlug\Media
 */

namespace OpenPlug\Media;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_page' );

/**
 * Loads the scripts and the style of our page.
 */
function enqueue_page() {
	if ( settings()->is_here() ) {
		wp_enqueue_style( 'openplug-media', plugins_url( 'assets/media.css', __DIR__ ), array(), VERSION );
		wp_enqueue_script( 'openplug-media-progress', plugins_url( 'includes/progress.js', __DIR__ ), array(), VERSION, true );
		wp_enqueue_script( 'openplug-media-ticks', plugins_url( 'assets/ticks.js', __DIR__ ), array(), VERSION, true );
	}
}

/**
 * Describes the page.
 *
 * @return array
 */
function settings_page() {
	return array(
		'name'     => 'OPMedia',
		'title'    => __( 'Media', 'openplug-media' ),
		'menu'     => __( 'Media', 'openplug-media' ),
		'intro'    => esc_html__( 'Folders for the library, files replaced without changing their address, and what nobody uses any more.', 'openplug-media' ),
		'overview' => __NAMESPACE__ . '\\overview',
		'tabs'     => array(
			'unused'   => array(
				'title'  => __( 'Unused files', 'openplug-media' ),
				'render' => __NAMESPACE__ . '\\render_unused',
			),
			'aside'    => array(
				'title'  => __( 'Set aside', 'openplug-media' ),
				'render' => __NAMESPACE__ . '\\render_aside',
			),
			'settings' => array(
				'title'    => __( 'Settings', 'openplug-media' ),
				'before'   => __NAMESPACE__ . '\\render_import',
				'sections' => array(
					array(
						'title'  => __( 'Folders', 'openplug-media' ),
						'text'   => __( 'Beside the library and in the window that chooses a picture. The addresses of the files never change.', 'openplug-media' ),
						'fields' => array(
							'folders' => array(
								'type'  => 'checkbox',
								'label' => __( 'Folders in the library', 'openplug-media' ),
								'text'  => __( 'Show the folders', 'openplug-media' ),
								'help'  => __( 'If you turn them off they are not lost: turn them on again and they are back.', 'openplug-media' ),
							),
						),
					),
					array(
						'title'  => __( 'SVG files', 'openplug-media' ),
						'text'   => __( 'Logos and icons that stay sharp at any size. WordPress refuses them, because they can hold scripts: here each one is rewritten with only its drawing before it enters.', 'openplug-media' ),
						'fields' => array(
							'svg'       => array(
								'type'  => 'checkbox',
								'label' => __( 'Upload of SVG files', 'openplug-media' ),
								'text'  => __( 'Accept SVG files, and clean them', 'openplug-media' ),
							),
							'svg_roles' => array(
								'type'    => 'checks',
								'label'   => __( 'Who can upload SVG files', 'openplug-media' ),
								'options' => uploaders(),
								'when'    => array( 'svg' => array( 1 ) ),
							),
						),
					),
					array(
						'title'  => __( 'Old files', 'openplug-media' ),
						'text'   => __( 'Those you replaced, and those you set aside. They take room on the server, and can come back.', 'openplug-media' ),
						'fields' => array(
							'keep' => array(
								'type'    => 'radio',
								'label'   => __( 'How long they are kept', 'openplug-media' ),
								'options' => array(
									'7'  => __( '7 days', 'openplug-media' ),
									'30' => __( '30 days', 'openplug-media' ),
									'90' => __( '90 days', 'openplug-media' ),
									'0'  => array( __( 'Until you delete them', 'openplug-media' ), __( 'You do it in Set aside. Replaced ones go away with their file.', 'openplug-media' ) ),
								),
							),
						),
					),
				),
			),
		),
	);
}

/**
 * The roles that can upload files.
 *
 * @return string[]
 */
function uploaders() {
	$roles = array();
	foreach ( wp_roles()->roles as $name => $role ) {
		if ( ! empty( $role['capabilities']['upload_files'] ) ) {
			$roles[ $name ] = translate_user_role( $role['name'] );
		}
	}
	return $roles;
}

/**
 * How things are, for Home and for our page.
 *
 * @return array
 */
function overview() {
	$scan = get_option( SCAN );
	$todo = array();
	$svgs = settings()->get( 'svg' ) ? count( unclean_svgs() ) : 0;
	if ( $svgs ) {
		$todo[] = array(
			'state'  => 'warning',
			/* translators: %s: number of files. */
			'title'  => sprintf( _n( '%s SVG was never cleaned', '%s SVGs were never cleaned', $svgs, 'openplug-media' ), number_format_i18n( $svgs ) ),
			'text'   => __( 'They were in the library before. A script inside them would run for who opens them.', 'openplug-media' ),
			'url'    => settings()->url( 'unused' ) . '#openplug-svg',
			'button' => __( 'See how', 'openplug-media' ),
		);
	}
	if ( job() ) {
		return array(
			'state' => 'good',
			'title' => __( 'Looking for unused files', 'openplug-media' ),
			'text'  => __( 'Nothing is being changed.', 'openplug-media' ),
			'todo'  => $todo,
		);
	}
	if ( ! is_array( $scan ) ) {
		return array(
			'state' => $todo ? 'warning' : 'good',
			'title' => __( 'Ready to use', 'openplug-media' ),
			'text'  => __( 'Folders are in the library. To replace a file, open its details.', 'openplug-media' ),
			'todo'  => $todo,
		);
	}
	$count = count_found();
	return array(
		'state'  => $todo ? 'warning' : 'good',
		/* translators: 1: number of files, 2: weight, such as 120 MB. */
		'title'  => $count['unused'] ? sprintf( _n( '%1$s file nobody uses: %2$s', '%1$s files nobody uses: %2$s', $count['unused'], 'openplug-media' ), number_format_i18n( $count['unused'] ), size_format( $count['bytes'] ) ) : __( 'Every file is used', 'openplug-media' ),
		/* translators: %s: how long ago, such as 2 hours. */
		'text'   => sprintf( __( 'We looked %s ago.', 'openplug-media' ), human_time_diff( $scan['time'] ) ),
		'number' => number_format_i18n( $count['unused'] ),
		'label'  => _n( 'unused file', 'unused files', $count['unused'], 'openplug-media' ),
		'todo'   => $todo,
	);
}

/**
 * Prints the button that starts the search.
 */
function print_search() {
	settings()->open_form( 'openplug_media_search' );
	echo '<button type="submit" class="button' . ( get_option( SCAN ) ? '' : ' button-primary' ) . '">' . esc_html( get_option( SCAN ) ? __( 'Look again', 'openplug-media' ) : __( 'Look for unused files', 'openplug-media' ) ) . '</button></form>';
}

/**
 * Prints the files nobody uses.
 */
function render_unused() {
	$job  = job();
	$scan = get_option( SCAN );
	$now  = overview();
	if ( $job ) {
		$far  = progress( $job );
		$data = array(
			'url'     => admin_url( 'admin-ajax.php' ),
			'action'  => 'openplug_media_step',
			'nonce'   => wp_create_nonce( 'openplug_media_step' ),
			'back'    => settings()->url( 'unused' ),
			'button'  => '#openplug-media-none', // There is none: it starts by itself.
			'stopped' => __( 'The server does not answer. The search goes on in the background: load the page again in a minute.', 'openplug-media' ),
		);
		settings()->open_panel( __( 'Looking for unused files…', 'openplug-media' ), esc_html__( 'Nothing is being changed. You can close this page: it goes on.', 'openplug-media' ) );
		echo '<div class="openplug-body"><div data-openplug-job="' . esc_attr( wp_json_encode( $data ) ) . '"><progress max="100" value="' . (int) $far['progress'] . '"></progress><p role="status">' . esc_html( $far['message'] ) . '</p></div>';
		settings()->open_form( 'openplug_media_stop' );
		echo '<button type="submit" class="button">' . esc_html__( 'Stop looking', 'openplug-media' ) . '</button></form></div>';
		settings()->close_panel();
		return;
	}
	if ( ! is_array( $scan ) && get_transient( 'openplug_media_failed' ) ) {
		settings()->status( 'bad', __( 'The search did not finish', 'openplug-media' ), esc_html( no_answer()->get_error_message() ), array(), __NAMESPACE__ . '\\print_search' );
	} elseif ( ! is_array( $scan ) ) {
		settings()->status( 'off', __( 'Not looked yet', 'openplug-media' ), esc_html__( 'We read pages, fields, page builders, settings, widgets, the theme and the tables of other plugins, and list the files we don\'t find. It changes nothing.', 'openplug-media' ), array(), __NAMESPACE__ . '\\print_search' );
	} else {
		$count = count_found();
		settings()->status( 'good', $now['title'], esc_html( $now['text'] . ' ' . __( 'A file that is used only outside this site, in an email or on another site, is in the list too.', 'openplug-media' ) ), array(), __NAMESPACE__ . '\\print_search' );
	}
	settings()->todo( array_filter( $now['todo'], static function ( $item ) { return false === strpos( $item['url'], '#openplug-svg' ); } ) );
	render_svgs();
	if ( ! is_array( $scan ) || ! ( $count['unused'] + $count['doubtful'] ) ) {
		return;
	}
	// phpcs:disable WordPress.Security.NonceVerification -- Only chooses what to show.
	$which = isset( $_GET['show'] ) && 'doubtful' === $_GET['show'] ? 'doubtful' : 'unused';
	$page  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
	// phpcs:enable
	$which = 'unused' === $which && ! $count['unused'] ? 'doubtful' : $which;
	$old   = time() - $scan['time'] > DAY_IN_SECONDS;
	settings()->open_panel( 'unused' === $which ? __( 'Files nobody uses', 'openplug-media' ) : __( 'Perhaps used', 'openplug-media' ), 'unused' === $which ? esc_html__( 'The heaviest first. Set them aside: they leave the site, and you can put them back.', 'openplug-media' ) : esc_html__( 'We found only their number, in a place where it may mean something else.', 'openplug-media' ) );
	echo '<div class="openplug-body"><ul class="openplug-pills"><li><a href="' . esc_url( settings()->url( 'unused' ) ) . '"' . ( 'unused' === $which ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'Not used', 'openplug-media' ) . ' <span>' . esc_html( number_format_i18n( $count['unused'] ) ) . '</span></a></li><li><a href="' . esc_url( settings()->url( 'unused', array( 'show' => 'doubtful' ) ) ) . '"' . ( 'doubtful' === $which ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'Perhaps used', 'openplug-media' ) . ' <span>' . esc_html( number_format_i18n( $count['doubtful'] ) ) . '</span></a></li></ul>';
	if ( $old ) {
		echo '<div class="notice notice-info inline"><p>' . esc_html__( 'This list is older than a day. Look again before setting something aside.', 'openplug-media' ) . '</p></div>';
	}
	settings()->open_form( 'openplug_media_aside' );
	echo '<input type="hidden" name="show" value="' . esc_attr( $which ) . '">';
	print_files(
		array_map(
			static function ( $row ) {
				return array( (int) $row->media, $row->bytes ? size_format( $row->bytes ) : '' );
			},
			found_files( $which, $page )
		),
		'doubtful' === $which
	);
	if ( ! $old ) {
		$days = (int) settings()->get( 'keep' );
		/* translators: %s: number of days. */
		echo '<p><button type="submit" class="button button-primary" data-openplug-confirm="' . esc_attr( __( 'The files ticked leave the library and their addresses stop opening. If something is missing on the site, you put them back from Set aside.', 'openplug-media' ) . ' ' . ( $days ? sprintf( __( 'After %s days they are deleted for good.', 'openplug-media' ), number_format_i18n( $days ) ) : '' ) ) . '" data-openplug-yes="' . esc_attr__( 'Set aside', 'openplug-media' ) . '">' . esc_html__( 'Set aside the files ticked', 'openplug-media' ) . '</button></p>';
	}
	echo '</form>' . wp_kses_post( (string) paginate_links(
		array(
			'base'    => add_query_arg( 'paged', '%#%', settings()->url( 'unused', 'doubtful' === $which ? array( 'show' => 'doubtful' ) : array() ) ),
			'format'  => '',
			'current' => $page,
			'total'   => (int) ceil( $count[ $which ] / 50 ),
		)
	) ) . '</div>';
	settings()->close_panel();
}

/**
 * Prints files with a tick each.
 *
 * @param array[] $files  Each with its ID and a line about it.
 * @param bool    $places Whether to say where they may be used.
 */
function print_files( array $files, $places = false ) {
	_prime_post_caches( array_column( $files, 0 ), false, true );
	echo '<p><label><input type="checkbox" data-openplug-ticks> ' . esc_html__( 'All those on this page', 'openplug-media' ) . '</label></p><ul class="openplug-media-files">';
	foreach ( $files as $file ) {
		list( $id, $line ) = $file;
		$post              = get_post( $id );
		$link              = 'trash' === $post->post_status ? '' : (string) get_edit_post_link( $id, 'raw' );
		$parent            = $post->post_parent ? get_the_title( $post->post_parent ) : '';
		echo '<li><label><input type="checkbox" name="files[]" value="' . (int) $id . '">' . ( 'trash' === $post->post_status ? '<span class="openplug-media-blank dashicons dashicons-media-default" aria-hidden="true"></span>' : wp_get_attachment_image( $id, 'thumbnail', true, array( 'alt' => '', 'loading' => 'lazy' ) ) ) . '<strong>' . esc_html( get_the_title( $id ) ) . '</strong></label><p>';
		echo esc_html( implode( ', ', array_filter( array( $line, get_the_date( '', $post ) ) ) ) );
		if ( '' !== $parent ) {
			/* translators: %s: title of a page. */
			echo '<br>' . esc_html( sprintf( __( 'Uploaded from “%s”', 'openplug-media' ), $parent ) );
		}
		foreach ( $places ? places_of( $id, 3 ) : array() as $place ) {
			echo '<br>' . ( '' !== $place['url'] ? '<a href="' . esc_url( $place['url'] ) . '">' . esc_html( $place['name'] ) . '</a>' : esc_html( $place['name'] ) );
		}
		echo '' !== $link ? '<br><a href="' . esc_url( $link ) . '">' . esc_html__( 'Details', 'openplug-media' ) . '<span class="screen-reader-text"> ' . esc_html( get_the_title( $id ) ) . '</span></a>' : '';
		echo '</p></li>';
	}
	echo '</ul>';
}

/**
 * Prints what to do with the SVGs that were never cleaned.
 */
function render_svgs() {
	$ids = settings()->get( 'svg' ) ? unclean_svgs() : array();
	if ( ! $ids ) {
		return;
	}
	settings()->open_panel( __( 'SVGs never cleaned', 'openplug-media' ), esc_html__( 'Each is rewritten with only its drawing, at the same address. The one of before is kept, as when you replace a file.', 'openplug-media' ), false, 'openplug-svg' );
	echo '<div class="openplug-body"><p>' . esc_html( implode( ', ', array_map( 'get_the_title', array_slice( $ids, 0, 20 ) ) ) ) . ( count( $ids ) > 20 ? '…' : '' ) . '</p>';
	settings()->open_form( 'openplug_media_clean' );
	echo '<button type="submit" class="button">' . esc_html__( 'Clean them', 'openplug-media' ) . '</button></form></div>';
	settings()->close_panel();
}

/**
 * Prints the files set aside.
 */
function render_aside() {
	$ids = aside();
	if ( ! $ids ) {
		settings()->nothing( __( 'Nothing set aside', 'openplug-media' ), __( 'The files you take away from the site wait here before they are deleted for good.', 'openplug-media' ), settings()->url( 'unused' ), __( 'See the unused files', 'openplug-media' ) );
		return;
	}
	$days = (int) settings()->get( 'keep' );
	settings()->open_panel( __( 'Files set aside', 'openplug-media' ), esc_html__( 'They are not on the site any more. Is something missing on a page? Put it back.', 'openplug-media' ) );
	echo '<div class="openplug-body">';
	settings()->open_form( 'openplug_media_return' );
	$files = array();
	foreach ( $ids as $id ) {
		$kept    = kept( $id );
		$last    = end( $kept );
		$files[] = array(
			$id,
			$days && $last
				/* translators: %s: date. */
				? sprintf( __( 'Deleted for good after %s', 'openplug-media' ), wp_date( get_option( 'date_format' ), $last['time'] + $days * DAY_IN_SECONDS ) )
				: '',
		);
	}
	print_files( $files );
	echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Put back the files ticked', 'openplug-media' ) . '</button></p></form>';
	settings()->open_form( 'openplug_media_delete' );
	echo '<button type="submit" class="button" data-openplug-confirm="' . esc_attr__( 'All the files on this page are deleted from the server. They can\'t come back.', 'openplug-media' ) . '" data-openplug-yes="' . esc_attr__( 'Delete for good', 'openplug-media' ) . '">' . esc_html__( 'Delete all for good', 'openplug-media' ) . '</button></form></div>';
	settings()->close_panel();
}

/**
 * Prints the folders that can be brought from another plugin.
 */
function render_import() {
	$from = settings()->get( 'folders' ) ? importable() : array();
	if ( ! $from ) {
		return;
	}
	settings()->open_panel( __( 'Folders of another plugin', 'openplug-media' ), esc_html__( 'Bring them here with their files. The other plugin\'s stay as they are.', 'openplug-media' ) );
	echo '<div class="openplug-body">';
	foreach ( $from as $key => $plugin ) {
		settings()->open_form( 'openplug_media_import' );
		/* translators: 1: name of a plugin, 2: number of folders. */
		echo '<input type="hidden" name="from" value="' . esc_attr( $key ) . '"><p>' . esc_html( sprintf( _n( '%1$s: %2$s folder', '%1$s: %2$s folders', $plugin['count'], 'openplug-media' ), $plugin['name'], number_format_i18n( $plugin['count'] ) ) ) . ' <button type="submit" class="button">' . esc_html__( 'Bring them', 'openplug-media' ) . '<span class="screen-reader-text"> ' . esc_html( $plugin['name'] ) . '</span></button></p></form>';
	}
	echo '</div>';
	settings()->close_panel();
}
