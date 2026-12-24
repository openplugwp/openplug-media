<?php
/**
 * Where the files are used: reading the texts of the site, and finding in them addresses and numbers of files.
 *
 * It must never say that a file is not used when it is: when in doubt, the doubt is written down.
 *
 * @package OpenPlug\Media
 */

namespace OpenPlug\Media;

defined( 'ABSPATH' ) || exit;

const NOWHERE = 'none'; // Instead of a place, for the files nobody uses. The number is their weight.

/**
 * Name of our table.
 *
 * @return string
 */
function uses_table() {
	return $GLOBALS['wpdb']->prefix . 'openplug_media_uses';
}

/**
 * Makes the table, when it is needed.
 */
function make_table() {
	global $wpdb;
	if ( FORM === (int) get_option( 'openplug_media_form' ) ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table = uses_table();
	dbDelta(
		"CREATE TABLE $table (
			media bigint(20) unsigned NOT NULL,
			place varchar(120) NOT NULL,
			sure tinyint(3) unsigned NOT NULL DEFAULT 0,
			bytes bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (media,place),
			KEY place (place,bytes)
		) {$wpdb->get_charset_collate()};"
	);
	update_option( 'openplug_media_form', FORM, false );
}

/**
 * Forgets where a file is used.
 *
 * @param int $id File.
 */
function forget_uses( $id ) {
	if ( get_option( 'openplug_media_form' ) ) {
		$GLOBALS['wpdb']->delete( uses_table(), array( 'media' => $id ) ); // phpcs:ignore WordPress.DB -- Our table.
	}
}

/**
 * What is found in the texts of one place.
 */
final class Finder {

	/**
	 * Addresses, from the folder of the uploads.
	 *
	 * @var bool[]
	 */
	public $paths = array();

	/**
	 * Numbers that are of a file for sure, or may be. By number.
	 *
	 * @var int[]
	 */
	public $ids = array();

	/**
	 * Last pieces of the addresses of links: a file has a page of its own too.
	 *
	 * @var bool[]
	 */
	public $slugs = array();

	/**
	 * Whether a gallery shows all the files uploaded to its page.
	 *
	 * @var bool
	 */
	public $children = false;

	/**
	 * Remembers a number.
	 *
	 * @param mixed $id   Number.
	 * @param bool  $sure Whether it is of a file.
	 */
	private function add( $id, $sure ) {
		$id = (int) $id;
		if ( $id > 0 ) {
			$this->ids[ $id ] = max( isset( $this->ids[ $id ] ) ? $this->ids[ $id ] : 0, $sure ? 1 : 0 );
		}
	}

	/**
	 * Looks for addresses in any text.
	 *
	 * @param string $text Text.
	 */
	public function addresses( $text ) {
		static $folders = null;
		if ( null === $folders ) {
			$folders = implode(
				'|',
				array_map(
					static function ( $name ) {
						return preg_quote( $name, '~' );
					},
					upload_names()
				)
			);
		}
		if ( false === strpos( $text, '.' ) ) {
			return;
		}
		// As texts are written inside other texts: \/ and \\\/, \u00e8.
		$text = (string) preg_replace( '~\\\\+/~', '/', str_replace( '&amp;', '&', $text ) );
		if ( false !== strpos( $text, '\\u' ) ) {
			$text = (string) preg_replace_callback(
				'/(?:\\\\+u[0-9a-f]{4})+/i',
				static function ( $found ) {
					return (string) json_decode( '"' . preg_replace( '/\\\\+u/i', '\\u', $found[0] ) . '"' );
				},
				$text
			);
		}
		if ( false !== strpos( $text, '%' ) ) {
			$text .= ' ' . rawurldecode( $text );
		}
		// After the folder of the uploads; after the name of a site that has only the uploads; or alone, from its year.
		preg_match_all( '~(?:(?<=[/"\'\s(])(?:' . $folders . ')/|\$upload\$/|(?<=//)[\w.:-]+/(?=\d{4}/\d{2}/)|(?<![\w/.-])/?(?=\d{4}/\d{2}/))([^\s"\'<>()?#\\\\|,;]+\.[a-z0-9]{2,5})(?![a-z0-9])~i', $text, $found );
		foreach ( $found[1] as $path ) {
			$this->paths[ ltrim( $path, '/' ) ] = true;
		}
	}

