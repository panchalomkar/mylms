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
        if ($oldversion < 2026113000) {
        // External Business KPI Configuration: KPIs per department + designation, upload batches with rejected entries,
        // and pre / post-training values sent with a measurement.
        $table = new xmldb_table('local_bi_kpi_value');
        $fields = [
            new xmldb_field('kpidefid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timecreated'),
            new xmldb_field('prevalue', XMLDB_TYPE_NUMBER, '20, 4', null, null, null, null, 'kpidefid'),
            new xmldb_field('postvalue', XMLDB_TYPE_NUMBER, '20, 4', null, null, null, null, 'prevalue'),
            new xmldb_field('mdate', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'postvalue'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        $table = new xmldb_table('local_bi_kpi_def');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('department', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
            $table->add_field('designation', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
            $table->add_field('name', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL);
            $table->add_field('unit', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'number');
            $table->add_field('datasource', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'api');
            $table->add_field('prevalue', XMLDB_TYPE_NUMBER, '20, 4');
            $table->add_field('postvalue', XMLDB_TYPE_NUMBER, '20, 4');
            $table->add_field('target', XMLDB_TYPE_NUMBER, '20, 4');
            $table->add_field('frequency', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, 'monthly');
            $table->add_field('direction', XMLDB_TYPE_CHAR, '6', null, XMLDB_NOTNULL, null, 'higher');
            $table->add_field('effectivefrom', XMLDB_TYPE_CHAR, '7');
            $table->add_field('courses', XMLDB_TYPE_TEXT);
            $table->add_field('useweights', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('sortorder', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $dbman->create_table($table);
        }
        $table = new xmldb_table('local_bi_kpi_batch');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('ref', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL);
            $table->add_field('source', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'csv');
            $table->add_field('filename', XMLDB_TYPE_CHAR, '255');
            $table->add_field('total', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('accepted', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('rejected', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('rejects', XMLDB_TYPE_TEXT);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026113000, 'local', 'businessintelligence');
    }

    if ($oldversion < 2026120800) {
        // Send over email: report e-mails on a schedule.
        $table = new xmldb_table('local_bi_mailschedule');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('companyid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('report', XMLDB_TYPE_CHAR, '30', null, XMLDB_NOTNULL);
            $table->add_field('source', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'block');
            $table->add_field('title', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
            $table->add_field('recipients', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
            $table->add_field('subject', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
            $table->add_field('message', XMLDB_TYPE_TEXT);
            $table->add_field('format', XMLDB_TYPE_CHAR, '4', null, XMLDB_NOTNULL, null, 'pdf');
            $table->add_field('frequency', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'daily');
            $table->add_field('weekday', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '1');
            $table->add_field('monthday', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '1');
            $table->add_field('timeofday', XMLDB_TYPE_INTEGER, '5', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('usefilters', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1');
            $table->add_field('filters', XMLDB_TYPE_TEXT);
            $table->add_field('viewdata', XMLDB_TYPE_TEXT);
            $table->add_field('enabled', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1');
            $table->add_field('nextrun', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('lastrun', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('laststatus', XMLDB_TYPE_CHAR, '255');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_index('enablednext', XMLDB_INDEX_NOTUNIQUE, ['enabled', 'nextrun']);
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026120800, 'local', 'businessintelligence');
    }

    return true;
}
