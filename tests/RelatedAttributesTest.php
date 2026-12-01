<?php

namespace EngageHub\Laravel\Tests;

use EngageHub\Laravel\EngageHubManager;
use EngageHub\Laravel\Jobs\SyncContactToEngageHub;
use EngageHub\Laravel\RelatedModelObserver;
use EngageHub\Laravel\RemoteMapping;
use EngageHub\Laravel\Tests\Support\PlainUser;
use EngageHub\Laravel\Tests\Support\Purchase;
use EngageHub\Laravel\Tests\Support\Wallet;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/**
 * An attribute kept in another table (credits in a wallets table): read from the user's row
 * there, the newest or the sum, and a change there syncs the user again.
 */
class RelatedAttributesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('wallets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->integer('used')->default(0);
            $table->timestamps();
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->integer('credits')->nullable();
            $table->integer('credits_used')->nullable();
        });
        Schema::create('purchases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('buyer_id');
            $table->timestamps();
        });

        config()->set('engagehub.discovery.models', [PlainUser::class, Wallet::class]);
        config()->set('engagehub.sync.models', [PlainUser::class => [
            'external_id' => 'id',
            'map' => ['email' => 'email'],
            'attributes' => [
                'credits_used' => ['from' => Wallet::class, 'by' => 'user_id', 'column' => 'used'],
                'credits_spent' => ['from' => Wallet::class, 'by' => 'user_id', 'column' => 'used', 'sum' => true],
            ],
        ]]);
    }

    protected function tearDown(): void
    {
        RemoteMapping::flush();
        parent::tearDown();
    }

    public function test_the_value_comes_from_the_users_row_in_the_other_table(): void
    {
        $ann = PlainUser::query()->create(['id' => 7, 'email' => 'ann@example.com']);
        Wallet::query()->create(['user_id' => 7, 'used' => 40]);
        Wallet::query()->create(['user_id' => 7, 'used' => 15]);
        Wallet::query()->create(['user_id' => 8, 'used' => 999]);
        $bob = PlainUser::query()->create(['id' => 9, 'email' => 'bob@example.com']);

        $manager = $this->app->make(EngageHubManager::class);

        $this->assertSame(['credits_used' => 15, 'credits_spent' => 55], $manager->recordPayload($ann)['attributes']);
        $this->assertSame(['credits_used' => null, 'credits_spent' => 0], $manager->recordPayload($bob)['attributes']);
        $this->assertSame([], EngageHubManager::attributeColumns(config('engagehub.sync.models')[PlainUser::class]));
    }

    public function test_a_change_in_the_other_table_syncs_the_user_again(): void
    {
        PlainUser::query()->create(['id' => 7, 'email' => 'ann@example.com']);
        Wallet::observe(RelatedModelObserver::class);
        Queue::fake();

        $wallet = Wallet::query()->create(['user_id' => 7, 'used' => 1]);
        Queue::assertPushed(SyncContactToEngageHub::class, fn ($job) => $job->contact['attributes']['credits_used'] === 1);

        $wallet->update(['used' => 5]);
        Queue::assertPushed(SyncContactToEngageHub::class, fn ($job) => $job->contact['attributes']['credits_used'] === 5);

        // Once per change though two attributes read this table; a touch changes neither column.
        Queue::assertPushed(SyncContactToEngageHub::class, 2);
        $wallet->touch();
        Queue::assertPushed(SyncContactToEngageHub::class, 2);

        // A row of nobody synced syncs nobody; removing a row syncs its person.
        Wallet::query()->create(['user_id' => 404, 'used' => 1]);
        Queue::assertPushed(SyncContactToEngageHub::class, 2);
        $wallet->delete();
        Queue::assertPushed(SyncContactToEngageHub::class, fn ($job) => $job->contact['attributes']['credits_used'] === null);

        $this->assertSame([Wallet::class => [['class' => PlainUser::class, 'by' => 'user_id', 'column' => 'used', 'key' => null], ['class' => PlainUser::class, 'by' => 'user_id', 'column' => 'used', 'key' => null]]], $this->app->make(EngageHubManager::class)->relatedWatchers());
    }

    public function test_a_worked_out_value_from_columns_numbers_and_other_tables(): void
    {
        config()->set('engagehub.sync.models', [PlainUser::class => ['external_id' => 'id', 'map' => ['email' => 'email'], 'attributes' => [
            'credits_remaining' => ['calc' => ['credits', '-', 'credits_used'], 'min' => 0],
            'credits_after_wallet' => ['calc' => ['credits', '-', ['from' => Wallet::class, 'by' => 'user_id', 'column' => 'used', 'sum' => true]]],
            'credits_per_ten' => ['calc' => ['credits', '/', 10]],
            'per_used' => ['calc' => ['credits', '/', 'credits_used']],
        ]]]);
        $manager = $this->app->make(EngageHubManager::class);

        $ann = PlainUser::query()->create(['id' => 7, 'email' => 'ann@example.com', 'credits' => 100, 'credits_used' => 30]);
        Wallet::query()->create(['user_id' => 7, 'used' => 15]);
        Wallet::query()->create(['user_id' => 7, 'used' => 5]);
        $this->assertSame(['credits_remaining' => 70, 'credits_after_wallet' => 80, 'credits_per_ten' => 10, 'per_used' => 3.3333], $manager->recordPayload($ann)['attributes']);

        // Never below the floor; an empty side or a 0 divisor gives nothing.
        $over = PlainUser::query()->create(['id' => 8, 'email' => 'bob@example.com', 'credits' => 10, 'credits_used' => 0]);
        $over->update(['credits_used' => 25]);
        $this->assertSame(0, $manager->recordPayload($over)['attributes']['credits_remaining']);
        $this->assertNull($manager->recordPayload($over->fill(['credits' => null]))['attributes']['credits_remaining']);
        $this->assertNull($manager->recordPayload($over->fill(['credits' => 5, 'credits_used' => 0]))['attributes']['per_used']);

        // Its columns are watched, and its other table too.
        $this->assertContains('credits_used', $manager->watchedAttributes($ann) ?? []);
        $this->assertArrayHasKey(Wallet::class, $manager->relatedWatchers());

        [$valid, $problems] = $this->app->make(RemoteMapping::class)->check([PlainUser::class => config('engagehub.sync.models')[PlainUser::class]]);
        $this->assertArrayHasKey(PlainUser::class, $valid, implode(' ', $problems));
        foreach ([['credits', '%', 'credits_used'], ['credits', '-', 'secret'], ['credits', '-'], ['credits', '-', ['from' => Purchase::class, 'by' => 'buyer_id', 'column' => 'id']]] as $bad) {
            [$valid] = $this->app->make(RemoteMapping::class)->check([PlainUser::class => ['external_id' => 'id', 'map' => ['email' => 'email'], 'attributes' => ['x' => ['calc' => $bad]]]]);
            $this->assertArrayNotHasKey(PlainUser::class, $valid, json_encode($bad));
        }
    }

    public function test_rows_can_match_the_person_on_another_column(): void
    {
        Schema::table('wallets', function (Blueprint $table): void {
            $table->string('owner_email')->nullable();
        });
        config()->set('engagehub.sync.models', [PlainUser::class => ['external_id' => 'id', 'map' => ['email' => 'email'], 'attributes' => [
            'credits_used' => ['from' => Wallet::class, 'by' => 'owner_email', 'column' => 'used', 'key' => 'email'],
        ]]]);
        $ann = PlainUser::query()->create(['id' => 7, 'email' => 'ann@example.com']);
        Wallet::query()->create(['user_id' => 99, 'owner_email' => 'ann@example.com', 'used' => 12]);

        $this->assertSame(12, $this->app->make(EngageHubManager::class)->recordPayload($ann)['attributes']['credits_used']);

        Wallet::observe(RelatedModelObserver::class);
        Queue::fake();
        Wallet::query()->create(['user_id' => 1, 'owner_email' => 'ann@example.com', 'used' => 20]);
        Queue::assertPushed(SyncContactToEngageHub::class, fn ($job) => $job->contact['attributes']['credits_used'] === 20);
    }

    public function test_a_mapping_from_engagehub_may_only_read_offered_tables_and_columns(): void
    {
        $mapping = fn (array $spec) => [PlainUser::class => ['external_id' => 'id', 'map' => ['email' => 'email'], 'attributes' => ['credits_used' => $spec]]];

        [$valid] = $this->app->make(RemoteMapping::class)->check($mapping(['from' => Wallet::class, 'by' => 'user_id', 'column' => 'used']));
        $this->assertArrayHasKey(PlainUser::class, $valid);

        foreach ([
            ['from' => Purchase::class, 'by' => 'buyer_id', 'column' => 'id'],
            ['from' => Wallet::class, 'by' => 'user_id', 'column' => 'secret_balance'],
            ['from' => Wallet::class, 'column' => 'used'],
        ] as $bad) {
            [$valid, $problems] = $this->app->make(RemoteMapping::class)->check($mapping($bad));
            $this->assertArrayNotHasKey(PlainUser::class, $valid, json_encode($bad));
            $this->assertNotEmpty($problems);
        }
    }
}
