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

/**
 * SmallestPngResult.
 *
 * Lossless optipng wins on flat graphics, lossy pngquant on photographs, and
 * neither wins everywhere. Each tool therefore works on its own copy and the
 * smallest result replaces the file. A tool that finds nothing smaller,
 * including pngquant's "skipped" exit codes, leaves the file as it is.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
final class SmallestPngResult
{
    /**
     * @param list<string>                               $tools
     * @param callable(string $tool, string $copy): bool $run   Optimizes the copy in place, returns false when the tool failed
     *
     * @return array{ran: bool, winner: string|null} `ran` is false when no tool succeeded, `winner` is null when nothing got smaller
     */
    public static function pick(string $path, array $tools, callable $run): array
    {
        $original = (int) filesize($path);
        $candidates = [];
        $copies = [];

        try {
            foreach ($tools as $tool) {
                // pngquant derives its output name from the extension, so a copy keeps ending in .png.
                $copy = $path.'.'.bin2hex(random_bytes(4)).'.'.$tool.'.png';
                $copies[] = $copy;
                $size = self::optimizeCopy($path, $copy, $tool, $run);

                if (null !== $size) {
                    $candidates[$tool] = ['copy' => $copy, 'size' => $size];
                }
            }

            $winner = self::smallestTool($candidates, $original);

            if (null !== $winner && !rename($candidates[$winner]['copy'], $path)) {
                return ['ran' => false, 'winner' => null];
            }

            return ['ran' => [] !== $candidates, 'winner' => $winner];
        } finally {
            foreach ($copies as $copy) {
                file_exists($copy) && unlink($copy);
            }
        }
    }

    /**
     * @param array<string, array{copy: string, size: int}> $candidates
     */
    private static function smallestTool(array $candidates, int $limit): ?string
    {
        $winner = null;

        foreach ($candidates as $tool => $candidate) {
            if ($candidate['size'] > 0 && $candidate['size'] < $limit) {
                $limit = $candidate['size'];
                $winner = $tool;
            }
        }

        return $winner;
    }

    /**
     * @param callable(string $tool, string $copy): bool $run
     *
     * @return int|null Size of the optimized copy, null when it could not be made or the tool failed
     */
    private static function optimizeCopy(string $path, string $copy, string $tool, callable $run): ?int
    {
        if (!copy($path, $copy) || !$run($tool, $copy)) {
            return null;
        }

        clearstatcache(true, $copy);

        return (int) filesize($copy);
    }
}
