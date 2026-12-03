<?php

declare(strict_types=1);

/*
 * This file is part of the "typo3_image_compression" TYPO3 CMS extension.
 *
 * (c) 2025-2026 Konrad Michalik <km@move-elevator.de>
 * (c) 2025-2026 Ronny Hauptvogel <rh@move-elevator.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MoveElevator\Typo3ImageCompression\Compression;

use function is_readable;
use function ord;
use function str_starts_with;
use function strlen;
use function unpack;

/**
 * WebpEncoding.
 *
 * Tells the three kinds of WebP apart from the RIFF container: re-encoding
 * lossless files as lossy changes the picture, animations cannot be handled
 * by cwebp at all, and lossy files rarely shrink by the minimum saving.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
enum WebpEncoding
{
    case Lossy;
    case Lossless;
    case Animated;
    case Unknown;

    private const RIFF_HEADER_LENGTH = 12;
    private const CHUNK_HEADER_LENGTH = 8;
    private const VP8X_MIN_LENGTH = 10;
    private const ANIMATION_FLAG = 0x02;
    private const MAX_CHUNKS = 32;
    private const DECIDING_CHUNKS = [
        'VP8L' => self::Lossless,
        'VP8 ' => self::Lossy,
    ];

    public static function fromFile(string $path): self
    {
        if (!is_readable($path) || false === $handle = fopen($path, 'r')) {
            return self::Unknown;
        }

        try {
            $header = (string) fread($handle, self::RIFF_HEADER_LENGTH);
            $isWebp = self::RIFF_HEADER_LENGTH === strlen($header) && str_starts_with($header, 'RIFF') && 'WEBP' === substr($header, 8, 4);

            return $isWebp ? self::fromChunks($handle) : self::Unknown;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle Positioned behind the RIFF header
     */
    private static function fromChunks($handle): self
    {
        for ($i = 0; $i < self::MAX_CHUNKS; ++$i) {
            $chunkHeader = (string) fread($handle, self::CHUNK_HEADER_LENGTH);

            if (self::CHUNK_HEADER_LENGTH !== strlen($chunkHeader)) {
                return self::Unknown;
            }

            $fourCc = substr($chunkHeader, 0, 4);
            $length = self::readLength($chunkHeader);
            $encoding = self::DECIDING_CHUNKS[$fourCc] ?? ('VP8X' === $fourCc ? self::fromExtendedHeader($handle, $length) : null);

            if (null !== $encoding) {
                return $encoding;
            }

            if (!self::skipChunkData($handle, $length, 'VP8X' === $fourCc)) {
                return self::Unknown;
            }
        }

        return self::Unknown;
    }

    private static function readLength(string $chunkHeader): int
    {
        /** @var array{length: int} $size */
        $size = unpack('Vlength', substr($chunkHeader, 4, 4));

        return $size['length'];
    }

    /**
     * Reads the flags byte of a VP8X chunk. Null means a still image, the
     * decision then lies with a later chunk.
     *
     * @param resource $handle Positioned at the first data byte of a VP8X chunk
     */
    private static function fromExtendedHeader($handle, int $length): ?self
    {
        if ($length < self::VP8X_MIN_LENGTH) {
            return self::Unknown;
        }

        $flags = (string) fread($handle, 1);

        return '' !== $flags && 0 !== (ord($flags) & self::ANIMATION_FLAG) ? self::Animated : null;
    }

    /**
     * Chunks are padded to an even size.
     *
     * @param resource $handle
     */
    private static function skipChunkData($handle, int $length, bool $firstByteConsumed): bool
    {
        return 0 === fseek($handle, $length + ($length % 2) - ($firstByteConsumed ? 1 : 0), \SEEK_CUR);
    }
}
