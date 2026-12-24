<?php
/**
 * The search for files nobody uses. A few seconds at a time, going on from where it was. It changes nothing.
 *
 * @package OpenPlug\Media
 */

namespace OpenPlug\Media;

defined( 'ABSPATH' ) || exit;

add_action( GO_ON, __NAMESPACE__ . '\\go_on' );

/**
 * The search in progress.
 *
 * @return array Empty when there is none.
 */
function job() {
	$job = get_option( JOB );
	return is_array( $job ) ? $job : array();
}

/**
 * Starts a search.
 *
 * @return bool Whether it started: not when one is going on.
 */
function start_search() {
	global $wpdb;
	if ( job() ) {
		return false;
	}
	make_table();
	delete_option( SCAN );
	delete_transient( 'openplug_media_failed' );
	$wpdb->query( 'DELETE FROM ' . uses_table() ); // phpcs:ignore WordPress.DB -- Our table.
	require_once ABSPATH . 'wp-admin/includes/file.php';
	update_option(
		JOB,
		array(
			'id'      => wp_generate_password( 12, false ),
			'time'    => time(),
			'most'    => (int) $wpdb->get_var( "SELECT MAX( ID ) FROM {$wpdb->posts} WHERE post_type = 'attachment'" ), // phpcs:ignore WordPress.DB
			'sources' => array_keys( sources() ),
			'source'  => 0,
			'last'    => 0,
			'touched' => time(),
		),
		false
	);
	if ( ! wp_next_scheduled( GO_ON ) ) {
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, GO_ON );
	}
	return true;
}

/**
 * Stops the search.
 */
function stop() {
	delete_option( JOB );
	wp_clear_scheduled_hook( GO_ON );
}

/**
 * Goes on in the background, when nobody has the page open.
 */
function go_on() {
	$job = job();
	if ( ! $job ) {
		return;
	}
	wp_schedule_single_event( time() + MINUTE_IN_SECONDS, GO_ON ); // Before working: if the server stops us, the next one starts.
	if ( time() - $job['touched'] >= 30 ) {
		step( 20 );
	}
	if ( ! job() ) {
		wp_clear_scheduled_hook( GO_ON );
	}
}

/**
 * Works for some seconds.
 *
 * @param int $seconds How long.
 * @return array The search, or empty when it is over.
 */
function step( $seconds = 8 ) {
	global $wpdb;
	$lock = substr( md5( $wpdb->prefix . DB_NAME ), 0, 16 ) . '_openplug_media';
	if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ) ) { // phpcs:ignore WordPress.DB
		return job();
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	wp_cache_delete( JOB, 'options' );
	$job     = job();
	$end     = microtime( true ) + $seconds;
	$sources = $job ? sources() : array();
	try {
		while ( $job && microtime( true ) < $end ) {
			$count = count( $job['sources'] );
			if ( $job['source'] < $count ) {
				$name = $job['sources'][ $job['source'] ];
				$last = isset( $sources[ $name ] ) ? call_user_func( $sources[ $name ], $job['last'] ) : null;
			} else {
				$last = note_unused( $job['last'], $job['most'] );
			}
			$over = null === $last && $job['source'] >= $count;
			if ( null === $last ) {
				$job['source']++;
			}
			$job['last']    = (int) $last;
			$job['touched'] = time();
			wp_cache_flush_runtime(); // A large site would fill the memory.
			wp_cache_delete( JOB, 'options' );
			$now = job();
			if ( ! $now || $now['id'] !== $job['id'] ) { // Stopped meanwhile.
				$job = array();
			} elseif ( $over ) {
				update_option(
					SCAN,
					array(
						'time' => $job['time'],
						'last' => $job['most'],
						'all'  => count_files()['all'],
					),
					false
				);
				stop();
				$job = array();
			} else {
				// Not update_option(): it would bring back a search stopped in this very moment.
				$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $job ) ), array( 'option_name' => JOB ) ); // phpcs:ignore WordPress.DB
				wp_cache_delete( JOB, 'options' );
			}
		}
	} catch ( \RuntimeException $error ) {
		stop(); // Better no list than one with files that are used.
		set_transient( 'openplug_media_failed', 1, DAY_IN_SECONDS );
		$job = array();
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB
	}
	return $job;
}

/**
 * When the database does not answer.
 *
 * @return \WP_Error
 */
function no_answer() {
	return new \WP_Error( 'openplug_database', __( 'The database did not answer to the end, so a file in use could look unused. Nothing has changed. Try again; if it happens again, ask your hosting.', 'openplug-media' ), array( 'status' => 500 ) );
}

/**
 * How far the search is, in words.
 *
 * @param array $job Search, or empty when it is over.
 * @return array progress (0 to 100), message, done.
 */
