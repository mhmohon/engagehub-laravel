<?php

namespace EngageHub\Laravel;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * What EngageHub's "Set up sync" screen may offer: the app's Eloquent models with their table and
 * columns (names and types only, never values). Secret-looking columns and the model's $hidden
 * ones are never listed, so they can never be mapped (RemoteMapping refuses them too).
 *
 * Which models: engagehub.discovery.models — null lists every model under app/Models (and models
 * directly in app/ for older apps), a list names them, false turns discovery off.
 */
class Discovery
{
    /** Column names never offered, whatever the model says. */
    public const SECRET = '/(pass(word)?|secret|token|remember|api_?key|private|two_factor|2fa|otp|salt|hash|credential|card_?(number|no)|cvv|cvc|iban|ssn|pin)(_|$)/i';

    /** @var array<class-string, list<array{name: string, type: string}>> */
    private array $columns = [];

    /**
     * @return list<array{class: class-string, name: string, table: string, key: string, kind: string|null, columns: list<array{name: string, type: string}>}>
     */
    public function models(): array
    {
        $out = [];

        foreach ($this->classes() as $class) {
            try {
                $model = new $class;
                $columns = $this->columns($class);
            } catch (Throwable) {
                continue;
            }

            if ($columns === []) {
                continue;
            }

            $out[] = [
                'class' => $class,
                'name' => class_basename($class),
                'table' => $model->getTable(),
                'key' => $model->getKeyName(),
                // Mapped in config/engagehub.php: the file wins, EngageHub shows it as set.
                'kind' => $this->configuredKind($class),
                'columns' => $columns,
            ] + (($config = $this->configSummary($class)) !== null ? ['config' => $config] : []);
        }

        return $out;
    }

    /** Whether $class may be read through a mapping from EngageHub. */
    public function allows(string $class): bool
    {
        return in_array($class, $this->classes(), true);
    }

    /**
     * The columns of $class that may be mapped.
     *
     * @return list<array{name: string, type: string}>
     */
    public function columns(string $class): array
    {
        if (isset($this->columns[$class])) {
            return $this->columns[$class];
        }

        /** @var Model $model */
        $model = new $class;
        $schema = Schema::connection($model->getConnectionName());
        $hidden = array_map('strtolower', $model->getHidden());

        $raw = method_exists($schema, 'getColumns')
            ? array_map(fn (array $c) => ['name' => (string) $c['name'], 'type' => (string) ($c['type_name'] ?? $c['type'] ?? '')], $schema->getColumns($model->getTable()))
            : array_map(fn (string $c) => ['name' => $c, 'type' => ''], $schema->getColumnListing($model->getTable()));

        return $this->columns[$class] = array_values(array_filter(
            $raw,
            fn (array $c) => preg_match(self::SECRET, $c['name']) !== 1 && ! in_array(strtolower($c['name']), $hidden, true),
        ));
    }

    /** Whether $column of $class may be mapped. */
    public function hasColumn(string $class, string $column): bool
    {
        return in_array($column, array_column($this->columns($class), 'name'), true);
    }

    /** @return list<class-string<Model>> */
    public function classes(): array
    {
        $setting = config('engagehub.discovery.models');

        if ($setting === false) {
            return [];
        }

        $classes = is_array($setting) ? array_values($setting) : $this->scan();

        return array_values(array_filter($classes, fn ($class) => is_string($class) && class_exists($class)
            && is_subclass_of($class, Model::class) && ! (new ReflectionClass($class))->isAbstract()));
    }

