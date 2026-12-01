<?php

namespace EngageHub\Laravel;

use Illuminate\Database\Eloquent\Model;

/**
 * Watches a table another model reads attributes from ('attributes' => ['credits_used' =>
 * ['from' => Wallet::class, 'by' => 'user_id', 'column' => 'used']]): when one of its rows is
 * added, changed or removed, the person it belongs to is synced again.
 */
class RelatedModelObserver
{
    public function __construct(private readonly EngageHubManager $manager) {}

    public function created(Model $row): void
    {
        $this->touch($row, true);
    }

    public function updated(Model $row): void
    {
        $this->touch($row, false);
    }

    public function deleted(Model $row): void
    {
        $this->touch($row, true);
    }

    /** @param  bool  $whole  the row came or went, so whatever it holds changed */
    private function touch(Model $row, bool $whole): void
    {
        if (! $this->manager->enabled()) {
            return;
        }

        $owners = [];

        foreach ($this->manager->relatedWatchers()[$row::class] ?? [] as $watch) {
            if (! $whole && ! $row->wasChanged([$watch['column'], $watch['by']])) {
                continue;
            }

            /** @var class-string<Model> $class */
            $class = $watch['class'];
            $key = $watch['key'] ?? (new $class)->getKeyName();

            // The person it belongs to now, and the one it moved away from.
            foreach ([$row->getAttribute($watch['by']), $row->wasChanged($watch['by']) ? $row->getOriginal($watch['by']) : null] as $value) {
                if ($value !== null) {
                    $owners["{$class}|{$key}|{$value}"] = [$class, $key, $value];
                }
            }
        }

        // Each person once, however many of their attributes this table holds.
        foreach ($owners as [$class, $key, $value]) {
            $owner = $class::query()->where($key, $value)->first();

            if ($owner !== null && $this->manager->shouldSync($owner)) {
                $this->manager->sync($owner);
            }
        }
    }
}
