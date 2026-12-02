<?php

declare(strict_types=1);

namespace AdultCore\Pro;

/**
 * Strict request grammar for default-off protected MP4 delivery.
 *
 * Accept exactly one explicitly bounded inclusive byte range. No implicit
 * full-object downloads, suffix ranges, multiple ranges, or conditional
 * requests. This intentionally limited protocol is not a general HTTP
 * range implementation. Object bounds and authorization must be checked
 * independently before emitting any bytes or size metadata.
 */
final class DownloadRangeRequest
{
    /** @return array{asset_id:int,start:int,end:int}|null */
    public static function parse(string $path,string $method,?string $range,bool $conditional=false):?array
    {
        if($method!=='GET'||$conditional||$range===null||strlen($range)>32
            ||preg_match('#^/downloads/([1-9][0-9]{0,17})/video\.mp4$#D',$path,$asset)!==1
            ||preg_match('/^bytes=(0|[1-9][0-9]{0,7})-(0|[1-9][0-9]{0,7})$/D',$range,$bounds)!==1)
            return null;
        $start=(int)$bounds[1];$end=(int)$bounds[2];
        // Each request is at most one chunk of output; the binding may
        // authenticate two whole chunks when a range crosses a boundary.
        if($end<$start||$end-$start>=VideoAssetBinding::CHUNK
            ||$end>=67108864)return null;
        return ['asset_id'=>(int)$asset[1],'start'=>$start,'end'=>$end];
    }
}
