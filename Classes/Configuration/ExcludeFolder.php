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

namespace MoveElevator\Typo3ImageCompression\Configuration;

/**
 * An excludeFolders entry is a path prefix inside a storage, optionally limited to one storage as in "1:/imports/".
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
final class ExcludeFolder
{
    /**
     * @return array{?int, string} the storage uid, null for every storage, and the identifier prefix
     */
    public static function parse(string $entry): array
    {
        if (1 === preg_match('#^(\d+):(/.*)$#', $entry, $matches)) {
            return [(int) $matches[1], $matches[2]];
        }

        return [null, $entry];
    }

    /**
     * @param string[] $entries
     *
     * @return string[]
     */
    public static function prefixesForStorage(array $entries, int $storageUid): array
    {
        $prefixes = [];

        foreach ($entries as $entry) {
            [$entryStorageUid, $prefix] = self::parse($entry);

            if (null === $entryStorageUid || $entryStorageUid === $storageUid) {
                $prefixes[] = $prefix;
            }
        }

        return $prefixes;
    }
}
