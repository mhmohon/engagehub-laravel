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
            ];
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

    private function configuredKind(string $class): ?string
    {
        $configured = (array) config('engagehub.sync.models');

        if (in_array($class, $configured, true)) {
            return 'contact';
        }

        return isset($configured[$class]) ? (string) (($configured[$class]['as'] ?? null) ?: 'contact') : null;
    }
}
