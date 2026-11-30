<?php
/**
 * Standalone tests for TBTPL_Import_Format. WordPress is not loaded.
 *
 * Run: php tests/test-import-format.php
 */
error_reporting( E_ALL );
define( 'ABSPATH', __DIR__ . '/' );

require __DIR__ . '/../includes/class-tbtpl-import-format.php';

$pass = 0;
$fail = 0;
function ok( $cond, $label ) {
	global $pass, $fail;
	if ( $cond ) {
		$pass++;
	} else {
		$fail++;
		echo "FAIL: {$label}\n";
	}
}
function same( $actual, $expected, $label ) {
	ok( $actual === $expected, $label . ( $actual === $expected ? '' : "\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) ) );
}

$F = 'TBTPL_Import_Format';

/* ---------- strip_question_number() ---------- */

same( $F::strip_question_number( '1. Do you think it works?' ), 'Do you think it works?', '1. prefix' );
same( $F::strip_question_number( '2) Why not?' ), 'Why not?', '2) prefix' );
same( $F::strip_question_number( 'Q3. How often?' ), 'How often?', 'Q3. prefix' );
same( $F::strip_question_number( '10. Ten questions?' ), 'Ten questions?', '10. prefix' );
same( $F::strip_question_number( '2: Old style?' ), 'Old style?', '2: prefix (old YOP questions)' );
same( $F::strip_question_number( '1984 was a good year?' ), '1984 was a good year?', 'a year is text' );
same( $F::strip_question_number( 'No number here?' ), 'No number here?', 'no number' );

/* ---------- strip_answer_letter() ---------- */

same( $F::strip_answer_letter( 'A. Mostly positive' ), 'Mostly positive', 'A. prefix' );
same( $F::strip_answer_letter( 'b) No' ), 'No', 'b) prefix' );
same( $F::strip_answer_letter( 'A fast learner' ), 'A fast learner', 'A without . or ) is text' );
same( $F::strip_answer_letter( "I don't know" ), "I don't know", "I don't know unchanged" );
same( $F::strip_answer_letter( 'H. Eighth' ), 'Eighth', 'H. prefix' );
same( $F::strip_answer_letter( 'I. Not a letter we strip' ), 'I. Not a letter we strip', 'I. is past H' );

/* ---------- strip_answer_numbers() ---------- */

same( $F::strip_answer_numbers( array( '1. A', '2. B', '3. C' ) ), array( 'A', 'B', 'C' ), 'all numbered → stripped' );
same( $F::strip_answer_numbers( array( '1. Talk like a human, not a business', '2. Cut complexity' ) ), array( 'Talk like a human, not a business', 'Cut complexity' ), 'poll 7 style' );
same( $F::strip_answer_numbers( array( '1. A', 'B', '3. C' ) ), array( '1. A', 'B', '3. C' ), 'one unnumbered → unchanged' );
same( $F::strip_answer_numbers( array( '1–3 hours', '3–5 hours', 'More than 5 hours' ) ), array( '1–3 hours', '3–5 hours', 'More than 5 hours' ), 'ranges → unchanged' );
same( $F::strip_answer_numbers( array( '1–3 hours', '5–6 hours' ) ), array( '1–3 hours', '5–6 hours' ), 'all ranges, no prefix → unchanged' );
same( $F::strip_answer_numbers( array( '1) x', '2) y' ) ), array( 'x', 'y' ), '1) 2) → stripped' );
same( $F::strip_answer_numbers( array( '1: x', '2: y' ) ), array( 'x', 'y' ), '1: 2: → stripped' );
same( $F::strip_answer_numbers( array() ), array(), 'no answers' );

/* ---------- clean_question() ---------- */

same( $F::clean_question( 'A. Which example of biomimicry is best?' ), 'Which example of biomimicry is best?', 'question letter stripped' );
same( $F::clean_question( 'A fast is good?' ), 'A fast is good?', 'A without . stays' );
same( $F::clean_question( 'I think so?' ), 'I think so?', 'I think stays' );
same( $F::clean_question( '1. Do you agree?' ), 'Do you agree?', 'number still stripped' );

/* ---------- clean_text() ---------- */

same( $F::clean_text( 'Don&#8217;t &amp; won&#039;t' ), 'Don’t & won\'t', 'entities decoded' );
same( $F::clean_text( '<p>Grab <strong>my</strong> phone</p>' ), 'Grab my phone', 'tags stripped' );
same( $F::clean_text( "  Too   many \n spaces\t " ), 'Too many spaces', 'whitespace collapsed' );
same( $F::clean_text( "Non&nbsp;breaking" ), 'Non breaking', 'nbsp becomes a space' );
same( $F::clean_text( '<script>alert(1)</script>Safe' ), 'Safe', 'script content dropped' );
same( $F::clean_answer( 'A. Grab my phone&nbsp;immediately' ), 'Grab my phone immediately', 'clean_answer' );
same( $F::clean_question( '<b>1. How do you&#8230;</b>' ), 'How do you…', 'clean_question' );

/* ---------- pick_title() ---------- */

same( $F::pick_title( array( array( 'id' => 42, 'slug' => 'stress' ) ) ), 42, 'one lesson' );
same(
	$F::pick_title(
		array(
			array( 'id' => 10, 'slug' => 'stress-darmowa-lekcja' ),
			array( 'id' => 50, 'slug' => 'stress' ),
		)
	),
	50,
	'the lesson, not its darmowa-lekcja copy'
);
same(
	$F::pick_title(
		array(
			array( 'id' => 90, 'slug' => 'b' ),
			array( 'id' => 30, 'slug' => 'a' ),
		)
	),
	30,
	'two ordinary lessons: lowest ID'
);
same( $F::pick_title( array( array( 'id' => 7, 'slug' => 'darmowa-lekcja-x' ) ) ), 7, 'only a darmowa-lekcja copy' );
same( $F::pick_title( array() ), 0, 'no lessons' );

/* ---------- map_yop_vote() ---------- */

// Poll with questions 501, 502, 503 (sorder order), answers per question.
$qids    = array( 501, 502, 503 );
$answers = array(
	501 => array( 9001, 9002, 9003 ),
	502 => array( 9011, 9012, 9013, 9014 ),
	503 => array( 9021, 9022, 9023 ),
);

same( $F::map_yop_vote( array( array( 501, 9002 ), array( 502, 9014 ), array( 503, 9021 ) ), $qids, $answers ), array( 1, 3, 0 ), 'a full vote' );
same( $F::map_yop_vote( array( array( 503, 9021 ), array( 501, 9002 ), array( 502, 9014 ) ), $qids, $answers ), array( 1, 3, 0 ), 'rows in any order' );
same( $F::map_yop_vote( array( array( '501', '9001' ), array( '502', '9011' ), array( '503', '9021' ) ), $qids, $answers ), array( 0, 0, 0 ), 'string IDs from $wpdb' );
same( $F::map_yop_vote( array( array( 501, 9002 ), array( 503, 9021 ) ), $qids, $answers ), null, 'a missing question → null' );
same( $F::map_yop_vote( array( array( 501, 9002 ), array( 501, 9003 ), array( 502, 9014 ), array( 503, 9021 ) ), $qids, $answers ), null, 'two answers on one question → null' );
same( $F::map_yop_vote( array( array( 501, 9999 ), array( 502, 9014 ), array( 503, 9021 ) ), $qids, $answers ), null, 'an unknown answer ID → null' );
same( $F::map_yop_vote( array( array( 501, 9011 ), array( 502, 9014 ), array( 503, 9021 ) ), $qids, $answers ), null, "another question's answer → null" );
same( $F::map_yop_vote( array( array( 400, 1 ), array( 501, 9002 ), array( 502, 9014 ), array( 503, 9021 ) ), $qids, $answers ), array( 1, 3, 0 ), 'a row for a deleted question is ignored' );
same( $F::map_yop_vote( array(), array(), array() ), null, 'no questions → null' );

/* ---------- map_yop_vote(): multi-choice (0.3.0) ---------- */

// 502 is "choose up to 2", 503 "choose any".
$maxes = array( 502 => 2, 503 => 0 );
same( $F::map_yop_vote( array( array( 501, 9002 ), array( 502, 9014 ), array( 502, 9011 ), array( 503, 9021 ), array( 503, 9022 ), array( 503, 9023 ) ), $qids, $answers, $maxes ), array( 1, array( 0, 3 ), array( 0, 1, 2 ) ), 'multi-choice votes map to sorted arrays' );
same( $F::map_yop_vote( array( array( 501, 9002 ), array( 502, 9012 ), array( 503, 9021 ) ), $qids, $answers, $maxes ), array( 1, array( 1 ), array( 0 ) ), 'one pick on a multi-choice question' );
same( $F::map_yop_vote( array( array( 501, 9002 ), array( 502, 9011 ), array( 502, 9012 ), array( 502, 9013 ), array( 503, 9021 ) ), $qids, $answers, $maxes ), null, 'over the limit → null' );
same( $F::map_yop_vote( array( array( 501, 9002 ), array( 501, 9003 ), array( 502, 9011 ), array( 503, 9021 ) ), $qids, $answers, $maxes ), null, 'one-answer question with two rows → null' );
same( $F::map_yop_vote( array( array( 501, 9002 ), array( 502, 9011 ), array( 502, 9999 ), array( 503, 9021 ) ), $qids, $answers, $maxes ), null, 'unknown multi answer → null' );
same( $F::map_yop_vote( array( array( 501, 9002 ), array( 503, 9021 ) ), $qids, $answers, $maxes ), null, 'missing multi question → null' );
same( $F::map_yop_vote( array( array( 501, 9002 ), array( 502, 9011 ), array( 502, 9011 ), array( 503, 9021 ) ), $qids, $answers, $maxes ), array( 1, array( 0 ), array( 0 ) ), 'a repeated row counts once' );

/* ---------- yop_max() (keys from Phase 0.4) ---------- */

$yop = static function ( $multi, $maxim ) {
	return array( 'allowMultipleAnswers' => $multi, 'multipleAnswersMinim' => '1', 'multipleAnswersMaxim' => $maxim, 'answersDisplay' => 'vertical' );
};
same( $F::yop_max( $yop( 'no', '3' ), 7 ), 1, 'multiple answers off → one answer' );
same( $F::yop_max( $yop( 'yes', '3' ), 7 ), 3, 'up to 3 of 7 (Will Smith, #88)' );
same( $F::yop_max( $yop( 'yes', '10' ), 10 ), 0, 'maximum = answers → any' );
same( $F::yop_max( $yop( 'yes', '12' ), 12 ), 0, 'maximum ≥ answers → any (#110)' );
same( $F::yop_max( $yop( 'yes', '1' ), 6 ), 1, 'maximum 1 → one answer (#172)' );
same( $F::yop_max( $yop( 'yes', '' ), 6 ), 0, 'no maximum → any' );
same( $F::yop_max( $yop( 'yes', '0' ), 6 ), 0, 'maximum 0 → any' );
same( $F::yop_max( array( 'allowMultipleAnswers' => 'yes' ), 6 ), 0, 'maximum key missing → any' );
same( $F::yop_max( null, 6 ), 1, 'unreadable meta → one answer' );

/* ---------- yop_flag() ---------- */

same( $F::yop_flag( array( 'allowMultipleAnswers' => 'yes' ), 'allowMultipleAnswers' ), true, 'flag yes' );
same( $F::yop_flag( array( 'allowmultipleanswers' => 'no' ), 'allowMultipleAnswers' ), false, 'flag no, any case' );
same( $F::yop_flag( array( 'isRequired' => 'yes' ), 'allowOtherAnswers' ), false, 'flag missing' );
same( $F::yop_flag( 'not an array', 'allowOtherAnswers' ), false, 'meta not an array' );

/* ---------- shortcode_regex() / find_ids() / swap() ---------- */

$re = $F::shortcode_regex( 'yop_poll', 203 );
ok( 1 === preg_match( $re, 'x [yop_poll id="203"] y' ), 'straight double quotes' );
ok( 1 === preg_match( $re, "[yop_poll id='203']" ), 'single quotes' );
ok( 1 === preg_match( $re, '[yop_poll id=”203″]' ), 'curly quotes' );
ok( 1 === preg_match( $re, '[yop_poll id=&#8221;203&#8243;]' ), 'curly quotes as entities' );
ok( 1 === preg_match( $re, '[yop_poll id=&quot;203&quot;]' ), '&quot; quotes' );
ok( 1 === preg_match( $re, '[yop_poll id=203]' ), 'no quotes' );
ok( 1 === preg_match( $re, '[yop_poll id="203" tracking_id="x"]' ), 'extra attributes' );
ok( 0 === preg_match( $re, '[yop_poll id="2030"]' ), 'id 2030 is not 203' );
ok( 0 === preg_match( $re, '[yop_poll id="1203"]' ), 'id 1203 is not 203' );
ok( 0 === preg_match( $re, '[yop_poll_archive id="203"]' ), 'another tag' );
ok( 1 === preg_match( $F::shortcode_regex( 'Total_Soft_Poll', 12 ), '<p>[Total_Soft_Poll id="12"]</p>' ), 'TS tag' );

same( $F::find_ids( '[yop_poll id="5"] and [yop_poll id=”7″] and [yop_poll id="5"]', 'yop_poll' ), array( 5, 7 ), 'find_ids unique, in order' );
same( $F::find_ids( '[Total_Soft_Poll id="3"]', 'yop_poll' ), array(), 'find_ids other tag' );

list( $out, $found ) = $F::swap( 'a [yop_poll id="203"] b [yop_poll id="2030"]', 'yop_poll', 203, '[tbt_poll id="9" domain="pd"]' );
same( $out, 'a [tbt_poll id="9" domain="pd"] b [yop_poll id="2030"]', 'swap replaces only 203' );
same( $found, array( '[yop_poll id="203"]' ), 'swap reports the exact old text' );

same( $F::replace_first( 'x [tbt_poll id="9"] y [tbt_poll id="9"]', '[tbt_poll id="9"]', '[yop_poll id="203"]' ), 'x [yop_poll id="203"] y [tbt_poll id="9"]', 'replace_first: first match only' );
same( $F::replace_first( 'nothing here', '[tbt_poll id="9"]', 'x' ), null, 'replace_first: not found' );

/* ---------- domain_from_paths() ---------- */

same( $F::domain_from_paths( array( 'VIP>LEARNING ENGLISH>Business English' ) ), 'le', 'Learning English under VIP → le' );
same( $F::domain_from_paths( array( 'PERSONAL DEVELOPMENT>Personal productivity' ) ), 'pd', 'Personal Development → pd' );
same( $F::domain_from_paths( array( 'VIP>GENERAL INTEREST>Culture' ) ), 'gi', 'General Interest → gi' );
same( $F::domain_from_paths( array( 'darmowa lekcja', 'VIP>LEARNING ENGLISH>Everyday English' ) ), 'le', 'a darmowa lekcja label first, then Learning English → le' );
same( $F::domain_from_paths( array( 'VIP>BUSINESS SKILLS>Persuasive Presentations' ) ), 'gi', 'Business Skills → gi' );
same( $F::domain_from_paths( array( 'vip>learning-english>business-english' ) ), 'le', 'slugs match too' );
same( $F::domain_from_paths( array( 'VIP>LEARNING ENGLISH>Everyday English', 'PERSONAL DEVELOPMENT>Habits' ) ), 'pd', 'personal wins over english' );
same( $F::domain_from_paths( array() ), 'gi', 'no paths → gi' );

echo "\n{$pass} passed, {$fail} failed\n";
exit( $fail ? 1 : 0 );
