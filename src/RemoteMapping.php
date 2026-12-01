<?php

namespace EngageHub\Laravel;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The model mapping chosen in EngageHub ("Set up sync"), in the same shape as
 * engagehub.sync.models. It is fetched on the check-in (engagehub:poll or a pushed command),
 * checked here, and kept in the cache for every process to read. config/engagehub.php wins for
 * any model it maps.
 *
 * What EngageHub may ask for is limited: only models Discovery offers, only their listed columns
 * (secrets are never listed), plain column names (no relation paths, which could call methods),
 * known pipes, and lookups into other offered models. Anything else drops that model's mapping.
 * Attributes may be renamed (['credits_remaining' => 'balance']); the source is still a column.
 */
class RemoteMapping
{
    public const PIPES = ['cents', 'divide', 'multiply', 'prefix', 'upper', 'lower'];

    private const KINDS = ['contact', 'plan', 'subscription', 'payment'];

    /** An attribute's name in EngageHub (the API's rule for attribute keys). */
    private const ATTRIBUTE_NAME = '/^[A-Za-z][A-Za-z0-9_]{0,63}$/';

    /** @var array{version: int, models: array<string, array<string, mixed>>}|null */
    private static ?array $loaded = null;

    /** Long-running workers read the cache again after this many seconds. */
    private const RELOAD_SECONDS = 60;

    private static int $loadedAt = 0;

    public function __construct(private readonly Discovery $discovery) {}

    public static function cacheKey(): string
    {
        return 'engagehub:mapping:'.substr(sha1((string) config('engagehub.api_key').'|'.config('engagehub.base_url')), 0, 16);
    }

    /**
     * The stored mapping: class => mapping. Empty when there is none or the cache cannot be read.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function models(): array
    {
        return self::stored()['models'];
    }

    public static function version(): int
    {
        return self::stored()['version'];
    }

    /**
     * Kinds EngageHub took over from config/engagehub.php ("Change here" on Set up sync): the
     * file's models of these kinds are left alone and the EngageHub mapping is used instead.
     *
     * @return list<string>
     */
    public static function takeover(): array
    {
        return self::stored()['takeover'];
    }

    /** Forget what this process read, e.g. after a new mapping was stored. */
    public static function flush(): void
    {
        self::$loaded = null;
    }

    /**
     * Keep a mapping EngageHub sent. Returns the problems found (models left out), if any.
     *
     * @param  array<string, mixed>  $models
     * @param  list<string>  $takeover  kinds whose config/engagehub.php entries this replaces
     * @return list<string>
     */
    public function store(int $version, array $models, array $takeover = []): array
    {
        [$valid, $problems] = $this->check($models);
        $takeover = array_values(array_intersect(self::KINDS, array_map('strval', $takeover)));

        Cache::forever(self::cacheKey(), ['version' => $version, 'models' => $valid, 'takeover' => $takeover]);
        self::$loaded = null;

        foreach ($problems as $problem) {
            Log::warning('EngageHub mapping: '.$problem);
        }

        return $problems;
    }

    /**
     * The mappings that pass, and why the others did not.
     *
     * @param  array<string, mixed>  $models
     * @return array{0: array<string, array<string, mixed>>, 1: list<string>}
     */
    public function check(array $models): array
    {
        $valid = [];
        $problems = [];

        foreach ($models as $class => $mapping) {
            $problem = is_array($mapping) ? $this->problem((string) $class, $mapping) : 'is not a mapping';

            if ($problem === null) {
                $valid[(string) $class] = $mapping;
            } else {
                $problems[] = "{$class} {$problem}";
            }
        }

        return [$valid, $problems];
    }

