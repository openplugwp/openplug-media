<?php
/**
 * Plugin Name:       OPMedia
 * Description:       Put the media library in folders, replace a file without changing its address, find the files nobody uses, and upload SVGs safely.
 * Version:           1.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            OpenPlugWP
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       openplug-media
 * Update URI:        https://openplugwp.com/plugins/openplug-media/
 *
 * @package OpenPlug\Media
 */

namespace OpenPlug\Media;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.1.0';
const FOLDER  = 'openplug_folder';         // Taxonomy: a folder of the library.
const KEPT    = '_openplug_media_kept';    // On a file: what was put away, the oldest first.
const MORE    = '_openplug_media_more';    // On a file: files we made so that old addresses still open.
const CHANGED = '_openplug_media_changed'; // On a file: when it was replaced.
const CLEANED = '_openplug_media_cleaned'; // On an SVG: we have cleaned it.
const JOB     = 'openplug_media_job';      // The search in progress.
const SCAN    = 'openplug_media_scan';     // The last search: time, last, files, unused, doubtful, bytes.
const GO_ON   = 'openplug_media_go_on';    // Goes on with the search when nobody has the page open.
const TIDY    = 'openplug_media_tidy';     // Deletes what was put away long ago, every day.
const FORM    = 1;                         // Shape of our table.

require_once __DIR__ . '/includes/suite.php';
require_once __DIR__ . '/includes/actions.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/folders.php';
require_once __DIR__ . '/includes/svg.php';
require_once __DIR__ . '/includes/files.php';
require_once __DIR__ . '/includes/uses.php';
require_once __DIR__ . '/includes/job.php';

/**
 * Loads what only the dashboard needs, and who asks for it from outside: see actions.php.
 */
function load_admin() {
	require_once __DIR__ . '/includes/replace.php';
	require_once __DIR__ . '/includes/import.php';
	require_once __DIR__ . '/includes/library.php';
	require_once __DIR__ . '/includes/one.php';
	require_once __DIR__ . '/includes/page.php';
	require_once __DIR__ . '/includes/requests.php';
	require_once __DIR__ . '/includes/abilities.php';
	require_once __DIR__ . '/includes/moves.php';
}
if ( is_admin() ) {
	load_admin();
}

/**
 * Settings of the plugin.
 *
 * @return Settings
 */
function settings() {
	static $settings = null;
	if ( null === $settings ) {
		$settings = new Settings(
			'openplug_media',
			array(
				'folders'   => 1,
				'svg'       => 0,
				'svg_roles' => array( 'administrator' ),
				'keep'      => '30',
			),
			__NAMESPACE__ . '\\settings_page'
		);
	}
	return $settings;
}
settings();

register_deactivation_hook(
	__FILE__,
	static function ( $network ) {
		foreach ( $network && is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 ) as $site ) {
			$site && switch_to_blog( $site );
			wp_clear_scheduled_hook( GO_ON );
			wp_clear_scheduled_hook( TIDY );
			$site && restore_current_blog();
		}
	}
);
