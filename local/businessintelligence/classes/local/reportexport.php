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

namespace local_businessintelligence\local;

/**
 * Server-side report snapshots for downloads (CSV / PDF) and e-mailed reports.
 *
 * A snapshot is built fresh from the same classes that feed the pages:
 *  - title, scope (current level), generated time and the applied filters;
 *  - the report's summary figures (dashboard card stats);
 *  - "block" source (dashboard card): the card's chart data + the Department level table;
 *  - "page" source (report page): the table of the level the user is on (Department / Designation / Users).
 * The whole dashboard ("dashboard") gives the KPI ribbon and every report's summary figures.
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reportexport {

    /** Reports that can be exported / e-mailed. */
    const REPORTS = ['dashboard', 'learning', 'sessions', 'learningpaths', 'trainer', 'skillgap', 'ojt', 'roleplay', 'outcome'];

    /** Key of "empty" department / designation groups. */
    const NONE = '__none__';

    /** @var string */
    const C = 'local_businessintelligence';

    /** Width of a chart in the PDF (TCPDF pixels). */
    const PDFCHARTW = 520;

    /**
     * Clean a requested view.
     *
     * @param array $v raw view (level, dept, desig, path, stype, tkind)
     * @return array
     */
    public static function clean_view(array $v): array {
        $level = (string)($v['level'] ?? 'org');
        if (!in_array($level, ['org', 'department', 'designation'], true)) {
            $level = 'org';
        }
        $path = [];
        if (!empty($v['path']) && is_array($v['path'])) {
            foreach (array_slice(array_values($v['path']), 0, 5) as $p) {
                $path[] = clean_param((string)$p, PARAM_TEXT);
            }
        }
        $choice = function($x, array $ok) {
            return in_array((string)$x, $ok, true) ? (string)$x : 'all';
        };
        return [
            'level' => $level,
            'dept' => clean_param((string)($v['dept'] ?? ''), PARAM_TEXT),
            'desig' => clean_param((string)($v['desig'] ?? ''), PARAM_TEXT),
            'path' => $path,
            'stype' => $choice($v['stype'] ?? 'all', ['all', 'f2f', 'online']),
            'tkind' => $choice($v['tkind'] ?? 'all', ['all', 'internal', 'external']),
        ];
    }

    /**
     * Build a snapshot.
     *
     * @param string $report one of REPORTS
     * @param filters $f
     * @param string $source block|page
     * @param array $view cleaned view
     * @param string $title custom report title ('' = report name)
     * @return array
     */
    public static function build(string $report, filters $f, string $source = 'block', array $view = [],
            string $title = ''): array {
        if (!in_array($report, self::REPORTS, true)) {
            throw new \invalid_parameter_exception('Unknown report');
        }
        \core_php_time_limit::raise(300);
        $view = self::clean_view($view);
        $metrics = new metrics($f);
        $dash = $metrics->dashboard();
        $name = $report === 'dashboard' ? get_string('heading', self::C) : get_string('report_' . $report, self::C);
        $snap = [
            'report' => $report,
            'name' => $name,
            'title' => trim($title) !== '' ? trim($title) : $name,
            'scope' => '',
            'generated' => time(),
            'filters' => self::filter_rows($f),
            'stats' => [],
            'sections' => [],
            'url' => (new \moodle_url($report === 'dashboard' ? '/local/businessintelligence/index.php' :
                '/local/businessintelligence/report.php', ($report === 'dashboard' ? [] : ['report' => $report]) +
                array_filter($f->to_array())))->out(false),
        ];
        if ($report === 'dashboard') {
            foreach (catalog::KPIS as $key => $icon) {
                $k = $dash['kpis'][$key] ?? null;
                if ($k) {
                    $snap['stats'][] = [get_string('kpi_' . $key, self::C), (string)$k['display'], self::trend($k['trend'])];
                }
            }
            $snap['scope'] = get_string('rm_scope_overview', self::C);
            foreach (catalog::reports() as $key => $def) {
                $rows = [];
                foreach ($def['stats'] as [$skey]) {
                    $rows[] = [get_string('stat_' . $key . '_' . $skey, self::C),
                        self::plain($dash['reports'][$key]['stats'][$skey] ?? '—')];
                }
                $snap['sections'][] = ['title' => get_string('report_' . $key, self::C),
                    'heads' => [get_string('rm_measure', self::C), get_string('rm_value', self::C)], 'rows' => $rows,
                    'num' => [false, true]];
                // The block's charts, as on its dashboard card.
                foreach ($def['charts'] as $c) {
                    $sec = self::chart_section($c, $dash['reports'][$key]['charts'][$c['key']] ?? null);
                    if ($sec) {
                        $sec['title'] = get_string('report_' . $key, self::C) . ' — ' . $sec['title'];
                        $snap['sections'][] = $sec;
                    }
                }
            }
            return $snap;
        }
        $defs = catalog::reports();
        foreach ($defs[$report]['stats'] as [$skey]) {
            $snap['stats'][] = [get_string('stat_' . $report . '_' . $skey, self::C),
                self::plain($dash['reports'][$report]['stats'][$skey] ?? '—'), ''];
        }
        if ($source === 'block') {
            $view['level'] = 'org';
            $view['path'] = [];
        }
        // Every chart, with its data: the dashboard card's charts, then the report page's charts for the level being viewed
        // (a chart the card already shows is not repeated).
        $seen = [];
        $add = function(?array $sec) use (&$snap, &$seen) {
            if (!$sec) {
                return;
            }
            $key = md5($sec['chart']['type'] . json_encode($sec['chart']['data']));
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $snap['sections'][] = $sec;
            }
        };
        foreach ($defs[$report]['charts'] as $c) {
            $add(self::chart_section($c, $dash['reports'][$report]['charts'][$c['key']] ?? null));
        }
        try {
            foreach (self::page_charts($report, $f, $view) as [$title, $type, $data, $opts]) {
                $add(self::chart_table($title, $type, $data, $opts));
            }
        } catch (\Throwable $e) {
            debugging('BI export page charts: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        $table = self::level_table($report, $f, $view);
        if ($table) {
            $snap['scope'] = $table['title'];
            $snap['sections'][] = $table;
        }
        return $snap;
    }

    /**
     * Human readable applied filters.
     *
     * @param filters $f
     * @return array [[label, value]]
     */
    public static function filter_rows(filters $f): array {
        global $DB;
        $range = $f->range === 'custom' && $f->from && $f->to ? $f->from . ' – ' . $f->to : get_string('range_' . $f->range, self::C);
        $rows = [[get_string('filter_range', self::C), $range]];
        foreach (['department', 'designation', 'branch'] as $k) {
            $rows[] = [get_string('lp_col_' . ($k === 'branch' ? 'branch' : $k), self::C),
                $f->$k !== '' ? self::plain($f->$k) : get_string('filter_all_' . $k, self::C)];
        }
        $manager = get_string('filter_all_manager', self::C);
        if ($f->manager !== '') {
            $list = profile::managers();
            $manager = self::plain($list[$f->manager] ?? $f->manager);
        }
        $rows[] = [get_string('lp_col_manager', self::C), $manager];
        $comp = get_string('filter_all_competency', self::C);
        if ($f->competency && source::has_table('local_skillgap_comp')) {
            $n = $DB->get_field('local_skillgap_comp', 'name', ['id' => $f->competency]);
            $comp = $n !== false ? self::plain($n) : $comp;
        }
        $rows[] = [get_string('rm_competency', self::C), $comp];
        return $rows;
    }

    /**
     * Chart data of a dashboard card as a table.
     *
     * @param array $c chart definition (catalog)
     * @param array|null $d chart data
     * @return array|null section
     */
    protected static function chart_section(array $c, ?array $d): ?array {
        if ($d === null) {
            return null;
        }
        $title = !empty($c['title']) ? get_string($c['title'], self::C) : get_string('rm_chart_' . $c['type'], self::C);
        return self::chart_table($title, $c['type'], $d, $c['opts'] ?? []);
    }

    /**
     * A chart with its data as a table.
     *
     * @param string $title
     * @param string $type chart type (as drawn by the page)
     * @param array $d chart data
     * @param array $opts chart options
     * @return array|null section
     */
    protected static function chart_table(string $title, string $type, array $d, array $opts = []): ?array {
        $c = ['type' => $type, 'opts' => $opts];
        $rows = [];
        $heads = [get_string('rm_label', self::C), get_string('rm_value', self::C)];
        $num = [false, true];
        if (isset($d['stages'])) {
            foreach ($d['stages'] as $s) {
                $rows[] = [self::plain($s['label']), self::fmt($s['value'])];
            }
        } else if (isset($d['items'])) {
            foreach ($d['items'] as $s) {
                $rows[] = [self::plain($s['label']), self::fmt($s['value'])];
            }
        } else if (isset($d['labels'], $d['values'])) {
            $heads = [get_string('rm_period', self::C), get_string('rm_value', self::C)];
            foreach ($d['labels'] as $i => $l) {
                $rows[] = [self::plain($l), self::fmt($d['values'][$i] ?? null) .
                    (!empty($d['max']) && ($d['values'][$i] ?? null) !== null ? '%' : '')];
            }
        } else if (isset($d['categories'], $d['series'])) {
            $heads = [get_string('rm_label', self::C)];
            $num = [false];
            foreach ($d['series'] as $s) {
                $heads[] = self::plain($s['label'] ?? '');
                $num[] = true;
            }
            foreach ($d['categories'] as $i => $cat) {
                $r = [self::plain($cat)];
                foreach ($d['series'] as $s) {
                    $r[] = self::fmt($s['values'][$i] ?? null);
                }
                $rows[] = $r;
            }
        } else if ($type === 'prepost' && isset($d['rows'])) {
            $heads = [get_string('an_outcome_pp_employee', self::C), get_string('rm_kpi', self::C),
                get_string('an_outcome_pp_pre', self::C), get_string('an_outcome_pp_post', self::C),
                get_string('an_outcome_pp_change', self::C)];
            $num = [false, false, true, true, true];
            foreach ($d['rows'] as $r) {
                $sub = explode(' · ', (string)($r['sub'] ?? ''));
                $rows[] = [self::plain($r['name']), self::plain(count($sub) > 1 ? end($sub) : ($r['sub'] ?? '')),
                    self::plain($r['pre']), self::plain($r['post']),
                    ($r['change'] > 0 ? '+' : '') . number_format((float)$r['change'], 1) . '%'];
            }
        } else if (isset($d['rows']) && is_array($d['rows'])) {
            // Zone (bullet) chart: value against the zones, plus the row's counts.
            $scale = !empty($opts['scale']) ? (float)$opts['scale'] : 0;
            $low = (float)($opts['low'] ?? 40);
            $goal = (float)($opts['goal'] ?? 70);
            $heads = [get_string('rm_label', self::C), self::plain($opts['pctlabel'] ?? get_string('rm_value', self::C)),
                get_string('rm_zone', self::C)];
            $num = [false, true, false];
            $metalabels = [];
            foreach ($d['rows'] as $r) {
                foreach ($r['meta'] ?? [] as $m) {
                    $metalabels[(string)$m['label']] = true;
                }
            }
            foreach (array_keys($metalabels) as $ml) {
                $heads[] = self::plain($ml);
                $num[] = true;
            }
            foreach ($d['rows'] as $r) {
                $v = $r['value'] ?? null;
                $line = [self::plain($r['label'])];
                if ($v === null || $v === '') {
                    $line[] = '—';
                    $line[] = '—';
                } else {
                    $v = (float)$v;
                    $line[] = $scale ? number_format($v * $scale / 100, (int)($opts['decimals'] ?? 1)) . ($opts['suffix'] ?? '') :
                        self::fmt(round($v, 1)) . '%';
                    $line[] = get_string($v < $low ? 'chart_alarming' : ($v < $goal ? 'chart_moderate' : 'chart_ontarget'), self::C);
                }
                $meta = [];
                foreach ($r['meta'] ?? [] as $m) {
                    $meta[(string)$m['label']] = self::fmt($m['value']);
                }
                foreach (array_keys($metalabels) as $ml) {
                    $line[] = $meta[$ml] ?? '—';
                }
                $rows[] = $line;
            }
        } else if (isset($d[0]) && is_array($d[0])) {
            if (array_key_exists('rank', $d[0])) {
                $heads = ['#', get_string('rm_competency', self::C), get_string('rm_avgscore', self::C),
                    get_string('rm_weakusers', self::C)];
                $num = [true, false, true, true];
                foreach ($d as $s) {
                    $rows[] = [(string)$s['rank'], self::plain($s['name']), self::fmt($s['avg']) . '%', self::fmt($s['users'])];
                }
            } else {
                foreach ($d as $s) {
                    $rows[] = [self::plain($s['label'] ?? $s['name'] ?? ''), self::fmt($s['value'] ?? null)];
                }
            }
        }
        $sec = ['title' => self::plain($title), 'heads' => $heads, 'rows' => $rows, 'num' => $num,
            'chart' => ['type' => $c['type'], 'data' => $d, 'opts' => $c['opts']]];
        // Time series (months...): periods across, one row per measure, so the data stays compact under the chart.
        if ((isset($d['labels']) || (isset($d['categories']) && in_array($type, ['vbar', 'line'], true))) && count($rows) > 4) {
            $t = ['title' => $sec['title'], 'heads' => [$heads[0]], 'rows' => [], 'num' => [false], 'chart' => $sec['chart'],
                'across' => true];
            foreach ($rows as $r) {
                $t['heads'][] = $r[0];
                $t['num'][] = true;
            }
            for ($k = 1; $k < count($heads); $k++) {
                $line = [$heads[$k]];
                foreach ($rows as $r) {
                    $line[] = $r[$k] ?? '';
                }
                $t['rows'][] = $line;
            }
            if (count($heads) === 2 && isset($d['labels'])) {
                $t['rows'][0][0] = get_string('rm_value', self::C);
            }
            return $t;
        }
        return $sec;
    }

    /**
     * Charts of the report page for the level being viewed (overview charts, then the level's zone chart / charts),
     * as the page draws them.
     *
     * @param string $report
     * @param filters $f
     * @param array $view
     * @return array [[title, type, data, opts]]
     */
    protected static function page_charts(string $report, filters $f, array $view): array {
        $s = function($k, $a = null) {
            return get_string($k, self::C, $a);
        };
        $out = [];
        if (isset(analysis::PROVIDERS[$report])) {
            $p = analysis::create($report, $f);
            foreach ($p->overview()['charts'] ?? [] as $c) {
                if (!empty($c['chart']) && is_array($c['data'] ?? null)) {
                    $data = $c['data'];
                    if (!empty($c['picker']) && isset($data['rows'])) {
                        $data['rows'] = array_slice($data['rows'], 0, (int)($c['picker']['top'] ?? 10));
                    }
                    $out[] = [(string)$c['title'], $c['chart'], $data, $c['opts'] ?? []];
                }
            }
            foreach ($p->level($view['path'])['blocks'] ?? [] as $b) {
                if (($b['type'] ?? '') === 'chart' && !empty($b['chart']) && is_array($b['data'] ?? null)) {
                    $data = $b['data'];
                    if (!empty($b['picker']) && isset($data['rows'])) {
                        // As on the page: the top N items (the page's picker default).
                        $data['rows'] = array_slice($data['rows'], 0, (int)($b['picker']['top'] ?? 10));
                    }
                    $out[] = [(string)$b['title'], $b['chart'], $data, $b['opts'] ?? []];
                } else if (($b['type'] ?? '') === 'prepost' && !empty($b['rows'])) {
                    $out[] = [(string)$b['title'], 'prepost', ['rows' => $b['rows']], []];
                }
            }
            return $out;
        }
        $level = $view['level'];
        switch ($report) {
            case 'learning':
                $page = new learning($f);
                $c = $page->overview()['charts'];
                $out[] = [$s('lp_chart_status'), 'donut', $c['status'], ['center' => $c['status']['center'] ?? '',
                    'centerlabel' => $c['status']['centerlabel'] ?? '']];
                $out[] = [$s('lp_chart_funnel'), 'funnel', $c['funnel'], []];
                $out[] = [$s('lp_chart_completiontrend'), 'line', $c['completiontrend'], []];
                $out[] = [$s('lp_chart_overduetrend'), 'line', $c['overduetrend'], []];
                $meta = [['lp_col_users', 'users'], ['lp_col_courses', 'courses']];
                $pctlabel = $s('lp_col_pct');
                $value = 'pct';
                break;
            case 'learningpaths':
                $page = new lppage($f);
                $c = $page->overview()['charts'];
                $out[] = [$s('lpa_chart_funnel'), 'funnel', $c['funnel'], []];
                $out[] = [$s('lpa_chart_bypath'), 'hbar', $c['bypath'], []];
                $meta = [['lp_col_users', 'users'], ['lpa_col_paths', 'paths']];
                $pctlabel = $s('lpa_col_pct');
                $value = 'pct';
                break;
            case 'skillgap':
                $page = new sgpage($f);
                $c = $page->overview()['charts'];
                $out[] = [$s('sga_chart_topweak'), 'hbar', $c['topweak'], []];
                $meta = [['sga_col_competencies', 'competencies'], ['sga_col_usersassessed', 'usersassessed']];
                $pctlabel = $s('sga_col_avg');
                $value = 'avg';
                break;
            case 'sessions':
                $page = new sessionreport($f, $view['stype'], $view['tkind']);
                $c = $page->overview()['charts'];
                $out[] = [$s('ts_chart_mix'), 'donut', $c['mix'], []];
                $out[] = [$s('ts_chart_attendancetrend'), 'line', $c['attendancetrend'], ['suffix' => '%']];
                $out[] = [$s('ts_chart_hourstrend'), 'vbar', $c['hourstrend'], ['nolegend' => true]];
                $meta = [['lp_col_users', 'users'], ['ts_col_sessions', 'sessions']];
                $pctlabel = $s('ts_col_pct');
                $value = 'pct';
                break;
            default:
                return $out;
        }
        // The level's zone chart (completion / average against the 40 % and 70 % zones).
        $rows = array_map(function($r) {
            return (array)$r;
        }, $page->level($level, $view['dept'], $view['desig']));
        if ($level === 'designation') {
            usort($rows, function($a, $b) {
                return ($b['enrolled'] ?? 0) <=> ($a['enrolled'] ?? 0);
            });
            $rows = array_slice($rows, 0, 15);
        }
        $brows = [];
        foreach ($rows as $r) {
            $row = ['label' => self::keyname((string)$r['name']), 'value' => $r[$value] ?? null, 'meta' => []];
            if ($level !== 'designation') {
                foreach ($meta as [$k, $f2]) {
                    $row['meta'][] = ['label' => $s($k), 'value' => $r[$f2] ?? 0];
                }
            }
            $brows[] = $row;
        }
        if ($brows) {
            $scope = $level === 'org' ? $s(['learning' => 'lp_bydept', 'learningpaths' => 'lpa_bydept', 'skillgap' => 'sga_bydept',
                'sessions' => 'ts_bydept'][$report]) : ($level === 'department' ? $s('lp_bydesig', self::keyname($view['dept'])) :
                $s('lp_byusers', self::keyname($view['dept']) . ' · ' . self::keyname($view['desig'])));
            $out[] = [$s('lp_overview', self::plain($scope)), 'bullet', ['rows' => $brows],
                ['low' => 40, 'goal' => 70, 'pctlabel' => $pctlabel]];
        }
        return $out;
    }

    /**
     * Chart images of a snapshot (drawn once and reused by the PDF, the Excel file and the e-mail).
     *
     * @param array $snap
     * @return array section index => ['png' => binary, 'w' => px, 'h' => px]
     */
    public static function images(array &$snap): array {
        if (!isset($snap['images'])) {
            $snap['images'] = [];
            foreach ($snap['sections'] as $i => $sec) {
                if (!empty($sec['chart'])) {
                    $img = chartimage::render($sec['chart']['type'], $sec['chart']['data'], $sec['chart']['opts'] ?? []);
                    if ($img) {
                        $snap['images'][$i] = $img;
                    }
                }
            }
        }
        return $snap['images'];
    }

    /**
     * Table of the level being viewed.
     *
     * @param string $report
     * @param filters $f
     * @param array $view
     * @return array|null section
     */
    protected static function level_table(string $report, filters $f, array $view): ?array {
        if (isset(analysis::PROVIDERS[$report])) {
            $lv = analysis::create($report, $f)->level($view['path']);
            $t = $lv['table'] ?? null;
            if (!$t) {
                return null;
            }
            $cols = array_values(array_filter($t['columns'], function($c) {
                return ($c['type'] ?? '') !== 'action';
            }));
            $rows = [];
            foreach ($t['rows'] as $r) {
                $rows[] = array_map(function($c) use ($r) {
                    return self::cell($c, $r);
                }, $cols);
            }
            return ['title' => self::plain($t['title']), 'heads' => array_map(function($c) {
                return self::plain($c['label']);
            }, $cols), 'rows' => $rows, 'num' => array_map(function($c) {
                return !in_array($c['type'] ?? 'num', ['name', 'text', 'badge'], true);
            }, $cols)];
        }
        $level = $view['level'];
        $dept = $view['dept'];
        $desig = $view['desig'];
        switch ($report) {
            case 'learning':
                $rows = (new learning($f))->level($level, $dept, $desig);
                $bydept = 'lp_bydept';
                break;
            case 'learningpaths':
                $rows = (new lppage($f))->level($level, $dept, $desig);
                $bydept = 'lpa_bydept';
                break;
            case 'skillgap':
                $rows = (new sgpage($f))->level($level, $dept, $desig);
                $bydept = 'sga_bydept';
                break;
            case 'sessions':
                $rows = (new sessionreport($f, $view['stype'], $view['tkind']))->level($level, $dept, $desig);
                $bydept = 'ts_bydept';
                break;
            default:
                return null;
        }
        if ($level === 'org') {
            $title = get_string($bydept, self::C);
        } else if ($level === 'department') {
            $title = get_string('lp_bydesig', self::C, self::keyname($dept));
        } else {
            $title = get_string('lp_byusers', self::C, self::keyname($dept) . ' · ' . self::keyname($desig));
        }
        $cols = self::page_columns($report, $level);
        $out = [];
        foreach ($rows as $r) {
            $r = (array)$r;
            $line = [];
            foreach ($cols as [$k, $label, $text]) {
                $v = $r[$k] ?? null;
                if ($k === 'name') {
                    $v = self::keyname((string)$v);
                }
                if ($text) {
                    $line[] = $v === null || $v === '' ? '—' : self::plain($v);
                } else if (in_array($k, ['pct', 'avg'], true) && is_numeric($v)) {
                    $line[] = self::fmt($v) . '%';
                } else {
                    $line[] = self::fmt($v);
                }
            }
            $out[] = $line;
        }
        return ['title' => self::plain($title), 'heads' => array_map(function($c) {
            return $c[1];
        }, $cols), 'rows' => $out, 'num' => array_map(function($c) {
            return !$c[2];
        }, $cols)];
    }

    /**
     * Columns of the Learning / Learning Path / Skill Gap / Sessions tables (same as the pages).
     *
     * @param string $report
     * @param string $level
     * @return array [[key, label, text]]
     */
    protected static function page_columns(string $report, string $level): array {
        $s = function($k) {
            return get_string($k, self::C);
        };
        $name = [['name', $s($level === 'org' ? 'lp_col_department' : 'lp_col_designation'), true]];
        $user = [['name', $s('lp_col_user'), true], ['email', $s('lp_col_email'), true], ['branch', $s('lp_col_branch'), true],
            ['manager', $s('lp_col_manager'), true]];
        $users = $level === 'designation';
        switch ($report) {
            case 'learning':
                return $users ? array_merge($user, [['enrolled', $s('lp_col_enrolled'), false],
                    ['completed', $s('lp_col_completed'), false], ['overdue', $s('lp_col_overdue'), false],
                    ['pct', $s('lp_col_pct'), false]]) :
                    array_merge($name, [['users', $s('lp_col_users'), false], ['courses', $s('lp_col_courses'), false],
                    ['enrolments', $s('lp_col_enrolments'), false], ['completed', $s('lp_col_completed'), false],
                    ['pct', $s('lp_col_pct'), false], ['overdueusers', $s('lp_col_overdueusers'), false]]);
            case 'learningpaths':
                $st = [['enrolled', $s('lpa_col_enrolled'), false], ['completed', $s('lpa_col_completed'), false],
                    ['inprogress', $s('lpa_col_inprogress'), false], ['notstarted', $s('lpa_col_notstarted'), false]];
                return $users ? array_merge($user, $st) : array_merge($name, [['users', $s('lp_col_users'), false],
                    ['paths', $s('lpa_col_paths'), false]], $st, [['pct', $s('lpa_col_pct'), false]]);
            case 'skillgap':
                return $users ? [['name', $s('lp_col_user'), true], ['designation', $s('lp_col_designation'), true],
                    ['assessed', $s('sga_col_assessed'), false], ['avg', $s('sga_col_avg'), false],
                    ['weak', $s('sga_col_weak'), false], ['competent', $s('sga_col_competent'), false],
                    ['improvement', $s('sga_col_improvement'), true]] :
                    array_merge($name, [['competencies', $s('sga_col_competencies'), false],
                    ['usersassessed', $s('sga_col_usersassessed'), false], ['assessed', $s('sga_col_assessed'), false],
                    ['assessments', $s('sga_col_assessments'), false], ['weak', $s('sga_col_weak'), false],
                    ['competent', $s('sga_col_competent'), false], ['needimprovement', $s('sga_col_needimprovement'), false]]);
            case 'sessions':
                return $users ? array_merge($user, [['enrolled', $s('ts_col_enrolled'), false],
                    ['attended', $s('ts_col_attended'), false], ['pct', $s('ts_col_pct'), false],
                    ['hours', $s('ts_col_hours_short'), false]]) :
                    array_merge($name, [['users', $s('lp_col_users'), false], ['sessions', $s('ts_col_sessions'), false],
                    ['enrolled', $s('ts_col_enrolled'), false], ['attended', $s('ts_col_attended'), false],
                    ['pct', $s('ts_col_pct'), false], ['hours', $s('ts_col_hours'), false]]);
        }
        return [];
    }

    /**
     * Text of one analysis table cell (same rules as the page).
     *
     * @param array $c column
     * @param array $r row
     * @return string
     */
    protected static function cell(array $c, array $r): string {
        $v = $r[$c['k']] ?? null;
        switch ($c['type'] ?? 'num') {
            case 'name':
                return self::plain($v);
            case 'text':
            case 'badge':
                return $v === null || $v === '' ? '—' : self::plain($v);
            case 'pct':
                return $v === null ? '—' : self::fmt(round((float)$v, 1)) . '%';
            case 'dec':
                return $v === null ? '—' : number_format((float)$v, $c['decimals'] ?? 1);
            case 'signed':
                return $v === null ? '—' : ($v > 0 ? '+' : '') . number_format((float)$v, 1) . ($c['suffix'] ?? '%');
            case 'disp':
                $d = $r[$c['k'] . '_d'] ?? '';
                return $d === '' || $d === null ? '—' : self::plain($d);
            default:
                return self::fmt($v);
        }
    }

    /**
     * Group / key name.
     *
     * @param string $k
     * @return string
     */
    protected static function keyname(string $k): string {
        return $k === self::NONE ? get_string('notset', self::C) : $k;
    }

    /**
     * Plain text.
     *
     * @param mixed $v
     * @return string
     */
    protected static function plain($v): string {
        if ($v === null) {
            return '';
        }
        if (is_array($v)) {
            $v = $v['t'] ?? $v['display'] ?? '';
        }
        return trim(html_entity_decode(strip_tags((string)$v), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Number display.
     *
     * @param mixed $v
     * @return string
     */
    protected static function fmt($v): string {
        if ($v === null || $v === '') {
            return '—';
        }
        if (!is_numeric($v)) {
            return self::plain($v);
        }
        $f = (float)$v;
        return floor($f) == $f ? number_format($f) : number_format($f, 1);
    }

    /**
     * Trend display.
     *
     * @param float|null $t
     * @return string
     */
    protected static function trend($t): string {
        return $t === null ? '' : ($t > 0 ? '+' : '') . $t . '%';
    }

    /**
     * File name (without extension).
     *
     * @param array $snap
     * @return string
     */
    public static function filename(array $snap): string {
        $base = clean_filename(preg_replace('/[^\p{L}\p{N}]+/u', '-', \core_text::strtolower($snap['title'])));
        return trim($base, '-') . '-' . userdate($snap['generated'], '%Y%m%d-%H%M', 99, false);
    }

    /**
     * CSV content (UTF-8 with BOM so Excel reads it).
     *
     * @param array $snap
     * @return string
     */
    public static function csv(array $snap): string {
        $lines = [];
        $lines[] = [$snap['title']];
        if ($snap['scope'] !== '' && $snap['scope'] !== $snap['title']) {
            $lines[] = [$snap['scope']];
        }
        $lines[] = [get_string('rm_generated', self::C), userdate($snap['generated'], get_string('strftimedatetime', 'langconfig'))];
        $lines[] = [];
        $lines[] = [get_string('rm_appliedfilters', self::C)];
        foreach ($snap['filters'] as $r) {
            $lines[] = $r;
        }
        if ($snap['stats']) {
            $lines[] = [];
            $lines[] = [get_string('rm_summary', self::C)];
            foreach ($snap['stats'] as $r) {
                $lines[] = array_values(array_filter($r, function($x) {
                    return $x !== '';
                }));
            }
        }
        foreach ($snap['sections'] as $sec) {
            $lines[] = [];
            $lines[] = [$sec['title']];
            $lines[] = $sec['heads'];
            foreach ($sec['rows'] as $r) {
                $lines[] = $r;
            }
            if (!$sec['rows']) {
                $lines[] = [get_string('nodata', self::C)];
            }
        }
        $out = "\xEF\xBB\xBF";
        foreach ($lines as $l) {
            $out .= implode(',', array_map(function($v) {
                $v = (string)$v;
                // Neutralise spreadsheet formulas.
                if ($v !== '' && strpos('=+-@', $v[0]) !== false && !is_numeric($v) && !preg_match('/^[+-][\d.,]+%?$/', $v)) {
                    $v = "'" . $v;
                }
                return preg_match('/[",\r\n]/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v;
            }, $l)) . "\r\n";
        }
        return $out;
    }

    /**
     * Excel workbook (.xlsx): title, applied filters, summary, then each chart (as on the dashboard) above its data,
     * and the table of the level on screen.
     *
     * @param array $snap
     * @return string binary
     */
    public static function xlsx(array $snap): string {
        self::spreadsheet_lib();
        self::images($snap);
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $book->getProperties()->setCreator(get_string('pluginname', self::C))->setTitle($snap['title']);
        $ws = $book->getActiveSheet();
        $ws->setTitle(\core_text::substr(preg_replace('/[\\\/?*\[\]:]/', ' ', $snap['title']), 0, 31) ?: 'Report');
        $ws->setShowGridlines(false);
        $navy = '033252';
        $maxcols = 4;
        foreach ($snap['sections'] as $sec) {
            $maxcols = max($maxcols, count($sec['heads']));
        }
        $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($maxcols);
        $cell = function(int $col, int $row): string {
            return \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col) . $row;
        };
        $put = function(int $col, int $row, $v) use ($ws, $cell) {
            $v = (string)$v;
            $plain = str_replace([',', '%'], '', $v);
            if ($v !== '' && is_numeric($plain) && !preg_match('/^0\d/', $plain)) {
                $ws->setCellValue($cell($col, $row), (float)$plain);
                if (substr($v, -1) === '%') {
                    $ws->setCellValue($cell($col, $row), (float)$plain / 100);
                    $ws->getStyle($cell($col, $row))->getNumberFormat()->setFormatCode('0.0%');
                } else {
                    $ws->getStyle($cell($col, $row))->getNumberFormat()->setFormatCode(
                        floor((float)$plain) == (float)$plain ? '#,##0' : '#,##0.0');
                }
            } else {
                $ws->setCellValueExplicit($cell($col, $row), $v, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
        };
        // Title band.
        $ws->mergeCells("A1:{$last}1");
        $ws->setCellValue('A1', $snap['title']);
        $ws->getStyle("A1:{$last}1")->applyFromArray(['font' => ['bold' => true, 'size' => 18, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => $navy]],
            'alignment' => ['vertical' => 'center', 'indent' => 1]]);
        $ws->getRowDimension(1)->setRowHeight(34);
        $ws->mergeCells("A2:{$last}2");
        $ws->setCellValue('A2', trim(($snap['scope'] !== $snap['title'] ? $snap['scope'] . '   ·   ' : '') .
            get_string('rm_generated', self::C) . ': ' . userdate($snap['generated'], get_string('strftimedatetime', 'langconfig'))));
        $ws->getStyle("A2:{$last}2")->applyFromArray(['font' => ['color' => ['rgb' => 'D6E2EC']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => $navy]], 'alignment' => ['indent' => 1]]);
        $ws->getStyle("A3:{$last}3")->getFill()->setFillType('solid')->getStartColor()->setRGB('EB980D');
        $ws->getRowDimension(3)->setRowHeight(4);
        $row = 5;
        $heading = function(string $t) use (&$row, $ws, $navy) {
            $ws->setCellValue('A' . $row, $t);
            $ws->getStyle('A' . $row)->getFont()->setBold(true)->setSize(12)->getColor()->setRGB($navy);
            $row++;
        };
        $heading(get_string('rm_appliedfilters', self::C));
        foreach ($snap['filters'] as [$l, $v]) {
            $ws->setCellValue('A' . $row, $l);
            $ws->setCellValueExplicit('B' . $row, (string)$v, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $ws->getStyle('A' . $row)->getFont()->getColor()->setRGB('5B7285');
            $ws->getStyle('B' . $row)->getFont()->setBold(true);
            $row++;
        }
        if ($snap['stats']) {
            $row++;
            $heading(get_string('rm_summary', self::C));
            foreach ($snap['stats'] as [$l, $v, $t]) {
                $ws->setCellValue('A' . $row, $l);
                $put(2, $row, $v);
                $ws->getStyle('B' . $row)->getFont()->setBold(true)->setSize(12)->getColor()->setRGB($navy);
                $ws->getStyle('B' . $row)->getAlignment()->setHorizontal('left');
                if ($t !== '') {
                    $ws->setCellValue('C' . $row, $t);
                    $ws->getStyle('C' . $row)->getFont()->getColor()->setRGB(strpos($t, '-') === 0 ? 'D92D20' : '12965A');
                }
                $row++;
            }
        }
        $tmp = make_request_directory();
        foreach ($snap['sections'] as $si => $sec) {
            $row++;
            $heading($sec['title']);
            if (!empty($snap['images'][$si])) {
                $img = $snap['images'][$si];
                $file = $tmp . '/chart' . $si . '.png';
                file_put_contents($file, $img['png']);
                $d = new \PhpOffice\PhpSpreadsheet\Worksheet\Drawing();
                $d->setName($sec['title']);
                $d->setPath($file);
                $d->setCoordinates('A' . $row);
                $d->setOffsetX(4);
                $d->setOffsetY(4);
                $wpx = 640;
                $hpx = (int)round($wpx * $img['h'] / $img['w']);
                $d->setWidthAndHeight($wpx, $hpx);
                $d->setWorksheet($ws);
                $row += (int)ceil(($hpx + 10) / 20);
            }
            $c = 1;
            foreach ($sec['heads'] as $hd) {
                $ws->setCellValue($cell($c, $row), $hd);
                $c++;
            }
            $hr = 'A' . $row . ':' . \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(max(1, count($sec['heads']))) . $row;
            $ws->getStyle($hr)->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => $navy]]]);
            $first = ++$row;
            foreach ($sec['rows'] as $r) {
                foreach (array_values($r) as $ci => $v) {
                    $put($ci + 1, $row, $v === '—' ? '' : $v);
                }
                if (($row - $first) % 2) {
                    $ws->getStyle('A' . $row . ':' . \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(
                        max(1, count($sec['heads']))) . $row)->getFill()->setFillType('solid')->getStartColor()->setRGB('F7F9FB');
                }
                $ws->getStyle('A' . $row)->getFont()->setBold(true)->getColor()->setRGB($navy);
                $row++;
            }
            if (!$sec['rows']) {
                $ws->setCellValue('A' . $row, get_string('nodata', self::C));
                $row++;
            }
        }
        $ws->getColumnDimension('A')->setWidth(34);
        for ($c = 2; $c <= $maxcols; $c++) {
            $ws->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c))->setWidth(18);
        }
        $ws->freezePane('A4');
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book);
        $file = $tmp . '/report.xlsx';
        $writer->save($file);
        $book->disconnectWorksheets();
        return file_get_contents($file);
    }

    /**
     * Load PhpSpreadsheet the way this Moodle version ships it (autoloaded, bundled path, or through excellib).
     *
     * @throws \moodle_exception when the site has no spreadsheet library
     */
    public static function spreadsheet_lib(): void {
        global $CFG;
        if (class_exists('PhpOffice\\PhpSpreadsheet\\Spreadsheet')) {
            return;
        }
        foreach ([$CFG->libdir . '/phpspreadsheet/vendor/autoload.php', $CFG->libdir . '/phpspreadsheet/autoload.php'] as $file) {
            if (is_readable($file)) {
                require_once($file);
                if (class_exists('PhpOffice\\PhpSpreadsheet\\Spreadsheet')) {
                    return;
                }
            }
        }
        if (is_readable($CFG->libdir . '/excellib.class.php')) {
            require_once($CFG->libdir . '/excellib.class.php');
        }
        if (!class_exists('PhpOffice\\PhpSpreadsheet\\Spreadsheet')) {
            throw new \moodle_exception('rm_noexcel', self::C);
        }
    }

    /**
     * File content in a format.
     *
     * @param array $snap
     * @param string $format pdf|xlsx|csv
     * @return string
     */
    public static function content(array &$snap, string $format): string {
        switch ($format) {
            case 'csv':
                return self::csv($snap);
            case 'xlsx':
                return self::xlsx($snap);
            default:
                return self::pdf($snap);
        }
    }

    /**
     * Mime type of a format.
     *
     * @param string $format
     * @return string
     */
    public static function mimetype(string $format): string {
        return ['csv' => 'text/csv; charset=utf-8', 'pdf' => 'application/pdf',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'][$format] ?? 'application/octet-stream';
    }

    /**
     * PDF content.
     *
     * @param array $snap
     * @return string
     */
    public static function pdf(array $snap): string {
        self::images($snap);
        $maxcols = 2;
        foreach ($snap['sections'] as $sec) {
            if (empty($sec['across'])) {
                $maxcols = max($maxcols, count($sec['heads']));
            }
        }
        $pdf = new report_pdf($maxcols > 6 ? 'L' : 'P', 'mm', 'A4');
        $pdf->footertext = get_string('rm_pdffooter', self::C, format_string(get_site()->fullname));
        $pdf->SetCreator(get_string('pluginname', self::C));
        $pdf->SetAuthor(format_string(get_site()->fullname));
        $pdf->SetTitle($snap['title']);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->SetMargins(12, 12, 12);
        $pdf->SetAutoPageBreak(true, 16);
        $pdf->SetFont(report_pdf::font(), '', 9);
        $pdf->AddPage();
        $pdf->writeHTML(self::pdf_html($snap), true, false, true, false, '');
        return $pdf->Output('', 'S');
    }

    /**
     * HTML body of the PDF (TCPDF subset).
     *
     * @param array $snap
     * @return string
     */
    protected static function pdf_html(array $snap): string {
        $e = function($s) {
            return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        };
        $navy = '#033252';
        $accent = '#eb980d';
        $gap = function(float $pt) {
            return '<div style="font-size:' . $pt . 'pt;line-height:1;">&nbsp;</div>';
        };
        $h = '<table width="100%" cellpadding="10" style="background-color:' . $navy . ';color:#ffffff;"><tr><td width="66%">' .
            '<span style="font-size:8px;color:#f6c76e;letter-spacing:1px;">' . $e(\core_text::strtoupper(
                get_string('pluginname', self::C))) . '</span><br>' .
            '<span style="font-size:17px;font-weight:bold;">' . $e($snap['title']) . '</span>' .
            ($snap['scope'] !== '' && $snap['scope'] !== $snap['title'] ?
                '<br><span style="font-size:10px;color:#d6e2ec;">' . $e($snap['scope']) . '</span>' : '') .
            '</td><td align="right" width="34%" style="font-size:8.5px;color:#d6e2ec;">' .
            $e(get_string('rm_generated', self::C)) . '<br><span style="font-size:10px;color:#ffffff;font-weight:bold;">' .
            $e(userdate($snap['generated'], get_string('strftimedatetime', 'langconfig'))) . '</span></td></tr></table>' .
            '<table cellpadding="0"><tr><td style="background-color:' . $accent . ';font-size:2px;">&nbsp;</td></tr></table>';
        // Applied filters.
        $h .= $gap(6) . '<div style="font-size:10px;font-weight:bold;color:' . $navy . ';">' .
            $e(get_string('rm_appliedfilters', self::C)) . '</div>';
        $cells = '';
        foreach ($snap['filters'] as $i => [$l, $v]) {
            $cells .= '<td width="16.66%" style="background-color:#f3f6f9;border:0.5px solid #e3e9ef;">' .
                '<span style="font-size:7px;color:#5b7285;">' . $e(\core_text::strtoupper($l)) . '</span><br>' .
                '<span style="font-size:9px;font-weight:bold;color:#0f2537;">' . $e($v) . '</span></td>';
        }
        $h .= '<table cellpadding="5" cellspacing="3"><tr>' . $cells . '</tr></table>';
        // Summary tiles (4 per row).
        if ($snap['stats']) {
            $h .= $gap(4) . '<div style="font-size:10px;font-weight:bold;color:' . $navy . ';">' .
                $e(get_string('rm_summary', self::C)) . '</div><table cellpadding="7" cellspacing="4">';
            foreach (array_chunk($snap['stats'], 4) as $chunk) {
                $h .= '<tr>';
                foreach ($chunk as [$l, $v, $t]) {
                    $tone = $t === '' ? '' : (strpos($t, '-') === 0 ? '#d92d20' : '#12965a');
                    $h .= '<td width="25%" style="border:0.5px solid #e3e9ef;border-left:2px solid ' . $accent . ';">' .
                        '<span style="font-size:7.5px;color:#5b7285;">' . $e(\core_text::strtoupper($l)) . '</span><br>' .
                        '<span style="font-size:15px;font-weight:bold;color:' . $navy . ';">' . $e($v) . '</span>' .
                        ($t !== '' ? ' <span style="font-size:8px;color:' . $tone . ';">' . $e($t) . '</span>' : '') . '</td>';
                }
                for ($i = count($chunk); $i < 4; $i++) {
                    $h .= '<td width="25%"></td>';
                }
                $h .= '</tr>';
            }
            $h .= '</table>';
        }
        // Charts (with their data) and tables.
        foreach ($snap['sections'] as $si => $sec) {
            $n = max(1, count($sec['heads']));
            $first = !empty($sec['across']) ? 12 : ($n > 7 ? 15 : ($n > 2 ? 22 : 62));
            $tw = $n === 2 ? '62%' : '100%';
            $rest = $n > 1 ? (100 - $first) / ($n - 1) : 100;
            $w = function($i) use ($first, $rest) {
                return round($i === 0 ? $first : $rest, 2) . '%';
            };
            $h .= $gap(8);
            if (!empty($snap['images'][$si])) {
                // Title and chart stay on the same page.
                $img = $snap['images'][$si];
                $h .= '<table cellpadding="0" nobr="true"><tr><td style="font-size:11px;font-weight:bold;color:' . $navy . ';">' .
                    $e($sec['title']) . '</td></tr><tr><td style="font-size:4px;">&nbsp;</td></tr><tr><td align="center">' .
                    '<img src="@' . base64_encode($img['png']) . '" width="' . self::PDFCHARTW . '" height="' .
                    round(self::PDFCHARTW * $img['h'] / $img['w']) . '"></td></tr></table>' . $gap(4);
            } else {
                $h .= '<div style="font-size:11px;font-weight:bold;color:' . $navy . ';">' . $e($sec['title']) . '</div>' . $gap(3);
            }
            $h .= '<table width="' . $tw . '" cellpadding="5" style="border:0.5px solid #e3e9ef;"><thead>' .
                '<tr style="background-color:' . $navy . ';color:#ffffff;">';
            foreach ($sec['heads'] as $i => $hd) {
                $h .= '<th width="' . $w($i) . '" align="' . (!empty($sec['num'][$i]) ? 'center' : 'left') .
                    '" style="font-size:8px;font-weight:bold;">' . $e($hd) . '</th>';
            }
            $h .= '</tr></thead><tbody>';
            foreach ($sec['rows'] as $ri => $r) {
                $h .= '<tr style="background-color:' . ($ri % 2 ? '#f7f9fb' : '#ffffff') . ';" nobr="true">';
                foreach (array_values($r) as $i => $v) {
                    $h .= '<td width="' . $w($i) . '" align="' . (!empty($sec['num'][$i]) ? 'center' : 'left') .
                        '" style="font-size:8.5px;border-bottom:0.5px solid #e3e9ef;' . ($i === 0 ? 'font-weight:bold;color:#033252;' : '') .
                        '">' . $e($v) . '</td>';
                }
                $h .= '</tr>';
            }
            if (!$sec['rows']) {
                $h .= '<tr><td colspan="' . $n . '" align="center" style="color:#5b7285;">' . $e(get_string('nodata', self::C)) .
                    '</td></tr>';
            }
            $h .= '</tbody></table>';
        }
        return $h;
    }
}
