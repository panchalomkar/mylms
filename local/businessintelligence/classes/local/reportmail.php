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
 * "Send over email": immediate sends and scheduled (daily / weekly / monthly) report e-mails.
 *
 * Each e-mail carries the report as a PDF or CSV attachment (built fresh by {@see reportexport}) and an HTML summary
 * (title, period, applied filters, key figures and the first rows of the table).
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reportmail {

    /** Table. */
    const TABLE = 'local_bi_mailschedule';
    /** Formats. */
    const FORMATS = ['pdf', 'xlsx', 'csv'];
    /** File area of e-mailed charts and attachments (served by token, see lib.php). */
    const FILEAREA = 'mailfiles';
    /** Days e-mailed charts / attachments stay downloadable. */
    const KEEPDAYS = 90;
    /** Frequencies. */
    const FREQUENCIES = ['daily', 'weekly', 'monthly'];
    /** Most recipients per e-mail. */
    const MAXRECIPIENTS = 20;
    /** Schedules handled per cron run. */
    const BATCH = 25;
    /** @var string */
    const C = 'local_businessintelligence';

    /**
     * Recipient list from free text (comma, semicolon, space or new line separated).
     *
     * @param string|array $raw
     * @return array [valid[], invalid[]]
     */
    public static function parse_recipients($raw): array {
        $list = is_array($raw) ? $raw : preg_split('/[\s,;]+/', (string)$raw);
        $ok = $bad = [];
        foreach ($list as $e) {
            $e = \core_text::strtolower(trim((string)$e));
            if ($e === '') {
                continue;
            }
            if (validate_email($e)) {
                $ok[$e] = $e;
            } else {
                $bad[$e] = $e;
            }
        }
        return [array_values($ok), array_values($bad)];
    }

    /**
     * Validate and normalise a request.
     *
     * @param array $d raw data
     * @param bool $schedule validate the schedule fields too
     * @return array [clean data, errors (field => message)]
     */
    public static function validate(array $d, bool $schedule): array {
        $err = [];
        $c = [];
        $c['report'] = (string)($d['report'] ?? '');
        if (!in_array($c['report'], reportexport::REPORTS, true)) {
            throw new \invalid_parameter_exception('Unknown report');
        }
        $c['source'] = ($d['source'] ?? 'block') === 'page' ? 'page' : 'block';
        $c['title'] = \core_text::substr(trim(clean_param((string)($d['title'] ?? ''), PARAM_TEXT)), 0, 200);
        if ($c['title'] === '') {
            $err['title'] = get_string('rm_err_title', self::C);
        }
        [$ok, $bad] = self::parse_recipients($d['recipients'] ?? '');
        if ($bad) {
            $err['recipients'] = get_string('rm_err_bademail', self::C, implode(', ', $bad));
        } else if (!$ok) {
            $err['recipients'] = get_string('rm_err_norecipient', self::C);
        } else if (count($ok) > self::MAXRECIPIENTS) {
            $err['recipients'] = get_string('rm_err_toomany', self::C, self::MAXRECIPIENTS);
        }
        $c['recipients'] = implode(', ', $ok);
        $c['subject'] = \core_text::substr(trim(clean_param((string)($d['subject'] ?? ''), PARAM_TEXT)), 0, 250);
        if ($c['subject'] === '') {
            $err['subject'] = get_string('rm_err_subject', self::C);
        }
        $c['message'] = \core_text::substr(trim(clean_param((string)($d['message'] ?? ''), PARAM_TEXT)), 0, 4000);
        $c['format'] = in_array($d['format'] ?? '', self::FORMATS, true) ? $d['format'] : 'pdf';
        $c['usefilters'] = empty($d['usefilters']) ? 0 : 1;
        $f = is_array($d['filters'] ?? null) ? $d['filters'] : [];
        $c['filters'] = filters::from_array(self::clean_filters($f))->to_array();
        $c['view'] = reportexport::clean_view(is_array($d['view'] ?? null) ? $d['view'] : []);
        if ($schedule) {
            $c['frequency'] = in_array($d['frequency'] ?? '', self::FREQUENCIES, true) ? $d['frequency'] : '';
            if ($c['frequency'] === '') {
                $err['frequency'] = get_string('rm_err_frequency', self::C);
            }
            $c['weekday'] = max(0, min(6, (int)($d['weekday'] ?? 1)));
            $c['monthday'] = max(0, min(28, (int)($d['monthday'] ?? 1)));
            $tod = (int)($d['timeofday'] ?? -1);
            if ($tod < 0 || $tod > 1439 || $tod % 15) {
                $err['timeofday'] = get_string('rm_err_time', self::C);
            }
            $c['timeofday'] = max(0, min(1439, $tod));
        }
        return [$c, $err];
    }

    /**
     * Clean raw filter values.
     *
     * @param array $f
     * @return array
     */
    protected static function clean_filters(array $f): array {
        return [
            'range' => in_array($f['range'] ?? '', filters::RANGES, true) ? $f['range'] : filters::DEFAULT_RANGE,
            'department' => clean_param((string)($f['department'] ?? ''), PARAM_TEXT),
            'designation' => clean_param((string)($f['designation'] ?? ''), PARAM_TEXT),
            'branch' => clean_param((string)($f['branch'] ?? ''), PARAM_TEXT),
            'manager' => clean_param((string)($f['manager'] ?? ''), PARAM_TEXT),
            'competency' => (int)($f['competency'] ?? 0),
            'from' => filters::clean_date($f['from'] ?? ''),
            'to' => filters::clean_date($f['to'] ?? ''),
        ];
    }

    /**
     * Filters a send uses: the page's filters, or the defaults when "Send filtered data" is off.
     *
     * @param array $c clean data (usefilters, filters)
     * @return filters
     */
    protected static function filters_for(array $c): filters {
        return filters::from_array($c['usefilters'] ? $c['filters'] : []);
    }

    /**
     * Send a report now.
     *
     * @param array $c clean data
     * @param \stdClass $sender
     * @param \stdClass|null $schedule schedule record (adds the "scheduled" note)
     * @return array [sent, failed]
     */
    public static function send(array $c, \stdClass $sender, ?\stdClass $schedule = null): array {
        $snap = reportexport::build($c['report'], self::filters_for($c), $c['source'], $c['view'], $c['title']);
        $name = reportexport::filename($snap) . '.' . $c['format'];
        $dir = make_request_directory();
        $path = $dir . '/' . $name;
        reportexport::images($snap);
        $content = reportexport::content($snap, $c['format']);
        file_put_contents($path, $content);
        $links = self::store_files($snap, $name, $content, (int)$sender->id);
        // Charts travel inside the e-mail (inline images), so they show even when the site is not reachable from outside.
        $inline = [];
        foreach ($snap['images'] ?? [] as $i => $img) {
            $cid = 'bichart' . ($i + 1) . '.' . substr(md5($name), 0, 10);
            $inline[$cid] = $img['png'];
            $links['charts'][$i] = 'cid:' . $cid;
        }
        $html = self::email_html($snap, $c, $sender, $name, $schedule, $links);
        $text = self::email_text($snap, $c, $sender, $name);
        $sent = $failed = 0;
        [$emails] = self::parse_recipients($c['recipients']);
        foreach ($emails as $email) {
            $ok = self::deliver(self::recipient($email), $sender, $c['subject'], $text, $html, $path, $name, $inline);
            $ok ? $sent++ : $failed++;
        }
        @unlink($path);
        return [$sent, $failed];
    }

    /**
     * Keep the attachment of an e-mail downloadable by link (random token, {@see KEEPDAYS} days), so the format pill
     * and the file name in the e-mail download the report.
     *
     * @param array $snap with images
     * @param string $name attachment file name
     * @param string $content attachment
     * @param int $userid sender
     * @return array ['file' => url, 'charts' => [section index => url]]
     */
    protected static function store_files(array $snap, string $name, string $content, int $userid): array {
        $fs = get_file_storage();
        $ctx = \context_system::instance();
        $token = bin2hex(random_bytes(16));
        $rec = ['contextid' => $ctx->id, 'component' => self::C, 'filearea' => self::FILEAREA, 'itemid' => 0,
            'filepath' => '/' . $token . '/', 'userid' => $userid > 0 ? $userid : null];
        $url = function(string $fn, bool $download) use ($ctx, $token) {
            return \moodle_url::make_pluginfile_url($ctx->id, self::C, self::FILEAREA, 0, '/' . $token . '/', $fn, $download)
                ->out(false);
        };
        $out = ['file' => '', 'charts' => []];
        try {
            $fs->create_file_from_string($rec + ['filename' => $name], $content);
            $out['file'] = $url($name, true);
        } catch (\Throwable $e) {
            debugging('BI report e-mail files: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        return $out;
    }

    /**
     * Delete e-mailed charts / attachments older than {@see KEEPDAYS} days.
     *
     * @param int $now
     * @return int files deleted
     */
    public static function cleanup(int $now): int {
        global $DB;
        $fs = get_file_storage();
        $ids = $DB->get_fieldset_select('files', 'id', "component = ? AND filearea = ? AND filename <> '.' AND timecreated < ?",
            [self::C, self::FILEAREA, $now - self::KEEPDAYS * DAYSECS]);
        $n = 0;
        foreach ($ids as $id) {
            if ($f = $fs->get_file_by_id($id)) {
                $f->delete();
                $n++;
            }
        }
        return $n;
    }

    /**
     * Send one e-mail with the report attached and the charts embedded (inline images).
     *
     * Moodle's email_to_user() takes a single attachment and no inline images, so this follows its rules (no-reply / real
     * sender address, "via" name, reply-to, divert, noemailever, bounce threshold, custom headers, DKIM, mail charset) on the
     * same mailer, and adds the chart images as inline parts.
     *
     * @param \stdClass $user recipient
     * @param \stdClass $from sender
     * @param string $subject
     * @param string $text
     * @param string $html
     * @param string $attachment file path
     * @param string $attachname
     * @param array $inline cid => png binary
     * @return bool
     */
    protected static function deliver(\stdClass $user, \stdClass $from, string $subject, string $text, string $html,
            string $attachment, string $attachname, array $inline): bool {
        global $CFG, $SITE;
        if (!$inline) {
            return email_to_user($user, $from, $subject, $text, $html, $attachment, $attachname, true);
        }
        if (empty($user->email) || !empty($user->deleted)) {
            return false;
        }
        if (defined('BEHAT_SITE_RUNNING') || !empty($CFG->noemailever)) {
            return true;
        }
        if (email_should_be_diverted($user->email)) {
            $subject = "[DIVERTED {$user->email}] $subject";
            $user = clone($user);
            $user->email = $CFG->divertallemailsto;
        }
        if (!validate_email($user->email) || ($user->id > 0 && over_bounce_threshold($user))) {
            return false;
        }
        $mail = get_mailer();
        $noreplydefault = 'noreply@' . get_host_from_url($CFG->wwwroot);
        $noreply = empty($CFG->noreplyaddress) ? $noreplydefault : $CFG->noreplyaddress;
        if (!validate_email($noreply)) {
            $noreply = $noreplydefault;
        }
        $mail->Sender = $noreply;
        $fromdetails = (object)['name' => fullname($from), 'url' => preg_replace('#^https?://#', '', $CFG->wwwroot),
            'siteshortname' => format_string($SITE->shortname)];
        $replyto = [];
        if (can_send_from_real_email_address($from, $user) && validate_email($from->email)) {
            $mail->From = $from->email;
            $mail->FromName = $CFG->emailfromvia == EMAIL_VIA_ALWAYS ? get_string('emailvia', 'core', $fromdetails) :
                $fromdetails->name;
            $replyto = [$from->email, fullname($from)];
        } else {
            $mail->From = $noreply;
            $mail->FromName = $CFG->emailfromvia != EMAIL_VIA_NEVER ? get_string('emailvia', 'core', $fromdetails) :
                $fromdetails->name;
            $replyto = !empty($from->email) && validate_email($from->email) ? [$from->email, fullname($from)] :
                [$noreply, get_string('noreplyname')];
        }
        if (!empty($CFG->emailheaders)) {
            foreach (array_map('trim', explode("\n", $CFG->emailheaders)) as $header) {
                if ($header !== '') {
                    $mail->addCustomHeader($header);
                }
            }
        }
        $mail->Subject = (!empty($CFG->emailsubjectprefix) ? $CFG->emailsubjectprefix . ' ' : '') . $subject;
        $mail->MessageID = generate_email_messageid();
        $mail->WordWrap = 79;
        $mail->isHTML(true);
        $mail->Encoding = 'quoted-printable';
        $mail->Body = $html;
        $mail->AltBody = "\n" . $text . "\n";
        foreach ($inline as $cid => $png) {
            $mail->addStringEmbeddedImage($png, $cid, $cid . '.png', 'base64', 'image/png');
        }
        if ($attachment !== '' && is_readable($attachment)) {
            require_once($CFG->libdir . '/filelib.php');
            $mail->addAttachment($attachment, $attachname, 'base64', mimeinfo('type', $attachname));
        }
        $mail->addAddress($user->email, fullname($user));
        $mail->addReplyTo($replyto[0], $replyto[1]);
        if (!empty($CFG->emaildkimselector)) {
            $domain = substr(strrchr($mail->From, '@'), 1);
            $pempath = "{$CFG->dataroot}/dkim/{$domain}/{$CFG->emaildkimselector}.private";
            if (file_exists($pempath)) {
                $mail->DKIM_domain = $domain;
                $mail->DKIM_private = $pempath;
                $mail->DKIM_selector = $CFG->emaildkimselector;
                $mail->DKIM_identity = $mail->From;
            }
        }
        if ($mail->send()) {
            if ($user->id > 0) {
                set_send_count($user);
            }
            return true;
        }
        debugging('BI report e-mail to ' . $user->email . ' failed: ' . $mail->ErrorInfo, DEBUG_DEVELOPER);
        return false;
    }

    /**
     * Recipient user for an address: the LMS account when one exists, otherwise a stand-in.
     *
     * @param string $email
     * @return \stdClass
     */
    protected static function recipient(string $email): \stdClass {
        global $DB;
        $u = $DB->get_record_select('user', 'LOWER(email) = ? AND deleted = 0 AND suspended = 0', [$email], '*',
            IGNORE_MULTIPLE);
        if ($u) {
            return $u;
        }
        $u = clone(\core_user::get_noreply_user());
        $u->email = $email;
        $u->firstname = $email;
        $u->lastname = '';
        $u->mailformat = 1;
        return $u;
    }

    /**
     * HTML e-mail.
     *
     * @param array $snap
     * @param array $c
     * @param \stdClass $sender
     * @param string $filename
     * @param \stdClass|null $schedule
     * @return string
     */
    protected static function email_html(array $snap, array $c, \stdClass $sender, string $filename,
            ?\stdClass $schedule, array $links = []): string {
        global $OUTPUT;
        $stats = [];
        foreach (array_slice($snap['stats'], 0, 8) as [$l, $v, $t]) {
            $stats[] = ['label' => $l, 'value' => $v, 'trend' => $t, 'hastrend' => $t !== '',
                'down' => $t !== '' && strpos($t, '-') === 0];
        }
        $statrows = array_map(function($chunk) {
            return ['cells' => $chunk];
        }, array_chunk($stats, 4));
        $preview = null;
        $main = $snap['sections'] ? end($snap['sections']) : null;
        if ($main && $main['rows']) {
            $n = min(5, count($main['heads']));
            $preview = [
                'title' => $main['title'],
                'heads' => array_map(function($h, $i) use ($main) {
                    return ['text' => $h, 'num' => !empty($main['num'][$i])];
                }, array_slice($main['heads'], 0, $n), array_keys(array_slice($main['heads'], 0, $n))),
                'rows' => array_map(function($r) use ($n, $main) {
                    $cells = [];
                    foreach (array_slice(array_values($r), 0, $n) as $i => $v) {
                        $cells[] = ['text' => $v, 'num' => !empty($main['num'][$i]), 'first' => $i === 0];
                    }
                    return ['cells' => $cells];
                }, array_slice($main['rows'], 0, 5)),
                'more' => count($main['rows']) > 5 ? get_string('rm_mail_more', self::C, count($main['rows']) - 5) : '',
            ];
        }
        $charts = [];
        foreach ($snap['sections'] as $i => $sec) {
            if (!empty($links['charts'][$i])) {
                $img = $snap['images'][$i];
                $charts[] = ['title' => $sec['title'], 'src' => $links['charts'][$i], 'width' => 576,
                    'height' => (int)round(576 * $img['h'] / $img['w'])];
            }
        }
        $ctx = [
            'charts' => array_slice($charts, 0, 6),
            'hascharts' => (bool)$charts,
            'fileurl' => $links['file'] ?? '',
            'site' => format_string(get_site()->fullname),
            'eyebrow' => get_string('rm_mail_eyebrow', self::C),
            'title' => $snap['title'],
            'scope' => $snap['scope'] !== $snap['title'] ? $snap['scope'] : '',
            'generated' => userdate($snap['generated'], get_string('strftimedatetime', 'langconfig')),
            'period' => $snap['filters'][0][1] ?? '',
            'sender' => fullname($sender),
            'message' => $c['message'] !== '' ? nl2br(s($c['message'])) : '',
            'filters' => array_map(function($r) {
                return ['label' => $r[0], 'value' => $r[1]];
            }, $snap['filters']),
            'hasstats' => (bool)$stats,
            'statrows' => $statrows,
            'preview' => $preview,
            'url' => $snap['url'],
            'filename' => $filename,
            'format' => \core_text::strtoupper($c['format']),
            'schedule' => $schedule ? self::describe($schedule) : '',
            'strings' => [
                'period' => get_string('rm_mail_period', self::C),
                'generated' => get_string('rm_generated', self::C),
                'sentby' => get_string('rm_mail_sentby', self::C),
                'filters' => get_string('rm_appliedfilters', self::C),
                'summary' => get_string('rm_mail_keyfigures', self::C),
                'open' => get_string('rm_mail_open', self::C),
                'charts' => get_string('rm_mail_charts', self::C),
                'download' => get_string('rm_mail_download', self::C),
                'attached' => get_string('rm_mail_attached', self::C),
                'footer' => get_string('rm_mail_footer', self::C, format_string(get_site()->fullname)),
            ],
        ];
        return $OUTPUT->render_from_template('local_businessintelligence/email_report', $ctx);
    }

    /**
     * Plain-text e-mail.
     *
     * @param array $snap
     * @param array $c
     * @param \stdClass $sender
     * @param string $filename
     * @return string
     */
    protected static function email_text(array $snap, array $c, \stdClass $sender, string $filename): string {
        $t = $snap['title'] . "\n" . str_repeat('=', min(60, \core_text::strlen($snap['title']))) . "\n";
        if ($c['message'] !== '') {
            $t .= "\n" . $c['message'] . "\n";
        }
        $t .= "\n" . get_string('rm_appliedfilters', self::C) . ":\n";
        foreach ($snap['filters'] as [$l, $v]) {
            $t .= ' - ' . $l . ': ' . $v . "\n";
        }
        if ($snap['stats']) {
            $t .= "\n" . get_string('rm_mail_keyfigures', self::C) . ":\n";
            foreach ($snap['stats'] as [$l, $v, $tr]) {
                $t .= ' - ' . $l . ': ' . $v . ($tr !== '' ? ' (' . $tr . ')' : '') . "\n";
            }
        }
        $t .= "\n" . get_string('rm_mail_attached', self::C) . ' ' . $filename . "\n" . $snap['url'] . "\n\n" .
            get_string('rm_mail_sentby', self::C) . ' ' . fullname($sender) . "\n";
        return $t;
    }

    /**
     * "Every Monday at 09:00" style description.
     *
     * @param \stdClass $s schedule
     * @return string
     */
    public static function describe(\stdClass $s): string {
        $time = self::timelabel((int)$s->timeofday);
        switch ($s->frequency) {
            case 'weekly':
                return get_string('rm_desc_weekly', self::C, (object)['day' => self::weekdayname((int)$s->weekday),
                    'time' => $time]);
            case 'monthly':
                return (int)$s->monthday ? get_string('rm_desc_monthly', self::C, (object)['day' => (int)$s->monthday,
                    'time' => $time]) : get_string('rm_desc_monthlylast', self::C, $time);
            default:
                return get_string('rm_desc_daily', self::C, $time);
        }
    }

    /**
     * 12-hour time label of minutes after midnight.
     *
     * @param int $tod
     * @return string
     */
    public static function timelabel(int $tod): string {
        $h = intdiv($tod, 60);
        return sprintf('%d:%02d %s', ($h % 12) ?: 12, $tod % 60, $h < 12 ? 'AM' : 'PM');
    }

    /**
     * Weekday name (0 = Sunday).
     *
     * @param int $d
     * @return string
     */
    public static function weekdayname(int $d): string {
        return get_string(['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'][$d], 'calendar');
    }

    /**
     * Next run after a moment, in the owner's time zone.
     *
     * @param \stdClass $s schedule (frequency, weekday, monthday, timeofday, userid)
     * @param int $after
     * @return int
     */
    public static function next_run(\stdClass $s, int $after): int {
        global $DB;
        $owner = $DB->get_record('user', ['id' => $s->userid]);
        $tz = \core_date::get_user_timezone_object($owner ?: null);
        $h = intdiv((int)$s->timeofday, 60);
        $m = (int)$s->timeofday % 60;
        $now = (new \DateTimeImmutable('@' . $after))->setTimezone($tz);
        $c = $now->setTime($h, $m, 0);
        switch ($s->frequency) {
            case 'weekly':
                for ($i = 0; $i < 8 && ((int)$c->format('w') !== (int)$s->weekday || $c->getTimestamp() <= $after); $i++) {
                    $c = $c->modify('+1 day')->setTime($h, $m, 0);
                }
                return $c->getTimestamp();
            case 'monthly':
                $at = function(\DateTimeImmutable $base) use ($s, $h, $m) {
                    $first = $base->setDate((int)$base->format('Y'), (int)$base->format('n'), 1);
                    $last = (int)$first->format('t');
                    $day = (int)$s->monthday ? min((int)$s->monthday, $last) : $last;
                    return $first->setDate((int)$first->format('Y'), (int)$first->format('n'), $day)->setTime($h, $m, 0);
                };
                $c = $at($now);
                if ($c->getTimestamp() <= $after) {
                    $c = $at($now->setDate((int)$now->format('Y'), (int)$now->format('n'), 1)->modify('+1 month'));
                }
                return $c->getTimestamp();
            default:
                if ($c->getTimestamp() <= $after) {
                    $c = $c->modify('+1 day')->setTime($h, $m, 0);
                }
                return $c->getTimestamp();
        }
    }

    /**
     * Create or update a schedule of the current user.
     *
     * @param array $c clean data
     * @param int $id 0 = new
     * @return \stdClass
     */
    public static function save(array $c, int $id = 0): \stdClass {
        global $DB, $USER;
        $now = time();
        $rec = $id ? self::own($id) : (object)['userid' => $USER->id, 'timecreated' => $now, 'enabled' => 1,
            'lastrun' => 0, 'laststatus' => ''];
        foreach (['report', 'source', 'title', 'recipients', 'subject', 'message', 'format', 'usefilters', 'frequency',
                'weekday', 'monthday', 'timeofday'] as $k) {
            $rec->$k = $c[$k];
        }
        $rec->companyid = filters::company_id();
        $rec->filters = json_encode($c['filters']);
        $rec->viewdata = json_encode($c['view']);
        $rec->timemodified = $now;
        $rec->nextrun = self::next_run($rec, $now);
        if ($id) {
            $DB->update_record(self::TABLE, $rec);
        } else {
            $rec->id = $DB->insert_record(self::TABLE, $rec);
        }
        return $rec;
    }

    /**
     * A schedule owned by the current user.
     *
     * @param int $id
     * @return \stdClass
     */
    public static function own(int $id): \stdClass {
        global $DB, $USER;
        return $DB->get_record(self::TABLE, ['id' => $id, 'userid' => $USER->id], '*', MUST_EXIST);
    }

    /**
     * Clean data stored in a schedule.
     *
     * @param \stdClass $s
     * @return array
     */
    public static function data_of(\stdClass $s): array {
        return [
            'report' => $s->report, 'source' => $s->source, 'title' => $s->title, 'recipients' => $s->recipients,
            'subject' => $s->subject, 'message' => (string)$s->message, 'format' => $s->format,
            'usefilters' => (int)$s->usefilters, 'filters' => json_decode((string)$s->filters, true) ?: [],
            'view' => reportexport::clean_view(json_decode((string)$s->viewdata, true) ?: []),
            'frequency' => $s->frequency, 'weekday' => (int)$s->weekday, 'monthday' => (int)$s->monthday,
            'timeofday' => (int)$s->timeofday,
        ];
    }

    /**
     * Schedules of the current user for display.
     *
     * @return array
     */
    public static function list_own(): array {
        global $DB, $USER;
        $out = [];
        foreach ($DB->get_records(self::TABLE, ['userid' => $USER->id], 'timecreated DESC') as $s) {
            $d = self::data_of($s);
            $out[] = $d + [
                'id' => (int)$s->id,
                'enabled' => (int)$s->enabled,
                'reportname' => $s->report === 'dashboard' ? get_string('heading', self::C) :
                    get_string('report_' . $s->report, self::C),
                'describe' => self::describe($s),
                'next' => $s->enabled ? userdate($s->nextrun, get_string('strftimedatetimeshort', 'langconfig')) : '',
                'last' => $s->lastrun ? userdate($s->lastrun, get_string('strftimedatetimeshort', 'langconfig')) : '',
                'status' => (string)$s->laststatus,
                'failed' => strpos((string)$s->laststatus, '!') === 0,
                'count' => count(self::parse_recipients($s->recipients)[0]),
            ];
        }
        return $out;
    }

    /**
     * Hidden icon set and settings read by the "Send over email" popup (amd/src/reportmail.js).
     *
     * @return string HTML
     */
    public static function ui_html(): string {
        global $USER;
        $icons = '';
        foreach (['mail', 'send', 'calendar-clock', 'clock', 'x', 'trash', 'pencil', 'check', 'circle-check', 'file-text',
                'file-spreadsheet', 'sliders-horizontal', 'users', 'repeat', 'pause', 'play', 'rotate-ccw', 'history',
                'info', 'at-sign', 'download', 'calendar'] as $i) {
            $icons .= \html_writer::tag('span', icons::svg($i), ['data-icon' => $i]);
        }
        $can = has_capability('local/businessintelligence:emailreports', \context_system::instance());
        return \html_writer::div($icons, '', ['data-region' => 'lbi-rm-config', 'hidden' => 'hidden',
            'data-canemail' => $can ? 1 : 0, 'data-email' => $USER->email ?? '',
            'data-sesskey' => sesskey(), 'data-tz' => \core_date::get_user_timezone($USER),
            'data-exporturl' => (new \moodle_url('/local/businessintelligence/export.php'))->out(false)]);
    }

    /**
     * Send every due schedule (scheduled task).
     *
     * @param int $now
     * @return int schedules processed
     */
    public static function run_due(int $now): int {
        global $DB;
        $due = $DB->get_records_select(self::TABLE, 'enabled = 1 AND nextrun > 0 AND nextrun <= ?', [$now], 'nextrun ASC', '*',
            0, self::BATCH);
        $n = 0;
        foreach ($due as $s) {
            $n++;
            $status = '';
            $owner = $DB->get_record('user', ['id' => $s->userid, 'deleted' => 0]);
            try {
                if (!$owner || $owner->suspended) {
                    $s->enabled = 0;
                    throw new \moodle_exception('rm_err_owner', self::C);
                }
                \core\cron::setup_user($owner);
                $ctx = \context_system::instance();
                if (!has_capability('local/businessintelligence:view', $ctx) ||
                        !has_capability('local/businessintelligence:emailreports', $ctx)) {
                    $s->enabled = 0;
                    throw new \moodle_exception('rm_err_owner', self::C);
                }
                filters::$companyoverride = (int)$s->companyid;
                [$sent, $failed] = self::send(self::data_of($s), $owner, $s);
                $status = get_string('rm_status_sent', self::C, $sent) . ($failed ? ' · ' .
                    get_string('rm_status_failed', self::C, $failed) : '');
                if (!$sent) {
                    $status = '!' . $status;
                }
                mtrace('  report e-mail schedule ' . $s->id . ': ' . $status);
            } catch (\Throwable $e) {
                $status = '!' . \core_text::substr($e->getMessage(), 0, 240);
                mtrace('  report e-mail schedule ' . $s->id . ' failed: ' . $e->getMessage());
            } finally {
                filters::$companyoverride = null;
            }
            $s->lastrun = $now;
            $s->laststatus = \core_text::substr($status, 0, 250);
            $s->nextrun = self::next_run($s, max($now, (int)$s->nextrun));
            $DB->update_record(self::TABLE, $s);
        }
        \core\cron::setup_user();
        return $n;
    }
}
