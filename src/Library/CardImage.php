<?php

declare(strict_types=1);

namespace App\Library;

use Symfony\Component\HttpFoundation\File\UploadedFile;

final class CardImage
{
    private const MAX_BYTES = 2 * 1024 * 1024;
    private const TYPES = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];

    public static function upload(UploadedFile $file, string $alt): array
    {
        if (!$file->isValid() || $file->getSize() > self::MAX_BYTES) {
            throw new \DomainException('Choose a JPEG, PNG or WebP image up to 2 MiB per side.');
        }
        $bytes = $file->getContent();
        $mime = self::mime($bytes);
        if (null === $mime) {
            throw new \DomainException('Choose a JPEG, PNG or WebP image up to 2 MiB and 6000 pixels per side.');
        }

        return ['mime' => $mime, 'data' => base64_encode($bytes), 'alt' => self::alt($alt)];
    }

    public static function alt(string $alt): string
    {
        $alt = trim($alt);
        if (!mb_check_encoding($alt, 'UTF-8') || mb_strlen($alt) > 250 || str_contains($alt, "\0")) {
            throw new \DomainException('Use up to 250 characters of alternative text.');
        }

        return $alt;
    }

    public static function validate(mixed $image): void
    {
        if (null === $image) {
            return;
        }
        if (!$image instanceof \stdClass || 3 !== count((array) $image)
            || !is_string($image->data ?? null) || !is_string($image->mime ?? null) || !is_string($image->alt ?? null)
            || strlen($image->data) > 4 * (int) ceil(self::MAX_BYTES / 3)
            || false === ($bytes = base64_decode($image->data, true))
            || self::mime($bytes) !== $image->mime || self::alt($image->alt) !== $image->alt) {
            throw new \DomainException('Invalid card image in the archive.');
        }
    }

    private static function mime(string $bytes): ?string
    {
        if ('' === $bytes || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        $size = @getimagesizefromstring($bytes);
        if (!$size || min($size[0], $size[1]) < 1 || max($size[0], $size[1]) > 6000) {
            return null;
        }

        return self::TYPES[$size[2]] ?? null;
    }
}
