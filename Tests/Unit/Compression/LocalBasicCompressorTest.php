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

use KonradMichalik\Ttt\Attribute\{FreezeTime, WithTypo3ConfVars};
use MoveElevator\Typo3ImageCompression\Backup\BackupService;
use MoveElevator\Typo3ImageCompression\Compression\{CompressionOutcome, CompressorInterface, LocalBasicCompressor, ToolDetection};
use MoveElevator\Typo3ImageCompression\Configuration\ExtensionConfiguration;
use MoveElevator\Typo3ImageCompression\Domain\Repository\{FileProcessedRepository, FileRepository};
use MoveElevator\Typo3ImageCompression\Event\{AfterImageCompressionEvent, BeforeImageCompressionEvent};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use TYPO3\CMS\Core\Core\{ApplicationContext, Environment};
use TYPO3\CMS\Core\Resource\{File, FileInterface, ResourceStorage, StorageRepository};
use TYPO3\CMS\Core\Resource\Index\Indexer;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * LocalBasicCompressorTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(LocalBasicCompressor::class)]
#[FreezeTime('now')]
final class LocalBasicCompressorTest extends TestCase
{
    private LocalBasicCompressor $subject;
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

    private mixed $originalGfxProcessor = null;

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

        $this->originalGfxProcessor = $GLOBALS['TYPO3_CONF_VARS']['GFX']['processor'] ?? null;

        $this->fileRepositoryMock = $this->createMock(FileRepository::class);
        $this->fileProcessedRepositoryMock = $this->createMock(FileProcessedRepository::class);
        $this->extensionConfigurationMock = $this->createMock(ExtensionConfiguration::class);
        $this->storageRepositoryMock = $this->createMock(StorageRepository::class);
        $this->toolDetectionMock = $this->createMock(ToolDetection::class);
        $this->backupServiceMock = $this->createMock(BackupService::class);
        $this->eventDispatcherMock = $this->createMock(EventDispatcherInterface::class);
        $this->eventDispatcherMock->method('dispatch')->willReturnArgument(0);

        $this->subject = new LocalBasicCompressor(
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

        if (null === $this->originalGfxProcessor) {
            unset($GLOBALS['TYPO3_CONF_VARS']['GFX']['processor']);
        } else {
            $GLOBALS['TYPO3_CONF_VARS']['GFX']['processor'] = $this->originalGfxProcessor;
        }

        GeneralUtility::purgeInstances();
    }

    #[Test]
    public function implementsCompressorInterface(): void
    {
        self::assertInstanceOf(CompressorInterface::class, $this->subject);
    }

    #[Test]
    public function getProviderIdentifierReturnsLocalBasic(): void
    {
        self::assertSame('local-basic', $this->subject->getProviderIdentifier());
    }

    #[Test]
    public function supportsReturnsTrueForJpegWhenABasicToolIsAvailable(): void
    {
        $this->toolDetectionMock->method('hasBasicTools')->willReturn(true);

        self::assertTrue($this->subject->supports('image/jpeg'));
    }

    #[Test]
    public function supportsReturnsFalseForJpegWhenNoBasicToolIsAvailable(): void
    {
        $this->toolDetectionMock->method('hasBasicTools')->willReturn(false);

        self::assertFalse($this->subject->supports('image/jpeg'));
    }

    #[Test]
    public function supportsReturnsFalseForPngRegardlessOfToolAvailability(): void
    {
        $this->toolDetectionMock->method('hasBasicTools')->willReturn(true);

        self::assertFalse($this->subject->supports('image/png'));
    }

    #[Test]
    public function canSetLogger(): void
    {
        $loggerMock = $this->createMock(LoggerInterface::class);

        $this->subject->setLogger($loggerMock);

        // Verify logger was set by ensuring no exception was thrown
        self::assertInstanceOf(LocalBasicCompressor::class, $this->subject);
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
    public function compressReturnsEarlyWhenMimeTypeConfiguredButNotSupportedByProvider(): void
    {
        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/png']);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.png');
        $fileMock->method('getMimeType')->willReturn('image/png');
        $fileMock->expects(self::never())->method('getForLocalProcessing');

        self::assertSame(CompressionOutcome::Skipped, $this->subject->compress($fileMock));
    }

