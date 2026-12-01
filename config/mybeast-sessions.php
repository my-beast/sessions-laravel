<?php

declare(strict_types=1);

/*
 * My Beast sessions: recordings of this app's pages and the journey of its signed-in people, sent to Sessions at
 * services.my-beast.com/sessions. Every key and URL comes from the project's page there (its setup guide shows the
 * .env block: the Overview until Sessions first hears the app, then "Setup guide").
 *
 * Missing or malformed values switch the SDK off - it never throws at boot and never breaks a page.
 */
return [
    // false switches everything off (tests, a local checkout without the service).
    'enabled' => (bool) env('MYBEAST_SESSIONS_ENABLED', true),

    // The service, e.g. https://services.my-beast.com/sessions (no trailing slash needed).
    'url' => env('MYBEAST_SESSIONS_URL'),

    // pk_…: names the project in the browser. Not a secret.
    'public_key' => env('MYBEAST_SESSIONS_PUBLIC_KEY'),

    // sig_….…: signs the client tokens browser pages carry. Keep it on the server only.
    'signing_key' => env('MYBEAST_SESSIONS_SIGNING_KEY'),

    // sk_….…: this server's secret for the service's API - the journey's steps, the key flows, a person's objection,
    // erasing a person's or an account's recordings or journey, and the masking canary's read-back of a test person's
    // recordings. Without it none of these happen.
    'secret' => env('MYBEAST_SESSIONS_SECRET'),

    // Sent with everything: production, staging, local, … (lowercase letters, digits, _ and -).
    'environment' => env('MYBEAST_SESSIONS_ENVIRONMENT', env('APP_ENV', 'production')),

    // How long a client token lives, in seconds (at most 3600; the page gets a fresh one on every response).
    'token_ttl' => (int) env('MYBEAST_SESSIONS_TOKEN_TTL', 1800),

    /*
     * What leaves this server (README, "Receive at your own address"):
     *   full       everything - the same as leaving this unset;
     *   no_person  recordings without who they are of: masked ones only, each signed as nobody's but its own
     *              (`anon:<recording>`), and no journey steps;
     *   nothing    no call to the service at all: recordings are kept on the record disk, and nowhere else.
     * Anything but `full` holds only with receiving on (below): a page that uploads straight to the service sends
     * everything, so without receiving the pages get no config and record nothing.
     */
    'sends' => env('MYBEAST_SESSIONS_SENDS'),

    // The record at home: a disk (config/filesystems.php - a bucket in your own cloud, or a folder) every chunk is
    // written to as it came, before anything is sent, below this prefix. How long it is kept there is the disk's own
    // rule (a bucket's lifecycle).
    'record_disk' => env('MYBEAST_SESSIONS_RECORD_DISK'),
    'record_prefix' => env('MYBEAST_SESSIONS_RECORD_PREFIX', 'mybeast-sessions'),

    /*
     * Receiving: the pages upload their recordings' chunks to this app, which keeps them on the record disk and
     * passes them on (mybeast:sessions-forward, every minute) - so a visitor's address never reaches the service,
     * and what leaves is this server's to decide. Off until MYBEAST_SESSIONS_RECEIVE=true, and then on only with
     * MYBEAST_SESSIONS_SENDS said in so many words, the record disk named and the pages' origins listed; a line left
     * out keeps it off (the log says which), and the pages then record nothing at all.
     */
    'receive' => [
        'enabled' => (bool) env('MYBEAST_SESSIONS_RECEIVE', false),

        // POST {path}/v1/parts/{recording}. Sessions::clientConfig() hands the page this address as its `url`.
        'path' => env('MYBEAST_SESSIONS_RECEIVE_PATH', 'mybeast/sessions'),

        // The sites whose pages may upload here, comma-separated: https://app.example.com,https://www.example.com
        'origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('MYBEAST_SESSIONS_RECEIVE_ORIGINS', ''))))),

        // An unmasked chunk is refused here. The service's own rule is per environment and not known to this app;
        // false only where the project allows unmasked recordings.
        'mask_required' => (bool) env('MYBEAST_SESSIONS_RECEIVE_MASK_REQUIRED', true),

        // Uploads a minute: of one recording (a tab sends about 12), and in all.
        'per_minute' => ['recording' => 60, 'key' => 6000],

        // Chunks one run of mybeast:sessions-forward passes on at the most.
        'forward_per_run' => (int) env('MYBEAST_SESSIONS_FORWARD_PER_RUN', 600),
    ],

    /*
     * The journey: one step per page shown or write taken by a signed-in person, kept by this server after the answer
     * went out (Journey\RecordJourneyStep) and sent from a file spool. Route names, statuses, timings and the NAMES
     * of refused fields only - never a value, a message or a URL - so it needs no recording and no masking. Who the
     * person is, and whether they objected: Sessions::journeyUsing(…) in a service provider.
     */
    'journey' => [
        // Off unless switched on (and the URL and the secret above are set).
        'enabled' => (bool) env('MYBEAST_SESSIONS_JOURNEY', false),

        // true: the SDK adds its middleware to the end of the `web` group itself. false: add
        // MyBeast\Sessions\Laravel\Journey\RecordJourneyStep where you want it (once).
        'middleware' => true,

        // Requests that are no one's step (route names, `*` wildcards): autosaves, polling, pages never to be followed.
        // The SDK's own routes (mybeast.*) and broadcasting's sign-in are always skipped.
        'skip_routes' => [],

        // JSON reads that ARE steps (route names, `*` wildcards): a sheet's or a list's data a key flow counts as a
        // visit. Any other JSON read (polling, badges, a search box) is no step.
        'data_reads' => [],

        // The flash key of the error toast a write sent back shows (null: none), and how the toasts that stand for a
        // server error begin (a production app turning a 5xx into "it did not go through"): those are errors, the
        // others refusals. Sessions::journeyUsing(serverError: …) decides instead, when given.
        'error_toast' => 'error',
        'server_error_toasts' => [],

        // The header that carries the request's id - its log lines' (mybeast/logs-laravel sets it on every answer;
        // a proxy's on the request does too): each step names its request, so Sessions opens exactly its lines in
        // Logs. null: none.
        'request_id_header' => 'X-Request-Id',

        // Your key flows: a class implementing MyBeast\Sessions\Laravel\Flows\KeyFlows. A deploy step pushes them:
        // php artisan mybeast:sessions-flows
        'flows' => null,

        // Where steps wait to be sent (files - never the database). Each server keeps its own.
        'spool_path' => env('MYBEAST_SESSIONS_SPOOL_PATH', storage_path('app/private/mybeast-sessions-spool')),

        // After a response, the spool is sent once its oldest step has waited this many seconds (or a full batch
        // waits) - one request carries many steps. 0: after every response that kept a step. The scheduler sends
        // whatever is left every minute regardless.
        'flush_after' => (int) env('MYBEAST_SESSIONS_FLUSH_AFTER', 10),
    ],
];
