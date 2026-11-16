<?php
/**
 * AI Orchestration Engine - core coordinator for all AI providers.
 *
 * Routes requests to appropriate AI provider (Ollama/OpenAI/Anthropic/etc),
 * handles fallback, caching, token tracking, and prompt management.
 *
 * @package    local_airoleplay_ai
 * @copyright  2024 Enterprise AI Learning Platform
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_airoleplay_ai\orchestrator;

use local_airoleplay_ai\provider\provider_factory;
use local_airoleplay_ai\memory\conversation_memory;
use local_airoleplay_ai\prompt\prompt_builder;
use local_airoleplay_ai\cache\ai_cache;
use local_airoleplay_ai\queue\evaluation_queue;
use moodle_exception;

defined('MOODLE_INTERNAL') || die();

/**
 * Main AI orchestrator: single point of entry for all AI operations.
 */
class ai_orchestrator {

    /** @var provider_factory */
    private provider_factory $factory;

    /** @var conversation_memory */
    private conversation_memory $memory;

    /** @var prompt_builder */
    private prompt_builder $prompts;

    /** @var ai_cache */
    private ai_cache $cache;

    /** @var array Plugin config */
    private array $config;

    public function __construct() {
        $this->factory  = new provider_factory();
        $this->memory   = new conversation_memory();
        $this->prompts  = new prompt_builder();
        $this->cache    = new ai_cache();
        $this->config   = $this->load_config();
    }

    // ----------------------------------------------------------------
    // CHAT: Generate AI persona response
    // ----------------------------------------------------------------

    /**
     * Generate the next AI message in a roleplay conversation.
     *
     * @param  int    $sessionid   airoleplay_session.id
     * @param  string $user_message The learner's latest message
     * @param  array  $context     Scenario/persona/language context
     * @return array  ['content' => string, 'tokens' => int, 'provider' => string]
     */
    public function generate_chat_response(int $sessionid, string $user_message, array $context): array {
        global $DB;

        // Build full conversation history for context window.
        $history  = $this->memory->get_history($sessionid);
        $scenario = $context['scenario'];
        $persona  = $context['persona'];
        $language = $context['language'] ?? 'en';

        // Build system prompt (persona + scenario + language + instructions).
        $system_prompt = $this->prompts->build_chat_system_prompt($scenario, $persona, $language);

        // Construct messages array for LLM.
        $messages = $this->build_messages_array($system_prompt, $history, $user_message);

        // Select provider (with fallback chain).
        $provider = $this->get_provider_with_fallback($context['ai_provider'] ?? null);

        // Attempt cache hit for identical context (rare in roleplay, but useful for openers).
        $cache_key = $this->cache->make_key('chat', md5($system_prompt . json_encode(array_slice($history, -3)) . $user_message));
        if ($this->config['enable_cache'] && ($cached = $this->cache->get($cache_key))) {
            return array_merge($cached, ['cached' => true]);
        }

        // Call AI provider.
        $start_time = microtime(true);
        try {
            $result = $provider->chat($messages, [
                'temperature'  => $this->get_temperature($scenario, $persona),
                'max_tokens'   => $this->config['max_response_tokens'],
                'stream'       => false, // Streaming handled at HTTP layer via SSE endpoint.
                'stop'         => null,
            ]);
        } catch (\Throwable $e) {
            // Attempt fallback provider.
            $result = $this->try_fallback_provider($messages, $e);
        }

        $latency_ms = (int)((microtime(true) - $start_time) * 1000);

        // Persist AI usage for cost tracking.
        $this->log_ai_usage($sessionid, $provider->get_name(), $provider->get_model(), 'chat', $result, $latency_ms);

        // Cache successful response.
        if ($this->config['enable_cache']) {
            $this->cache->set($cache_key, ['content' => $result['content'], 'tokens' => $result['tokens']]);
        }

        return [
            'content'  => $result['content'],
            'tokens'   => $result['tokens'],
            'provider' => $provider->get_name(),
            'model'    => $provider->get_model(),
            'cached'   => false,
        ];
    }

    // ----------------------------------------------------------------
    // EVALUATION: Full session AI evaluation
    // ----------------------------------------------------------------

