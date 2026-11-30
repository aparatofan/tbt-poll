<?php
/**
 * Polls → Import old polls: a one-off tool that copies TS Poll and YOP Poll
 * polls into tbt_poll posts, swaps the old shortcode in every lesson that
 * uses it, brings the YOP votes across and can be undone. Also the safety
 * net that hides the old shortcodes once their plugin is gone.
 *
 * Data contracts (additive, fixed from 0.2.0), all on a tbt_poll:
 *   _tbtpl_legacy_source    'ts:N' or 'yop:N'
 *   _tbtpl_legacy_counts    TS only, JSON {"total":T,"answers":[n0,n1,…]}
 *   _tbtpl_legacy_vote_max  YOP only, the highest tbtpl_votes.id the import wrote
 * Option tbtpl_legacy_import_log (autoload off): one entry per replaced
 * shortcode, with the exact old and new text, for Undo.
 *
 * Imported YOP ballots go through TBTPL_DB::insert_ballot() only, never the
 * REST vote handler, so they are not reported to Notes and earn no Points.
 */

defined( 'ABSPATH' ) || exit;

class TBTPL_Import {

	const PAGE        = 'tbtpl-import';
	const LOG         = 'tbtpl_legacy_import_log';
	const META_SOURCE = '_tbtpl_legacy_source';
	const META_COUNTS = '_tbtpl_legacy_counts';
	const META_MAX    = '_tbtpl_legacy_vote_max';
	const META_DIVI   = '_et_pb_old_content';
	const BATCH       = 10;

	const LESSON_TYPES = array( 'post', 'page' );
	const LIBRARY_TYPE = 'et_pb_layout';
	const STATUSES     = array( 'publish', 'draft', 'pending', 'private', 'future' );

	const SOURCES = array(
		'yop' => array(
			'tag'    => 'yop_poll',
			'label'  => 'YOP Poll',
			'tables' => array( 'yoppoll_polls', 'yoppoll_elements', 'yoppoll_subelements', 'yoppoll_votes', 'yoppoll_votes_details' ),
		),
		'ts'  => array(
			'tag'    => 'Total_Soft_Poll',
			'label'  => 'TS Poll',
			'tables' => array( 'totalsoft_poll_manager', 'totalsoft_poll_answers' ),
		),
	);