    /** @return list<string> */
    private function scan(): array
    {
        $classes = [];
        $namespace = rtrim(app()->getNamespace(), '\\');
        $roots = array_filter([app_path('Models') => true, app_path() => false], fn ($deep, $path) => is_dir($path), ARRAY_FILTER_USE_BOTH);

        foreach ($roots as $path => $deep) {
            $finder = Finder::create()->files()->name('*.php')->in($path);

            if (! $deep) {
                $finder->depth(0);
            }

            foreach ($finder as $file) {
                $relative = Str::of($file->getRealPath())->after(realpath(app_path()).DIRECTORY_SEPARATOR)->beforeLast('.php')->replace(DIRECTORY_SEPARATOR, '\\');
                $classes[] = $namespace.'\\'.$relative;
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * What config/engagehub.php maps for $class, so EngageHub can show it as "Set in the app":
     * column names and value words only. Defaults (other than a trial's length), mappers and
     * lookups' targets are left out.
     *
     * @return array<string, mixed>|null
     */
    private function configSummary(string $class): ?array
    {
        $mapping = ((array) config('engagehub.sync.models'))[$class] ?? null;

        if (! is_array($mapping)) {
            return null;
        }

        $strings = fn (mixed $list): array => array_map('strval', array_filter((array) $list, fn ($v) => is_scalar($v) || $v === null));
        $values = function (mixed $values) use ($strings): array {
            $out = [];
            foreach ((array) $values as $field => $map) {
                $out[(string) $field] = $strings($map);
            }

            return $out;
        };
        $ref = fn (mixed $ref): ?string => is_string($ref) ? $ref : (is_array($ref) && isset($ref['from']) && is_string($ref['from']) ? $ref['from'] : null);

        $attributes = [];
        foreach (EngageHubManager::attributeColumns($mapping) as $name => $column) {
            $attributes[] = ['column' => $column, 'name' => $name];
        }
        // From another table: shown as table.column; worked out: shown as its sum.
        $label = function (mixed $side): string {
            if (($spec = EngageHubManager::relatedSpec($side)) !== null) {
                $table = class_exists($spec['from']) ? (new $spec['from'])->getTable() : class_basename($spec['from']);

                return ($spec['sum'] ? 'sum of ' : '')."{$table}.{$spec['column']}";
            }

            return is_scalar($side) ? (string) $side : '?';
        };
        foreach (EngageHubManager::relatedAttributes($mapping) as $name => $spec) {
            $attributes[] = ['column' => $label($spec), 'name' => $name];
        }
        foreach (EngageHubManager::calcAttributes($mapping) as $name => $calc) {
            $sign = ['+' => '+', '-' => '−', '*' => '×', '/' => '÷'][$calc['op']];
            $attributes[] = ['column' => "{$label($calc['a'])} {$sign} {$label($calc['b'])}", 'name' => $name];
        }

        $cases = [];
        foreach (array_slice((array) ($mapping['cases'] ?? []), 0, 12) as $case) {
            if (is_array($case)) {
                $cases[] = [
                    'when' => $strings($case['when'] ?? []),
                    'map' => array_map(fn ($v) => is_string($v) ? $v : null, (array) ($case['map'] ?? [])),
                    'values' => $values($case['values'] ?? []),
                    'trial_days' => is_numeric($case['defaults']['trial_days'] ?? null) ? (int) $case['defaults']['trial_days'] : null,
                ];
            }
        }

        return array_filter([
            'map' => array_map(fn ($v) => is_string($v) ? $v : null, (array) ($mapping['map'] ?? [])),
            'values' => $values($mapping['values'] ?? []),
            'attributes' => $attributes,
            'only' => $values($mapping['only'] ?? []),
            'unsubscribed' => is_string($mapping['unsubscribed'] ?? null) ? $mapping['unsubscribed'] : null,
            'contact' => $ref($mapping['contact'] ?? null),
            'plan' => $ref($mapping['plan'] ?? null),
            'cases' => $cases,
        ], fn ($v) => $v !== null && $v !== []);
    }

    private function configuredKind(string $class): ?string
    {
        $configured = (array) config('engagehub.sync.models');

        if (in_array($class, $configured, true)) {
            return 'contact';
        }

        return isset($configured[$class]) ? (string) (($configured[$class]['as'] ?? null) ?: 'contact') : null;
    }
}
