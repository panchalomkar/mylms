<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_businessintelligence\local;

/**
 * Trainer selection on the settings of ILT (face-to-face), Zoom and Google Meet sessions.
 *
 * The activity form offers a Trainer type (Internal / External):
 *  - Internal: the teachers of the course (Teacher / Non-editing teacher from course participants) and every user whose
 *    "internal_trainer" profile field is yes. A selected internal trainer who is not enrolled in the course is enrolled
 *    and given the Non-editing teacher role.
 *  - External: the external trainers of the Trainer Directory (local/businessintelligence/trainerdata.php). They are
 *    only mapped to the session; nobody is enrolled.
 *
 * Activities store user ids in "instructors" and Trainer Directory ids in "extinstructors", plus "instructortype".
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class instructors {
    /**
     * Comma separated ids to int[].
     *
     * @param string|null $value
     * @return int[]
     */
    public static function ids(?string $value): array {
        return array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,;|]+/', (string)$value)))));
    }

    /**
     * Internal trainers offered for a course: course teachers + users with the internal trainer profile field set.
     *
     * @param int $courseid
     * @param int[] $selected always offered
     * @return array userid => "Name (email)"
     */
    public static function internal_options(int $courseid, array $selected = []): array {
        global $DB;
        $ids = [];
        if ($courseid && $courseid != SITEID && ($context = \context_course::instance($courseid, IGNORE_MISSING))) {
            $ids = $DB->get_fieldset_sql("SELECT DISTINCT ra.userid
                                            FROM {role_assignments} ra
                                            JOIN {role} r ON r.id = ra.roleid
                                           WHERE ra.contextid = :ctx
                                                 AND (r.archetype IN ('editingteacher', 'teacher')
                                                      OR r.shortname IN ('editingteacher', 'teacher'))",
                ['ctx' => $context->id]);
        }
        $fieldid = $DB->get_field('user_info_field', 'id', ['shortname' => trainers::flagfield()]);
        if ($fieldid) {
            foreach ($DB->get_records('user_info_data', ['fieldid' => $fieldid], '', 'id, userid, data') as $r) {
                if (trainers::truthy($r->data)) {
                    $ids[] = (int)$r->userid;
                }
            }
        }
        $ids = array_values(array_unique(array_map('intval', array_merge($ids, $selected))));
        if (!$ids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $out = [];
        foreach ($DB->get_records_sql("SELECT u.id, u.email, {$names} FROM {user} u
                                        WHERE u.id {$in} AND u.deleted = 0 AND u.suspended = 0 AND u.username <> 'guest'
                                     ORDER BY u.firstname, u.lastname", $params) as $u) {
            $out[(int)$u->id] = fullname($u) . ' (' . $u->email . ')';
        }
        return $out;
    }

    /**
     * External trainers of the Trainer Directory.
     *
     * @return array id => "Name (email)"
     */
    public static function external_options(): array {
        global $DB;
        $out = [];
        if (!$DB->get_manager()->table_exists('local_bi_ext_trainer')) {
            return $out;
        }
        foreach ($DB->get_records('local_bi_ext_trainer', null, 'fullname', 'id, fullname, email') as $x) {
            $out[(int)$x->id] = format_string($x->fullname) . ' (' . $x->email . ')';
        }
        return $out;
    }

    /**
     * Add the trainer fields to an activity form (call in the General section).
     *
     * @param \MoodleQuickForm $mform
     * @param int $courseid
     * @param \stdClass|null $current activity record being edited
     */
    public static function add_form_elements(\MoodleQuickForm $mform, int $courseid, ?\stdClass $current): void {
        $p = 'local_businessintelligence';
        $mform->addElement('select', 'instructortype', get_string('in_trainertype', $p), [
            'internal' => get_string('internal', $p),
            'external' => get_string('external', $p),
        ]);
        $mform->setDefault('instructortype', 'internal');
        $mform->addHelpButton('instructortype', 'in_trainertype', $p);

        $mform->addElement('autocomplete', 'instructors_internal', get_string('in_internal', $p),
            self::internal_options($courseid, self::ids($current->instructors ?? '')), [
                'multiple' => true,
                'noselectionstring' => get_string('in_none', $p),
                'placeholder' => get_string('in_search', $p),
            ]);
        $mform->setType('instructors_internal', PARAM_INT);
        $mform->addHelpButton('instructors_internal', 'in_internal', $p);
        $mform->hideIf('instructors_internal', 'instructortype', 'neq', 'internal');

        $external = self::external_options();
        $mform->addElement('autocomplete', 'instructors_external', get_string('in_external', $p), $external, [
            'multiple' => true,
            'noselectionstring' => get_string($external ? 'in_none' : 'in_noexternal', $p),
            'placeholder' => get_string('in_search', $p),
        ]);
        $mform->setType('instructors_external', PARAM_INT);
        $mform->addHelpButton('instructors_external', 'in_external', $p);
        $mform->hideIf('instructors_external', 'instructortype', 'neq', 'external');
    }

    /**
     * Form defaults from the stored activity.
     *
     * @param array $defaults
     */
    public static function preprocess(array &$defaults): void {
        $ext = self::ids($defaults['extinstructors'] ?? '');
        $type = $defaults['instructortype'] ?? '';
        if ($type !== 'internal' && $type !== 'external') {
            $type = $ext && !self::ids($defaults['instructors'] ?? '') ? 'external' : 'internal';
        }
        $defaults['instructortype'] = $type;
        $defaults['instructors_internal'] = self::ids($defaults['instructors'] ?? '');
        $defaults['instructors_external'] = $ext;
    }

    /**
     * Turn the submitted form into the stored columns and enrol selected internal trainers.
     *
     * @param \stdClass $data form data (instructortype, instructors_internal, instructors_external)
     * @param int $courseid
     */
    public static function postprocess(\stdClass $data, int $courseid): void {
        $type = ($data->instructortype ?? 'internal') === 'external' ? 'external' : 'internal';
        $internal = array_values(array_unique(array_filter(array_map('intval', (array)($data->instructors_internal ?? [])))));
        $external = array_values(array_unique(array_filter(array_map('intval', (array)($data->instructors_external ?? [])))));
        $data->instructortype = $type;
        $data->instructors = $type === 'internal' ? implode(',', $internal) : '';
        $data->extinstructors = $type === 'external' ? implode(',', $external) : '';
        if ($type === 'internal' && $internal) {
            self::enrol_internal($courseid, $internal);
        }
    }

    /**
     * Make sure internal trainers can teach the course: enrol (manual enrolment) users who are not enrolled and give
     * the Non-editing teacher role to anyone who has no teacher role in the course yet.
     *
     * @param int $courseid
     * @param int[] $userids
     * @return int[] users enrolled now
     */
    public static function enrol_internal(int $courseid, array $userids): array {
        global $DB, $CFG;
        require_once($CFG->libdir . '/enrollib.php');
        if (!$courseid || $courseid == SITEID || !$userids) {
            return [];
        }
        $context = \context_course::instance($courseid, IGNORE_MISSING);
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'teacher']);
        if (!$roleid) {
            $roleid = (int)$DB->get_field_sql("SELECT MIN(id) FROM {role} WHERE archetype = 'teacher'");
        }
        if (!$context || !$roleid) {
            return [];
        }
        $plugin = enrol_get_plugin('manual');
        $instance = null;
        if ($plugin) {
            $instance = $DB->get_record('enrol', ['courseid' => $courseid, 'enrol' => 'manual'], '*', IGNORE_MULTIPLE);
            if (!$instance && ($course = $DB->get_record('course', ['id' => $courseid]))) {
                $id = $plugin->add_default_instance($course);
                $instance = $id ? $DB->get_record('enrol', ['id' => $id]) : null;
            }
        }
        $teacherroles = $DB->get_fieldset_sql("SELECT id FROM {role}
                                                WHERE archetype IN ('editingteacher', 'teacher')
                                                      OR shortname IN ('editingteacher', 'teacher')");
        $enrolled = [];
        foreach ($userids as $uid) {
            if (!$DB->record_exists('user', ['id' => $uid, 'deleted' => 0])) {
                continue;
            }
            if (!is_enrolled($context, $uid, '', false) && $instance && $plugin) {
                $plugin->enrol_user($instance, $uid, $roleid);
                $enrolled[] = $uid;
                continue;
            }
            [$in, $params] = $DB->get_in_or_equal($teacherroles ?: [-1], SQL_PARAMS_NAMED);
            $params += ['ctx' => $context->id, 'uid' => $uid];
            if (!$DB->record_exists_select('role_assignments', "contextid = :ctx AND userid = :uid AND roleid {$in}", $params)) {
                role_assign($roleid, $uid, $context->id);
            }
        }
        return $enrolled;
    }
}
