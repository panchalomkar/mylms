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
 * Learning Performance Configuration and External Business KPI Configuration (Learning & Performance Intelligence).
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_businessintelligence\local\filters;
use local_businessintelligence\local\icons;
use local_businessintelligence\local\kpiconfig;
use local_businessintelligence\local\outcomepage;
use local_businessintelligence\local\profile;

require_login(null, false);
$context = context_system::instance();
require_capability('local/businessintelligence:managedata', $context);

$p = 'local_businessintelligence';
$tab = optional_param('tab', 'learning', PARAM_ALPHA);
$tab = $tab === 'kpi' ? 'kpi' : 'learning';
$departments = profile::distinct_values('department');
$dept = optional_param('dept', '', PARAM_TEXT);
if ($dept === '' || !in_array($dept, $departments, true)) {
    $dept = $departments[0] ?? '';
}
$designations = kpiconfig::designations($dept);
$desig = optional_param('desig', '', PARAM_TEXT);
if ($desig === '' || !in_array($desig, $designations, true)) {
    $desig = $designations[0] ?? '';
}
$baseurl = new moodle_url('/local/businessintelligence/performanceconfig.php');
$url = new moodle_url($baseurl, $tab === 'kpi' ? ['tab' => 'kpi', 'dept' => $dept, 'desig' => $desig] : ['tab' => 'learning']);

// CSV template.
if (optional_param('sample', 0, PARAM_BOOL)) {
    $out = fopen('php://temp', 'r+');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, kpiconfig::CSVCOLUMNS);
    foreach ([['Sales Pipeline', 'emp001', '74500', '82000', '2026-08-31'],
            ['Sales Pipeline', 'emp003', '58200', '62000', '2026-08-31'],
            ['Calls Handled', 'emp101', '498', '540', '2026-08-31']] as $row) {
        fputcsv($out, $row);
    }
    rewind($out);
    send_file(stream_get_contents($out), 'kpi-measurements-template.csv', 0, 0, true, true, 'text/csv');
    die;
}

