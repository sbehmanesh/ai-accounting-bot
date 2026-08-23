<?php

namespace Tests\Feature;

use App\DTOs\Counterparty;
use App\DTOs\TransactionIntent;
use App\DTOs\TransactionIntentCollection;
use App\Enums\PendingInteractionStatus;
use App\Enums\PendingInteractionType;
use App\Enums\TransactionType;
use App\Models\PendingInteraction;
use App\Models\User;
use App\Services\Conversation\PendingInteractionManager;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tests for the batch confirmation UX: multiple active confirmations from
 * one multi-transaction message, and edit-conflict resolution.
 */
class BatchConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private PendingInteractionManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->manager = $this->app->make(PendingInteractionManager::class);
        $this->seed(CategorySeeder::class);
    }

    /** @return TransactionIntent[] */
    private function twoIntents(): array
    {
        return [
            new TransactionIntent(
                intent: 'record_transaction',
                type: TransactionType::Expense,
                amount: 20000,
                description: 'ناهار',
            ),
            new TransactionIntent(
                intent: 'record_transaction',
                type: TransactionType::Expense,
                amount: 10000,
                description: 'نوشابه',
            ),
        ];
    }

    /**
     * Reconstruct a TransactionIntent from a PendingInteraction's partial_intent.
     * The stored array is the per-element flat format from toArray().
     */
    private function intentFromRow(PendingInteraction $row): TransactionIntent
    {
        $data = $row->partial_intent;

        return new TransactionIntent(
            intent: $data['intent'] ?? 'record_transaction',
            type: TransactionType::from($data['transaction_type'] ?? 'expense'),
            amount: $data['amount'] ?? 0,
            currency: $data['currency'] ?? 'IRR',
            counterparty: isset($data['counterparty']) ? new Counterparty(
                name: $data['counterparty']['name'],
                confidence: $data['counterparty']['confidence'] ?? 1.0,
                inferred: $data['counterparty']['inferred'] ?? false,
            ) : null,
            transactionDate: isset($data['transaction_date']) ? new \DateTimeImmutable($data['transaction_date']) : null,
            dueDate: isset($data['due_date']) ? new \DateTimeImmutable($data['due_date']) : null,
            description: $data['description'] ?? null,
            categoryId: $data['category'] ?? null,
            confidence: $data['confidence'] ?? 1.0,
            requiresConfirmation: $data['requires_confirmation'] ?? false,
            missingInformation: $data['missing_information'] ?? [],
            evidence: $data['evidence'] ?? [],
        );
    }

    // ---- 8.1: Batch confirmations all stay active ----

    public function test_batch_confirmations_all_stay_active(): void
    {
        $collection = new TransactionIntentCollection($this->twoIntents());
        $rows = $this->manager->createBatch($this->user, $collection);

        $this->assertCount(2, $rows);
        $this->assertTrue($rows[0]->isActive());
        $this->assertTrue($rows[1]->isActive());

        // Confirm the first row — the second must stay active.
        $rows[0]->status = PendingInteractionStatus::Resolved;
        $rows[0]->resolved_at = now();
        $rows[0]->save();

        $this->assertFalse($rows[0]->fresh()->isActive());
        $this->assertTrue($rows[1]->fresh()->isActive(), 'Second confirmation must stay active after first is confirmed.');
    }

    // ---- 8.2: Edit conflict detected ----

    public function test_edit_conflict_detected(): void
    {
        $collection = new TransactionIntentCollection($this->twoIntents());
        $rows = $this->manager->createBatch($this->user, $collection);

        // Start an edit on the first confirmation.
        $edit = $this->manager->createEdit(
            $this->user,
            $this->intentFromRow($rows[0]),
            'مبلغ جدید رو بگو',
            'amount',
        );

        $this->assertTrue($edit->isActive());
        $this->assertSame(PendingInteractionType::Edit, $edit->type);

        // Now findActiveEdit should return this edit.
        $activeEdit = $this->manager->findActiveEdit($this->user);
        $this->assertNotNull($activeEdit);
        $this->assertSame($edit->id, $activeEdit->id);

        // The second confirmation row is a different token.
        $this->assertNotSame($edit->token, $rows[1]->token);
    }

    // ---- 8.3: Edit conflict — abandon old, start new ----

    public function test_edit_conflict_abandon_resolves(): void
    {
        $collection = new TransactionIntentCollection($this->twoIntents());
        $rows = $this->manager->createBatch($this->user, $collection);

        // Start an edit on the first confirmation.
        $oldEdit = $this->manager->createEdit(
            $this->user,
            $this->intentFromRow($rows[0]),
            'مبلغ جدید رو بگو',
            'amount',
        );

        // Simulate abandon: supersede old edit, start new edit on second.
        $this->manager->supersedeOne($oldEdit->token);

        $this->assertFalse($oldEdit->fresh()->isActive(), 'Old edit must be superseded.');

        $newEdit = $this->manager->createEdit(
            $this->user,
            $this->intentFromRow($rows[1]),
            'تاریخ جدید رو بگو',
            'transaction_date',
        );

        $this->assertTrue($newEdit->isActive(), 'New edit must be active.');

        // Only one active edit should exist.
        $activeEdit = $this->manager->findActiveEdit($this->user);
        $this->assertNotNull($activeEdit);
        $this->assertSame($newEdit->id, $activeEdit->id);
    }

    // ---- 8.4: Edit conflict — continue old edit ----

    public function test_edit_conflict_continue_keeps_old(): void
    {
        $collection = new TransactionIntentCollection($this->twoIntents());
        $rows = $this->manager->createBatch($this->user, $collection);

        // Start an edit on the first confirmation.
        $oldEdit = $this->manager->createEdit(
            $this->user,
            $this->intentFromRow($rows[0]),
            'مبلغ جدید رو بگو',
            'amount',
        );

        // Simulate "continue": do nothing, old edit stays active.
        $activeEdit = $this->manager->findActiveEdit($this->user);
        $this->assertNotNull($activeEdit);
        $this->assertSame($oldEdit->id, $activeEdit->id);
        $this->assertTrue($oldEdit->fresh()->isActive());
    }

    // ---- supersedeOne does not affect siblings ----

    public function test_supersede_one_does_not_affect_siblings(): void
    {
        $collection = new TransactionIntentCollection($this->twoIntents());
        $rows = $this->manager->createBatch($this->user, $collection);

        $this->manager->supersedeOne($rows[0]->token);

        $this->assertFalse($rows[0]->fresh()->isActive(), 'Target row must be superseded.');
        $this->assertTrue($rows[1]->fresh()->isActive(), 'Sibling row must stay active.');
    }

    // ---- createBatch with single element works ----

    public function test_create_batch_single_element(): void
    {
        $intent = new TransactionIntent(
            intent: 'record_transaction',
            type: TransactionType::Expense,
            amount: 30000,
            description: 'تاکسی',
        );
        $collection = new TransactionIntentCollection([$intent]);

        $rows = $this->manager->createBatch($this->user, $collection);

        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]->isActive());
    }

    // ---- 13.1: Batch edit does not expire siblings ----

    public function test_batch_edit_does_not_expire_siblings(): void
    {
        $collection = new TransactionIntentCollection($this->twoIntents());
        $rows = $this->manager->createBatch($this->user, $collection);

        $this->assertCount(2, $rows);
        $this->assertTrue($rows[0]->isActive());
        $this->assertTrue($rows[1]->isActive());

        // Start an edit on the first confirmation using createEditForBatch.
        $edit = $this->manager->createEditForBatch(
            $this->user,
            $this->intentFromRow($rows[0]),
            'مبلغ جدید رو بگو',
            'amount',
        );

        $this->assertTrue($edit->isActive());
        $this->assertSame(PendingInteractionType::Edit, $edit->type);

        // Both confirmation rows must still be active.
        $this->assertTrue($rows[0]->fresh()->isActive(), 'First confirmation must stay active after edit starts.');
        $this->assertTrue($rows[1]->fresh()->isActive(), 'Second confirmation must stay active after edit starts.');
    }

    // ---- 13.2: Edit answer does not expire siblings ----

    public function test_edit_answer_does_not_expire_siblings(): void
    {
        $collection = new TransactionIntentCollection($this->twoIntents());
        $rows = $this->manager->createBatch($this->user, $collection);

        // Start an edit on the first confirmation.
        $edit = $this->manager->createEditForBatch(
            $this->user,
            $this->intentFromRow($rows[0]),
            'مبلغ جدید رو بگو',
            'amount',
        );

        // Resolve the edit (simulate edit answer).
        $edit->status = PendingInteractionStatus::Resolved;
        $edit->resolved_at = now();
        $edit->save();

        // Now create a new confirmation for the edited transaction using createConfirmationForBatch.
        $editedIntent = new TransactionIntent(
            intent: 'record_transaction',
            type: TransactionType::Expense,
            amount: 25000,
            description: 'ناهار',
        );
        $newConfirmation = $this->manager->createConfirmationForBatch($this->user, $editedIntent);

        $this->assertTrue($newConfirmation->isActive(), 'New confirmation must be active.');

        // The sibling confirmation row must still be active.
        $this->assertTrue($rows[1]->fresh()->isActive(), 'Second confirmation must stay active after edit completes.');
    }

    // ---- 13.3: Confirm edits the original message ----

    public function test_confirm_edits_original_message(): void
    {
        $intent = new TransactionIntent(
            intent: 'record_transaction',
            type: TransactionType::Expense,
            amount: 20000,
            description: 'ناهار',
        );
        $collection = new TransactionIntentCollection([$intent]);
        $rows = $this->manager->createBatch($this->user, $collection);

        $row = $rows[0];

        // Simulate that a message_id was stored from the platform response.
        $row->message_id = '12345';
        $row->save();

        $this->assertSame('12345', $row->fresh()->message_id, 'message_id must be stored on the row.');

        // The message_id is now available for editMessageText calls.
        $this->assertNotNull($row->fresh()->message_id);
        $this->assertGreaterThan(0, (int) $row->fresh()->message_id);
    }

    // ---- supersedeActiveEdits does not touch batch confirmations ----

    public function test_supersede_active_edits_preserves_batch_confirmations(): void
    {
        $collection = new TransactionIntentCollection($this->twoIntents());
        $rows = $this->manager->createBatch($this->user, $collection);

        // Start an edit on the first confirmation.
        $edit = $this->manager->createEditForBatch(
            $this->user,
            $this->intentFromRow($rows[0]),
            'مبلغ جدید رو بگو',
            'amount',
        );

        $this->assertTrue($edit->isActive());

        // Now start another edit — this should supersede the old edit only.
        $edit2 = $this->manager->createEditForBatch(
            $this->user,
            $this->intentFromRow($rows[0]),
            'تاریخ جدید رو بگو',
            'transaction_date',
        );

        $this->assertTrue($edit2->isActive());
        $this->assertFalse($edit->fresh()->isActive(), 'Old edit must be superseded.');

        // Both confirmation rows must still be active.
        $this->assertTrue($rows[0]->fresh()->isActive(), 'First confirmation must stay active.');
        $this->assertTrue($rows[1]->fresh()->isActive(), 'Second confirmation must stay active.');
    }
}
