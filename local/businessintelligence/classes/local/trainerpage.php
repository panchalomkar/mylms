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
 * Trainer Performance Analytics: Department -> Trainer, with the sessions-delivered popup.
 *
 * Trainers come from the Trainer Directory: Internal = LMS users with the "internal_trainer" profile field (and the
 * configured role), External = trainers added on the Trainer Directory tab.
 * Deliveries:
 *  - Recorded sessions (local_bi_session): entered, uploaded or fetched from ILT / Zoom / Google Meet.
 *  - LMS sessions (ILT / Zoom / Google Meet) of internal trainers that have not been recorded yet.
 * Ratings: average of the Rating (1-5) answers of learner feedback (and the ILT trainer feedback table when it exists).
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class trainerpage extends analysis {
    /** @var array|null memo */
    protected $data = null;

    /**
     * KPI cards.
     *
     * @return array
     */
    public static function kpidefs(): array {
        return ['internal' => 'users', 'external' => 'user-cog', 'sessions' => 'layers', 'hours' => 'clock',
            'attendance' => 'user-check', 'rating' => 'star'];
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
        return [['url' => (new \moodle_url('/local/businessintelligence/trainerdata.php'))->out(false),
            'label' => self::s('td_manage'), 'icon' => 'upload']];
    }

    /**
     * Trainers and deliveries (memoised).
     *
     * @return array ['trainers' => [key => info], 'deliveries' => [...]]
     */
    public function data(): array {
        global $DB;
        if ($this->data !== null) {
            return $this->data;
        }
        $from = min($this->lower, $this->ws > 0 ? $this->ws : $this->lower);
        $trainers = [];
        $deliveries = [];

        // Trainer directory: internal = "internal_trainer" profile field (+ role), external = directory records.
        foreach (trainers::directory() as $k => $t) {
            $trainers[$k] = ['name' => $t['name'], 'email' => $t['email'], 'external' => $t['type'] === 'external',
                'dept' => '', 'designation' => '', 'indir' => true];
        }
        // Same data as the Training Reports tab of the Trainer & Business Data page: the sessions on Training Details
        // (entered, uploaded, or copied from ILT / Zoom / Google Meet by the LMS sync), with the same participants
        // (ILT capacity or number entered) and the same rating (all Rating 1-5 answers of the learner feedback).
        trainers::sync_lms();
        // Attendance marked in the LMS: ILT (Fully / Partially attended, No show) and the course Attendance activity
        // (ILT QR attendance, Zoom and Google Meet sessions). Present / Late = attended, Absent = not attended.
        $lmsatt = [];
        foreach (sessions::fetch($from, $this->we, false) as $ls) {
            $present = 0;
            $marked = 0;
            foreach ($ls['att'] as $a) {
                if ($a['state'] === 'attended' || $a['state'] === 'partial') {
                    $present++;
                    $marked++;
                } else if ($a['state'] === 'noshow') {
                    $marked++;
                }
            }
            if ($marked) {
                $lmsatt[clean_param($ls['id'], PARAM_ALPHANUMEXT)] = [$present, $marked];
            }
        }
        $rows = [];
        foreach (trainers::session_rows() as $r) {
            if ($r['timestart'] < $from) {
                continue;
            }
            $key = $r['key'];
            if (!isset($trainers[$key])) {
                // Trainer left the directory (flag removed / record deleted): keep the history under the stored type.
                $trainers[$key] = ['name' => $r['trainer'], 'email' => $r['email'], 'external' => $r['type'] === 'external',
                    'dept' => '', 'designation' => ''];
            }
            $rows[$r['id']] = $r;
            [$present, $marked] = $lmsatt[$r['sourceref']] ?? [null, 0];
            $deliveries[] = ['id' => 's-' . $r['id'], 'trainers' => [$key], 'name' => $r['training'],
                'start' => $r['timestart'], 'hours' => $r['minutes'] / 60, 'attended' => $r['attendees'],
                'present' => $present, 'marked' => $marked,
                'rsum' => $r['ratingsum'], 'rn' => $r['ratingn'], 'rating' => $r['rating'],
                'mode' => self::s('td_mode_' . (in_array($r['mode'], trainers::MODES, true) ? $r['mode'] : 'inperson')),
                'dept' => '', 'feedback' => '', 'sid' => $r['id']];
        }
        // Departments: internal trainers from their profile; external trainers from the learners who gave feedback.
        $uids = [];
        foreach (array_keys($trainers) as $k) {
            if ($k[0] === 'u') {
                $uids[] = (int)substr($k, 1);
            }
        }
        if ($uids) {
            $dept = profile::values_for('department', $uids);
            $desig = profile::values_for('designation', $uids);
            foreach ($uids as $uid) {
                $trainers['u' . $uid]['dept'] = trim((string)($dept[$uid] ?? ''));
                $trainers['u' . $uid]['designation'] = trim((string)($desig[$uid] ?? ''));
            }
        }
        $sids = [];
        foreach ($rows as $r) {
            if ($r['key'][0] === 'x') {
                $sids[$r['id']] = $r['key'];
            }
        }
        if ($sids) {
            $votes = [];
            [$in, $prm] = $DB->get_in_or_equal(array_keys($sids), SQL_PARAMS_NAMED);
            $learners = $DB->get_records_select_menu('local_bi_fb_response', "sessionid {$in} AND userid > 0", $prm, '',
                'id, userid');
            $ldept = $learners ? profile::values_for('department', array_values(array_unique($learners))) : [];
            foreach ($DB->get_records_select('local_bi_fb_response', "sessionid {$in} AND userid > 0", $prm, '',
                    'id, sessionid, userid') as $l) {
                $d = trim((string)($ldept[$l->userid] ?? ''));
                if ($d !== '') {
                    $k = $sids[(int)$l->sessionid];
                    $votes[$k][$d] = ($votes[$k][$d] ?? 0) + 1;
                }
            }
            foreach ($votes as $k => $v) {
                if (isset($trainers[$k]) && $trainers[$k]['dept'] === '') {
                    arsort($v);
                    $trainers[$k]['dept'] = (string)array_key_first($v);
                }
            }
        }
        // Population filters: department / designation narrow the trainers.
        foreach ($trainers as $k => $t) {
            $dk = $t['dept'] !== '' ? $t['dept'] : self::NONE;
            if ($this->f->department !== '' && $dk !== $this->f->department) {
                unset($trainers[$k]);
            } else if ($this->f->designation !== '' && $t['designation'] !== $this->f->designation) {
                unset($trainers[$k]);
            }
        }
        $this->data = ['trainers' => $trainers, 'deliveries' => $deliveries];
        return $this->data;
    }

    /**
     * Ratings from an ILT trainer feedback table, when the ILT plugin has one.
     *
     * @param int[] $uids
     * @return array key => [sum, n]
     */
    protected function ilt_ratings(array $uids): array {
        global $DB;
        if (!$uids) {
            return [];
        }
        $mod = clean_param((string)source::config('iltmodule', 'ilt'), PARAM_ALPHANUMEXT);
        foreach ([$mod . '_trainer_feedback', $mod . '_trainer_rating', $mod . '_feedback'] as $t) {
            if (source::has_table($t) && source::has_field($t, 'rating')
                    && (source::has_field($t, 'trainerid') || source::has_field($t, 'userid'))) {
                $col = source::has_field($t, 'trainerid') ? 'trainerid' : 'userid';
                $p = new params();
                $in = $p->in($uids);
                $out = [];
                foreach ($DB->get_records_sql("SELECT {$col} AS tid, SUM(rating) AS s, COUNT(1) AS n FROM {{$t}}
                                                WHERE {$col} {$in} GROUP BY {$col}", $p->values) as $r) {
                    $out['u' . $r->tid] = [(float)$r->s, (int)$r->n];
                }
                return $out;
            }
        }
        return [];
    }

    /**
     * End of a range: the current period also takes sessions scheduled later on Training Details (as the Training
     * Reports tab does); earlier ranges (previous period, trend buckets) keep their own end.
     *
     * @param int $to
     * @return int
     */
    protected function upper(int $to): int {
        return $to >= $this->we ? PHP_INT_MAX : $to;
    }

    /**
     * Attendance % (attended of the learners marked), null when nothing was marked.
     *
     * @param int $present
     * @param int $marked
     * @return float|null
     */
    protected static function attpct(int $present, int $marked): ?float {
        return $marked ? round($present * 100 / $marked, 1) : null;
    }

    /**
     * Per-trainer totals for deliveries that started inside a range.
     *
     * @param int $from
     * @param int $to
     * @return array key => [sessions, hours, attended, rsum, rn, list]
     */
    protected function totals(int $from, int $to): array {
        $d = $this->data();
        $to = $this->upper($to);
        $out = [];
        foreach ($d['deliveries'] as $x) {
            if ($x['start'] < $from || $x['start'] > $to) {
                continue;
            }
            foreach ($x['trainers'] as $k) {
                if (!isset($d['trainers'][$k])) {
                    continue;
                }
                if (!isset($out[$k])) {
                    $out[$k] = ['sessions' => 0, 'hours' => 0.0, 'attended' => 0, 'rsum' => 0.0, 'rn' => 0,
                        'present' => 0, 'marked' => 0];
                }
                $out[$k]['sessions']++;
                $out[$k]['hours'] += $x['hours'];
                $out[$k]['attended'] += $x['attended'];
                $out[$k]['present'] += (int)$x['present'];
                $out[$k]['marked'] += $x['marked'];
                $out[$k]['rsum'] += $x['rsum'];
                $out[$k]['rn'] += $x['rn'];
            }
        }
        return $out;
    }

    /**
     * Headline numbers of a range.
     *
     * @param int $from
     * @param int $to
     * @return array
     */
    protected function headline(int $from, int $to): array {
        $d = $this->data();
        $t = $this->totals($from, $to);
        $h = ['internal' => 0, 'external' => 0, 'sessions' => 0, 'hours' => 0.0, 'rsum' => 0.0, 'rn' => 0,
            'present' => 0, 'marked' => 0];
        // Trainer counts = the Trainer Directory (narrowed by the department / designation filters).
        foreach ($d['trainers'] as $tr) {
            if (!empty($tr['indir'])) {
                $tr['external'] ? $h['external']++ : $h['internal']++;
            }
        }
        foreach ($t as $k => $v) {
            $h['rsum'] += $v['rsum'];
            $h['rn'] += $v['rn'];
        }
        $seen = [];
        foreach ($d['deliveries'] as $x) {
            if ($x['start'] < $from || $x['start'] > $this->upper($to) || isset($seen[$x['id']])) {
                continue;
            }
            if (array_intersect($x['trainers'], array_keys($d['trainers']))) {
                $seen[$x['id']] = true;
                $h['sessions']++;
                $h['hours'] += $x['hours'];
                $h['present'] += (int)$x['present'];
                $h['marked'] += $x['marked'];
            }
        }
        $h['rating'] = $h['rn'] ? round($h['rsum'] / $h['rn'], 1) : 0;
        $h['attendance'] = self::attpct($h['present'], $h['marked']) ?? 0;
        return $h;
    }

    /**
     * Sessions per period bucket by trainer type (dashboard card).
     *
     * @return array [internal int[], external int[]]
     */
    public function typeseries(): array {
        $d = $this->data();
        $in = [];
        $ex = [];
        foreach ($this->buckets as $b) {
            $ci = 0;
            $ce = 0;
            foreach ($d['deliveries'] as $x) {
                if ($x['start'] < $b['start'] || $x['start'] > min($b['end'], time())) {
                    continue;
                }
                $keys = array_filter($x['trainers'], function($k) use ($d) {
                    return isset($d['trainers'][$k]);
                });
                if (!$keys) {
                    continue;
                }
                $isext = false;
                foreach ($keys as $k) {
                    $isext = $isext || $d['trainers'][$k]['external'];
                }
                $isext ? $ce++ : $ci++;
            }
            $in[] = $ci;
            $ex[] = $ce;
        }
        return [$in, $ex];
    }

    /**
     * Average feedback rating of internal and external trainers in the window (dashboard card).
     *
     * @return array [internal|null, external|null]
     */
    public function typeratings(): array {
        $d = $this->data();
        $sum = [[0.0, 0], [0.0, 0]];
        foreach ($this->totals($this->ws, $this->we) as $k => $v) {
            $i = $d['trainers'][$k]['external'] ? 1 : 0;
            $sum[$i][0] += $v['rsum'];
            $sum[$i][1] += $v['rn'];
        }
        return [$sum[0][1] ? round($sum[0][0] / $sum[0][1], 1) : null, $sum[1][1] ? round($sum[1][0] / $sum[1][1], 1) : null];
    }

    /**
     * KPIs and overview charts.
     *
     * @return array
     */
    public function overview(): array {
        $cur = $this->headline($this->ws, $this->we);
        $prev = $this->prev ? $this->headline($this->prev[0], $this->prev[1]) : null;
        $spark = ['internal' => [], 'external' => [], 'sessions' => [], 'hours' => [], 'attendance' => [], 'rating' => []];
        foreach ($this->buckets as $b) {
            $h = $this->headline($b['start'], $b['end']);
            foreach ($spark as $k => $unused) {
                $spark[$k][] = $h[$k];
            }
        }
        $kpis = [];
        foreach (['internal', 'external', 'sessions'] as $k) {
            $kpis[$k] = $this->kpi($cur[$k], $prev ? $prev[$k] : null, $spark[$k]);
        }
        $kpis['hours'] = $this->kpi(round($cur['hours']), $prev ? round($prev['hours']) : null, $spark['hours']);
        $kpis['rating'] = $this->kpi($cur['rating'], $prev && $prev['rn'] ? $prev['rating'] : null, $spark['rating']);
        $kpis['rating']['display'] = $cur['rn'] ? number_format($cur['rating'], 1) : '–';
        $kpis['attendance'] = $this->kpi($cur['attendance'], $prev && $prev['marked'] ? $prev['attendance'] : null,
            $spark['attendance'], 'pct');
        if (!$cur['marked']) {
            $kpis['attendance']['display'] = '–';
        }

        $d = $this->data();
        $t = $this->totals($this->ws, $this->we);
        // Rating distribution of trainers.
        $buckets = ['< 3.0' => 0, '3.0–3.4' => 0, '3.5–3.9' => 0, '4.0–4.4' => 0, '4.5–5.0' => 0];
        foreach ($t as $v) {
            if (!$v['rn']) {
                continue;
            }
            $r = $v['rsum'] / $v['rn'];
            $b = $r < 3 ? '< 3.0' : ($r < 3.5 ? '3.0–3.4' : ($r < 4 ? '3.5–3.9' : ($r < 4.5 ? '4.0–4.4' : '4.5–5.0')));
            $buckets[$b]++;
        }
        // Hours by trainer.
        uasort($t, function($a, $b) {
            return $b['hours'] <=> $a['hours'];
        });
        $hours = ['categories' => [], 'series' => [['label' => self::s('an_trainer_hours'), 'color' => 'chart1',
            'values' => []]]];
        foreach (array_slice($t, 0, 8, true) as $k => $v) {
            $hours['categories'][] = $d['trainers'][$k]['name'];
            $hours['series'][0]['values'][] = round($v['hours'], 1);
        }
        // Sessions by trainer type.
        $bytype = [0, 0];
        $seen = [];
        foreach ($d['deliveries'] as $x) {
            if ($x['start'] < $this->ws || $x['start'] > $this->upper($this->we) || isset($seen[$x['id']])) {
                continue;
            }
            $ext = null;
            foreach ($x['trainers'] as $k) {
                if (isset($d['trainers'][$k])) {
                    $ext = $ext || $d['trainers'][$k]['external'];
                }
            }
            if ($ext === null) {
                continue;
            }
            $seen[$x['id']] = true;
            $bytype[$ext ? 1 : 0]++;
        }
        $s = function($k) {
            return self::s($k);
        };
        return [
            'kpis' => $kpis,
            'charts' => [
                ['title' => $s('an_trainer_chart_rating'), 'info' => $s('an_trainer_chart_rating_info'), 'chart' => 'vbar',
                    'height' => 270, 'data' => ['categories' => array_keys($buckets), 'series' => [
                        ['label' => $s('an_trainer_trainers'), 'color' => 'chart1', 'values' => array_values($buckets)]]],
                    'opts' => ['nolegend' => true, 'barwidth' => 22]],
                ['title' => $s('an_trainer_chart_hours'), 'info' => $s('an_trainer_chart_hours_info'), 'chart' => 'hbar',
                    'height' => 270, 'data' => $hours, 'opts' => []],
                ['title' => $s('an_trainer_chart_type'), 'info' => $s('an_trainer_chart_type_info'), 'chart' => 'vbar',
                    'height' => 270, 'data' => ['categories' => [$s('internal'), $s('external')], 'series' => [
                        ['label' => $s('an_trainer_sessions'), 'color' => 'chart2', 'values' => $bytype]]],
                    'opts' => ['nolegend' => true, 'barwidth' => 22]],
            ],
            'refreshed' => userdate(time(), get_string('strftimedatetimeshort', 'core_langconfig')),
        ];
    }

    /**
     * Drill-down levels: Department -> Trainers.
     *
     * @param array $path
     * @return array
     */
    public function level(array $path): array {
        $d = $this->data();
        $t = $this->totals($this->ws, $this->we);
        $levels = [self::s('an_lvl_department'), self::s('an_lvl_trainer')];
        $path = array_slice($path, 0, 1);
        $info = $this->levelinfo($levels, $path, array_map([self::class, 'keyname'], $path));
        // Zones on the 0-100 bar (rating x 20): < 3 / 5 Alarming, 3 / 5 – 4 / 5 Moderate, >= 4 / 5 On Target.
        $ratingopts = ['scale' => 5, 'decimals' => 1, 'suffix' => ' / 5', 'nodatalabel' => self::s('norating'),
            'low' => 60, 'goal' => 80];

        if (!$path) {
            $groups = [];
            foreach ($d['trainers'] as $k => $tr) {
                $g = $tr['dept'] !== '' ? $tr['dept'] : self::NONE;
                if (!isset($groups[$g])) {
                    $groups[$g] = ['trainers' => 0, 'sessions' => 0, 'hours' => 0.0, 'rsum' => 0.0, 'rn' => 0,
                        'present' => 0, 'marked' => 0];
                }
                if (!isset($t[$k])) {
                    continue;
                }
                $groups[$g]['trainers']++;
                $groups[$g]['sessions'] += $t[$k]['sessions'];
                $groups[$g]['hours'] += $t[$k]['hours'];
                $groups[$g]['rsum'] += $t[$k]['rsum'];
                $groups[$g]['rn'] += $t[$k]['rn'];
                $groups[$g]['present'] += $t[$k]['present'];
                $groups[$g]['marked'] += $t[$k]['marked'];
            }
            $rows = [];
            foreach ($groups as $g => $v) {
                if (!$v['trainers']) {
                    continue;
                }
                $rows[] = ['key' => (string)$g, 'name' => self::keyname($g), 'trainers' => $v['trainers'],
                    'sessions' => $v['sessions'], 'hours' => round($v['hours'], 1),
                    'present' => $v['marked'] ? $v['present'] : null, 'attpct' => self::attpct($v['present'], $v['marked']),
                    'rating' => $v['rn'] ? round($v['rsum'] / $v['rn'], 1) : null];
            }
            usort($rows, function($a, $b) {
                return $b['sessions'] <=> $a['sessions'];
            });
            $chart = array_map(function($r) {
                return ['label' => $r['name'], 'value' => $r['rating'] === null ? null : $r['rating'] * 20,
                    'meta' => [['label' => self::s('an_trainer_trainers'), 'value' => $r['trainers']],
                        ['label' => self::s('an_trainer_sessions'), 'value' => $r['sessions']]]];
            }, $rows);
            return $info + [
                'blocks' => [self::zonechart(self::s('an_trainer_bydept_overview'), self::s('an_trainer_zone_info'), $chart,
                    self::s('an_trainer_avgrating'), $ratingopts)],
                'table' => [
                    'title' => self::s('an_trainer_bydept'), 'info' => self::s('an_trainer_bydept_info'),
                    'columns' => [
                        self::col('name', 'lp_col_department', 'name'),
                        self::col('trainers', 'an_trainer_trainers'),
                        self::col('sessions', 'an_trainer_sessions', 'num', ['link' => 'detail']),
                        self::col('hours', 'an_trainer_col_hours', 'dec'),
                        self::col('present', 'an_trainer_col_attended', 'text'),
                        self::col('attpct', 'an_trainer_col_attpct', 'pct'),
                        self::col('rating', 'an_trainer_avgrating', 'dec'),
                        self::actioncol('next', 'lp_viewmore'),
                    ],
                    'rows' => $rows,
                ],
            ];
        }

        $dept = $path[0];
        $rows = [];
        foreach ($d['trainers'] as $k => $tr) {
            $g = $tr['dept'] !== '' ? $tr['dept'] : self::NONE;
            if ($g !== $dept || !isset($t[$k])) {
                continue;
            }
            $v = $t[$k];
            $rows[] = ['key' => $k, 'name' => $tr['name'], 'designation' => $tr['designation'],
                'type' => self::s($tr['external'] ? 'external' : 'internal'), 'sessions' => $v['sessions'],
                'hours' => round($v['hours'], 1), 'users' => $v['attended'],
                'present' => $v['marked'] ? $v['present'] : null, 'attpct' => self::attpct($v['present'], $v['marked']),
                'rating' => $v['rn'] ? round($v['rsum'] / $v['rn'], 1) : null];
        }
        usort($rows, function($a, $b) {
            return $b['sessions'] <=> $a['sessions'];
        });
        $chart = array_map(function($r) {
            return ['label' => $r['name'], 'value' => $r['rating'] === null ? null : $r['rating'] * 20,
                'meta' => [['label' => self::s('an_trainer_sessions'), 'value' => $r['sessions']],
                    ['label' => self::s('an_trainer_col_hours'), 'value' => $r['hours']]]];
        }, $rows);
        return $info + [
            'blocks' => [self::zonechart(self::s('an_trainer_trainers_overview', self::keyname($dept)),
                self::s('an_trainer_zone_info'), $chart, self::s('an_trainer_avgrating'), $ratingopts)],
            'table' => [
                'title' => self::s('an_trainer_trainersof', self::keyname($dept)), 'info' => self::s('an_trainer_trainers_info'),
                'columns' => [
                    self::col('name', 'an_trainer_col_trainer', 'name'),
                    self::col('designation', 'lp_col_designation', 'text'),
                    self::col('type', 'an_trainer_col_type', 'text'),
                    self::col('sessions', 'an_trainer_sessions', 'num', ['link' => 'detail']),
                    self::col('hours', 'an_trainer_col_hours', 'dec'),
                    self::col('users', 'an_trainer_col_users'),
                    self::col('present', 'an_trainer_col_attended', 'text'),
                    self::col('attpct', 'an_trainer_col_attpct', 'pct'),
                    self::col('rating', 'an_trainer_col_rating', 'dec'),
                    self::actioncol('detail', 'lp_viewdetail'),
                ],
                'rows' => $rows,
                'filters' => [['field' => 'type', 'label' => self::s('an_trainer_col_type')]],
            ],
        ];
    }

    /**
     * Sessions-delivered popup.
     *
     * @param string $id
     * @param array $path
     * @param string $key
     * @return array
     */
    public function popup(string $id, array $path, string $key): array {
        $d = $this->data();
        if (!$path) {
            // Department level: the session count opens the sessions of every trainer of the department.
            return $this->deptpopup($key);
        }
        if (!isset($d['trainers'][$key])) {
            throw new \moodle_exception('invalidrecord', 'error');
        }
        $tr = $d['trainers'][$key];
        $t = $this->totals($this->ws, $this->we)[$key] ?? ['sessions' => 0, 'hours' => 0, 'attended' => 0, 'rn' => 0,
            'rsum' => 0, 'present' => 0, 'marked' => 0];
        $rating = $t['rn'] ? round($t['rsum'] / $t['rn'], 1) : null;
        $rows = [];
        $now = time();
        $list = array_filter($d['deliveries'], function($x) use ($key) {
            return in_array($key, $x['trainers'], true) && $x['start'] >= $this->ws;
        });
        usort($list, function($a, $b) {
            return $b['start'] <=> $a['start'];
        });
        foreach ($list as $x) {
            $done = $x['start'] <= $now;
            $rows[] = [$x['name'], $x['mode'], userdate($x['start'], get_string('strftimedatefullshort', 'core_langconfig')),
                self::badge(self::s($done ? 'ts_ss_completed' : 'ts_ss_upcoming'), $done ? 'ss-completed' : 'ss-upcoming'),
                $x['rating'] === null ? '—' : number_format($x['rating'], 1), (string)$x['attended'],
                $x['present'] === null ? '—' : $x['present'] . ' / ' . $x['marked']];
        }
        $meta = array_filter([self::s($tr['external'] ? 'an_trainer_external' : 'an_trainer_internal'), $tr['designation'],
            $tr['organisation'] ?? '', $rating === null ? '' : self::s('an_trainer_avgrating_is', number_format($rating, 1))]);
        return [
            'title' => self::s('an_trainer_popup', $tr['name']),
            'desc' => implode(' · ', $meta),
            'size' => 'lg',
            'stats' => [
                ['label' => self::s('an_trainer_sessions'), 'value' => (string)$t['sessions'], 'icon' => 'sessions'],
                ['label' => self::s('an_trainer_col_hours'), 'value' => (string)round($t['hours'], 1), 'icon' => 'hours',
                    'tone' => 'info'],
                ['label' => self::s('an_trainer_col_users'), 'value' => (string)$t['attended'], 'icon' => 'users',
                    'tone' => 'success'],
                ['label' => self::s('an_trainer_col_attpct'), 'value' => $t['marked'] ?
                    format_float(self::attpct($t['present'], $t['marked']), 1) . '%' : '–',
                    'icon' => 'attended', 'tone' => 'info'],
                ['label' => self::s('an_trainer_avgrating'), 'value' => $rating === null ? '–' : number_format($rating, 1) . ' / 5',
                    'icon' => 'rating', 'tone' => 'accent'],
            ],
            'table' => ['heads' => [
                ['label' => self::s('an_trainer_col_session')], ['label' => self::s('td_f_mode')],
                ['label' => self::s('td_f_date')], ['label' => self::s('ts_col_sessstatus')],
                ['label' => self::s('an_trainer_col_rating'), 'info' => self::s('an_trainer_col_rating_info')],
                ['label' => self::s('an_trainer_col_users')],
                ['label' => self::s('an_trainer_col_attended'), 'info' => self::s('an_trainer_col_attended_info')],
            ], 'rows' => $rows],
        ];
    }

    /**
     * Sessions delivered by the trainers of a department (session count of the department table).
     *
     * @param string $dept department key (self::NONE = not set)
     * @return array
     */
    protected function deptpopup(string $dept): array {
        $d = $this->data();
        $keys = [];
        foreach ($d['trainers'] as $k => $tr) {
            if (($tr['dept'] !== '' ? $tr['dept'] : self::NONE) === $dept) {
                $keys[$k] = true;
            }
        }
        $all = $this->totals($this->ws, $this->we);
        $t = ['sessions' => 0, 'hours' => 0.0, 'attended' => 0, 'rsum' => 0.0, 'rn' => 0, 'present' => 0, 'marked' => 0];
        $trainers = 0;
        foreach ($keys as $k => $unused) {
            if (isset($all[$k])) {
                $trainers++;
                foreach (['sessions', 'hours', 'attended', 'rsum', 'rn', 'present', 'marked'] as $f) {
                    $t[$f] += $all[$k][$f];
                }
            }
        }
        $rating = $t['rn'] ? round($t['rsum'] / $t['rn'], 1) : null;
        $to = $this->upper($this->we);
        $list = array_filter($d['deliveries'], function($x) use ($keys, $to) {
            return $x['start'] >= $this->ws && $x['start'] <= $to && array_intersect_key(array_flip($x['trainers']), $keys);
        });
        usort($list, function($a, $b) {
            return $b['start'] <=> $a['start'];
        });
        $rows = [];
        foreach ($list as $x) {
            $names = [];
            $types = [];
            foreach ($x['trainers'] as $k) {
                if (isset($keys[$k])) {
                    $names[] = $d['trainers'][$k]['name'];
                    $types[$d['trainers'][$k]['external'] ? 'external' : 'internal'] = true;
                }
            }
            $rows[] = [$x['name'], implode(', ', $names), implode(' / ', array_map(function($k) {
                    return self::s($k);
                }, array_keys($types))), $x['mode'],
                userdate($x['start'], get_string('strftimedatefullshort', 'core_langconfig')),
                $x['rating'] === null ? '—' : number_format($x['rating'], 1), (string)$x['attended'],
                $x['present'] === null ? '—' : $x['present'] . ' / ' . $x['marked']];
        }
        return [
            'title' => self::s('an_trainer_deptpopup', self::keyname($dept)),
            'desc' => self::s('an_trainer_deptpopup_info'),
            'size' => 'lg',
            'stats' => [
                ['label' => self::s('an_trainer_sessions'), 'value' => (string)$t['sessions'], 'icon' => 'sessions'],
                ['label' => self::s('an_trainer_col_hours'), 'value' => (string)round($t['hours'], 1), 'icon' => 'hours',
                    'tone' => 'info'],
                ['label' => self::s('an_trainer_col_users'), 'value' => (string)$t['attended'], 'icon' => 'users',
                    'tone' => 'success'],
                ['label' => self::s('an_trainer_col_attpct'), 'value' => $t['marked'] ?
                    format_float(self::attpct($t['present'], $t['marked']), 1) . '%' : '–',
                    'icon' => 'attended', 'tone' => 'info'],
                ['label' => self::s('an_trainer_avgrating'), 'value' => $rating === null ? '–' : number_format($rating, 1) . ' / 5',
                    'icon' => 'rating', 'tone' => 'accent'],
            ],
            'table' => ['heads' => [
                ['label' => self::s('an_trainer_col_session')], ['label' => self::s('an_trainer_col_trainer')],
                ['label' => self::s('an_trainer_col_type')], ['label' => self::s('td_f_mode')],
                ['label' => self::s('td_f_date')],
                ['label' => self::s('an_trainer_col_rating'), 'info' => self::s('an_trainer_col_rating_info')],
                ['label' => self::s('an_trainer_col_users')],
                ['label' => self::s('an_trainer_col_attended'), 'info' => self::s('an_trainer_col_attended_info')],
            ], 'rows' => $rows],
        ];
    }
}
