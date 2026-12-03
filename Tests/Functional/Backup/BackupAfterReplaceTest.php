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

use MoveElevator\Typo3ImageCompression\Backup\RestoreService;
use MoveElevator\Typo3ImageCompression\Domain\Repository\FileRepository;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\{CommandUtility, GeneralUtility};
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

use function constant;

/**
 * BackupAfterReplaceTest.
 *
 * Runs the real flow with the local-tools provider (jpegoptim): a file is
 * added, another image is uploaded over it with the conflict mode "replace",
 * and the backup must hold the new upload, not the image it replaced.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(RestoreService::class)]
final class BackupAfterReplaceTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['typo3/cms-reports', 'move-elevator/typo3-image-compression'];

    protected function setUp(): void
    {
        parent::setUp();

        if (false === CommandUtility::getCommand('jpegoptim')) {
            self::markTestSkipped('jpegoptim is not installed.');
        }

        $this->get(ExtensionConfiguration::class)->set('typo3_image_compression', [
            'provider' => 'local-tools',
            'enableBackup' => true,
            'mimeTypes' => 'image/jpeg',
        ]);
    }

    #[Test]
    public function aNewUploadOverACompressedFileGetsItsOwnBackupAndRestoreReturnsIt(): void
    {
        GeneralUtility::mkdir_deep(Environment::getPublicPath().'/fileadmin/test/');
        $storage = $this->get(StorageRepository::class)->getStorageObject(
            $this->get(StorageRepository::class)->createLocalStorage('Test storage', 'fileadmin/test/', 'relative'),
        );
        // addFile() moves the source file away, so the hashes are taken first.
        $first = $this->createNoisyJpeg(1);
        $second = $this->createNoisyJpeg(2);
        $firstHash = hash_file('sha256', $first);
        $secondHash = hash_file('sha256', $second);

        $file = $storage->addFile($first, $storage->getRootLevelFolder(), 'photo.jpg', $this->replaceMode());
        $backupOfFirst = $this->get(FileRepository::class)->findBackupPathByUid((int) $file->getUid());
        self::assertNotNull($backupOfFirst, 'The compression of the first upload should have made a backup.');
        self::assertSame($firstHash, hash_file('sha256', $this->backupFile($backupOfFirst)));

        $file = $storage->addFile($second, $storage->getRootLevelFolder(), 'photo.jpg', $this->replaceMode());
        $backupOfSecond = $this->get(FileRepository::class)->findBackupPathByUid((int) $file->getUid());

        self::assertNotNull($backupOfSecond);
        self::assertNotSame($backupOfFirst, $backupOfSecond);
        self::assertSame($secondHash, hash_file('sha256', $this->backupFile($backupOfSecond)));

        self::assertTrue($this->get(RestoreService::class)->restoreByUid((int) $file->getUid()));
        self::assertSame($secondHash, hash_file('sha256', Environment::getPublicPath().'/fileadmin/test/photo.jpg'));
    }

    /**
     * The conflict mode lives in another namespace per TYPO3 version: a string constant in 12.4, an enum from 13.
     */
    private function replaceMode(): mixed
    {
        $enum = 'TYPO3\\CMS\\Core\\Resource\\Enum\\DuplicationBehavior';

        return enum_exists($enum) ? constant($enum.'::REPLACE') : 'replace';
    }

    private function backupFile(string $backupPath): string
    {
        return Environment::getVarPath().'/image_compression/backup/'.$backupPath;
    }

    private function createNoisyJpeg(int $seed): string
    {
        $path = sys_get_temp_dir().'/bar_'.$seed.'_'.bin2hex(random_bytes(6)).'.jpg';
        $image = imagecreatetruecolor(160, 160);
        mt_srand($seed);

        for ($x = 0; $x < 160; ++$x) {
            for ($y = 0; $y < 160; ++$y) {
                imagesetpixel($image, $x, $y, (int) imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
            }
        }

        imagejpeg($image, $path, 100);
        imagedestroy($image);

        return $path;
    }
}
