<?php
/**
 * Assignment Engine - creates and manages enterprise roleplay assignments.
 *
 * Supports targeting by: user, cohort, department, designation, region,
 * team, manager reports. Uses Moodle profile fields for org hierarchy.
 *
 * @package    local_airoleplay_assignments
 * @copyright  2024 Enterprise AI Learning Platform
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_airoleplay_assignments\engine;

defined('MOODLE_INTERNAL') || die();

class assignment_engine {

    /**
     * Create an assignment and resolve target audience to individual users.
     *
     * @param  array $data Assignment data including target_type and target_value
     * @return int   Assignment ID
     */
    public function create_assignment(array $data): int {
        global $DB;

        $assignment                   = new \stdClass();
        $assignment->airoleplay       = (int)$data['airoleplay'];
        $assignment->title            = clean_param($data['title'] ?? '', PARAM_TEXT);
        $assignment->target_type      = clean_param($data['target_type'], PARAM_ALPHA);
        $assignment->target_value     = json_encode($data['target_value'] ?? []);
        $assignment->due_date         = !empty($data['due_date'])  ? (int)$data['due_date']  : null;
        $assignment->open_date        = !empty($data['open_date']) ? (int)$data['open_date'] : null;
        $assignment->is_mandatory     = (int)($data['is_mandatory'] ?? 1);
        $assignment->is_recurring     = (int)($data['is_recurring'] ?? 0);
        $assignment->recurrence_rule  = !empty($data['recurrence_rule']) ? json_encode($data['recurrence_rule']) : null;
        $assignment->reminder_schedule = json_encode($data['reminder_days'] ?? [7, 3, 1]);
        $assignment->compliance_required = (int)($data['compliance_required'] ?? 0);
        $assignment->notes            = $data['notes'] ?? '';
        $assignment->createdby        = (int)($data['createdby'] ?? 0);
        $assignment->timecreated      = time();
        $assignment->timemodified     = time();

        $assignment_id = $DB->insert_record('airoleplay_assignment', $assignment);

        // Resolve target audience and create per-user records.
        $userids = $this->resolve_audience($assignment->target_type, $data['target_value'] ?? []);

        $this->assign_to_users($assignment_id, $userids);

        return $assignment_id;
    }

    /**
     * Resolve target audience from assignment target type and value.
     *
     * @param  string $target_type user|cohort|department|designation|region|team|manager_report
     * @param  mixed  $target_value Array or scalar depending on type
     * @return int[]  Resolved user IDs
     */
    public function resolve_audience(string $target_type, mixed $target_value): array {
        return match($target_type) {
            'user'           => $this->resolve_users((array)$target_value),
            'cohort'         => $this->resolve_cohort((array)$target_value),
            'department'     => $this->resolve_by_profile_field('department', (array)$target_value),
            'designation'    => $this->resolve_by_profile_field('designation', (array)$target_value),
            'region'         => $this->resolve_by_profile_field('region', (array)$target_value),
            'businessunit'   => $this->resolve_by_profile_field('businessunit', (array)$target_value),
            'team'           => $this->resolve_by_profile_field('team', (array)$target_value),
            'manager_report' => $this->resolve_manager_reports((array)$target_value),
            'course'         => $this->resolve_course_enrolled((array)$target_value),
            default          => [],
        };
    }

    /**
     * Create per-user assignment records.
     */
    private function assign_to_users(int $assignment_id, array $userids): void {
        global $DB;

        $now = time();

        // Chunk to avoid large IN queries.
        foreach (array_chunk($userids, 500) as $chunk) {
            // Check for existing assignments to avoid duplicates.
            [$in_sql, $in_params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $existing = $DB->get_fieldset_select(
                'airoleplay_assignment_user',
                'userid',
                "assignment = :aid AND userid $in_sql",
                array_merge(['aid' => $assignment_id], $in_params)
            );

            $new_users = array_diff($chunk, $existing);

            foreach ($new_users as $userid) {
                $record             = new \stdClass();
                $record->assignment = $assignment_id;
                $record->userid     = $userid;
                $record->status     = 'assigned';
                $record->timeassigned = $now;
                $record->timemodified = $now;
                $DB->insert_record('airoleplay_assignment_user', $record);
            }
        }
    }

    /**
     * Update assignment status when a session completes.
     */
    public function update_assignment_status(int $userid, int $airoleplay_id, bool $passed): void {
        global $DB;

        $assignments = $DB->get_records_sql(
            "SELECT au.*
               FROM {airoleplay_assignment_user} au
               JOIN {airoleplay_assignment} a ON a.id = au.assignment
              WHERE au.userid = :uid AND a.airoleplay = :rid AND au.status NOT IN ('completed', 'expired')",
            ['uid' => $userid, 'rid' => $airoleplay_id]
        );

        foreach ($assignments as $au) {
            $au->attempts_used++;
            $au->timemodified = time();

            if ($passed) {
                $au->status        = 'completed';
                $au->timecompleted = time();

                // Get best score.
                $best = $DB->get_field_sql(
                    "SELECT MAX(score_overall) FROM {airoleplay_session}
                      WHERE userid = :uid AND airoleplay = :rid AND status = 'completed'",
                    ['uid' => $userid, 'rid' => $airoleplay_id]
                );
                $au->best_score = $best;
            } else {
                $au->status = 'inprogress';
            }

            $DB->update_record('airoleplay_assignment_user', $au);
        }
    }

    /**
     * Check if AI remediation should be triggered.
     * Called after evaluation when learner fails.
     */
    public function check_and_trigger_remediation(int $session_id): void {
        global $DB;

        $session  = $DB->get_record('airoleplay_session', ['id' => $session_id]);
        if (!$session || $session->passed) return;

        $scenario = $DB->get_record('airoleplay', ['id' => $session->airoleplay]);
        if (!$scenario) return;

        // Check attempts remaining.
        $attempts_used = $DB->count_records('airoleplay_session', [
            'userid'     => $session->userid,
            'airoleplay' => $session->airoleplay,
            'status'     => 'completed',
        ]);

        $max_attempts = (int)$scenario->max_attempts;
        if ($max_attempts > 0 && $attempts_used >= $max_attempts) {
            // All attempts exhausted - trigger AI remediation assignment.
            $this->trigger_ai_remediation($session->userid, $session_id, $scenario);
        }
    }

    /**
     * Trigger AI-driven remediation by creating a new assignment
     * for a related/easier scenario or the same scenario with coaching.
     */
    private function trigger_ai_remediation(int $userid, int $session_id, object $scenario): void {
        global $DB;

        // Mark the assignment user record.
        $DB->execute(
            "UPDATE {airoleplay_assignment_user} au
               JOIN {airoleplay_assignment} a ON a.id = au.assignment
                SET au.ai_remediation_triggered = 1, au.timemodified = :now
              WHERE au.userid = :uid AND a.airoleplay = :rid",
            ['now' => time(), 'uid' => $userid, 'rid' => $scenario->id]
        );

        // Notify the learner with coaching focus.
        \local_airoleplay_notifications\handler\notification_handler::send_remediation_notice(
            $userid,
            $session_id,
            $scenario
        );
    }

    /**
     * Process recurring assignment - create next cycle.
     */
    public function process_recurrence(object $assignment, array $rule): void {
        global $DB;

        $frequency = $rule['frequency'] ?? 'monthly';
        $now       = time();

        $interval = match($frequency) {
            'daily'     => 86400,
            'weekly'    => 604800,
            'monthly'   => 2592000,
            'quarterly' => 7776000,
            default     => 2592000,
        };

        // Check if it's time for next cycle.
        $last_created = $assignment->timemodified;
        if (($now - $last_created) < $interval) {
            return; // Not yet time.
        }

        // Reset all user assignments for this recurring assignment.
        $DB->execute(
            "UPDATE {airoleplay_assignment_user}
                SET status = 'assigned', attempts_used = 0,
                    timecompleted = NULL, timemodified = :now
              WHERE assignment = :aid",
            ['now' => $now, 'aid' => $assignment->id]
        );

        // Update due date for new cycle.
        $new_due = $assignment->due_date ? $assignment->due_date + $interval : null;
        $DB->set_field('airoleplay_assignment', 'due_date',      $new_due, ['id' => $assignment->id]);
        $DB->set_field('airoleplay_assignment', 'timemodified',  $now,     ['id' => $assignment->id]);
    }

    // ----------------------------------------------------------------
    // AUDIENCE RESOLVERS
    // ----------------------------------------------------------------

    private function resolve_users(array $userids): array {
        global $DB;
        if (empty($userids)) return [];
        [$in_sql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        return $DB->get_fieldset_select('user', 'id', "id $in_sql AND deleted = 0 AND suspended = 0", $params);
    }

    private function resolve_cohort(array $cohort_ids): array {
        global $DB;
        if (empty($cohort_ids)) return [];
        [$in_sql, $params] = $DB->get_in_or_equal($cohort_ids, SQL_PARAMS_NAMED);
        return $DB->get_fieldset_select('cohort_members', 'userid', "cohortid $in_sql", $params);
    }

    private function resolve_by_profile_field(string $purpose, array $values): array {
        if (empty($values)) return [];

        $field_shortname = \mod_airoleplay\profile\profile_field_mapper::get_field($purpose);
        if (!$field_shortname) return [];

        global $DB;

        $field = $DB->get_record('user_info_field', ['shortname' => $field_shortname]);
        if (!$field) return [];

        $userids = [];
        foreach ($values as $value) {
            $rows = $DB->get_fieldset_select(
                'user_info_data',
                'userid',
                "fieldid = :fid AND " . $DB->sql_like('data', ':val'),
                ['fid' => $field->id, 'val' => $DB->sql_like_escape((string)$value)]
            );
            $userids = array_merge($userids, $rows);
        }

        return array_unique($userids);
    }

    private function resolve_manager_reports(array $manager_userids): array {
        $userids = [];
        foreach ($manager_userids as $manager_id) {
            $team = \mod_airoleplay\profile\profile_field_mapper::get_team_members((int)$manager_id);
            $userids = array_merge($userids, $team);
        }
        return array_unique($userids);
    }

    private function resolve_course_enrolled(array $course_ids): array {
        global $DB;
        if (empty($course_ids)) return [];
        [$in_sql, $params] = $DB->get_in_or_equal($course_ids, SQL_PARAMS_NAMED);
        return $DB->get_fieldset_select(
            'user_enrolments ue
             JOIN {enrol} e ON e.id = ue.enrolid',
            'ue.userid',
            "e.courseid $in_sql AND ue.status = 0",
            $params
        );
    }
}
