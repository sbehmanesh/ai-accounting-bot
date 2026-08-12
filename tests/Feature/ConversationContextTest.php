<?php

namespace Tests\Feature;

use App\Domain\Messaging\IncomingMessage;
use App\DTOs\Counterparty;
use App\DTOs\TransactionIntent;
use App\Enums\PendingInteractionStatus;
use App\Enums\PendingInteractionType;
use App\Enums\Platform;
use App\Enums\TransactionType;
use App\Models\PendingInteraction;
use App\Models\User;
use App\Services\Conversation\ConversationStore;
use App\Services\Conversation\PendingInteractionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Conversation context & pending interactions (spec: conversation-context;
 * tasks 10.4).
 *
 * Verifies the lifecycle of pending interactions: creating a clarification,
 * associating it with a user, finding it on the next message, resolving it,
 * and expiring stale state.
 */
class ConversationContextTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private PendingInteractionManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->manager = $this->app->make(PendingInteractionManager::class);
    }

    // ---- Pending interaction lifecycle -----------------------------------------

    public function test_creates_clarification_pending_interaction(): void
    {
        $partial = $this->partialIntent(['counterparty' => ['name' => 'علی']]);

        $pending = $this->manager->createClarification(
            $this->user,
            $partial,
            'کی پس میده؟',
            'due_date',
        );

        $this->assertDatabaseHas('pending_interactions', [
            'id' => $pending->id,
            'user_id' => $this->user->id,
            'type' => PendingInteractionType::Clarification->value,
            'status' => PendingInteractionStatus::Active->value,
            'pending_field' => 'due_date',
        ]);
        $this->assertNotNull($pending->token);
        $this->assertTrue($pending->expires_at->isFuture());
        $this->assertSame('کی پس میده؟', $pending->question);
    }

    public function test_creates_confirmation_pending_interaction(): void
    {
        $intent = $this->fullIntent();

        $pending = $this->manager->createConfirmation($this->user, $intent);

        $this->assertDatabaseHas('pending_interactions', [
            'id' => $pending->id,
            'type' => PendingInteractionType::Confirmation->value,
            'status' => PendingInteractionStatus::Active->value,
        ]);
        $this->assertNotNull($pending->token);
    }

    public function test_finds_active_pending_interaction(): void
    {
        $this->manager->createClarification($this->user, $this->partialIntent(), 'کی پس میده؟');

        $found = $this->manager->findActive($this->user);

        $this->assertNotNull($found);
        $this->assertSame(PendingInteractionType::Clarification->value, $found->type->value);
        $this->assertTrue($found->isActive());
    }

    public function test_returns_null_when_no_active_pending(): void
    {
        $this->assertNull($this->manager->findActive($this->user));
    }

    public function test_mark_resolved_clears_active_state(): void
    {
        $pending = $this->manager->createClarification($this->user, $this->partialIntent(), 'کی پس میده؟');

        $this->manager->markResolved($pending);

        $this->assertNull($this->manager->findActive($this->user));
        $this->assertSame(PendingInteractionStatus::Resolved->value, $pending->refresh()->status->value);
    }

    public function test_mark_cancelled_clears_state(): void
    {
        $pending = $this->manager->createClarification($this->user, $this->partialIntent(), 'کی؟');

        $this->manager->markCancelled($pending);

        $this->assertNull($this->manager->findActive($this->user));
        $this->assertSame(PendingInteractionStatus::Cancelled->value, $pending->refresh()->status->value);
    }

    public function test_new_pending_supersedes_previous_active_one(): void
    {
        $this->manager->createClarification($this->user, $this->partialIntent(), 'کی پس میده؟');
        $second = $this->manager->createClarification($this->user, $this->partialIntent(), 'چقدر؟');

        $found = $this->manager->findActive($this->user);

        $this->assertNotNull($found);
        $this->assertSame($second->id, $found->id);
        // Only one active at a time.
        $this->assertEquals(1, PendingInteraction::query()->where('status', PendingInteractionStatus::Active->value)->count());
    }

    public function test_expired_pending_is_ignored(): void
    {
        // Create an expired pending interaction directly.
        PendingInteraction::factory()
            ->for($this->user)
            ->expired()
            ->create(['type' => PendingInteractionType::Clarification]);

        $found = $this->manager->findActive($this->user);

        // Should be null because the interaction is expired.
        $this->assertNull($found);
    }

    public function test_expired_pending_gets_marked_expired_on_find(): void
    {
        $pending = PendingInteraction::factory()
            ->for($this->user)
            ->expired()
            ->create(['type' => PendingInteractionType::Clarification]);

        // Trigger the expire-stale check.
        $this->manager->findActive($this->user);

        $pending->refresh();
        $this->assertSame(PendingInteractionStatus::Expired->value, $pending->status->value);
    }

    // ---- Multi-message flow: follow-up resolves pending context -----------------

    public function test_follow_up_resolves_against_pending_interaction(): void
    {
        // Simulate: user said "۵۰۰ هزار تومن به علی قرض دادم"
        // System asked "کی پس میده؟" (missing due_date)
        // Store a partial intent with the clarification
        $partial = $this->partialIntent([
            'transaction_type' => 'loan_given',
            'amount' => 500000,
            'counterparty' => ['name' => 'علی', 'confidence' => 0.9, 'inferred' => false],
            'due_date' => null,
            'missing_information' => ['due_date'],
        ]);

        $this->manager->createClarification($this->user, $partial, 'کی پس میده؟', 'due_date');

        // The next message "هفته بعد" should find the active pending interaction
        $found = $this->manager->findActive($this->user);

        $this->assertNotNull($found);
        $this->assertSame(PendingInteractionType::Clarification->value, $found->type->value);
        $this->assertSame('کی پس میده؟', $found->question);
        $this->assertSame('due_date', $found->pending_field);

        // Verify the partial intent is stored correctly
        $stored = $found->partial_intent;
        $this->assertIsArray($stored);
        $this->assertSame('loan_given', $stored['transaction_type']);
        $this->assertSame(500000, $stored['amount']);
        $this->assertSame('علی', $stored['counterparty']['name']);
    }

    // ---- ConversationStore: history --------------------------------------------

    public function test_conversation_store_records_user_turn(): void
    {
        $store = $this->app->make(ConversationStore::class);
        $message = $this->makeIncomingMessage('۵۰۰ هزار تومن به علی قرض دادم');

        $msg = $store->recordUserMessage($this->user, $message);

        $this->assertDatabaseHas('conversation_messages', [
            'id' => $msg->id,
            'user_id' => $this->user->id,
            'role' => 'user',
            'text_summary' => '۵۰۰ هزار تومن به علی قرض دادم',
        ]);
    }

    public function test_conversation_store_records_assistant_turn(): void
    {
        $store = $this->app->make(ConversationStore::class);

        $msg = $store->recordAssistant($this->user, 'تأیید شد');

        $this->assertDatabaseHas('conversation_messages', [
            'id' => $msg->id,
            'user_id' => $this->user->id,
            'role' => 'assistant',
            'text_summary' => 'تأیید شد',
        ]);
    }

    public function test_conversation_store_returns_recent_context(): void
    {
        $store = $this->app->make(ConversationStore::class);

        $store->recordAssistant($this->user, 'سلام! چطور میتونم کمک کنم؟');
        $store->recordUserMessage($this->user, $this->makeIncomingMessage('۵۰۰ به علی قرض دادم'));
        $store->recordAssistant($this->user, 'کی پس میده؟');

        $context = $store->recentContext($this->user, 6);

        $this->assertNotNull($context);
        $this->assertStringContainsString('کاربر', $context);
        $this->assertStringContainsString('دستیار', $context);
        $this->assertStringContainsString('۵۰۰ به علی قرض دادم', $context);
    }

    public function test_conversation_store_returns_null_when_empty(): void
    {
        $store = $this->app->make(ConversationStore::class);

        $this->assertNull($store->recentContext($this->user));
    }

    // ---- helpers ---------------------------------------------------------------

    /**
     * Create a partial intent (missing fields), as would be stored after a
     * first extraction that triggered a clarification.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function partialIntent(array $overrides = []): TransactionIntent
    {
        $defaults = [
            'intent' => 'record_transaction',
            'transaction_type' => 'loan_given',
            'amount' => 500000,
            'counterparty' => ['name' => 'علی', 'confidence' => 0.9, 'inferred' => false],
            'missing_information' => ['due_date'],
            'requires_confirmation' => true,
        ];

        $data = array_merge($defaults, $overrides);

        return new TransactionIntent(
            intent: $data['intent'],
            type: TransactionType::tryFrom($data['transaction_type']) ?? TransactionType::Unknown,
            amount: $data['amount'],
            counterparty: isset($data['counterparty']) ? new Counterparty(
                name: $data['counterparty']['name'],
                confidence: $data['counterparty']['confidence'] ?? 0.7,
                inferred: $data['counterparty']['inferred'] ?? true,
            ) : null,
            missingInformation: $data['missing_information'],
            requiresConfirmation: $data['requires_confirmation'],
        );
    }

    /**
     * A complete intent suitable for confirmation.
     */
    private function fullIntent(): TransactionIntent
    {
        return new TransactionIntent(
            intent: 'record_transaction',
            type: TransactionType::Expense,
            amount: 300000,
            counterparty: null,
            missingInformation: [],
            requiresConfirmation: false,
        );
    }

    /**
     * Build a minimal IncomingMessage-like object for ConversationStore tests.
     */
    private function makeIncomingMessage(string $text): IncomingMessage
    {
        return new IncomingMessage(
            platform: Platform::Telegram,
            externalUserId: 'tg-123',
            chatId: 'chat-1',
            messageId: 100,
            text: $text,
            username: null,
            displayName: null,
        );
    }
}
