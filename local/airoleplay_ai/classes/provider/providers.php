<?php
/**
 * AI Provider Factory - creates provider instances based on config.
 *
 * @package    local_airoleplay_ai
 * @copyright  2024 Enterprise AI Learning Platform
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_airoleplay_ai\provider;

defined('MOODLE_INTERNAL') || die();

class provider_factory {

    private static array $instances = [];

    /**
     * Create or return a cached provider instance.
     */
    public function make(string $provider_name): abstract_provider {
        if (!isset(self::$instances[$provider_name])) {
            self::$instances[$provider_name] = match($provider_name) {
                'ollama'    => new ollama_provider(),
                'openai'    => new openai_provider(),
                'anthropic' => new anthropic_provider(),
                'gemini'    => new gemini_provider(),
                'azure'     => new azure_openai_provider(),
                'deepseek'  => new deepseek_provider(),
                default     => throw new \coding_exception("Unknown AI provider: $provider_name"),
            };
        }
        return self::$instances[$provider_name];
    }
}

// ====================================================================
// ABSTRACT BASE PROVIDER
// ====================================================================

abstract class abstract_provider {

    protected string $name;
    protected string $model;
    protected array  $config;

    abstract public function chat(array $messages, array $options): array;
    abstract public function is_available(): bool;

    public function get_name(): string { return $this->name; }
    public function get_model(): string { return $this->model; }

    /**
     * Make HTTP request with proper error handling.
     */
    protected function http_post(string $url, array $payload, array $headers = []): array {
        $curl = new \curl(['proxy' => true]);
        $curl->setHeader(array_merge([
            'Content-Type: application/json',
        ], $headers));

        $response = $curl->post($url, json_encode($payload));
        $info = $curl->get_info();

        if ($curl->errno !== 0) {
            throw new \moodle_exception('aiprovidercurlerror', 'local_airoleplay_ai', '', $curl->error);
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \moodle_exception('aiproviderinvalidjson', 'local_airoleplay_ai', '', $response);
        }

        if (($info['http_code'] ?? 0) >= 400) {
            $error = $data['error']['message'] ?? $data['error'] ?? "HTTP {$info['http_code']}";
            throw new \moodle_exception('aiproviderhttp', 'local_airoleplay_ai', '', $error);
        }

        return $data;
    }
}

// ====================================================================
// OLLAMA PROVIDER (Self-hosted, primary open-source)
// ====================================================================

class ollama_provider extends abstract_provider {

    public function __construct() {
        $this->name   = 'ollama';
        $this->model  = get_config('local_airoleplay_ai', 'ollama_model') ?: 'llama3.1:8b';
        $this->config = [
            'base_url' => get_config('local_airoleplay_ai', 'ollama_url') ?: 'http://localhost:11434',
        ];
    }

    public function chat(array $messages, array $options): array {
        $payload = [
            'model'    => $this->model,
            'messages' => $messages,
            'stream'   => false,
            'options'  => [
                'temperature' => $options['temperature'] ?? 0.7,
                'num_predict' => $options['max_tokens']  ?? 1024,
            ],
        ];

        $response = $this->http_post(
            $this->config['base_url'] . '/api/chat',
            $payload
        );

        $content = $response['message']['content'] ?? '';
        $pt      = $response['prompt_eval_count']     ?? 0;
        $ct      = $response['eval_count']            ?? 0;

        return [
            'content'           => $content,
            'tokens'            => $pt + $ct,
            'prompt_tokens'     => $pt,
            'completion_tokens' => $ct,
        ];
    }

    public function is_available(): bool {
        try {
            $curl = new \curl();
            $response = $curl->get($this->config['base_url'] . '/api/tags');
            return $curl->info['http_code'] === 200;
        } catch (\Throwable $e) {
            return false;
        }
    }
}

// ====================================================================
// OPENAI PROVIDER (Commercial fallback)
// ====================================================================

class openai_provider extends abstract_provider {

    public function __construct() {
        $this->name   = 'openai';
        $this->model  = get_config('local_airoleplay_ai', 'openai_model') ?: 'gpt-4o-mini';
        $this->config = [
            'api_key'  => get_config('local_airoleplay_ai', 'openai_api_key') ?: '',
            'base_url' => 'https://api.openai.com/v1',
        ];
    }

