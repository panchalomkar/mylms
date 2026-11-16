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
 * JSON endpoint of the Trainer & Business Data page.
 *
 * Actions: lmssessions (ILT / Zoom / Google Meet sessions of an internal trainer), session (feedback status of a session),
 * checkfeedback / importfeedback (learner feedback wizard), detail (feedback report of a session).
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require(__DIR__ . '/../../config.php');

use local_businessintelligence\local\trainers;

require_login(null, false);
require_sesskey();
require_capability('local/businessintelligence:managedata', context_system::instance());

$action = required_param('action', PARAM_ALPHA);
$p = 'local_businessintelligence';

/**
 * Session record with its feedback numbers.
 *
 * @param int $id
 * @return array [record, info]
 */
function local_businessintelligence_ajax_session(int $id): array {
    global $DB;
    $s = $DB->get_record('local_bi_session', ['id' => $id], '*', MUST_EXIST);
    $n = (int)$DB->count_records('local_bi_fb_response', ['sessionid' => $id]);
    $att = trainers::participants($s);
    $batches = trainers::batches($id);
    return [$s, [
        'id' => (int)$s->id, 'submitted' => $n, 'attendees' => $att,
        'pending' => max(0, $att - $n),
        'status' => get_string('td_statusline', 'local_businessintelligence', (object)['n' => $n, 'total' => $att,
            'pending' => max(0, $att - $n)]),
        'lastbatch' => $batches ? get_string('td_lastbatch', 'local_businessintelligence', (object)$batches[0]) :
            get_string('td_nobatches', 'local_businessintelligence'),
    ]];
}

/**
 * Read the wizard payload (JSON body).
 *
 * @return array [questions, rows, filename]
 */
function local_businessintelligence_ajax_payload(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) {
        throw new moodle_exception('invalidparameter', 'debug');
    }
    $questions = trainers::clean_questions((array)($data['questions'] ?? []));
    if ($questions === null) {
        throw new moodle_exception('td_err_questions', 'local_businessintelligence');
    }
    $rows = array_values(array_filter((array)($data['rows'] ?? []), 'is_array'));
    if (!$rows) {
        throw new moodle_exception('td_err_csvempty', 'local_businessintelligence');
    }
    return [$questions, $rows, (string)($data['filename'] ?? 'feedback.csv')];
}

$out = [];
switch ($action) {
    case 'lmssessions':
        $uid = optional_param('userid', 0, PARAM_INT);
        $xid = optional_param('extid', 0, PARAM_INT);
        if ($uid ? !isset(trainers::internal()[$uid]) : !$DB->record_exists('local_bi_ext_trainer', ['id' => $xid])) {
            throw new moodle_exception('td_err_trainerunknown', $p);
        }
        $out = ['sessions' => trainers::lms_sessions($uid, $uid ? 0 : $xid)];
        break;
    case 'session':
        [, $info] = local_businessintelligence_ajax_session(required_param('id', PARAM_INT));
        $out = $info;
        break;
    case 'checkfeedback':
    case 'importfeedback':
        [$s] = local_businessintelligence_ajax_session(required_param('id', PARAM_INT));
        [$questions, $rows, $filename] = local_businessintelligence_ajax_payload();
        $checked = trainers::check_feedback($s, $questions, $rows);
        if ($action === 'checkfeedback') {
            $out = $checked;
        } else {
            $sum = trainers::import_feedback($s, $questions, $checked, $filename);
            [, $info] = local_businessintelligence_ajax_session((int)$s->id);
            $out = ['summary' => get_string('td_importdone', $p, (object)['ref' => $sum['ref'], 'n' => $sum['imported'],
                'sid' => sprintf('SES-%04d', $s->id), 'file' => s($sum['filename']), 'dup' => $sum['duplicates'],
                'rej' => $sum['rejected']]), 'session' => $info,
                'questions' => array_map(function($q) use ($p) {
                    return ['text' => $q['text'], 'type' => get_string('td_qtype_' . $q['type'], $p),
                        'options' => $q['options'] ? implode(', ', $q['options']) : '—'];
                }, $questions)];
        }
        break;
    case 'detail':
        $out = trainers::session_detail(required_param('id', PARAM_INT));
        break;
    default:
        throw new moodle_exception('invalidparameter', 'debug');
}

echo json_encode($out);
