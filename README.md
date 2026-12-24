# laravel-notideus

Official Laravel integration for the [Notideus](https://notideus.io) email and
WhatsApp API. MIT licensed.

Bridges the [`notideus/notideus-php`](https://github.com/notideus/sdk-php) SDK
into Laravel: a configurable `NotideusClient` singleton, a `Notideus` facade,
a `notideus` mail transport (so any `Mail::send()` or Mailable rides the API),
and a Notifications channel.

Requires PHP 8.2+ and Laravel 10/11/12. The service provider and facade alias
are auto-discovered — nothing to register in `config/app.php`.

## Install

```bash
composer require notideus/laravel-notideus
```

## Configuration

Publish the config:

```bash
php artisan vendor:publish --tag=notideus-config
```

| Env var               | Config key     | Default                   | Notes                                          |
| --------------------- | -------------- | ------------------------- | ---------------------------------------------- |
| `NOTIDEUS_API_KEY`    | `api_key`      | —                         | your `nt_live_…` key                            |
| `NOTIDEUS_BASE_URL`   | `base_url`     | `https://api.notideus.io` | override for self-hosting                       |
| `NOTIDEUS_TIMEOUT`    | `timeout`      | `30.0`                    | request timeout (seconds)                       |
| `NOTIDEUS_MAX_RETRIES`| `max_retries`  | `2`                       | retries for network errors, 5xx and 429         |
| `NOTIDEUS_FROM_ADDRESS`| `from_address`| —                         | reserved — not consumed yet (see below)         |
| `NOTIDEUS_FROM_NAME`  | `from_name`    | —                         | reserved — not consumed yet (see below)         |

The client is registered as a singleton — `app('notideus')`, also aliased to
`Notideus\NotideusClient` — built from this config.

`NOTIDEUS_FROM_ADDRESS` and `NOTIDEUS_FROM_NAME` are reserved for a future
release: nothing reads them today (the provider only consumes `api_key`,
`base_url`, `timeout` and `max_retries`). For an app-level default sender,
use Laravel's `mail.from` config or pass `from` explicitly per send.

## Usage

All SDK resources are reachable through the `Notideus` facade:

```php
use Notideus\Laravel\Facades\Notideus;

$email = Notideus::emails()->send([
    'from' => 'Acme Inc <noreply@acme.com>',
    'to' => ['jane@example.com'],
    'subject' => 'Welcome',
    'html' => '<p>Hi {{name}}</p>',
    'variables' => ['name' => 'Jane'],
    'tags' => ['welcome'],
    'idempotency_key' => 'req-123',
]);
```

`events()`, `contacts()`, `lists()`, `segments()`, `broadcasts()`,
`unsubscribe()`, `plans()`, `webhooks()`, `inbound()` and `whatsapp()` work the
same way.
Params and responses use snake_case exactly like the API — see the
[API reference](https://notideus.io/docs) and the `notideus/notideus-php`
README for the full resource surface.

To start automations from your application, send a custom event with exactly one recipient (`email` or `contact_id`):

```php
$result = Notideus::events()->send([
    'event' => 'user.created',
    'email' => 'ada@example.com',
    'payload' => ['first_name' => 'Ada', 'plan' => 'Pro'],
    'idempotency_key' => 'signup-42',
]);
```

The API accepts the event for asynchronous dispatch; it does not mean the email was delivered. Replaying an `idempotency_key` returns the same event with `created: false` and never creates a duplicate run.

### Lists, segments and broadcasts

Lists and segments need the `contacts:read` / `contacts:write` scopes;
broadcasts need `broadcasts:read`, `broadcasts:write` and `broadcasts:send`.

```php
use Notideus\Laravel\Facades\Notideus;
use Notideus\NotideusException;

// A list, filled from your users: bulk upserts up to 1000 contacts per call,
// and its list_ids only adds memberships
$beta = Notideus::lists()->create(['name' => 'Beta testers']);
User::where('beta', true)->chunk(1000, function ($users) use ($beta) {
    Notideus::contacts()->bulk($users->map(fn (User $user) => [
        'email' => $user->email,
        'list_ids' => [$beta['id']],
    ])->values()->all());
});

// A live, rule-based segment
$pro = Notideus::segments()->create([
    'name' => 'Pro beta testers',
    'conditions' => [
        ['field' => 'lists', 'operator' => 'contains', 'value' => $beta['id']],
        ['field' => 'properties.plan', 'operator' => 'equals', 'value' => 'pro'],
    ],
]);

// A broadcast to it, sent now (or ->schedule($id, now()->addDay()))
$broadcast = Notideus::broadcasts()->create([
    'subject' => 'Your new dashboard is ready',
    'from' => 'Acme <news@acme.com>',
    // The content must contain {{unsubscribe_url}}: write @{{unsubscribe_url}} in a
    // Blade view so Blade leaves it for Notideus to fill in.
    'html' => view('emails.dashboard')->render(),
    'segment_ids' => [$pro['id']],
]);

try {
    Notideus::broadcasts()->send($broadcast['id']);
} catch (NotideusException $e) {
    if ($e->getErrorCode() !== 'broadcast_not_ready') {
        throw $e;
    }
    // e.g. ['no_audience', 'sender_domain_unverified', 'missing_unsubscribe_link']
    logger()->warning('broadcast not ready', ['issues' => $e->getIssues()]);
}

$stats = Notideus::broadcasts()->stats($broadcast['id']);
```

`schedule()` accepts an RFC 3339 string or any `DateTimeInterface`, so
Carbon instances work as they are. See the `notideus/notideus-php` README for
every method.

### WhatsApp

Messages go one at a time from a WhatsApp number connected to your workspace.
The key needs the `whatsapp:send` scope, and `whatsapp:read` to open the files
customers send.

```php
Notideus::whatsapp()->messages()->send([
    'to' => $order->phone,
    'template' => [
        'name' => 'order_shipped',
        'language' => 'en',
        'variables' => ['order_number' => (string) $order->number],
        // For this message only, instead of the template's own document:
        'media' => ['url' => $order->invoice_url, 'filename' => "Invoice {$order->number}.pdf"],
    ],
    'idempotency_key' => "order-{$order->number}-shipped",
]);

// Within 24 hours of the person's last message:
Notideus::whatsapp()->messages()->send([
    'to' => $order->phone,
    'text' => 'When do you want your order?',
    'buttons' => ['Today', 'Tomorrow'],
]);

// What each campaign brings in; a reference is recorded only once
Notideus::whatsapp()->sales()->record([
    'to' => $order->phone,
    'amount' => $order->total,
    'currency' => 'EUR',
    'reference' => (string) $order->number,
    'sold_at' => $order->created_at,
]);
```

Images, videos, sounds, stickers, locations and contacts go the same way, and
`messages()` also has `get()`, `react()` and `file()`: see the
`notideus/notideus-php` README.

## Mail

Point the default mailer at the `notideus` transport:

```dotenv
MAIL_MAILER=notideus
```

```php
// config/mail.php
'mailers' => [
    'notideus' => [
        'transport' => 'notideus',
    ],
],
```

Every `Mail::send()`, Mailable, and `mail`-channeled notification now goes
through the API. The transport maps the message's from, to, subject and HTML
(plus the text alternative, reply-to and attachments when set) onto
`POST /v1/emails`, and derives an `idempotency_key` from the content so a
retried send never double-sends.

**Attachments:** files added with `attach()`, `attachData()` or a Mailable's
`attachments()` are sent base64-encoded in the `attachments` field — at most
10 per email, 10 MiB in total. A generic `application/octet-stream` type is
left out so the API derives it from the filename extension. Inline images
(`embed()` / `embedData()`) are not supported by the API and are skipped.
A rejected file throws the PHP SDK's `NotideusException`, whose
`getErrorCode()` says why (`blocked_type`, `too_large`, …).

```php
Mail::send([], [], function ($message) {
    $message->to('jane@example.com')
        ->from('noreply@acme.com', 'Acme Inc')
        ->subject('Your invoice')
        ->html('<p>Your invoice is attached.</p>')
        ->attach(storage_path('invoices/facture.pdf'), ['mime' => 'application/pdf']);
});
```

**Tracking:** the Laravel mailer rides `POST /v1/emails`; pass per-message
tracking by configuring the underlying `notideus/notideus-php` client when
sending via the SDK directly (`$notideus->emails()->send([... 'track_opens' => true ...])`).

## Notifications

Route a notification through the `NotideusChannel` and define `toNotideus()`.
Return the channel's class name from `via()` — the provider registers no named
`notideus` notification driver:

```php
use Illuminate\Notifications\Notification;
use Notideus\Laravel\Notifications\NotideusChannel;

final class WelcomeNotification extends Notification
{
    /** @return array<string> */
    public function via(mixed $notifiable): array
    {
        return [NotideusChannel::class];
    }

    /** @return array<string, mixed> */
    public function toNotideus(mixed $notifiable): array
    {
        return [
            'from' => 'Acme <noreply@acme.com>',
            'subject' => 'Welcome',
            'html' => '<p>Hi Jane</p>',
        ];
    }
}
```

The recipient comes from `routeNotificationFor('notideus')`, then
`routeNotificationFor('mail')`, then the notifiable's `$email` property, and
is sent as `to` unless `toNotideus()` sets it itself. The returned array takes
the same snake_case params as `emails()->send()`.

## Error handling

Request-level failures throw `Notideus\NotideusException`:

```php
use Notideus\NotideusException;

try {
    Notideus::emails()->send([…]);
} catch (NotideusException $e) {
    if ($e->getErrorCode() === 'from_domain_not_verified') { … }
    if ($e->getErrorCode() === 'rate_limited') {
        $e->getRetryAfter(); // seconds to wait
        $e->getReason(); // optional admin note on account_suspended
    }
    $e->getStatus(); // HTTP status
}
```

## Development

```bash
composer install
composer test    # phpunit via orchestra/testbench — mocked Guzzle, no infra needed
composer lint    # phpcs
composer stan    # phpstan analyse
```

**Pre-Packagist note.** `composer.json` currently pins the core SDK through a
temporary vcs repository (`notideus/notideus-php: dev-main as 1.0.0` pointing
at the GitHub repo), so `composer install` resolves it straight from source.
For fully offline work, swap the vcs entry for a `path` repository pointing at
a sibling `sdk-php` checkout. After `notideus/notideus-php` is submitted to
Packagist, clean this up: drop the `repositories` entry and require `^1.0`.

## Releasing

1. Update `version` in `composer.json` and merge to `main`.
2. Create a GitHub Release with tag `v<version>` — it must match
   `composer.json`, the `publish` workflow verifies this and fails otherwise.
3. The `publish` workflow runs the full gate (`composer validate`, `install`,
   `lint`, `stan`, `test`). There is no publish step and **no secrets at
   all**: Packagist auto-updates the package from the release tag.
4. **One-time setup**: submit the repository on
   [packagist.org](https://packagist.org) (GitHub hook or manual "Update"
   enables auto-sync from tags). Unlike npm, Packagist has no
   registry-existence prerequisite — the very first release can go straight
   through the workflow.
