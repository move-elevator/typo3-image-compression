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

namespace MoveElevator\Typo3ImageCompression\Tests\Unit\Compression;

use KonradMichalik\Ttt\Attribute\FreezeTime;
use MoveElevator\Typo3ImageCompression\Backup\BackupService;
use MoveElevator\Typo3ImageCompression\Compression\CompressorTrait;
use MoveElevator\Typo3ImageCompression\Configuration\ExtensionConfiguration;
use MoveElevator\Typo3ImageCompression\Domain\Repository\FileRepository;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Core\{ApplicationContext, Environment};
use TYPO3\CMS\Core\Resource\{File, ResourceStorage};
use TYPO3\CMS\Core\Resource\Index\Indexer;
use TYPO3\CMS\Core\Utility\GeneralUtility;

use function sprintf;

/**
 * CompressorTraitTestSubject.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
interface CompressorTraitTestSubject
{
    public function isFileInExcludeFolder(File $file): bool;

    public function isLocalStorage(ResourceStorage $storage): bool;

    public function rejectUnsupportedStorage(File $file): void;

    public function getAbsoluteFilePath(File $file): string;

    public function markFileAsCompressed(File $file, string $provider, string $tool, int $originalSize, int $newSize, string $filePath): void;

    public function formatFileSize(int $bytes): string;

    public function resolveProcessedFilePath(ResourceStorage $storage, string $identifier): ?string;

    public function buildStoragePath(string $publicPath, string $basePath, string $identifier): ?string;

    public function updateFileInformation(File $file): void;

    public function calculateSavedPercent(int $originalSize, int $newSize): int;

    public function createBackup(File $file, string $filePath): ?string;

    public function recordBackup(File $file, ?string $backupPath): void;

    /**
     * @param callable(string $tempPath): bool $optimize
     *
     * @return array{originalSize: int, newSize: int, replaced: bool}|null
     */
    public function compressToTempAndReplace(File $file, string $filePath, callable $optimize): ?array;
}

