# TutorLMS MCP

WordPress plugin that exposes Tutor LMS functionality through the WordPress Abilities API so it can be discovered and executed by [WordPress MCP Adapter](https://github.com/WordPress/mcp-adapter).

## Requirements

- WordPress 6.9+
- Tutor LMS
- MCP Adapter

## Initial abilities

- `tutorlms/site-info`
- `tutorlms/list-courses`
- `tutorlms/get-course`
- `tutorlms/get-course-structure`
- `tutorlms/get-student-progress`

### Course completion administration (administrator only)

- `tutorlms/list-course-completions`: paginated learners with native completion records, including those hidden by current eligibility filters.
- `tutorlms/get-course-completion`: recorded versus effective completion, enrollment, progress and the existing completion policy result.
- `tutorlms/reopen-course-completion`: defaults to dry run. To apply, submit the same course and learner, `dry_run: false`, the exact `expected_completion_ids` from preview, a reason and `certificate_reviewed: true`. Set `require_ineligible: true` for reconciliation of premature completions under an existing policy. Reopen archives the original Tutor completion comment under `tutorlms_reopened` and retains its hash, metadata and a private audit entry. Enrollment, lesson completion and quiz attempts are untouched.
- `tutorlms/reset-course-progress`: separate destructive native Tutor reset. Defaults to dry run; execution additionally requires `confirm_reset: true`. It can delete quiz attempts, lesson progress and add-on data, including shared learner reading metadata. Do not use it to reopen a completion. The native reset does not guarantee rollback.

The completion abilities require `manage_options` and permission to edit the specific course. They do not depend on Content Drip. When installed, its `tlcd_course_completion_allowed` filter supplies the policy decision. Integrations can veto writes using `tutorlms_mcp_completion_change_allowed` (allowed, course_id, user_id, action, snapshot), and observe `tutorlms_mcp_course_completion_reopened` (course_id, user_id, archived_ids) for cache invalidation. CertPSU review is a separate administrator responsibility: the acknowledgment is not proof of revocation, nor does this plugin revoke external certificates or cancel issuance jobs. Review those before applying a change.

### Individual quiz attempt inspection (administrator only)

- `tutorlms/list-student-quiz-attempts`: required course_id and user_id, optional quiz_id, page and per_page (1–100). Returns native historical attempts, including retries, in-progress attempts, recorded results, marks, question counts and stored timestamps. Follow has_more to paginate.
- `tutorlms/get-student-quiz-summary`: same course/user scope and pagination. Lists published current-curriculum quizzes even if untouched. Counts attempts and non-started attempts per distinct quiz, separates recorded pass/fail/review counts from Tutor's native aggregate quiz result and current passing grade. Native aggregate result follows Tutor's own quiz/user lookup and may differ from a historical attempt's result.
- `tutorlms/get-quiz-attempt`: required course_id, user_id and attempt_id. Verifies that the stored row belongs to both supplied IDs.

These read-only abilities use the same administrator/course-edit permissions as completion administration. Historical attempts for removed/moved/draft quizzes remain visible in the attempt list; the current-curriculum summary only lists published quizzes under published topics. Non-started count matches Tutor's progress counting predicate, not necessarily a passing score. Stored timestamps are returned without timezone conversion. No answer content, attempt IP, credential or contact details are returned. No grades, enrollment, completions or attempt rows are modified.

All abilities are exposed to MCP only via `meta.mcp.public = true`.

## Installation

1. Install and activate Tutor LMS.
2. Install and activate MCP Adapter.
3. Install this plugin.
4. Connect your MCP client to the MCP Adapter endpoint.
5. Discover abilities and look for the `tutorlms/*` namespace.

## Security

Each ability performs its own WordPress capability check. General read operations require a logged-in user with the `read` capability. Completion administration uses stricter administrator and course edit checks for reads and writes. Mutations require explicit confirmation and a reason.

## Roadmap

- Course CRUD
- Topic CRUD
- Lesson CRUD
- Quiz CRUD
- Enrollment management
- Student progress and reporting
- Instructor management
- Assignments, Q&A, reviews, announcements
- Tutor LMS Pro-aware adapters
- Tests and CI
