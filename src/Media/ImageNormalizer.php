<?php

declare(strict_types=1);

namespace AdultCore\Media;

use GdImage;
use RuntimeException;

/**
 * Decode untrusted still images and write a fresh pixel-only representation.
 *
 * This deliberately has no pass-through mode. If the host cannot decode and
 * encode the selected format, private intake stays unavailable. Re-encoding
 * removes container metadata and trailing payloads, but is not antivirus or
 * independent content-safety scanning.
 */
final class ImageNormalizer
{
    public const MAX_INPUT_BYTES = 8 * 1024 * 1024;
    public const MAX_PIXELS = 12_000_000;
    public const MAX_SIDE = 8192;

    public static function available(): bool
    {
        return extension_loaded('gd')
            && function_exists('imagecreatefromjpeg') && function_exists('imagejpeg')
            && function_exists('imagecreatefrompng') && function_exists('imagepng')
            && function_exists('imagecreatefromwebp') && function_exists('imagewebp');
    }

    public static function dimensionsAllowed(int $width, int $height): bool
    {
        return $width >= 1 && $height >= 1
            && $width <= self::MAX_SIDE && $height <= self::MAX_SIDE
            && $width * $height <= self::MAX_PIXELS;
    }

    /**
     * @return array{mime_type:string,bytes:int,width:int,height:int}
     */
    public static function normalize(string $source, string $mime, string $destination): array
    {
        if (!self::available()) {
            throw new RuntimeException('Secure image normalization is unavailable on this host.');
        }
        clearstatcache(true, $source);
        $bytes=@filesize($source);
        if (!is_file($source) || is_link($source) || !is_int($bytes)
            || $bytes < 1 || $bytes > self::MAX_INPUT_BYTES) {
            throw new RuntimeException('Invalid or oversized image upload.');
        }
        if (!PrivateMedia::validMime($mime)
            || (new \finfo(FILEINFO_MIME_TYPE))->file($source) !== $mime) {
            throw new RuntimeException('Image type not allowed.');
        }
        $size=@getimagesize($source);
        $width=is_array($size) && is_int($size[0]??null) ? $size[0] : 0;
        $height=is_array($size) && is_int($size[1]??null) ? $size[1] : 0;
        if (!self::dimensionsAllowed($width,$height)) {
            throw new RuntimeException('Image dimensions exceed the safe normalization limit.');
        }
        if (file_exists($destination) || is_link($destination)) {
            throw new RuntimeException('Private image normalization destination is not empty.');
        }
        $prior=set_error_handler(static fn(): bool => true);
        try {
            $image=match ($mime) {
                'image/jpeg' => imagecreatefromjpeg($source),
                'image/png' => imagecreatefrompng($source),
                'image/webp' => imagecreatefromwebp($source),
            };
        } finally {
            restore_error_handler();
        }
        if (!$image instanceof GdImage) {
            throw new RuntimeException('Image could not be decoded for safe normalization.');
        }
        $handle=@fopen($destination,'x+b');
        if (!is_resource($handle)) {
            imagedestroy($image);
            throw new RuntimeException('Private image normalization storage is unavailable.');
        }
        if (!@chmod($destination,0600)) {
            fclose($handle);
            @unlink($destination);
            imagedestroy($image);
            throw new RuntimeException('Private image normalization storage is unavailable.');
        }
        try {
            $prior=set_error_handler(static fn(): bool => true);
            try {
                $written=match ($mime) {
                    'image/jpeg' => imagejpeg($image,$handle,90),
                    'image/png' => imagepng($image,$handle,6,0),
                    'image/webp' => imagewebp($image,$handle,90),
                };
            } finally {
                restore_error_handler();
            }
            if (!$written || !fflush($handle) || (function_exists('fsync') && !fsync($handle))) {
                throw new RuntimeException('Private image normalization failed.');
            }
        } catch (\Throwable $error) {
            fclose($handle);
            @unlink($destination);
            imagedestroy($image);
            throw $error;
        }
        fclose($handle);
        imagedestroy($image);

        clearstatcache(true,$destination);
        $outputBytes=@filesize($destination);
        $outputMime=(new \finfo(FILEINFO_MIME_TYPE))->file($destination);
        $outputSize=@getimagesize($destination);
        if (!is_int($outputBytes) || $outputBytes < 1 || $outputBytes > self::MAX_INPUT_BYTES
            || $outputMime !== $mime || !is_array($outputSize)
            || ($outputSize[0]??null)!==$width || ($outputSize[1]??null)!==$height) {
            @unlink($destination);
            throw new RuntimeException('Normalized private image failed verification.');
        }
        try {
            ImageMetadataPolicy::assertAllowed($destination,$mime);
        } catch (RuntimeException $error) {
            @unlink($destination);
            throw new RuntimeException('Normalized private image failed verification.',0,$error);
        }
        return ['mime_type'=>$mime,'bytes'=>$outputBytes,'width'=>$width,'height'=>$height];
    }
}
