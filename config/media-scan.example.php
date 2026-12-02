<?php
// SAMPLE ONLY. Enable only after contracting and reviewing the scanner adapter.
// A self-issued HMAC result is not approved malware scanning evidence.
// Copy to config/media-scan.php outside public/, restrict permissions, and never commit secrets.
return [
    'enabled' => false,
    'provider' => 'approved_scanner',
    'hmac_secret_hex' => 'REPLACE_WITH_AT_LEAST_32_RANDOM_BYTES_AS_HEX',
];
