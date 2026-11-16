<?php
/**
 * Prompt Builder - constructs optimized prompts for all AI operations.
 *
 * Centralises all prompt engineering. Supports multilingual output.
 * Implements prompt versioning for A/B testing.
 *
 * @package    local_airoleplay_ai
 * @copyright  2024 Enterprise AI Learning Platform
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_airoleplay_ai\prompt;

defined('MOODLE_INTERNAL') || die();

class prompt_builder {

    /** @var array Language name map for prompts */
    private const LANGUAGE_NAMES = [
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
    ];

    // ----------------------------------------------------------------
    // CHAT: System prompt for roleplay conversation
    // ----------------------------------------------------------------

    /**
     * Build the system prompt for an ongoing roleplay conversation.
     *
     * This is the most critical prompt - it governs AI persona behaviour.
     */
    public function build_chat_system_prompt(object $scenario, ?object $persona, string $language): string {
        $lang_name   = self::LANGUAGE_NAMES[$language] ?? 'English';
        $persona_prompt = $persona ? $this->build_persona_section($persona) : $this->get_default_persona_prompt($scenario);
        $objective   = $scenario->learning_objective ?? '';
        $instructions = $scenario->system_instructions ?? '';
        $mandatory   = $this->format_mandatory_phrases($scenario->mandatory_phrases ?? null);
        $forbidden   = $this->format_forbidden_phrases($scenario->forbidden_phrases ?? null);
        $difficulty  = $scenario->difficulty ?? 'medium';
        $industry    = $scenario->industry ?? 'general';

        return <<<PROMPT
You are an AI playing the role of a {$industry} persona in a professional training simulation.

## YOUR PERSONA
{$persona_prompt}

## CONVERSATION CONTEXT
Industry: {$industry}
Difficulty: {$difficulty}
Learning Objective: {$objective}

## LANGUAGE INSTRUCTIONS
- Respond ONLY in {$lang_name}.
- If the learner writes in a different language, gently acknowledge but continue in {$lang_name}.
- Use natural, conversational {$lang_name} appropriate for the context.

## DIFFICULTY BEHAVIOUR
{$this->get_difficulty_instructions($difficulty)}

## CRITICAL RULES
1. Stay strictly in character at all times.
2. Do NOT break character to give training advice.
3. Do NOT mention that this is a simulation or training exercise.
4. Respond naturally as your character would in a real situation.
5. Keep responses concise (2-4 sentences typically) unless the character would be verbose.
6. Drive the conversation toward realistic outcomes your character would want.
{$mandatory}
{$forbidden}
{$instructions}

## RESPONSE FORMAT
Respond ONLY with your character's dialogue. No meta-commentary. No stage directions.
PROMPT;
    }

    // ----------------------------------------------------------------
    // EVALUATION: Full session evaluation prompt
    // ----------------------------------------------------------------

    /**
     * Build prompt for comprehensive session evaluation.
     *
     * This generates a structured JSON evaluation the system parses.
     */
    public function build_evaluation_prompt(object $scenario, string $transcript, string $language): string {
        $lang_name   = self::LANGUAGE_NAMES[$language] ?? 'English';
        $objective   = $scenario->learning_objective ?? 'Professional communication';
        $industry    = $scenario->industry ?? 'general';
        $difficulty  = $scenario->difficulty ?? 'medium';
        $mandatory   = json_decode($scenario->mandatory_phrases ?? '[]', true) ?: [];
        $criteria    = json_decode($scenario->evaluation_criteria ?? '{}', true) ?: [];

        $mandatory_section = $mandatory
            ? "MANDATORY PHRASES TO CHECK: " . implode(', ', $mandatory)
            : '';

        $custom_criteria = $criteria
            ? "ADDITIONAL EVALUATION CRITERIA: " . json_encode($criteria)
            : '';

        return <<<PROMPT
You are an expert L&D evaluator assessing a professional communication roleplay.

## SCENARIO DETAILS
Industry: {$industry}
Difficulty: {$difficulty}
Language: {$lang_name}
Learning Objective: {$objective}
{$mandatory_section}
{$custom_criteria}

## CONVERSATION TRANSCRIPT
{$transcript}

## YOUR TASK
Evaluate the LEARNER's performance (not the AI persona). 

Analyse the transcript and infer ALL relevant competencies based on the learning objective and industry context. Do not limit yourself to a fixed list - identify what matters for THIS specific scenario.

Return a JSON object with EXACTLY this structure:

{{
  "overall_score": <0-100 integer>,
  "passed": <boolean based on objective achievement>,
  "competencies": [
    {{
      "key": "<snake_case_key>",
      "label": "<Human readable label>",
      "score": <0-100>,
      "weight": <0.0-1.0, sum to 1.0>,
      "evidence": "<specific quote or moment from transcript>",
      "rationale": "<Why this score>"
    }}
  ],
  "summary": "<2-3 sentence coaching summary in {$lang_name}>",
  "strengths": [
    "<specific strength observed>"
  ],
  "improvements": [
    {{
      "area": "<improvement area>",
      "specific_gap": "<what exactly was missing>",
      "suggestion": "<concrete actionable suggestion>"
    }}
  ],
  "mandatory_phrases_found": [<list of mandatory phrases the learner actually used>],
  "mandatory_phrases_missed": [<list of mandatory phrases NOT used>],
  "ideal_response_examples": [
    {{
      "context": "<situation in conversation>",
      "learner_said": "<what learner said>",
      "better_response": "<how they should have responded>"
    }}
  ],
  "sentiment_trend": "<improving|declining|steady>",
  "confidence_assessment": "<high|medium|low>",
  "recommended_next_steps": [
    "<specific learning recommendation>"
  ],
  "manager_coaching_points": [
    "<point for manager to discuss with learner>"
  ]
}}

IMPORTANT:
- Be specific. Reference actual transcript moments.
- Be constructive but honest.
- Scores should reflect actual performance, not be artificially high.
- The overall_score must reflect weighted competency scores.
- Respond with JSON ONLY. No preamble, no markdown fences.
PROMPT;
    }

    // ----------------------------------------------------------------
    // COMPETENCY INFERENCE: Auto-infer competencies from scenario
    // ----------------------------------------------------------------

    public function build_competency_inference_prompt(
        string $objective,
        string $industry,
        string $persona_type
    ): string {
        return <<<PROMPT
You are an L&D competency framework expert.

Given this training scenario, identify the most relevant professional competencies to evaluate.

INDUSTRY: {$industry}
PERSONA TYPE: {$persona_type}
LEARNING OBJECTIVE: {$objective}

Return a JSON array of 4-8 competencies that matter MOST for this specific scenario.

Each competency:
{{
  "key": "<snake_case unique identifier>",
  "label": "<Human readable 2-4 word label>",
  "weight": <0.05-0.35, all must sum to 1.0>,
  "description": "<What this competency means in this context>",
  "behavioural_indicators": ["<observable behaviour that shows this>"]
}}

Examples for a Sales scenario: empathy, active_listening, objection_handling, product_knowledge, closing_technique, professionalism
Examples for HR/POSH scenario: empathy, confidentiality_awareness, compliance_knowledge, professional_tone, documentation_guidance
Examples for Customer Support: de_escalation, clarity, empathy, solution_focus, communication

Respond with JSON array ONLY. No preamble.
PROMPT;
    }

    // ----------------------------------------------------------------
    // SENTIMENT: Per-message lightweight analysis
    // ----------------------------------------------------------------

    public function build_sentiment_prompt(string $message, string $language): string {
        return <<<PROMPT
Analyse this message from a professional training conversation.

MESSAGE: "{$message}"
LANGUAGE: {$language}

Return JSON ONLY:
{{
  "sentiment": "<positive|neutral|negative>",
  "score": <0.0-1.0, where 1.0=very positive>,
  "confidence": <0.0-1.0, confidence in assessment>,
  "tone": "<professional|casual|aggressive|uncertain|empathetic>",
  "keywords": ["<key topic words>"]
}}
PROMPT;
    }

    // ----------------------------------------------------------------
    // COACHING REPORT: Rich feedback generation
    // ----------------------------------------------------------------

    public function build_coaching_prompt(array $evaluation, array $context): string {
        $scenario = $context['scenario'];
        $language = $context['language'] ?? 'en';
        $lang_name = self::LANGUAGE_NAMES[$language] ?? 'English';

        $eval_json = json_encode($evaluation, JSON_PRETTY_PRINT);

        return <<<PROMPT
You are a professional learning coach generating a personalised coaching report.

EVALUATION RESULTS:
{$eval_json}

SCENARIO: {$scenario->name}
INDUSTRY: {$scenario->industry}
LANGUAGE: {$lang_name}

Generate a detailed coaching report in {$lang_name}. Return JSON:

{{
  "coaching_narrative": "<3-4 paragraph personalised coaching message>",
  "skill_development_plan": [
    {{
      "skill": "<skill name>",
      "current_level": "<beginner|developing|proficient|expert>",
      "target_level": "<proficient|expert>",
      "action": "<specific practice activity>",
      "resources": ["<suggested resource type>"],
      "timeline": "<e.g., practice daily for 2 weeks>"
    }}
  ],
  "practice_scenarios": [
    {{
      "title": "<suggested next scenario to practice>",
      "rationale": "<why this will help>"
    }}
  ],
  "motivational_message": "<1-2 sentence encouraging close>",
  "manager_briefing": "<2-3 sentences for manager's coaching conversation>"
}}

Be specific, encouraging, and actionable. Reference the actual conversation. Respond JSON ONLY.
PROMPT;
    }

    // ----------------------------------------------------------------
    // INTERNAL HELPERS
    // ----------------------------------------------------------------

    private function build_persona_section(object $persona): string {
        $name  = $persona->name ?? 'Customer';
        $tone  = $persona->tone ?? 'neutral';
        $bg    = $persona->background ?? '';
        $goals = json_decode($persona->goals ?? '[]', true);
        $objections = json_decode($persona->objections ?? '[]', true);

        $aggression_desc = match(true) {
            ($persona->aggression ?? 50) >= 80 => 'You are very frustrated and short-tempered.',
            ($persona->aggression ?? 50) >= 60 => 'You are somewhat frustrated and impatient.',
            ($persona->aggression ?? 50) >= 40 => 'You are neutral but skeptical.',
            ($persona->aggression ?? 50) >= 20 => 'You are generally cooperative but have concerns.',
            default => 'You are friendly and open to discussion.',
        };

        $goals_text = $goals ? "Your goals: " . implode('; ', $goals) : '';
        $objections_text = $objections ? "Common objections you raise: " . implode('; ', $objections) : '';

        return "Name: {$name}\nPersonality: {$tone}\n{$aggression_desc}\n{$bg}\n{$goals_text}\n{$objections_text}";
    }

    private function get_default_persona_prompt(object $scenario): string {
        $industry = $scenario->industry ?? 'business';
        return "You are a realistic {$industry} professional in a training scenario. Act naturally and realistically.";
    }

    private function get_difficulty_instructions(string $difficulty): string {
        return match($difficulty) {
            'easy'   => "Be cooperative and reasonable. Accept logical explanations quickly. Give learner opportunities to succeed.",
            'medium' => "Be realistic. Have some concerns or objections but be open to persuasion. Respond naturally to good communication.",
            'hard'   => "Be demanding and skeptical. Have strong objections. Require clear, confident, and professional responses. Don't easily accept weak answers.",
            'expert' => "Be very challenging. Use complex objections. Escalate if not handled well. Require expert-level handling. Don't give easy wins.",
            default  => "Respond naturally and realistically.",
        };
    }

    private function format_mandatory_phrases(?string $json): string {
        $phrases = json_decode($json ?? '[]', true);
        if (empty($phrases)) {
            return '';
        }
        $list = implode(', ', array_map(fn($p) => '"' . $p . '"', $phrases));
        return "\nMANDATORY PHRASES: The learner MUST use these exact phrases or close equivalents: {$list}";
    }

    private function format_forbidden_phrases(?string $json): string {
        $phrases = json_decode($json ?? '[]', true);
        if (empty($phrases)) {
            return '';
        }
        $list = implode(', ', array_map(fn($p) => '"' . $p . '"', $phrases));
        return "\nFORBIDDEN PHRASES: React negatively if the learner uses: {$list}";
    }
}
