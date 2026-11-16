<?php
defined('MOODLE_INTERNAL') || die();
$definitions = [
    'ai_responses' => [
        'mode'       => cache_store::MODE_APPLICATION,
        'ttl'        => 3600,
        'maxsize'    => 500,
        'simplekeys' => true,
    ],
    'analytics' => [
        'mode'       => cache_store::MODE_APPLICATION,
        'ttl'        => 86400,
        'simplekeys' => true,
    ],
];
