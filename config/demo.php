<?php

return [

    /*
    |--------------------------------------------------------------------------
    | X-Cipi-Runtime header
    |--------------------------------------------------------------------------
    |
    | Every response says where it ran: "server; host=…; release=…" or
    | "lambda; function=cipi-billing-web; version=7; instance=…; cold=yes".
    | It names the server's host: turn it off outside a demo.
    |
    */

    'runtime_header' => (bool) env('DEMO_RUNTIME_HEADER', true),

    /*
    |--------------------------------------------------------------------------
    | Webhook secret
    |--------------------------------------------------------------------------
    |
    | /webhooks/payments accepts only bodies signed with this secret:
    | X-Signature: sha256=<hex HMAC-SHA256 of the raw body>. On Lambda it is
    | read from SSM Parameter Store, where Cipi puts every value of the .env.
    |
    */

    'webhook_secret' => env('WEBHOOK_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Heavy report
    |--------------------------------------------------------------------------
    |
    | /exports/heavy?seconds=N burns CPU for N seconds (at most this), to show
    | a request longer than API Gateway's 28 seconds running on Lambda in
    | offload mode. Keep it under serverless.web.timeout in cipi.yml.
    |
    */

    'heavy_max_seconds' => (int) env('DEMO_HEAVY_MAX_SECONDS', 90),

];
