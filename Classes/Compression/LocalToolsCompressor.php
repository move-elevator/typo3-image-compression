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

namespace MoveElevator\Typo3ImageCompression\Compression;

use MoveElevator\Typo3ImageCompression\Backup\BackupService;
use MoveElevator\Typo3ImageCompression\Configuration\ExtensionConfiguration;
use MoveElevator\Typo3ImageCompression\Domain\Repository\{FileProcessedRepository, FileRepository};
use MoveElevator\Typo3ImageCompression\Event\{AfterImageCompressionEvent, BeforeImageCompressionEvent};
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\{LoggerAwareInterface, LoggerAwareTrait};
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use TYPO3\CMS\Core\Resource\{File, FileInterface, ResourceStorage, StorageRepository};
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;

use function in_array;
use function sprintf;

/**
 * LocalToolsCompressor.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
class LocalToolsCompressor implements CompressorInterface, MimeTypeAwareInterface, LoggerAwareInterface, SingletonInterface
{
    use CompressorTrait;
    use FlashMessageTrait;
    use LoggerAwareTrait;

    private const PROVIDER_IDENTIFIER = 'local-tools';

    /**
     * Tool argument lists (file path is appended by buildCommand()).
     * Tools with configurable quality use getToolCommand() method instead.
     */
    private const TOOL_COMMANDS = [
        'optipng' => ['-o2', '-strip', 'all'],
        'gifsicle' => ['--batch', '-O2'],
        // svgo overwrites its input in place when no -o is given, same as every other tool here.
        'svgo' => ['--quiet'],
    ];

    /**
     * PNG tools whose result differs from the source picture.
     */
    private const LOSSY_PNG_TOOLS = ['pngquant'];

    private const PNGQUANT_SKIP_EXIT_CODES = [98, 99];

    /**
     * Maps MIME types to their preferred tools (in order of preference).
     */
    private const MIME_TYPE_TOOLS = [
        'image/jpeg' => ['jpegoptim'],
        'image/png' => ['optipng', 'pngquant'],
        'image/gif' => ['gifsicle'],
        'image/webp' => ['cwebp'],
        'image/svg+xml' => ['svgo'],
    ];

    public function __construct(
        protected readonly FileRepository $fileRepository,
        protected readonly FileProcessedRepository $fileProcessedRepository,
        protected readonly ExtensionConfiguration $extensionConfiguration,
        protected readonly StorageRepository $storageRepository,
        protected readonly ToolDetection $toolDetection,
        protected readonly BackupService $backupService,
        protected readonly EventDispatcherInterface $eventDispatcher,
    ) {}

    public function getProviderIdentifier(): string
    {
        return self::PROVIDER_IDENTIFIER;
    }

    /**
     * True only when a matching tool for the MIME type is actually installed,
     * not merely when one is theoretically mapped in {@see self::MIME_TYPE_TOOLS}.
     */
    public function supports(string $mimeType): bool
    {
        return null !== $this->getBestToolForMimeType($mimeType);
    }

    public function compress(File|FileInterface $file): CompressionOutcome
    {
        if (!$file instanceof File || $this->isFileInExcludeFolder($file)) {
            return CompressionOutcome::Skipped;
        }

        $mimeType = strtolower($file->getMimeType());

        // Check if MIME type is configured for compression
        if (!$this->isMimeTypeSupported($mimeType)) {
            return CompressionOutcome::Skipped;
        }

        $tool = $this->getBestToolForMimeType($mimeType);

        if (null === $tool) {
            $this->logger?->info('No suitable tool available for MIME type', [
                'mimeType' => $mimeType,
                'file' => $file->getIdentifier(),
            ]);

            return CompressionOutcome::Skipped;
        }

        if (!$this->isLocalStorage($file->getStorage())) {
            $this->rejectUnsupportedStorage($file);

            return CompressionOutcome::Failed;
        }

        $filePath = $this->getAbsoluteFilePath($file);

        if (!$this->isFileCompressibleOnDisk($file, $filePath)) {
            return CompressionOutcome::Failed;
        }

        if ($this->skipUnsuitableWebp($file, $tool, $filePath)) {
            return CompressionOutcome::Skipped;
        }

        $beforeEvent = new BeforeImageCompressionEvent(
            $file,
            self::PROVIDER_IDENTIFIER,
            $this->extensionConfiguration->getJpegQuality(),
            $this->extensionConfiguration->getPngQuality(),
            $this->extensionConfiguration->getWebpQuality(),
        );
        $this->eventDispatcher->dispatch($beforeEvent);

        if ($beforeEvent->isCompressionSkipped()) {
            return CompressionOutcome::Skipped;
        }

        $qualityOverride = $this->resolveQualityForMimeType($mimeType, $beforeEvent);
        $outcome = $this->compressToTempAndReplace(
            $file,
            $filePath,
            function (string $tempPath) use ($mimeType, &$tool, $qualityOverride): bool {
                return $this->optimize($mimeType, $tool, $tempPath, $qualityOverride);
            },
        );

        if (null === $outcome) {
            $this->markFileAsFailed($file, 'compression tool failed');

            return CompressionOutcome::Failed;
        }

        if (!$outcome['replaced']) {
            $compressInfo = $this->buildSkippedInfo(self::PROVIDER_IDENTIFIER, $outcome['originalSize'], $tool);
            $this->markFileAsOptimal($file, $compressInfo);
            $this->logger?->info('Image already optimal, kept original', [
                'file' => $file->getIdentifier(),
                'tool' => $tool,
                'originalSize' => $outcome['originalSize'],
                'attemptedSize' => $outcome['newSize'],
            ]);
            $this->addFlashMessage('alreadyOptimal', [], ContextualFeedbackSeverity::INFO);

            return CompressionOutcome::Skipped;
        }

        $savedPercent = $this->calculateSavedPercent($outcome['originalSize'], $outcome['newSize']);
        $this->markFileAsCompressed($file, self::PROVIDER_IDENTIFIER, $tool, $outcome['originalSize'], $outcome['newSize'], $filePath);
        $this->updateFileInformation($file);

        $this->eventDispatcher->dispatch(new AfterImageCompressionEvent(
            $file,
            self::PROVIDER_IDENTIFIER,
            $tool,
            $outcome['originalSize'],
            $outcome['newSize'],
        ));

        if ($savedPercent > 0) {
            $this->logger?->info('Image compressed', [
                'file' => $file->getIdentifier(),
                'tool' => $tool,
                'originalSize' => $outcome['originalSize'],
                'newSize' => $outcome['newSize'],
                'savedPercent' => $savedPercent,
            ]);
            $this->addFlashMessage('success', [$savedPercent.'%'], ContextualFeedbackSeverity::INFO);
        }

        return CompressionOutcome::Compressed;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     */
    public function compressProcessedFiles(array $files): void
    {
        foreach ($files as $file) {
            $fileId = $file['uid'];
            $fileStorageId = $this->fileProcessedRepository->findStorageId($fileId);

            if (0 === $fileStorageId) {
                $this->fileProcessedRepository->updateCompressState($fileId, 0, 'file storage not found');

                continue;
            }

            /** @var ResourceStorage $storage */
            $storage = $this->storageRepository->getStorageObject(max(0, $fileStorageId));

            if (!$this->isLocalStorage($storage)) {
                $this->fileProcessedRepository->updateCompressState($fileId, 0, 'unsupported storage driver: '.$storage->getDriverType());

                continue;
            }

            $filePath = $this->resolveProcessedFilePath($storage, (string) $file['identifier']);

            if (null === $filePath || !file_exists($filePath)) {
                $this->fileProcessedRepository->updateCompressState($fileId, 0, 'file not found');

                continue;
            }

            if (0 === (int) filesize($filePath)) {
                $this->fileProcessedRepository->updateCompressState($fileId, 0, 'filesize invalid');

                continue;
            }

            $this->optimizeProcessedFile($fileId, $filePath);
        }
    }

    /**
     * Returns the configured `mimeTypes` plus `image/svg+xml` when svgo is
     * detected, so consumers outside `compress()` (the CLI batch command,
     * the statistics report) apply the same effective allowlist as the
     * zero-configuration SVG support above.
     *
     * @return string[]
     */
    public function getSupportedMimeTypes(): array
    {
        $mimeTypes = $this->extensionConfiguration->getMimeTypes();

        if (!in_array('image/svg+xml', $mimeTypes, true) && $this->toolDetection->isAvailable('svgo')) {
            $mimeTypes[] = 'image/svg+xml';
        }

        return $mimeTypes;
    }

    protected function optimizeProcessedFile(int $fileId, string $filePath): void
    {
        $mimeType = mime_content_type($filePath);

        if (false === $mimeType) {
            $this->fileProcessedRepository->updateCompressState($fileId, 0, 'file type not detected');

            return;
        }

        $tool = $this->getBestToolForMimeType($mimeType);

        if (null === $tool) {
            $this->fileProcessedRepository->updateCompressState($fileId, 0, 'no tool available for '.$mimeType);

            return;
        }

        $webpProblem = 'cwebp' === $tool ? $this->describeUnsuitableWebp($filePath) : null;

        if (null !== $webpProblem) {
            // A processed file has no skipped state, and a lossy variant is the normal case: marking it done keeps it out of the errors.
            $this->logger?->info('Skipping processed WebP: '.$webpProblem, ['processedFile' => $fileId]);
            $this->fileProcessedRepository->updateCompressState($fileId);

            return;
        }

        if ($this->optimize($mimeType, $tool, $filePath)) {
            $this->fileProcessedRepository->updateCompressState($fileId);
        } else {
            $this->fileProcessedRepository->updateCompressState($fileId, 0, 'compression tool failed');
        }
    }

    /**
     * SVG is deliberately excluded from the extension's mimeTypes default:
     * unlike the raster formats, it is only compressible once svgo is
     * actually installed. Treating it as supported the moment svgo is
     * detected means it works with zero configuration where the tool is
     * present, and stays inert everywhere else.
     */
    protected function isMimeTypeSupported(string $mimeType): bool
    {
        return in_array($mimeType, $this->getSupportedMimeTypes(), true);
    }

    /**
     * cwebp cannot read animations, and re-encoding an already lossy file
     * rarely reaches the minimum saving. Records the skip so the file is not
     * selected again.
     */
    protected function skipUnsuitableWebp(File $file, string $tool, string $filePath): bool
    {
        $problem = 'cwebp' === $tool ? $this->describeUnsuitableWebp($filePath) : null;

        if (null === $problem) {
            return false;
        }

        $this->markFileAsOptimal($file, self::PROVIDER_IDENTIFIER.': '.$problem.', kept original');
        $this->logger?->info('Skipping WebP: '.$problem, ['file' => $file->getIdentifier()]);

        return true;
    }

    protected function describeUnsuitableWebp(string $filePath): ?string
    {
        return match (WebpEncoding::fromFile($filePath)) {
            WebpEncoding::Animated => 'animated WebP is not supported',
            WebpEncoding::Lossy => 'lossy WebP is not re-encoded',
            default => null,
        };
    }

    protected function getBestToolForMimeType(string $mimeType): ?string
    {
        // The tools that may run, so a disabled lossy tool does not make PNG look supported.
        if ('image/png' === $mimeType) {
            return $this->getPngTools()[0] ?? null;
        }

        $tools = self::MIME_TYPE_TOOLS[$mimeType] ?? [];

        return $this->toolDetection->getFirstAvailable($tools);
    }

    /**
     * Runs the tool for the MIME type on $path. PNG tries every available
     * tool and keeps the smallest result, $tool then names the winner.
     */
    protected function optimize(string $mimeType, string &$tool, string $path, ?int $qualityOverride = null): bool
    {
        if ('image/png' !== $mimeType) {
            return $this->executeOptimization($tool, $path, $qualityOverride);
        }

        return $this->optimizePng($path, $qualityOverride, $tool);
    }

    /**
     * $winner names the tool whose result was kept.
     */
    protected function optimizePng(string $path, ?int $qualityOverride, string &$winner): bool
    {
        $result = SmallestPngResult::pick(
            $path,
            $this->getPngTools(),
            fn (string $tool, string $copy): bool => $this->executeOptimization($tool, $copy, $qualityOverride),
            self::LOSSY_PNG_TOOLS,
            $this->extensionConfiguration->getMinimumSavingPercent(),
        );
        $winner = $result['winner'] ?? $winner;

        return $result['ran'];
    }

    /**
     * @return list<string>
     */
    protected function getPngTools(): array
    {
        $tools = array_filter(
            self::MIME_TYPE_TOOLS['image/png'],
            fn (string $tool): bool => $this->toolDetection->isAvailable($tool)
                && ($this->extensionConfiguration->isLossyPngAllowed() || !in_array($tool, self::LOSSY_PNG_TOOLS, true)),
        );

        return array_values($tools);
    }

    protected function executeOptimization(string $tool, string $filePath, ?int $qualityOverride = null): bool
    {
        $toolPath = $this->toolDetection->getToolPath($tool);

        if (null === $toolPath) {
            $this->logger?->warning('Tool path not found', ['tool' => $tool]);

            return false;
        }

        $command = $this->buildCommand($tool, $toolPath, $filePath, $qualityOverride);
        $process = new Process($command);
        $process->setTimeout($this->extensionConfiguration->getCommandTimeout());

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            $this->logger?->warning('Image optimization timed out', [
                'tool' => $tool,
                'file' => $filePath,
                'command' => $process->getCommandLine(),
                'timeout' => $this->extensionConfiguration->getCommandTimeout(),
            ]);

            return false;
        }

        // 98: the result would be larger, 99: the quality range cannot be reached. Nothing to do, not a failure.
        if ('pngquant' === $tool && in_array($process->getExitCode(), self::PNGQUANT_SKIP_EXIT_CODES, true)) {
            $this->logger?->debug('pngquant skipped the file', ['file' => $filePath, 'exitCode' => $process->getExitCode()]);

            return true;
        }

        if (!$process->isSuccessful()) {
            $this->logger?->warning('Image optimization failed', [
                'tool' => $tool,
                'file' => $filePath,
                'command' => $process->getCommandLine(),
                'exitCode' => $process->getExitCode(),
                'output' => $process->getErrorOutput().$process->getOutput(),
            ]);

            return false;
        }

        $this->logger?->debug('Image optimized with local tool', [
            'tool' => $tool,
            'file' => $filePath,
            'command' => $process->getCommandLine(),
            'output' => $process->getOutput(),
        ]);

        return true;
    }

    /**
     * @return array<int, string>
     */
    protected function buildCommand(string $tool, string $toolPath, string $filePath, ?int $qualityOverride = null): array
    {
        return match ($tool) {
            'jpegoptim' => [
                $toolPath,
                ...$this->getJpegoptimStripArgument(),
                '--all-progressive',
                sprintf('--max=%d', $qualityOverride ?? $this->extensionConfiguration->getJpegQuality()),
                $filePath,
            ],
            'pngquant' => [
                $toolPath,
                '--force',
                '--ext', '.png',
                '--quality', sprintf(
                    '%d-%d',
                    max(0, ($qualityOverride ?? $this->extensionConfiguration->getPngQuality()) - 15),
                    $qualityOverride ?? $this->extensionConfiguration->getPngQuality(),
                ),
                '--skip-if-larger',
                '--strip',
                $filePath,
            ],
            'cwebp' => WebpEncoding::Lossless === WebpEncoding::fromFile($filePath)
                ? [$toolPath, '-lossless', '-z', '9', '-exact', '-metadata', 'all', $filePath, '-o', $filePath]
                : [
                    $toolPath,
                    '-q', (string) ($qualityOverride ?? $this->extensionConfiguration->getWebpQuality()),
                    $filePath,
                    '-o', $filePath,
                ],
            default => [
                $toolPath,
                ...(self::TOOL_COMMANDS[$tool] ?? []),
                $filePath,
            ],
        };
    }

    /**
     * Builds the jpegoptim strip flags from configuration.
     *
     * The color profile has its own block (`--strip-icc`) and is preserved
     * independently. Copyright and creation date, however, both live inside
     * the same EXIF/IPTC blocks (alongside GPS): jpegoptim can only strip
     * `--strip-exif`/`--strip-iptc` as whole blocks, not individual tags, so
     * enabling either `preserveCopyright` or `preserveCreationDate` keeps
     * the whole EXIF/IPTC data, including the other field and GPS, rather
     * than that one field alone (see README.md's provider support table).
     * Comments carry none of that data and are always stripped.
     *
     * @return array<int, string>
     */
    protected function getJpegoptimStripArgument(): array
    {
        $preserveCopyrightOrDate = $this->extensionConfiguration->isPreserveCopyright()
            || $this->extensionConfiguration->isPreserveCreationDate();

        $flags = ['--strip-com', '--strip-xmp'];

        if (!$preserveCopyrightOrDate) {
            $flags[] = '--strip-exif';
            $flags[] = '--strip-iptc';
        }

        if (!$this->extensionConfiguration->isPreserveColorProfile()) {
            $flags[] = '--strip-icc';
        }

        return $flags;
    }

    /**
     * Maps a MIME type to the (possibly listener-adjusted) quality setting
     * its tools read. By MIME type rather than by tool, because PNG tries
     * several tools and only pngquant has a quality. gif and svg have none.
     */
    private function resolveQualityForMimeType(string $mimeType, BeforeImageCompressionEvent $event): ?int
    {
        return match ($mimeType) {
            'image/jpeg' => $event->getJpegQuality(),
            'image/png' => $event->getPngQuality(),
            'image/webp' => $event->getWebpQuality(),
            default => null,
        };
    }
}
