<?php

namespace EngageHub\Laravel\Tests;

use EngageHub\Laravel\Checkin;
use EngageHub\Laravel\Discovery;
use EngageHub\Laravel\EngageHubManager;
use EngageHub\Laravel\RemoteMapping;
use EngageHub\Laravel\Tests\Support\PlainUser;
use EngageHub\Laravel\Tests\Support\Purchase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Set up sync" in EngageHub: the app lists its models (never secrets), keeps the mapping chosen
 * there after checking it, uses it like a config mapping, and answers previews.
 */
class RemoteMappingTest extends TestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $mapping;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::table('users', function (Blueprint $table): void {
            $table->string('password')->nullable();
            $table->string('remember_token')->nullable();
            $table->string('api_key')->nullable();
        });
        Schema::create('purchases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('buyer_id');
            $table->decimal('total', 8, 2);
            $table->string('state');
            $table->text('gateway_payload')->nullable();
            $table->timestamps();
        });

        config()->set('engagehub.discovery.models', [PlainUser::class, Purchase::class]);

        $this->mapping = [
            PlainUser::class => ['external_id' => 'id', 'map' => ['email' => 'email', 'name' => 'name']],
            Purchase::class => [
                'as' => 'payment',
                'external_id' => 'id',
                'contact' => ['from' => 'buyer_id', 'lookup' => PlainUser::class, 'by' => 'id'],
                'map' => ['amount_cents' => 'total|cents', 'status' => 'state'],
                'values' => ['status' => ['done' => 'paid']],
                'defaults' => ['currency' => 'USD'],
            ],
        ];
    }

    protected function tearDown(): void
    {
        RemoteMapping::flush();
        parent::tearDown();
    }

    public function test_discovery_lists_offered_models_without_secret_or_hidden_columns(): void
    {
        $models = collect($this->app->make(Discovery::class)->models())->keyBy('class');

        $users = array_column($models[PlainUser::class]['columns'], 'name');
        $this->assertContains('email', $users);
        $this->assertNotContains('password', $users);
        $this->assertNotContains('remember_token', $users);
        $this->assertNotContains('api_key', $users);

        $this->assertSame('purchases', $models[Purchase::class]['table']);
        $this->assertNotContains('gateway_payload', array_column($models[Purchase::class]['columns'], 'name'));

        config()->set('engagehub.discovery.models', false);
        $this->assertSame([], $this->app->make(Discovery::class)->models());
    }

    public function test_a_mapping_that_reads_secrets_relations_or_unoffered_models_is_refused(): void
    {
        $check = fn (array $mapping) => $this->app->make(RemoteMapping::class)->check([PlainUser::class => $mapping]);

        foreach ([
            ['map' => ['email' => 'password']],
            ['map' => ['email' => 'company.secret']],
            ['map' => ['email' => 'email|shell']],
            ['map' => ['email' => 'email'], 'using' => ['App\\Mapper']],
            ['map' => ['email' => 'email'], 'contact' => ['from' => 'id', 'lookup' => 'App\\Models\\Admin', 'by' => 'id']],
            // Renames and cases read columns too, and are checked the same way.
            ['map' => ['email' => 'email'], 'attributes' => ['token' => 'password']],
            ['map' => ['email' => 'email'], 'attributes' => ['bad name' => 'name']],
            ['map' => ['email' => 'email'], 'cases' => [['when' => ['password' => 'x'], 'map' => []]]],
            ['map' => ['email' => 'email'], 'cases' => [['when' => ['name' => 'x'], 'map' => ['email' => 'company.secret']]]],
        ] as $bad) {
            [$valid, $problems] = $check($bad);
            $this->assertSame([], $valid, json_encode($bad));
            $this->assertCount(1, $problems);
        }

        [$valid] = $this->app->make(RemoteMapping::class)->check(['App\\Models\\Admin' => ['map' => []]]);
        $this->assertSame([], $valid);
    }

    public function test_a_stored_mapping_syncs_like_a_config_one_and_the_config_file_wins(): void
    {
        $problems = $this->app->make(RemoteMapping::class)->store(3, $this->mapping);
        $this->assertSame([], $problems);

        $engagehub = $this->app->make(EngageHubManager::class);
        $this->assertSame([PlainUser::class, Purchase::class], $engagehub->configuredModels());
        $this->assertSame(3, RemoteMapping::version());

        PlainUser::query()->create(['id' => 7, 'email' => 'ann@example.com', 'name' => 'Ann Lee']);
        $purchase = Purchase::query()->create(['buyer_id' => 7, 'total' => '19.99', 'state' => 'done']);

        $payload = $engagehub->recordPayload($purchase);
        $this->assertSame('payment', $engagehub->kindOf($purchase));
        $this->assertSame(['external_id' => '7'], $payload['contact']);
        $this->assertSame([1999, 'paid', 'USD'], [$payload['amount_cents'], $payload['status'], $payload['currency']]);

        // The app's own config mapping is never replaced from EngageHub.
        config()->set('engagehub.sync.models', [PlainUser::class => ['external_id' => 'email']]);
        $this->assertSame(['external_id' => 'email'], $engagehub->mappingFor(PlainUser::class));
        $this->assertSame('payment', $engagehub->mappingFor(Purchase::class)['as']);
    }

    public function test_engagehub_can_take_over_a_kind_the_config_file_maps(): void
    {
        // The app's file maps users, and payments from another table.
        config()->set('engagehub.sync.models', [
            PlainUser::class => ['external_id' => 'id'],
            'App\\Models\\Webhook' => ['as' => 'payment', 'external_id' => 'id'],
        ]);
        $engagehub = $this->app->make(EngageHubManager::class);

        // EngageHub takes payments over with its own table; users stay as the file says.
        $this->app->make(RemoteMapping::class)->store(4, [Purchase::class => $this->mapping[Purchase::class]], ['payment']);

        $this->assertSame([PlainUser::class, Purchase::class], $engagehub->configuredModels());
        $this->assertTrue($engagehub->takenOver('App\\Models\\Webhook'));
        $this->assertFalse($engagehub->takenOver(PlainUser::class));
        $this->assertSame(['external_id' => 'id'], $engagehub->mappingFor(PlainUser::class));
        $this->assertSame('payment', $engagehub->mappingFor(Purchase::class)['as']);
    }

    public function test_a_preview_shows_rows_as_engagehub_would_get_them_without_saving_the_mapping(): void
    {
        PlainUser::query()->create(['id' => 7, 'email' => 'ann@example.com', 'name' => 'Ann Lee']);
        Purchase::query()->create(['buyer_id' => 7, 'total' => '5.00', 'state' => 'done']);

        $result = $this->app->make(Checkin::class)->preview(['class' => Purchase::class, 'models' => $this->mapping]);

        $this->assertCount(1, $result['rows']);
        $this->assertSame(500, $result['rows'][0]['amount_cents']);
        $this->assertSame([], RemoteMapping::models(), 'a preview stores nothing');

        $refused = $this->app->make(Checkin::class)->preview(['class' => Purchase::class, 'models' => [Purchase::class => ['as' => 'payment', 'map' => ['amount_cents' => 'gateway_payload']]]]);
        $this->assertArrayHasKey('error', $refused);
    }

    public function test_a_model_mapped_in_config_previews_under_that_mapping(): void
    {
        config()->set('engagehub.sync.models', [PlainUser::class => ['external_id' => 'id', 'map' => ['email' => 'email', 'name' => 'name']]]);
        PlainUser::query()->create(['id' => 7, 'email' => 'ann@example.com', 'name' => 'Ann Lee']);

        // EngageHub sends no mapping of its own for it: the app's config already has one.
        $result = $this->app->make(Checkin::class)->preview(['class' => PlainUser::class, 'models' => []]);

        $this->assertCount(1, $result['rows']);
        $this->assertSame('ann@example.com', $result['rows'][0]['email']);

        $this->assertArrayHasKey('error', $this->app->make(Checkin::class)->preview(['class' => Purchase::class, 'models' => []]));
    }

    public function test_discovery_sends_what_the_config_maps_without_defaults_or_mappers(): void
    {
        config()->set('engagehub.sync.models', [Purchase::class => [
            'as' => 'payment',
            'contact' => ['from' => 'buyer_id', 'lookup' => PlainUser::class, 'by' => 'id'],
            'map' => ['amount_cents' => 'total|cents', 'status' => 'state'],
            'values' => ['status' => ['done' => 'paid']],
            'defaults' => ['currency' => 'USD'],
            'attributes' => ['state', 'refund_total' => 'total'],
            'only' => ['state' => ['done', 'refunded']],
            'cases' => [['when' => ['state' => 'trial'], 'map' => ['amount_cents' => null], 'defaults' => ['trial_days' => 7, 'note' => 'x']]],
        ]]);

        $purchase = collect($this->app->make(Discovery::class)->models())->firstWhere('class', Purchase::class);

        $this->assertSame('payment', $purchase['kind']);
        $this->assertSame([
            'map' => ['amount_cents' => 'total|cents', 'status' => 'state'],
            'values' => ['status' => ['done' => 'paid']],
            'attributes' => [['column' => 'state', 'name' => 'state'], ['column' => 'total', 'name' => 'refund_total']],
            'only' => ['state' => ['done', 'refunded']],
            'contact' => 'buyer_id',
            'cases' => [['when' => ['state' => 'trial'], 'map' => ['amount_cents' => null], 'values' => [], 'trial_days' => 7]],
        ], $purchase['config']);
        $this->assertArrayNotHasKey('config', collect($this->app->make(Discovery::class)->models())->firstWhere('class', PlainUser::class));
    }

    public function test_a_check_in_lists_models_keeps_a_new_mapping_and_answers_a_preview(): void
    {
        PlainUser::query()->create(['id' => 7, 'email' => 'ann@example.com', 'name' => 'Ann Lee']);
        $this->transport
            ->queueJson(200, ['ok' => true])
            ->queueJson(200, [
                'connection' => ['id' => 1],
                'pending_command' => null,
                'mapping' => ['version' => 2, 'models' => $this->mapping],
                'preview' => ['id' => 'pv-1', 'class' => PlainUser::class, 'models' => $this->mapping],
            ])
            ->queueJson(200, ['ok' => true])
            ->queueJson(200, ['ok' => true]);

        $this->app->make(Checkin::class)->run();

        $calls = array_map(fn ($r) => $r['method'].' '.substr($r['url'], strlen('https://engagehub.test/api/v1')), $this->transport->requests);
        $this->assertSame(['PUT /connection/schema', 'GET /connection', 'PUT /connection/schema', 'POST /connection/previews'], $calls);

        $schema = json_decode($this->transport->requests[2]['body'], true);
        $this->assertSame(['version' => 2, 'problems' => []], $schema['mapping']);
        $this->assertContains(Purchase::class, array_column($schema['models'], 'class'));

        $this->assertSame(2, RemoteMapping::version());
        $this->assertSame(['id' => 'pv-1', 'rows' => [['external_id' => '7', 'email' => 'ann@example.com', 'first_name' => 'Ann', 'last_name' => 'Lee']]], array_map(
            fn ($v) => is_array($v) ? array_map(fn ($row) => array_diff_key($row, ['created_at' => 1, 'updated_at' => 1]), $v) : $v,
            $this->transport->lastJson(),
        ));
    }
}