    /**
     * Run comprehensive AI evaluation on a completed session.
     *
     * AI automatically:
     * - Infers relevant competencies from scenario objectives
     * - Scores each competency based on conversation evidence
     * - Identifies mandatory phrase usage
     * - Generates coaching summary
     * - Produces improvement recommendations
     * - Maps to Moodle competencies if configured
     *
     * @param  int   $sessionid
     * @param  array $context   Full scenario + session context
     * @return array Evaluation result structure
     */
    public function evaluate_session(int $sessionid, array $context): array {
        global $DB;

        // Retrieve full transcript.
        $messages = $DB->get_records(
            'airoleplay_message',
            ['session' => $sessionid],
            'turn ASC',
            'id, role, content, sentiment, response_time, timecreated'
        );

        $transcript = $this->format_transcript_for_evaluation(array_values($messages));
        $scenario   = $context['scenario'];
        $language   = $context['language'] ?? 'en';

        // Build evaluation prompt - AI infers competencies, scores everything.
        $eval_prompt = $this->prompts->build_evaluation_prompt($scenario, $transcript, $language);

        $provider = $this->get_provider_with_fallback(
            $scenario->ai_provider ?? null,
            'evaluation' // Evaluation needs more capable model.
        );

        $start_time = microtime(true);
        $raw_result = $provider->chat([
            ['role' => 'user', 'content' => $eval_prompt]
        ], [
            'temperature' => 0.1, // Low temperature for consistent evaluation.
            'max_tokens'  => 4096,
            'stream'      => false,
        ]);
        $latency_ms = (int)((microtime(true) - $start_time) * 1000);

        // Parse structured JSON response from AI.
        $evaluation = $this->parse_evaluation_response($raw_result['content']);

        // Validate and sanitize scores.
        $evaluation = $this->validate_evaluation($evaluation, $scenario);

        // Log usage.
        $this->log_ai_usage($sessionid, $provider->get_name(), $provider->get_model(), 'evaluation', $raw_result, $latency_ms);

        return $evaluation;
    }

    // ----------------------------------------------------------------
    // COMPETENCY INFERENCE: Auto-infer from scenario objective
    // ----------------------------------------------------------------

    /**
     * Ask AI to infer relevant competencies from a scenario description.
     * Called when admin saves a scenario - no manual competency setup needed.
     *
     * @param  string $objective    Scenario learning objective text
     * @param  string $industry     Scenario industry
     * @param  string $persona_type Type of persona
     * @return array  ['key' => string, 'label' => string, 'weight' => float][]
     */
    public function infer_competencies(string $objective, string $industry, string $persona_type): array {
        $prompt = $this->prompts->build_competency_inference_prompt($objective, $industry, $persona_type);

        $provider = $this->get_provider_with_fallback();

        $result = $provider->chat([
            ['role' => 'user', 'content' => $prompt]
        ], [
            'temperature' => 0.2,
            'max_tokens'  => 1024,
            'stream'      => false,
        ]);

        $competencies = $this->parse_json_response($result['content']);

        // Validate structure.
        return array_filter($competencies, fn($c) => isset($c['key'], $c['label'], $c['weight']));
    }

    // ----------------------------------------------------------------
    // SENTIMENT ANALYSIS: Per-message real-time analysis
    // ----------------------------------------------------------------

    /**
     * Run lightweight sentiment + confidence analysis on a single user message.
     * Used for real-time evaluation indicators in UI.
     *
     * @param  string $message User message text
     * @param  string $language Message language code
     * @return array ['sentiment' => string, 'score' => float, 'confidence' => float, 'keywords' => array]
     */
    public function analyze_message(string $message, string $language = 'en'): array {
        // Use cached lightweight model for per-message analysis.
        $cache_key = $this->cache->make_key('sentiment', md5($message . $language));
        if ($cached = $this->cache->get($cache_key)) {
            return $cached;
        }

        $prompt = $this->prompts->build_sentiment_prompt($message, $language);
        $provider = $this->get_provider_with_fallback(null, 'fast');

        $result = $provider->chat([
            ['role' => 'user', 'content' => $prompt]
        ], [
            'temperature' => 0.0,
            'max_tokens'  => 256,
            'stream'      => false,
        ]);

        $analysis = $this->parse_json_response($result['content']);
        $analysis = array_merge([
            'sentiment'  => 'neutral',
            'score'      => 0.5,
            'confidence' => 0.5,
            'keywords'   => [],
        ], $analysis);

        $this->cache->set($cache_key, $analysis, 3600);
        return $analysis;
    }

    // ----------------------------------------------------------------
    // COACHING REPORT: Generate rich coaching feedback
    // ----------------------------------------------------------------

