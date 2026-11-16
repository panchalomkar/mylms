<?php
namespace local_airoleplay_ai\memory;
defined('MOODLE_INTERNAL') || die();

class conversation_memory {
    public function get_history(int $session_id): array {
        global $DB;
        $records = $DB->get_records(
            'airoleplay_message',
            ['session' => $session_id],
            'turn ASC',
            'id, role, content, turn'
        );
        return array_values((array)$records);
    }

    public function clear(int $session_id): void {
        // Memory is in DB - no in-memory cache to clear.
    }
}
