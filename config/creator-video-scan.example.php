<?php
// SAMPLE ONLY. Enable only after contracting and independently reviewing the video scanner adapter.
// A self-issued HMAC result is development evidence, not approved malware scanning evidence.
// Copy to config/creator-video-scan.php outside public/. On Linux keep the config
// directory 0700 and this file 0600. Provider: 3-40 lowercase ID chars.
// Secret: 32-64 random bytes encoded as 64-128 lowercase hex. Never commit it.
return [
    'enabled' => false,
    'provider' => 'approved_video_scanner',
    'hmac_secret_hex' => 'REPLACE_WITH_AT_LEAST_32_RANDOM_BYTES_AS_HEX',
];