    /**
     * Generate detailed coaching report with ideal responses and learning paths.
     *
     * @param  int   $sessionid
     * @param  array $evaluation Result from evaluate_session()
     * @param  array $context    Full session/scenario context
     * @return array Coaching report structure
     */
    public function generate_coaching_report(int $sessionid, array $evaluation, array $context): array {
        $prompt = $this->prompts->build_coaching_prompt($evaluation, $context);

        $provider = $this->get_provider_with_fallback($context['scenario']->ai_provider ?? null);

        $result = $provider->chat([
            ['role' => 'user', 'content' => $prompt]
        ], [
            'temperature' => 0.4,
            'max_tokens'  => 3000,
            'stream'      => false,
        ]);

        return $this->parse_json_response($result['content']);
    }

    // ----------------------------------------------------------------
    // INTERNAL HELPERS
    // ----------------------------------------------------------------

    /**
     * Get the appropriate AI provider with fallback logic.
     */
    private function get_provider_with_fallback(?string $preferred = null, string $task = 'chat'): object {
        $chain = $this->build_fallback_chain($preferred, $task);

        foreach ($chain as $provider_name) {
            try {
                $provider = $this->factory->make($provider_name);
                if ($provider->is_available()) {
                    return $provider;
                }
            } catch (\Throwable $e) {
                debugging("AI provider '$provider_name' unavailable: " . $e->getMessage(), DEBUG_DEVELOPER);
                continue;
            }
        }

        throw new moodle_exception('noaiprovideravailable', 'mod_airoleplay');
    }

    /**
     * Build provider fallback chain based on config.
     */
    private function build_fallback_chain(?string $preferred, string $task): array {
        $chain = [];

        // 1. Instance-level override.
        if ($preferred && $preferred !== 'global') {
            $chain[] = $preferred;
        }

        // 2. Global admin configured primary provider.
        $chain[] = $this->config['primary_provider'];

        // 3. Fallback providers.
        foreach ($this->config['fallback_providers'] as $fb) {
            if (!in_array($fb, $chain)) {
                $chain[] = $fb;
            }
        }

        return $chain;
    }

