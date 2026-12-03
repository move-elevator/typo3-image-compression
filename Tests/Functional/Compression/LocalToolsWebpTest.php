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

namespace MoveElevator\Typo3ImageCompression\Tests\Functional\Compression;

use MoveElevator\Typo3ImageCompression\Compression\{CompressionOutcome, LocalToolsCompressor, WebpEncoding};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\{ResourceFactory, StorageRepository};
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

use function dirname;

/**
 * LocalToolsWebpTest.
 *
 * Runs the real cwebp binary, so it needs `webp` installed like the rest of
 * the local-tools setup.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(LocalToolsCompressor::class)]
final class LocalToolsWebpTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['typo3/cms-reports', 'move-elevator/typo3-image-compression'];

    protected function setUp(): void
    {
        parent::setUp();

        if (!is_executable('/usr/bin/cwebp')) {
            self::markTestSkipped('cwebp is not installed.');
        }
    }

    #[Test]
    public function aLosslessWebpIsStillLosslessAfterTheRun(): void
    {
        $path = $this->createWebp(\IMG_WEBP_LOSSLESS);

        $outcome = $this->compress('lossless.webp');

        self::assertContains($outcome, [CompressionOutcome::Compressed, CompressionOutcome::Skipped]);
        self::assertSame(WebpEncoding::Lossless, WebpEncoding::fromFile($path));
    }

    #[Test]
    public function aLossyWebpIsLeftUntouched(): void
    {
        $path = $this->createWebp(80);
        $before = (string) file_get_contents($path);

        self::assertSame(CompressionOutcome::Skipped, $this->compress('lossy.webp'));
        self::assertSame($before, file_get_contents($path));
    }

    private function createWebp(int $quality): string
    {
        $name = \IMG_WEBP_LOSSLESS === $quality ? 'lossless.webp' : 'lossy.webp';
        $directory = Environment::getPublicPath().'/fileadmin/test/';
        GeneralUtility::mkdir_deep($directory);
        $image = imagecreatetruecolor(160, 160);

        // Noise is large when stored losslessly and much smaller lossy, like a photo,
        // so a lossy re-encode would pass the minimum saving and replace the file.
        mt_srand(1);
        for ($x = 0; $x < 160; ++$x) {
            for ($y = 0; $y < 160; ++$y) {
                imagesetpixel($image, $x, $y, (int) imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
            }
        }

        imagewebp($image, $directory.$name, $quality);
        imagedestroy($image);

        return $directory.$name;
    }

    private function compress(string $name): CompressionOutcome
    {
        $storageUid = $this->get(StorageRepository::class)->createLocalStorage('Test storage', 'fileadmin/test/', 'relative');
        $identifier = '/'.$name;
        $connection = $this->getConnectionPool()->getConnectionForTable('sys_file');
        $connection->insert('sys_file', [
            'pid' => 0,
            'storage' => $storageUid,
            'identifier' => $identifier,
            'identifier_hash' => sha1($identifier),
            'folder_hash' => sha1(dirname($identifier)),
            'name' => $name,
            'mime_type' => 'image/webp',
            'sha1' => sha1_file(Environment::getPublicPath().'/fileadmin/test/'.$name),
            'size' => (int) filesize(Environment::getPublicPath().'/fileadmin/test/'.$name),
            'missing' => 0,
            'compressed' => 0,
        ]);
        $file = $this->get(ResourceFactory::class)->getFileObject((int) $connection->lastInsertId('sys_file'));

        return GeneralUtility::makeInstance(LocalToolsCompressor::class)->compress($file);
    }
}