	/**
	 * Looks in the text of a page.
	 *
	 * @param string $text Text.
	 */
	public function content( $text ) {
		$this->addresses( $text );
		preg_match_all( '/\b(?:wp-image-|attachment_|wp-att-|attachment_id=)(\d+)/', $text, $found );
		foreach ( $found[1] as $id ) {
			$this->add( $id, true );
		}
		preg_match_all( '~\shref=["\'][^"\'?#]*/([^"\'?#/.]+)/?["\'?#]~i', $text, $found );
		foreach ( $found[1] as $slug ) {
			$this->slugs[ sanitize_title( $slug ) ] = true;
		}
		if ( false !== strpos( $text, '<!-- wp:' ) ) {
			preg_match_all( '/<!--\s+wp:([a-z0-9\/_-]+)\s+(\{.*?\})\s+\/?-->/s', $text, $found, PREG_SET_ORDER );
			foreach ( $found as $block ) {
				// In the blocks of files a number is one of a file; in others it may be of a page.
				$this->walk( json_decode( $block[2], true ), preg_match( '/^(?:image|cover|gallery|file|audio|video|media-text)$/', $block[1] ) ? 'image' : 'block' );
			}
		}
		if ( false !== strpos( $text, '[' ) ) {
			preg_match_all( '/\[([a-z][\w-]*)([^\[\]]*)\]/i', $text, $found, PREG_SET_ORDER );
			foreach ( $found as $code ) {
				$has = false;
				foreach ( (array) shortcode_parse_atts( $code[2] ) as $name => $value ) {
					$has = $has || in_array( $name, array( 'ids', 'include' ), true );
					$this->value( $value, (string) $name );
				}
				$this->children = $this->children || ( in_array( $code[1], array( 'gallery', 'playlist' ), true ) && ! $has );
			}
			preg_match_all( '~\[(\w+_raw_(?:html|js))\b[^\]]*\]\s*([A-Za-z0-9+/=]+)\s*\[/\1\]~', $text, $found ); // Page builders keep pieces of code this way.
			foreach ( $found[2] as $code ) {
				$this->addresses( rawurldecode( (string) base64_decode( $code ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Only read.
			}
		}
		$this->children = $this->children || false !== strpos( $text, '[gallery]' );
	}

	/**
	 * Looks in a value: of a field, of a setting.
	 *
	 * @param mixed  $value Value.
	 * @param string $name  Name of the field.
	 */
	public function value( $value, $name ) {
		$value = is_string( $value ) && preg_match( '/^\s*(\d{1,10})\|[a-z_-]+\s*$/i', $value, $found ) ? $found[1] : $value; // 12|full: a file and its size.
		if ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^[\s,;|]*\d[\d\s,;|]*$/D', $value ) ) ) {
			$sure = is_file_name( $name ); // A number alone can be anything.
			foreach ( preg_split( '/\D+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY ) as $id ) {
				$this->add( $id, $sure );
			}
			return;
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return;
		}
		if ( is_serialized( $value ) ) {
			$this->walk( @unserialize( trim( $value ), array( 'allowed_classes' => false ) ), $name ); // phpcs:ignore WordPress.PHP -- Without making any object; a damaged one gives false, and its addresses are found below.
		} elseif ( in_array( $value[0], array( '{', '[' ), true ) ) {
			$this->walk( json_decode( $value, true ), $name );
		} elseif ( preg_match( '/^%(?:5B|7B)/i', $value ) ) { // A list in the address of a shortcode.
			$this->walk( json_decode( urldecode( $value ), true ), $name );
		}
		$this->content( $value );
	}

	/**
	 * Looks in a list, and in those inside it.
	 *
	 * @param mixed  $list  List.
	 * @param string $name  Name of the field.
	 * @param int    $depth How deep it is.
	 */
	private function walk( $list, $name, $depth = 0 ) {
		if ( $depth > 60 || ( ! is_array( $list ) && ! is_object( $list ) ) ) {
			return;
		}
		foreach ( (array) $list as $key => $value ) {
			$here = is_int( $key ) ? $name : trim( str_replace( "\0", ' ', $key ) );
			if ( 'id' === strtolower( $here ) && $name !== $here ) {
				$here = "$name id"; // "image": {"id": 12}.
				if ( is_array( $list ) && isset( $list['url'] ) ) {
					$here = 'image id';
				}
			}
			if ( is_array( $value ) || is_object( $value ) ) {
				$this->walk( $value, $here, $depth + 1 );
			} elseif ( is_int( $value ) || is_string( $value ) ) {
				$this->value( $value, $here );
			}
		}
	}
}

/**
 * Names of the folder of the uploads: on the disk and in the addresses it may have two.
 *
 * @return string[]
 */
function upload_names() {
	$uploads = wp_get_upload_dir();
	return array_values( array_unique( array_filter( array( 'uploads', wp_basename( $uploads['basedir'] ), wp_basename( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) ) ) ) ) );
}

/**
 * The files that some addresses belong to.
 *
 * @param string[] $paths Addresses, from the folder of the uploads.
 * @return int[]
 */
function files_at( array $paths ) {
	global $wpdb;
	$maybe = array();
	foreach ( $paths as $path ) {
		$path = (string) $path;
		// A lighter copy, photo.jpg.webp, is a use of photo.jpg.
		foreach ( array_unique( array( $path, preg_replace( '/(\.[a-z0-9]{2,5})\.(?:webp|avif)$/i', '$1', $path ) ) ) as $one ) {
			$bare = preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $one );
			foreach ( array_unique( array( $one, $bare ) ) as $name ) {
				$maybe[ $name ] = true;
				$maybe[ preg_replace( '/-(?:scaled|rotated)(?=\.[a-z0-9]+$)/i', '', $name ) ] = true;
				$maybe[ preg_replace( '/(?=\.[a-z0-9]+$)/i', '-scaled', $name, 1 ) ]  = true;
				$maybe[ preg_replace( '/(?=\.[a-z0-9]+$)/i', '-rotated', $name, 1 ) ] = true;
				$maybe[ preg_replace( '/-pdf(?=\.jpg$)/i', '', $name ) ]              = true;
				if ( preg_match( '/^(.+)-pdf\.jpg$/i', $name, $found ) ) {
					$maybe[ $found[1] . '.pdf' ] = true; // Its preview.
				}
			}
			// Changed in WordPress: photo-e1712345678901.jpg.
			$maybe[ preg_replace( '/-e\d{10,}(?=\.[a-z0-9]+$)/i', '', (string) $bare ) ] = true;
		}
	}
	$ids = array();
	foreach ( array_chunk( array_map( 'strval', array_keys( $maybe ) ), 500 ) as $some ) {
		$ids = array_merge( $ids, $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN ( " . implode( ', ', array_fill( 0, count( $some ), '%s' ) ) . ' )', $some ) ) ); // phpcs:ignore WordPress.DB
	}
	return array_values( array_unique( array_map( 'intval', $ids ) ) );
}

/**
 * Writes down which files a place uses.
 *
 * @param Finder $found What was found.
 * @param string $place post:12, term:3, user:1, comment:5, option:name, table:name, theme:file.
 * @param int    $post  Page, for a gallery of all its files.
 * @return int[] Files used: by file, 1 for sure or 0 maybe. Nothing is written when there is no $place.
 */
function note_uses( Finder $found, $place, $post = 0 ) {
	global $wpdb;
	$uses = array();
	foreach ( files_at( array_keys( $found->paths ) ) as $id ) {
		$uses[ $id ] = 1;
	}
	// phpcs:disable WordPress.DB -- Our table, and a list of numbers.
	foreach ( array_chunk( array_keys( $found->ids ), 1000 ) as $some ) {
		foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID IN ( " . implode( ', ', array_map( 'intval', $some ) ) . ' )' ) as $id ) {
			$uses[ (int) $id ] = max( isset( $uses[ $id ] ) ? $uses[ $id ] : 0, $found->ids[ (int) $id ] );
		}
	}
	foreach ( array_chunk( array_map( 'strval', array_keys( $found->slugs ) ), 500 ) as $some ) {
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_name IN ( " . implode( ', ', array_fill( 0, count( $some ), '%s' ) ) . ' )', $some ) ) as $id ) {
			$uses += array( (int) $id => 0 ); // It may be the address of another site.
		}
	}
	if ( $found->children && $post ) {
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_parent = %d", $post ) ) as $id ) {
			$uses[ (int) $id ] = 1;
		}
	}
	if ( '' !== $place ) {
		$rows = array();
		foreach ( $uses as $id => $sure ) {
			$rows[] = $wpdb->prepare( '( %d, %s, %d )', $id, mb_substr( $place, 0, 120 ), $sure );
		}
		foreach ( array_chunk( $rows, 500 ) as $some ) {
			$wpdb->query( 'INSERT INTO ' . uses_table() . ' ( media, place, sure ) VALUES ' . implode( ', ', $some ) . ' ON DUPLICATE KEY UPDATE sure = GREATEST( sure, VALUES( sure ) )' );
		}
	}
	// phpcs:enable
	return $uses;
}

/**
 * Joins what was found in two places: sure wins over maybe.
 *
 * @param int[] $uses Files, by number.
 * @param int[] $more Others.
 * @return int[]
 */
function join_uses( array $uses, array $more ) {
	foreach ( $more as $id => $sure ) {
		$uses[ $id ] = max( isset( $uses[ $id ] ) ? $uses[ $id ] : 0, $sure );
	}
	return $uses;
}

/**
 * Reads some rows. What can't be read is not the same as nothing: files used there would be called unused.
 *
 * @param string $sql Query, prepared.
 * @return object[]
 * @throws \RuntimeException When the database does not answer.
 */
function rows( $sql ) {
	global $wpdb;
	$rows = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB -- Prepared by who calls.
	if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
		throw new \RuntimeException( 'The database could not be read.' );
	}
	return $rows;
}

/**
 * Where to look, one after the other. Each reads the next rows after a point, and gives the new point, or null when it is over.
 *
 * @param int[]|null $into To collect the files used there, by number, in place of writing them down.
 * @return callable[]
 */
function sources( &$into = null ) {
	global $wpdb;
	$collect = is_array( $into );
	$note    = static function ( Finder $found, $place, $post = 0 ) use ( &$into, $collect ) {
		$uses = note_uses( $found, $collect ? '' : $place, $post );
		$into = $collect ? join_uses( $into, $uses ) : null;
	};
	// phpcs:disable WordPress.DB -- Reading the site from one end to the other; values are prepared.
	$sources = array(
		'posts'    => static function ( $last ) use ( $wpdb, $note ) {
			$rows = rows( $wpdb->prepare( "SELECT ID, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID > %d AND post_type NOT IN ( 'attachment', 'revision', 'oembed_cache', 'customize_changeset' ) AND post_status <> 'auto-draft' ORDER BY ID LIMIT 100", (int) $last ) );
			foreach ( $rows as $row ) {
				$found = new Finder();
				$found->value( $row->post_content, '' ); // Some plugins keep a list here.
				$found->content( $row->post_excerpt );
				$note( $found, 'post:' . $row->ID, (int) $row->ID );
			}
			return $rows ? (int) end( $rows )->ID : null;
		},
		'postmeta' => static function ( $last ) use ( $wpdb, $note ) {
			$rows = rows( $wpdb->prepare( "SELECT m.meta_id, m.post_id, m.meta_key, m.meta_value FROM {$wpdb->postmeta} m " . of_pages() . " WHERE m.meta_id > %d AND m.meta_key NOT IN ( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_wp_page_template' ) AND m.meta_value <> '' ORDER BY m.meta_id LIMIT 300", (int) $last ) );
			foreach ( $rows as $row ) {
				$found = new Finder();
				$found->value( $row->meta_value, $row->meta_key );
				$note( $found, 'post:' . $row->post_id );
			}
			return $rows ? (int) end( $rows )->meta_id : null;
		},
		'terms'    => static function ( $last ) use ( $wpdb, $note ) {
			$rows = rows( $wpdb->prepare( "SELECT term_taxonomy_id, term_id, description FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id > %d AND description <> '' ORDER BY term_taxonomy_id LIMIT 500", (int) $last ) );
			foreach ( $rows as $row ) {
				$found = new Finder();
				$found->content( $row->description );
				$note( $found, 'term:' . $row->term_id );
			}
			return $rows ? (int) end( $rows )->term_taxonomy_id : null;
		},
		'comments' => static function ( $last ) use ( $wpdb, $note ) {
			$rows = rows( $wpdb->prepare( "SELECT comment_ID, comment_content FROM {$wpdb->comments} WHERE comment_ID > %d AND comment_content LIKE '%%/%%' ORDER BY comment_ID LIMIT 500", (int) $last ) );
			foreach ( $rows as $row ) {
				$found = new Finder();
				$found->addresses( $row->comment_content );
				$note( $found, 'comment:' . $row->comment_ID );
			}
			return $rows ? (int) end( $rows )->comment_ID : null;
		},
		'options'  => static function ( $last ) use ( $wpdb, $note ) {
			$rows = rows( $wpdb->prepare( "SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_id > %d AND option_value <> '' AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT IN ( 'cron', 'rewrite_rules', 'active_plugins', 'db_version', 'initial_db_version' ) ORDER BY option_id LIMIT 200", (int) $last, '\_transient\_%', '\_site\_transient\_%', 'openplug\_media%' ) );
			foreach ( $rows as $row ) {
				$found = new Finder();
				$found->value( $row->option_value, $row->option_name );
				$note( $found, 'option:' . $row->option_name );
			}
			return $rows ? (int) end( $rows )->option_id : null;
		},
		'theme'    => static function () use ( $note ) {
			foreach ( array_unique( array( get_template_directory(), get_stylesheet_directory() ) ) as $folder ) {
				foreach ( (array) list_files( $folder, 5, array( 'node_modules', '.git', 'vendor' ) ) as $file ) {
					if ( preg_match( '/\.(?:php|css|js|html|json|twig)$/', $file ) && filesize( $file ) < 2 * MB_IN_BYTES ) {
						$found = new Finder();
						$found->content( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A file of this server.
						$found->ids   = array(); // In code a number is anything.
						$found->slugs = array();
						$note( $found, 'theme:' . wp_basename( $file ) );
					}
				}
			}
			return null;
		},
	);
	foreach ( array(
		'termmeta'    => array( $wpdb->termmeta, 'meta_id', 'term_id', 'term' ),
		'usermeta'    => array( $wpdb->usermeta, 'umeta_id', 'user_id', 'user' ),
		'commentmeta' => array( $wpdb->commentmeta, 'meta_id', 'comment_id', 'comment' ),
	) as $name => $table ) {
		$sources[ $name ] = static function ( $last ) use ( $wpdb, $table, $note ) {
			$rows = rows( $wpdb->prepare( "SELECT {$table[1]} AS row_id, {$table[2]} AS owner, meta_key, meta_value FROM {$table[0]} WHERE {$table[1]} > %d AND meta_value <> '' AND meta_key NOT IN ( 'session_tokens', 'community-events-location' ) ORDER BY {$table[1]} LIMIT 500", (int) $last ) );
			foreach ( $rows as $row ) {
				$found = new Finder();
				$found->value( $row->meta_value, $row->meta_key );
				$note( $found, $table[3] . ':' . $row->owner );
			}
			return $rows ? (int) end( $rows )->row_id : null;
		};
	}
	foreach ( other_tables() as $table => $columns ) {
		$sources[ 'table:' . $table ] = static function ( $last ) use ( $wpdb, $table, $columns, $note ) {
			$rows  = (array) $wpdb->get_results( table_sql( $table, $columns, (int) $last ), ARRAY_A ); // One that can't be read, its own plugin can't read either.
			$found = new Finder();
			foreach ( $rows as $row ) {
				foreach ( $columns['texts'] + $columns['files'] as $column ) {
					$found->value( (string) $row[ $column ], $column );
				}
			}
			$found->ids   = array_filter( $found->ids ); // In a table of others, a number with no name can be anything.
			$found->slugs = array();
			$note( $found, 'table:' . $table );
			$end = end( $rows );
			return count( $rows ) < 200 ? null : ( '' === $columns['key'] ? (int) $last + 200 : (int) $end[ $columns['key'] ] );
		};
	}
	// phpcs:enable
	return $sources;
}

/**
 * Only the fields of pages, and not of files: except the cover of a song or of a video, which is a picture of its own.
 *
 * @return string SQL, for a table of fields called m.
 */
function of_pages() {
	global $wpdb;
	return "JOIN {$wpdb->posts} p ON p.ID = m.post_id AND ( p.post_type NOT IN ( 'attachment', 'revision' ) OR ( p.post_type = 'attachment' AND m.meta_key = '_thumbnail_id' ) )";
}

/**
 * The query for the next rows of a table of another plugin that may name a file: with an address, with a list, or with a
 * number in a column for files.
 *
 * @param string $table   Table.
 * @param array  $columns See other_tables().
 * @param int    $last    Where to begin.
 * @return string
 */
function table_sql( $table, array $columns, $last ) {
	global $wpdb;
	$quote = static function ( $name ) {
		return '`' . str_replace( '`', '``', $name ) . '`';
	};
	$where = array();
	foreach ( $columns['texts'] as $column ) {
		foreach ( array_merge( array( '20__/__/%', '%20___/___/%', '{%', '[%', 'a:%', 'O:%' ), array_map( static function ( $name ) use ( $wpdb ) { return '%' . $wpdb->esc_like( $name ) . '%'; }, upload_names() ) ) as $like ) {
			$where[] = $quote( $column ) . $wpdb->prepare( ' LIKE %s', $like );
		}
	}
	foreach ( $columns['files'] as $column ) {
		$where[] = '( ' . $quote( $column ) . " <> '' AND " . $quote( $column ) . " <> '0' )";
	}
	$key    = '' === $columns['key'] ? '' : $quote( $columns['key'] );
	$select = array_map( $quote, array_unique( array_filter( array_merge( array( $columns['key'] ), $columns['texts'], $columns['files'] ) ) ) );
	return 'SELECT ' . implode( ', ', $select ) . " FROM `$table` WHERE ( " . implode( ' OR ', $where ) . ' )' . ( '' === $key ? $wpdb->prepare( ' LIMIT 200 OFFSET %d', $last ) : " AND $key > " . (int) $last . " ORDER BY $key LIMIT 200" );
}

/**
 * Tables of other plugins. Without those that only keep a memory of the past, and those that list the whole library, such
 * as the ones of folders and of what makes pictures lighter: there every file is written, used or not.
 *
 * @return array[] By table: texts (columns that hold texts), files (columns for the number of a file), key (its number, if it has one).
 */
function other_tables() {
	global $wpdb;
	$known  = array_values( $wpdb->tables( 'all' ) );
	$tables = array();
	// phpcs:disable WordPress.DB -- The list of the tables.
	foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) as $table ) {
		$name = substr( $table, strlen( $wpdb->prefix ) );
		if ( in_array( $table, $known, true ) || ! preg_match( '/^[A-Za-z0-9_$-]+$/D', $table )
			|| preg_match( '/^(?:\d+_|openplug_(?:media|images|replace|seo|cache|guard|forward|backup|history)|actionscheduler_|wf(?:hits|config|filemods|knownfile|logins|status)|statistics_)|(?:^|_)(?:logs?|sessions?|visits?|visitors?)(?:_|$)/i', $name )
			|| preg_match( '/^(?:fbv|catfolders|realmedialibrary|ewwwio|shortpixel|smush|imagify|litespeed|as3cf|yoast_indexable)/i', $name ) ) {
			continue;
		}
		$columns = array(
			'texts' => array(),
			'files' => array(),
			'key'   => '',
		);
		$keys    = 0;
		foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM `$table`" ) as $column ) {
			if ( preg_match( '/^(?:var)?char|text|^json/i', $column->Type ) ) {
				$columns['texts'][ $column->Field ] = $column->Field;
			}
			if ( preg_match( '/int|^(?:var)?char/i', $column->Type ) && is_file_name( $column->Field ) ) {
				$columns['files'][ $column->Field ] = $column->Field;
			}
			if ( 'PRI' === $column->Key ) {
				$columns['key'] = 0 === $keys++ && preg_match( '/int/i', $column->Type ) ? $column->Field : '';
			}
		}
		if ( $columns['texts'] || $columns['files'] ) {
			$tables[ $table ] = $columns;
		}
	}
	// phpcs:enable
	return $tables;
}

