<?php

namespace TutorLMS_MCP;

use Tutor\Models\QuizModel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Quiz_Attempts {

	public static function register(): void {
		$id = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$learner = array(
			'course_id' => $id,
			'user_id'   => $id,
		);
		$pagination = array(
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 1000000,
				'default' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 50,
			),
		);

		self::ability(
			'list-student-quiz-attempts',
			'List student quiz attempts',
			'Read the original attempt records for one learner and course, optionally one quiz. Includes retries, started, submitted and historical attempts. No answers, IP addresses or personal contact details are exposed.',
			array_merge( $learner, $pagination, array( 'quiz_id' => $id ) ),
			array( 'course_id', 'user_id' ),
			'list_attempts'
		);
		self::ability(
			'get-student-quiz-summary',
			'Get student quiz summary',
			'List all published quizzes in the current curriculum, including never-attempted quizzes, with attempt counts and native aggregate results. Counts non-started attempts separately from pass status; not a course-completion decision.',
			array_merge( $learner, $pagination ),
			array( 'course_id', 'user_id' ),
			'summary'
		);
		self::ability(
			'get-quiz-attempt',
			'Get quiz attempt',
			'Read one exact stored attempt by course, learner and attempt ID. Returns marks, question counts, submission status, recorded result and timestamps.',
			array_merge( $learner, array( 'attempt_id' => $id ) ),
			array( 'course_id', 'user_id', 'attempt_id' ),
			'get_attempt'
		);
	}

	private static function ability( string $name, string $label, string $description, array $properties, array $required, string $callback ): void {
		wp_register_ability(
			'tutorlms/' . $name,
			array(
				'label'               => $label,
				'description'         => $description,
				'category'            => 'tutorlms',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $properties,
					'required'             => $required,
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
				),
				'permission_callback' => array( Completion::class, 'permitted' ),
				'execute_callback'    => array( self::class, $callback ),
				'meta'                => array(
					'mcp'         => array(
						'public' => true,
						'type'   => 'tool',
					),
					'annotations' => array(
						'readonly'      => true,
						'destructive'   => false,
						'idempotent'    => true,
						'openWorldHint' => false,
					),
				),
			)
		);
	}

	private static function validate( array $input ) {
		if ( ! Completion::permitted( $input ) ) {
			return new \WP_Error( 'tutorlms_mcp_forbidden', 'Quiz attempt administration requires an authorized course administrator.' );
		}
		$user = (int) ( $input['user_id'] ?? 0 );
		if ( $user < 1 || ! get_userdata( $user ) ) {
			return new \WP_Error( 'tutorlms_mcp_user_not_found', 'Learner not found.' );
		}
		return true;
	}

	private static function storage_error(): \WP_Error {
		return new \WP_Error( 'tutorlms_mcp_quiz_storage_error', 'Unable to read native Tutor LMS quiz data. Do not interpret this as no attempts.' );
	}

	private static function date_value( $value ): ?string {
		return null === $value || '' === $value || '0000-00-00 00:00:00' === $value ? null : (string) $value;
	}

	/**
	 * Project only non-sensitive assessment fields; preserve raw native status
	 * and result. Do not derive pass/fail using a potentially changed threshold.
	 *
	 * @param array $row Native quiz attempt.
	 * @return array
	 */
	private static function project( array $row ): array {
		$status = $row['attempt_status'];
		$result = $row['result'];
		$total = null === $row['total_marks'] ? null : (float) $row['total_marks'];
		$earned = null === $row['earned_marks'] ? null : (float) $row['earned_marks'];
		$state = 'unrecognized_status';
		if ( 'attempt_started' === $status ) {
			$state = 'in_progress';
		} elseif ( in_array( $status, array( 'attempt_ended', 'attempt_timeout', 'review_required' ), true ) ) {
			if ( 'review_required' === $status || 'pending' === $result ) {
				$state = 'pending_review';
			} elseif ( in_array( $result, array( 'pass', 'fail' ), true ) ) {
				$state = 'pass' === $result ? 'passed' : 'failed';
			} else {
				$state = 'submitted_result_not_recorded';
			}
		}
		return array(
			'attempt_id'              => (int) $row['attempt_id'],
			'course_id'               => (int) $row['course_id'],
			'user_id'                 => (int) $row['user_id'],
			'quiz_id'                 => (int) $row['quiz_id'],
			'quiz_title'              => $row['quiz_title'],
			'topic_id'                => null === $row['topic_id'] ? null : (int) $row['topic_id'],
			'topic_title'             => $row['topic_title'],
			'in_current_curriculum'   => null !== $row['topic_id'],
			'quiz_post_status'        => $row['quiz_post_status'],
			'topic_post_status'       => $row['topic_post_status'],
			'attempt_status'          => $status,
			'recorded_result'         => $result,
			'state'                   => $state,
			'is_non_started_attempt'  => null !== $status && 'attempt_started' !== $status,
			'total_questions'         => null === $row['total_questions'] ? null : (int) $row['total_questions'],
			'answered_questions'      => null === $row['total_answered_questions'] ? null : (int) $row['total_answered_questions'],
			'total_marks'             => $total,
			'earned_marks'            => $earned,
			'score_percent'           => null !== $total && $total > 0 && null !== $earned ? round( 100 * $earned / $total, 2 ) : null,
			'started_at'              => self::date_value( $row['attempt_started_at'] ),
			'ended_at'                => self::date_value( $row['attempt_ended_at'] ),
			'manually_reviewed'       => null === $row['is_manually_reviewed'] ? null : (bool) $row['is_manually_reviewed'],
			'manually_reviewed_at'    => self::date_value( $row['manually_reviewed_at'] ),
		);
	}

	/**
	 * Scope queries by both stored course and learner IDs. A removed/moved
	 * quiz remains discoverable in history without exposing unrelated titles.
	 *
	 * @param int $course Course ID.
	 * @param int $user Learner ID.
	 * @param int $quiz Optional quiz ID.
	 * @param int $attempt Optional attempt ID.
	 * @param int $limit Page size.
	 * @param int $offset Offset.
	 * @return array|\WP_Error
	 */
	private static function rows( int $course, int $user, int $quiz, int $attempt, int $limit, int $offset ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current native attempt records.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.attempt_id, a.course_id, a.user_id, a.quiz_id, a.total_questions, a.total_answered_questions,
					a.total_marks, a.earned_marks, a.attempt_status, a.result, a.attempt_started_at, a.attempt_ended_at,
					a.is_manually_reviewed, a.manually_reviewed_at,
					CASE WHEN t.ID IS NOT NULL THEN q.post_title ELSE NULL END AS quiz_title,
					t.ID AS topic_id, t.post_title AS topic_title,
					CASE WHEN t.ID IS NOT NULL THEN q.post_status ELSE NULL END AS quiz_post_status, t.post_status AS topic_post_status
				FROM {$wpdb->prefix}tutor_quiz_attempts a
				LEFT JOIN {$wpdb->posts} q ON q.ID = a.quiz_id AND q.post_type = 'tutor_quiz'
				LEFT JOIN {$wpdb->posts} t ON t.ID = q.post_parent AND t.post_type = 'topics' AND t.post_parent = a.course_id
				WHERE a.course_id = %d AND a.user_id = %d AND ( %d = 0 OR a.quiz_id = %d ) AND ( %d = 0 OR a.attempt_id = %d )
				ORDER BY a.attempt_id ASC LIMIT %d OFFSET %d",
				$course,
				$user,
				$quiz,
				$quiz,
				$attempt,
				$attempt,
				$limit,
				$offset
			),
			ARRAY_A
		);
		if ( $wpdb->last_error || ! is_array( $rows ) ) {
			return self::storage_error();
		}
		return array_map( array( self::class, 'project' ), $rows );
	}

	public static function list_attempts( array $input ) {
		$allowed = self::validate( $input );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$course = (int) $input['course_id'];
		$user = (int) $input['user_id'];
		$quiz = max( 0, (int) ( $input['quiz_id'] ?? 0 ) );
		$page = min( 1000000, max( 1, (int) ( $input['page'] ?? 1 ) ) );
		$limit = min( 100, max( 1, (int) ( $input['per_page'] ?? 50 ) ) );
		$rows = self::rows( $course, $user, $quiz, 0, $limit + 1, ( $page - 1 ) * $limit );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		return array(
			'course_id' => $course,
			'user_id'   => $user,
			'quiz_id'   => $quiz > 0 ? $quiz : null,
			'page'      => $page,
			'per_page'  => $limit,
			'has_more'  => count( $rows ) > $limit,
			'attempts'  => array_slice( $rows, 0, $limit ),
			'source'    => 'native_tutor_quiz_attempts',
		);
	}

	public static function get_attempt( array $input ) {
		$allowed = self::validate( $input );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$attempt = (int) ( $input['attempt_id'] ?? 0 );
		if ( $attempt < 1 ) {
			return new \WP_Error( 'tutorlms_mcp_attempt_not_found', 'Attempt not found for this learner and course.' );
		}
		$rows = self::rows( (int) $input['course_id'], (int) $input['user_id'], 0, $attempt, 1, 0 );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		return $rows ? $rows[0] : new \WP_Error( 'tutorlms_mcp_attempt_not_found', 'Attempt not found for this learner and course.' );
	}

	public static function summary( array $input ) {
		$allowed = self::validate( $input );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		global $wpdb;
		$course = (int) $input['course_id'];
		$user = (int) $input['user_id'];
		$page = min( 1000000, max( 1, (int) ( $input['page'] ?? 1 ) ) );
		$limit = min( 100, max( 1, (int) ( $input['per_page'] ?? 50 ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Include quizzes with no attempts and retain distinct quiz grain.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT q.ID AS quiz_id, q.post_title AS quiz_title, t.ID AS topic_id, t.post_title AS topic_title,
					COALESCE(a.attempt_count, 0) AS attempt_count, COALESCE(a.non_started_count, 0) AS non_started_count,
					COALESCE(a.started_count, 0) AS started_count, COALESCE(a.recorded_pass_count, 0) AS recorded_pass_count,
					COALESCE(a.recorded_fail_count, 0) AS recorded_fail_count, COALESCE(a.pending_review_count, 0) AS pending_review_count,
					a.latest_attempt_id
				FROM {$wpdb->posts} q
				INNER JOIN {$wpdb->posts} t ON t.ID = q.post_parent AND t.post_type = 'topics' AND t.post_status = 'publish'
				LEFT JOIN (
					SELECT quiz_id, COUNT(*) AS attempt_count,
						SUM(CASE WHEN attempt_status <> 'attempt_started' THEN 1 ELSE 0 END) AS non_started_count,
						SUM(CASE WHEN attempt_status = 'attempt_started' THEN 1 ELSE 0 END) AS started_count,
						SUM(CASE WHEN attempt_status IN ('attempt_ended','attempt_timeout') AND result = 'pass' THEN 1 ELSE 0 END) AS recorded_pass_count,
						SUM(CASE WHEN attempt_status IN ('attempt_ended','attempt_timeout') AND result = 'fail' THEN 1 ELSE 0 END) AS recorded_fail_count,
						SUM(CASE WHEN attempt_status = 'review_required' OR (attempt_status IN ('attempt_ended','attempt_timeout') AND result = 'pending') THEN 1 ELSE 0 END) AS pending_review_count,
						MAX(attempt_id) AS latest_attempt_id
					FROM {$wpdb->prefix}tutor_quiz_attempts WHERE course_id = %d AND user_id = %d GROUP BY quiz_id
				) a ON a.quiz_id = q.ID
				WHERE t.post_parent = %d AND q.post_type = 'tutor_quiz' AND q.post_status = 'publish'
				ORDER BY t.menu_order ASC, t.ID ASC, q.menu_order ASC, q.ID ASC LIMIT %d OFFSET %d",
				$course,
				$user,
				$course,
				$limit + 1,
				( $page - 1 ) * $limit
			),
			ARRAY_A
		);
		if ( $wpdb->last_error || ! is_array( $rows ) ) {
			return self::storage_error();
		}
		$quizzes = array();
		foreach ( array_slice( $rows, 0, $limit ) as $row ) {
			$id = (int) $row['quiz_id'];
			$count = (int) $row['attempt_count'];
			$non_started = (int) $row['non_started_count'];
			$native = null;
			if ( $count && is_callable( array( QuizModel::class, 'get_quiz_result' ) ) ) {
				// Tutor's native aggregate uses quiz_id + user_id and current passing
				// grade. It can differ from recorded per-attempt results.
				$native = QuizModel::get_quiz_result( $id, $user );
				if ( $wpdb->last_error ) {
					return self::storage_error();
				}
			}
			$grade = tutor_utils()->get_quiz_option( $id, 'passing_grade', null );
			$quizzes[] = array(
				'quiz_id'                 => $id,
				'quiz_title'              => $row['quiz_title'],
				'topic_id'                => (int) $row['topic_id'],
				'topic_title'             => $row['topic_title'],
				'attempt_count'           => $count,
				'non_started_count'       => $non_started,
				'started_count'           => (int) $row['started_count'],
				'recorded_pass_count'     => (int) $row['recorded_pass_count'],
				'recorded_fail_count'     => (int) $row['recorded_fail_count'],
				'pending_review_count'    => (int) $row['pending_review_count'],
				'has_non_started_attempt' => $non_started > 0,
				'native_quiz_result'      => is_string( $native ) ? $native : null,
				'current_passing_grade'   => is_numeric( $grade ) ? (float) $grade : null,
				'latest_attempt_id'       => null === $row['latest_attempt_id'] ? null : (int) $row['latest_attempt_id'],
			);
		}
		return array(
			'course_id' => $course,
			'user_id'   => $user,
			'page'      => $page,
			'per_page'  => $limit,
			'has_more'  => count( $rows ) > $limit,
			'quizzes'   => $quizzes,
			'scope'     => 'published_current_curriculum',
		);
	}
}
