<?php

declare(strict_types=1);

namespace AdultCore\Pro;

use AdultCore\Licensing\LicenseManager;
use PDO;
use RuntimeException;

/**
 * INTERNAL Pro HLS delivery boundary. The caller MUST obtain $memberId and
 * $sessionGeneration from its authenticated MemberSession, never from HTTP
 * query/body parameters. The installed controller remains default-off unless
 * a private site activation record selects an approved provider namespace.
 *
 * It holds the local cooperative source/Pro maintenance lifetime guard
 * through both entitlement scans, object verification and trusted emission.
 * Neither a stored video binding nor a member cookie alone grants access.
 */
final class PrivateVideoDelivery
{
    public function __construct(
        private readonly string $root,
        private readonly PDO $pdo,
        private readonly bool $allowVerifiedPurchases = false,
        private readonly bool $requireVerifiedSubscriptions = false,
        private readonly ?string $verifiedPurchaseProvider = null
    ) {}

    /**
     * Internal purchase-only range delivery. The controller parses a strict
     * header; this primitive receives its inclusive range and authenticated
     * session only from trusted server code.
     * @param callable(string,int,int,string):void $emit bytes, offset, total bytes, signed object SHA-256
     */
    public function deliverPurchasedRange(int $assetId,int $memberId,int $sessionGeneration,
        int $start,int $end,callable $emit):void
    {
        if(!$this->allowVerifiedPurchases||$assetId<1||$memberId<1||$sessionGeneration<0
            ||$start<0||$end<$start||$end-$start>=VideoAssetBinding::CHUNK)
            throw new RuntimeException('Invalid or disabled purchased download request.');
        $guard=ProWorkerExecutionGuard::enter($this->root);
        try {
            if((new LicenseManager($this->root))->status()!=='valid')
                throw new RuntimeException('Current Pro license required for download.');
            $policy=new PrivateVideoAccess($this->pdo,true,$this->requireVerifiedSubscriptions,
                $this->verifiedPurchaseProvider);
            $first=$policy->authorize($memberId,$sessionGeneration,$assetId,true);
            if($first===null)throw new RuntimeException('Purchased download not authorized.');
            $file=(new VideoAssetBinding($this->root,$this->pdo))->readDownloadRange($assetId,$start,$end);
            if($policy->authorize($memberId,$sessionGeneration,$assetId,true)!==$first
                ||(new LicenseManager($this->root))->status()!=='valid')
                throw new RuntimeException('Purchased download authorization changed.');
            $emit($file['bytes'],$file['offset'],$file['total_bytes'],$file['sha256']);
        } finally { fclose($guard); }
    }

    /**
     * @param callable(string,string):void $emit Trusted, server-owned emitter
     */
    public function deliverHls(
        string $path,
        int $memberId,
        int $sessionGeneration,
        callable $emit
    ): void {
        $request = PrivateVideoAccess::parsePath($path);
        if ($request === null || $memberId < 1 || $sessionGeneration < 0) {
            throw new RuntimeException('Invalid private video delivery request.');
        }
        $guard = ProWorkerExecutionGuard::enter($this->root);
        try {
            if ((new LicenseManager($this->root))->status() !== 'valid') {
                throw new RuntimeException('Current Pro license required for private video delivery.');
            }
            $policy = new PrivateVideoAccess($this->pdo,$this->allowVerifiedPurchases,
                $this->requireVerifiedSubscriptions,$this->verifiedPurchaseProvider);
            $first = $policy->authorize($memberId, $sessionGeneration, $request['asset_id']);
            if ($first === null) {
                throw new RuntimeException('Member video entitlement, age or consent was not verified.');
            }

            $file = (new VideoAssetBinding($this->root, $this->pdo))->readHls(
                $request['asset_id'], $request['relative_path']
            );
            if ($file['mime_type'] !== $request['mime_type']) {
                throw new RuntimeException('Video media type differs from authorized request.');
            }
            // All bytes are buffered and verified BEFORE the trusted caller
            // receives any of them. Recheck session generation, current
            // membership, age, performer consent and content remapping after
            // the potentially remote media fetch.
            if ($policy->authorize($memberId, $sessionGeneration, $request['asset_id']) !== $first
                || (new LicenseManager($this->root))->status() !== 'valid') {
                throw new RuntimeException('Private video authorization changed before emission.');
            }
            $emit($file['bytes'], $file['mime_type']);
        } finally {
            fclose($guard);
        }
    }
}