/**
 * Whether the name of a field says that its number is of a file.
 *
 * @param string $name Name.
 * @return bool
 */
function is_file_name( $name ) {
	return (bool) preg_match( '/thumb|image|img|picture|photo|foto|logo|icon|gallery|slide|media|attach|file|banner|avatar|background|cover|poster|video|audio|pdf|download|^ids?$|^include$/i', $name ) && ! preg_match( '/(?:width|height|size|count|quality|ratio|opacity|columns|speed|number|order|time)$/i', $name ); // image_width: a measure.
}

/**
 * Weighs the next files, and writes down those that no place uses.
 *
 * @param int $last Where to begin.
 * @param int $most Last file there was when the search began.
 * @return int|null
 */
function note_unused( $last, $most ) {
	global $wpdb;
	// phpcs:disable WordPress.DB -- Our table.
	$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status IN ( 'inherit', 'private' ) AND ID > %d AND ID <= %d ORDER BY ID LIMIT 100", $last, $most ) ) );
	if ( ! $ids ) {
		return null;
	}
	_prime_post_caches( $ids, false, true );
	$used = array_map( 'intval', $wpdb->get_col( 'SELECT DISTINCT media FROM ' . uses_table() . ' WHERE place <> \'' . NOWHERE . '\' AND media IN ( ' . implode( ', ', $ids ) . ' )' ) );
	foreach ( array_diff( $ids, $used ) as $id ) {
		$twins = twins( $id );
		if ( $twins && $wpdb->get_var( 'SELECT 1 FROM ' . uses_table() . ' WHERE place <> \'' . NOWHERE . '\' AND media IN ( ' . implode( ', ', $twins ) . ' ) LIMIT 1' ) ) {
			continue; // Its files are used under the name of a translation.
		}

		/**
		 * Filters whether a file that was not found anywhere is really not used.
		 *
		 * @param bool $unused Whether it is not used.
		 * @param int  $id     File.
		 */
		if ( ! apply_filters( 'openplug_media_unused', true, $id ) ) {
			continue;
		}
		$wpdb->replace(
			uses_table(),
			array(
				'media' => $id,
				'place' => NOWHERE,
				'sure'  => 0,
				'bytes' => weight_of( $id ),
			)
		);
	}
	// phpcs:enable
	return end( $ids );
}

