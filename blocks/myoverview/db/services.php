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
 * Web services for block_myoverview (Recommended tab + card meta).
 *
 * @package    block_myoverview
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'block_myoverview_get_recommended_courses' => [
        'classname'   => 'block_myoverview\external\get_recommended_courses',
        'description' => 'Enrolled courses recommended via Skill Gap or the Rule Engine.',
        'type'        => 'read',
        'ajax'        => true,
        'loginrequired' => true,
    ],
    'block_myoverview_get_course_meta' => [
        'classname'   => 'block_myoverview\external\get_course_meta',
        'description' => 'Teacher and activity completion counts for course cards.',
        'type'        => 'read',
        'ajax'        => true,
        'loginrequired' => true,
    ],
];
