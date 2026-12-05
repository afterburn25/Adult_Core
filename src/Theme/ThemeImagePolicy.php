<?php

declare(strict_types=1);

namespace AdultCore\Theme;

use AdultCore\Media\ImageNormalizer;
use GdImage;
use RuntimeException;

/** Strict decoded-image boundary for signed, inert theme artwork. */
final class ThemeImagePolicy
{
    private const MAX_BYTES = 4_194_304;

    /** @return array{mime:string,width:int,height:int,sha256:string} */
    public static function inspect(string $bytes, string $slotType, string $path): array
    {
        if (!in_array($slotType, ['background', 'creator_cutout'], true)
            || !class_exists(\finfo::class)) {
            throw new RuntimeException('Signed theme image policy is unavailable or invalid.');
        }
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new RuntimeException('Signed theme image is empty, oversized or invalid.');
        }
        $allowed = $slotType === 'creator_cutout'
            ? ['png' => 'image/png', 'webp' => 'image/webp']
            : ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'];
        $extension = strtolower((string)pathinfo($path, PATHINFO_EXTENSION));
        $expectedMime = $allowed[$extension] ?? null;
        if ($expectedMime === null) {
            throw new RuntimeException('Signed theme image extension is not allowed for its slot.');
        }
        $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $dimensions = @getimagesizefromstring($bytes);
        $width = is_array($dimensions) && is_int($dimensions[0] ?? null) ? $dimensions[0] : 0;
        $height = is_array($dimensions) && is_int($dimensions[1] ?? null) ? $dimensions[1] : 0;
        $decodedMime = is_array($dimensions) && is_string($dimensions['mime'] ?? null)
            ? $dimensions['mime'] : null;
        if ($detected !== $expectedMime || $decodedMime !== $expectedMime
            || !ImageNormalizer::dimensionsAllowed($width, $height)) {
            throw new RuntimeException('Signed theme image MIME or dimensions are invalid.');
        }
        self::assertStillContainer($bytes, $expectedMime);
        if (!extension_loaded('gd') || !function_exists('imagecreatefromstring')) {
            throw new RuntimeException('Secure signed theme image decoding is unavailable on this host.');
        }
        $prior = set_error_handler(static fn(): bool => true);
        try {
            $image = imagecreatefromstring($bytes);
        } finally {
            restore_error_handler();
        }
        if (!$image instanceof GdImage || imagesx($image) !== $width || imagesy($image) !== $height) {
            if ($image instanceof GdImage) imagedestroy($image);
            throw new RuntimeException('Signed theme image could not be decoded safely.');
        }
        try {
            if ($slotType === 'creator_cutout' && !self::hasActualAlpha($image, $width, $height)) {
                throw new RuntimeException('Creator cutout artwork must contain actual transparent pixels.');
            }
        } finally {
            imagedestroy($image);
        }
        return ['mime' => $expectedMime, 'width' => $width, 'height' => $height, 'sha256' => hash('sha256', $bytes)];
    }

    private static function assertStillContainer(string $bytes, string $mime): void
    {
        $length = strlen($bytes);
        if ($mime === 'image/jpeg') {
            if ($length < 4 || !str_starts_with($bytes, "\xff\xd8")
                || substr($bytes, -2) !== "\xff\xd9") {
                throw new RuntimeException('Signed theme JPEG container is invalid.');
            }
            return;
        }
        if ($mime === 'image/png') {
            if (!str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
                throw new RuntimeException('Signed theme PNG container is invalid.');
            }
            $offset = 8;
            while ($offset + 12 <= $length) {
                $size = unpack('N', substr($bytes, $offset, 4))[1];
                if (!is_int($size) || $size > $length - $offset - 12) break;
                $chunk = substr($bytes, $offset + 4, 4);
                if (in_array($chunk, ['acTL', 'fcTL', 'fdAT'], true)) {
                    throw new RuntimeException('Animated signed theme artwork is not allowed.');
                }
                $offset += 12 + $size;
                if ($chunk === 'IEND' && $size === 0 && $offset === $length) return;
                if ($chunk === 'IEND') break;
            }
            throw new RuntimeException('Signed theme PNG container is invalid.');
        }
        if ($length < 20 || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') {
            throw new RuntimeException('Signed theme WebP container is invalid.');
        }
        $riffLength = unpack('V', substr($bytes, 4, 4))[1];
        if (!is_int($riffLength) || $riffLength !== $length - 8) {
            throw new RuntimeException('Signed theme WebP container is invalid.');
        }
        $offset = 12;
        while ($offset + 8 <= $length) {
            $chunk = substr($bytes, $offset, 4);
            $size = unpack('V', substr($bytes, $offset + 4, 4))[1];
            $padded = $size + ($size % 2);
            if (!is_int($size) || $padded > $length - $offset - 8) break;
            if (in_array($chunk, ['ANIM', 'ANMF'], true)
                || ($chunk === 'VP8X' && $size === 10 && (ord($bytes[$offset + 8]) & 0x02) !== 0)) {
                throw new RuntimeException('Animated signed theme artwork is not allowed.');
            }
            $offset += 8 + $padded;
        }
        if ($offset !== $length) {
            throw new RuntimeException('Signed theme WebP container is invalid.');
        }
    }

    private static function hasActualAlpha(GdImage $image, int $width, int $height): bool
    {
        $trueColor = imageistruecolor($image);
        for ($y = 0; $y < $height; ++$y) {
            for ($x = 0; $x < $width; ++$x) {
                $value = imagecolorat($image, $x, $y);
                if ($trueColor) {
                    if ((($value >> 24) & 0x7f) > 0) return true;
                    continue;
                }
                $color = imagecolorsforindex($image, $value);
                if (is_array($color) && is_int($color['alpha'] ?? null) && $color['alpha'] > 0) return true;
            }
        }
        return false;
    }
}
