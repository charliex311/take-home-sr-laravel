<?php

return [

    /*
    | Pixelforge API. Each environment (local, deployed) has its own API key,
    | and each key has its own webhook URL, signing secret and usage report.
    */

    'base_url' => rtrim((string) env('PIXELFORGE_BASE_URL', 'https://pixelforge.promptedit.dev/v1'), '/'),

    'api_key' => env('PIXELFORGE_API_KEY'),

    'webhook_secret' => env('PIXELFORGE_WEBHOOK_SECRET'),

    /*
    | Markup on top of Pixelforge's cost, in basis points (2500 = 25%).
    | Kept as an integer so the charge can be computed without floats.
    */

    'markup_bps' => (int) env('PIXELFORGE_MARKUP_BPS', 2500),

    /*
    | Emails allowed to open the admin report, comma-separated.
    */

    'admin_emails' => array_values(array_filter(array_map(
        fn (string $email) => strtolower(trim($email)),
        explode(',', (string) env('ADMIN_EMAILS', '')),
    ))),

];
