<?php
/**
 * Competency Engine - bridges AI evaluation results with Moodle core competencies.
 *
 * @package    local_airoleplay_competency
 * @copyright  2024 Enterprise AI Learning Platform
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_airoleplay_competency\engine;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/completionlib.php');

class competency_engine {

    /**
     * Sync a session's AI competency results to Moodle core competency framework.
     * Only runs if competency framework is enabled and competencies are mapped.
     */
    public static function sync_session_competencies(int $session_id): void {
        global $DB, $CFG;

        // Check Moodle competency framework is enabled.
        if (empty($CFG->enablecompetencies)) {
            return;
        }

        $session  = $DB->get_record('airoleplay_session', ['id' => $session_id]);
        if (!$session) return;

        $scenario = $DB->get_record('airoleplay', ['id' => $session->airoleplay]);
        if (!$scenario) return;

        // Get AI competency results that have a Moodle competency mapping.
        $comp_results = $DB->get_records_select(
            'airoleplay_competency_result',
            'session = :sid AND moodle_competency_id IS NOT NULL',
            ['sid' => $session_id]
        );

        if (empty($comp_results)) return;

        $cm      = get_coursemodule_from_instance('airoleplay', $session->airoleplay);
        $context = \context_module::instance($cm->id);

        foreach ($comp_results as $result) {
            try {
                self::rate_competency(
                    $session->userid,
                    (int)$result->moodle_competency_id,
                    (float)$result->score,
                    $cm->course,
                    $context
                );
            } catch (\Throwable $e) {
                debugging("Failed to sync competency {$result->competency_key}: " . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
    }

    /**
     * Rate a Moodle competency based on AI score.
     * Maps 0-100 AI score to Moodle proficiency scale.
     */
    private static function rate_competency(
        int $userid,
        int $competency_id,
        float $score,
        int $courseid,
        \context $context
    ): void {
        // Map score to proficiency rating (Moodle default scale: 1-4).
        $rating = match(true) {
            $score >= 85 => 4, // Expert/Proficient
            $score >= 70 => 3, // Developing
            $score >= 50 => 2, // Beginning
            default      => 1, // Not yet competent
        };

        $comp = \core_competency\competency::get_record(['id' => $competency_id]);
        if (!$comp) return;

        // Record user competency evidence.
        \core_competency\api::grade_competency_in_course(
            $courseid,
            $userid,
            $competency_id,
            $rating
        );
    }

    /**
     * Get skill gap analysis for a user.
     * Compares user's average competency scores against benchmark.
     */
    public static function get_skill_gap_analysis(int $userid, ?string $dept = null, int $since = 0): array {
        global $DB;

        $since = $since ?: strtotime('-90 days');

        // User's average scores per competency.
        $user_scores = $DB->get_records_sql(
            "SELECT cr.competency_key, cr.competency_label, AVG(cr.score) AS avg_score, COUNT(cr.id) AS count
               FROM {airoleplay_competency_result} cr
               JOIN {airoleplay_session} s ON s.id = cr.session
              WHERE s.userid = :uid AND s.timecompleted >= :since AND s.status = 'completed'
           GROUP BY cr.competency_key, cr.competency_label",
            ['uid' => $userid, 'since' => $since]
        );

        // Benchmark: average scores for same department.
        $benchmark_scores = [];
        if ($dept) {
            $benchmark_scores = $DB->get_records_sql(
                "SELECT cr.competency_key, AVG(cr.score) AS avg_score
                   FROM {airoleplay_competency_result} cr
                   JOIN {airoleplay_session} s ON s.id = cr.session
                  WHERE s.user_dept = :dept AND s.timecompleted >= :since AND s.status = 'completed'
               GROUP BY cr.competency_key",
                ['dept' => $dept, 'since' => $since]
            );
        }

        // Build gap analysis.
        $gaps = [];
        foreach ($user_scores as $comp) {
            $user_avg      = round((float)$comp->avg_score, 1);
            $benchmark_avg = isset($benchmark_scores[$comp->competency_key])
                ? round((float)$benchmark_scores[$comp->competency_key]->avg_score, 1)
                : null;

            $gap = $benchmark_avg !== null ? $benchmark_avg - $user_avg : (100 - $user_avg);

            $gaps[] = [
                'key'            => $comp->competency_key,
                'label'          => $comp->competency_label,
                'user_score'     => $user_avg,
                'benchmark'      => $benchmark_avg,
                'gap'            => round($gap, 1),
                'gap_severity'   => self::classify_gap($gap),
                'sample_count'   => (int)$comp->count,
            ];
        }

        // Sort by gap descending (biggest gaps first).
        usort($gaps, fn($a, $b) => $b['gap'] <=> $a['gap']);

        return $gaps;
    }

    /**
     * Get competency heatmap data for a group of users (department/team).
     */
    public static function get_competency_heatmap(array $userids, int $since = 0): array {
        global $DB;

        if (empty($userids)) return [];

        $since = $since ?: strtotime('-90 days');
        [$in_sql, $in_params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);

        $rows = $DB->get_records_sql(
            "SELECT s.userid, u.firstname, u.lastname,
                    cr.competency_key, cr.competency_label,
                    AVG(cr.score) AS avg_score
               FROM {airoleplay_competency_result} cr
               JOIN {airoleplay_session} s ON s.id = cr.session
               JOIN {user} u ON u.id = s.userid
              WHERE s.userid $in_sql
                AND s.timecompleted >= :since
                AND s.status = 'completed'
           GROUP BY s.userid, u.firstname, u.lastname, cr.competency_key, cr.competency_label",
            array_merge($in_params, ['since' => $since])
        );

        // Build heatmap matrix: users × competencies.
        $matrix     = [];
        $all_comps  = [];
        $all_users  = [];

        foreach ($rows as $row) {
            $user_key  = $row->userid;
            $comp_key  = $row->competency_key;

            $all_users[$user_key] = fullname($row);
            $all_comps[$comp_key] = $row->competency_label;
            $matrix[$user_key][$comp_key] = round((float)$row->avg_score, 1);
        }

        return [
            'users'        => $all_users,
            'competencies' => $all_comps,
            'matrix'       => $matrix,
        ];
    }

    /**
     * Generate AI-powered remediation plan for a user's skill gaps.
     */
    public static function generate_remediation_plan(int $userid, array $gaps): array {
        if (empty($gaps)) return [];

        // Only remediate significant gaps.
        $significant_gaps = array_filter($gaps, fn($g) => $g['gap'] > 15);

        if (empty($significant_gaps)) return [];

        $orchestrator = new \local_airoleplay_ai\orchestrator\ai_orchestrator();

        // Build prompt for remediation recommendations.
        $gap_summary = array_map(
            fn($g) => "{$g['label']}: score {$g['user_score']}/100 (gap: {$g['gap']} points)",
            array_slice($significant_gaps, 0, 5)
        );

        $prompt = "Based on these skill gaps for a professional learner:\n" .
                  implode("\n", $gap_summary) . "\n\n" .
                  "Generate a JSON remediation plan with: scenario_recommendations (array of roleplay types to practice), " .
                  "learning_resources (generic resource types, not URLs), timeline_weeks (int), " .
                  "priority_competency (most critical to fix first), coaching_message (motivating 2-sentence plan summary).";

        try {
            // Use AI to generate personalised remediation.
            $provider = (new \local_airoleplay_ai\provider\provider_factory())->make(
                get_config('local_airoleplay_ai', 'primary_provider') ?: 'ollama'
            );
            $result = $provider->chat([
                ['role' => 'user', 'content' => $prompt]
            ], ['temperature' => 0.3, 'max_tokens' => 1024]);

            $plan = json_decode(
                preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $result['content']),
                true
            );

            return is_array($plan) ? $plan : [];
        } catch (\Throwable $e) {
            return [
                'priority_competency'       => $significant_gaps[0]['label'] ?? '',
                'coaching_message'          => 'Focus on your weakest areas through regular practice.',
                'timeline_weeks'            => 4,
                'scenario_recommendations'  => [],
                'learning_resources'        => [],
            ];
        }
    }

    /**
     * Sync all sessions pending competency sync.
     */
    public static function sync_all_pending(): void {
        global $DB;

        // Get recently evaluated sessions not yet synced to Moodle competencies.
        $sessions = $DB->get_records_select(
            'airoleplay_session',
            "evaluated_by_ai = 1 AND status = 'completed' AND evaluation_time > :since",
            ['since' => time() - 86400], // Last 24h.
            'evaluation_time ASC',
            'id',
            0,
            100
        );

        foreach ($sessions as $session) {
            try {
                self::sync_session_competencies($session->id);
            } catch (\Throwable $e) {
                debugging("Competency sync failed for session {$session->id}: " . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
    }

    /**
     * Classify gap severity.
     */
    private static function classify_gap(float $gap): string {
        if ($gap >= 30) return 'critical';
        if ($gap >= 15) return 'significant';
        if ($gap >= 5)  return 'moderate';
        return 'minimal';
    }
}
