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
 * Teacher + "x / y activities completed" for cards rendered by the normal tabs.
 *
 * @package    block_myoverview
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_course_meta extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseids' => new external_multiple_structure(new external_value(PARAM_INT, 'Course id')),
        ]);
    }

    public static function execute(array $courseids): array {
        global $USER, $DB;
        $params = self::validate_parameters(self::execute_parameters(), ['courseids' => $courseids]);
        self::validate_context(\context_user::instance($USER->id));

        $ids = array_slice(array_unique(array_filter(array_map('intval', $params['courseids']))), 0, 100);
        if (!$ids) {
            return ['courses' => []];
        }
        $out = [];
        $courses = $DB->get_records_list('course', 'id', $ids);
        foreach ($courses as $course) {
            $context = \context_course::instance($course->id, IGNORE_MISSING);
            // Only courses the user can actually see / is enrolled in.
            if (!$context || (!is_enrolled($context, $USER, "", true) && !is_viewing($context))) {
                continue;
            }
            $out[] = recommended::get_meta($course, (int)$USER->id);
        }
        return ['courses' => $out];
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'courses' => new external_multiple_structure(new external_single_structure([
                'courseid' => new external_value(PARAM_INT, 'Course id'),
                'teacher' => new external_value(PARAM_RAW, 'Teacher'),
                'activitydone' => new external_value(PARAM_INT, 'Completed'),
                'activitytotal' => new external_value(PARAM_INT, 'Total'),
                'progress' => new external_value(PARAM_INT, 'Progress %'),
            ])),
        ]);
    }
}
