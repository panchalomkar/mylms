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
 * Learning & Performance Intelligence: LMS learning performance next to external business performance (KPIs fed by
 * API or CSV into local_bi_kpi_value) before and after training. Department -> Designation -> User + outcome popup.
 *
 *  - Enrolled: learners with a course assignment in the period (or enrolled in a KPI-mapped course). Trained: learners
 *    who completed every LMS course mapped to the KPIs of their department + designation; without mapped courses,
 *    learners with a course completion in the period. The latest of those completions is "the training". Untrained =
 *    enrolled but not trained (popup: status, pending courses -> course progress -> activity progress).
 *  - With outcome data: trained learners with pre- and post-training values for a KPI; the rest are pending (popup
 *    shows which value is missing).
 *  - Pre-training value of a KPI: average of the N months before the training month; post-training: average of the
 *    N months after it (N = "KPI comparison months" setting). Change % = (post - pre) / |pre|, sign flipped for KPIs
 *    where lower is better. A learner's performance change = average change of their KPIs.
 *  - Learning score: weighted average of the learner's component scores (quiz, assignment, AI role play, SCORM,
 *    OJT, skill gap) with the weights of the "Learning score weights" setting; components without data are skipped.
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class outcomepage extends analysis {
    /** Learning score components => [lang key, source lang key]. */
    const COMPONENTS = ['assessment', 'assignment', 'roleplay', 'scorm', 'ojt', 'skillgap'];

    /** @var array|null memo */
    protected $data = null;

    /**
     * KPI cards.
     *
     * @return array
     */
    public static function kpidefs(): array {
        return ['trained' => 'graduation-cap', 'withdata' => 'database', 'change' => 'trending-up', 'positive' => 'users'];
    }

    /**
     * Header links.
     *
     * @return array
     */
    public static function headerlinks(): array {
        if (!has_capability('local/businessintelligence:managedata', \context_system::instance())) {
            return [];
        }
        return [
            ['url' => (new \moodle_url('/local/businessintelligence/performanceconfig.php', ['tab' => 'learning']))->out(false),
                'label' => self::s('pc_tab_learning'), 'icon' => 'settings'],
            ['url' => (new \moodle_url('/local/businessintelligence/performanceconfig.php', ['tab' => 'kpi']))->out(false),
                'label' => self::s('pc_tab_kpi'), 'icon' => 'upload'],
        ];
    }

    /**
     * Learning score weights from the setting ("assessment:40,assignment:20,...").
     *
     * @return array component => weight
     */
    public static function weights(): array {
        // Learning Performance Configuration (performanceconfig.php); 0 = component disabled.
        return kpiconfig::weights();
    }

    /**
     * Everything per learner (memoised).
     *
     * @return array uid => [enrolled, trained, course, courseid, ctime, scores => [comp => pct], score, kpis, change,
     *         outcome positive|negative|pending|nottrained]
     */
    public function data(): array {
        global $DB;
        if ($this->data !== null) {
            return $this->data;
        }
        $pop = $this->population();
        $out = [];
        // Enrolled (assignments in the period).
        $learning = new learning($this->f);
        foreach ($learning->rows() as [$uid]) {
            $out[$uid]['enrolled'] = true;
        }
        // Trained: latest completion in the period.
        $p = new params();
        $rs = $DB->get_recordset_sql("SELECT cc.id, cc.userid, cc.course, cc.timecompleted, c.fullname
                                        FROM {course_completions} cc
                                        JOIN {course} c ON c.id = cc.course
                                       WHERE cc.timecompleted >= " . $p->add(max(1, $this->ws)) . "
                                         AND cc.timecompleted <= " . $p->add($this->we) . "
                                    ORDER BY cc.timecompleted", $p->values);
        foreach ($rs as $r) {
            $uid = (int)$r->userid;
            if (!isset($pop[$uid])) {
                continue;
            }
            $out[$uid]['enrolled'] = true;
            $out[$uid]['trained'] = true;
            $out[$uid]['courseid'] = (int)$r->course;
            $out[$uid]['course'] = self::txt($r->fullname);
            $out[$uid]['ctime'] = (int)$r->timecompleted;
        }
        $rs->close();
        // KPI-mapped courses: a learner whose department + designation KPIs map LMS courses is trained only when every
        // mapped course is completed (by the end of the period); the last of those completions is "the training".
        $req = $this->required_courses($pop);
        if ($req) {
            [$done, $enr] = $this->req_status($req);
            $cnames = $this->coursenames(array_merge(...array_values($req)));
            foreach ($req as $uid => $cids) {
                $got = array_intersect_key($done[$uid] ?? [], array_flip($cids));
                if (!$got && empty($enr[$uid]) && empty($out[$uid]['enrolled'])) {
                    continue;
                }
                $out[$uid]['enrolled'] = true;
                $out[$uid]['req'] = $cids;
                if (count($got) === count($cids)) {
                    arsort($got);
                    $last = (int)array_key_first($got);
                    $out[$uid]['trained'] = true;
                    $out[$uid]['courseid'] = $last;
                    $out[$uid]['course'] = $cnames[$last] ?? '';
                    $out[$uid]['ctime'] = (int)reset($got);
                    $out[$uid]['courseids'] = array_map('intval', $cids);
                } else {
                    $out[$uid]['trained'] = false;
                    $out[$uid]['courseid'] = 0;
                    $out[$uid]['course'] = '';
                    $out[$uid]['ctime'] = 0;
                }
            }
        }
        $trained = array_keys(array_filter($out, function($u) {
            return !empty($u['trained']);
        }));

        // Learning score components.
        $scores = $this->component_scores($out, $trained);
        $weights = self::weights();
        // External KPIs: the KPIs configured for the learner's department + designation (External Business KPI
        // Configuration); learners of a group without configuration keep any KPI values they have.
        $kpis = kpiconfig::measurements($trained);
        $alldefs = [];
        foreach ($trained as $uid) {
            foreach (kpiconfig::defs($pop[$uid]->department ?? '', $pop[$uid]->designation ?? '') as $id => $def) {
                $alldefs[$id] = $def;
            }
        }
        $mapped = kpiconfig::mapped_completions($alldefs, $trained);
        foreach ($out as $uid => &$u) {
            $u += ['enrolled' => false, 'trained' => false, 'course' => '', 'courseid' => 0, 'ctime' => 0, 'req' => []];
            $u['scores'] = $scores[$uid] ?? [];
            $u['score'] = self::weighted($u['scores'], $weights);
            $u['kpis'] = [];
            $u['change'] = null;
            $u['outcome'] = $u['trained'] ? 'pending' : 'nottrained';
            if (!$u['trained']) {
                continue;
            }
            $defs = kpiconfig::defs($pop[$uid]->department ?? '', $pop[$uid]->designation ?? '');
            $changes = [];
            if ($defs) {
                foreach ($defs as $def) {
                    $m = $kpis[$uid][$def->name] ?? null;
                    $ttime = $mapped[$uid][(int)$def->id] ?? (int)$u['ctime'];
                    [$pre, $post, $pp, $po] = kpiconfig::prepost($m, $ttime);
                    $row = ['unit' => $def->unit, 'source' => $m['source'] ?? \core_text::strtoupper($def->datasource),
                        'direction' => $def->direction, 'pre' => $pre, 'post' => $post, 'target' => $def->target !== null ?
                        (float)$def->target : null, 'preperiods' => $pp, 'postperiods' => $po, 'ttime' => $ttime,
                        'change' => kpiconfig::change($pre, $post, $def->direction)];
                    $row['achievement'] = kpiconfig::achievement($post, $row['target'], $def->direction);
                    if ($row['change'] !== null) {
                        $changes[] = $row['change'];
                    }
                    $u['kpis'][$def->name] = $row;
                }
            } else {
                foreach ($kpis[$uid] ?? [] as $name => $m) {
                    [$pre, $post, $pp, $po] = kpiconfig::prepost($m, (int)$u['ctime']);
                    $row = ['unit' => $m['unit'], 'source' => $m['source'], 'direction' => $m['direction'], 'pre' => $pre,
                        'post' => $post, 'target' => null, 'achievement' => null, 'preperiods' => $pp, 'postperiods' => $po,
                        'ttime' => (int)$u['ctime'], 'change' => kpiconfig::change($pre, $post, $m['direction'])];
                    if ($row['change'] !== null) {
                        $changes[] = $row['change'];
                    }
                    $u['kpis'][$name] = $row;
                }
            }
            if ($changes) {
                $u['change'] = round(array_sum($changes) / count($changes), 1);
                $u['outcome'] = $u['change'] > 0 ? 'positive' : ($u['change'] < 0 ? 'negative' : 'neutral');
            }
        }
        unset($u);
        $this->data = $out;
        return $out;
    }

    /**
     * Overall learning score: weighted average of the enabled components that have a score.
     *
     * @param array $scores component => pct
     * @param array $weights component => weight
     * @return float|null
     */
    public static function weighted(array $scores, array $weights): ?float {
        $sum = $wsum = 0;
        foreach ($weights as $c => $w) {
            if ($w > 0 && isset($scores[$c])) {
                $sum += $w * $scores[$c];
                $wsum += $w;
            }
        }
        return $wsum ? round($sum / $wsum, 1) : null;
    }

    /**
     * Learning scores of learners outside a report (configuration preview): components of each learner's latest
     * course completion, weighted with the configured weights.
     *
     * @param filters $f
     * @param int[] $uids
     * @return array uid => score|null
     */
    public static function scores_for(filters $f, array $uids): array {
        global $DB;
        $out = [];
        if (!$uids) {
            return $out;
        }
        foreach (array_chunk(array_values($uids), 500) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk);
            foreach ($DB->get_records_sql("SELECT id, userid, course, timecompleted FROM {course_completions}
                                            WHERE timecompleted > 0 AND userid {$in} ORDER BY timecompleted", $params) as $r) {
                $out[(int)$r->userid] = ['courseid' => (int)$r->course, 'ctime' => (int)$r->timecompleted, 'trained' => true];
            }
        }
        $page = new self($f);
        $scores = $page->component_scores($out, array_keys($out));
        $weights = self::weights();
        $res = [];
        foreach ($uids as $uid) {
            $res[$uid] = isset($scores[$uid]) ? self::weighted($scores[$uid], $weights) : null;
        }
        return $res;
    }

    /**
     * Component scores (0-100) per trained learner.
     *
     * @param array $out
     * @param int[] $uids
     * @return array uid => [component => pct]
     */
    protected function component_scores(array $out, array $uids): array {
        global $DB;
        $res = [];
        if (!$uids) {
            return $res;
        }
        foreach (array_chunk($uids, 500) as $chunk) {
            // Gradebook: quiz / assign / scorm of the completed course.
            $p = new params();
            $in = $p->in($chunk);
            $rs = $DB->get_recordset_sql("SELECT gg.id, gg.userid, gi.courseid, gi.itemmodule,
                                                 gg.finalgrade, gg.rawgrademax, gg.rawgrademin
                                            FROM {grade_grades} gg
                                            JOIN {grade_items} gi ON gi.id = gg.itemid
                                           WHERE gi.itemtype = 'mod' AND gi.itemmodule IN ('quiz', 'assign', 'scorm')
                                             AND gg.finalgrade IS NOT NULL AND gg.userid {$in}", $p->values);
            $acc = [];
            foreach ($rs as $r) {
                $uid = (int)$r->userid;
                if (!in_array((int)$r->courseid, $out[$uid]['courseids'] ?? [$out[$uid]['courseid'] ?? 0], true)) {
                    continue;
                }
                $range = (float)$r->rawgrademax - (float)$r->rawgrademin;
                if ($range <= 0) {
                    continue;
                }
                $c = ['quiz' => 'assessment', 'assign' => 'assignment', 'scorm' => 'scorm'][$r->itemmodule];
                $acc[$uid][$c][] = ((float)$r->finalgrade - (float)$r->rawgrademin) * 100 / $range;
            }
            $rs->close();
            // AI role play of the course.
            if (source::has_table('airoleplay_session') && source::has_table('airoleplay')) {
                $p = new params();
                $in = $p->in($chunk);
                $rs = $DB->get_recordset_sql("SELECT s.id, s.userid, a.course, s.score_overall
                                                FROM {airoleplay_session} s
                                                JOIN {airoleplay} a ON a.id = s.airoleplay
                                               WHERE s.status = " . $p->add('completed') . "
                                                 AND s.score_overall IS NOT NULL AND s.userid {$in}", $p->values);
                foreach ($rs as $r) {
                    $uid = (int)$r->userid;
                    if (in_array((int)$r->course, $out[$uid]['courseids'] ?? [$out[$uid]['courseid'] ?? 0], true)) {
                        $acc[$uid]['roleplay'][] = (float)$r->score_overall;
                    }
                }
                $rs->close();
            }
            foreach ($acc as $uid => $comps) {
                foreach ($comps as $c => $vals) {
                    $res[$uid][$c] = round(array_sum($vals) / count($vals), 1);
                }
            }
        }
        foreach ((new ojtpage($this->f))->userpct($uids) as $uid => $v) {
            $res[$uid]['ojt'] = $v;
        }
        foreach ((new sgpage($this->f))->userpct($uids) as $uid => $v) {
            $res[$uid]['skillgap'] = $v;
        }
        return $res;
    }

    /**
     * External KPI values of learners.
     *
     * @param int[] $uids
     * @return array uid => kpi => [unit, source, direction, values => [period => value]]
     */
    protected function kpi_values(array $uids): array {
        global $DB;
        $out = [];
        if (!$uids || !source::has_table('local_bi_kpi_value')) {
            return $out;
        }
        foreach (array_chunk($uids, 500) as $chunk) {
            $p = new params();
            $in = $p->in($chunk);
            $rs = $DB->get_recordset_sql("SELECT id, userid, kpi, period, value, unit, direction, source
                                            FROM {local_bi_kpi_value} WHERE userid {$in} ORDER BY period, id", $p->values);
            foreach ($rs as $r) {
                $k = &$out[(int)$r->userid][$r->kpi];
                $k['unit'] = (string)$r->unit;
                $k['source'] = (string)$r->source;
                $k['direction'] = $r->direction === 'lower' ? 'lower' : 'higher';
                $k['values'][$r->period] = (float)$r->value;
                unset($k);
            }
            $rs->close();
        }
        return $out;
    }

    /**
     * Format a KPI value by its unit.
     *
     * @param float|null $v
     * @param string $unit
     * @return string
     */
    public static function fmtvalue(?float $v, string $unit): string {
        if ($v === null) {
            return '';
        }
        if (in_array($unit, kpiconfig::UNITS, true)) {
            return kpiconfig::fmt($v, $unit);
        }
        $u = \core_text::strtolower(trim($unit));
        if (in_array($u, ['₹', 'inr', 'rs', 'rupee', 'rupees', '₹ (inr)'], true)) {
            if (abs($v) >= 10000000) {
                return '₹' . round($v / 10000000, 1) . 'Cr';
            }
            if (abs($v) >= 100000) {
                return '₹' . round($v / 100000, 1) . 'L';
            }
            return '₹' . number_format($v);
        }
        if (in_array($u, ['%', 'percent', 'percentage'], true)) {
            return number_format($v, 1) . '%';
        }
        $dec = abs($v - round($v)) > 0.05 ? 1 : 0;
        return number_format($v, $dec) . (in_array($u, ['', 'count', 'number', 'nos'], true) ? '' : ' ' . $unit);
    }

    /**
     * Aggregate a set of learners.
     *
     * @param array $uids
     * @return array
     */
    protected function agg(array $uids): array {
        $d = $this->data();
        $a = ['enrolled' => 0, 'trained' => 0, 'untrained' => 0, 'withdata' => 0, 'pending' => 0, 'positive' => 0, 'ssum' => 0, 'sn' => 0,
            'csum' => 0, 'kpis' => []];
        foreach ($uids as $uid) {
            if (!isset($d[$uid])) {
                continue;
            }
            $u = $d[$uid];
            $a['enrolled'] += $u['enrolled'] ? 1 : 0;
            $a['trained'] += $u['trained'] ? 1 : 0;
            $a['untrained'] += ($u['enrolled'] && !$u['trained']) ? 1 : 0;
            if ($u['score'] !== null && $u['trained']) {
                $a['ssum'] += $u['score'];
                $a['sn']++;
            }
            foreach (array_keys($u['kpis']) as $k) {
                $a['kpis'][$k] = true;
            }
            if ($u['change'] !== null) {
                $a['withdata']++;
                $a['csum'] += $u['change'];
                $a['positive'] += $u['change'] > 0 ? 1 : 0;
            } else if ($u['trained']) {
                $a['pending']++;
            }
        }
        return [
            'enrolled' => $a['enrolled'], 'trained' => $a['trained'], 'untrained' => $a['untrained'], 'withdata' => $a['withdata'], 'pending' => $a['pending'],
            'score' => $a['sn'] ? round($a['ssum'] / $a['sn']) : null,
            'change' => $a['withdata'] ? round($a['csum'] / $a['withdata'], 1) : null,
            'positivepct' => $a['withdata'] ? round($a['positive'] * 100 / $a['withdata'], 1) : null,
            'positive' => $a['positive'], 'kpis' => array_keys($a['kpis']),
        ];
    }

    /**
     * KPIs and overview charts.
     *
     * @return array
     */
    public function overview(): array {
        $d = $this->data();
        $all = $this->agg(array_keys($d));
        $prev = null;
        if ($this->prev) {
            $o = new self($this->f);
            [$o->ws, $o->we] = $this->prev;
            $prev = $o->agg_all();
        }
        $kpis = [
            'trained' => $this->kpi($all['trained'], $prev ? $prev['trained'] : null, $this->spark('trained')),
            'withdata' => $this->kpi($all['withdata'], $prev ? $prev['withdata'] : null, $this->spark('withdata')),
            'change' => $this->kpi($all['change'] ?? 0, $prev ? $prev['change'] : null, $this->spark('change')),
            'positive' => $this->kpi($all['positivepct'] ?? 0, $prev ? $prev['positivepct'] : null, $this->spark('positivepct'),
                'pct'),
        ];
        $kpis['change']['display'] = $all['change'] === null ? '–' : (($all['change'] > 0 ? '+' : '') . self::p($all['change']));
        $kpis['positive']['display'] = self::p($all['positivepct']);

        $groups = [];
        foreach ($this->members() as $uid => $u) {
            $groups[self::gkey($u, 'department')][] = $uid;
        }
        $cats = $ls = $po = [];
        foreach ($groups as $g => $uids) {
            $a = $this->agg($uids);
            if (!$a['trained']) {
                continue;
            }
            $cats[] = self::keyname($g);
            $ls[] = $a['score'] ?? 0;
            $po[] = $a['positivepct'] ?? 0;
        }
        return [
            'kpis' => $kpis,
            'charts' => [
                ['title' => self::s('an_outcome_chart_scope'), 'info' => self::s('an_outcome_chart_scope_info'), 'chart' => 'funnel',
                    'height' => 290, 'data' => ['stages' => [
                        ['label' => self::s('an_outcome_f_enrolled'), 'value' => $all['enrolled']],
                        ['label' => self::s('an_outcome_f_trained'), 'value' => $all['trained']],
                        ['label' => self::s('an_outcome_f_data'), 'value' => $all['withdata']],
                        ['label' => self::s('an_outcome_f_positive'), 'value' => $all['positive']],
                    ], 'centered' => true]],
                ['title' => self::s('an_outcome_chart_lms'), 'info' => self::s('an_outcome_chart_lms_info'), 'chart' => 'vbar',
                    'height' => 290, 'data' => ['categories' => $cats, 'series' => [
                        ['label' => self::s('an_outcome_avgscore'), 'color' => 'chart1', 'values' => $ls],
                        ['label' => self::s('an_outcome_positivepct'), 'color' => 'chart2', 'values' => $po],
                    ]], 'opts' => ['rotate' => count($cats) > 6]],
            ],
            'refreshed' => userdate(time(), get_string('strftimedatetimeshort', 'core_langconfig')),
        ];
    }

    /**
     * Totals of the whole population.
     *
     * @return array
     */
    public function agg_all(): array {
        return $this->agg(array_keys($this->data()));
    }

    /**
     * Sparkline of a total per bucket (trained by bucket end; others from completions in the bucket).
     *
     * @param string $k
     * @return array
     */
    protected function spark(string $k): array {
        $d = $this->data();
        $out = [];
        foreach ($this->buckets as $b) {
            $uids = array_keys(array_filter($d, function($u) use ($b) {
                return $u['trained'] && $u['ctime'] >= $b['start'] && $u['ctime'] <= $b['end'];
            }));
            $a = $this->agg($uids);
            $out[] = $a[$k] ?? 0;
        }
        return $out;
    }

    /**
     * Drill-down: Department -> Designation -> User.
     *
     * @param array $path
     * @return array
     */
    public function level(array $path): array {
        $path = array_slice($path, 0, 2);
        $levels = [self::s('an_lvl_department'), self::s('an_lvl_designation'), self::s('an_lvl_user')];
        $info = $this->levelinfo($levels, $path, array_map([self::class, 'keyname'], $path));
        $bands = ['lms' => ['label' => self::s('an_outcome_band_lms'), 'mark' => '▤'],
            'ext' => ['label' => self::s('an_outcome_band_ext'), 'mark' => '◆']];

        if (count($path) < 2) {
            $field = $path ? 'designation' : 'department';
            $groups = [];
            foreach ($this->members($path[0] ?? '') as $uid => $u) {
                $groups[self::gkey($u, $field)][] = $uid;
            }
            $rows = [];
            foreach ($groups as $g => $uids) {
                $a = $this->agg($uids);
                if (!$a['enrolled']) {
                    continue;
                }
                $rows[] = ['key' => (string)$g, 'name' => self::keyname($g), 'kpinames' => implode(' · ', $a['kpis']),
                    'enrolled' => $a['enrolled'], 'trained' => $a['trained'], 'untrained' => $a['untrained'],
                    'score' => $a['score'],
                    'withdata' => $a['withdata'], 'pending' => $a['pending'], 'change' => $a['change'],
                    'positivepct' => $a['positivepct']];
            }
            usort($rows, function($a, $b) {
                return $b['enrolled'] <=> $a['enrolled'];
            });
            $chart = array_map(function($r) {
                return ['label' => $r['name'], 'value' => $r['positivepct'], 'meta' => [
                    ['label' => self::s('an_outcome_col_trained'), 'value' => $r['trained']],
                    ['label' => self::s('an_outcome_col_withdata'), 'value' => $r['withdata']]]];
            }, $rows);
            $title = $path ? self::s('lp_bydesig', self::keyname($path[0])) : self::s('an_outcome_bydept');
            $blocks = [self::zonechart($path ? self::s('an_outcome_scope_desig', self::keyname($path[0])) :
                self::s('an_outcome_scope_dept'), self::s('an_outcome_zone_info'), $chart, self::s('an_outcome_positivepct'))];
            $level = $info + [
                'blocks' => $blocks,
                'table' => [
                    'title' => $title, 'info' => self::s('an_outcome_table_info'), 'bands' => $bands, 'freeze' => 1,
                    'columns' => [
                        ['info' => self::s($path ? 'an_outcome_col_desig_info' : 'an_outcome_col_dept_info')] +
                            self::col('name', $path ? 'lp_col_designation' : 'lp_col_department', 'name', ['sub' => 'kpinames']),
                        self::col('enrolled', 'an_outcome_col_enrolled', 'num', ['band' => 'lms']),
                        self::col('trained', 'an_outcome_col_trained', 'num', ['band' => 'lms']),
                        self::col('untrained', 'an_outcome_col_untrained', 'num', ['band' => 'lms', 'link' => 'untrained',
                            'nolinkzero' => true]),
                        self::col('score', 'an_outcome_col_score', 'num', ['band' => 'lms']),
                        self::col('withdata', 'an_outcome_col_withdata', 'num', ['band' => 'ext']),
                        self::col('pending', 'an_outcome_col_pending', 'num', ['band' => 'ext', 'link' => 'pending',
                            'nolinkzero' => true]),
                        self::col('change', 'an_outcome_col_change', 'signed', ['band' => 'ext']),
                        self::col('positivepct', 'an_outcome_positivepct', 'pct', ['band' => 'ext']),
                        self::actioncol('next', 'lp_viewmore'),
                    ],
                    'rows' => $rows,
                    'searchkeys' => ['name', 'kpinames'],
                ],
            ];
            if (!$path) {
                $level['after'] = [$this->feedblock()];
            }
            return $level;
        }

        // Users.
        $members = $this->members($path[0], $path[1]);
        $d = $this->data();
        $idnumbers = $this->idnumbers(array_keys($members));
        $kpinames = [];
        foreach (array_keys($members) as $uid) {
            foreach (array_keys($d[$uid]['kpis'] ?? []) as $k) {
                $kpinames[$k] = $d[$uid]['kpis'][$k]['unit'];
            }
        }
        ksort($kpinames);
        $columns = [
            self::col('name', 'lp_col_user', 'name', ['sub' => 'empid']),
            self::col('course', 'an_outcome_col_course', 'text'),
            self::col('period', 'an_outcome_col_period', 'disp', ['sortk' => 'ctime']),
            self::col('score', 'an_outcome_col_lscore', 'num', ['band' => 'lms']),
        ];
        $i = 0;
        foreach ($kpinames as $k => $unit) {
            $i++;
            $columns[] = ['k' => 'k' . $i . 'pre', 'label' => self::s('an_outcome_pre', $k), 'type' => 'disp', 'band' => 'ext',
                'info' => self::s('an_outcome_pre_info')];
            $columns[] = ['k' => 'k' . $i . 'post', 'label' => self::s('an_outcome_post', $k), 'type' => 'disp', 'band' => 'ext',
                'info' => self::s('an_outcome_post_info')];
            $columns[] = ['k' => 'k' . $i . 'chg', 'label' => self::s('an_outcome_chg', $k), 'type' => 'signed', 'band' => 'ext',
                'info' => self::s('an_outcome_col_change_info')];
        }
        $columns[] = self::col('outcomelabel', 'an_outcome_col_outcome', 'badge', ['band' => 'out']);
        $columns[] = self::actioncol('detail', 'an_viewdetail');
        $rows = [];
        $kpichange = [];
        foreach ($members as $uid => $u) {
            $x = $d[$uid] ?? null;
            if (!$x || !$x['enrolled']) {
                continue;
            }
            $row = ['key' => (string)$uid, 'name' => $u->fullname, 'email' => $u->email, 'empid' => $idnumbers[$uid] ?? '',
                'course' => $x['course'], 'ctime' => $x['ctime'], 'period' => $x['ctime'] ? userdate($x['ctime'], '%b %Y') : '',
                'period_d' => $x['ctime'] ? userdate($x['ctime'], '%b %Y') : '', 'score' => $x['score'],
                'outcomelabel' => self::s('an_outcome_o_' . $x['outcome']), 'outcomelabel_tone' => 'o-' . $x['outcome'],
                'outcome' => self::s('an_outcome_o_' . $x['outcome'])];
            $i = 0;
            foreach ($kpinames as $k => $unit) {
                $i++;
                $kv = $x['kpis'][$k] ?? null;
                $row['k' . $i . 'pre'] = $kv['pre'] ?? null;
                $row['k' . $i . 'pre_d'] = $kv ? self::fmtvalue($kv['pre'], $unit) : '';
                $row['k' . $i . 'post'] = $kv['post'] ?? null;
                $row['k' . $i . 'post_d'] = $kv ? self::fmtvalue($kv['post'], $unit) : '';
                $row['k' . $i . 'chg'] = $kv['change'] ?? null;
                if ($kv && $kv['change'] !== null) {
                    $kpichange[$k][] = ['name' => $u->fullname, 'empid' => (string)$uid, 'unit' => $unit,
                        'pre' => (float)$kv['pre'], 'post' => (float)$kv['post'], 'change' => (float)$kv['change']];
                }
            }
            $rows[] = $row;
        }
        usort($rows, function($a, $b) {
            return strcmp($a['name'], $b['name']);
        });
        // Performance change after training: pre -> post per employee (and KPI) on a track scaled per KPI.
        $pprows = [];
        $multi = count($kpichange) > 1;
        foreach ($kpichange as $k => $list) {
            $lo = $hi = null;
            foreach ($list as $e) {
                $lo = min($lo ?? $e['pre'], $e['pre'], $e['post']);
                $hi = max($hi ?? $e['pre'], $e['pre'], $e['post']);
            }
            $pad = ($hi - $lo) * 0.12;
            if ($pad <= 0) {
                $pad = max(1, abs($hi) * 0.1);
            }
            $lo -= $pad;
            $hi += $pad;
            foreach ($list as $e) {
                $sub = $e['empid'] !== '' ? self::s('an_outcome_pp_emp', $e['empid']) : '';
                $pprows[] = ['name' => $e['name'], 'sub' => $multi ? implode(' · ', array_filter([$sub, $k])) : $sub,
                    'pre' => self::fmtvalue($e['pre'], $e['unit']), 'post' => self::fmtvalue($e['post'], $e['unit']),
                    'prep' => round(($e['pre'] - $lo) * 100 / ($hi - $lo), 2),
                    'postp' => round(($e['post'] - $lo) * 100 / ($hi - $lo), 2),
                    'change' => $e['change'], 'uid' => (int)$e['empid'], 'sort' => $e['name'] . "\x00" . $k];
            }
        }
        usort($pprows, function($a, $b) {
            return strcmp($a['sort'], $b['sort']);
        });
        foreach ($pprows as &$r) {
            unset($r['sort']);
        }
        unset($r);
        return $info + [
            'blocks' => [['type' => 'prepost', 'title' => self::s('an_outcome_kpichart'),
                'info' => self::s('an_outcome_kpichart_info'),
                'heads' => ['name' => self::s('an_outcome_pp_employee'), 'pre' => self::s('an_outcome_pp_pre'),
                    'post' => self::s('an_outcome_pp_post'), 'change' => self::s('an_outcome_pp_change')],
                'legend' => ['pre' => self::s('an_outcome_pp_legendpre'), 'post' => self::s('an_outcome_pp_legendpost')],
                'rows' => $pprows, 'empty' => self::s('an_outcome_pp_empty'), 'perpage' => 6,
                'filter' => ['all' => self::s('an_outcome_pp_allusers'), 'search' => self::s('an_outcome_pp_searchusers'),
                    'nomatch' => self::s('an_pick_nomatch'), 'label' => self::s('an_outcome_pp_user')],
                'showing' => self::s('an_outcome_pp_showing')]],
            'table' => [
                'title' => self::s('lp_byusers', self::keyname($path[0]) . ' · ' . self::keyname($path[1])),
                'subtitle' => $kpinames ? self::s('an_outcome_configured', implode(', ', array_keys($kpinames))) : '',
                'info' => self::s('an_outcome_users_info'), 'bands' => $bands + ['out' => ['label' => '', 'mark' => '']],
                'columns' => $columns, 'rows' => $rows,
                'filters' => [['field' => 'course', 'label' => self::s('an_outcome_col_course')],
                    ['field' => 'period', 'label' => self::s('an_outcome_col_period')],
                    ['field' => 'outcome', 'label' => self::s('an_outcome_col_outcome')]],
                'searchkeys' => ['name', 'email', 'empid', 'course'],
                'wide' => true, 'freeze' => 3,
            ],
        ];
    }

    /**
     * Employee ids of learners (user ID number, else username).
     *
     * @param int[] $uids
     * @return array
     */
    protected function idnumbers(array $uids): array {
        global $DB;
        if (!$uids) {
            return [];
        }
        $out = [];
        foreach (array_chunk($uids, 1000) as $chunk) {
            foreach ($DB->get_records_list('user', 'id', $chunk, '', 'id, idnumber, username') as $u) {
                $out[(int)$u->id] = $u->idnumber !== '' ? $u->idnumber : $u->username;
            }
        }
        return $out;
    }

    /**
     * "External data feed" block: the latest KPI records.
     *
     * @return array
     */
    protected function feedblock(): array {
        global $DB;
        $rows = [];
        if (source::has_table('local_bi_kpi_value')) {
            foreach ($DB->get_records('local_bi_kpi_value', null, 'timecreated DESC, id DESC', '*', 0, 8) as $r) {
                $rows[] = [$r->employeeid, $r->kpi, $r->period, self::fmtvalue((float)$r->value, (string)$r->unit),
                    $r->source ?: '—'];
            }
        }
        return ['type' => 'table', 'tone' => 'ext', 'title' => self::s('an_outcome_feed'),
            'info' => self::s('an_outcome_feed_info', max(1, (int)source::config('kpimonths', 2))),
            'heads' => [['label' => self::s('an_outcome_empid')], ['label' => self::s('an_outcome_kpi')],
                ['label' => self::s('an_outcome_periodcol')], ['label' => self::s('an_outcome_value')],
                ['label' => self::s('an_outcome_source')]],
            'rows' => $rows];
    }

    /**
     * LMS courses mapped to the KPIs of each learner's department + designation.
     *
     * @param array $pop population
     * @return array uid => courseid[] (learners of groups without mapped courses are left out)
     */
    protected function required_courses(array $pop): array {
        $valid = kpiconfig::course_options();
        $bygroup = [];
        $out = [];
        foreach ($pop as $uid => $u) {
            $g = kpiconfig::gkey($u->department ?? '', $u->designation ?? '');
            if (!isset($bygroup[$g])) {
                $ids = [];
                foreach (kpiconfig::defs($u->department ?? '', $u->designation ?? '') as $def) {
                    foreach (kpiconfig::decode_courses($def->courses) as $c) {
                        if (isset($valid[$c['id']])) {
                            $ids[$c['id']] = $c['id'];
                        }
                    }
                }
                $bygroup[$g] = array_values($ids);
            }
            if ($bygroup[$g]) {
                $out[(int)$uid] = $bygroup[$g];
            }
        }
        return $out;
    }

    /**
     * Completions (by the end of the period) and active enrolments of learners in their mapped courses.
     *
     * @param array $req uid => courseid[]
     * @return array [uid => [courseid => timecompleted], uid => true (enrolled in a mapped course)]
     */
    protected function req_status(array $req): array {
        global $DB;
        $done = $enr = [];
        $cids = array_values(array_unique(array_merge(...array_values($req))));
        foreach (array_chunk(array_keys($req), 500) as $chunk) {
            $p = new params();
            $uin = $p->in($chunk);
            $cin = $p->in($cids);
            $rs = $DB->get_recordset_sql("SELECT id, userid, course, timecompleted FROM {course_completions}
                                           WHERE timecompleted > 0 AND timecompleted <= " . $p->add($this->we) . "
                                             AND userid {$uin} AND course {$cin}", $p->values);
            foreach ($rs as $r) {
                $done[(int)$r->userid][(int)$r->course] = (int)$r->timecompleted;
            }
            $rs->close();
            $p = new params();
            $uin = $p->in($chunk);
            $cin = $p->in($cids);
            $rs = $DB->get_recordset_sql("SELECT ue.id, ue.userid, e.courseid
                                            FROM {user_enrolments} ue
                                            JOIN {enrol} e ON e.id = ue.enrolid
                                           WHERE ue.status = 0 AND e.status = 0 AND ue.userid {$uin} AND e.courseid {$cin}",
                $p->values);
            foreach ($rs as $r) {
                if (in_array((int)$r->courseid, $req[(int)$r->userid] ?? [], true)) {
                    $enr[(int)$r->userid] = true;
                }
            }
            $rs->close();
        }
        return [$done, $enr];
    }

    /**
     * Course full names.
     *
     * @param int[] $ids
     * @return array id => name
     */
    protected function coursenames(array $ids): array {
        global $DB;
        $out = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($DB->get_records_list('course', 'id', $chunk, '', 'id, fullname') as $c) {
                $out[(int)$c->id] = self::txt($c->fullname);
            }
        }
        return $out;
    }

    /**
     * Courses a learner is measured on: the courses mapped to the KPIs of their department + designation, otherwise
     * the courses they are actively enrolled in.
     *
     * @param int $uid
     * @return array [courseid[], mapped bool]
     */
    protected function user_courses(int $uid): array {
        global $DB;
        $x = $this->data()[$uid] ?? null;
        if ($x && $x['req']) {
            return [$x['req'], true];
        }
        $ids = $DB->get_fieldset_sql("SELECT DISTINCT e.courseid
                                        FROM {user_enrolments} ue
                                        JOIN {enrol} e ON e.id = ue.enrolid
                                       WHERE ue.userid = ? AND ue.status = 0 AND e.status = 0 AND e.courseid <> ?",
            [$uid, SITEID]);
        return [array_map('intval', $ids), false];
    }

    /**
     * Progress of learners in courses.
     *
     * @param array $map uid => courseid[]
     * @return array uid => courseid => [status completed|inprogress|notstarted|notenrolled, completed (time),
     *         total, done, started]
     */
    protected function progress(array $map): array {
        global $DB;
        $out = [];
        $cids = $map ? array_values(array_unique(array_merge(...array_values($map)))) : [];
        if (!$cids) {
            return $out;
        }
        // Activities with completion tracking per course.
        $p = new params();
        $cin = $p->in($cids);
        $totals = $DB->get_records_sql_menu("SELECT course, COUNT(1) FROM {course_modules}
                                              WHERE course {$cin} AND completion > 0 AND visible = 1
                                                AND deletioninprogress = 0
                                           GROUP BY course", $p->values);
        $hasviewed = source::has_table('course_modules_viewed');
        foreach (array_chunk(array_keys($map), 300) as $chunk) {
            $acc = [];
            $p = new params();
            $uin = $p->in($chunk);
            $cin = $p->in($cids);
            foreach ($DB->get_recordset_sql("SELECT id, userid, course, timecompleted FROM {course_completions}
                                              WHERE timecompleted > 0 AND userid {$uin} AND course {$cin}", $p->values) as $r) {
                $acc[(int)$r->userid][(int)$r->course]['completed'] = (int)$r->timecompleted;
            }
            $p = new params();
            $uin = $p->in($chunk);
            $cin = $p->in($cids);
            foreach ($DB->get_recordset_sql("SELECT ue.id, ue.userid, e.courseid FROM {user_enrolments} ue
                                               JOIN {enrol} e ON e.id = ue.enrolid
                                              WHERE ue.status = 0 AND e.status = 0 AND ue.userid {$uin}
                                                AND e.courseid {$cin}", $p->values) as $r) {
                $acc[(int)$r->userid][(int)$r->courseid]['enrolled'] = true;
            }
            $p = new params();
            $uin = $p->in($chunk);
            $cin = $p->in($cids);
            foreach ($DB->get_recordset_sql("SELECT cmc.id, cmc.userid, cm.course, cmc.completionstate
                                               FROM {course_modules_completion} cmc
                                               JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
                                              WHERE cmc.userid {$uin} AND cm.course {$cin} AND cm.completion > 0
                                                AND cm.visible = 1 AND cm.deletioninprogress = 0", $p->values) as $r) {
                $a = &$acc[(int)$r->userid][(int)$r->course];
                $a['started'] = true;
                if ((int)$r->completionstate > 0) {
                    $a['done'] = ($a['done'] ?? 0) + 1;
                }
                unset($a);
            }
            $p = new params();
            $uin = $p->in($chunk);
            $cin = $p->in($cids);
            foreach ($DB->get_recordset_sql("SELECT id, userid, courseid FROM {user_lastaccess}
                                              WHERE userid {$uin} AND courseid {$cin}", $p->values) as $r) {
                $acc[(int)$r->userid][(int)$r->courseid]['started'] = true;
            }
            if ($hasviewed) {
                $p = new params();
                $uin = $p->in($chunk);
                $cin = $p->in($cids);
                foreach ($DB->get_recordset_sql("SELECT DISTINCT v.userid, cm.course
                                                   FROM {course_modules_viewed} v
                                                   JOIN {course_modules} cm ON cm.id = v.coursemoduleid
                                                  WHERE v.userid {$uin} AND cm.course {$cin}", $p->values) as $r) {
                    $acc[(int)$r->userid][(int)$r->course]['started'] = true;
                }
            }
            foreach ($chunk as $uid) {
                foreach ($map[$uid] as $cid) {
                    $a = $acc[$uid][$cid] ?? [];
                    $total = (int)($totals[$cid] ?? 0);
                    $done = min($total, (int)($a['done'] ?? 0));
                    if (!empty($a['completed'])) {
                        $status = 'completed';
                        $done = $total;
                    } else if (empty($a['enrolled'])) {
                        $status = 'notenrolled';
                    } else if ($done > 0 || !empty($a['started'])) {
                        $status = 'inprogress';
                    } else {
                        $status = 'notstarted';
                    }
                    $out[$uid][$cid] = ['status' => $status, 'completed' => (int)($a['completed'] ?? 0), 'total' => $total,
                        'done' => $done];
                }
            }
        }
        return $out;
    }

    /**
     * Members of the group a popup was opened for (Department level: key = department; Designation level: key =
     * designation of path[0]).
     *
     * @param array $path
     * @param string $key
     * @return array
     */
    protected function groupmembers(array $path, string $key): array {
        return $path ? $this->members($path[0], $key) : $this->members($key);
    }

    /**
     * Status badge.
     *
     * @param string $status completed|inprogress|notstarted|notenrolled
     * @return array
     */
    protected static function statusbadge(string $status): array {
        $tone = ['completed' => 'completed', 'inprogress' => 'inprogress', 'notstarted' => 'notstarted',
            'notenrolled' => 'overdue'][$status];
        return self::badge(self::s('an_outcome_st_' . $status), $tone);
    }

    /**
     * Untrained users of a department / designation: status and pending courses.
     *
     * @param array $path
     * @param string $key
     * @return array
     */
    protected function untrainedpopup(array $path, string $key): array {
        $members = $this->groupmembers($path, $key);
        $d = $this->data();
        $map = $mapped = [];
        foreach ($members as $uid => $u) {
            $x = $d[$uid] ?? null;
            if (!$x || !$x['enrolled'] || $x['trained']) {
                continue;
            }
            [$map[$uid], $mapped[$uid]] = $this->user_courses($uid);
        }
        $prog = $this->progress($map);
        $idnumbers = $this->idnumbers(array_keys($map));
        $counts = ['inprogress' => 0, 'notstarted' => 0, 'notenrolled' => 0];
        $rows = [];
        $reqnames = [];
        foreach ($map as $uid => $cids) {
            $st = array_column($prog[$uid] ?? [], 'status');
            $completed = count(array_keys($st, 'completed'));
            $pendingc = count($cids) - $completed;
            if ($completed || in_array('inprogress', $st, true)) {
                $status = 'inprogress';
            } else if ($st && count(array_keys($st, 'notenrolled')) === count($st)) {
                $status = 'notenrolled';
            } else {
                $status = 'notstarted';
            }
            $counts[$status]++;
            if ($mapped[$uid]) {
                $reqnames += array_flip($cids);
            }
            $u = $members[$uid];
            $rows[] = ['c' => [['t' => $u->fullname, 'bold' => true, 'sub' => $idnumbers[$uid] ?? ''], self::statusbadge($status),
                (string)count($cids), (string)$completed,
                $pendingc ? ['t' => (string)$pendingc, 'pop' => 'ucourses', 'key' => (string)$uid, 'name' => $u->fullname] : '0'],
                'f' => ['status' => $status], 'sort' => $u->fullname];
        }
        usort($rows, function($a, $b) {
            return strcmp($a['sort'], $b['sort']);
        });
        foreach ($rows as &$r) {
            unset($r['sort']);
        }
        unset($r);
        $names = $this->coursenames(array_keys($reqnames));
        $group = $path ? self::keyname($path[0]) . ' · ' . self::keyname($key) : self::keyname($key);
        return [
            'title' => self::s('an_outcome_untrainedpopup', $group),
            'info' => self::s('an_outcome_col_untrained_info'),
            'desc' => $names ? self::s('an_outcome_mappedcourses', implode(', ', $names)) : '',
            'stats' => [
                ['label' => self::s('an_outcome_col_untrained'), 'value' => (string)count($rows), 'icon' => 'untrained',
                    'tone' => 'primary'],
                ['label' => self::s('an_outcome_st_notstarted'), 'value' => (string)$counts['notstarted'], 'icon' => 'notstarted',
                    'tone' => 'muted'],
                ['label' => self::s('an_outcome_st_inprogress'), 'value' => (string)$counts['inprogress'], 'icon' => 'inprogress',
                    'tone' => 'accent'],
                ['label' => self::s('an_outcome_st_notenrolled'), 'value' => (string)$counts['notenrolled'],
                    'icon' => 'notenrolled', 'tone' => 'destructive'],
            ],
            'chips' => ['field' => 'status', 'items' => array_values(array_filter(array_map(function($k) use ($counts) {
                return $counts[$k] ? ['value' => $k, 'label' => self::s('an_outcome_st_' . $k)] : null;
            }, array_keys($counts))))],
            'table' => ['heads' => [['label' => self::s('lp_col_user')], ['label' => self::s('an_outcome_status')],
                ['label' => self::s('an_outcome_reqcourses'), 'cls' => 'is-num'],
                ['label' => self::s('an_outcome_completedcourses'), 'cls' => 'is-num'],
                ['label' => self::s('an_outcome_pendingcourses'), 'info' => self::s('an_outcome_pendingcourses_info'),
                    'cls' => 'is-num']],
                'rows' => $rows],
        ];
    }

    /**
     * One learner's courses with status and activity progress.
     *
     * @param int $uid
     * @return array
     */
    protected function coursespopup(int $uid): array {
        $members = $this->population();
        if (!isset($members[$uid])) {
            throw new \moodle_exception('invaliduser');
        }
        [$cids, $mapped] = $this->user_courses($uid);
        $prog = $this->progress([$uid => $cids])[$uid] ?? [];
        $names = $this->coursenames($cids);
        $counts = ['completed' => 0, 'inprogress' => 0, 'notstarted' => 0, 'notenrolled' => 0];
        $acts = $done = 0;
        $rows = [];
        foreach ($cids as $cid) {
            $c = $prog[$cid] ?? ['status' => 'notenrolled', 'completed' => 0, 'total' => 0, 'done' => 0];
            $counts[$c['status']]++;
            $acts += $c['total'];
            $done += $c['done'];
            $name = $names[$cid] ?? ('#' . $cid);
            $rows[] = ['c' => [['t' => $name, 'pop' => 'uactivities', 'key' => $uid . '-' . $cid, 'name' => $name, 'arrow' => true],
                self::statusbadge($c['status']), $c['done'] . ' / ' . $c['total'], (string)($c['total'] - $c['done']),
                $c['total'] ? self::p($c['done'] * 100 / $c['total'], 0) : '—',
                $c['completed'] ? userdate($c['completed'], '%d %b %Y') : '—'],
                'f' => ['status' => $c['status']], 'order' => ['completed' => 3, 'inprogress' => 1, 'notstarted' => 2,
                    'notenrolled' => 2][$c['status']], 'sort' => $name];
        }
        usort($rows, function($a, $b) {
            return [$a['order'], $a['sort']] <=> [$b['order'], $b['sort']];
        });
        foreach ($rows as &$r) {
            unset($r['order'], $r['sort']);
        }
        unset($r);
        $profile = $this->profilecard($uid);
        $profile['meta'] = implode(' · ', array_filter([$this->idnumbers([$uid])[$uid] ?? '', $profile['meta']]));
        $chips = [];
        foreach ($counts as $k => $n) {
            if ($n) {
                $chips[] = ['value' => $k, 'label' => self::s('an_outcome_st_' . $k)];
            }
        }
        return [
            'title' => self::s('an_outcome_coursespopup', $members[$uid]->fullname),
            'desc' => self::s($mapped ? 'an_outcome_courses_mapped' : 'an_outcome_courses_enrolled'),
            'profile' => $profile,
            'stats' => [
                ['label' => self::s('an_outcome_totalcourses'), 'value' => (string)count($cids), 'icon' => 'enrolled'],
                ['label' => self::s('an_outcome_st_notstarted'), 'value' => (string)($counts['notstarted'] +
                    $counts['notenrolled']), 'icon' => 'notstarted', 'tone' => 'muted'],
                ['label' => self::s('an_outcome_st_inprogress'), 'value' => (string)$counts['inprogress'], 'icon' => 'inprogress',
                    'tone' => 'accent'],
                ['label' => self::s('an_outcome_totalactivities'), 'value' => (string)$acts, 'icon' => 'activities',
                    'tone' => 'info'],
                ['label' => self::s('an_outcome_completedactivities'), 'value' => (string)$done, 'icon' => 'completed',
                    'tone' => 'success'],
                ['label' => self::s('an_outcome_pendingactivities'), 'value' => (string)($acts - $done), 'icon' => 'hours',
                    'tone' => 'destructive'],
            ],
            'chips' => count($chips) > 1 ? ['field' => 'status', 'items' => $chips] : null,
            'table' => ['heads' => [['label' => self::s('an_outcome_col_course')], ['label' => self::s('an_outcome_status')],
                ['label' => self::s('an_outcome_completedactivities'), 'cls' => 'is-num'],
                ['label' => self::s('an_outcome_pendingactivities'), 'cls' => 'is-num'],
                ['label' => self::s('an_outcome_progress'), 'cls' => 'is-num'],
                ['label' => self::s('an_outcome_completedon')]],
                'rows' => $rows],
            'note' => self::s('an_outcome_activities_note'),
        ];
    }

    /**
     * Activities of one course for one learner.
     *
     * @param int $uid
     * @param int $cid
     * @return array
     */
    protected function activitiespopup(int $uid, int $cid): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $members = $this->population();
        [$cids] = $this->user_courses($uid);
        if (!isset($members[$uid]) || !in_array($cid, $cids, true)) {
            throw new \moodle_exception('invalidrecord');
        }
        $course = get_course($cid);
        $modinfo = get_fast_modinfo($course, -1);
        $states = $DB->get_records_sql("SELECT cmc.coursemoduleid, cmc.completionstate, cmc.timemodified
                                          FROM {course_modules_completion} cmc
                                          JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
                                         WHERE cmc.userid = ? AND cm.course = ?", [$uid, $cid]);
        $viewed = source::has_table('course_modules_viewed') ? $DB->get_records_sql_menu(
            "SELECT DISTINCT v.coursemoduleid, 1 FROM {course_modules_viewed} v
               JOIN {course_modules} cm ON cm.id = v.coursemoduleid
              WHERE v.userid = ? AND cm.course = ?", [$uid, $cid]) : [];
        $coursedone = (int)$DB->get_field_select('course_completions', 'timecompleted',
            'userid = ? AND course = ? AND timecompleted > 0', [$uid, $cid]);
        $counts = ['completed' => 0, 'inprogress' => 0, 'notstarted' => 0];
        $rows = [];
        foreach ($modinfo->get_cms() as $cm) {
            if (!$cm->completion || !$cm->visible || $cm->deletioninprogress) {
                continue;
            }
            $st = $states[$cm->id] ?? null;
            if (($st && (int)$st->completionstate > 0) || $coursedone) {
                $status = 'completed';
            } else if ($st || isset($viewed[$cm->id])) {
                $status = 'inprogress';
            } else {
                $status = 'notstarted';
            }
            $counts[$status]++;
            $section = $modinfo->get_section_info($cm->sectionnum);
            $rows[] = ['c' => [['t' => self::txt($cm->get_formatted_name()), 'bold' => true,
                'sub' => self::txt(get_section_name($course, $section))], self::txt($cm->get_module_type_name()),
                self::statusbadge($status), ($st && (int)$st->completionstate > 0 && $st->timemodified) ?
                    userdate($st->timemodified, '%d %b %Y') : '—'],
                'f' => ['status' => $status]];
        }
        $chips = [];
        foreach ($counts as $k => $n) {
            if ($n) {
                $chips[] = ['value' => $k, 'label' => self::s('an_outcome_st_' . $k)];
            }
        }
        $total = count($rows);
        return [
            'title' => self::txt($course->fullname),
            'desc' => self::s('an_outcome_activitiesof', $members[$uid]->fullname),
            'stats' => [
                ['label' => self::s('an_outcome_totalactivities'), 'value' => (string)$total, 'icon' => 'activities',
                    'tone' => 'info'],
                ['label' => self::s('an_outcome_completedactivities'), 'value' => (string)$counts['completed'],
                    'icon' => 'completed', 'tone' => 'success'],
                ['label' => self::s('an_outcome_st_inprogress'), 'value' => (string)$counts['inprogress'], 'icon' => 'inprogress',
                    'tone' => 'accent'],
                ['label' => self::s('an_outcome_st_notstarted'), 'value' => (string)$counts['notstarted'], 'icon' => 'notstarted',
                    'tone' => 'muted'],
            ],
            'chips' => count($chips) > 1 ? ['field' => 'status', 'items' => $chips] : null,
            'table' => ['heads' => [['label' => self::s('an_outcome_activity')], ['label' => self::s('an_outcome_type')],
                ['label' => self::s('an_outcome_status')], ['label' => self::s('an_outcome_completedon')]],
                'rows' => $rows],
            'note' => $total ? '' : self::s('an_outcome_noactivities'),
        ];
    }

    /**
     * Trained users of a department / designation still waiting for pre- or post-training KPI data.
     *
     * @param array $path
     * @param string $key
     * @return array
     */
    protected function pendingpopup(array $path, string $key): array {
        $members = $this->groupmembers($path, $key);
        $d = $this->data();
        $idnumbers = $this->idnumbers(array_keys($members));
        $rows = [];
        $users = [];
        $counts = ['pre' => 0, 'post' => 0, 'both' => 0, 'nokpi' => 0];
        foreach ($members as $uid => $u) {
            $x = $d[$uid] ?? null;
            if (!$x || !$x['trained'] || $x['change'] !== null) {
                continue;
            }
            $users[$uid] = true;
            $name = ['t' => $u->fullname, 'bold' => true, 'sub' => $idnumbers[$uid] ?? ''];
            $when = $x['ctime'] ? userdate($x['ctime'], '%d %b %Y') : '—';
            if (!$x['kpis']) {
                $counts['nokpi']++;
                $rows[] = ['c' => [$name, $when, '—', '—', '—', self::badge(self::s('an_outcome_miss_nokpi'), 'notstarted')],
                    'f' => ['miss' => 'nokpi'], 'sort' => $u->fullname];
                continue;
            }
            foreach ($x['kpis'] as $k => $kv) {
                $miss = $kv['pre'] === null && $kv['post'] === null ? 'both' : ($kv['pre'] === null ? 'pre' : 'post');
                $counts[$miss]++;
                $val = function($v) use ($kv) {
                    return $v === null ? ['t' => self::s('an_outcome_missing'), 'tone' => 'down'] : self::fmtvalue($v, $kv['unit']);
                };
                $rows[] = ['c' => [$name, $when, ['t' => $k, 'bold' => true], $val($kv['pre']), $val($kv['post']),
                    self::badge(self::s('an_outcome_miss_' . $miss), $miss === 'both' ? 'overdue' : 'inprogress')],
                    'f' => ['miss' => $miss], 'sort' => $u->fullname];
            }
        }
        usort($rows, function($a, $b) {
            return strcmp($a['sort'], $b['sort']);
        });
        foreach ($rows as &$r) {
            unset($r['sort']);
        }
        unset($r);
        $chips = [];
        foreach ($counts as $k => $n) {
            if ($n) {
                $chips[] = ['value' => $k, 'label' => self::s('an_outcome_miss_' . $k)];
            }
        }
        $group = $path ? self::keyname($path[0]) . ' · ' . self::keyname($key) : self::keyname($key);
        $months = max(1, (int)source::config('kpimonths', 2));
        return [
            'title' => self::s('an_outcome_pendingpopup', $group),
            'info' => self::s('an_outcome_col_pending_info'),
            'stats' => [
                ['label' => self::s('an_outcome_pendingusers'), 'value' => (string)count($users), 'icon' => 'users'],
                ['label' => self::s('an_outcome_miss_pre'), 'value' => (string)$counts['pre'], 'icon' => 'data',
                    'tone' => 'accent'],
                ['label' => self::s('an_outcome_miss_post'), 'value' => (string)$counts['post'], 'icon' => 'data',
                    'tone' => 'accent'],
                ['label' => self::s('an_outcome_miss_both'), 'value' => (string)$counts['both'], 'icon' => 'data',
                    'tone' => 'destructive'],
            ],
            'chips' => count($chips) > 1 ? ['field' => 'miss', 'items' => $chips] : null,
            'table' => ['heads' => [['label' => self::s('lp_col_user')], ['label' => self::s('an_outcome_trainedon')],
                ['label' => self::s('an_outcome_kpi')], ['label' => self::s('an_outcome_pretraining')],
                ['label' => self::s('an_outcome_posttraining')], ['label' => self::s('an_outcome_missingdata')]],
                'rows' => $rows],
            'note' => self::s('an_outcome_pending_note', $months),
        ];
    }

    /**
     * Training outcome popup.
     *
     * @param string $id
     * @param array $path
     * @param string $key
     * @return array
     */
    public function popup(string $id, array $path, string $key): array {
        switch ($id) {
            case 'untrained':
                return $this->untrainedpopup($path, $key);
            case 'pending':
                return $this->pendingpopup($path, $key);
            case 'ucourses':
                return $this->coursespopup((int)$key);
            case 'uactivities':
                [$uid, $cid] = array_map('intval', explode('-', $key . '-0'));
                return $this->activitiespopup($uid, $cid);
        }
        $uid = (int)$key;
        $d = $this->data();
        $x = $d[$uid] ?? null;
        if (!$x) {
            throw new \moodle_exception('invaliduser');
        }
        $profile = $this->profilecard($uid);
        $emp = $this->idnumbers([$uid])[$uid] ?? '';
        $profile['initials'] = '';
        $mgr = $this->managernames([$uid])[$uid] ?? '';
        $profile['meta'] = implode(' · ', array_filter([$emp, $profile['meta'],
            $mgr ? self::s('lp_reportingmanager', $mgr) : '']));
        $profile['lines'] = $x['course'] ? [['label' => self::s('an_outcome_coursecolon'), 'value' => $x['course'],
            'after' => $x['ctime'] ? '· ' . self::s('an_outcome_completedon', userdate($x['ctime'], '%Y-%m-%d', 99, false)) : '']] : [];
        $profile['email'] = '';
        $profile['manager'] = '';
        $weights = self::weights();
        $comprows = [];
        foreach (self::COMPONENTS as $c) {
            $w = $weights[$c];
            $sc = $x['scores'][$c] ?? null;
            $contribution = ($w > 0 && $sc !== null && array_sum($weights) > 0) ? round($sc * $w / 100, 1) : null;
            $comprows[] = [self::s('an_outcome_comp_' . $c), self::s('an_outcome_src_' . $c),
                $w > 0 ? round($w) . '%' : self::s('an_outcome_disabled'), $sc === null ? '—' : (string)round($sc),
                $contribution === null ? '—' : (string)$contribution];
        }
        $kpirows = [];
        $preperiods = $postperiods = [];
        foreach ($x['kpis'] as $k => $kv) {
            $unitlabel = in_array($kv['unit'], kpiconfig::UNITS, true) ? self::s('pc_unitshow_' . $kv['unit']) : ($kv['unit'] ?: '—');
            $kpirows[] = [['t' => $k, 'bold' => true], $unitlabel, $kv['source'] ?: '—',
                $kv['pre'] === null ? '—' : self::fmtvalue($kv['pre'], $kv['unit']),
                $kv['post'] === null ? '—' : self::fmtvalue($kv['post'], $kv['unit']),
                $kv['change'] === null ? '—' : ['t' => ($kv['change'] > 0 ? '+' : '') . number_format($kv['change'], 1) . '%',
                    'tone' => $kv['change'] > 0 ? 'up' : ($kv['change'] < 0 ? 'down' : '')],
                ($kv['target'] ?? null) === null ? '—' : self::fmtvalue($kv['target'], $kv['unit']),
                ($kv['achievement'] ?? null) === null ? '—' : ['t' => $kv['achievement'] . '%',
                    'tone' => $kv['achievement'] >= 100 ? 'up' : ''],
            ];
            $preperiods = array_merge($preperiods, $kv['preperiods'] ?? []);
            $postperiods = array_merge($postperiods, $kv['postperiods'] ?? []);
        }
        $preperiods = array_unique($preperiods);
        $postperiods = array_unique($postperiods);
        sort($preperiods);
        sort($postperiods);
        $notes = [];
        if ($preperiods) {
            $notes[] = self::s('pc_preperiods', implode(', ', $preperiods));
        }
        if ($postperiods) {
            $notes[] = self::s('pc_postperiods', implode(', ', $postperiods));
        }
        if ($x['change'] !== null) {
            $notes[] = self::s('pc_overallchange', ($x['change'] > 0 ? '+' : '') . number_format($x['change'], 1) . '%');
        }
        $outcome = $x['outcome'];
        return [
            'title' => self::s('an_outcome_popup', $profile['name']),
            'desc' => implode(' · ', array_filter([$x['course'], $x['ctime'] ? userdate($x['ctime'], '%b %Y') : ''])),
            'profile' => $profile,
            'stats' => [
                ['label' => self::s('an_outcome_col_lscore'), 'value' => $x['score'] === null ? '–' : (string)round($x['score']),
                    'icon' => 'score'],
                ['label' => self::s('an_outcome_col_change'), 'value' => $x['change'] === null ? '–' :
                    (($x['change'] > 0 ? '+' : '') . number_format($x['change'], 1) . '%'), 'icon' => 'trend',
                    'tone' => $x['change'] === null ? 'muted' : ($x['change'] > 0 ? 'success' : 'destructive')],
                ['label' => self::s('an_outcome_kpistracked'), 'value' => (string)count($x['kpis']), 'icon' => 'pct',
                    'tone' => 'info'],
                ['label' => self::s('an_outcome_col_outcome'), 'value' => self::s('an_outcome_o_' . $outcome),
                    'icon' => $outcome === 'positive' ? 'passed' : ($outcome === 'negative' ? 'failed' : 'inprogress'),
                    'tone' => $outcome === 'positive' ? 'success' : ($outcome === 'negative' ? 'destructive' : 'accent')],
            ],
            'sections' => [
                ['title' => self::s('an_outcome_band_lms'), 'mark' => '▤', 'tone' => 'lms',
                    'lead' => ['value' => $x['score'] === null ? '–' : (string)round($x['score']),
                        'label' => self::s('an_outcome_overall'), 'info' => self::s('an_outcome_overall_info')],
                    'table' => ['heads' => [['label' => self::s('an_outcome_component')], ['label' => self::s('an_outcome_source')],
                        ['label' => self::s('an_outcome_weightage')], ['label' => self::s('an_roleplay_score')],
                        ['label' => self::s('an_outcome_contribution'), 'info' => self::s('an_outcome_contribution_info')]],
                        'rows' => $comprows]],
                ['title' => self::s('an_outcome_band_ext'), 'mark' => '◆', 'tone' => 'ext',
                    'table' => ['heads' => [['label' => self::s('an_outcome_kpi')], ['label' => self::s('an_outcome_unit')],
                        ['label' => self::s('an_outcome_source')], ['label' => self::s('an_outcome_pretraining')],
                        ['label' => self::s('an_outcome_posttraining')],
                        ['label' => self::s('an_outcome_col_change'), 'info' => self::s('an_outcome_col_change_info')],
                        ['label' => self::s('pc_col_target')],
                        ['label' => self::s('pc_col_achievement'), 'info' => self::s('pc_col_achievement_info')]],
                        'rows' => $kpirows],
                    'note' => $kpirows ? trim(implode(' · ', $notes) . ' — ' . self::s('pc_causalnote'), ' —') :
                        self::s('an_outcome_nokpi')],
            ],
        ];
    }
}
