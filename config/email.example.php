<?php
// Optional transactional email transport. Copy to config/email.php (PRIVATE),
// set owner-only permissions, and never commit the configured file or password.
// Email ownership is NOT age/identity verification or adult-content approval.
return [
    'enabled' => false,
    'base_url' => 'https://members.example.com', // Fixed HTTPS origin, never HTTP_HOST
    'from' => 'accounts@example.com',

    // Pro only: send bounded warning/recovery messages to active owner/admin
    // accounts. Delivery attempts are persisted and deduplicated in MySQL.
    'worker_alerts' => [
        'enabled' => false,
        'minimum_interval_seconds' => 21600, // 5 minutes through 24 hours
    ],

    // Use "mail" for a host-managed PHP mail() handoff, or "smtp" below.
    'transport' => 'smtp',
    'smtp' => [
        'host' => 'smtp.example.com',
        'port' => 587,
        // "starttls" (normally port 587), "tls" (normally port 465), or
        // "none" only for localhost/127.0.0.1/::1 local MTA relays.
        'encryption' => 'starttls',
        'username' => 'provider-account@example.com',
        'password' => 'replace-with-provider-app-password',
        'timeout' => 10,
    ],
];
