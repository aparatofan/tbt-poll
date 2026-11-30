<?php
/**
 * Standalone tests for TBTPL_Format: parse, validate, same_shape, to_text,
 * percentages, the multi-choice helpers (0.3.0), ballot() and the picks bitmask. WordPress is not loaded.
 *
 * Run: php tests/test-format.php
 */
error_reporting( E_ALL );
define( 'ABSPATH', __DIR__ . '/' );

require __DIR__ . '/../includes/class-tbtpl-format.php';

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
function first_problem( $questions ) {
	$r = TBTPL_Format::validate( $questions );
	return true === $r ? true : $r[0];
}

/* ---------- parse() ---------- */

$stress = <<<TXT
After watching this video, which insight about stress do you find most surprising?
A. That believing stress is harmful can be more dangerous than the stress itself.
B. That viewing your stress response as helpful changes how your body actually reacts.
C. That oxytocin is released as part of the stress response, not only when we hug someone.
D. That caring for others can completely cancel out the harmful effects of stress.
Which of Kelly McGonigal’s ideas do you think would help you the most?
A. Treating a pounding heart as a sign that the body is preparing me for a challenge.
B. Reaching out to others when I feel under pressure instead of bottling things up.
C. Helping someone else when I’m stressed rather than focusing only on myself.
D. Chasing meaning in life instead of trying to avoid every difficult situation.
Which takeaway from this video are you most likely to apply at work?
A. Reminding myself that my stress response is helping me rise to a challenge.
B. Talking to a colleague when I feel overwhelmed instead of hiding the problem.
C. Offering help to a teammate when I notice they are struggling under pressure.
D. Choosing a meaningful project even if it brings more stress than an easier one.
TXT;

$p = TBTPL_Format::parse( $stress );
same( TBTPL_Format::shape( $p ), array( array( 4, 1 ), array( 4, 1 ), array( 4, 1 ) ), 'Stress lesson parses to 3 × 4, one answer each' );
same( array_key_exists( 'max', $p[0] ), false, 'an old paste gets no max key' );
same( $p[1]['q'], 'Which of Kelly McGonigal’s ideas do you think would help you the most?', 'question text kept, curly apostrophe intact' );
same( $p[0]['a'][0], 'That believing stress is harmful can be more dangerous than the stress itself.', 'answer text without its letter' );
same( TBTPL_Format::validate( $p ), true, 'Stress lesson is valid' );
same( TBTPL_Format::shape_label( $p ), '3 × 4', 'shape label' );

$p = TBTPL_Format::parse( "**Bold question?**\n**A. One**\nB. **Two**\n**C) Three" );
same( $p[0]['q'], 'Bold question?', '**bold** question line' );
same( $p[0]['a'], array( 'One', 'Two', 'Three' ), '**bold** answer lines' );

$p = TBTPL_Format::parse( "Q?\nA) one\nB) two" );
same( $p[0]['a'], array( 'one', 'two' ), 'A) as well as A.' );

$p = TBTPL_Format::parse( "Q?\na. one\nb) two\nc.three" );
same( $p[0]['a'], array( 'one', 'two', 'three' ), 'lowercase letters, missing space' );

$p = TBTPL_Format::parse( "\n\nQ1?\n\nA. one\n\n\nB. two\n\nQ2?\nA. x\nB. y\n\n" );
same( TBTPL_Format::shape( $p ), array( array( 2, 1 ), array( 2, 1 ) ), 'blank lines ignored' );

$p = TBTPL_Format::parse( "Q1?\r\nA. one\r\nB. two\r\nQ2?\r\nA. x\r\nB. y\r\n" );
same( TBTPL_Format::shape( $p ), array( array( 2, 1 ), array( 2, 1 ) ), 'Windows line endings' );
same( $p[0]['a'][1], 'two', 'no stray \\r' );

$p = TBTPL_Format::parse( "A. orphan\nQ?\nA. one\nB. two" );
same( $p[0]['q'], null, 'answer before any question is kept under a null question' );
same( first_problem( $p ), 'An answer comes before the first question.', 'answer before any question is reported' );

$p = TBTPL_Format::parse( "Q?\nA. one\nB. two\nK. eleven" );
same( count( $p ), 2, 'K. is not an answer letter, so it starts a question' );