/**
 * CompressorTraitTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(CompressorTrait::class)]
#[FreezeTime('now')]
final class CompressorTraitTest extends TestCase
{
    private ExtensionConfiguration&MockObject $extensionConfigurationMock;
    private FileRepository&MockObject $fileRepositoryMock;
    private BackupService&MockObject $backupServiceMock;
    private CompressorTraitTestSubject $subject;

    /**
     * @var string[]
     */
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        Environment::initialize(
            new ApplicationContext('Testing'),
            true,
            false,
            '/var/www',
            '/var/www/public',
            '/var/www/var',
            '/var/www/config',
            '/var/www/public/index.php',
            'UNIX',
        );

        $this->extensionConfigurationMock = $this->createMock(ExtensionConfiguration::class);
        $this->fileRepositoryMock = $this->createMock(FileRepository::class);
        $this->backupServiceMock = $this->createMock(BackupService::class);

        $this->subject = new class implements CompressorTraitTestSubject {
            use CompressorTrait {
                isFileInExcludeFolder as public;
                isLocalStorage as public;
                rejectUnsupportedStorage as public;
                getAbsoluteFilePath as public;
                markFileAsCompressed as public;
                formatFileSize as public;
                resolveProcessedFilePath as public;
                buildStoragePath as public;
                updateFileInformation as public;
                calculateSavedPercent as public;
                createBackup as public;
                recordBackup as public;
                compressToTempAndReplace as public;
            }
            use LoggerAwareTrait;

            public ExtensionConfiguration $extensionConfiguration;
            public FileRepository $fileRepository;
            public BackupService $backupService;
        };

        $this->subject->extensionConfiguration = $this->extensionConfigurationMock;
        $this->subject->fileRepository = $this->fileRepositoryMock;
        $this->subject->backupService = $this->backupServiceMock;
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $tmpFile) {
            if (file_exists($tmpFile)) {
                unlink($tmpFile);
            }
        }
        $this->tmpFiles = [];

        GeneralUtility::purgeInstances();
    }

    #[Test]
    public function isFileInExcludeFolderReturnsFalseWhenNoExcludeFoldersConfigured(): void
    {
        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');

        self::assertFalse($this->subject->isFileInExcludeFolder($fileMock));
    }

    #[Test]
    public function isFileInExcludeFolderReturnsTrueWhenIdentifierMatchesSingleExcludeFolder(): void
    {
        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn(['/excluded/']);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/excluded/image.jpg');

        self::assertTrue($this->subject->isFileInExcludeFolder($fileMock));
    }

    #[Test]
    public function isFileInExcludeFolderReturnsFalseWhenIdentifierDoesNotMatchAnyExcludeFolder(): void
    {
        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn(['/excluded/', '/other/']);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');

        self::assertFalse($this->subject->isFileInExcludeFolder($fileMock));
    }

    #[Test]
    public function isFileInExcludeFolderAppliesAnEntryWithAStorageUidOnlyToThatStorage(): void
    {
        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn(['1:/imports/']);

        self::assertTrue($this->subject->isFileInExcludeFolder($this->createFileInStorage(1, '/imports/a.jpg')));
        self::assertFalse($this->subject->isFileInExcludeFolder($this->createFileInStorage(2, '/imports/a.jpg')));
    }

    #[Test]
    public function isFileInExcludeFolderReturnsTrueWhenIdentifierMatchesSecondOfMultipleExcludeFolders(): void
    {
        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn(['/first/', '/second/']);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/second/image.jpg');

        self::assertTrue($this->subject->isFileInExcludeFolder($fileMock));
    }

    #[Test]
    public function isLocalStorageReturnsTrueForLocalDriver(): void
    {
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getDriverType')->willReturn('Local');

        self::assertTrue($this->subject->isLocalStorage($storageMock));
    }

    #[Test]
    public function isLocalStorageReturnsFalseForNonLocalDriver(): void
    {
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getDriverType')->willReturn('Aws3');

        self::assertFalse($this->subject->isLocalStorage($storageMock));
    }

    #[Test]
    public function rejectUnsupportedStoragePersistsAnErrorWithTheDriverName(): void
    {
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getDriverType')->willReturn('Aws3');

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getUid')->willReturn(99);
        $fileMock->method('getStorage')->willReturn($storageMock);

        $this->fileRepositoryMock->expects(self::once())
            ->method('updateCompressionStatus')
            ->with(99, false, 'skipped: unsupported storage driver (Aws3)');

        $this->subject->rejectUnsupportedStorage($fileMock);
    }

    #[Test]
    public function getAbsoluteFilePathReadsThePathFromFalWithoutRequestingAWritableCopy(): void
    {
        $fileMock = $this->createMock(File::class);
        $fileMock->expects(self::once())->method('getForLocalProcessing')->with(false)->willReturn('/srv/storage/user_upload/image name.jpg');
        $fileMock->expects(self::never())->method('getPublicUrl');

        self::assertSame(
            '/srv/storage/user_upload/image name.jpg',
            $this->subject->getAbsoluteFilePath($fileMock),
        );
    }

    #[Test]
    public function markFileAsCompressedUpdatesCompressionStatusWithStructuredFields(): void
    {
        $fileMock = $this->createMock(File::class);
        $fileMock->method('getUid')->willReturn(42);

        $this->fileRepositoryMock
            ->expects(self::once())
            ->method('updateCompressionStatus')
            ->with(42, true, '', 'tinify', 'jpegoptim', 1024, 512, hash('sha256', 'result-bytes'));

        // The hash of the result lets a later run tell its own output from a new upload.
        $this->subject->markFileAsCompressed($fileMock, 'tinify', 'jpegoptim', 1024, 512, $this->createTmpFile('result-bytes'));
    }

    #[Test]
    public function formatFileSizeFormatsBytes(): void
    {
        self::assertSame('500 B', $this->subject->formatFileSize(500));
    }

    #[Test]
    public function formatFileSizeFormatsZeroBytes(): void
    {
        self::assertSame('0 B', $this->subject->formatFileSize(0));
    }

    #[Test]
    public function formatFileSizeFormatsJustBelowKilobyteBoundaryAsBytes(): void
    {
        self::assertSame('1023 B', $this->subject->formatFileSize(1023));
    }

    #[Test]
    public function formatFileSizeFormatsExactlyOneKilobyteBoundary(): void
    {
        self::assertSame('1 KB', $this->subject->formatFileSize(1024));
    }

    #[Test]
    public function formatFileSizeFormatsKilobytes(): void
    {
        self::assertSame('10 KB', $this->subject->formatFileSize(10240));
    }

    #[Test]
    public function formatFileSizeFormatsJustBelowMegabyteBoundaryAsKilobytes(): void
    {
        self::assertSame('1024 KB', $this->subject->formatFileSize(1048575));
    }

    #[Test]
    public function formatFileSizeFormatsExactlyOneMegabyteBoundary(): void
    {
        self::assertSame('1.0 MB', $this->subject->formatFileSize(1048576));
    }

    #[Test]
    public function formatFileSizeFormatsMegabytes(): void
    {
        self::assertSame('2.5 MB', $this->subject->formatFileSize((int) (2.5 * 1048576)));
    }

    #[Test]
    public function calculateSavedPercentComputesPercentageSaved(): void
    {
        self::assertSame(50, $this->subject->calculateSavedPercent(1000, 500));
    }

    #[Test]
    public function calculateSavedPercentReturnsZeroWhenOriginalSizeIsZero(): void
    {
        self::assertSame(0, $this->subject->calculateSavedPercent(0, 500));
    }

    #[Test]
    public function calculateSavedPercentReturnsZeroWhenNewSizeIsZero(): void
    {
        self::assertSame(0, $this->subject->calculateSavedPercent(1000, 0));
    }

    #[Test]
    public function calculateSavedPercentReturnsZeroWhenOriginalSizeIsNegative(): void
    {
        self::assertSame(0, $this->subject->calculateSavedPercent(-100, 500));
    }

    #[Test]
    public function calculateSavedPercentReturnsZeroWhenNewSizeIsNegative(): void
    {
        self::assertSame(0, $this->subject->calculateSavedPercent(1000, -1));
    }

    #[Test]
    public function calculateSavedPercentReturnsNegativeValueWhenFileGrew(): void
    {
        // File grew instead of shrinking: the trait does not clamp to zero here,
        // callers only branch on ">0" when deciding whether to report success.
        self::assertSame(-100, $this->subject->calculateSavedPercent(500, 1000));
    }

    #[Test]
    public function buildStoragePathJoinsPublicPathBaseAndIdentifier(): void
    {
        self::assertSame(
            '/var/www/public/fileadmin/_processed_/8/f/csm_img.png',
            $this->subject->buildStoragePath('/var/www/public/', 'fileadmin', '/_processed_/8/f/csm_img.png'),
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function traversalIdentifierDataProvider(): array
    {
        return [
            'parent traversal' => ['/_processed_/../../typo3conf/system/settings.php'],
            'nested traversal' => ['/user_upload/../../../etc/passwd'],
            'backslash traversal' => ['\\..\\..\\windows'],
            'empty identifier' => [''],
        ];
    }

    #[Test]
    #[DataProvider('traversalIdentifierDataProvider')]
    public function buildStoragePathReturnsNullForUnsafeIdentifier(string $identifier): void
    {
        self::assertNull(
            $this->subject->buildStoragePath('/var/www/public/', 'fileadmin/', $identifier),
        );
    }

    #[Test]
    public function resolveProcessedFilePathUsesStorageBasePathConfiguration(): void
    {
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getConfiguration')->willReturn(['basePath' => 'fileadmin/', 'pathType' => 'relative']);

        self::assertSame(
            '/var/www/public/fileadmin/_processed_/8/f/csm_img.png',
            $this->subject->resolveProcessedFilePath($storageMock, '_processed_/8/f/csm_img.png'),
        );
    }

    #[Test]
    public function resolveProcessedFilePathUsesAbsoluteBasePathOutsideThePublicPath(): void
    {
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getConfiguration')->willReturn(['basePath' => '/srv/storage/', 'pathType' => 'absolute']);

        self::assertSame(
            '/srv/storage/_processed_/8/f/csm_img.png',
            $this->subject->resolveProcessedFilePath($storageMock, '_processed_/8/f/csm_img.png'),
        );
    }

    #[Test]
    public function resolveProcessedFilePathSeparatesBasePathWithoutTrailingSlashFromIdentifier(): void
    {
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getConfiguration')->willReturn(['basePath' => '/srv/storage', 'pathType' => 'absolute']);

        self::assertSame(
            '/srv/storage/_processed_/8/f/csm_img.png',
            $this->subject->resolveProcessedFilePath($storageMock, '/_processed_/8/f/csm_img.png'),
        );
    }

    #[Test]
    public function resolveProcessedFilePathReturnsNullForTraversalIdentifier(): void
    {
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getConfiguration')->willReturn(['basePath' => 'fileadmin/']);

        self::assertNull(
            $this->subject->resolveProcessedFilePath($storageMock, '../../etc/passwd'),
        );
    }

    #[Test]
    public function resolveProcessedFilePathDefaultsToEmptyBasePathWhenMissing(): void
    {
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getConfiguration')->willReturn([]);

        self::assertSame(
            '/var/www/public/_processed_/8/f/csm_img.png',
            $this->subject->resolveProcessedFilePath($storageMock, '_processed_/8/f/csm_img.png'),
        );
    }

    #[Test]
    public function updateFileInformationUpdatesIndexEntryViaIndexer(): void
    {
        $storageMock = $this->createMock(ResourceStorage::class);
        $fileMock = $this->createMock(File::class);
        $fileMock->method('getStorage')->willReturn($storageMock);

        $indexerMock = $this->createMock(Indexer::class);
        $indexerMock->expects(self::once())->method('updateIndexEntry')->with($fileMock);

        GeneralUtility::addInstance(Indexer::class, $indexerMock);

        $this->subject->updateFileInformation($fileMock);
    }

    #[Test]
    public function createBackupDoesNothingWhenBackupIsDisabled(): void
    {
        $this->extensionConfigurationMock->method('isBackupEnabled')->willReturn(false);
        $this->backupServiceMock->expects(self::never())->method('backup');

        self::assertNull($this->subject->createBackup($this->createFileWithUid(), '/tmp/image.jpg'));
    }

    #[Test]
    public function createBackupReturnsThePathWithoutRecordingIt(): void
    {
        $fileMock = $this->createMock(File::class);
        $fileMock->method('getUid')->willReturn(9);

        $this->extensionConfigurationMock->method('isBackupEnabled')->willReturn(true);
        $this->backupServiceMock->method('backup')->with($fileMock, '/tmp/image.jpg')->willReturn('1/hash.jpg');
        $this->fileRepositoryMock->expects(self::never())->method('updateBackupPath');

        self::assertSame('1/hash.jpg', $this->subject->createBackup($fileMock, '/tmp/image.jpg'));
    }

    #[Test]
    public function createBackupReturnsNullWhenTheCopyFails(): void
    {
        $this->extensionConfigurationMock->method('isBackupEnabled')->willReturn(true);
        $this->backupServiceMock->method('backup')->willReturn(null);
        $fileMock = $this->createMock(File::class);
        $fileMock->method('getUid')->willReturn(9);

        self::assertNull($this->subject->createBackup($fileMock, '/tmp/image.jpg'));
    }

    /**
     * @return array<string, array{string, bool, bool}>
     */
    public static function backupDecisionProvider(): array
    {
        return [
            'the file is still our compressed result' => ['compressed-bytes', true, false],
            'the content is not what we wrote' => ['a-new-upload', true, true],
            'a row without a stored hash' => ['', true, true],
            'the referenced backup file is gone' => ['compressed-bytes', false, true],
        ];
    }

    #[Test]
    #[DataProvider('backupDecisionProvider')]
    public function createBackupKeepsTheFirstBackupOnlyForOurOwnCompressedResult(string $storedContent, bool $backupExists, bool $expectsNewBackup): void
    {
        $tmpFile = $this->createTmpFile('compressed-bytes');
        $fileMock = $this->createMock(File::class);
        $fileMock->method('getUid')->willReturn(9);
        $existing = '1/'.str_repeat('b', 64).'.png';

        $this->extensionConfigurationMock->method('isBackupEnabled')->willReturn(true);
        $this->fileRepositoryMock->method('findBackupPathByUid')->with(9)->willReturn($existing);
        $this->fileRepositoryMock->method('findCompressHashByUid')->with(9)->willReturn('' === $storedContent ? '' : hash('sha256', $storedContent));
        $this->backupServiceMock->method('backupExists')->with($existing)->willReturn($backupExists);

        if ($expectsNewBackup) {
            $this->backupServiceMock->expects(self::once())->method('backup')->with($fileMock, $tmpFile)->willReturn('1/'.str_repeat('c', 64).'.png');
        } else {
            $this->backupServiceMock->expects(self::never())->method('backup');
        }

        $result = $this->subject->createBackup($fileMock, $tmpFile);

        // Keeping returns the existing path, so it is recorded again and no stale reference is cleared.
        self::assertSame($expectsNewBackup ? '1/'.str_repeat('c', 64).'.png' : $existing, $result);
    }

    #[Test]
    public function createBackupKeepsTheBackupOfOurOwnResultEvenWhenBackupIsDisabledNow(): void
    {
        $tmpFile = $this->createTmpFile('compressed-bytes');
        $existing = '1/'.str_repeat('b', 64).'.png';
        $this->extensionConfigurationMock->method('isBackupEnabled')->willReturn(false);
        $this->fileRepositoryMock->method('findBackupPathByUid')->willReturn($existing);
        $this->fileRepositoryMock->method('findCompressHashByUid')->willReturn(hash('sha256', 'compressed-bytes'));
        $this->backupServiceMock->method('backupExists')->willReturn(true);
        $this->backupServiceMock->expects(self::never())->method('backup');

        self::assertSame($existing, $this->subject->createBackup($this->createFileWithUid(), $tmpFile));
    }

    #[Test]
    public function compressToTempAndReplaceForgetsTheBackupOfOlderContentWhenNoNewBackupIsMade(): void
    {
        $tmpFile = $this->createTmpFile('a-new-upload', '.png');
        $this->extensionConfigurationMock->method('isBackupEnabled')->willReturn(false);
        $this->fileRepositoryMock->method('findBackupPathByUid')->willReturn('1/'.str_repeat('b', 64).'.png');
        $this->fileRepositoryMock->method('findCompressHashByUid')->willReturn(hash('sha256', 'the-earlier-result'));
        $this->backupServiceMock->method('backupExists')->willReturn(true);
        // The reference belongs to the image that was uploaded over, restoring it would bring that one back.
        $this->fileRepositoryMock->expects(self::once())->method('updateBackupPath')->with(9, '');

        $this->subject->compressToTempAndReplace($this->createFileWithUid(), $tmpFile, static function (string $tempPath): bool {
            file_put_contents($tempPath, 'x');

            return true;
        });
    }

    #[Test]
    public function createBackupBacksUpAFileThatHasNoBackupYet(): void
    {
        $fileMock = $this->createMock(File::class);
        $fileMock->method('getUid')->willReturn(9);

        $this->extensionConfigurationMock->method('isBackupEnabled')->willReturn(true);
        $this->fileRepositoryMock->method('findBackupPathByUid')->willReturn(null);
        $this->backupServiceMock->expects(self::once())->method('backup')->willReturn('1/hash.png');

        self::assertSame('1/hash.png', $this->subject->createBackup($fileMock, $this->createTmpFile('x')));
    }

    #[Test]
    public function recordBackupStoresThePath(): void
    {
        $fileMock = $this->createMock(File::class);
        $fileMock->method('getUid')->willReturn(9);
        $this->fileRepositoryMock->expects(self::once())->method('updateBackupPath')->with(9, '1/hash.jpg');

        $this->subject->recordBackup($fileMock, '1/hash.jpg');
    }

    #[Test]
    public function recordBackupClearsAStaleReferenceWhenThereIsNoBackup(): void
    {
        $this->fileRepositoryMock->expects(self::once())->method('updateBackupPath')->with(9, '');

        $this->subject->recordBackup($this->createFileWithUid(), null);
    }

    #[Test]
    public function compressToTempAndReplacePreservesOriginalExtensionInTempPath(): void
    {
        $tmpFile = $this->createTmpFile('fake-png-bytes', '.png');
        $capturedTempPath = null;

        $result = $this->subject->compressToTempAndReplace(
            $this->createFileWithUid(),
            $tmpFile,
            static function (string $tempPath) use (&$capturedTempPath): bool {
                $capturedTempPath = $tempPath;

                // Simulates a tool like pngquant that infers the output
                // format from the given path's extension: writing directly
                // to $tempPath only works because it already ends in .png.
                file_put_contents($tempPath, 'compressed');

                return true;
            },
        );

        self::assertNotNull($capturedTempPath);
        self::assertStringEndsWith('.png', $capturedTempPath);
        self::assertMatchesRegularExpression('/\.compress-[0-9a-f]{8}\.png$/', $capturedTempPath);
        self::assertNotNull($result);
        self::assertTrue($result['replaced']);
        self::assertSame('compressed', file_get_contents($tmpFile));
    }

    #[Test]
    public function compressToTempAndReplaceFallsBackToTmpExtensionWhenFileHasNone(): void
    {
        $tmpFile = $this->createTmpFile('fake-bytes', '');
        $capturedTempPath = null;

        $this->subject->compressToTempAndReplace(
            $this->createFileWithUid(),
            $tmpFile,
            static function (string $tempPath) use (&$capturedTempPath): bool {
                $capturedTempPath = $tempPath;
                file_put_contents($tempPath, 'compressed');

                return true;
            },
        );

        self::assertNotNull($capturedTempPath);
        self::assertStringEndsWith('.tmp', $capturedTempPath);
    }

    #[Test]
    public function compressToTempAndReplaceRemovesTempFileAfterSuccessfulReplace(): void
    {
        $tmpFile = $this->createTmpFile('fake-png-bytes', '.png');
        $capturedTempPath = null;

        $this->subject->compressToTempAndReplace(
            $this->createFileWithUid(),
            $tmpFile,
            static function (string $tempPath) use (&$capturedTempPath): bool {
                $capturedTempPath = $tempPath;
                file_put_contents($tempPath, 'compressed');

                return true;
            },
        );

        self::assertNotNull($capturedTempPath);
        self::assertFileDoesNotExist($capturedTempPath);
    }

    #[Test]
    public function compressToTempAndReplaceBacksUpTheOriginalRightBeforeItIsReplaced(): void
    {
        $tmpFile = $this->createTmpFile('original-bytes', '.png');
        $fileMock = $this->createMock(File::class);
        $fileMock->method('getUid')->willReturn(9);
        $contentAtBackupTime = null;

        $this->extensionConfigurationMock->method('isBackupEnabled')->willReturn(true);
        $this->backupServiceMock->expects(self::once())->method('backup')->with($fileMock, $tmpFile)->willReturnCallback(
            static function () use ($tmpFile, &$contentAtBackupTime): string {
                $contentAtBackupTime = file_get_contents($tmpFile);

                return '1/hash.png';
            },
        );
        $this->fileRepositoryMock->expects(self::once())->method('updateBackupPath')->with(9, '1/hash.png');

        $this->subject->compressToTempAndReplace($fileMock, $tmpFile, static function (string $tempPath): bool {
            file_put_contents($tempPath, 'x');

            return true;
        });

        self::assertSame('original-bytes', $contentAtBackupTime);
        self::assertSame('x', file_get_contents($tmpFile));
    }

    #[Test]
    public function compressToTempAndReplaceRecordsNoBackupPathWhenTheReplacementFails(): void
    {
        $tmpFile = $this->createTmpFile('original-bytes', '.png');
        $fileMock = $this->createMock(File::class);
        $fileMock->method('getUid')->willReturn(9);

        $this->extensionConfigurationMock->method('isBackupEnabled')->willReturn(true);
        $this->backupServiceMock->method('backup')->willReturn('1/'.str_repeat('a', 64).'.png');
        $this->fileRepositoryMock->expects(self::never())->method('updateBackupPath');

        // A directory where the file was makes the final rename fail, after the backup was taken.
        // rename() emits its own E_WARNING for the expected failure: let it through without an exception.
        set_error_handler(static fn (): bool => true, \E_WARNING);

        try {
            $result = $this->subject->compressToTempAndReplace($fileMock, $tmpFile, static function (string $tempPath) use ($tmpFile): bool {
                file_put_contents($tempPath, 'x');
                unlink($tmpFile);
                mkdir($tmpFile);

                return true;
            });
        } finally {
            restore_error_handler();
            rmdir($tmpFile);
        }

        self::assertNull($result);
    }

    #[Test]
    public function compressToTempAndReplaceCreatesNoBackupWhenTheOptimizationFails(): void
    {
        $tmpFile = $this->createTmpFile('original-bytes', '.png');

        $this->extensionConfigurationMock->method('isBackupEnabled')->willReturn(true);
        $this->backupServiceMock->expects(self::never())->method('backup');

        $result = $this->subject->compressToTempAndReplace($this->createFileWithUid(), $tmpFile, static fn (): bool => false);

        self::assertNull($result);
    }

    #[Test]
    public function compressToTempAndReplaceCreatesNoBackupWhenTheResultIsTooSmallASaving(): void
    {
        $tmpFile = $this->createTmpFile('original-bytes', '.png');

        $this->extensionConfigurationMock->method('isBackupEnabled')->willReturn(true);
        $this->extensionConfigurationMock->method('getMinimumSavingPercent')->willReturn(50);
        $this->backupServiceMock->expects(self::never())->method('backup');

        $result = $this->subject->compressToTempAndReplace($this->createFileWithUid(), $tmpFile, static fn (): bool => true);

        self::assertNotNull($result);
        self::assertFalse($result['replaced']);
    }

    #[Test]
    public function compressToTempAndReplaceAppliesTheConfiguredFileCreateMask(): void
    {
        Environment::initialize(new ApplicationContext('Testing'), true, false, sys_get_temp_dir(), sys_get_temp_dir(), sys_get_temp_dir(), sys_get_temp_dir(), sys_get_temp_dir().'/index.php', 'UNIX');
        $previousMask = $GLOBALS['TYPO3_CONF_VARS']['SYS']['fileCreateMask'] ?? null;
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['fileCreateMask'] = '0640';
        $tmpFile = $this->createTmpFile('original-bytes', '.png');
        chmod($tmpFile, 0o600);

        try {
            $this->subject->compressToTempAndReplace($this->createFileWithUid(), $tmpFile, static function (string $tempPath): bool {
                file_put_contents($tempPath, 'x');

                return true;
            });
            clearstatcache(true, $tmpFile);

            self::assertSame('0640', substr(sprintf('%o', fileperms($tmpFile)), -4));
        } finally {
            if (null === $previousMask) {
                unset($GLOBALS['TYPO3_CONF_VARS']['SYS']['fileCreateMask']);
            } else {
                $GLOBALS['TYPO3_CONF_VARS']['SYS']['fileCreateMask'] = $previousMask;
            }
        }
    }

    private function createFileWithUid(int $uid = 9): File&MockObject
    {
        $fileMock = $this->createMock(File::class);
        $fileMock->method('getUid')->willReturn($uid);

        return $fileMock;
    }

    private function createTmpFile(string $content, string $suffix = '.png'): string
    {
        $tmpFile = sys_get_temp_dir().'/ctt_'.bin2hex(random_bytes(8)).$suffix;
        file_put_contents($tmpFile, $content);
        $this->tmpFiles[] = $tmpFile;

        return $tmpFile;
    }

    private function createFileInStorage(int $storageUid, string $identifier): File
    {
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getUid')->willReturn($storageUid);
        $fileMock = $this->createMock(File::class);
        $fileMock->method('getStorage')->willReturn($storageMock);
        $fileMock->method('getIdentifier')->willReturn($identifier);

        return $fileMock;
    }
}
