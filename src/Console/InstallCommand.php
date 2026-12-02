<?php

namespace EngageHub\Laravel\Console;

use EngageHub\EngageHubClient;
use EngageHub\Laravel\EngageHubManager;
use EngageHub\Laravel\EngageHubServiceProvider;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Set the app up from a handoff code (EngageHub: Connect an app → "With your AI tool"): swaps
 * the one-time code for the app's API key, writes ENGAGEHUB_API_KEY and
 * ENGAGEHUB_BASE_URL to .env, publishes the config, then runs engagehub:status, which checks
 * the key and lists the app's models for setup.
 *
 * A code from step 1 is for an app EngageHub hasn't made yet: --about describes it (0.10+), and
 * EngageHub makes the app, and a group for it, when the code is used.
 *
 * The key goes straight into .env and is never printed, so it stays out of terminals, logs and
 * an AI tool's chat.
 */
class InstallCommand extends Command
{
    protected $signature = 'engagehub:install
        {--code= : The handoff code from EngageHub}
        {--url= : EngageHub\'s API address, e.g. https://your-engagehub-host/api/v1}
        {--about= : A new app\'s code: what the app is, as JSON or the path to a JSON file (name, environment, sells, trial, credits, kinds)}';

    protected $description = 'Connect this app to EngageHub with a one-time handoff code';

    public function handle(): int
    {
        $code = trim((string) $this->option('code'));
        $url = rtrim(trim((string) ($this->option('url') ?: config('engagehub.base_url'))), '/');

        if ($code === '' || $url === '') {
            $this->error('Pass both: php artisan engagehub:install --code=<handoff code> --url=<EngageHub API address>');

            return self::INVALID;
        }

        if (! str_starts_with($url, 'https://') && ! str_starts_with($url, 'http://')) {
            $this->error("The API address must start with https://, got \"{$url}\".");

            return self::INVALID;
        }

        $about = $this->about();

        if ($about === false) {
            return self::INVALID;
        }

        // Before the code is used: a code spent on a .env that can't be written is lost.
        $env = $this->laravel->environmentFilePath();

        if (! is_file($env) || ! is_writable($env)) {
            $this->error("Can't write {$env}. Create it (cp .env.example .env) or make it writable, then run this again.");

            return self::FAILURE;
        }

        // The page's checklist: what this app runs, before the code is used (best effort).
        $this->report($url, $code, 'laravel', 'Laravel '.$this->laravel->version().' · PHP '.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION);
        $this->report($url, $code, 'package', 'engagehub/laravel '.EngageHubServiceProvider::VERSION);

        try {
            $response = Http::acceptJson()
                ->withUserAgent('engagehub-laravel/'.EngageHubServiceProvider::VERSION)
                ->timeout(15)
                ->post($url.'/handoff', array_filter(['code' => $code, 'about' => $about]));
        } catch (Throwable $e) {
            $this->error("Could not reach {$url}: {$e->getMessage()}");

            return self::FAILURE;
        }

        if (! $response->successful() || ! is_string($response->json('api_key'))) {
            $this->error((string) ($response->json('message') ?: "EngageHub refused the code (HTTP {$response->status()})."));

            return self::FAILURE;
        }

        $key = (string) $response->json('api_key');
        $baseUrl = (string) ($response->json('base_url') ?: $url);

        $this->writeEnv($env, ['ENGAGEHUB_API_KEY' => $key, 'ENGAGEHUB_BASE_URL' => $baseUrl]);
        $this->components->twoColumnDetail('App', (string) $response->json('connection', '—').' · '.$response->json('group', '—'));
        $this->components->twoColumnDetail('.env', 'ENGAGEHUB_API_KEY and ENGAGEHUB_BASE_URL set');

        if (! is_file(config_path('engagehub.php'))) {
            $this->callSilently('vendor:publish', ['--tag' => 'engagehub-config']);
            $this->components->twoColumnDetail('Config', 'config/engagehub.php published');
        }

        if ($this->laravel->configurationIsCached()) {
            $this->callSilently('config:clear');
            $this->warn('The config was cached; it is cleared now. Run php artisan config:cache again when you deploy.');
        }

        // This process read the old settings at boot: use the new ones for the check below.
        config(['engagehub.api_key' => $key, 'engagehub.base_url' => $baseUrl]);
        $this->laravel->forgetInstance(EngageHubClient::class);
        $this->laravel->forgetInstance(EngageHubManager::class);

        $this->newLine();
        $status = $this->call('engagehub:status');

        // The checklist's last step: what the background work needs here.
        $worker = $this->workerCheck();
        $this->report($baseUrl, $code, 'worker', $worker);
        $this->components->twoColumnDetail('Background work', $worker);

        $this->newLine();
        $this->line('Next: syncing runs in the background, so where the app is deployed it needs:');
        $this->line('  · the scheduler (cron: php artisan schedule:run every minute);');
        $this->line('  · a queue worker that listens to the "'.config('engagehub.queue.name', 'engagehub').'" queue.');
        $this->line('Restart queue workers so they read the new .env (php artisan horizon:terminate or queue:restart).');
        $this->line('Then go back to EngageHub and choose what to sync.');

        return $status;
    }

    /**
     * Tells EngageHub a step is done, for the page's checklist. Best effort: a failure only
     * leaves the page less detailed, so it is never shown here.
     */
    private function report(string $url, string $code, string $step, string $detail): void
    {
        try {
            Http::acceptJson()
                ->withUserAgent('engagehub-laravel/'.EngageHubServiceProvider::VERSION)
                ->timeout(5)
                ->post($url.'/handoff/progress', ['code' => $code, 'step' => $step, 'detail' => mb_substr($detail, 0, 160)]);
        } catch (Throwable) {
            // The page still ticks the step once the app connects.
        }
    }

    /**
     * What syncing in the background needs that this app's config shows: a queue that isn't
     * "sync", and Horizon listening to the EngageHub queue when Horizon is used. The cron can't
     * be seen from here, so it is always named.
     */
    private function workerCheck(): string
    {
        $queue = (string) config('engagehub.queue.name', 'engagehub');
        $connection = (string) (config('engagehub.queue.connection') ?: config('queue.default'));

        if (config('engagehub.dispatch') === 'sync' || $connection === 'sync') {
            return 'Sends inline (no queue worker needed) · needs the schedule:run cron';
        }

        if (class_exists(\Laravel\Horizon\Horizon::class)) {
            $listens = collect((array) config('horizon.environments', []))
                ->flatMap(fn ($supervisors) => collect((array) $supervisors)->flatMap(fn ($s) => (array) ($s['queue'] ?? [])))
                ->merge(collect((array) config('horizon.defaults', []))->flatMap(fn ($s) => (array) ($s['queue'] ?? [])))
                ->contains($queue);

            return $listens
                ? "Horizon listens to {$queue} · needs the schedule:run cron"
                : "Needs: {$queue} in a Horizon supervisor's queues, and the schedule:run cron";
        }

        return "Needs: queue:work --queue=default,{$queue} ({$connection}), and the schedule:run cron";
    }

    /**
     * --about: inline JSON or a JSON file, as an array. Null when not given; false (after saying
     * why) when it isn't a JSON object.
     *
     * @return array<string, mixed>|null|false
     */
    private function about(): array|null|false
    {
        $raw = trim((string) $this->option('about'));

        if ($raw === '') {
            return null;
        }

        if (! str_starts_with($raw, '{') && is_file($raw)) {
            $raw = (string) file_get_contents($raw);
        }

        $about = json_decode($raw, true);

        if (! is_array($about) || array_is_list($about)) {
            $this->error('--about must be a JSON object, e.g. {"name":"Shop","environment":"local",...}, or the path to a file with one.');

            return false;
        }

        return $about;
    }

    /**
     * Set each KEY=value: replace the line when it is there, else add it at the end.
     *
     * @param  array<string, string>  $values
     */
    private function writeEnv(string $path, array $values): void
    {
        $contents = (string) file_get_contents($path);

        foreach ($values as $name => $value) {
            $line = $name.'='.$value;
            $pattern = '/^'.preg_quote($name, '/').'=.*$/m';

            $contents = preg_match($pattern, $contents) === 1
                ? (string) preg_replace($pattern, str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $contents, 1)
                : rtrim($contents, "\n")."\n".$line."\n";
        }

        file_put_contents($path, $contents);
    }
}
