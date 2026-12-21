<?php

namespace TutorLMS_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Quiz_Audit {

	public static function register(): void {
		wp_register_ability(
			'tutorlms/get-quiz-audit',
			array(
				'label'        => 'Audit quiz questions and grading',
				'description'  => 'Administrator-only, read-only audit of one quiz in a course: current question text, answer key, marks, quiz settings, stored attempt totals and anonymous item-level grading statistics. Includes current-key comparison for choice questions; never recalculates or changes grades.',
				'category'     => 'tutorlms',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'course_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'quiz_id'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'page'      => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 1000000,
							'default' => 1,
						),
						'per_page'  => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 50,
							'default' => 25,
						),
					),
					'required'             => array( 'course_id', 'quiz_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
				),
				'permission_callback' => array( self::class, 'permitted' ),
				'execute_callback'    => array( self::class, 'audit' ),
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

	public static function permitted( array $input ): bool {
		if ( ! Completion::permitted( $input ) || (int) ( $input['quiz_id'] ?? 0 ) < 1 ) {
			return false;
		}
		$quiz = get_post( (int) ( $input['quiz_id'] ?? 0 ) );
		if ( ! $quiz || 'tutor_quiz' !== $quiz->post_type || (int) $quiz->post_parent < 1 || ! current_user_can( 'edit_post', $quiz->ID ) ) {
			return false;
		}
		$topic = get_post( $quiz->post_parent );
		return $topic && 'topics' === $topic->post_type && (int) $topic->post_parent === (int) $input['course_id'];
	}

	private static function storage_error(): \WP_Error {
		return new \WP_Error( 'tutorlms_mcp_quiz_audit_storage_error', 'Unable to read native Tutor LMS quiz data; do not interpret an error as zero answers or attempts.' );
	}

	private static function choice_type( string $type ): bool {
		return in_array( $type, array( 'single_choice', 'multiple_choice', 'true_false' ), true );
	}

	/**
	 * Read only the scalar or PHP serialized numeric answer-ID list used by
	 * Tutor's choice grader. Do not unserialize arbitrary learner input.
	 * Return null for empty, malformed or unsupported encodings.
	 *
	 * @param string $value Stored answer encoding.
	 * @param string $type Native question type.
	 * @return array|null
	 */
	public static function choice_ids( string $value, string $type ): ?array {
		if ( 'multiple_choice' !== $type ) {
			return ctype_digit( $value ) && (int) $value > 0 ? array( (int) $value ) : null;
		}
		if ( strlen( $value ) > 8192 || ! preg_match( '/\Aa:(\d+):\{(.*)\}\z/s', $value, $match ) ) {
			return null;
		}
		$count = (int) $match[1];
		$body  = $match[2];
		$ids   = array();
		while ( '' !== $body ) {
			if ( ! preg_match( '/\Ai:\d+;(?:i:(\d+);|s:(\d+):"(\d+)";)/', $body, $entry ) ) {
				return null;
			}
			$is_string = isset( $entry[3] );
			$id        = $is_string ? $entry[3] : $entry[1];
			if ( ( $is_string && strlen( $id ) !== (int) $entry[2] ) || (int) $id < 1 ) {
				return null;
			}
			$ids[] = (int) $id;
			$body  = substr( $body, strlen( $entry[0] ) );
		}
		return count( $ids ) === $count && $count > 0 ? $ids : null;
	}

