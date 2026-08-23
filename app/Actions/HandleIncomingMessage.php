<?php

namespace App\Actions;

use App\Domain\AI\Contracts\MultimodalAI;
use App\Domain\AI\IntentExtractionException;
use App\Domain\AI\IntentValidator;
use App\Domain\Messaging\CallbackPayload;
use App\Domain\Messaging\Contracts\MessagingPlatform;
use App\Domain\Messaging\Contracts\PlatformException;
use App\Domain\Messaging\IncomingMessage;
use App\Domain\Messaging\InlineKeyboard;
use App\Domain\Messaging\KeyboardButton;
use App\Domain\Messaging\ReplyKeyboard;
use App\DTOs\AIResponse;
use App\DTOs\DispatchResult;
use App\DTOs\ReportRequest;
use App\DTOs\TransactionIntent;
use App\DTOs\TransactionIntentCollection;
use App\Enums\PendingInteractionStatus;
use App\Enums\PendingInteractionType;
use App\Enums\ReportKind;
use App\Enums\TransactionType;
use App\Jobs\ProcessIncomingMessage;
use App\Models\Media;
use App\Models\MessagingAccount;
use App\Models\PendingInteraction;
use App\Models\User;
use App\Services\Ai\RequestBuilder;
use App\Services\Conversation\ConversationStore;
use App\Services\Conversation\PendingInteractionManager;
use App\Services\Finance\TransactionSummary;
use App\Services\Media\MediaDownloader;
use App\Services\JalaliDate;
use App\Services\Media\MediaValidationException;
use App\Services\Reports\ReportQuery;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * Orchestrates one normalized inbound message end-to-end (Decision 8; brief
 * §15/§17). Wired from {@see ProcessIncomingMessage} on the queue.
 *
 * Routing decides what a message becomes, in priority order:
 *  1. inline button tap → confirm / edit / cancel (§11)
 *  2. slash command or reply-keyboard tap → /start, /help, /balance, /link, /cancel (§11)
 *  3. AI dispatch classification of every new message (text OR voice) into
 *     transaction | report | other (spec: report-request-extraction)
 *     - report → supersede any active pending interaction, then extract →
 *       query → render (spec: report-generation)
 *     - other → fallback reply
 *  4. active clarification follow-up → resolve it (§10)
 *  5. otherwise → download media (§8) → MultimodalAI extraction (§9) → validate
 *     → clarify or present confirm/edit/cancel (§9, §11)
 *
 * The AI layer only ever proposes a validated intent; every persistence happens
 * here, in Laravel, after the user confirms (Decision 13).
 */
class HandleIncomingMessage
{
    public function __construct(
        private readonly ConversationStore $conversations,
        private readonly PendingInteractionManager $pendingManager,
        private readonly MultimodalAI $ai,
        private readonly RequestBuilder $requestBuilder,
        private readonly MediaDownloader $mediaDownloader,
        private readonly ReportQuery $reports,
        private readonly TransactionSummary $summary,
        private readonly ConfirmTransaction $confirmTransaction,
        private readonly IntentValidator $validator,
        private readonly JalaliDate $jalali,
        private readonly RecordAiRequest $recordAiRequest,
        private readonly GenerateLinkCode $generateLinkCode,
        private readonly RedeemLinkCode $redeemLinkCode,
    ) {}

    public function __invoke(MessagingPlatform $platform, User $user, IncomingMessage $message): void
   {
        // Track last interaction for nightly reminder (every message, callback, command).
        $user->update(['last_interaction_at' => now()]);

       Log::channel('messaging')->info('Received message for processing', [
            'user_id' => $user->id,
            'platform' => $message->platform->value,
            'is_callback' => $message->isCallback(),
            'has_media' => $message->hasMedia(),
            'command' => $message->command(),
        ]);

        if ($message->isCallback()) {
            $this->handleCallback($platform, $user, $message);

            return;
        }

        $command = $message->command() ?? $this->menuCommandFromText($message->text);
        if (in_array($command, ['start', 'help', 'balance', 'cancel', 'link', 'transactions', 'report'], true)) {
            $this->handleCommand($platform, $user, $message, $command);

            return;
        }

        $this->processNewMessage($platform, $user, $message);
    }

    // ---- callbacks (§11) --------------------------------------------------------

    protected function handleCallback(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        $query = $message->callbackQuery;
        $payload = CallbackPayload::parse($query?->data);

        // Always ack so the client stops its loading spinner.
        $this->answer($platform, $query?->id ?? '');

        if ($payload === null) {
            return;
        }

        if ($payload->domain === CallbackPayload::DOMAIN_REPORT) {
            $this->handleReportCallback($platform, $user, $message);
            return;
        }

        if ($payload->domain !== CallbackPayload::DOMAIN_TRANSACTION) {
            return;
        }

        // Edit-conflict resolution actions are handled separately — they don't
        // require the target token's row to be active.
        if ($payload->action === CallbackPayload::ACTION_EDIT_CONFLICT_CONTINUE) {
            // Just ack — the user stays in the old edit.
            return;
        }

        if ($payload->action === CallbackPayload::ACTION_EDIT_CONFLICT_ABANDON) {
            $this->onEditConflictAbandon($platform, $user, $message, $payload);

            return;
        }

        /** @var PendingInteraction|null $pending */
        $pending = PendingInteraction::query()->where('token', $payload->token)->first();

        if ($pending === null || $pending->user_id !== $user->id || ! $pending->isActive()) {
            $this->reply($platform, $user, $message->chatId, __('messages.confirmation.expired'));

            return;
        }

        Log::channel('messaging')->info('Transaction callback', [
            'user_id' => $user->id,
            'action' => $payload->action,
            'pending_interaction_id' => $pending->id,
        ]);

        match ($payload->action) {
            CallbackPayload::ACTION_CONFIRM => $this->onConfirm($platform, $user, $message, $pending),
            CallbackPayload::ACTION_CANCEL => $this->onCancel($platform, $user, $message, $pending),
            CallbackPayload::ACTION_EDIT => $this->onEdit($platform, $user, $message, $pending),
            CallbackPayload::ACTION_EDIT_FIELD => $this->onEditField($platform, $user, $message, $pending, (string) $payload->field),
            default => null,
        };
    }

