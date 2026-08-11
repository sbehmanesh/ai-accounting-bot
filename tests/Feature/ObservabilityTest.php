<?php

namespace Tests\Feature;

use App\Actions\RecordAiRequest;
use App\DTOs\AIResponse;
use App\DTOs\TransactionIntent;
use App\Enums\TransactionType;
use App\Models\AiRequest;
use App\Models\User;
use App\Services\AiCostCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Observability: ai_requests recording, cost calculation, and ai:usage command
 * (spec: observability tasks 12.2–12.5).
 */
class ObservabilityTest extends TestCase
{
    use RefreshDatabase;

    // ---- AiCostCalculator -------------------------------------------------------

    public function test_calculates_cost_for_known_model(): void
    {
        $calculator = new AiCostCalculator();

        // gpt-4o-mini: input $0.15/M, output $0.60/M
        $cost = $calculator->calculate('gpt-4o-mini', 'text', 1000, 500);

        $expected = (1000 * 0.15 / 1_000_000) + (500 * 0.60 / 1_000_000);
        $this->assertSame(round($expected, 9), $cost);
    }

    public function test_calculates_cost_for_audio_modality(): void
    {
        $calculator = new AiCostCalculator();

        // gpt-4o-mini: audio $10.00/M, output $0.60/M
        $cost = $calculator->calculate('gpt-4o-mini', 'audio', 2000, 300);

        $expected = (2000 * 10.00 / 1_000_000) + (300 * 0.60 / 1_000_000);
        $this->assertSame(round($expected, 9), $cost);
    }

    public function test_falls_back_to_default_prices(): void
    {
        $calculator = new AiCostCalculator();

        // Unknown model uses default: input $1.00/M, output $4.00/M
        $cost = $calculator->calculate('unknown-model', 'text', 100, 50);

        $expected = (100 * 1.00 / 1_000_000) + (50 * 4.00 / 1_000_000);
        $this->assertSame(round($expected, 9), $cost);
    }

    public function test_zero_tokens_returns_zero_cost(): void
    {
        $calculator = new AiCostCalculator();

        $cost = $calculator->calculate('gpt-4o-mini', 'text', 0, 0);

        $this->assertSame(0.0, $cost);
    }

    public function test_image_modality_uses_input_rate(): void
    {
        $calculator = new AiCostCalculator();

        // gpt-4o: input $2.50/M, output $10.00/M
        $cost = $calculator->calculate('gpt-4o', 'image', 500, 200);

        $expected = (500 * 2.50 / 1_000_000) + (200 * 10.00 / 1_000_000);
        $this->assertSame(round($expected, 9), $cost);
    }

    // ---- RecordAiRequest --------------------------------------------------------

    public function test_records_successful_ai_request(): void
    {
        $user = User::factory()->create();
        $response = $this->makeResponse(success: true);
        $action = $this->app->make(RecordAiRequest::class);

        $record = $action->record($response, 'text', success: true, user: $user);

        $this->assertDatabaseHas('ai_requests', [
            'id' => $record->id,
            'user_id' => $user->id,
            'provider' => 'openai-compatible',
            'model' => 'gpt-4o-mini',
            'request_type' => 'text',
            'success' => true,
            'prompt_tokens' => 100,
            'completion_tokens' => 50,
            'total_tokens' => 150,
            'error' => null,
        ]);
        $this->assertNotNull($record->estimated_cost);
        $this->assertGreaterThan(0, $record->estimated_cost);
    }

    public function test_records_failed_ai_request_without_user(): void
    {
        $response = $this->makeResponse(success: false);
        $action = $this->app->make(RecordAiRequest::class);

        $record = $action->record($response, 'text', success: false, error: 'Rate limit exceeded');

        $this->assertDatabaseHas('ai_requests', [
            'id' => $record->id,
            'user_id' => null,
            'success' => false,
            'error' => 'Rate limit exceeded',
        ]);
    }

    public function test_records_audio_request_with_cost(): void
    {
        $user = User::factory()->create();
        $response = $this->makeResponse(success: true, promptTokens: 2000, completionTokens: 100);
        $action = $this->app->make(RecordAiRequest::class);

        $record = $action->record($response, 'audio', success: true, user: $user);

        // Audio uses the audio rate from the price table.
        $expectedCost = (2000 * 10.00 / 1_000_000) + (100 * 0.60 / 1_000_000);
        $this->assertEqualsWithDelta($expectedCost, (float) $record->estimated_cost, 0.000001);
    }

    // ---- ai:usage command -------------------------------------------------------

    public function test_ai_usage_shows_summary_for_window(): void
    {
        // Create requests at different times.
        $this->travelTo(now()->subHours(2));
        AiRequest::factory()->create(['total_tokens' => 100, 'estimated_cost' => 0.0001]);
        $this->travelBack();

        $this->travelTo(now()->subMinutes(30));
        AiRequest::factory()->create(['total_tokens' => 200, 'estimated_cost' => 0.0002]);
        $this->travelBack();

        // Today's request.
        AiRequest::factory()->create(['total_tokens' => 300, 'estimated_cost' => 0.0003]);

        $exitCode = Artisan::call('ai:usage', ['--since' => now()->subDay()->toDateString()]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('600', $output); // total tokens
    }

    public function test_ai_usage_filters_by_user(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        AiRequest::factory()->create(['user_id' => $userA->id, 'total_tokens' => 500, 'estimated_cost' => 0.001]);
        AiRequest::factory()->create(['user_id' => $userB->id, 'total_tokens' => 999, 'estimated_cost' => 0.002]);

        $exitCode = Artisan::call('ai:usage', ['--user' => (string) $userA->id]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('500', $output);
        $this->assertStringNotContainsString('999', $output);
    }

    public function test_ai_usage_with_days_option(): void
    {
        $this->travelTo(now()->subDays(5));
        AiRequest::factory()->create(['total_tokens' => 50]);
        $this->travelBack();

        AiRequest::factory()->create(['total_tokens' => 100]);

        // Only last 3 days.
        $exitCode = Artisan::call('ai:usage', ['--days' => '3']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('100', $output);
        $this->assertStringNotContainsString('50', $output);
    }

    public function test_ai_usage_handles_empty_results(): void
    {
        $exitCode = Artisan::call('ai:usage', ['--since' => '2020-01-01']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('0', $output);
    }

    // ---- helpers ----------------------------------------------------------------

    private function makeResponse(
        bool $success = true,
        int $promptTokens = 100,
        int $completionTokens = 50,
    ): AIResponse {
        return new AIResponse(
            intent: $success ? new TransactionIntent(
                intent: 'record_transaction',
                type: TransactionType::Expense,
                amount: 1000,
            ) : null,
            rawContent: $success ? '{"intent": "record_transaction"}' : '',
            model: 'gpt-4o-mini',
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
            totalTokens: $promptTokens + $completionTokens,
            latencyMs: 1234.5,
        );
    }
}
