<?php
/**
 * What comes here from other plugins. The page that does it is in move.php.
 *
 * @package OpenPlug\Media
 */

namespace OpenPlug\Media;

defined( 'ABSPATH' ) || exit;

/**
 * Folders of the library made with other plugins, and those that do one of the other jobs.
 *
 * @return array[] See sdk/INTERFACE.md.
 */
function moves() {
	$files   = array(
		'filebird'   => array( 'filebird/filebird.php', 'filebird-pro/filebird.php' ),
		'catfolders' => array( 'catfolders/catfolders.php', 'catfolders-pro/catfolders.php' ),
		'real-media' => array( 'real-media-library-lite/index.php', 'real-media-library/index.php' ),
		'folders'    => array( 'folders/folders.php', 'folders-pro/folders.php' ),
		'happyfiles' => array( 'happyfiles/happyfiles.php', 'happyfiles-pro/happyfiles-pro.php' ),
		'wpmf'       => array( 'wp-media-folder/wp-media-folder.php' ),
		'enhanced'   => array( 'enhanced-media-library/enhanced-media-library.php' ),
	);
	$brought = (array) settings()->get( '_brought' );
	$moves   = array();
	foreach ( importable() as $id => $plugin ) {
		$moves[ $id ] = array(
			'name'  => $plugin['name'],
			'files' => $files[ $id ],
			/* translators: %s: number of folders. */
			'what'  => sprintf( _n( '%s folder of the library, with its files', '%s folders of the library, with their files', $plugin['count'], 'openplug-media' ), number_format_i18n( $plugin['count'] ) ),
			'left'  => in_array( $id, $brought, true ) ? 0 : 1,
			'said'  => __( 'A file that is already in a folder here stays there. A file in more than one folder goes in one.', 'openplug-media' ),
			'url'   => admin_url( 'upload.php' ),
			'copy'  => static function () use ( $id ) {
				$done = import_folders( $id );
				is_wp_error( $done ) || settings()->update( array( '_brought' => array_values( array_unique( array_merge( (array) settings()->get( '_brought' ), array( $id ) ) ) ) ) );
				return is_wp_error( $done ) ? $done : true;
			},
		);
	}
	return $moves + Move::same(
		array(
			'Enable Media Replace' => array( 'enable-media-replace/enable-media-replace.php' ),
			'Safe SVG'             => array( 'safe-svg/safe-svg.php' ),
			'SVG Support'          => array( 'svg-support/svg-support.php' ),
		),
		__( 'There is nothing to copy. For SVG files, turn them on in the settings of OPMedia first.', 'openplug-media' )
	);
}
