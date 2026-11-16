<?php
/**
 * Voice Engine - Speech-to-Text and Text-to-Speech orchestration.
 *
 * Supports: Faster-Whisper (STT), Piper TTS (TTS), with cloud fallbacks.
 * Handles multilingual voice, pronunciation analysis, streaming audio.
 *
 * @package    local_airoleplay_ai
 * @copyright  2024 Enterprise AI Learning Platform
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_airoleplay_ai\voice;

defined('MOODLE_INTERNAL') || die();

class voice_engine {

    private array $config;

    // Voice ID to language/accent mapping for Piper TTS.
    private const PIPER_VOICES = [
        'en'    => ['voice_id' => 'en_US-lessac-medium',  'lang' => 'en', 'gender' => 'male'],
        'en-IN' => ['voice_id' => 'en_IN-AIR-medium',     'lang' => 'en', 'gender' => 'female'],
        'en-GB' => ['voice_id' => 'en_GB-semaine-medium',  'lang' => 'en', 'gender' => 'male'],
        'hi'    => ['voice_id' => 'hi_IN-arnav-medium',   'lang' => 'hi', 'gender' => 'male'],
        'ta'    => ['voice_id' => 'ta_IN-Kavya-medium',   'lang' => 'ta', 'gender' => 'female'],
        'ar'    => ['voice_id' => 'ar_JO-kareem-low',     'lang' => 'ar', 'gender' => 'male'],
        'fr'    => ['voice_id' => 'fr_FR-siwis-medium',   'lang' => 'fr', 'gender' => 'female'],
        'de'    => ['voice_id' => 'de_DE-thorsten-medium', 'lang' => 'de', 'gender' => 'male'],
        'es'    => ['voice_id' => 'es_ES-davefx-medium',  'lang' => 'es', 'gender' => 'male'],
        'ja'    => ['voice_id' => 'ja_JP-kenjilong-medium', 'lang' => 'ja', 'gender' => 'male'],
        'zh'    => ['voice_id' => 'zh_CN-huayan-medium',  'lang' => 'zh', 'gender' => 'female'],
    ];

    public function __construct() {
        $this->config = [
            'stt_provider'    => get_config('local_airoleplay_ai', 'stt_provider') ?: 'whisper_local',
            'tts_provider'    => get_config('local_airoleplay_ai', 'tts_provider') ?: 'piper_local',
            'whisper_url'     => get_config('local_airoleplay_ai', 'whisper_url')  ?: 'http://localhost:9000',
            'piper_url'       => get_config('local_airoleplay_ai', 'piper_url')    ?: 'http://localhost:5500',
            'openai_api_key'  => get_config('local_airoleplay_ai', 'openai_api_key') ?: '',
            'azure_speech_key' => get_config('local_airoleplay_ai', 'azure_speech_key') ?: '',
            'azure_speech_region' => get_config('local_airoleplay_ai', 'azure_speech_region') ?: '',
        ];
    }

    // ----------------------------------------------------------------
    // SPEECH-TO-TEXT
    // ----------------------------------------------------------------

    /**
     * Transcribe audio data to text.
     *
     * @param  string $audio_data  Raw audio bytes (WAV/WebM/OGG)
     * @param  string $language    BCP-47 language code
     * @param  string $audio_format Audio MIME type
     * @return array ['text' => string, 'language' => string, 'confidence' => float, 'words' => array]
     */
    public function transcribe(string $audio_data, string $language = 'en', string $audio_format = 'audio/webm'): array {
        return match($this->config['stt_provider']) {
            'whisper_local'  => $this->transcribe_whisper_local($audio_data, $language, $audio_format),
            'openai_whisper' => $this->transcribe_openai_whisper($audio_data, $language, $audio_format),
            'azure_speech'   => $this->transcribe_azure_speech($audio_data, $language),
            default          => $this->transcribe_whisper_local($audio_data, $language, $audio_format),
        };
    }

    /**
     * Whisper.cpp / Faster-Whisper local STT via HTTP API.
     * Compatible with: faster-whisper-server, whisper.cpp server.
     */
    private function transcribe_whisper_local(string $audio_data, string $language, string $audio_format): array {
        // Write audio to temp file.
        $tmp_dir  = make_temp_directory('airoleplay_audio');
        $ext      = $this->mime_to_ext($audio_format);
        $tmp_file = $tmp_dir . '/' . uniqid('audio_') . '.' . $ext;

        file_put_contents($tmp_file, $audio_data);

        try {
            $curl = new \curl();
            $curl->setHeader(['Accept: application/json']);

            $whisper_lang = $this->to_whisper_language($language);
            $response = $curl->post($this->config['whisper_url'] . '/asr', [
                'audio_file' => curl_file_create($tmp_file, $audio_format, basename($tmp_file)),
                'language'   => $whisper_lang,
                'task'       => 'transcribe',
                'output'     => 'json',
                'word_timestamps' => 'true',
            ]);

            $data = json_decode($response, true);

            return [
                'text'       => $data['text'] ?? '',
                'language'   => $data['language'] ?? $language,
                'confidence' => $data['segments'][0]['avg_logprob'] ?? null,
                'words'      => $data['words'] ?? [],
                'duration'   => $data['duration'] ?? 0,
            ];
        } finally {
            @unlink($tmp_file);
        }
    }

    /**
     * OpenAI Whisper API (cloud fallback).
     */
    private function transcribe_openai_whisper(string $audio_data, string $language, string $audio_format): array {
        if (empty($this->config['openai_api_key'])) {
            throw new \moodle_exception('noapikey', 'local_airoleplay_ai', '', 'OpenAI Whisper');
        }

        $tmp_dir  = make_temp_directory('airoleplay_audio');
        $ext      = $this->mime_to_ext($audio_format);
        $tmp_file = $tmp_dir . '/' . uniqid('audio_') . '.' . $ext;
        file_put_contents($tmp_file, $audio_data);

        try {
            $curl = new \curl();
            $curl->setHeader([
                'Authorization: Bearer ' . $this->config['openai_api_key'],
            ]);

            $post_data = [
                'file'            => curl_file_create($tmp_file, $audio_format, 'audio.' . $ext),
                'model'           => 'whisper-1',
                'language'        => substr($language, 0, 2),
                'response_format' => 'verbose_json',
                'timestamp_granularities[]' => 'word',
            ];

            $response = $curl->post('https://api.openai.com/v1/audio/transcriptions', $post_data);
            $data = json_decode($response, true);

            return [
                'text'       => $data['text'] ?? '',
                'language'   => $data['language'] ?? $language,
                'confidence' => null,
                'words'      => $data['words'] ?? [],
                'duration'   => $data['duration'] ?? 0,
            ];
        } finally {
            @unlink($tmp_file);
        }
    }

    /**
     * Azure Cognitive Services Speech (enterprise cloud option).
     */
    private function transcribe_azure_speech(string $audio_data, string $language): array {
        if (empty($this->config['azure_speech_key'])) {
            throw new \moodle_exception('noapikey', 'local_airoleplay_ai', '', 'Azure Speech');
        }

        $region  = $this->config['azure_speech_region'];
        $url     = "https://{$region}.stt.speech.microsoft.com/speech/recognition/conversation/cognitiveservices/v1?language={$language}&format=detailed";

        $curl = new \curl();
        $curl->setHeader([
            'Ocp-Apim-Subscription-Key: ' . $this->config['azure_speech_key'],
            'Content-Type: audio/wav; codecs=audio/pcm; samplerate=16000',
            'Accept: application/json',
        ]);

        $response = $curl->post($url, $audio_data);
        $data = json_decode($response, true);

        $text = $data['DisplayText'] ?? '';
        $confidence = $data['NBest'][0]['Confidence'] ?? null;

        return [
            'text'       => $text,
            'language'   => $language,
            'confidence' => $confidence,
            'words'      => [],
            'duration'   => 0,
        ];
    }

    // ----------------------------------------------------------------
    // TEXT-TO-SPEECH
    // ----------------------------------------------------------------

    /**
     * Synthesize text to speech audio.
     *
     * @param  string $text     Text to speak
     * @param  string $language Language/accent code
     * @param  string $voice_id Optional specific voice override
     * @param  array  $options  speed, pitch adjustments
     * @return array  ['audio_data' => string (binary), 'format' => string, 'duration' => float]
     */
    public function synthesize(string $text, string $language = 'en', ?string $voice_id = null, array $options = []): array {
        return match($this->config['tts_provider']) {
            'piper_local'   => $this->synthesize_piper($text, $language, $voice_id, $options),
            'openai_tts'    => $this->synthesize_openai_tts($text, $language, $voice_id, $options),
            'azure_tts'     => $this->synthesize_azure_tts($text, $language, $voice_id, $options),
            default         => $this->synthesize_piper($text, $language, $voice_id, $options),
        };
    }

    /**
     * Piper TTS (local, high-quality, open-source).
     */
    private function synthesize_piper(string $text, string $language, ?string $voice_id, array $options): array {
        $voice = $voice_id ?: $this->get_piper_voice($language);

        $payload = [
            'text'    => $text,
            'voice'   => $voice,
            'speed'   => $options['speed'] ?? 1.0,
        ];

        $curl = new \curl();
        $curl->setHeader(['Content-Type: application/json', 'Accept: audio/wav']);

        $audio_data = $curl->post($this->config['piper_url'] . '/synthesize', json_encode($payload));

        if ($curl->errno !== 0 || empty($audio_data)) {
            throw new \moodle_exception('ttsfailed', 'local_airoleplay_ai');
        }

        return [
            'audio_data' => $audio_data,
            'format'     => 'audio/wav',
            'voice_used' => $voice,
        ];
    }

    /**
     * OpenAI TTS (cloud option - highest quality).
     */
    private function synthesize_openai_tts(string $text, string $language, ?string $voice_id, array $options): array {
        if (empty($this->config['openai_api_key'])) {
            throw new \moodle_exception('noapikey', 'local_airoleplay_ai', '', 'OpenAI TTS');
        }

        $voice = $voice_id ?: 'nova'; // nova|alloy|echo|fable|onyx|shimmer.

        $payload = [
            'model' => 'tts-1',
            'input' => $text,
            'voice' => $voice,
            'speed' => $options['speed'] ?? 1.0,
        ];

        $curl = new \curl();
        $curl->setHeader([
            'Authorization: Bearer ' . $this->config['openai_api_key'],
            'Content-Type: application/json',
        ]);

        $audio_data = $curl->post('https://api.openai.com/v1/audio/speech', json_encode($payload));

        return [
            'audio_data' => $audio_data,
            'format'     => 'audio/mpeg',
            'voice_used' => $voice,
        ];
    }

    /**
     * Azure Neural TTS - supports extensive Indian and regional voices.
     */
    private function synthesize_azure_tts(string $text, string $language, ?string $voice_id, array $options): array {
        if (empty($this->config['azure_speech_key'])) {
            throw new \moodle_exception('noapikey', 'local_airoleplay_ai', '', 'Azure TTS');
        }

        $region  = $this->config['azure_speech_region'];
        $voice   = $voice_id ?: $this->get_azure_voice($language);
        $rate    = $options['speed'] ?? 1.0;
        $rate_str = $rate >= 1.0 ? '+' . (int)(($rate - 1) * 100) . '%' : '-' . (int)((1 - $rate) * 100) . '%';

        $ssml = <<<XML
<speak version="1.0" xmlns="http://www.w3.org/2001/10/synthesis" xml:lang="{$language}">
  <voice name="{$voice}">
    <prosody rate="{$rate_str}">{$this->escape_xml($text)}</prosody>
  </voice>
</speak>
XML;

        $token_url = "https://{$region}.api.cognitive.microsoft.com/sts/v1.0/issueToken";
        $curl = new \curl();
        $curl->setHeader(['Ocp-Apim-Subscription-Key: ' . $this->config['azure_speech_key']]);
        $token = $curl->post($token_url, '');

        $tts_url = "https://{$region}.tts.speech.microsoft.com/cognitiveservices/v1";
        $curl->setHeader([
            "Authorization: Bearer {$token}",
            'Content-Type: application/ssml+xml',
            'X-Microsoft-OutputFormat: audio-16khz-128kbitrate-mono-mp3',
        ]);

        $audio_data = $curl->post($tts_url, $ssml);

        return [
            'audio_data' => $audio_data,
            'format'     => 'audio/mpeg',
            'voice_used' => $voice,
        ];
    }

    // ----------------------------------------------------------------
    // PRONUNCIATION ANALYSIS
    // ----------------------------------------------------------------

    /**
     * Analyse pronunciation quality (uses Azure or local analysis).
     *
     * @param  string $audio_data  Audio bytes
     * @param  string $reference_text Expected text that was to be spoken
     * @param  string $language    Language code
     * @return array ['accuracy' => float, 'fluency' => float, 'completeness' => float, 'word_scores' => array]
     */
    public function analyze_pronunciation(string $audio_data, string $reference_text, string $language = 'en'): array {
        // Azure has dedicated pronunciation assessment API.
        if (!empty($this->config['azure_speech_key'])) {
            return $this->azure_pronunciation_assessment($audio_data, $reference_text, $language);
        }

        // Fallback: transcript-based comparison.
        $transcript = $this->transcribe($audio_data, $language);
        return $this->compute_text_similarity_score($transcript['text'], $reference_text);
    }

    /**
     * Azure Pronunciation Assessment API.
     */
    private function azure_pronunciation_assessment(string $audio_data, string $reference_text, string $language): array {
        $region  = $this->config['azure_speech_region'];
        $assessment_config = base64_encode(json_encode([
            'ReferenceText'     => $reference_text,
            'GradingSystem'     => 'HundredMark',
            'Granularity'       => 'Phoneme',
            'EnableMiscue'      => true,
        ]));

        $url = "https://{$region}.stt.speech.microsoft.com/speech/recognition/conversation/cognitiveservices/v1?language={$language}&format=detailed";

        $curl = new \curl();
        $curl->setHeader([
            'Ocp-Apim-Subscription-Key: ' . $this->config['azure_speech_key'],
            'Content-Type: audio/wav; codecs=audio/pcm; samplerate=16000',
            'Pronunciation-Assessment: ' . $assessment_config,
        ]);

        $response = $curl->post($url, $audio_data);
        $data     = json_decode($response, true);

        $nbest    = $data['NBest'][0] ?? [];
        $pronun   = $nbest['PronunciationAssessment'] ?? [];

        return [
            'accuracy'     => $pronun['AccuracyScore']     ?? 0,
            'fluency'      => $pronun['FluencyScore']      ?? 0,
            'completeness' => $pronun['CompletenessScore'] ?? 0,
            'overall'      => $pronun['PronScore']         ?? 0,
            'word_scores'  => array_map(fn($w) => [
                'word'     => $w['Word']  ?? '',
                'score'    => $w['PronunciationAssessment']['AccuracyScore'] ?? 0,
                'error'    => $w['PronunciationAssessment']['ErrorType']     ?? 'None',
            ], $nbest['Words'] ?? []),
        ];
    }

    /**
     * Simple text similarity fallback for pronunciation scoring.
     */
    private function compute_text_similarity_score(string $transcribed, string $reference): array {
        $transcribed = mb_strtolower(trim($transcribed));
        $reference   = mb_strtolower(trim($reference));

        similar_text($transcribed, $reference, $percent);

        return [
            'accuracy'     => round($percent),
            'fluency'      => round($percent * 0.9),
            'completeness' => round($percent * 0.95),
            'overall'      => round($percent * 0.95),
            'word_scores'  => [],
        ];
    }

    // ----------------------------------------------------------------
    // HELPERS
    // ----------------------------------------------------------------

    private function get_piper_voice(string $language): string {
        // Exact match first.
        if (isset(self::PIPER_VOICES[$language])) {
            return self::PIPER_VOICES[$language]['voice_id'];
        }
        // Language prefix match.
        $prefix = substr($language, 0, 2);
        if (isset(self::PIPER_VOICES[$prefix])) {
            return self::PIPER_VOICES[$prefix]['voice_id'];
        }
        return self::PIPER_VOICES['en']['voice_id'];
    }

    private function get_azure_voice(string $language): string {
        $voices = [
            'en'    => 'en-US-JennyNeural',
            'en-IN' => 'en-IN-NeerjaExpressiveNeural',
            'hi'    => 'hi-IN-SwaraNeural',
            'ta'    => 'ta-IN-PallaviNeural',
            'te'    => 'te-IN-ShrutiNeural',
            'kn'    => 'kn-IN-SapnaNeural',
            'ml'    => 'ml-IN-SobhanaNeural',
            'mr'    => 'mr-IN-AarohiNeural',
            'bn'    => 'bn-IN-TanishaaNeural',
            'gu'    => 'gu-IN-DhwaniNeural',
            'pa'    => 'pa-IN-OjasNeural',
            'ar'    => 'ar-SA-ZariyahNeural',
            'fr'    => 'fr-FR-DeniseNeural',
            'de'    => 'de-DE-KatjaNeural',
            'es'    => 'es-ES-ElviraNeural',
            'ja'    => 'ja-JP-NanamiNeural',
            'zh'    => 'zh-CN-XiaoxiaoNeural',
            'pt'    => 'pt-BR-FranciscaNeural',
            'ru'    => 'ru-RU-SvetlanaNeural',
        ];
        return $voices[$language] ?? $voices['en'];
    }

    private function to_whisper_language(string $language): string {
        // Whisper uses 2-letter ISO codes.
        return substr($language, 0, 2);
    }

    private function mime_to_ext(string $mime): string {
        return match($mime) {
            'audio/webm', 'audio/webm;codecs=opus' => 'webm',
            'audio/ogg', 'audio/ogg;codecs=opus'   => 'ogg',
            'audio/wav', 'audio/wave'               => 'wav',
            'audio/mp4', 'audio/m4a'                => 'mp4',
            'audio/mpeg', 'audio/mp3'               => 'mp3',
            default                                 => 'webm',
        };
    }

    private function escape_xml(string $text): string {
        return htmlspecialchars($text, ENT_XML1 | ENT_COMPAT, 'UTF-8');
    }
}