    protected function onConfirm(MessagingPlatform $platform, User $user, IncomingMessage $message, PendingInteraction $pending): void
    {
        $result = $this->confirmTransaction->confirm($pending, $user);

        $key = $result->confirmed
            ? 'messages.confirmation.confirmed'
            : ($result->alreadyDone ? 'messages.confirmation.already_done' : ($result->messageKey ?? 'errors.generic'));

        $statusText = $result->confirmed
            ? __('messages.confirmation.confirmed_status')
            : ($result->alreadyDone ? '' : '');

        // Edit the original confirmation message to show the result.
        $this->editConfirmationMessage($platform, $message->chatId, $pending, $statusText);

        // Send a reply with the result text.
        $this->reply($platform, $user, $message->chatId, __($key));
    }

    protected function onCancel(MessagingPlatform $platform, User $user, IncomingMessage $message, PendingInteraction $pending): void
    {
        $this->pendingManager->markCancelled($pending);

        // Edit the original confirmation message to show the cancelled status.
        $this->editConfirmationMessage(
            $platform,
            $message->chatId,
            $pending,
            __('messages.confirmation.cancelled_status'),
        );

        $this->reply($platform, $user, $message->chatId, __('messages.confirmation.cancelled'));
    }

    /**
     * The fields offered for editing, keyed by the partial_intent key they
     * patch. The inline keyboard makes field selection deterministic — the
     * model is only ever asked for a value, never for "which field".
     */
    protected const EDITABLE_FIELDS = ['amount', 'transaction_date', 'counterparty', 'transaction_type', 'description', 'category'];

    /**
     * Edit tap → present an inline keyboard of editable fields (spec:
     * transaction-confirmation "Edit re-enters the flow"). The confirmation
     * stays active so its original confirm/cancel buttons keep working; each
     * field button resolves back to it by token.
     */
    protected function onEdit(MessagingPlatform $platform, User $user, IncomingMessage $message, PendingInteraction $pending): void
    {
        // Detect edit conflict: another confirmation's edit is already active.
        $activeEdit = $this->pendingManager->findActiveEdit($user);
        if ($activeEdit !== null && $activeEdit->token !== $pending->token) {
            $this->presentEditConflict($platform, $user, $message->chatId, $activeEdit, $pending);

            return;
        }

        // Same token already being edited — just ack, no duplicate edit row.
        if ($activeEdit !== null && $activeEdit->token === $pending->token) {
            return;
        }

        $keyboard = InlineKeyboard::make([
            [
                KeyboardButton::callback(__('messages.edit.field_amount'), CallbackPayload::transaction(CallbackPayload::ACTION_EDIT_FIELD, $pending->token, 'amount')->encode()),
                KeyboardButton::callback(__('messages.edit.field_transaction_date'), CallbackPayload::transaction(CallbackPayload::ACTION_EDIT_FIELD, $pending->token, 'transaction_date')->encode()),
            ],
            [
                KeyboardButton::callback(__('messages.edit.field_counterparty'), CallbackPayload::transaction(CallbackPayload::ACTION_EDIT_FIELD, $pending->token, 'counterparty')->encode()),
                KeyboardButton::callback(__('messages.edit.field_transaction_type'), CallbackPayload::transaction(CallbackPayload::ACTION_EDIT_FIELD, $pending->token, 'transaction_type')->encode()),
            ],
           [
               KeyboardButton::callback(__('messages.edit.field_description'), CallbackPayload::transaction(CallbackPayload::ACTION_EDIT_FIELD, $pending->token, 'description')->encode()),
               KeyboardButton::callback(__('messages.confirmation.cancel'), CallbackPayload::transaction(CallbackPayload::ACTION_CANCEL, $pending->token)->encode()),
           ],
            [
                KeyboardButton::callback(__('messages.edit.field_category'), CallbackPayload::transaction(CallbackPayload::ACTION_EDIT_FIELD, $pending->token, 'category')->encode()),
            ],
       ]);

       $this->reply($platform, $user, $message->chatId, __('messages.edit.prompt'), $keyboard);
    }

    /**
     * Field tap → supersede the confirmation with an edit pending that carries
     * the reference intent + the field being corrected, and ask for the new
     * value. The next message (text or voice) is captured as that field's
     * answer — never as a fresh transaction.
     */
    protected function onEditField(MessagingPlatform $platform, User $user, IncomingMessage $message, PendingInteraction $pending, string $field): void
    {
        if (! in_array($field, self::EDITABLE_FIELDS, true)) {
            return;
        }

        // Detect edit conflict: another confirmation's edit is already active.
        $activeEdit = $this->pendingManager->findActiveEdit($user);
        if ($activeEdit !== null && $activeEdit->token !== $pending->token) {
            $this->presentEditConflict($platform, $user, $message->chatId, $activeEdit, $pending);

            return;
        }

        // Same token already being edited — just ack.
        if ($activeEdit !== null && $activeEdit->token === $pending->token) {
            return;
        }

        $intent = $this->storedIntent($pending);
        if ($intent === null) {
            $this->pendingManager->markCancelled($pending);
            $this->reply($platform, $user, $message->chatId, __('errors.generic'));

            return;
        }

        $question = __('messages.edit.ask_'.$field);

        $this->pendingManager->createEditForBatch($user, $intent, $question, $field);
        $this->reply($platform, $user, $message->chatId, $question);
    }

    /**
     * Present the edit-conflict resolution keyboard when the user taps edit
     * on a confirmation while another confirmation's edit is already active.
     */
    protected function presentEditConflict(
        MessagingPlatform $platform,
        User $user,
        string $chatId,
        PendingInteraction $activeEdit,
        PendingInteraction $newTarget,
    ): void {
        $keyboard = InlineKeyboard::make([
            [
                KeyboardButton::callback(
                    __('messages.edit.conflict_continue'),
                    CallbackPayload::transaction(CallbackPayload::ACTION_EDIT_CONFLICT_CONTINUE, $activeEdit->token)->encode(),
                ),
            ],
            [
                KeyboardButton::callback(
                    __('messages.edit.conflict_abandon'),
                    CallbackPayload::transaction(CallbackPayload::ACTION_EDIT_CONFLICT_ABANDON, $newTarget->token, extra: $activeEdit->token)->encode(),
                ),
            ],
        ]);

        $this->reply($platform, $user, $chatId, __('messages.edit.conflict_body'), $keyboard);
    }

