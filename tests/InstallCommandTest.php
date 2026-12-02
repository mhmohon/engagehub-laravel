<?php

namespace EngageHub\Laravel\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class InstallCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/eh-install-'.uniqid();
        mkdir($this->dir);
        file_put_contents($this->dir.'/.env', "APP_NAME=Shop\nENGAGEHUB_API_KEY=old\n");
        $this->app->useEnvironmentPath($this->dir);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir.'/.env');
        @rmdir($this->dir);
        // The command publishes the config into Testbench's app.
        @unlink(config_path('engagehub.php'));

        parent::tearDown();
    }

    public function test_the_code_becomes_the_key_in_env_and_the_connection_is_checked(): void
    {
        Http::fake(['engagehub.test/api/v1/handoff' => Http::response([
            'api_key' => 'eh_live_new_secret',
            'base_url' => 'https://engagehub.test/api/v1',
            'connection' => 'Shop',
            'group' => 'Shop',
        ])]);
        // engagehub:status: the ping, then the check-in.
        $this->transport->queueJson(200, ['ok' => true, 'group' => ['slug' => 'shop', 'name' => 'Shop'], 'scopes' => ['contacts:write']]);
        $this->transport->queueJson(200, ['ok' => true]);

        $this->artisan('engagehub:install', ['--code' => 'hnd_abc', '--url' => 'https://engagehub.test/api/v1'])
            ->expectsOutputToContain('Connection OK.')
            ->doesntExpectOutputToContain('eh_live_new_secret')
            ->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r->url() === 'https://engagehub.test/api/v1/handoff' && $r['code'] === 'hnd_abc');
        // The page's checklist: versions before the code is used, the background work after.
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/handoff/progress') && $r['step'] === 'laravel' && str_starts_with($r['detail'], 'Laravel '));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/handoff/progress') && $r['step'] === 'package' && $r['detail'] === 'engagehub/laravel '.\EngageHub\Laravel\EngageHubServiceProvider::VERSION);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/handoff/progress') && $r['step'] === 'worker' && str_contains($r['detail'], 'schedule:run'));

        $env = (string) file_get_contents($this->dir.'/.env');
        $this->assertStringContainsString("ENGAGEHUB_API_KEY=eh_live_new_secret\n", $env);
        $this->assertStringContainsString("ENGAGEHUB_BASE_URL=https://engagehub.test/api/v1\n", $env);
        $this->assertStringNotContainsString('=old', $env);
        $this->assertStringContainsString('APP_NAME=Shop', $env);
    }

    public function test_a_used_or_expired_code_says_so_and_leaves_env_alone(): void
    {
        Http::fake(['*' => Http::response(['message' => 'This handoff code has expired or was already used.'], 410)]);

        $this->artisan('engagehub:install', ['--code' => 'hnd_old', '--url' => 'https://engagehub.test/api/v1'])
            ->expectsOutputToContain('expired or was already used')
            ->assertFailed();

        $this->assertSame("APP_NAME=Shop\nENGAGEHUB_API_KEY=old\n", file_get_contents($this->dir.'/.env'));
    }

    public function test_a_new_apps_description_is_sent_inline_or_from_a_file(): void
    {
        Http::fake(['engagehub.test/api/v1/handoff' => Http::response([
            'api_key' => 'eh_live_new_secret',
            'base_url' => 'https://engagehub.test/api/v1',
            'connection' => 'Shop 2',
            'group' => 'Shop 2',
        ])]);
        $this->transport->queueJson(200, ['ok' => true, 'group' => ['slug' => 'shop-2', 'name' => 'Shop 2'], 'scopes' => ['contacts:write']]);
        $this->transport->queueJson(200, ['ok' => true]);
        $file = $this->dir.'/about.json';
        file_put_contents($file, '{"name":"Shop","environment":"local","sells":["subscriptions"]}');

        $this->artisan('engagehub:install', ['--code' => 'hnd_abc', '--url' => 'https://engagehub.test/api/v1', '--about' => $file])
            ->expectsOutputToContain('Shop 2')
            ->assertSuccessful();
        unlink($file);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/handoff') && $r['about'] === ['name' => 'Shop', 'environment' => 'local', 'sells' => ['subscriptions']]);
    }

    public function test_a_description_that_isnt_json_stops_before_the_code_is_used(): void
    {
        Http::fake();

        $this->artisan('engagehub:install', ['--code' => 'hnd_abc', '--url' => 'https://engagehub.test/api/v1', '--about' => '{name: Shop}'])
            ->expectsOutputToContain('--about must be a JSON object')
            ->assertExitCode(2);

        Http::assertNothingSent();
    }

    public function test_no_env_file_stops_before_the_code_is_used(): void
    {
        unlink($this->dir.'/.env');
        Http::fake();

        $this->artisan('engagehub:install', ['--code' => 'hnd_abc', '--url' => 'https://engagehub.test/api/v1'])
            ->expectsOutputToContain("Can't write")
            ->assertFailed();

        Http::assertNothingSent();
    }
}
