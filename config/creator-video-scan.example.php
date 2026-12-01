<?php
// SAMPLE ONLY. Enable only after contracting and independently reviewing the video scanner adapter.
// A self-issued HMAC result is development evidence, not approved malware scanning evidence.
// Copy to config/creator-video-scan.php outside public/, restrict permissions, and never commit secrets.
return [
    'enabled' => false,
    'provider' => 'approved_video_scanner',
    'hmac_secret_hex' => 'REPLACE_WITH_AT_LEAST_32_RANDOM_BYTES_AS_HEX',
];
