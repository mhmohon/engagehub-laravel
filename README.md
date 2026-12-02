# engagehub/laravel

Laravel bridge for the EngageHub SDK: install it in any Laravel app and its users (and any other models you choose) mirror into your EngageHub workspace as contacts — a one-time backfill plus automatic ongoing sync — and you get an ergonomic `EngageHub::track()` for events.

> **Status (Nov 2026):** speaks EngageHub's REST API v1 (phase 1a: contacts, events, ping). Contract: [apps/engagehub/docs/data-sync/06-rest-api-and-webhooks.md](../../apps/engagehub/docs/data-sync/06-rest-api-and-webhooks.md). Not on Packagist or npm yet: install from this repository. Plans, subscriptions and objects come in phase 1b.

## Install

```jsonc
// composer.json of the consuming Laravel app — both path repos are needed
"repositories": [
  { "type": "path", "url": "/path/to/engagehub/packages/engagehub-php", "options": { "symlink": true } },
  { "type": "path", "url": "/path/to/engagehub/packages/engagehub-laravel", "options": { "symlink": true } }
]
```

```bash
# Pulls in engagehub/engagehub-php (^0.5) automatically
composer require engagehub/laravel:^0.11
php artisan vendor:publish --tag=engagehub-config
```

Versions come from the `"version"` field in each package's `composer.json`: engagehub/laravel 0.11.0
(matching `EngageHubServiceProvider::VERSION`, sent in the User-Agent) and engagehub/engagehub-php
0.5.0 (matching `EngageHubClient::VERSION`). Bump a package's field and its constant together when
it changes. Drop the field once the packages are published from their own git repositories with tags.

```dotenv
ENGAGEHUB_API_KEY=eh_live_...            # EngageHub: Integrations → Connect an app
ENGAGEHUB_BASE_URL=https://your-engagehub-host/api/v1
ENGAGEHUB_DISPATCH=queue               # queue (recommended, needs a worker) | sync (inline HTTP)
```

Verify: `php artisan engagehub:status`.

## Install with a handoff code (0.9+)

EngageHub's **Connect an app → With your AI tool** gives a one-time code (30
minutes, one use) inside a line to paste into an AI coding tool. The tool, or you, runs:

```bash
composer require engagehub/laravel
php artisan engagehub:install --code=hnd_... --url=https://your-engagehub-host/api/v1
```

It swaps the code for the app's API key (`POST /api/v1/handoff`), writes `ENGAGEHUB_API_KEY` and
`ENGAGEHUB_BASE_URL` to `.env` without printing the key, publishes the config, and runs
`engagehub:status`. Using a code makes a new key for the app: the old one stops working.

A code from step 1 of **Connect an app → With your AI tool** (0.10+) is for an app EngageHub
hasn't made yet. The tool reads the app's code and describes it with `--about`, inline JSON or
the path to a JSON file:

```bash
php artisan engagehub:install --code=hnd_... --url=https://your-engagehub-host/api/v1 \
  --about='{"name":"Shop","environment":"local","sells":["subscriptions"],"trial":{"on":true,"days":14,"kind":"date","after":"stops"},"credits":{"on":false},"kinds":{"on":false}}'
```

EngageHub makes the app and a group of the same name, or "Shop 2", "Shop 3"… when the name is
taken.

The command also reports to EngageHub's checklist as it goes (0.11+): the Laravel, PHP and
package versions before the code is used, and what the background work needs at the end.

## Set up sync from EngageHub (0.6+)

With the package installed and `ENGAGEHUB_API_KEY` / `ENGAGEHUB_BASE_URL` set, you do not have
to edit `config/engagehub.php`. In EngageHub open **Integrations → your app → Set up sync**:

1. Tick what the app has: users, plans, subscriptions, payments.
2. Pick the model that holds each, and the column for each field. EngageHub guesses most of it.
3. **Preview 5 rows**: the app builds them itself under the unsaved setup.
4. **Save**, then **Sync existing data**.

