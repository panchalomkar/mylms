<?php
/**
 * Diagnostic (read-only): shows what is actually stored in local_skillgap_response
 * for recent completed attempts — the chosen option, whether it is really the
 * correct option, and the stored iscorrect flag.
 *
 * Place at: local/skillgap/admin/check_attempt.php
 * Visit:    <yoursite>/local/skillgap/admin/check_attempt.php
 *   optional: ?userid=116   (filter to one user)   ?limit=5
 * Admin only. Makes NO changes.
 */
require_once(dirname(__DIR__, 3) . '/config.php');
require_login();
require_capability('local/skillgap:admin', context_system::instance());

global $DB;
header('Content-Type: text/plain; charset=utf-8');

$userid = optional_param('userid', 0, PARAM_INT);
$limit  = optional_param('limit', 8, PARAM_INT);

$where  = "a.status = 'completed'";
$params = [];
if ($userid) { $where .= " AND a.userid = :uid"; $params['uid'] = $userid; }

$attempts = $DB->get_records_sql(
    "SELECT a.id, a.userid, a.assessmentid, a.timecompleted, ass.title
       FROM {local_skillgap_attempt} a
       JOIN {local_skillgap_assessment} ass ON ass.id = a.assessmentid
      WHERE $where
      ORDER BY a.timecompleted DESC
      LIMIT $limit",
    $params
);

if (!$attempts) { echo "No completed attempts found.\n"; exit; }

foreach ($attempts as $att) {
    $u = $DB->get_record('user', ['id' => $att->userid], 'firstname,lastname', IGNORE_MISSING);
    $uname = $u ? trim($u->firstname . ' ' . $u->lastname) : ('user#' . $att->userid);
    echo "==================================================================\n";
    echo "ATTEMPT {$att->id}  |  {$uname}  |  \"{$att->title}\"\n";
    echo "------------------------------------------------------------------\n";

    $resp = $DB->get_records('local_skillgap_response', ['attemptid' => $att->id], 'id ASC');
    if (!$resp) { echo "  (no responses stored for this attempt)\n\n"; continue; }

    $total = 0; $stored_correct = 0; $actually_correct = 0;
    foreach ($resp as $r) {
        $total++;
        if ((int)$r->iscorrect === 1) { $stored_correct++; }

        // The option the response points to.
        $chosen = $DB->get_record('local_skillgap_qoption', ['id' => $r->optionid], 'id,optiontext,iscorrect,questionid', IGNORE_MISSING);
        // The option that is REALLY correct for that question.
        $correct = $DB->get_record_select('local_skillgap_qoption',
            'questionid = :qid AND iscorrect = 1', ['qid' => $r->questionid], 'id,optiontext', IGNORE_MULTIPLE);

        $chosen_txt  = $chosen  ? mb_substr($chosen->optiontext, 0, 34)  : '(optionid ' . $r->optionid . ' NOT FOUND)';
        $correct_txt = $correct ? mb_substr($correct->optiontext, 0, 34) : '(none)';
        $match = ($chosen && $correct && (int)$chosen->id === (int)$correct->id);
        if ($match) { $actually_correct++; }

        printf("  Q%-5d chosenOpt=%-6d stored_iscorrect=%d  | chose: %-36s | correct: %-36s | %s\n",
            $r->questionid, $r->optionid, (int)$r->iscorrect, $chosen_txt, $correct_txt,
            $match ? 'MATCH' : 'DIFFERENT');
    }
    $pct = $total ? round($stored_correct / $total * 100) : 0;
    echo "------------------------------------------------------------------\n";
    echo "  responses={$total}  stored_correct={$stored_correct}  actually_correct={$actually_correct}  displayed%={$pct}\n";
    if ($stored_correct !== $actually_correct) {
        echo "  >>> MISMATCH: stored iscorrect does NOT match the real correct option.\n";
    }
    echo "\n";
}