// Measurement history of a KPI (JSON for the View History popup).
if (optional_param('ajax', '', PARAM_ALPHA) === 'history') {
    require_sesskey();
    $def = $DB->get_record('local_bi_kpi_def', ['id' => required_param('id', PARAM_INT)], '*', MUST_EXIST);
    $def->courselist = kpiconfig::decode_courses($def->courses);
    $users = kpiconfig::group_users($def->department, $def->designation);
    $meas = kpiconfig::measurements(array_keys($users));
    $mapped = kpiconfig::mapped_completions([$def], array_keys($users));
    $courses = kpiconfig::course_options();
    $periods = [];
    foreach ($meas as $uid => $kp) {
        foreach (array_keys($kp[$def->name]['values'] ?? []) as $per) {
            $periods[$per] = true;
        }
    }
    $last = $periods ? max(array_keys($periods)) : date('Y-m');
    $months = [];
    for ($i = 11; $i >= 0; $i--) {
        $months[] = date('Y-m', strtotime("-{$i} month", strtotime($last . '-01')));
    }
    $coursenames = function($uid) use ($def, $courses) {
        global $DB;
        $names = [];
        foreach ($def->courselist as $c) {
            if (isset($courses[$c['id']]) && $DB->record_exists_select('course_completions',
                    'userid = ? AND course = ? AND timecompleted > 0', [$uid, $c['id']])) {
                $names[] = $courses[$c['id']]['name'];
            }
        }
        return implode(' + ', $names);
    };
    $rows = $summary = [];
    $bymonth = [];
    foreach ($users as $uid => $u) {
        $m = $meas[$uid][$def->name] ?? null;
        if (!$m) {
            continue;
        }
        $ttime = $mapped[$uid][(int)$def->id] ?? 0;
        $tm = $ttime ? date('Y-m', $ttime) : '';
        $cells = [];
        foreach ($months as $mo) {
            $v = $m['values'][$mo] ?? null;
            if ($v !== null) {
                $bymonth[$mo][] = $v;
            }
            $cells[] = ['v' => kpiconfig::fmt($v, $def->unit, true),
                'phase' => $tm === '' ? '' : ($mo < $tm ? 'pre' : ($mo === $tm ? 'during' : 'post'))];
        }
        [$pre, $post] = kpiconfig::prepost($m, $ttime);
        $vals = $m['values'];
        ksort($vals);
        $latestp = $vals ? array_key_last($vals) : '';
        $latest = $vals ? end($vals) : null;
        $chg = kpiconfig::change($pre, $post, $def->direction);
        $ach = kpiconfig::achievement($latest, $def->target !== null ? (float)$def->target : null, $def->direction);
        $rows[] = ['name' => fullname($u), 'sub' => $coursenames($uid), 'cells' => $cells];
        $summary[] = ['name' => fullname($u), 'emp' => $u->username, 'pre' => kpiconfig::fmt($pre, $def->unit, true),
            'post' => kpiconfig::fmt($post, $def->unit, true),
            'change' => $chg === null ? '—' : ($chg > 0 ? '+' : '') . number_format($chg, 1) . '%',
            'tone' => $chg === null ? '' : ($chg > 0 ? 'up' : ($chg < 0 ? 'down' : '')),
            'latest' => kpiconfig::fmt($latest, $def->unit, true),
            'latestp' => $latestp ? userdate(strtotime($latestp . '-01'), '%b %Y') : '',
            'ach' => $ach === null ? '—' : $ach . '%', 'achtone' => $ach !== null && $ach >= 100 ? 'up' : '',
            'trend' => array_values(array_map(function($mo) use ($m) {
                return $m['values'][$mo] ?? null;
            }, $months))];
    }
    ksort($bymonth);
    $periodsum = [];
    foreach ($bymonth as $mo => $list) {
        $periodsum[] = ['period' => $mo, 'avg' => kpiconfig::fmt(array_sum($list) / count($list), $def->unit, true),
            'n' => count($list)];
    }
    $coursechips = [];
    foreach ($def->courselist as $c) {
        if (isset($courses[$c['id']])) {
            $coursechips[] = $courses[$c['id']]['name'] . ($c['w'] !== null ? ' · ' . round($c['w']) . '%' : '');
        }
    }
    header('Content-Type: application/json');
    echo json_encode([
        'title' => get_string('pc_history_title', $p, format_string($def->name)),
        'desc' => get_string('pc_history_desc', $p, (object)[
            'freq' => get_string('pc_freq_' . $def->frequency, $p),
            'target' => $def->target !== null ? kpiconfig::fmt((float)$def->target, $def->unit, true) : '—',
            'dir' => get_string('pc_dir_' . $def->direction, $p)]),
        'courses' => $coursechips,
        'months' => array_map(function($mo) {
            return userdate(strtotime($mo . '-01'), '%b %Y');
        }, $months),
        'rows' => $rows, 'summary' => $summary, 'periods' => $periodsum,
    ]);
    die;
}

$PAGE->set_context($context);
$PAGE->set_url($url);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string($tab === 'kpi' ? 'pc_tab_kpi' : 'pc_tab_learning', $p));
$PAGE->set_heading(get_string('pluginname', $p));
$PAGE->add_body_class('lbi-page');
$PAGE->navbar->add(get_string('pluginname', $p), new moodle_url('/local/businessintelligence/index.php'));
$PAGE->navbar->add(get_string('report_outcome', $p),
    new moodle_url('/local/businessintelligence/report.php', ['report' => 'outcome']));
$PAGE->navbar->add(get_string($tab === 'kpi' ? 'pc_tab_kpi' : 'pc_tab_learning', $p));

