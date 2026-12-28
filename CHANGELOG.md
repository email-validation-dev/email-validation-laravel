# Changelog

All notable changes to `email-validation/laravel`. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the package follows
[Semantic Versioning](https://semver.org/).

## [0.1.12] - 2026-12-28

- A form that refuses disposable addresses refuses every address that the API marks disposable, whatever its status.
  This holds for `indisposable` and for `valid_email` with `disposable` among its statuses (or
  `EV_BLOCK_DISPOSABLE=true`).
- On such a form, an answer kept before this update may be asked for once more, for one credit. You need not empty your
  cache. Other forms go on with the answers they have.

## [0.1.11] - 2026-12-23

- New: the rule `indisposable` (and `new Indisposable()`) refuses disposable addresses only, by asking our API about each new
  address, for one credit. It also refuses an address that the API marks disposable beside the status `invalid` or
  `unknown`. `valid_email` is unchanged.
- New setting `allowed_domains`: domains that `indisposable` lets through without a check.
- If another package or your own code has a rule named `indisposable`, that one is used.
- Both rules on one field use one check, also when it cannot finish or its result is `unknown`.
- A full mailbox and a `catch_all` are kept for 24 hours at most, as in our API, whatever `cache_ttl` says. An answer kept
  before this update stays until its old time is over: do not empty your cache for it.

## [0.1.9] - 2026-12-23

- Security fixes. Please update to 0.1.9.

## [0.1.7] - 2026-12-22

- Security fixes. Please update to 0.1.7.

## [0.1.6] - 2026-12-22

- The messages are also in German, Spanish, French and Brazilian Portuguese, by the app's locale. Messages you published
  yourself still win. If you wrote another language into the published `en` file, move it to that language's folder, for
  example `lang/vendor/email-validation/de/`.
- Tested on Laravel 13 as well.
- The README shows how to make a form wait less than 8 seconds.

## [0.1.5] - 2026-12-22

- The README shows the rule for a form that edits a saved user: only a changed address is checked, so a user whose
  mailbox has died since can still save the rest. No code change.

## [0.1.4] - 2026-12-22

### Security

- Security fixes. Please update to 0.1.5.

### Changed

- Needs Laravel 10.50.4, 11.56.1, 12.74.0 or 13.44.1, or a later one of these series (was any 10, 11, 12 or 13). On an
  older one, run `composer update laravel/framework --with-all-dependencies`. Please move to 12 or 13. This package's
  code is unchanged.
- Lumen 10 and 11, and other apps with the separate `illuminate/*` packages instead of `laravel/framework`, can no
  longer install this package: those packages ended at 10.49.0 and 11.51.0. We never tested it on Lumen.

## [0.1.3] - 2026-12-19

- An `EV_BASE_URL` or `base_url` that is set but empty or blank (`EV_BASE_URL=`, `''`, spaces) no longer falls back to
  the US API: nothing is sent, one warning says `base_url_empty`, and `fail_open` decides whether the address passes.
  Only an unset `EV_BASE_URL` (or a null `base_url`) is the US default, so an EU app whose variable is empty never
  sends its visitors' addresses or its key to the US.

## [0.1.2] - 2026-12-08

- The address is `#[\SensitiveParameter]` in `ValidEmail::validate()` and in the `valid_email` string rule too, so the
  package's own frames in a stack trace show it as a `SensitiveParameterValue` (Laravel's validator frames above them
  still hold the value).
- Wording only: the 0.1.1 entry and a code comment no longer say that a timeout out of range is refused as a
  setting. Neither the SDK nor the package refuses it: the API answers a timeout outside 5–15 seconds with a 400
  `invalid_request`, so every check then fails open or closed as configured. The 0.1.1 entry no longer says that a
  stack trace never shows the address. A code comment no longer names `var_export` among the dumps it guards against.

## [0.1.1] - 2026-12-07

- A setting the SDK refuses (a key with a space in it, a `client_timeout` of 0 or not a number) no longer escapes the
  validator as an error: the check fails open or closed as configured, with one `bad_configuration` warning.
- The API key is never in an exception's trace or a dump of the checker (`var_dump`, `print_r`, `dump()`, `dd()`):
  the key parameters are `#[\SensitiveParameter]`, the checker keeps the key outside its properties, and a checker
  cannot be serialised.
- Parameters that hold an address are `#[\SensitiveParameter]` too, so the package's own frames in a stack trace show
  it as a `SensitiveParameterValue`.

## [0.1.0] - 2026-11-06

- First version: the `ValidEmail` validation rule and the string rule `valid_email` (with the statuses that fail as
  parameters, e.g. `valid_email:invalid,disposable`), for Laravel 10 to 13 on PHP 8.1 or newer, on the official PHP
  SDK (`email-validation/sdk` ^1.1). The service provider is discovered automatically.
- Fails `invalid` by default; `block_disposable` (`EV_BLOCK_DISPOSABLE`) fails `disposable` too, and `fail_on` or the
  rule's `failOn` takes any of `invalid`, `disposable`, `catch_all` and `unknown`.
- Fails open with one warning (error code and request id, never the address) when the check cannot finish;
  `fail_open: false` fails the field with the "unavailable" message instead. Never retried; API timeout 5 s, client
  timeout 8 s by default.
- Results are kept in the app's cache under a SHA-256 hash of the normalised address (one hour by default), so a form
  sent again is not charged again; `unknown` results are not kept.
- EU data residency with `EV_BASE_URL=https://api-eu.email-validation.org`; the endpoint must be `https://` (plain
  `http://` only to a loopback host).
- Messages in the `email-validation` translation namespace, publishable with
  `php artisan vendor:publish --tag=email-validation-lang`.