	public static function audit( array $input ) {
		if ( ! self::permitted( $input ) ) {
			return new \WP_Error( 'tutorlms_mcp_forbidden', 'Quiz audit requires an authorized administrator and a quiz belonging to the supplied course.' );
		}
		global $wpdb;
		$course = (int) $input['course_id'];
		$quiz   = (int) $input['quiz_id'];
		$page   = min( 1000000, max( 1, (int) ( $input['page'] ?? 1 ) ) );
		$limit  = min( 50, max( 1, (int) ( $input['per_page'] ?? 25 ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current quiz definition, never cached.
		$totals = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS question_count, COALESCE(SUM(question_mark), 0) AS total_marks
				FROM {$wpdb->prefix}tutor_quiz_questions WHERE quiz_id = %d",
				$quiz
			),
			ARRAY_A
		);
		if ( $wpdb->last_error || ! is_array( $totals ) ) {
			return self::storage_error();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current questions, stable pagination.
		$questions = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT question_id, question_title, question_description, answer_explanation, question_type, question_mark, question_order, question_settings
				FROM {$wpdb->prefix}tutor_quiz_questions WHERE quiz_id = %d
				ORDER BY question_order ASC, question_id ASC LIMIT %d OFFSET %d",
				$quiz,
				$limit,
				( $page - 1 ) * $limit
			),
			ARRAY_A
		);
		if ( $wpdb->last_error || ! is_array( $questions ) ) {
			return self::storage_error();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Native stored results, never infer pass from current settings.
		$attempts = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS attempts, COUNT(DISTINCT user_id) AS distinct_learners,
					SUM(CASE WHEN attempt_status = 'attempt_started' THEN 1 ELSE 0 END) AS started,
					SUM(CASE WHEN attempt_status IN ('attempt_ended','attempt_timeout','review_required') THEN 1 ELSE 0 END) AS submitted,
					SUM(CASE WHEN attempt_status IN ('attempt_ended','attempt_timeout') AND result = 'pass' THEN 1 ELSE 0 END) AS passed,
					SUM(CASE WHEN attempt_status IN ('attempt_ended','attempt_timeout') AND result = 'fail' THEN 1 ELSE 0 END) AS failed,
					SUM(CASE WHEN attempt_status = 'review_required' OR (attempt_status IN ('attempt_ended','attempt_timeout') AND result = 'pending') THEN 1 ELSE 0 END) AS pending_review,
					SUM(CASE WHEN attempt_status = 'attempt_timeout' THEN 1 ELSE 0 END) AS timed_out,
					AVG(CASE WHEN attempt_status IN ('attempt_ended','attempt_timeout') AND result IN ('pass','fail') AND total_marks > 0 THEN 100 * earned_marks / total_marks ELSE NULL END) AS mean_final_score_percent
				FROM {$wpdb->prefix}tutor_quiz_attempts WHERE course_id = %d AND quiz_id = %d",
				$course,
				$quiz
			),
			ARRAY_A
		);
		if ( $wpdb->last_error || ! is_array( $attempts ) ) {
			return self::storage_error();
		}
		foreach ( $attempts as $key => $value ) {
			$attempts[ $key ] = 'mean_final_score_percent' === $key ? ( null === $value ? null : round( (float) $value, 2 ) ) : (int) $value;
		}