The app fetches the setup on `engagehub:poll` (every minute; the scheduler must run) or at once
when EngageHub can reach `/engagehub/commands`. New and changed rows sync as they happen in new
requests; restart queue workers (`php artisan horizon:terminate`) so they observe new models too.

What EngageHub can see and ask for is limited:

- It gets model names, tables and column **names and types**, never values (except the 5 preview
  rows you ask for, built from the columns you mapped).
- Password, token, secret, API key, two-factor and similar columns, and each model's `$hidden`
  columns, are never listed and cannot be mapped.
- The app checks every mapping it receives: only listed models and columns, no relation paths,
  known pipes only. Anything else is refused and reported back.
- `engagehub.discovery.models` limits the models offered (`null` = all of `app/Models`, a list,
  or `false` for none). A model mapped in `config/engagehub.php` always uses that mapping.

## Sync a model

Option 1 — trait (models you own):

```php
use EngageHub\Laravel\Concerns\SyncsToEngageHub;

class User extends Authenticatable
{
    use SyncsToEngageHub;

    // Optional overrides:
    public function toEngageHubContact(): array          // field mapping (default: id→external_id, email, name split)
    {
        return [
            'external_id' => (string) $this->id,
            'email' => $this->email,
            'first_name' => $this->first_name,
            'attributes' => ['role' => $this->role, 'tier' => $this->subscription_tier],
            'updated_at' => $this->updated_at?->toIso8601String(), // lets EngageHub skip late, older updates
        ];
    }

    public function engageHubShouldSync(): bool          // gate rows (e.g. skip internal users)
    {
        return ! $this->is_test_account;
    }

    public function engageHubWatchedAttributes(): array  // only these changes trigger a sync
    {
        return ['email', 'first_name', 'subscription_tier', 'role'];
    }
}
```

Option 2 — config mapping (no model changes), in `config/engagehub.php`:

```php
'sync' => [
    'models' => [
        App\Models\User::class => [
            'external_id' => 'id',
            'map' => ['email' => 'email', 'name' => 'name'], // full name, split into first/last
            'attributes' => ['role'],
        ],
    ],
],
```

Shared names (0.7+): a keyed entry sends a column under another name, `'attributes' => ['role', 'credits_limit' => 'credits']`.
Use EngageHub's shared names (`credits_remaining`, `credits_limit`, `credits_used`, `trial_ends_at`, `renews_at`,
`activated_at`) so one segment, merge tag or meter works for every app you connect, whatever each app calls the column.

From another table (0.8+): when a value lives beside the users table, name the table, the column that
points at the person and the column to send. The newest row's value is sent; `'sum' => true` adds up all
of the person's rows. A change to that table syncs the person again.

```php
'attributes' => [
    'credits_used' => ['from' => App\Models\Wallet::class, 'by' => 'user_id', 'column' => 'used'],
    'credits_spent' => ['from' => App\Models\CreditLog::class, 'by' => 'user_id', 'column' => 'credit', 'sum' => true],
],
```

`'key' => 'uuid'` matches `by` against another column of the user instead of its id.

Worked out (0.8+): when no column holds a value, work it out from two. Each side is a column of the
model, a number, or another table's column as above; the operator is `+`, `-`, `*` or `/`. `'min' => 0`
keeps it from going below a floor. An empty side, or dividing by 0, sends nothing. A change to either
side syncs the person again.

```php
'attributes' => [
    'credits_remaining' => ['calc' => ['credits', '-', 'credits_used'], 'min' => 0],
    'credits_after_logs' => ['calc' => ['credits', '-', ['from' => App\Models\CreditLog::class, 'by' => 'user_id', 'column' => 'credit', 'sum' => true]]],
],
```

A user who opted out of marketing in your app: `'unsubscribed' => 'marketing_opt_out'` (a flag or a date column)
turns the contact's email consent off in EngageHub. A sync only ever takes consent away.

