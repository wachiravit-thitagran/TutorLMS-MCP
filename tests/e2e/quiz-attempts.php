<?php
/**
 * Real WordPress / Tutor LMS quiz-attempt fixture. Disposable CI only.
 */
use TutorLMS_MCP\Quiz_Attempts;

function mcp_quiz_check( $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	echo "PASS: $message\n";
}

global $wpdb;
$fixture = json_decode( file_get_contents( WP_CONTENT_DIR . '/mcp-e2e-fixture.json' ), true );
$course = (int) $fixture['course_id'];
$other_course = (int) $fixture['draft_course_id'];
$topic = (int) $fixture['topic_id'];
$user = (int) $fixture['student_a']['id'];
$other_user = (int) $fixture['student_b']['id'];
wp_set_current_user( (int) $fixture['admin']['id'] );

$quiz = wp_insert_post( array( 'post_type' => 'tutor_quiz', 'post_status' => 'publish', 'post_parent' => $topic, 'post_title' => 'MCP E2E Repeated Quiz', 'menu_order' => 2 ), true );
$untouched = wp_insert_post( array( 'post_type' => 'tutor_quiz', 'post_status' => 'publish', 'post_parent' => $topic, 'post_title' => 'MCP E2E Untouched Quiz', 'menu_order' => 3 ), true );
$draft = wp_insert_post( array( 'post_type' => 'tutor_quiz', 'post_status' => 'draft', 'post_parent' => $topic, 'post_title' => 'MCP E2E Draft Quiz' ), true );
foreach ( array( $quiz, $untouched, $draft ) as $id ) {
	mcp_quiz_check( ! is_wp_error( $id ) && $id > 0, 'fixture quiz created' );
}
update_post_meta( $quiz, 'tutor_quiz_option', array( 'passing_grade' => 60 ) );

function mcp_seed_attempt( int $course, int $user, int $quiz, string $status, ?string $result, float $earned ): int {
	global $wpdb;
	$ok = $wpdb->insert( $wpdb->prefix . 'tutor_quiz_attempts', array(
		'course_id' => $course,
		'user_id' => $user,
		'quiz_id' => $quiz,
		'total_questions' => 10,
		'total_answered_questions' => 10,
		'total_marks' => 10,
		'earned_marks' => $earned,
		'attempt_status' => $status,
		'result' => $result,
		'attempt_started_at' => '2026-01-01 10:00:00',
		'attempt_ended_at' => 'attempt_started' === $status ? null : '2026-01-01 10:05:00',
		'attempt_ip' => '192.0.2.1',
		'attempt_info' => 'private-fixture',
	) );
	mcp_quiz_check( 1 === $ok, 'native attempt seeded' );
	return (int) $wpdb->insert_id;
}
$failed = mcp_seed_attempt( $course, $user, $quiz, 'attempt_ended', 'fail', 3 );
$passed = mcp_seed_attempt( $course, $user, $quiz, 'attempt_ended', 'pass', 9 );
$started = mcp_seed_attempt( $course, $user, $quiz, 'attempt_started', 'pending', 0 );
$pending = mcp_seed_attempt( $course, $user, $quiz, 'review_required', 'pending', 5 );
$cross_user = mcp_seed_attempt( $course, $other_user, $quiz, 'attempt_ended', 'pass', 10 );
$cross_course = mcp_seed_attempt( $other_course, $user, $quiz, 'attempt_ended', 'pass', 10 );
$historical = mcp_seed_attempt( $course, $user, $draft, 'attempt_ended', null, 7 );

