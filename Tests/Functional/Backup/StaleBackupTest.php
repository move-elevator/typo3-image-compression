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

namespace MoveElevator\Typo3ImageCompression\Tests\Functional\Backup;

use MoveElevator\Typo3ImageCompression\Backup\{BackupService, RestoreService};
use MoveElevator\Typo3ImageCompression\Domain\Repository\FileRepository;
use MoveElevator\Typo3ImageCompression\Tests\Functional\Support\FileFixtureTrait;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * StaleBackupTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(RestoreService::class)]
#[CoversClass(BackupService::class)]
final class StaleBackupTest extends FunctionalTestCase
{
    use FileFixtureTrait;

    protected array $testExtensionsToLoad = ['typo3/cms-reports', 'move-elevator/typo3-image-compression'];

    #[Test]
    public function aBackupOfEarlierContentIsNotRestoredOverANewUpload(): void
    {
        $storageUid = $this->createLocalTestStorage();
        $backupPath = $storageUid.'/'.str_repeat('a', 64).'.jpg';
        $this->writeBackupFile($backupPath, 'first original');
        // The compression of the first upload stored the hash of its result, then an already optimised image was uploaded.
        $this->writeRealFile('photo.jpg', 'second upload');
        $fileUid = $this->importSysFileRow($storageUid, '/photo.jpg', 'photo.jpg', $backupPath);
        $this->getConnectionPool()->getConnectionForTable('sys_file')
            ->update('sys_file', ['compress_hash' => hash('sha256', 'first compressed')], ['uid' => $fileUid]);

        self::assertFalse($this->get(RestoreService::class)->restoreByUid($fileUid));
        self::assertSame('second upload', file_get_contents(Environment::getPublicPath().'/fileadmin/test/photo.jpg'));
        self::assertNull($this->get(FileRepository::class)->findBackupPathByUid($fileUid));
    }

    #[Test]
    public function theBackupOfTheCurrentContentIsRestored(): void
    {
        $storageUid = $this->createLocalTestStorage();
        $backupPath = $storageUid.'/'.str_repeat('b', 64).'.jpg';
        $this->writeBackupFile($backupPath, 'original');
        $this->writeRealFile('photo.jpg', 'compressed');
        $fileUid = $this->importSysFileRow($storageUid, '/photo.jpg', 'photo.jpg', $backupPath);
        $this->getConnectionPool()->getConnectionForTable('sys_file')
            ->update('sys_file', ['compress_hash' => hash('sha256', 'compressed')], ['uid' => $fileUid]);

        self::assertTrue($this->get(RestoreService::class)->restoreByUid($fileUid));
        self::assertSame('original', file_get_contents(Environment::getPublicPath().'/fileadmin/test/photo.jpg'));
    }
}
