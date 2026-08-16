<?php

namespace Tests\Feature;

use App\Actions\ConfirmTransaction;
use App\Actions\HandleIncomingMessage;
use App\Domain\AI\Contracts\MultimodalAI;
use App\Domain\AI\IntentValidator;
use App\Domain\Messaging\CallbackPayload;
use App\Domain\Messaging\CallbackQuery;
use App\Domain\Messaging\Contracts\MessagingPlatform;
use App\Domain\Messaging\IncomingMessage;
use App\Domain\Messaging\InlineKeyboard;
use App\Domain\Messaging\MediaRef;
use App\Domain\Messaging\OutboundMessage;
use App\Domain\Messaging\ReplyKeyboard;
use App\DTOs\AIResponse;
use App\DTOs\DispatchResult;
use App\Enums\DispatchType;
use App\Enums\PendingInteractionStatus;
use App\Enums\PendingInteractionType;
use App\Enums\Platform;
use App\Models\PendingInteraction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Structured edit flow (spec: transaction-confirmation "Edit re-enters the
 * flow"): edit tap → field-picker inline keyboard → field tap → value answer →
 * only that field patched → confirmation re-presented → confirm persists.
 *
 * The AI provider is mocked; a fake platform captures outbound messages so the
 * keyboards themselves can be asserted.
 */
class TransactionEditFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private FakeEditPlatform $platform;

    private MultimodalAI|MockInterface $ai;

    private HandleIncomingMessage $handler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->platform = new FakeEditPlatform;

        $this->ai = Mockery::mock(MultimodalAI::class);
        $this->app->instance(MultimodalAI::class, $this->ai);

        // Every new message is dispatch-classified before the transaction
        // path; route everything to `transaction` by default (Mockery allows
        // zero invocations, so callback-only tests are unaffected).
        $this->ai->shouldReceive('classifyDispatch')
            ->andReturn($this->dispatchResponse(DispatchType::Transaction));

        $this->handler = $this->app->make(HandleIncomingMessage::class);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // ---- CallbackPayload: field segment ----------------------------------------

    public function test_callback_payload_round_trips_with_field_segment(): void
    {
        $payload = CallbackPayload::transaction(CallbackPayload::ACTION_EDIT_FIELD, 'tok-1', 'amount');

        $this->assertSame('tx|edit_field|tok-1|amount', $payload->encode());

        $parsed = CallbackPayload::parse('tx|edit_field|tok-1|amount');
        $this->assertNotNull($parsed);
        $this->assertSame('tx', $parsed->domain);
        $this->assertSame('edit_field', $parsed->action);
        $this->assertSame('tok-1', $parsed->token);
        $this->assertSame('amount', $parsed->field);

        // Three-segment payloads still parse with a null field.
        $three = CallbackPayload::parse('tx|confirm|tok-1');
        $this->assertNotNull($three);
        $this->assertNull($three->field);

        // Malformed shapes are rejected.
        $this->assertNull(CallbackPayload::parse('tx|edit_field|tok-1|'));
        $this->assertNull(CallbackPayload::parse('tx|edit_field|tok-1|amount|extra'));
    }

    // ---- Edit tap → field picker ------------------------------------------------

    public function test_edit_tap_presents_field_picker_keyboard(): void
    {
        $pending = $this->createConfirmationPending();

        ($this->handler)($this->platform, $this->user, $this->callbackMessage($pending->token, 'edit'));

        $sent = $this->platform->lastSend();
        $this->assertNotNull($sent);
        $this->assertStringContainsString('کدوم بخش', $sent['text']);

        $keyboard = $sent['keyboard'];
        $this->assertInstanceOf(InlineKeyboard::class, $keyboard);

        $buttons = $this->callbackButtons($keyboard);
        $this->assertContains('tx|edit_field|'.$pending->token.'|amount', $buttons);
        $this->assertContains('tx|edit_field|'.$pending->token.'|transaction_date', $buttons);
        $this->assertContains('tx|edit_field|'.$pending->token.'|counterparty', $buttons);
        $this->assertContains('tx|edit_field|'.$pending->token.'|transaction_type', $buttons);
        $this->assertContains('tx|edit_field|'.$pending->token.'|description', $buttons);
        $this->assertContains('tx|cancel|'.$pending->token, $buttons);
    }

    public function test_category_button_appears_in_edit_keyboard(): void
    {
        $pending = $this->createConfirmationPending();

        ($this->handler)($this->platform, $this->user, $this->callbackMessage($pending->token, 'edit'));

        $sent = $this->platform->lastSend();
        $keyboard = $sent['keyboard'];
        $this->assertInstanceOf(InlineKeyboard::class, $keyboard);

        $buttons = $this->callbackButtons($keyboard);
        $this->assertContains('tx|edit_field|'.$pending->token.'|category', $buttons);
    }

    public function test_category_field_tap_supersedes_confirmation_with_edit_pending(): void
    {
        $pending = $this->createConfirmationPending();

        ($this->handler)($this->platform, $this->user, $this->callbackMessage($pending->token, 'edit_field', 'category'));

        $this->assertSame(PendingInteractionStatus::Superseded->value, $pending->refresh()->status->value);

        $edit = $this->activePending(type: PendingInteractionType::Edit);
        $this->assertNotNull($edit);
        $this->assertSame('category', $edit->pending_field);
    }

    public function test_categoty_answer_resolves_and_patches(): void
    {
        $this->seed(\Database\Seeders\CategorySeeder::class);

        $reference = $this->createEditPending('category', $this->intentData());

        $this->ai->shouldReceive('analyzeTransaction')->once()->andReturn($this->aiResponse([
            'transaction_type' => 'expense',
            'amount' => 100000,
            'category' => 'food',
        ]));

        ($this->handler)($this->platform, $this->user, $this->textMessage('خوراک'));

        $this->assertSame(PendingInteractionStatus::Resolved->value, $reference->refresh()->status->value);

        $sent = $this->platform->lastSend();
        $this->assertNotNull($sent);
        $this->assertNotEmpty($sent['text']);
    }

    // ---- Field tap → edit pending -----------------------------------------------

    public function test_field_tap_supersedes_confirmation_with_edit_pending(): void
    {
        $pending = $this->createConfirmationPending();

        ($this->handler)($this->platform, $this->user, $this->callbackMessage($pending->token, 'edit_field', 'amount'));

        // The confirmation is superseded; exactly one active edit remains.
        $this->assertSame(PendingInteractionStatus::Superseded->value, $pending->refresh()->status->value);

        $edit = $this->activePending();
        $this->assertNotNull($edit);
        $this->assertSame(PendingInteractionType::Edit->value, $edit->type->value);
        $this->assertSame('amount', $edit->pending_field);
        $this->assertSame(300000, $edit->partial_intent['amount']);
        $this->assertSame('تاکسی', $edit->partial_intent['description']);

        // The bot asked for the new amount.
        $this->assertStringContainsString('مبلغ جدید', $this->platform->lastSend()['text']);
    }

    public function test_field_tap_with_unknown_field_is_ignored(): void
    {
        $pending = $this->createConfirmationPending();

        ($this->handler)($this->platform, $this->user, $this->callbackMessage($pending->token, 'edit_field', 'currency'));

        // Nothing changed: the confirmation is still the active interaction.
        $this->assertTrue($pending->refresh()->isActive());
        $this->assertNull($this->activePending(type: PendingInteractionType::Edit));
    }

    // ---- Answer → patch only the target field -----------------------------------

    public function test_answer_patches_only_the_target_field(): void
    {
        $reference = $this->createEditPending('amount', $this->intentData());

        // The model returns the new amount but also drifts on description —
        // the drift must be discarded; only `amount` is trusted.
        $this->ai->shouldReceive('analyzeTransaction')->once()->andReturn($this->aiResponse([
            'transaction_type' => 'expense',
            'amount' => 500000,
            'description' => 'مدل اشتباه کرده',
        ]));

        ($this->handler)($this->platform, $this->user, $this->textMessage('۵۰۰ هزار تومن'));

        $this->assertSame(PendingInteractionStatus::Resolved->value, $reference->refresh()->status->value);

        $confirmation = $this->activePending();
        $this->assertNotNull($confirmation);
        $this->assertSame(PendingInteractionType::Confirmation->value, $confirmation->type->value);
        $this->assertSame(500000, $confirmation->partial_intent['amount']);
        $this->assertSame('تاکسی', $confirmation->partial_intent['description']);
        $this->assertSame('expense', $confirmation->partial_intent['transaction_type']);
    }

    public function test_counterparty_answer_carries_the_counterparty_object(): void
    {
        $reference = $this->createEditPending('counterparty', $this->intentData([
            'transaction_type' => 'loan_given',
            'amount' => 500000,
            'counterparty' => ['name' => 'علی', 'confidence' => 0.9, 'inferred' => false],
        ]));

        $this->ai->shouldReceive('analyzeTransaction')->once()->andReturn($this->aiResponse([
            'transaction_type' => 'loan_given',
            'amount' => 500000,
            'counterparty' => ['name' => 'رضا', 'confidence' => 0.95, 'inferred' => false],
        ]));

        ($this->handler)($this->platform, $this->user, $this->textMessage('به رضا'));

        $confirmation = $this->activePending();
        $this->assertNotNull($confirmation);
        $this->assertSame('رضا', $confirmation->partial_intent['counterparty']['name']);
        // The reference amount survived untouched.
        $this->assertSame(500000, $confirmation->partial_intent['amount']);
    }

    public function test_unusable_answer_reasks_for_the_same_field(): void
    {
        $edit = $this->createEditPending('amount', $this->intentData());

        // The model could not extract an amount from the answer.
        $this->ai->shouldReceive('analyzeTransaction')->once()->andReturn($this->aiResponse([
            'transaction_type' => 'expense',
            'amount' => null,
        ]));

        ($this->handler)($this->platform, $this->user, $this->textMessage('هیچی'));

        // No confirmation yet — a fresh edit pending waits for the amount.
        $this->assertNull($this->activePending(type: PendingInteractionType::Confirmation));
        $retry = $this->activePending(type: PendingInteractionType::Edit);
        $this->assertNotNull($retry);
        $this->assertSame('amount', $retry->pending_field);
        $this->assertNotSame($edit->id, $retry->id);
        $this->assertStringContainsString('دوباره بگو', $this->platform->lastSend()['text']);
    }

    public function test_unknown_type_answer_is_treated_as_unusable(): void
    {
        $this->createEditPending('transaction_type', $this->intentData());

        $this->ai->shouldReceive('analyzeTransaction')->once()->andReturn($this->aiResponse([
            'transaction_type' => 'unknown',
            'amount' => 300000,
        ]));

        ($this->handler)($this->platform, $this->user, $this->textMessage('نمی‌دونم'));

        $this->assertNull($this->activePending(type: PendingInteractionType::Confirmation));
        $this->assertNotNull($this->activePending(type: PendingInteractionType::Edit));
    }

    // ---- Multiple edits, then explicit confirm ----------------------------------

    public function test_multiple_edits_then_confirm_persists_the_final_intent(): void
    {
        // Edit 1: amount 300000 → 500000.
        $this->createEditPending('amount', $this->intentData());

        $this->ai->shouldReceive('analyzeTransaction')->once()->andReturn($this->aiResponse([
            'transaction_type' => 'expense',
            'amount' => 500000,
        ]));

        ($this->handler)($this->platform, $this->user, $this->textMessage('۵۰۰ هزار تومن'));

        $confirmation = $this->activePending(type: PendingInteractionType::Confirmation);
        $this->assertNotNull($confirmation);

        // Edit 2: tap edit on the fresh confirmation, this time the description.
        ($this->handler)($this->platform, $this->user, $this->callbackMessage($confirmation->token, 'edit_field', 'description'));

        $this->ai->shouldReceive('analyzeTransaction')->once()->andReturn($this->aiResponse([
            'transaction_type' => 'expense',
            'amount' => 999999, // drift again — must be discarded
            'description' => 'اسنپ',
        ]));

        ($this->handler)($this->platform, $this->user, $this->textMessage('اسنپ'));

        $final = $this->activePending(type: PendingInteractionType::Confirmation);
        $this->assertNotNull($final);
        $this->assertSame(500000, $final->partial_intent['amount']);
        $this->assertSame('اسنپ', $final->partial_intent['description']);

        // Nothing persisted until the explicit confirm tap.
        $this->assertDatabaseCount('transactions', 0);

        $result = $this->app->make(ConfirmTransaction::class)->confirm($final, $this->user);
        $this->assertTrue($result->confirmed);

        $this->assertDatabaseHas('transactions', [
            'id' => $result->transaction->id,
            'amount' => 500000,
            'description' => 'اسنپ',
        ]);
    }

    // ---- Stale state ------------------------------------------------------------

    public function test_field_tap_against_a_superseded_confirmation_reports_expired(): void
    {
        $pending = $this->createConfirmationPending();

        // First field tap supersedes the confirmation with an edit pending…
        ($this->handler)($this->platform, $this->user, $this->callbackMessage($pending->token, 'edit_field', 'amount'));

        // …so a second tap on the same (now stale) field button is rejected.
        $this->platform->sends = [];
        ($this->handler)($this->platform, $this->user, $this->callbackMessage($pending->token, 'edit_field', 'description'));

        $this->assertStringContainsString('منقضی', $this->platform->lastSend()['text']);
        // The active edit pending was untouched.
        $edit = $this->activePending(type: PendingInteractionType::Edit);
        $this->assertNotNull($edit);
        $this->assertSame('amount', $edit->pending_field);
    }

    // ---- helpers ----------------------------------------------------------------

    /**
     * Flatten an inline keyboard into its callback_data strings.
     *
     * @return list<string>
     */
    private function callbackButtons(InlineKeyboard $keyboard): array
    {
        $buttons = [];
        foreach ($keyboard->rows as $row) {
            foreach ($row as $button) {
                if ($button->callbackData !== null) {
                    $buttons[] = $button->callbackData;
                }
            }
        }

        return $buttons;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function intentData(array $overrides = []): array
    {
        return array_merge([
            'intent' => 'record_transaction',
            'transaction_type' => 'expense',
            'amount' => 300000,
            'currency' => 'IRR',
            'counterparty' => null,
            'transaction_date' => '2026-08-14',
            'due_date' => null,
            'description' => 'تاکسی',
            'confidence' => 0.95,
            'requires_confirmation' => false,
            'missing_information' => [],
            'evidence' => [],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $intentData
     */
    private function createConfirmationPending(array $intentData = []): PendingInteraction
    {
        /** @var PendingInteraction $pending */
        $pending = PendingInteraction::factory()
            ->for($this->user)
            ->active()
            ->confirmation()
            ->create([
                'partial_intent' => $this->intentData($intentData),
            ]);

        return $pending;
    }

    /**
     * @param  array<string, mixed>  $intentData
     */
    private function createEditPending(string $field, array $intentData = []): PendingInteraction
    {
        /** @var PendingInteraction $pending */
        $pending = PendingInteraction::factory()
            ->for($this->user)
            ->active()
            ->edit()
            ->create([
                'partial_intent' => $this->intentData($intentData),
                'pending_field' => $field,
            ]);

        return $pending;
    }

    private function activePending(?PendingInteractionType $type = null): ?PendingInteraction
    {
        /** @var PendingInteraction|null $pending */
        $pending = PendingInteraction::query()
            ->where('user_id', $this->user->id)
            ->where('status', PendingInteractionStatus::Active->value)
            ->when($type !== null, fn ($q) => $q->where('type', $type->value))
            ->orderByDesc('id')
            ->first();

        return $pending;
    }

    private function callbackMessage(string $token, string $action, ?string $field = null): IncomingMessage
    {
        return new IncomingMessage(
            platform: Platform::Telegram,
            externalUserId: 'tg-edit-1',
            chatId: 'chat-edit-1',
            messageId: 2001,
            callbackQuery: new CallbackQuery(
                id: 'cb-'.uniqid(),
                data: CallbackPayload::transaction($action, $token, $field)->encode(),
                chatId: 'chat-edit-1',
                messageId: 2001,
            ),
        );
    }

    private function textMessage(string $text): IncomingMessage
    {
        return new IncomingMessage(
            platform: Platform::Telegram,
            externalUserId: 'tg-edit-1',
            chatId: 'chat-edit-1',
            messageId: 3001,
            text: $text,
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
        $data = $this->intentData($overrides);

        $intent = $this->app->make(IntentValidator::class)->validate($data);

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

/**
 * Captures outbound sends so keyboards and texts can be asserted.
 */
class FakeEditPlatform implements MessagingPlatform
{
    /** @var list<array{text: string, keyboard: ReplyKeyboard|InlineKeyboard|null}> */
    public array $sends = [];

    public function platform(): Platform
    {
        return Platform::Telegram;
    }

    public function verifyWebhook(Request $request): bool
    {
        return true;
    }

    public function parseUpdate(array $payload): ?IncomingMessage
    {
        return null;
    }

    public function downloadMedia(MediaRef $media): string
    {
        return '';
    }

    public function sendText(string $chatId, string $text, ReplyKeyboard|InlineKeyboard|null $keyboard = null): array
    {
        $this->sends[] = ['text' => $text, 'keyboard' => $keyboard];

        return [];
    }

    public function sendMessage(OutboundMessage $message): array
    {
        return [];
    }

    public function answerCallback(string $callbackId, ?string $text = null): array
    {
        return [];
    }

    public function setWebhook(string $url, ?string $secret = null): array
    {
        return [];
    }

    public function deleteWebhook(): array
    {
        return [];
    }

    public function getWebhookInfo(): array
    {
        return [];
    }

    public function getMe(): array
    {
        return [];
    }

    /**
     * @return array{text: string, keyboard: ReplyKeyboard|InlineKeyboard|null}|null
     */
    public function lastSend(): ?array
    {
        return $this->sends[count($this->sends) - 1] ?? null;
    }
}