$input = array( 'course_id' => $course, 'user_id' => $user );
$page1 = Quiz_Attempts::list_attempts( $input + array( 'per_page' => 2 ) );
mcp_quiz_check( ! is_wp_error( $page1 ) && $page1['has_more'] && array( $failed, $passed ) === array_column( $page1['attempts'], 'attempt_id' ), 'stable first page' );
$page2 = Quiz_Attempts::list_attempts( $input + array( 'per_page' => 2, 'page' => 2 ) );
mcp_quiz_check( $page2['has_more'] && array( $started, $pending ) === array_column( $page2['attempts'], 'attempt_id' ), 'stable second page' );
$page3 = Quiz_Attempts::list_attempts( $input + array( 'per_page' => 2, 'page' => 3 ) );
mcp_quiz_check( ! $page3['has_more'] && array( $historical ) === array_column( $page3['attempts'], 'attempt_id' ), 'historical draft attempt retained and cross-scope excluded' );
$one = Quiz_Attempts::get_attempt( $input + array( 'attempt_id' => $passed ) );
mcp_quiz_check( 'passed' === $one['state'] && 90.0 === $one['score_percent'] && ! isset( $one['attempt_ip'], $one['attempt_info'] ), 'pass marks and safe projection' );
$one = Quiz_Attempts::get_attempt( $input + array( 'attempt_id' => $started ) );
mcp_quiz_check( 'in_progress' === $one['state'] && ! $one['is_non_started_attempt'] && null === $one['ended_at'], 'started attempt is not submitted' );
$one = Quiz_Attempts::get_attempt( $input + array( 'attempt_id' => $pending ) );
mcp_quiz_check( 'pending_review' === $one['state'] && $one['is_non_started_attempt'], 'review required distinguished from pass' );
$one = Quiz_Attempts::get_attempt( $input + array( 'attempt_id' => $historical ) );
mcp_quiz_check( null === $one['recorded_result'] && 'submitted_result_not_recorded' === $one['state'], 'missing result is not invented' );
foreach ( array( $cross_user, $cross_course ) as $id ) {
	mcp_quiz_check( is_wp_error( Quiz_Attempts::get_attempt( $input + array( 'attempt_id' => $id ) ) ), 'cross-scope attempt denied' );
}
$filtered = Quiz_Attempts::list_attempts( $input + array( 'quiz_id' => $quiz ) );
mcp_quiz_check( 4 === count( $filtered['attempts'] ), 'filter by quiz ID includes all retries only' );
$summary = Quiz_Attempts::summary( $input );
mcp_quiz_check( ! is_wp_error( $summary ) && array( $quiz, $untouched ) === array_column( $summary['quizzes'], 'quiz_id' ), 'published curriculum includes untouched quiz but not draft' );
$row = $summary['quizzes'][0];
mcp_quiz_check( 4 === $row['attempt_count'] && 3 === $row['non_started_count'] && 1 === $row['recorded_pass_count'] && 1 === $row['recorded_fail_count'] && 1 === $row['pending_review_count'] && 'pass' === $row['native_quiz_result'], 'retries are grouped at quiz grain; stored and native result distinguished' );
$row = $summary['quizzes'][1];
mcp_quiz_check( 0 === $row['attempt_count'] && null === $row['native_quiz_result'] && ! $row['has_non_started_attempt'], 'untouched quiz has no attempt or invented result' );
$after = Quiz_Attempts::list_attempts( $input );
mcp_quiz_check( 5 === count( $after['attempts'] ), 'read abilities preserve all attempts' );
wp_set_current_user( $user );
mcp_quiz_check( is_wp_error( Quiz_Attempts::summary( $input ) ) && is_wp_error( Quiz_Attempts::list_attempts( $input ) ) && is_wp_error( Quiz_Attempts::get_attempt( $input + array( 'attempt_id' => $passed ) ) ), 'non-admin denied all three abilities' );
wp_set_current_user( (int) $fixture['admin']['id'] );


