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

namespace local_businessintelligence\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_businessintelligence\local\kpiconfig;

/**
 * Web service: a business system pushes dated KPI measurements per employee (matched by LMS username).
 *
 * Rows whose username is not an LMS user, whose KPI is not configured for the user's department + designation, or whose
 * date / values are invalid are rejected and returned with the reason; the rest are stored (one value per user, KPI
 * and month - a later push for the same month replaces it).
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class push_kpi_measurements extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'measurements' => new external_multiple_structure(new external_single_structure([
                'username' => new external_value(PARAM_RAW_TRIMMED, 'LMS username of the employee', VALUE_DEFAULT, ''),
                'employee_id' => new external_value(PARAM_RAW_TRIMMED, 'Alias of username', VALUE_DEFAULT, ''),
                'kpi_name' => new external_value(PARAM_TEXT, 'KPI name as configured for the employee\'s department + designation'),
                'measurement_date' => new external_value(PARAM_RAW_TRIMMED, 'YYYY-MM-DD (or YYYY-MM)'),
                'value' => new external_value(PARAM_RAW_TRIMMED, 'Measured value', VALUE_DEFAULT, ''),
                'pre_value' => new external_value(PARAM_RAW_TRIMMED, 'Pre-training value', VALUE_DEFAULT, ''),
                'post_value' => new external_value(PARAM_RAW_TRIMMED, 'Post-training value', VALUE_DEFAULT, ''),
            ]), 'Measurements', VALUE_REQUIRED),
        ]);
    }

    /**
     * Store measurements.
     *
     * @param array $measurements
     * @return array
     */
    public static function execute(array $measurements): array {
        $params = self::validate_parameters(self::execute_parameters(), ['measurements' => $measurements]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/businessintelligence:managedata', $context);
        $rows = [];
        foreach ($params['measurements'] as $i => $m) {
            if ($m['username'] === '' && $m['employee_id'] !== '') {
                $m['username'] = $m['employee_id'];
            }
            $rows[] = [$i + 1, $m];
        }
        $res = kpiconfig::ingest($rows, 'api', 'API');
        return [
            'batch' => $res['ref'], 'total' => $res['total'], 'accepted' => $res['accepted'], 'rejected' => $res['rejected'],
            'rejects' => array_map(function($r) {
                return ['index' => (int)$r[0], 'username' => $r[1], 'kpi_name' => $r[2], 'measurement_date' => $r[3],
                    'reason' => $r[4]];
            }, $res['rejects']),
        ];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'batch' => new external_value(PARAM_ALPHANUM, 'Batch reference'),
            'total' => new external_value(PARAM_INT, 'Rows received'),
            'accepted' => new external_value(PARAM_INT, 'Rows stored'),
            'rejected' => new external_value(PARAM_INT, 'Rows rejected'),
            'rejects' => new external_multiple_structure(new external_single_structure([
                'index' => new external_value(PARAM_INT, 'Position of the row in the request (1 = first)'),
                'username' => new external_value(PARAM_RAW, 'Username sent'),
                'kpi_name' => new external_value(PARAM_RAW, 'KPI sent'),
                'measurement_date' => new external_value(PARAM_RAW, 'Date sent'),
                'reason' => new external_value(PARAM_TEXT, 'Why the row was rejected'),
            ])),
        ]);
    }
}
