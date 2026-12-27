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

use MoveElevator\Typo3ImageCompression\Compression\{CompressionOutcome, LocalBasicCompressor, ToolDetection};
use MoveElevator\Typo3ImageCompression\Tests\Functional\Support\FileFixtureTrait;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use Random\Engine\Mt19937;
use Random\Randomizer;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * LocalBasicRealBinaryTest.
 *
 * Runs the real ImageMagick or GraphicsMagick binary, so it is skipped where neither is installed.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(LocalBasicCompressor::class)]
final class LocalBasicRealBinaryTest extends FunctionalTestCase
{
    use FileFixtureTrait;

    protected array $testExtensionsToLoad = ['typo3/cms-reports', 'move-elevator/typo3-image-compression'];

    protected function setUp(): void
    {
        parent::setUp();

        $toolDetection = $this->get(ToolDetection::class);

        if (null !== $toolDetection->getToolPath('imagemagick')) {
            $GLOBALS['TYPO3_CONF_VARS']['GFX']['processor'] = 'ImageMagick';
        } elseif (null !== $toolDetection->getToolPath('graphicsmagick')) {
            $GLOBALS['TYPO3_CONF_VARS']['GFX']['processor'] = 'GraphicsMagick';
        } else {
            self::markTestSkipped('Neither ImageMagick nor GraphicsMagick is installed.');
        }
    }

    #[Test]
    public function aJpegIsCompressedInPlace(): void
    {
        $storageUid = $this->createLocalTestStorage();
        $path = Environment::getPublicPath().'/fileadmin/test/photo.jpg';
        $image = imagecreatetruecolor(160, 160);

        // Noise at quality 100 leaves a lot to save when re-encoded at the configured quality.
        $randomizer = new Randomizer(new Mt19937(1));
        for ($x = 0; $x < 160; ++$x) {
            for ($y = 0; $y < 160; ++$y) {
                imagesetpixel($image, $x, $y, (int) imagecolorallocate($image, $randomizer->getInt(0, 255), $randomizer->getInt(0, 255), $randomizer->getInt(0, 255)));
            }
        }
        imagejpeg($image, $path, 100);
        $sizeBefore = (int) filesize($path);

        $fileUid = $this->importSysFileRow($storageUid, '/photo.jpg', 'photo.jpg');
        $this->getConnectionPool()->getConnectionForTable('sys_file')->update(
            'sys_file',
            ['size' => $sizeBefore, 'sha1' => sha1_file($path)],
            ['uid' => $fileUid],
        );
        $file = $this->get(ResourceFactory::class)->getFileObject($fileUid);

        $outcome = GeneralUtility::makeInstance(LocalBasicCompressor::class)->compress($file);

        clearstatcache();
        self::assertSame(CompressionOutcome::Compressed, $outcome);
        self::assertLessThan($sizeBefore, (int) filesize($path));
        self::assertSame('image/jpeg', mime_content_type($path));
    }
}
