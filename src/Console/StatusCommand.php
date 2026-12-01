<?php

namespace EngageHub\Laravel\Console;

use EngageHub\Exceptions\EngageHubException;
use EngageHub\Laravel\Checkin;
use EngageHub\Laravel\Discovery;
use EngageHub\Laravel\EngageHubManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * Connectivity check: verifies the configured key against GET /ping and
 * prints what it is allowed to do, then checks in once (lists the app's tables).
 */
class StatusCommand extends Command
{
    protected $signature = 'engagehub:status';

    protected $description = 'Verify the EngageHub connection and show the API key\'s group, connection and scopes';

    protected $aliases = ['engagehub:test'];

    public function handle(EngageHubManager $engagehub): int
    {
        if (! $engagehub->enabled()) {
            $this->error($engagehub->disabledReason());

            return self::FAILURE;
        }

        try {
            $info = $engagehub->status();
        } catch (EngageHubException $e) {
            $this->error('EngageHub connection failed: '.$e->getMessage());
            $this->line('base_url: '.config('engagehub.base_url'));

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('Group', (string) ($info['group']['name'] ?? '—').' ('.($info['group']['slug'] ?? '—').')');
        $this->components->twoColumnDetail('Connection', (string) ($info['connection']['name'] ?? '—').' · '.($info['connection']['environment'] ?? '—'));
        $this->components->twoColumnDetail('API key', (string) ($info['key']['name'] ?? '—').' ('.($info['key']['prefix'] ?? '—').'…)');
        $this->components->twoColumnDetail('Scopes', implode(', ', (array) ($info['scopes'] ?? [])) ?: '—');
        $this->components->twoColumnDetail('Base URL', (string) config('engagehub.base_url'));
        $this->components->twoColumnDetail('Dispatch', (string) config('engagehub.dispatch'));

        $this->info('Connection OK.');

        // One check-in too: the app lists its tables for "Set up sync" in EngageHub, takes a new
        // mapping, and answers a waiting preview or survey, so setup goes on without the scheduler.
        try {
            $this->laravel->make(Checkin::class)->run(describe: true);
            $this->components->twoColumnDetail('Tables listed', (string) count($this->laravel->make(Discovery::class)->models()));
        } catch (Throwable $e) {
            $this->warn('Could not check in: '.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
