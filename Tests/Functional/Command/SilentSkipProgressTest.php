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
use MoveElevator\Typo3ImageCompression\Tests\Functional\Support\FileFixtureTrait;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Resource\{File, FileInterface, ResourceFactory};
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

use function in_array;

/**
 * SilentSkipProgressTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(CompressImageCommand::class)]
#[CoversClass(FileRepository::class)]
final class SilentSkipProgressTest extends FunctionalTestCase
{
    use FileFixtureTrait;

    protected array $testExtensionsToLoad = ['typo3/cms-reports', 'move-elevator/typo3-image-compression'];

    #[Test]
    public function filesSkippedWithoutAStatusDoNotBlockTheFilesBehindThemInTheNextRun(): void
    {
        $storageUid = $this->createLocalTestStorage();

        $uids = [];
        foreach (['skipped-1', 'skipped-2', 'compressible'] as $name) {
            $uids[$name] = $this->importSysFileRow($storageUid, '/'.$name.'.jpg', $name.'.jpg');
        }

        $fileRepository = $this->get(FileRepository::class);
        $attempts = new ArrayObject();
        $compressor = new class($fileRepository, $attempts, [$uids['skipped-1'], $uids['skipped-2']]) implements CompressorInterface {
            /**
             * @param int[] $silentlySkipped
             */
            public function __construct(private readonly FileRepository $fileRepository, private readonly ArrayObject $attempts, private readonly array $silentlySkipped) {}

            public function supports(string $mimeType): bool
            {
                return true;
            }

            public function compress(File|FileInterface $file): CompressionOutcome
            {
                $this->attempts[$file->getUid()] = true;

                // A BeforeImageCompressionEvent listener skips without writing a status.
                if (!in_array($file->getUid(), $this->silentlySkipped, true)) {
                    $this->fileRepository->updateCompressionSkipped($file->getUid(), 'already optimal');
                }

                return CompressionOutcome::Skipped;
            }

            public function compressProcessedFiles(array $files): void {}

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

        $commandTester->execute(['limit' => 2]);
        self::assertSame([$uids['skipped-1'], $uids['skipped-2']], array_keys($attempts->getArrayCopy()));

        $commandTester->execute(['limit' => 2]);
        self::assertArrayHasKey($uids['compressible'], $attempts->getArrayCopy());
    }
}