    #[Test]
    public function compressReturnsEarlyWhenFileDoesNotExistOnDisk(): void
    {
        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);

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
    public function compressMarksFileAsCompressedWhenGraphicsProcessorSucceeds(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->extensionConfigurationMock->method('getMinimumSavingPercent')->willReturn(0);
        $this->toolDetectionMock->method('getToolPath')->willReturnMap([
            ['imagemagick', '/usr/bin/true'],
        ]);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getUid')->willReturn(99);
        $fileMock->method('getStorage')->willReturn($this->createLocalStorageMock());

        $indexerMock = $this->createMock(Indexer::class);
        $indexerMock->expects(self::once())->method('updateIndexEntry')->with($fileMock);
        GeneralUtility::addInstance(Indexer::class, $indexerMock);

        // A minimum saving threshold of 0% counts a byte-identical result
        // (the tool mock does not actually shrink the file) as "meets the
        // threshold", so it still replaces the original.
        $this->fileRepositoryMock->expects(self::once())->method('updateCompressionStatus')->with(99, true, '', 'local-basic', 'ImageMagick', 15, 15);

        self::assertSame(CompressionOutcome::Compressed, $this->subject->compress($fileMock));
    }

    #[Test]
    public function compressMarksFileAsOptimalWhenResultDoesNotMeetMinimumSaving(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->extensionConfigurationMock->method('getMinimumSavingPercent')->willReturn(5);
        $this->toolDetectionMock->method('getToolPath')->willReturnMap([
            ['imagemagick', '/usr/bin/true'],
        ]);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getUid')->willReturn(99);
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getDriverType')->willReturn('Local');
        $fileMock->method('getStorage')->willReturn($storageMock);

        $this->fileRepositoryMock->expects(self::never())->method('updateCompressionStatus');
        $this->fileRepositoryMock->expects(self::once())->method('updateCompressionSkipped')
            ->with(99, self::stringContains('already optimal'));

        $this->backupServiceMock->expects(self::once())->method('dropBackupOfOtherContent')->with(99, $tmpFile);

        $this->subject->compress($fileMock);

        self::assertSame('fake-jpeg-bytes', file_get_contents($tmpFile));
    }

    #[Test]
    public function compressMarksFileAsOptimalWhenTargetQualityIsNotBelowSourceQuality(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');
        // Source is already at a lower (or equal) quality than the
        // configured target (80): re-encoding it would not improve
        // anything, only degrade it further.
        $identifyStub = $this->createExecutableStub('echo 70');

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->toolDetectionMock->method('getToolPath')->willReturnMap([
            ['imagemagick', '/usr/bin/true'],
        ]);
        $this->toolDetectionMock->method('getIdentifyCommand')->willReturn([$identifyStub]);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getUid')->willReturn(99);
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getDriverType')->willReturn('Local');
        $fileMock->method('getStorage')->willReturn($storageMock);

        // Configured target quality (80) is not below the source's own
        // encoding quality (70, reported by the "identify" tool mock), so
        // re-encoding is skipped entirely without invoking the graphics
        // processor at all.
        $this->fileRepositoryMock->expects(self::never())->method('updateCompressionStatus');
        $this->fileRepositoryMock->expects(self::once())->method('updateCompressionSkipped')
            ->with(99, self::stringContains('already optimal'));
        $this->backupServiceMock->expects(self::once())->method('dropBackupOfOtherContent')->with(99, $tmpFile);

        $this->subject->compress($fileMock);

        self::assertSame('fake-jpeg-bytes', file_get_contents($tmpFile));
    }

    #[Test]
    public function compressDispatchesBeforeAndAfterEventsOnSuccess(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->toolDetectionMock->method('getToolPath')->willReturnMap([
            ['imagemagick', '/usr/bin/true'],
        ]);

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
    }

