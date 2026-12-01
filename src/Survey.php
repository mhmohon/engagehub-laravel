<?php

namespace EngageHub\Laravel;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * "Check what we found" on EngageHub's connect screens asks the app a few questions about its data
 * that column names can't answer, and the app answers with summaries, never rows of people:
 *
 * - values: the different values of a column and how many rows hold each (subscription statuses,
 *   plan types). A column with more than MAX_VALUES values answers "many" and lists none, so a
 *   column of emails or names can never be read this way; personal-looking columns are refused too.
 * - spans: per value of a column (a plan id), how many days lie between two date columns (started,
 *   ends) on the rows that have both: the fewest, the most and how many rows. A free plan whose
 *   subscriptions always end 7 days after they start is a 7-day trial.
 * - records: small lookup tables (plans) as key and label, at most MAX_RECORDS rows, so a plan id
 *   can be shown by name. A table with more rows answers "many".
 * - counts: how many rows each asked model has.
 *
 * Only models and columns Discovery offers may be asked about, the same rule as a mapping.
 */
class Survey
{
    public const MAX_VALUES = 30;

    public const MAX_RECORDS = 60;

    /** Columns never summarised, even when few values make them look like a list. */
    public const PERSONAL = '/(^|_)(e?mail|name|first|last|phone|mobile|address|street|city|zip|postcode|ip|birth|dob|ssn|tax|vat|note|notes|comment|message|body|bio|description|url|link)(_|$)/i';

    public function __construct(private readonly Discovery $discovery) {}

    /**
     * @param  array<string, mixed>  $ask  {values?: [{class, column}], spans?: [{class, from, to, by}], records?: [{class, columns: []}], counts?: [class]}
     * @return array{values: array<string, mixed>, spans: array<string, mixed>, records: array<string, mixed>, counts: array<string, int>, refused: list<string>}
     */
    public function answer(array $ask): array
    {
        $out = ['values' => [], 'spans' => [], 'records' => [], 'counts' => [], 'refused' => []];

        foreach (array_slice((array) ($ask['values'] ?? []), 0, 20) as $q) {
            $class = (string) ($q['class'] ?? '');
            $column = (string) ($q['column'] ?? '');

            if (! $this->readable($class, [$column], $out['refused'])) {
                continue;
            }

            $out['values']["{$class}.{$column}"] = $this->values($class, $column);
        }

        foreach (array_slice((array) ($ask['spans'] ?? []), 0, 5) as $q) {
            $class = (string) ($q['class'] ?? '');
            $columns = [(string) ($q['from'] ?? ''), (string) ($q['to'] ?? ''), (string) ($q['by'] ?? '')];

            if (! $this->readable($class, $columns, $out['refused'], personal: false)) {
                continue;
            }

            $out['spans']["{$class}.{$columns[2]}"] = $this->spans($class, ...$columns);
        }

        foreach (array_slice((array) ($ask['records'] ?? []), 0, 3) as $q) {
            $class = (string) ($q['class'] ?? '');
            $columns = array_slice(array_map('strval', (array) ($q['columns'] ?? [])), 0, 6);

            if (! $this->readable($class, $columns, $out['refused'], personal: false, allowName: true)) {
                continue;
            }

            $out['records'][$class] = $this->records($class, $columns);
        }

        foreach (array_slice((array) ($ask['counts'] ?? []), 0, 8) as $class) {
            $class = (string) $class;

            if ($this->readable($class, [], $out['refused'])) {
                $out['counts'][$class] = $this->query($class)->count();
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $refused
     */
    private function readable(string $class, array $columns, array &$refused, bool $personal = true, bool $allowName = false): bool
    {
        if (! $this->discovery->allows($class)) {
            $refused[] = "{$class} is not a model this app offers.";

            return false;
        }

        foreach ($columns as $column) {
            if (! $this->discovery->hasColumn($class, $column)) {
                $refused[] = "{$class}.{$column} is not one of its offered columns.";

                return false;
            }

            // A plan's name is a label, not a person's: records may read it.
            $personalName = preg_match(self::PERSONAL, $column) === 1 && ! ($allowName && in_array($column, ['name', 'title', 'label'], true));

            if (($personal || $allowName) && $personalName) {
                $refused[] = "{$class}.{$column} may hold personal data, so it is not summarised.";

                return false;
            }
        }

        return true;
    }

    /** @return array{many: bool, list: list<array{0: string|int|float|null, 1: int}>} */
    private function values(string $class, string $column): array
    {
        $rows = $this->query($class)
            ->select($column.' as v', DB::raw('count(*) as n'))
            ->groupBy($column)
            ->orderByDesc('n')
            ->limit(self::MAX_VALUES + 1)
            ->get();

        if ($rows->count() > self::MAX_VALUES) {
            return ['many' => true, 'list' => []];
        }

        return ['many' => false, 'list' => $rows->map(fn ($r) => [self::scalar($r->v), (int) $r->n])->all()];
    }

    /** @return array<string, array{rows: int, min_days: float, max_days: float}> */
    private function spans(string $class, string $from, string $to, string $by): array
    {
        $query = $this->query($class);
        $grammar = $query->getConnection()->getDriverName();
        $f = $query->getGrammar()->wrap($from);
        $t = $query->getGrammar()->wrap($to);

        $seconds = match ($grammar) {
            'pgsql' => "extract(epoch from ({$t} - {$f}))",
            'sqlite' => "(julianday({$t}) - julianday({$f})) * 86400",
            'sqlsrv' => "datediff(second, {$f}, {$t})",
            default => "timestampdiff(second, {$f}, {$t})",
        };

        $rows = $query
            ->select($by.' as k', DB::raw('count(*) as n'), DB::raw("min({$seconds}) as lo"), DB::raw("max({$seconds}) as hi"))
            ->whereNotNull($from)
            ->whereNotNull($to)
            ->groupBy($by)
            ->limit(self::MAX_RECORDS)
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[(string) self::scalar($r->k)] = [
                'rows' => (int) $r->n,
                'min_days' => round(((float) $r->lo) / 86400, 2),
                'max_days' => round(((float) $r->hi) / 86400, 2),
            ];
        }

        return $out;
    }

    /**
     * @param  list<string>  $columns
     * @return array{many: bool, list: list<array<string, mixed>>}
     */
    private function records(string $class, array $columns): array
    {
        /** @var Model $model */
        $model = new $class;
        $key = $model->getKeyName();
        $rows = $this->query($class)->select(array_values(array_unique([$key, ...$columns])))->orderBy($key)->limit(self::MAX_RECORDS + 1)->get();

        if ($rows->count() > self::MAX_RECORDS) {
            return ['many' => true, 'list' => []];
        }

        return ['many' => false, 'list' => $rows->map(fn ($r) => array_map(fn ($v) => self::scalar($v), (array) $r))->all()];
    }

    /** The model's table, through its own connection, without global scopes (every row counts). */
    private function query(string $class): Builder
    {
        /** @var Model $model */
        $model = new $class;

        return $model->newQueryWithoutScopes()->toBase();
    }

    private static function scalar(mixed $value): string|int|float|null
    {
        try {
            return match (true) {
                $value === null => null,
                is_bool($value) => (int) $value,
                is_int($value), is_float($value) => $value,
                default => mb_substr((string) $value, 0, 60),
            };
        } catch (Throwable) {
            return null;
        }
    }
}
