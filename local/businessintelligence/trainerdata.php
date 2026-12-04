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
 * Trainer Directory, Training Details, Training Reports and Business KPIs.
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_businessintelligence\local\datamanager;
use local_businessintelligence\local\icons;
use local_businessintelligence\local\trainers;

require_login(null, false);
$context = context_system::instance();
require_capability('local/businessintelligence:managedata', $context);

$p = 'local_businessintelligence';
$tabs = ['directory', 'sessions', 'reports', 'kpi'];
$tab = optional_param('tab', 'directory', PARAM_ALPHA);
$tab = ['trainers' => 'directory', 'feedback' => 'sessions'][$tab] ?? $tab;
if (!in_array($tab, $tabs, true)) {
    $tab = 'directory';
}

// CSV templates.
$sample = optional_param('sample', '', PARAM_ALPHA);
if ($sample !== '') {
    $samples = [
        'trainers' => [['Full Name', 'Email'], [['Anita Desai', 'anita.desai@example.com'],
            ['Farhan Khan', 'farhan.khan@example.com']]],
        'sessions' => [trainers::SESSIONCSV, [['anita.desai@example.com', 'Anita Desai', 'External', 'Communication Skills',
            '05-11-2026', 'Online', '10:00', '12:30', '20']]],
        'feedback' => [['User name', 'First name', 'Last name', 'Learner email id', 'Q1: The trainer explained concepts clearly',
            'Q2: The session pace was appropriate', 'Q3: Would you recommend this trainer?', 'Q4: Which topic helped you most?',
            'Q5: How would you rate the training materials?', 'Comments'],
            [['arav', 'Aarav', 'Sharma', 'aarav.sharma@example.com', '5', '4', 'Yes', 'Time management', '4', ''],
             ['diya', 'Diya', 'Patel', 'diya.patel@example.com', '4', '3', 'Yes', 'Communication', '5', 'Great examples']]],
    ];
    if (isset($samples[$sample])) {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $samples[$sample][0]);
        foreach ($samples[$sample][1] as $row) {
            fputcsv($out, $row);
        }
        rewind($out);
        send_file(stream_get_contents($out), $sample . '-template.csv', 0, 0, true, true, 'text/csv');
        die;
    }
    if (isset(datamanager::CSV[$sample])) {
        datamanager::send_sample($sample);
        die;
    }
}

$url = new moodle_url('/local/businessintelligence/trainerdata.php', ['tab' => $tab]);
$PAGE->set_context($context);
$PAGE->set_url($url);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('td_title', $p));
$PAGE->set_heading(get_string('pluginname', $p));
$PAGE->add_body_class('lbi-page');
$PAGE->navbar->add(get_string('pluginname', $p), new moodle_url('/local/businessintelligence/index.php'));
$PAGE->navbar->add(get_string('td_title', $p));

$done = [
    'added' => 'td_ok_added', 'updated' => 'td_ok_updated', 'deleted' => 'td_ok_deleted', 'session' => 'td_ok_session',
    'sessiondeleted' => 'td_ok_sessiondeleted', 'kpideleted' => 'td_kpideleted',
];
$values = [];
$errors = [];
$edit = null;
$result = null;
$action = optional_param('action', '', PARAM_ALPHA);

/**
 * Validate an uploaded CSV file.
 *
 * @return array [path|null, error]
 */
function local_businessintelligence_td_upload(): array {
    $p = 'local_businessintelligence';
    $file = $_FILES['csvfile'] ?? null;
    if (!$file || (int)$file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        return [null, get_string('td_err_nofile', $p)];
    }
    if ((int)$file['size'] > 5 * 1024 * 1024) {
        return [null, get_string('td_err_filesize', $p)];
    }
    if (!preg_match('/\.csv$/i', (string)$file['name'])) {
        return [null, get_string('td_err_filetype', $p)];
    }
    core_php_time_limit::raise(300);
    return [$file['tmp_name'], ''];
}

