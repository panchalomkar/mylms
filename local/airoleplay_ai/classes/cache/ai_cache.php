<?php
namespace local_airoleplay_ai\cache;
defined('MOODLE_INTERNAL') || die();

class ai_cache {
    private \cache $store;

    public function __construct() {
        $this->store = \cache::make('local_airoleplay_ai', 'ai_responses');
    }

    public function get(string $key): mixed {
        try {
            $val = $this->store->get($key);
            return $val !== false ? $val : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function set(string $key, mixed $value, int $ttl = 3600): void {
        try {
            $this->store->set($key, $value);
        } catch (\Throwable $e) {
            // Cache failure is non-fatal.
        }
    }

    public function make_key(string $type, string $hash): string {
        return substr("air_{$type}_{$hash}", 0, 250);
    }
}
