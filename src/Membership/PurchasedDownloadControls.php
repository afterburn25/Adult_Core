<?php

declare(strict_types=1);

namespace AdultCore\Membership;

/**
 * Internal markup for a trusted, already-authorized Pro purchase gallery.
 * This is not an entitlement check. No installed HTTP caller enables it.
 * Load the private MP4 assembly/control scripts only on an accepted route.
 */
final class PurchasedDownloadControls
{
    public static function render(int $assetId,bool $enabled=false):string
    {
        if(!$enabled||$assetId<1||$assetId>999999999999999999)return '';
        $status='private-download-status-'.$assetId;
        return '<div class="panel" data-private-download="/downloads/'.$assetId.'/video.mp4">'
            .'<button type="button" data-download-prepare disabled aria-describedby="'.$status.'">Prepare MP4 download</button> '
            .'<button type="button" data-download-cancel disabled>Cancel download</button> '
            .'<button type="button" data-download-save disabled aria-describedby="'.$status.'">Save verified MP4</button>'
            .'<progress hidden max="100" value="0" aria-label="Download progress"></progress>'
            .'<p id="'.$status.'" role="status" aria-live="polite" aria-atomic="true">Private downloads require JavaScript.</p></div>';
    }
}
