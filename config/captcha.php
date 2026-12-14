<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Self-Hosted Proof-of-Work CAPTCHA (ALTCHA-compatible)
    |--------------------------------------------------------------------------
    |
    | Runs 100% on this server with zero third-party script requests. The
    | browser automatically solves a lightweight SHA-256 Proof-of-Work
    | challenge in the background without requiring any user clicks.
    |
    */

    'enabled' => (bool) env('CAPTCHA_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | HMAC Signing Key
    |--------------------------------------------------------------------------
    |
    | Used to sign generated challenges so clients cannot forge them.
    | Falls back to APP_KEY when CAPTCHA_HMAC_KEY is not explicitly set.
    |
    */

    'hmac_key' => env('CAPTCHA_HMAC_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Challenge Difficulty (Max Number)
    |--------------------------------------------------------------------------
    |
    | Upper bound for the secret random integer. 60,000 averages ~30,000
    | SHA-256 hashes (~150-350ms on modern phones/laptops): invisible to
    | humans while still costly for automated brute-force bots.
    |
    */

    'max_number' => (int) env('CAPTCHA_MAX_NUMBER', 60000),

    /*
    |--------------------------------------------------------------------------
    | Challenge Lifetime (Seconds)
    |--------------------------------------------------------------------------
    |
    | How long a generated challenge remains valid before expiring.
    |
    */

    'ttl_seconds' => (int) env('CAPTCHA_TTL_SECONDS', 300),

    /*
    |--------------------------------------------------------------------------
    | Honeypot Field Name
    |--------------------------------------------------------------------------
    |
    | Hidden form field that real users never fill; non-empty submissions
    | are rejected as automated bot traffic.
    |
    */

    'honeypot_field' => 'website_url',

];
