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

/**
 * Upgrade steps.
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade the plugin.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_local_businessintelligence_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026100602) {
        // Instructors now live on the Zoom / Google Meet activities themselves; drop the interim tables of v1.1.
        foreach (['local_bi_instructor', 'local_bi_session_instr'] as $name) {
            $table = new xmldb_table($name);
            if ($dbman->table_exists($table)) {
                $dbman->drop_table($table);
            }
        }
        upgrade_plugin_savepoint(true, 2026100602, 'local', 'businessintelligence');
    }
    if ($oldversion < 2026101910) {
        // External trainers, uploaded training feedback and external business KPI values.
        foreach (['local_bi_ext_trainer', 'local_bi_kpi_value'] as $name) {
            if (!$dbman->table_exists($name)) {
                $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', $name);
            }
        }
        upgrade_plugin_savepoint(true, 2026101910, 'local', 'businessintelligence');
    }
    if ($oldversion < 2026110500) {
        // Trainer directory, sessions and learner feedback with questions (replaces the one-row feedback records).
        $table = new xmldb_table('local_bi_ext_trainer');
        $field = new xmldb_field('source', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'manual', 'active');
        if ($dbman->table_exists($table) && !$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        foreach (['local_bi_ext_trainer', 'local_bi_session', 'local_bi_fb_batch', 'local_bi_fb_response', 'local_bi_kpi_value']
                as $name) {
            if (!$dbman->table_exists($name)) {
                $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', $name);
            }
        }
        // Move the v1.7 feedback records into sessions, keeping their average rating.
        $old = new xmldb_table('local_bi_feedback');
        if ($dbman->table_exists($old)) {
            $modes = ['classroom' => 'inperson', 'onthejob' => 'inperson', 'virtual' => 'online', 'hybrid' => 'hybrid'];
            $rs = $DB->get_recordset('local_bi_feedback');
            foreach ($rs as $r) {
                $start = (int)$r->trainingdate;
                $hm = '';
                if (preg_match('/^(\d\d):(\d\d)$/', (string)$r->starttime, $m)) {
                    $hm = $r->starttime;
                    $start = usergetmidnight((int)$r->trainingdate) + (int)$m[1] * HOURSECS + (int)$m[2] * MINSECS;
                }
                $end = $start + (int)$r->duration * MINSECS;
                $DB->insert_record('local_bi_session', (object)[
                    'trainertype' => $r->trainertype === 'internal' ? 'internal' : 'external',
                    'traineruserid' => (int)$r->traineruserid, 'extrainerid' => (int)$r->extrainerid,
                    'trainingname' => $r->trainingname, 'mode' => $modes[$r->mode] ?? 'inperson',
                    'trainingdate' => usergetmidnight((int)$r->trainingdate), 'starttime' => $hm,
                    'endtime' => $hm !== '' ? userdate($end, '%H:%M') : '', 'timestart' => $start, 'timeend' => $end,
                    'duration' => (int)$r->duration, 'attendees' => (int)$r->attendees, 'source' => 'csv', 'sourceref' => '',
                    'legacyrating' => $r->rating, 'timecreated' => (int)$r->timecreated, 'timemodified' => time(),
                    'usermodified' => (int)$r->usermodified,
                ]);
            }
            $rs->close();
            $dbman->drop_table($old);
        }
        upgrade_plugin_savepoint(true, 2026110500, 'local', 'businessintelligence');
    }
    if ($oldversion < 2026110502) {
        // Course "Teacher" (editingteacher) makes a user an internal trainer as well as "Non-editing teacher".
        $role = get_config('local_businessintelligence', 'trainerrole');
        if ($role === false || trim((string)$role) === 'teacher') {
            set_config('trainerrole', 'editingteacher,teacher', 'local_businessintelligence');
        }
        set_config('lmssynctime', 0, 'local_businessintelligence');
        upgrade_plugin_savepoint(true, 2026110502, 'local', 'businessintelligence');
    }
    return true;
}