// Inspect current answer keys and compare stored choices without changing any attempts.
$question_table = $wpdb->prefix . 'tutor_quiz_questions';
$option_table = $wpdb->prefix . 'tutor_quiz_question_answers';
$answer_table = $wpdb->prefix . 'tutor_quiz_attempt_answers';
mcp_quiz_check( 1 === $wpdb->insert( $question_table, array(
	'quiz_id' => $quiz,
	'question_title' => 'MCP E2E Audit Choice Question',
	'question_type' => 'multiple_choice',
	'question_mark' => 2.5,
	'question_order' => 1,
	'question_settings' => serialize( array( 'has_multiple_correct_answer' => '0' ) ),
) ), 'audit question seeded' );
$question_id = (int) $wpdb->insert_id;
$option_ids = array();
foreach ( array( 1, 0 ) as $correct ) {
	mcp_quiz_check( 1 === $wpdb->insert( $option_table, array(
		'belongs_question_id' => $question_id,
		'belongs_question_type' => 'multiple_choice',
		'answer_title' => $correct ? 'Correct fixture option' : 'Incorrect fixture option',
		'is_correct' => $correct,
		'answer_order' => count( $option_ids ) + 1,
	) ), 'audit answer option seeded' );
	$option_ids[] = (int) $wpdb->insert_id;
}
mcp_quiz_check( 1 === $wpdb->insert( $question_table, array(
	'quiz_id' => $quiz,
	'question_title' => 'MCP E2E Missing Key Question',
	'question_type' => 'single_choice',
	'question_mark' => 1,
	'question_order' => 2,
) ), 'unconfigured question seeded' );
foreach ( array(
	array( $failed, $option_ids[0], 0 ),
	array( $passed, $option_ids[1], 1 ),
	array( $started, $option_ids[0], 1 ),
	array( $cross_course, $option_ids[0], 1 ),
) as $seed ) {
	mcp_quiz_check( 1 === $wpdb->insert( $answer_table, array(
		'user_id' => $user,
		'quiz_id' => $quiz,
		'question_id' => $question_id,
		'quiz_attempt_id' => $seed[0],
		'given_answer' => serialize( array( (string) $seed[1] ) ),
		'question_mark' => 2.5,
		'achieved_mark' => $seed[2] ? 2.5 : 0,
		'is_correct' => $seed[2],
	) ), 'native audit attempt answer seeded' );
}
$audit_input = array( 'course_id' => $course, 'quiz_id' => $quiz );
$audit = \TutorLMS_MCP\Quiz_Audit::audit( $audit_input );
mcp_quiz_check( ! is_wp_error( $audit ), 'audit reads real native tables' );
mcp_quiz_check( 2 === $audit['question_count'] && 3.5 === $audit['current_bank_marks'], 'current bank total separate from stored attempt total' );
mcp_quiz_check( 5 === $audit['attempt_summary']['attempts'] && 4 === $audit['attempt_summary']['submitted'], 'audit totals include retries, exclude cross-course attempts, and distinguish started' );
$item = $audit['questions'][0];
mcp_quiz_check( array( $option_ids[0] ) === $item['correct_choice_ids'] && empty( $item['configuration_flags'] ), 'audit exposes stored choice key' );
mcp_quiz_check( 2 === $item['stored_statistics']['answer_rows'] && 1 === $item['stored_statistics']['recorded_correct'], 'started and cross-course rows excluded' );
$comparison = $item['current_key_comparison'];
mcp_quiz_check( 2 === $comparison['comparable_rows'] && 1 === $comparison['current_key_correct_recorded_wrong'] && 1 === $comparison['current_key_wrong_recorded_correct'], 'audit detects mismatches without changing grades' );
mcp_quiz_check( in_array( 'no_correct_choice', $audit['questions'][1]['configuration_flags'], true ), 'missing key flagged' );
$audit_page = \TutorLMS_MCP\Quiz_Audit::audit( $audit_input + array( 'per_page' => 1 ) );
mcp_quiz_check( $audit_page['has_more'] && 1 === count( $audit_page['questions'] ), 'audit pagination retains bank totals' );
mcp_quiz_check( 2 === $audit['attempt_mark_consistency']['earned_total_differs_from_answer_rows'], 'stored header mismatch flagged' );
mcp_quiz_check( false === strpos( wp_json_encode( $audit ), 'given_answer' ) && false === strpos( wp_json_encode( $audit ), 'private-fixture' ), 'audit does not expose raw learner answers or private data' );
mcp_quiz_check( is_wp_error( \TutorLMS_MCP\Quiz_Audit::audit( array( 'course_id' => $other_course, 'quiz_id' => $quiz ) ) ), 'quiz audit rejects cross-course access' );
wp_set_current_user( $user );
mcp_quiz_check( is_wp_error( \TutorLMS_MCP\Quiz_Audit::audit( $audit_input ) ), 'quiz audit denies learners' );
wp_set_current_user( (int) $fixture['admin']['id'] );
$after_audit = Quiz_Attempts::get_attempt( $input + array( 'attempt_id' => $passed ) );
mcp_quiz_check( 9.0 === $after_audit['earned_marks'], 'audit leaves original stored score unchanged' );

// Expose only the fixture quiz identifier to the existing MCP protocol test.
$fixture['audit_quiz_id'] = $quiz;
file_put_contents( WP_CONTENT_DIR . '/mcp-e2e-fixture.json', wp_json_encode( $fixture ) );
