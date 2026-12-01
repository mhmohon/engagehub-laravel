<?php

namespace EngageHub\Laravel;

use Composer\InstalledVersions;
use EngageHub\EngageHubClient;
use EngageHub\Laravel\Console\SyncCommand;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Runs a command EngageHub left for this app, whichever way it arrived: pushed
 * to POST /engagehub/commands (RunEngageHubCommand job) or picked up by
 * `engagehub:poll`. A command runs once: a cache lock on its id keeps the
 * pushed run and a poll from both starting it.
 */
class CommandRunner
{
    public const LOCK_SECONDS = 86400;

    /** The least time between two progress reports to EngageHub. */
    public const PROGRESS_SECONDS = 3;

    public function __construct(private Application $app, private EngageHubClient $client) {}

    /**
     * @param  array{id: string, type: string}  $command
     * @return 'done'|'failed'|'skipped'|'unknown'
     */
    public function run(array $command, ?OutputInterface $output = null): string
    {
        // "Set up sync" in EngageHub: a new mapping to keep, a preview to answer, or models to list.
        if ($command['type'] === 'checkin') {
            $this->app->make(Checkin::class)->run(describe: true);

            return 'done';
        }

        if ($command['type'] !== 'backfill') {
            return 'unknown';
        }

        return $this->backfill($command['id'], $output ?? new NullOutput);
    }

    /** @return 'done'|'failed'|'skipped' */
    private function backfill(string $commandId, OutputInterface $output): string
    {
        if (! Cache::add('engagehub:command:'.$commandId, true, self::LOCK_SECONDS)) {
            $output->writeln('This sync is already running or done here.', OutputInterface::VERBOSITY_VERBOSE);

            return 'skipped';
        }

        // Claim it in EngageHub too: the pending command is cleared, so other
        // servers of this app polling it later do not run it again.
        try {
            $this->client->reportSync(['command_id' => $commandId, 'status' => 'running']);
        } catch (Throwable $e) {
            // Not ours to run (superseded) or EngageHub unreachable: let a later poll try again.
            Cache::forget('engagehub:command:'.$commandId);
            $output->writeln('<comment>Could not claim the sync (it may be superseded): '.$e->getMessage().'</comment>');

            return 'skipped';
        }

        $output->writeln('<info>EngageHub requested a sync of existing data. Starting.</info>');

        $sync = $this->app->make(SyncCommand::class);
        $sync->setLaravel($this->app);

        // Progress for EngageHub's progress bar: after a chunk, at most every few seconds.
        $last = 0.0;
        $sync->onProgress(function (array $progress) use ($commandId, &$last): void {
            if (microtime(true) - $last < self::PROGRESS_SECONDS) {
                return;
            }

            $last = microtime(true);

            try {
                $this->client->reportSync(['command_id' => $commandId, 'status' => 'running'] + $progress);
            } catch (Throwable) {
                // Progress is a nicety: the sync goes on.
            }
        });

        try {
            $exit = $sync->run(new ArrayInput([]), $output);

            $this->client->reportSync(['command_id' => $commandId, 'status' => 'done'] + $sync->totals() + $sync->progress() + [
                'message' => $exit === 0 ? null : 'Some records were rejected. See the request log.',
            ]);

            return 'done';
        } catch (Throwable $e) {
            report($e);

            try {
                $this->client->reportSync([
                    'command_id' => $commandId,
                    'status' => 'failed',
                    'message' => mb_substr($e->getMessage(), 0, 1000),
                    'details' => self::details($e, $sync->at()),
                ] + $sync->totals() + $sync->progress());
            } catch (Throwable) {
                // EngageHub is unreachable too; the error is already reported locally.
            }

            $output->writeln('<error>Sync failed: '.$e->getMessage().'</error>');

            return 'failed';
        }
    }

    /**
     * The whole failure for EngageHub's Sync log: the exception, where it was thrown, the row
     * being synced, the SDK version and the stack trace (with causes), up to 20,000 characters.
     */
    public static function details(Throwable $e, ?string $at = null): string
    {
        $base = rtrim(base_path(), '/').'/';
        $lines = [
            'SDK: engagehub/laravel '.self::version().' · PHP '.PHP_VERSION.' · Laravel '.app()->version(),
        ];

        if ($at !== null) {
            $lines[] = "While syncing: {$at}";
        }

        for ($ex = $e, $depth = 0; $ex !== null && $depth < 3; $ex = $ex->getPrevious(), $depth++) {
            $lines[] = '';
            $lines[] = ($depth > 0 ? 'Caused by ' : '').$ex::class.': '.$ex->getMessage();
            $lines[] = 'at '.str_replace($base, '', $ex->getFile()).':'.$ex->getLine();
            $lines[] = str_replace($base, '', $ex->getTraceAsString());
        }

        return mb_substr(implode("\n", $lines), 0, 20000);
    }

    private static function version(): string
    {
        try {
            return InstalledVersions::getPrettyVersion('engagehub/laravel') ?? EngageHubServiceProvider::VERSION;
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
