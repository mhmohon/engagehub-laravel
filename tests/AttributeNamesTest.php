<?php

namespace EngageHub\Laravel\Tests;

use EngageHub\Laravel\EngageHubManager;
use EngageHub\Laravel\EngageHubModelObserver;
use EngageHub\Laravel\Jobs\SyncContactToEngageHub;
use EngageHub\Laravel\RemoteMapping;
use EngageHub\Laravel\Tests\Support\Wallet;
use EngageHub\Laravel\Tests\Support\WalletUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/**
 * 'attributes' => [name in EngageHub => source]: each app sends the same attribute (shared names
 * such as credits_remaining or trial_ends_at) from its own columns, so one segment fits every app.
 */
class AttributeNamesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::table('users', function (Blueprint $table): void {
            $table->integer('balance')->nullable();
            $table->timestamp('trial_until')->nullable();
        });
        Schema::create('wallets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->integer('monthly_credits');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('wallets');
        RemoteMapping::flush();
        parent::tearDown();
    }

    public function test_attributes_can_be_renamed_read_through_a_relation_and_piped(): void
    {
        config()->set('engagehub.sync.models', [
            WalletUser::class => [
                'map' => ['email' => 'email'],
                'attributes' => [
                    'role',
                    'credits_remaining' => 'balance',
                    'credits_limit' => 'wallet.monthly_credits',
                    'trial_ends_at' => 'trial_until',
                    'tier' => 'plan|upper',
                ],
            ],
        ]);

        $user = WalletUser::withoutEvents(fn () => WalletUser::create([
            'email' => 'ann@example.com', 'role' => 'author', 'plan' => 'pro', 'balance' => 40, 'trial_until' => '2026-12-10 09:00:00',
        ]));
        Wallet::create(['user_id' => $user->id, 'monthly_credits' => 100]);

        $payload = $this->app->make(EngageHubManager::class)->contactPayload($user->fresh());

        $this->assertSame([
            'role' => 'author',
            'credits_remaining' => 40,
            'credits_limit' => 100,
            'trial_ends_at' => '2026-12-10T09:00:00+00:00',
            'tier' => 'PRO',
        ], $payload['attributes']);
    }

    public function test_a_renamed_attribute_syncs_when_its_column_changes(): void
    {
        config()->set('engagehub.sync.models', [
            WalletUser::class => ['map' => ['email' => 'email'], 'attributes' => ['credits_remaining' => 'balance']],
        ]);
        WalletUser::observe(EngageHubModelObserver::class);
        Queue::fake();

        $user = WalletUser::create(['email' => 'ann@example.com', 'balance' => 40]);
        Queue::assertPushed(SyncContactToEngageHub::class, 1);

        $user->update(['plan' => 'pro']);
        Queue::assertPushed(SyncContactToEngageHub::class, 1);

        $user->update(['balance' => 12]);
        Queue::assertPushed(SyncContactToEngageHub::class, fn (SyncContactToEngageHub $job) => ($job->contact['attributes'] ?? null) === ['credits_remaining' => 12]);
    }

    public function test_engagehub_may_rename_attributes_but_only_from_plain_columns(): void
    {
        config()->set('engagehub.discovery.models', [WalletUser::class]);
        $remote = $this->app->make(RemoteMapping::class);
        $check = fn (array $attributes) => $remote->check([WalletUser::class => ['map' => ['email' => 'email'], 'attributes' => $attributes]]);

        [$valid, $problems] = $check(['role', 'credits_remaining' => 'balance', 'trial_ends_at' => 'trial_until']);
        $this->assertSame([], $problems);
        $this->assertArrayHasKey(WalletUser::class, $valid);

        foreach ([
            ['credits_limit' => 'wallet.monthly_credits'],  // relations stay in config/engagehub.php
            ['credits remaining' => 'balance'],              // not an attribute name
            ['1credits' => 'balance'],
            ['credits_remaining' => 'password'],             // not an offered column
        ] as $bad) {
            [$valid, $problems] = $check($bad);
            $this->assertSame([], $valid, json_encode($bad));
            $this->assertCount(1, $problems);
        }

        $remote->store(2, [WalletUser::class => ['map' => ['email' => 'email'], 'attributes' => ['credits_remaining' => 'balance']]]);
        $user = WalletUser::withoutEvents(fn () => WalletUser::create(['email' => 'ann@example.com', 'balance' => 7]));

        $this->assertSame(['credits_remaining' => 7], $this->app->make(EngageHubManager::class)->contactPayload($user)['attributes']);
    }

    public function test_the_list_form_still_sends_columns_under_their_own_names(): void
    {
        $this->assertSame(['role' => 'role', 'seats' => 'seats'], EngageHubManager::attributeSources(['attributes' => ['role', 'seats']]));
        $this->assertSame(['role' => 'role', 'credits_remaining' => 'balance'], EngageHubManager::attributeSources(['attributes' => ['role', 'credits_remaining' => 'balance']]));
        $this->assertSame([], EngageHubManager::attributeSources(null));
    }
}
