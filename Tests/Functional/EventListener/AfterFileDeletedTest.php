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

namespace MoveElevator\Typo3ImageCompression\Tests\Functional\EventListener;

use MoveElevator\Typo3ImageCompression\EventListener\AfterFileDeleted;
use MoveElevator\Typo3ImageCompression\Tests\Functional\Support\FileFixtureTrait;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * AfterFileDeletedTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(AfterFileDeleted::class)]
final class AfterFileDeletedTest extends FunctionalTestCase
{
    use FileFixtureTrait;

    protected array $testExtensionsToLoad = ['typo3/cms-reports', 'move-elevator/typo3-image-compression'];

    #[Test]
    public function deletingAFileRemovesItsBackup(): void
    {
        $storageUid = $this->createLocalTestStorage();
        $backupPath = $storageUid.'/'.str_repeat('a', 64).'.jpg';
        $this->writeBackupFile($backupPath, 'original');
        $this->writeRealFile('image.jpg', 'compressed');
        $fileUid = $this->importSysFileRow($storageUid, '/image.jpg', 'image.jpg', $backupPath);

        $this->deleteFile($fileUid);

        self::assertFileDoesNotExist($this->absoluteBackupPath($backupPath));
    }

    #[Test]
    public function aBackupSharedWithAnotherFileIsKept(): void
    {
        $storageUid = $this->createLocalTestStorage();
        $backupPath = $storageUid.'/'.str_repeat('b', 64).'.jpg';
        $this->writeBackupFile($backupPath, 'original');
        $this->writeRealFile('first.jpg', 'compressed');
        $this->writeRealFile('second.jpg', 'compressed');
        $firstUid = $this->importSysFileRow($storageUid, '/first.jpg', 'first.jpg', $backupPath);
        $this->importSysFileRow($storageUid, '/second.jpg', 'second.jpg', $backupPath);

        $this->deleteFile($firstUid);

        self::assertFileExists($this->absoluteBackupPath($backupPath));
    }

    #[Test]
    public function movingAFileToARecyclerFolderRemovesItsBackup(): void
    {
        $storageUid = $this->createLocalTestStorage();
        GeneralUtility::mkdir_deep(Environment::getPublicPath().'/fileadmin/test/_recycler_/');
        $backupPath = $storageUid.'/'.str_repeat('c', 64).'.jpg';
        $this->writeBackupFile($backupPath, 'original');
        $this->writeRealFile('recycled.jpg', 'compressed');
        $fileUid = $this->importSysFileRow($storageUid, '/recycled.jpg', 'recycled.jpg', $backupPath);

        $this->deleteFile($fileUid);

        self::assertFileExists(Environment::getPublicPath().'/fileadmin/test/_recycler_/recycled.jpg');
        self::assertFileDoesNotExist($this->absoluteBackupPath($backupPath));
    }

    private function deleteFile(int $fileUid): void
    {
        $file = $this->get(ResourceFactory::class)->getFileObject($fileUid);
        $file->getStorage()->setEvaluatePermissions(false);
        $file->delete();
    }

    private function absoluteBackupPath(string $backupPath): string
    {
        return Environment::getVarPath().'/image_compression/backup/'.$backupPath;
    }
}
