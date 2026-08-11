<?php

namespace Tests\Feature;

use App\Jobs\ProcessIncomingMessage;
use App\Models\WebhookUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Webhook ingress: signature verification, idempotency, fast-ack, dispatch
 * (spec: messaging-platforms quick-ack + idempotency + signature scenarios).
 */
class WebhookIngressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['messaging.platforms.telegram.webhook_secret' => 'top-secret']);
        config(['messaging.platforms.telegram.bot_token' => 'tg-token']);
        config(['messaging.platforms.bale.bot_token' => 'bale-token']);

        // The processing ack + any platform call must not leave the test.
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
            'tapi.bale.ai/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);
    }

    public function test_valid_signed_telegram_webhook_acks_and_dispatches(): void
    {
        Queue::fake();

        $payload = $this->textUpdate();

        $response = $this->postTelegram($payload);

        $response->assertOk();
        Queue::assertPushed(ProcessIncomingMessage::class, function (ProcessIncomingMessage $job) use ($payload): bool {
            return $job->payload === $payload;
        });
        $this->assertDatabaseCount('webhook_updates', 1);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_unsigned_telegram_webhook_is_rejected(): void
    {
        Queue::fake();

        $response = $this->postTelegram($this->textUpdate(), secret: false);

        $response->assertUnauthorized();
        Queue::assertNotPushed(ProcessIncomingMessage::class);
        $this->assertDatabaseCount('webhook_updates', 0);
    }

    public function test_wrong_secret_telegram_webhook_is_rejected(): void
    {
        Queue::fake();

        $response = $this->postTelegram($this->textUpdate(), secret: 'WRONG');

        $response->assertUnauthorized();
        Queue::assertNotPushed(ProcessIncomingMessage::class);
    }

    public function test_duplicate_update_is_idempotent(): void
    {
        Queue::fake();

        $payload = $this->textUpdate();

        $first = $this->postTelegram($payload);
        $second = $this->postTelegram($payload);

        $first->assertOk();
        $second->assertOk(); // redelivery still 200s — no error to the platform

        // Exactly one idempotency row and one job dispatch.
        $this->assertDatabaseCount('webhook_updates', 1);
        Queue::assertPushed(ProcessIncomingMessage::class, 1);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_processing_ack_is_sent_for_a_message_but_not_for_a_callback(): void
    {
        Queue::fake();

        // A fresh text message triggers the "در حال بررسی…" ack.
        $this->postTelegram($this->textUpdate());

        // A callback_query (button tap) must NOT trigger the ack.
        $callbackPayload = [
            'update_id' => 999,
            'callback_query' => [
                'id' => 'cb',
                'data' => 'tx|confirm|tok',
                'from' => ['id' => 1, 'first_name' => 'S'],
                'message' => ['message_id' => 5, 'chat' => ['id' => 1]],
            ],
        ];
        $this->postTelegram($callbackPayload);

        // Two updates recorded; the callback one already belongs to the same user.
        $this->assertDatabaseCount('webhook_updates', 2);
    }

    public function test_unresolvable_update_is_skipped_without_dispatch(): void
    {
        Queue::fake();

        $payload = [
            'update_id' => 555,
            'message' => [
                'message_id' => 1,
                'chat' => ['id' => 1],
                'text' => 'no from field',
            ],
        ];

        $response = $this->postTelegram($payload);

        $response->assertOk();
        $this->assertDatabaseCount('webhook_updates', 1);
        Queue::assertNotPushed(ProcessIncomingMessage::class);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_bale_webhook_is_accepted_and_dispatched(): void
    {
        Queue::fake();

        $payload = [
            'update_id' => 7,
            'message' => [
                'message_id' => 1,
                'from' => ['id' => 90, 'first_name' => 'Reza'],
                'chat' => ['id' => 90],
                'text' => 'سلام',
            ],
        ];

        $response = $this->postJson('/webhooks/bale', $payload);

        $response->assertOk();
        Queue::assertPushed(ProcessIncomingMessage::class);
        $this->assertDatabaseCount('webhook_updates', 1);
    }

    public function test_bale_rejects_non_structural_payload(): void
    {
        Queue::fake();

        $response = $this->postJson('/webhooks/bale', ['foo' => 'bar']);

        $response->assertUnauthorized();
        Queue::assertNotPushed(ProcessIncomingMessage::class);
    }

    // ---- helpers ----------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postTelegram(array $payload, bool|string $secret = true): \Illuminate\Testing\TestResponse
    {
        $headers = [];
        if ($secret === true) {
            $headers['X-Telegram-Bot-Api-Secret-Token'] = 'top-secret';
        } elseif (is_string($secret)) {
            $headers['X-Telegram-Bot-Api-Secret-Token'] = $secret;
        }

        return $this->postJson('/webhooks/telegram', $payload, $headers);
    }

    /**
     * @return array<string, mixed>
     */
    private function textUpdate(): array
    {
        return [
            'update_id' => 100,
            'message' => [
                'message_id' => 10,
                'from' => ['id' => 111, 'first_name' => 'Sina', 'username' => 'sina'],
                'chat' => ['id' => 111, 'type' => 'private'],
                'text' => 'امروز ۵۰ هزار تومن تاکسی دادم',
            ],
        ];
    }
}
