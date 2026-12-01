<?php
/**
 * Real WordPress/Tutor LMS regression fixture for completion administration.
 * Runs only in the disposable E2E environment.
 */
use TutorLMS_MCP\Completion;

function mcp_completion_check( $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	echo "PASS: $message\n";
}
$fixture = json_decode( file_get_contents( WP_CONTENT_DIR . '/mcp-e2e-fixture.json' ), true );
$course = (int) $fixture['course_id'];
$other = (int) $fixture['draft_course_id'];
$user = (int) $fixture['student_a']['id'];
$lesson = (int) $fixture['lesson_id'];
$enrollment = (int) $fixture['enrollment_id'];
wp_set_current_user( (int) $fixture['admin']['id'] );

function mcp_completion_seed( int $course, int $user ): int {
	return (int) wp_insert_comment( array(
		'comment_post_ID' => $course,
		'user_id' => $user,
		'comment_author' => (string) $user,
		'comment_type' => 'course_completed',
		'comment_agent' => 'TutorLMSPlugin',
		'comment_approved' => 'approved',
		'comment_content' => wp_generate_password( 16, false ),
	) );
}
$id = mcp_completion_seed( $course, $user );
$unrelated = mcp_completion_seed( $other, $user );
mcp_completion_check( $id > 0 && $unrelated > 0, 'native completion records seeded' );
$hash = get_comment( $id )->comment_content;
$meta_key = '_tutor_completed_lesson_id_' . $lesson;
update_user_meta( $user, $meta_key, 123456 );
$input = array( 'course_id' => $course, 'user_id' => $user );
$list = Completion::list_completions( array( 'course_id' => $course ) );
mcp_completion_check( $list['total'] === 1 && $list['learners'][0]['completion_ids'] === array( $id ), 'list matches native course record' );
$before = Completion::get_completion( $input );
mcp_completion_check( $before['recorded_completed'] && $before['effective_completed'] && $before['enrolled'], 'recorded and effective completion initially true' );
add_filter( 'tlcd_course_completion_allowed', '__return_false' );
add_filter( 'is_completed_course', '__return_false' );
$hidden = Completion::get_completion( $input );
mcp_completion_check( $hidden['recorded_completed'] && ! $hidden['effective_completed'] && ! $hidden['policy_allows_completion'], 'policy-hidden completion remains discoverable' );
$preview = Completion::reopen( $input + array( 'require_ineligible' => true ) );
mcp_completion_check( $preview['dry_run'] && $preview['would_archive'] === array( $id ) && get_comment( $id )->comment_type === 'course_completed', 'dry run does not mutate' );
$apply = $input + array( 'dry_run' => false, 'require_ineligible' => true, 'reason' => 'E2E reconciliation', 'certificate_reviewed' => true );
mcp_completion_check( is_wp_error( Completion::reopen( $apply + array( 'expected_completion_ids' => array( $unrelated ) ) ) ), 'stale or unrelated IDs rejected' );
add_filter( 'tutorlms_mcp_completion_change_allowed', '__return_false' );
mcp_completion_check( is_wp_error( Completion::reopen( $apply + array( 'expected_completion_ids' => array( $id ) ) ) ), 'integration veto respected' );
remove_filter( 'tutorlms_mcp_completion_change_allowed', '__return_false' );
mcp_completion_check( is_wp_error( Completion::reopen( array_merge( $apply, array( 'certificate_reviewed' => false, 'expected_completion_ids' => array( $id ) ) ) ) ), 'certificate review required' );
$result = Completion::reopen( $apply + array( 'expected_completion_ids' => array( $id ) ) );
mcp_completion_check( ! is_wp_error( $result ) && $result['archived_ids'] === array( $id ) && ! $result['after']['recorded_completed'], 'completion archived' );
remove_filter( 'tlcd_course_completion_allowed', '__return_false' );
remove_filter( 'is_completed_course', '__return_false' );
mcp_completion_check( ! tutor_utils()->is_completed_course( $course, $user, false ), 'native completion check is now false without policy filters' );
$archived = get_comment( $id );
mcp_completion_check( $archived->comment_type === 'tutorlms_reopened' && $archived->comment_content === $hash, 'original completion hash and row retained' );
mcp_completion_check( count( get_comment_meta( $id, '_tutorlms_mcp_completion_audit', false ) ) === 1, 'audit retained' );
mcp_completion_check( (int) get_user_meta( $user, $meta_key, true ) === 123456 && get_post_status( $enrollment ) === 'completed', 'lesson progress and enrollment preserved' );
mcp_completion_check( get_comment( $unrelated )->comment_type === 'course_completed', 'other course completion untouched' );
mcp_completion_check( is_wp_error( Completion::reopen( $apply + array( 'expected_completion_ids' => array( $id ) ) ) ), 'old preview cannot be applied again' );
$reset = Completion::reset( $input );
mcp_completion_check( $reset['dry_run'] && (int) get_user_meta( $user, $meta_key, true ) === 123456, 'reset preview does not clear progress' );
mcp_completion_check( is_wp_error( Completion::reset( $input + array( 'dry_run' => false, 'reason' => 'E2E reset', 'certificate_reviewed' => true ) ) ), 'reset needs separate confirmation' );
$reset = Completion::reset( $input + array( 'dry_run' => false, 'reason' => 'E2E reset', 'certificate_reviewed' => true, 'confirm_reset' => true ) );
mcp_completion_check( ! is_wp_error( $reset ) && $reset['native_reset_invoked'] && ! get_user_meta( $user, $meta_key, true ), 'explicit reset uses native progress deletion' );
mcp_completion_check( get_post_status( $enrollment ) === 'completed' && get_comment( $unrelated )->comment_type === 'course_completed', 'reset preserves enrollment and other course completion' );
wp_set_current_user( $user );
mcp_completion_check( is_wp_error( Completion::get_completion( $input ) ) && is_wp_error( Completion::reopen( $input ) ), 'student denied even for own completion administration' );
