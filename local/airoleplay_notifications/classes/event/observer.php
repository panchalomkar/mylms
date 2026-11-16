<?php
namespace local_airoleplay_notifications\event;
defined('MOODLE_INTERNAL') || die();

class observer {
    public static function send_coaching_notification(\core\event\base $event): void {
        \local_airoleplay_notifications\handler\notification_handler::send_coaching_notification(
            $event->relateduserid,
            $event->objectid
        );
    }

    public static function check_pending_reminders(\core\event\base $event): void {
        // Lightweight - heavy lifting done by scheduled task.
    }
}
