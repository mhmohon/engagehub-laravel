<?php

namespace EngageHub\Laravel;

use EngageHub\Dto\ItemResult;
use EngageHub\EngageHubClient;
use EngageHub\Laravel\Contracts\RecordMapper;
use EngageHub\Laravel\Jobs\DeleteContactFromEngageHub;
use EngageHub\Laravel\Jobs\DeleteRecordFromEngageHub;
use EngageHub\Laravel\Jobs\SyncContactToEngageHub;
use EngageHub\Laravel\Jobs\SyncRecordToEngageHub;
use EngageHub\Laravel\Jobs\TrackEngageHubEvent;
use EngageHub\Resources\Records;
use EngageHub\Support\Uuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The bridge brain: turns models into EngageHub payloads (contacts, plans,
 * subscriptions, objects), decides queue-vs-inline dispatch, and is what the
 * EngageHub facade resolves to.
 */
class EngageHubManager
{
    /** Backfill order: plans and people before what refers to them. */
    public const KIND_ORDER = ['plan' => 0, 'contact' => 1, 'subscription' => 2, 'payment' => 3, 'object' => 4];

    public function __construct(private readonly EngageHubClient $client) {}

    public function enabled(): bool
    {
        return (bool) config('engagehub.enabled') && $this->missingSetting() === null;
    }

    /** The first credential the loaded config lacks, or null when both are set. */
    public function missingSetting(): ?string
    {
        if (empty(config('engagehub.api_key'))) {
            return 'ENGAGEHUB_API_KEY';
        }

        return empty(config('engagehub.base_url')) ? 'ENGAGEHUB_BASE_URL' : null;
    }

    /** Why the SDK is off, for commands to print. */
    public function disabledReason(): string
    {
        if (! config('engagehub.enabled')) {
            return 'EngageHub is disabled (ENGAGEHUB_ENABLED=false).';
        }

        $missing = $this->missingSetting();

        return $missing === null
            ? 'EngageHub is enabled.'
            : "{$missing} is not set (check your .env, then run php artisan config:cache and restart queue workers).";
    }

    /**
     * Queued jobs call this first: a worker started without the credentials
     * fails with that message instead of a DNS or auth error, and the job
     * can be retried once the worker is restarted with them.
     */
    public function ensureConfigured(): void
    {
        $missing = $this->missingSetting();

        if ($missing !== null) {
            throw new \RuntimeException("EngageHub: {$missing} is not set in this process's config. Set it, run php artisan config:cache, restart the queue workers (php artisan horizon:terminate or queue:restart), then retry the failed jobs.");
        }
    }

    public function client(): EngageHubClient
    {
        return $this->client;
    }

    /**
     * Track an event. event_id is stamped here — before any queueing — so
     * queue retries stay idempotent.
     *
     * Pass the user model when you have it: the event then carries both the
     * external id and the email, so EngageHub can create the contact even if
     * this job runs before the user's sync job.
     *
     * @param  Model|array<string, mixed>  $identity  a synced model, or external_id and/or email
     * @param  array<string, mixed>  $properties
     */
    public function track(string $name, Model|array $identity = [], array $properties = []): void
    {
        if (! $this->enabled()) {
            return;
        }

        if ($identity instanceof Model) {
            $identity = $this->contactPayload($identity);
        }

        $event = array_intersect_key($identity, ['external_id' => true, 'email' => true, 'occurred_at' => true, 'event_id' => true])
            + ['name' => $name];

        if (isset($event['external_id'])) {
            $event['external_id'] = (string) $event['external_id'];
        }

        if ($properties !== []) {
            $event['properties'] = $properties;
        }

        $event['event_id'] ??= Uuid::v4();

        if ($this->queues()) {
            TrackEngageHubEvent::dispatch($event)
                ->onConnection(config('engagehub.queue.connection'))
                ->onQueue(config('engagehub.queue.name'))
                ->afterCommit();

            return;
        }

        foreach ($this->client->events()->trackBatch([$event])->rejectedItems() as $item) {
            $this->logRejection('event', $item);
        }
    }

    /**
     * Upsert a contact in EngageHub, from a model (mapped automatically) or a
     * wire-format array.
     */
    public function identify(Model|array $contact): void
    {
        if (! $this->enabled()) {
            return;
        }

        $payload = $contact instanceof Model ? $this->contactPayload($contact) : $contact;

        if ($this->queues()) {
            SyncContactToEngageHub::dispatch($payload)
                ->onConnection(config('engagehub.queue.connection'))
                ->onQueue(config('engagehub.queue.name'))
                ->afterCommit();

            return;
        }

        $result = $this->client->contacts()->upsert($payload);

        if ($result->rejected()) {
            $this->logRejection('contact', $result);
        }
    }