/**
 * Files that something new uses: what was written after the search is read again before a file is set aside.
 *
 * @param int   $time  When the search began.
 * @param int[] $files Files about to be set aside.
 * @return int[]|\WP_Error By file: 1 for sure, 0 maybe.
 */
function used_since( $time, array $files ) {
	global $wpdb;
	$posts = rows( $wpdb->prepare( "SELECT ID, post_content, post_excerpt FROM {$wpdb->posts} WHERE post_modified_gmt >= %s AND post_type NOT IN ( 'attachment', 'revision', 'oembed_cache' ) LIMIT 501", gmdate( 'Y-m-d H:i:s', $time - MINUTE_IN_SECONDS ) ) );
	if ( count( $posts ) > 500 ) {
		return new \WP_Error( 'openplug_old', __( 'Many pages have changed after the search. Look again first. Nothing has changed.', 'openplug-media' ), array( 'status' => 409 ) );
	}
	$used = array();
	foreach ( $posts as $post ) {
		$found = new Finder();
		$found->value( $post->post_content, '' );
		$found->content( $post->post_excerpt );
		foreach ( (array) get_post_meta( $post->ID ) as $key => $values ) {
			foreach ( $values as $value ) {
				$found->value( $value, $key );
			}
		}
		$used = join_uses( $used, note_uses( $found, '', (int) $post->ID ) );
	}
	$more = array();
	foreach ( sources( $more ) as $name => $read ) {
		$last = in_array( $name, array( 'posts', 'postmeta', 'comments', 'termmeta', 'usermeta', 'commentmeta' ), true ) ? null : 0; // Of these, only what may have changed.
		while ( null !== $last ) {
			$last = $read( $last );
		}
	}
	return join_uses( join_uses( $used, $more ), used_in_fields( $files ) );
}

