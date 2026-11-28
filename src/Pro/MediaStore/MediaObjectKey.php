<?php
declare(strict_types=1);

namespace AdultCore\Pro\MediaStore;

use RuntimeException;

final class MediaObjectKey
{
    public const MAX_READ=8388608;

    public static function assertValid(string $key,int $offset,int $length):void
    {
        if($offset<0||$length<1||$length>self::MAX_READ||$offset>PHP_INT_MAX-$length
            ||preg_match('#^[a-f0-9]{40}(?:\.(?:mp4|jpg)|\.hls/(?:integrity\.json|master\.m3u8|(?:low|high)/(?:index\.m3u8|seg-000(?:[0-5][0-9]|6[0-3])\.ts)))$#D',$key)!==1)
            throw new RuntimeException('Invalid private media object range.');
    }
}
