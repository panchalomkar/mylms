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
use core_external\external_single_structure;
use core_external\external_value;
use local_businessintelligence\local\reportmail;

/**
 * Send over email: send now, schedule (create / update), list, pause / resume and delete schedules.
 *
 * Requests and replies are JSON so the popup can show field errors next to the fields.
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_mail extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'action' => new external_value(PARAM_ALPHA, 'send | schedule | list | toggle | delete'),
            'payload' => new external_value(PARAM_RAW, 'JSON request', VALUE_DEFAULT, '{}'),
        ]);
    }

    /**
     * Run.
     *
     * @param string $action
     * @param string $payload
     * @return array
     */
    public static function execute($action, $payload = '{}'): array {
        global $USER, $DB;
        $params = self::validate_parameters(self::execute_parameters(), compact('action', 'payload'));
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/businessintelligence:view', $context);
        require_capability('local/businessintelligence:emailreports', $context);
        $d = json_decode($params['payload'], true);
        $d = is_array($d) ? $d : [];
        $c = 'local_businessintelligence';
        switch ($params['action']) {
            case 'send':
                [$clean, $errors] = reportmail::validate($d, false);
                if ($errors) {
                    return self::out(['ok' => false, 'errors' => $errors]);
                }
                \core_php_time_limit::raise(300);
                [$sent, $failed] = reportmail::send($clean, $USER);
                return self::out(['ok' => $sent > 0, 'sent' => $sent, 'failed' => $failed,
                    'message' => $sent ? get_string('rm_sentnow', $c, $sent) : get_string('rm_sendfailed', $c)]);
            case 'schedule':
                [$clean, $errors] = reportmail::validate($d, true);
                if ($errors) {
                    return self::out(['ok' => false, 'errors' => $errors]);
                }
                $rec = reportmail::save($clean, (int)($d['id'] ?? 0));
                return self::out(['ok' => true, 'id' => (int)$rec->id, 'message' => get_string('rm_scheduled', $c,
                    (object)['when' => reportmail::describe($rec),
                    'next' => userdate($rec->nextrun, get_string('strftimedatetimeshort', 'langconfig'))]),
                    'schedules' => reportmail::list_own()]);
            case 'toggle':
                $rec = reportmail::own((int)($d['id'] ?? 0));
                $rec->enabled = empty($d['enabled']) ? 0 : 1;
                $rec->nextrun = $rec->enabled ? reportmail::next_run($rec, time()) : 0;
                $rec->timemodified = time();
                $DB->update_record(reportmail::TABLE, $rec);
                return self::out(['ok' => true, 'schedules' => reportmail::list_own()]);
            case 'delete':
                $rec = reportmail::own((int)($d['id'] ?? 0));
                $DB->delete_records(reportmail::TABLE, ['id' => $rec->id]);
                return self::out(['ok' => true, 'message' => get_string('rm_deleted', $c), 'schedules' => reportmail::list_own()]);
            case 'list':
                return self::out(['ok' => true, 'schedules' => reportmail::list_own()]);
        }
        throw new \invalid_parameter_exception('Unknown action');
    }

    /**
     * Wrap a reply.
     *
     * @param array $a
     * @return array
     */
    protected static function out(array $a): array {
        return ['data' => json_encode($a)];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'data' => new external_value(PARAM_RAW, 'JSON reply'),
        ]);
    }
}
