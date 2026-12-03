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
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\{File, FileInterface, ResourceFactory, StorageRepository};
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

use function count;

/**
 * RetryErrorsRotationTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(CompressImageCommand::class)]
#[CoversClass(FileRepository::class)]
final class RetryErrorsRotationTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['typo3/cms-reports', 'move-elevator/typo3-image-compression'];

    #[Test]
    public function retryErrorsAttemptsEveryErrorRowWithinTwoRunsEvenThoughTheyKeepFailing(): void
    {
        GeneralUtility::mkdir_deep(Environment::getPublicPath().'/fileadmin/test/');
        $storageUid = $this->get(StorageRepository::class)->createLocalStorage('Test storage', 'fileadmin/test/', 'relative');
        $connection = $this->getConnectionPool()->getConnectionForTable('sys_file');

        for ($i = 0; $i < 150; ++$i) {
            $identifier = '/broken-'.$i.'.jpg';
            $connection->insert('sys_file', [
                'pid' => 0, 'storage' => $storageUid, 'identifier' => $identifier, 'identifier_hash' => sha1($identifier),
                'folder_hash' => sha1('/'), 'name' => 'broken-'.$i.'.jpg', 'mime_type' => 'image/jpeg',
                'missing' => 0, 'compressed' => 0, 'compress_error' => 'file not found',
            ]);
        }

        $fileRepository = $this->get(FileRepository::class);
        $attempts = new ArrayObject();
        $alwaysFailing = new class($fileRepository, $attempts) implements CompressorInterface {
            public function __construct(private readonly FileRepository $fileRepository, private readonly ArrayObject $attempts) {}

            public function supports(string $mimeType): bool
            {
                return true;
            }

            public function compress(File|FileInterface $file): CompressionOutcome
            {
                $this->attempts[$file->getUid()] = true;
                // What a provider does when a file fails again.
                $this->fileRepository->updateCompressionStatus($file->getUid(), false, 'still broken');

                return CompressionOutcome::Failed;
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
            $alwaysFailing,
            $this->get(ExtensionConfiguration::class),
        ));

        $commandTester->execute(['limit' => 100, '--retry-errors' => true]);
        $commandTester->execute(['limit' => 100, '--retry-errors' => true]);

        self::assertSame(150, count($attempts));
    }
}