    /**
     * Tell EngageHub your app deleted this user (by model or external id):
     * they leave the group there. Unknown ids are ignored.
     */
    public function forget(Model|string $contact): void
    {
        if (! $this->enabled()) {
            return;
        }

        $externalId = $contact instanceof Model
            ? ($this->contactPayload($contact)['external_id'] ?? null)
            : $contact;

        if ($externalId === null || $externalId === '') {
            return;
        }

        if ($this->queues()) {
            DeleteContactFromEngageHub::dispatch((string) $externalId)
                ->onConnection(config('engagehub.queue.connection'))
                ->onQueue(config('engagehub.queue.name'))
                ->afterCommit();

            return;
        }

        $this->client->contacts()->delete((string) $externalId);
    }

    /**
     * Push any registered model by its kind: contacts go through identify(),
     * plans, subscriptions and objects through their own endpoints.
     */
    public function sync(Model $model): void
    {
        if (! $this->enabled()) {
            return;
        }

        $kind = $this->kindOf($model);

        if ($kind === 'contact') {
            $this->identify($model);

            return;
        }

        $payload = $this->recordPayload($model);

        // Not a record (a webhook that moved no money, a payment with no amount).
        if (($payload['external_id'] ?? '') === '') {
            return;
        }

        $this->dispatchRecord($kind, $payload);
    }

    /**
     * The model was deleted in your app. Contacts and subscriptions are deleted,
     * objects too; a plan cannot be deleted, so it is marked inactive.
     */
    public function remove(Model $model): void
    {
        if (! $this->enabled()) {
            return;
        }

        $kind = $this->kindOf($model);

        if ($kind === 'contact') {
            $this->forget($model);

            return;
        }

        $externalId = (string) ($this->recordPayload($model)['external_id'] ?? '');

        if ($externalId === '') {
            return;
        }

        if ($kind === 'plan') {
            $this->dispatchRecord('plan', ['external_id' => $externalId, 'active' => false]);

            return;
        }

        // Money is never deleted: a payment that went back is sent as refunded.
        if ($kind === 'payment') {
            return;
        }

        if ($this->queues()) {
            DeleteRecordFromEngageHub::dispatch($kind, $externalId)
                ->onConnection(config('engagehub.queue.connection'))
                ->onQueue(config('engagehub.queue.name'))
                ->afterCommit();

            return;
        }

        $this->resource($kind)->delete($externalId);
    }

    /**
     * contact (default), plan, subscription, payment or object:<type>, from the model's
     * config entry (`'as' => ...`) or an engageHubKind() method.
     */
    public function kindOf(Model|string $model): string
    {
        $class = is_string($model) ? $model : $model::class;
        $kind = $this->mappingFor($class)['as'] ?? null;

        if ($kind === null && ! is_string($model) && method_exists($model, 'engageHubKind')) {
            $kind = $model->engageHubKind();
        }

        $kind ??= 'contact';

        if (! in_array($kind, ['contact', 'plan', 'subscription', 'payment'], true) && preg_match('/^object:[a-z][a-z0-9_]{0,47}$/', (string) $kind) !== 1) {
            throw new InvalidArgumentException("EngageHub: {$class} has an unknown kind \"{$kind}\". Use contact, plan, subscription, payment or object:<type>.");
        }

        return $kind;
    }

    /** The API resource for a non-contact kind. */
    public function resource(string $kind): Records
    {
        return match (true) {
            $kind === 'plan' => $this->client->plans(),
            $kind === 'subscription' => $this->client->subscriptions(),
            $kind === 'payment' => $this->client->payments(),
            str_starts_with($kind, 'object:') => $this->client->objects(substr($kind, 7)),
            default => throw new InvalidArgumentException("No record resource for kind \"{$kind}\"."),
        };
    }

    /**
     * Payload for any kind: contacts as before; other models through their own
     * toEngageHubRecord(), else the config mapping.
     *
     * @return array<string, mixed>
     */
    public function recordPayload(Model $model): array
    {
        $kind = $this->kindOf($model);

        if ($kind === 'contact') {
            return $this->contactPayload($model);
        }

        if (method_exists($model, 'toEngageHubRecord')) {
            return $model->toEngageHubRecord();
        }

        $mapping = $this->mappingFor($model::class) ?? [];

        if (isset($mapping['using'])) {
            return $this->mapWith($model, $mapping);
        }

        $payload = $this->mappedRecord($model, $this->withCase($model, $mapping), $kind);

        // A payment whose amount is unknown is not sent: nothing is estimated.
        return $kind === 'payment' && ! isset($payload['amount_cents']) ? [] : $payload;
    }

    /**
     * 'using' => mapper class(es) for rows that need more than a column map
     * (a stored webhook body, ...). The first mapper that recognises the row
     * wins; a row none recognises is not a record and is not sent.
     *
     * @param  array<string, mixed>  $mapping
     * @return array<string, mixed>
     */
    private function mapWith(Model $model, array $mapping): array
    {
        foreach ((array) $mapping['using'] as $class) {
            $mapper = app($class);

            if (! $mapper instanceof RecordMapper) {
                throw new InvalidArgumentException("{$class} must implement ".RecordMapper::class.'.');
            }

            if (($record = $mapper->map($model, $mapping, $this)) !== null) {
                return $record;
            }
        }

        return [];
    }

