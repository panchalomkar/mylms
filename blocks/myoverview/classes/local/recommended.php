<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace block_myoverview\local;

use core_course\external\course_summary_exporter;

/**
 * Recommended courses resolver + shared card data builder.
 *
 * A course is "recommended" when the user is ENROLLED in it AND it reached the
 * user through one of:
 *   - local_skillgap  : course mapped to a competency / sub-competency the user
 *                       scored below "competent" on (the auto-enrol trigger).
 *   - local_enroll_by_profile (Rule Engine): a course-type rule (category = 1)
 *                       that matched the user (local_enrol_prof_user_rule).
 *
 * Once recommended it always stays in the tab (in progress, future or past),
 * as long as the enrolment exists.
 *
 * @package    block_myoverview
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recommended {

    /** Rule engine category for course assignment. */
    const RULE_CATEGORY_COURSE = 1;

    /**
     * Course ids → source info for the given user.
     *
     * @param int $userid
     * @return array [courseid => ['skillgap' => [names], 'rule' => [names]]]
     */
    public static function get_sources(int $userid): array {
        global $DB;

        $dbman   = $DB->get_manager();
        $sources = [];

        $add = function(int $courseid, string $type, string $label) use (&$sources) {
            if (!isset($sources[$courseid])) {
                $sources[$courseid] = ['skillgap' => [], 'rule' => []];
            }
            $label = trim($label);
            if ($label !== '' && !in_array($label, $sources[$courseid][$type], true)) {
                $sources[$courseid][$type][] = $label;
            }
            $sources[$courseid]['has' . $type] = true;
        };

        // ---- Skill Gap: main competency mappings. ----
        if ($dbman->table_exists('local_skillgap_comp_course') && $dbman->table_exists('local_skillgap_score')) {
            $hassubfield = $dbman->field_exists('local_skillgap_score', 'subcompid');
            $mainonly    = $hassubfield ? 'AND (s.subcompid IS NULL OR s.subcompid = 0)' : '';
            $sql = "SELECT DISTINCT cc.id, cc.courseid, comp.name
                      FROM {local_skillgap_comp_course} cc
                      JOIN {local_skillgap_score} s ON s.compid = cc.compid
                                                   AND s.userid = :userid
                                                   AND s.status <> :competent
                                                   $mainonly
                 LEFT JOIN {local_skillgap_comp} comp ON comp.id = cc.compid";
            foreach ($DB->get_records_sql($sql, ['userid' => $userid, 'competent' => 'competent']) as $r) {
                $add((int)$r->courseid, 'skillgap', (string)$r->name);
            }

            // ---- Skill Gap: sub / sub-sub competency mappings. ----
            if ($hassubfield && $dbman->table_exists('local_skillgap_subcomp_course')) {
                $sql = "SELECT DISTINCT sc.id, sc.courseid, sub.name
                          FROM {local_skillgap_subcomp_course} sc
                          JOIN {local_skillgap_score} s ON s.subcompid = sc.subcompid
                                                       AND s.userid = :userid
                                                       AND s.status <> :competent
                     LEFT JOIN {local_skillgap_subcomp} sub ON sub.id = sc.subcompid";
                foreach ($DB->get_records_sql($sql, ['userid' => $userid, 'competent' => 'competent']) as $r) {
                    $add((int)$r->courseid, 'skillgap', (string)$r->name);
                }
            }
        }

        // ---- Rule Engine: course rules matched for this user. ----
        if ($dbman->table_exists('local_enrol_prof_user_rule') && $dbman->table_exists('local_enroll_by_profile')) {
            $sql = "SELECT DISTINCT r.id, r.name, r.rulename, r.selected_elements
                      FROM {local_enrol_prof_user_rule} ur
                      JOIN {local_enroll_by_profile} r ON r.id = ur.ruleid
                     WHERE ur.userid = :userid AND r.category = :cat";
            $rules = $DB->get_records_sql($sql, ['userid' => $userid, 'cat' => self::RULE_CATEGORY_COURSE]);
            foreach ($rules as $rule) {
                $ids = json_decode((string)$rule->selected_elements, true);
                if (!is_array($ids)) {
                    $ids = explode(',', str_replace(['[', ']', '"'], '', (string)$rule->selected_elements));
                }
                $label = (string)($rule->name ?: $rule->rulename);
                foreach ($ids as $cid) {
                    $cid = (int)$cid;
                    if ($cid > 0) {
                        $add($cid, 'rule', $label);
                    }
                }
            }
        }

        return $sources;
    }

    /**
     * Recommended courses for a user, already exported as card data.
     *
     * @param int $userid
     * @return array
     */
    public static function get_courses(int $userid): array {
        $sources = self::get_sources($userid);
        if (empty($sources)) {
            return [];
        }

        // Only courses the user is actually enrolled in (active enrolment).
        $enrolled = enrol_get_all_users_courses($userid, true, 'id, fullname, shortname, category, startdate,
            enddate, visible, summary, summaryformat, enablecompletion');
        $courses = [];
        foreach ($enrolled as $course) {
            if (!isset($sources[$course->id]) || $course->id == SITEID) {
                continue;
            }
            $card = self::export_card($course, $userid);
            if (!$card) {
                continue;
            }
            $src = $sources[$course->id];
            $card['recsources'] = [];
            if (!empty($src['hasskillgap'])) {
                $card['recsources'][] = [
                    'key' => 'skillgap',
                    'label' => get_string('recsource_skillgap', 'block_myoverview'),
                    'detail' => implode(', ', $src['skillgap']),
                ];
            }
            if (!empty($src['hasrule'])) {
                $card['recsources'][] = [
                    'key' => 'rule',
                    'label' => get_string('recsource_rule', 'block_myoverview'),
                    'detail' => implode(', ', $src['rule']),
                ];
            }
            $card['isrecommended'] = true;
            $courses[] = $card;
        }

        \core_collator::asort_array_of_arrays_by_key($courses, 'fullname');
        return array_values($courses);
    }

    /**
     * Card data for one course (same shape the block_myoverview/view-cards template expects,
     * plus teacher + activity counts).
     *
     * @param \stdClass $course
     * @param int $userid
     * @return array|null
     */
    public static function export_card(\stdClass $course, int $userid): ?array {
        global $DB;

        $context = \context_course::instance($course->id, IGNORE_MISSING);
        if (!$context) {
            return null;
        }
        if (!$course->visible && !has_capability('moodle/course:viewhiddencourses', $context, $userid)) {
            return null;
        }

        $meta = self::get_meta($course, $userid);

        $category = \core_course_category::get($course->category, IGNORE_MISSING, true);
        $favourites = \core_favourites\service_factory::get_service_for_user_context(\context_user::instance($userid));
        $isfav = $favourites->favourite_exists('core_course', 'courses', $course->id, $context);
        $hidden = (bool)get_user_preferences('block_myoverview_hidden_course_' . $course->id, 0, $userid);
        $lastaccess = (int)$DB->get_field('user_lastaccess', 'timeaccess', ['userid' => $userid, 'courseid' => $course->id]);

        return [
            'id' => (int)$course->id,
            'fullname' => format_string($course->fullname, true, ['context' => $context]),
            'shortname' => format_string($course->shortname, true, ['context' => $context]),
            'viewurl' => (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
            'courseimage' => course_summary_exporter::get_course_image($course) ?: '',
            'coursecategory' => $category ? $category->get_formatted_name() : '',
            'showcoursecategory' => (bool)$category,
            'hasprogress' => $meta['activitytotal'] > 0,
            'progress' => $meta['progress'],
            'teacher' => $meta['teacher'],
            'hasteacher' => $meta['teacher'] !== '',
            'activitydone' => $meta['activitydone'],
            'activitytotal' => $meta['activitytotal'],
            'hasactivities' => $meta['activitytotal'] > 0,
            'isfavourite' => $isfav,
            'hidden' => $hidden,
            'visible' => (bool)$course->visible,
            'lastaccess' => $lastaccess,
        ];
    }

    /**
     * Teacher + activity completion counts for a course.
     *
     * @param \stdClass $course
     * @param int $userid
     * @return array
     */
    public static function get_meta(\stdClass $course, int $userid): array {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');

        // First course contact (respects $CFG->coursecontact, i.e. Teacher by default).
        $teacher = '';
        try {
            $element = new \core_course_list_element($course);
            foreach ($element->get_course_contacts() as $contact) {
                $teacher = $contact['username'];
                break;
            }
        } catch (\Throwable $e) {
            $teacher = '';
        }

        $done = 0;
        $total = 0;
        $completion = new \completion_info($course);
        if ($completion->is_enabled()) {
            $modinfo = get_fast_modinfo($course, $userid);
            foreach ($modinfo->get_cms() as $cm) {
                if (!$cm->uservisible || $cm->deletioninprogress || $cm->completion == COMPLETION_TRACKING_NONE) {
                    continue;
                }
                $total++;
                $data = $completion->get_data($cm, true, $userid);
                if (in_array((int)$data->completionstate, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true)) {
                    $done++;
                }
            }
        }

        return [
            'courseid' => (int)$course->id,
            'teacher' => $teacher,
            'activitydone' => $done,
            'activitytotal' => $total,
            'progress' => $total ? (int)floor(($done / $total) * 100) : 0,
        ];
    }
}
