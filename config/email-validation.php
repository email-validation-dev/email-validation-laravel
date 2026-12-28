<?php

// email-validation.org form rule settings. Publish with:
//   php artisan vendor:publish --tag=email-validation-config
return [
    // Your API key, from EV_API_KEY in .env (never commit it). A key with only the "Validate addresses" permission
    // and a daily credit cap is enough.
    'api_key' => env('EV_API_KEY'),

    // The US endpoint by default. For EU data residency: https://api-eu.email-validation.org (the same key works).
    // Only an unset EV_BASE_URL is the US endpoint: a set but empty or blank one (EV_BASE_URL=) sends nothing
    // (base_url_empty), so an EU app whose variable is empty never sends to the US.
    'base_url' => env('EV_BASE_URL', 'https://api.email-validation.org'),

    // The statuses that fail validation. catch_all and unknown pass unless you add them here.
    'fail_on' => ['invalid'],

    // Also fail disposable (throwaway) addresses: every one the API marks so, whatever its status.
    'block_disposable' => (bool) env('EV_BLOCK_DISPOSABLE', false),

    // Domains the rule `indisposable` always lets through, without a check or a credit: 'example.com', no subdomains.
    'allowed_domains' => [],

    // When the check cannot finish (a timeout, no connection, a 5xx or 429 answer, no credits, no key): true lets the
    // address through and logs a warning; false fails the field with the "unavailable" message. An empty EV_FAIL_OPEN=
    // counts as unset.
    'fail_open' => in_array(env('EV_FAIL_OPEN', true), [null, ''], true) || env('EV_FAIL_OPEN', true),

    // Seconds the API may spend on the check (5 to 15). A slow mail server then answers unknown, which is free.
    'timeout' => 5,

    // Seconds this app waits for the answer: a few seconds above `timeout`.
    'client_timeout' => 8,

    // The cache store for results (null: your default store) and how long a result is kept, in seconds, so a form
    // sent again is not charged again. Keys are a hash of the address; unknown results are never kept, a full mailbox
    // and a catch_all for 24 hours at most.
    'cache_store' => env('EV_CACHE_STORE'),
    'cache_ttl' => 3600,
];