/**
 * Which of some files the fields use now. Fields don't say when they were changed: those that may name the files are read again.
 *
 * @param int[] $files Files.
 * @return int[] By file: 1 for sure, 0 maybe.
 */
function used_in_fields( array $files ) {
	global $wpdb;
	$used = array();
	$like = array();
	foreach ( $files as $id ) {
		$like[] = $wpdb->prepare( 'm.meta_value LIKE %s', '%' . $wpdb->esc_like( (string) $id ) . '%' );
		$name   = preg_replace( '/(?:-scaled|-rotated)?\.[a-z0-9]+$/i', '', wp_basename( (string) get_attached_file( $id, true ) ) );
		foreach ( '' === $name ? array() : array_unique( array( $name, rawurlencode( $name ), trim( (string) wp_json_encode( $name ), '"' ) ) ) as $one ) {
			$like[] = $wpdb->prepare( 'm.meta_value LIKE %s', '%' . $wpdb->esc_like( $one ) . '%' );
		}
	}
	// phpcs:disable WordPress.DB -- Our own list of tables; values are prepared.
	foreach ( $like ? array( $wpdb->postmeta => 'meta_id', $wpdb->termmeta => 'meta_id', $wpdb->usermeta => 'umeta_id', $wpdb->commentmeta => 'meta_id' ) : array() as $table => $key ) {
		$posts = $table === $wpdb->postmeta ? of_pages() : '';
		$last  = 0;
		do {
			$rows = rows( "SELECT m.$key AS row_id, m.meta_key, m.meta_value FROM $table m $posts WHERE m.$key > $last AND m.meta_key NOT IN ( 'session_tokens', 'community-events-location', '_edit_lock', '_edit_last' ) AND ( " . implode( ' OR ', $like ) . " ) ORDER BY m.$key LIMIT 500" );
			foreach ( $rows as $row ) {
				$found = new Finder();
				$found->value( $row->meta_value, $row->meta_key );
				$used = join_uses( $used, note_uses( $found, '' ) );
				$last = (int) $row->row_id;
			}
		} while ( 500 === count( $rows ) );
	}
	// phpcs:enable
	return $used;
}

