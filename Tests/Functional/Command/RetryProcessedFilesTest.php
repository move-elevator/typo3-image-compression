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
use TYPO3\CMS\Core\Resource\{File, FileInterface, ResourceFactory};
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * RetryProcessedFilesTest.
 *
 * Covers the chain from the command through the repository queries to the
 * recorded state. The provider is a stand-in, the real providers have their
 * own unit tests.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(CompressImageCommand::class)]
#[CoversClass(FileProcessedRepository::class)]
final class RetryProcessedFilesTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['typo3/cms-reports', 'move-elevator/typo3-image-compression'];

    #[Test]
    public function retryErrorsWithIncludeProcessedCompressesAFailedProcessedFileAndClearsTheError(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/ProcessedFiles.csv');
        $processedRepository = $this->get(FileProcessedRepository::class);

        // Mirrors what every provider does with a processed file: it resolves
        // the storage first and records the outcome on the row afterwards.
        $compressor = new class($processedRepository) implements CompressorInterface {
            public function __construct(private readonly FileProcessedRepository $repository) {}

            public function supports(string $mimeType): bool
            {
                return true;
            }

            public function compress(File|FileInterface $file): CompressionOutcome
            {
                return CompressionOutcome::Skipped;
            }

            public function compressProcessedFiles(array $files): void
            {
                foreach ($files as $file) {
                    0 === $this->repository->findStorageId((int) $file['uid'])
                        ? $this->repository->updateCompressState((int) $file['uid'], 0, 'file storage not found')
                        : $this->repository->updateCompressState((int) $file['uid']);
                }
            }

            public function getProviderIdentifier(): string
            {
                return 'test';
            }
        };
        $commandTester = new CommandTester(new CompressImageCommand(
            $this->get(FileStorageRepository::class),
            $this->get(FileRepository::class),
            $processedRepository,
            $this->get(ResourceFactory::class),
            $compressor,
            $this->get(ExtensionConfiguration::class),
        ));

        $commandTester->execute(['--include-processed' => true, '--retry-errors' => true]);

        $row = $this->getConnectionPool()->getConnectionForTable('sys_file_processedfile')
            ->fetchAssociative('SELECT compressed, compress_error FROM sys_file_processedfile WHERE uid = 2');
        self::assertNotFalse($row);
        self::assertSame(1, (int) $row['compressed']);
        self::assertSame('', (string) $row['compress_error']);
    }
}
