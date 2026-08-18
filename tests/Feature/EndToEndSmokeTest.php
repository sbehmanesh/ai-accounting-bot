<?php

namespace Tests\Feature;

use App\Actions\ConfirmTransaction;
use App\Actions\HandleIncomingMessage;
use App\Actions\ResolveUserFromUpdate;
use App\Domain\AI\Contracts\MultimodalAI;
use App\Domain\AI\IntentValidator;
use App\Domain\Messaging\IncomingMessage;
use App\DTOs\AIResponse;
use App\DTOs\DispatchResult;
use App\Enums\DispatchType;
use App\Enums\PendingInteractionType;
use App\Enums\Platform;
use App\Enums\TransactionType;
use App\Models\PendingInteraction;
use App\Models\User;
use App\Services\Finance\TransactionSummary;
use App\Services\Messaging\PlatformRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * End-to-end smoke tests (spec: task 14.1).
 *
 * Verifies the full orchestration flow: text transaction → confirm → persist →
 * /balance. The AI provider is mocked so these tests run without network calls.
 */
class EndToEndSmokeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private PlatformRegistry $registry;

    private MultimodalAI|MockInterface $ai;

    private HandleIncomingMessage $handler;

    protected function setUp(): void
    {
        parent::setUp();

        // Boot a user from a Telegram identity.
        $resolver = $this->app->make(ResolveUserFromUpdate::class);
        $this->user = $resolver(Platform::Telegram, 'tg-smoke-1', '@smoke', 'Smoke Tester');

        // Register a fake platform transport that captures outbound messages.
        $this->registry = $this->app->make(PlatformRegistry::class);
        $this->registry->setActive(Platform::Telegram);

        // Mock the AI so it returns exactly what each scenario needs.
        $this->ai = Mockery::mock(MultimodalAI::class);
        $this->app->instance(MultimodalAI::class, $this->ai);

        // Every new message is now dispatch-classified before the transaction
        // path; route everything to `transaction` by default (Mockery allows
        // zero invocations, so this is a safe catch-all).
        $this->ai->shouldReceive('classifyDispatch')
            ->andReturn($this->dispatchResponse(DispatchType::Transaction));

        // Rebuild the handler with the mocked AI.
        $this->handler = $this->app->make(HandleIncomingMessage::class);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // ---- text transaction → confirm → persist → /balance -----------------------

    public function test_text_transaction_confirm_persist_and_balance(): void
    {
        // 1) User sends a text message: "امروز ۳۰۰ هزار تومن برای تاکسی دادم"
        // The AI should return an expense intent.
        $this->ai->shouldReceive('analyzeTransaction')
            ->once()
            ->andReturn($this->aiResponse([
                'transaction_type' => 'expense',
                'amount' => 300000,
                'description' => 'تاکسی',
            ]));

        $message = $this->makeMessage('امروز ۳۰۰ هزار تومن برای تاکسی دادم');
        $this->handler->__invoke($this->registry->active(), $this->user, $message);

        // Should have created a confirmation pending interaction
        $pending = PendingInteraction::query()
            ->where('user_id', $this->user->id)
            ->where('type', PendingInteractionType::Confirmation)
            ->first();

        $this->assertNotNull($pending, 'Should have created a confirmation pending interaction');
        $this->assertTrue($pending->isActive());

        // 2) Simulate the user tapping "تأیید" (confirm callback)
        $confirm = $this->app->make(ConfirmTransaction::class);
        $result = $confirm->confirm($pending, $this->user);

        $this->assertTrue($result->confirmed, 'Transaction should be confirmed');
        $this->assertNotNull($result->transaction);

        $this->assertDatabaseHas('transactions', [
            'id' => $result->transaction->id,
            'user_id' => $this->user->id,
            'type' => TransactionType::Expense->value,
            'amount' => 300000,
        ]);

        // 3) Check /balance shows empty (no counterparty balances for an expense)
        $summary = $this->app->make(TransactionSummary::class);
        $balanceText = $summary->forBalance($this->user);

        $this->assertStringContainsString('باقی', $balanceText);
        $this->assertStringContainsString('هیچ', $balanceText);
    }

    // ---- loan transaction → confirm → balance updates -------------------------

    public function test_loan_confirm_and_balance_updates(): void
    {
        $this->ai->shouldReceive('analyzeTransaction')
            ->once()
            ->andReturn($this->aiResponse([
                'transaction_type' => 'loan_given',
                'amount' => 500000,
                'counterparty' => ['name' => 'علی', 'confidence' => 0.9, 'inferred' => false],
                'due_date' => '2026-08-18',
            ]));

        $message = $this->makeMessage('۵۰۰ هزار تومن به علی قرض دادم');
        $this->handler->__invoke($this->registry->active(), $this->user, $message);

        // Confirm the loan
        $pending = PendingInteraction::query()
            ->where('user_id', $this->user->id)
            ->where('type', PendingInteractionType::Confirmation)
            ->first();

        $this->assertNotNull($pending);

        $confirm = $this->app->make(ConfirmTransaction::class);
        $result = $confirm->confirm($pending, $this->user);

        $this->assertTrue($result->confirmed);

        $this->assertDatabaseHas('counterparty_balances', [
            'user_id' => $this->user->id,
            'counterparty_name' => 'علی',
            'owed_to_user' => 500000,
            'owed_by_user' => 0,
        ]);

        // /balance shows the loan
        $summary = $this->app->make(TransactionSummary::class);
        $balanceText = $summary->forBalance($this->user);

        $this->assertStringContainsString('علی', $balanceText);
        $this->assertStringContainsString('۵۰۰,۰۰۰', $balanceText);
    }

    // ---- helpers ---------------------------------------------------------------

    private function makeMessage(string $text): IncomingMessage
    {
        return new IncomingMessage(
            platform: Platform::Telegram,
            externalUserId: 'tg-smoke-1',
            chatId: 'chat-smoke-1',
            messageId: 1001,
            text: $text,
            username: '@smoke',
            displayName: 'Smoke Tester',
        );
    }

    private function dispatchResponse(DispatchType $type): AIResponse
    {
        return new AIResponse(
            intent: new DispatchResult($type),
            rawContent: (string) json_encode(['type' => $type->value, 'confidence' => 0.9]),
            model: 'gpt-4o-mini',
            totalTokens: 10,
            promptTokens: 5,
            completionTokens: 5,
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function aiResponse(array $overrides = []): AIResponse
    {
        $data = array_merge([
            'intent' => 'record_transaction',
            'transaction_type' => 'expense',
            'amount' => null,
            'currency' => 'IRR',
            'counterparty' => null,
            'transaction_date' => null,
            'due_date' => null,
            'description' => null,
            'confidence' => 0.95,
            'requires_confirmation' => false,
            'missing_information' => [],
            'evidence' => [],
        ], $overrides);

        $validator = $this->app->make(IntentValidator::class);
        $intent = $validator->validate(['transactions' => [$data]]);

        return new AIResponse(
            intent: $intent,
            rawContent: (string) json_encode($data),
            model: 'gpt-4o-mini',
            totalTokens: 20,
            promptTokens: 10,
            completionTokens: 10,
        );
    }
}
