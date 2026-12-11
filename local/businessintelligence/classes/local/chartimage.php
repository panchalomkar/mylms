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
 * PNG charts for exported / e-mailed reports, drawn with GD in the dashboard's colours: funnel, donut, line (trend),
 * horizontal and vertical (grouped) bars, ratings and weak-competency bars.
 *
 * Charts are drawn 4x large and scaled down to 2x, so edges are smooth and the image stays sharp in a PDF.
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class chartimage {

    /** Logical width (pixels at 1x). */
    const WIDTH = 900;
    /** Supersampling factor while drawing. */
    const DRAW = 4;
    /** Factor of the returned image. */
    const OUT = 2;

    /** Theme colours (same tokens as styles.css / charts.js). */
    const COLORS = [
        'primary' => '#033252', 'accent' => '#eb980d', 'success' => '#12965a', 'destructive' => '#d92d20',
        'warning' => '#f2b705', 'chart1' => '#033252', 'chart2' => '#eb980d', 'chart3' => '#12965a', 'chart4' => '#5b85b7',
        'muted' => '#5b7285', 'border' => '#e3e9ef', 'fg' => '#0f2537', 'grid' => '#edf1f5', 'track' => '#eef2f6',
    ];
    /** Default series / slice colours. */
    const SEQUENCE = ['chart1', 'chart2', 'chart3', 'chart4', 'destructive', 'warning', 'muted'];

    /** @var \GdImage|resource */
    protected $im;
    /** @var int logical height */
    protected $h;
    /** @var array allocated colours */
    protected $cols = [];

    /**
     * Whether charts can be drawn on this server.
     *
     * @return bool
     */
    public static function available(): bool {
        return function_exists('imagecreatetruecolor') && function_exists('imagettftext') && self::font('A', false) !== '';
    }

    /**
     * Font for a text: the bundled DejaVu Sans subset (has the rupee sign, arrows and a real bold), or Moodle's FreeSans
     * for characters outside the subset (other scripts).
     *
     * @param string $t
     * @param bool $bold
     * @return string font file ('' when none)
     */
    protected static function font(string $t, bool $bold): string {
        global $CFG;
        $dir = __DIR__ . '/../../fonts/';
        $own = $dir . ($bold ? 'bichart-bold.ttf' : 'bichart.ttf');
        $covered = '/^[\x{0020}-\x{007E}\x{00A0}-\x{017F}\x{2010}-\x{2027}\x{2030}\x{20AC}\x{20B9}\x{2190}-\x{2199}' .
            '\x{2212}\x{2260}-\x{2265}\x{25B2}\x{25BC}\x{25CF}\x{2713}]*$/u';
        if (is_readable($own) && preg_match($covered, $t)) {
            return $own;
        }
        $fallback = $CFG->libdir . '/default.ttf';
        if (is_readable($fallback)) {
            return $fallback;
        }
        return is_readable($own) ? $own : '';
    }

    /**
     * Light opaque tint of a colour (mixed with white).
     *
     * @param string $c token or #hex
     * @param float $amount 0..1 share of the colour
     * @return string #hex
     */
    protected static function tint(string $c, float $amount): string {
        $hex = $c[0] === '#' ? $c : (self::COLORS[$c] ?? self::COLORS['chart1']);
        [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
        $mix = function($v) use ($amount) {
            return (int)round(255 - (255 - $v) * $amount);
        };
        return sprintf('#%02x%02x%02x', $mix($r), $mix($g), $mix($b));
    }

    /**
     * Render a dashboard chart.
     *
     * @param string $type funnel|donut|line|hbar|vbar|bullet|ratings|weaklist|prepost
     * @param array $data chart data as sent to the page
     * @param array $opts chart options as sent to the page (center, suffix, grouped, low, goal, scale...)
     * @return array|null ['png' => binary, 'w' => px, 'h' => px] (2x), null when there is nothing to draw
     */
    public static function render(string $type, array $data, array $opts = []): ?array {
        if (!self::available()) {
            return null;
        }
        $c = new self();
        try {
            switch ($type) {
                case 'funnel':
                    $ok = $c->funnel($data['stages'] ?? []);
                    break;
                case 'donut':
                    $ok = $c->donut($data['items'] ?? [], (string)($opts['center'] ?? $data['center'] ?? ''),
                        (string)($opts['centerlabel'] ?? $data['centerlabel'] ?? ''));
                    break;
                case 'line':
                    $ok = $c->line($data['labels'] ?? [], $data['values'] ?? [], !empty($data['max']),
                        (string)($opts['suffix'] ?? ''), (string)($opts['color'] ?? 'chart1'));
                    break;
                case 'hbar':
                case 'vbar':
                    $ok = $type === 'vbar' ? $c->vbar($data['categories'] ?? [], $data['series'] ?? []) :
                        $c->hbar($data['categories'] ?? [], $data['series'] ?? [], $opts);
                    break;
                case 'bullet':
                    $ok = $c->bullet($data['rows'] ?? [], $opts);
                    break;
                case 'prepost':
                    $ok = $c->prepost($data['rows'] ?? []);
                    break;
                case 'ratings':
                    $rows = [];
                    foreach ($data as $r) {
                        if (is_array($r) && isset($r['label'])) {
                            $v = $r['value'] ?? null;
                            $rows[] = [(string)$r['label'], $v === null ? null : (float)$v,
                                $v === null ? '–' : number_format((float)$v, 1) . ' / 5'];
                        }
                    }
                    $ok = $c->barlist($rows, 5, 'chart2');
                    break;
                case 'weaklist':
                    $rows = [];
                    foreach ($data as $r) {
                        if (is_array($r) && isset($r['name'])) {
                            $rows[] = [(string)$r['name'], (float)$r['avg'], round((float)$r['avg'], 1) . '% · ' .
                                (int)$r['users'] . ' ' . get_string('users', 'local_businessintelligence')];
                        }
                    }
                    $ok = $c->barlist($rows, 100, 'destructive');
                    break;
                default:
                    $ok = false;
            }
            if (!$ok) {
                // Same as the page: the chart is there, with a "no data" note.
                $c = new self();
                $c->placeholder();
            }
            return $c->output();
        } catch (\Throwable $e) {
            debugging('BI chart image failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Canvas helpers (all coordinates are logical pixels; the scale is applied here).
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * New canvas.
     *
     * @param int $h logical height
     */
    protected function canvas(int $h): void {
        $this->h = $h;
        $this->im = imagecreatetruecolor(self::WIDTH * self::DRAW, $h * self::DRAW);
        imagealphablending($this->im, true);
        imagefilledrectangle($this->im, 0, 0, self::WIDTH * self::DRAW, $h * self::DRAW, $this->col('#ffffff'));
    }

    /**
     * Colour (token or #hex, optional alpha 0..127).
     *
     * @param string $c
     * @param int $alpha
     * @return int
     */
    protected function col(string $c, int $alpha = 0): int {
        $hex = $c[0] === '#' ? $c : (self::COLORS[$c] ?? self::COLORS['chart1']);
        $k = $hex . '/' . $alpha;
        if (!isset($this->cols[$k])) {
            [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
            $this->cols[$k] = imagecolorallocatealpha($this->im, $r, $g, $b, $alpha);
        }
        return $this->cols[$k];
    }

    /**
     * Scale.
     *
     * @param float $v
     * @return int
     */
    protected function s(float $v): int {
        return (int)round($v * self::DRAW);
    }

    /**
     * Filled rectangle with rounded corners.
     *
     * @param float $x
     * @param float $y
     * @param float $w
     * @param float $h
     * @param float $r radius
     * @param int $col
     */
    protected function rrect(float $x, float $y, float $w, float $h, float $r, int $col): void {
        if ($w <= 0 || $h <= 0) {
            return;
        }
        $r = min($r, $w / 2, $h / 2);
        [$x1, $y1, $x2, $y2, $rr] = [$this->s($x), $this->s($y), $this->s($x + $w), $this->s($y + $h), $this->s($r)];
        if ($rr < 1) {
            imagefilledrectangle($this->im, $x1, $y1, $x2 - 1, $y2 - 1, $col);
            return;
        }
        imagefilledrectangle($this->im, $x1 + $rr, $y1, $x2 - $rr - 1, $y2 - 1, $col);
        imagefilledrectangle($this->im, $x1, $y1 + $rr, $x2 - 1, $y2 - $rr - 1, $col);
        foreach ([[$x1 + $rr, $y1 + $rr], [$x2 - $rr - 1, $y1 + $rr], [$x1 + $rr, $y2 - $rr - 1], [$x2 - $rr - 1, $y2 - $rr - 1]] as [$cx, $cy]) {
            imagefilledellipse($this->im, $cx, $cy, $rr * 2, $rr * 2, $col);
        }
    }

    /**
     * Line.
     *
     * @param float $x1
     * @param float $y1
     * @param float $x2
     * @param float $y2
     * @param int $col
     * @param float $w width
     */
    protected function line_(float $x1, float $y1, float $x2, float $y2, int $col, float $w = 1): void {
        imagesetthickness($this->im, max(1, $this->s($w)));
        imageline($this->im, $this->s($x1), $this->s($y1), $this->s($x2), $this->s($y2), $col);
        imagesetthickness($this->im, 1);
    }

    /**
     * Text.
     *
     * @param string $t
     * @param float $x
     * @param float $y baseline
     * @param float $size font size (logical px)
     * @param int $col
     * @param string $align l|c|r
     * @param bool $bold
     * @return float width (logical)
     */
    protected function text(string $t, float $x, float $y, float $size, int $col, string $align = 'l', bool $bold = false): float {
        $font = self::font($t, $bold);
        $own = strpos($font, 'bichart') !== false;
        // DejaVu runs a little wider than the dashboard font: draw it slightly smaller.
        $pt = $size * self::DRAW * 0.75 * ($own ? 0.92 : 1);
        $box = imagettfbbox($pt, 0, $font, $t);
        $w = ($box[2] - $box[0]) / self::DRAW;
        $sx = $align === 'c' ? $x - $w / 2 : ($align === 'r' ? $x - $w : $x);
        imagettftext($this->im, $pt, 0, $this->s($sx), $this->s($y), $col, $font, $t);
        if ($bold && !$own) {
            imagettftext($this->im, $pt, 0, $this->s($sx) + max(1, (int)round(self::DRAW * 0.45)), $this->s($y), $col, $font, $t);
        }
        return $w;
    }

    /**
     * Text width.
     *
     * @param string $t
     * @param float $size
     * @return float
     */
    protected function tw(string $t, float $size, bool $bold = false): float {
        $font = self::font($t, $bold);
        $box = imagettfbbox($size * self::DRAW * 0.75 * (strpos($font, 'bichart') !== false ? 0.92 : 1), 0, $font, $t);
        return ($box[2] - $box[0]) / self::DRAW;
    }

    /**
     * Shorten text to a width.
     *
     * @param string $t
     * @param float $size
     * @param float $max
     * @return string
     */
    protected function fit(string $t, float $size, float $max): string {
        if ($this->tw($t, $size) <= $max) {
            return $t;
        }
        while (\core_text::strlen($t) > 1 && $this->tw($t . '…', $size) > $max) {
            $t = \core_text::substr($t, 0, -1);
        }
        return rtrim($t) . '…';
    }

    /**
     * Legend row (centered).
     *
     * @param array $items [[label, colour]]
     * @param float $y baseline
     */
    protected function legend(array $items, float $y): void {
        $size = 15.5;
        $total = 0;
        foreach ($items as [$l]) {
            $total += 18 + $this->tw($l, $size) + 22;
        }
        $x = (self::WIDTH - $total + 22) / 2;
        foreach ($items as [$l, $c]) {
            imagefilledellipse($this->im, $this->s($x + 6), $this->s($y - 5), $this->s(11), $this->s(11), $this->col($c));
            $x += 18;
            $x += $this->text($l, $x, $y, $size, $this->col('fg')) + 22;
        }
    }

    /**
     * Number label.
     *
     * @param float $v
     * @param string $suffix
     * @return string
     */
    protected static function num(float $v, string $suffix = ''): string {
        return (floor($v) == $v ? number_format($v) : number_format($v, 1)) . $suffix;
    }

    /**
     * Nice axis maximum.
     *
     * @param float $max
     * @return float
     */
    protected static function nicemax(float $max): float {
        if ($max <= 4) {
            // Small counts: whole-number ticks (0, 1, 2, 3, 4).
            return 4;
        }
        $p = pow(10, floor(log10($max)));
        foreach ([1, 2, 2.5, 5, 10] as $m) {
            if ($m * $p >= $max) {
                return $m * $p;
            }
        }
        return 10 * $p;
    }

    /**
     * Final PNG (scaled from the drawing size to 2x).
     *
     * @return array
     */
    protected function output(): array {
        $w = self::WIDTH * self::OUT;
        $h = $this->h * self::OUT;
        $out = imagecreatetruecolor($w, $h);
        imagecopyresampled($out, $this->im, 0, 0, 0, 0, $w, $h, self::WIDTH * self::DRAW, $this->h * self::DRAW);
        ob_start();
        imagepng($out, null, 6);
        $png = ob_get_clean();
        imagedestroy($out);
        imagedestroy($this->im);
        return ['png' => $png, 'w' => $w, 'h' => $h];
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Charts.
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Empty chart.
     */
    protected function placeholder(): void {
        $this->canvas(150);
        $this->rrect(20, 16, self::WIDTH - 40, 118, 14, $this->col('grid'));
        $this->text(get_string('nodata', 'local_businessintelligence'), self::WIDTH / 2, 82, 17, $this->col('muted'), 'c');
    }

    /**
     * Funnel: centered stages with the value inside and the label beside each stage.
     *
     * @param array $stages [{label, value}]
     * @return bool
     */
    protected function funnel(array $stages): bool {
        $stages = array_values(array_filter($stages, 'is_array'));
        if (!$stages) {
            return false;
        }
        $n = count($stages);
        $sh = 62;
        $this->canvas(28 + $n * $sh + 20);
        $max = max(1, max(array_map(function($s) {
            return (float)($s['value'] ?? 0);
        }, $stages)));
        $labelw = 0;
        foreach ($stages as $s) {
            $labelw = max($labelw, $this->tw((string)$s['label'], 18));
        }
        $labelw = min(260, $labelw + 16);
        $maxw = max(260, self::WIDTH - 2 * $labelw - 40);
        $minw = min(90, $maxw * 0.2);
        $cx = self::WIDTH / 2;
        $widths = array_map(function($s) use ($max, $maxw, $minw) {
            return $minw + ((float)($s['value'] ?? 0)) / $max * ($maxw - $minw);
        }, $stages);
        $y = 24;
        foreach ($stages as $i => $s) {
            $top = $widths[$i];
            $bot = $i + 1 < $n ? $widths[$i + 1] : max(10, $top * 0.35);
            $col = $this->col(self::SEQUENCE[$i % 4]);
            $pts = [$this->s($cx - $top / 2), $this->s($y), $this->s($cx + $top / 2), $this->s($y),
                $this->s($cx + $bot / 2), $this->s($y + $sh - 3), $this->s($cx - $bot / 2), $this->s($y + $sh - 3)];
            imagefilledpolygon($this->im, $pts, $col);
            $this->text(self::num((float)($s['value'] ?? 0)), $cx, $y + $sh / 2 + 7, 23, $this->col('#ffffff'), 'c', true);
            $this->text((string)$s['label'], $cx + $top / 2 + 14, $y + $sh / 2 + 6, 18, $this->col('fg'), 'l', true);
            $y += $sh;
        }
        return true;
    }

    /**
     * Donut with the total in the middle and a legend (value and share) on the right.
     *
     * @param array $items [{label, value, color?}]
     * @return bool
     */
    protected function donut(array $items, string $center = '', string $centerlabel = ''): bool {
        $items = array_values(array_filter($items, function($i) {
            return is_array($i) && (float)($i['value'] ?? 0) > 0;
        }));
        if (!$items) {
            return false;
        }
        $this->canvas(320);
        $total = array_sum(array_map(function($i) {
            return (float)$i['value'];
        }, $items));
        $cx = 250;
        $cy = 160;
        $r = 128;
        $start = -90.0;
        foreach ($items as $k => $it) {
            $sweep = (float)$it['value'] / $total * 360;
            $col = $this->col($it['color'] ?? self::SEQUENCE[$k % 4]);
            imagefilledarc($this->im, $this->s($cx), $this->s($cy), $this->s($r * 2), $this->s($r * 2),
                (int)floor($start), (int)ceil($start + $sweep), $col, IMG_ARC_PIE);
            $start += $sweep;
        }
        // Separators and hole.
        $start = -90.0;
        foreach ($items as $it) {
            $a = deg2rad($start);
            $this->line_($cx, $cy, $cx + cos($a) * ($r + 2), $cy + sin($a) * ($r + 2), $this->col('#ffffff'), 3);
            $start += (float)$it['value'] / $total * 360;
        }
        imagefilledellipse($this->im, $this->s($cx), $this->s($cy), $this->s($r * 1.22), $this->s($r * 1.22), $this->col('#ffffff'));
        $this->text($center !== '' ? $center : self::num($total), $cx, $cy + 8, 34, $this->col('primary'), 'c', true);
        $this->text(\core_text::strtoupper($centerlabel !== '' ? $centerlabel : get_string('rm_total', 'local_businessintelligence')),
            $cx, $cy + 32, 14, $this->col('muted'), 'c');
        // Legend.
        $y = $cy - (count($items) * 46) / 2 + 26;
        foreach ($items as $k => $it) {
            $col = $this->col($it['color'] ?? self::SEQUENCE[$k % 4]);
            $this->rrect(450, $y - 14, 16, 16, 4, $col);
            $this->text($this->fit((string)$it['label'], 19, 260), 476, $y, 16, $this->col('fg'));
            $this->text(self::num((float)$it['value']) . '  ·  ' . round((float)$it['value'] / $total * 100) . '%', 476, $y + 22,
                17, $this->col('muted'));
            $y += 52;
        }
        return true;
    }

    /**
     * Line (trend) with area fill, points and value labels.
     *
     * @param array $labels
     * @param array $values
     * @param bool $pct values are percentages (0..100 axis)
     * @return bool
     */
    protected function line(array $labels, array $values, bool $pct, string $suffix = '', string $tone = 'chart1'): bool {
        $pct = $pct || $suffix === '%';
        $vals = array_values($values);
        if (!$vals || !array_filter($vals, function($v) {
            return $v !== null;
        })) {
            return false;
        }
        $this->canvas(320);
        $l = 64;
        $r = 30;
        $t = 30;
        $b = 50;
        $iw = self::WIDTH - $l - $r;
        $ih = $this->h - $t - $b;
        $max = $pct ? 100 : self::nicemax(max(array_map('floatval', array_filter($vals, function($v) {
            return $v !== null;
        }))));
        for ($g = 0; $g <= 4; $g++) {
            $y = $t + $ih - $ih * $g / 4;
            $this->line_($l, $y, $l + $iw, $y, $this->col('grid'), 1);
            $this->text(self::num($max * $g / 4, $pct ? '%' : ''), $l - 10, $y + 5, 15, $this->col('muted'), 'r');
        }
        $n = count($vals);
        $x = function($i) use ($l, $iw, $n) {
            return $n === 1 ? $l + $iw / 2 : $l + $iw * $i / ($n - 1);
        };
        $y = function($v) use ($t, $ih, $max) {
            return $t + $ih - $ih * min(1, max(0, (float)$v / $max));
        };
        $col = $this->col($tone);
        $pts = [];
        foreach ($vals as $i => $v) {
            if ($v !== null) {
                $pts[] = [$x($i), $y($v), $v];
            }
        }
        // Area.
        if (count($pts) > 1) {
            $poly = [$this->s($pts[0][0]), $this->s($t + $ih)];
            foreach ($pts as $p) {
                $poly[] = $this->s($p[0]);
                $poly[] = $this->s($p[1]);
            }
            $poly[] = $this->s(end($pts)[0]);
            $poly[] = $this->s($t + $ih);
            imagefilledpolygon($this->im, $poly, $this->col($tone, 112));
            for ($i = 1; $i < count($pts); $i++) {
                $this->line_($pts[$i - 1][0], $pts[$i - 1][1], $pts[$i][0], $pts[$i][1], $col, 3);
            }
        }
        $step = max(1, (int)ceil($n / 12));
        foreach (array_values($labels) as $i => $lab) {
            if ($i % $step === 0 || $i === $n - 1) {
                $this->text($this->fit((string)$lab, 15, $iw / min($n, 12)), $x($i), $t + $ih + 26, 12.5, $this->col('muted'), 'c');
            }
        }
        foreach ($pts as [$px, $py, $v]) {
            imagefilledellipse($this->im, $this->s($px), $this->s($py), $this->s(13), $this->s(13), $this->col('#ffffff'));
            imagefilledellipse($this->im, $this->s($px), $this->s($py), $this->s(8), $this->s(8), $col);
            if ($n <= 12) {
                $this->text(self::num(round((float)$v, 1), $pct ? '%' : ''), $px, $py - 12, 12, $this->col('fg'), 'c', true);
            }
        }
        return true;
    }

    /**
     * Series colours.
     *
     * @param array $series
     * @return array
     */
    protected function seriescols(array $series): array {
        $out = [];
        foreach (array_values($series) as $k => $s) {
            $out[] = (string)($s['color'] ?? self::SEQUENCE[$k % count(self::SEQUENCE)]);
        }
        return $out;
    }

    /**
     * Horizontal grouped bars (one row per category).
     *
     * @param array $cats
     * @param array $series [{label, color, values}]
     * @return bool
     */
    protected function hbar(array $cats, array $series, array $opts = []): bool {
        $cats = array_values($cats);
        $series = array_values(array_filter($series, 'is_array'));
        if (!$cats || !$series) {
            return false;
        }
        if (count($series) > 1 && empty($opts['grouped'])) {
            return $this->hstack($cats, $series, $opts);
        }
        $suffix = (string)($opts['suffix'] ?? '');
        $ns = count($series);
        $bh = $ns > 1 ? 14 : 20;
        $rowh = max(34, $ns * ($bh + 4) + 14);
        $legend = $ns > 1;
        $this->canvas((int)(20 + count($cats) * $rowh + ($legend ? 46 : 14)));
        $labelw = 0;
        foreach ($cats as $c) {
            $labelw = max($labelw, $this->tw((string)$c, 16));
        }
        $l = min(260, $labelw + 24);
        $r = 70;
        $iw = self::WIDTH - $l - $r;
        $max = 0;
        foreach ($series as $s) {
            foreach ((array)$s['values'] as $v) {
                $max = max($max, (float)$v);
            }
        }
        $max = !empty($opts['max']) ? (float)$opts['max'] : self::nicemax($max);
        $cols = $this->seriescols($series);
        $y = 20;
        foreach ($cats as $i => $c) {
            $this->text($this->fit((string)$c, 15, $l - 18), $l - 12, $y + $rowh / 2 + 5, 15, $this->col('fg'), 'r');
            $by = $y + ($rowh - $ns * ($bh + 4) + 4) / 2;
            foreach ($series as $k => $s) {
                $v = (float)($s['values'][$i] ?? 0);
                $this->rrect($l, $by, $iw, $bh, $bh / 2, $this->col('track'));
                $w = $max > 0 ? $iw * min(1, $v / $max) : 0;
                $this->rrect($l, $by, max($v > 0 ? $bh : 0, $w), $bh, $bh / 2, $this->col($cols[$k]));
                $this->text(self::num(round($v, 1), $suffix), $l + $iw + 10, $by + $bh / 2 + 5, 15, $this->col('fg'), 'l', true);
                $by += $bh + 4;
            }
            $y += $rowh;
        }
        if ($legend) {
            $this->legend(array_map(function($s, $c) {
                return [(string)$s['label'], $c];
            }, $series, $cols), $this->h - 16);
        }
        return true;
    }

    /**
     * Horizontal stacked bars (one bar per category, a segment per series) with totals and a legend.
     *
     * @param array $cats
     * @param array $series
     * @param array $opts
     * @return bool
     */
    protected function hstack(array $cats, array $series, array $opts): bool {
        $rowh = 40;
        $bh = 22;
        $this->canvas((int)(20 + count($cats) * $rowh + 52));
        $labelw = 0;
        foreach ($cats as $c) {
            $labelw = max($labelw, $this->tw((string)$c, 15));
        }
        $l = min(260, $labelw + 24);
        $r = 70;
        $iw = self::WIDTH - $l - $r;
        $totals = [];
        foreach ($cats as $i => $c) {
            $totals[$i] = 0;
            foreach ($series as $s) {
                $totals[$i] += max(0, (float)($s['values'][$i] ?? 0));
            }
        }
        $max = !empty($opts['max']) ? (float)$opts['max'] : self::nicemax(max($totals ?: [0]));
        $cols = $this->seriescols($series);
        $y = 20;
        foreach ($cats as $i => $c) {
            $this->text($this->fit((string)$c, 15, $l - 18), $l - 12, $y + $rowh / 2 + 5, 15, $this->col('fg'), 'r');
            $by = $y + ($rowh - $bh) / 2;
            $this->rrect($l, $by, $iw, $bh, 6, $this->col('track'));
            $x = $l;
            foreach ($series as $k => $s) {
                $v = max(0, (float)($s['values'][$i] ?? 0));
                $w = $max > 0 ? $iw * $v / $max : 0;
                if ($w > 0) {
                    $this->rrect($x, $by, $w, $bh, 3, $this->col($cols[$k]));
                    if ($w > 28) {
                        $this->text(self::num($v), $x + $w / 2, $by + $bh / 2 + 5.5, 13.5, $this->col('#ffffff'), 'c', true);
                    }
                    $x += $w;
                }
            }
            $this->text(self::num($totals[$i], (string)($opts['suffix'] ?? '')), $l + $iw + 10, $by + $bh / 2 + 5.5, 15,
                $this->col('fg'), 'l', true);
            $y += $rowh;
        }
        $this->legend(array_map(function($s, $c) {
            return [(string)$s['label'], $c];
        }, $series, $cols), $this->h - 16);
        return true;
    }

    /**
     * Zone (bullet) chart: one bar per row against the Alarming / Moderate / On Target zones, value on the bar,
     * the row's counts on the right and the zone legend below - as on the report pages.
     *
     * @param array $rows [{label, value (0..100 or null), meta: [{label, value}]}]
     * @param array $opts low, goal, scale, decimals, suffix, nodatalabel
     * @return bool
     */
    protected function bullet(array $rows, array $opts): bool {
        $rows = array_values(array_filter($rows, 'is_array'));
        if (!$rows) {
            return false;
        }
        $low = (float)($opts['low'] ?? 40);
        $goal = (float)($opts['goal'] ?? 70);
        $scale = !empty($opts['scale']) ? (float)$opts['scale'] : 0;
        $dec = (int)($opts['decimals'] ?? 1);
        $suffix = (string)($opts['suffix'] ?? '');
        $show = function(float $v) use ($scale, $dec, $suffix) {
            return $scale ? number_format($v * $scale / 100, $dec) . $suffix : self::num(round($v, 1), '%');
        };
        $hasmeta = false;
        foreach ($rows as $r) {
            $hasmeta = $hasmeta || !empty($r['meta']);
        }
        $rowh = 50;
        $this->canvas((int)(14 + count($rows) * $rowh + 96));
        $labelw = 0;
        foreach ($rows as $r) {
            $labelw = max($labelw, $this->tw((string)$r['label'], 15.5));
        }
        $l = min(230, $labelw + 26);
        $r0 = $hasmeta ? 140 : 24;
        $iw = self::WIDTH - $l - $r0;
        $x = function($v) use ($l, $iw) {
            return $l + $iw * max(0, min(100, $v)) / 100;
        };
        $zones = [[0, $low, 'destructive'], [$low, $goal, 'warning'], [$goal, 100, 'success']];
        $y = 14;
        foreach ($rows as $r) {
            $by = $y + 8;
            $bh = $rowh - 16;
            $this->text($this->fit((string)$r['label'], 15.5, $l - 18), $l - 12, $by + $bh / 2 + 6, 15.5, $this->col('primary'), 'r', true);
            // Zone tints.
            foreach ($zones as [$a, $b, $tone]) {
                imagefilledrectangle($this->im, $this->s($x($a)), $this->s($by), $this->s($x($b)) - 1, $this->s($by + $bh),
                    $this->col(self::tint($tone, 0.12)));
            }
            $nodata = !isset($r['value']) || $r['value'] === null || $r['value'] === '';
            $v = $nodata ? 0 : max(0, min(100, (float)$r['value']));
            $tone = $v < $low ? 'destructive' : ($v < $goal ? 'warning' : 'success');
            if (!$nodata && $v > 0) {
                $this->rrect($l, $by, max(14, $x($v) - $l), $bh, 6, $this->col($tone));
            }
            $vt = $nodata ? (string)($opts['nodatalabel'] ?? '—') : $show($v);
            $inside = !$nodata && ($x($v) - $l) > $this->tw($vt, 16) + 24;
            if ($inside) {
                $this->text($vt, $x($v) - 10, $by + $bh / 2 + 6, 16, $this->col('#ffffff'), 'r', true);
            } else {
                $this->text($vt, ($nodata || $v <= 0 ? $l : $x($v)) + 10, $by + $bh / 2 + 6, 16,
                    $this->col($nodata || $v <= 0 ? 'muted' : $tone), 'l', true);
            }
            if ($hasmeta) {
                $my = $by + $bh / 2 - 2 - (count($r['meta'] ?? []) - 1) * 9;
                foreach ($r['meta'] ?? [] as $mi => $m) {
                    $lab = (string)$m['label'] . ' ';
                    $val = self::num((float)$m['value']);
                    $vw = $this->tw($val, 14.5);
                    $this->text($val, self::WIDTH - 8, $my + 6, 14.5, $this->col($mi ? 'accent' : 'primary'), 'r', true);
                    $this->text($lab, self::WIDTH - 12 - $vw, $my + 6, 14, $this->col('primary'), 'r');
                    $my += 19;
                }
            }
            $y += $rowh;
        }
        // Scale.
        $ty = $y + 18;
        foreach ([0, $low, $goal, 100] as $t) {
            $lab = $scale ? number_format($t * $scale / 100, $t == 0 || $t == 100 ? 0 : 1) . $suffix : self::num($t, '%');
            $this->text($lab, $x($t), $ty, 14, $this->col('primary'), $t == 0 ? 'l' : ($t == 100 ? 'r' : 'c'));
        }
        // Zone legend (boxed).
        $lab = function($t) use ($scale, $suffix) {
            return $scale ? number_format($t * $scale / 100, 1) . $suffix : self::num($t, '%');
        };
        $items = [['< ' . $lab($low), 'destructive', get_string('chart_alarming', 'local_businessintelligence')],
            [$lab($low) . ' – ' . $lab($goal), 'warning', get_string('chart_moderate', 'local_businessintelligence')],
            ['≥ ' . $lab($goal), 'success', get_string('chart_ontarget', 'local_businessintelligence')]];
        $total = 0;
        foreach ($items as [$rg, , $nm]) {
            $total += $this->tw($rg, 15) + 10 + 16 + 8 + $this->tw($nm, 15) + 34;
        }
        $lx = (self::WIDTH - $total + 34) / 2;
        $ly = $ty + 40;
        $this->rrect($lx - 22, $ly - 26, $total - 34 + 44, 40, 12, $this->col('border'));
        $this->rrect($lx - 21, $ly - 25, $total - 34 + 42, 38, 11, $this->col('#ffffff'));
        foreach ($items as [$rg, $tone, $nm]) {
            $lx += $this->text($rg, $lx, $ly, 15, $this->col('primary')) + 10;
            imagefilledellipse($this->im, $this->s($lx + 8), $this->s($ly - 5), $this->s(16), $this->s(16), $this->col($tone));
            $lx += 24;
            $lx += $this->text($nm, $lx, $ly, 15, $this->col('primary')) + 34;
        }
        return true;
    }

    /**
     * Performance change after training: pre and post marker on a track per employee / KPI, change on the right.
     *
     * @param array $rows [{name, sub, pre, post, prep, postp, change}]
     * @return bool
     */
    protected function prepost(array $rows): bool {
        $rows = array_values(array_filter($rows, 'is_array'));
        if (!$rows) {
            return false;
        }
        $rows = array_slice($rows, 0, 30);
        $rowh = 64;
        $this->canvas((int)(10 + count($rows) * $rowh + 40));
        $l = 250;
        $r0 = 130;
        $iw = self::WIDTH - $l - $r0 - 20;
        $y = 10;
        foreach ($rows as $r) {
            $this->text($this->fit((string)$r['name'], 16, $l - 20), 14, $y + 26, 16, $this->col('primary'), 'l', true);
            $this->text($this->fit((string)($r['sub'] ?? ''), 13, $l - 20), 14, $y + 46, 13, $this->col('muted'));
            $ty = $y + 36;
            $this->rrect($l, $ty - 4, $iw, 8, 4, $this->col('track'));
            $pre = $l + $iw * max(0, min(100, (float)$r['prep'])) / 100;
            $post = $l + $iw * max(0, min(100, (float)$r['postp'])) / 100;
            $ch = (float)$r['change'];
            $tone = $ch > 0 ? 'success' : ($ch < 0 ? 'destructive' : 'muted');
            if (abs($post - $pre) > 1) {
                $this->rrect(min($pre, $post), $ty - 4, abs($post - $pre), 8, 4, $this->col($ch < 0 ? 'destructive' : 'chart4'));
            }
            imagefilledellipse($this->im, $this->s($pre), $this->s($ty), $this->s(18), $this->s(18), $this->col('muted'));
            imagefilledellipse($this->im, $this->s($pre), $this->s($ty), $this->s(10), $this->s(10), $this->col('#ffffff'));
            imagefilledellipse($this->im, $this->s($post), $this->s($ty), $this->s(18), $this->s(18), $this->col('#ffffff'));
            imagefilledellipse($this->im, $this->s($post), $this->s($ty), $this->s(13), $this->s(13), $this->col($tone));
            $lo = min($pre, $post);
            $hi = max($pre, $post);
            $first = $pre <= $post ? (string)$r['pre'] : (string)$r['post'];
            $second = $pre <= $post ? (string)$r['post'] : (string)$r['pre'];
            $this->text($first, $lo - 2, $ty - 14, 13, $this->col($pre <= $post ? 'muted' : $tone), $hi - $lo < 90 ? 'r' : 'c', true);
            $this->text($second, $hi + 2, $ty - 14, 13, $this->col($pre <= $post ? $tone : 'muted'), $hi - $lo < 90 ? 'l' : 'c', true);
            $pill = ($ch > 0 ? '+' : '') . number_format($ch, 1) . '%';
            $pw = $this->tw($pill, 15) + 26;
            $this->rrect(self::WIDTH - $pw - 8, $ty - 16, $pw, 30, 15, $this->col(self::tint($tone, 0.14)));
            $this->text(($ch > 0 ? '▲ ' : ($ch < 0 ? '▼ ' : '')) . $pill, self::WIDTH - 8 - $pw / 2, $ty + 5, 15, $this->col($tone), 'c', true);
            $y += $rowh;
        }
        $this->legend([[get_string('an_outcome_pp_legendpre', 'local_businessintelligence'), 'muted'],
            [get_string('an_outcome_pp_legendpost', 'local_businessintelligence'), 'success']], $this->h - 14);
        return true;
    }

    /**
     * Vertical grouped bars with axis and legend.
     *
     * @param array $cats
     * @param array $series [{label, color, values}]
     * @return bool
     */
    protected function vbar(array $cats, array $series): bool {
        $cats = array_values($cats);
        $series = array_values(array_filter($series, 'is_array'));
        if (!$cats || !$series) {
            return false;
        }
        $legend = count($series) > 1;
        $this->canvas($legend ? 360 : 330);
        $l = 64;
        $r = 24;
        $t = 30;
        $b = $legend ? 84 : 50;
        $iw = self::WIDTH - $l - $r;
        $ih = $this->h - $t - $b;
        $max = 0;
        foreach ($series as $s) {
            foreach ((array)$s['values'] as $v) {
                $max = max($max, (float)$v);
            }
        }
        $max = self::nicemax($max);
        for ($g = 0; $g <= 4; $g++) {
            $y = $t + $ih - $ih * $g / 4;
            $this->line_($l, $y, $l + $iw, $y, $this->col('grid'), 1);
            $this->text(self::num($max * $g / 4), $l - 10, $y + 5, 15, $this->col('muted'), 'r');
        }
        $cols = $this->seriescols($series);
        $n = count($cats);
        $ns = count($series);
        $slot = $iw / $n;
        $bw = min(40, ($slot * 0.7) / $ns);
        foreach ($cats as $i => $c) {
            $x0 = $l + $slot * $i + ($slot - $bw * $ns - 4 * ($ns - 1)) / 2;
            foreach ($series as $k => $s) {
                $v = (float)($s['values'][$i] ?? 0);
                $h = $max > 0 ? $ih * min(1, $v / $max) : 0;
                $bx = $x0 + $k * ($bw + 4);
                if ($h > 0) {
                    $this->rrect($bx, $t + $ih - $h, $bw, $h + 4, 4, $this->col($cols[$k]));
                    imagefilledrectangle($this->im, $this->s($bx), $this->s($t + $ih), $this->s($bx + $bw), $this->s($t + $ih + 4),
                        $this->col('#ffffff'));
                }
                if ($n * $ns <= 24 && $v > 0) {
                    $this->text(self::num($v), $bx + $bw / 2, $t + $ih - $h - 7, 14, $this->col('fg'), 'c', true);
                }
            }
            $this->text($this->fit((string)$c, 15, $slot - 6), $l + $slot * $i + $slot / 2, $t + $ih + 24, 12.5,
                $this->col('muted'), 'c');
        }
        $this->line_($l, $t + $ih, $l + $iw, $t + $ih, $this->col('border'), 1.5);
        if ($legend) {
            $this->legend(array_map(function($s, $c) {
                return [(string)$s['label'], $c];
            }, $series, $cols), $this->h - 18);
        }
        return true;
    }

    /**
     * Labelled progress bars (ratings out of 5, weak competencies).
     *
     * @param array $rows [[label, value|null, display]]
     * @param float $max
     * @param string $tone colour token
     * @return bool
     */
    protected function barlist(array $rows, float $max, string $tone): bool {
        if (!$rows) {
            return false;
        }
        $rowh = 54;
        $this->canvas(16 + count($rows) * $rowh);
        $y = 16;
        foreach ($rows as [$label, $v, $disp]) {
            $this->text($this->fit($label, 18, self::WIDTH - 260), 20, $y + 16, 15, $this->col('fg'), 'l', true);
            $this->text($disp, self::WIDTH - 20, $y + 16, 17, $this->col('muted'), 'r');
            $this->rrect(20, $y + 26, self::WIDTH - 40, 12, 6, $this->col('track'));
            if ($v !== null && $v > 0) {
                $this->rrect(20, $y + 26, max(12, (self::WIDTH - 40) * min(1, $v / $max)), 12, 6, $this->col($tone));
            }
            $y += $rowh;
        }
        return true;
    }
}
