<?php
// SAMPLE ONLY. Before enabling, implement and review the actual provider adapter.
// A generic HMAC assertion is NOT evidence that a licensed provider completed identity checks.
// Copy to config/verification.php outside the public web root. On Linux keep the
// config directory 0700 and this file 0600. Provider: 3-40 lowercase ID chars.
// Secret: 32-64 random bytes encoded as 64-128 lowercase hex. Do not commit it.
return [
    'enabled' => false,
    'provider' => 'approved_provider',
    'hmac_secret_hex' => 'REPLACE_WITH_AT_LEAST_32_RANDOM_BYTES_AS_HEX',
];
