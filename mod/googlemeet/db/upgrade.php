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

/**
 * Plugin upgrade steps are defined here.
 *
 * @package     mod_googlemeet
 * @category    upgrade
 * @copyright   2020 Rone Santos <ronefel@hotmail.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Execute mod_googlemeet upgrade from the given old version.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_googlemeet_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2023042200) {

        // Define field eventid to be added to googlemeet.
        $table = new xmldb_table('googlemeet');
        $field = new xmldb_field('eventid', XMLDB_TYPE_CHAR, '100', null, null, null, null, 'timemodified');

        // Conditionally launch add field eventid.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Googlemeet savepoint reached.
        upgrade_mod_savepoint(true, 2023042200, 'googlemeet');
    }

    if ($oldversion < 2023050102) {
        // Define field instructors to be added to googlemeet.
        $table = new xmldb_table('googlemeet');
        $field = new xmldb_field('instructors', XMLDB_TYPE_TEXT, null, null, null, null, null, 'eventid');

        // Conditionally launch add field instructors.
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Googlemeet savepoint reached.
        upgrade_mod_savepoint(true, 2023050102, 'googlemeet');
    }

    if ($oldversion < 2023050103) {
        // Trainer type and external trainers (Trainer Directory of local_businessintelligence).
        $table = new xmldb_table('googlemeet');
        $field = new xmldb_field('instructortype', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'internal', 'instructors');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('extinstructors', XMLDB_TYPE_TEXT, null, null, null, null, null, 'instructortype');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, 2023050103, 'googlemeet');
    }

    if ($oldversion < 2023050105) {
        // Links to the sessions of the course Attendance activity created for each event.
        $table = new xmldb_table('googlemeet');
        $field = new xmldb_field('attsessions', XMLDB_TYPE_TEXT, null, null, null, null, null, 'extinstructors');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $table = new xmldb_table('googlemeet_events');
        $field = new xmldb_field('attsessionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timemodified');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, 2023050105, 'googlemeet');
    }

    return true;
}
