<?php

namespace EngageHub\Laravel\Tests;

use EngageHub\Laravel\Checkin;
use EngageHub\Laravel\Survey;
use EngageHub\Laravel\Tests\Support\Membership;
use EngageHub\Laravel\Tests\Support\Package;
use EngageHub\Laravel\Tests\Support\PlainUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** "Check what we found": the app answers with summaries of its data, never rows of people. */
class SurveyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('memberships', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('member_id');
            $t->unsignedBigInteger('package_id')->nullable();
            $t->string('state');
            $t->timestamp('starts_on')->nullable();
            $t->timestamp('renews_on')->nullable();
            $t->timestamps();
        });
        Schema::create('packages', function (Blueprint $t): void {
            $t->id();
            $t->string('title');
            $t->string('kind')->nullable();
        });

        config()->set('engagehub.discovery.models', [PlainUser::class, Membership::class, Package::class]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('memberships');
        Schema::dropIfExists('packages');

        parent::tearDown();
    }

    public function test_it_counts_values_measures_spans_and_lists_small_tables(): void
    {
        Package::create(['title' => 'Free trial', 'kind' => 'free']);
        Package::create(['title' => 'Pro', 'kind' => 'monthly']);

        foreach ([['live', 1, 7], ['live', 1, 7], ['stopped', 1, 7], ['live', 2, 30]] as $i => [$state, $package, $days]) {
            Membership::create(['member_id' => $i + 1, 'package_id' => $package, 'state' => $state, 'starts_on' => '2026-11-01 10:00:00', 'renews_on' => now()->setDate(2026, 11, 1)->setTime(10, 0)->addDays($days)]);
        }

        $answer = $this->app->make(Survey::class)->answer([
            'values' => [['class' => Membership::class, 'column' => 'state'], ['class' => Package::class, 'column' => 'kind']],
            'spans' => [['class' => Membership::class, 'from' => 'starts_on', 'to' => 'renews_on', 'by' => 'package_id']],
            'records' => [['class' => Package::class, 'columns' => ['title', 'kind']]],
            'counts' => [Membership::class],
        ]);

        $this->assertSame(['many' => false, 'list' => [['live', 3], ['stopped', 1]]], $answer['values'][Membership::class.'.state']);
        $this->assertSame(['rows' => 3, 'min_days' => 7.0, 'max_days' => 7.0], $answer['spans'][Membership::class.'.package_id']['1']);
        $this->assertSame(30.0, $answer['spans'][Membership::class.'.package_id']['2']['max_days']);
        $this->assertSame([['id' => 1, 'title' => 'Free trial', 'kind' => 'free'], ['id' => 2, 'title' => 'Pro', 'kind' => 'monthly']], $answer['records'][Package::class]['list']);
        $this->assertSame([Membership::class => 4], $answer['counts']);
        $this->assertSame([], $answer['refused']);
    }

    public function test_personal_columns_secrets_and_unlisted_models_are_refused_and_long_lists_say_many(): void
    {
        foreach (range(1, 31) as $i) {
            PlainUser::create(['email' => "u{$i}@example.com", 'role' => "r{$i}"]);
        }

        $answer = $this->app->make(Survey::class)->answer([
            'values' => [
                ['class' => PlainUser::class, 'column' => 'email'],
                ['class' => PlainUser::class, 'column' => 'name'],
                ['class' => PlainUser::class, 'column' => 'password'],
                ['class' => 'App\\Models\\Admin', 'column' => 'role'],
                ['class' => PlainUser::class, 'column' => 'role'],
            ],
            'records' => [['class' => PlainUser::class, 'columns' => ['email']]],
        ]);

        $this->assertSame([PlainUser::class.'.role'], array_keys($answer['values']));
        $this->assertSame(['many' => true, 'list' => []], $answer['values'][PlainUser::class.'.role']);
        $this->assertSame([], $answer['records']);
        $this->assertCount(5, $answer['refused']);
    }

    public function test_a_check_in_answers_a_survey_once(): void
    {
        $this->transport
            ->queueJson(200, ['ok' => true])
            ->queueJson(200, ['connection' => ['id' => 1], 'pending_command' => null, 'survey' => ['id' => 'sv-1', 'ask' => ['counts' => [Package::class]]]])
            ->queueJson(200, ['ok' => true]);

        $this->app->make(Checkin::class)->run();

        $this->assertSame('POST', $this->transport->requests[2]['method']);
        $this->assertStringEndsWith('/connection/surveys', $this->transport->requests[2]['url']);
        $this->assertSame(['id' => 'sv-1', 'values' => [], 'spans' => [], 'records' => [], 'counts' => [Package::class => 0], 'refused' => []], $this->transport->lastJson());
    }
}