	/** @var string Admin page hook suffix. */
	private static $hook = '';

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'init', array( __CLASS__, 'safety_net' ), 20 );
	}

	/* =====================================================================
	 * Safety net (T7)
	 * ================================================================== */

	/**
	 * While an old plugin is active its own shortcode wins; once it's gone,
	 * a missed lesson shows nothing (administrators see a small note).
	 */
	public static function safety_net() {
		foreach ( self::SOURCES as $source ) {
			if ( shortcode_exists( $source['tag'] ) ) {
				continue;
			}
			$label = $source['label'];
			add_shortcode(
				$source['tag'],
				static function ( $atts ) use ( $label ) {
					if ( ! current_user_can( TBTPL_Polls::CAP ) ) {
						return '';
					}
					$id = is_array( $atts ) && isset( $atts['id'] ) ? absint( preg_replace( '/\D/', '', (string) $atts['id'] ) ) : 0;
					return '<span class="tbtpl-legacy-note" style="display:block;font-size:13px;opacity:.6">'
						. esc_html( sprintf( 'Old %s poll (id %d) — not imported', $label, $id ) )
						. '</span>';
				}
			);
		}
	}

	/* =====================================================================
	 * Tables and lessons
	 * ================================================================== */

	/**
	 * @param string $name Table name without prefix.
	 * @return string
	 */
	private static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . $name;
	}

	/**
	 * @param string $table Full table name.
	 * @return bool
	 */
	private static function table_exists( $table ) {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * @param string $source yop or ts.
	 * @return bool
	 */
	public static function tables_exist( $source ) {
		foreach ( self::SOURCES[ $source ]['tables'] as $name ) {
			if ( ! self::table_exists( self::t( $name ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * `%d,%d,…` for an IN list.
	 *
	 * @param array  $values Values.
	 * @param string $type   %d or %s.
	 * @return string
	 */
	private static function in( array $values, $type = '%d' ) {
		return implode( ',', array_fill( 0, count( $values ), $type ) );
	}

	/**
	 * Every lesson and Library item whose content uses the old tag.
	 *
	 * @param string $source  yop or ts.
	 * @param int    $only_id Only posts using this old poll ID (0 for all).
	 * @return array[] [ [ id, type, status, title, slug, ids => int[] ], … ] in ID order.
	 */
	private static function hits( $source, $only_id = 0 ) {
		global $wpdb;
		$tag   = self::SOURCES[ $source ]['tag'];
		$types = array_merge( self::LESSON_TYPES, array( self::LIBRARY_TYPE ) );

		$sql  = "SELECT ID, post_type, post_status, post_title, post_name FROM {$wpdb->posts}"
			. ' WHERE post_type IN (' . self::in( $types, '%s' ) . ')'
			. ' AND post_status IN (' . self::in( self::STATUSES, '%s' ) . ')'
			. ' AND post_content LIKE %s';
		$args = array_merge( $types, self::STATUSES, array( '%' . $wpdb->esc_like( '[' . $tag ) . '%' ) );
		if ( $only_id > 0 ) {
			$sql   .= ' AND post_content LIKE %s';
			$args[] = '%' . $wpdb->esc_like( (string) $only_id ) . '%';
		}
		$sql .= ' ORDER BY ID';

		$posts = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $posts ) {
			return array();
		}

		// Content is read 25 posts at a time: Divi lessons are large.
		$out = array();
		foreach ( array_chunk( $posts, 25 ) as $chunk ) {
			$ids      = array_map( 'intval', wp_list_pluck( $chunk, 'ID' ) );
			$contents = $wpdb->get_results(
				$wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE ID IN (" . self::in( $ids ) . ')', $ids ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				OBJECT_K
			);
			foreach ( $chunk as $post ) {
				$id      = (int) $post['ID'];
				$content = isset( $contents[ $id ] ) ? (string) $contents[ $id ]->post_content : '';
				$found   = TBTPL_Import_Format::find_ids( $content, $tag );
				if ( $only_id > 0 ) {
					$found = in_array( $only_id, $found, true ) ? array( $only_id ) : array();
				}
				if ( ! $found ) {
					continue;
				}
				$out[] = array(
					'id'     => $id,
					'type'   => (string) $post['post_type'],
					'status' => (string) $post['post_status'],
					'title'  => html_entity_decode( (string) $post['post_title'], ENT_QUOTES, 'UTF-8' ),
					'slug'   => (string) $post['post_name'],
					'ids'    => $found,
				);
			}
			unset( $contents );
		}
		return $out;
	}

	/**
	 * Lessons (posts and pages, not Library items) still using the old tag.
	 * A quick count for the tab badges.
	 *
	 * @param string $source yop or ts.
	 * @return int
	 */
	public static function lessons_left( $source ) {
		global $wpdb;
		$args = array_merge( self::LESSON_TYPES, self::STATUSES, array( '%' . $wpdb->esc_like( '[' . self::SOURCES[ $source ]['tag'] ) . '%' ) );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN (" . self::in( self::LESSON_TYPES, '%s' ) . ') AND post_status IN (' . self::in( self::STATUSES, '%s' ) . ') AND post_content LIKE %s', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$args
			)
		);
	}

	/* =====================================================================
	 * Readers
	 * ================================================================== */

	/**
	 * @param mixed $raw Raw text from an old table.
	 * @return string
	 */
	private static function raw( $raw ) {
		return wp_unslash( (string) $raw );
	}

	/**
	 * Unserialize YOP meta_data without allowing objects.
	 *
	 * @param mixed $raw Column value.
	 * @return array|null Null when it can't be read.
	 */
	private static function yop_meta( $raw ) {
		$raw = (string) $raw;
		if ( '' === trim( $raw ) ) {
			return array();
		}
		if ( ! is_serialized( $raw ) ) {
			return null;
		}
		$meta = @unserialize( trim( $raw ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		return is_array( $meta ) ? $meta : null;
	}

	/**
	 * Shared checks once questions are read: counts, empty text, validate().
	 *
	 * @param array $questions [ [ 'q' => …, 'a' => [ … ] ], … ] cleaned.
	 * @return string '' or the first problem.
	 */
	private static function shape_problem( array $questions ) {
		if ( ! $questions ) {
			return 'It has no questions.';
		}
		if ( count( $questions ) > TBTPL_Format::MAX_QUESTIONS ) {
			return sprintf( 'It has %d questions (%d at most).', count( $questions ), TBTPL_Format::MAX_QUESTIONS );
		}
		foreach ( $questions as $n => $question ) {
			$count = count( $question['a'] );
			if ( $count < TBTPL_Format::MIN_ANSWERS || $count > TBTPL_Format::MAX_ANSWERS ) {
				return sprintf( 'Question %d has %d %s.', $n + 1, $count, 1 === $count ? 'answer' : 'answers' );
			}
			if ( '' === $question['q'] ) {
				return sprintf( 'Question %d is empty once cleaned.', $n + 1 );
			}
			foreach ( $question['a'] as $j => $answer ) {
				if ( '' === $answer ) {
					return sprintf( 'Question %d, answer %s is empty once cleaned.', $n + 1, TBTPL_Format::LETTERS[ $j ] );
				}
			}
		}
		$valid = TBTPL_Format::validate( TBTPL_Polls::clean( $questions ) );
		return true === $valid ? '' : (string) $valid[0];
	}

	/**
	 * Read YOP polls.
	 *
	 * @param int[] $ids Old poll IDs.
	 * @return array [ id => [ questions, problem, qids, aids ] ]
	 */
	private static function read_yop( array $ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out = array();
		if ( ! $ids ) {
			return $out;
		}

		$polls_t = self::t( 'yoppoll_polls' );
		$elem_t  = self::t( 'yoppoll_elements' );
		$sub_t   = self::t( 'yoppoll_subelements' );
		$in      = self::in( $ids );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$found    = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$polls_t} WHERE id IN ({$in})", $ids ) ) );
		$elements = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, poll_id, etype, etext, meta_data FROM {$elem_t} WHERE poll_id IN ({$in}) AND status = 'active' ORDER BY poll_id, sorder, id", $ids ), ARRAY_A );
		$subs     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, poll_id, element_id, stype, stext FROM {$sub_t} WHERE poll_id IN ({$in}) AND status = 'active' ORDER BY element_id, sorder, id", $ids ), ARRAY_A );
		// phpcs:enable

		$answers_by_element = array();
		foreach ( $subs as $sub ) {
			$answers_by_element[ (int) $sub['element_id'] ][] = $sub;
		}
		$elements_by_poll = array();
		foreach ( $elements as $element ) {
			$elements_by_poll[ (int) $element['poll_id'] ][] = $element;
		}

		foreach ( $ids as $id ) {
			$row = array(
				'questions' => array(),
				'problem'   => '',
				'qids'      => array(),
				'aids'      => array(),
				'maxes'     => array(),
			);
			if ( ! in_array( $id, $found, true ) ) {
				$row['problem'] = sprintf( 'Poll %d isn’t in YOP Poll’s tables (broken shortcode).', $id );
				$out[ $id ]     = $row;
				continue;
			}

			$problem = '';
			foreach ( isset( $elements_by_poll[ $id ] ) ? $elements_by_poll[ $id ] : array() as $n => $element ) {
				$eid     = (int) $element['id'];
				$num     = $n + 1;
				$answers = array();
				$aids    = array();
				foreach ( isset( $answers_by_element[ $eid ] ) ? $answers_by_element[ $eid ] : array() as $sub ) {
					if ( '' === $problem && 'text' !== (string) $sub['stype'] ) {
						$problem = sprintf( 'Question %d has an answer that isn’t text (%s).', $num, (string) $sub['stype'] );
					}
					$answers[] = TBTPL_Import_Format::clean_answer( self::raw( $sub['stext'] ) );
					$aids[]    = (int) $sub['id'];
				}

				$meta     = self::yop_meta( $element['meta_data'] );
				$question = array(
					'q' => TBTPL_Import_Format::clean_question( self::raw( $element['etext'] ) ),
					'a' => TBTPL_Import_Format::strip_answer_numbers( $answers ),
				);
				// Multi-choice (0.3.0): YOP's maximum becomes the question's max.
				$max = TBTPL_Import_Format::yop_max( $meta, count( $answers ) );
				if ( 1 !== $max ) {
					$question['max']      = $max;
					$row['maxes'][ $eid ] = $max;
				}
				$row['questions'][]  = $question;
				$row['qids'][]       = $eid;
				$row['aids'][ $eid ] = $aids;

				if ( '' !== $problem ) {
					continue;
				}
				$etype = (string) $element['etype'];
				if ( 'text-question' !== $etype ) {
					$problem = 'question-text-slider' === $etype
						? sprintf( 'Question %d is a slider question.', $num )
						: sprintf( 'Question %d isn’t a text question (%s).', $num, $etype );
					continue;
				}
				if ( null === $meta ) {
					$problem = sprintf( 'Question %d’s settings can’t be read.', $num );
				} elseif ( TBTPL_Import_Format::yop_flag( $meta, 'allowOtherAnswers' ) ) {
					$problem = sprintf( 'Question %d has an “other” free-text answer.', $num );
				}
			}

			$row['problem'] = '' !== $problem ? $problem : self::shape_problem( $row['questions'] );
			$out[ $id ]     = $row;
		}
		return $out;
	}

	/**
	 * Read TS polls (one question each).
	 *
	 * @param int[] $ids Old poll IDs.
	 * @return array [ id => [ questions, problem, counts ] ] counts is
	 *               { total: int|null, answers: int[] }.
	 */
	private static function read_ts( array $ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out = array();
		if ( ! $ids ) {
			return $out;
		}

		$manager_t = self::t( 'totalsoft_poll_manager' );
		$answers_t = self::t( 'totalsoft_poll_answers' );
		$results_t = self::t( 'totalsoft_poll_results' );
		$strings   = array_map( 'strval', $ids );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$polls   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, TotalSoftPoll_Question FROM {$manager_t} WHERE id IN (" . self::in( $ids ) . ')', $ids ), OBJECT_K );
		// answers.Question_ID is a varchar: compare as strings.
		$answers = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, Question_ID, TotalSoftPoll_Ans, TotalSoftPoll_Ans_Im, TotalSoftPoll_Ans_Vd FROM {$answers_t} WHERE Question_ID IN (" . self::in( $strings, '%s' ) . ') ORDER BY id', $strings ), ARRAY_A );
		$results = null;
		if ( self::table_exists( $results_t ) ) {
			$results = (array) $wpdb->get_results( $wpdb->prepare( "SELECT Poll_ID, Poll_A_ID, Poll_A_Votes FROM {$results_t} WHERE Poll_ID IN (" . self::in( $strings, '%s' ) . ')', $strings ), ARRAY_A );
		}
		// phpcs:enable

		$by_poll = array();
		foreach ( $answers as $answer ) {
			$by_poll[ (int) $answer['Question_ID'] ][] = $answer;
		}
		$votes = array();
		foreach ( (array) $results as $result ) {
			$votes[ (int) $result['Poll_ID'] ][ (int) $result['Poll_A_ID'] ] = (int) $result['Poll_A_Votes'];
		}

		foreach ( $ids as $id ) {
			$row = array(
				'questions' => array(),
				'problem'   => '',
				'counts'    => array( 'total' => null ),
			);
			if ( ! isset( $polls[ $id ] ) ) {
				$row['problem'] = sprintf( 'Poll %d isn’t in TS Poll’s tables (broken shortcode).', $id );
				$out[ $id ]     = $row;
				continue;
			}

			$problem = '';
			$texts   = array();
			$counts  = array();
			foreach ( isset( $by_poll[ $id ] ) ? $by_poll[ $id ] : array() as $j => $answer ) {
				$letter = $j < 8 ? 'ABCDEFGH'[ $j ] : (string) ( $j + 1 );
				if ( '' === $problem && '' !== trim( (string) $answer['TotalSoftPoll_Ans_Im'] ) ) {
					$problem = sprintf( 'Answer %s has an image.', $letter );
				}
				if ( '' === $problem && '' !== trim( (string) $answer['TotalSoftPoll_Ans_Vd'] ) ) {
					$problem = sprintf( 'Answer %s has a video.', $letter );
				}
				$texts[]  = TBTPL_Import_Format::clean_answer( self::raw( $answer['TotalSoftPoll_Ans'] ) );
				$counts[] = isset( $votes[ $id ][ (int) $answer['id'] ] ) ? $votes[ $id ][ (int) $answer['id'] ] : 0;
			}

			$row['questions'] = array(
				array(
					'q' => TBTPL_Import_Format::clean_question( self::raw( $polls[ $id ]->TotalSoftPoll_Question ) ),
					'a' => TBTPL_Import_Format::strip_answer_numbers( $texts ),
				),
			);
			if ( null !== $results ) {
				$row['counts'] = array(
					'total'   => isset( $votes[ $id ] ) ? array_sum( $votes[ $id ] ) : 0,
					'answers' => $counts,
				);
			}
			$row['problem'] = '' !== $problem ? $problem : self::shape_problem( $row['questions'] );
			$out[ $id ]     = $row;
		}
		return $out;
	}

	/**
	 * The YOP ballots that would be imported, one per existing user: the
	 * earliest active vote that maps to every imported question.
	 *
	 * @param array $polls [ old id => read_yop() row ] (ready polls only).
	 * @return array [ old id => [ 'ballots' => [ user_id => [ answers, date ] ], 'skipped' => int ] ]
	 */
	private static function yop_ballots( array $polls ) {
		global $wpdb;
		$out = array();
		$ids = array_map( 'intval', array_keys( $polls ) );
		foreach ( $ids as $id ) {
			$out[ $id ] = array(
				'ballots' => array(),
				'skipped' => 0,
			);
		}
		if ( ! $ids ) {
			return $out;
		}

		$votes_t   = self::t( 'yoppoll_votes' );
		$details_t = self::t( 'yoppoll_votes_details' );
		$rows      = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT v.id, v.poll_id, v.user_id, v.added_date, d.element_id, d.answer_id FROM {$votes_t} v JOIN {$details_t} d ON d.vote_id = v.id WHERE v.poll_id IN (" . self::in( $ids ) . ") AND v.status = 'active' AND v.user_id > 0 ORDER BY v.poll_id, v.added_date, v.id, d.id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$ids
			),
			ARRAY_A
		);

		// Group rows into votes, keeping the earliest-first order.
		$votes = array();
		foreach ( $rows as $row ) {
			$vid = (int) $row['id'];
			if ( ! isset( $votes[ $vid ] ) ) {
				$votes[ $vid ] = array(
					'poll'    => (int) $row['poll_id'],
					'user'    => (int) $row['user_id'],
					'date'    => (string) $row['added_date'],
					'details' => array(),
				);
			}
			$votes[ $vid ]['details'][] = array( (int) $row['element_id'], (int) $row['answer_id'] );
		}

		$users    = array_values( array_unique( wp_list_pluck( $votes, 'user' ) ) );
		$existing = array();
		foreach ( array_chunk( $users, 500 ) as $chunk ) {
			$existing = array_merge(
				$existing,
				array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID IN (" . self::in( $chunk ) . ')', $chunk ) ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
		}
		$existing = array_flip( $existing );

		$seen = array();
		foreach ( $votes as $vote ) {
			$poll = $vote['poll'];
			$user = $vote['user'];
			if ( ! isset( $out[ $poll ] ) ) {
				continue;
			}
			$seen[ $poll ][ $user ] = true;
			if ( ! isset( $existing[ $user ] ) || isset( $out[ $poll ]['ballots'][ $user ] ) ) {
				continue;
			}
			$answers = TBTPL_Import_Format::map_yop_vote( $vote['details'], $polls[ $poll ]['qids'], $polls[ $poll ]['aids'], isset( $polls[ $poll ]['maxes'] ) ? $polls[ $poll ]['maxes'] : array() );
			if ( null !== $answers ) {
				$out[ $poll ]['ballots'][ $user ] = array(
					'answers' => $answers,
					'date'    => $vote['date'],
				);
			}
		}
		foreach ( $seen as $poll => $users_seen ) {
			$out[ $poll ]['skipped'] = count( $users_seen ) - count( $out[ $poll ]['ballots'] );
		}
		return $out;
	}

	/* =====================================================================
	 * Domain (T4) and existing polls
	 * ================================================================== */

	/**
	 * @param array $lesson A hits() row.
	 * @return string gi, pd, le or ''.
	 */
	private static function domain_guess( array $lesson ) {
		if ( 'post' !== $lesson['type'] ) {
			return '';
		}
		$cats = get_the_category( $lesson['id'] );
		if ( ! $cats ) {
			return '';
		}
		// Every category and all its ancestors, as name and slug chains:
		// "VIP>LEARNING ENGLISH>Business English".
		$paths = array();
		foreach ( $cats as $cat ) {
			$names = array( (string) $cat->name );
			$slugs = array( (string) $cat->slug );
			foreach ( get_ancestors( (int) $cat->term_id, 'category', 'taxonomy' ) as $ancestor_id ) {
				$ancestor = get_term( (int) $ancestor_id, 'category' );
				if ( $ancestor && ! is_wp_error( $ancestor ) ) {
					array_unshift( $names, (string) $ancestor->name );
					array_unshift( $slugs, (string) $ancestor->slug );
				}
			}
			$paths[] = implode( '>', $names );
			$paths[] = implode( '>', $slugs );
		}
		return TBTPL_Import_Format::domain_from_paths( $paths );
	}

	/**
	 * tbt_poll IDs already made from this source, by old ID.
	 *
	 * @param string $source yop or ts.
	 * @return int[] [ old id => poll id ]
	 */
	private static function existing_polls( $source ) {
		global $wpdb;
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value LIKE %s AND p.post_type = %s ORDER BY m.post_id",
				self::META_SOURCE,
				$wpdb->esc_like( $source . ':' ) . '%',
				TBTPL_Polls::POST_TYPE
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$old = (int) substr( (string) $row['meta_value'], strlen( $source ) + 1 );
			if ( $old > 0 && ! isset( $out[ $old ] ) ) {
				$out[ $old ] = (int) $row['post_id'];
			}
		}
		return $out;
	}

	/* =====================================================================
	 * Scan (T2)
	 * ================================================================== */

	/**
	 * Read-only: one row per old poll in use (or logged as imported).
	 *
	 * @param string $source yop or ts.
	 * @return array
	 */
	public static function scan( $source ) {
		$hits    = self::hits( $source );
		$lessons = array();
		$library = array();
		$by_old  = array();
		foreach ( $hits as $hit ) {
			if ( self::LIBRARY_TYPE === $hit['type'] ) {
				$library[] = $hit;
				continue;
			}
			$lessons[] = $hit;
			foreach ( $hit['ids'] as $old ) {
				$by_old[ $old ][] = $hit;
			}
		}

		// Imported polls no lesson uses any more come from the log.
		$logged = array();
		foreach ( self::log() as $entry ) {
			if ( $source === $entry['source'] ) {
				$logged[ (int) $entry['old_id'] ]['poll_id']                       = (int) $entry['poll_id'];
				$logged[ (int) $entry['old_id'] ]['posts'][ (int) $entry['post_id'] ] = true;
			}
		}

		$ids = array_unique( array_merge( array_keys( $by_old ), array_keys( $logged ) ) );
		sort( $ids );
		$info     = 'yop' === $source ? self::read_yop( $ids ) : self::read_ts( $ids );
		$existing = self::existing_polls( $source );

		$ballots = array();
		if ( 'yop' === $source ) {
			$ready = array();
			foreach ( $ids as $id ) {
				if ( isset( $by_old[ $id ] ) && '' === $info[ $id ]['problem'] ) {
					$ready[ $id ] = $info[ $id ];
				}
			}
			$ballots = self::yop_ballots( $ready );
		}

		$rows   = array();
		$counts = array(
			'ready'    => 0,
			'imported' => 0,
			'cant'     => 0,
		);
		foreach ( $ids as $id ) {
			$row = array(
				'id'        => $id,
				'questions' => $info[ $id ]['questions'],
				'votes'     => '',
				'lessons'   => array(),
				'domain'    => '',
				'status'    => '',
				'reason'    => '',
				'poll_id'   => isset( $existing[ $id ] ) ? $existing[ $id ] : 0,
			);

			if ( isset( $by_old[ $id ] ) ) {
				$row['lessons'] = $by_old[ $id ];
				$title_id       = TBTPL_Import_Format::pick_title( $by_old[ $id ] );
				foreach ( $by_old[ $id ] as $lesson ) {
					if ( $lesson['id'] === $title_id ) {
						$row['domain'] = self::domain_guess( $lesson );
					}
				}
				if ( '' !== $info[ $id ]['problem'] ) {
					$row['status'] = 'cant';
					$row['reason'] = $info[ $id ]['problem'];
				} else {
					$row['status'] = 'ready';
				}
			} else {
				$row['status']  = 'imported';
				$row['poll_id'] = $logged[ $id ]['poll_id'];
				foreach ( array_keys( $logged[ $id ]['posts'] ) as $post_id ) {
					$post             = get_post( $post_id );
					$row['lessons'][] = array(
						'id'     => $post_id,
						'type'   => $post ? $post->post_type : '',
						'status' => $post ? $post->post_status : '',
						'title'  => $post ? html_entity_decode( $post->post_title, ENT_QUOTES, 'UTF-8' ) : '#' . $post_id,
					);
				}
			}
			$counts[ $row['status'] ]++;

			if ( 'yop' === $source ) {
				if ( isset( $ballots[ $id ] ) ) {
					$n            = count( $ballots[ $id ]['ballots'] );
					$row['votes'] = sprintf( 1 === $n ? '%d student' : '%d students', $n );
				} elseif ( 'imported' === $row['status'] && $row['poll_id'] ) {
					$row['votes'] = sprintf( '%d in TBT Poll', TBTPL_DB::voters( $row['poll_id'] ) );
				}
			} elseif ( isset( $info[ $id ]['counts']['total'] ) && null !== $info[ $id ]['counts']['total'] ) {
				$row['votes'] = number_format_i18n( (int) $info[ $id ]['counts']['total'] );
			}

			$rows[] = $row;
		}

		return array(
			'rows'    => $rows,
			'counts'  => $counts,
			'lessons' => count( $lessons ),
			'library' => $library,
			'widgets' => self::widget_hits( $source ),
		);
	}

	/**
	 * Text and Custom HTML widgets using the old tag. Report only.
	 *
	 * @param string $source yop or ts.
	 * @return string[]
	 */
	private static function widget_hits( $source ) {
		$tag   = self::SOURCES[ $source ]['tag'];
		$lines = array();
		foreach ( array( 'widget_text' => 'Text widget', 'widget_custom_html' => 'Custom HTML widget' ) as $option => $label ) {
			$widgets = get_option( $option );
			if ( ! is_array( $widgets ) ) {
				continue;
			}
			foreach ( $widgets as $n => $widget ) {
				$text = is_array( $widget ) && isset( $widget['text'] ) ? (string) $widget['text'] : ( is_array( $widget ) && isset( $widget['content'] ) ? (string) $widget['content'] : '' );
				$ids  = TBTPL_Import_Format::find_ids( $text, $tag );
				if ( $ids ) {
					$lines[] = sprintf( '%s #%s uses %s %s (not changed).', $label, $n, self::SOURCES[ $source ]['label'], implode( ', ', $ids ) );
				}
			}
		}
		return $lines;
	}

	/* =====================================================================
	 * Log
	 * ================================================================== */

	/**
	 * @return array[]
	 */
	public static function log() {
		$log = get_option( self::LOG, array() );
		return is_array( $log ) ? array_values( array_filter( $log, 'is_array' ) ) : array();
	}

	/**
	 * @param array $log Entries.
	 */
	private static function save_log( array $log ) {
		$log = array_values( $log );
		if ( false === get_option( self::LOG ) ) {
			add_option( self::LOG, $log, '', false );
		} else {
			update_option( self::LOG, $log, false );
		}
	}

	/**
	 * @param string $source yop or ts.
	 * @return int Distinct polls with log entries.
	 */
	public static function logged_polls( $source ) {
		$polls = array();
		foreach ( self::log() as $entry ) {
			if ( $source === $entry['source'] ) {
				$polls[ (int) $entry['poll_id'] ] = true;
			}
		}
		return count( $polls );
	}

	/* =====================================================================
	 * Saving lessons
	 * ================================================================== */

	/**
	 * Fresh from the database, bypassing the object cache.
	 *
	 * @param int    $post_id Post.
	 * @param string $field   post_content or the Divi meta key.
	 * @return array|null [ text, meta_id ] or null when there is none.
	 */
	private static function read_field( $post_id, $field ) {
		global $wpdb;
		if ( 'post_content' === $field ) {
			$text = $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
			return null === $text ? null : array( (string) $text, 0 );
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1", $post_id, $field ), ARRAY_A );
		return $row ? array( (string) $row['meta_value'], (int) $row['meta_id'] ) : null;
	}

	/**
	 * Like Flashcards' glossary import: a direct update, then a cache clean.
	 * No revision, post_modified unchanged, no save_post side effects.
	 *
	 * @param int    $post_id Post.
	 * @param string $field   post_content or the Divi meta key.
	 * @param int    $meta_id Meta row for the Divi copy.
	 * @param string $text    New text.
	 * @return bool
	 */
	private static function write_field( $post_id, $field, $meta_id, $text ) {
		global $wpdb;
		if ( 'post_content' === $field ) {
			$ok = $wpdb->update( $wpdb->posts, array( 'post_content' => $text ), array( 'ID' => $post_id ), array( '%s' ), array( '%d' ) );
			clean_post_cache( $post_id );
		} else {
			$ok = $wpdb->update( $wpdb->postmeta, array( 'meta_value' => $text ), array( 'meta_id' => $meta_id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			wp_cache_delete( $post_id, 'post_meta' );
		}
		return false !== $ok;
	}

	/**
	 * Swap one old poll's shortcode in one post (content, then any Divi
	 * copy) and log each replacement.
	 *
	 * @param string $source  yop or ts.
	 * @param int    $post_id Post.
	 * @param int    $old_id  Old poll ID.
	 * @param int    $poll_id New poll.
	 * @param string $new     New shortcode.
	 * @return true|string True, or why it failed.
	 */
	private static function swap_post( $source, $post_id, $old_id, $poll_id, $new ) {
		$tag     = self::SOURCES[ $source ]['tag'];
		$entries = array();
		$changed = false;

		foreach ( array( 'post_content', self::META_DIVI ) as $field ) {
			$current = self::read_field( $post_id, $field );
			if ( null === $current ) {
				if ( 'post_content' === $field ) {
					return 'The lesson could not be read.';
				}
				continue;
			}
			list( $text, $found ) = TBTPL_Import_Format::swap( $current[0], $tag, $old_id, $new );
			if ( ! $found ) {
				continue;
			}
			if ( ! self::write_field( $post_id, $field, $current[1], $text ) ) {
				if ( 'post_content' === $field ) {
					return 'The lesson could not be saved.';
				}
				// The lesson itself is converted; only Divi's backup copy isn't.
				break;
			}
			$changed = true;
			foreach ( $found as $old ) {
				$entries[] = array(
					'source'  => $source,
					'post_id' => $post_id,
					'field'   => $field,
					'old_id'  => $old_id,
					'old'     => $old,
					'new'     => $new,
					'poll_id' => $poll_id,
					'time'    => gmdate( 'Y-m-d H:i:s' ),
					'user'    => get_current_user_id(),
				);
			}
		}

		if ( $entries ) {
			self::save_log( array_merge( self::log(), $entries ) );
		}
		return $changed ? true : 'The old shortcode was no longer there.';
	}

	/* =====================================================================
	 * Import (T5)
	 * ================================================================== */

	/**
	 * Import one old poll.
	 *
	 * @param string $source yop or ts.
	 * @param int    $old_id Old poll ID.
	 * @param string $domain gi, pd, le or ''.
	 * @return array Result for the screen.
	 */
	public static function import_one( $source, $old_id, $domain ) {
		$result = array(
			'id'      => $old_id,
			'ok'      => false,
			'poll_id' => 0,
			'lessons' => 0,
			'votes'   => 0,
			'skipped' => 0,
			'failed'  => array(),
			'message' => '',
		);

		$lessons = array_values(
			array_filter(
				self::hits( $source, $old_id ),
				static function ( $hit ) {
					return self::LIBRARY_TYPE !== $hit['type'];
				}
			)
		);
		if ( ! $lessons ) {
			$result['message'] = 'No lesson uses it any more.';
			return $result;
		}

		$info = 'yop' === $source ? self::read_yop( array( $old_id ) ) : self::read_ts( array( $old_id ) );
		$info = $info[ $old_id ];
		if ( '' !== $info['problem'] ) {
			$result['message'] = 'Can’t import: ' . $info['problem'];
			return $result;
		}

		// 1. Reuse or create.
		$existing = self::existing_polls( $source );
		$created  = false;
		if ( isset( $existing[ $old_id ] ) ) {
			$poll_id = $existing[ $old_id ];
			if ( 'trash' === get_post_status( $poll_id ) ) {
				add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
				wp_untrash_post( $poll_id );
				remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );
			}
		} else {
			$title_id = TBTPL_Import_Format::pick_title( $lessons );
			$title    = '';
			foreach ( $lessons as $lesson ) {
				if ( $lesson['id'] === $title_id ) {
					$title = $lesson['title'];
				}
			}
			if ( '' === trim( $title ) ) {
				$title = sprintf( '%s %d', self::SOURCES[ $source ]['label'], $old_id );
			}
			$poll_id = TBTPL_Polls::api_create( $title, $info['questions'] );
			if ( is_wp_error( $poll_id ) ) {
				$result['message'] = $poll_id->get_error_message();
				return $result;
			}
			update_post_meta( $poll_id, self::META_SOURCE, $source . ':' . $old_id );
			$created = true;
		}
		$result['poll_id'] = $poll_id;

		// 2. TS totals, kept for the record.
		if ( 'ts' === $source ) {
			update_post_meta( $poll_id, self::META_COUNTS, wp_slash( wp_json_encode( $info['counts'] ) ) );
		}

		// 3. YOP votes, once per poll.
		if ( 'yop' === $source && ( $created || '' === (string) get_post_meta( $poll_id, self::META_MAX, true ) ) ) {
			$set      = self::yop_ballots( array( $old_id => $info ) );
			$set      = $set[ $old_id ];
			$imported = 0;
			$skipped  = $set['skipped'];
			foreach ( $set['ballots'] as $user_id => $ballot ) {
				$stored = TBTPL_DB::insert_ballot( $poll_id, (int) $user_id, $ballot['answers'], get_gmt_from_date( $ballot['date'] ) );
				if ( true === $stored ) {
					$imported++;
				} else {
					$skipped++;
				}
			}
			update_post_meta( $poll_id, self::META_MAX, $imported > 0 ? self::max_vote_id( $poll_id ) : 0 );
			$result['votes']   = $imported;
			$result['skipped'] = $skipped;
		}

		// 4–5. Swap the shortcode in every lesson and log it.
		$new = tbt_poll_shortcode( $poll_id, TBTPL_Polls::domain( $domain ) );
		foreach ( $lessons as $lesson ) {
			$saved = self::swap_post( $source, $lesson['id'], $old_id, $poll_id, $new );
			if ( true === $saved ) {
				$result['lessons']++;
			} else {
				$result['failed'][] = array(
					'post_id' => $lesson['id'],
					'title'   => $lesson['title'],
					'message' => $saved,
				);
			}
		}

		$result['ok'] = true;
		return $result;
	}

	/**
	 * @param int $poll_id Poll.
	 * @return int
	 */
	private static function max_vote_id( $poll_id ) {
		global $wpdb;
		$table = TBTPL_DB::table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$table} WHERE poll_id = %d", $poll_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/* =====================================================================
	 * Undo (T6)
	 * ================================================================== */

	/**
	 * Undo the newest polls in the log for this source, BATCH at a time.
	 *
	 * @param string $source yop or ts.
	 * @return array Result for the screen.
	 */
	public static function undo_batch( $source ) {
		global $wpdb;
		$log    = self::log();
		$result = array(
			'polls'     => 0,
			'lessons'   => 0,
			'trashed'   => array(),
			'kept'      => array(),
			'missing'   => array(),
			'remaining' => 0,
		);

		// The polls whose entries are newest, newest first.
		$polls = array();
		for ( $i = count( $log ) - 1; $i >= 0; $i-- ) {
			if ( $source === $log[ $i ]['source'] && ! in_array( (int) $log[ $i ]['poll_id'], $polls, true ) ) {
				$polls[] = (int) $log[ $i ]['poll_id'];
			}
		}
		$batch = array_slice( $polls, 0, self::BATCH );

		$done    = array();
		$missing = array();
		$lessons = array();
		for ( $i = count( $log ) - 1; $i >= 0; $i-- ) {
			$entry = $log[ $i ];
			if ( $source !== $entry['source'] || ! in_array( (int) $entry['poll_id'], $batch, true ) ) {
				continue;
			}
			$post_id = (int) $entry['post_id'];
			$field   = isset( $entry['field'] ) ? (string) $entry['field'] : 'post_content';
			$current = self::read_field( $post_id, $field );
			$text    = null === $current ? null : TBTPL_Import_Format::replace_first( $current[0], (string) $entry['new'], (string) $entry['old'] );

			if ( null === $text || ! self::write_field( $post_id, $field, $current[1], $text ) ) {
				// Edited by hand since the import, or gone: leave it as it is.
				$missing[ (int) $entry['poll_id'] ] = true;
				if ( 'post_content' === $field ) {
					$result['missing'][] = array(
						'post_id' => $post_id,
						'title'   => html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' ),
						'new'     => (string) $entry['new'],
					);
				}
			} elseif ( 'post_content' === $field ) {
				$lessons[ $post_id ] = true;
			}
			$done[] = $i;
		}

		foreach ( $done as $i ) {
			unset( $log[ $i ] );
		}
		self::save_log( $log );

		foreach ( $batch as $poll_id ) {
			$title = html_entity_decode( get_the_title( $poll_id ), ENT_QUOTES, 'UTF-8' );
			if ( isset( $missing[ $poll_id ] ) ) {
				$result['kept'][] = array(
					'poll_id' => $poll_id,
					'title'   => $title,
					'reason'  => 'a lesson no longer had its shortcode',
				);
				continue;
			}

			$table = TBTPL_DB::table();
			$max   = (int) get_post_meta( $poll_id, self::META_MAX, true );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$new_votes = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE poll_id = %d AND id > %d", $poll_id, $max ) );
			if ( $new_votes > 0 ) {
				$result['kept'][] = array(
					'poll_id' => $poll_id,
					'title'   => $title,
					'reason'  => 'students voted after the import',
				);
				continue;
			}

			// Only imported votes (or none): remove them so a new import
			// brings them back once, then trash the poll.
			TBTPL_DB::delete_for_poll( $poll_id );
			delete_post_meta( $poll_id, self::META_MAX );
			if ( 'trash' !== get_post_status( $poll_id ) ) {
				wp_trash_post( $poll_id );
			}
			$result['trashed'][] = array(
				'poll_id' => $poll_id,
				'title'   => $title,
			);
		}

		$result['polls']     = count( $batch );
		$result['lessons']   = count( $lessons );
		$result['remaining'] = self::logged_polls( $source );
		return $result;
	}

	/* =====================================================================
	 * REST
	 * ================================================================== */

	public static function routes() {
		$source = array(
			'required' => true,
			'type'     => 'string',
			'enum'     => array_keys( self::SOURCES ),
		);

		register_rest_route(
			TBTPL_Rest::NS,
			'/legacy/import',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rest_import' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'source' => $source,
					'items'  => array(
						'required' => true,
						'type'     => 'array',
						'maxItems' => self::BATCH,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'id'     => array( 'type' => 'integer' ),
								'domain' => array( 'type' => 'string' ),
							),
						),
					),
				),
			)
		);

		register_rest_route(
			TBTPL_Rest::NS,
			'/legacy/undo',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rest_undo' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'source'  => $source,
					'confirm' => array(
						'required' => true,
						'type'     => 'boolean',
					),
				),
			)
		);
	}

	/**
	 * @return true|WP_Error
	 */
	public static function can_manage() {
		if ( current_user_can( TBTPL_Polls::CAP ) ) {
			return true;
		}
		return new WP_Error( 'tbtpl_forbidden', __( 'Only administrators can import polls.', 'tbt-poll' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_import( WP_REST_Request $request ) {
		$source = (string) $request['source'];
		if ( ! self::tables_exist( $source ) ) {
			return new WP_Error( 'tbtpl_no_tables', sprintf( '%s’s tables were not found.', self::SOURCES[ $source ]['label'] ), array( 'status' => 400 ) );
		}

		$results = array();
		foreach ( (array) $request['items'] as $item ) {
			$old_id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			if ( ! $old_id ) {
				continue;
			}
			$domain = isset( $item['domain'] ) ? (string) $item['domain'] : '';
			try {
				$results[] = self::import_one( $source, $old_id, $domain );
			} catch ( \Throwable $e ) {
				error_log( 'TBT Poll: import of ' . $source . ':' . $old_id . ' failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				$results[] = array(
					'id'      => $old_id,
					'ok'      => false,
					'message' => 'Unexpected error; see the PHP error log.',
				);
			}
		}

		return rest_ensure_response(
			array(
				'results' => $results,
				'left'    => self::lessons_left( $source ),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_undo( WP_REST_Request $request ) {
		if ( true !== $request['confirm'] ) {
			return new WP_Error( 'tbtpl_confirm', 'Tick “I understand this puts the old shortcodes back” first.', array( 'status' => 400 ) );
		}
		$result         = self::undo_batch( (string) $request['source'] );
		$result['left'] = self::lessons_left( (string) $request['source'] );
		return rest_ensure_response( $result );
	}

	/* =====================================================================
	 * Screen (T1)
	 * ================================================================== */

	public static function menu() {
		$parent     = defined( 'TBT_HUB_SLUG' ) ? TBT_HUB_SLUG : 'edit.php?post_type=' . TBTPL_Polls::POST_TYPE;
		self::$hook = (string) add_submenu_page(
			$parent,
			__( 'Import old polls', 'tbt-poll' ),
			__( 'Import old polls', 'tbt-poll' ),
			TBTPL_Polls::CAP,
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * @param string $hook Current admin page.
	 */
	public static function assets( $hook ) {
		if ( '' === self::$hook || $hook !== self::$hook ) {
			return;
		}
		wp_enqueue_style( 'tbtpl-import', TBTPL_URL . 'assets/css/import.css', array(), TBTPL_VERSION );
		wp_enqueue_script( 'tbtpl-import', TBTPL_URL . 'assets/js/import.js', array(), TBTPL_VERSION, true );
		wp_add_inline_script(
			'tbtpl-import',
			'window.tbtplImport = ' . wp_json_encode(
				array(
					'root'     => esc_url_raw( rest_url( TBTPL_Rest::NS . '/legacy/' ) ),
					'nonce'    => wp_create_nonce( 'wp_rest' ),
					'source'   => self::tab(),
					'label'    => self::SOURCES[ self::tab() ]['label'],
					'batch'    => self::BATCH,
					'editBase' => admin_url( 'post.php?action=edit&post=' ),
					'undoTotal' => self::logged_polls( self::tab() ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * @return string yop or ts.
	 */
	private static function tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'yop'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		return isset( self::SOURCES[ $tab ] ) ? $tab : 'yop';
	}

	public static function render() {
		if ( ! current_user_can( TBTPL_Polls::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'tbt-poll' ) );
		}
		$tab   = self::tab();
		$label = self::SOURCES[ $tab ]['label'];
		$base  = menu_page_url( self::PAGE, false );
		?>
		<div class="wrap tbtpl-imp">
			<h1><?php esc_html_e( 'Import old polls', 'tbt-poll' ); ?></h1>
			<nav class="nav-tab-wrapper">
				<?php
				foreach ( self::SOURCES as $key => $source ) {
					$left = self::tables_exist( $key ) ? self::lessons_left( $key ) : 0;
					printf(
						'<a href="%s" class="nav-tab%s">%s <span class="count">(%s)</span></a>',
						esc_url( add_query_arg( 'tab', $key, $base ) ),
						$key === $tab ? ' nav-tab-active' : '',
						esc_html( $source['label'] ),
						esc_html( sprintf( _n( '%s lesson left', '%s lessons left', $left, 'tbt-poll' ), number_format_i18n( $left ) ) )
					);
				}
				?>
			</nav>
			<?php
			if ( ! self::tables_exist( $tab ) ) {
				printf( '<p>%s</p>', esc_html( sprintf( '%s’s tables were not found. Nothing to import.', $label ) ) );
				self::render_undo( $tab );
				echo '</div>';
				return;
			}
			$scan = self::scan( $tab );
			self::render_scan( $tab, $scan );
			self::render_undo( $tab );
			?>
		</div>
		<?php
	}

	/**
	 * @param string $tab  yop or ts.
	 * @param array  $scan scan() result.
	 */
	private static function render_scan( $tab, array $scan ) {
		$label  = self::SOURCES[ $tab ]['label'];
		$counts = $scan['counts'];
		$total  = count( $scan['rows'] );
		$chips  = array(
			'all'      => array( 'All', $total ),
			'ready'    => array( 'Ready', $counts['ready'] ),
			'imported' => array( 'Imported', $counts['imported'] ),
			'cant'     => array( 'Can’t import', $counts['cant'] ),
		);
		?>
		<div id="tbtpl-imp-notice" aria-live="polite"></div>

		<ul class="subsubsub tbtpl-imp-chips">
			<?php
			$last = array_key_last( $chips );
			foreach ( $chips as $key => $chip ) {
				printf(
					'<li><a href="#" data-filter="%s"%s>%s <span class="count">(<span data-count="%s">%d</span>)</span></a>%s</li>',
					esc_attr( $key ),
					'all' === $key ? ' class="current" aria-current="page"' : '',
					esc_html( $chip[0] ),
					esc_attr( $key ),
					(int) $chip[1],
					$key === $last ? '' : ' |'
				);
			}
			?>
		</ul>
		<p class="tbtpl-imp-countline"></p>

		<table class="widefat striped tbtpl-imp-table">
			<thead>
				<tr>
					<td class="check-column"><input type="checkbox" class="tbtpl-imp-all" aria-label="<?php esc_attr_e( 'Select all ready polls', 'tbt-poll' ); ?>"></td>
					<th scope="col"><?php esc_html_e( 'ID', 'tbt-poll' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Poll', 'tbt-poll' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Votes', 'tbt-poll' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Used in', 'tbt-poll' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Domain', 'tbt-poll' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'tbt-poll' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				if ( ! $scan['rows'] ) {
					printf( '<tr><td colspan="7">%s</td></tr>', esc_html( sprintf( 'No lesson uses a %s poll.', $label ) ) );
				}
				foreach ( $scan['rows'] as $row ) {
					self::render_row( $row );
				}
				?>
			</tbody>
		</table>

		<p class="tbtpl-imp-actions">
			<button type="button" class="button button-primary tbtpl-imp-go"><?php esc_html_e( 'IMPORT SELECTED', 'tbt-poll' ); ?></button>
		</p>
		<div class="tbtpl-imp-progress" hidden>
			<progress max="100" value="0"></progress>
			<span class="tbtpl-imp-progress-text"></span>
		</div>

		<?php
		if ( $scan['library'] ) {
			echo '<h2>' . esc_html__( 'Library templates (not changed)', 'tbt-poll' ) . '</h2><ul class="tbtpl-imp-list">';
			foreach ( $scan['library'] as $item ) {
				printf(
					'<li><a href="%s">%s</a> (%d): %s %s</li>',
					esc_url( (string) get_edit_post_link( $item['id'] ) ),
					esc_html( $item['title'] ),
					(int) $item['id'],
					esc_html( $label ),
					esc_html( implode( ', ', $item['ids'] ) )
				);
			}
			echo '</ul>';
		}
		if ( $scan['widgets'] ) {
			echo '<h2>' . esc_html__( 'Widgets (not changed)', 'tbt-poll' ) . '</h2><ul class="tbtpl-imp-list">';
			foreach ( $scan['widgets'] as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			echo '</ul>';
		}

		printf(
			'<p class="tbtpl-imp-summary">%s</p>',
			esc_html(
				sprintf(
					'%1$s · %2$s · %3$d ready · %4$d can’t import · %5$d imported',
					sprintf( _n( '%s lesson', '%s lessons', $scan['lessons'], 'tbt-poll' ), number_format_i18n( $scan['lessons'] ) ),
					sprintf( '%d %s %s', $total, 'yop' === $tab ? 'YOP' : 'TS', 1 === $total ? 'poll' : 'polls' ),
					$counts['ready'],
					$counts['cant'],
					$counts['imported']
				)
			)
		);
	}

	/**
	 * @param array $row A scan() row.
	 */
	private static function render_row( array $row ) {
		$ready = 'ready' === $row['status'];
		?>
		<tr data-status="<?php echo esc_attr( $row['status'] ); ?>" data-id="<?php echo esc_attr( (string) $row['id'] ); ?>">
			<th scope="row" class="check-column">
				<input type="checkbox" class="tbtpl-imp-cb" value="<?php echo esc_attr( (string) $row['id'] ); ?>" <?php checked( $ready ); ?> <?php disabled( ! $ready ); ?> aria-label="<?php echo esc_attr( sprintf( 'Import poll %d', $row['id'] ) ); ?>">
			</th>
			<td><?php echo esc_html( (string) $row['id'] ); ?></td>
			<td class="tbtpl-imp-poll">
				<?php
				if ( ! $row['questions'] ) {
					echo '—';
				}
				foreach ( $row['questions'] as $question ) {
					$max    = TBTPL_Format::max_of( $question );
					$marker = 0 === $max ? ' (choose any)' : ( $max >= 2 ? ' (choose up to ' . $max . ')' : '' );
					printf( '<div class="tbtpl-imp-q">%s</div>', esc_html( ( '' !== $question['q'] ? $question['q'] : '(empty)' ) . $marker ) );
					if ( $question['a'] ) {
						echo '<ol class="tbtpl-imp-a">';
						foreach ( $question['a'] as $answer ) {
							printf( '<li>%s</li>', esc_html( '' !== $answer ? $answer : '(empty)' ) );
						}
						echo '</ol>';
					}
				}
				?>
			</td>
			<td><?php echo esc_html( '' !== $row['votes'] ? $row['votes'] : '—' ); ?></td>
			<td>
				<?php
				$links = array();
				foreach ( $row['lessons'] as $lesson ) {
					$state   = ( '' !== $lesson['status'] && 'publish' !== $lesson['status'] ) ? ' (' . $lesson['status'] . ')' : '';
					$links[] = sprintf(
						'<a href="%s">%s</a>%s',
						esc_url( (string) get_edit_post_link( $lesson['id'] ) ),
						esc_html( '' !== $lesson['title'] ? $lesson['title'] : '#' . $lesson['id'] ),
						esc_html( $state )
					);
				}
				echo $links ? implode( '<br>', $links ) : '—'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				?>
			</td>
			<td>
				<select class="tbtpl-imp-domain" <?php disabled( ! $ready ); ?> aria-label="<?php echo esc_attr( sprintf( 'Domain for poll %d', $row['id'] ) ); ?>">
					<?php
					foreach ( array( 'gi' => 'gi', 'pd' => 'pd', 'le' => 'le', '' => 'none' ) as $value => $name ) {
						printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $row['domain'], $value, false ), esc_html( $name ) );
					}
					?>
				</select>
			</td>
			<td class="tbtpl-imp-status">
				<?php
				if ( 'ready' === $row['status'] ) {
					echo '<strong>' . esc_html__( 'Ready', 'tbt-poll' ) . '</strong>';
					if ( $row['poll_id'] ) {
						printf( '<br><span class="description">%s</span>', esc_html( sprintf( 'reuses poll #%d', $row['poll_id'] ) ) );
					}
				} elseif ( 'imported' === $row['status'] ) {
					printf(
						'<strong>%s</strong> <a href="%s">%s</a>',
						esc_html__( 'Imported →', 'tbt-poll' ),
						esc_url( (string) get_edit_post_link( $row['poll_id'] ) ),
						esc_html( sprintf( 'poll #%d', $row['poll_id'] ) )
					);
				} else {
					printf( '<strong>%s</strong> %s', esc_html__( 'Can’t import:', 'tbt-poll' ), esc_html( $row['reason'] ) );
				}
				?>
			</td>
		</tr>
		<?php
	}

	/**
	 * @param string $tab yop or ts.
	 */
	private static function render_undo( $tab ) {
		$polls = self::logged_polls( $tab );
		if ( ! $polls ) {
			return;
		}
		?>
		<div class="tbtpl-imp-undo">
			<h2><?php esc_html_e( 'Undo import', 'tbt-poll' ); ?></h2>
			<p>
				<?php
				echo esc_html(
					sprintf(
						'%d imported %s can be undone. Each lesson gets its old shortcode back; a poll with only imported votes goes to the Trash, a poll students voted in since is kept.',
						$polls,
						1 === $polls ? 'poll' : 'polls'
					)
				);
				?>
			</p>
			<p>
				<label><input type="checkbox" class="tbtpl-imp-undo-ok"> <?php esc_html_e( 'I understand this puts the old shortcodes back', 'tbt-poll' ); ?></label>
			</p>
			<p><button type="button" class="button tbtpl-imp-undo-go" disabled><?php esc_html_e( 'UNDO IMPORT', 'tbt-poll' ); ?></button></p>
		</div>
		<?php
	}
}