$notice = null;
$lperror = '';
$kpierrors = [];
$kpivalues = null;
$action = optional_param('action', '', PARAM_ALPHA);
if ($action !== '' && confirm_sesskey()) {
    switch ($action) {
        case 'saveweights':
            $enabled = $weights = [];
            foreach (kpiconfig::COMPONENTS as $c) {
                $enabled[$c] = optional_param('en_' . $c, 0, PARAM_BOOL);
                $weights[$c] = optional_param('w_' . $c, '', PARAM_RAW_TRIMMED);
            }
            $lperror = kpiconfig::save_weights($enabled, $weights);
            if ($lperror === '') {
                redirect(new moodle_url($baseurl, ['tab' => 'learning', 'done' => 'weights']));
            }
            break;
        case 'savekpi':
            $id = optional_param('id', 0, PARAM_INT);
            if ($id) {
                $old = $DB->get_record('local_bi_kpi_def', ['id' => $id], '*', MUST_EXIST);
                [$dept, $desig] = [$old->department, $old->designation];
            }
            $raw = [];
            foreach (['name', 'unit', 'datasource', 'prevalue', 'postvalue', 'target', 'frequency', 'direction',
                    'effectivefrom', 'courses'] as $k) {
                $raw[$k] = optional_param($k, '', PARAM_RAW_TRIMMED);
            }
            $raw['useweights'] = optional_param('useweights', 0, PARAM_BOOL);
            if ($raw['name'] === '') {
                $raw['name'] = optional_param('predefined', '', PARAM_TEXT);
            }
            [$rec, $kpierrors] = kpiconfig::validate_def($raw, $dept, $desig, $id);
            if ($dept === '' || $desig === '') {
                $kpierrors['name'] = get_string('pc_err_nogroup', $p);
            }
            if (!$kpierrors) {
                kpiconfig::save_def($rec, $id);
                redirect(new moodle_url($baseurl, ['tab' => 'kpi', 'dept' => $dept, 'desig' => $desig,
                    'done' => $id ? 'kpiupdated' : 'kpiadded']));
            }
            $kpivalues = $raw + ['id' => $id];
            break;
        case 'deletekpi':
            $def = $DB->get_record('local_bi_kpi_def', ['id' => required_param('id', PARAM_INT)], '*', MUST_EXIST);
            kpiconfig::delete_def((int)$def->id);
            redirect(new moodle_url($baseurl, ['tab' => 'kpi', 'dept' => $def->department, 'desig' => $def->designation,
                'done' => 'kpideleted']));
            break;
        case 'uploadcsv':
            $file = $_FILES['csvfile'] ?? null;
            $err = '';
            if (!$file || (int)$file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
                $err = get_string('td_err_nofile', $p);
            } else if ((int)$file['size'] > 10 * 1024 * 1024) {
                $err = get_string('td_err_filesize', $p);
            } else if (!preg_match('/\.csv$/i', (string)$file['name'])) {
                $err = get_string('td_err_filetype', $p);
            }
            if ($err === '') {
                core_php_time_limit::raise(300);
                raise_memory_limit(MEMORY_EXTRA);
                $csv = kpiconfig::read_csv($file['tmp_name']);
                $err = $csv['fatal'];
                if ($err === '') {
                    $res = kpiconfig::ingest($csv['rows'], 'csv', clean_param($file['name'], PARAM_FILE));
                    redirect(new moodle_url($baseurl, ['tab' => 'kpi', 'dept' => $dept, 'desig' => $desig,
                        'batch' => $res['ref'], 'source' => 'csv']));
                }
            }
            $notice = ['error' => true, 'text' => $err];
            break;
    }
}

$done = optional_param('done', '', PARAM_ALPHA);
if ($done !== '' && in_array($done, ['weights', 'kpiadded', 'kpiupdated', 'kpideleted'], true)) {
    $notice = ['error' => false, 'text' => get_string('pc_done_' . $done, $p)];
}

$ic = function(string $name): string {
    return icons::svg($name);
};
$ctx = [
    'sesskey' => sesskey(), 'actionurl' => $baseurl->out(false), 'tab' => $tab, 'notice' => $notice,
    'islearning' => $tab === 'learning', 'iskpi' => $tab === 'kpi',
    'tabs' => [
        ['label' => get_string('pc_tab_learning', $p), 'icon' => $ic('settings'), 'active' => $tab === 'learning',
            'url' => (new moodle_url($baseurl, ['tab' => 'learning']))->out(false)],
        ['label' => get_string('pc_tab_kpi', $p), 'icon' => $ic('target'), 'active' => $tab === 'kpi',
            'url' => (new moodle_url($baseurl, ['tab' => 'kpi']))->out(false)],
    ],
    'reporturl' => (new moodle_url('/local/businessintelligence/report.php', ['report' => 'outcome']))->out(false),
    'icons' => ['history' => $ic('history'), 'pencil' => $ic('pencil'), 'trash' => $ic('trash'), 'plug' => $ic('plug'),
        'file' => $ic('file-text'), 'database' => $ic('database'), 'search' => $ic('search'), 'plus' => $ic('plus'),
        'x' => $ic('x'), 'check' => $ic('check'), 'up' => $ic('arrow-up-right'), 'down' => $ic('arrow-down-right'),
        'table' => $ic('table-2'), 'download' => $ic('download'), 'upload' => $ic('upload'), 'info' => $ic('info'),
        'settings' => $ic('settings'), 'target' => $ic('target'), 'alert' => $ic('circle-alert'), 'back' => $ic('arrow-left')],
];
$defsall = kpiconfig::all_defs();
$ctx['stat_departments'] = count($departments);
$ctx['stat_kpis'] = array_sum(array_map('count', $defsall));

