<?php

namespace TutorLMS_MCP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Course-level completion administration, independent of release policies.
 *
 * Tutor LMS 4.1/4.2 stores completion records separately from enrollments,
 * lesson metadata and quiz attempts. Preserve the original row on reopen.
 */
final class Completion {

	private const ACTIVE_TYPE  = 'course_completed';
	private const ARCHIVE_TYPE = 'tutorlms_reopened';
	private const AGENT        = 'TutorLMSPlugin';

	public static function register(): void {
		$id = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$course = array( 'course_id' => $id );
		$learner = array_merge( $course, array( 'user_id' => $id ) );
		$mutation = array_merge(
			$learner,
			array(
				'dry_run'              => array(
					'type'    => 'boolean',
					'default' => true,
				),
				'reason'               => array(
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => 500,
				),
				'certificate_reviewed' => array(
					'type'        => 'boolean',
					'default'     => false,
					'description' => 'Administrator confirms external certificates and pending issuance jobs have been reviewed. This is not an automatic certificate check.',
				),
			)
		);

		self::ability(
			'list-course-completions',
			'List course completions',
			'List recorded Tutor LMS completions, including completions hidden by current eligibility filters. Administrator only.',
			array_merge(
				$course,
				array(
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
				)
			),
			array( 'course_id' ),
			'list_completions'
		);
		self::ability( 'get-course-completion', 'Get course completion', 'Inspect the stored completion records and effective status of one learner.', $learner, array( 'course_id', 'user_id' ), 'get_completion' );
		self::ability(
			'reopen-course-completion',
			'Reopen course completion',
			'Preview or archive only the completion records of an enrolled learner. Preserves enrollment, lessons, quiz attempts and grades. Apply requires dry_run=false, expected_completion_ids, reason and certificate_reviewed=true.',
			array_merge(
				$mutation,
				array(
					'expected_completion_ids' => array(
						'type'        => 'array',
						'items'       => $id,
						'uniqueItems' => true,
					),
					'require_ineligible'      => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Require the existing completion policy filter to deny completion before reopening.',
					),
				)
			),
			array( 'course_id', 'user_id' ),
			'reopen',
			true
		);
		self::ability(
			'reset-course-progress',
			'Reset course progress',
			'Destructive native Tutor LMS reset of lesson progress, quiz submissions and completion. May remove shared learner reading metadata and trigger add-on cleanup. Not suitable for reopening a course.',
			array_merge(
				$mutation,
				array(
					'confirm_reset' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				)
			),
			array( 'course_id', 'user_id' ),
			'reset',
			true
		);
	}

	private static function ability( string $name, string $label, string $description, array $properties, array $required, string $callback, bool $writes = false ): void {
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
				'permission_callback' => array( self::class, 'permitted' ),
				'execute_callback'    => array( self::class, $callback ),
				'meta'                => array(
					'mcp'         => array(
						'public' => true,
						'type'   => 'tool',
					),
					'annotations' => array(
						'readonly'      => ! $writes,
						'destructive'   => $writes,
						'idempotent'    => ! $writes,
						'openWorldHint' => false,
					),
				),
			)
		);
	}

	public static function permitted( array $input ): bool {
		$course = (int) ( $input['course_id'] ?? 0 );
		return $course > 0 && is_user_logged_in() && current_user_can( 'manage_options' ) && current_user_can( 'edit_post', $course ) && 'courses' === get_post_type( $course );
	}

	private static function forbidden(): \WP_Error {
		return new \WP_Error( 'tutorlms_mcp_forbidden', 'Course completion administration requires an authorized administrator.' );
	}

	private static function db_error(): \WP_Error {
		return new \WP_Error( 'tutorlms_mcp_completion_storage_error', 'Unable to read or modify completion storage. Check the audit records before retrying.' );
	}

	/**
	 * Match the exact predicate used by Tutor's is_completed_course().
	 * Do not filter comment_approved: Tutor's native check does not.
	 *
	 * @param int $course Course ID.
	 * @param int $user   Learner ID.
	 * @return array|\WP_Error
	 */
	private static function records( int $course, int $user ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Native Tutor completion table, fresh state required.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT comment_ID, comment_date, comment_approved FROM {$wpdb->comments} WHERE comment_post_ID = %d AND user_id = %d AND comment_type = %s AND comment_agent = %s ORDER BY comment_ID ASC", $course, $user, self::ACTIVE_TYPE, self::AGENT ), ARRAY_A );
		if ( $wpdb->last_error || ! is_array( $rows ) ) {
			return self::db_error();
		}
		return array_map(
			static function ( array $row ): array {
				return array(
					'completion_id' => (int) $row['comment_ID'],
					'completed_at'  => $row['comment_date'],
					'approval'      => $row['comment_approved'],
				);
			},
			$rows
		);
	}

	private static function enrolled( int $course, int $user ): bool {
		if ( is_callable( array( '\Tutor\Models\EnrollmentModel', 'is_enrolled' ) ) ) {
			return (bool) \Tutor\Models\EnrollmentModel::is_enrolled( $course, $user, true );
		}
		$utils = function_exists( 'tutor_utils' ) ? tutor_utils() : null;
		return is_object( $utils ) && method_exists( $utils, 'is_enrolled' ) && (bool) $utils->is_enrolled( $course, $user );
	}

	private static function snapshot( int $course, int $user ) {
		$rows = self::records( $course, $user );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$utils = function_exists( 'tutor_utils' ) ? tutor_utils() : null;
		$person = get_userdata( $user );
		$progress = is_object( $utils ) && method_exists( $utils, 'get_course_completed_percent' ) ? $utils->get_course_completed_percent( $course, $user ) : null;
		$effective = is_object( $utils ) && method_exists( $utils, 'is_completed_course' ) ? (bool) $utils->is_completed_course( $course, $user, false ) : null;
		// This filter is supplied by Content Drip when present. Do not reproduce
		// its eligibility rules or infer native completion from progress alone.
		$allowed = apply_filters( 'tlcd_course_completion_allowed', true, $course, $user );
		return array(
			'course_id'                 => $course,
			'user_id'                   => $user,
			'display_name'              => $person ? $person->display_name : null,
			'enrolled'                  => self::enrolled( $course, $user ),
			'recorded_completed'        => ! empty( $rows ),
			'effective_completed'       => $effective,
			'policy_allows_completion'  => ! is_wp_error( $allowed ) && (bool) $allowed,
			'progress_percent'          => is_numeric( $progress ) ? (float) $progress : null,
			'completion_ids'            => array_column( $rows, 'completion_id' ),
			'records'                   => $rows,
			'certificate_review_needed' => true,
		);
	}

	public static function get_completion( array $input ) {
		if ( ! self::permitted( $input ) ) {
			return self::forbidden();
		}
		$user = (int) ( $input['user_id'] ?? 0 );
		if ( $user < 1 || ! get_userdata( $user ) ) {
			return new \WP_Error( 'tutorlms_mcp_user_not_found', 'Learner not found.' );
		}
		return self::snapshot( (int) $input['course_id'], $user );
	}

	public static function list_completions( array $input ) {
		if ( ! self::permitted( $input ) ) {
			return self::forbidden();
		}
		global $wpdb;
		$course = (int) $input['course_id'];
		$page = max( 1, (int) ( $input['page'] ?? 1 ) );
		$limit = max( 1, min( 100, (int) ( $input['per_page'] ?? 20 ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read actual Tutor completion rows, not cached analytics.
		$total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_type = %s AND comment_agent = %s AND user_id > 0", $course, self::ACTIVE_TYPE, self::AGENT ) );
		if ( $wpdb->last_error ) {
			return self::db_error();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Pagination of native completion rows.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_type = %s AND comment_agent = %s AND user_id > 0 ORDER BY user_id ASC LIMIT %d OFFSET %d", $course, self::ACTIVE_TYPE, self::AGENT, $limit, ( $page - 1 ) * $limit ) );
		if ( $wpdb->last_error ) {
			return self::db_error();
		}
		$learners = array();
		foreach ( $ids as $id ) {
			$state = self::snapshot( $course, (int) $id );
			if ( is_wp_error( $state ) ) {
				return $state;
			}
			$learners[] = $state;
		}
		return array(
			'course_id' => $course,
			'page'      => $page,
			'per_page'  => $limit,
			'total'     => (int) $total,
			'learners'  => $learners,
		);
	}

	private static function validate_change( array $input, array $state, string $action ) {
		if ( ! $state['enrolled'] ) {
			return new \WP_Error( 'tutorlms_mcp_not_enrolled', 'The learner must have an active enrollment.' );
		}
		if ( ! empty( $input['require_ineligible'] ) && $state['policy_allows_completion'] ) {
			return new \WP_Error( 'tutorlms_mcp_policy_allows_completion', 'The existing policy does not deny completion.' );
		}
		if ( false !== ( $input['dry_run'] ?? true ) ) {
			return true;
		}
		if ( true !== ( $input['certificate_reviewed'] ?? false ) || '' === trim( sanitize_text_field( $input['reason'] ?? '' ) ) ) {
			return new \WP_Error( 'tutorlms_mcp_review_required', 'Review certificates and pending issuance, then supply a reason before applying this change.' );
		}
		// Integrations may veto a mutation, for example while an external
		// certificate is still active. No dependency on any particular bridge.
		$allowed = apply_filters( 'tutorlms_mcp_completion_change_allowed', true, $state['course_id'], $state['user_id'], $action, $state );
		return is_wp_error( $allowed ) ? $allowed : ( $allowed ? true : new \WP_Error( 'tutorlms_mcp_change_blocked', 'A completion integration blocked this change.' ) );
	}

	private static function audit( array $input, array $state, string $action ): array {
		return array(
			'action'          => $action,
			'actor_id'        => get_current_user_id(),
			'course_id'       => $state['course_id'],
			'user_id'         => $state['user_id'],
			'reason'          => sanitize_text_field( $input['reason'] ),
			'requested_at'    => gmdate( 'c' ),
			'completion_ids'  => $state['completion_ids'],
		);
	}

	private static function refresh_completion( int $course, int $user ): void {
		if ( is_callable( array( '\Tutor\Cache\TutorCache', 'set' ) ) ) {
			\Tutor\Cache\TutorCache::set( "tutor_is_completed_course_{$course}_{$user}", false );
		}
	}

	public static function reopen( array $input ) {
		$state = self::get_completion( $input );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		$allowed = self::validate_change( $input, $state, 'reopen' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( false !== ( $input['dry_run'] ?? true ) ) {
			return array(
				'dry_run'       => true,
				'action'        => 'reopen',
				'would_archive' => $state['completion_ids'],
				'before'        => $state,
			);
		}
		$expected = $input['expected_completion_ids'] ?? null;
		if ( ! is_array( $expected ) ) {
			return new \WP_Error( 'tutorlms_mcp_expected_ids_required', 'Run a dry run and supply its expected completion IDs.' );
		}
		$expected = array_map( 'intval', $expected );
		sort( $expected, SORT_NUMERIC );
		if ( $expected !== $state['completion_ids'] ) {
			return new \WP_Error( 'tutorlms_mcp_completion_changed', 'Completion records changed since preview; run a new dry run.' );
		}
		global $wpdb;
		$course = $state['course_id'];
		$user = $state['user_id'];
		$archived = array();
		foreach ( $expected as $id ) {
			$audit = self::audit( $input, $state, 'reopen' );
			$audit['original_comment_type'] = self::ACTIVE_TYPE;
			$audit['completion_id'] = $id;
			// Preserve the original row, hash, metadata and timestamp; write an
			// audit entry before the conditional type change. Never trash/delete.
			if ( ! add_comment_meta( $id, '_tutorlms_mcp_completion_audit', $audit ) ) {
				return self::db_error();
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Scoped conditional change preserves the original Tutor record byte-for-byte except its type.
			$changed = $wpdb->update(
				$wpdb->comments,
				array( 'comment_type' => self::ARCHIVE_TYPE ),
				array(
					'comment_ID'      => $id,
					'comment_post_ID' => $course,
					'user_id'         => $user,
					'comment_type'    => self::ACTIVE_TYPE,
					'comment_agent'   => self::AGENT,
				),
				array( '%s' ),
				array( '%d', '%d', '%d', '%s', '%s' )
			);
			clean_comment_cache( $id );
			self::refresh_completion( $course, $user );
			if ( 1 !== $changed ) {
				return self::db_error();
			}
			$archived[] = $id;
		}
		$after = self::snapshot( $course, $user );
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		if ( $after['recorded_completed'] || true === $after['effective_completed'] ) {
			return new \WP_Error( 'tutorlms_mcp_completion_changed', 'Active completion remains; review the current records and audit log.' );
		}
		if ( $archived ) {
			do_action( 'tutorlms_mcp_course_completion_reopened', $course, $user, $archived );
		}
		return array(
			'dry_run'      => false,
			'action'       => 'reopen',
			'archived_ids' => $archived,
			'before'       => $state,
			'after'        => $after,
		);
	}

	public static function reset( array $input ) {
		$state = self::get_completion( $input );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		$allowed = self::validate_change( $input, $state, 'reset' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( false !== ( $input['dry_run'] ?? true ) ) {
			return array(
				'dry_run' => true,
				'action'  => 'reset',
				'before'  => $state,
				'warning' => 'Native Tutor reset deletes lesson progress, quiz submissions, completion and potentially add-on data. This is not reversible by this ability.',
			);
		}
		if ( true !== ( $input['confirm_reset'] ?? false ) ) {
			return new \WP_Error( 'tutorlms_mcp_reset_confirmation_required', 'Explicit destructive reset confirmation is required.' );
		}
		$utils = function_exists( 'tutor_utils' ) ? tutor_utils() : null;
		if ( ! is_object( $utils ) || ! method_exists( $utils, 'delete_course_progress' ) ) {
			return new \WP_Error( 'tutorlms_mcp_reset_unavailable', 'Native Tutor reset API is unavailable.' );
		}
		$course = $state['course_id'];
		$user = $state['user_id'];
		if ( ! add_post_meta( $course, '_tutorlms_mcp_completion_audit', self::audit( $input, $state, 'reset' ) ) ) {
			return self::db_error();
		}
		$utils->delete_course_progress( $course, $user );
		self::refresh_completion( $course, $user );
		$remaining = self::records( $course, $user );
		if ( is_wp_error( $remaining ) ) {
			return $remaining;
		}
		if ( $remaining ) {
			return new \WP_Error( 'tutorlms_mcp_reset_incomplete', 'Native reset returned but completion records remain; inspect the learner state.' );
		}
		return array(
			'dry_run'                      => false,
			'action'                       => 'reset',
			'native_reset_invoked'         => true,
			'completion_records_remaining' => 0,
			'course_id'                    => $course,
			'user_id'                      => $user,
		);
	}
}
