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

namespace MoveElevator\Typo3ImageCompression\Tests\Unit\Configuration;

use MoveElevator\Typo3ImageCompression\Configuration\ExcludeFolder;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

/**
 * ExcludeFolderTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(ExcludeFolder::class)]
final class ExcludeFolderTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?int, string}>
     */
    public static function entryProvider(): iterable
    {
        yield 'without storage uid' => ['/imports/', null, '/imports/'];
        yield 'with storage uid' => ['1:/imports/', 1, '/imports/'];
        yield 'colon inside the path' => ['/a:b/', null, '/a:b/'];
        yield 'storage uid without a path' => ['1:', null, '1:'];
    }

    #[Test]
    #[DataProvider('entryProvider')]
    public function parseSplitsOffALeadingStorageUid(string $entry, ?int $storageUid, string $prefix): void
    {
        self::assertSame([$storageUid, $prefix], ExcludeFolder::parse($entry));
    }

    #[Test]
    public function prefixesForStorageKeepsEntriesForAllStoragesAndForThatStorage(): void
    {
        $entries = ['/all/', '1:/imports/', '2:/archive/'];

        self::assertSame(['/all/', '/imports/'], ExcludeFolder::prefixesForStorage($entries, 1));
        self::assertSame(['/all/', '/archive/'], ExcludeFolder::prefixesForStorage($entries, 2));
        self::assertSame(['/all/'], ExcludeFolder::prefixesForStorage($entries, 3));
    }
}