Either way: `created`/`updated` push the contact (queued by default, with `created_at`/`updated_at`), and `deleted` tells EngageHub the user is gone, so they leave the group there (`ENGAGEHUB_ON_DELETE=delete`, the default, or `ignore`). With `SoftDeletes`, a soft delete counts as a delete and `restore()` syncs the user again. The contact row stays in EngageHub, so an unsubscribe is never forgotten.

**List trait models in `engagehub.sync.models` too** (numeric entry, no mapping) so the backfill can find them:

```php
'models' => [App\Models\User::class],
```

## Plans, subscriptions and payments, from config alone

Apps differ: some have plans, some sell one-off bundles, some log billing webhooks instead of keeping a payments
table. Register only what your app has; every entry is config, so nothing in the app's own code changes.

```php
'models' => [
    // A plan. Sources can take pipes: the price is stored in dollars here.
    App\Models\Plan::class => [
        'as' => 'plan',
        'map' => ['name' => 'name', 'amount_cents' => 'amount|cents', 'interval' => 'type'],
        'values' => ['interval' => ['monthly' => 'month', 'yearly' => 'year']],
    ],

    // A subscription that points at its plan by another column: a lookup finds the plan.
    LemonSqueezy\Laravel\Subscription::class => [
        'as' => 'subscription',
        'contact' => 'billable_id',
        'plan' => ['from' => 'variant_id', 'lookup' => App\Models\Plan::class, 'by' => 'variant_id'],
        'map' => ['status' => 'status', 'current_period_ends_at' => 'renews_at'],
        'values' => ['status' => ['on_trial' => 'trialing']],
    ],

    // A payment whose price lives on a related row, shared between 4 products.
    App\Models\BundleGrant::class => [
        'as' => 'payment',
        'external_id' => 'order_id|prefix:bundle_',
        'contact' => 'user_id',
        'plan' => 'plan_id',
        'map' => ['amount_cents' => 'plan.amount|cents|divide:4', 'paid_at' => 'created_at', 'refunded_at' => 'revoked_at'],
        'defaults' => ['currency' => 'USD'],
    ],

    // Payments from a table of stored billing webhooks: the package's mappers read the bodies.
    App\Models\Webhook::class => [
        'as' => 'payment',
        'using' => [EngageHub\Laravel\Mappers\LemonSqueezyWebhook::class, EngageHub\Laravel\Mappers\WarriorPlusIpn::class],
        'payload' => 'payload',  // column holding the body
        'contact' => 'user_id',  // column holding your user's id, if the table has one
        'lemonsqueezy' => [
            'plan' => ['lookup' => App\Models\Plan::class, 'by' => 'variant_id'],
            'subscription' => ['lookup' => LemonSqueezy\Laravel\Subscription::class, 'by' => 'lemon_squeezy_id'],
        ],
        'warriorplus' => ['plan' => ['lookup' => App\Models\Plan::class, 'by' => 'wplus_code']],
    ],
],
```

| Key | What it does |
| --- | --- |
| `map` | EngageHub field => source. A source is a column, a path through relations (`plan.amount`), and optional pipes. |
| pipes | `cents` (19.99 → 1999), `divide:n`, `multiply:n`, `prefix:x`, `upper`, `lower`. `divide` / `multiply` also take a column (`amount_cents\|divide:app_count`). Also allowed on `external_id`. |
| `only` | Sync only rows whose columns have these values: `['status' => ['paid', 'refunded']]` skips a pending order until it is paid. Works for contacts too. |
| `values` | Your value => EngageHub's, per field (statuses, intervals). |
| `defaults` | Fixed values for fields the table has no column for (`currency`). |
| `contact`, `plan`, `subscription` | The column holding the other record's id, or a lookup: `['from' => column here, 'lookup' => Model::class, 'by' => column there]`. A list of these is tried in order (first match wins), and `'when' => [column => value]` limits one to the rows it fits, e.g. `[['when' => ['type' => 'warriorplus'], 'from' => 'product_id', 'lookup' => Plan::class, 'by' => 'id'], ['from' => 'variant_id', 'lookup' => Plan::class, 'by' => 'variant_id']]`. |
| `cases` | Rows of one table that mean different things: `[['when' => ['plan_id' => 24], 'map' => ['trial_ends_at' => 'expires_at'], 'values' => ['status' => ['active' => 'trialing']]]]`. The first case whose `when` fits is laid over `map`, `values` and `defaults` for that row; `null` in a case's `map` leaves the field out. |
| `using` | Mapper class(es) for rows a column map cannot describe. The first that recognises the row wins. |