    /** The row of $class whose $by column holds $value, for mappers and lookups. */
    public function lookup(string $class, string $by, mixed $value): ?Model
    {
        if ($value === null || $value === '' || ! is_a($class, Model::class, true)) {
            return null;
        }

        // Compare as text: MySQL turns `varchar_col = 0` into a numeric comparison where every
        // non-numeric string equals 0, so an integer 0 would match the first plan with a text code.
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        return $class::query()->where($by, $value)->first();
    }

    /** The EngageHub external id of a synced model (per its own mapping), or null. */
    public function externalIdOf(?Model $model): ?string
    {
        $id = $model !== null ? ($this->recordPayload($model)['external_id'] ?? null) : null;

        return $id === null || $id === '' ? null : (string) $id;
    }

    /**
     * Resolve a ['lookup' => Model::class, 'by' => column] option against a
     * value from elsewhere (a webhook body): the matching row's external id.
     *
     * @param  array<string, mixed>|null  $option
     */
    public function resolve(?array $option, mixed $value): ?string
    {
        return isset($option['lookup'], $option['by']) ? $this->externalIdOf($this->lookup($option['lookup'], $option['by'], $value)) : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function dispatchRecord(string $kind, array $payload): void
    {
        if ($this->queues()) {
            SyncRecordToEngageHub::dispatch($kind, $payload)
                ->onConnection(config('engagehub.queue.connection'))
                ->onQueue(config('engagehub.queue.name'))
                ->afterCommit();

            return;
        }

        $result = $this->resource($kind)->upsert($payload);

        if ($result->rejected()) {
            $this->logRejection($kind, $result);
        }
    }

    /**
     * The external id a reference points at: an attribute holding it, or a
     * lookup (['from' => column here, 'lookup' => Model::class, 'by' => column
     * there]) that finds the related row and uses its EngageHub external id.
     *
     * A list of references is tried in order and the first that finds a row wins; a reference with
     * 'when' => [attribute => value or list of values] is only tried on rows that match it, for
     * tables where rows of different origins point at the plan in different columns.
     */
    private function reference(Model $model, mixed $ref): ?string
    {
        $candidates = is_array($ref) && array_is_list($ref) ? $ref : [$ref];

        foreach ($candidates as $candidate) {
            if (is_array($candidate) && isset($candidate['when'])) {
                if (! $this->matchesOnly($model, (array) $candidate['when'])) {
                    continue;
                }

                unset($candidate['when']);
                $candidate = $candidate['attribute'] ?? $candidate;
            }

            if (($found = $this->singleReference($model, $candidate)) !== null) {
                return $found;
            }
        }

        return null;
    }

    /** One reference: an attribute name, or a ['from', 'lookup', 'by'] lookup. */
    private function singleReference(Model $model, mixed $ref): ?string
    {
        if (is_string($ref)) {
            $value = $model->getAttribute($ref);

            return $value === null || $value === '' ? null : (string) $value;
        }

        $problem = match (true) {
            ! is_array($ref) => 'it is a '.get_debug_type($ref),
            ! isset($ref['from']) => "'from' is missing",
            ! isset($ref['lookup']) => "'lookup' is missing",
            ! is_string($ref['lookup']) || ! class_exists($ref['lookup']) => "'lookup' class ".(is_string($ref['lookup']) ? $ref['lookup'] : get_debug_type($ref['lookup'])).' does not exist',
            ! is_a($ref['lookup'], Model::class, true) => "'lookup' {$ref['lookup']} is not an Eloquent model",
            default => null,
        };

        if ($problem !== null) {
            throw new InvalidArgumentException(sprintf(
                'Bad reference in config/engagehub.php for %s: %s. Got %s. A reference is an attribute name, '
                ."['from' => column, 'lookup' => Model::class, 'by' => column], or a list of those.",
                $model::class,
                $problem,
                json_encode($ref, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: get_debug_type($ref),
            ));
        }

        $value = $model->getAttribute($ref['from']);

        if ($value === null || $value === '') {
            return null;
        }

        return $this->externalIdOf($this->lookup($ref['lookup'], $ref['by'] ?? $ref['from'], $value));
    }

    /**
     * A map source: an attribute, a path through relations ("plan.amount"),
     * and optional pipes: "plan.amount|cents|divide:4".
     *   cents      a decimal amount (19.99) to cents (1999)
     *   divide:n   split by n (an order that paid for n apps), rounded
     *   multiply:n
     *   prefix:x   put x in front ("order_id|prefix:darkcore_")
     *   upper, lower
     *
     * @param  array<string, mixed>  $values  your value => EngageHub's, applied before the pipes
     */
    private function value(Model $model, string $source, array $values = []): mixed
    {
        $pipes = explode('|', $source);
        $path = (string) array_shift($pipes);
        $value = str_contains($path, '.') ? data_get($model, $path) : $model->getAttribute($path);

        if ($value instanceof \DateTimeInterface) {
            $value = $value->format(\DateTimeInterface::ATOM);
        } elseif ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

        if (is_scalar($value) && isset($values[(string) $value])) {
            $value = $values[(string) $value];
        }

        foreach ($pipes as $pipe) {
            if ($value === null) {
                break;
            }

            [$name, $argument] = explode(':', $pipe, 2) + [1 => null];

            // divide:app_count / multiply:quantity: a non-numeric argument is the model's attribute.
            if (in_array($name, ['divide', 'multiply'], true) && $argument !== null && ! is_numeric($argument)) {
                $argument = data_get($model, $argument);
                $argument = is_numeric($argument) ? (string) $argument : null;
            }

            $value = match ($name) {
                'cents' => is_numeric($value) ? (int) round(((float) $value) * 100) : $value,
                'divide' => is_numeric($value) && is_numeric($argument) && (float) $argument != 0.0 ? (int) round(((float) $value) / (float) $argument) : $value,
                'multiply' => is_numeric($value) && is_numeric($argument) ? (int) round(((float) $value) * (float) $argument) : $value,
                'prefix' => $argument.$value,
                'upper' => is_string($value) ? strtoupper($value) : $value,
                'lower' => is_string($value) ? strtolower($value) : $value,
                default => throw new InvalidArgumentException("Unknown pipe \"{$name}\" in \"{$source}\". Pipes: cents, divide:n, multiply:n, prefix:x, upper, lower."),
            };
        }

        return $value;
    }

    /**
     * Config mapping for plans, subscriptions and objects:
     *   'external_id' => 'id', 'map' => [engagehub field => attribute],
     *   'values' => [engagehub field => [your value => engagehub value]],
     *   'contact' => attribute holding the user's id, 'plan' => attribute holding the plan's id,
     *   'defaults' => [engagehub field => fixed value] for fields with no column,
     *   map sources may follow relations and take pipes: 'plan.amount|cents|divide:4',
     *   and divide / multiply by another attribute: 'amount_cents|divide:app_count',
     *   or a lookup when the model points at it by another column:
     *   'plan' => ['from' => 'variant_id', 'lookup' => Plan::class, 'by' => 'variant_id'],
     *   or a list tried in order, each optionally limited to some rows with 'when':
     *   'plan' => [
     *       ['when' => ['type' => 'warriorplus'], 'from' => 'product_id', 'lookup' => Plan::class, 'by' => 'id'],
     *       ['from' => 'variant_id', 'lookup' => Plan::class, 'by' => 'variant_id'],
     *   ],
     *   'attributes' => [attribute, ...]
     *
     * @param  array<string, mixed>  $mapping
     * @return array<string, mixed>
     */
    private function mappedRecord(Model $model, array $mapping, string $kind): array
    {
        $payload = ['external_id' => (string) $this->value($model, $mapping['external_id'] ?? $model->getKeyName())];

        foreach ($mapping['map'] ?? [] as $field => $source) {
            $payload[$field] = $this->value($model, $source, (array) ($mapping['values'][$field] ?? []));
        }

        // 'defaults' => fixed values for fields the table has no column for (a currency, ...).
        foreach ((array) ($mapping['defaults'] ?? []) as $field => $default) {
            $payload[$field] ??= $default;
        }

        // A payment says its status by its dates unless 'status' is mapped:
        // refunded once it has a refund date, paid otherwise.
        if ($kind === 'payment' && ! isset($payload['status'])) {
            $payload['status'] = empty($payload['refunded_at']) ? 'paid' : 'refunded';
        }

        if (isset($mapping['contact']) && ($owner = $this->reference($model, $mapping['contact'])) !== null) {
            $payload['contact'] = ['external_id' => $owner];
        }

        if (in_array($kind, ['subscription', 'payment'], true) && isset($mapping['plan']) && ($plan = $this->reference($model, $mapping['plan'])) !== null) {
            $payload['plan'] = ['external_id' => $plan];
        }

        if ($kind === 'payment' && isset($mapping['subscription']) && ($subscription = $this->reference($model, $mapping['subscription'])) !== null) {
            $payload['subscription'] = ['external_id' => $subscription];
        }

        foreach (self::attributeColumns($mapping) as $name => $column) {
            $payload['attributes'][$name] = $model->getAttribute($column);
        }

        foreach (self::relatedAttributes($mapping) as $name => $spec) {
            $payload['attributes'][$name] = $this->relatedValue($model, $spec);
        }

        foreach (self::calcAttributes($mapping) as $name => $calc) {
            $payload['attributes'][$name] = $this->calcValue($model, $calc);
        }

        if ($kind === 'plan') {
            return $payload;
        }

        $timestamps = $this->timestamps($model);

        return $payload + (in_array($kind, ['subscription', 'payment'], true) ? array_intersect_key($timestamps, ['updated_at' => true]) : $timestamps);
    }

    /**
     * The meters in engagehub.sync.meters, as EngageHub takes them.
     *
     * @return list<array{used: string, limit: string|null, label: string}>
     */
    public function meters(): array
    {
        $meters = [];

        foreach ((array) config('engagehub.sync.meters', []) as $name => $meter) {
            $meter = is_string($meter) ? ['used' => $meter] : (array) $meter;

            if (! isset($meter['used']) || ! is_string($meter['used']) || $meter['used'] === '') {
                throw new InvalidArgumentException("engagehub.sync.meters.{$name} needs 'used': the attribute counting usage.");
            }

            $meters[] = [
                'used' => $meter['used'],
                'limit' => isset($meter['limit']) && is_string($meter['limit']) && $meter['limit'] !== '' ? $meter['limit'] : null,
                'label' => (string) ($meter['label'] ?? Str::headline((string) $name)),
            ];
        }

        return $meters;
    }

    /**
     * Send the app's schema (meters, offered models, mapping in use) to EngageHub: see
     * Checkin::describe(). Returns whether it was sent.
     */
    public function describe(bool $force = false): bool
    {
        return app(Checkin::class)->describe($force);
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        return $this->client->ping();
    }

    /**
     * The EngageHub contact payload for a model: its own toEngageHubContact()
     * (trait or hand-rolled), else the config mapping, else convention.
     *
     * @return array<string, mixed>
     */
    public function contactPayload(Model $model): array
    {
        if (method_exists($model, 'toEngageHubContact')) {
            return $model->toEngageHubContact();
        }

        $mapping = $this->mappingFor($model::class);

        return $mapping !== null
            ? $this->mappedPayload($model, $mapping)
            : $this->defaultContactPayload($model);
    }

    /**
     * Convention mapping: primary key → external_id, email → email, and a
     * `name` attribute split into first/last.
     *
     * @return array<string, mixed>
     */
    public function defaultContactPayload(Model $model): array
    {
        $payload = ['external_id' => (string) $model->getKey()];

        $email = $model->getAttribute('email');
        if (is_string($email) && $email !== '') {
            $payload['email'] = $email;
        }

        foreach (['first_name', 'last_name'] as $attribute) {
            $value = $model->getAttribute($attribute);
            if (is_string($value) && $value !== '') {
                $payload[$attribute] = $value;
            }
        }

        $name = $model->getAttribute('name');
        if (! isset($payload['first_name']) && is_string($name) && trim($name) !== '') {
            $parts = preg_split('/\s+/', trim($name), 2);
            $payload['first_name'] = $parts[0];
            if (isset($parts[1])) {
                $payload['last_name'] = $parts[1];
            }
        }

        return $payload + $this->timestamps($model);
    }

    /**
     * Whether config/engagehub.php maps $class as a kind EngageHub took over ("Change here" on
     * Set up sync). Its file entry is then ignored; it syncs only if EngageHub maps it too.
     */
    public function takenOver(string $class): bool
    {
        $takeover = $this->overrideTakeover ?? RemoteMapping::takeover();

        if ($takeover === []) {
            return false;
        }

        $configured = (array) config('engagehub.sync.models');
        $kind = match (true) {
            isset($configured[$class]) && is_array($configured[$class]) => (string) ($configured[$class]['as'] ?? 'contact'),
            in_array($class, $configured, true) => 'contact',
            default => null,
        };

        return $kind !== null && in_array(str_starts_with($kind, 'object:') ? 'object' : $kind, $takeover, true);
    }

    public function shouldSync(Model $model): bool
    {
        // A file mapping EngageHub replaced, for a model it does not map itself: not synced.
        if ($this->takenOver($model::class) && ! isset(($this->overrides ?? RemoteMapping::models())[$model::class])) {
            return false;
        }

        if (! $this->matchesOnly($model, (array) ($this->mappingFor($model::class)['only'] ?? []))) {
            return false;
        }

        return method_exists($model, 'engageHubShouldSync') ? $model->engageHubShouldSync() : true;
    }

    /**
     * 'attributes' => ['role', 'credits_limit' => 'credits']: a plain entry is sent under its
     * column's name; a keyed one under the key, so each app's column can arrive under one shared
     * name (credits_limit, credits_used, trial_ends_at, ...) and one segment works for every app.
     *
     * @param  array<string, mixed>  $mapping
     * @return array<string, string> name in EngageHub => column
     */
    public static function attributeColumns(array $mapping): array
    {
        $columns = [];

        foreach ((array) ($mapping['attributes'] ?? []) as $name => $column) {
            // A column of another table (relatedAttributes) is not one of this model's.
            if (! is_array($column)) {
                $columns[is_int($name) ? (string) $column : (string) $name] = (string) $column;
            }
        }

        return $columns;
    }

    /**
     * 'attributes' => ['credits_used' => ['from' => Wallet::class, 'by' => 'user_id', 'column' => 'used']]:
     * a value kept in another table, on the row whose 'by' column holds this model's key (or
     * 'key', another of its columns). 'sum' => true adds up every such row instead of taking the
     * newest. A change to that table syncs the person again (RelatedModelObserver). 0.8+.
     *
     * @param  array<string, mixed>  $mapping
     * @return array<string, array{from: class-string<Model>, by: string, column: string, key: string|null, sum: bool}>
     */
    public static function relatedAttributes(array $mapping): array
    {
        $out = [];

        foreach ((array) ($mapping['attributes'] ?? []) as $name => $spec) {
            if (is_string($name) && ($related = self::relatedSpec($spec)) !== null) {
                $out[$name] = $related;
            }
        }

        return $out;
    }

    /** @return array{from: class-string<Model>, by: string, column: string, key: string|null, sum: bool}|null */
    public static function relatedSpec(mixed $spec): ?array
    {
        if (! is_array($spec) || ! is_string($spec['from'] ?? null) || ! is_string($spec['by'] ?? null) || ! is_string($spec['column'] ?? null)) {
            return null;
        }

        return [
            'from' => $spec['from'],
            'by' => $spec['by'],
            'column' => $spec['column'],
            'key' => is_string($spec['key'] ?? null) ? $spec['key'] : null,
            'sum' => (bool) ($spec['sum'] ?? false),
        ];
    }

    /** The operators a worked-out attribute may use. */
    public const CALC_OPERATORS = ['+', '-', '*', '/'];

    /**
     * 'attributes' => ['credits_remaining' => ['calc' => ['credits', '-', 'credits_used']]]: a value
     * worked out from two others. Each side is a column of this model, a number, or a column of
     * another table ({from, by, column, sum}). 'min' => 0 keeps it from going below a floor. If
     * either side is empty the result is too; dividing by 0 gives nothing. 0.8+.
     *
     * @param  array<string, mixed>  $mapping
     * @return array<string, array{a: mixed, op: string, b: mixed, min: int|float|null}>
     */
    public static function calcAttributes(array $mapping): array
    {
        $out = [];

        foreach ((array) ($mapping['attributes'] ?? []) as $name => $spec) {
            $calc = is_array($spec) ? ($spec['calc'] ?? null) : null;

            if (is_string($name) && is_array($calc) && count($calc) === 3 && in_array($calc[1] ?? null, self::CALC_OPERATORS, true)) {
                $out[$name] = ['a' => $calc[0], 'op' => $calc[1], 'b' => $calc[2], 'min' => is_numeric($spec['min'] ?? null) ? $spec['min'] + 0 : null];
            }
        }

        return $out;
    }

    /**
     * The columns of this model a worked-out attribute reads, so changing them syncs again.
     *
     * @param  array<string, mixed>  $mapping
     * @return list<string>
     */
    public static function calcColumns(array $mapping): array
    {
        $columns = [];

        foreach (self::calcAttributes($mapping) as $calc) {
            foreach ([$calc['a'], $calc['b']] as $side) {
                if (is_string($side)) {
                    $columns[] = $side;
                }
            }
        }

        return array_values(array_unique($columns));
    }

    /** @param  array{a: mixed, op: string, b: mixed, min: int|float|null}  $calc */
    private function calcValue(Model $model, array $calc): int|float|null
    {
        [$a, $b] = [$this->operand($model, $calc['a']), $this->operand($model, $calc['b'])];

        if ($a === null || $b === null || ($calc['op'] === '/' && (float) $b === 0.0)) {
            return null;
        }

        $value = match ($calc['op']) {
            '+' => $a + $b,
            '-' => $a - $b,
            '*' => $a * $b,
            '/' => $a / $b,
        };

        if (is_float($value)) {
            $value = round($value, 4);
        }

        return $calc['min'] !== null ? max($calc['min'], $value) : $value;
    }

    private function operand(Model $model, mixed $side): int|float|null
    {
        $value = match (true) {
            is_int($side), is_float($side) => $side,
            is_string($side) => $model->getAttribute($side),
            default => ($related = self::relatedSpec($side)) !== null ? $this->relatedValue($model, $related) : null,
        };

        return is_numeric($value) ? $value + 0 : (is_bool($value) ? (int) $value : null);
    }

    /** @param  array{from: class-string<Model>, by: string, column: string, key: string|null, sum: bool}  $spec */
    private function relatedValue(Model $model, array $spec): mixed
    {
        $key = $model->getAttribute($spec['key'] ?? $model->getKeyName());

        if ($key === null || ! class_exists($spec['from'])) {
            return null;
        }

        /** @var Model $related */
        $related = new $spec['from'];
        $query = $spec['from']::query()->where($spec['by'], $key);

        if ($spec['sum']) {
            return $query->sum($spec['column']) + 0;
        }

        $value = $query->orderByDesc($related->getKeyName())->value($spec['column']);

        return $value instanceof \DateTimeInterface ? $value->format(\DateTimeInterface::ATOM) : $value;
    }

    /**
     * Every table another model reads attributes from: related class => who to sync again when
     * one of its rows changes.
     *
     * @return array<class-string, list<array{class: class-string, by: string, column: string, key: string|null}>>
     */
    public function relatedWatchers(): array
    {
        $out = [];

        foreach ($this->configuredModels() as $class) {
            $mapping = (array) ($this->mappingFor($class) ?? []);
            $specs = array_values(self::relatedAttributes($mapping));

            // The other-table sides of worked-out attributes are watched too.
            foreach (self::calcAttributes($mapping) as $calc) {
                foreach ([$calc['a'], $calc['b']] as $side) {
                    if (($related = self::relatedSpec($side)) !== null) {
                        $specs[] = $related;
                    }
                }
            }

            foreach ($specs as $spec) {
                $out[$spec['from']][] = ['class' => $class, 'by' => $spec['by'], 'column' => $spec['column'], 'key' => $spec['key']];
            }
        }

        return $out;
    }

    /**
     * 'cases' => [['when' => [attribute => value(s)], 'map' => [...], 'values' => [...], 'defaults' => [...]], ...]:
     * the first case whose 'when' fits the row is laid over the mapping, field by field. One table
     * can then hold rows that mean different things: a free plan's subscription whose expiry is
     * the end of a trial, next to paid ones whose expiry is the end of the paid period.
     *
     * @param  array<string, mixed>  $mapping
     * @return array<string, mixed>
     */
    private function withCase(Model $model, array $mapping): array
    {
        foreach ((array) ($mapping['cases'] ?? []) as $case) {
            if (! is_array($case) || ! $this->matchesOnly($model, (array) ($case['when'] ?? []))) {
                continue;
            }

            foreach (['map', 'defaults'] as $key) {
                // null in a case leaves the field out for its rows (a free plan has no interval).
                $mapping[$key] = array_filter(
                    array_replace((array) ($mapping[$key] ?? []), (array) ($case[$key] ?? [])),
                    fn (mixed $source): bool => $source !== null,
                );
            }

            // A case's value map replaces the base one for that field, so it can say every status itself.
            $mapping['values'] = array_replace((array) ($mapping['values'] ?? []), (array) ($case['values'] ?? []));

            break;
        }

        unset($mapping['cases']);

        return $mapping;
    }

    /**
     * 'only' => [attribute => value or list of values]: rows that don't match every entry are not
     * synced (a pending order, a test row), from config instead of engageHubShouldSync().
     *
     * @param  array<string, mixed>  $only
     */
    private function matchesOnly(Model $model, array $only): bool
    {
        foreach ($only as $attribute => $allowed) {
            $value = $this->value($model, (string) $attribute);
            $value = is_bool($value) ? (int) $value : $value;

            $matches = array_filter(
                is_array($allowed) ? $allowed : [$allowed],
                fn (mixed $want): bool => $want === null ? $value === null : $value !== null && (string) (is_bool($want) ? (int) $want : $want) === (string) $value,
            );

            if ($matches === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Model attributes whose change warrants a sync; null = any change.
     *
     * @return list<string>|null
     */
    public function watchedAttributes(Model $model): ?array
    {
        $mapping = $this->mappingFor($model::class);

        // A mapper reads what it likes: any change counts.
        if ($mapping !== null && isset($mapping['using'])) {
            return null;
        }

        if ($mapping !== null) {
            // "plan.amount|cents" watches nothing here (it is the plan's); "amount|cents" watches amount.
            $column = fn (string $source): ?string => str_contains($path = explode('|', $source)[0], '.') ? null : $path;

            // A row can move into or out of a case, and a case can map columns of its own.
            $caseColumns = [];
            foreach ((array) ($mapping['cases'] ?? []) as $case) {
                foreach (array_keys((array) ($case['when'] ?? [])) as $attribute) {
                    $caseColumns[] = (string) $attribute;
                }
                foreach ((array) ($case['map'] ?? []) as $source) {
                    $caseColumns[] = $column((string) $source);
                }
            }

            return array_values(array_unique(array_filter([
                $column($mapping['external_id'] ?? $model->getKeyName()),
                ...array_map($column, array_values($mapping['map'] ?? [])),
                ...array_values(self::attributeColumns($mapping)),
                ...self::calcColumns($mapping),
                // Columns behind engageHubContactExtras(), so changing them syncs too.
                ...($mapping['watch'] ?? []),
                // Rows can move into 'only' (an order that gets paid) and the opt-out column.
                ...array_map('strval', array_keys((array) ($mapping['only'] ?? []))),
                ...$caseColumns,
                ...(isset($mapping['unsubscribed']) ? [(string) $mapping['unsubscribed']] : []),
                ...array_map(
                    fn (mixed $ref) => is_array($ref) ? ($ref['from'] ?? null) : $ref,
                    array_values(array_intersect_key($mapping, array_flip(['contact', 'plan', 'subscription']))),
                ),
            ])));
        }

        if (method_exists($model, 'engageHubWatchedAttributes')) {
            return $model->engageHubWatchedAttributes();
        }

        return null;
    }

    /**
     * Every class registered in engagehub.sync.models — trait-style entries
     * (numeric key) and config mappings (class key) alike.
     *
     * @return list<class-string>
     */
    public function configuredModels(): array
    {
        $models = [];

        foreach ((array) config('engagehub.sync.models') as $key => $value) {
            $class = is_int($key) ? $value : $key;

            // A kind EngageHub took over: this file's entry for it is left out.
            if (! $this->takenOver($class)) {
                $models[] = $class;
            }
        }

        // Models mapped in EngageHub ("Set up sync"), unless the config file has them already.
        foreach (array_keys($this->overrides ?? RemoteMapping::models()) as $class) {
            if (! in_array($class, $models, true)) {
                $models[] = $class;
            }
        }

        return $models;
    }

    /**
     * The model's mapping: config/engagehub.php first, then the one chosen in EngageHub.
     *
     * @return array<string, mixed>|null
     */
    public function mappingFor(string $class): ?array
    {
        $configured = (array) config('engagehub.sync.models');

        if (! $this->takenOver($class)) {
            if (isset($configured[$class]) && is_array($configured[$class])) {
                return $configured[$class];
            }

            if (in_array($class, $configured, true)) {
                return null;
            }
        }

        $remote = $this->overrides ?? RemoteMapping::models();

        return isset($remote[$class]) && is_array($remote[$class]) ? $remote[$class] : null;
    }

    /** @var array<string, array<string, mixed>>|null mappings tried by a preview, in place of the stored ones */
    private ?array $overrides = null;

    /** @var list<string>|null kinds a preview takes over, in place of the stored ones */
    private ?array $overrideTakeover = null;

    /**
     * Run $callback with $models as the EngageHub mapping (a preview of mappings not saved yet).
     *
     * @template T
     *
     * @param  array<string, array<string, mixed>>  $models
     * @param  callable(): T  $callback
     * @param  list<string>  $takeover
     * @return T
     */
    public function withMapping(array $models, callable $callback, array $takeover = []): mixed
    {
        [$previous, $previousTakeover] = [$this->overrides, $this->overrideTakeover];
        [$this->overrides, $this->overrideTakeover] = [$models, $takeover];

        try {
            return $callback();
        } finally {
            [$this->overrides, $this->overrideTakeover] = [$previous, $previousTakeover];
        }
    }

    /**
     * @param  array<string, mixed>  $mapping
     * @return array<string, mixed>
     */
    private function mappedPayload(Model $model, array $mapping): array
    {
        $payload = [
            'external_id' => (string) $model->getAttribute($mapping['external_id'] ?? $model->getKeyName()),
        ];

        foreach ($mapping['map'] ?? [] as $engageHubField => $attribute) {
            $payload[$engageHubField] = $model->getAttribute($attribute);
        }

        // 'name' => <full-name attribute> is split into first_name / last_name
        // (an explicit first_name / last_name mapping wins).
        if (array_key_exists('name', $payload)) {
            $name = is_string($payload['name']) ? trim($payload['name']) : '';
            unset($payload['name']);

            if ($name !== '') {
                $parts = preg_split('/\s+/', $name, 2);
                $payload['first_name'] ??= $parts[0];
                $payload['last_name'] ??= $parts[1] ?? null;
            }
        }

        foreach (self::attributeColumns($mapping) as $name => $column) {
            $payload['attributes'][$name] = $model->getAttribute($column);
        }

        foreach (self::relatedAttributes($mapping) as $name => $spec) {
            $payload['attributes'][$name] = $this->relatedValue($model, $spec);
        }

        foreach (self::calcAttributes($mapping) as $name => $calc) {
            $payload['attributes'][$name] = $this->calcValue($model, $calc);
        }

        // 'unsubscribed' => the app's marketing opt-out column (a flag or a date): when it is set,
        // the contact's email consent is off. A sync only takes consent away, never gives it back.
        if (isset($mapping['unsubscribed'])) {
            $optedOut = $model->getAttribute((string) $mapping['unsubscribed']);

            if ($optedOut !== null && $optedOut !== false && $optedOut !== 0 && $optedOut !== '0' && $optedOut !== '') {
                $payload['consent'] = ['email' => false];
            }
        }

        // Computed fields a column mapping can't express (e.g. derived attributes,
        // consent): the model returns them and they're merged over the mapping.
        if (method_exists($model, 'engageHubContactExtras')) {
            foreach ((array) $model->engageHubContactExtras() as $field => $value) {
                $payload[$field] = is_array($value) && is_array($payload[$field] ?? null)
                    ? array_replace($payload[$field], $value)
                    : $value;
            }
        }

        return $payload + $this->timestamps($model);
    }

    /**
     * The model's created_at / updated_at as ISO 8601. EngageHub uses updated_at
     * to skip an older update that arrives after a newer one (queues reorder).
     *
     * @return array<string, string>
     */
    private function timestamps(Model $model): array
    {
        if (! $model->usesTimestamps()) {
            return [];
        }

        $out = [];

        foreach (['created_at' => $model->getCreatedAtColumn(), 'updated_at' => $model->getUpdatedAtColumn()] as $field => $column) {
            $value = $column !== null ? $model->getAttribute($column) : null;

            if ($value instanceof \DateTimeInterface) {
                $out[$field] = $value->format(\DateTimeInterface::ATOM);
            }
        }

        return $out;
    }

    private function queues(): bool
    {
        return config('engagehub.dispatch', 'queue') === 'queue';
    }

    private function logRejection(string $kind, ItemResult $item): void
    {
        Log::warning("EngageHub rejected {$kind} sync", [
            'identity' => $item->identity,
            'errors' => $item->errors,
        ]);
    }
}