    /** @param  array<string, mixed>  $mapping */
    private function problem(string $class, array $mapping): ?string
    {
        if (! $this->discovery->allows($class)) {
            return 'is not a model this app offers (engagehub.discovery.models)';
        }

        $kind = (string) ($mapping['as'] ?? 'contact');

        if (! in_array($kind, self::KINDS, true)) {
            return "has an unknown kind \"{$kind}\"";
        }

        // Mappers and computed fields stay in the app's own code.
        foreach (['using', 'watch'] as $key) {
            if (isset($mapping[$key])) {
                return "uses '{$key}', which only config/engagehub.php may set";
            }
        }

        foreach (array_keys((array) ($mapping['attributes'] ?? [])) as $name) {
            if (is_string($name) && preg_match(self::ATTRIBUTE_NAME, $name) !== 1) {
                return "names an attribute \"{$name}\", which is not a valid attribute name";
            }
        }

        $columns = [
            $mapping['external_id'] ?? null,
            ...array_values((array) ($mapping['map'] ?? [])),
            // Renamed or not, each attribute's source must be one of the model's offered columns.
            ...array_values((array) ($mapping['attributes'] ?? [])),
            ...array_keys((array) ($mapping['only'] ?? [])),
            $mapping['unsubscribed'] ?? null,
        ];

        foreach (array_filter($columns, fn ($c) => $c !== null) as $source) {
            if (($bad = $this->badSource($class, $source)) !== null) {
                return $bad;
            }
        }

        foreach (['contact', 'plan', 'subscription'] as $ref) {
            if (isset($mapping[$ref]) && ($bad = $this->badReference($class, $mapping[$ref])) !== null) {
                return $bad;
            }
        }

        foreach (['values', 'defaults'] as $key) {
            foreach ((array) ($mapping[$key] ?? []) as $field => $value) {
                $flat = is_array($value) ? $value : [$value];

                foreach ($flat as $scalar) {
                    if ($scalar !== null && ! is_scalar($scalar)) {
                        return "has a non-scalar value in '{$key}.{$field}'";
                    }
                }
            }
        }

        return null;
    }

    private function badSource(string $class, mixed $source): ?string
    {
        if (! is_string($source)) {
            return 'maps something that is not a column name';
        }

        $pipes = explode('|', $source);
        $column = (string) array_shift($pipes);

        if (! $this->discovery->hasColumn($class, $column)) {
            return "maps \"{$column}\", which is not one of its offered columns";
        }

        foreach ($pipes as $pipe) {
            [$name, $argument] = explode(':', $pipe, 2) + [1 => null];

            if (! in_array($name, self::PIPES, true)) {
                return "uses an unknown pipe \"{$name}\"";
            }

            if (in_array($name, ['divide', 'multiply'], true) && $argument !== null && ! is_numeric($argument) && ! $this->discovery->hasColumn($class, $argument)) {
                return "divides or multiplies by \"{$argument}\", which is not one of its offered columns";
            }
        }

        return null;
    }

    private function badReference(string $class, mixed $ref): ?string
    {
        if (is_string($ref)) {
            return $this->discovery->hasColumn($class, $ref) ? null : "refers through \"{$ref}\", which is not one of its offered columns";
        }

        if (! is_array($ref) || ! isset($ref['from'], $ref['lookup']) || ! is_string($ref['from']) || ! is_string($ref['lookup'])) {
            return 'has a reference that is not a column or a lookup';
        }

        if (! $this->discovery->hasColumn($class, $ref['from'])) {
            return "looks up from \"{$ref['from']}\", which is not one of its offered columns";
        }

        if (! $this->discovery->allows($ref['lookup']) || ! is_subclass_of($ref['lookup'], Model::class)) {
            return "looks up {$ref['lookup']}, which is not a model this app offers";
        }

        $by = $ref['by'] ?? $ref['from'];

        return is_string($by) && $this->discovery->hasColumn($ref['lookup'], $by) ? null : "looks up by \"{$by}\", which is not an offered column of {$ref['lookup']}";
    }

    /** @return array{version: int, models: array<string, array<string, mixed>>, takeover: list<string>} */
    private static function stored(): array
    {
        if (self::$loaded !== null && time() - self::$loadedAt < self::RELOAD_SECONDS) {
            return self::$loaded;
        }

        self::$loadedAt = time();

        try {
            $value = config('engagehub.enabled') && config('engagehub.api_key') ? Cache::get(self::cacheKey()) : null;
        } catch (Throwable) {
            $value = null;
        }

        return self::$loaded = is_array($value) && isset($value['models']) && is_array($value['models'])
            ? ['version' => (int) ($value['version'] ?? 0), 'models' => $value['models'], 'takeover' => array_values((array) ($value['takeover'] ?? []))]
            : ['version' => 0, 'models' => [], 'takeover' => []];
    }
}
