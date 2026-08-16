<?php

use App\Domain\AI\Contracts\MultimodalAI;

/**
 * Application-level AI configuration (Decision 1).
 *
 * This is the single source of truth for the AI provider. All application code
 * depends on the {@see MultimodalAI} interface; the
 * concrete OpenAI-compatible implementation reads its values from here. The
 * published config/openai.php from openai-php/laravel is intentionally left as
 * the package default and is *not* the canonical config for this app — this file
 * is. The OpenAiCompatibleAI provider builds its own SDK client from these
 * values so a swap of provider/model is a pure config change.
 */
$priceTable = [
    // Per 1,000,000 tokens, in USD. Keys are model names; a `default` fallback is
    // used when the active model is not listed. Modality maps to the metered side:
    // text/image input billed at the model's input rate, audio input typically
    // metered at its own rate. These are operator-tunable estimates (Decision 11).
    'default' => [
        'input' => 1.00,
        'output' => 4.00,
        'audio' => 4.00,
    ],
    'gpt-4o' => [
        'input' => 2.50,
        'output' => 10.00,
        'audio' => 40.00,
    ],
    'gpt-4o-mini' => [
        'input' => 0.15,
        'output' => 0.60,
        'audio' => 10.00,
    ],
    'gemini-2.5-flash' => [
        'input' => 0.30,
        'output' => 2.50,
        'audio' => 0.30,
    ],
];

return [

    /*
    |--------------------------------------------------------------------------
    | Provider endpoint
    |--------------------------------------------------------------------------
    |
    | base_uri points at any OpenAI-compatible chat-completions endpoint. api_key
    | authenticates the request. Never hard-code these — they come from the env.
    */

    'base_uri' => env('OPENAI_BASE_URI', env('OPENAI_BASE_URL', 'https://api.openai.com/v1')),
    'api_key' => env('OPENAI_API_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Model & request behaviour
    */

    'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
    'timeout' => (int) env('OPENAI_TIMEOUT', 60),
    'max_retries' => (int) env('OPENAI_MAX_RETRIES', 2),
    'backoff_ms' => (int) env('OPENAI_BACKOFF_MS', 500),

    /*
    |--------------------------------------------------------------------------
    | Modality feature flags
    |--------------------------------------------------------------------------
    |
    | Allow the operator to disable a modality without code changes (e.g. if the
    | configured model cannot accept audio). Text is always enabled.
    */

    'modalities' => [
        'text' => true,
        'image' => (bool) env('OPENAI_ENABLE_IMAGE', true),
        'audio' => (bool) env('OPENAI_ENABLE_AUDIO', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Temperature / sampling for intent extraction
    */

    'temperature' => (float) env('OPENAI_TEMPERATURE', 0.2),

    /*
    |--------------------------------------------------------------------------
    | Pricing table (USD per 1M tokens) — consumed by AiCostCalculator
    */

    'currency' => env('OPENAI_PRICE_CURRENCY', 'USD'),
    'prices' => $priceTable,

    /*
    |--------------------------------------------------------------------------
    | JSON schema name/version for structured intent output (Decision 3)
    */

    'intent_schema_name' => 'transaction_intent',
    'intent_schema_strict' => (bool) env('OPENAI_INTENT_STRICT_SCHEMA', true),

    /*
    |--------------------------------------------------------------------------
    | Schema provider variant
    |--------------------------------------------------------------------------
    |
    | Set to 'gemini' when using Gemini via its OpenAI-compatible layer. Gemini
    | does not accept nullable type arrays, `strict: false`, or vague object
    | schemas — the 'gemini' variant uses single types, adds
    | `additionalProperties: false`, and requires default-value fallback in the
    | prompt. Defaults to 'openai' for standard OpenAI-compatible endpoints.
    */

    'intent_schema_provider' => env('OPENAI_INTENT_SCHEMA_PROVIDER', 'openai'),

    /*
    |--------------------------------------------------------------------------
    | Raw response storage
    |--------------------------------------------------------------------------
    |
    | When enabled, the full LLM provider response (the entire chat-completion
    | object) is stored as JSON in the ai_requests.raw_response column alongside
    | the existing telemetry. Off by default — enable only for debugging.
    */

    'store_raw_response' => (bool) env('LLM_STORE_RAW_RESPONSE', false),

];
