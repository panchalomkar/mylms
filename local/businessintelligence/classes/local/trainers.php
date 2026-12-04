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
 * Trainer directory, training sessions and learner feedback.
 *
 *  - Internal trainers: LMS users whose "internal_trainer" profile field is set, or who hold a trainer role
 *    (Teacher or Non-editing teacher by default) in any course / context. Trainer id TRN-{user id}.
 *  - External trainers: people in local_bi_ext_trainer (no LMS account). Trainer id TRN-E{id}.
 *  - Sessions (local_bi_session): entered, uploaded by CSV or fetched from an ILT / Zoom / Google Meet session.
 *  - Feedback (local_bi_fb_response): one row per learner and session; up to five questions of type
 *    rating (1-5), yes/no or multiple choice. Average ratings use rating questions only.
 *
 * Trainer keys: 'u{userid}' for internal, 'x{id}' for external.
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class trainers {
    /** Modes of a session. */
    const MODES = ['online', 'inperson', 'hybrid'];

    /** Question types. */
    const QTYPES = ['rating', 'yesno', 'mcq'];

    /** Maximum feedback questions per upload. */
    const MAXQ = 5;

    /** Session CSV columns. */
    const SESSIONCSV = ['Trainer Email', 'Trainer Name', 'Trainer Type', 'Training Name', 'Training Date', 'Mode', 'Start Time',
        'End Time', 'Number of People Attended'];

    /** @var array|null internal trainers cache */
    protected static $internal = null;

    /**
     * Lang string.
     *
     * @param string $k
     * @param mixed $a
     * @return string
     */
    public static function s(string $k, $a = null): string {
        return get_string($k, 'local_businessintelligence', $a);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Directory.
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Short name of the profile field that flags internal trainers.
     *
     * @return string
     */
    public static function flagfield(): string {
        $f = trim((string)source::config('trainerfield', 'internal_trainer'));
        return $f !== '' ? $f : 'internal_trainer';
    }

    /**
     * Is a profile field value "set"?
     *
     * @param string|null $v
     * @return bool
     */
    public static function truthy(?string $v): bool {
        $v = \core_text::strtolower(trim((string)$v));
        return $v !== '' && !in_array($v, ['0', 'no', 'n', 'false', 'off', 'none', '-'], true);
    }

    /**
     * Internal trainers: userid => {id, name, email, firstname, lastname}.
     *
     * @return array
     */
    public static function internal(): array {
        global $DB;
        if (self::$internal !== null) {
            return self::$internal;
        }
        $via = [];
        // 1. Users whose internal trainer profile field is ticked / set.
        $fieldid = $DB->get_field('user_info_field', 'id', ['shortname' => self::flagfield()]);
        if ($fieldid) {
            $rs = $DB->get_recordset_select('user_info_data', 'fieldid = :fid', ['fid' => $fieldid], '', 'id, userid, data');
            foreach ($rs as $r) {
                if (self::truthy($r->data)) {
                    $via[(int)$r->userid]['profile'] = true;
                }
            }
            $rs->close();
        }
        // 2. Users holding a trainer role (Teacher / Non-editing teacher by default) in any context, e.g. a course.
        // A role counts when its short name or its archetype is listed (Teacher = editingteacher,
        // Non-editing teacher = teacher), so renamed / company copies of those roles count too.
        $roles = array_filter(array_map('trim', explode(',', (string)source::config('trainerrole', 'editingteacher,teacher'))));
        if ($roles) {
            [$in, $params] = $DB->get_in_or_equal($roles, SQL_PARAMS_NAMED, 'r');
            [$in2, $params2] = $DB->get_in_or_equal($roles, SQL_PARAMS_NAMED, 'a');
            foreach ($DB->get_fieldset_sql("SELECT DISTINCT ra.userid FROM {role_assignments} ra
                                              JOIN {role} r ON r.id = ra.roleid
                                             WHERE r.shortname {$in} OR r.archetype {$in2}", $params + $params2) as $uid) {
                $via[(int)$uid]['role'] = true;
            }
        }
        $out = [];
        if ($via) {
            $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
            foreach (array_chunk(array_keys($via), 1000) as $chunk) {
                [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
                $rs = $DB->get_recordset_sql("SELECT u.id, u.email, {$names} FROM {user} u
                                               WHERE u.id {$in} AND u.deleted = 0 AND u.suspended = 0
                                                     AND u.username <> 'guest'", $params);
                foreach ($rs as $u) {
                    $out[(int)$u->id] = (object)['id' => (int)$u->id, 'name' => fullname($u), 'email' => $u->email,
                        'via' => array_keys($via[(int)$u->id])];
                }
                $rs->close();
            }
            uasort($out, function($a, $b) {
                return strcasecmp($a->name, $b->name);
            });
        }
        self::$internal = $out;
        return $out;
    }

    /**
     * External trainers: id => record.
     *
     * @return array
     */
    public static function external(): array {
        global $DB;
        return $DB->get_records('local_bi_ext_trainer', null, 'fullname');
    }

    /**
     * Display trainer id.
     *
     * @param string $key u123 | x5
     * @return string
     */
    public static function tid(string $key): string {
        $n = (int)substr($key, 1);
        return $key[0] === 'u' ? sprintf('TRN-%04d', $n) : sprintf('TRN-E%04d', $n);
    }

    /**
     * Every trainer of the directory: key => ['key', 'tid', 'name', 'email', 'type', 'source', 'id'].
     *
     * @return array
     */
    public static function directory(): array {
        $out = [];
        foreach (self::internal() as $u) {
            $k = 'u' . $u->id;
            $out[$k] = ['key' => $k, 'tid' => self::tid($k), 'name' => $u->name, 'email' => $u->email,
                'type' => 'internal', 'source' => in_array('profile', $u->via, true) ? 'profile' : 'role', 'id' => (int)$u->id];
        }
        foreach (self::external() as $x) {
            $k = 'x' . $x->id;
            $out[$k] = ['key' => $k, 'tid' => self::tid($k), 'name' => source::plain($x->fullname),
                'email' => $x->email, 'type' => 'external', 'source' => ($x->source ?? '') === 'csv' ? 'csv' : 'manual',
                'id' => (int)$x->id];
        }
        uasort($out, function($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });
        return $out;
    }

    /**
     * Trainer of a session row.
     *
     * @param \stdClass $s
     * @return string key
     */
    public static function sessionkey(\stdClass $s): string {
        return $s->trainertype === 'internal' ? 'u' . (int)$s->traineruserid : 'x' . (int)$s->extrainerid;
    }

    /**
     * Validate an external trainer (name + email).
     *
     * @param string $name
     * @param string $email
     * @param int $id record being edited
     * @return array [record, errors]
     */
    public static function validate_external(string $name, string $email, int $id = 0): array {
        global $DB;
        $e = [];
        $name = trim(preg_replace('/\s+/u', ' ', clean_param($name, PARAM_TEXT)));
        $email = \core_text::strtolower(trim($email));
        if ($name === '') {
            $e['fullname'] = self::s('td_err_required');
        } else if (\core_text::strlen($name) < 2 || \core_text::strlen($name) > 120) {
            $e['fullname'] = self::s('td_err_namelength');
        } else if (!preg_match("/^[\\p{L}\\p{M} .'\\-]+$/u", $name)) {
            $e['fullname'] = self::s('td_err_namechars');
        }
        if ($email === '') {
            $e['email'] = self::s('td_err_required');
        } else if (!validate_email($email) || \core_text::strlen($email) > 100) {
            $e['email'] = self::s('td_err_email');
        } else if ($DB->record_exists_select('local_bi_ext_trainer', 'LOWER(email) = :e AND id <> :id',
                ['e' => $email, 'id' => $id])) {
            $e['email'] = self::s('td_err_emailexists');
        } else {
            foreach (self::internal() as $u) {
                if (\core_text::strtolower($u->email) === $email) {
                    $e['email'] = self::s('td_err_emailinternal');
                    break;
                }
            }
        }
        return [['fullname' => $name, 'email' => $email], $e];
    }

    /**
     * Save an external trainer.
     *
     * @param array $r fullname, email
     * @param int $id
     * @param string $source manual|csv
     * @return int id
     */
    public static function save_external(array $r, int $id = 0, string $source = 'manual'): int {
        global $DB, $USER;
        $now = time();
        if ($id) {
            $DB->update_record('local_bi_ext_trainer', (object)['id' => $id, 'fullname' => $r['fullname'],
                'email' => $r['email'], 'timemodified' => $now, 'usermodified' => $USER->id]);
            return $id;
        }
        return (int)$DB->insert_record('local_bi_ext_trainer', (object)['fullname' => $r['fullname'], 'email' => $r['email'],
            'experience' => 0, 'active' => 1, 'source' => $source, 'timecreated' => $now, 'timemodified' => $now,
            'usermodified' => $USER->id]);
    }

    /**
     * Delete an external trainer with their sessions and feedback.
     *
     * @param int $id
     */
    public static function delete_external(int $id): void {
        global $DB;
        $sids = $DB->get_fieldset_select('local_bi_session', 'id', "trainertype = 'external' AND extrainerid = :id",
            ['id' => $id]);
        foreach ($sids as $sid) {
            self::delete_session((int)$sid);
        }
        $DB->delete_records('local_bi_ext_trainer', ['id' => $id]);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Sessions.
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Parse a date: YYYY-MM-DD, DD-MM-YYYY or DD/MM/YYYY.
     *
     * @param string $v
     * @return int|null midnight (user time zone)
     */
    public static function parse_date(string $v): ?int {
        $v = trim($v);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $v, $m)) {
            [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        } else if (preg_match('#^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})$#', $v, $m)) {
            [$d, $mo, $y] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        } else {
            return null;
        }
        if (!checkdate($mo, $d, $y) || $y < 2000) {
            return null;
        }
        return make_timestamp($y, $mo, $d);
    }

    /**
     * Parse HH:MM (also H:MM, HH:MM:SS, 10:00 AM).
     *
     * @param string $v
     * @return string|null HH:MM
     */
    public static function parse_time(string $v): ?string {
        $v = \core_text::strtolower(trim($v));
        if (!preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?\s*(am|pm)?$/', $v, $m)) {
            return null;
        }
        $h = (int)$m[1];
        $i = (int)$m[2];
        if (!empty($m[3])) {
            if ($h < 1 || $h > 12) {
                return null;
            }
            $h = ($h % 12) + ($m[3] === 'pm' ? 12 : 0);
        }
        if ($h > 23 || $i > 59) {
            return null;
        }
        return sprintf('%02d:%02d', $h, $i);
    }

    /**
     * Normalise a mode label.
     *
     * @param string $v
     * @return string|null
     */
    public static function parse_mode(string $v): ?string {
        $v = preg_replace('/[^a-z]/', '', \core_text::strtolower($v));
        $map = ['online' => 'online', 'virtual' => 'online', 'zoom' => 'online', 'googlemeet' => 'online', 'web' => 'online',
            'inperson' => 'inperson', 'facetoface' => 'inperson', 'f2f' => 'inperson', 'classroom' => 'inperson',
            'offline' => 'inperson', 'physical' => 'inperson', 'onthejob' => 'inperson', 'hybrid' => 'hybrid',
            'blended' => 'hybrid'];
        return $map[$v] ?? null;
    }

    /**
     * Minutes between two HH:MM (an end before the start runs past midnight).
     *
     * @param string $start
     * @param string $end
     * @return int
     */
    public static function minutes(string $start, string $end): int {
        [$a, $b] = array_map('intval', explode(':', $start));
        [$c, $d] = array_map('intval', explode(':', $end));
        $m = ($c * 60 + $d) - ($a * 60 + $b);
        return $m <= 0 ? $m + 1440 : $m;
    }

    /**
     * "2h 30m".
     *
     * @param int $minutes
     * @return string
     */
    public static function dur(int $minutes): string {
        if ($minutes <= 0) {
            return '—';
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return trim(($h ? $h . 'h' : '') . ($m ? ' ' . $m . 'm' : ''));
    }

    /**
     * Validate a session.
     *
     * @param array $d trainertype, trainer (key or email), trainername, trainingname, trainingdate, mode, starttime,
     *                 endtime, attendees, source, sourceref
     * @param bool $csv create unknown external trainers from the name
     * @return array [record, errors]
     */
    public static function validate_session(array $d, bool $csv = false): array {
        global $DB;
        $e = [];
        $type = \core_text::strtolower(trim((string)($d['trainertype'] ?? '')));
        if (!in_array($type, ['internal', 'external'], true)) {
            $e['trainertype'] = self::s('td_err_trainertype');
        }
        $ref = trim((string)($d['trainer'] ?? ''));
        $uid = 0;
        $xid = 0;
        $newext = null;
        if ($ref === '') {
            $e['trainer'] = self::s('td_err_required');
        } else if ($type === 'internal') {
            $internal = self::internal();
            if (preg_match('/^u(\d+)$/', $ref, $m) && isset($internal[(int)$m[1]])) {
                $uid = (int)$m[1];
            } else {
                foreach ($internal as $u) {
                    if (\core_text::strtolower($u->email) === \core_text::strtolower($ref)) {
                        $uid = (int)$u->id;
                        break;
                    }
                }
            }
            if (!$uid) {
                $e['trainer'] = self::s($csv ? 'td_err_nointernal_csv' : 'td_err_trainerunknown');
            }
        } else if ($type === 'external') {
            if (preg_match('/^x(\d+)$/', $ref, $m) && $DB->record_exists('local_bi_ext_trainer', ['id' => (int)$m[1]])) {
                $xid = (int)$m[1];
            } else if (($x = $DB->get_record_select('local_bi_ext_trainer', 'LOWER(email) = :e',
                    ['e' => \core_text::strtolower($ref)], 'id', IGNORE_MULTIPLE))) {
                $xid = (int)$x->id;
            } else if ($csv) {
                [$rec, $err] = self::validate_external((string)($d['trainername'] ?? ''), $ref);
                if ($err) {
                    $e['trainer'] = implode(' ', $err);
                } else {
                    $newext = $rec;
                }
            } else {
                $e['trainer'] = self::s('td_err_trainerunknown');
            }
        }
        $name = trim(clean_param((string)($d['trainingname'] ?? ''), PARAM_TEXT));
        if ($name === '') {
            $e['trainingname'] = self::s('td_err_required');
        } else if (\core_text::strlen($name) > 255) {
            $e['trainingname'] = self::s('td_err_toolong');
        }
        $date = self::parse_date((string)($d['trainingdate'] ?? ''));
        if ($date === null) {
            $e['trainingdate'] = self::s('td_err_date');
        } else if ($date > time() + 366 * DAYSECS) {
            $e['trainingdate'] = self::s('td_err_daterange');
        }
        $mode = self::parse_mode((string)($d['mode'] ?? ''));
        if ($mode === null) {
            $e['mode'] = self::s('td_err_mode');
        }
        $st = self::parse_time((string)($d['starttime'] ?? ''));
        $et = self::parse_time((string)($d['endtime'] ?? ''));
        if ($st === null) {
            $e['starttime'] = self::s('td_err_time');
        }
        if ($et === null) {
            $e['endtime'] = self::s('td_err_time');
        }
        $minutes = 0;
        if ($st !== null && $et !== null) {
            $minutes = self::minutes($st, $et);
            if ($st === $et || $minutes > 16 * 60) {
                $e['endtime'] = self::s('td_err_endtime');
            }
        }
        // Number of people attended is optional (the field is hidden on the form); empty means 0.
        $att = trim((string)($d['attendees'] ?? ''));
        if ($att !== '' && (!preg_match('/^\d+$/', $att) || (int)$att > 10000)) {
            $e['attendees'] = self::s('td_err_attendees');
        }
        $source = in_array($d['source'] ?? '', ['manual', 'csv', 'ilt', 'zoom', 'gmeet'], true) ? $d['source'] : 'manual';
        $sourceref = clean_param((string)($d['sourceref'] ?? ''), PARAM_ALPHANUMEXT);
        if ($sourceref !== '' && !isset($e['trainer'])
                && $DB->record_exists_select('local_bi_session', 'sourceref = :r', ['r' => $sourceref])) {
            $e['sourceref'] = self::s('td_err_lmsrecorded');
        }
        $rec = null;
        if (!$e) {
            [$h, $i] = array_map('intval', explode(':', $st));
            $start = $date + $h * HOURSECS + $i * MINSECS;
            $rec = ['trainertype' => $type, 'traineruserid' => $uid, 'extrainerid' => $xid, 'newext' => $newext,
                'trainingname' => $name, 'mode' => $mode, 'trainingdate' => $date, 'starttime' => $st, 'endtime' => $et,
                'timestart' => $start, 'timeend' => $start + $minutes * MINSECS, 'duration' => $minutes,
                'attendees' => (int)$att, 'source' => $source, 'sourceref' => $sourceref];
        }
        return [$rec, $e];
    }

    /**
     * Save a validated session.
     *
     * @param array $r
     * @return int id
     */
    public static function save_session(array $r): int {
        global $DB, $USER;
        if (!empty($r['newext'])) {
            $r['extrainerid'] = self::save_external($r['newext'], 0, 'csv');
        }
        unset($r['newext']);
        $r['timecreated'] = $r['timemodified'] = time();
        $r['usermodified'] = $USER->id;
        return (int)$DB->insert_record('local_bi_session', (object)$r);
    }

    /**
     * Delete a session and its feedback.
     *
     * @param int $id
     */
    public static function delete_session(int $id): void {
        global $DB;
        $DB->delete_records('local_bi_fb_response', ['sessionid' => $id]);
        $DB->delete_records('local_bi_fb_batch', ['sessionid' => $id]);
        $DB->delete_records('local_bi_session', ['id' => $id]);
    }

    /**
     * Import a sessions CSV.
     *
     * @param string $path
     * @return array ['imported', 'total', 'errors' => [[row, msg]], 'fatal', 'created' => new external trainers]
     */
    public static function import_sessions(string $path): array {
        global $DB;
        $res = ['imported' => 0, 'total' => 0, 'errors' => [], 'fatal' => '', 'created' => 0];
        [$header, $rows, $fatal] = self::read_csv($path);
        if ($fatal) {
            $res['fatal'] = $fatal;
            return $res;
        }
        $col = function(array $names) use ($header) {
            foreach ($names as $n) {
                $i = array_search($n, $header, true);
                if ($i !== false) {
                    return $i;
                }
            }
            return null;
        };
        $map = [
            'trainer' => $col(['trainer email', 'trainer_email', 'email']),
            'trainername' => $col(['trainer name', 'trainer_name']),
            'trainertype' => $col(['trainer type', 'trainer_type', 'type']),
            'trainingname' => $col(['training name', 'training_name', 'training']),
            'trainingdate' => $col(['training date', 'training_date', 'date']),
            'mode' => $col(['mode']),
            'starttime' => $col(['start time', 'start_time']),
            'endtime' => $col(['end time', 'end_time']),
            'attendees' => $col(['number of people attended', 'people attended', 'attendees', 'participants']),
        ];
        $missing = [];
        foreach ($map as $k => $i) {
            if ($i === null && $k !== 'trainername') {
                $missing[] = self::s('td_col_' . $k);
            }
        }
        if ($missing) {
            $res['fatal'] = self::s('td_err_csvheader', implode(', ', $missing));
            return $res;
        }
        $seen = [];
        foreach ($rows as [$rowno, $cells]) {
            if ($res['total'] >= 5000) {
                $res['errors'][] = [$rowno, self::s('td_err_csvlimit')];
                break;
            }
            $res['total']++;
            $d = ['source' => 'csv'];
            foreach ($map as $k => $i) {
                $d[$k] = $i === null ? '' : trim((string)($cells[$i] ?? ''));
            }
            $d['trainertype'] = \core_text::strtolower($d['trainertype']);
            [$rec, $err] = self::validate_session($d, true);
            if (!$err) {
                $key = $rec['trainertype'] . '|' . ($rec['traineruserid'] ?: $rec['extrainerid'] ?: $d['trainer']) . '|' .
                    \core_text::strtolower($rec['trainingname']) . '|' . $rec['timestart'];
                $dup = isset($seen[$key]) || $DB->record_exists_select('local_bi_session',
                    'trainertype = :t AND traineruserid = :u AND extrainerid = :x AND LOWER(trainingname) = :n AND timestart = :s',
                    ['t' => $rec['trainertype'], 'u' => $rec['traineruserid'], 'x' => $rec['extrainerid'],
                     'n' => \core_text::strtolower($rec['trainingname']), 's' => $rec['timestart']]) && empty($rec['newext']);
                if ($dup) {
                    $err['row'] = self::s('td_err_sessionexists');
                }
                $seen[$key] = true;
            }
            if ($err) {
                $res['errors'][] = [$rowno, self::errtext($err)];
                continue;
            }
            if (!empty($rec['newext'])) {
                // A later row of the same new trainer must not create them twice.
                $x = $DB->get_record_select('local_bi_ext_trainer', 'LOWER(email) = :e', ['e' => $rec['newext']['email']], 'id',
                    IGNORE_MULTIPLE);
                if ($x) {
                    $rec['extrainerid'] = (int)$x->id;
                    $rec['newext'] = null;
                } else {
                    $res['created']++;
                }
            }
            self::save_session($rec);
            $res['imported']++;
        }
        return $res;
    }

    /**
     * Import an external trainers CSV (Full Name, Email).
     *
     * @param string $path
     * @return array
     */
    public static function import_trainers(string $path): array {
        $res = ['imported' => 0, 'total' => 0, 'errors' => [], 'fatal' => '', 'created' => 0];
        [$header, $rows, $fatal] = self::read_csv($path);
        if ($fatal) {
            $res['fatal'] = $fatal;
            return $res;
        }
        $n = array_search('full name', $header, true);
        $n = $n === false ? array_search('fullname', $header, true) : $n;
        $n = $n === false ? array_search('name', $header, true) : $n;
        $m = array_search('email', $header, true);
        $m = $m === false ? array_search('email address', $header, true) : $m;
        if ($n === false || $m === false) {
            $res['fatal'] = self::s('td_err_csvheader', 'Full Name, Email');
            return $res;
        }
        $seen = [];
        foreach ($rows as [$rowno, $cells]) {
            if ($res['total'] >= 5000) {
                break;
            }
            $res['total']++;
            [$rec, $err] = self::validate_external((string)($cells[$n] ?? ''), (string)($cells[$m] ?? ''));
            if (!$err && isset($seen[$rec['email']])) {
                $err['email'] = self::s('td_err_emailexists');
            }
            if ($err) {
                $res['errors'][] = [$rowno, self::errtext($err)];
                continue;
            }
            $seen[$rec['email']] = true;
            self::save_external($rec, 0, 'csv');
            $res['imported']++;
        }
        return $res;
    }

    /**
     * Field errors as one line.
     *
     * @param array $err
     * @return string
     */
    public static function errtext(array $err): string {
        $out = [];
        foreach ($err as $f => $msg) {
            $label = get_string_manager()->string_exists('td_col_' . $f, 'local_businessintelligence') ? self::s('td_col_' . $f) : '';
            $out[] = ($label !== '' ? $label . ': ' : '') . $msg;
        }
        return implode(' · ', $out);
    }

    /**
     * Read a CSV file: header (lower case, trimmed) and rows.
     *
     * @param string $path
     * @return array [header, [[rowno, cells]], fatal]
     */
    public static function read_csv(string $path): array {
        $content = file_get_contents($path);
        if ($content === false || trim($content) === '') {
            return [[], [], self::s('td_err_csvempty')];
        }
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $lines = preg_split('/\r\n|\r|\n/', $content);
        $first = (string)array_shift($lines);
        $delim = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        $header = array_map(function($h) {
            return \core_text::strtolower(trim(preg_replace('/\s+/u', ' ', $h)));
        }, str_getcsv($first, $delim));
        $rows = [];
        $no = 1;
        foreach ($lines as $line) {
            $no++;
            if (trim(str_replace($delim, '', $line)) === '') {
                continue;
            }
            $rows[] = [$no, str_getcsv($line, $delim)];
        }
        return [$header, $rows, ''];
    }

    /**
     * Sessions of ILT / Zoom / Google Meet delivered by a trainer (last year and the next 90 days).
     *
     * @param int $uid internal trainer (user id), or 0
     * @param int $xid external trainer (directory id) when $uid is 0
     * @return array
     */
    public static function lms_sessions(int $uid, int $xid = 0): array {
        global $DB;
        $done = $DB->get_records_select_menu('local_bi_session', "sourceref <> ''", null, '', 'sourceref, id');
        $out = [];
        foreach (sessions::fetch(time() - 365 * DAYSECS, time() + 90 * DAYSECS, true) as $s) {
            $mine = $uid ? in_array($uid, array_map('intval', $s['trainers']), true) :
                in_array($xid, array_map('intval', $s['exttrainers'] ?? []), true);
            if (!$mine) {
                continue;
            }
            $att = 0;
            foreach ($s['att'] as $a) {
                if (in_array($a['state'], ['attended', 'partial'], true)) {
                    $att++;
                }
            }
            $secs = max(0, (int)$s['secs']);
            $end = (int)$s['start'] + $secs;
            $out[] = [
                'ref' => clean_param($s['id'], PARAM_ALPHANUMEXT), 'source' => $s['source'],
                'sourcelabel' => self::s('td_src_' . $s['source']),
                'name' => (string)($s['name'] ?? '') !== '' ? html_entity_decode((string)$s['name'], ENT_QUOTES) :
                    self::s('td_src_' . $s['source']),
                'date' => userdate((int)$s['start'], '%Y-%m-%d', 99, false), 'start' => userdate((int)$s['start'], '%H:%M'),
                'end' => userdate($end, '%H:%M'), 'minutes' => intdiv($secs, 60),
                'mode' => $s['type'] === 'f2f' ? 'inperson' : 'online', 'attendees' => $att ?: count($s['att']),
                'recorded' => isset($done[clean_param($s['id'], PARAM_ALPHANUMEXT)]),
                'label' => userdate((int)$s['start'], '%d %b %Y, %H:%M'),
            ];
        }
        usort($out, function($a, $b) {
            return strcmp($b['date'] . $b['start'], $a['date'] . $a['start']);
        });
        return $out;
    }

    /**
     * Copy the ILT / Zoom / Google Meet sessions of directory trainers (internal instructors, or external trainers
     * mapped on the activity) into the session list, so they show up on
     * Training Details and Training Reports (and can receive learner feedback) without being entered by hand.
     * Sessions already copied are refreshed (date, times, attendance). Runs at most every 5 minutes unless forced.
     *
     * @param bool $force
     * @return int sessions added
     */
    public static function sync_lms(bool $force = false): int {
        global $DB;
        $last = (int)get_config('local_businessintelligence', 'lmssynctime');
        if (!$force && $last > time() - 5 * MINSECS) {
            return 0;
        }
        set_config('lmssynctime', time(), 'local_businessintelligence');
        $internal = self::internal();
        $external = self::external();
        if (!$internal && !$external) {
            return 0;
        }
        $existing = [];
        foreach ($DB->get_records_select('local_bi_session', "sourceref <> ''", null, '', 'id, sourceref, source') as $r) {
            $existing[$r->sourceref] = $r;
        }
        // Scheduled Zoom occurrences copied before their Zoom meeting report existed (zoomev-<event id>): when the report
        // arrives, that row is moved to the report instead of adding the session twice.
        $scheduled = [];
        $evids = [];
        foreach ($existing as $ref => $r) {
            if (preg_match('/^zoomev-(\d+)$/', $ref, $m)) {
                $evids[(int)$m[1]] = $ref;
            }
        }
        if ($evids) {
            foreach ($DB->get_records_list('event', 'id', array_keys($evids), '', 'id, instance, timestart') as $e) {
                $scheduled[(int)$e->instance][] = [$evids[(int)$e->id], (int)$e->timestart];
            }
        }
        $added = 0;
        $now = time();
        foreach (sessions::fetch($now - 365 * DAYSECS, $now, false) as $s) {
            if (!empty($s['zoomid']) && strpos($s['id'], 'zoom-') === 0 && !isset($existing[$s['id']])) {
                foreach ($scheduled[(int)$s['zoomid']] ?? [] as $k => [$evref, $evstart]) {
                    if (abs($evstart - (int)$s['start']) <= 12 * HOURSECS && isset($existing[$evref])) {
                        $DB->set_field('local_bi_session', 'sourceref', $s['id'], ['id' => $existing[$evref]->id]);
                        $existing[$s['id']] = $existing[$evref];
                        unset($existing[$evref], $scheduled[(int)$s['zoomid']][$k]);
                        break;
                    }
                }
            }
            $uid = 0;
            $xid = 0;
            foreach ($s['trainers'] as $t) {
                if (isset($internal[(int)$t])) {
                    $uid = (int)$t;
                    break;
                }
            }
            if (!$uid) {
                foreach ($s['exttrainers'] ?? [] as $x) {
                    if (isset($external[(int)$x])) {
                        $xid = (int)$x;
                        break;
                    }
                }
            }
            if (!$uid && !$xid) {
                continue;
            }
            $ref = clean_param($s['id'], PARAM_ALPHANUMEXT);
            $secs = max(0, (int)$s['secs']);
            $start = (int)$s['start'];
            $att = 0;
            foreach ($s['att'] as $a) {
                if (in_array($a['state'], ['attended', 'partial'], true)) {
                    $att++;
                }
            }
            $name = trim(html_entity_decode((string)($s['name'] ?? ''), ENT_QUOTES));
            $rec = ['trainertype' => $uid ? 'internal' : 'external', 'traineruserid' => $uid, 'extrainerid' => $xid,
                'trainingname' => \core_text::substr($name !== '' ? $name : self::s('td_src_' . $s['source']), 0, 255),
                'mode' => $s['type'] === 'f2f' ? 'inperson' : 'online', 'trainingdate' => usergetmidnight($start),
                'starttime' => userdate($start, '%H:%M'), 'endtime' => userdate($start + $secs, '%H:%M'),
                'timestart' => $start, 'timeend' => $start + $secs, 'duration' => intdiv($secs, 60),
                'attendees' => max($att, count($s['att']) ? $att : 0), 'source' => $s['source'], 'sourceref' => $ref];
            if (isset($existing[$ref])) {
                if (in_array($existing[$ref]->source, ['ilt', 'zoom', 'gmeet'], true)) {
                    // Refresh what the LMS knows; keep attendees typed by a person when the LMS has none.
                    $upd = ['id' => $existing[$ref]->id, 'timestart' => $rec['timestart'], 'timeend' => $rec['timeend'],
                        'trainingdate' => $rec['trainingdate'], 'starttime' => $rec['starttime'], 'endtime' => $rec['endtime'],
                        'duration' => $rec['duration'], 'timemodified' => $now];
                    if ($att) {
                        $upd['attendees'] = $att;
                    }
                    $DB->update_record('local_bi_session', (object)$upd);
                }
                continue;
            }
            $rec['timecreated'] = $rec['timemodified'] = $now;
            $rec['usermodified'] = 0;
            $DB->insert_record('local_bi_session', (object)$rec);
            $added++;
        }
        return $added;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Feedback.
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Response counts per session.
     *
     * @param int[] $ids
     * @return array id => [n, ratingsum, ratingn]
     */
    public static function response_counts(array $ids = []): array {
        global $DB;
        $where = '';
        $params = [];
        if ($ids) {
            [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
            $where = "WHERE sessionid {$in}";
        }
        $out = [];
        foreach ($DB->get_records_sql("SELECT sessionid, COUNT(1) AS n, SUM(ratingsum) AS rs, SUM(ratingn) AS rn
                                         FROM {local_bi_fb_response} {$where} GROUP BY sessionid", $params) as $r) {
            $out[(int)$r->sessionid] = [(int)$r->n, (float)$r->rs, (int)$r->rn];
        }
        return $out;
    }

    /**
     * Validate a feedback import.
     *
     * @param \stdClass $session
     * @param array $questions [['col' => header, 'text', 'type', 'options' => []]]
     * @param array $rows [['row' => n, 'learnerid', 'firstname', 'lastname', 'email', 'answers' => [], 'comments']]
     * @return array ['rows' => [... status eligible|duplicate|invalid, reason], 'counts' => [...]]
     */
    public static function check_feedback(\stdClass $session, array $questions, array $rows): array {
        global $DB;
        $existing = array_flip($DB->get_fieldset_select('local_bi_fb_response', 'learnerkey', 'sessionid = :s',
            ['s' => $session->id]));
        $seen = [];
        $out = [];
        $c = ['total' => 0, 'duplicate' => 0, 'eligible' => 0, 'invalid' => 0];
        foreach (array_slice($rows, 0, 5000) as $r) {
            $c['total']++;
            $lid = trim(clean_param((string)($r['learnerid'] ?? ''), PARAM_TEXT));
            $email = \core_text::strtolower(trim((string)($r['email'] ?? '')));
            $key = \core_text::strtolower($lid !== '' ? $lid : $email);
            $reasons = [];
            if ($key === '') {
                $reasons[] = self::s('td_err_learner');
            }
            if ($email !== '' && !validate_email($email)) {
                $reasons[] = self::s('td_err_email');
            }
            $answers = [];
            $rsum = 0;
            $rn = 0;
            foreach ($questions as $qi => $q) {
                $v = trim((string)($r['answers'][$qi] ?? ''));
                if ($v === '') {
                    $reasons[] = self::s('td_err_answermissing', 'Q' . ($qi + 1));
                    continue;
                }
                if ($q['type'] === 'rating') {
                    if (!preg_match('/^[1-5]$/', $v)) {
                        $reasons[] = self::s('td_err_answerrating', 'Q' . ($qi + 1));
                        continue;
                    }
                    $rsum += (int)$v;
                    $rn++;
                    $v = (int)$v;
                } else if ($q['type'] === 'yesno') {
                    $l = \core_text::strtolower($v);
                    if (!in_array($l, ['yes', 'no', 'y', 'n'], true)) {
                        $reasons[] = self::s('td_err_answeryesno', 'Q' . ($qi + 1));
                        continue;
                    }
                    $v = $l[0] === 'y' ? 'Yes' : 'No';
                } else {
                    $match = null;
                    foreach ($q['options'] as $o) {
                        if (\core_text::strtolower($o) === \core_text::strtolower($v)) {
                            $match = $o;
                        }
                    }
                    if ($match === null) {
                        $reasons[] = self::s('td_err_answermcq', 'Q' . ($qi + 1));
                        continue;
                    }
                    $v = $match;
                }
                $answers[] = ['q' => $q['text'], 'type' => $q['type'], 'options' => $q['options'], 'value' => $v];
            }
            $status = 'eligible';
            if ($reasons) {
                $status = 'invalid';
            } else if (isset($existing[$key])) {
                $status = 'duplicate';
                $reasons[] = self::s('td_err_alreadysubmitted');
            } else if (isset($seen[$key])) {
                $status = 'duplicate';
                $reasons[] = self::s('td_err_duplicaterow');
            }
            $seen[$key] = true;
            $c[$status]++;
            $out[] = ['row' => (int)($r['row'] ?? 0), 'learnerid' => $lid, 'key' => $key, 'email' => $email,
                'firstname' => trim(clean_param((string)($r['firstname'] ?? ''), PARAM_TEXT)),
                'lastname' => trim(clean_param((string)($r['lastname'] ?? ''), PARAM_TEXT)),
                'comments' => trim(clean_param((string)($r['comments'] ?? ''), PARAM_TEXT)),
                'answers' => $answers, 'ratingsum' => $rsum, 'ratingn' => $rn, 'status' => $status,
                'reason' => implode(' · ', $reasons)];
        }
        return ['rows' => $out, 'counts' => $c];
    }

    /**
     * Validate the question definitions sent by the import wizard.
     *
     * @param array $qs
     * @return array|null clean questions, null when invalid
     */
    public static function clean_questions(array $qs): ?array {
        $out = [];
        foreach (array_slice($qs, 0, self::MAXQ) as $q) {
            $text = trim(clean_param((string)($q['text'] ?? ''), PARAM_TEXT));
            $type = (string)($q['type'] ?? '');
            if ($text === '' || !in_array($type, self::QTYPES, true)) {
                return null;
            }
            $opts = [];
            if ($type === 'mcq') {
                foreach ((array)($q['options'] ?? []) as $o) {
                    $o = trim(clean_param((string)$o, PARAM_TEXT));
                    if ($o !== '' && !in_array($o, $opts, true)) {
                        $opts[] = \core_text::substr($o, 0, 100);
                    }
                }
                if (count($opts) < 2) {
                    return null;
                }
            }
            $out[] = ['text' => \core_text::substr($text, 0, 255), 'type' => $type, 'options' => $opts];
        }
        return $out ?: null;
    }

    /**
     * Import checked feedback rows (eligible only; existing responses are never overwritten).
     *
     * @param \stdClass $session
     * @param array $questions
     * @param array $checked result of check_feedback
     * @param string $filename
     * @return array batch summary
     */
    public static function import_feedback(\stdClass $session, array $questions, array $checked, string $filename): array {
        global $DB, $USER;
        $now = time();
        $c = $checked['counts'];
        $batchid = $DB->insert_record('local_bi_fb_batch', (object)['sessionid' => $session->id, 'ref' => '',
            'filename' => \core_text::substr(clean_param($filename, PARAM_FILE), 0, 255), 'received' => $c['total'],
            'imported' => 0, 'duplicates' => $c['duplicate'], 'rejected' => $c['invalid'],
            'questions' => json_encode($questions), 'timecreated' => $now, 'usermodified' => $USER->id]);
        $ref = 'IMP-' . userdate($now, '%Y%m%d', 99, false) . '-' . $batchid;
        $imported = 0;
        $emails = [];
        foreach ($checked['rows'] as $r) {
            if ($r['status'] === 'eligible') {
                $emails[] = $r['email'];
            }
        }
        $users = [];
        $keys = array_filter(array_map(function($r) {
            return $r['status'] === 'eligible' ? $r['learnerid'] : null;
        }, $checked['rows']));
        if ($keys) {
            [$in, $p] = $DB->get_in_or_equal(array_map('core_text::strtolower', $keys), SQL_PARAMS_NAMED);
            foreach ($DB->get_records_select('user', "deleted = 0 AND LOWER(username) {$in}", $p, '', 'id, username') as $u) {
                $users['u:' . \core_text::strtolower($u->username)] = (int)$u->id;
            }
        }
        $emails = array_filter($emails);
        if ($emails) {
            [$in, $p] = $DB->get_in_or_equal($emails, SQL_PARAMS_NAMED);
            foreach ($DB->get_records_select('user', "deleted = 0 AND LOWER(email) {$in}", $p, '', 'id, email') as $u) {
                $users['e:' . \core_text::strtolower($u->email)] = (int)$u->id;
            }
        }
        $tx = $DB->start_delegated_transaction();
        foreach ($checked['rows'] as $r) {
            if ($r['status'] !== 'eligible') {
                continue;
            }
            $DB->insert_record('local_bi_fb_response', (object)[
                'sessionid' => $session->id, 'batchid' => $batchid, 'learnerkey' => \core_text::substr($r['key'], 0, 100),
                'learnerid' => \core_text::substr($r['learnerid'], 0, 100),
                'firstname' => \core_text::substr($r['firstname'], 0, 100),
                'lastname' => \core_text::substr($r['lastname'], 0, 100), 'email' => \core_text::substr($r['email'], 0, 100),
                'userid' => $users['u:' . \core_text::strtolower($r['learnerid'])] ?? ($users['e:' . $r['email']] ?? 0),
                'answers' => json_encode($r['answers']), 'comments' => $r['comments'], 'ratingsum' => $r['ratingsum'],
                'ratingn' => $r['ratingn'], 'timecreated' => $now, 'usermodified' => $USER->id,
            ]);
            $imported++;
        }
        $DB->update_record('local_bi_fb_batch', (object)['id' => $batchid, 'ref' => $ref, 'imported' => $imported]);
        $tx->allow_commit();
        return ['ref' => $ref, 'imported' => $imported, 'received' => $c['total'], 'duplicates' => $c['duplicate'],
            'rejected' => $c['invalid'], 'filename' => $filename];
    }

    /**
     * Upload batches of a session (newest first).
     *
     * @param int $sessionid
     * @return array
     */
    public static function batches(int $sessionid): array {
        global $DB;
        $out = [];
        foreach ($DB->get_records('local_bi_fb_batch', ['sessionid' => $sessionid], 'timecreated DESC, id DESC') as $b) {
            $out[] = ['ref' => $b->ref, 'filename' => $b->filename, 'received' => (int)$b->received,
                'imported' => (int)$b->imported, 'duplicates' => (int)$b->duplicates, 'rejected' => (int)$b->rejected,
                'time' => userdate($b->timecreated, get_string('strftimedatetimeshort', 'langconfig'))];
        }
        return $out;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Session lists and reports.
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Seat capacities of the ILT sessions linked to recorded sessions (ILT session id => capacity).
     *
     * @param \stdClass[] $sessions local_bi_session records
     * @return array
     */
    public static function ilt_caps(array $sessions): array {
        $ids = [];
        foreach ($sessions as $s) {
            if (preg_match('/^ilt-(\d+)$/', (string)$s->sourceref, $m)) {
                $ids[] = (int)$m[1];
            }
        }
        return sessions::ilt_capacities($ids);
    }

    /**
     * Participants of a recorded session: the seat capacity of the linked ILT (face-to-face) session; otherwise the stored
     * number (Zoom, Google Meet and manual sessions as before, and ILT sessions with unlimited capacity).
     *
     * @param \stdClass $s local_bi_session record
     * @param array|null $caps result of ilt_caps() for a batch of sessions
     * @return int
     */
    public static function participants(\stdClass $s, ?array $caps = null): int {
        if (preg_match('/^ilt-(\d+)$/', (string)$s->sourceref, $m)) {
            $caps = $caps ?? self::ilt_caps([$s]);
            if (!empty($caps[(int)$m[1]])) {
                return (int)$caps[(int)$m[1]];
            }
        }
        return (int)$s->attendees;
    }

    /**
     * Sessions with trainer and feedback numbers.
     *
     * @param array $f filters: type, trainer (key), training (name), duration (lt1|1to2|2to4|gt4), from, to (timestamps)
     * @return array
     */
    public static function session_rows(array $f = []): array {
        global $DB;
        $dir = self::directory();
        $all = $DB->get_records('local_bi_session', null, 'timestart DESC, id DESC');
        $caps = self::ilt_caps($all);
        $counts = self::response_counts();
        $out = [];
        foreach ($all as $s) {
            $key = self::sessionkey($s);
            $t = $dir[$key] ?? null;
            if (!$t) {
                // Trainer no longer in the directory (flag removed): keep the session under its stored type.
                $t = ['key' => $key, 'tid' => self::tid($key), 'name' => self::s('td_unknowntrainer'), 'email' => '',
                    'type' => $s->trainertype];
                if ($key[0] === 'u' && ($u = \core_user::get_user((int)$s->traineruserid))) {
                    $t['name'] = fullname($u);
                    $t['email'] = $u->email;
                }
            }
            if (!empty($f['type']) && $t['type'] !== $f['type']) {
                continue;
            }
            if (!empty($f['trainer']) && $key !== $f['trainer']) {
                continue;
            }
            if (!empty($f['training']) && \core_text::strtolower($s->trainingname) !== \core_text::strtolower($f['training'])) {
                continue;
            }
            if (!empty($f['from']) && (int)$s->trainingdate < (int)$f['from']) {
                continue;
            }
            if (!empty($f['to']) && (int)$s->trainingdate > (int)$f['to']) {
                continue;
            }
            $m = (int)$s->duration;
            if (!empty($f['duration'])) {
                $ok = ['lt1' => $m < 60, '1to2' => $m >= 60 && $m <= 120, '2to4' => $m > 120 && $m <= 240,
                    'gt4' => $m > 240][$f['duration']] ?? true;
                if (!$ok) {
                    continue;
                }
            }
            [$n, $rs, $rn] = $counts[(int)$s->id] ?? [0, 0.0, 0];
            if (!$rn && $s->legacyrating !== null) {
                $rs = (float)$s->legacyrating;
                $rn = 1;
            }
            $att = self::participants($s, $caps);
            $out[] = ['id' => (int)$s->id, 'sid' => sprintf('SES-%04d', $s->id), 'key' => $key, 'tid' => $t['tid'],
                'trainer' => $t['name'], 'email' => $t['email'], 'type' => $t['type'],
                'training' => source::plain($s->trainingname), 'mode' => $s->mode,
                'date' => userdate($s->trainingdate, '%Y-%m-%d', 99, false), 'trainingdate' => (int)$s->trainingdate,
                'start' => $s->starttime, 'end' => $s->endtime, 'minutes' => $m, 'attendees' => $att, 'submitted' => $n,
                'pending' => max(0, $att - $n), 'ratingsum' => $rs, 'ratingn' => $rn,
                'rating' => $rn ? round($rs / $rn, 2) : null, 'timestart' => (int)$s->timestart, 'source' => $s->source,
                'sourceref' => (string)$s->sourceref];
        }
        return $out;
    }

    /**
     * Feedback detail of a session: question summary and individual responses.
     *
     * @param int $id
     * @return array
     */
    public static function session_detail(int $id): array {
        global $DB;
        $s = $DB->get_record('local_bi_session', ['id' => $id], '*', MUST_EXIST);
        $rows = self::session_rows();
        $row = null;
        foreach ($rows as $r) {
            if ($r['id'] === $id) {
                $row = $r;
            }
        }
        $summary = [];
        $responses = [];
        foreach ($DB->get_records('local_bi_fb_response', ['sessionid' => $id], 'id') as $r) {
            $answers = json_decode((string)$r->answers, true) ?: [];
            $lines = [];
            foreach ($answers as $a) {
                $q = (string)$a['q'];
                if (!isset($summary[$q])) {
                    $summary[$q] = ['q' => $q, 'type' => $a['type'], 'n' => 0, 'sum' => 0, 'dist' => []];
                }
                $summary[$q]['n']++;
                if ($a['type'] === 'rating') {
                    $summary[$q]['sum'] += (int)$a['value'];
                } else {
                    $summary[$q]['dist'][(string)$a['value']] = ($summary[$q]['dist'][(string)$a['value']] ?? 0) + 1;
                }
                $lines[] = ['q' => $q, 'value' => (string)$a['value']];
            }
            $batch = $DB->get_field('local_bi_fb_batch', 'ref', ['id' => $r->batchid]);
            $responses[] = ['learnerid' => $r->learnerid !== '' ? $r->learnerid : $r->email,
                'name' => trim($r->firstname . ' ' . $r->lastname), 'date' => userdate($r->timecreated, '%Y-%m-%d', 99, false),
                'lines' => $lines, 'comments' => (string)$r->comments, 'ref' => (string)$batch];
        }
        $sum = [];
        foreach ($summary as $q) {
            if ($q['type'] === 'rating') {
                $value = self::s('td_avgof5', format_float($q['n'] ? $q['sum'] / $q['n'] : 0, 2));
            } else {
                $parts = [];
                arsort($q['dist']);
                foreach ($q['dist'] as $k => $v) {
                    $parts[] = $k . ': ' . $v;
                }
                $value = implode(' · ', $parts);
            }
            $sum[] = ['q' => $q['q'], 'type' => self::s('td_qtype_' . $q['type']), 'n' => $q['n'], 'value' => $value];
        }
        return ['session' => $row, 'title' => source::plain($s->trainingname) . ' — ' .
            userdate($s->trainingdate, '%Y-%m-%d', 99, false), 'mode' => self::s('td_mode_' . $s->mode),
            'time' => $s->starttime . '–' . $s->endtime, 'duration' => self::dur((int)$s->duration),
            'participants' => self::participants($s), 'summary' => $sum, 'responses' => $responses,
            'legacy' => $s->legacyrating !== null && !$responses ? format_float((float)$s->legacyrating, 1) : ''];
    }
}
