<?php
// SAMPLE ONLY. Copy to config/backup-remote.php outside public/, set config/
// to 0700 and this file to 0600 on Linux. Use a dedicated private bucket and
// restricted credentials. The existing .acfull archive is encrypted before
// upload; bucket encryption, versioning and object-lock retention remain
// strongly recommended. A green local health check does not contact or approve
// the provider. The endpoint must be a public HTTPS hostname (no URL or port).
return [
    'enabled' => false,
    'host' => 's3.example-provider.invalid',
    'region' => 'us-east-1',
    'bucket' => 'replace-private-backup-bucket',
    'prefix' => 'adult-core-backups',
    'access_key' => 'REPLACE_ACCESS_KEY',
    'secret_key' => 'REPLACE_SECRET_KEY',
    'retain' => 7,
    'timeout_seconds' => 21600,
];