if ($tab === 'learning') {
    $w = kpiconfig::weights();
    $saved = get_config($p, 'lsweights') !== false && trim((string)get_config($p, 'lsweights')) !== '';
    $posted = $lperror !== '';
    $comps = [];
    $preview = [];
    $kinds = ['assessment' => 'activity', 'assignment' => 'activity', 'roleplay' => 'activity', 'scorm' => 'activity',
        'ojt' => 'plugin', 'skillgap' => 'plugin'];
    foreach (kpiconfig::COMPONENTS as $c) {
        $on = $posted ? optional_param('en_' . $c, 0, PARAM_BOOL) : $w[$c] > 0;
        $val = $posted ? optional_param('w_' . $c, '', PARAM_RAW_TRIMMED) : ($w[$c] > 0 ? (string)(int)round($w[$c]) : '');
        $comps[] = ['key' => $c, 'name' => get_string('an_outcome_comp_' . $c, $p),
            'kind' => get_string('pc_kind_' . $kinds[$c], $p), 'desc' => get_string('pc_desc_' . $c, $p),
            'enabled' => $on, 'weight' => $val, 'default' => kpiconfig::DEFAULTWEIGHTS[$c]];
        if ($on) {
            $preview[] = get_string('an_outcome_comp_' . $c, $p) . ' ' . $val . '%';
        }
    }
    $ctx['lp'] = ['components' => $comps, 'error' => $lperror, 'locked' => $saved && !$posted,
        'preview' => implode(' · ', $preview)];
}

