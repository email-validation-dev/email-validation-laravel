# email-validation.org for Laravel

A validation rule that fails addresses that cannot receive email, checked with the
[email-validation.org](https://email-validation.org/) API through the official PHP SDK (`email-validation/sdk`).

```php
use EmailValidation\Laravel\ValidEmail;

$request->validate([
    'email' => ['bail', 'required', 'email', new ValidEmail()],
]);
```

Or, in place of the rule object, the string rule with the statuses that fail as parameters:

```php
$request->validate([
    'email' => 'bail|required|email|valid_email:invalid,disposable',
]);
```

To refuse disposable (throwaway) addresses only, use `indisposable` or `new Indisposable()`:

```php
$request->validate([
    'email' => 'bail|required|email|indisposable',
]);
```

Docs: https://email-validation.org/docs/guides/laravel/. Laravel 10.50.4, 11.56.1, 12.74.0 or 13.44.1 or a later one of
these series, and PHP 8.1 or newer (tested with Laravel 12 and 13 on PHP 8.5).

**Have an older Laravel? Update it: `composer update laravel/framework --with-all-dependencies`.** Older versions have
[published weaknesses](https://github.com/laravel/framework/security/advisories) of critical severity, in Laravel
itself and not in this package. For three others of high severity the advisories name a fix for Laravel 12 and 13
only: please move to one of them.

A form that edits a saved user sends the address again each time. Check it there only when it has changed, or a user
whose mailbox has died since could save nothing on that form any more:

```php
use EmailValidation\Laravel\ValidEmail;
use Illuminate\Validation\Rule;

$request->validate([
    'email' => ['bail', 'required', 'email', Rule::when($request->input('email') !== $user->email, [new ValidEmail()])],
]);
```

## Install

```bash
composer require email-validation/laravel
```

Composer installs the PHP SDK too. The service provider is discovered automatically. Set your API key in
`.env` as `EV_API_KEY` (never in code); `php artisan vendor:publish --tag=email-validation-config` copies the settings
to `config/email-validation.php`.

## What it does

- **Which statuses fail.** Only `invalid` by default; set `EV_BLOCK_DISPOSABLE=true` (or `block_disposable`) to fail
  `disposable` too: then every address that the API marks disposable fails, whatever its status. `catch_all` and
  `unknown` pass unless you add them to `fail_on`, or to the rule:
  `new ValidEmail(failOn: ['invalid', 'disposable', 'catch_all'])`.
- **Disposable addresses only.** `indisposable` fails an address that the API marks disposable, whatever its status,
  and what is no address at all. An address that cannot receive email passes it: use `valid_email` for that. Both
  rules on one field use one check, also when it cannot finish or its result is `unknown`. Domains in
  `allowed_domains` pass without a check. A line `indisposable` in your app's own `validation.php` is used as its
  message. If another package or your own code has a rule named `indisposable`, that one is used. Moving to it:
  https://email-validation.org/docs/guides/laravel-disposable-email/.
- **Fail open.** A check that cannot finish (a timeout, no connection, a 5xx or 429 answer, no credits, no key, or
  a setting the SDK refuses, such as a key with a space in it or a `client_timeout` of 0: code `bad_configuration`)
  lets the address through and logs a warning with the error code and request id, never the address. Set
  `EV_FAIL_OPEN=false` (or `new ValidEmail(failOpen: false)`) to fail the field with "We could not check …" instead.
- **Fast.** The API may spend 5 seconds (`timeout`), the app waits 8 (`client_timeout`), and nothing is retried.
- **One charge per address.** Each completed check costs one credit; `unknown` results, malformed addresses and the
  test addresses on `sandbox.email-validation.org` are free. A result is kept in your cache (`cache_store`,
  `cache_ttl`, default one hour; a full mailbox and a `catch_all` 24 hours at most) under a SHA-256 hash of the
  trimmed, lower-cased address, so a form sent again is as a rule not charged again. Only the status and whether the
  address is marked disposable are kept. `unknown` results are not kept.
- **EU data residency.** `EV_BASE_URL=https://api-eu.email-validation.org` (the same key works). The endpoint must be
  `https://` (plain `http://` only to `localhost`, `127.0.0.1` or `[::1]`); otherwise nothing is sent and `fail_open`
  decides. An `EV_BASE_URL` (or `base_url`) that is set but empty or blank is never the US default: nothing is sent,
  with `base_url_empty`, and `fail_open` decides; only an unset one is the US endpoint.
- **The API key** is sent only in the `Authorization` header to the endpoint above. It is never in a log line, a
  validation message, an exception's trace, a dump of the checker (`var_dump`, `print_r`, `dump()`, `dd()`) or the
  cache; a checker cannot be serialised. Laravel itself keeps every env-backed setting in its config, the key
  included: `php artisan config:cache` writes it to `bootstrap/cache/config.php`, and `php artisan config:show
  email-validation` and `dd(config())` print it. That is Laravel's, not this package's: keep those out of what you
  share.
- **Messages.** In English, German, Spanish, French and Brazilian Portuguese, by the app's locale (`APP_LOCALE`), in the
  `email-validation` translation namespace. Publish them with
  `php artisan vendor:publish --tag=email-validation-lang` to change them or add a language. They never show the API's
  own error text.

## A shorter wait

A visitor waits 8 seconds at most. For a form that must answer sooner, publish the settings and lower the one that is
yours, in `config/email-validation.php`:

```php
'client_timeout' => 3,
```

After 3 seconds the form goes on. The address passes and your log has one warning with the code `timeout`, or the field
fails with "We could not check …" when `fail_open` is false. The check may still finish on our side and use its credit,
and its result is not kept, so do not go lower than you need. `timeout` is the API's own limit and stays at 5, its lowest.

## Licence

MIT
