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
 * Validation and storage of business KPI values (external data feed of Learning & Performance Intelligence),
 * uploaded as CSV. Trainers, sessions and learner feedback live in {@see trainers}.
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class datamanager {
    /** CSV columns. */
    const CSV = [
        'kpi' => ['employee_id', 'kpi', 'period', 'value', 'unit', 'direction', 'source'],
    ];

    /** Required CSV columns. */
    const REQUIRED = [
        'kpi' => ['employee_id', 'kpi', 'period', 'value'],
    ];

    /** Sample rows. */
    const SAMPLES = [
        'kpi' => [
            ['EMP1000', 'Sales Pipeline', '2026-04', '1504911', '₹', 'higher', 'CRM (API)'],
            ['EMP1000', 'Sales Pipeline', '2026-05', '1555141', '₹', 'higher', 'CRM (API)'],
            ['EMP1000', 'Defect Rate', '2026-08', '2.4', '%', 'lower', 'MES (CSV)'],
        ],
    ];

    /**
     * Shortcut for a lang string.
     *
     * @param string $k
     * @param mixed $a
     * @return string
     */
    protected static function s(string $k, $a = null): string {
        return get_string($k, 'local_businessintelligence', $a);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Business KPI values.
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Validate a KPI value row.
     *
     * @param array $d
     * @return array [clean record, errors]
     */
    public static function validate_kpi(array $d): array {
        global $DB;
        $e = [];
        $emp = trim((string)($d['employee_id'] ?? ''));
        $uid = 0;
        if ($emp === '') {
            $e['employee_id'] = self::s('td_err_required');
        } else {
            $u = $DB->get_record('user', ['idnumber' => $emp, 'deleted' => 0], 'id', IGNORE_MULTIPLE)
                ?: $DB->get_record('user', ['username' => \core_text::strtolower($emp), 'deleted' => 0], 'id', IGNORE_MULTIPLE)
                ?: $DB->get_record_select('user', 'LOWER(email) = :e AND deleted = 0', ['e' => \core_text::strtolower($emp)], 'id',
                    IGNORE_MULTIPLE);
            if (!$u) {
                $e['employee_id'] = self::s('td_err_employee');
            } else {
                $uid = (int)$u->id;
            }
        }
        $kpi = trim(clean_param($d['kpi'] ?? '', PARAM_TEXT));
        if ($kpi === '') {
            $e['kpi'] = self::s('td_err_required');
        } else if (\core_text::strlen($kpi) > 100) {
            $e['kpi'] = self::s('td_err_toolong');
        }
        $period = trim((string)($d['period'] ?? ''));
        if (!preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $period)) {
            $e['period'] = self::s('td_err_period');
        }
        $value = str_replace([',', ' '], '', trim((string)($d['value'] ?? '')));
        if ($value === '' || !is_numeric($value)) {
            $e['value'] = self::s('td_err_number');
        }
        $dir = \core_text::strtolower(trim((string)($d['direction'] ?? '')));
        if ($dir !== '' && !in_array($dir, ['higher', 'lower'], true)) {
            $e['direction'] = self::s('td_err_direction');
        }
        return [[
            'employeeid' => $emp, 'userid' => $uid, 'kpi' => $kpi, 'period' => $period, 'value' => (float)$value,
            'unit' => \core_text::substr(trim(clean_param($d['unit'] ?? '', PARAM_TEXT)), 0, 30),
            'direction' => $dir === 'lower' ? 'lower' : 'higher',
            'source' => \core_text::substr(trim(clean_param($d['source'] ?? '', PARAM_TEXT)), 0, 50),
        ], $e];
    }

    /**
     * Save (replace) a KPI value.
     *
     * @param array $r
     * @param string $batch
     */
    public static function save_kpi(array $r, string $batch = ''): void {
        global $DB;
        $DB->delete_records('local_bi_kpi_value', ['userid' => $r['userid'], 'kpi' => $r['kpi'], 'period' => $r['period']]);
        $r['batchid'] = $batch;
        $r['timecreated'] = time();
        $DB->insert_record('local_bi_kpi_value', (object)$r);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // CSV.
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Import an uploaded CSV file.
     *
     * @param string $kind kpi
     * @param string $path temp file
     * @return array ['imported' => n, 'errors' => [[row, message]], 'fatal' => string]
     */
    public static function import_csv(string $kind, string $path): array {
        $res = ['imported' => 0, 'errors' => [], 'fatal' => '', 'total' => 0];
        if ($kind === 'kpi' && $GLOBALS['DB']->get_manager()->table_exists('local_bi_kpi_def')) {
            // Same rules as the External Business KPI Configuration upload: match by username, KPI configured for the
            // learner's department + designation, rejected rows reported.
            $csv = kpiconfig::read_csv($path);
            if ($csv['fatal'] !== '') {
                $res['fatal'] = $csv['fatal'];
                return $res;
            }
            $r = kpiconfig::ingest($csv['rows'], 'csv', 'KPI CSV');
            $res['total'] = $r['total'];
            $res['imported'] = $r['accepted'];
            foreach ($r['rejects'] as $rej) {
                $res['errors'][] = [$rej[0], $rej[4]];
            }
            return $res;
        }
        $content = file_get_contents($path);
        if ($content === false || trim($content) === '') {
            $res['fatal'] = self::s('td_err_csvempty');
            return $res;
        }
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $lines = preg_split('/\r\n|\r|\n/', $content);
        $delim = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : ',';
        $header = array_map(function($h) {
            return \core_text::strtolower(str_replace([' ', '-'], '_', trim($h)));
        }, str_getcsv(array_shift($lines), $delim));
        $missing = array_diff(self::REQUIRED[$kind], $header);
        if ($missing) {
            $res['fatal'] = self::s('td_err_csvheader', implode(', ', $missing));
            return $res;
        }
        $batch = substr(md5(uniqid('', true)), 0, 16);
        $rowno = 1;
        foreach ($lines as $line) {
            $rowno++;
            if (trim($line) === '') {
                continue;
            }
            if ($res['total'] >= 5000) {
                $res['errors'][] = [$rowno, self::s('td_err_csvlimit')];
                break;
            }
            $res['total']++;
            $cells = str_getcsv($line, $delim);
            $row = [];
            foreach ($header as $i => $h) {
                $row[$h] = $cells[$i] ?? '';
            }
            [$rec, $err] = self::validate_kpi($row);
            if ($err) {
                $msgs = [];
                foreach ($err as $f => $m) {
                    $msgs[] = $f . ': ' . $m;
                }
                $res['errors'][] = [$rowno, implode(' · ', $msgs)];
                continue;
            }
            self::save_kpi($rec, $batch);
            $res['imported']++;
        }
        return $res;
    }

    /**
     * Send a sample CSV.
     *
     * @param string $kind
     */
    public static function send_sample(string $kind): void {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, self::CSV[$kind]);
        foreach (self::SAMPLES[$kind] as $row) {
            fputcsv($out, $row);
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);
        send_file($csv, 'sample-' . $kind . '.csv', 0, 0, true, true, 'text/csv');
    }
}
