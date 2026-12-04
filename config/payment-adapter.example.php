<?php
// SAMPLE ONLY. Enable only after selecting an adult-content-compatible processor
// and independently reviewing its official adapter. This internal HMAC bridge is
// not a processor API, checkout, merchant approval or settlement certification.
// Copy to config/payment-adapter.php outside public/. On Linux keep config 0700
// and this file 0600. Use a 3-40 character lowercase provider ID and 32-64
// random bytes encoded as 64-128 lowercase hexadecimal characters.
return [
    'enabled' => false,
    'provider' => 'approved_processor',
    'hmac_secret_hex' => 'REPLACE_WITH_AT_LEAST_32_RANDOM_BYTES_AS_HEX',
];
