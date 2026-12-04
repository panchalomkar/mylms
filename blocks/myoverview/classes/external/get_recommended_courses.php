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

namespace block_myoverview\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use block_myoverview\local\recommended;

/**
 * Recommended courses (Skill Gap + Rule Engine, enrolled only) for the current user.
 *
 * @package    block_myoverview
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_recommended_courses extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([]);
    }

    public static function execute(): array {
        global $USER;
        self::validate_context(\context_user::instance($USER->id));
        return ['courses' => recommended::get_courses((int)$USER->id)];
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'courses' => new external_multiple_structure(self::course_structure()),
        ]);
    }

    public static function course_structure(): external_single_structure {
        return new external_single_structure([
            'id' => new external_value(PARAM_INT, 'Course id'),
            'fullname' => new external_value(PARAM_RAW, 'Full name'),
            'shortname' => new external_value(PARAM_RAW, 'Short name'),
            'viewurl' => new external_value(PARAM_URL, 'Course URL'),
            'courseimage' => new external_value(PARAM_RAW, 'Course image'),
            'coursecategory' => new external_value(PARAM_RAW, 'Category name'),
            'showcoursecategory' => new external_value(PARAM_BOOL, 'Show category'),
            'hasprogress' => new external_value(PARAM_BOOL, 'Has progress'),
            'progress' => new external_value(PARAM_INT, 'Progress %'),
            'teacher' => new external_value(PARAM_RAW, 'Teacher name'),
            'hasteacher' => new external_value(PARAM_BOOL, 'Has teacher'),
            'activitydone' => new external_value(PARAM_INT, 'Completed activities'),
            'activitytotal' => new external_value(PARAM_INT, 'Total activities'),
            'hasactivities' => new external_value(PARAM_BOOL, 'Has activities with completion'),
            'isfavourite' => new external_value(PARAM_BOOL, 'Starred'),
            'hidden' => new external_value(PARAM_BOOL, 'Removed from view'),
            'visible' => new external_value(PARAM_BOOL, 'Course visible'),
            'lastaccess' => new external_value(PARAM_INT, 'Last access'),
            'isrecommended' => new external_value(PARAM_BOOL, 'Recommended', VALUE_DEFAULT, true),
            'recsources' => new external_multiple_structure(new external_single_structure([
                'key' => new external_value(PARAM_ALPHA, 'skillgap|rule'),
                'label' => new external_value(PARAM_TEXT, 'Source label'),
                'detail' => new external_value(PARAM_RAW, 'Competencies / rule names'),
            ]), 'Sources', VALUE_DEFAULT, []),
        ]);
    }
}