if ($action !== '' && confirm_sesskey()) {
    switch ($action) {
        case 'savetrainer':
            $id = optional_param('id', 0, PARAM_INT);
            $values = ['fullname' => optional_param('fullname', '', PARAM_RAW_TRIMMED),
                'email' => optional_param('email', '', PARAM_RAW_TRIMMED)];
            if ($id) {
                $DB->get_record('local_bi_ext_trainer', ['id' => $id], 'id', MUST_EXIST);
            }
            [$rec, $errors] = trainers::validate_external($values['fullname'], $values['email'], $id);
            if (!$errors) {
                trainers::save_external($rec, $id);
                redirect(new moodle_url($url, ['done' => $id ? 'updated' : 'added', 'name' => $rec['fullname']]));
            }
            if ($id) {
                $edit = ['id' => $id, 'fullname' => $values['fullname'], 'email' => $values['email'],
                    'efullname' => $errors['fullname'] ?? '', 'eemail' => $errors['email'] ?? ''];
                $errors = [];
                $values = [];
            }
            break;
        case 'deltrainer':
            trainers::delete_external(required_param('id', PARAM_INT));
            redirect(new moodle_url($url, ['done' => 'deleted']));
            break;
        case 'savesession':
            foreach (['trainertype', 'trainer', 'trainingname', 'trainingdate', 'mode', 'starttime', 'endtime', 'attendees',
                    'source', 'sourceref'] as $k) {
                $values[$k] = optional_param($k, '', PARAM_RAW_TRIMMED);
            }
            [$rec, $errors] = trainers::validate_session($values);
            if (!$errors) {
                trainers::save_session($rec);
                redirect(new moodle_url($url, ['done' => 'session', 'name' => $rec['trainingname']]));
            }
            break;
        case 'delsession':
            trainers::delete_session(required_param('id', PARAM_INT));
            redirect(new moodle_url($url, ['done' => 'sessiondeleted']));
            break;
        case 'delkpi':
            $DB->delete_records('local_bi_kpi_value', ['kpi' => required_param('kpi', PARAM_TEXT)]);
            redirect(new moodle_url($url, ['done' => 'kpideleted']));
            break;
        case 'upload':
            [$path, $err] = local_businessintelligence_td_upload();
            if ($path === null) {
                $result = ['fatal' => $err];
            } else if ($tab === 'directory') {
                $result = trainers::import_trainers($path);
            } else if ($tab === 'sessions') {
                $result = trainers::import_sessions($path);
            } else {
                $result = datamanager::import_csv('kpi', $path);
            }
            break;
    }
}