if ($tab === 'kpi') {
    $defs = kpiconfig::defs($dept, $desig);
    $courses = kpiconfig::course_options();
    $ctx['deptoptions'] = array_map(function($d) use ($dept) {
        return ['value' => $d, 'label' => $d, 'selected' => $d === $dept];
    }, $departments);
    $ctx['desigoptions'] = array_map(function($d) use ($desig) {
        return ['value' => $d, 'label' => $d, 'selected' => $d === $desig];
    }, $designations);
    $ctx['dept'] = $dept;
    $ctx['desig'] = $desig;
    $ctx['nogroup'] = $dept === '' || $desig === '';
    $ctx['nofields'] = !$departments;
    $ctx['kpicount'] = count($defs);
    $configured = [];
    foreach ($defs as $d) {
        $configured[core_text::strtolower($d->name)] = true;
    }
    $ctx['predefined'] = [];
    foreach (kpiconfig::predefined($dept) as [$name, $unit, $dir]) {
        $ctx['predefined'][] = ['name' => $name, 'unit' => $unit, 'unitlabel' => get_string('pc_unit_' . $unit, $p),
            'direction' => $dir, 'used' => isset($configured[core_text::strtolower($name)])];
    }
    $ctx['haspredefined'] = !empty($ctx['predefined']);
    $ctx['predefinedjson'] = json_encode($ctx['predefined']);
    $ctx['coursesjson'] = json_encode(array_values($courses));
    $ctx['coursecats'] = kpiconfig::course_categories($courses);
    $ctx['units'] = array_map(function($u) use ($p) {
        return ['value' => $u, 'label' => get_string('pc_unit_' . $u, $p)];
    }, kpiconfig::UNITS);
    $ctx['sources'] = array_map(function($u) use ($p) {
        return ['value' => $u, 'label' => get_string('pc_src_' . $u, $p)];
    }, kpiconfig::SOURCES);
    $ctx['frequencies'] = array_map(function($u) use ($p) {
        return ['value' => $u, 'label' => get_string('pc_freq_' . $u, $p)];
    }, kpiconfig::FREQUENCIES);

    $ctx['defs'] = [];
    foreach ($defs as $d) {
        $chg = kpiconfig::change($d->prevalue !== null ? (float)$d->prevalue : null,
            $d->postvalue !== null ? (float)$d->postvalue : null, $d->direction);
        $chips = [];
        foreach ($d->courselist as $c) {
            if (isset($courses[$c['id']])) {
                $chips[] = ['label' => $courses[$c['id']]['name'] . ($d->useweights && $c['w'] !== null ? ' · ' . round($c['w']) . '%' : '')];
            }
        }
        $ctx['defs'][] = [
            'id' => (int)$d->id, 'name' => format_string($d->name), 'unitlabel' => get_string('pc_unit_' . $d->unit, $p),
            'sourcelabel' => get_string('pc_src_' . $d->datasource, $p), 'isapi' => $d->datasource === 'api',
            'pre' => kpiconfig::fmt($d->prevalue !== null ? (float)$d->prevalue : null, $d->unit, true),
            'post' => kpiconfig::fmt($d->postvalue !== null ? (float)$d->postvalue : null, $d->unit, true),
            'change' => $chg === null ? '—' : ($chg > 0 ? '+' : '') . number_format($chg, 1) . '%',
            'up' => $chg !== null && $chg > 0, 'down' => $chg !== null && $chg < 0, 'courses' => $chips,
            'target' => kpiconfig::fmt($d->target !== null ? (float)$d->target : null, $d->unit, true),
            'dirlabel' => get_string('pc_dir_' . $d->direction, $p),
            'freqlabel' => get_string('pc_freq_' . $d->frequency, $p),
            'fromlabel' => $d->effectivefrom ? get_string('pc_fromperiod', $p,
                userdate(strtotime($d->effectivefrom . '-01'), '%b %Y')) : '',
            'json' => json_encode(['id' => (int)$d->id, 'name' => $d->name, 'unit' => $d->unit,
                'datasource' => $d->datasource, 'prevalue' => $d->prevalue !== null ? (float)$d->prevalue : '',
                'postvalue' => $d->postvalue !== null ? (float)$d->postvalue : '', 'target' => $d->target !== null ?
                (float)$d->target : '', 'frequency' => $d->frequency, 'direction' => $d->direction,
                'effectivefrom' => (string)$d->effectivefrom, 'courses' => $d->courselist, 'useweights' => (int)$d->useweights]),
            'delmsg' => get_string('pc_delete_msg', $p, format_string($d->name)),
        ];
    }
    $ctx['hasdefs'] = !empty($ctx['defs']);
    // Edit form re-shown after a validation error.
    if ($kpivalues !== null) {
        $ctx['reopen'] = json_encode(array_merge($kpivalues, ['courses' => kpiconfig::decode_courses($kpivalues['courses'])]));
        $ctx['reopenerrors'] = json_encode($kpierrors);
    }

    // Report preview: learners of the group with the value of each KPI in the measurement period.
    $users = kpiconfig::group_users($dept, $desig);
    $meas = kpiconfig::measurements(array_keys($users));
    $periodset = [];
    foreach ($meas as $kp) {
        foreach ($kp as $m) {
            foreach (array_keys($m['values'] ?? []) as $per) {
                $periodset[$per] = true;
            }
        }
    }
    krsort($periodset);
    $periodlist = array_keys($periodset);
    if (!$periodlist) {
        $periodlist = [date('Y-m')];
    }
    $month = optional_param('month', '', PARAM_RAW_TRIMMED);
    if (!in_array($month, $periodlist, true)) {
        $month = $periodlist[0];
    }
    $ctx['monthoptions'] = array_map(function($per) use ($month) {
        return ['value' => $per, 'label' => userdate(strtotime($per . '-01'), '%b %Y'), 'selected' => $per === $month];
    }, $periodlist);
    $monthlabel = userdate(strtotime($month . '-01'), '%b %Y');
    $mapped = kpiconfig::mapped_completions($defs, array_keys($users));
    $scores = outcomepage::scores_for(filters::from_array([]), array_keys($users));
    $heads = [['label' => get_string('pc_learner', $p)], ['label' => get_string('an_outcome_col_lscore', $p), 'num' => true]];
    foreach ($defs as $d) {
        $heads[] = ['label' => format_string($d->name) . ' · ' . $monthlabel];
        $heads[] = ['label' => get_string('pc_targetof', $p, format_string($d->name)), 'num' => true];
        $heads[] = ['label' => get_string('pc_achievementof', $p, format_string($d->name)), 'num' => true];
    }
    $prows = [];
    foreach ($users as $uid => $u) {
        $cells = [];
        foreach ($defs as $d) {
            $v = $meas[$uid][$d->name]['values'][$month] ?? null;
            $tt = $mapped[$uid][(int)$d->id] ?? 0;
            $phase = $v === null ? '' : ($tt ? (date('Y-m', $tt) < $month ? 'post' : 'pre') : '');
            $ach = kpiconfig::achievement($v, $d->target !== null ? (float)$d->target : null, $d->direction);
            $cells[] = ['v' => kpiconfig::fmt($v, $d->unit, true), 'phase' => $phase,
                'phaselabel' => $phase ? get_string('pc_phase_' . $phase, $p) : ''];
            $cells[] = ['v' => kpiconfig::fmt($d->target !== null ? (float)$d->target : null, $d->unit, true), 'num' => true];
            $cells[] = ['v' => $ach === null ? '—' : $ach . '%', 'num' => true, 'good' => $ach !== null && $ach >= 100,
                'strong' => $ach !== null];
        }
        $prows[] = ['name' => fullname($u), 'emp' => $u->username,
            'score' => $scores[$uid] === null ? '—' : (string)round($scores[$uid]), 'cells' => $cells];
    }
    $ctx['preview'] = ['heads' => $heads, 'rows' => $prows, 'hasrows' => !empty($prows), 'columns' => count($heads),
        'monthlabel' => $monthlabel];

    // Data source.
    $ctx['wsurl'] = (new moodle_url('/webservice/rest/server.php'))->out(false);
    $ctx['wsfunction'] = 'local_businessintelligence_push_kpi_measurements';
    $ctx['wsexample'] = "POST " . $ctx['wsurl'] . "\n" .
        "Content-Type: application/x-www-form-urlencoded\n\n" .
        "wstoken=<integration token>\n" .
        "&wsfunction=local_businessintelligence_push_kpi_measurements\n" .
        "&moodlewsrestformat=json\n" .
        "&measurements[0][username]=emp001\n" .
        "&measurements[0][kpi_name]=Sales Pipeline\n" .
        "&measurements[0][measurement_date]=2026-08-31\n" .
        "&measurements[0][value]=74500\n\n" .
        "# or pre / post-training values:\n" .
        "&measurements[1][username]=emp003\n" .
        "&measurements[1][kpi_name]=Sales Pipeline\n" .
        "&measurements[1][measurement_date]=2026-08-31\n" .
        "&measurements[1][pre_value]=58200\n" .
        "&measurements[1][post_value]=62000";
    $ctx['wsresponse'] = json_encode(['batch' => 'a1b2c3d4e5f6a7b8', 'total' => 2, 'accepted' => 1, 'rejected' => 1,
        'rejects' => [['index' => 2, 'username' => 'emp003', 'kpi_name' => 'Sales Pipeline',
            'measurement_date' => '2026-08-31', 'reason' => get_string('pc_rej_usernotfound', $p, 'emp003')]]],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $ctx['wssetupurl'] = (new moodle_url('/admin/settings.php', ['section' => 'externalservices']))->out(false);
    $ctx['tokenurl'] = (new moodle_url('/admin/webservice/tokens.php'))->out(false);
    $ctx['csvsample'] = [['kpi' => 'Sales Pipeline', 'user' => 'emp001', 'pre' => '74500', 'post' => '82000', 'date' => '2026-08-31'],
        ['kpi' => 'Sales Pipeline', 'user' => 'emp003', 'pre' => '58200', 'post' => '62000', 'date' => '2026-08-31'],
        ['kpi' => 'Calls Handled', 'user' => 'emp101', 'pre' => '498', 'post' => '540', 'date' => '2026-08-31']];
    $ctx['sampleurl'] = (new moodle_url($baseurl, ['sample' => 1]))->out(false);
    $ctx['source'] = optional_param('source', '', PARAM_ALPHA) === 'csv' ? 'csv' : 'api';
    $ctx['iscsv'] = $ctx['source'] === 'csv';

    $batches = [];
    $rejectsjson = [];
    foreach (kpiconfig::batches(10) as $b) {
        $rej = json_decode((string)$b->rejects, true) ?: [];
        $batches[] = ['id' => (int)$b->id, 'ref' => $b->ref, 'when' => userdate($b->timecreated,
            get_string('strftimedatetimeshort', 'core_langconfig')), 'source' => core_text::strtoupper($b->source),
            'file' => $b->filename ?: '—', 'total' => (int)$b->total, 'accepted' => (int)$b->accepted,
            'rejected' => (int)$b->rejected, 'hasrejects' => (int)$b->rejected > 0];
        $rejectsjson[(int)$b->id] = ['title' => get_string('pc_rejected_title', $p, (object)['n' => (int)$b->rejected,
            'file' => $b->filename ?: core_text::strtoupper($b->source)]), 'rows' => $rej,
            'more' => (int)$b->rejected > count($rej)];
    }
    $ctx['batches'] = $batches;
    $ctx['hasbatches'] = !empty($batches);
    $ctx['rejectsjson'] = json_encode($rejectsjson);
    // Upload just finished: show its result.
    $ref = optional_param('batch', '', PARAM_ALPHANUM);
    if ($ref !== '' && ($b = $DB->get_record('local_bi_kpi_batch', ['ref' => $ref]))) {
        $rej = json_decode((string)$b->rejects, true) ?: [];
        $ctx['result'] = ['file' => $b->filename, 'total' => (int)$b->total, 'accepted' => (int)$b->accepted,
            'rejected' => (int)$b->rejected, 'rows' => array_map(function($r) {
                return ['row' => $r[0], 'user' => $r[1], 'kpi' => $r[2], 'date' => $r[3], 'reason' => $r[4]];
            }, $rej), 'hasrejects' => !empty($rej), 'more' => (int)$b->rejected > count($rej),
            'summary' => get_string('pc_upload_summary', $p, (object)['total' => (int)$b->total,
                'accepted' => (int)$b->accepted, 'rejected' => (int)$b->rejected])];
    }
}

$ctx['ajaxurl'] = (new moodle_url($baseurl, ['ajax' => 'history', 'sesskey' => sesskey()]))->out(false);
$ctx['jsstrings'] = json_encode([
    'total' => get_string('pc_totalweightage', $p), 'enabledn' => get_string('pc_enabledcomponents', $p),
    'enabled' => get_string('pc_enabled', $p), 'disabled' => get_string('pc_disabled', $p),
    'nopreview' => get_string('pc_nopreview', $p), 'addkpi' => get_string('pc_addkpi', $p),
    'editkpi' => get_string('pc_editkpi', $p), 'save' => get_string('pc_addkpi', $p),
    'update' => get_string('pc_updatekpi', $p), 'nocourses' => get_string('pc_nocourses', $p),
    'weightsum' => get_string('pc_courseweightsum', $p), 'nomatch' => get_string('an_pick_nomatch', $p),
    'loading' => get_string('loading', 'core'), 'nohistory' => get_string('pc_nohistory', $p),
    'employee' => get_string('pc_employee', $p), 'preavg' => get_string('pc_preavg', $p),
    'postavg' => get_string('pc_postavg', $p), 'change' => get_string('an_outcome_col_change', $p),
    'latest' => get_string('pc_latest', $p), 'achievement' => get_string('pc_col_achievement', $p),
    'trend' => get_string('pc_trend', $p), 'relevant' => get_string('pc_relevantcourses', $p),
    'monthly' => get_string('pc_monthlymeasurements', $p), 'prepost' => get_string('pc_prepost', $p),
    'periodsum' => get_string('pc_periodsummaries', $p), 'records' => get_string('pc_records', $p),
    'shading' => get_string('pc_shading', $p), 'trendnote' => get_string('pc_trendnote', $p),
    'row' => get_string('pc_row', $p), 'username' => get_string('username'), 'kpi' => get_string('an_outcome_kpi', $p),
    'date' => get_string('pc_mdate', $p), 'reason' => get_string('pc_reason', $p),
    'morerejects' => get_string('pc_morerejects', $p), 'avg' => get_string('pc_avg', $p),
    'namerequired' => get_string('pc_err_kpiname', $p),
]);

$PAGE->requires->js_call_amd('local_businessintelligence/perfconfig', 'init', [$tab]);
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_businessintelligence/perfconfig', $ctx);
echo $OUTPUT->footer();
