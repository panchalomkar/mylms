<?php
namespace local_airoleplay_assignments\event;
defined('MOODLE_INTERNAL') || die();

class observer {
    public static function update_assignment_status(\core\event\base $event): void {
        global $DB;
        $session = $DB->get_record('airoleplay_session', ['id' => $event->objectid]);
        if (!$session) return;
        $engine = new \local_airoleplay_assignments\engine\assignment_engine();
        $engine->update_assignment_status($session->userid, $session->airoleplay, !empty($event->other['passed']));
    }

    public static function check_remediation(\core\event\base $event): void {
        $engine = new \local_airoleplay_assignments\engine\assignment_engine();
        $engine->check_and_trigger_remediation($event->objectid);
    }
}