    public function chat(array $messages, array $options): array {
        if (empty($this->config['api_key'])) {
            throw new \moodle_exception('noapikey', 'local_airoleplay_ai', '', 'OpenAI');
        }

        $payload = [
            'model'       => $this->model,
            'messages'    => $messages,
            'temperature' => $options['temperature'] ?? 0.7,
            'max_tokens'  => $options['max_tokens']  ?? 1024,
        ];

        $response = $this->http_post(
            $this->config['base_url'] . '/chat/completions',
            $payload,
            ["Authorization: Bearer {$this->config['api_key']}"]
        );

        $content = $response['choices'][0]['message']['content'] ?? '';
        $usage   = $response['usage'] ?? [];

        return [
            'content'           => $content,
            'tokens'            => $usage['total_tokens']      ?? 0,
            'prompt_tokens'     => $usage['prompt_tokens']     ?? 0,
            'completion_tokens' => $usage['completion_tokens'] ?? 0,
        ];
    }

    public function is_available(): bool {
        return !empty($this->config['api_key']);
    }
}

// ====================================================================
// ANTHROPIC CLAUDE PROVIDER
// ====================================================================

class anthropic_provider extends abstract_provider {

    public function __construct() {
        $this->name   = 'anthropic';
        $this->model  = get_config('local_airoleplay_ai', 'anthropic_model') ?: 'claude-haiku-4-5-20251001';
        $this->config = [
            'api_key'  => get_config('local_airoleplay_ai', 'anthropic_api_key') ?: '',
            'base_url' => 'https://api.anthropic.com/v1',
            'version'  => '2023-06-01',
        ];
    }

    public function chat(array $messages, array $options): array {
        if (empty($this->config['api_key'])) {
            throw new \moodle_exception('noapikey', 'local_airoleplay_ai', '', 'Anthropic');
        }

        // Anthropic separates system prompt from messages.
        $system  = '';
        $filtered_messages = [];
        foreach ($messages as $msg) {
            if ($msg['role'] === 'system') {
                $system = $msg['content'];
            } else {
                $filtered_messages[] = $msg;
            }
        }

        $payload = [
            'model'      => $this->model,
            'messages'   => $filtered_messages,
            'max_tokens' => $options['max_tokens'] ?? 1024,
        ];
        if ($system) {
            $payload['system'] = $system;
        }

        $response = $this->http_post(
            $this->config['base_url'] . '/messages',
            $payload,
            [
                "x-api-key: {$this->config['api_key']}",
                "anthropic-version: {$this->config['version']}",
            ]
        );

        $content = $response['content'][0]['text'] ?? '';
        $usage   = $response['usage'] ?? [];

        return [
            'content'           => $content,
            'tokens'            => ($usage['input_tokens'] ?? 0) + ($usage['output_tokens'] ?? 0),
            'prompt_tokens'     => $usage['input_tokens']  ?? 0,
            'completion_tokens' => $usage['output_tokens'] ?? 0,
        ];
    }

    public function is_available(): bool {
        return !empty($this->config['api_key']);
    }
}

// ====================================================================
// GOOGLE GEMINI PROVIDER
// ====================================================================

class gemini_provider extends abstract_provider {

    public function __construct() {
        $this->name   = 'gemini';
        $this->model  = get_config('local_airoleplay_ai', 'gemini_model') ?: 'gemini-2.0-flash';
        $this->config = [
            'api_key'  => get_config('local_airoleplay_ai', 'gemini_api_key') ?: '',
        ];
    }

    public function chat(array $messages, array $options): array {
        if (empty($this->config['api_key'])) {
            throw new \moodle_exception('noapikey', 'local_airoleplay_ai', '', 'Gemini');
        }

        // Convert OpenAI-style messages to Gemini format.
        $system_text = '';
        $contents    = [];
        foreach ($messages as $msg) {
            if ($msg['role'] === 'system') {
                $system_text = $msg['content'];
                continue;
            }
            $role = $msg['role'] === 'assistant' ? 'model' : 'user';
            $contents[] = ['role' => $role, 'parts' => [['text' => $msg['content']]]];
        }

        $payload = [
            'contents'           => $contents,
            'generationConfig'   => [
                'temperature'    => $options['temperature'] ?? 0.7,
                'maxOutputTokens' => $options['max_tokens'] ?? 1024,
            ],
        ];

        if ($system_text) {
            $payload['systemInstruction'] = ['parts' => [['text' => $system_text]]];
        }

        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent?key={$this->config['api_key']}";
        $response = $this->http_post($url, $payload);

        $content = $response['candidates'][0]['content']['parts'][0]['text'] ?? '';
        $usage   = $response['usageMetadata'] ?? [];

        return [
            'content'           => $content,
            'tokens'            => ($usage['totalTokenCount'] ?? 0),
            'prompt_tokens'     => $usage['promptTokenCount']     ?? 0,
            'completion_tokens' => $usage['candidatesTokenCount'] ?? 0,
        ];
    }

