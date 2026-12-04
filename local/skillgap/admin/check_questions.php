<?php
/**
 * Diagnostic (read-only): lists every question and how many of its options are
 * marked correct. A healthy MCQ has EXACTLY ONE correct option.
 *
 * Place at: local/skillgap/admin/check_questions.php
 * Visit:    <yoursite>/local/skillgap/admin/check_questions.php
 * Admin only. Makes NO changes to the database.
 */
require_once(dirname(__DIR__, 3) . '/config.php');
require_login();
require_capability('local/skillgap:admin', context_system::instance());

global $DB;
header('Content-Type: text/plain; charset=utf-8');

$questions = $DB->get_records('local_skillgap_question', null, 'compid ASC, id ASC');

$bad = 0;
$total = 0;
echo "QID    COMP  SUB    OPTS  CORRECT  VERDICT                QUESTION\n";
echo "------------------------------------------------------------------------------\n";
foreach ($questions as $q) {
    $total++;
    $opts = $DB->get_records('local_skillgap_qoption', ['questionid' => $q->id]);
    $nopts = count($opts);
    $ncorrect = 0;
    foreach ($opts as $o) {
        if ((int)$o->iscorrect === 1) { $ncorrect++; }
    }
    $verdict = ($ncorrect === 1) ? 'OK' : '*** BAD: ' . $ncorrect . ' correct ***';
    if ($ncorrect !== 1) { $bad++; }

    $sub = $q->subcompid ? $q->subcompid : '-';
    printf("%-6d %-5d %-6s %-5d %-8d %-22s %s\n",
        $q->id, $q->compid, $sub, $nopts, $ncorrect, $verdict,
        mb_substr(trim(strip_tags($q->questiontext)), 0, 60));
}

echo "------------------------------------------------------------------------------\n";
echo "Total questions: {$total}    Bad (not exactly 1 correct): {$bad}\n";
echo ($bad === 0)
    ? "\nAll questions have exactly one correct option. Data is clean.\n"
    : "\nThe BAD questions above are why wrong answers score as correct.\n"
    . "Fix: open each in the admin Questions editor and re-save with the right\n"
    . "single correct option (that re-writes the options with correct flags).\n";