/**
 * The files of the last search.
 *
 * @param string $which unused or doubtful.
 * @param int    $page  Page.
 * @param int    $many  How many on each.
 * @return object[] media, bytes. The heaviest first.
 */
function found_files( $which, $page = 1, $many = 50 ) {
	global $wpdb;
	if ( ! get_option( SCAN ) ) {
		return array();
	}
	$table = uses_table();
	$from  = ( max( 1, $page ) - 1 ) * $many;
	// phpcs:disable WordPress.DB -- Our table.
	if ( 'doubtful' === $which ) {
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT u.media, 0 AS bytes FROM $table u JOIN {$wpdb->posts} p ON p.ID = u.media AND p.post_status <> 'trash' GROUP BY u.media HAVING MAX( u.sure ) = 0 AND MAX( u.place = %s ) = 0 ORDER BY u.media DESC LIMIT %d OFFSET %d", NOWHERE, $many, $from ) );
	}
	return (array) $wpdb->get_results( $wpdb->prepare( "SELECT u.media, u.bytes FROM $table u JOIN {$wpdb->posts} p ON p.ID = u.media AND p.post_status <> 'trash' WHERE u.place = %s ORDER BY u.bytes DESC, u.media LIMIT %d OFFSET %d", NOWHERE, $many, $from ) );
	// phpcs:enable
}