    public function is_available(): bool {
        return !empty($this->config['api_key']);
    }
}

// ====================================================================
// DEEPSEEK PROVIDER (Cost-effective alternative)
// ====================================================================

class deepseek_provider extends abstract_provider {

    public function __construct() {
        $this->name   = 'deepseek';
        $this->model  = get_config('local_airoleplay_ai', 'deepseek_model') ?: 'deepseek-chat';
        $this->config = [
            'api_key'  => get_config('local_airoleplay_ai', 'deepseek_api_key') ?: '',
            'base_url' => 'https://api.deepseek.com/v1',
        ];
    }

    public function chat(array $messages, array $options): array {
        if (empty($this->config['api_key'])) {
            throw new \moodle_exception('noapikey', 'local_airoleplay_ai', '', 'DeepSeek');
        }

        $payload = [
            'model'       => $this->model,
            'messages'    => $messages,
            'temperature' => $options['temperature'] ?? 0.7,
            'max_tokens'  => $options['max_tokens']  ?? 1024,
        ];

        $response = $this->http_post(
            $this->config['base_url'] . '/chat/completions',
            $payload,
            ["Authorization: Bearer {$this->config['api_key']}"]
        );

        $content = $response['choices'][0]['message']['content'] ?? '';
        $usage   = $response['usage'] ?? [];

        return [
            'content'           => $content,
            'tokens'            => $usage['total_tokens']      ?? 0,
            'prompt_tokens'     => $usage['prompt_tokens']     ?? 0,
            'completion_tokens' => $usage['completion_tokens'] ?? 0,
        ];
    }

    public function is_available(): bool {
        return !empty($this->config['api_key']);
    }
}

// ====================================================================
// AZURE OPENAI PROVIDER
// ====================================================================

class azure_openai_provider extends abstract_provider {

    public function __construct() {
        $this->name   = 'azure';
        $this->model  = get_config('local_airoleplay_ai', 'azure_deployment') ?: 'gpt-4o';
        $this->config = [
            'api_key'     => get_config('local_airoleplay_ai', 'azure_api_key')    ?: '',
            'endpoint'    => get_config('local_airoleplay_ai', 'azure_endpoint')   ?: '',
            'api_version' => get_config('local_airoleplay_ai', 'azure_api_version') ?: '2024-08-01-preview',
        ];
    }

    public function chat(array $messages, array $options): array {
        if (empty($this->config['api_key']) || empty($this->config['endpoint'])) {
            throw new \moodle_exception('noapikey', 'local_airoleplay_ai', '', 'Azure OpenAI');
        }

        $url = rtrim($this->config['endpoint'], '/') .
               "/openai/deployments/{$this->model}/chat/completions?api-version={$this->config['api_version']}";

        $payload = [
            'messages'    => $messages,
            'temperature' => $options['temperature'] ?? 0.7,
            'max_tokens'  => $options['max_tokens']  ?? 1024,
        ];

        $response = $this->http_post(
            $url,
            $payload,
            ["api-key: {$this->config['api_key']}"]
        );

        $content = $response['choices'][0]['message']['content'] ?? '';
        $usage   = $response['usage'] ?? [];

        return [
            'content'           => $content,
            'tokens'            => $usage['total_tokens']      ?? 0,
            'prompt_tokens'     => $usage['prompt_tokens']     ?? 0,
            'completion_tokens' => $usage['completion_tokens'] ?? 0,
        ];
    }

    public function is_available(): bool {
        return !empty($this->config['api_key']) && !empty($this->config['endpoint']);
    }
}