$ten = "Which happy word appeals to you the most?\nA. Hygge\nB. Lykke\nC. Fika\nD. Lagom\nE. Apprivoiser\nF. Ataraxia\nG. Ikigai\nH. Wabi-sabi\nI. Wu wei\nJ. Sisu";
$p   = TBTPL_Format::parse( $ten );
same( TBTPL_Format::shape( $p ), array( array( 10, 1 ) ), '10 answers A–J' );
same( $p[0]['a'][9], 'Sisu', 'J. is an answer' );
same( first_problem( $p ), true, '10 answers are valid' );

$p = TBTPL_Format::parse( "Which type of rest would you like? (choose up to 3)\nA. Mental\nB. Spiritual\nC. Emotional\nD. Social\nWhich do you already do? (Choose Any)\nA. Walk\nB. Nap" );
same( $p[0]['q'], 'Which type of rest would you like?', '(choose up to 3) removed from the question' );
same( $p[0]['max'], 3, '(choose up to 3) → max 3' );
same( $p[1]['q'], 'Which do you already do?', '(Choose Any) removed, any case' );
same( $p[1]['max'], 0, '(choose any) → max 0' );
same( first_problem( $p ), true, 'multi-choice questions are valid' );

$p = TBTPL_Format::parse( "What do you think?\ne.g. something like this\nA. Yes\ni.e. not this\nB. No" );
same( count( $p ), 3, 'lines starting e.g. and i.e. stay questions' );
same( $p[1]['q'], 'e.g. something like this', 'e.g. line kept as text' );
same( $p[2]['q'], 'i.e. not this', 'i.e. line kept as text' );

same( TBTPL_Format::parse( '' ), array(), 'empty text' );

/* ---------- validate() ---------- */