    /**
     * The user chose "abandon old edit, start new". Supersede the old edit
     * row and start the new edit on the target transaction.
     */
    protected function onEditConflictAbandon(
        MessagingPlatform $platform,
        User $user,
        IncomingMessage $message,
        CallbackPayload $payload,
    ): void {
        // Supersede the old edit (token is in the `extra` field).
        if ($payload->extra !== null) {
            $this->pendingManager->supersedeOne($payload->extra);
        }

        // Now start the new edit on the target transaction.
        /** @var PendingInteraction|null $target */
        $target = PendingInteraction::query()->where('token', $payload->token)->first();

        if ($target === null || $target->user_id !== $user->id || ! $target->isActive()) {
            $this->reply($platform, $user, $message->chatId, __('messages.confirmation.expired'));

            return;
        }

        $this->onEdit($platform, $user, $message, $target);
    }

    /**
     * Re-validate the stored partial_intent back into an intent, or null (with
     * a log) when the persisted copy no longer passes the gate.
     */
    protected function storedIntent(PendingInteraction $pending): ?TransactionIntent
    {
        if (! is_array($pending->partial_intent)) {
            return null;
        }

        try {
            return TransactionIntent::fromValidatedArray($pending->partial_intent, $this->validator);
        } catch (IntentExtractionException $e) {
            Log::channel('messaging')->warning('Stored intent failed re-validation', [
                'pending_interaction_id' => $pending->id,
                'kind' => $e->kind,
            ]);

            return null;
        }
    }

    // ---- commands / menus (§11) -------------------------------------------------

    protected function handleCommand(MessagingPlatform $platform, User $user, IncomingMessage $message, string $command): void
    {
        match ($command) {
            'start' => $this->onStart($platform, $user, $message),
            'transactions' => $this->onTransactions($platform, $user, $message),
            'report' => $this->onReportMenu($platform, $user, $message),
            'help' => $this->onHelp($platform, $user, $message),
            'balance' => $this->onBalance($platform, $user, $message),
            'cancel' => $this->onCancelCommand($platform, $user, $message),
            'link' => $this->onLink($platform, $user, $message),
            default => null,
        };
    }

    protected function onStart(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        $text = __('messages.start.welcome')."\n".__('messages.start.help_hint');
        $this->reply($platform, $user, $message->chatId, $text, $this->primaryKeyboard());
    }

    protected function onHelp(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        $this->reply($platform, $user, $message->chatId, __('messages.help.body'), $this->primaryKeyboard());
    }

    protected function onBalance(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        $this->reply($platform, $user, $message->chatId, $this->summary->forBalance($user));
    }

    protected function onCancelCommand(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        $pending = $this->pendingManager->findActive($user);
        $pending?->update([
            'status' => PendingInteractionStatus::Cancelled->value,
            'resolved_at' => now(),
        ]);

        $this->reply($platform, $user, $message->chatId, __('messages.confirmation.cancelled'));
    }

    protected function onLink(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        $account = $this->currentAccount($user, $message);
        $argument = $this->commandArgument($message->text);

        if ($argument !== null) {
            $result = $this->redeemLinkCode($account, $argument);
            $key = $result->invalid ? 'messages.identity.link_invalid'
                : ($result->alreadyLinked ? 'messages.identity.link_consumed'
                : 'messages.identity.link_consumed');
            $this->reply($platform, $user, $message->chatId, __($key));

            return;
        }

        $code = $this->generateLinkCode($user, $message->platform);
        $this->reply($platform, $user, $message->chatId, __('messages.identity.link_generated', [
            'code' => $code->code,
            'expires' => $code->expires_at->format('H:i'),
        ]));
    }

    // ---- new messages: extraction pipeline (§7.3, §8, §9, §10, §11) -------------

    protected function processNewMessage(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        // 1) Validate + download media before the model ever sees it (§8).
        $media = null;
        if ($message->hasMedia()) {
            try {
                $media = $this->mediaDownloader->download($platform, $user, $message->media[0]);
            } catch (MediaValidationException $e) {
                $this->conversations->recordUserMessage($user, $message, null);
                $this->reply($platform, $user, $message->chatId, __($e->messageKey));

                return;
            }
        }

        // 2) Record the user's turn (text summary + media reference, no raw audio).
        $this->conversations->recordUserMessage($user, $message, $media);

        // 2.5) If the user is in a report search/custom flow, route there first.
        $pending = $this->pendingManager->findActive($user);
        if ($pending !== null && $pending->type === PendingInteractionType::AwaitingReport->value) {
            $this->handleAwaitingReport($platform, $user, $message, $media, $pending);

            return;
        }

        // 3) Dispatch classification: every new message (text OR voice) is
        //    classified into transaction | report | other before any other
        //    routing (spec: report-request-extraction "Message dispatch
        //    classification"). A report supersedes any active pending
        //    interaction — the user has moved on to asking about their data.
        [$dispatchRequest] = $this->requestBuilder->build($message, $media, $this->conversations->recentContext($user));

        try {
            $dispatch = $this->ai->classifyDispatch($dispatchRequest);
        } catch (IntentExtractionException $e) {
            $this->recordFailure($e, 'dispatch', $user);
            $this->reply($platform, $user, $message->chatId, __($e->messageKey));

            return;
        }

        $this->recordAiRequest->record($dispatch, 'dispatch', success: true, user: $user);

        /** @var DispatchResult $result */
        $result = $dispatch->intent;

        if ($result->isReport()) {
            $pending = $this->pendingManager->findActive($user);
            $pending?->update([
                'status' => PendingInteractionStatus::Superseded->value,
                'resolved_at' => now(),
            ]);

            $this->handleReport($platform, $user, $message, $media);

            return;
        }

        if ($result->isOther()) {
            $this->reply($platform, $user, $message->chatId, __('messages.other.reply'));

            return;
        }

        // 4) Follow-up routing: an active pending interaction captures this
        //    answer (§10). A clarification completes a missing field; an edit
        //    patches one field of the reference transaction.
        $pending = $this->pendingManager->findActive($user);
        if ($pending !== null && $pending->type === PendingInteractionType::Clarification) {
            $this->handleFollowUp($platform, $user, $message, $pending, $media);

            return;
        }
        if ($pending !== null && $pending->type === PendingInteractionType::Edit) {
            $this->handleEditAnswer($platform, $user, $message, $pending, $media);

            return;
        }
        // A confirmation the user ignored: supersede before re-extracting.
        $pending?->update([
            'status' => PendingInteractionStatus::Superseded->value,
            'resolved_at' => now(),
        ]);

        // 5) Fresh extraction → clarify or confirm.
        $this->extractAndRoute($platform, $user, $message, $media);
    }

