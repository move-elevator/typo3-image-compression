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

namespace MoveElevator\Typo3ImageCompression\Tests\Unit\Backup;

use FilesystemIterator;
use KonradMichalik\Ttt\Attribute\FreezeTime;
use MoveElevator\Typo3ImageCompression\Backup\BackupService;
use MoveElevator\Typo3ImageCompression\Domain\Repository\FileRepository;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use TYPO3\CMS\Core\Core\{ApplicationContext, Environment};
use TYPO3\CMS\Core\Resource\{File, ResourceStorage};

use function count;

/**
 * BackupServiceTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(BackupService::class)]
#[FreezeTime('now')]
final class BackupServiceTest extends TestCase
{
    private BackupService $subject;
    private FileRepository&MockObject $fileRepositoryMock;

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
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            sys_get_temp_dir().'/index.php',
            'UNIX',
        );

        // GeneralUtility::mkdir_deep() defaults to permission mask 0 (no
        // access at all) when this is unset, which breaks every subsequent
        // directory creation attempt under the same parent for the rest of
        // the test process.
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['folderCreateMask'] = '0755';

        $this->fileRepositoryMock = $this->createMock(FileRepository::class);
        $this->subject = new BackupService($this->fileRepositoryMock);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $tmpFile) {
            if (file_exists($tmpFile)) {
                unlink($tmpFile);
            }
        }
        $this->tmpFiles = [];

        $this->removeBackupDirectory();
    }

    #[Test]
    public function backupReturnsNullWhenSourceFileDoesNotExist(): void
    {
        $fileMock = $this->createFileMock(3);

        self::assertNull($this->subject->backup($fileMock, sys_get_temp_dir().'/does-not-exist-'.bin2hex(random_bytes(8)).'.jpg'));
    }

    #[Test]
    public function backupCopiesFileIntoStorageScopedDirectoryAndReturnsRelativePath(): void
    {
        $sourcePath = $this->createTmpFile('original-bytes');
        $fileMock = $this->createFileMock(5);

        $relativePath = $this->subject->backup($fileMock, $sourcePath);

        self::assertNotNull($relativePath);
        self::assertStringStartsWith('5/', $relativePath);
        self::assertStringEndsWith('.jpg', $relativePath);
        self::assertSame('original-bytes', file_get_contents(sys_get_temp_dir().'/image_compression/backup/'.$relativePath));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidBackupPathProvider(): array
    {
        return [
            'parent traversal' => ['../../secret.txt'],
            'traversal behind a valid prefix' => ['1/../../../secret.txt'],
            'absolute path' => ['/etc/hosts'],
            'short hash' => ['1/abc.jpg'],
            'missing storage prefix' => [str_repeat('a', 64).'.jpg'],
            'uppercase hash' => ['1/'.str_repeat('A', 64).'.jpg'],
            'extra directory level' => ['1/2/'.str_repeat('a', 64).'.jpg'],
        ];
    }

    #[Test]
    #[DataProvider('invalidBackupPathProvider')]
    public function restoreRejectsAnInvalidBackupPathWithoutTouchingTheTarget(string $backupPath): void
    {
        $this->createSecretOutsideTheBackupDirectory();
        $targetPath = $this->createTmpFile('current-bytes');

        self::assertFalse($this->subject->restore($backupPath, $targetPath));
        self::assertSame('current-bytes', file_get_contents($targetPath));
    }

    #[Test]
    #[DataProvider('invalidBackupPathProvider')]
    public function backupExistsRejectsAnInvalidBackupPath(string $backupPath): void
    {
        $this->createSecretOutsideTheBackupDirectory();

        self::assertFalse($this->subject->backupExists($backupPath));
    }

    #[Test]
    public function backupExistsRejectsAPathWithATrailingNewlineEvenWhenSuchAFileExists(): void
    {
        $directory = sys_get_temp_dir().'/image_compression/backup/1';
        mkdir($directory, 0o777, true);
        $relativePath = '1/'.str_repeat('d', 64).".jpg\n";
        file_put_contents(sys_get_temp_dir().'/image_compression/backup/'.$relativePath, 'bytes');

        self::assertFalse($this->subject->backupExists($relativePath));
    }

    #[Test]
    public function restoreRejectsABackupThatIsASymlinkLeavingTheBackupDirectory(): void
    {
        $outside = $this->createTmpFile('outside-bytes');
        $directory = sys_get_temp_dir().'/image_compression/backup/5';
        mkdir($directory, 0o777, true);
        $relativePath = '5/'.str_repeat('b', 64).'.jpg';
        symlink($outside, sys_get_temp_dir().'/image_compression/backup/'.$relativePath);
        $targetPath = $this->createTmpFile('current-bytes');

        self::assertFalse($this->subject->restore($relativePath, $targetPath));
        self::assertSame('current-bytes', file_get_contents($targetPath));
    }

    #[Test]
    public function backupOfAFileWithAnUnusualExtensionStaysRestorable(): void
    {
        $sourcePath = $this->createTmpFile('original-bytes', '.jpg_large');
        $relativePath = $this->subject->backup($this->createFileMock(12), $sourcePath);
        self::assertNotNull($relativePath);
        $targetPath = $this->createTmpFile('compressed-bytes');

        self::assertTrue($this->subject->restore($relativePath, $targetPath));
        self::assertSame('original-bytes', file_get_contents($targetPath));
    }

    #[Test]
    public function restoreReturnsFalseWhenBackupFileIsMissing(): void
    {
        $targetPath = $this->createTmpFile('current-bytes');

        self::assertFalse($this->subject->restore('1/'.bin2hex(random_bytes(32)).'.jpg', $targetPath));
    }

    #[Test]
    public function restoreCopiesBackupContentOntoTargetPath(): void
    {
        $sourcePath = $this->createTmpFile('original-bytes');
        $fileMock = $this->createFileMock(7);
        $relativePath = $this->subject->backup($fileMock, $sourcePath);
        self::assertNotNull($relativePath);

        $targetPath = $this->createTmpFile('compressed-bytes');

        self::assertTrue($this->subject->restore($relativePath, $targetPath));
        self::assertSame('original-bytes', file_get_contents($targetPath));
    }

    #[Test]
    public function backupExistsReturnsFalseForAMissingBackup(): void
    {
        self::assertFalse($this->subject->backupExists('1/'.bin2hex(random_bytes(32)).'.jpg'));
    }

    #[Test]
    public function backupExistsReturnsTrueForAnIntactBackup(): void
    {
        $sourcePath = $this->createTmpFile('original-bytes');
        $fileMock = $this->createFileMock(8);
        $relativePath = $this->subject->backup($fileMock, $sourcePath);
        self::assertNotNull($relativePath);

        self::assertTrue($this->subject->backupExists($relativePath));
    }

    #[Test]
    public function restoreLeavesTheBackupFileInPlaceWhenTheTargetCannotBeWritten(): void
    {
        $sourcePath = $this->createTmpFile('original-bytes');
        $fileMock = $this->createFileMock(11);
        $relativePath = $this->subject->backup($fileMock, $sourcePath);
        self::assertNotNull($relativePath);

        // A directory as the target makes copy() fail without touching the backup.
        $unwritableTarget = sys_get_temp_dir().'/bs_'.bin2hex(random_bytes(8));
        mkdir($unwritableTarget);

        // copy() emits its own E_WARNING for the expected failure here;
        // let it through instead of suppressing it, but stop it from being
        // promoted to an exception so the return value can be asserted.
        set_error_handler(static fn (): bool => true, \E_WARNING);

        try {
            self::assertFalse($this->subject->restore($relativePath, $unwritableTarget));
            self::assertTrue($this->subject->backupExists($relativePath));
        } finally {
            restore_error_handler();
            rmdir($unwritableTarget);
        }
    }

    #[Test]
    public function pruneReturnsZeroWhenBackupDirectoryDoesNotExist(): void
    {
        self::assertSame(0, $this->subject->prune(30));
    }

    #[Test]
    public function pruneDeletesFilesOlderThanRetentionAndKeepsNewerOnes(): void
    {
        $sourcePath = $this->createTmpFile('original-bytes');
        $oldFileMock = $this->createFileMock(1);
        $newFileMock = $this->createFileMock(2);

        $oldRelativePath = $this->subject->backup($oldFileMock, $sourcePath);
        $newRelativePath = $this->subject->backup($newFileMock, $sourcePath);
        self::assertNotNull($oldRelativePath);
        self::assertNotNull($newRelativePath);

        $oldAbsolutePath = sys_get_temp_dir().'/image_compression/backup/'.$oldRelativePath;
        touch($oldAbsolutePath, time() - (31 * 86400));

        $deleted = $this->subject->prune(30);

        self::assertSame(1, $deleted);
        self::assertFileDoesNotExist($oldAbsolutePath);
        self::assertFileExists(sys_get_temp_dir().'/image_compression/backup/'.$newRelativePath);
    }

    #[Test]
    public function pruneClearsTheReferencesOfAllDeletedFilesInOneCall(): void
    {
        $relativePaths = [];
        foreach (['first-bytes', 'second-bytes'] as $uid => $contents) {
            $relativePath = $this->subject->backup($this->createFileMock($uid + 1), $this->createTmpFile($contents));
            self::assertNotNull($relativePath);
            touch(sys_get_temp_dir().'/image_compression/backup/'.$relativePath, time() - (31 * 86400));
            $relativePaths[] = $relativePath;
        }

        $this->fileRepositoryMock->expects(self::once())
            ->method('clearBackupPaths')
            ->with(self::callback(static function (array $paths) use ($relativePaths): bool {
                sort($paths);
                sort($relativePaths);

                return $paths === $relativePaths;
            }));

        $this->subject->prune(30);
    }

    #[Test]
    public function pruneClearsReferencesInBatchesOf500(): void
    {
        $directory = sys_get_temp_dir().'/image_compression/backup/1';
        mkdir($directory, 0o777, true);
        for ($i = 0; $i < 501; ++$i) {
            $path = $directory.'/'.hash('sha256', (string) $i).'.jpg';
            touch($path, time() - (31 * 86400));
        }

        $batchSizes = [];
        $this->fileRepositoryMock->method('clearBackupPaths')
            ->willReturnCallback(static function (array $paths) use (&$batchSizes): void {
                $batchSizes[] = count($paths);
            });

        self::assertSame(501, $this->subject->prune(30));
        self::assertSame([500, 1], $batchSizes);
    }

    #[Test]
    public function pruneWithoutDeletedFilesClearsNoReferences(): void
    {
        $relativePath = $this->subject->backup($this->createFileMock(1), $this->createTmpFile('recent-bytes'));
        self::assertNotNull($relativePath);

        $this->fileRepositoryMock->expects(self::never())->method('clearBackupPaths');

        self::assertSame(0, $this->subject->prune(30));
    }

    #[Test]
    public function pruneWithDryRunDoesNotDeleteFilesOrClearReferences(): void
    {
        $sourcePath = $this->createTmpFile('original-bytes');
        $fileMock = $this->createFileMock(9);
        $relativePath = $this->subject->backup($fileMock, $sourcePath);
        self::assertNotNull($relativePath);

        $absolutePath = sys_get_temp_dir().'/image_compression/backup/'.$relativePath;
        touch($absolutePath, time() - (31 * 86400));

        $this->fileRepositoryMock->expects(self::never())->method('clearBackupPaths');

        $deleted = $this->subject->prune(30, true);

        self::assertSame(1, $deleted);
        self::assertFileExists($absolutePath);
    }

    #[Test]
    public function dropBackupOfOtherContentClearsTheBackupOfDifferentContent(): void
    {
        $filePath = $this->createTmpFile('new upload');
        $this->fileRepositoryMock->method('findBackupPathByUid')->willReturn('1/backup.jpg');
        $this->fileRepositoryMock->method('findCompressHashByUid')->willReturn(hash('sha256', 'earlier compressed result'));

        $this->fileRepositoryMock->expects(self::once())->method('updateBackupPath')->with(5, '');

        self::assertTrue($this->subject->dropBackupOfOtherContent(5, $filePath));
    }

    #[Test]
    public function dropBackupOfOtherContentDeletesTheBackupFileNoOtherFileUses(): void
    {
        $relativePath = $this->subject->backup($this->createFileMock(1), $this->createTmpFile('earlier original'));
        self::assertNotNull($relativePath);
        $this->fileRepositoryMock->method('findBackupPathByUid')->willReturn($relativePath);
        $this->fileRepositoryMock->method('findCompressHashByUid')->willReturn(hash('sha256', 'earlier compressed result'));
        $this->fileRepositoryMock->method('isBackupPathUsedByAnotherFile')->with($relativePath, 5)->willReturn(false);

        self::assertTrue($this->subject->dropBackupOfOtherContent(5, $this->createTmpFile('new upload')));
        self::assertFileDoesNotExist(sys_get_temp_dir().'/image_compression/backup/'.$relativePath);
    }

    #[Test]
    public function dropBackupOfOtherContentKeepsABackupFileAnotherFileUses(): void
    {
        $relativePath = $this->subject->backup($this->createFileMock(1), $this->createTmpFile('shared original'));
        self::assertNotNull($relativePath);
        $this->fileRepositoryMock->method('findBackupPathByUid')->willReturn($relativePath);
        $this->fileRepositoryMock->method('findCompressHashByUid')->willReturn(hash('sha256', 'earlier compressed result'));
        $this->fileRepositoryMock->method('isBackupPathUsedByAnotherFile')->with($relativePath, 5)->willReturn(true);

        self::assertTrue($this->subject->dropBackupOfOtherContent(5, $this->createTmpFile('new upload')));
        self::assertFileExists(sys_get_temp_dir().'/image_compression/backup/'.$relativePath);
    }

    /**
     * @return iterable<string, array{?string, string, bool}>
     */
    public static function backupToKeepProvider(): iterable
    {
        yield 'no backup' => [null, hash('sha256', 'compressed result'), true];
        yield 'content is the compressed result' => ['1/backup.jpg', hash('sha256', 'compressed result'), true];
        yield 'no stored hash' => ['1/backup.jpg', '', true];
        yield 'file is missing' => ['1/backup.jpg', hash('sha256', 'other'), false];
    }

    #[Test]
    #[DataProvider('backupToKeepProvider')]
    public function dropBackupOfOtherContentKeepsTheBackup(?string $backupPath, string $compressHash, bool $fileExists): void
    {
        $filePath = $fileExists ? $this->createTmpFile('compressed result') : sys_get_temp_dir().'/missing-'.bin2hex(random_bytes(8)).'.jpg';
        $this->fileRepositoryMock->method('findBackupPathByUid')->willReturn($backupPath);
        $this->fileRepositoryMock->method('findCompressHashByUid')->willReturn($compressHash);

        $this->fileRepositoryMock->expects(self::never())->method('updateBackupPath');

        self::assertFalse($this->subject->dropBackupOfOtherContent(5, $filePath));
    }

    #[Test]
    public function dropBackupOfOtherContentKeepsTheBackupOfAnUnreadableFile(): void
    {
        $filePath = $this->createTmpFile('compressed result');
        chmod($filePath, 0o000);

        if (is_readable($filePath)) {
            self::markTestSkipped('Running as a user that reads any file.');
        }

        $this->fileRepositoryMock->method('findBackupPathByUid')->willReturn('1/backup.jpg');
        $this->fileRepositoryMock->method('findCompressHashByUid')->willReturn(hash('sha256', 'compressed result'));

        $this->fileRepositoryMock->expects(self::never())->method('updateBackupPath');

        self::assertFalse($this->subject->dropBackupOfOtherContent(5, $filePath));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function uploadProvider(): iterable
    {
        yield 'no stored hash' => ['', true];
        yield 'hash of earlier content' => [hash('sha256', 'earlier compressed result'), true];
        yield 'upload is the compressed result' => [hash('sha256', 'new upload'), false];
    }

    #[Test]
    #[DataProvider('uploadProvider')]
    public function dropBackupAfterUploadKeepsOnlyTheBackupOfTheUploadedContent(string $compressHash, bool $dropped): void
    {
        $this->fileRepositoryMock->method('findBackupPathByUid')->willReturn('1/backup.jpg');
        $this->fileRepositoryMock->method('findCompressHashByUid')->willReturn($compressHash);

        $this->fileRepositoryMock->expects($dropped ? self::once() : self::never())->method('updateBackupPath')->with(5, '');

        $this->subject->dropBackupAfterUpload($this->createUploadedFile('Local', $this->createTmpFile('new upload')));
    }

    #[Test]
    public function dropBackupAfterUploadLeavesANonLocalStorageAlone(): void
    {
        $this->fileRepositoryMock->expects(self::never())->method('findBackupPathByUid');
        $this->fileRepositoryMock->expects(self::never())->method('updateBackupPath');

        $this->subject->dropBackupAfterUpload($this->createUploadedFile('AwsS3', '/does/not/matter.jpg'));
    }

    private function createUploadedFile(string $driverType, string $localPath): File
    {
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getDriverType')->willReturn($driverType);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getUid')->willReturn(5);
        $fileMock->method('getStorage')->willReturn($storageMock);
        $fileMock->method('getForLocalProcessing')->with(false)->willReturn($localPath);

        return $fileMock;
    }

    private function createSecretOutsideTheBackupDirectory(): void
    {
        // The traversal only resolves when the directories it walks through exist.
        mkdir(sys_get_temp_dir().'/image_compression/backup/1', 0o777, true);
        $secret = sys_get_temp_dir().'/secret.txt';
        file_put_contents($secret, 'secret-bytes');
        $this->tmpFiles[] = $secret;
    }

    private function createFileMock(int $storageUid): File
    {
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getUid')->willReturn($storageUid);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getStorage')->willReturn($storageMock);

        return $fileMock;
    }

    private function createTmpFile(string $content, string $extension = '.jpg'): string
    {
        $tmpFile = sys_get_temp_dir().'/bs_'.bin2hex(random_bytes(8)).$extension;
        file_put_contents($tmpFile, $content);
        $this->tmpFiles[] = $tmpFile;

        return $tmpFile;
    }

    private function removeBackupDirectory(): void
    {
        $backupDir = sys_get_temp_dir().'/image_compression';

        if (!is_dir($backupDir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($backupDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var SplFileInfo $fileInfo */
        foreach ($iterator as $fileInfo) {
            $fileInfo->isDir() ? rmdir($fileInfo->getPathname()) : unlink($fileInfo->getPathname());
        }

        rmdir($backupDir);
    }
}
