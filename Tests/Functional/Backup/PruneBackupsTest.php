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

use MoveElevator\Typo3ImageCompression\Backup\BackupService;
use MoveElevator\Typo3ImageCompression\Domain\Repository\FileRepository;
use MoveElevator\Typo3ImageCompression\Tests\Functional\Support\FileFixtureTrait;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * PruneBackupsTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(BackupService::class)]
#[CoversClass(FileRepository::class)]
final class PruneBackupsTest extends FunctionalTestCase
{
    use FileFixtureTrait;

    protected array $testExtensionsToLoad = ['typo3/cms-reports', 'move-elevator/typo3-image-compression'];

    #[Test]
    public function pruningSeveralBackupsClearsAllTheirReferences(): void
    {
        $storageUid = $this->createLocalTestStorage();
        $fileUids = [];

        foreach (['a', 'b', 'c'] as $index => $hashChar) {
            $backupPath = $storageUid.'/'.str_repeat($hashChar, 64).'.jpg';
            $this->writeBackupFile($backupPath, 'original-'.$hashChar);
            touch(Environment::getVarPath().'/image_compression/backup/'.$backupPath, time() - (31 * 86400));
            $fileUids[] = $this->importSysFileRow($storageUid, '/image-'.$index.'.jpg', 'image-'.$index.'.jpg', $backupPath);
        }

        $recentBackupPath = $storageUid.'/'.str_repeat('d', 64).'.jpg';
        $this->writeBackupFile($recentBackupPath, 'original-d');
        $recentFileUid = $this->importSysFileRow($storageUid, '/image-recent.jpg', 'image-recent.jpg', $recentBackupPath);

        self::assertSame(3, $this->get(BackupService::class)->prune(30));

        $fileRepository = $this->get(FileRepository::class);
        foreach ($fileUids as $fileUid) {
            self::assertNull($fileRepository->findBackupPathByUid($fileUid));
        }
        self::assertSame($recentBackupPath, $fileRepository->findBackupPathByUid($recentFileUid));
    }
}
