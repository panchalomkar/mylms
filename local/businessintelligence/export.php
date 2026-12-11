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
 * Report download (CSV / PDF) with title, applied filters, summary figures and the table of the level being viewed.
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php');

use local_businessintelligence\local\filters;
use local_businessintelligence\local\reportexport;

require_login(null, false);
require_sesskey();
$context = context_system::instance();
require_capability('local/businessintelligence:view', $context);

$report = required_param('report', PARAM_ALPHA);
$format = optional_param('format', 'pdf', PARAM_ALPHA);
$format = in_array($format, ['pdf', 'xlsx', 'csv'], true) ? $format : 'pdf';
$source = optional_param('source', 'block', PARAM_ALPHA) === 'page' ? 'page' : 'block';
$path = json_decode(optional_param('path', '[]', PARAM_RAW), true);
$view = [
    'level' => optional_param('level', 'org', PARAM_ALPHA),
    'dept' => optional_param('dept', '', PARAM_TEXT),
    'desig' => optional_param('desig', '', PARAM_TEXT),
    'path' => is_array($path) ? $path : [],
    'stype' => optional_param('stype', 'all', PARAM_ALPHANUM),
    'tkind' => optional_param('tkind', 'all', PARAM_ALPHA),
];
if (!in_array($report, reportexport::REPORTS, true)) {
    throw new moodle_exception('invalidparameter', 'debug');
}

$snap = reportexport::build($report, filters::from_request(), $source, $view);
$name = reportexport::filename($snap) . '.' . $format;
\core\session\manager::write_close();
send_file(reportexport::content($snap, $format), $name, 0, 0, true, true, reportexport::mimetype($format));
