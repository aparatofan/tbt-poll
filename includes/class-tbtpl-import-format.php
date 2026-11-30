<?php
/**
 * Pure helpers for importing old polls (TS Poll and YOP Poll): text
 * cleaning, the title rule, mapping a YOP ballot and finding the old
 * shortcodes in lesson content.
 *
 * No WordPress calls, so tests/test-import-format.php can run it without
 * WordPress. Change the tests with it.
 */

defined( 'ABSPATH' ) || exit;

class TBTPL_Import_Format {

	/**
	 * The quote forms a shortcode attribute may carry after the editor and
	 * wptexturize() have been at it.
	 */
	const QUOTES = array( '"', "'", '“', '”', '″', '&#8220;', '&#8221;', '&#8243;', '&quot;' );

	/**
	 * Decode entities, strip tags, collapse whitespace, trim.
	 * (wp_unslash() is applied before, in WordPress code.)
	 *
	 * @param string $s Raw text from an old plugin's table.
	 * @return string
	 */
	public static function clean_text( string $s ): string {
		// Like wp_strip_all_tags(): drop script and style with their content.
		$s = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $s );
		$s = strip_tags( $s );
		$s = html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		// Tags that were stored encoded (&lt;b&gt;) come out as tags here.
		$s = strip_tags( $s );
		$s = str_replace( "\xC2\xA0", ' ', $s );
		$s = (string) preg_replace( '/\s+/u', ' ', $s );
		return trim( $s );
	}

	/**
	 * Remove a leading question number: "1. ", "2) ", "Q3. ", "2: ".
	 * Four-digit numbers ("1984 was…") are text.
	 *
	 * @param string $q Question.
	 * @return string
	 */
	public static function strip_question_number( string $q ): string {
		return (string) preg_replace( '/^\s*(?:Q\s*)?\d{1,2}\s*[.):]\s+/iu', '', $q );
	}

	/**
	 * Remove a leading answer letter A–H followed by "." or ")".
	 * A letter with no "." or ")" after it is text ("A fast").
	 *
	 * @param string $a Answer.
	 * @return string
	 */
	public static function strip_answer_letter( string $a ): string {
		return (string) preg_replace( '/^\s*[A-Ha-h]\s*[.)]\s+/u', '', $a );
	}

	/**
	 * clean_text(), then strip_question_number().
	 *
	 * @param string $q Raw question.
	 * @return string
	 */
	public static function clean_question( string $q ): string {
		return trim( self::strip_question_number( self::clean_text( $q ) ) );
	}

	/**
	 * clean_text(), then strip_answer_letter().
	 *
	 * @param string $a Raw answer.
	 * @return string
	 */
	public static function clean_answer( string $a ): string {
		return trim( self::strip_answer_letter( self::clean_text( $a ) ) );
	}

	/**
	 * The lesson whose title names the poll: the lowest ID without
	 * `darmowa-lekcja` in its slug, else the lowest ID.
	 *
	 * @param array $lessons [ [ 'id' => int, 'slug' => string ], … ].
	 * @return int 0 for none.
	 */
	public static function pick_title( array $lessons ): int {
		$best_plain = 0;
		$best_any   = 0;
		foreach ( $lessons as $lesson ) {
			$id   = isset( $lesson['id'] ) ? (int) $lesson['id'] : 0;
			$slug = isset( $lesson['slug'] ) ? (string) $lesson['slug'] : '';
			if ( $id <= 0 ) {
				continue;
			}
			if ( 0 === $best_any || $id < $best_any ) {
				$best_any = $id;
			}
			if ( false === stripos( rawurldecode( $slug ), 'darmowa-lekcja' ) && ( 0 === $best_plain || $id < $best_plain ) ) {
				$best_plain = $id;
			}
		}
		return $best_plain ? $best_plain : $best_any;
	}

	/**
	 * Map one YOP ballot to TBT Poll answers.
	 *
	 * @param array $details      The ballot's votes_details rows as [ [ element_id, answer_id ], … ].
	 * @param array $question_ids Active element IDs in `sorder` order.
	 * @param array $answer_ids   [ element_id => [ answer_id, … ] ], active answers in `sorder` order.
	 * @return int[]|null [ q0 => a, q1 => a, … ] (0-based), or null unless every
	 *                    question has exactly one known answer.
	 */
	public static function map_yop_vote( array $details, array $question_ids, array $answer_ids ): ?array {
		if ( ! $question_ids ) {
			return null;
		}

		$given = array();
		foreach ( $details as $row ) {
			$row = array_values( (array) $row );
			if ( count( $row ) < 2 ) {
				continue;
			}
			$given[ (int) $row[0] ][] = (int) $row[1];
		}

		$out = array();
		foreach ( array_values( $question_ids ) as $q => $element_id ) {
			$element_id = (int) $element_id;
			if ( ! isset( $given[ $element_id ] ) || 1 !== count( $given[ $element_id ] ) ) {
				return null;
			}
			$known = isset( $answer_ids[ $element_id ] ) ? array_map( 'intval', array_values( (array) $answer_ids[ $element_id ] ) ) : array();
			$a     = array_search( $given[ $element_id ][0], $known, true );
			if ( false === $a ) {
				return null;
			}
			$out[ $q ] = (int) $a;
		}
		return $out;
	}

	/**
	 * A yes/no setting from a YOP element's unserialized meta_data, looked
	 * up by key without regard to case.
	 *
	 * @param mixed  $meta Unserialized meta.
	 * @param string $key  e.g. allowMultipleAnswers.
	 * @return bool
	 */
	public static function yop_flag( $meta, string $key ): bool {
		if ( ! is_array( $meta ) ) {
			return false;
		}
		foreach ( $meta as $k => $v ) {
			if ( 0 === strcasecmp( (string) $k, $key ) ) {
				if ( is_bool( $v ) ) {
					return $v;
				}
				return in_array( strtolower( trim( (string) $v ) ), array( 'yes', '1', 'true', 'on' ), true );
			}
		}
		return false;
	}

	/**
	 * The quote alternation used inside the shortcode regexes.
	 *
	 * @return string
	 */
	private static function quote_alt(): string {
		return '(?:' . implode(
			'|',
			array_map(
				static function ( $q ) {
					return preg_quote( $q, '/' );
				},
				self::QUOTES
			)
		) . ')';
	}

	/**
	 * A regex (with delimiters) matching `[tag id="N" …]` for this ID only,
	 * whatever the quotes.
	 *
	 * @param string $tag Shortcode tag, e.g. yop_poll.
	 * @param int    $id  Old poll ID.
	 * @return string
	 */
	public static function shortcode_regex( string $tag, int $id ): string {
		$q = self::quote_alt();
		return '/\[(' . preg_quote( $tag, '/' ) . ')\s+id\s*=\s*' . $q . '?' . $id . $q . '?(?=[\s\]])[^\]]*\]/u';
	}

	/**
	 * Every old poll ID used with this tag in the content, in order, unique.
	 *
	 * @param string $content Post content.
	 * @param string $tag     Shortcode tag.
	 * @return int[]
	 */
	public static function find_ids( string $content, string $tag ): array {
		$q = self::quote_alt();
		if ( ! preg_match_all( '/\[' . preg_quote( $tag, '/' ) . '\s+id\s*=\s*' . $q . '?(\d+)' . $q . '?(?=[\s\]])[^\]]*\]/u', $content, $m ) ) {
			return array();
		}
		return array_values( array_unique( array_map( 'intval', $m[1] ) ) );
	}

	/**
	 * Replace every shortcode for this old poll with the new one.
	 *
	 * @param string $content Post content.
	 * @param string $tag     Old tag.
	 * @param int    $id      Old poll ID.
	 * @param string $new     New shortcode.
	 * @return array{0:string,1:string[]} The new content and the exact texts replaced.
	 */
	public static function swap( string $content, string $tag, int $id, string $new ): array {
		$found = array();
		$out   = preg_replace_callback(
			self::shortcode_regex( $tag, $id ),
			static function ( $m ) use ( &$found, $new ) {
				$found[] = $m[0];
				return $new;
			},
			$content
		);
		return array( null === $out ? $content : $out, null === $out ? array() : $found );
	}

	/**
	 * Replace the first occurrence of $search only.
	 *
	 * @param string $content Content.
	 * @param string $search  Exact text.
	 * @param string $replace Replacement.
	 * @return string|null Null when $search isn't there.
	 */
	public static function replace_first( string $content, string $search, string $replace ): ?string {
		if ( '' === $search ) {
			return null;
		}
		$pos = strpos( $content, $search );
		if ( false === $pos ) {
			return null;
		}
		return substr_replace( $content, $replace, $pos, strlen( $search ) );
	}

	/**
	 * The domain a category path suggests.
	 *
	 * @param string $slug Top-level category slug.
	 * @param string $name Top-level category name.
	 * @return string pd, le or gi.
	 */
	public static function domain_for( string $slug, string $name ): string {
		$hay = strtolower( $slug . ' ' . $name );
		if ( false !== strpos( $hay, 'personal' ) ) {
			return 'pd';
		}
		if ( false !== strpos( $hay, 'english' ) ) {
			return 'le';
		}
		return 'gi';
	}
}
