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

namespace MoveElevator\Typo3ImageCompression\Tests\Functional\Command;

use MoveElevator\Typo3ImageCompression\Command\CompressImageCommand;
use MoveElevator\Typo3ImageCompression\Compression\{CompressionOutcome, CompressorInterface};
use MoveElevator\Typo3ImageCompression\Configuration\ExtensionConfiguration;
use MoveElevator\Typo3ImageCompression\Domain\Repository\{FileProcessedRepository, FileRepository, FileStorageRepository};
use MoveElevator\Typo3ImageCompression\Tests\Functional\Support\FileFixtureTrait;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Cache\Backend\Typo3DatabaseBackend;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Resource\{File, FileInterface, ResourceFactory};
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * PageCacheFlushTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(CompressImageCommand::class)]
final class PageCacheFlushTest extends FunctionalTestCase
{
    use FileFixtureTrait;

    protected array $testExtensionsToLoad = ['typo3/cms-reports', 'move-elevator/typo3-image-compression'];

    // The testing framework puts the page cache on a NullBackend, where a flush could not be observed.
    protected array $configurationToUseInTestInstance = [
        'SYS' => ['caching' => ['cacheConfigurations' => ['pages' => ['backend' => Typo3DatabaseBackend::class]]]],
    ];

    #[Test]
    public function compressingAnOriginalFlushesThePageCache(): void
    {
        $this->importSysFileRow($this->createLocalTestStorage(), '/image.jpg', 'image.jpg');
        $this->cachePage();

        $this->createCommandTester()->execute([]);

        self::assertFalse($this->isPageCached());
    }

    #[Test]
    public function noCacheFlushKeepsThePageCache(): void
    {
        $this->importSysFileRow($this->createLocalTestStorage(), '/image.jpg', 'image.jpg');
        $this->cachePage();

        $commandTester = $this->createCommandTester();
        $commandTester->execute(['--no-cache-flush' => true]);

        self::assertTrue($this->isPageCached());
        self::assertStringContainsString('Page cache not flushed', $commandTester->getDisplay());
    }

    #[Test]
    public function compressingOnlyProcessedFilesKeepsThePageCache(): void
    {
        $storageUid = $this->createLocalTestStorage();
        $originalUid = $this->importSysFileRow($storageUid, '/image.jpg', 'image.jpg');
        $this->getConnectionPool()->getConnectionForTable('sys_file')->update('sys_file', ['compressed' => 1], ['uid' => $originalUid]);
        $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')->insert('sys_file_processedfile', [
            'storage' => $storageUid, 'original' => $originalUid, 'identifier' => '/_processed_/image.jpg', 'name' => 'image.jpg', 'compressed' => 0,
        ]);
        $this->cachePage();

        $this->createCommandTester()->execute(['--include-processed' => true]);

        self::assertTrue($this->isPageCached());
        self::assertSame(1, (int) $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')
            ->fetchOne('SELECT compressed FROM sys_file_processedfile'));
    }

    private function cachePage(): void
    {
        $this->get(CacheManager::class)->getCache('pages')->set('page_1', 'rendered page');
    }

    private function isPageCached(): bool
    {
        return $this->get(CacheManager::class)->getCache('pages')->has('page_1');
    }

    private function createCommandTester(): CommandTester
    {
        $fileProcessedRepository = $this->get(FileProcessedRepository::class);
        $compressor = new class($fileProcessedRepository) implements CompressorInterface {
            public function __construct(private readonly FileProcessedRepository $fileProcessedRepository) {}

            public function supports(string $mimeType): bool
            {
                return true;
            }

            public function compress(File|FileInterface $file): CompressionOutcome
            {
                return CompressionOutcome::Compressed;
            }

            public function compressProcessedFiles(array $files): void
            {
                foreach ($files as $file) {
                    $this->fileProcessedRepository->updateCompressState((int) $file['uid']);
                }
            }

            public function getProviderIdentifier(): string
            {
                return 'test';
            }
        };

        return new CommandTester(new CompressImageCommand(
            $this->get(FileStorageRepository::class),
            $this->get(FileRepository::class),
            $fileProcessedRepository,
            $this->get(ResourceFactory::class),
            $compressor,
            $this->get(ExtensionConfiguration::class),
        ));
    }
}