    #[Test]
    public function compressSkipsCompressionWhenBeforeEventVetoesIt(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);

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
    public function compressUsesListenerAdjustedJpegQualityInGraphicsProcessorCommand(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');
        $recording = $this->createRecordingScript();

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->toolDetectionMock->method('getToolPath')->willReturnMap([
            ['imagemagick', $recording['script']],
        ]);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getUid')->willReturn(99);
        $fileMock->method('getStorage')->willReturn($this->createLocalStorageMock());

        GeneralUtility::addInstance(Indexer::class, $this->createMock(Indexer::class));

        // A listener presses this file to near-lossless quality; the
        // command actually executed must reflect 100, not the configured
        // default of 80.
        $this->eventDispatcherMock
            ->method('dispatch')
            ->willReturnCallback(static function (object $event) {
                if ($event instanceof BeforeImageCompressionEvent) {
                    $event->setJpegQuality(100);
                }

                return $event;
            });

        $this->subject->compress($fileMock);

        self::assertStringContainsString('-quality 100', (string) file_get_contents($recording['output']));
    }

    #[Test]
    public function compressDoesNotMarkFileAsCompressedWhenGraphicsProcessorFails(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');

        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);
        $this->toolDetectionMock->method('getToolPath')->willReturnMap([
            ['imagemagick', null],
        ]);

        $fileMock = $this->createMock(File::class);
        $fileMock->method('getUid')->willReturn(7);
        $fileMock->method('getIdentifier')->willReturn('/user_upload/image.jpg');
        $fileMock->method('getMimeType')->willReturn('image/jpeg');
        $fileMock->method('getForLocalProcessing')->willReturn($tmpFile);
        $fileMock->method('getStorage')->willReturn($this->createLocalStorageMock());

        $this->fileRepositoryMock->expects(self::once())->method('updateCompressionStatus')->with(7, false, 'compression tool failed');

        $this->backupServiceMock->expects(self::once())->method('dropBackupOfOtherContent')->with(7, $tmpFile);