    /**
     * The user answered an active clarifying question: re-extract with the
     * partial intent + question as context, then route the result.
     */
    protected function handleFollowUp(MessagingPlatform $platform, User $user, IncomingMessage $message, PendingInteraction $pending, ?Media $media): void
    {
        [$request, $requestType] = $this->requestBuilder->build($message, $media, $this->followUpContext($pending));

        try {
            $response = $this->ai->analyzeTransaction($request);
        } catch (IntentExtractionException $e) {
            $this->recordFailure($e, $requestType, $user);
            $this->reply($platform, $user, $message->chatId, __($e->messageKey));

            return;
        }

        $this->recordAiRequest->record($response, $requestType, success: true, user: $user);
        $this->pendingManager->markResolved($pending);

        $collection = $response->intent;
        $this->routeCollection($platform, $user, $message->chatId, $collection);
    }

    /**
     * The user answered an active edit question: extract only the target
     * field's new value, patch it onto the reference intent, and re-present
     * the confirmation. Any model drift on the other fields is discarded —
     * only the field the user tapped is trusted (spec: transaction-
     * confirmation "Edit re-enters the flow", multiple edits allowed).
     */
    protected function handleEditAnswer(MessagingPlatform $platform, User $user, IncomingMessage $message, PendingInteraction $pending, ?Media $media): void
    {
        $field = (string) $pending->pending_field;
        $reference = $this->storedIntent($pending);
        if ($reference === null) {
            $this->pendingManager->markCancelled($pending);
            $this->reply($platform, $user, $message->chatId, __('errors.generic'));

            return;
        }

        [$request, $requestType] = $this->requestBuilder->build($message, $media, $this->editContext($reference, $field));

        try {
            $response = $this->ai->analyzeTransaction($request);
        } catch (IntentExtractionException $e) {
            $this->recordFailure($e, $requestType, $user);
            $this->reply($platform, $user, $message->chatId, __('messages.edit.retry'));

            return;
        }

        $this->recordAiRequest->record($response, $requestType, success: true, user: $user);

        $merged = $this->mergeField($reference, $response->intent->first(), $field);
        if ($merged === null) {
            // Nothing usable for the target field: keep waiting for it.
            $question = __('messages.edit.ask_'.$field);
            $this->pendingManager->createEdit($user, $reference, $question, $field);
            $this->reply($platform, $user, $message->chatId, __('messages.edit.retry')."\n".$question);

            return;
        }

        $this->pendingManager->markResolved($pending);
        $this->presentConfirmation($platform, $user, $message->chatId, $merged, isBatchEdit: true);
    }

    /**
     * Persian context telling the model the new message is ONLY the new value
     * for one field of a known transaction — every other field must be copied
     * verbatim from the reference summary.
     */
    protected function editContext(TransactionIntent $reference, string $field): string
   {
       $labels = [
           'amount' => 'مبلغ',
           'transaction_date' => 'تاریخ تراکنش',
           'counterparty' => 'طرف حساب',
           'transaction_type' => 'نوع تراکنش',
           'description' => 'توضیحات',
           'category' => 'دسته‌بندی',
       ];
       $label = $labels[$field] ?? $field;

        // Build explicit field-by-field list of the reference transaction
        // so the AI copies every non-target field verbatim.
        $fieldLines = [];
        foreach ($labels as $key => $persianLabel) {
            $value = $this->fieldValue($reference, $key);
            $marker = $key === $field ? ' ← اصلاح شود' : '';
            $fieldLines[] = "• {$persianLabel}: {$value}{$marker}";
        }
        $fieldList = implode("\n", $fieldLines);

        return 'پیام جدید کاربر فقط مقدار جدیدِ «'.$label.'» برای اصلاح یک تراکنش قبلی است.'."\n\n"
            .'مقادیر فعلی همهٔ فیلدهای تراکنش:'."\n"
            .$fieldList."\n\n"
            .'فقط مقدار جدید '.$label.' را از این پیام استخراج کن. '
            .'تمام فیلدهای دیگر را دقیقاً با همان مقادیر بالا کپی کن و هیچکدام را تغییر نده. '
            .'مخصوصاً دسته‌بندی، تاریخ تراکنش، و طرف حساب باید بدون تغییر باقی بمانند.';
   }

    /**
     * Render a single field of the reference intent as a Persian string for
     * the edit-context prompt.
     */
    protected function fieldValue(TransactionIntent $reference, string $field): string
    {
        return match ($field) {
            'amount' => $reference->amount !== null ? number_format($reference->amount) : '—',
            'transaction_date' => $reference->transactionDate !== null
                ? $this->jalali->formatJalali($reference->transactionDate)
                : '—',
            'counterparty' => $reference->counterparty?->name ?? '—',
            'transaction_type' => __($reference->type->persianKey()) ?: '—',
            'description' => $reference->description ?: '—',
            'category' => $this->categoryName($reference->categoryId) ?? '—',
            default => '—',
        };
    }

    /**
     * Look up a category name by ID for the edit-context prompt.
     */
    protected function categoryName(?int $categoryId): ?string
    {
        if ($categoryId === null) {
            return null;
        }

        return \App\Models\Category::find($categoryId)?->name;
    }

