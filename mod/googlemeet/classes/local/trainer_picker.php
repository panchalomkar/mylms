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

namespace mod_googlemeet\local;

/**
 * "Instructor Details" picker: Instructor Type (Internal / External) and the instructor(s) of the session.
 *
 *  - Internal: teachers from the course participants (Teacher / Non-editing teacher) and every user whose
 *    "internal_trainer" custom profile field is yes. On save, a selected internal trainer who is not enrolled in the
 *    course is enrolled (manual enrolment) with the Non-editing teacher role.
 *  - External: the external trainers of the Business Intelligence Trainer Directory
 *    (local/businessintelligence/trainerdata.php?tab=directory, table local_bi_ext_trainer). Mapped only - never enrolled.
 *
 * The form holds two hidden fields: the type (internal|external) and the comma separated ids of the selected
 * instructors (user ids, or Trainer Directory ids for external).
 *
 * @package    mod_googlemeet
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class trainer_picker {
    /** Component of the strings. */
    const COMPONENT = 'mod_googlemeet';

    /**
     * Comma separated ids to int[].
     *
     * @param mixed $value string, int[] or null
     * @return int[]
     */
    public static function ids($value): array {
        if (is_array($value)) {
            $value = implode(',', $value);
        }
        return array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,;|]+/', (string)$value)))));
    }

    /**
     * Short name of the profile field that marks internal trainers.
     *
     * @return string
     */
    protected static function flagfield(): string {
        $f = get_config('local_businessintelligence', 'trainerfield');
        return is_string($f) && trim($f) !== '' ? trim($f) : 'internal_trainer';
    }

    /**
     * Is a profile field value "yes"?
     *
     * @param string|null $v
     * @return bool
     */
    protected static function truthy(?string $v): bool {
        $v = \core_text::strtolower(trim((string)$v));
        return $v !== '' && !in_array($v, ['0', 'no', 'n', 'false', 'off', 'none', '-'], true);
    }

    /**
     * Internal instructors: course teachers + internal_trainer = yes (+ already selected users).
     *
     * @param int $courseid
     * @param int[] $selected
     * @return array [['id', 'name', 'email', 'enrolled' => bool]]
     */
    public static function internal_options(int $courseid, array $selected = []): array {
        global $DB;
        $ids = [];
        $teachers = [];
        $context = ($courseid && $courseid != SITEID) ? \context_course::instance($courseid, IGNORE_MISSING) : null;
        if ($context) {
            $teachers = $DB->get_fieldset_sql("SELECT DISTINCT ra.userid
                                                 FROM {role_assignments} ra
                                                 JOIN {role} r ON r.id = ra.roleid
                                                WHERE ra.contextid = :ctx
                                                      AND (r.archetype IN ('editingteacher', 'teacher')
                                                           OR r.shortname IN ('editingteacher', 'teacher'))",
                ['ctx' => $context->id]);
            $ids = $teachers;
        }
        $fieldid = $DB->get_field('user_info_field', 'id', ['shortname' => self::flagfield()]);
        if ($fieldid) {
            foreach ($DB->get_records('user_info_data', ['fieldid' => $fieldid], '', 'id, userid, data') as $r) {
                if (self::truthy($r->data)) {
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
            $out[] = ['id' => (int)$u->id, 'name' => fullname($u), 'email' => (string)$u->email,
                'enrolled' => $context ? is_enrolled($context, $u->id, '', false) : false];
        }
        return $out;
    }

    /**
     * External instructors of the Trainer Directory.
     *
     * @return array [['id', 'name', 'email']]
     */
    public static function external_options(): array {
        global $DB;
        $out = [];
        if (!$DB->get_manager()->table_exists('local_bi_ext_trainer')) {
            return $out;
        }
        foreach ($DB->get_records('local_bi_ext_trainer', null, 'fullname', 'id, fullname, email') as $x) {
            $out[] = ['id' => (int)$x->id, 'name' => format_string($x->fullname, true, ['escape' => false]),
                'email' => (string)$x->email];
        }
        return $out;
    }

    /**
     * Add the "Instructor Details" block to a form.
     *
     * @param \MoodleQuickForm $mform
     * @param int $courseid
     * @param string $type current type (internal|external)
     * @param int[] $selected current instructor ids of that type
     * @param string $typename name of the hidden type field
     * @param string $idsname name of the hidden ids field
     */
    public static function add_elements(\MoodleQuickForm $mform, int $courseid, string $type, array $selected,
            string $typename = 'instructortype', string $idsname = 'instructorids'): void {
        global $PAGE, $CFG;
        $c = self::COMPONENT;
        $type = $type === 'external' ? 'external' : 'internal';
        $mform->addElement('hidden', $typename, $type, ['id' => 'id_' . $typename]);
        $mform->setType($typename, PARAM_ALPHA);
        $mform->setDefault($typename, $type);
        $mform->addElement('hidden', $idsname, implode(',', $selected), ['id' => 'id_' . $idsname]);
        $mform->setType($idsname, PARAM_SEQUENCE);
        $mform->setDefault($idsname, implode(',', $selected));

        $uid = \html_writer::random_id('tp');
        $data = [
            'internal' => self::internal_options($courseid, $type === 'internal' ? $selected : []),
            'external' => self::external_options(),
            'typefield' => $typename,
            'idsfield' => $idsname,
            'directoryurl' => file_exists($CFG->dirroot . '/local/businessintelligence/trainerdata.php') ?
                (new \moodle_url('/local/businessintelligence/trainerdata.php', ['tab' => 'directory']))->out(false) : '',
            'strings' => [],
        ];
        foreach (['tp_internalgroup', 'tp_externalgroup', 'tp_selected', 'tp_clear', 'tp_none', 'tp_noresults',
                'tp_nointernal', 'tp_noexternal', 'tp_required', 'tp_remove', 'tp_notenrolled', 'tp_adddirectory'] as $k) {
            $data['strings'][$k] = get_string($k, $c);
        }
        $html = \html_writer::start_div('tp-wrap form-group row fitem', ['id' => $uid]);
        $html .= \html_writer::start_div('col-12');
        $html .= \html_writer::start_div('tp', ['data-region' => 'tp', 'data-type' => $type]);
        $html .= '<script type="application/json" data-region="tp-data">' .
            json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';
        $html .= '<div class="tp-head"><span class="tp-headicon" aria-hidden="true">' . self::icon('user') . '</span>' .
            '<h3 class="tp-title">' . s(get_string('tp_title', $c)) . '</h3></div>';
        $html .= '<p class="tp-desc">' . s(get_string('tp_desc', $c)) . '</p>';
        $html .= '<div class="tp-row"><div class="tp-label" id="' . $uid . '-typelabel">' . s(get_string('tp_type', $c)) .
            ' <span class="tp-star">*</span></div><div class="tp-control"><div class="tp-types" role="radiogroup" ' .
            'aria-labelledby="' . $uid . '-typelabel">';
        foreach (['internal', 'external'] as $t) {
            $html .= '<button type="button" class="tp-typebtn" role="radio" data-value="' . $t . '" aria-checked="' .
                ($t === $type ? 'true' : 'false') . '"><span class="tp-radio" aria-hidden="true"></span>' .
                s(get_string('tp_' . $t, $c)) . '</button>';
        }
        $html .= '</div></div></div>';
        $html .= '<div class="tp-row"><div class="tp-label"><label for="' . $uid . '-search">' .
            s(get_string('tp_select', $c)) . ' <span class="tp-star">*</span></label></div><div class="tp-control">' .
            '<div class="tp-combo" data-region="combo">' .
            '<span class="tp-searchicon" aria-hidden="true">' . self::icon('search') . '</span>' .
            '<input type="text" class="tp-search" id="' . $uid . '-search" data-region="search" autocomplete="off" ' .
            'role="combobox" aria-expanded="false" aria-controls="' . $uid . '-list" placeholder="' .
            s(get_string('tp_search', $c)) . '">' .
            '<button type="button" class="tp-chevron" data-region="toggle" tabindex="-1" aria-label="' .
            s(get_string('tp_select', $c)) . '">' . self::icon('chevron') . '</button>' .
            '<div class="tp-panel" data-region="panel" hidden><div class="tp-group" data-region="group"></div>' .
            '<ul class="tp-list" id="' . $uid . '-list" role="listbox" aria-multiselectable="true" data-region="list"></ul></div>' .
            '</div><div class="tp-error" data-region="error" hidden></div></div></div>';
        $html .= '<div class="tp-selected" data-region="selected"></div>';
        $html .= \html_writer::end_div() . \html_writer::end_div() . \html_writer::end_div();
        $mform->addElement('html', $html);
        $PAGE->requires->js_call_amd($c . '/trainerpicker', 'init', [$uid]);
    }

    /**
     * Type and instructor ids stored on a record.
     *
     * @param \stdClass|array|null $record
     * @param string $internalfield column with user ids
     * @param string $externalfield column with Trainer Directory ids
     * @param string $typefield column with the type
     * @return array [type, int[]]
     */
    public static function current($record, string $internalfield, string $externalfield,
            string $typefield = 'instructortype'): array {
        $record = (array)$record;
        $int = self::ids($record[$internalfield] ?? '');
        $ext = self::ids($record[$externalfield] ?? '');
        $type = $record[$typefield] ?? '';
        if ($type !== 'internal' && $type !== 'external') {
            $type = $ext && !$int ? 'external' : 'internal';
        }
        return [$type, $type === 'external' ? $ext : $int];
    }

    /**
     * Submitted type and ids, validated against the offered instructors.
     *
     * @param string $type
     * @param mixed $ids
     * @param int $courseid
     * @return array [type, internal int[], external int[]]
     */
    public static function parse(string $type, $ids, int $courseid): array {
        $type = $type === 'external' ? 'external' : 'internal';
        $ids = self::ids($ids);
        if ($type === 'internal') {
            $allowed = array_column(self::internal_options($courseid, []), 'id');
            return [$type, array_values(array_intersect($ids, $allowed)), []];
        }
        $allowed = array_column(self::external_options(), 'id');
        return [$type, [], array_values(array_intersect($ids, $allowed))];
    }

    /**
     * Enrol internal trainers who are not enrolled in the course (Non-editing teacher) and give the Non-editing
     * teacher role to enrolled users without any teacher role.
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

    /**
     * Inline icon.
     *
     * @param string $name user|search|chevron
     * @return string
     */
    protected static function icon(string $name): string {
        $paths = [
            'user' => '<circle cx="12" cy="8" r="4.2" fill="currentColor"></circle>' .
                '<path d="M4 21c0-4.4 3.6-7.5 8-7.5s8 3.1 8 7.5z" fill="currentColor"></path>',
            'search' => '<circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="2"></circle>' .
                '<path d="m20 20-3.6-3.6" stroke="currentColor" stroke-width="2" stroke-linecap="round"></path>',
            'chevron' => '<path d="m6 9 6 6 6-6" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" ' .
                'stroke-linejoin="round"></path>',
        ];
        return '<svg viewBox="0 0 24 24" width="20" height="20" focusable="false">' . $paths[$name] . '</svg>';
    }
}
