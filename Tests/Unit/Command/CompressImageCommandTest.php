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

namespace MoveElevator\Typo3ImageCompression\Tests\Unit\Command;

use MoveElevator\Typo3ImageCompression\Command\CompressImageCommand;
use MoveElevator\Typo3ImageCompression\Compression\{CompressionOutcome, CompressorInterface, MimeTypeAwareInterface};
use MoveElevator\Typo3ImageCompression\Configuration\ExtensionConfiguration;
use MoveElevator\Typo3ImageCompression\Domain\Model\FileStorage;
use MoveElevator\Typo3ImageCompression\Domain\Repository\{FileProcessedRepository, FileRepository, FileStorageRepository};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Resource\{File, FileInterface, ResourceFactory};
use TYPO3\CMS\Extbase\Persistence\QueryResultInterface;

/**
 * CompressImageCommandTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(CompressImageCommand::class)]
final class CompressImageCommandTest extends TestCase
{
    private CompressImageCommand $subject;
    private FileStorageRepository&MockObject $fileStorageRepositoryMock;
    private FileRepository&MockObject $fileRepositoryMock;
    private FileProcessedRepository&MockObject $fileProcessedRepositoryMock;
    private ResourceFactory $resourceFactory;
    private CompressorInterface&MockObject $compressorMock;
    private ExtensionConfiguration&MockObject $extensionConfigurationMock;

    protected function setUp(): void
    {
        $this->fileStorageRepositoryMock = $this->createMock(FileStorageRepository::class);
        $this->fileRepositoryMock = $this->createMock(FileRepository::class);
        $this->fileProcessedRepositoryMock = $this->createMock(FileProcessedRepository::class);
        // ResourceFactory is a readonly class and cannot be doubled by PHPUnit;
        // the code paths under test never touch it, so an instance created
        // without invoking the constructor is sufficient to satisfy the type.
        $this->resourceFactory = (new ReflectionClass(ResourceFactory::class))->newInstanceWithoutConstructor();
        $this->compressorMock = $this->createMock(CompressorInterface::class);
        $this->extensionConfigurationMock = $this->createMock(ExtensionConfiguration::class);

        $this->subject = new CompressImageCommand(
            $this->fileStorageRepositoryMock,
            $this->fileRepositoryMock,
            $this->fileProcessedRepositoryMock,
            $this->resourceFactory,
            $this->compressorMock,
            $this->extensionConfigurationMock,
        );
    }

    #[Test]
    public function executeReturnsSuccessWhenThereIsNothingToCompress(): void
    {
        $emptyStorages = $this->createMock(QueryResultInterface::class);
        $emptyStorages->method('valid')->willReturn(false);
        $this->fileStorageRepositoryMock->method('findAll')->willReturn($emptyStorages);

        $exitCode = $this->invokeExecute(includeProcessed: false, retryErrors: false, limit: 100);

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    #[Test]
    public function executeDoesNotQueryStoragesWhenLimitIsZero(): void
    {
        // With a limit of 0 no original files may be looked up at all.
        $this->fileStorageRepositoryMock->expects(self::never())->method('findAll');

        $exitCode = $this->invokeExecute(includeProcessed: false, retryErrors: false, limit: 0);

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    #[Test]
    public function passesProviderEffectiveMimeTypesToFileRepositoryWhenCompressorIsMimeTypeAware(): void
    {
        $storage = new FileStorage();

        $storagesMock = $this->createMock(QueryResultInterface::class);
        $storagesMock->method('valid')->willReturn(true, false);
        $storagesMock->method('current')->willReturn($storage);
        $this->fileStorageRepositoryMock->method('findAll')->willReturn($storagesMock);

        $emptyFiles = $this->createMock(QueryResultInterface::class);
        $emptyFiles->method('count')->willReturn(0);

        $mimeTypeAwareCompressor = new class implements CompressorInterface, MimeTypeAwareInterface {
            public function supports(string $mimeType): bool
            {
                return true;
            }

            public function compress(File|FileInterface $file): CompressionOutcome
            {
                return CompressionOutcome::Skipped;
            }

            public function compressProcessedFiles(array $files): void {}

            public function getProviderIdentifier(): string
            {
                return 'test';
            }

            public function getSupportedMimeTypes(): array
            {
                return ['image/jpeg', 'image/svg+xml'];
            }
        };

        $subject = new CompressImageCommand(
            $this->fileStorageRepositoryMock,
            $this->fileRepositoryMock,
            $this->fileProcessedRepositoryMock,
            $this->resourceFactory,
            $mimeTypeAwareCompressor,
            $this->extensionConfigurationMock,
        );

        $this->extensionConfigurationMock->expects(self::never())->method('getMimeTypes');
        $this->fileRepositoryMock
            ->expects(self::once())
            ->method('findAllNonCompressedInStorageWithLimit')
            ->with($storage, 100, [], ['image/jpeg', 'image/svg+xml'], null)
            ->willReturn($emptyFiles);

        $input = $this->createMock(InputInterface::class);
        $input->method('getArgument')->with('limit')->willReturn(100);
        $input->method('getOption')->willReturnMap([
            ['include-processed', false],
            ['retry-errors', false],
        ]);
        $output = $this->createMock(OutputInterface::class);

        $method = new ReflectionMethod($subject, 'execute');
        $method->invoke($subject, $input, $output);
    }

    #[Test]
    public function selectsOnlyConfiguredMimeTypesTheProviderSupports(): void
    {
        $storage = new FileStorage();
        $storagesMock = $this->createMock(QueryResultInterface::class);
        $storagesMock->method('valid')->willReturn(true, false);
        $storagesMock->method('current')->willReturn($storage);
        $this->fileStorageRepositoryMock->method('findAll')->willReturn($storagesMock);

        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/avif', 'image/jpeg', 'image/png']);
        $this->compressorMock->method('supports')->willReturnCallback(static fn (string $mimeType): bool => 'image/jpeg' === $mimeType);

        $emptyFiles = $this->createMock(QueryResultInterface::class);
        $emptyFiles->method('count')->willReturn(0);
        $this->fileRepositoryMock
            ->expects(self::once())
            ->method('findAllNonCompressedInStorageWithLimit')
            ->with($storage, 100, [], ['image/jpeg'], null)
            ->willReturn($emptyFiles);

        $this->invokeExecute(includeProcessed: false, retryErrors: false, limit: 100);
    }

    #[Test]
    public function passesOnlyTheExcludedFoldersOfEachStorageToTheFileRepository(): void
    {
        $storage = new FileStorage();
        $storage->_setProperty('uid', 2);
        $storagesMock = $this->createMock(QueryResultInterface::class);
        $storagesMock->method('valid')->willReturn(true, false);
        $storagesMock->method('current')->willReturn($storage);
        $this->fileStorageRepositoryMock->method('findAll')->willReturn($storagesMock);

        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn(['/all/', '1:/imports/', '2:/archive/']);
        $this->compressorMock->method('supports')->willReturn(true);

        $emptyFiles = $this->createMock(QueryResultInterface::class);
        $emptyFiles->method('count')->willReturn(0);
        $this->fileRepositoryMock
            ->expects(self::once())
            ->method('findAllNonCompressedInStorageWithLimit')
            ->with($storage, 100, ['/all/', '/archive/'], ['image/jpeg'], null)
            ->willReturn($emptyFiles);

        $this->invokeExecute(includeProcessed: false, retryErrors: false, limit: 100);
    }

    #[Test]
    public function queriesNoFilesWhenTheProviderSupportsNoConfiguredMimeType(): void
    {
        $storagesMock = $this->createMock(QueryResultInterface::class);
        $storagesMock->method('valid')->willReturn(true, false);
        $storagesMock->method('current')->willReturn(new FileStorage());
        $this->fileStorageRepositoryMock->method('findAll')->willReturn($storagesMock);

        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/avif']);
        $this->compressorMock->method('supports')->willReturn(false);

        $this->fileRepositoryMock->expects(self::never())->method('findAllNonCompressedInStorageWithLimit');

        self::assertSame(Command::SUCCESS, $this->invokeExecute(includeProcessed: false, retryErrors: false, limit: 100));
    }

    #[Test]
    public function executeWithDryRunNeverInvokesTheCompressor(): void
    {
        $emptyStorages = $this->createMock(QueryResultInterface::class);
        $emptyStorages->method('valid')->willReturn(false);
        $this->fileStorageRepositoryMock->method('findAll')->willReturn($emptyStorages);

        $this->compressorMock->expects(self::never())->method('compress');
        $this->compressorMock->expects(self::never())->method('compressProcessedFiles');

        $exitCode = $this->invokeExecute(includeProcessed: false, retryErrors: false, limit: 100, dryRun: true);

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    #[Test]
    public function executeWithDryRunAsksForAtMostTheRemainingLimitOfProcessedFiles(): void
    {
        $emptyStorages = $this->createMock(QueryResultInterface::class);
        $emptyStorages->method('valid')->willReturn(false);
        $this->fileStorageRepositoryMock->method('findAll')->willReturn($emptyStorages);

        $this->fileProcessedRepositoryMock->expects(self::once())
            ->method('findAllNonCompressed')
            ->with(2, [])
            ->willReturn([]);

        $exitCode = $this->invokeExecute(includeProcessed: true, retryErrors: false, limit: 2, dryRun: true);

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    #[Test]
    public function executeWithStorageOptionResolvesSingleStorageByUid(): void
    {
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->compressorMock->method('supports')->willReturn(true);
        $this->fileStorageRepositoryMock->expects(self::never())->method('findAll');
        $this->fileStorageRepositoryMock->expects(self::once())->method('findByUid')->with(7)->willReturn(null);

        $exitCode = $this->invokeExecute(includeProcessed: false, retryErrors: false, limit: 100, storage: '7');

        self::assertSame(Command::SUCCESS, $exitCode);
    }

    #[Test]
    #[DataProvider('invalidStorageOptionProvider')]
    public function executeWithInvalidStorageOptionReturnsInvalidWithoutQueryingAnything(string $storage): void
    {
        $this->fileStorageRepositoryMock->expects(self::never())->method('findAll');
        $this->fileStorageRepositoryMock->expects(self::never())->method('findByUid');

        $exitCode = $this->invokeExecute(includeProcessed: false, retryErrors: false, limit: 100, storage: $storage);

        self::assertSame(Command::INVALID, $exitCode);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidStorageOptionProvider(): iterable
    {
        yield 'non-numeric' => ['abc'];
        yield 'empty string' => [''];
        yield 'negative' => ['-1'];
        yield 'zero' => ['0'];
    }

    private function invokeExecute(bool $includeProcessed, bool $retryErrors, int $limit, bool $dryRun = false, ?string $storage = null): int
    {
        $input = $this->createMock(InputInterface::class);
        $input->method('getArgument')->with('limit')->willReturn($limit);
        $input->method('getOption')->willReturnMap([
            ['include-processed', $includeProcessed],
            ['retry-errors', $retryErrors],
            ['dry-run', $dryRun],
            ['storage', $storage],
            ['folder', null],
        ]);

        $output = $this->createMock(OutputInterface::class);

        $method = new ReflectionMethod($this->subject, 'execute');

        /** @var int $result */
        $result = $method->invoke($this->subject, $input, $output);

        return $result;
    }
}