    /**
     * Attempt response with fallback provider on primary failure.
     */
    private function try_fallback_provider(array $messages, \Throwable $original_error): array {
        $fallbacks = $this->config['fallback_providers'];

        foreach ($fallbacks as $provider_name) {
            try {
                $provider = $this->factory->make($provider_name);
                if ($provider->is_available()) {
                    debugging("Falling back to provider: $provider_name", DEBUG_DEVELOPER);
                    return $provider->chat($messages, ['temperature' => 0.7, 'max_tokens' => 1024]);
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        throw $original_error; // All fallbacks exhausted.
    }

    /**
     * Get temperature based on persona aggression/difficulty.
     */
    private function get_temperature(object $scenario, ?object $persona): float {
        $base = match($scenario->difficulty) {
            'easy'   => 0.5,
            'medium' => 0.7,
            'hard'   => 0.8,
            'expert' => 0.9,
            default  => 0.7,
        };

        // Increase temperature for more aggressive/unpredictable personas.
        if ($persona && isset($persona->aggression)) {
            $base += ($persona->aggression / 100) * 0.15;
        }

        return min($base, 1.0);
    }

    /**
     * Build the messages array for the LLM API call.
     */
    private function build_messages_array(string $system_prompt, array $history, string $user_message): array {
        $messages = [['role' => 'system', 'content' => $system_prompt]];

        // Add conversation history (limit to avoid context overflow).
        $max_history = $this->config['max_history_turns'] ?? 20;
        $recent = array_slice($history, -($max_history * 2));

        foreach ($recent as $msg) {
            $messages[] = [
                'role'    => $msg->role === 'assistant' ? 'assistant' : 'user',
                'content' => $msg->content,
            ];
        }

        // Add current user message.
        $messages[] = ['role' => 'user', 'content' => $user_message];

        return $messages;
    }

    /**
     * Format transcript for evaluation prompt.
     */
    private function format_transcript_for_evaluation(array $messages): string {
        $lines = [];
        foreach ($messages as $msg) {
            $speaker = $msg->role === 'user' ? 'LEARNER' : 'AI PERSONA';
            $lines[] = "[$speaker]: {$msg->content}";
        }
        return implode("\n\n", $lines);
    }

    /**
     * Parse and validate AI evaluation JSON response.
     */
    private function parse_evaluation_response(string $raw): array {
        $data = $this->parse_json_response($raw);

        // Ensure required top-level keys.
        $required = ['overall_score', 'competencies', 'summary', 'strengths', 'improvements'];
        foreach ($required as $key) {
            if (!isset($data[$key])) {
                $data[$key] = $this->get_evaluation_default($key);
            }
        }

        return $data;
    }

    /**
     * Safe JSON parser that handles markdown code fences.
     */
    private function parse_json_response(string $raw): array {
        // Strip markdown code fences if present.
        $cleaned = preg_replace('/^```(?:json)?\s*/m', '', $raw);
        $cleaned = preg_replace('/\s*```$/m', '', $cleaned);
        $cleaned = trim($cleaned);

        $decoded = json_decode($cleaned, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            // Try extracting JSON from within larger text.
            if (preg_match('/\{[\s\S]+\}/m', $cleaned, $matches)) {
                $decoded = json_decode($matches[0], true);
            }
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Validate evaluation scores are within acceptable range.
     */
    private function validate_evaluation(array $evaluation, object $scenario): array {
        // Clamp overall score.
        if (isset($evaluation['overall_score'])) {
            $evaluation['overall_score'] = max(0, min(100, (float)$evaluation['overall_score']));
        }

        // Clamp competency scores.
        if (isset($evaluation['competencies']) && is_array($evaluation['competencies'])) {
            foreach ($evaluation['competencies'] as &$comp) {
                $comp['score'] = max(0, min(100, (float)($comp['score'] ?? 0)));
            }
        }

        return $evaluation;
    }

    /**
     * Log AI usage to database for cost monitoring.
     */
    private function log_ai_usage(
        ?int $sessionid,
        string $provider,
        string $model,
        string $call_type,
        array $result,
        int $latency_ms
    ): void {
        global $DB, $USER;

        $record = new \stdClass();
        $record->session          = $sessionid;
        $record->userid           = $USER->id;
        $record->provider         = $provider;
        $record->model            = $model;
        $record->call_type        = $call_type;
        $record->prompt_tokens    = $result['prompt_tokens'] ?? 0;
        $record->completion_tokens = $result['completion_tokens'] ?? 0;
        $record->total_tokens     = $result['tokens'] ?? 0;
        $record->cost_usd         = $this->calculate_cost($provider, $model, $result);
        $record->latency_ms       = $latency_ms;
        $record->cached           = 0;
        $record->timecreated      = time();

        $DB->insert_record('airoleplay_ai_usage', $record);
    }

    /**
     * Calculate approximate cost in USD for cost monitoring.
     */
    private function calculate_cost(string $provider, string $model, array $result): float {
        // Price tables (USD per 1M tokens) - update as pricing changes.
        $pricing = [
            'openai' => [
                'gpt-4o'           => ['input' => 5.00,  'output' => 15.00],
                'gpt-4o-mini'      => ['input' => 0.15,  'output' => 0.60],
                'gpt-3.5-turbo'    => ['input' => 0.50,  'output' => 1.50],
            ],
            'anthropic' => [
                'claude-sonnet-4-20250514' => ['input' => 3.00, 'output' => 15.00],
                'claude-haiku'             => ['input' => 0.25, 'output' => 1.25],
            ],
            'ollama' => [], // Self-hosted, $0 cost.
            'gemini' => [
                'gemini-2.0-flash' => ['input' => 0.075, 'output' => 0.30],
            ],
        ];

        $pt = $result['prompt_tokens']     ?? 0;
        $ct = $result['completion_tokens'] ?? 0;

        if (!isset($pricing[$provider][$model])) {
            return 0.0; // Unknown pricing - log as $0.
        }

        $p = $pricing[$provider][$model];
        return (($pt * $p['input']) + ($ct * $p['output'])) / 1_000_000;
    }

    /**
     * Get default value for missing evaluation key.
     */
    private function get_evaluation_default(string $key): mixed {
        return match($key) {
            'overall_score' => 0,
            'competencies'  => [],
            'summary'       => 'Evaluation could not be generated.',
            'strengths'     => [],
            'improvements'  => [],
            default         => null,
        };
    }

    /**
     * Load plugin configuration from Moodle admin settings.
     */
    private function load_config(): array {
        return [
            'primary_provider'    => get_config('local_airoleplay_ai', 'primary_provider') ?: 'ollama',
            'fallback_providers'  => explode(',', get_config('local_airoleplay_ai', 'fallback_providers') ?: 'openai'),
            'enable_cache'        => (bool)(get_config('local_airoleplay_ai', 'enable_cache') ?? true),
            'max_response_tokens' => (int)(get_config('local_airoleplay_ai', 'max_response_tokens') ?? 1024),
            'max_history_turns'   => (int)(get_config('local_airoleplay_ai', 'max_history_turns') ?? 20),
        ];
    }
}
