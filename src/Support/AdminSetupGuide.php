<?php

declare(strict_types=1);

namespace AdultCore\Support;

use AdultCore\Auth\AdminMfa;
use AdultCore\Auth\AdminMfaSchema;
use AdultCore\Auth\StaffPasswordRecoverySchema;
use AdultCore\Member\EmailDelivery;
use AdultCore\Membership\MembershipSchema;
use AdultCore\Website\SiteSchema;
use PDO;
use Throwable;

/**
 * Read-only first-run guidance from persisted installation state. It never
 * marks a security, publication, entitlement or delivery decision complete;
 * each item reflects only the narrow local condition named by that item.
 */
final class AdminSetupGuide
{
    public function __construct(private readonly PDO $pdo, private readonly string $root) {}

    /**
     * @return array{completed:int,total:int,steps:list<array{title:string,description:string,url:string,action:string,complete:bool}>}
     */
    public function read(int $adminId): array
    {
        $versions=$this->migrationVersions();
        $schemaReady=isset($versions[StaffPasswordRecoverySchema::VERSION]);
        $mfaReady=false;
        if ($adminId>0 && isset($versions[AdminMfaSchema::VERSION])) {
            try {
                $mfaReady=(new AdminMfa($this->pdo,$this->root))->enabledFor($adminId);
            } catch (Throwable) {
                // Damaged or unavailable enrollment remains incomplete.
            }
        }
        $homepageReady=isset($versions[SiteSchema::VERSION])
            && $this->count("SELECT COUNT(*) FROM ac_pages WHERE slug='home' AND status='published'")>0;
        $tierReady=isset($versions[MembershipSchema::VERSION])
            && $this->count('SELECT COUNT(*) FROM ac_membership_tiers')>0;
        $emailReady=false;
        try {
            $email=EmailDelivery::loadConfig($this->root);
            $emailReady=is_array($email) && EmailDelivery::runtimeAvailable($email);
        } catch (Throwable) {
            // Invalid private configuration must never appear ready.
        }

        $steps=[
            [
                'title'=>'Review database setup',
                'description'=>$schemaReady
                    ? 'The latest declared local release migration is recorded.'
                    : 'Apply the current additive schemas after taking a verified backup.',
                'url'=>'/admin/setup','action'=>$schemaReady?'Review setup':'Apply setup','complete'=>$schemaReady,
            ],
            [
                'title'=>'Protect your administrator account',
                'description'=>$mfaReady
                    ? 'Authenticator MFA is enrolled for this signed-in account.'
                    : 'Enroll authenticator MFA and store the one-time recovery codes offline.',
                'url'=>'/admin/security','action'=>$mfaReady?'Review security':'Set up MFA','complete'=>$mfaReady,
            ],
            [
                'title'=>'Prepare the public homepage',
                'description'=>$homepageReady
                    ? 'The saved homepage currently has a published revision.'
                    : 'Edit and explicitly publish the homepage when its copy is ready.',
                'url'=>'/admin/pages','action'=>$homepageReady?'Manage pages':'Open pages','complete'=>$homepageReady,
            ],
            [
                'title'=>'Stage membership labels',
                'description'=>$tierReady
                    ? 'At least one local tier label exists; this does not grant entitlement.'
                    : 'Create a local tier label without enabling sales or member access.',
                'url'=>'/admin/tiers','action'=>$tierReady?'Review tiers':'Create a tier','complete'=>$tierReady,
            ],
            [
                'title'=>'Configure account email',
                'description'=>$emailReady
                    ? 'A private local transport is configured and available for handoff tests.'
                    : 'Configure the private email transport used for confirmation and recovery.',
                'url'=>'/admin/email','action'=>$emailReady?'Review delivery':'Configure email','complete'=>$emailReady,
            ],
        ];
        $completed=count(array_filter($steps,static fn(array $step):bool=>$step['complete']));
        return ['completed'=>$completed,'total'=>count($steps),'steps'=>$steps];
    }

    /** @return array<string,true> */
    private function migrationVersions(): array
    {
        try {
            $rows=$this->pdo->query('SELECT version FROM ac_schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable) {
            return [];
        }
        return array_fill_keys(array_filter($rows,'is_string'),true);
    }

    private function count(string $sql): int
    {
        try {
            return (int)$this->pdo->query($sql)->fetchColumn();
        } catch (Throwable) {
            return 0;
        }
    }
}
