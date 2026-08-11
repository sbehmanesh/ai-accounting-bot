<?php

namespace App\Services;

/**
 * Estimate the cost of an AI request using the config/ai.php price table
 * (Decision 11; spec: observability).
 *
 * The price table defines per-1M-token costs for input, output, and audio
 * modalities per model. A `default` fallback is used when the active model
 * is not listed. Raw audio bytes are never logged or stored; only the token
 * counts from the SDK response are used for estimation.
 */
class AiCostCalculator
{
    /**
     * Calculate the estimated cost of a single AI request in USD.
     *
     * @param  string  $model  The model name used (e.g. "gpt-4o-mini").
     * @param  string  $requestType  'text', 'image', or 'audio'.
     * @param  int     $promptTokens  Number of prompt (input) tokens.
     * @param  int     $completionTokens  Number of completion (output) tokens.
     * @return float  Estimated cost in USD (rounded to 9 decimal places).
     */
    public function calculate(
        string $model,
        string $requestType,
        int $promptTokens,
        int $completionTokens,
    ): float {
        $prices = config('ai.prices', []);

        // Resolve the model entry; fall back to `default`.
        $entry = $prices[$model] ?? $prices['default'] ?? [];

        /**
         * Determine the input rate: audio modality uses the `audio` rate,
         * otherwise the `input` rate. Output is always the `output` rate.
         *
         * @var float $inputRate  Per 1M tokens
         * @var float $outputRate  Per 1M tokens
         */
        $inputRate = (float) ($requestType === 'audio'
            ? ($entry['audio'] ?? $entry['input'] ?? 0)
            : ($entry['input'] ?? 0));

        $outputRate = (float) ($entry['output'] ?? 0);

        $inputCost = $promptTokens * $inputRate / 1_000_000;
        $outputCost = $completionTokens * $outputRate / 1_000_000;

        return round($inputCost + $outputCost, 9);
    }
}
