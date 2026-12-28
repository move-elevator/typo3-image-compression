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

namespace MoveElevator\Typo3ImageCompression\Tests\Unit\Compression;

use KonradMichalik\Ttt\Attribute\FreezeTime;
use MoveElevator\Typo3ImageCompression\Backup\BackupService;
use MoveElevator\Typo3ImageCompression\Compression\{CompressionOutcome, CompressorInterface, LocalToolsCompressor, MimeTypeAwareInterface, ToolDetection};
use MoveElevator\Typo3ImageCompression\Configuration\ExtensionConfiguration;
use MoveElevator\Typo3ImageCompression\Domain\Repository\{FileProcessedRepository, FileRepository};
use MoveElevator\Typo3ImageCompression\Event\{AfterImageCompressionEvent, BeforeImageCompressionEvent};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use TYPO3\CMS\Core\Core\{ApplicationContext, Environment};
use TYPO3\CMS\Core\Resource\{File, FileInterface, ResourceStorage, StorageRepository};
use TYPO3\CMS\Core\Resource\Index\Indexer;
use TYPO3\CMS\Core\Utility\GeneralUtility;

use function strlen;

/**
 * LocalToolsCompressorTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(LocalToolsCompressor::class)]
#[FreezeTime('now')]
final class LocalToolsCompressorTest extends TestCase
{
    private LocalToolsCompressor $subject;
    private FileRepository&MockObject $fileRepositoryMock;
    private FileProcessedRepository&MockObject $fileProcessedRepositoryMock;
    private ExtensionConfiguration&MockObject $extensionConfigurationMock;
    private StorageRepository&MockObject $storageRepositoryMock;
    private ToolDetection&MockObject $toolDetectionMock;
    private BackupService&MockObject $backupServiceMock;
    private EventDispatcherInterface&MockObject $eventDispatcherMock;

    /**
     * @var string[]
     */
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        Environment::initialize(
            new ApplicationContext('Testing'),
            true,
            false,
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            sys_get_temp_dir().'/index.php',
            'UNIX',
        );

        $this->fileRepositoryMock = $this->createMock(FileRepository::class);
        $this->fileProcessedRepositoryMock = $this->createMock(FileProcessedRepository::class);
        $this->extensionConfigurationMock = $this->createMock(ExtensionConfiguration::class);
        $this->storageRepositoryMock = $this->createMock(StorageRepository::class);
        $this->toolDetectionMock = $this->createMock(ToolDetection::class);
        $this->backupServiceMock = $this->createMock(BackupService::class);
        $this->eventDispatcherMock = $this->createMock(EventDispatcherInterface::class);
        $this->eventDispatcherMock->method('dispatch')->willReturnArgument(0);

        $this->subject = new LocalToolsCompressor(
            $this->fileRepositoryMock,
            $this->fileProcessedRepositoryMock,
            $this->extensionConfigurationMock,
            $this->storageRepositoryMock,
            $this->toolDetectionMock,
            $this->backupServiceMock,
            $this->eventDispatcherMock,
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $tmpFile) {
            if (file_exists($tmpFile)) {
                unlink($tmpFile);
            }
        }
        $this->tmpFiles = [];

        GeneralUtility::purgeInstances();
    }

    #[Test]
    public function implementsCompressorInterface(): void
    {
        self::assertInstanceOf(CompressorInterface::class, $this->subject);
    }

    #[Test]
    public function getProviderIdentifierReturnsLocalTools(): void
    {
        self::assertSame('local-tools', $this->subject->getProviderIdentifier());
    }

    #[Test]
    public function supportsReturnsTrueWhenAMatchingToolIsInstalled(): void
    {
        $this->toolDetectionMock->method('getFirstAvailable')->with(['jpegoptim'])->willReturn('jpegoptim');

        self::assertTrue($this->subject->supports('image/jpeg'));
    }

    #[Test]
    public function supportsReturnsFalseWhenNoMatchingToolIsInstalled(): void
    {
        $this->toolDetectionMock->method('getFirstAvailable')->with(['gifsicle'])->willReturn(null);

        self::assertFalse($this->subject->supports('image/gif'));
    }

    #[Test]
    public function supportsReturnsFalseForAvifBecauseNoLocalToolCanRecompressIt(): void
    {
        $this->toolDetectionMock->method('getFirstAvailable')->willReturnCallback(
            static fn (array $tools): ?string => $tools[0] ?? null,
        );

        self::assertFalse($this->subject->supports('image/avif'));
    }

    #[Test]
    public function canSetLogger(): void
    {
        $loggerMock = $this->createMock(LoggerInterface::class);

        $this->subject->setLogger($loggerMock);

        // Verify logger was set by ensuring no exception was thrown
        self::assertInstanceOf(LocalToolsCompressor::class, $this->subject);
    }

    #[Test]
    public function executeOptimizationReturnsFalseWhenToolPathMissing(): void
    {
        $this->toolDetectionMock
            ->method('getToolPath')
            ->with('gifsicle')
            ->willReturn(null);

        self::assertFalse($this->invokeExecuteOptimization('gifsicle', '/tmp/example.gif'));
    }

    #[Test]
    public function executeOptimizationReturnsFalseWhenToolExitsNonZero(): void
    {
        // /usr/bin/false exits with code 1: a non-zero exit must be reported as
        // failure instead of being silently treated as a successful compression.
        $this->toolDetectionMock
            ->method('getToolPath')
            ->with('gifsicle')
            ->willReturn('/usr/bin/false');

        self::assertFalse($this->invokeExecuteOptimization('gifsicle', '/tmp/example.gif'));
    }

    #[Test]
    public function executeOptimizationReturnsTrueWhenToolExitsZero(): void
    {
        $this->toolDetectionMock
            ->method('getToolPath')
            ->with('gifsicle')
            ->willReturn('/usr/bin/true');

        self::assertTrue($this->invokeExecuteOptimization('gifsicle', '/tmp/example.gif'));
    }

    #[Test]
    public function buildStoragePathJoinsPublicPathBaseAndIdentifier(): void
    {
        self::assertSame(
            '/var/www/public/fileadmin/_processed_/8/f/csm_img.png',
            $this->invokeBuildStoragePath('/var/www/public/', 'fileadmin', '/_processed_/8/f/csm_img.png'),
        );
    }

    #[Test]
    public function buildStoragePathDoesNotUrlDecodeIdentifier(): void
    {
        // A literal percent sequence must stay literal and must not be decoded
        // into a traversal sequence (../).
        self::assertSame(
            '/var/www/public/fileadmin/user_upload/foo%2e%2e%2fbar.png',
            $this->invokeBuildStoragePath('/var/www/public/', 'fileadmin/', 'user_upload/foo%2e%2e%2fbar.png'),
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function traversalIdentifierDataProvider(): array
    {
        return [
            'parent traversal' => ['/_processed_/../../typo3conf/system/settings.php'],
            'nested traversal' => ['/user_upload/../../../etc/passwd'],
            'backslash traversal' => ['\\..\\..\\windows'],
            'empty identifier' => [''],
        ];
    }

    #[Test]
    #[DataProvider('traversalIdentifierDataProvider')]
    public function buildStoragePathReturnsNullForUnsafeIdentifier(string $identifier): void
    {
        self::assertNull(
            $this->invokeBuildStoragePath('/var/www/public/', 'fileadmin/', $identifier),
        );
    }

    #[Test]
    public function compressDoesNothingForNonFileInstance(): void
    {
        $fileInterfaceMock = $this->createMock(FileInterface::class);

        $this->extensionConfigurationMock->expects(self::never())->method('getExcludeFolders');
        $this->extensionConfigurationMock->expects(self::never())->method('getMimeTypes');

        self::assertSame(CompressionOutcome::Skipped, $this->subject->compress($fileInterfaceMock));
    }

    #[Test]
    public function compressReturnsEarlyWhenFileIsInExcludedFolder(): void
    {
        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn(['/excluded/']);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/excluded/image.jpg');
        $fileMock->expects(self::never())->method('getMimeType');

        self::assertSame(CompressionOutcome::Skipped, $this->subject->compress($fileMock));
    }

    #[Test]
    public function compressReturnsEarlyWhenMimeTypeNotConfigured(): void
    {
        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn([]);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->expects(self::never())->method('getForLocalProcessing');

        self::assertSame(CompressionOutcome::Skipped, $this->subject->compress($fileMock));
    }

    #[Test]
    public function compressReturnsEarlyWhenNoToolAvailableForMimeType(): void
    {
        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['jpegoptim'])->willReturn(null);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getStorage')->willReturn($this->createLocalStorageMock());
        $fileMock->expects(self::never())->method('getForLocalProcessing');

        self::assertSame(CompressionOutcome::Skipped, $this->subject->compress($fileMock));
    }

    #[Test]
    public function compressReturnsEarlyWhenFileDoesNotExistOnDisk(): void
    {
        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['jpegoptim'])->willReturn('jpegoptim');

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getUid')->willReturn(7);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/does-not-exist.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getForLocalProcessing')->willReturn(sys_get_temp_dir().'/does-not-exist-'.bin2hex(random_bytes(8)).'.jpg');
        $fileMock->method('getStorage')->willReturn($this->createLocalStorageMock());

        $this->fileRepositoryMock->expects(self::once())->method('updateCompressionStatus')->with(7, false, 'file not found');

        self::assertSame(CompressionOutcome::Failed, $this->subject->compress($fileMock));
    }

    #[Test]
    public function compressReturnsEarlyWhenFileSizeIsZero(): void
    {
        $tmpFile = $this->createTmpFile('');

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['jpegoptim'])->willReturn('jpegoptim');

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getUid')->willReturn(7);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/empty.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getStorage')->willReturn($this->createLocalStorageMock());

        $this->fileRepositoryMock->expects(self::once())->method('updateCompressionStatus')->with(7, false, 'filesize invalid');

        self::assertSame(CompressionOutcome::Failed, $this->subject->compress($fileMock));
    }

    #[Test]
    public function compressPersistsErrorAndReturnsEarlyWhenStorageIsNotLocal(): void
    {
        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['jpegoptim'])->willReturn('jpegoptim');

        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getDriverType')->willReturn('Aws3');

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getStorage')->willReturn($storageMock);
        $fileMock->method('getUid')->willReturn(7);
        $fileMock->expects(self::never())->method('getForLocalProcessing');

        // The error must be persisted (not left as compressed=false), so the
        // CLI batch command's non-compressed query stops reselecting this
        // file on every run.
        $this->fileRepositoryMock
            ->expects(self::once())
            ->method('updateCompressionStatus')
            ->with(7, false, self::stringContains('Aws3'));

        $this->subject->compress($fileMock);
    }

    #[Test]
    public function compressDispatchesBeforeEventAndSkipsWhenListenerSkipsCompression(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->extensionConfigurationMock->method('getPngQuality')->willReturn(85);
        $this->extensionConfigurationMock->method('getWebpQuality')->willReturn(80);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['jpegoptim'])->willReturn('jpegoptim');

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getStorage')->willReturn($this->createLocalStorageMock());

        $this->eventDispatcherMock = $this->createMock(EventDispatcherInterface::class);
        $this->eventDispatcherMock
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(BeforeImageCompressionEvent::class))
            ->willReturnCallback(static function (BeforeImageCompressionEvent $event) use ($fileMock) {
                self::assertSame($fileMock, $event->getFile());
                self::assertSame('local-tools', $event->getProvider());
                $event->skipCompression();

                return $event;
            });
        $this->subject = new LocalToolsCompressor(
            $this->fileRepositoryMock,
            $this->fileProcessedRepositoryMock,
            $this->extensionConfigurationMock,
            $this->storageRepositoryMock,
            $this->toolDetectionMock,
            $this->backupServiceMock,
            $this->eventDispatcherMock,
        );

        $this->fileRepositoryMock->expects(self::never())->method('updateCompressionStatus');

        $this->subject->compress($fileMock);
    }

    #[Test]
    public function compressUsesListenerAdjustedQualityWhenBuildingCommand(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');
        $recording = $this->createRecordingScript();

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->extensionConfigurationMock->method('getPngQuality')->willReturn(85);
        $this->extensionConfigurationMock->method('getWebpQuality')->willReturn(80);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['jpegoptim'])->willReturn('jpegoptim');
        $this->toolDetectionMock->method('getToolPath')->with('jpegoptim')->willReturn($recording['script']);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getUid')->willReturn(99);
        $fileMock->method('getStorage')->willReturn($this->createLocalStorageMock());

        GeneralUtility::addInstance(Indexer::class, $this->createMock(Indexer::class));

        $this->eventDispatcherMock = $this->createMock(EventDispatcherInterface::class);
        $this->eventDispatcherMock
            ->method('dispatch')
            ->willReturnCallback(static function (object $event) {
                // A listener presses this one folder to near-lossless quality.
                if ($event instanceof BeforeImageCompressionEvent) {
                    $event->setJpegQuality(100);
                }

                return $event;
            });
        $this->subject = new LocalToolsCompressor(
            $this->fileRepositoryMock,
            $this->fileProcessedRepositoryMock,
            $this->extensionConfigurationMock,
            $this->storageRepositoryMock,
            $this->toolDetectionMock,
            $this->backupServiceMock,
            $this->eventDispatcherMock,
        );

        $this->fileRepositoryMock->expects(self::once())->method('updateCompressionStatus')->with(99, true);

        $this->subject->compress($fileMock);

        // The command actually executed must reflect the listener-adjusted
        // quality of 100, not the configured default of 80.
        self::assertStringContainsString('--max=100', (string) file_get_contents($recording['output']));
    }

    #[Test]
    public function compressMarksFileAsOptimalWhenResultDoesNotMeetMinimumSaving(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->extensionConfigurationMock->method('getMinimumSavingPercent')->willReturn(5);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['jpegoptim'])->willReturn('jpegoptim');
        $this->toolDetectionMock->method('getToolPath')->with('jpegoptim')->willReturn('/usr/bin/true');

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getUid')->willReturn(99);
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getDriverType')->willReturn('Local');
        $fileMock->method('getStorage')->willReturn($storageMock);

        // /usr/bin/true leaves the temp copy byte-identical to the original,
        // which is below any positive saving threshold: the original must be
        // kept and the outcome recorded as "optimal", not "compressed".
        $this->fileRepositoryMock->expects(self::never())->method('updateCompressionStatus');
        $this->fileRepositoryMock->expects(self::once())->method('updateCompressionSkipped')
            ->with(99, self::stringContains('already optimal'));

        $this->backupServiceMock->expects(self::once())->method('dropBackupOfOtherContent')->with(99, $tmpFile);

        $this->subject->compress($fileMock);

        self::assertSame('fake-jpeg-bytes', file_get_contents($tmpFile));
    }

    #[Test]
    public function compressMarksFileAsCompressedWhenOptimizationSucceeds(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['jpegoptim'])->willReturn('jpegoptim');
        $this->toolDetectionMock->method('getToolPath')->with('jpegoptim')->willReturn('/usr/bin/true');

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getUid')->willReturn(99);
        $fileMock->method('getStorage')->willReturn($this->createLocalStorageMock());

        $indexerMock = $this->createMock(Indexer::class);
        $indexerMock->expects(self::once())->method('updateIndexEntry')->with($fileMock);
        GeneralUtility::addInstance(Indexer::class, $indexerMock);

        // markFileAsCompressed() runs unconditionally on a successful
        // optimization, regardless of whether savedPercent ends up > 0
        // (the tool mock does not actually shrink the file).
        $this->fileRepositoryMock->expects(self::once())->method('updateCompressionStatus')->with(99, true, '', 'local-tools', 'jpegoptim', 15, 15);

        $this->subject->compress($fileMock);
    }

    #[Test]
    public function compressDispatchesBeforeAndAfterEventsOnSuccess(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['jpegoptim'])->willReturn('jpegoptim');
        $this->toolDetectionMock->method('getToolPath')->with('jpegoptim')->willReturn('/usr/bin/true');

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getUid')->willReturn(99);
        $fileMock->method('getStorage')->willReturn($this->createLocalStorageMock());

        GeneralUtility::addInstance(Indexer::class, $this->createMock(Indexer::class));

        $dispatched = [];
        $this->eventDispatcherMock
            ->expects(self::exactly(2))
            ->method('dispatch')
            ->willReturnCallback(static function (object $event) use (&$dispatched) {
                $dispatched[] = $event;

                return $event;
            });

        $this->subject->compress($fileMock);

        self::assertCount(2, $dispatched);
        self::assertInstanceOf(BeforeImageCompressionEvent::class, $dispatched[0]);
        self::assertInstanceOf(AfterImageCompressionEvent::class, $dispatched[1]);
        self::assertSame('jpegoptim', $dispatched[1]->getTool());
    }

    #[Test]
    public function compressSkipsCompressionWhenBeforeEventVetoesIt(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['jpegoptim'])->willReturn('jpegoptim');

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getStorage')->willReturn($this->createLocalStorageMock());

        $this->eventDispatcherMock
            ->method('dispatch')
            ->willReturnCallback(static function (object $event) {
                if ($event instanceof BeforeImageCompressionEvent) {
                    $event->skipCompression();
                }

                return $event;
            });

        $this->toolDetectionMock->expects(self::never())->method('getToolPath');
        $this->fileRepositoryMock->expects(self::never())->method('updateCompressionStatus');

        $this->subject->compress($fileMock);
    }

    #[Test]
    public function compressDoesNotMarkFileAsCompressedWhenOptimizationFails(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['jpegoptim'])->willReturn('jpegoptim');
        $this->toolDetectionMock->method('getToolPath')->with('jpegoptim')->willReturn(null);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getUid')->willReturn(7);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getStorage')->willReturn($this->createLocalStorageMock());

        $this->fileRepositoryMock->expects(self::once())->method('updateCompressionStatus')->with(7, false, 'compression tool failed');
        $this->fileRepositoryMock->expects(self::never())->method('updateCompressionSkipped');

        $this->backupServiceMock->expects(self::once())->method('dropBackupOfOtherContent')->with(7, $tmpFile);

        self::assertSame(CompressionOutcome::Failed, $this->subject->compress($fileMock));
        self::assertSame('fake-jpeg-bytes', file_get_contents($tmpFile));
    }

    #[Test]
    public function compressProcessedFilesReportsFileStorageNotFound(): void
    {
        $this->fileProcessedRepositoryMock->method('findStorageId')->with(1)->willReturn(0);
        $this->fileProcessedRepositoryMock
            ->expects(self::once())
            ->method('updateCompressState')
            ->with(1, 0, 'file storage not found');

        $this->subject->compressProcessedFiles([['uid' => 1, 'identifier' => '/foo.jpg']]);
    }

    #[Test]
    public function compressProcessedFilesReportsUnsupportedStorageDriver(): void
    {
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getDriverType')->willReturn('Aws3');

        $this->fileProcessedRepositoryMock->method('findStorageId')->with(6)->willReturn(1);
        $this->storageRepositoryMock->method('getStorageObject')->with(1)->willReturn($storageMock);
        $this->fileProcessedRepositoryMock
            ->expects(self::once())
            ->method('updateCompressState')
            ->with(6, 0, 'unsupported storage driver: Aws3');

        $this->subject->compressProcessedFiles([['uid' => 6, 'identifier' => '/_processed_/foo.jpg']]);
    }

    #[Test]
    public function compressProcessedFilesReportsFileNotFound(): void
    {
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getConfiguration')->willReturn(['basePath' => 'fileadmin/']);
        $storageMock->method('getDriverType')->willReturn('Local');

        $this->fileProcessedRepositoryMock->method('findStorageId')->with(2)->willReturn(1);
        $this->storageRepositoryMock->method('getStorageObject')->with(1)->willReturn($storageMock);
        $this->fileProcessedRepositoryMock
            ->expects(self::once())
            ->method('updateCompressState')
            ->with(2, 0, 'file not found');

        $this->subject->compressProcessedFiles([['uid' => 2, 'identifier' => '/_processed_/does-not-exist-'.bin2hex(random_bytes(8)).'.jpg']]);
    }

    #[Test]
    public function compressProcessedFilesReportsFilesizeInvalid(): void
    {
        $tmpFile = $this->createTmpFile('');
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getConfiguration')->willReturn(['basePath' => '']);
        $storageMock->method('getDriverType')->willReturn('Local');

        $this->fileProcessedRepositoryMock->method('findStorageId')->with(3)->willReturn(1);
        $this->storageRepositoryMock->method('getStorageObject')->with(1)->willReturn($storageMock);
        $this->fileProcessedRepositoryMock
            ->expects(self::once())
            ->method('updateCompressState')
            ->with(3, 0, 'filesize invalid');

        $this->subject->compressProcessedFiles([['uid' => 3, 'identifier' => basename($tmpFile)]]);
    }

    #[Test]
    public function compressProcessedFilesRecordsErrorWhenNoToolAvailableForMimeType(): void
    {
        $tmpFile = $this->createTmpJpegFile();
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getConfiguration')->willReturn(['basePath' => '']);
        $storageMock->method('getDriverType')->willReturn('Local');

        $this->fileProcessedRepositoryMock->method('findStorageId')->with(4)->willReturn(1);
        $this->storageRepositoryMock->method('getStorageObject')->with(1)->willReturn($storageMock);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['jpegoptim'])->willReturn(null);
        $this->fileProcessedRepositoryMock->expects(self::once())->method('updateCompressState')->with(4, 0, 'no tool available for image/jpeg');

        $this->subject->compressProcessedFiles([['uid' => 4, 'identifier' => basename($tmpFile)]]);
    }

    #[Test]
    public function compressProcessedFilesMarksSuccessWhenOptimizationSucceeds(): void
    {
        $tmpFile = $this->createTmpJpegFile();
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getConfiguration')->willReturn(['basePath' => '']);
        $storageMock->method('getDriverType')->willReturn('Local');

        $this->fileProcessedRepositoryMock->method('findStorageId')->with(5)->willReturn(1);
        $this->storageRepositoryMock->method('getStorageObject')->with(1)->willReturn($storageMock);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['jpegoptim'])->willReturn('jpegoptim');
        $this->toolDetectionMock->method('getToolPath')->with('jpegoptim')->willReturn('/usr/bin/true');
        $this->fileProcessedRepositoryMock->expects(self::once())->method('updateCompressState')->with(5);

        $this->subject->compressProcessedFiles([['uid' => 5, 'identifier' => basename($tmpFile)]]);
    }

    #[Test]
    public function compressProcessedFilesRecordsErrorWhenOptimizationFails(): void
    {
        $tmpFile = $this->createTmpJpegFile();
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getConfiguration')->willReturn(['basePath' => '']);
        $storageMock->method('getDriverType')->willReturn('Local');

        $this->fileProcessedRepositoryMock->method('findStorageId')->with(5)->willReturn(1);
        $this->storageRepositoryMock->method('getStorageObject')->with(1)->willReturn($storageMock);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['jpegoptim'])->willReturn('jpegoptim');
        $this->toolDetectionMock->method('getToolPath')->with('jpegoptim')->willReturn('/usr/bin/false');
        $this->fileProcessedRepositoryMock->expects(self::once())->method('updateCompressState')->with(5, 0, 'compression tool failed');

        $this->subject->compressProcessedFiles([['uid' => 5, 'identifier' => basename($tmpFile)]]);
    }

    /**
     * @return array<string, array{0: string, 1: string[]}>
     */
    public static function mimeTypeToolsDataProvider(): array
    {
        return [
            'jpeg maps to jpegoptim' => ['image/jpeg', ['jpegoptim']],
            'gif maps to gifsicle' => ['image/gif', ['gifsicle']],
            'webp maps to cwebp' => ['image/webp', ['cwebp']],
            'svg maps to svgo' => ['image/svg+xml', ['svgo']],
        ];
    }

    /**
     * @param string[] $tools
     */
    #[Test]
    #[DataProvider('mimeTypeToolsDataProvider')]
    public function getBestToolForMimeTypeQueriesToolDetectionWithMappedTools(string $mimeType, array $tools): void
    {
        $this->toolDetectionMock
            ->expects(self::once())
            ->method('getFirstAvailable')
            ->with($tools)
            ->willReturn($tools[0]);

        self::assertSame($tools[0], $this->invokeGetBestToolForMimeType($mimeType));
    }

    #[Test]
    public function getBestToolForMimeTypeReturnsNullForUnmappedMimeType(): void
    {
        $this->toolDetectionMock
            ->expects(self::once())
            ->method('getFirstAvailable')
            ->with([])
            ->willReturn(null);

        self::assertNull($this->invokeGetBestToolForMimeType('application/pdf'));
    }

    #[Test]
    public function buildCommandBuildsJpegoptimCommandStrippingAllMetadataByDefault(): void
    {
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);

        self::assertSame(
            ['/usr/bin/jpegoptim', '--strip-com', '--strip-xmp', '--strip-exif', '--strip-iptc', '--strip-icc', '--all-progressive', '--max=80', '/tmp/example.jpg'],
            $this->invokeBuildCommand('jpegoptim', '/usr/bin/jpegoptim', '/tmp/example.jpg'),
        );
    }

    #[Test]
    public function buildCommandBuildsJpegoptimCommandPreservingCopyrightAndDate(): void
    {
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->extensionConfigurationMock->method('isPreserveCopyright')->willReturn(true);
        $this->extensionConfigurationMock->method('isPreserveCreationDate')->willReturn(true);

        self::assertSame(
            ['/usr/bin/jpegoptim', '--strip-com', '--strip-xmp', '--strip-icc', '--all-progressive', '--max=80', '/tmp/example.jpg'],
            $this->invokeBuildCommand('jpegoptim', '/usr/bin/jpegoptim', '/tmp/example.jpg'),
        );
    }

    #[Test]
    public function buildCommandBuildsJpegoptimCommandPreservingColorProfile(): void
    {
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->extensionConfigurationMock->method('isPreserveColorProfile')->willReturn(true);

        self::assertSame(
            ['/usr/bin/jpegoptim', '--strip-com', '--strip-xmp', '--strip-exif', '--strip-iptc', '--all-progressive', '--max=80', '/tmp/example.jpg'],
            $this->invokeBuildCommand('jpegoptim', '/usr/bin/jpegoptim', '/tmp/example.jpg'),
        );
    }

    #[Test]
    public function buildCommandUsesQualityOverrideForJpegoptimWhenGiven(): void
    {
        $this->extensionConfigurationMock->expects(self::never())->method('getJpegQuality');

        self::assertSame(
            [
                '/usr/bin/jpegoptim',
                '--strip-com', '--strip-xmp', '--strip-exif', '--strip-iptc', '--strip-icc',
                '--all-progressive',
                '--max=100',
                '/tmp/example.jpg',
            ],
            $this->invokeBuildCommand('jpegoptim', '/usr/bin/jpegoptim', '/tmp/example.jpg', 100),
        );
    }

    #[Test]
    public function buildCommandBuildsPngquantCommand(): void
    {
        $this->extensionConfigurationMock->method('getPngQuality')->willReturn(85);

        self::assertSame(
            ['/usr/bin/pngquant', '--force', '--ext', '.png', '--quality', '70-85', '--skip-if-larger', '--strip', '/tmp/example.png'],
            $this->invokeBuildCommand('pngquant', '/usr/bin/pngquant', '/tmp/example.png'),
        );
    }

    #[Test]
    public function buildCommandBuildsPngquantCommandClampsQualityRangeAtZero(): void
    {
        $this->extensionConfigurationMock->method('getPngQuality')->willReturn(10);

        self::assertSame(
            ['/usr/bin/pngquant', '--force', '--ext', '.png', '--quality', '0-10', '--skip-if-larger', '--strip', '/tmp/example.png'],
            $this->invokeBuildCommand('pngquant', '/usr/bin/pngquant', '/tmp/example.png'),
        );
    }

    #[Test]
    public function buildCommandBuildsCwebpCommand(): void
    {
        $this->extensionConfigurationMock->method('getWebpQuality')->willReturn(75);

        self::assertSame(
            ['/usr/bin/cwebp', '-q', '75', '/tmp/example.webp', '-o', '/tmp/example.webp'],
            $this->invokeBuildCommand('cwebp', '/usr/bin/cwebp', '/tmp/example.webp'),
        );
    }

    #[Test]
    public function buildCommandBuildsDefaultOptipngCommandFromToolCommandsMap(): void
    {
        self::assertSame(
            ['/usr/bin/optipng', '-o2', '-strip', 'all', '/tmp/example.png'],
            $this->invokeBuildCommand('optipng', '/usr/bin/optipng', '/tmp/example.png'),
        );
    }

    #[Test]
    public function buildCommandBuildsDefaultGifsicleCommandFromToolCommandsMap(): void
    {
        self::assertSame(
            ['/usr/bin/gifsicle', '--batch', '-O2', '/tmp/example.gif'],
            $this->invokeBuildCommand('gifsicle', '/usr/bin/gifsicle', '/tmp/example.gif'),
        );
    }

    #[Test]
    public function buildCommandBuildsSvgoCommandFromToolCommandsMap(): void
    {
        self::assertSame(
            ['/usr/bin/svgo', '--quiet', '/tmp/example.svg'],
            $this->invokeBuildCommand('svgo', '/usr/bin/svgo', '/tmp/example.svg'),
        );
    }

    #[Test]
    public function isMimeTypeSupportedReturnsTrueWhenMimeTypeIsConfigured(): void
    {
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);

        self::assertTrue($this->invokeIsMimeTypeSupported('image/jpeg'));
    }

    #[Test]
    public function isMimeTypeSupportedReturnsFalseForUnconfiguredNonSvgMimeType(): void
    {
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);

        self::assertFalse($this->invokeIsMimeTypeSupported('image/png'));
    }

    #[Test]
    public function isMimeTypeSupportedReturnsTrueForSvgWhenSvgoIsAvailableEvenWithoutConfiguration(): void
    {
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->toolDetectionMock->method('isAvailable')->with('svgo')->willReturn(true);

        self::assertTrue($this->invokeIsMimeTypeSupported('image/svg+xml'));
    }

    #[Test]
    public function isMimeTypeSupportedReturnsFalseForSvgWhenSvgoIsNotAvailable(): void
    {
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->toolDetectionMock->method('isAvailable')->with('svgo')->willReturn(false);

        self::assertFalse($this->invokeIsMimeTypeSupported('image/svg+xml'));
    }

    #[Test]
    public function implementsMimeTypeAwareInterface(): void
    {
        self::assertInstanceOf(MimeTypeAwareInterface::class, $this->subject);
    }

    #[Test]
    public function getSupportedMimeTypesAppendsSvgWhenSvgoIsAvailableAndNotConfigured(): void
    {
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->toolDetectionMock->method('isAvailable')->with('svgo')->willReturn(true);

        self::assertSame(['image/jpeg', 'image/svg+xml'], $this->subject->getSupportedMimeTypes());
    }

    #[Test]
    public function getSupportedMimeTypesOmitsSvgWhenSvgoIsNotAvailable(): void
    {
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->toolDetectionMock->method('isAvailable')->with('svgo')->willReturn(false);

        self::assertSame(['image/jpeg'], $this->subject->getSupportedMimeTypes());
    }

    #[Test]
    public function getSupportedMimeTypesDoesNotDuplicateSvgWhenAlreadyConfigured(): void
    {
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg', 'image/svg+xml']);
        $this->toolDetectionMock->method('isAvailable')->with('svgo')->willReturn(true);

        self::assertSame(['image/jpeg', 'image/svg+xml'], $this->subject->getSupportedMimeTypes());
    }

    #[Test]
    public function compressCompressesSvgWhenSvgoIsDetectedEvenWithoutMimeTypeConfiguration(): void
    {
        $tmpFile = $this->createTmpFile('<svg></svg>', '.svg');

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->toolDetectionMock->method('isAvailable')->with('svgo')->willReturn(true);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['svgo'])->willReturn('svgo');
        $this->toolDetectionMock->method('getToolPath')->with('svgo')->willReturn('/usr/bin/true');

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.svg');
        $fileMock->method('getMimeType')->willReturn('image/svg+xml');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getUid')->willReturn(101);
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getDriverType')->willReturn('Local');
        $fileMock->method('getStorage')->willReturn($storageMock);

        $indexerMock = $this->createMock(Indexer::class);
        GeneralUtility::addInstance(Indexer::class, $indexerMock);

        $this->fileRepositoryMock->expects(self::once())->method('updateCompressionStatus')->with(101, true);

        $this->subject->compress($fileMock);
    }

    #[Test]
    public function compressSkipsSvgWhenSvgoIsNotDetectedAndNotConfigured(): void
    {
        $tmpFile = $this->createTmpFile('<svg></svg>', '.svg');

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->toolDetectionMock->method('isAvailable')->with('svgo')->willReturn(false);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.svg');
        $fileMock->method('getMimeType')->willReturn('image/svg+xml');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->expects(self::never())->method('getUid');

        $this->fileRepositoryMock->expects(self::never())->method('updateCompressionStatus');

        $this->subject->compress($fileMock);
    }

    #[Test]
    public function executeOptimizationReturnsFalseWhenProcessTimesOut(): void
    {
        // A tool that ignores its arguments and just sleeps past a near-zero
        // timeout must be treated as a failed optimization, not left to hang.
        $sleepScript = $this->createExecutableSleepScript();

        $this->toolDetectionMock
            ->method('getToolPath')
            ->with('gifsicle')
            ->willReturn($sleepScript);
        $this->extensionConfigurationMock->method('getCommandTimeout')->willReturn(1);

        self::assertFalse($this->invokeExecuteOptimization('gifsicle', '/tmp/example.gif'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unsuitableWebpProvider(): array
    {
        return [
            'lossy' => ['lossy', 'lossy WebP is not re-encoded'],
            'animated' => ['animated', 'animated WebP is not supported'],
        ];
    }

    /**
     * @return array<string, array{int}>
     */
    public static function pngquantNothingToDoExitCodeProvider(): array
    {
        return [
            'result larger than the input (98)' => [98],
            'quality not reachable (99)' => [99],
        ];
    }

    #[Test]
    #[DataProvider('unsuitableWebpProvider')]
    public function compressSkipsAndRecordsAWebpThatCwebpWouldDamageOrCannotHandle(string $kind, string $reason): void
    {
        $tmpFile = $this->createTmpWebpFile($kind);
        $original = file_get_contents($tmpFile);

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/webp']);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['cwebp'])->willReturn('cwebp');
        $this->toolDetectionMock->expects(self::never())->method('getToolPath');

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getUid')->willReturn(7);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.webp');
        $fileMock->method('getMimeType')->willReturn('image/webp');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getStorage')->willReturn($this->createLocalStorageMock());

        $this->fileRepositoryMock->expects(self::once())->method('updateCompressionSkipped')->with(7, self::stringContains($reason));
        $this->backupServiceMock->expects(self::once())->method('dropBackupOfOtherContent')->with(7, $tmpFile);
        $this->fileRepositoryMock->expects(self::never())->method('updateCompressionStatus');

        self::assertSame(CompressionOutcome::Skipped, $this->subject->compress($fileMock));
        self::assertSame($original, file_get_contents($tmpFile));
    }

    #[Test]
    public function compressProcessedFilesMarksAWebpCwebpWouldDamageAsDoneWithoutAnError(): void
    {
        $tmpFile = $this->createTmpWebpFile('lossy');
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getConfiguration')->willReturn(['basePath' => '']);
        $storageMock->method('getDriverType')->willReturn('Local');

        $this->fileProcessedRepositoryMock->method('findStorageId')->with(5)->willReturn(1);
        $this->storageRepositoryMock->method('getStorageObject')->with(1)->willReturn($storageMock);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['cwebp'])->willReturn('cwebp');
        $this->toolDetectionMock->expects(self::never())->method('getToolPath');
        $this->fileProcessedRepositoryMock->expects(self::once())->method('updateCompressState')->with(5);

        $this->subject->compressProcessedFiles([['uid' => 5, 'identifier' => basename($tmpFile)]]);
    }

    #[Test]
    public function buildCommandKeepsALosslessWebpLosslessAndIgnoresTheQualitySetting(): void
    {
        $tmpFile = $this->createTmpWebpFile('lossless');

        self::assertSame(
            ['/usr/bin/cwebp', '-lossless', '-z', '9', '-exact', '-metadata', 'all', $tmpFile, '-o', $tmpFile],
            $this->invokeBuildCommand('cwebp', '/usr/bin/cwebp', $tmpFile, 60),
        );
    }

    #[Test]
    #[DataProvider('pngquantNothingToDoExitCodeProvider')]
    public function executeOptimizationTreatsPngquantsSkipExitCodesAsNothingToDoNotAsAFailure(int $exitCode): void
    {
        $this->toolDetectionMock->method('getToolPath')->with('pngquant')->willReturn($this->createToolScript('exit '.$exitCode));

        self::assertTrue($this->invokeExecuteOptimization('pngquant', '/tmp/example.png'));
    }

    #[Test]
    public function executeOptimizationStillTreatsOtherPngquantExitCodesAsAFailure(): void
    {
        $this->toolDetectionMock->method('getToolPath')->with('pngquant')->willReturn($this->createToolScript('exit 1'));

        self::assertFalse($this->invokeExecuteOptimization('pngquant', '/tmp/example.png'));
    }

    #[Test]
    public function optimizePngKeepsTheSmallestResultOfAllAvailableTools(): void
    {
        $tmpFile = $this->createTmpFile('original-bytes-that-are-long', '.png');
        $this->arrangePngTools(optipng: 'printf AAAA > "$last"', pngquant: 'printf B > "$last"');

        $tool = 'optipng';

        self::assertTrue($this->invokeOptimizePng($tmpFile, $tool));
        self::assertSame('B', file_get_contents($tmpFile));
        self::assertSame('pngquant', $tool);
        self::assertSame([], glob($tmpFile.'.*'));
    }

    #[Test]
    public function optimizePngKeepsTheLosslessResultWhenItIsSmaller(): void
    {
        $tmpFile = $this->createTmpFile('original-bytes-that-are-long', '.png');
        $this->arrangePngTools(optipng: 'printf A > "$last"', pngquant: 'printf BBBB > "$last"');

        $tool = 'pngquant';

        self::assertTrue($this->invokeOptimizePng($tmpFile, $tool));
        self::assertSame('A', file_get_contents($tmpFile));
        self::assertSame('optipng', $tool);
    }

    #[Test]
    public function optimizePngUsesTheOtherToolWhenPngquantSkipsTheFile(): void
    {
        $tmpFile = $this->createTmpFile('original-bytes-that-are-long', '.png');
        $this->arrangePngTools(optipng: 'printf A > "$last"', pngquant: 'exit 99');

        $tool = 'optipng';

        self::assertTrue($this->invokeOptimizePng($tmpFile, $tool));
        self::assertSame('A', file_get_contents($tmpFile));
    }

    #[Test]
    public function optimizePngLeavesTheFileAloneWhenNoToolFindsAnythingSmaller(): void
    {
        $tmpFile = $this->createTmpFile('original-bytes-that-are-long', '.png');
        $this->arrangePngTools(optipng: 'exit 0', pngquant: 'exit 98');

        $tool = 'optipng';

        self::assertTrue($this->invokeOptimizePng($tmpFile, $tool));
        self::assertSame('original-bytes-that-are-long', file_get_contents($tmpFile));
        self::assertSame([], glob($tmpFile.'.*'));
    }

    #[Test]
    public function optimizePngFailsWhenEveryToolFails(): void
    {
        $tmpFile = $this->createTmpFile('original-bytes-that-are-long', '.png');
        $this->arrangePngTools(optipng: 'exit 1', pngquant: 'exit 1');

        $tool = 'optipng';

        self::assertFalse($this->invokeOptimizePng($tmpFile, $tool));
        self::assertSame('original-bytes-that-are-long', file_get_contents($tmpFile));
        self::assertSame([], glob($tmpFile.'.*'));
    }

    #[Test]
    public function supportsPngOnlyWhenAToolThatMayRunIsInstalled(): void
    {
        $this->extensionConfigurationMock->method('isLossyPngAllowed')->willReturn(false);
        $this->toolDetectionMock->method('isAvailable')->willReturnCallback(static fn (string $tool): bool => 'pngquant' === $tool);

        self::assertFalse($this->subject->supports('image/png'));
    }

    #[Test]
    public function optimizePngRemovesItsCopiesForAFileNameWithGlobCharactersAndLeavesNeighboursAlone(): void
    {
        $directory = sys_get_temp_dir().'/ltc_dir_'.bin2hex(random_bytes(4));
        mkdir($directory);
        $path = $directory.'/logo[2x]*.png';
        $neighbour = $path.'.other.png';
        file_put_contents($path, 'original-bytes-that-are-long');
        file_put_contents($neighbour, 'not ours');
        $this->arrangePngTools(optipng: 'printf A > "$last"', pngquant: 'exit 1');

        $tool = 'optipng';
        $this->invokeOptimizePng($path, $tool);

        $remaining = array_values(array_diff((array) scandir($directory), ['.', '..']));
        sort($remaining);
        array_map(unlink(...), [$path, $neighbour]);
        rmdir($directory);

        self::assertSame(['logo[2x]*.png', 'logo[2x]*.png.other.png'], $remaining);
    }

    #[Test]
    public function optimizePngNeverRunsPngquantWhenLossyOutputIsDisabled(): void
    {
        $tmpFile = $this->createTmpFile('original-bytes-that-are-long', '.png');
        $this->extensionConfigurationMock->method('isLossyPngAllowed')->willReturn(false);
        $this->toolDetectionMock->method('isAvailable')->willReturn(true);
        $this->toolDetectionMock->expects(self::once())->method('getToolPath')->with('optipng')->willReturn($this->createToolScript('printf A > "$last"'));

        $tool = 'optipng';

        self::assertTrue($this->invokeOptimizePng($tmpFile, $tool));
        self::assertSame('A', file_get_contents($tmpFile));
    }

    #[Test]
    public function compressRecordsTheToolThatProducedTheSmallestPng(): void
    {
        $tmpFile = $this->createTmpFile('original-bytes-that-are-long', '.png');
        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/png']);
        $this->extensionConfigurationMock->method('getPngQuality')->willReturn(85);
        $this->extensionConfigurationMock->method('getMinimumSavingPercent')->willReturn(5);
        $this->toolDetectionMock->method('getFirstAvailable')->with(['optipng', 'pngquant'])->willReturn('optipng');
        $this->arrangePngTools(optipng: 'printf AAAA > "$last"', pngquant: 'printf B > "$last"');

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.png');
        $fileMock->method('getMimeType')->willReturn('image/png');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getUid')->willReturn(99);
        $fileMock->method('getStorage')->willReturn($this->createLocalStorageMock());
        GeneralUtility::addInstance(Indexer::class, $this->createMock(Indexer::class));

        $this->fileRepositoryMock->expects(self::once())->method('updateCompressionStatus')
            ->with(99, true, '', 'local-tools', 'pngquant', 28, 1);

        self::assertSame(CompressionOutcome::Compressed, $this->subject->compress($fileMock));
    }

    /**
     * @return array<string, array{int, string, int}>
     */
    public static function lossyMarginProvider(): array
    {
        return [
            'lossy a byte smaller loses against the lossless result' => [99, 'optipng', 100],
            'lossy one byte short of the margin loses' => [96, 'optipng', 100],
            'lossy exactly at the margin wins' => [95, 'pngquant', 95],
            'lossy clearly smaller wins' => [90, 'pngquant', 90],
        ];
    }

    #[Test]
    #[DataProvider('lossyMarginProvider')]
    public function optimizePngPrefersTheLosslessResultUnlessTheLossyOneIsMeaningfullySmaller(int $lossySize, string $expectedWinner, int $expectedSize): void
    {
        $tmpFile = $this->createTmpFile(str_repeat('o', 200), '.png');
        $this->extensionConfigurationMock->method('getMinimumSavingPercent')->willReturn(5);
        $this->arrangePngTools(optipng: 'head -c 100 /dev/zero > "$last"', pngquant: 'head -c '.$lossySize.' /dev/zero > "$last"');

        $tool = 'optipng';

        self::assertTrue($this->invokeOptimizePng($tmpFile, $tool));
        self::assertSame($expectedWinner, $tool);
        self::assertSame($expectedSize, strlen((string) file_get_contents($tmpFile)));
    }

    #[Test]
    public function optimizePngIgnoresALosslessResultThatWillBeRejectedForTooLittleSaving(): void
    {
        $tmpFile = $this->createTmpFile(str_repeat('o', 1000), '.png');
        $this->extensionConfigurationMock->method('getMinimumSavingPercent')->willReturn(5);
        // optipng saves 4 percent, below the minimum, pngquant saves 8 percent.
        $this->arrangePngTools(optipng: 'head -c 960 /dev/zero > "$last"', pngquant: 'head -c 920 /dev/zero > "$last"');

        $tool = 'optipng';

        self::assertTrue($this->invokeOptimizePng($tmpFile, $tool));
        self::assertSame('pngquant', $tool);
        self::assertSame(920, strlen((string) file_get_contents($tmpFile)));
    }

    #[Test]
    public function optimizePngRequiresTheMarginAgainstTheOriginalWhenNoLosslessToolHelped(): void
    {
        $tmpFile = $this->createTmpFile(str_repeat('o', 200), '.png');
        $this->extensionConfigurationMock->method('getMinimumSavingPercent')->willReturn(5);
        $this->arrangePngTools(optipng: 'exit 0', pngquant: 'head -c 195 /dev/zero > "$last"');

        $tool = 'optipng';

        self::assertTrue($this->invokeOptimizePng($tmpFile, $tool));
        self::assertSame(200, strlen((string) file_get_contents($tmpFile)));
    }

    private function createExecutableSleepScript(): string
    {
        $script = sys_get_temp_dir().'/ltc_sleep_'.bin2hex(random_bytes(8)).'.sh';
        file_put_contents($script, "#!/bin/sh\nsleep 5\n");
        chmod($script, 0o755);
        $this->tmpFiles[] = $script;

        return $script;
    }

    private function createTmpFile(string $content, string $suffix = '.jpg'): string
    {
        $tmpFile = sys_get_temp_dir().'/ltc_'.bin2hex(random_bytes(8)).$suffix;
        file_put_contents($tmpFile, $content);
        $this->tmpFiles[] = $tmpFile;

        return $tmpFile;
    }

    private function arrangePngTools(string $optipng, string $pngquant): void
    {
        $this->extensionConfigurationMock->method('isLossyPngAllowed')->willReturn(true);
        $this->toolDetectionMock->method('isAvailable')->willReturn(true);
        $this->toolDetectionMock->method('getToolPath')->willReturnMap([
            ['optipng', $this->createToolScript($optipng)],
            ['pngquant', $this->createToolScript($pngquant)],
        ]);
    }

    private function invokeOptimizePng(string $path, string &$tool): bool
    {
        $method = new ReflectionMethod($this->subject, 'optimizePng');
        $arguments = [$path, null, &$tool];

        return (bool) $method->invokeArgs($this->subject, $arguments);
    }

    /**
     * A tool stand-in. Its body sees the file the tool would process as "$last".
     */
    private function createToolScript(string $body): string
    {
        $scriptPath = sys_get_temp_dir().'/ltc_tool_'.bin2hex(random_bytes(8)).'.sh';
        file_put_contents($scriptPath, "#!/bin/sh\nfor last; do :; done\n".$body."\n");
        chmod($scriptPath, 0o755);
        $this->tmpFiles[] = $scriptPath;

        return $scriptPath;
    }

    /**
     * Creates a fake tool binary that records the arguments it was invoked
     * with instead of actually processing anything, so a test can assert on
     * the exact command line CommandUtility::exec() ran (e.g. the quality
     * flag), not just the tool's exit code.
     *
     * @return array{script: string, output: string}
     */
    private function createRecordingScript(): array
    {
        $scriptPath = sys_get_temp_dir().'/ltc_record_'.bin2hex(random_bytes(8)).'.sh';
        $outputPath = $scriptPath.'.out';
        file_put_contents($scriptPath, "#!/bin/sh\necho \"\$@\" > ".escapeshellarg($outputPath)."\nexit 0\n");
        chmod($scriptPath, 0o755);
        $this->tmpFiles[] = $scriptPath;
        $this->tmpFiles[] = $outputPath;

        return ['script' => $scriptPath, 'output' => $outputPath];
    }

    private function createTmpWebpFile(string $kind): string
    {
        $tmpFile = sys_get_temp_dir().'/ltc_'.bin2hex(random_bytes(8)).'.webp';
        $image = imagecreatetruecolor(8, 8);

        if ('animated' === $kind) {
            // Header only: the VP8X animation flag is what the detection reads.
            file_put_contents($tmpFile, 'RIFF'.pack('V', 22).'WEBPVP8X'.pack('V', 10)."\x02\0\0\0".str_repeat("\0", 6));
        } else {
            imagewebp($image, $tmpFile, 'lossless' === $kind ? \IMG_WEBP_LOSSLESS : 80);
        }

        imagedestroy($image);
        $this->tmpFiles[] = $tmpFile;

        return $tmpFile;
    }

    /**
     * Creates a genuine, tiny JPEG file so mime_content_type() reliably
     * detects it as "image/jpeg" (content-based, not extension-based).
     */
    private function createTmpJpegFile(): string
    {
        $tmpFile = sys_get_temp_dir().'/ltc_'.bin2hex(random_bytes(8)).'.jpg';
        $image = imagecreatetruecolor(1, 1);
        imagejpeg($image, $tmpFile);
        imagedestroy($image);
        $this->tmpFiles[] = $tmpFile;

        return $tmpFile;
    }

    private function createLocalStorageMock(): ResourceStorage&MockObject
    {
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getDriverType')->willReturn('Local');

        return $storageMock;
    }

    private function invokeExecuteOptimization(string $tool, string $filePath): bool
    {
        $method = new ReflectionMethod($this->subject, 'executeOptimization');

        /** @var bool $result */
        $result = $method->invoke($this->subject, $tool, $filePath);

        return $result;
    }

    private function invokeBuildStoragePath(string $publicPath, string $basePath, string $identifier): ?string
    {
        $method = new ReflectionMethod($this->subject, 'buildStoragePath');

        /** @var string|null $result */
        $result = $method->invoke($this->subject, $publicPath, $basePath, $identifier);

        return $result;
    }

    private function invokeIsMimeTypeSupported(string $mimeType): bool
    {
        $method = new ReflectionMethod($this->subject, 'isMimeTypeSupported');

        /** @var bool $result */
        $result = $method->invoke($this->subject, $mimeType);

        return $result;
    }

    private function invokeGetBestToolForMimeType(string $mimeType): ?string
    {
        $method = new ReflectionMethod($this->subject, 'getBestToolForMimeType');

        /** @var string|null $result */
        $result = $method->invoke($this->subject, $mimeType);

        return $result;
    }

    /**
     * @return array<int, string>
     */
    private function invokeBuildCommand(string $tool, string $toolPath, string $filePath, ?int $qualityOverride = null): array
    {
        $method = new ReflectionMethod($this->subject, 'buildCommand');

        /** @var array<int, string> $result */
        $result = $method->invoke($this->subject, $tool, $toolPath, $filePath, $qualityOverride);

        return $result;
    }
}
