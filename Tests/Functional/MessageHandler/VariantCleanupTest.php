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

namespace MoveElevator\Typo3ImageCompression\Tests\Functional\MessageHandler;

use MoveElevator\Typo3ImageCompression\Compression\{CompressionOutcome, CompressorInterface};
use MoveElevator\Typo3ImageCompression\Message\CompressImageMessage;
use MoveElevator\Typo3ImageCompression\MessageHandler\CompressImageMessageHandler;
use MoveElevator\Typo3ImageCompression\Resource\FileResolver;
use MoveElevator\Typo3ImageCompression\Tests\Functional\Support\{FileFixtureTrait, PageCacheTrait};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use TYPO3\CMS\Core\Cache\Backend\Typo3DatabaseBackend;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\{File, FileInterface, ProcessedFileRepository};
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * VariantCleanupTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(CompressImageMessageHandler::class)]
final class VariantCleanupTest extends FunctionalTestCase
{
    use FileFixtureTrait;
    use PageCacheTrait;

    private const VARIANT_PATH = '/fileadmin/test/_processed_/csm_photo.jpg';

    protected array $testExtensionsToLoad = ['typo3/cms-reports', 'move-elevator/typo3-image-compression'];

    // The testing framework puts the page cache on a NullBackend, where a flush could not be observed.
    protected array $configurationToUseInTestInstance = [
        'SYS' => ['caching' => ['cacheConfigurations' => ['pages' => ['backend' => Typo3DatabaseBackend::class]]]],
    ];

    #[Test]
    public function compressingAFileWithVariantsDeletesThemAndFlushesThePageCache(): void
    {
        $message = $this->createFileWithVariant();

        $this->handle($message, CompressionOutcome::Compressed);

        self::assertFileDoesNotExist(Environment::getPublicPath().self::VARIANT_PATH);
        self::assertFalse($this->isPageCached());
    }

    #[Test]
    public function compressingAFileWithoutVariantsKeepsThePageCache(): void
    {
        $storageUid = $this->createLocalTestStorage();
        $this->writeRealFile('photo.jpg', 'jpeg-bytes');
        $message = new CompressImageMessage($this->importSysFileRow($storageUid, '/photo.jpg', 'photo.jpg'), $storageUid);
        $this->cachePage();

        $this->handle($message, CompressionOutcome::Compressed);

        self::assertTrue($this->isPageCached());
    }

    #[Test]
    public function aFileThatWasNotReplacedKeepsItsVariantsAndThePageCache(): void
    {
        $message = $this->createFileWithVariant();

        $this->handle($message, CompressionOutcome::Skipped);

        self::assertFileExists(Environment::getPublicPath().self::VARIANT_PATH);
        self::assertTrue($this->isPageCached());
    }

    #[Test]
    public function compressingAFileWhoseVariantsUseTheOriginalKeepsThePageCache(): void
    {
        $storageUid = $this->createLocalTestStorage();
        $this->writeRealFile('photo.jpg', 'jpeg-bytes');
        $fileUid = $this->importSysFileRow($storageUid, '/photo.jpg', 'photo.jpg');
        $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')->insert('sys_file_processedfile', [
            'storage' => $storageUid,
            'original' => $fileUid,
            'identifier' => '',
            'name' => '',
            'task_type' => 'Image.CropScaleMask',
            'configuration' => serialize(['width' => '100']),
            'checksum' => 'abcdef1234',
        ]);
        $this->cachePage();

        $this->handle(new CompressImageMessage($fileUid, $storageUid), CompressionOutcome::Compressed);

        self::assertTrue($this->isPageCached());
    }

    private function createFileWithVariant(): CompressImageMessage
    {
        $storageUid = $this->createLocalTestStorage();
        $this->writeRealFile('photo.jpg', 'jpeg-bytes');
        GeneralUtility::mkdir_deep(Environment::getPublicPath().'/fileadmin/test/_processed_/');
        $this->writeRealFile('_processed_/csm_photo.jpg', 'variant-bytes');
        $fileUid = $this->importSysFileRow($storageUid, '/photo.jpg', 'photo.jpg');
        $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')->insert('sys_file_processedfile', [
            'storage' => $storageUid,
            'original' => $fileUid,
            'identifier' => '/_processed_/csm_photo.jpg',
            'name' => 'csm_photo.jpg',
            'task_type' => 'Image.CropScaleMask',
            'configuration' => serialize(['width' => '100']),
            'checksum' => 'abcdef1234',
        ]);
        $this->cachePage();

        return new CompressImageMessage($fileUid, $storageUid);
    }

    private function handle(CompressImageMessage $message, CompressionOutcome $outcome): void
    {
        $compressor = new class($outcome) implements CompressorInterface {
            public function __construct(private readonly CompressionOutcome $outcome) {}

            public function supports(string $mimeType): bool
            {
                return true;
            }

            public function compress(File|FileInterface $file): CompressionOutcome
            {
                return $this->outcome;
            }

            public function compressProcessedFiles(array $files): void {}

            public function getProviderIdentifier(): string
            {
                return 'test';
            }
        };

        (new CompressImageMessageHandler(
            $this->get(FileResolver::class),
            $compressor,
            $this->get(ProcessedFileRepository::class),
            $this->get(CacheManager::class),
        ))($message);
    }
}