    /**
     * Patch one field from the extracted answer onto the reference intent and
     * re-validate the result through the authoritative gate. Returns null when
     * the answer carried no usable value (or fails re-validation) so the
     * caller re-asks instead of confirming a half-edited transaction.
     */
    protected function mergeField(TransactionIntent $reference, ?TransactionIntent $extracted, string $field): ?TransactionIntent
    {
        if ($extracted === null) {
            return null;
        }

        $value = match ($field) {
            'amount' => $extracted->amount,
            'transaction_date' => $extracted->transactionDate?->toDateString(),
            'counterparty' => $extracted->counterparty !== null ? [
                'name' => $extracted->counterparty->name,
                'confidence' => $extracted->counterparty->confidence,
                'inferred' => $extracted->counterparty->inferred,
            ] : null,
           'transaction_type' => $extracted->type !== TransactionType::Unknown ? $extracted->type->value : null,
            'description' => $extracted->description,
            'category' => $extracted->categoryId,
            default => null,
        };

        if ($value === null) {
            return null;
        }

        $data = $reference->toArray();
        $data[$field] = $value;
        // The corrected value was directly observed, and the merged intent
        // goes straight to confirmation — it must not carry ambiguity flags.
        $data['requires_confirmation'] = false;
        $data['missing_information'] = [];
        $data['evidence'][$field] = 'observed';

        try {
            return TransactionIntent::fromValidatedArray($data, $this->validator);
        } catch (IntentExtractionException $e) {
            Log::channel('messaging')->warning('Edited intent failed re-validation', [
                'field' => $field,
                'kind' => $e->kind,
            ]);

            return null;
        }
    }

    protected function extractAndRoute(MessagingPlatform $platform, User $user, IncomingMessage $message, ?Media $media): void
    {
        [$request, $requestType] = $this->requestBuilder->build($message, $media, $this->conversations->recentContext($user));

        try {
            $response = $this->ai->analyzeTransaction($request);
        } catch (IntentExtractionException $e) {
            $this->recordFailure($e, $requestType, $user);
            $this->reply($platform, $user, $message->chatId, __($e->messageKey));

            return;
        }

        $this->recordAiRequest->record($response, $requestType, success: true, user: $user);

        $collection = $response->intent;
        $this->routeCollection($platform, $user, $message->chatId, $collection);
    }

    /**
     * Run a report request: extract a validated ReportRequest (with conversation
     * context so a follow-up can refine the prior request), merge any refinement
     * delta onto the previous request, run the query, render, and reply. A
     * report-extraction failure is rejected before any query runs (Decision 3;
     * spec: report-request-extraction) — the user gets a Persian retry, never a
     * half-run query.
     */
    protected function handleReport(MessagingPlatform $platform, User $user, IncomingMessage $message, ?Media $media): void
    {
        [$request] = $this->requestBuilder->build($message, $media, $this->conversations->recentContext($user));

        try {
            $response = $this->ai->extractReport($request);
        } catch (IntentExtractionException $e) {
            $this->recordFailure($e, 'report', $user);
            $this->reply($platform, $user, $message->chatId, __($e->messageKey));

            return;
        }

        $this->recordAiRequest->record($response, 'report', success: true, user: $user);

        /** @var ReportRequest $extracted */
        $extracted = $response->intent;
        $merged = $this->mergeReportRequest($this->previousReportRequest($user), $extracted);

        $result = match ($merged->kind) {
            ReportKind::TransactionList => $this->reports->transactionList($user, $merged),
            ReportKind::TransactionSummary => $this->reports->transactionSummary($user, $merged),
            ReportKind::DebtDetails => $this->reports->debtDetails($user, $merged),
        };

        $this->cacheReportRequest($user, $merged);

        $this->reply($platform, $user, $message->chatId, $this->summary->forReport($user, $result));
    }

    /**
     * Merge a refinement delta onto the previous ReportRequest. The model is
     * instructed (prompt line 62) to emit only the NEW filter for a follow-up
     * like «فقط خوراک رو» and null the rest — this reconciles that delta: a
     * refinement (filters present, no period) inherits the previous period and
     * kind and applies each new non-null filter; a request that carries its
     * own period (or has no previous) is a fresh request, taken verbatim.
     */
    protected function mergeReportRequest(?ReportRequest $previous, ReportRequest $extracted): ReportRequest
    {
        if ($previous === null || $this->isFreshReportRequest($extracted)) {
            return $extracted;
        }

        // Refinement: inherit the previous period + kind; take new filters,
        // falling back to the previous filter where the delta was absent.
        $categorySource = $extracted->categoryName !== null ? $extracted : $previous;
        $counterparty = $extracted->hasCounterparty() ? $extracted->counterpartyName : $previous->counterpartyName;

        return new ReportRequest(
            kind: $previous->kind,
            from: $previous->from,
            to: $previous->to,
            categoryId: $categorySource->categoryId,
            categoryName: $categorySource->categoryName,
            counterpartyName: $counterparty,
            amount: $extracted->amount ?? $previous->amount,
            periodToken: $previous->periodToken,
        );
    }

    /**
     * Whether the extracted request is a fresh (non-refinement) report: one
     * that carries its own period, or carries no filters at all. A refinement
     * is the opposite — filters present but no period (e.g. «فقط خوراک رو» on
     * top of a prior month report).
     */
    protected function isFreshReportRequest(ReportRequest $request): bool
    {
        $hasPeriod = $request->periodToken !== null && $request->periodToken !== 'none';
        $hasExplicitDates = $request->from !== null || $request->to !== null;
        $hasFilter = $request->categoryName !== null
            || $request->hasCounterparty()
            || $request->amount !== null;

        return $hasPeriod || $hasExplicitDates || ! $hasFilter;
    }

    /**
     * Cache key for the user's most recent report request, so a follow-up can
     * refine it. Bounded TTL — a stale request does not linger indefinitely.
     */
    protected function reportCacheKey(User $user): string
    {
        return 'report.request.'.$user->id;
    }

