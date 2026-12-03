<?php

return [
    // Client-specific defaults copied into each new draft, never into an issued record.
    'invoice_issuer' => [
        'name' => null,
        'email' => null,
        'address' => null,
    ],
    'invoice_terms' => null,
];