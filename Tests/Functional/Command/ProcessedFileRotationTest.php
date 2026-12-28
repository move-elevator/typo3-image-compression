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

use ArrayObject;
use MoveElevator\Typo3ImageCompression\Command\CompressImageCommand;
use MoveElevator\Typo3ImageCompression\Compression\{CompressionOutcome, CompressorInterface};
use MoveElevator\Typo3ImageCompression\Configuration\ExtensionConfiguration;
use MoveElevator\Typo3ImageCompression\Domain\Repository\{FileProcessedRepository, FileRepository, FileStorageRepository};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Resource\{File, FileInterface, ResourceFactory};
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * ProcessedFileRotationTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(CompressImageCommand::class)]
#[CoversClass(FileProcessedRepository::class)]
final class ProcessedFileRotationTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['typo3/cms-reports', 'move-elevator/typo3-image-compression'];

    #[Test]
    public function processedFilesLeftWithoutAStatusDoNotBlockTheFilesBehindThemInTheNextRun(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/ProcessedFilesWithoutStatus.csv');

        $attempts = new ArrayObject();
        // A transient provider error leaves the processed file without a status.
        $compressor = new class($attempts) implements CompressorInterface {
            public function __construct(private readonly ArrayObject $attempts) {}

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
                    $this->attempts[] = (int) $file['uid'];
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
            $this->get(FileProcessedRepository::class),
            $this->get(ResourceFactory::class),
            $compressor,
            $this->get(ExtensionConfiguration::class),
        ));

        $commandTester->execute(['limit' => 1, '--include-processed' => true]);
        $commandTester->execute(['limit' => 1, '--include-processed' => true]);

        self::assertSame([1, 2], $attempts->getArrayCopy());
    }
}