    protected function previousReportRequest(User $user): ?ReportRequest
    {
        $cached = Cache::get($this->reportCacheKey($user));
        if (! is_array($cached)) {
            return null;
        }

        try {
            return ReportRequest::fromValidatedArray($cached);
        } catch (\Throwable $e) {
            Log::channel('messaging')->warning('Cached report request failed re-validation', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    protected function cacheReportRequest(User $user, ReportRequest $request): void
    {
        Cache::put($this->reportCacheKey($user), $request->toArray(), 1800);
    }

    protected function askClarification(MessagingPlatform $platform, User $user, string $chatId, TransactionIntent $intent): void
    {
        $field = $this->missingField($intent);
        $question = $this->clarifyingQuestion($intent, $field);
        $this->pendingManager->createClarification($user, $intent, $question, $field);
        $this->reply($platform, $user, $chatId, $question);
    }

    protected function presentConfirmation(MessagingPlatform $platform, User $user, string $chatId, TransactionIntent $intent, bool $isBatchEdit = false): void
    {
        $pending = $isBatchEdit
            ? $this->pendingManager->createConfirmationForBatch($user, $intent)
            : $this->pendingManager->createConfirmation($user, $intent);
        $summary = $this->summary->forIntent($intent);

        $keyboard = InlineKeyboard::make([
            [
                KeyboardButton::callback(__('messages.confirmation.confirm'), CallbackPayload::transaction(CallbackPayload::ACTION_CONFIRM, $pending->token)->encode()),
                KeyboardButton::callback(__('messages.confirmation.cancel'), CallbackPayload::transaction(CallbackPayload::ACTION_CANCEL, $pending->token)->encode()),
            ],
            [KeyboardButton::callback(__('messages.confirmation.edit'), CallbackPayload::transaction(CallbackPayload::ACTION_EDIT, $pending->token)->encode())],
        ]);

        $response = $this->reply($platform, $user, $chatId, $summary, $keyboard);

        // Store the message_id so we can edit this message later on confirm/cancel.
        $messageId = $response['result']['message_id'] ?? null;
        if ($messageId !== null) {
            $pending->update(['message_id' => (string) $messageId]);
        }
    }

    /**
     * Route a collection of transaction intents: create all confirmations
     * in a batch so they stay active simultaneously, then present each.
     *
     * A single-element collection behaves identically to the legacy single-intent
     * path (one confirm/persist). A multi-element collection creates all rows
     * in one DB transaction without superseding siblings, then sends each
     * confirmation message.
     */
    protected function routeCollection(
        MessagingPlatform $platform,
        User $user,
        string $chatId,
        TransactionIntentCollection $collection,
    ): void {
        $confirmable = [];
        $rows = [];

        foreach ($collection->all() as $intent) {
            if ($intent->isAmbiguous() || $intent->type === TransactionType::Unknown) {
                $this->askClarification($platform, $user, $chatId, $intent);
                continue;
            }

            $confirmable[] = $intent;
        }

        if ($confirmable === []) {
            return;
        }

        // Create all confirmation rows in one batch, then present each.
        $rows = $this->pendingManager->createBatch(
            $user,
            new TransactionIntentCollection($confirmable),
        );

        foreach ($rows as $i => $pending) {
            $summary = $this->summary->forIntent($confirmable[$i]);

            $keyboard = InlineKeyboard::make([
                [
                    KeyboardButton::callback(__('messages.confirmation.confirm'), CallbackPayload::transaction(CallbackPayload::ACTION_CONFIRM, $pending->token)->encode()),
                    KeyboardButton::callback(__('messages.confirmation.cancel'), CallbackPayload::transaction(CallbackPayload::ACTION_CANCEL, $pending->token)->encode()),
                ],
                [KeyboardButton::callback(__('messages.confirmation.edit'), CallbackPayload::transaction(CallbackPayload::ACTION_EDIT, $pending->token)->encode())],
            ]);

            $response = $this->reply($platform, $user, $chatId, $summary, $keyboard);

            // Store the message_id so we can edit this message later on confirm/cancel.
            $messageId = $response['result']['message_id'] ?? null;
            if ($messageId !== null) {
                $pending->update(['message_id' => (string) $messageId]);
            }
        }
    }

    // ---- helpers ---------------------------------------------------------------

    /**
     * Edit the original confirmation message to append a status indicator
     * (e.g. "✅ تأیید شد") and remove the inline keyboard. If the message_id
     * was not stored (e.g. older rows), this is a no-op.
     */
    protected function editConfirmationMessage(
        MessagingPlatform $platform,
        string $chatId,
        PendingInteraction $pending,
        string $statusText,
    ): void {
        $messageId = $pending->message_id;
        if ($messageId === null) {
            return;
        }

        $intMessageId = (int) $messageId;
        if ($intMessageId <= 0) {
            return;
        }

        // Reconstruct the original summary text from the stored intent.
        $intent = $this->storedIntent($pending);
        $originalText = $intent !== null ? $this->summary->forIntent($intent) : '';

        $editedText = $originalText . "\n\n" . $statusText;

        try {
            // Edit the text and remove the keyboard in one call.
            $platform->editMessageText($chatId, $intMessageId, $editedText, InlineKeyboard::make([]));
        } catch (PlatformException $e) {
            Log::channel('messaging')->warning('editMessageText failed', [
                'error' => $e->getMessage(),
                'message_id' => $messageId,
            ]);
        }
    }

    /**
     * Build a Persian context hint describing the partial intent and the
     * pending question, so the model can complete the intent from the answer.
     */
    protected function followUpContext(PendingInteraction $pending): ?string
    {
        $partial = is_array($pending->partial_intent) ? $pending->partial_intent : [];
        $bits = [];
        if (! empty($partial['transaction_type']) && $partial['transaction_type'] !== 'unknown') {
            $bits[] = 'نوع: '.$partial['transaction_type'];
        }
        if (! empty($partial['amount'])) {
            $bits[] = 'مبلغ: '.$partial['amount'];
        }
        if (! empty($partial['counterparty']['name'])) {
            $bits[] = 'طرف حساب: '.$partial['counterparty']['name'];
        }

        $context = $bits === []
            ? 'پیام جدید کاربر، پاسخ به سؤال قبلی است.'
            : 'پیام جدید کاربر، پاسخ به سؤال قبلی است. قصد ناتمام تا اینجا: '.implode('، ', $bits).'.';

        if (! empty($pending->question)) {
            $context .= ' سؤال قبلی: «'.$pending->question.'».';
        }

        $context .= ' پاسخ جدید را با همین زمینه تفسیر کن و یک قصد تراکنش کامل تحویل بده.';

        return $context;
    }

    protected function clarifyingQuestion(TransactionIntent $intent, ?string $field): string
    {
        return match ($field) {
            'amount' => __('messages.clarify.amount'),
            'counterparty' => __('messages.clarify.counterparty'),
            'transaction_date' => __('messages.clarify.date'),
            'due_date' => __('messages.clarify.due_date'),
            'transaction_type' => __('messages.clarify.type'),
            default => __('messages.clarify.type'),
        };
    }

    protected function missingField(TransactionIntent $intent): ?string
    {
        foreach (['amount', 'counterparty', 'transaction_date', 'due_date', 'transaction_type'] as $field) {
            if (in_array($field, $intent->missingInformation, true)) {
                return $field;
            }
        }

        if ($intent->type === TransactionType::Unknown) {
            return 'transaction_type';
        }

        return null;
    }

    protected function recordFailure(IntentExtractionException $e, string $requestType, ?User $user): void
    {
        try {
            $this->recordAiRequest->record(
                new AIResponse(intent: null, rawContent: '', model: (string) config('ai.model', 'gpt-4o-mini')),
                $requestType,
                success: false,
                error: $e->getMessage(),
                user: $user,
            );
        } catch (\Throwable $recordError) {
            // Telemetry must never break the user-facing flow.
            Log::channel('ai')->warning('Failed to record AI failure telemetry', [
                'error' => $recordError->getMessage(),
            ]);
        }
    }

    /**
     * Send a reply and record it as an assistant turn. Best-effort send: a
     * platform failure is logged, never surfaced as an internal detail.
     */
    /**
     * Send a reply and return the platform response (which includes message_id).
     *
     * @return array<string, mixed>
     */
    protected function reply(MessagingPlatform $platform, User $user, string $chatId, string $text, ReplyKeyboard|InlineKeyboard|null $keyboard = null): array
    {
        try {
            $response = $platform->sendText($chatId, $text, $keyboard);
        } catch (PlatformException $e) {
            Log::channel('messaging')->warning('Reply send failed', ['error' => $e->getMessage()]);
            return [];
        }

        $this->conversations->recordAssistant($user, $text);
        return $response;
    }

    protected function answer(MessagingPlatform $platform, string $callbackId): void
    {
        if ($callbackId === '') {
            return;
        }

        try {
            $platform->answerCallback($callbackId);
        } catch (PlatformException $e) {
            Log::channel('messaging')->warning('Callback ack failed', ['error' => $e->getMessage()]);
        }
    }

    protected function primaryKeyboard(): ReplyKeyboard
    {
        return ReplyKeyboard::grid([
            __('messages.menu.transactions'),
            __('messages.menu.report'),
            __('messages.menu.balance'),
            __('messages.menu.help')
        ], perRow: 2);
    }

    /**
     * Map a reply-keyboard label tap to its command (the labels carry no slash).
     */
    protected function menuCommandFromText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        return match (trim($text)) {
            __('messages.menu.help') => 'help',
            __('messages.menu.balance') => 'balance',
            __('messages.menu.transactions') => 'transactions',
            __('messages.menu.report') => 'report',
            __('messages.menu.cancel') => 'cancel',
            default => null,
        };
    }

    /**
     * The argument after a slash command ("/link ABCD" → "ABCD").
     */
    protected function commandArgument(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $parts = preg_split('/\s+/', trim($text));
        if (! is_array($parts) || count($parts) < 2) {
            return null;
        }

        $argument = trim(implode(' ', array_slice($parts, 1)));

        return $argument === '' ? null : $argument;
    }

    protected function currentAccount(User $user, IncomingMessage $message): MessagingAccount
    {
        return MessagingAccount::query()
            ->where('user_id', $user->id)
            ->where('platform', $message->platform->value)
            ->where('external_user_id', $message->externalUserId)
            ->firstOrFail();
    }

    protected function generateLinkCode(User $user, $platform)
    {
        return ($this->generateLinkCode)($user, $platform);
    }

    protected function redeemLinkCode(MessagingAccount $account, string $code)
    {
        return ($this->redeemLinkCode)($account, $code);
    }

    // ---- report menu handlers (tasks 3.1-3.4, 4.2-4.5) --------------------------

    /**
     * Show the transaction list sub-menu with inline keyboard.
     */
    protected function onTransactions(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        $keyboard = InlineKeyboard::make([
            [
                KeyboardButton::callback(
                    __('messages.sub_menu.recent_10'),
                    CallbackPayload::report(CallbackPayload::ACTION_REPORT_RECENT_10)->encode()
                ),
                KeyboardButton::callback(
                    __('messages.sub_menu.search'),
                    CallbackPayload::report(CallbackPayload::ACTION_REPORT_SEARCH)->encode()
                ),
            ],
        ]);

        $this->reply($platform, $user, $message->chatId, __('messages.sub_menu.transactions_explanation'), $keyboard);
    }

    /**
     * Show the account report sub-menu with inline keyboard.
     */
    protected function onReportMenu(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        $keyboard = InlineKeyboard::make([
            [
                KeyboardButton::callback(
                    __('messages.sub_menu.today'),
                    CallbackPayload::report(CallbackPayload::ACTION_REPORT_TODAY)->encode()
                ),
                KeyboardButton::callback(
                    __('messages.sub_menu.yesterday'),
                    CallbackPayload::report(CallbackPayload::ACTION_REPORT_YESTERDAY)->encode()
                ),
            ],
            [
                KeyboardButton::callback(
                    __('messages.sub_menu.week_to_date'),
                    CallbackPayload::report(CallbackPayload::ACTION_REPORT_WEEK)->encode()
                ),
                KeyboardButton::callback(
                    __('messages.sub_menu.month_to_date'),
                    CallbackPayload::report(CallbackPayload::ACTION_REPORT_MONTH)->encode()
                ),
            ],
            [
                KeyboardButton::callback(
                    __('messages.sub_menu.custom'),
                    CallbackPayload::report(CallbackPayload::ACTION_REPORT_CUSTOM)->encode()
                ),
            ],
        ]);

        $this->reply($platform, $user, $message->chatId, __('messages.sub_menu.report_explanation'), $keyboard);
    }

    /**
     * Route report-domain callbacks to the correct handler.
     */
    protected function handleReportCallback(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        $query = $message->callbackQuery;
        $payload = CallbackPayload::parse($query?->data);

        if ($payload === null) {
            return;
        }

        match ($payload->action) {
            CallbackPayload::ACTION_REPORT_RECENT_10 => $this->onRecent10($platform, $user, $message),
            CallbackPayload::ACTION_REPORT_TODAY => $this->onPeriodReport($platform, $user, $message, Carbon::today()->startOfDay(), Carbon::today()->endOfDay(), 'empty_today'),
            CallbackPayload::ACTION_REPORT_YESTERDAY => $this->onPeriodReport($platform, $user, $message, Carbon::yesterday()->startOfDay(), Carbon::yesterday()->endOfDay(), 'empty_yesterday'),
            CallbackPayload::ACTION_REPORT_WEEK => $this->onPeriodReport($platform, $user, $message, $this->jalali->startOfWeek(), Carbon::today()->endOfDay(), 'empty_week'),
            CallbackPayload::ACTION_REPORT_MONTH => $this->onPeriodReport($platform, $user, $message, $this->jalali->startOfMonth(), Carbon::today()->endOfDay(), 'empty_month'),
            CallbackPayload::ACTION_REPORT_SEARCH => $this->onSearchMode($platform, $user, $message),
            CallbackPayload::ACTION_REPORT_CUSTOM => $this->onCustomMode($platform, $user, $message),
            default => null,
        };
    }

    /**
     * Direct query: 10 most recent transactions (zero AI).
     */
    protected function onRecent10(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        $request = new ReportRequest(
            kind: ReportKind::TransactionList,
            limit: 10,
        );

        $result = $this->reports->transactionList($user, $request);

        if ($result->isEmpty()) {
            $this->reply($platform, $user, $message->chatId, __('messages.reporting.empty_recent_10'));

            return;
        }

        $this->reply($platform, $user, $message->chatId, $this->summary->forReport($user, $result));
    }

    /**
     * Direct query: fixed-period summary (today, yesterday, week, month) — zero AI.
     */
    protected function onPeriodReport(MessagingPlatform $platform, User $user, IncomingMessage $message, CarbonInterface $from, CarbonInterface $to, string $emptyKey): void
    {
        $request = new ReportRequest(
            kind: ReportKind::TransactionSummary,
            from: $from instanceof Carbon ? $from : Carbon::instance($from),
            to: $to instanceof Carbon ? $to : Carbon::instance($to),
        );

        $result = $this->reports->transactionSummary($user, $request);

        if ($result->isEmpty()) {
            $this->reply($platform, $user, $message->chatId, __('messages.reporting.'.$emptyKey));

            return;
        }

        $this->reply($platform, $user, $message->chatId, $this->summary->forReport($user, $result));
    }

    /**
     * Enter search mode: create AwaitingReport pending interaction.
     */
    protected function onSearchMode(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        $this->pendingManager->createAwaitingReport($user, ReportKind::TransactionList);

        $this->reply($platform, $user, $message->chatId, __('messages.reporting.search_prompt'));
    }

    /**
     * Enter custom report mode: create AwaitingReport pending interaction.
     */
    protected function onCustomMode(MessagingPlatform $platform, User $user, IncomingMessage $message): void
    {
        $this->pendingManager->createAwaitingReport($user, ReportKind::TransactionSummary);

        $this->reply($platform, $user, $message->chatId, __('messages.reporting.custom_prompt'));
    }

    /**
     * Handle the user's response to search/custom report prompts.
     */
    protected function handleAwaitingReport(MessagingPlatform $platform, User $user, IncomingMessage $message, ?Media $media, PendingInteraction $pending): void
    {
        // Resolve the pending interaction
        $pending->update([
            'status' => PendingInteractionStatus::Superseded->value,
            'resolved_at' => now(),
        ]);

        // Extract the report from the user's message via AI
        [$request] = $this->requestBuilder->build($message, $media, $this->conversations->recentContext($user));

        try {
            $response = $this->ai->extractReport($request);
        } catch (IntentExtractionException $e) {
            $this->recordFailure($e, 'report', $user);
            $this->reply($platform, $user, $message->chatId, __($e->messageKey));

            return;
        }

        $this->recordAiRequest->record($response, 'report', success: true, user: $user);

        /** @var ReportRequest $extracted */
        $extracted = $response->intent;

        // For custom reports, validate period ≤ 365 days
        $reportKind = ReportKind::from($pending->partial_intent['report_kind'] ?? 'transaction_summary');

        if ($reportKind === ReportKind::TransactionSummary && $extracted->from !== null && $extracted->to !== null) {
            $days = $extracted->from->diffInDays($extracted->to);
            if ($days > 365) {
                $this->reply($platform, $user, $message->chatId, __('messages.reporting.period_too_long'));

                return;
            }
        }

        $merged = $this->mergeReportRequest(null, $extracted);
        $merged = new ReportRequest(kind: $reportKind, from: $merged->from, to: $merged->to, categoryId: $merged->categoryId, categoryName: $merged->categoryName, counterpartyName: $merged->counterpartyName, amount: $merged->amount, periodToken: $merged->periodToken, limit: $extracted->limit ?? $merged->limit);

        $result = match ($merged->kind) {
            ReportKind::TransactionList => $this->reports->transactionList($user, $merged),
            ReportKind::TransactionSummary => $this->reports->transactionSummary($user, $merged),
            ReportKind::DebtDetails => $this->reports->debtDetails($user, $merged),
        };

        $this->cacheReportRequest($user, $merged);

        // For custom summary, use the richer format
        if ($merged->kind === ReportKind::TransactionSummary) {
            $this->reply($platform, $user, $message->chatId, $this->summary->forCustomSummary($user, $result));
        } else {
            $this->reply($platform, $user, $message->chatId, $this->summary->forReport($user, $result));
        }
    }
}
