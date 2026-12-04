<?php

declare(strict_types=1);

namespace AdultCore\Membership;

use AdultCore\Creator\CreatorGalleryPresentation;
use AdultCore\Media\PrivateMedia;
use PDO;
use RuntimeException;

/**
 * Member-only catalog; titles are private metadata too.
 * No candidate row reaches the caller unless the established content/age/
 * consent/moderation/payment entitlement policy authorizes this member.
 */
final class MemberLibrary
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly bool $allowVerifiedPurchases = false,
        private readonly bool $requireVerifiedSubscriptions = false,
        private readonly ?string $verifiedPurchaseProvider = null
    ) {}

    /** @return list<array{id:int,title:string,visibility:string}> */
    public function visible(int $memberId, int $limit = 24): array
    {
        return $this->page($memberId, null, $limit)['items'];
    }

    /**
     * Entitlement-filtered keyset page. The cursor is the final authorized
     * content ID from the prior page; unauthorized candidate IDs, titles and
     * counts never enter the result.
     *
     * @return array{items:list<array{id:int,title:string,visibility:string}>,next:?int}
     */
    public function page(int $memberId, ?int $before = null, int $limit = 24): array
    {
        if ($memberId < 1 || ($before !== null && $before < 1) || $limit < 1 || $limit > 50) {
            throw new RuntimeException('Invalid private library request.');
        }
        if (($this->allowVerifiedPurchases || $this->requireVerifiedSubscriptions) && $this->pdo->inTransaction()) {
            return ['items'=>[], 'next'=>null];
        }
        $allowed=$this->allowedVisibilities();
        $gate = new Entitlements($this->pdo,$this->allowVerifiedPurchases,
            $this->requireVerifiedSubscriptions,$this->verifiedPurchaseProvider);
        // Keyset scan ensures a member's older entitled gallery is not
        // hidden by 250 newer rows they cannot view. Keep a strict per-request
        // scan budget; never reveal unentitled titles, IDs or candidate counts.
        $visible = [];
        $cursor = $before;
        $scanned = 0;
        while ($scanned < 5000 && count($visible) <= $limit) {
            $batch = min(250, 5000 - $scanned);
            $sql = "SELECT id,title,visibility FROM ac_content
                WHERE status='published' AND review_status='approved'
                  AND visibility IN ('members','paid'".($this->allowVerifiedPurchases?",'purchase'":"").")";
            if ($cursor !== null) $sql .= " AND id < ?";
            $sql .= " ORDER BY id DESC LIMIT " . $batch;
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($cursor === null ? [] : [$cursor]);
            $seen = 0;
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                $seen++;
                $scanned++;
                $id = (int)($row['id'] ?? 0);
                if ($id < 1) continue;
                $cursor = $id;
                $title = $row['title'] ?? null;
                $visibility = $row['visibility'] ?? null;
                if (!is_string($title) || !in_array($visibility, $allowed, true)
                    || !$gate->canView($memberId, $id)) {
                    continue;
                }
                $visible[] = ['id'=>$id, 'title'=>$title, 'visibility'=>$visibility];
                if (count($visible) > $limit) break;
            }
            if ($seen < $batch) break;
        }
        $next=null;
        if (count($visible)>$limit) {
            array_pop($visible);
            $last=$visible[array_key_last($visible)] ?? null;
            $next=is_array($last) ? (int)($last['id'] ?? 0) : null;
            if ($next !== null && $next < 1) throw new RuntimeException('Invalid private library result.');
        }
        return ['items'=>$visible, 'next'=>$next];
    }

    /**
     * An individually authorized gallery, with no private storage keys or
     * unpublished metadata. Media delivery must independently reauthorize
     * each request (including any intervening revocation or safety report).
     *
     * @param (callable(int):bool)|null $videoEligible Trusted Pro-only binding + member policy callback
     * @return array{id:int,title:string,visibility:string,media:list<array{id:int,mime_type:string,description?:string,is_cover?:bool}>}|null
     */
    public function detail(int $memberId, int $contentId, ?callable $videoEligible = null): ?array
    {
        if ($memberId < 1 || $contentId < 1 || (($this->allowVerifiedPurchases || $this->requireVerifiedSubscriptions) && $this->pdo->inTransaction())) return null;
        if (!(new Entitlements($this->pdo,$this->allowVerifiedPurchases,
            $this->requireVerifiedSubscriptions,$this->verifiedPurchaseProvider))->canView($memberId, $contentId)) return null;
        $stmt = $this->pdo->prepare("SELECT id,title,visibility FROM ac_content
            WHERE id=? AND status='published' AND review_status='approved'
                AND visibility IN ('members','paid'".($this->allowVerifiedPurchases?",'purchase'":"").") LIMIT 1");
        $stmt->execute([$contentId]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($record) || !is_string($record['title'] ?? null)
            || !in_array($record['visibility'] ?? null, $this->allowedVisibilities(), true)) return null;

        $assets = $this->pdo->prepare("SELECT id,mime_type FROM ac_media
            WHERE content_id=? AND review_status='approved' ORDER BY id ASC LIMIT 40");
        $assets->execute([$contentId]);
        $media=[];$raw=[];
        while (($asset=$assets->fetch(PDO::FETCH_ASSOC))!==false) {
            $mime=$asset['mime_type'] ?? null;
            $id=(int)($asset['id'] ?? 0);
            if ($id < 1 || !is_string($mime)) continue;
            if (PrivateMedia::validMime($mime) && $record['visibility']!=='purchase'
                && !($this->requireVerifiedSubscriptions && $record['visibility']==='paid')) {
                $raw[$id]=['id'=>$id,'mime_type'=>$mime];
            } elseif ($mime === 'application/vnd.apple.mpegurl' && $videoEligible !== null
                && $videoEligible($id) === true) {
                // A Pro-only trusted callback must authenticate the binding
                // and recheck member, age, consent and content policy.
                // An unbound, Lite or revoked video never enters the view.
                $raw[$id]=['id'=>$id,'mime_type'=>$mime];
            }
        }
        try{
            $presentation=(new CreatorGalleryPresentation($this->pdo))
                ->requireCurrent($contentId,array_keys($raw));
        }catch(RuntimeException){return null;}
        if($presentation===[]){
            $media=array_values($raw);
        }else{
            foreach($presentation as $item){
                $asset=$raw[$item['media_id']]??null;
                if(!is_array($asset))return null;
                $media[]=$asset+['description'=>$item['description'],'is_cover'=>$item['is_cover']];
            }
        }
        // Purchase images are deliberately not listed: their HTTP policy is
        // not yet purchase-aware. Purchased videos require the same trusted
        // Pro binding callback as existing membership videos.
        // A report or revoked entitlement may have arrived while composing
        // the view. Recheck before exposing any private content metadata.
        if (!(new Entitlements($this->pdo,$this->allowVerifiedPurchases,
            $this->requireVerifiedSubscriptions,$this->verifiedPurchaseProvider))->canView($memberId, $contentId)) return null;
        return [
            'id'=>(int)$record['id'],
            'title'=>$record['title'],
            'visibility'=>$record['visibility'],
            'media'=>$media,
        ];
    }

    /** @return list<string> */
    private function allowedVisibilities():array
    {
        return $this->allowVerifiedPurchases ? ['members','paid','purchase'] : ['members','paid'];
    }

    /** Pure output renderer: callers must first obtain detail() authorization. */
    public static function renderDetail(array $detail,bool $localPlayer=false,bool $allowVerifiedPurchases=false): string
    {
        $title=$detail['title'] ?? null;
        $id=$detail['id'] ?? null;
        $assets=$detail['media'] ?? null;
        if (!is_string($title) || !is_int($id) || $id < 1 || !is_array($assets)) {
            throw new RuntimeException('Invalid authorized gallery data.');
        }
        $purchased=($detail['visibility']??null)==='purchase';
        if ($purchased && !$allowVerifiedPurchases) throw new RuntimeException('Purchase rendering disabled.');
        $safeTitle=htmlspecialchars($title,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<section class="panel"><h2>'.$safeTitle.'</h2>';
        if ($purchased) $html.='<p>One-time purchase · Access remains subject to payment and safety verification.</p>';
        if ($assets===[]) {
            $html.='<p>There are no approved images or playable videos available in this gallery.</p>';
        } else {
            $html.='<div class="member-library-images">';
            foreach ($assets as $asset) {
                $mediaId=$asset['id'] ?? null;
                $mime=$asset['mime_type'] ?? null;
                $description=$asset['description']??(
                    is_string($mime)&&PrivateMedia::validMime($mime)
                        ?'Protected gallery image':'Protected gallery video'
                );
                $isCover=($asset['is_cover']??false)===true;
                if (!is_int($mediaId) || $mediaId < 1 || !is_string($mime)
                    ||!is_string($description)||$description==='') continue;
                $safeDescription=htmlspecialchars($description,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                $coverLabel=$isCover?'<span class="gallery-cover-label">Cover</span> ':'';
                if (PrivateMedia::validMime($mime) && !$purchased) {
                    // The image route rechecks all entitlements before bytes.
                    $html.='<figure class="member-library-image">'
                        .'<img src="/media/'.$mediaId.'" alt="'.$safeDescription.'"'
                        .' loading="lazy" decoding="async" width="480">'
                        .'<figcaption>'.$coverLabel.$safeDescription.'</figcaption></figure>';
                } elseif ($mime === 'application/vnd.apple.mpegurl') {
                    if($purchased){
                        $html.='<figure class="member-library-video member-library-download">'
                            .PurchasedDownloadControls::render($mediaId,true)
                            .'<figcaption>'.$coverLabel.$safeDescription
                            .' · Purchased MP4 · Authorization is rechecked for every range</figcaption></figure>';
                        continue;
                    }
                    // Native HLS is available on supporting browsers (e.g.
                    // Safari); no third-party scripts, auto-play, provider
                    // URLs or raw storage keys enter the member HTML.
                    // Every playlist and segment is reauthorized server-side.
                    if($localPlayer){
                        $html.='<figure class="member-library-video" data-private-hls="/video/'.$mediaId.'/master.m3u8">'
                            .'<video id="private-video-'.$mediaId.'" controls playsinline preload="none" width="480" tabindex="0"'
                            .' aria-label="'.$safeDescription.'" aria-describedby="private-video-status-'.$mediaId.'"></video>'
                            .'<figcaption><button class="button-secondary" type="button" aria-controls="private-video-'.$mediaId.'" disabled>Prepare private video</button>'
                            .'<p>'.$coverLabel.$safeDescription.'</p>'
                            .'<p id="private-video-status-'.$mediaId.'" role="status" aria-live="polite" aria-atomic="true">Local player requires JavaScript.</p></figcaption></figure>';
                        continue;
                    }
                    $html.='<figure class="member-library-video">'
                        .'<video controls playsinline preload="none" width="480"'
                        .' aria-label="'.$safeDescription.'">'
                        .'<source src="/video/'.$mediaId.'/master.m3u8"'
                        .' type="application/vnd.apple.mpegurl">'
                        .'Your browser does not support protected video playback.'
                        .'</video><figcaption>'.$coverLabel.$safeDescription
                        .' · Private video · Native HLS-compatible browser required</figcaption></figure>';
                }
            }
            $html.='</div>';
        }
        return $html.'</section>'
            .'<p><a href="/members/report?id='.$id.'">Report a concern about this gallery</a></p>'
            .'<p><a href="/members/library">Back to your library</a></p>';
    }

    /** Safe text-only HTML; no unreviewed preview images or raw user markup. */
    public static function render(
        array $visible,
        bool $allowVerifiedPurchases=false,
        ?int $nextBefore=null,
        bool $olderPage=false
    ): string
    {
        if ($nextBefore !== null && $nextBefore < 1) {
            throw new RuntimeException('Invalid private library cursor.');
        }
        $out = '<section class="panel"><h2>Your approved library</h2>';
        if ($visible === []) {
            $out .= '<p>'.($olderPage ? 'No older approved content is currently available for this account. '
                : 'No content is currently available for this account. ')
                . 'Access requires independent age verification, approved consent, '
                . 'moderation review and any applicable paid membership.</p>';
            if ($olderPage) $out.='<p><a href="/members/library">Back to newest approved content</a></p>';
            return $out.'</section>';
        }
        $out .= '<ul class="member-library">';
        foreach ($visible as $item) {
            $id = $item['id'] ?? null;
            $title = $item['title'] ?? null;
            $visibility = $item['visibility'] ?? null;
            if (!is_int($id) || $id < 1 || !is_string($title)
                || !in_array($visibility, $allowVerifiedPurchases ? ['members','paid','purchase'] : ['members','paid'], true)) continue;
            $name = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            // Only entitlement-filtered IDs can enter the guarded detail route.
            $out .= '<li><a href="/members/library/'.$id.'"><strong>'.$name.'</strong></a> <small>'
                . ($visibility === 'purchase' ? 'One-time purchase' : ($visibility === 'paid' ? 'Paid membership' : 'Members'))
                . '</small></li>';
        }
        $out.='</ul>';
        if ($nextBefore !== null || $olderPage) {
            $out.='<nav class="pagination" aria-label="Private library pages">';
            if ($olderPage) $out.='<a href="/members/library">Newest approved content</a>';
            if ($nextBefore !== null) {
                if ($olderPage) $out.=' · ';
                $out.='<a href="/members/library?before='.$nextBefore.'">Older approved content</a>';
            }
            $out.='</nav>';
        }
        return $out.'</section>';
    }
}
