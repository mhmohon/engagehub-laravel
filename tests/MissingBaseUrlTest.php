<?php

namespace EngageHub\Laravel\Tests;

use EngageHub\Laravel\EngageHubManager;
use EngageHub\Laravel\Jobs\SyncContactToEngageHub;

/** Without ENGAGEHUB_BASE_URL the SDK stays off and says why, instead of sending to a placeholder host. */
class MissingBaseUrlTest extends TestCase
{
    public function test_the_package_default_has_no_base_url(): void
    {
        $defaults = require __DIR__.'/../config/engagehub.php';

        $this->assertNull($defaults['base_url']);
    }

    public function test_a_missing_base_url_turns_the_sdk_off_and_names_the_setting(): void
    {
        config()->set('engagehub.base_url', null);
        $manager = app(EngageHubManager::class);

        $this->assertFalse($manager->enabled());
        $this->assertSame('ENGAGEHUB_BASE_URL', $manager->missingSetting());

        $this->artisan('engagehub:status')
            ->expectsOutputToContain('ENGAGEHUB_BASE_URL is not set')
            ->assertFailed();
    }

    public function test_a_queued_sync_in_a_worker_without_the_url_fails_with_that_message(): void
    {
        config()->set('engagehub.base_url', '');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ENGAGEHUB_BASE_URL is not set');

        app()->call([new SyncContactToEngageHub(['external_id' => '711', 'email' => 'a@b.test']), 'handle']);
    }
}