Payments: without a mapped `status`, a payment is `refunded` once `refunded_at` has a value and `paid` otherwise. A
payment with no amount is not sent, and a stored webhook that moved no money (or is in test mode) is skipped: nothing
is estimated. Payments are never deleted; a refund updates the same payment.

The mappers: `LemonSqueezyWebhook` counts an order as the first purchase and each renewal invoice as its own payment
(the "initial" invoice is the same money as its order); `WarriorPlusIpn` uses the same ids as EngageHub's WarriorPlus
sales webhook, so a sale that arrives both ways counts once. Write your own by implementing
`EngageHub\Laravel\Contracts\RecordMapper`.

## Meters (optional)

If people use something up in your app (credits, minutes, exports), say which attributes hold it, so EngageHub
shows usage and who is running out. Skip this if your app has nothing like it: EngageHub never guesses.

```php
// config/engagehub.php → 'sync'
'meters' => [
    'credits' => ['used' => 'credits_used', 'limit' => 'credits_limit'], // used out of an allowance (attribute names as sent)
    'exports' => ['used' => 'exports_count'],                     // no cap
],
```

The attributes must be ones a contact mapping already sends. `engagehub:sync` sends the meters; after that,
`engagehub:poll` sends them again only when the list changes.

## Backfill existing data

```bash
php artisan engagehub:sync                                  # all registered models
php artisan engagehub:sync --model="App\Models\User"        # one model
php artisan engagehub:sync --after-id=15000 --rpm=120       # resume + slower pacing
php artisan engagehub:sync --dry-run                        # count without sending
```

Chunked (500/request), rate-limit aware, resumable, exits non-zero if any rows were rejected.

## "Sync existing data" from EngageHub

Clicking **Sync existing data** on EngageHub's Integrations page runs the backfill in your app:

- **Pushed (0.4+):** EngageHub calls `POST /engagehub/commands` on your app at once. The request is
  signed with the SHA-256 of your API key, so there is nothing extra to configure; the backfill runs
  on the queue (`ENGAGEHUB_QUEUE`), so a **queue worker** must be running. The URL is `APP_URL` +
  `/engagehub/commands` and must be reachable from EngageHub (override with `ENGAGEHUB_COMMANDS_URL`,
  turn off with `ENGAGEHUB_COMMANDS=false`).
- **Polled (backup):** `engagehub:poll` runs every minute from your scheduler and picks up any
  command the push could not deliver. Keep `schedule:run` in your cron.

A command runs once, whichever way it arrives.

## Track events

```php
use EngageHub\Laravel\Facades\EngageHub;

EngageHub::track('order_shipped', $user, ['order_id' => $order->id]); // pass the model: sends external_id + email
EngageHub::track('order_shipped', ['external_id' => (string) $user->id], ['order_id' => $order->id]);
EngageHub::identify($user);                       // force a contact sync
EngageHub::identify(['external_id' => 'crm-77', 'email' => 'x@y.z']);
EngageHub::forget($user);                         // the user was deleted in your app
```

Pass the model to `track()` when you can: the event then carries the email too, so EngageHub can create the contact even if the event job runs before the user's sync job. An event with only an `external_id` EngageHub has never seen is rejected (`unknown_contact`).

Queued calls carry a pre-generated `event_id`, so queue retries dedupe server-side. Rejected items are logged to your app's log channel and shown in the connection's request log in EngageHub (Integrations → the app → Request log).

## Tests

```bash
composer install && composer test
```