function progress( array $job ) {
	if ( ! $job ) {
		return array(
			'progress' => 100,
			'message'  => __( 'Finished.', 'openplug-media' ),
			'done'     => true,
		);
	}
	$names = array(
		'posts'       => __( 'Reading pages and posts.', 'openplug-media' ),
		'postmeta'    => __( 'Reading their fields: page builders, products, galleries.', 'openplug-media' ),
		'terms'       => __( 'Reading categories.', 'openplug-media' ),
		'termmeta'    => __( 'Reading categories.', 'openplug-media' ),
		'comments'    => __( 'Reading comments.', 'openplug-media' ),
		'commentmeta' => __( 'Reading comments.', 'openplug-media' ),
		'options'     => __( 'Reading settings and widgets.', 'openplug-media' ),
		'theme'       => __( 'Reading the files of the theme.', 'openplug-media' ),
		'usermeta'    => __( 'Reading profiles.', 'openplug-media' ),
	);
	$name  = isset( $job['sources'][ $job['source'] ] ) ? $job['sources'][ $job['source'] ] : '';
	return array(
		'progress' => min( 99, (int) ( $job['source'] / ( count( $job['sources'] ) + 1 ) * 100 ) ),
		'message'  => '' === $name ? __( 'Weighing the files nobody uses.', 'openplug-media' ) : ( isset( $names[ $name ] ) ? $names[ $name ] : __( 'Reading the tables of other plugins.', 'openplug-media' ) ),
		'done'     => false,
	);
}

/**
 * Sets aside files of the last search, after looking once more.
 *
 * @param int[] $ids Files.
 * @return array|\WP_Error done (files), kept (file => why).
 */
function set_aside_many( array $ids ) {
	$scan = get_option( SCAN );
	if ( job() || ! is_array( $scan ) || time() - $scan['time'] > DAY_IN_SECONDS ) {
		return new \WP_Error( 'openplug_old', __( 'The search is older than a day, and something may have changed. Look again first. Nothing has changed.', 'openplug-media' ), array( 'status' => 409 ) );
	}
	$found = array_map( 'intval', array_column( found_among( $ids ), 'media' ) );
	$every = $found;
	foreach ( $found as $id ) {
		$every = array_merge( $every, twins( $id ) );
	}
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions -- Some servers forbid it. A shop has many tables.
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	try {
		$used = used_since( $scan['time'], array_unique( $every ) );
	} catch ( \RuntimeException $error ) {
		$used = no_answer();
	}
	if ( is_wp_error( $used ) ) {
		return $used;
	}
	// For a file that was a doubt already, another doubt is no news: who set it aside has looked.
	$doubts = array_diff( $found, array_map( 'intval', array_column( found_among( $found, NOWHERE ), 'media' ) ) );
	$used   = array_keys( array_filter( $used, static function ( $sure, $id ) use ( $doubts ) {
		return $sure || ! in_array( $id, $doubts, true );
	}, ARRAY_FILTER_USE_BOTH ) );
	$done  = array();
	$kept  = array();
	foreach ( array_unique( array_map( 'absint', $ids ) ) as $id ) {
		if ( ! current_user_can( 'delete_post', $id ) ) {
			$kept[ $id ] = __( 'Your role may not delete this file.', 'openplug-media' );
		} elseif ( ! in_array( $id, $found, true ) ) {
			$kept[ $id ] = __( 'It is not among the files nobody uses.', 'openplug-media' );
		} elseif ( array_intersect( array_merge( array( $id ), twins( $id ) ), $used ) ) {
			$kept[ $id ] = __( 'Something uses it now.', 'openplug-media' );
			forget_uses( $id );
		} else {
			$answer = set_aside( $id );
			if ( is_wp_error( $answer ) ) {
				$kept[ $id ] = $answer->get_error_message();
			} else {
				$done[] = $id;
			}
		}
	}
	return array(
		'done' => $done,
		'kept' => $kept,
	);
}

/**
 * Those among some files that the last search did not find anywhere, or only maybe.
 *
 * @param int[]  $ids   Files.
 * @param string $place NOWHERE: only those not found at all.
 * @return object[]
 */
function found_among( array $ids, $place = '' ) {
	global $wpdb;
	$ids = array_filter( array_map( 'absint', $ids ) );
	return $ids ? (array) $wpdb->get_results( 'SELECT media FROM ' . uses_table() . ' WHERE media IN ( ' . implode( ', ', $ids ) . ' ) GROUP BY media HAVING MAX( sure ) = 0' . ( '' === $place ? '' : $wpdb->prepare( ' AND MAX( place = %s ) = 1', $place ) ) ) : array(); // phpcs:ignore WordPress.DB -- Our table, and numbers.
}
