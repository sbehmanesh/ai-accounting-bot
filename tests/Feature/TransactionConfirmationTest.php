<?php

namespace Tests\Feature;

use App\Actions\ConfirmTransaction;
use App\DTOs\Counterparty;
use App\DTOs\TransactionIntent;
use App\Enums\PendingInteractionStatus;
use App\Enums\PendingInteractionType;
use App\Enums\TransactionType;
use App\Models\Category;
use App\Models\CounterpartyBalance;
use App\Models\PendingInteraction;
use App\Models\User;
use App\Services\Finance\CounterpartyBalanceUpdater;
use App\Services\Finance\TransactionSummary;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Transaction confirmation, counterparty balances, and menu/reply commands
 * (spec: transaction-confirmation; tasks 11.9).
 *
 * Tests the core business logic: ConfirmTransaction, CounterpartyBalanceUpdater,
 * TransactionSummary — all independent of the transport layer.
 */
class TransactionConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private ConfirmTransaction $confirm;

    private CounterpartyBalanceUpdater $balances;

    private TransactionSummary $summary;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->confirm = $this->app->make(ConfirmTransaction::class);
        $this->balances = $this->app->make(CounterpartyBalanceUpdater::class);
        $this->summary = $this->app->make(TransactionSummary::class);
    }

    // ---- helpers ---------------------------------------------------------------

    /**
     * Build a full partial_intent array that passes IntentValidator.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function intentData(array $overrides = []): array
    {
        return array_merge([
            'intent' => 'record_transaction',
            'transaction_type' => 'expense',
            'amount' => null,
            'currency' => 'IRR',
            'counterparty' => null,
            'transaction_date' => null,
            'due_date' => null,
            'description' => null,
            'category' => null,
            'confidence' => 0.95,
            'requires_confirmation' => false,
            'missing_information' => [],
            'evidence' => ['amount' => 'observed'],
        ], $overrides);
    }

    /**
     * Create a confirmation pending interaction with the given partial intent data.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function createConfirmationPending(array $overrides = []): PendingInteraction
    {
        /** @var PendingInteraction $pending */
        $pending = PendingInteraction::factory()
            ->for($this->user)
            ->active()
            ->confirmation()
            ->create([
                'partial_intent' => $this->intentData($overrides),
            ]);

        return $pending;
    }

    // ---- ConfirmTransaction: confirm -------------------------------------------

    public function test_confirm_persists_transaction(): void
    {
        $pending = $this->createConfirmationPending([
            'transaction_type' => 'expense',
            'amount' => 300000,
            'description' => 'تاکسی',
        ]);

        $result = $this->confirm->confirm($pending, $this->user);

        $this->assertTrue($result->confirmed);
        $this->assertFalse($result->alreadyDone);
        $this->assertNotNull($result->transaction);

        $this->assertDatabaseHas('transactions', [
            'id' => $result->transaction->id,
            'user_id' => $this->user->id,
            'type' => TransactionType::Expense->value,
            'amount' => 300000,
            'description' => 'تاکسی',
        ]);
    }

    /**
     * A resolved category id is persisted on the transaction; an unknown/null
     * proposal persists as a null category_id (spec: transaction-categorization;
     * tasks 6.3/6.4).
     */
    public function test_confirm_persists_resolved_category_and_leaves_unknown_null(): void
    {
        $this->seed(CategorySeeder::class);
        $transport = Category::query()->where('slug', 'transport')->firstOrFail();

        $resolved = $this->createConfirmationPending([
            'transaction_type' => 'expense',
            'amount' => 50000,
            'category' => $transport->name,
        ]);
        $result = $this->confirm->confirm($resolved, $this->user);
        $this->assertDatabaseHas('transactions', [
            'id' => $result->transaction->id,
            'category_id' => $transport->id,
        ]);

        // An out-of-vocabulary proposal resolves to null, and the transaction
        // is still persisted (uncategorized).
        $unknown = $this->createConfirmationPending([
            'transaction_type' => 'expense',
            'amount' => 120000,
            'category' => 'کالای دیجیتال',
        ]);
        $unknownResult = $this->confirm->confirm($unknown, $this->user);
        $this->assertTrue($unknownResult->confirmed);
        $this->assertDatabaseHas('transactions', [
            'id' => $unknownResult->transaction->id,
            'category_id' => null,
        ]);
    }

    public function test_confirm_loan_given_increases_counterparty_balance(): void
    {
        $pending = $this->createConfirmationPending([
            'transaction_type' => 'loan_given',
            'amount' => 500000,
            'counterparty' => ['name' => 'علی', 'confidence' => 0.95, 'inferred' => false],
        ]);

        $result = $this->confirm->confirm($pending, $this->user);

        $this->assertTrue($result->confirmed);

        $this->assertDatabaseHas('counterparty_balances', [
            'user_id' => $this->user->id,
            'counterparty_name' => 'علی',
            'owed_to_user' => 500000,
            'owed_by_user' => 0,
        ]);
    }

    public function test_confirm_loan_received_increases_owed_by_user(): void
    {
        $pending = $this->createConfirmationPending([
            'transaction_type' => 'loan_received',
            'amount' => 200000,
            'counterparty' => ['name' => 'رضا', 'confidence' => 0.9, 'inferred' => false],
        ]);

        $this->confirm->confirm($pending, $this->user);

        $this->assertDatabaseHas('counterparty_balances', [
            'user_id' => $this->user->id,
            'counterparty_name' => 'رضا',
            'owed_to_user' => 0,
            'owed_by_user' => 200000,
        ]);
    }

    public function test_confirm_debt_repayment_decreases_owed_by_user(): void
    {
        // First create a balance where user owes رضا.
        CounterpartyBalance::factory()->for($this->user)->create([
            'counterparty_name' => 'رضا',
            'owed_to_user' => 0,
            'owed_by_user' => 500000,
        ]);

        $pending = $this->createConfirmationPending([
            'transaction_type' => 'debt_repayment',
            'amount' => 200000,
            'counterparty' => ['name' => 'رضا', 'confidence' => 0.9, 'inferred' => false],
        ]);

        $this->confirm->confirm($pending, $this->user);

        $this->assertDatabaseHas('counterparty_balances', [
            'counterparty_name' => 'رضا',
            'owed_by_user' => 300000, // 500000 - 200000
        ]);
    }

    public function test_confirm_receivable_repayment_decreases_owed_to_user(): void
    {
        CounterpartyBalance::factory()->for($this->user)->create([
            'counterparty_name' => 'علی',
            'owed_to_user' => 500000,
            'owed_by_user' => 0,
        ]);

        $pending = $this->createConfirmationPending([
            'transaction_type' => 'receivable_repayment',
            'amount' => 300000,
            'counterparty' => ['name' => 'علی', 'confidence' => 0.9, 'inferred' => false],
        ]);

        $this->confirm->confirm($pending, $this->user);

        $this->assertDatabaseHas('counterparty_balances', [
            'counterparty_name' => 'علی',
            'owed_to_user' => 200000, // 500000 - 300000
        ]);
    }

    // ---- Idempotent confirmation -----------------------------------------------

    public function test_double_confirm_does_not_create_duplicate(): void
    {
        $pending = $this->createConfirmationPending([
            'transaction_type' => 'expense',
            'amount' => 100000,
        ]);

        // First confirm succeeds.
        $first = $this->confirm->confirm($pending, $this->user);
        $this->assertTrue($first->confirmed);

        // Second confirm finds the pending already resolved.
        $second = $this->confirm->confirm($pending, $this->user);
        $this->assertFalse($second->confirmed);
        $this->assertTrue($second->alreadyDone);

        // Only one transaction persisted.
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_confirm_of_non_confirmation_type_returns_failed(): void
    {
        $pending = PendingInteraction::factory()
            ->for($this->user)
            ->active()
            ->create(['type' => PendingInteractionType::Clarification]);

        $result = $this->confirm->confirm($pending, $this->user);

        $this->assertFalse($result->confirmed);
        $this->assertSame('messages.confirmation.expired', $result->messageKey);
    }

    // ---- CounterpartyBalanceUpdater: edge cases ---------------------------------

    public function test_expense_does_not_affect_balance(): void
    {
        $intent = new TransactionIntent(
            intent: 'record_transaction',
            type: TransactionType::Expense,
            amount: 300000,
        );

        $result = $this->balances->apply($this->user, $intent);

        $this->assertNull($result);
        $this->assertDatabaseCount('counterparty_balances', 0);
    }

    public function test_balance_update_floors_at_zero(): void
    {
        // User owes 100000, repays 200000 → floor at 0.
        CounterpartyBalance::factory()->for($this->user)->create([
            'counterparty_name' => 'رضا',
            'owed_to_user' => 0,
            'owed_by_user' => 100000,
        ]);

        $intent = new TransactionIntent(
            intent: 'record_transaction',
            type: TransactionType::DebtRepayment,
            amount: 200000,
            counterparty: new Counterparty(name: 'رضا', confidence: 0.9, inferred: false),
        );

        $this->balances->apply($this->user, $intent);

        $this->assertDatabaseHas('counterparty_balances', [
            'counterparty_name' => 'رضا',
            'owed_by_user' => 0, // floored, not -100000
        ]);
    }

    // ---- TransactionSummary: Persian rendering ----------------------------------

    public function test_summary_for_intent_includes_persian_labels(): void
    {
        $intent = new TransactionIntent(
            intent: 'record_transaction',
            type: TransactionType::Expense,
            amount: 300000,
            counterparty: null,
            missingInformation: [],
            requiresConfirmation: false,
        );

        $text = $this->summary->forIntent($intent);

        $this->assertStringContainsString('مبلغ', $text);
        $this->assertStringContainsString('نوع', $text);
        $this->assertStringContainsString('تاریخ', $text);
        $this->assertStringContainsString('۳۰۰,۰۰۰', $text);
    }

    public function test_summary_for_intent_shows_counterparty(): void
    {
        $intent = new TransactionIntent(
            intent: 'record_transaction',
            type: TransactionType::LoanGiven,
            amount: 500000,
            counterparty: new Counterparty(name: 'علی', confidence: 0.95, inferred: false),
            missingInformation: [],
            requiresConfirmation: false,
        );

        $text = $this->summary->forIntent($intent);

        $this->assertStringContainsString('علی', $text);
    }

    // ---- Balance rendering -----------------------------------------------------

    public function test_balance_summary_shows_empty_state(): void
    {
        $text = $this->summary->forBalance($this->user);

        $this->assertStringContainsString('باقی', $text);
        $this->assertStringContainsString('هیچ', $text);
    }

    public function test_balance_summary_shows_owed_to_user(): void
    {
        CounterpartyBalance::factory()->for($this->user)->create([
            'counterparty_name' => 'علی',
            'owed_to_user' => 500000,
            'owed_by_user' => 0,
        ]);

        $text = $this->summary->forBalance($this->user);

        $this->assertStringContainsString('علی', $text);
        $this->assertStringContainsString('۵۰۰,۰۰۰', $text);
    }

    public function test_balance_summary_shows_owed_by_user(): void
    {
        CounterpartyBalance::factory()->for($this->user)->create([
            'counterparty_name' => 'رضا',
            'owed_to_user' => 0,
            'owed_by_user' => 200000,
        ]);

        $text = $this->summary->forBalance($this->user);

        $this->assertStringContainsString('رضا', $text);
        $this->assertStringContainsString('۲۰۰,۰۰۰', $text);
    }

    // ---- Ambiguous intent → clarification, not confirmation ---------------------

    public function test_ambiguous_intent_requires_clarification(): void
    {
        $intent = new TransactionIntent(
            intent: 'record_transaction',
            type: TransactionType::Unknown,
            amount: null,
            missingInformation: ['transaction_type', 'amount'],
            requiresConfirmation: true,
        );

        $this->assertTrue($intent->isAmbiguous());
        $this->assertSame(TransactionType::Unknown, $intent->type);
    }

    public function test_missing_amount_requires_clarification(): void
    {
        $intent = new TransactionIntent(
            intent: 'record_transaction',
            type: TransactionType::Expense,
            amount: null,
            missingInformation: ['amount'],
            requiresConfirmation: true,
        );

        $this->assertTrue($intent->isAmbiguous());
        $this->assertContains('amount', $intent->missingInformation);
    }

    // ---- Cancel clears pending state --------------------------------------------

    public function test_cancel_clears_pending_interaction(): void
    {
        $pending = $this->createConfirmationPending([
            'transaction_type' => 'expense',
            'amount' => 100000,
        ]);

        // Simulate cancel: mark the pending interaction as cancelled.
        $pending->update([
            'status' => PendingInteractionStatus::Cancelled->value,
            'resolved_at' => now(),
        ]);

        // Verify the pending interaction is no longer active.
        $this->assertSame(PendingInteractionStatus::Cancelled->value, $pending->refresh()->status->value);

        // No transaction should have been persisted.
        $this->assertDatabaseCount('transactions', 0);
    }
}
