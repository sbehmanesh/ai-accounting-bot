<?php

namespace Tests\Feature;

use App\Actions\GenerateLinkCode;
use App\Actions\LinkPlatformIdentity;
use App\Actions\RedeemLinkCode;
use App\Actions\ResolveUserFromUpdate;
use App\DTOs\LinkResult;
use App\Enums\Platform;
use App\Models\MessagingAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Unified-identity actions (spec: unified-identity scenarios).
 */
class UnifiedIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_contact_creates_one_internal_user_and_one_messaging_account(): void
    {
        $resolver = app(ResolveUserFromUpdate::class);

        $user = $resolver(Platform::Telegram, 'tg-123', '@sina', 'Sina');

        $this->assertInstanceOf(User::class, $user);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('messaging_accounts', 1);
        $this->assertDatabaseHas('messaging_accounts', [
            'user_id' => $user->id,
            'platform' => 'telegram',
            'external_user_id' => 'tg-123',
            'username' => '@sina',
            'display_name' => 'Sina',
        ]);
    }

    public function test_returning_user_resolves_to_existing_identity_without_duplicates(): void
    {
        $resolver = app(ResolveUserFromUpdate::class);

        $first = $resolver(Platform::Telegram, 'tg-123', '@sina', 'Sina');
        $second = $resolver(Platform::Telegram, 'tg-123', '@sina', 'Sina');

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('messaging_accounts', 1);
    }

    public function test_display_name_and_username_are_refreshed_without_changing_identity(): void
    {
        $resolver = app(ResolveUserFromUpdate::class);

        $original = $resolver(Platform::Telegram, 'tg-123', '@sina', 'Sina');

        $resolver(Platform::Telegram, 'tg-123', '@sina2', 'Sina Rezaei');

        /** @var MessagingAccount $account */
        $account = MessagingAccount::query()->where('external_user_id', 'tg-123')->sole();

        // Identity preserved: same internal user, single account.
        $this->assertSame($original->id, $account->user_id);
        $this->assertSame('Sina Rezaei', $account->display_name);
        $this->assertSame('@sina2', $account->username);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_absent_display_fields_do_not_clear_stored_values(): void
    {
        $resolver = app(ResolveUserFromUpdate::class);

        $resolver(Platform::Telegram, 'tg-123', '@sina', 'Sina');
        // Returning update carries neither username nor display name.
        $resolver(Platform::Telegram, 'tg-123', null, null);

        /** @var MessagingAccount $account */
        $account = MessagingAccount::query()->where('external_user_id', 'tg-123')->sole();
        $this->assertSame('@sina', $account->username);
        $this->assertSame('Sina', $account->display_name);
    }

    public function test_linking_a_free_identity_attaches_it_to_the_user(): void
    {
        $user = User::factory()->create();
        $linker = app(LinkPlatformIdentity::class);

        $result = $linker($user, Platform::Bale, 'bale-999', '@reza', 'Reza');

        $this->assertTrue($result->success);
        $this->assertFalse($result->alreadyOwned);
        $this->assertDatabaseHas('messaging_accounts', [
            'user_id' => $user->id,
            'platform' => 'bale',
            'external_user_id' => 'bale-999',
        ]);
    }

    public function test_linking_an_already_owned_identity_is_refused(): void
    {
        $owner = User::factory()->create();
        MessagingAccount::factory()->for($owner)->bale()->create([
            'external_user_id' => 'bale-999',
        ]);

        $other = User::factory()->create();
        $linker = app(LinkPlatformIdentity::class);

        $result = $linker($other, Platform::Bale, 'bale-999', null, null);

        $this->assertFalse($result->success);
        $this->assertTrue($result->alreadyOwned);
        // The account still belongs to its original owner.
        $this->assertDatabaseHas('messaging_accounts', [
            'platform' => 'bale',
            'external_user_id' => 'bale-999',
            'user_id' => $owner->id,
        ]);
    }

    public function test_linking_own_existing_identity_is_a_harmless_noop(): void
    {
        $user = User::factory()->create();
        $account = MessagingAccount::factory()->for($user)->bale()->create([
            'external_user_id' => 'bale-999',
        ]);

        $result = app(LinkPlatformIdentity::class)($user, Platform::Bale, 'bale-999');

        $this->assertTrue($result->success);
        $this->assertTrue($result->alreadyLinked);
        $this->assertSame($account->id, $result->messagingAccount->id);
        $this->assertDatabaseCount('messaging_accounts', 1);
    }

    public function test_link_code_attaches_a_second_platform_to_the_same_internal_user(): void
    {
        $resolver = app(ResolveUserFromUpdate::class);
        $generator = app(GenerateLinkCode::class);
        $redeemer = app(RedeemLinkCode::class);

        // 1) The person first reaches Telegram → internal user U1.
        $u1 = $resolver(Platform::Telegram, 'tg-1', '@sina', 'Sina');
        $code = $generator($u1, Platform::Telegram);

        // 2) Later they open Bale → a throwaway internal user U2 is created.
        $resolver(Platform::Bale, 'bale-1', null, 'Sina on Bale');

        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('messaging_accounts', 2);

        // 3) They redeem the code from Bale → Bale account is re-parented to U1.
        /** @var MessagingAccount $baleAccount */
        $baleAccount = MessagingAccount::query()->where('platform', 'bale')->sole();
        $result = $redeemer($baleAccount, $code->code);

        $this->assertTrue($result->success);
        $baleAccount->refresh();
        $this->assertSame($u1->id, $baleAccount->user_id);

        // The throwaway user was empty and is cleaned up; U1 owns both accounts.
        $this->assertDatabaseCount('users', 1);
        $this->assertSame(2, MessagingAccount::count());
    }

    public function test_an_invalid_or_expired_link_code_is_rejected(): void
    {
        $resolver = app(ResolveUserFromUpdate::class);
        $generator = app(GenerateLinkCode::class);
        $redeemer = app(RedeemLinkCode::class);

        $u1 = $resolver(Platform::Telegram, 'tg-1', null, 'Sina');
        $code = $generator($u1, Platform::Telegram);

        // Tamper to expire it.
        $code->update(['expires_at' => now()->subMinute()]);

        $resolver(Platform::Bale, 'bale-1', null, null);
        /** @var MessagingAccount $baleAccount */
        $baleAccount = MessagingAccount::query()->where('platform', 'bale')->sole();

        $result = $redeemer($baleAccount, $code->code);

        $this->assertTrue($result->invalid);
        $this->assertFalse($result->success);
        // No re-parenting happened.
        $baleAccount->refresh();
        $this->assertNotSame($u1->id, $baleAccount->user_id);
    }

    public function test_redeeming_code_for_already_same_user_is_noop_success(): void
    {
        $resolver = app(ResolveUserFromUpdate::class);
        $generator = app(GenerateLinkCode::class);
        $redeemer = app(RedeemLinkCode::class);

        $u1 = $resolver(Platform::Telegram, 'tg-1', null, 'Sina');
        $code = $generator($u1, Platform::Telegram);

        /** @var MessagingAccount $tgAccount */
        $tgAccount = MessagingAccount::query()->where('platform', 'telegram')->sole();

        $result = $redeemer($tgAccount, $code->code);

        $this->assertTrue($result->success);
        $this->assertTrue($result->alreadyLinked);
    }

    public function test_an_orphan_with_financial_data_is_not_silently_deleted(): void
    {
        $resolver = app(ResolveUserFromUpdate::class);
        $generator = app(GenerateLinkCode::class);
        $redeemer = app(RedeemLinkCode::class);

        $u1 = $resolver(Platform::Telegram, 'tg-1', null, 'Sina');
        $code = $generator($u1, Platform::Telegram);

        $u2 = $resolver(Platform::Bale, 'bale-1', null, null);
        // Give U2 real history so it must not be dropped silently.
        \App\Models\Transaction::factory()->for($u2)->create();

        /** @var MessagingAccount $baleAccount */
        $baleAccount = MessagingAccount::query()->where('platform', 'bale')->sole();
        $redeemer($baleAccount, $code->code);

        // U2 keeps its financial data even though it now has no identity.
        $this->assertDatabaseHas('users', ['id' => $u2->id]);
    }
}