/**
 * Counts the files of the last search, again: some may have been set aside since.
 *
 * @return int[] unused, bytes, doubtful.
 */
function count_found() {
	global $wpdb;
	if ( ! get_option( SCAN ) ) {
		return array(
			'unused'   => 0,
			'bytes'    => 0,
			'doubtful' => 0,
		);
	}
	$table = uses_table();
	// phpcs:disable WordPress.DB -- Our table.
	$row      = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS many, SUM( u.bytes ) AS bytes FROM $table u JOIN {$wpdb->posts} p ON p.ID = u.media AND p.post_status <> 'trash' WHERE u.place = %s", NOWHERE ) );
	$doubtful = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM ( SELECT u.media FROM $table u JOIN {$wpdb->posts} p ON p.ID = u.media AND p.post_status <> 'trash' GROUP BY u.media HAVING MAX( u.sure ) = 0 AND MAX( u.place = %s ) = 0 ) d", NOWHERE ) );
	// phpcs:enable
	return array(
		'unused'   => $row ? (int) $row->many : 0,
		'bytes'    => $row ? (int) $row->bytes : 0,
		'doubtful' => $doubtful,
	);
}

/**
 * Where a file is used, in words, from the last search.
 *
 * @param int $id   File.
 * @param int $most How many places.
 * @return array[] name, url, sure.
 */
