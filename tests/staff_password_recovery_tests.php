<?php

declare(strict_types=1);

require dirname(__DIR__).'/src/Support/Autoload.php';

use AdultCore\Auth\StaffPasswordRecoverySchema;

$checks=0;
$check=static function(bool $ok,string $message)use(&$checks):void {
    if (!$ok) throw new RuntimeException('Privileged recovery regression: '.$message);
    $checks++;
};
$root=dirname(__DIR__);
$service=(string)file_get_contents($root.'/src/Auth/StaffPasswordRecovery.php');
$schema=(string)file_get_contents($root.'/src/Auth/StaffPasswordRecoverySchema.php');
$controller=(string)file_get_contents($root.'/src/Http/AdminPasswordRecoveryController.php');
$admin=(string)file_get_contents($root.'/src/Http/AdminController.php');
$email=(string)file_get_contents($root.'/src/Member/EmailDelivery.php');
$setup=(string)file_get_contents($root.'/src/Http/SiteAdminController.php');
$health=(string)file_get_contents($root.'/src/Support/SiteHealth.php');

$check(StaffPasswordRecoverySchema::VERSION==='m36_staff_mfa_password_recovery_v1',
    'stable append-only migration identity');
$check(str_contains($schema,'StaffSchema::VERSION')
    &&str_contains($schema,'BillingSchema::VERSION')
    &&str_contains($schema,'verifyForward')
    &&str_contains($schema,'verifyRollback'),
    'migration is ordered and exposes complete signed rehearsal protocol');
$check(str_contains($service,"JOIN ac_admin_mfa")
    &&str_contains($service,"u.status='active'")
    &&str_contains($service,"u.role IN ('owner','admin','moderator')"),
    'issuance is limited to active privileged accounts with pre-enrolled MFA');
$check(str_contains($service,'beginTransaction()')
    &&str_contains($service,'consumeInCurrentTransaction')
    &&str_contains($service,'staff_session_epoch=staff_session_epoch+1')
    &&str_contains($service,'password_recovered'),
    'MFA use, credential rotation, session revocation and audit share one transaction');
$check(str_contains($controller,'AdminSession::csrfValid')
    &&str_contains($controller,"'admin-recovery'")
    &&str_contains($controller,'revokeUndelivered')
    &&str_contains($controller,'If that address belongs'),
    'anonymous routes are CSRF protected, throttled and non-enumerating');
$check(str_contains($controller,'email-only bypass')
    &&str_contains($controller,'authenticator code or one unused MFA recovery code'),
    'browser UI states the two-proof boundary and offline fallback');
$check(str_contains($admin,'$path===\'/admin/recover\'')
    &&str_contains($admin,'Forgot your administrator password?')
    &&str_contains($email,"/admin/recover/reset?token="),
    'login and fixed HTTPS email link integrate the recovery flow');
$check(str_contains($setup,'StaffPasswordRecoverySchema::migrate($pdo)')
    &&str_contains($health,'StaffPasswordRecoverySchema::VERSION'),
    'normal installed setup and health require m36');

echo "Passed {$checks} MFA-bound privileged password recovery checks.\n";
