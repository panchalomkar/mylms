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
 * Keeps sessions of the course Attendance activity (mod_attendance) in step with this activity.
 *
 * The first Attendance activity of the course is used; when the course has none, one is created. Each slot (a session
 * date of this activity) gets one attendance session named like the activity / session. Sessions that already have
 * attendance taken are never deleted, they are only unlinked.
 *
 * Nothing happens when mod_attendance is not installed.
 *
 * @package    mod_googlemeet
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class attendance_sync {
    /**
     * Is mod_attendance installed and enabled?
     *
     * @return bool
     */
    public static function available(): bool {
        global $DB;
        if (!\core_component::get_component_directory('mod_attendance')) {
            return false;
        }
        return (bool)$DB->get_field('modules', 'visible', ['name' => 'attendance']);
    }

    /**
     * Attendance activity of a course (the first one), created when missing.
     *
     * @param int $courseid
     * @param bool $create create an Attendance activity when the course has none
     * @return \mod_attendance_structure|null
     */
    public static function structure(int $courseid, bool $create = true): ?\mod_attendance_structure {
        global $CFG, $DB;
        if (!$courseid || $courseid == SITEID || !self::available()) {
            return null;
        }
        require_once($CFG->dirroot . '/mod/attendance/locallib.php');
        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course) {
            return null;
        }
        $cm = null;
        foreach (get_fast_modinfo($course)->get_instances_of('attendance') as $info) {
            if (empty($info->deletioninprogress)) {
                $cm = $info->get_course_module_record();
                break;
            }
        }
        if (!$cm && $create) {
            require_once($CFG->dirroot . '/course/modlib.php');
            $moduleinfo = (object)[
                'modulename' => 'attendance',
                'course' => $courseid,
                'section' => 0,
                'visible' => 1,
                'name' => get_string('modulename', 'attendance'),
                'introeditor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
                'grade' => 100,
            ];
            $moduleinfo = create_module($moduleinfo);
            $cm = get_coursemodule_from_id('attendance', $moduleinfo->coursemodule, $courseid, false, MUST_EXIST);
        }
        if (!$cm) {
            return null;
        }
        $att = $DB->get_record('attendance', ['id' => $cm->instance], '*', MUST_EXIST);
        return new \mod_attendance_structure($att, $cm, $course, \context_module::instance($cm->id));
    }

    /**
     * Create / update / remove attendance sessions.
     *
     * @param int $courseid
     * @param string $name attendance session description (shown as its name)
     * @param array $slots key => [timestart, duration in seconds]
     * @param array $map current links key => attendance session id
     * @param bool $qr QR based self marking (students scan a rotating QR code and are marked Present)
     * @return array new links key => attendance session id
     */
    public static function sync(int $courseid, string $name, array $slots, array $map, bool $qr = false): array {
        global $DB;
        $map = array_filter(array_map('intval', $map));
        if (!self::available()) {
            return $map;
        }
        $att = $slots ? self::structure($courseid, true) : null;
        $out = [];
        foreach ($slots as $key => [$start, $duration]) {
            $start = (int)$start;
            $duration = max(0, (int)$duration);
            if ($start <= 0) {
                continue;
            }
            $old = !empty($map[$key]) ? $DB->get_record('attendance_sessions', ['id' => $map[$key]]) : null;
            if ($old && $att && (int)$old->attendanceid !== (int)$att->id) {
                $old = null;
            }
            if ($old) {
                $upd = ['id' => $old->id, 'sessdate' => $start, 'duration' => $duration,
                    'description' => s($name), 'timemodified' => time()] + self::qrfields($qr, $old);
                $DB->update_record('attendance_sessions', (object)$upd);
                $sess = $DB->get_record('attendance_sessions', ['id' => $old->id]);
                if (function_exists('attendance_update_calendar_event')) {
                    attendance_update_calendar_event($sess);
                }
                $out[$key] = (int)$old->id;
            } else if ($att) {
                $sess = (object)([
                    'sessdate' => $start,
                    'duration' => $duration,
                    'groupid' => 0,
                    'description' => s($name),
                    'descriptionformat' => FORMAT_HTML,
                    'descriptionitemid' => 0,
                    'statusset' => 0,
                    'calendarevent' => 1,
                    'timemodified' => time(),
                    'absenteereport' => 1,
                    'studentsearlyopentime' => 0,
                ] + self::qrfields($qr, null));
                $out[$key] = (int)$att->add_session($sess);
            }
            unset($map[$key]);
        }
        // Slots that are gone: remove their sessions (kept, unlinked, when attendance was already taken).
        self::remove(array_values($map));
        return $out;
    }

    /**
     * Remove attendance sessions that were never taken.
     *
     * @param int[] $ids attendance session ids
     */
    public static function remove(array $ids): void {
        global $CFG, $DB;
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids || !self::available()) {
            return;
        }
        require_once($CFG->dirroot . '/mod/attendance/locallib.php');
        [$in, $params] = $DB->get_in_or_equal($ids);
        $byatt = [];
        foreach ($DB->get_records_select('attendance_sessions', "id {$in}", $params, '', 'id, attendanceid, lasttaken') as $s) {
            if (empty($s->lasttaken) && !$DB->record_exists('attendance_log', ['sessionid' => $s->id])) {
                $byatt[(int)$s->attendanceid][] = (int)$s->id;
            }
        }
        foreach ($byatt as $attid => $sids) {
            $att = $DB->get_record('attendance', ['id' => $attid]);
            $cm = $att ? get_coursemodule_from_instance('attendance', $attid, $att->course, false, IGNORE_MISSING) : null;
            if (!$cm) {
                continue;
            }
            $course = $DB->get_record('course', ['id' => $att->course], '*', MUST_EXIST);
            $structure = new \mod_attendance_structure($att, $cm, $course, \context_module::instance($cm->id));
            $structure->delete_sessions($sids);
        }
    }

    /**
     * QR self-marking fields of an attendance session.
     *
     * @param bool $qr
     * @param \stdClass|null $old existing session (keeps its QR secret)
     * @return array
     */
    protected static function qrfields(bool $qr, ?\stdClass $old): array {
        if (!$qr) {
            if ($old && empty($old->rotateqrcode)) {
                return [];
            }
            return ['studentscanmark' => 0, 'includeqrcode' => 0, 'rotateqrcode' => 0, 'rotateqrcodesecret' => '',
                'autoassignstatus' => 0, 'studentpassword' => ''];
        }
        // Same as the Attendance session form with "Rotate QR code": a random student password and QR secret. The
        // password is what shows the QR code icon in the Actions column of the session list.
        return ['studentscanmark' => 1, 'includeqrcode' => 0, 'rotateqrcode' => 1,
            'rotateqrcodesecret' => ($old && !empty($old->rotateqrcodesecret)) ? $old->rotateqrcodesecret :
                attendance_random_string(),
            'studentpassword' => ($old && (string)$old->studentpassword !== '') ? $old->studentpassword :
                attendance_random_string(),
            'autoassignstatus' => 1];
    }

    /**
     * Decode a stored link map.
     *
     * @param string|null $json
     * @return array
     */
    public static function decode(?string $json): array {
        $map = json_decode((string)$json, true);
        return is_array($map) ? $map : [];
    }
}
