<?php
/**
 * Admin settings for the AI Roleplay platform.
 *
 * Covers: AI provider config, voice engine, profile field mapping,
 * cost monitoring, and platform-level defaults.
 *
 * @package    local_airoleplay_ai
 * @copyright  2024 Enterprise AI Learning Platform
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {

    // ----------------------------------------------------------------
    // Top-level settings page.
    // ----------------------------------------------------------------
    $settings = new admin_settingpage(
        'local_airoleplay_ai',
        get_string('settings', 'mod_airoleplay'),
        'mod/airoleplay:manageaisettings'
    );

    $ADMIN->add('localplugins', $settings);

    // ====================================================================
    // SECTION 1: AI PROVIDER
    // ====================================================================
    $settings->add(new admin_setting_heading(
        'local_airoleplay_ai/heading_ai',
        get_string('settings_ai', 'mod_airoleplay'),
        'Configure AI providers for chat, evaluation, and coaching.'
    ));

    // Primary provider.
    $settings->add(new admin_setting_configselect(
        'local_airoleplay_ai/primary_provider',
        get_string('primary_provider', 'mod_airoleplay'),
        get_string('primary_provider_desc', 'mod_airoleplay'),
        'ollama',
        [
            'ollama'    => 'Ollama (Self-hosted — Llama 3, Mistral, Gemma)',
            'openai'    => 'OpenAI (GPT-4o, GPT-4o-mini)',
            'anthropic' => 'Anthropic Claude (Sonnet, Haiku)',
            'gemini'    => 'Google Gemini (2.0 Flash, Pro)',
            'azure'     => 'Azure OpenAI',
            'deepseek'  => 'DeepSeek (Cost-effective)',
        ]
    ));

    // Fallback providers.
    $settings->add(new admin_setting_configtext(
        'local_airoleplay_ai/fallback_providers',
        get_string('fallback_providers', 'mod_airoleplay'),
        get_string('fallback_providers_desc', 'mod_airoleplay'),
        'openai',
        PARAM_TEXT
    ));

    // ----------------------------------------------------------------
    // Ollama settings.
    // ----------------------------------------------------------------
    $settings->add(new admin_setting_heading(
        'local_airoleplay_ai/heading_ollama',
        'Ollama (Self-hosted)',
        'Self-hosted LLM server. Recommended for cost-effective deployments.'
    ));

    $settings->add(new admin_setting_configtext(
        'local_airoleplay_ai/ollama_url',
        get_string('ollama_url', 'mod_airoleplay'),
        'URL of your Ollama server (e.g., http://localhost:11434)',
        'http://localhost:11434',
        PARAM_URL
    ));

    $settings->add(new admin_setting_configselect(
        'local_airoleplay_ai/ollama_model',
        get_string('ollama_model', 'mod_airoleplay'),
        'Ollama model to use for conversations and evaluation.',
        'llama3.1:8b',
        [
            'llama3.1:8b'    => 'Llama 3.1 8B (Recommended — fast, good quality)',
            'llama3.1:70b'   => 'Llama 3.1 70B (Highest quality — needs GPU)',
            'mistral:7b'     => 'Mistral 7B (Fast alternative)',
            'mistral:latest' => 'Mistral Latest',
            'gemma2:9b'      => 'Gemma 2 9B (Google)',
            'phi3:mini'      => 'Phi-3 Mini (Very fast, lower quality)',
            'phi3:medium'    => 'Phi-3 Medium',
            'deepseek-r1:7b' => 'DeepSeek R1 7B',
            'qwen2.5:7b'     => 'Qwen 2.5 7B (Multilingual)',
        ]
    ));

    // ----------------------------------------------------------------
    // OpenAI settings.
    // ----------------------------------------------------------------
    $settings->add(new admin_setting_heading(
        'local_airoleplay_ai/heading_openai',
        'OpenAI',
        'Commercial OpenAI API access.'
    ));

    $settings->add(new admin_setting_configpasswordunmask(
        'local_airoleplay_ai/openai_api_key',
        get_string('openai_api_key', 'mod_airoleplay'),
        'Your OpenAI API key (sk-...)',
        '',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configselect(
        'local_airoleplay_ai/openai_model',
        get_string('openai_model', 'mod_airoleplay'),
        '',
        'gpt-4o-mini',
        [
            'gpt-4o'         => 'GPT-4o (Most capable)',
            'gpt-4o-mini'    => 'GPT-4o Mini (Cost-effective)',
            'gpt-4-turbo'    => 'GPT-4 Turbo',
            'gpt-3.5-turbo'  => 'GPT-3.5 Turbo (Cheapest)',
        ]
    ));

    // ----------------------------------------------------------------
    // Anthropic Claude settings.
    // ----------------------------------------------------------------
    $settings->add(new admin_setting_heading(
        'local_airoleplay_ai/heading_anthropic',
        'Anthropic Claude',
        'Anthropic Claude API.'
    ));

    $settings->add(new admin_setting_configpasswordunmask(
        'local_airoleplay_ai/anthropic_api_key',
        get_string('anthropic_api_key', 'mod_airoleplay'),
        'Your Anthropic API key',
        '',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configselect(
        'local_airoleplay_ai/anthropic_model',
        get_string('anthropic_model', 'mod_airoleplay'),
        '',
        'claude-haiku-4-5-20251001',
        [
            'claude-sonnet-4-20250514'  => 'Claude Sonnet 4 (Most capable)',
            'claude-haiku-4-5-20251001' => 'Claude Haiku 4.5 (Fast & cost-effective)',
        ]
    ));

    // ----------------------------------------------------------------
    // Google Gemini settings.
    // ----------------------------------------------------------------
    $settings->add(new admin_setting_heading(
        'local_airoleplay_ai/heading_gemini',
        'Google Gemini',
        'Google Gemini API.'
    ));

    $settings->add(new admin_setting_configpasswordunmask(
        'local_airoleplay_ai/gemini_api_key',
        get_string('gemini_api_key', 'mod_airoleplay'),
        'Your Google AI Studio API key',
        '',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configselect(
        'local_airoleplay_ai/gemini_model',
        'Gemini model',
        '',
        'gemini-2.0-flash',
        [
            'gemini-2.0-flash'       => 'Gemini 2.0 Flash (Fast)',
            'gemini-1.5-pro'         => 'Gemini 1.5 Pro (Most capable)',
            'gemini-1.5-flash'       => 'Gemini 1.5 Flash',
            'gemini-1.5-flash-8b'    => 'Gemini 1.5 Flash 8B (Cheapest)',
        ]
    ));

    // ----------------------------------------------------------------
    // DeepSeek settings.
    // ----------------------------------------------------------------
    $settings->add(new admin_setting_heading(
        'local_airoleplay_ai/heading_deepseek',
        'DeepSeek',
        'DeepSeek API — very cost-effective alternative.'
    ));

    $settings->add(new admin_setting_configpasswordunmask(
        'local_airoleplay_ai/deepseek_api_key',
        'DeepSeek API key',
        '',
        '',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configselect(
        'local_airoleplay_ai/deepseek_model',
        'DeepSeek model',
        '',
        'deepseek-chat',
        [
            'deepseek-chat'     => 'DeepSeek Chat (V3)',
            'deepseek-reasoner' => 'DeepSeek Reasoner (R1)',
        ]
    ));

    // ----------------------------------------------------------------
    // Azure OpenAI settings.
    // ----------------------------------------------------------------
    $settings->add(new admin_setting_heading(
        'local_airoleplay_ai/heading_azure',
        'Azure OpenAI',
        'Azure-hosted OpenAI models.'
    ));

    $settings->add(new admin_setting_configpasswordunmask(
        'local_airoleplay_ai/azure_api_key',
        get_string('azure_api_key', 'mod_airoleplay'),
        '',
        '',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_airoleplay_ai/azure_endpoint',
        get_string('azure_endpoint', 'mod_airoleplay'),
        'e.g. https://your-resource.openai.azure.com',
        '',
        PARAM_URL
    ));

    $settings->add(new admin_setting_configtext(
        'local_airoleplay_ai/azure_deployment',
        get_string('azure_deployment', 'mod_airoleplay'),
        'Your Azure deployment name',
        'gpt-4o',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_airoleplay_ai/azure_api_version',
        'Azure API version',
        '',
        '2024-08-01-preview',
        PARAM_TEXT
    ));

    // ====================================================================
    // SECTION 2: AI BEHAVIOUR
    // ====================================================================
    $settings->add(new admin_setting_heading(
        'local_airoleplay_ai/heading_behaviour',
        'AI Behaviour',
        'Control AI response characteristics.'
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_airoleplay_ai/enable_cache',
        get_string('enable_cache', 'mod_airoleplay'),
        'Cache AI responses to reduce cost. Recommended: enabled.',
        1
    ));

    $settings->add(new admin_setting_configtext(
        'local_airoleplay_ai/max_response_tokens',
        get_string('max_response_tokens', 'mod_airoleplay'),
        'Maximum tokens in each AI response. Default: 1024.',
        1024,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'local_airoleplay_ai/max_history_turns',
        get_string('max_history_turns', 'mod_airoleplay'),
        'Number of conversation turns to include as context. Default: 20.',
        20,
        PARAM_INT
    ));

    // ====================================================================
    // SECTION 3: VOICE ENGINE
    // ====================================================================
    $settings->add(new admin_setting_heading(
        'local_airoleplay_ai/heading_voice',
        get_string('settings_voice', 'mod_airoleplay'),
        'Configure Speech-to-Text (STT) and Text-to-Speech (TTS) engines.'
    ));

    // STT provider.
    $settings->add(new admin_setting_configselect(
        'local_airoleplay_ai/stt_provider',
        get_string('stt_provider', 'mod_airoleplay'),
        'Select Speech-to-Text engine.',
        'whisper_local',
        [
            'whisper_local'  => 'Faster-Whisper (Self-hosted — recommended)',
            'openai_whisper' => 'OpenAI Whisper API (Cloud)',
            'azure_speech'   => 'Azure Cognitive Speech (Enterprise)',
        ]
    ));

    $settings->add(new admin_setting_configtext(
        'local_airoleplay_ai/whisper_url',
        get_string('whisper_url', 'mod_airoleplay'),
        'URL of your Faster-Whisper server.',
        'http://localhost:9000',
        PARAM_URL
    ));

    // TTS provider.
    $settings->add(new admin_setting_configselect(
        'local_airoleplay_ai/tts_provider',
        get_string('tts_provider', 'mod_airoleplay'),
        'Select Text-to-Speech engine.',
        'piper_local',
        [
            'piper_local'  => 'Piper TTS (Self-hosted — 20+ languages)',
            'openai_tts'   => 'OpenAI TTS (Cloud — high quality)',
            'azure_tts'    => 'Azure Neural TTS (Enterprise — best Indian languages)',
        ]
    ));

    $settings->add(new admin_setting_configtext(
        'local_airoleplay_ai/piper_url',
        get_string('piper_url', 'mod_airoleplay'),
        'URL of your Piper TTS HTTP wrapper service.',
        'http://localhost:5501',
        PARAM_URL
    ));

    // Azure Speech.
    $settings->add(new admin_setting_configpasswordunmask(
        'local_airoleplay_ai/azure_speech_key',
        get_string('azure_speech_key', 'mod_airoleplay'),
        'Required for Azure Speech STT/TTS and pronunciation assessment.',
        '',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_airoleplay_ai/azure_speech_region',
        get_string('azure_speech_region', 'mod_airoleplay'),
        'Azure region (e.g., eastus, centralindia, southeastasia)',
        'eastus',
        PARAM_TEXT
    ));

    // ====================================================================
    // SECTION 4: PROFILE FIELD MAPPING
    // ====================================================================
    $settings->add(new admin_setting_heading(
        'local_airoleplay_ai/heading_profile',
        get_string('settings_profile_fields', 'mod_airoleplay'),
        get_string('settings_profile_fields_desc', 'mod_airoleplay')
    ));

    // Get available profile fields for the select options.
    $profile_field_options = ['' => '— Not mapped —'];
    try {
        $available = \mod_airoleplay\profile\profile_field_mapper::get_available_profile_fields();
        foreach ($available as $field) {
            $profile_field_options[$field['shortname']] = "{$field['name']} ({$field['shortname']})";
        }
    } catch (\Throwable $e) {
        // DB may not be set up yet during install.
    }

    $field_purposes = [
        'department'   => 'Department',
        'designation'  => 'Designation / Job Title',
        'manager'      => 'Manager / Reporting Manager',
        'team'         => 'Team',
        'region'       => 'Region',
        'businessunit' => 'Business Unit',
        'grade'        => 'Grade / Band',
        'employeeid'   => 'Employee ID',
        'joiningdate'  => 'Joining Date',
        'location'     => 'Location / Office',
    ];

    foreach ($field_purposes as $purpose => $label) {
        $current = \mod_airoleplay\profile\profile_field_mapper::get_field($purpose) ?? '';
        $settings->add(new admin_setting_configselect(
            "local_airoleplay_ai/profilefield_{$purpose}",
            $label,
            "Map Moodle custom profile field → {$label}",
            $current,
            $profile_field_options
        ));
    }

    // ====================================================================
    // SECTION 5: LANGUAGE & LOCALISATION
    // ====================================================================
    $settings->add(new admin_setting_heading(
        'local_airoleplay_ai/heading_language',
        'Language & Localisation',
        'Platform-wide language defaults.'
    ));

    $settings->add(new admin_setting_configselect(
        'local_airoleplay_ai/default_language',
        'Default platform language',
        'Default conversation language for new scenarios.',
        'en',
        [
            'en'    => 'English',
            'hi'    => 'Hindi',
            'ta'    => 'Tamil',
            'te'    => 'Telugu',
            'kn'    => 'Kannada',
            'ml'    => 'Malayalam',
            'mr'    => 'Marathi',
            'bn'    => 'Bengali',
            'gu'    => 'Gujarati',
            'pa'    => 'Punjabi',
            'ar'    => 'Arabic',
            'fr'    => 'French',
            'de'    => 'German',
            'es'    => 'Spanish',
            'ja'    => 'Japanese',
            'zh'    => 'Chinese (Simplified)',
            'pt'    => 'Portuguese',
            'ru'    => 'Russian',
        ]
    ));

    $settings->add(new admin_setting_configmulticheckbox(
        'local_airoleplay_ai/enabled_languages',
        'Enabled languages',
        'Languages available to L&D when creating scenarios.',
        ['en' => 1, 'hi' => 1],
        [
            'en' => 'English',   'hi' => 'Hindi',   'ta' => 'Tamil',
            'te' => 'Telugu',    'kn' => 'Kannada', 'ml' => 'Malayalam',
            'mr' => 'Marathi',   'bn' => 'Bengali', 'gu' => 'Gujarati',
            'pa' => 'Punjabi',   'ar' => 'Arabic',  'fr' => 'French',
            'de' => 'German',    'es' => 'Spanish', 'ja' => 'Japanese',
            'zh' => 'Chinese',   'pt' => 'Portuguese', 'ru' => 'Russian',
        ]
    ));

    // ====================================================================
    // SECTION 6: COST MONITORING
    // ====================================================================
    $settings->add(new admin_setting_heading(
        'local_airoleplay_ai/heading_cost',
        'Cost Monitoring',
        'Track and alert on AI API spending.'
    ));

    $settings->add(new admin_setting_configtext(
        'local_airoleplay_ai/monthly_cost_limit_usd',
        'Monthly cost limit (USD)',
        'Send alert when monthly AI spend exceeds this amount. 0 = no limit.',
        0,
        PARAM_FLOAT
    ));

    $settings->add(new admin_setting_configtext(
        'local_airoleplay_ai/cost_alert_email',
        'Cost alert email',
        'Email to notify when cost limit is reached.',
        '',
        PARAM_EMAIL
    ));

} // end if $hassiteconfig
