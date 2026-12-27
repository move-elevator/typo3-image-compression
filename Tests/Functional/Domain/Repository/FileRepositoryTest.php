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

use MoveElevator\Typo3ImageCompression\Domain\Model\FileStorage;
use MoveElevator\Typo3ImageCompression\Domain\Repository\{FileRepository, FileStorageRepository};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * FileRepositoryTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(FileRepository::class)]
final class FileRepositoryTest extends \TYPO3\TestingFramework\Core\Functional\FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['typo3/cms-reports', 'move-elevator/typo3-image-compression'];

    private FileRepository $subject;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureMimeTypes(['image/jpeg']);

        $this->subject = $this->get(FileRepository::class);
    }

    #[Test]
    public function findAllNonCompressedInStorageWithLimitReturnsEmptyResultWithoutData(): void
    {
        $storage = new FileStorage();
        $storage->_setProperty('uid', 1);

        $result = $this->subject->findAllNonCompressedInStorageWithLimit($storage);

        self::assertCount(0, $result);
    }

    #[Test]
    public function findAllNonCompressedInStorageWithLimitReturnsMatchingFiles(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $storage = $this->getStorage(1);

        $result = $this->subject->findAllNonCompressedInStorageWithLimit($storage);

        self::assertCount(2, $result);
    }

    #[Test]
    public function findAllNonCompressedInStorageWithLimitRespectsExcludeFolders(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $storage = $this->getStorage(1);

        $result = $this->subject->findAllNonCompressedInStorageWithLimit($storage, 100, ['/excluded/']);

        self::assertCount(1, $result);
    }

    #[Test]
    public function findAllNonCompressedInStorageWithLimitTreatsLikeMetacharactersInFolderLiterally(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');
        $storage = $this->getStorage(1);

        // Without escaping, "_" in the requested folder is interpreted as a
        // SQL LIKE single-character wildcard and would also match
        // "/fooXbar/", not just a literal "/foo_bar/".
        $this->insertFile(9, 1, '/foo_bar/decoy.jpg');
        $this->insertFile(10, 1, '/fooXbar/should-not-match.jpg');

        $result = $this->subject->findAllNonCompressedInStorageWithLimit($storage, 100, [], null, '/foo_bar/');

        self::assertCount(1, $result);
    }

    #[Test]
    public function findAllNonCompressedInStorageWithLimitRespectsLimit(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $storage = $this->getStorage(1);

        $result = $this->subject->findAllNonCompressedInStorageWithLimit($storage, 1);

        self::assertCount(1, $result);
    }

    #[Test]
    public function findAllNonCompressedInStorageWithLimitExcludesSkippedFiles(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');
        $this->subject->updateCompressionSkipped(1, 'already optimal');

        $storage = $this->getStorage(1);

        $result = $this->subject->findAllNonCompressedInStorageWithLimit($storage);

        self::assertCount(1, $result);
    }

    #[Test]
    public function findAllNonCompressedInStorageWithLimitScopesToStorage(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $storage = $this->getStorage(2);

        $result = $this->subject->findAllNonCompressedInStorageWithLimit($storage);

        self::assertCount(1, $result);
    }

    #[Test]
    public function findAllNonCompressedInStorageWithLimitUsesProvidedMimeTypesOverConfiguredOnes(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $storage = $this->getStorage(1);

        // Configured mimeTypes is ['image/jpeg'], matching 2 files; the
        // explicit override additionally allows the application/pdf fixture
        // row, so a caller (e.g. a MimeTypeAwareInterface provider) can
        // widen the effective allowlist beyond the extension setting.
        $result = $this->subject->findAllNonCompressedInStorageWithLimit($storage, 100, [], ['image/jpeg', 'application/pdf']);

        self::assertCount(3, $result);
    }

    #[Test]
    public function findAllWithErrorsInStorageWithLimitReturnsEmptyResultWithoutData(): void
    {
        $storage = new FileStorage();
        $storage->_setProperty('uid', 1);

        $result = $this->subject->findAllWithErrorsInStorageWithLimit($storage);

        self::assertCount(0, $result);
    }

    #[Test]
    public function findAllWithErrorsInStorageWithLimitReturnsMatchingFiles(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $storage = $this->getStorage(1);

        $result = $this->subject->findAllWithErrorsInStorageWithLimit($storage);

        self::assertCount(2, $result);
    }

    #[Test]
    public function findAllWithErrorsInStorageWithLimitStartsWithTheLeastRecentlyAttempted(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');
        $connection = $this->getConnectionPool()->getConnectionForTable('sys_file');
        $connection->update('sys_file', ['compress_tstamp' => 500], ['uid' => 4]);
        $connection->update('sys_file', ['compress_tstamp' => 100], ['uid' => 7]);
        $storage = $this->getStorage(1);

        $uids = static fn (iterable $files): array => array_map(static fn ($file): int => (int) $file->getUid(), [...$files]);

        self::assertSame([7, 4], $uids($this->subject->findAllWithErrorsInStorageWithLimit($storage)));
        self::assertSame([7], $uids($this->subject->findAllWithErrorsInStorageWithLimit($storage, 1)));
    }

    #[Test]
    public function findAllWithErrorsInStorageWithLimitRespectsLimit(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $storage = $this->getStorage(1);

        $result = $this->subject->findAllWithErrorsInStorageWithLimit($storage, 1);

        self::assertCount(1, $result);
    }

    #[Test]
    public function findAllWithErrorsInStorageWithLimitRespectsExcludeFolders(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $storage = $this->getStorage(1);

        $result = $this->subject->findAllWithErrorsInStorageWithLimit($storage, 100, ['/image4']);

        self::assertCount(1, $result);
    }

    #[Test]
    public function findAllWithErrorsInStorageWithLimitUsesProvidedMimeTypesOverConfiguredOnes(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $storage = $this->getStorage(1);

        // Both error fixture rows are image/jpeg; overriding the allowlist
        // to exclude it must drop them from the result, proving the
        // explicit $mimeTypes argument is applied instead of the
        // configured mimeTypes setting.
        $result = $this->subject->findAllWithErrorsInStorageWithLimit($storage, 100, [], ['application/pdf']);

        self::assertCount(0, $result);
    }

    #[Test]
    public function findCompressionStatusByUidReturnsNullForUnknownFile(): void
    {
        self::assertNull($this->subject->findCompressionStatusByUid(999));
    }

    #[Test]
    public function findCompressionStatusByUidReturnsStatusData(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $status = $this->subject->findCompressionStatusByUid(4);

        self::assertSame(
            [
                'compressed' => false,
                'compress_skipped' => false,
                'compress_error' => 'Some error',
                'compress_info' => '',
                'compress_provider' => '',
                'compress_tool' => '',
                'compress_original_size' => 0,
                'compress_size' => 0,
                'compress_tstamp' => 0,
            ],
            $status,
        );
    }

    #[Test]
    public function updateCompressionStatusUpdatesRow(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $this->subject->updateCompressionStatus(1, true, '', 'tinify', 'jpegoptim', 1000, 500);

        $row = $this->getConnectionPool()
            ->getQueryBuilderForTable('sys_file')
            ->select('compressed', 'compress_error', 'compress_provider', 'compress_tool', 'compress_original_size', 'compress_size', 'compress_tstamp')
            ->from('sys_file')
            ->where('uid = 1')
            ->executeQuery()
            ->fetchAssociative();

        self::assertNotFalse($row);
        self::assertSame(1, (int) $row['compressed']);
        self::assertSame('', $row['compress_error']);
        self::assertSame('tinify', $row['compress_provider']);
        self::assertSame('jpegoptim', $row['compress_tool']);
        self::assertSame(1000, (int) $row['compress_original_size']);
        self::assertSame(500, (int) $row['compress_size']);
        self::assertGreaterThan(0, (int) $row['compress_tstamp']);
    }

    #[Test]
    public function recordAttemptOnlyTouchesFilesThatAreNeitherCompressedNorSkipped(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');
        $this->subject->updateCompressionSkipped(7, 'already optimal');

        foreach ([1, 2, 4, 7] as $uid) {
            $this->subject->recordAttempt($uid);
        }

        $tstamps = $this->getConnectionPool()->getConnectionForTable('sys_file')
            ->fetchAllKeyValue('SELECT uid, compress_tstamp FROM sys_file WHERE uid IN (1, 2, 4, 7) ORDER BY uid');

        self::assertGreaterThan(0, (int) $tstamps[1]);
        self::assertSame(0, (int) $tstamps[2]);
        self::assertGreaterThan(0, (int) $tstamps[4]);
        self::assertSame(0, (int) $tstamps[7]);
    }

    #[Test]
    public function updateCompressionStatusWithErrorUpdatesRowAndRecordsTheAttempt(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $this->subject->updateCompressionStatus(1, false, 'boom');

        $row = $this->getConnectionPool()
            ->getQueryBuilderForTable('sys_file')
            ->select('compressed', 'compress_error', 'compress_provider', 'compress_tstamp')
            ->from('sys_file')
            ->where('uid = 1')
            ->executeQuery()
            ->fetchAssociative();

        self::assertNotFalse($row);
        self::assertSame(0, (int) $row['compressed']);
        self::assertSame('boom', $row['compress_error']);
        self::assertSame('', $row['compress_provider']);
        // The time of the failed attempt, so a retry can start with the files that were tried least recently.
        self::assertGreaterThan(0, (int) $row['compress_tstamp']);
    }

    #[Test]
    public function findBackupPathByUidReturnsNullWhenUnset(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        self::assertNull($this->subject->findBackupPathByUid(1));
    }

    #[Test]
    public function updateBackupPathStoresPathAndFindBackupPathByUidReturnsIt(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $this->subject->updateBackupPath(1, '1/some-hash.jpg');

        self::assertSame('1/some-hash.jpg', $this->subject->findBackupPathByUid(1));
    }

    #[Test]
    public function updateBackupPathWithEmptyStringClearsIt(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $this->subject->updateBackupPath(1, '1/some-hash.jpg');
        $this->subject->updateBackupPath(1, '');

        self::assertNull($this->subject->findBackupPathByUid(1));
    }

    #[Test]
    public function clearBackupPathsClearsOnlyTheGivenPaths(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');
        $this->subject->updateBackupPath(1, '1/first.jpg');
        $this->subject->updateBackupPath(2, '1/second.jpg');
        $this->subject->updateBackupPath(3, '1/kept.jpg');

        $this->subject->clearBackupPaths(['1/first.jpg', '1/second.jpg']);

        self::assertNull($this->subject->findBackupPathByUid(1));
        self::assertNull($this->subject->findBackupPathByUid(2));
        self::assertSame('1/kept.jpg', $this->subject->findBackupPathByUid(3));
    }

    #[Test]
    public function findAllWithBackupReturnsOnlyFilesWithABackupPath(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $this->subject->updateBackupPath(1, '1/some-hash.jpg');
        $this->subject->updateBackupPath(2, '1/other-hash.jpg');

        $result = $this->subject->findAllWithBackup();

        self::assertCount(2, $result);
    }

    #[Test]
    public function updateCompressionSkippedClearsTheResultOfAnEarlierCompression(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');
        $this->subject->updateCompressionStatus(1, true, '', 'tinify', 'jpegoptim', 3000, 1000);

        $this->subject->updateCompressionSkipped(1, 'restored');

        $row = $this->getConnectionPool()
            ->getQueryBuilderForTable('sys_file')
            ->select('compress_provider', 'compress_tool', 'compress_original_size', 'compress_size', 'compress_tstamp')
            ->from('sys_file')
            ->where('uid = 1')
            ->executeQuery()
            ->fetchAssociative();

        self::assertNotFalse($row);
        self::assertSame('', $row['compress_provider']);
        self::assertSame('', $row['compress_tool']);
        self::assertSame([0, 0, 0], [(int) $row['compress_original_size'], (int) $row['compress_size'], (int) $row['compress_tstamp']]);
    }

    #[Test]
    public function updateCompressionStatusStoresTheHashOfTheResultAndAFailureKeepsIt(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $this->subject->updateCompressionStatus(1, true, '', 'tinify', 'jpegoptim', 3000, 1000, str_repeat('a', 64));
        self::assertSame(str_repeat('a', 64), $this->subject->findCompressHashByUid(1));

        // The file on disk is unchanged by a failed attempt, the hash still describes it.
        $this->subject->updateCompressionStatus(1, false, 'boom');
        self::assertSame(str_repeat('a', 64), $this->subject->findCompressHashByUid(1));
    }

    #[Test]
    public function updateCompressionSkippedKeepsTheHashOfTheResult(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');
        $this->subject->updateCompressionStatus(1, true, '', 'tinify', 'jpegoptim', 3000, 1000, str_repeat('a', 64));

        // "Already optimal" leaves the file as it is, a third run must still recognise it as the earlier result.
        $this->subject->updateCompressionSkipped(1, 'already optimal');

        self::assertSame(str_repeat('a', 64), $this->subject->findCompressHashByUid(1));
    }

    #[Test]
    public function findCompressHashByUidReturnsAnEmptyStringForAnUnknownFile(): void
    {
        self::assertSame('', $this->subject->findCompressHashByUid(999));
    }

    #[Test]
    public function updateCompressionSkippedMarksFileAsSkipped(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $this->subject->updateCompressionSkipped(1, 'tinify: already optimal, kept original - 01.01.2026');

        $row = $this->getConnectionPool()
            ->getQueryBuilderForTable('sys_file')
            ->select('compressed', 'compress_skipped', 'compress_error', 'compress_info')
            ->from('sys_file')
            ->where('uid = 1')
            ->executeQuery()
            ->fetchAssociative();

        self::assertNotFalse($row);
        self::assertSame(0, (int) $row['compressed']);
        self::assertSame(1, (int) $row['compress_skipped']);
        self::assertSame('', $row['compress_error']);
        self::assertSame('tinify: already optimal, kept original - 01.01.2026', $row['compress_info']);
    }

    #[Test]
    public function updateCompressionStatusResetsCompressSkipped(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $this->subject->updateCompressionSkipped(1, 'already optimal');
        $this->subject->updateCompressionStatus(1, true, '', 'saved 50%');

        $row = $this->getConnectionPool()
            ->getQueryBuilderForTable('sys_file')
            ->select('compress_skipped')
            ->from('sys_file')
            ->where('uid = 1')
            ->executeQuery()
            ->fetchAssociative();

        self::assertNotFalse($row);
        self::assertSame(0, (int) $row['compress_skipped']);
    }

    #[Test]
    public function getCompressionStatisticsReturnsZerosWithoutData(): void
    {
        self::assertSame(
            ['compressed' => 0, 'not_compressed' => 0, 'errors' => 0],
            $this->subject->getCompressionStatistics(['image/jpeg']),
        );
    }

    #[Test]
    public function getCompressionStatisticsReturnsCounts(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        self::assertSame(
            ['compressed' => 1, 'not_compressed' => 3, 'errors' => 2],
            $this->subject->getCompressionStatistics(['image/jpeg']),
        );
    }

    #[Test]
    public function getTotalBytesSavedReturnsZeroWithoutData(): void
    {
        self::assertSame(0, $this->subject->getTotalBytesSaved());
    }

    #[Test]
    public function getTotalBytesSavedSumsSavingsAcrossCompressedFiles(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $this->subject->updateCompressionStatus(1, true, '', 'tinify', '', 1000, 700);
        $this->subject->updateCompressionStatus(2, true, '', 'tinify', '', 2000, 1900);

        self::assertSame(400, $this->subject->getTotalBytesSaved());
    }

    #[Test]
    public function getTotalBytesSavedExcludesRowsWhereCompressedOutputIsLarger(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        // uid 1 genuinely saved space; uid 2 is still marked compressed even
        // though the output grew. That row must not drag the total below
        // the real savings from uid 1.
        $this->subject->updateCompressionStatus(1, true, '', 'tinify', '', 1000, 700);
        $this->subject->updateCompressionStatus(2, true, '', 'tinify', '', 500, 550);

        self::assertSame(300, $this->subject->getTotalBytesSaved());
    }

    #[Test]
    public function getCompressionStatisticsCountsSkippedFilesAsCompressed(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/FileRepositoryTest.csv');

        $this->subject->updateCompressionSkipped(1, 'already optimal');

        self::assertSame(
            ['compressed' => 2, 'not_compressed' => 2, 'errors' => 2],
            $this->subject->getCompressionStatistics(['image/jpeg']),
        );
    }

    private function insertFile(int $uid, int $storage, string $identifier): void
    {
        $this->getConnectionPool()->getConnectionForTable('sys_file')->insert('sys_file', [
            'uid' => $uid,
            'pid' => 0,
            'storage' => $storage,
            'identifier' => $identifier,
            'name' => basename($identifier),
            'mime_type' => 'image/jpeg',
            'missing' => 0,
            'compressed' => 0,
        ]);
    }

    private function getStorage(int $uid): FileStorage
    {
        $storage = $this->get(FileStorageRepository::class)->findByUid($uid);
        self::assertInstanceOf(FileStorage::class, $storage);

        return $storage;
    }

    /**
     * @param string[] $mimeTypes
     */
    private function configureMimeTypes(array $mimeTypes): void
    {
        $coreExtensionConfigurationMock = $this->createMock(\TYPO3\CMS\Core\Configuration\ExtensionConfiguration::class);
        $coreExtensionConfigurationMock->method('get')->willReturn([
            'mimeTypes' => implode(',', $mimeTypes),
        ]);

        GeneralUtility::addInstance(\TYPO3\CMS\Core\Configuration\ExtensionConfiguration::class, $coreExtensionConfigurationMock);
    }
}
