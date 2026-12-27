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

namespace MoveElevator\Typo3ImageCompression\Tests\Functional\Domain\Repository;

use MoveElevator\Typo3ImageCompression\Domain\Repository\FileProcessedRepository;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};

/**
 * FileProcessedRepositoryTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(FileProcessedRepository::class)]
final class FileProcessedRepositoryTest extends \TYPO3\TestingFramework\Core\Functional\FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['typo3/cms-reports', 'move-elevator/typo3-image-compression'];

    private FileProcessedRepository $subject;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subject = $this->get(FileProcessedRepository::class);
    }

    #[Test]
    public function findAllWithErrorsReturnsEmptyArrayWithoutData(): void
    {
        self::assertSame([], $this->subject->findAllWithErrors());
    }

    #[Test]
    public function findAllNonCompressedReturnsEmptyArrayWithoutData(): void
    {
        self::assertSame([], $this->subject->findAllNonCompressed());
    }

    #[Test]
    public function findAllWithErrorsReturnsMatchingRows(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');

        $result = $this->subject->findAllWithErrors();

        self::assertCount(2, $result);
        $uids = array_column($result, 'uid');
        sort($uids);
        self::assertSame([3, 4], $uids);
    }

    #[Test]
    public function findAllWithErrorsRespectsLimit(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');

        $result = $this->subject->findAllWithErrors(1);

        self::assertCount(1, $result);
    }

    #[Test]
    public function findAllNonCompressedReturnsMatchingRows(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');

        $result = $this->subject->findAllNonCompressed();

        self::assertCount(2, $result);
        $uids = array_column($result, 'uid');
        sort($uids);
        self::assertSame([2, 6], $uids);
    }

    #[Test]
    public function findAllNonCompressedTreatsAnEmptyCompressErrorLikeNull(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');
        $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')
            ->update('sys_file_processedfile', ['compress_error' => ''], ['uid' => 6]);

        $uids = array_column($this->subject->findAllNonCompressed(), 'uid');
        sort($uids);

        self::assertSame([2, 6], $uids);
    }

    #[Test]
    public function findAllNonCompressedRespectsLimit(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');

        $result = $this->subject->findAllNonCompressed(1);

        self::assertCount(1, $result);
    }

    #[Test]
    public function findAllNonCompressedLeavesOutTheProcessedFilesOfExcludedOriginals(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');

        self::assertSame([], $this->subject->findAllNonCompressed(0, [1]));
        $uids = array_map(static fn (array $row): int => (int) $row['uid'], $this->subject->findAllNonCompressed(0, [2]));
        sort($uids);
        self::assertSame([2, 6], $uids);
    }

    #[Test]
    public function findAllWithErrorsLeavesOutTheProcessedFilesOfExcludedOriginals(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');

        self::assertSame([], $this->subject->findAllWithErrors(0, [2]));
        self::assertCount(2, $this->subject->findAllWithErrors(0, [1]));
    }

    #[Test]
    public function updateCompressStateUpdatesRow(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');

        $this->subject->updateCompressState(2, 1, '');

        $row = $this->getConnectionPool()
            ->getQueryBuilderForTable('sys_file_processedfile')
            ->select('compressed', 'compress_error')
            ->from('sys_file_processedfile')
            ->where('uid = 2')
            ->executeQuery()
            ->fetchAssociative();

        self::assertNotFalse($row);
        self::assertSame(1, (int) $row['compressed']);
        self::assertSame('', $row['compress_error']);
    }

    #[Test]
    public function updateCompressStateWithErrorMessageUpdatesRow(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');

        $this->subject->updateCompressState(2, 0, 'Failed');

        $row = $this->getConnectionPool()
            ->getQueryBuilderForTable('sys_file_processedfile')
            ->select('compressed', 'compress_error')
            ->from('sys_file_processedfile')
            ->where('uid = 2')
            ->executeQuery()
            ->fetchAssociative();

        self::assertNotFalse($row);
        self::assertSame(0, (int) $row['compressed']);
        self::assertSame('Failed', $row['compress_error']);
    }

    #[Test]
    public function updateCompressStateWithAnErrorRecordsTheAttempt(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');

        $this->subject->updateCompressState(2, 0, 'Failed');

        $tstamp = $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')
            ->fetchOne('SELECT compress_tstamp FROM sys_file_processedfile WHERE uid = 2');
        self::assertGreaterThan(0, (int) $tstamp);
    }

    #[Test]
    public function findAllWithErrorsStartsWithTheLeastRecentlyAttempted(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');
        $connection = $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile');
        $connection->update('sys_file_processedfile', ['compress_tstamp' => 500], ['uid' => 3]);
        $connection->update('sys_file_processedfile', ['compress_tstamp' => 100], ['uid' => 4]);

        self::assertSame([4, 3], array_map(static fn (array $row): int => (int) $row['uid'], $this->subject->findAllWithErrors()));
        self::assertSame([4], array_map(static fn (array $row): int => (int) $row['uid'], $this->subject->findAllWithErrors(1)));
    }

    #[Test]
    public function findStorageIdReturnsStorageForValidProcessedFile(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');

        self::assertSame(1, $this->subject->findStorageId(1));
    }

    #[Test]
    public function findStorageIdReturnsStorageForProcessedFileWithCompressError(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');

        self::assertSame(1, $this->subject->findStorageId(3));
    }

    #[Test]
    public function findStorageIdReturnsTheStorageOfTheProcessedFile(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');
        $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')
            ->update('sys_file_processedfile', ['storage' => 2], ['uid' => 1]);

        self::assertSame(2, $this->subject->findStorageId(1));
    }

    #[Test]
    public function findStorageIdFallsBackToTheStorageOfTheOriginal(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');
        $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')
            ->update('sys_file_processedfile', ['storage' => 0], ['uid' => 1]);
        $this->getConnectionPool()->getConnectionForTable('sys_file')
            ->update('sys_file', ['storage' => 3], ['uid' => 1]);

        self::assertSame(3, $this->subject->findStorageId(1));
    }

    #[Test]
    public function findStorageIdReturnsZeroWhenProcessedFileDoesNotExist(): void
    {
        self::assertSame(0, $this->subject->findStorageId(999));
    }

    #[Test]
    public function getCompressionStatisticsReturnsZerosWithoutData(): void
    {
        self::assertSame(
            ['compressed' => 0, 'not_compressed' => 0, 'errors' => 0],
            $this->subject->getCompressionStatistics(),
        );
    }

    #[Test]
    public function getCompressionStatisticsReturnsCounts(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryTest.csv');

        self::assertSame(
            ['compressed' => 1, 'not_compressed' => 2, 'errors' => 2],
            $this->subject->getCompressionStatistics(),
        );
    }

    /**
     * @return iterable<string, array{list<string>, ?int, ?string, list<int>, list<int>}>
     */
    public static function originalFilterProvider(): iterable
    {
        yield 'excluded folder' => [['/no-compression/'], null, null, [1, 3], [4, 6]];
        yield 'storage' => [[], 1, null, [1, 2], [4, 5]];
        yield 'excluded folder of the storage' => [['1:/no-compression/'], null, null, [1, 3, 7], [4, 6]];
        yield 'excluded folder of another storage' => [['2:/no-compression/'], null, null, [1, 2, 3], [4, 5, 6]];
        yield 'folder' => [[], null, '/images/', [1, 3], [4, 6]];
        yield 'storage and folder' => [[], 2, '/images/', [3], [6]];
        yield 'underscore in an excluded folder is literal' => [['/no_compression/'], null, null, [1, 2, 3, 7], [4, 5, 6]];
        yield 'percent in a folder is literal' => [[], null, '/images%', [], []];
        yield 'backslash in a folder is literal' => [[], null, '/image\\s/', [], []];
    }

    /**
     * @param list<string> $excludeFolders
     * @param list<int>    $nonCompressed
     * @param list<int>    $withErrors
     */
    #[Test]
    #[DataProvider('originalFilterProvider')]
    public function findersSelectOnlyProcessedFilesWhoseOriginalWouldBeSelected(array $excludeFolders, ?int $storageUid, ?string $folder, array $nonCompressed, array $withErrors): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryFilterTest.csv');
        $uids = static function (array $rows): array {
            $uids = array_map(static fn (array $row): int => (int) $row['uid'], $rows);
            sort($uids);

            return $uids;
        };

        self::assertSame($nonCompressed, $uids($this->subject->findAllNonCompressed(0, [], $excludeFolders, $storageUid, $folder)));
        self::assertSame($withErrors, $uids($this->subject->findAllWithErrors(0, [], $excludeFolders, $storageUid, $folder)));
    }

    #[Test]
    public function findAllNonCompressedReturnsTheFilesTriedLeastRecentlyFirst(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryRotationTest.csv');

        self::assertSame([2, 3, 1], array_map(static fn (array $row): int => (int) $row['uid'], $this->subject->findAllNonCompressed()));
    }

    #[Test]
    public function recordAttemptStoresTheTimeOnlyForUncompressedFiles(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileProcessedRepositoryRotationTest.csv');

        foreach ([2, 4, 5] as $uid) {
            $this->subject->recordAttempt($uid);
        }

        $tstamps = $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')
            ->select(['uid', 'compress_tstamp'], 'sys_file_processedfile', [], [], ['uid' => 'ASC'])
            ->fetchAllKeyValue();

        self::assertGreaterThan(0, (int) $tstamps[2]);
        self::assertSame(50, (int) $tstamps[4]);
        self::assertGreaterThan(60, (int) $tstamps[5]);
    }
}
