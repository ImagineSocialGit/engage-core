<?php

return [
    // Root/runtime-owned values: never set them in a selected-client .env.
    // STAGING_PASSWORD (plaintext legacy configuration) is intentionally ignored.
    'user' => env('STAGING_USER'),
    'password_hash' => env('STAGING_PASSWORD_HASH'),

    // Deployment-owned disposable test admission; absent in ordinary runtimes.
    // The value binds the exact selected client and comma-separated browser hosts.
    'disposable_human_verification_scope' => env('STAGING_DISPOSABLE_HUMAN_VERIFICATION_SCOPE'),
    'runtime_client_key' => env('CLIENT_KEY'),
];