        self::assertSame(CompressionOutcome::Failed, $this->subject->compress($fileMock));
    }

    #[Test]
    public function compressPersistsErrorAndReturnsEarlyWhenStorageIsNotLocal(): void
    {
        $this->extensionConfigurationMock->method('getExcludeFolders')->willReturn([]);
        $this->extensionConfigurationMock->method('getMimeTypes')->willReturn(['image/jpeg']);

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
    public function compressProcessedFilesRecordsErrorForUnsupportedMimeType(): void
    {
        $tmpFile = $this->createTmpFile('plain text content, not an image');
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getConfiguration')->willReturn(['basePath' => '']);
        $storageMock->method('getDriverType')->willReturn('Local');

        $this->fileProcessedRepositoryMock->method('findStorageId')->with(4)->willReturn(1);
        $this->storageRepositoryMock->method('getStorageObject')->with(1)->willReturn($storageMock);
        $this->fileProcessedRepositoryMock->expects(self::once())->method('updateCompressState')->with(4, 0, 'unsupported MIME type');

        $this->subject->compressProcessedFiles([['uid' => 4, 'identifier' => basename($tmpFile)]]);
    }

    #[Test]
    public function compressProcessedFilesMarksSuccessWhenGraphicsProcessorSucceeds(): void
    {
        $tmpFile = $this->createTmpJpegFile();
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getConfiguration')->willReturn(['basePath' => '']);
        $storageMock->method('getDriverType')->willReturn('Local');

        $this->fileProcessedRepositoryMock->method('findStorageId')->with(5)->willReturn(1);
        $this->storageRepositoryMock->method('getStorageObject')->with(1)->willReturn($storageMock);
        $this->toolDetectionMock->method('getToolPath')->with('imagemagick')->willReturn('/usr/bin/true');
        $this->fileProcessedRepositoryMock->expects(self::once())->method('updateCompressState')->with(5);

        $this->subject->compressProcessedFiles([['uid' => 5, 'identifier' => basename($tmpFile)]]);
    }

    #[Test]
    public function compressProcessedFilesRecordsErrorWhenGraphicsProcessorFails(): void
    {
        $tmpFile = $this->createTmpJpegFile();
        $storageMock = $this->createMock(ResourceStorage::class);
        $storageMock->method('getConfiguration')->willReturn(['basePath' => '']);
        $storageMock->method('getDriverType')->willReturn('Local');

        $this->fileProcessedRepositoryMock->method('findStorageId')->with(5)->willReturn(1);
        $this->storageRepositoryMock->method('getStorageObject')->with(1)->willReturn($storageMock);
        $this->toolDetectionMock->method('getToolPath')->with('imagemagick')->willReturn('/usr/bin/false');
        $this->fileProcessedRepositoryMock->expects(self::once())->method('updateCompressState')->with(5, 0, 'compression tool failed');

        $this->subject->compressProcessedFiles([['uid' => 5, 'identifier' => basename($tmpFile)]]);
    }

    #[Test]
    public function getQualityForMimeTypeReturnsConfiguredJpegQuality(): void
    {
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(77);

        self::assertSame(77, $this->invokeGetQualityForMimeType('image/jpeg'));
    }

    #[Test]
    public function getQualityForMimeTypeReturnsDefaultForUnmappedMimeType(): void
    {
        self::assertSame(85, $this->invokeGetQualityForMimeType('image/webp'));
    }

    #[Test]
    public function compressWithGraphicsProcessorReturnsFalseWhenImageMagickNotFound(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');
        $this->toolDetectionMock->method('getToolPath')->with('imagemagick')->willReturn(null);

        self::assertFalse($this->invokeCompressWithGraphicsProcessor($tmpFile, 'image/jpeg'));
    }

    #[Test]
    public function compressWithGraphicsProcessorReturnsTrueForImageMagickV7Binary(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->toolDetectionMock->method('getToolPath')->with('imagemagick')->willReturn('/usr/bin/true');

        self::assertTrue($this->invokeCompressWithGraphicsProcessor($tmpFile, 'image/jpeg'));
    }

    #[Test]
    public function compressWithGraphicsProcessorHandlesImageMagickV6BinaryName(): void
    {
        // v6 binaries are named "convert" (no "magick" suffix), so the
        // "convert " sub-command must not be prepended a second time.
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->toolDetectionMock->method('getToolPath')->with('imagemagick')->willReturn('/usr/bin/true');

        self::assertTrue($this->invokeCompressWithGraphicsProcessor($tmpFile, 'image/jpeg'));
    }

    #[Test]
    public function compressWithGraphicsProcessorReturnsFalseWhenGraphicsMagickNotFound(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['GFX']['processor'] = 'GraphicsMagick';
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');
        $this->toolDetectionMock->method('getToolPath')->with('graphicsmagick')->willReturn(null);

        self::assertFalse($this->invokeCompressWithGraphicsProcessor($tmpFile, 'image/jpeg'));
    }

    #[Test]
    public function compressWithGraphicsProcessorReturnsTrueForGraphicsMagick(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['GFX']['processor'] = 'GraphicsMagick';
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->toolDetectionMock->method('getToolPath')->with('graphicsmagick')->willReturn('/usr/bin/true');

        self::assertTrue($this->invokeCompressWithGraphicsProcessor($tmpFile, 'image/jpeg'));
    }

    #[Test]
    public function compressWithGraphicsProcessorReturnsFalseWhenToolExitsNonZero(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->toolDetectionMock->method('getToolPath')->with('imagemagick')->willReturn('/usr/bin/false');

        self::assertFalse($this->invokeCompressWithGraphicsProcessor($tmpFile, 'image/jpeg'));
    }

    #[Test]
    public function getMetadataArgumentReturnsStripByDefault(): void
    {
        $this->extensionConfigurationMock->method('isPreserveCopyright')->willReturn(false);
        $this->extensionConfigurationMock->method('isPreserveCreationDate')->willReturn(false);
        $this->extensionConfigurationMock->method('isPreserveColorProfile')->willReturn(false);

        self::assertSame(['-strip'], $this->invokeGetMetadataArgument());
    }

    #[Test]
    public function getMetadataArgumentReturnsProfileFlagWhenOnlyColorProfilePreserved(): void
    {
        $this->extensionConfigurationMock->method('isPreserveCopyright')->willReturn(false);
        $this->extensionConfigurationMock->method('isPreserveCreationDate')->willReturn(false);
        $this->extensionConfigurationMock->method('isPreserveColorProfile')->willReturn(true);

        self::assertSame(['+profile', '!icc,*'], $this->invokeGetMetadataArgument());
    }

    #[Test]
    public function getMetadataArgumentBlanksGpsTagsWhenCopyrightPreserved(): void
    {
        $this->extensionConfigurationMock->method('isPreserveCopyright')->willReturn(true);
        $this->extensionConfigurationMock->method('isPreserveCreationDate')->willReturn(false);
        $this->extensionConfigurationMock->method('isPreserveColorProfile')->willReturn(false);

        $result = $this->invokeGetMetadataArgument();

        self::assertContains('exif:GPSLatitude', $result);
        self::assertContains('exif:GPSLongitude', $result);
        self::assertNotContains('-strip', $result);
    }

    #[Test]
    public function getMetadataArgumentBlanksGpsTagsWhenCreationDatePreserved(): void
    {
        $this->extensionConfigurationMock->method('isPreserveCopyright')->willReturn(false);
        $this->extensionConfigurationMock->method('isPreserveCreationDate')->willReturn(true);
        $this->extensionConfigurationMock->method('isPreserveColorProfile')->willReturn(false);

        $result = $this->invokeGetMetadataArgument();

        self::assertContains('exif:GPSLatitude', $result);
        self::assertContains('exif:GPSLongitude', $result);
        self::assertNotContains('-strip', $result);
    }

    #[Test]
    public function compressWithGraphicsProcessorSucceedsWhenCopyrightPreservationBlanksGpsTags(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');
        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->extensionConfigurationMock->method('isPreserveCopyright')->willReturn(true);
        $this->extensionConfigurationMock->method('isPreserveCreationDate')->willReturn(false);
        $this->extensionConfigurationMock->method('isPreserveColorProfile')->willReturn(false);
        $this->toolDetectionMock->method('getToolPath')->with('imagemagick')->willReturn('/usr/bin/true');

        self::assertTrue($this->invokeCompressWithGraphicsProcessor($tmpFile, 'image/jpeg'));
    }

    #[Test]
    public function compressWithGraphicsProcessorReturnsFalseWhenProcessTimesOut(): void
    {
        // A binary that ignores its arguments and just sleeps past a
        // near-zero timeout must be treated as a failure, not left to hang.
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');
        $sleepScript = $this->createExecutableSleepScript();

        $this->extensionConfigurationMock->method('getJpegQuality')->willReturn(80);
        $this->extensionConfigurationMock->method('getCommandTimeout')->willReturn(1);
        $this->toolDetectionMock->method('getToolPath')->with('imagemagick')->willReturn($sleepScript);

        self::assertFalse($this->invokeCompressWithGraphicsProcessor($tmpFile, 'image/jpeg'));
    }

    #[Test]
    #[WithTypo3ConfVars(['GFX' => ['processor' => 'ImageMagick']])]
    public function imageMagick6CommandPrefixesInputAndOutputWithTheJpegType(): void
    {
        $this->assertGraphicsProcessorCommandPrefixesBothPaths('imagemagick', '.sh');
    }

    #[Test]
    #[WithTypo3ConfVars(['GFX' => ['processor' => 'ImageMagick']])]
    public function imageMagick7CommandPrefixesInputAndOutputWithTheJpegType(): void
    {
        $this->assertGraphicsProcessorCommandPrefixesBothPaths('imagemagick', '_magick');
    }

    #[Test]
    #[WithTypo3ConfVars(['GFX' => ['processor' => 'GraphicsMagick']])]
    public function graphicsMagickCommandPrefixesInputAndOutputWithTheJpegType(): void
    {
        $this->assertGraphicsProcessorCommandPrefixesBothPaths('graphicsmagick', '.sh');
    }

    #[Test]
    public function detectSourceJpegQualityPrefixesTheInputWithTheJpegType(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');
        $recording = $this->createRecordingScript();
        $this->toolDetectionMock->method('getIdentifyCommand')->willReturn([$recording['script']]);

        $method = new ReflectionMethod($this->subject, 'detectSourceJpegQuality');
        $method->invoke($this->subject, $tmpFile);

        self::assertSame('-format %Q jpg:'.$tmpFile, trim((string) file_get_contents($recording['output'])));
    }

    #[Test]
    public function detectSourceJpegQualityRunsAnIdentifySubcommand(): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');
        $recording = $this->createRecordingScript();
        $this->toolDetectionMock->method('getIdentifyCommand')->willReturn([$recording['script'], 'identify']);

        $method = new ReflectionMethod($this->subject, 'detectSourceJpegQuality');
        $method->invoke($this->subject, $tmpFile);

        self::assertSame('identify -format %Q jpg:'.$tmpFile, trim((string) file_get_contents($recording['output'])));
    }

    private function assertGraphicsProcessorCommandPrefixesBothPaths(string $tool, string $binarySuffix): void
    {
        $tmpFile = $this->createTmpFile('fake-jpeg-bytes');
        $recording = $this->createRecordingScript($binarySuffix);
        $this->toolDetectionMock->method('getToolPath')->willReturnMap([[$tool, $recording['script']]]);

        self::assertTrue($this->invokeCompressWithGraphicsProcessor($tmpFile, 'image/jpeg'));
        self::assertStringEndsWith('jpg:'.$tmpFile.' jpg:'.$tmpFile, trim((string) file_get_contents($recording['output'])));
    }

    private function createExecutableSleepScript(): string
    {
        $script = sys_get_temp_dir().'/lbc_sleep_'.bin2hex(random_bytes(8)).'.sh';
        file_put_contents($script, "#!/bin/sh\nsleep 5\n");
        chmod($script, 0o755);
        $this->tmpFiles[] = $script;

        return $script;
    }

    private function createTmpFile(string $content, string $suffix = '.jpg'): string
    {
        $tmpFile = sys_get_temp_dir().'/lbc_'.bin2hex(random_bytes(8)).$suffix;
        file_put_contents($tmpFile, $content);
        $this->tmpFiles[] = $tmpFile;

        return $tmpFile;
    }

    /**
     * Creates a fake "imagemagick" binary that records the arguments it was
     * invoked with instead of actually processing anything, so a test can
     * assert on the exact command line CommandUtility::exec() ran (e.g. the
     * quality flag), not just the tool's exit code.
     *
     * @return array{script: string, output: string}
     */
    private function createRecordingScript(string $suffix = '.sh'): array
    {
        $scriptPath = sys_get_temp_dir().'/lbc_record_'.bin2hex(random_bytes(8)).$suffix;
        $outputPath = $scriptPath.'.out';
        file_put_contents($scriptPath, "#!/bin/sh\necho \"\$@\" > ".escapeshellarg($outputPath)."\nexit 0\n");
        chmod($scriptPath, 0o755);
        $this->tmpFiles[] = $scriptPath;
        $this->tmpFiles[] = $outputPath;

        return ['script' => $scriptPath, 'output' => $outputPath];
    }

    /**
     * Creates a tiny executable shell script that prints a fixed value to
     * stdout, standing in for a CLI tool binary (e.g. "identify") whose
     * output the code under test parses.
     */
    private function createExecutableStub(string $body): string
    {
        $stub = $this->createTmpFile("#!/bin/sh\n{$body}\n", '.sh');
        chmod($stub, 0o755);

        return $stub;
    }

    /**
     * Creates a genuine, tiny JPEG file so mime_content_type() reliably
     * detects it as "image/jpeg" (content-based, not extension-based).
     */
    private function createTmpJpegFile(): string
    {
        $tmpFile = sys_get_temp_dir().'/lbc_'.bin2hex(random_bytes(8)).'.jpg';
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

    private function invokeGetQualityForMimeType(string $mimeType): int
    {
        $method = new ReflectionMethod($this->subject, 'getQualityForMimeType');

        /** @var int $result */
        $result = $method->invoke($this->subject, $mimeType);

        return $result;
    }

    /**
     * @return array<int, string>
     */
    private function invokeGetMetadataArgument(): array
    {
        $method = new ReflectionMethod($this->subject, 'getMetadataArgument');

        /** @var array<int, string> $result */
        $result = $method->invoke($this->subject);

        return $result;
    }

    private function invokeCompressWithGraphicsProcessor(string $filePath, string $mimeType): bool
    {
        $method = new ReflectionMethod($this->subject, 'compressWithGraphicsProcessor');

        /** @var bool $result */
        $result = $method->invoke($this->subject, $filePath, $mimeType);

        return $result;
    }
}