$q = static function ( $n_answers, $text = 'Q?' ) {
	return array(
		'q' => $text,
		'a' => array_slice( array( 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k' ), 0, $n_answers ),
	);
};

same( first_problem( array() ), 'Add at least one question.', 'no questions' );
same( first_problem( array_fill( 0, 6, $q( 4 ) ) ), 'A poll can have at most 5 questions.', 'six questions' );
same( first_problem( array_fill( 0, 5, $q( 4 ) ) ), true, 'five questions is fine' );
same( first_problem( array( $q( 4 ), $q( 1 ) ) ), 'Question 2 needs at least 2 answers.', 'one answer' );
same( first_problem( array( $q( 4 ), $q( 11 ) ) ), 'Question 2 can have at most 10 answers.', 'eleven answers refused' );
same( first_problem( array( $q( 2 ), $q( 10 ) ) ), true, 'two and ten answers are fine' );
same( first_problem( array( $q( 4 ), $q( 7 ) ) ), true, 'seven answers are fine now' );

$up_to_1 = TBTPL_Format::parse( "Q1?\nA. a\nB. b\nQ2? (choose up to 1)\nA. a\nB. b\nC. c\nD. d\nE. e\nF. f\nG. g\nH. h\nI. i\nJ. j" );
same( first_problem( $up_to_1 ), 'Question 2: “choose up to” needs a number from 2 to 9.', '(choose up to 1) refused' );
same( first_problem( array( array( 'q' => 'Q?', 'a' => array( 'a', 'b', 'c' ), 'max' => -1 ) ) ), 'Question 1: “choose up to” needs a number from 2 to 2.', 'negative max refused' );
same( first_problem( array( array( 'q' => 'Q?', 'a' => array( 'a', 'b', 'c' ), 'max' => 'x' ) ) ), 'Question 1: “choose up to” needs a number from 2 to 2.', 'non-number max refused' );
$up_to_9 = TBTPL_Format::parse( "Q? (choose up to 9)\nA. a\nB. b\nC. c\nD. d\nE. e\nF. f\nG. g" );
same( first_problem( $up_to_9 ), true, '(choose up to 9) on 7 answers is valid' );
same( TBTPL_Format::normalise_max( $up_to_9 )[0]['max'], 0, '…and is stored as any' );

/* ---------- normalise_max() / max_of() / is_multi() ---------- */

same( TBTPL_Format::normalise_max( array( array( 'q' => 'Q', 'a' => array( 'a', 'b', 'c' ), 'max' => 1 ) ) ), array( array( 'q' => 'Q', 'a' => array( 'a', 'b', 'c' ) ) ), 'max 1 → key removed' );
same( TBTPL_Format::normalise_max( array( array( 'q' => 'Q', 'a' => array( 'a', 'b', 'c' ), 'max' => 2 ) ) )[0]['max'], 2, 'max 2 of 3 kept' );
same( TBTPL_Format::normalise_max( array( array( 'q' => 'Q', 'a' => array( 'a', 'b', 'c' ), 'max' => 3 ) ) )[0]['max'], 0, 'max = answers → any' );
same( TBTPL_Format::normalise_max( array( array( 'q' => 'Q', 'a' => array( 'a', 'b' ) ) ) ), array( array( 'q' => 'Q', 'a' => array( 'a', 'b' ) ) ), 'no max untouched' );
same( TBTPL_Format::max_of( array( 'q' => 'Q', 'a' => array() ) ), 1, 'max_of: absent = 1' );
same( TBTPL_Format::max_of( array( 'max' => 0 ) ), 0, 'max_of: any = 0' );
same( TBTPL_Format::is_multi( array( 'max' => 3 ) ), true, 'is_multi up to 3' );
same( TBTPL_Format::is_multi( array( 'q' => 'Q' ) ), false, 'is_multi one answer' );
same( first_problem( array( $q( 4 ), $q( 4 ), $q( 4, '  ' ) ) ), 'Question 3 has no text.', 'empty question text' );
same( first_problem( TBTPL_Format::parse( "A. orphan\nB. orphan" ) ), 'An answer comes before the first question.', 'answers only' );
same( first_problem( array( array( 'q' => 'Q?', 'a' => array( 'x', ' ' ) ) ) ), 'Question 1, answer B has no text.', 'empty answer text' );
same( first_problem( TBTPL_Format::parse( "Q1?\nA. a\nB. b\nQ2?\nA. a\nB. b\nC. c" ) ), true, 'mixed answer counts are valid' );

/* ---------- same_shape() ---------- */

$base = TBTPL_Format::parse( $stress );
$copy = $base;
same( TBTPL_Format::same_shape( $base, $copy ), true, 'equal' );

$fewer = $base;
array_pop( $fewer[1]['a'] );
same( TBTPL_Format::same_shape( $base, $fewer ), false, 'one fewer answer' );

$more = $base;
$more[] = $q( 4 );
same( TBTPL_Format::same_shape( $base, $more ), false, 'one more question' );

$reworded = $base;
$reworded[0]['q']    = 'A completely different question?';
$reworded[2]['a'][3] = 'Different wording.';
same( TBTPL_Format::same_shape( $base, $reworded ), true, 'reworded only' );

$multi           = $base;
$multi[0]['max'] = 3;
same( TBTPL_Format::same_shape( $base, $multi ), false, 'one answer → choose up to 3 is a shape change' );
$any             = $multi;
$any[0]['max']   = 0;
same( TBTPL_Format::same_shape( $multi, $any ), false, 'choose up to 3 → choose any is a shape change' );
$reworded_multi         = $multi;
$reworded_multi[0]['q'] = 'Different wording?';
same( TBTPL_Format::same_shape( $multi, $reworded_multi ), true, 'rewording a multi-choice question is fine' );

/* ---------- to_text() ---------- */

same( TBTPL_Format::parse( TBTPL_Format::to_text( $base ) ), $base, 'to_text( parse( text ) ) round-trips' );
same( strpos( TBTPL_Format::to_text( $base ), "D. That caring" ) !== false, true, 'to_text writes letters' );

/* ---------- percentages() ---------- */

$pc = TBTPL_Format::percentages( array( 9, 5, 6, 1 ) );
same( array_sum( $pc ), 100, '[9,5,6,1] sums to 100' );
same( $pc, array( 43, 24, 28, 5 ), '[9,5,6,1] as the spec shows' );
$pc = TBTPL_Format::percentages( array( 1, 1, 1 ) );
same( array_sum( $pc ), 100, '[1,1,1] sums to 100' );
same( $pc, array( 34, 33, 33 ), '[1,1,1] tie goes to the earlier answer' );
same( TBTPL_Format::percentages( array( 0, 0, 0, 0 ) ), array( 0, 0, 0, 0 ), 'all zero' );
same( TBTPL_Format::percentages( array( 0, 7, 0, 0 ) ), array( 0, 100, 0, 0 ), 'one answer with every vote' );
same( TBTPL_Format::percentages( array() ), array(), 'no answers' );

/* ---------- to_text() round trip with markers ---------- */

$marked = TBTPL_Format::parse( "Rest? (choose up to 3)\nA. a\nB. b\nC. c\nD. d\nDo? (choose any)\nA. x\nB. y\nPlain?\nA. 1\nB. 2" );
$text   = TBTPL_Format::to_text( $marked );
same( $text, "Rest? (choose up to 3)\nA. a\nB. b\nC. c\nD. d\n\nDo? (choose any)\nA. x\nB. y\n\nPlain?\nA. 1\nB. 2", 'to_text writes the markers back' );
same( TBTPL_Format::parse( $text ), $marked, 'to_text → parse round-trips both markers' );

/* ---------- share_percentages() ---------- */

same( TBTPL_Format::share_percentages( array( 64, 22, 48 ), 100 ), array( 64, 22, 48 ), 'share of 100 voters' );
same( TBTPL_Format::share_percentages( array( 71, 22, 48 ), 128 ), array( 55, 17, 38 ), 'each rounded on its own' );
same( TBTPL_Format::share_percentages( array( 3, 0 ), 0 ), array( 0, 0 ), '0 voters → zeros' );

/* ---------- ballot() ---------- */

$qs = array(
	array( 'q' => 'One?', 'a' => array( 'a', 'b', 'c' ) ),
	array( 'q' => 'Up to 2?', 'a' => array( 'a', 'b', 'c', 'd' ), 'max' => 2 ),
	array( 'q' => 'Any?', 'a' => array( 'a', 'b', 'c' ), 'max' => 0 ),
);
same( TBTPL_Format::ballot( array( 1, array( 3, 0 ), array( 0, 1, 2 ) ), $qs ), array( 1, array( 0, 3 ), array( 0, 1, 2 ) ), 'int / array per kind, multi sorted' );
same( TBTPL_Format::ballot( array( '2', array( '1' ), 2 ), $qs ), array( 2, array( 1 ), array( 2 ) ), 'digit strings, and a bare int for multi' );
same( TBTPL_Format::ballot( array( array( 1 ), array( 0 ), array( 0 ) ), $qs ), 'Answer every question once.', 'one-answer question given an array' );
same( TBTPL_Format::ballot( array( 1, array( 0, 0 ), array( 0 ) ), $qs ), 'Answer every question once.', 'duplicates refused' );
same( TBTPL_Format::ballot( array( 1, array( 0, 1, 2 ), array( 0 ) ), $qs ), 'Choose at most 2 answers for question 2.', 'over the limit' );
same( TBTPL_Format::ballot( array( 1, array(), array( 0 ) ), $qs ), 'Choose at least one answer for every question.', 'nothing chosen' );
same( TBTPL_Format::ballot( array( 1, array( 0, 4 ), array( 0 ) ), $qs ), 'Answer every question once.', 'out of range (multi)' );
same( TBTPL_Format::ballot( array( 3, array( 0 ), array( 0 ) ), $qs ), 'Answer every question once.', 'out of range (one answer)' );
same( TBTPL_Format::ballot( array( 1, array( 0 ) ), $qs ), 'Answer every question once.', 'too few entries' );
same( TBTPL_Format::ballot( array( 1, array( 'a' => 0 ), array( 0 ) ), $qs ), 'Answer every question once.', 'not a list' );
same( TBTPL_Format::ballot( array( 1.5, array( 0 ), array( 0 ) ), $qs ), 'Answer every question once.', 'a float is refused' );
same( TBTPL_Format::ballot( 'x', $qs ), 'Answer every question once.', 'not an array' );
same( TBTPL_Format::ballot( array( 0, 1 ), array( $qs[0], array( 'q' => 'Old', 'a' => array( 'a', 'b' ) ) ) ), array( 0, 1 ), 'old one-answer polls unchanged' );

/* ---------- picks bitmask ---------- */

same( TBTPL_Format::picks_from( array( 0, 2, 6 ) ), 69, '[0,2,6] → 69' );
same( TBTPL_Format::picks_to( 69 ), array( 0, 2, 6 ), '69 → [0,2,6]' );
same( TBTPL_Format::picks_from( 9 ), 512, '9 → 512' );
same( TBTPL_Format::picks_to( 512 ), array( 9 ), '512 → [9]' );
same( TBTPL_Format::picks_to( 0 ), array(), '0 → []' );

/* ---------- decode() ---------- */

same( TBTPL_Format::decode( json_encode( $base ) ), $base, 'decode the stored JSON' );
same( TBTPL_Format::decode( 'not json' ), array(), 'bad JSON is []' );
same( TBTPL_Format::decode( null ), array(), 'missing meta is []' );

echo "\n{$pass} passed, {$fail} failed\n";
exit( $fail ? 1 : 0 );