		// Compare each submitted attempt header with its own stored answer-row marks.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only aggregate, not a regrade.
		$consistency = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS submitted_attempts,
					SUM(CASE WHEN x.answer_rows = 0 THEN 1 ELSE 0 END) AS attempts_without_answer_rows,
					SUM(CASE WHEN x.answer_rows > 0 AND x.earned_marks IS NOT NULL AND x.earned_marks <> x.answer_marks THEN 1 ELSE 0 END) AS earned_total_differs_from_answer_rows,
					SUM(CASE WHEN x.answer_rows > 0 AND x.total_marks IS NOT NULL AND x.total_marks <> x.question_marks THEN 1 ELSE 0 END) AS possible_marks_differ_from_answer_rows
				FROM (
					SELECT a.attempt_id, a.earned_marks, a.total_marks, COUNT(aa.attempt_answer_id) AS answer_rows,
						SUM(aa.achieved_mark) AS answer_marks, SUM(aa.question_mark) AS question_marks
					FROM {$wpdb->prefix}tutor_quiz_attempts a
					LEFT JOIN {$wpdb->prefix}tutor_quiz_attempt_answers aa ON aa.quiz_attempt_id = a.attempt_id AND aa.quiz_id = a.quiz_id AND aa.user_id = a.user_id
					WHERE a.course_id = %d AND a.quiz_id = %d AND a.attempt_status IN ('attempt_ended','attempt_timeout','review_required')
					GROUP BY a.attempt_id, a.earned_marks, a.total_marks
				) x",
				$course,
				$quiz
			),
			ARRAY_A
		);
		if ( $wpdb->last_error || ! is_array( $consistency ) ) {
			return self::storage_error();
		}
		$consistency = array_map( 'intval', $consistency );
		$settings    = tutor_utils()->get_quiz_option( $quiz );
		$settings    = is_array( $settings ) ? array_intersect_key( $settings, array_flip( array( 'passing_grade', 'time_limit', 'attempts_allowed', 'limit_attempts_allowed', 'max_questions_for_answer', 'questions_order', 'quiz_question_layout', 'quiz_feedback_mode', 'enable_answer_reveal' ) ) ) : array();
		$items       = array();
		foreach ( $questions as $question ) {
			$item = self::item( $course, $quiz, $question );
			if ( is_wp_error( $item ) ) {
				return $item;
			}
			$items[] = $item;
		}
		return array(
			'course_id'                => $course,
			'quiz_id'                  => $quiz,
			'quiz_title'               => get_the_title( $quiz ),
			'quiz_settings'            => $settings,
			'question_count'           => (int) $totals['question_count'],
			'current_bank_marks'       => (float) $totals['total_marks'],
			'page'                     => $page,
			'per_page'                 => $limit,
			'has_more'                 => $page * $limit < (int) $totals['question_count'],
			'attempt_summary'          => $attempts,
			'attempt_mark_consistency' => $consistency,
			'questions'                => $items,
			'statistics_scope'         => 'Submitted attempts including retries and pending review; started attempts excluded from item statistics. Current question bank may differ from historical attempts. Answer rows are not necessarily distinct attempts; missing rows may mean a question was not assigned.',
			'comparison_scope'         => 'Choice-only comparison against current stored answer IDs, not historical answer keys or a regrade. Changes, manual review, custom grading or invalid encodings can explain discrepancies. Header totals may differ if answer rows are absent, incomplete or adjusted.',
		);
	}

	private static function item( int $course, int $quiz, array $question ) {
		global $wpdb;
		$id   = (int) $question['question_id'];
		$type = (string) $question['question_type'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read exact stored options; do not apply grading filters.
		$answers = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT answer_id, answer_title, is_correct, answer_order, belongs_question_type, answer_two_gap_match, image_id, answer_view_format
				FROM {$wpdb->prefix}tutor_quiz_question_answers WHERE belongs_question_id = %d
				ORDER BY answer_order ASC, answer_id ASC",
				$id
			),
			ARRAY_A
		);
		if ( $wpdb->last_error || ! is_array( $answers ) ) {
			return self::storage_error();
		}
		$options = array();
		$correct = array();
		$issues  = array();
		foreach ( $answers as $answer ) {
			$answer_id  = (int) $answer['answer_id'];
			$is_correct = null === $answer['is_correct'] ? null : (int) $answer['is_correct'];
			if ( $type !== $answer['belongs_question_type'] ) {
				$issues[] = 'answer_type_mismatch';
			}
			if ( ! in_array( $is_correct, array( 0, 1 ), true ) ) {
				$issues[] = 'non_binary_option_correctness';
			}
			if ( 1 === $is_correct && ( 'multiple_choice' !== $type || $type === $answer['belongs_question_type'] ) ) {
				$correct[] = $answer_id;
			}
			$options[ $answer_id ] = array(
				'answer_id'          => $answer_id,
				'text'               => (string) $answer['answer_title'],
				'is_correct'         => $is_correct,
				'answer_type'        => $answer['belongs_question_type'],
				'answer_order'       => (int) $answer['answer_order'],
				'gap_or_match'       => $answer['answer_two_gap_match'],
				'image_id'           => (int) $answer['image_id'],
				'answer_view_format' => $answer['answer_view_format'],
			);
		}
		$settings = maybe_unserialize( $question['question_settings'] );
		$settings = is_array( $settings ) ? array_intersect_key( $settings, array_flip( array( 'has_multiple_correct_answer', 'answer_required', 'randomize_question', 'question_mark', 'question_type', 'show_question_mark' ) ) ) : array();
		$single   = in_array( $type, array( 'single_choice', 'true_false' ), true ) || ( 'multiple_choice' === $type && isset( $settings['has_multiple_correct_answer'] ) && '0' === (string) $settings['has_multiple_correct_answer'] );
		if ( self::choice_type( $type ) ) {
			if ( ! $correct ) {
				$issues[] = 'no_correct_choice';
			} elseif ( $single && 1 !== count( $correct ) ) {
				$issues[] = 'single_choice_has_multiple_correct_options';
			}
			if ( count( $options ) < 2 ) {
				$issues[] = 'fewer_than_two_options';
			}
		}
		if ( (float) $question['question_mark'] <= 0 ) {
			$issues[] = 'non_positive_question_mark';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate only scoped submitted answer rows; do not return personal data.
		$stats = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS answer_rows, COUNT(DISTINCT a.attempt_id) AS attempts_with_row,
					SUM(CASE WHEN aa.is_correct = 1 THEN 1 ELSE 0 END) AS recorded_correct,
					SUM(CASE WHEN aa.is_correct = 0 THEN 1 ELSE 0 END) AS recorded_incorrect,
					SUM(CASE WHEN aa.is_correct IS NULL THEN 1 ELSE 0 END) AS recorded_ungraded,
					SUM(CASE WHEN aa.is_correct = 3 THEN 1 ELSE 0 END) AS recorded_manual_graded,
					SUM(CASE WHEN aa.given_answer IS NULL OR aa.given_answer IN ('','a:0:{}') THEN 1 ELSE 0 END) AS blank_rows,
					SUM(CASE WHEN aa.question_mark <> %f THEN 1 ELSE 0 END) AS stored_question_mark_differs,
					SUM(CASE WHEN aa.achieved_mark < 0 OR aa.achieved_mark > aa.question_mark THEN 1 ELSE 0 END) AS mark_out_of_bounds,
					AVG(aa.achieved_mark) AS mean_earned_mark
				FROM {$wpdb->prefix}tutor_quiz_attempt_answers aa
				INNER JOIN {$wpdb->prefix}tutor_quiz_attempts a ON a.attempt_id = aa.quiz_attempt_id AND a.quiz_id = aa.quiz_id AND a.user_id = aa.user_id
				WHERE a.course_id = %d AND a.quiz_id = %d AND aa.question_id = %d
					AND a.attempt_status IN ('attempt_ended','attempt_timeout','review_required')",
				(float) $question['question_mark'],
				$course,
				$quiz,
				$id
			),
			ARRAY_A
		);
		if ( $wpdb->last_error || ! is_array( $stats ) ) {
			return self::storage_error();
		}
		foreach ( $stats as $key => $value ) {
			$stats[ $key ] = 'mean_earned_mark' === $key ? ( null === $value ? null : (float) $value ) : (int) $value;
		}
		$stats['duplicate_rows'] = $stats['answer_rows'] - $stats['attempts_with_row'];
		$comparison = null;
		if ( self::choice_type( $type ) ) {
			$comparison = self::compare_choice( $course, $quiz, $id, $type, $options, $correct );
			if ( is_wp_error( $comparison ) ) {
				return $comparison;
			}
		}
		return array(
			'question_id'            => $id,
			'question_title'         => (string) $question['question_title'],
			'question_description'   => (string) $question['question_description'],
			'answer_explanation'     => (string) $question['answer_explanation'],
			'question_type'          => $type,
			'question_order'         => (int) $question['question_order'],
			'question_mark'          => (float) $question['question_mark'],
			'question_settings'      => $settings,
			'options'                => array_values( $options ),
			'correct_choice_ids'     => self::choice_type( $type ) ? $correct : null,
			'configuration_flags'    => array_values( array_unique( $issues ) ),
			'stored_statistics'      => $stats,
			'current_key_comparison' => $comparison,
		);
	}

	private static function compare_choice( int $course, int $quiz, int $question, string $type, array $options, array $correct ) {
		global $wpdb;
		// Group equivalent choice encodings only; never return raw stored submissions.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read grouped native choice submissions.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT CASE WHEN CHAR_LENGTH(aa.given_answer) <= 8192 THEN aa.given_answer ELSE NULL END AS encoded_choice, aa.is_correct, COUNT(*) AS row_count
				FROM {$wpdb->prefix}tutor_quiz_attempt_answers aa
				INNER JOIN {$wpdb->prefix}tutor_quiz_attempts a ON a.attempt_id = aa.quiz_attempt_id AND a.quiz_id = aa.quiz_id AND a.user_id = aa.user_id
				WHERE a.course_id = %d AND a.quiz_id = %d AND aa.question_id = %d
					AND a.attempt_status IN ('attempt_ended','attempt_timeout','review_required')
				GROUP BY encoded_choice, aa.is_correct LIMIT 10001",
				$course,
				$quiz,
				$question
			),
			ARRAY_A
		);
		if ( $wpdb->last_error || ! is_array( $rows ) ) {
			return self::storage_error();
		}
		// Bound pathological cardinality without silently reporting incomplete results.
		if ( count( $rows ) > 10000 ) {
			return array(
				'available' => false,
				'reason'    => 'too_many_distinct_choice_encodings',
			);
		}
		sort( $correct );
		$result = array(
			'available'                          => true,
			'comparable_rows'                    => 0,
			'current_key_correct_recorded_wrong' => 0,
			'current_key_wrong_recorded_correct' => 0,
			'not_comparable_rows'                => 0,
			'option_selection_counts'            => array_fill_keys( array_keys( $options ), 0 ),
		);
		foreach ( $rows as $row ) {
			$count = (int) $row['row_count'];
			$ids   = self::choice_ids( (string) $row['encoded_choice'], $type );
			if ( null === $ids || array_diff( $ids, array_keys( $options ) ) ) {
				$result['not_comparable_rows'] += $count;
				continue;
			}
			foreach ( array_unique( $ids ) as $id ) {
				$result['option_selection_counts'][ $id ] += $count;
			}
			$recorded = null === $row['is_correct'] ? null : (int) $row['is_correct'];
			if ( ! $correct || ! in_array( $recorded, array( 0, 1 ), true ) ) {
				$result['not_comparable_rows'] += $count;
				continue;
			}
			sort( $ids );
			$result['comparable_rows'] += $count;
			$current_correct = 'multiple_choice' === $type ? $ids === $correct : in_array( $ids[0], $correct, true );
			if ( $current_correct && 0 === $recorded ) {
				$result['current_key_correct_recorded_wrong'] += $count;
			} elseif ( ! $current_correct && 1 === $recorded ) {
				$result['current_key_wrong_recorded_correct'] += $count;
			}
		}
		$counts = array();
		foreach ( $result['option_selection_counts'] as $answer_id => $count ) {
			$counts[] = array(
				'answer_id'     => $answer_id,
				'selected_rows' => $count,
			);
		}
		$result['option_selection_counts'] = $counts;
		return $result;
	}
}
