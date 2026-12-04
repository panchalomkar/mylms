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
 * Learning Performance Configuration (learning score components + weightages) and External Business KPI Configuration
 * (KPIs per department + designation, measurements fed by CSV upload or API).
 *
 * Measurements are matched to LMS users by username. A row is rejected when the username does not exist (or the user
 * is suspended), the KPI is not configured for the user's department + designation, the date or the values are invalid,
 * or the date is before the KPI's "Effective from" month. Rejected rows are kept with the upload batch.
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class kpiconfig {
    /** KPI units. */
    const UNITS = ['number', 'percentage', 'currency', 'rating', 'duration'];
    /** Data sources. */
    const SOURCES = ['api', 'csv'];
    /** Measurement frequencies. */
    const FREQUENCIES = ['monthly', 'quarterly', 'halfyearly', 'yearly'];
    /** Learning score components. */
    const COMPONENTS = ['assessment', 'assignment', 'roleplay', 'scorm', 'ojt', 'skillgap'];
    /** Default learning score weights. */
    const DEFAULTWEIGHTS = ['assessment' => 40, 'assignment' => 20, 'roleplay' => 20, 'scorm' => 0, 'ojt' => 20, 'skillgap' => 0];
    /** CSV columns (template). */
    const CSVCOLUMNS = ['kpi_name', 'username', 'pre_value', 'post_value', 'measurement_date'];
    /** Max rejected rows kept per batch. */
    const MAXREJECTS = 2000;

    /**
     * Predefined KPIs by department keyword: [name, unit, direction].
     *
     * @return array
     */
    public static function catalog(): array {
        return [
            'sales' => [['Sales Pipeline', 'currency', 'higher'], ['Sales Closure', 'number', 'higher'],
                ['Conversion Rate', 'percentage', 'higher'], ['Revenue', 'currency', 'higher'],
                ['Team Revenue', 'currency', 'higher'], ['Avg Deal Size', 'currency', 'higher']],
            'hr' => [['Time to Hire', 'duration', 'lower'], ['Offer Acceptance Rate', 'percentage', 'higher'],
                ['Employee Retention', 'percentage', 'higher']],
            'human' => [['Time to Hire', 'duration', 'lower'], ['Offer Acceptance Rate', 'percentage', 'higher'],
                ['Employee Retention', 'percentage', 'higher']],
            'finance' => [['Processing Error Rate', 'percentage', 'lower'], ['Invoices Processed', 'number', 'higher'],
                ['Days Sales Outstanding', 'duration', 'lower']],
            'operation' => [['Productivity', 'percentage', 'higher'], ['Order Turnaround Time', 'duration', 'lower']],
            'it' => [['Tickets Resolved', 'number', 'higher'], ['SLA Compliance', 'percentage', 'higher']],
            'marketing' => [['Leads Generated', 'number', 'higher'], ['Lead Conversion Rate', 'percentage', 'higher']],
            'supply' => [['Order Turnaround Time', 'duration', 'lower'], ['On-time Delivery', 'percentage', 'higher']],
            'manufactur' => [['Defect Rate', 'percentage', 'lower'], ['Units Produced', 'number', 'higher']],
            'compliance' => [['Audit Score', 'percentage', 'higher']],
            'legal' => [['Contracts Reviewed', 'number', 'higher'], ['SLA Compliance', 'percentage', 'higher']],
            'customer' => [['CSAT Score', 'rating', 'higher'], ['First Call Resolution', 'percentage', 'higher'],
                ['Average Handling Time', 'duration', 'lower']],
            'support' => [['CSAT Score', 'rating', 'higher'], ['First Call Resolution', 'percentage', 'higher'],
                ['Average Handling Time', 'duration', 'lower']],
        ];
    }

    /**
     * Predefined KPIs for a department name.
     *
     * @param string $department
     * @return array [[name, unit, direction]]
     */
    public static function predefined(string $department): array {
        $d = ' ' . \core_text::strtolower($department) . ' ';
        $out = [];
        foreach (self::catalog() as $k => $list) {
            $hit = strlen($k) <= 3 ? preg_match('/[^a-z]' . preg_quote($k, '/') . '[^a-z]/', $d) : strpos($d, $k) !== false;
            if ($hit) {
                foreach ($list as $item) {
                    $out[\core_text::strtolower($item[0])] = $item;
                }
            }
        }
        return array_values($out);
    }

    /**
     * Lang string.
     *
     * @param string $k
     * @param mixed $a
     * @return string
     */
    protected static function s(string $k, $a = null): string {
        return get_string($k, 'local_businessintelligence', $a);
    }

    /**
     * Normalised group key.
     *
     * @param string $dept
     * @param string $desig
     * @return string
     */
    public static function gkey(string $dept, string $desig): string {
        return \core_text::strtolower(trim($dept)) . '|' . \core_text::strtolower(trim($desig));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Learning score configuration.
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Learning score weights (0 = component disabled).
     *
     * @return array component => weight
     */
    public static function weights(): array {
        $w = array_fill_keys(self::COMPONENTS, 0);
        $raw = get_config('local_businessintelligence', 'lsweights');
        if ($raw === false || trim((string)$raw) === '') {
            return self::DEFAULTWEIGHTS;
        }
        foreach (explode(',', (string)$raw) as $part) {
            [$k, $v] = array_map('trim', explode(':', $part) + [1 => 0]);
            if (isset($w[$k])) {
                $w[$k] = max(0, (float)$v);
            }
        }
        return $w;
    }

    /**
     * Validate and save learning score weights.
     *
     * @param array $enabled component => bool
     * @param array $weights component => weight
     * @return string error ('' = saved)
     */
    public static function save_weights(array $enabled, array $weights): string {
        $out = [];
        $total = 0;
        $n = 0;
        foreach (self::COMPONENTS as $c) {
            $on = !empty($enabled[$c]);
            $w = $on ? (float)($weights[$c] ?? 0) : 0;
            if ($on && ($w <= 0 || $w > 100 || abs($w - round($w)) > 0.001)) {
                return self::s('pc_err_weight', self::s('an_outcome_comp_' . $c));
            }
            $out[] = $c . ':' . (int)round($w);
            $total += (int)round($w);
            $n += $on ? 1 : 0;
        }
        if (!$n) {
            return self::s('pc_err_nocomponent');
        }
        if ($total !== 100) {
            return self::s('pc_err_total', $total);
        }
        set_config('lsweights', implode(',', $out), 'local_businessintelligence');
        set_config('lsweightssaved', time(), 'local_businessintelligence');
        return '';
    }

    // ---------------------------------------------------------------------------------------------------------------
    // KPI definitions.
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * KPIs of a department + designation.
     *
     * @param string $dept
     * @param string $desig
     * @return \stdClass[]
     */
    public static function defs(string $dept, string $desig): array {
        $all = self::all_defs();
        return $all[self::gkey($dept, $desig)] ?? [];
    }

    /**
     * All KPI definitions by group key.
     *
     * @return array gkey => [id => def]
     */
    public static function all_defs(): array {
        global $DB;
        if (self::$cache !== null) {
            return self::$cache;
        }
        self::$cache = [];
        if (!$DB->get_manager()->table_exists('local_bi_kpi_def')) {
            return self::$cache;
        }
        foreach ($DB->get_records('local_bi_kpi_def', null, 'sortorder, id') as $d) {
            $d->courselist = self::decode_courses($d->courses);
            self::$cache[self::gkey($d->department, $d->designation)][(int)$d->id] = $d;
        }
        return self::$cache;
    }

    /** @var array|null definitions by group key (per request) */
    protected static $cache = null;

    /**
     * Forget cached definitions (after a change).
     */
    public static function reset(): void {
        self::$cache = null;
    }

    /**
     * Decode relevant courses.
     *
     * @param string|null $json
     * @return array [[id, w]]
     */
    public static function decode_courses(?string $json): array {
        $list = json_decode((string)$json, true);
        $out = [];
        foreach (is_array($list) ? $list : [] as $c) {
            if (!empty($c['id'])) {
                $out[] = ['id' => (int)$c['id'], 'w' => isset($c['w']) ? (float)$c['w'] : null];
            }
        }
        return $out;
    }

    /**
     * Courses that can be mapped: id => [fullname, shortname].
     *
     * @return array
     */
    public static function course_options(): array {
        global $DB;
        $out = [];
        foreach ($DB->get_records_select('course', 'id <> ?', [SITEID], 'fullname', 'id, fullname, shortname, idnumber, category') as $c) {
            $out[(int)$c->id] = ['id' => (int)$c->id, 'name' => format_string($c->fullname, true, ['escape' => false]),
                'code' => $c->idnumber !== '' ? $c->idnumber : $c->shortname, 'cat' => (int)$c->category];
        }
        return $out;
    }

    /**
     * Course categories that hold at least one mappable course: [{id, name}] (nested names joined with " / ").
     *
     * @param array $courses from course_options()
     * @return array
     */
    public static function course_categories(array $courses): array {
        $used = [];
        foreach ($courses as $c) {
            $used[$c['cat']] = true;
        }
        $out = [];
        foreach (\core_course_category::make_categories_list() as $id => $name) {
            if (isset($used[$id])) {
                $out[] = ['id' => (int)$id, 'name' => $name];
            }
        }
        return $out;
    }

    /**
     * Parse a number typed by a person ("82,000", "₹ 50000", "27%").
     *
     * @param mixed $v
     * @return float|null|false null = empty, false = invalid
     */
    public static function number($v) {
        $v = trim(str_replace([',', ' ', '₹', '%', "\u{00A0}"], '', (string)$v));
        if ($v === '') {
            return null;
        }
        return is_numeric($v) ? (float)$v : false;
    }

    /**
     * Validate a KPI definition.
     *
     * @param array $d raw input
     * @param string $dept
     * @param string $desig
     * @param int $id existing id (0 = new)
     * @return array [record, errors]
     */
    public static function validate_def(array $d, string $dept, string $desig, int $id = 0): array {
        $e = [];
        $name = trim(clean_param((string)($d['name'] ?? ''), PARAM_TEXT));
        if ($name === '') {
            $e['name'] = self::s('pc_err_kpiname');
        } else if (\core_text::strlen($name) > 100) {
            $e['name'] = self::s('td_err_toolong');
        } else {
            foreach (self::defs($dept, $desig) as $other) {
                if ((int)$other->id !== $id && \core_text::strtolower($other->name) === \core_text::strtolower($name)) {
                    $e['name'] = self::s('pc_err_kpidup', $name);
                }
            }
        }
        $unit = in_array($d['unit'] ?? '', self::UNITS, true) ? $d['unit'] : 'number';
        $src = in_array($d['datasource'] ?? '', self::SOURCES, true) ? $d['datasource'] : 'api';
        $freq = in_array($d['frequency'] ?? '', self::FREQUENCIES, true) ? $d['frequency'] : 'monthly';
        $dir = ($d['direction'] ?? '') === 'lower' ? 'lower' : 'higher';
        $nums = [];
        foreach (['prevalue', 'postvalue', 'target'] as $k) {
            $nums[$k] = self::number($d[$k] ?? '');
            if ($nums[$k] === false) {
                $e[$k] = self::s('td_err_number');
                $nums[$k] = null;
            }
        }
        $from = trim((string)($d['effectivefrom'] ?? ''));
        if ($from !== '' && !preg_match('/^(19|20)\d\d-(0[1-9]|1[0-2])$/', $from)) {
            $e['effectivefrom'] = self::s('td_err_period');
        }
        // Relevant courses: [{id, w}].
        $courses = [];
        $opts = self::course_options();
        foreach (self::decode_courses((string)($d['courses'] ?? '')) as $c) {
            if (isset($opts[$c['id']])) {
                $courses[$c['id']] = $c;
            }
        }
        $courses = array_values($courses);
        $useweights = !empty($d['useweights']) && count($courses) >= 2;
        if ($useweights) {
            $sum = 0;
            foreach ($courses as $c) {
                if ($c['w'] === null || $c['w'] <= 0) {
                    $e['courses'] = self::s('pc_err_courseweight');
                }
                $sum += (float)$c['w'];
            }
            if (!isset($e['courses']) && abs($sum - 100) > 0.01) {
                $e['courses'] = self::s('pc_err_coursetotal', round($sum, 1));
            }
        } else {
            foreach ($courses as &$c) {
                $c['w'] = null;
            }
            unset($c);
        }
        return [[
            'department' => trim($dept), 'designation' => trim($desig), 'name' => $name, 'unit' => $unit,
            'datasource' => $src, 'prevalue' => $nums['prevalue'], 'postvalue' => $nums['postvalue'],
            'target' => $nums['target'], 'frequency' => $freq, 'direction' => $dir,
            'effectivefrom' => $from !== '' ? $from : null,
            'courses' => json_encode(array_map(function($c) {
                return $c['w'] === null ? ['id' => $c['id']] : ['id' => $c['id'], 'w' => round($c['w'], 2)];
            }, $courses)), 'useweights' => $useweights ? 1 : 0,
        ], $e];
    }

    /**
     * Save a KPI definition.
     *
     * @param array $rec
     * @param int $id
     * @return int id
     */
    public static function save_def(array $rec, int $id = 0): int {
        global $DB, $USER;
        $rec['timemodified'] = time();
        $rec['usermodified'] = (int)$USER->id;
        if ($id) {
            $old = $DB->get_record('local_bi_kpi_def', ['id' => $id], '*', MUST_EXIST);
            $rec['id'] = $id;
            $DB->update_record('local_bi_kpi_def', (object)$rec);
            if ($old->name !== $rec['name']) {
                // Keep the measurements of a renamed KPI with it.
                $DB->set_field('local_bi_kpi_value', 'kpi', $rec['name'], ['kpidefid' => $id]);
            }
            $DB->execute("UPDATE {local_bi_kpi_value} SET unit = ?, direction = ? WHERE kpidefid = ?",
                [self::unitlabel($rec['unit']), $rec['direction'], $id]);
        } else {
            $rec['timecreated'] = time();
            $rec['sortorder'] = (int)$DB->get_field_sql("SELECT COALESCE(MAX(sortorder), 0) + 1 FROM {local_bi_kpi_def}
                                                          WHERE department = ? AND designation = ?",
                [$rec['department'], $rec['designation']]);
            $id = (int)$DB->insert_record('local_bi_kpi_def', (object)$rec);
        }
        self::reset();
        return $id;
    }

    /**
     * Delete a KPI definition (its measurements stay, unlinked).
     *
     * @param int $id
     */
    public static function delete_def(int $id): void {
        global $DB;
        $DB->delete_records('local_bi_kpi_def', ['id' => $id]);
        $DB->set_field('local_bi_kpi_value', 'kpidefid', 0, ['kpidefid' => $id]);
        self::reset();
    }

    /**
     * Unit label stored with measurements (understood by outcomepage::fmtvalue()).
     *
     * @param string $unit
     * @return string
     */
    public static function unitlabel(string $unit): string {
        return ['currency' => '₹', 'percentage' => '%', 'number' => 'number', 'rating' => 'rating',
            'duration' => 'duration'][$unit] ?? $unit;
    }

    /**
     * Format a value for a KPI unit.
     *
     * @param float|null $v
     * @param string $unit
     * @param bool $full no lakh / crore shortening
     * @return string
     */
    public static function fmt(?float $v, string $unit, bool $full = false): string {
        if ($v === null) {
            return '—';
        }
        switch ($unit) {
            case 'currency':
                if (!$full && abs($v) >= 10000000) {
                    return '₹' . round($v / 10000000, 1) . 'Cr';
                }
                if (!$full && abs($v) >= 100000) {
                    return '₹' . round($v / 100000, 1) . 'L';
                }
                return '₹' . number_format($v, abs($v - round($v)) > 0.004 ? 2 : 0);
            case 'percentage':
                return number_format($v, 1) . '%';
            case 'rating':
                return number_format($v, 1);
            default:
                return number_format($v, abs($v - round($v)) > 0.004 ? 2 : 0);
        }
    }

    /**
     * Performance change % between two values (sign flipped when lower is better).
     *
     * @param float|null $pre
     * @param float|null $post
     * @param string $direction
     * @return float|null
     */
    public static function change(?float $pre, ?float $post, string $direction): ?float {
        if ($pre === null || $post === null || abs($pre) < 1e-9) {
            return null;
        }
        $c = ($post - $pre) * 100 / abs($pre);
        return round($direction === 'lower' ? -$c : $c, 1);
    }

    /**
     * Achievement % of a value against the target.
     *
     * @param float|null $value
     * @param float|null $target
     * @param string $direction
     * @return float|null
     */
    public static function achievement(?float $value, ?float $target, string $direction): ?float {
        if ($value === null || $target === null || abs($target) < 1e-9) {
            return null;
        }
        if ($direction === 'lower') {
            return abs($value) < 1e-9 ? null : round($target * 100 / $value);
        }
        return round($value * 100 / $target);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Measurements (CSV / API).
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Parse a measurement date (YYYY-MM-DD, YYYY-MM, DD-MM-YYYY, DD/MM/YYYY).
     *
     * @param string $v
     * @return int|null timestamp (midday, server time) or null
     */
    public static function parse_date(string $v): ?int {
        $v = trim($v);
        if (preg_match('/^(\d{4})-(\d{1,2})(?:-(\d{1,2}))?$/', $v, $m)) {
            [$y, $mo, $d] = [(int)$m[1], (int)$m[2], isset($m[3]) ? (int)$m[3] : 1];
        } else if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $v, $m)) {
            [$y, $mo, $d] = [(int)$m[3], (int)$m[2], (int)$m[1]];
        } else {
            return null;
        }
        if ($y < 1990 || $y > 2100 || !checkdate($mo, $d, $y)) {
            return null;
        }
        return make_timestamp($y, $mo, $d, 12);
    }

    /**
     * Store measurement rows (CSV or API) after matching them to LMS users and configured KPIs.
     *
     * Row keys: username, kpi_name, measurement_date, and value or pre_value / post_value.
     *
     * @param array $rows list of [rowno, data]
     * @param string $source csv|api
     * @param string $filename
     * @return array ['ref', 'total', 'accepted', 'rejected', 'rejects' => [[row, username, kpi, date, reason]]]
     */
    public static function ingest(array $rows, string $source, string $filename = ''): array {
        global $DB, $USER;
        $ref = substr(md5(uniqid('', true)), 0, 16);
        $res = ['ref' => $ref, 'total' => 0, 'accepted' => 0, 'rejected' => 0, 'rejects' => []];
        $reject = function($rowno, $d, $reason) use (&$res) {
            $res['rejected']++;
            if (count($res['rejects']) < self::MAXREJECTS) {
                $res['rejects'][] = [$rowno, (string)($d['username'] ?? ''), (string)($d['kpi_name'] ?? ''),
                    (string)($d['measurement_date'] ?? ''), $reason];
            }
        };
        // Users by username.
        $names = [];
        foreach ($rows as [, $d]) {
            $u = \core_text::strtolower(trim((string)($d['username'] ?? '')));
            if ($u !== '') {
                $names[$u] = true;
            }
        }
        $users = [];
        foreach (array_chunk(array_keys($names), 1000) as $chunk) {
            foreach ($DB->get_records_list('user', 'username', $chunk, '', 'id, username, suspended, deleted') as $u) {
                if (!$u->deleted) {
                    $users[\core_text::strtolower($u->username)] = $u;
                }
            }
        }
        $ids = array_map(function($u) {
            return (int)$u->id;
        }, $users);
        $depts = profile::values_for('department', $ids);
        $desigs = profile::values_for('designation', $ids);
        $srclabel = $source === 'api' ? 'API' : 'CSV';
        $transaction = $DB->start_delegated_transaction();
        foreach ($rows as [$rowno, $d]) {
            $res['total']++;
            $uname = \core_text::strtolower(trim((string)($d['username'] ?? '')));
            $kpiname = trim(clean_param((string)($d['kpi_name'] ?? ''), PARAM_TEXT));
            if ($uname === '') {
                $reject($rowno, $d, self::s('pc_rej_nouser'));
                continue;
            }
            $u = $users[$uname] ?? null;
            if (!$u) {
                $reject($rowno, $d, self::s('pc_rej_usernotfound', $uname));
                continue;
            }
            if ($u->suspended) {
                $reject($rowno, $d, self::s('pc_rej_suspended', $uname));
                continue;
            }
            if ($kpiname === '') {
                $reject($rowno, $d, self::s('pc_rej_nokpi'));
                continue;
            }
            $dept = $depts[(int)$u->id] ?? '';
            $desig = $desigs[(int)$u->id] ?? '';
            $def = null;
            foreach (self::defs($dept, $desig) as $cand) {
                if (\core_text::strtolower($cand->name) === \core_text::strtolower($kpiname)) {
                    $def = $cand;
                    break;
                }
            }
            if (!$def) {
                $reject($rowno, $d, self::s('pc_rej_kpinotconfigured', (object)['kpi' => $kpiname,
                    'group' => ($dept !== '' ? $dept : self::s('notset')) . ' → ' . ($desig !== '' ? $desig : self::s('notset'))]));
                continue;
            }
            $ts = self::parse_date((string)($d['measurement_date'] ?? ''));
            if ($ts === null) {
                $reject($rowno, $d, self::s('pc_rej_date'));
                continue;
            }
            $period = date('Y-m', $ts);
            if ($def->effectivefrom && $period < $def->effectivefrom) {
                $reject($rowno, $d, self::s('pc_rej_beforeeffective', $def->effectivefrom));
                continue;
            }
            $value = self::number($d['value'] ?? '');
            $pre = self::number($d['pre_value'] ?? '');
            $post = self::number($d['post_value'] ?? '');
            if ($value === false || $pre === false || $post === false) {
                $reject($rowno, $d, self::s('pc_rej_number'));
                continue;
            }
            if ($value === null && $pre === null && $post === null) {
                $reject($rowno, $d, self::s('pc_rej_novalue'));
                continue;
            }
            if (($pre === null) !== ($post === null) && $value === null) {
                $reject($rowno, $d, self::s('pc_rej_prepost'));
                continue;
            }
            $DB->delete_records('local_bi_kpi_value', ['userid' => $u->id, 'kpi' => $def->name, 'period' => $period]);
            $DB->insert_record('local_bi_kpi_value', (object)[
                'employeeid' => $u->username, 'userid' => (int)$u->id, 'kpi' => $def->name, 'period' => $period,
                'value' => $value !== null ? $value : $post, 'unit' => self::unitlabel($def->unit),
                'direction' => $def->direction, 'source' => $srclabel, 'batchid' => $ref, 'timecreated' => time(),
                'kpidefid' => (int)$def->id, 'prevalue' => $pre, 'postvalue' => $post, 'mdate' => $ts,
            ]);
            $res['accepted']++;
        }
        $DB->insert_record('local_bi_kpi_batch', (object)[
            'ref' => $ref, 'source' => $source === 'api' ? 'api' : 'csv',
            'filename' => \core_text::substr($filename, 0, 255), 'total' => $res['total'], 'accepted' => $res['accepted'],
            'rejected' => $res['rejected'], 'rejects' => json_encode($res['rejects']), 'userid' => (int)$USER->id,
            'timecreated' => time(),
        ]);
        $transaction->allow_commit();
        return $res;
    }

    /**
     * Read an uploaded measurements CSV.
     *
     * Columns (header names are matched loosely): kpi_name (or kpi), username (or employee_id), measurement_date
     * (or date / period), and value or pre_value + post_value.
     *
     * @param string $path
     * @return array [rows => [[rowno, data]], fatal => string]
     */
    public static function read_csv(string $path): array {
        $content = file_get_contents($path);
        if ($content === false || trim($content) === '') {
            return ['rows' => [], 'fatal' => self::s('td_err_csvempty')];
        }
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $lines = preg_split('/\r\n|\r|\n/', $content);
        $delim = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' :
            (substr_count($lines[0], "\t") > substr_count($lines[0], ',') ? "\t" : ',');
        $aliases = [
            'kpi_name' => ['kpi_name', 'kpiname', 'kpi', 'kpi_id'],
            'username' => ['username', 'user_name', 'employee_id', 'employeeid', 'emp_id', 'user'],
            'measurement_date' => ['measurement_date', 'date', 'period', 'measurementdate', 'measurement_period'],
            'value' => ['value', 'kpi_value'],
            'pre_value' => ['pre_value', 'prevalue', 'pre', 'pre_training_value', 'pre_training'],
            'post_value' => ['post_value', 'postvalue', 'post', 'post_training_value', 'post_training'],
        ];
        $header = array_map(function($h) {
            return trim(preg_replace('/[^a-z0-9]+/', '_', \core_text::strtolower(trim($h))), '_');
        }, str_getcsv(array_shift($lines), $delim));
        $map = [];
        foreach ($aliases as $key => $names) {
            foreach ($header as $i => $h) {
                if (in_array($h, $names, true) && !isset($map[$key])) {
                    $map[$key] = $i;
                }
            }
        }
        $missing = array_diff(['kpi_name', 'username', 'measurement_date'], array_keys($map));
        if (!isset($map['value']) && !(isset($map['pre_value']) && isset($map['post_value']))) {
            $missing[] = 'pre_value + post_value';
        }
        if ($missing) {
            return ['rows' => [], 'fatal' => self::s('td_err_csvheader', implode(', ', $missing))];
        }
        $rows = [];
        $rowno = 1;
        foreach ($lines as $line) {
            $rowno++;
            if (trim($line) === '') {
                continue;
            }
            if (count($rows) >= 20000) {
                break;
            }
            $cells = str_getcsv($line, $delim);
            $d = [];
            foreach ($map as $key => $i) {
                $d[$key] = trim((string)($cells[$i] ?? ''));
            }
            $rows[] = [$rowno, $d];
        }
        if (!$rows) {
            return ['rows' => [], 'fatal' => self::s('td_err_csvempty')];
        }
        return ['rows' => $rows, 'fatal' => ''];
    }

    /**
     * Recent upload batches.
     *
     * @param int $limit
     * @return array
     */
    public static function batches(int $limit = 10): array {
        global $DB;
        if (!$DB->get_manager()->table_exists('local_bi_kpi_batch')) {
            return [];
        }
        return array_values($DB->get_records('local_bi_kpi_batch', null, 'timecreated DESC, id DESC', '*', 0, $limit));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Values for reports.
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Measurements of learners: uid => kpi name => [values => [period => value], explicit => [pre, post, period],
     * source].
     *
     * @param int[] $uids
     * @return array
     */
    public static function measurements(array $uids): array {
        global $DB;
        $out = [];
        if (!$uids || !$DB->get_manager()->table_exists('local_bi_kpi_value')) {
            return $out;
        }
        $hasprepost = $DB->get_manager()->field_exists('local_bi_kpi_value', 'prevalue');
        foreach (array_chunk(array_values($uids), 500) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk);
            $rs = $DB->get_recordset_sql("SELECT id, userid, kpi, period, value, unit, direction, source" .
                ($hasprepost ? ', prevalue, postvalue' : '') . "
                                            FROM {local_bi_kpi_value} WHERE userid {$in} ORDER BY period, id", $params);
            foreach ($rs as $r) {
                $k = &$out[(int)$r->userid][$r->kpi];
                $k['unit'] = (string)$r->unit;
                $k['direction'] = $r->direction === 'lower' ? 'lower' : 'higher';
                $k['source'] = (string)$r->source;
                if ($hasprepost && $r->prevalue !== null && $r->postvalue !== null) {
                    $k['explicit'] = [(float)$r->prevalue, (float)$r->postvalue, $r->period];
                    $k['values'][$r->period] = (float)$r->postvalue;
                } else {
                    $k['values'][$r->period] = (float)$r->value;
                }
                unset($k);
            }
            $rs->close();
        }
        return $out;
    }

    /**
     * Latest completion of the KPI's relevant courses per learner.
     *
     * @param array $defs KPI definitions
     * @param int[] $uids
     * @return array uid => defid => timecompleted
     */
    public static function mapped_completions(array $defs, array $uids): array {
        global $DB;
        $bycourse = [];
        foreach ($defs as $d) {
            foreach ($d->courselist ?? self::decode_courses($d->courses) as $c) {
                $bycourse[(int)$c['id']][] = (int)$d->id;
            }
        }
        $out = [];
        if (!$bycourse || !$uids) {
            return $out;
        }
        foreach (array_chunk(array_values($uids), 500) as $chunk) {
            [$uin, $uparams] = $DB->get_in_or_equal($chunk);
            [$cin, $cparams] = $DB->get_in_or_equal(array_keys($bycourse));
            $rs = $DB->get_recordset_sql("SELECT id, userid, course, timecompleted FROM {course_completions}
                                           WHERE timecompleted > 0 AND userid {$uin} AND course {$cin}",
                array_merge($uparams, $cparams));
            foreach ($rs as $r) {
                foreach ($bycourse[(int)$r->course] as $defid) {
                    $cur = $out[(int)$r->userid][$defid] ?? 0;
                    $out[(int)$r->userid][$defid] = max($cur, (int)$r->timecompleted);
                }
            }
            $rs->close();
        }
        return $out;
    }

    /**
     * Pre / post-training values of one learner's KPI.
     *
     * Sent pre / post values win (the latest row that has them). Otherwise pre = average of the N months before the
     * training month and post = average of the N months after it (N = "KPI comparison months").
     *
     * @param array|null $m measurements of the KPI (measurements())
     * @param int $trainingtime completion time used as "the training" (0 = unknown)
     * @return array [pre, post, prePeriods[], postPeriods[]]
     */
    public static function prepost(?array $m, int $trainingtime): array {
        if (!$m) {
            return [null, null, [], []];
        }
        if (!empty($m['explicit'])) {
            return [$m['explicit'][0], $m['explicit'][1], [], [$m['explicit'][2]]];
        }
        if (!$trainingtime) {
            return [null, null, [], []];
        }
        $months = max(1, (int)source::config('kpimonths', 2));
        $tm = date('Y-m', $trainingtime);
        $before = $after = [];
        for ($i = 1; $i <= $months; $i++) {
            $before[] = date('Y-m', strtotime("-{$i} month", strtotime($tm . '-01')));
            $after[] = date('Y-m', strtotime("+{$i} month", strtotime($tm . '-01')));
        }
        $pre = array_intersect_key($m['values'] ?? [], array_flip($before));
        $post = array_intersect_key($m['values'] ?? [], array_flip($after));
        ksort($pre);
        ksort($post);
        return [$pre ? array_sum($pre) / count($pre) : null, $post ? array_sum($post) / count($post) : null,
            array_keys($pre), array_keys($post)];
    }

    /**
     * Learners of a department + designation (profile fields, case-insensitive).
     *
     * @param string $dept
     * @param string $desig
     * @return array uid => user (id, username, firstname, lastname, ...)
     */
    public static function group_users(string $dept, string $desig): array {
        global $DB;
        $dfid = profile::field_id('department');
        $gfid = profile::field_id('designation');
        if (!$dfid || !$gfid) {
            return [];
        }
        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $dd = $DB->sql_compare_text('dd.data', 255);
        $gd = $DB->sql_compare_text('gd.data', 255);
        return $DB->get_records_sql("SELECT u.id, u.username, u.idnumber, {$names}
                                       FROM {user} u
                                       JOIN {user_info_data} dd ON dd.userid = u.id AND dd.fieldid = :dfid
                                       JOIN {user_info_data} gd ON gd.userid = u.id AND gd.fieldid = :gfid
                                      WHERE u.deleted = 0 AND u.suspended = 0 AND u.id > 2
                                            AND LOWER({$dd}) = :dept AND LOWER({$gd}) = :desig
                                   ORDER BY u.firstname, u.lastname",
            ['dfid' => $dfid, 'gfid' => $gfid, 'dept' => \core_text::strtolower(trim($dept)),
                'desig' => \core_text::strtolower(trim($desig))]);
    }

    /**
     * Designations used in a department (plus designations configured for it).
     *
     * @param string $dept
     * @return string[]
     */
    public static function designations(string $dept): array {
        global $DB;
        $out = [];
        $dfid = profile::field_id('department');
        $gfid = profile::field_id('designation');
        if ($dfid && $gfid && $dept !== '') {
            $dd = $DB->sql_compare_text('dd.data', 255);
            $gd = $DB->sql_compare_text('gd.data', 255);
            foreach ($DB->get_fieldset_sql("SELECT DISTINCT {$gd}
                                              FROM {user_info_data} dd
                                              JOIN {user_info_data} gd ON gd.userid = dd.userid AND gd.fieldid = :gfid
                                             WHERE dd.fieldid = :dfid AND LOWER({$dd}) = :dept",
                    ['dfid' => $dfid, 'gfid' => $gfid, 'dept' => \core_text::strtolower(trim($dept))]) as $v) {
                if (trim((string)$v) !== '') {
                    $out[trim($v)] = trim($v);
                }
            }
        }
        foreach (self::all_defs() as $defs) {
            foreach ($defs as $d) {
                if (\core_text::strtolower($d->department) === \core_text::strtolower(trim($dept))) {
                    $out[$d->designation] = $d->designation;
                }
            }
        }
        if (!$out) {
            foreach (profile::distinct_values('designation') as $v) {
                $out[$v] = $v;
            }
        }
        \core_collator::asort($out);
        return array_values($out);
    }
}