// Zoom / Google Meet / face-to-face sessions of internal trainers appear automatically.
if (in_array($tab, ['sessions', 'reports'], true)) {
    try {
        trainers::sync_lms();
    } catch (\Throwable $e) {
        debugging('local_businessintelligence: LMS session sync failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
    }
}

// Page context.
$dir = trainers::directory();
$counts = ['total' => count($dir), 'internal' => 0, 'external' => 0];
foreach ($dir as $t) {
    $counts[$t['type']]++;
}
$tabdefs = ['directory' => 'users', 'sessions' => 'calendar', 'reports' => 'chart-column', 'kpi' => 'database'];
$ctx = [
    'sesskey' => sesskey(),
    'actionurl' => $url->out(false),
    'ajaxurl' => (new moodle_url('/local/businessintelligence/trainerajax.php'))->out(false),
    'tabs' => [],
    'is' . $tab => true,
    'tab' => $tab,
    'icons' => [
        'upload' => icons::svg('upload'), 'download' => icons::svg('download'), 'search' => icons::svg('search'),
        'users' => icons::svg('users'), 'building' => icons::svg('building-2'), 'globe' => icons::svg('globe'),
        'trash' => icons::svg('trash-2'), 'pencil' => icons::svg('pencil'), 'x' => icons::svg('x'),
        'check' => icons::svg('circle-check'), 'alert' => icons::svg('circle-alert'), 'spreadsheet' => icons::svg('file-spreadsheet'),
        'calendar' => icons::svg('calendar-check'), 'clock' => icons::svg('clock'), 'star' => icons::svg('star'),
        'userplus' => icons::svg('user-plus'), 'mail' => icons::svg('mail'), 'link' => icons::svg('link'),
        'left' => icons::svg('chevron-left'), 'right' => icons::svg('chevron-right'), 'back' => icons::svg('arrow-left'),
        'chart' => icons::svg('chart-column'), 'layers' => icons::svg('layers'),
        'monitor' => icons::svg('monitor'), 'hourglass' => icons::svg('hourglass'),
        'lock' => icons::svg('lock'), 'user' => icons::svg('user'), 'copy' => icons::svg('copy'),
        'columns' => icons::svg('columns-3'), 'book' => icons::svg('book-open'), 'restart' => icons::svg('rotate-ccw'),
        'shieldcheck' => icons::svg('shield-check'), 'circlex' => icons::svg('circle-x'), 'info' => icons::svg('info'),
        'message' => icons::svg('message-square'), 'listchecks' => icons::svg('list-checks'),
    ],
    'backurl' => (new moodle_url('/local/businessintelligence/report.php', ['report' => 'trainer']))->out(false),
    'outcomeurl' => (new moodle_url('/local/businessintelligence/report.php', ['report' => 'outcome']))->out(false),
];
foreach ($tabdefs as $k => $icon) {
    $ctx['tabs'][] = ['key' => $k, 'label' => get_string('td_tab_' . $k, $p), 'icon' => icons::svg($icon),
        'url' => (new moodle_url('/local/businessintelligence/trainerdata.php', ['tab' => $k]))->out(false),
        'active' => $k === $tab];
}
$donekey = optional_param('done', '', PARAM_ALPHA);
if (isset($done[$donekey])) {
    $ctx['success'] = get_string($done[$donekey], $p, html_entity_decode(optional_param('name', '', PARAM_TEXT), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}
if ($result !== null) {
    $ctx['result'] = [
        'fatal' => $result['fatal'] ?? '',
        'ok' => empty($result['fatal']) && empty($result['errors']),
        'summary' => empty($result['fatal']) ? get_string('td_importresult', $p,
            (object)['imported' => (int)$result['imported'], 'total' => (int)$result['total']]) : '',
        'created' => !empty($result['created']) ? get_string('td_createdtrainers', $p, (int)$result['created']) : '',
        'errors' => array_map(function($e) {
            return ['row' => $e[0], 'message' => $e[1]];
        }, $result['errors'] ?? []),
    ];
    $ctx['result']['haserrors'] = !empty($ctx['result']['errors']);
}
$jskeys = ['nomatch' => 'td_nomatch', 'showing' => 'td_showing', 'choosetrainer' => 'td_err_choosetrainer',
    'required' => 'td_err_required', 'email' => 'td_err_email', 'namelength' => 'td_err_namelength',
    'attendees' => 'td_err_attendees', 'dropfile' => 'td_dropfile', 'filetype' => 'td_err_filetype',
    'filesize' => 'td_err_filesize', 'nofile' => 'td_err_nofile', 'notrainers' => 'td_picker_none', 'minutes' => 'td_minutes',
    'lmsmanual' => 'td_lms_manual', 'loading' => 'td_loading', 'recorded' => 'td_lms_recorded', 'lmsfound' => 'td_lms_found',
    'lmsnone' => 'td_lms_none', 'wiztitle' => 'td_wiztitle', 'trainername' => 'td_lock_trainername',
    'traineremail' => 'td_lock_traineremail', 'trainingname' => 'td_lock_trainingname', 'trainingdate' => 'td_lock_trainingdate',
    'mode' => 'td_lock_mode', 'starttime' => 'td_lock_starttime', 'csvempty' => 'td_err_csvempty',
    'noidentity' => 'td_err_noidentity', 'noquestions' => 'td_err_noquestions', 'toomanyq' => 'td_err_toomanyq',
    'qtype_rating' => 'td_qtype_rating', 'qtype_yesno' => 'td_qtype_yesno', 'qtype_mcq' => 'td_qtype_mcq',
    'optionsph' => 'td_ph_options', 'identity' => 'td_identity', 'mcqoptions' => 'td_err_mcqoptions',
    'c_total' => 'td_c_total', 'c_duplicate' => 'td_c_duplicate', 'c_eligible' => 'td_c_eligible', 'c_invalid' => 'td_c_invalid',
    'st_eligible' => 'td_st_eligible', 'st_duplicate' => 'td_st_duplicate', 'st_invalid' => 'td_st_invalid',
    'importn' => 'td_importn', 'time' => 'td_lock_time', 'duration' => 'td_col_duration',
    'participants' => 'td_rstat_participants', 'fbsummary' => 'td_fbsummary', 'question' => 'td_col_question',
    'type' => 'td_col_type', 'responses' => 'td_col_responses', 'avgdist' => 'td_col_avgdist', 'individual' => 'td_individual',
    'learnerid' => 'td_col_learnerid', 'fbdate' => 'td_col_fbdate', 'source' => 'td_col_source',
    'responsescol' => 'td_col_responses', 'comments' => 'td_col_comments', 'importref' => 'td_col_importref',
    'learner' => 'td_learner', 'nofeedback' => 'td_nofeedback', 'legacyrating' => 'td_legacyrating'];
$jsstrings = [];
foreach ($jskeys as $k => $key) {
    $jsstrings[$k] = get_string($key, $p);
}
$ctx['jsstrings'] = json_encode($jsstrings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$typebadge = function(string $type) use ($p) {
    return ['typekey' => $type, 'typelabel' => get_string($type, $p)];
};
$ctx['trainerjson'] = json_encode(array_values(array_map(function($t) {
    return ['key' => $t['key'], 'tid' => $t['tid'], 'name' => $t['name'], 'email' => $t['email'], 'type' => $t['type']];
}, $dir)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

if ($tab === 'directory') {
    $ctx['stats'] = [
        ['value' => $counts['total'], 'label' => get_string('td_stat_total', $p), 'icon' => icons::svg('users')],
        ['value' => $counts['internal'], 'label' => get_string('internal', $p), 'icon' => icons::svg('building-2')],
        ['value' => $counts['external'], 'label' => get_string('external', $p), 'icon' => icons::svg('globe')],
    ];
    $ctx['form'] = ['fullname' => $values['fullname'] ?? '', 'email' => $values['email'] ?? '',
        'efullname' => $errors['fullname'] ?? '', 'eemail' => $errors['email'] ?? ''];
    $ctx['edit'] = $edit;
    $ctx['trainers'] = [];
    foreach ($dir as $t) {
        $ctx['trainers'][] = ['id' => $t['id'], 'tid' => $t['tid'], 'name' => $t['name'], 'email' => $t['email'],
            'external' => $t['type'] === 'external', 'sourcelabel' => get_string('td_source_' . $t['source'], $p),
            'search' => core_text::strtolower($t['tid'] . ' ' . $t['name'] . ' ' . $t['email'])] + $typebadge($t['type']);
    }
    $ctx['hastrainers'] = !empty($ctx['trainers']);
    $ctx['trainerfield'] = trainers::flagfield();
}

if ($tab === 'sessions') {
    $ctx['sform'] = $values + ['trainertype' => 'external', 'trainer' => '', 'trainingname' => '', 'trainingdate' => '',
        'mode' => 'online', 'starttime' => '', 'endtime' => '', 'attendees' => '', 'source' => 'manual', 'sourceref' => ''];
    if (!empty($ctx['sform']['trainingdate']) && ($ts = trainers::parse_date($ctx['sform']['trainingdate']))) {
        $ctx['sform']['trainingdate'] = userdate($ts, '%Y-%m-%d', 99, false);
    }
    $ctx['sform']['isinternal'] = $ctx['sform']['trainertype'] === 'internal';
    $ctx['serr'] = [];
    foreach ($errors as $k => $v) {
        $ctx['serr'][$k] = $v;
    }
    $ctx['haserrors'] = !empty($errors);
    $ctx['modes'] = [];
    foreach (trainers::MODES as $m) {
        $ctx['modes'][] = ['value' => $m, 'label' => get_string('td_mode_' . $m, $p), 'selected' => $ctx['sform']['mode'] === $m];
    }
    $rows = trainers::session_rows();
    $ctx['sessions'] = [];
    foreach ($rows as $r) {
        $pct = $r['attendees'] ? min(100, round($r['submitted'] * 100 / $r['attendees'])) : 0;
        $state = !$r['submitted'] ? 'none' : ($r['pending'] ? 'partial' : 'complete');
        $ctx['sessions'][] = $r + $typebadge($r['type']) + [
            'modelabel' => get_string('td_mode_' . $r['mode'], $p), 'dur' => trainers::dur($r['minutes']),
            'pct' => $pct, 'state' => $state, 'statelabel' => get_string('td_fb_' . $state, $p),
            'subtext' => get_string('td_submittedof', $p, (object)['n' => $r['submitted'], 'total' => $r['attendees']]),
            'search' => core_text::strtolower($r['sid'] . ' ' . $r['training'] . ' ' . $r['trainer'] . ' ' . $r['date']),
            'json' => json_encode(['id' => $r['id'], 'trainer' => $r['trainer'], 'email' => $r['email'],
                'training' => $r['training'], 'date' => $r['date'], 'mode' => get_string('td_mode_' . $r['mode'], $p),
                'start' => $r['start']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        ];
    }
    $ctx['hassessions'] = !empty($ctx['sessions']);
    $ctx['sessioncount'] = get_string('td_sessionsrecorded', $p, count($rows));
}

if ($tab === 'reports') {
    $f = [
        'type' => optional_param('ftype', '', PARAM_ALPHA),
        'trainer' => optional_param('ftrainer', '', PARAM_ALPHANUM),
        'training' => optional_param('ftraining', '', PARAM_TEXT),
        'duration' => optional_param('fduration', '', PARAM_ALPHANUM),
        'fromraw' => optional_param('ffrom', '', PARAM_RAW_TRIMMED),
        'toraw' => optional_param('fto', '', PARAM_RAW_TRIMMED),
    ];
    $f['type'] = in_array($f['type'], ['internal', 'external'], true) ? $f['type'] : '';
    $f['from'] = $f['fromraw'] !== '' ? trainers::parse_date($f['fromraw']) : null;
    $f['to'] = $f['toraw'] !== '' ? trainers::parse_date($f['toraw']) : null;
    $view = optional_param('view', '', PARAM_ALPHANUM);
    $all = trainers::session_rows();
    $trainingnames = [];
    foreach ($all as $r) {
        $trainingnames[core_text::strtolower($r['training'])] = $r['training'];
    }
    asort($trainingnames);
    $rows = trainers::session_rows($f);
    // Totals.
    $per = [];
    $tot = ['sessions' => 0, 'minutes' => 0, 'participants' => 0, 'rs' => 0.0, 'rn' => 0];
    $cmp = ['internal' => $tot, 'external' => $tot];
    foreach ($rows as $r) {
        $k = $r['key'];
        if (!isset($per[$k])) {
            $per[$k] = ['key' => $k, 'name' => $r['trainer'], 'email' => $r['email'], 'type' => $r['type'], 'sessions' => 0,
                'minutes' => 0, 'participants' => 0, 'rs' => 0.0, 'rn' => 0, 'rows' => []];
        }
        foreach ([&$per[$k], &$tot, &$cmp[$r['type']]] as &$bucket) {
            $bucket['sessions']++;
            $bucket['minutes'] += $r['minutes'];
            $bucket['participants'] += $r['attendees'];
            $bucket['rs'] += $r['ratingsum'];
            $bucket['rn'] += $r['ratingn'];
        }
        unset($bucket);
        $per[$k]['rows'][] = $r;
    }
    $avg = function(array $b) {
        return $b['rn'] ? $b['rs'] / $b['rn'] : null;
    };
    $fmtrating = function($v) {
        return $v === null ? '—' : format_float($v, 2);
    };
    $ctx['stats'] = [
        ['value' => count($per), 'label' => get_string('td_rstat_trainers', $p), 'icon' => icons::svg('users')],
        ['value' => $tot['sessions'], 'label' => get_string('td_rstat_sessions', $p), 'icon' => icons::svg('calendar-check')],
        ['value' => format_float($tot['minutes'] / 60, 1), 'label' => get_string('td_rstat_hours', $p),
            'icon' => icons::svg('clock')],
        ['value' => $tot['participants'], 'label' => get_string('td_rstat_participants', $p),
            'icon' => icons::svg('users-round')],
        ['value' => $fmtrating($avg($tot)), 'label' => get_string('td_rstat_rating', $p), 'icon' => icons::svg('star')],
    ];
    $base = ['tab' => 'reports'];
    foreach (['ftype' => $f['type'], 'ftrainer' => $f['trainer'], 'ftraining' => $f['training'],
            'fduration' => $f['duration'], 'ffrom' => $f['fromraw'], 'fto' => $f['toraw']] as $k => $v) {
        if ($v !== '') {
            $base[$k] = $v;
        }
    }
    $ctx['reporttrainers'] = [];
    uasort($per, function($a, $b) {
        return $b['sessions'] <=> $a['sessions'] ?: strcasecmp($a['name'], $b['name']);
    });
    foreach ($per as $k => $t) {
        $ctx['reporttrainers'][] = ['name' => $t['name'], 'sessions' => $t['sessions'],
            'hours' => format_float($t['minutes'] / 60, 1), 'participants' => $t['participants'],
            'rating' => $fmtrating($avg($t)), 'selected' => $view === $k,
            'url' => (new moodle_url('/local/businessintelligence/trainerdata.php', $base + ['view' => $k]))->out(false) .
                '#lbi-tx-trainerreport',
            'search' => core_text::strtolower($t['name'] . ' ' . $t['email'])] + $typebadge($t['type']);
    }
    $ctx['hasreporttrainers'] = !empty($ctx['reporttrainers']);
    $ctx['reportsub'] = $f['trainer'] !== '' && isset($dir[$f['trainer']]) ?
        get_string('td_filteredfor', $p, s($dir[$f['trainer']]['name'])) : get_string('td_alltrainers_desc', $p);
    if ($view !== '' && isset($per[$view])) {
        $t = $per[$view];
        $ctx['report'] = ['name' => $t['name'], 'email' => $t['email'],
            'backurl' => (new moodle_url('/local/businessintelligence/trainerdata.php', $base))->out(false),
            'stats' => [
                ['value' => $t['sessions'], 'label' => get_string('td_rstat_sessions', $p),
                    'icon' => icons::svg('calendar-check')],
                ['value' => format_float($t['minutes'] / 60, 1), 'label' => get_string('td_totalhours', $p),
                    'icon' => icons::svg('clock')],
                ['value' => $t['participants'], 'label' => get_string('td_rstat_participants', $p),
                    'icon' => icons::svg('users-round')],
                ['value' => $fmtrating($avg($t)), 'label' => get_string('td_rstat_rating', $p), 'icon' => icons::svg('star')],
            ], 'rows' => []] + $typebadge($t['type']);
        foreach ($t['rows'] as $r) {
            $ctx['report']['rows'][] = ['id' => $r['id'], 'training' => $r['training'], 'date' => $r['date'],
                'mode' => get_string('td_mode_' . $r['mode'], $p), 'start' => $r['start'], 'end' => $r['end'],
                'dur' => trainers::dur($r['minutes']), 'participants' => $r['attendees'],
                'rating' => $r['rating'] === null ? '—' : format_float($r['rating'], 2)];
        }
    }
    // Internal vs external rings.
    $ring = function($label, $icon, $a, $b, $fmt, $max = null) use ($p) {
        $m = $max ?? max($a ?? 0, $b ?? 0, 0.0001);
        return ['label' => $label, 'icon' => icons::svg($icon), 'rings' => [
            ['value' => $a === null ? '—' : $fmt($a), 'pct' => $a === null ? 0 : round(min(1, $a / $m) * 100),
                'label' => get_string('internal', $p), 'tone' => 'internal'],
            ['value' => $b === null ? '—' : $fmt($b), 'pct' => $b === null ? 0 : round(min(1, $b / $m) * 100),
                'label' => get_string('external', $p), 'tone' => 'external'],
        ], 'note' => $max ? get_string('td_outof5', $p) : ''];
    };
    $int = function($v) {
        return (string)(int)$v;
    };
    $ctx['comparison'] = [
        $ring(get_string('td_rstat_sessions', $p), 'calendar-check', $cmp['internal']['sessions'],
            $cmp['external']['sessions'], $int),
        $ring(get_string('td_traininghours', $p), 'clock', $cmp['internal']['minutes'] / 60, $cmp['external']['minutes'] / 60,
            function($v) {
                return format_float($v, 1) . 'h';
            }),
        $ring(get_string('td_rstat_participants', $p), 'users', $cmp['internal']['participants'],
            $cmp['external']['participants'], $int),
        $ring(get_string('td_avgrating', $p), 'star', $avg($cmp['internal']), $avg($cmp['external']), function($v) {
            return format_float($v, 2);
        }, 5),
    ];
    // Filters.
    $opt = function(array $list, string $sel) {
        $out = [];
        foreach ($list as $k => $v) {
            $out[] = ['value' => $k, 'label' => $v, 'selected' => (string)$k === $sel];
        }
        return $out;
    };
    $ctx['filters'] = [
        'types' => $opt(['' => get_string('td_alltypes', $p), 'internal' => get_string('internal', $p),
            'external' => get_string('external', $p)], $f['type']),
        'trainings' => $opt(['' => get_string('td_alltrainings', $p)] + array_combine(array_values($trainingnames),
            array_values($trainingnames)), $f['training']),
        'durations' => $opt(['' => get_string('td_anyduration', $p), 'lt1' => get_string('td_dur_lt1', $p),
            '1to2' => get_string('td_dur_1to2', $p), '2to4' => get_string('td_dur_2to4', $p),
            'gt4' => get_string('td_dur_gt4', $p)], $f['duration']),
        'trainer' => $f['trainer'], 'from' => $f['from'] ? userdate($f['from'], '%Y-%m-%d', 99, false) : '',
        'to' => $f['to'] ? userdate($f['to'], '%Y-%m-%d', 99, false) : '',
        'clearurl' => (new moodle_url('/local/businessintelligence/trainerdata.php', ['tab' => 'reports']))->out(false),
        'view' => $view,
    ];
}

if ($tab === 'kpi') {
    $ctx['kpis'] = [];
    foreach ($DB->get_records_sql("SELECT kpi, COUNT(1) AS n, COUNT(DISTINCT userid) AS users, MIN(period) AS fromp,
                                          MAX(period) AS top, MAX(unit) AS unit, MAX(direction) AS direction,
                                          MAX(source) AS source
                                     FROM {local_bi_kpi_value} GROUP BY kpi ORDER BY kpi") as $r) {
        $ctx['kpis'][] = ['kpi' => \local_businessintelligence\local\source::plain($r->kpi), 'raw' => $r->kpi, 'rows' => (int)$r->n, 'users' => (int)$r->users,
            'range' => $r->fromp . ' → ' . $r->top, 'unit' => $r->unit ?: '—', 'source' => $r->source ?: '—',
            'direction' => get_string('td_dir_' . ($r->direction === 'lower' ? 'lower' : 'higher'), $p),
            'search' => core_text::strtolower($r->kpi . ' ' . $r->source)];
    }
    $ctx['haskpis'] = !empty($ctx['kpis']);
    $ctx['kpicolumns'] = [];
    foreach (datamanager::CSV['kpi'] as $c) {
        $ctx['kpicolumns'][] = ['name' => $c, 'required' => in_array($c, datamanager::REQUIRED['kpi'], true)];
    }
}

$PAGE->requires->js_call_amd('local_businessintelligence/trainerdata', 'init', [$tab]);
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_businessintelligence/trainerdata', $ctx);
echo $OUTPUT->footer();
