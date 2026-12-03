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
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\{File, FileInterface, ResourceFactory, StorageRepository};
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

use function count;
use function dirname;

/**
 * IncludeProcessedOrderTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(CompressImageCommand::class)]
#[CoversClass(FileProcessedRepository::class)]
final class IncludeProcessedOrderTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['typo3/cms-reports', 'move-elevator/typo3-image-compression'];

    #[Test]
    public function includeProcessedCompressesNoProcessedFileWhileItsOriginalIsStillPending(): void
    {
        $storageUid = $this->createLocalTestStorage();
        $originalUid = $this->importSysFileRow($storageUid, '/photo.jpg', 'photo.jpg');
        $this->importProcessedFileRow($storageUid, $originalUid, '/_processed_/csm_photo.jpg');
        $calls = ['original' => 0, 'processed' => 0];
        $fileRepository = $this->get(FileRepository::class);

        $compressor = new class($fileRepository, $calls) implements CompressorInterface {
            /**
             * @param array{original: int, processed: int} $calls
             */
            public function __construct(private readonly FileRepository $fileRepository, private array &$calls) {}

            public function supports(string $mimeType): bool
            {
                return true;
            }

            public function compress(File|FileInterface $file): CompressionOutcome
            {
                ++$this->calls['original'];
                $this->fileRepository->updateCompressionStatus($file->getUid(), true, '', 'test');

                return CompressionOutcome::Compressed;
            }

            public function compressProcessedFiles(array $files): void
            {
                $this->calls['processed'] += count($files);
            }

            public function getProviderIdentifier(): string
            {
                return 'test';
            }
        };
        $commandTester = new CommandTester(new CompressImageCommand(
            $this->get(FileStorageRepository::class),
            $fileRepository,
            $this->get(FileProcessedRepository::class),
            $this->get(ResourceFactory::class),
            $compressor,
            $this->get(ExtensionConfiguration::class),
        ));

        $commandTester->execute(['--include-processed' => true]);

        self::assertSame(['original' => 1, 'processed' => 0], $calls);
    }

    #[Test]
    public function dryRunDoesNotCountProcessedFilesThatTheRunDeletesWithTheirOriginal(): void
    {
        $storageUid = $this->createLocalTestStorage();
        GeneralUtility::writeFile(Environment::getPublicPath().'/fileadmin/test/photo.jpg', 'not-a-real-jpeg-but-nonempty-bytes');
        $originalUid = $this->importSysFileRow($storageUid, '/photo.jpg', 'photo.jpg');
        $this->importProcessedFileRow($storageUid, $originalUid, '/_processed_/csm_photo.jpg');
        $commandTester = new CommandTester($this->get(CompressImageCommand::class));

        $commandTester->execute(['--include-processed' => true, '--dry-run' => true]);

        self::assertStringContainsString('1 files', $commandTester->getDisplay());
    }

    private function createLocalTestStorage(): int
    {
        GeneralUtility::mkdir_deep(Environment::getPublicPath().'/fileadmin/test/');

        return $this->get(StorageRepository::class)->createLocalStorage('Test storage', 'fileadmin/test/', 'relative');
    }

    private function importSysFileRow(int $storageUid, string $identifier, string $name): int
    {
        $connection = $this->getConnectionPool()->getConnectionForTable('sys_file');
        $connection->insert('sys_file', [
            'pid' => 0,
            'storage' => $storageUid,
            'identifier' => $identifier,
            'identifier_hash' => sha1($identifier),
            'folder_hash' => sha1(dirname($identifier)),
            'name' => $name,
            'mime_type' => 'image/jpeg',
            'sha1' => sha1($identifier),
            'missing' => 0,
            'compressed' => 0,
        ]);

        return (int) $connection->lastInsertId('sys_file');
    }

    private function importProcessedFileRow(int $storageUid, int $originalUid, string $identifier): void
    {
        $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')->insert('sys_file_processedfile', [
            'storage' => $storageUid,
            'original' => $originalUid,
            'identifier' => $identifier,
            'name' => basename($identifier),
            'task_type' => 'Image.CropScaleMask',
            'configuration' => serialize(['width' => 100]),
            'configurationsha1' => sha1(serialize(['width' => 100])),
            'compressed' => 0,
        ]);
    }
}