function places_of( $id, $most = 10 ) {
	global $wpdb;
	if ( ! get_option( SCAN ) ) {
		return array();
	}
	$list = array();
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT place, sure FROM ' . uses_table() . ' WHERE media = %d AND place <> %s ORDER BY sure DESC, place LIMIT %d', $id, NOWHERE, $most ) ) as $row ) { // phpcs:ignore WordPress.DB -- Our table.
		list( $kind, $what ) = explode( ':', $row->place, 2 );
		$name                = $what;
		$url                 = '';
		if ( 'post' === $kind ) {
			$name = get_the_title( (int) $what );
			$name = '' !== $name ? $name : '#' . $what;
			$url  = (string) get_edit_post_link( (int) $what, 'raw' );
		} elseif ( 'term' === $kind ) {
			$term = get_term( (int) $what );
			$name = $term instanceof \WP_Term ? $term->name : '#' . $what;
			$url  = $term instanceof \WP_Term ? (string) get_edit_term_link( $term ) : '';
		} elseif ( 'user' === $kind ) {
			$user = get_userdata( (int) $what );
			$name = $user ? $user->display_name : '#' . $what;
		} elseif ( 'comment' === $kind ) {
			/* translators: %s: number of a comment. */
			$name = sprintf( __( 'Comment %s', 'openplug-media' ), $what );
			$url  = (string) get_edit_comment_link( (int) $what );
		} elseif ( 'option' === $kind ) {
			/* translators: %s: name of a setting. */
			$name = sprintf( __( 'Setting %s', 'openplug-media' ), $what );
		} elseif ( 'table' === $kind ) {
			/* translators: %s: name of a table of the database. */
			$name = sprintf( __( 'Table %s', 'openplug-media' ), $what );
		} elseif ( 'theme' === $kind ) {
			/* translators: %s: name of a file of the theme. */
			$name = sprintf( __( 'Theme, %s', 'openplug-media' ), $what );
		}
		$list[] = array(
			'name' => html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ),
			'url'  => $url,
			'sure' => (bool) $row->sure,
		);
	}
	return $list;
}
