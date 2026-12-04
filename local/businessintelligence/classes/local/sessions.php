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
 * Normalised training sessions from ILT (face-to-face), Zoom and Google Meet.
 *
 * Every session becomes:
 *   [
 *     'id' => 'ilt-12', 'source' => 'ilt|zoom|gmeet', 'type' => 'f2f|online',
 *     'start' => int, 'secs' => int (scheduled length),
 *     'trainers' => int[] (ILT instructors / session roles, Zoom & Meet instructors set on the activity),
 *     'exttrainers' => int[] (external trainers of the Trainer Directory mapped on the session / activity),
 *     'att' => [userid => ['state' => 'attended|partial|noshow|booked', 'secs' => int]],
 *   ]
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sessions {
    /**
     * All sessions that started inside [start, end].
     *
     * @param int $start
     * @param int $end
     * @param bool $future include sessions that have not started yet (end is not capped at now)
     * @return array
     */
    public static function fetch(int $start, int $end, bool $future = false): array {
        if (!$future) {
            $end = min($end, time()); // Only sessions that have actually started count as "conducted".
        }
        $out = [];
        foreach (['ilt', 'zoom', 'gmeet'] as $src) {
            try {
                $method = 'fetch_' . $src;
                $out = array_merge($out, self::$method($start, $end));
            } catch (\dml_exception $e) {
                debugging('local_businessintelligence: ' . $src . ' source failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        try {
            self::merge_attendance($out);
        } catch (\dml_exception $e) {
            debugging('local_businessintelligence: attendance source failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        usort($out, function($a, $b) {
            return $a['start'] <=> $b['start'];
        });
        return $out;
    }

    /**
     * Online sessions (Zoom / Google Meet) without a linked attendance session: use a session of an Attendance activity
     * of the same course that starts within 2 hours (e.g. a session added by hand in the Attendance activity).
     *
     * @param array $sessions
     * @param array $byref source => [ref id => index]
     * @param array $links attendance session id => index (by reference)
     */
    protected static function match_attendance(array $sessions, array $byref, array &$links): void {
        global $DB;
        $linked = array_flip($links);
        $want = []; // Index => [course id, start].
        $courses = [];
        if (!empty($byref['gmeet']) && source::has_table('googlemeet')) {
            foreach (array_chunk(array_keys($byref['gmeet']), 1000) as $chunk) {
                [$in, $params] = $DB->get_in_or_equal($chunk);
                foreach ($DB->get_records_sql("SELECT e.id, g.course FROM {googlemeet_events} e
                                                 JOIN {googlemeet} g ON g.id = e.googlemeetid
                                                WHERE e.id {$in}", $params) as $r) {
                    $i = $byref['gmeet'][(int)$r->id];
                    if (!isset($linked[$i])) {
                        $want[$i] = (int)$r->course;
                    }
                }
            }
        }
        $zoomids = [];
        foreach (['zoom', 'zoomev'] as $src) {
            foreach ($byref[$src] ?? [] as $ref => $i) {
                if (!isset($linked[$i])) {
                    $zoomids[$i] = $src === 'zoomev' ? (int)$sessions[$i]['zoomid'] : -(int)$ref;
                }
            }
        }
        if ($zoomids) {
            $details = array_filter(array_map(function($v) {
                return $v < 0 ? -$v : 0;
            }, $zoomids));
            $dz = $details && source::has_field('zoom_meeting_details', 'zoomid') ?
                $DB->get_records_list('zoom_meeting_details', 'id', array_values($details), '', 'id, zoomid') : [];
            $zc = [];
            foreach ($zoomids as $i => $v) {
                $zid = $v < 0 ? (int)($dz[-$v]->zoomid ?? 0) : $v;
                if ($zid) {
                    $zc[$i] = $zid;
                }
            }
            $course = $zc ? $DB->get_records_list('zoom', 'id', array_unique(array_values($zc)), '', 'id, course') : [];
            foreach ($zc as $i => $zid) {
                if (isset($course[$zid])) {
                    $want[$i] = (int)$course[$zid]->course;
                }
            }
        }
        if (!$want) {
            return;
        }
        $starts = array_map(function($i) use ($sessions) {
            return $sessions[$i]['start'];
        }, array_keys($want));
        [$in, $params] = $DB->get_in_or_equal(array_values(array_unique($want)));
        $cands = $DB->get_records_sql("SELECT s.id, s.sessdate, a.course
                                         FROM {attendance_sessions} s
                                         JOIN {attendance} a ON a.id = s.attendanceid
                                        WHERE a.course {$in} AND s.sessdate >= ? AND s.sessdate <= ?",
            array_merge($params, [min($starts) - 2 * HOURSECS, max($starts) + 2 * HOURSECS]));
        foreach ($want as $i => $courseid) {
            $best = null;
            foreach ($cands as $c) {
                if ((int)$c->course !== $courseid || isset($links[(int)$c->id])) {
                    continue;
                }
                $gap = abs((int)$c->sessdate - $sessions[$i]['start']);
                if ($gap <= 2 * HOURSECS && ($best === null || $gap < $best[1])) {
                    $best = [(int)$c->id, $gap];
                }
            }
            if ($best) {
                $links[$best[0]] = $i;
            }
        }
    }

    /**
     * Add the marks of the course Attendance activity (mod_attendance) to the sessions linked to it: ILT sessions with
     * QR based attendance (<mod>_sessions.attsessionid), Google Meet events (googlemeet_events.attsessionid) and Zoom
     * meetings / occurrences (zoom.attsessions, matched to the meeting by its start time).
     *
     * Present = attended, Late = partly attended, Absent = no-show, Excused is ignored. A learner's best result wins
     * (an ILT "Fully attended" is not lowered by an attendance mark).
     *
     * @param array $sessions sessions (by reference)
     */
    protected static function merge_attendance(array &$sessions): void {
        global $DB;
        if (!$sessions || !source::has_table('attendance_sessions') || !source::has_table('attendance_log')) {
            return;
        }
        $links = []; // Attendance session id => index in $sessions.
        $byref = [];
        foreach ($sessions as $i => $s) {
            if (preg_match('/^(ilt|gmeet|zoom|zoomev)-(\d+)$/', $s['id'], $m)) {
                $byref[$m[1]][(int)$m[2]] = $i;
            }
        }
        if (!empty($byref['ilt'])) {
            $mod = null;
            foreach (array_unique([clean_param((string)source::config('iltmodule', 'ilt'), PARAM_ALPHANUMEXT), 'ilt',
                    'facetoface']) as $c) {
                if ($c && source::has_field($c . '_sessions', 'attsessionid')) {
                    $mod = $c;
                    break;
                }
            }
            if ($mod) {
                foreach (array_chunk(array_keys($byref['ilt']), 1000) as $chunk) {
                    [$in, $params] = $DB->get_in_or_equal($chunk);
                    foreach ($DB->get_records_select_menu($mod . '_sessions', "id {$in} AND attsessionid > 0", $params, '',
                            'id, attsessionid') as $sid => $aid) {
                        $links[(int)$aid] = $byref['ilt'][(int)$sid];
                    }
                }
            }
        }
        if (!empty($byref['gmeet']) && source::has_field('googlemeet_events', 'attsessionid')) {
            foreach (array_chunk(array_keys($byref['gmeet']), 1000) as $chunk) {
                [$in, $params] = $DB->get_in_or_equal($chunk);
                foreach ($DB->get_records_select_menu('googlemeet_events', "id {$in} AND attsessionid > 0", $params, '',
                        'id, attsessionid') as $eid => $aid) {
                    $links[(int)$aid] = $byref['gmeet'][(int)$eid];
                }
            }
        }
        if (!empty($byref['zoom']) && source::has_field('zoom', 'attsessions') && source::has_table('zoom_meeting_details')) {
            foreach (array_chunk(array_keys($byref['zoom']), 1000) as $chunk) {
                [$in, $params] = $DB->get_in_or_equal($chunk);
                $details = $DB->get_records_sql("SELECT d.id, d.start_time, z.attsessions
                                                   FROM {zoom_meeting_details} d
                                                   JOIN {zoom} z ON z.id = d.zoomid
                                                  WHERE d.id {$in} AND z.attsessions IS NOT NULL", $params);
                $aids = [];
                foreach ($details as $d) {
                    $map = json_decode((string)$d->attsessions, true);
                    $aids = array_merge($aids, is_array($map) ? array_map('intval', array_values($map)) : []);
                }
                $dates = $aids ? $DB->get_records_list('attendance_sessions', 'id', array_unique($aids), '', 'id, sessdate') : [];
                foreach ($details as $d) {
                    // The attendance session of the occurrence that started nearest to the meeting (within 12 hours).
                    $map = json_decode((string)$d->attsessions, true);
                    $best = null;
                    foreach (is_array($map) ? $map : [] as $aid) {
                        if (isset($dates[(int)$aid])) {
                            $gap = abs((int)$dates[(int)$aid]->sessdate - (int)$d->start_time);
                            if ($gap <= 12 * HOURSECS && ($best === null || $gap < $best[1])) {
                                $best = [(int)$aid, $gap];
                            }
                        }
                    }
                    if ($best && !isset($links[$best[0]])) {
                        $links[$best[0]] = $byref['zoom'][(int)$d->id];
                    }
                }
            }
        }
        if (!empty($byref['zoomev']) && source::has_field('zoom', 'attsessions')) {
            // Scheduled Zoom occurrences: the link stored for the occurrence key (event uuid, or "meeting").
            $zids = [];
            foreach ($byref['zoomev'] as $i) {
                $zids[$sessions[$i]['zoomid']] = true;
            }
            $maps = $DB->get_records_list('zoom', 'id', array_keys($zids), '', 'id, attsessions');
            foreach ($byref['zoomev'] as $i) {
                $map = json_decode((string)($maps[$sessions[$i]['zoomid']]->attsessions ?? ''), true);
                $aid = is_array($map) ? (int)($map[$sessions[$i]['zoomkey']] ?? 0) : 0;
                if ($aid && !isset($links[$aid])) {
                    $links[$aid] = $i;
                }
            }
        }
        self::match_attendance($sessions, $byref, $links);
        if (!$links) {
            return;
        }
        $rank = ['booked' => 0, 'noshow' => 1, 'partial' => 2, 'attended' => 3];
        foreach (array_chunk(array_keys($links), 1000) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk);
            $rs = $DB->get_recordset_sql("SELECT l.id, l.sessionid, l.studentid, st.grade, st.acronym,
                                                 (SELECT MAX(s2.grade) FROM {attendance_statuses} s2
                                                   WHERE s2.attendanceid = st.attendanceid AND s2.setnumber = st.setnumber
                                                         AND s2.deleted = 0) AS maxgrade
                                            FROM {attendance_log} l
                                            JOIN {attendance_statuses} st ON st.id = l.statusid
                                           WHERE l.sessionid {$in}", $params);
            foreach ($rs as $r) {
                $i = $links[(int)$r->sessionid];
                if (strtoupper(trim((string)$r->acronym)) === 'E') {
                    continue; // Excused.
                }
                $grade = (float)$r->grade;
                $secs = $sessions[$i]['secs'];
                if ($grade <= 0) {
                    $state = 'noshow';
                    $secs = 0;
                } else if ($grade >= (float)$r->maxgrade) {
                    $state = 'attended';
                } else {
                    $state = 'partial';
                    $secs = (int)round($secs / 2);
                }
                $uid = (int)$r->studentid;
                $cur = $sessions[$i]['att'][$uid] ?? null;
                if (!$cur || $rank[$state] > ($rank[$cur['state']] ?? 0)) {
                    $sessions[$i]['att'][$uid] = ['state' => $state, 'secs' => max($secs, (int)($cur['secs'] ?? 0))];
                }
            }
            $rs->close();
        }
    }

    /**
     * Seat capacity of ILT (face-to-face) sessions: session id => capacity. Unlimited (0) capacities are left out.
     *
     * @param int[] $ids ILT session ids
     * @return array
     */
    public static function ilt_capacities(array $ids): array {
        global $DB;
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $mod = clean_param((string)source::config('iltmodule', 'ilt'), PARAM_ALPHANUMEXT);
        foreach (array_unique([$mod, 'ilt', 'facetoface']) as $c) {
            if ($c && source::has_table($c . '_sessions')) {
                [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
                return array_map('intval', $DB->get_records_select_menu($c . '_sessions', "id {$in} AND capacity > 0",
                    $params, '', 'id, capacity'));
            }
        }
        return [];
    }

    /**
     * ILT / face-to-face (facetoface-style schema: <mod>_sessions_dates, <mod>_signups, <mod>_signups_status,
     * <mod>_session_roles).
     *
     * @param int $start
     * @param int $end
     * @return array
     */
    protected static function fetch_ilt(int $start, int $end): array {
        global $DB;
        $mod = clean_param((string)source::config('iltmodule', 'ilt'), PARAM_ALPHANUMEXT);
        $candidates = array_unique([$mod, 'ilt', 'facetoface']);
        $mod = null;
        foreach ($candidates as $c) {
            if ($c && source::has_table($c . '_sessions_dates')) {
                $mod = $c;
                break;
            }
        }
        if (!$mod) {
            return [];
        }

        $p = new params();
        $sessionsql = "SELECT d.sessionid, MIN(d.timestart) AS tstart, SUM(d.timefinish - d.timestart) AS secs
                         FROM {{$mod}_sessions_dates} d
                     GROUP BY d.sessionid
                       HAVING MIN(d.timestart) >= " . $p->add($start) . " AND MIN(d.timestart) <= " . $p->add($end);
        $rows = $DB->get_records_sql($sessionsql, $p->values);
        if (!$rows) {
            return [];
        }
        $sessions = [];
        foreach ($rows as $r) {
            $sessions[(int)$r->sessionid] = [
                'id' => 'ilt-' . $r->sessionid,
                'source' => 'ilt',
                'type' => 'f2f',
                'start' => (int)$r->tstart,
                'secs' => max(0, (int)$r->secs),
                'trainers' => [],
                'exttrainers' => [],
                'att' => [],
            ];
        }
        // Cancelled sessions are not "conducted".
        if (source::has_field($mod . '_sessions', 'cancelledstatus')) {
            $p = new params();
            $in = $p->in(array_keys($sessions));
            $cancelled = $DB->get_fieldset_sql("SELECT id FROM {{$mod}_sessions} WHERE id {$in} AND cancelledstatus <> 0",
                $p->values);
            foreach ($cancelled as $cid) {
                unset($sessions[(int)$cid]);
            }
        }

        self::ilt_names($mod, $sessions);

        $attended = source::config_ints('iltattended', '100');
        $partial = source::config_ints('iltpartial', '90');
        $noshow = source::config_ints('iltnoshow', '80');
        $booked = [70];

        foreach (array_chunk(array_keys($sessions), 1000) as $chunk) {
            if (source::has_table($mod . '_signups') && source::has_table($mod . '_signups_status')) {
                $p = new params();
                $in = $p->in($chunk);
                $super = source::has_field($mod . '_signups_status', 'superceded') ? 'AND ss.superceded = 0' : '';
                $rs = $DB->get_recordset_sql("SELECT ss.id, su.sessionid, su.userid, ss.statuscode
                                                FROM {{$mod}_signups} su
                                                JOIN {{$mod}_signups_status} ss ON ss.signupid = su.id {$super}
                                               WHERE su.sessionid {$in}", $p->values);
                foreach ($rs as $r) {
                    $sid = (int)$r->sessionid;
                    $code = (int)$r->statuscode;
                    $secs = $sessions[$sid]['secs'];
                    if (in_array($code, $attended, true)) {
                        $state = 'attended';
                    } else if (in_array($code, $partial, true)) {
                        $state = 'partial';
                        $secs = (int)round($secs / 2);
                    } else if (in_array($code, $noshow, true)) {
                        $state = 'noshow';
                        $secs = 0;
                    } else if (in_array($code, $booked, true)) {
                        $state = 'booked';
                        $secs = 0;
                    } else {
                        continue; // Cancelled / declined / waitlisted.
                    }
                    $sessions[$sid]['att'][(int)$r->userid] = ['state' => $state, 'secs' => $secs];
                }
                $rs->close();
            }
            if (source::has_table($mod . '_session_roles')) {
                $p = new params();
                $in = $p->in($chunk);
                $rolefilter = '';
                $roles = array_filter(array_map('trim', explode(',', (string)source::config('trainerroles', ''))));
                if ($roles) {
                    $rp = new params();
                    $roleids = $DB->get_fieldset_sql("SELECT id FROM {role} WHERE shortname " . $rp->in($roles), $rp->values);
                    $rolefilter = 'AND sr.roleid ' . $p->in($roleids ?: [-1]);
                }
                $rs = $DB->get_recordset_sql("SELECT sr.id, sr.sessionid, sr.userid
                                                FROM {{$mod}_session_roles} sr
                                               WHERE sr.sessionid {$in} {$rolefilter}", $p->values);
                foreach ($rs as $r) {
                    $sessions[(int)$r->sessionid]['trainers'][(int)$r->userid] = (int)$r->userid;
                }
                $rs->close();
            }
            foreach (self::ilt_instructors($mod, $chunk) as $sid => $uids) {
                foreach ($uids as $uid) {
                    $sessions[$sid]['trainers'][$uid] = $uid;
                }
            }
            // External trainers (Trainer Directory) mapped on the session.
            if (source::has_field($mod . '_sessions', 'extinstructors')) {
                $p = new params();
                $in = $p->in($chunk);
                $rs = $DB->get_recordset_sql("SELECT id, extinstructors FROM {{$mod}_sessions} WHERE id {$in}", $p->values);
                foreach ($rs as $r) {
                    $sessions[(int)$r->id]['exttrainers'] = instructors::ids($r->extinstructors);
                }
                $rs->close();
            }
        }
        foreach ($sessions as &$s) {
            $s['trainers'] = array_values($s['trainers']);
            $s['end'] = $s['start'] + $s['secs'];
        }
        return array_values($sessions);
    }

    /**
     * Session names for ILT sessions: the session's own name column when the ILT plugin has one, otherwise the
     * activity name.
     *
     * @param string $mod
     * @param array $sessions sessionid => session (by reference)
     */
    protected static function ilt_names(string $mod, array &$sessions): void {
        global $DB;
        if (!$sessions || !source::has_table($mod . '_sessions')) {
            return;
        }
        $namecol = null;
        foreach (['name', 'sessionname', 'title'] as $c) {
            if (source::has_field($mod . '_sessions', $c)) {
                $namecol = $c;
                break;
            }
        }
        $fk = source::has_field($mod . '_sessions', $mod) && source::has_table($mod) ? $mod : null;
        if (!$namecol && !$fk) {
            return;
        }
        foreach (array_chunk(array_keys($sessions), 1000) as $chunk) {
            $p = new params();
            $in = $p->in($chunk);
            $cols = ['s.id'];
            $join = '';
            if ($namecol) {
                $cols[] = "s.{$namecol} AS sname";
            }
            if ($fk) {
                $cols[] = 'a.name AS aname';
                $join = "LEFT JOIN {{$mod}} a ON a.id = s.{$fk}";
            }
            $rs = $DB->get_recordset_sql("SELECT " . implode(', ', $cols) . " FROM {{$mod}_sessions} s {$join}
                                           WHERE s.id {$in}", $p->values);
            foreach ($rs as $r) {
                $name = trim((string)($r->sname ?? ''));
                if ($name === '') {
                    $name = trim((string)($r->aname ?? ''));
                }
                if ($name !== '' && isset($sessions[(int)$r->id])) {
                    $sessions[(int)$r->id]['name'] = source::plain($name);
                }
            }
            $rs->close();
        }
    }

    /**
     * Instructors picked in the ILT "Add/Edit session" form ("Select instructor").
     *
     * Supports the layouts ILT/face-to-face forks use: a column on <mod>_sessions holding one or more user ids
     * (comma separated), or a link table <mod>_session_instructors / <mod>_session_trainers / <mod>_instructors with
     * (sessionid, userid|instructorid|trainerid). The column can be forced with the "ILT instructor column" setting.
     *
     * @param string $mod
     * @param int[] $sessionids
     * @return array sessionid => int[] userids
     */
    protected static function ilt_instructors(string $mod, array $sessionids): array {
        global $DB;
        $out = [];
        if (!$sessionids) {
            return $out;
        }
        $add = function($sid, $raw) use (&$out) {
            foreach (preg_split('/[\s,;|]+/', (string)$raw) as $uid) {
                $uid = (int)$uid;
                if ($uid > 0) {
                    $out[(int)$sid][$uid] = $uid;
                }
            }
        };
        // 1. Column on the sessions table.
        $forced = clean_param((string)source::config('iltinstructorfield', ''), PARAM_ALPHANUMEXT);
        $columns = $forced ? [$forced] : ['instructor', 'instructors', 'instructorid', 'instructorids', 'trainer', 'trainers',
            'trainerid', 'teacher', 'teacherid'];
        foreach ($columns as $col) {
            if (source::has_field($mod . '_sessions', $col)) {
                $p = new params();
                $in = $p->in($sessionids);
                $rs = $DB->get_recordset_sql("SELECT id, {$col} AS val FROM {{$mod}_sessions} WHERE id {$in}", $p->values);
                foreach ($rs as $r) {
                    $add($r->id, $r->val);
                }
                $rs->close();
                break;
            }
        }
        // 2. Link table.
        foreach ([$mod . '_session_instructors', $mod . '_session_instructor', $mod . '_session_trainers',
                $mod . '_instructors', $mod . '_trainers'] as $table) {
            if (!source::has_field($table, 'sessionid')) {
                continue;
            }
            $col = null;
            foreach (['userid', 'instructorid', 'trainerid', 'instructor'] as $c) {
                if (source::has_field($table, $c)) {
                    $col = $c;
                    break;
                }
            }
            if (!$col) {
                continue;
            }
            $p = new params();
            $in = $p->in($sessionids);
            $rs = $DB->get_recordset_sql("SELECT id, sessionid, {$col} AS val FROM {{$table}} WHERE sessionid {$in}", $p->values);
            foreach ($rs as $r) {
                $add($r->sessionid, $r->val);
            }
            $rs->close();
        }
        return array_map('array_values', $out);
    }

    /**
     * Instructors selected on Zoom / Google Meet activities ("Select instructor" field, stored as comma separated
     * user ids in the activity table's "instructors" column).
     *
     * @param string $table activity table (zoom, googlemeet)
     * @param int[] $instanceids
     * @return array instanceid => int[] userids
     */
    public static function activity_instructors(string $table, array $instanceids): array {
        global $DB;
        $out = [];
        if (!$instanceids || !source::has_field($table, 'instructors')) {
            return $out;
        }
        foreach (array_chunk(array_values(array_unique($instanceids)), 1000) as $chunk) {
            $p = new params();
            $in = $p->in($chunk);
            $rs = $DB->get_recordset_sql("SELECT id, instructors FROM {{$table}} WHERE id {$in}", $p->values);
            foreach ($rs as $r) {
                $ids = array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,;|]+/',
                    (string)$r->instructors)))));
                if ($ids) {
                    $out[(int)$r->id] = $ids;
                }
            }
            $rs->close();
        }
        return $out;
    }

    /**
     * External trainers (Trainer Directory ids) mapped on Zoom / Google Meet activities ("extinstructors" column,
     * used when the activity's trainer type is External).
     *
     * @param string $table activity table (zoom, googlemeet)
     * @param int[] $instanceids
     * @return array instanceid => int[] local_bi_ext_trainer ids
     */
    public static function activity_external(string $table, array $instanceids): array {
        global $DB;
        $out = [];
        if (!$instanceids || !source::has_field($table, 'extinstructors')) {
            return $out;
        }
        foreach (array_chunk(array_values(array_unique($instanceids)), 1000) as $chunk) {
            $p = new params();
            $in = $p->in($chunk);
            $rs = $DB->get_recordset_sql("SELECT id, extinstructors FROM {{$table}} WHERE id {$in}", $p->values);
            foreach ($rs as $r) {
                $ids = array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,;|]+/',
                    (string)$r->extinstructors)))));
                if ($ids) {
                    $out[(int)$r->id] = $ids;
                }
            }
            $rs->close();
        }
        return $out;
    }

    /**
     * Activity names by instance id.
     *
     * @param string $table
     * @param int[] $instanceids
     * @return array instanceid => name
     */
    public static function activity_names(string $table, array $instanceids): array {
        global $DB;
        $out = [];
        if (!$instanceids || !source::has_field($table, 'name')) {
            return $out;
        }
        foreach (array_chunk(array_values(array_unique($instanceids)), 1000) as $chunk) {
            $p = new params();
            $in = $p->in($chunk);
            foreach ($DB->get_records_sql("SELECT id, name FROM {{$table}} WHERE id {$in}", $p->values) as $r) {
                $out[(int)$r->id] = source::plain($r->name);
            }
        }
        return $out;
    }

    /**
     * Zoom (mod_zoom meeting reports: zoom_meeting_details + zoom_meeting_participants).
     *
     * @param int $start
     * @param int $end
     * @return array
     */
    protected static function fetch_zoom(int $start, int $end): array {
        global $DB;
        if (!source::config('usezoom', 1) || !source::has_table('zoom_meeting_details')) {
            return [];
        }
        $p = new params();
        $hasz = source::has_field('zoom_meeting_details', 'zoomid');
        $rows = $DB->get_records_sql("SELECT id, start_time, end_time, duration" . ($hasz ? ', zoomid' : '') . "
                                        FROM {zoom_meeting_details}
                                       WHERE start_time >= " . $p->add($start) . " AND start_time <= " . $p->add($end),
            $p->values);
        $sessions = [];
        $inst = $hasz ? self::activity_instructors('zoom', array_map(function($r) {
            return (int)$r->zoomid;
        }, $rows)) : [];
        $ext = $hasz ? self::activity_external('zoom', array_map(function($r) {
            return (int)$r->zoomid;
        }, $rows)) : [];
        $names = $hasz ? self::activity_names('zoom', array_map(function($r) {
            return (int)$r->zoomid;
        }, $rows)) : [];
        foreach ($rows as $r) {
            $secs = ((int)$r->end_time > (int)$r->start_time) ? (int)$r->end_time - (int)$r->start_time : (int)$r->duration * 60;
            $sessions[(int)$r->id] = [
                'id' => 'zoom-' . $r->id, 'source' => 'zoom', 'type' => 'online',
                'start' => (int)$r->start_time, 'secs' => $secs,
                'trainers' => $hasz ? ($inst[(int)$r->zoomid] ?? []) : [],
                'exttrainers' => $hasz ? ($ext[(int)$r->zoomid] ?? []) : [], 'att' => [],
                'end' => (int)$r->start_time + $secs, 'name' => $hasz ? ($names[(int)$r->zoomid] ?? '') : '',
                'zoomid' => $hasz ? (int)$r->zoomid : 0,
            ];
        }
        if ($sessions && source::has_table('zoom_meeting_participants')) {
            foreach (array_chunk(array_keys($sessions), 1000) as $chunk) {
                $p = new params();
                $in = $p->in($chunk);
                $rs = $DB->get_recordset_sql("SELECT MIN(id) AS id, detailsid, userid, SUM(duration) AS secs
                                                FROM {zoom_meeting_participants}
                                               WHERE detailsid {$in} AND userid IS NOT NULL AND userid > 0
                                            GROUP BY detailsid, userid", $p->values);
                foreach ($rs as $r) {
                    $sessions[(int)$r->detailsid]['att'][(int)$r->userid] = ['state' => 'attended', 'secs' => (int)$r->secs];
                }
                $rs->close();
            }
        }
        return array_merge(array_values($sessions), self::fetch_zoom_scheduled($start, $end, $rows));
    }

    /**
     * Scheduled Zoom meetings / occurrences (calendar events of the Zoom activities) that have no Zoom meeting report
     * within 12 hours - e.g. when the Zoom report task does not run or the account has no reports. Their attendance comes
     * from the course Attendance activity.
     *
     * @param int $start
     * @param int $end
     * @param array $reports zoom_meeting_details rows already fetched (id, start_time, zoomid)
     * @return array
     */
    protected static function fetch_zoom_scheduled(int $start, int $end, array $reports): array {
        global $DB;
        $p = new params();
        $events = $DB->get_records_sql("SELECT id, instance, timestart, timeduration, uuid
                                          FROM {event}
                                         WHERE modulename = 'zoom' AND instance > 0
                                               AND timestart >= " . $p->add($start) . " AND timestart <= " . $p->add($end),
            $p->values);
        if (!$events) {
            return [];
        }
        $held = [];
        foreach ($reports as $r) {
            if (isset($r->zoomid)) {
                $held[(int)$r->zoomid][] = (int)$r->start_time;
            }
        }
        $ids = array_map(function($e) {
            return (int)$e->instance;
        }, $events);
        $inst = self::activity_instructors('zoom', $ids);
        $ext = self::activity_external('zoom', $ids);
        $names = self::activity_names('zoom', $ids);
        $out = [];
        foreach ($events as $e) {
            $zid = (int)$e->instance;
            foreach ($held[$zid] ?? [] as $t) {
                if (abs($t - (int)$e->timestart) <= 12 * HOURSECS) {
                    continue 2; // The meeting report already counts this occurrence.
                }
            }
            $secs = max(0, (int)$e->timeduration);
            $out[] = [
                'id' => 'zoomev-' . $e->id, 'source' => 'zoom', 'type' => 'online',
                'start' => (int)$e->timestart, 'secs' => $secs,
                'trainers' => $inst[$zid] ?? [], 'exttrainers' => $ext[$zid] ?? [], 'att' => [],
                'end' => (int)$e->timestart + $secs, 'name' => $names[$zid] ?? '',
                'zoomid' => $zid, 'zoomkey' => ($e->uuid !== null && $e->uuid !== '') ? (string)$e->uuid : 'meeting',
            ];
        }
        return $out;
    }

    /**
     * Google Meet (mod_googlemeet events). Sessions and scheduled length only - the plugin stores no attendance.
     *
     * @param int $start
     * @param int $end
     * @return array
     */
    protected static function fetch_gmeet(int $start, int $end): array {
        global $DB;
        $mod = clean_param((string)source::config('gmeetmodule', 'googlemeet'), PARAM_ALPHANUMEXT);
        if (!$mod || !source::has_table($mod . '_events') || !source::has_field($mod . '_events', 'eventdate')) {
            return [];
        }
        $p = new params();
        $hasdur = source::has_field($mod . '_events', 'duration');
        $fk = source::has_field($mod . '_events', $mod . 'id') ? $mod . 'id' : null;
        $rows = $DB->get_records_sql("SELECT id, eventdate" . ($hasdur ? ', duration' : '') . ($fk ? ", {$fk} AS instanceid" : '') . "
                                        FROM {{$mod}_events}
                                       WHERE eventdate >= " . $p->add($start) . " AND eventdate <= " . $p->add($end),
            $p->values);
        $out = [];
        $inst = $fk ? self::activity_instructors($mod, array_map(function($r) {
            return (int)$r->instanceid;
        }, $rows)) : [];
        $ext = $fk ? self::activity_external($mod, array_map(function($r) {
            return (int)$r->instanceid;
        }, $rows)) : [];
        $names = $fk ? self::activity_names($mod, array_map(function($r) {
            return (int)$r->instanceid;
        }, $rows)) : [];
        foreach ($rows as $r) {
            $out[] = [
                'id' => 'gmeet-' . $r->id, 'source' => 'gmeet', 'type' => 'online',
                // googlemeet_events.duration is in seconds (event end - event start).
                'start' => (int)$r->eventdate, 'secs' => $hasdur ? (int)$r->duration : 0,
                'trainers' => $fk ? ($inst[(int)$r->instanceid] ?? []) : [],
                'exttrainers' => $fk ? ($ext[(int)$r->instanceid] ?? []) : [], 'att' => [],
                'end' => (int)$r->eventdate + ($hasdur ? (int)$r->duration : 0),
                'name' => $fk ? ($names[(int)$r->instanceid] ?? '') : '',
            ];
        }
        return $out;
    }

    /**
     * Keep only sessions relevant to the filtered population and strip non-population attendees.
     *
     * @param array $sessions
     * @param array $pop userid => mixed
     * @param bool $narrowed true when user filters are active (drop sessions with nobody from the population)
     * @return array
     */
    public static function scope(array $sessions, array $pop, bool $narrowed): array {
        $out = [];
        foreach ($sessions as $s) {
            $att = array_intersect_key($s['att'], $pop);
            $trainersinpop = array_intersect($s['trainers'], array_keys($pop));
            if ($narrowed && !$att && !$trainersinpop) {
                continue;
            }
            $s['att'] = $att;
            $out[] = $s;
        }
        return $out;
    }

    /**
     * Aggregate statistics for sessions inside [start, end].
     *
     * @param array $sessions scoped sessions
     * @param int $start
     * @param int $end
     * @return array
     */
    public static function stats(array $sessions, int $start, int $end): array {
        $r = [
            'sessions' => 0, 'f2f' => 0, 'online' => 0, 'learnersecs' => 0, 'marked' => 0, 'attendedmarks' => 0,
            'noshowusers' => [], 'trainers' => [], 'iltsessions' => 0, 'iltsecs' => 0, 'attendees' => [],
        ];
        foreach ($sessions as $s) {
            if ($s['start'] < $start || $s['start'] > $end) {
                continue;
            }
            $r['sessions']++;
            $r[$s['type']]++;
            if ($s['trainers']) {
                $r['iltsessions']++;
                $r['iltsecs'] += $s['secs'];
            }
            foreach ($s['trainers'] as $t) {
                $r['trainers'][$t] = $t;
            }
            foreach ($s['att'] as $uid => $a) {
                $r['learnersecs'] += $a['secs'];
                if ($a['state'] === 'attended' || $a['state'] === 'partial') {
                    $r['attendees'][$uid] = $uid;
                }
                if ($s['source'] !== 'ilt') {
                    continue; // Attendance % / no-shows need a registration list, which only ILT has.
                }
                if ($a['state'] === 'noshow') {
                    $r['noshowusers'][$uid] = $uid;
                    $r['marked']++;
                } else if ($a['state'] === 'attended' || $a['state'] === 'partial') {
                    $r['marked']++;
                    $r['attendedmarks']++;
                }
            }
        }
        $r['attendancepct'] = $r['marked'] ? round($r['attendedmarks'] * 100 / $r['marked'], 1) : null;
        return $r;
    }
}
