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

namespace MoveElevator\Typo3ImageCompression\Command;

use MoveElevator\Typo3ImageCompression\Compression\{CompressionOutcome, CompressorInterface, MimeTypeAwareInterface};
use MoveElevator\Typo3ImageCompression\Compression\Exception\CompressionAbortedException;
use MoveElevator\Typo3ImageCompression\Configuration\{ExcludeFolder, ExtensionConfiguration};
use MoveElevator\Typo3ImageCompression\Domain\Model\{File, FileStorage};
use MoveElevator\Typo3ImageCompression\Domain\Repository\{FileProcessedRepository, FileRepository, FileStorageRepository};
use MoveElevator\Typo3ImageCompression\Utility\{CompressionResultHandler, FileSizeFormatter};
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\{InputArgument, InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Exception\NoSuchCacheGroupException;
use TYPO3\CMS\Core\Configuration\Exception\{ExtensionConfigurationExtensionNotConfiguredException, ExtensionConfigurationPathDoesNotExistException};
use TYPO3\CMS\Core\Exception;
use TYPO3\CMS\Core\Resource\Event\AfterFileReplacedEvent;
use TYPO3\CMS\Core\Resource\Exception\FileDoesNotExistException;
use TYPO3\CMS\Core\Resource\Processing\FileDeletionAspect;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Persistence\Exception\{IllegalObjectTypeException, InvalidQueryException, UnknownObjectException};
use TYPO3\CMS\Extbase\Persistence\QueryResultInterface;

use function count;
use function is_string;
use function preg_match;
use function sprintf;

/**
 * CompressImageCommand.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
final class CompressImageCommand extends Command
{
    private const DEFAULT_LIMIT_TO_PROCESS = 100;

    /**
     * Set when a provider signals an unrecoverable, run-wide problem (e.g. an
     * invalid API key or an exhausted quota). Stops further files from being
     * attempted for the remainder of this run.
     */
    private bool $aborted = false;

    public function __construct(
        private readonly FileStorageRepository $fileStorageRepository,
        private readonly FileRepository $fileRepository,
        private readonly FileProcessedRepository $fileProcessedRepository,
        private readonly ResourceFactory $resourceFactory,
        private readonly CompressorInterface $compressor,
        private readonly ExtensionConfiguration $extensionConfiguration,
        ?string $name = null,
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->addArgument(
            'limit',
            InputArgument::OPTIONAL,
            'Limit of files to compress',
            self::DEFAULT_LIMIT_TO_PROCESS,
        );
        $this->addOption(
            'include-processed',
            'p',
            InputOption::VALUE_NONE,
            'Also compress processed files (thumbnails, crops, etc.). Without this flag, only original files are compressed.',
        );
        $this->addOption(
            'retry-errors',
            'r',
            InputOption::VALUE_NONE,
            'Retry compression for files that previously failed. Clears error status on success.',
        );
        $this->addOption(
            'dry-run',
            'd',
            InputOption::VALUE_NONE,
            'List the files that would be processed, with total size and per-MIME-type counts. Writes nothing.',
        );
        $this->addOption(
            'storage',
            's',
            InputOption::VALUE_REQUIRED,
            'Limit to a single file storage by UID.',
        );
        $this->addOption(
            'folder',
            null,
            InputOption::VALUE_REQUIRED,
            'Limit to files whose identifier starts with this path (e.g. "/campaign2024/"). Processed files are filtered by their original.',
        );
        $this->addOption(
            'no-cache-flush',
            null,
            InputOption::VALUE_NONE,
            'Do not flush the page cache after the run, to flush once after a series of runs. Until then cached pages reference deleted processed images.',
        );
    }

    /**
     * @throws InvalidQueryException
     * @throws IllegalObjectTypeException
     * @throws FileDoesNotExistException
     * @throws UnknownObjectException
     * @throws ExtensionConfigurationPathDoesNotExistException
     * @throws ExtensionConfigurationExtensionNotConfiguredException
     * @throws NoSuchCacheGroupException
     * @throws Exception
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = (int) $input->getArgument('limit');
        $includeProcessed = (bool) $input->getOption('include-processed');
        $retryErrors = (bool) $input->getOption('retry-errors');
        $dryRun = (bool) $input->getOption('dry-run');
        $folder = $this->resolveFolderOption($input);

        $io = new SymfonyStyle($input, $output);

        try {
            $storageUid = $this->resolveStorageUidOption($input);
        } catch (InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        if ($dryRun) {
            $this->previewFiles($io, $limit, $includeProcessed, $retryErrors, $storageUid, $folder);

            return Command::SUCCESS;
        }

        $stats = $this->compressFiles($io, $limit, $includeProcessed, $retryErrors, $storageUid, $folder);

        // Only a compressed original changes cached pages: its processed files are deleted and
        // regenerated under new URLs. Processed files are compressed in place and keep their URL.
        if ($stats['original']['success'] > 0) {
            if ((bool) $input->getOption('no-cache-flush')) {
                $io->note('Page cache not flushed. Cached pages reference deleted processed images until "cache:flush --group pages" runs.');
            } else {
                $this->clearPageCache();
            }
        }

        CompressionResultHandler::outputToConsole($output, $stats);
        CompressionResultHandler::addFlashMessage($stats);

        if ($this->aborted) {
            $output->writeln('<error>Compression run aborted: the provider reported an unrecoverable error (e.g. invalid API key or exhausted quota). Remaining files were not attempted.</error>');
        }

        $errors = $stats['original']['errors'] + $stats['processed']['errors'];

        return $errors > 0 || $this->aborted ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * @throws InvalidArgumentException when --storage is given but is not a positive integer
     */
    private function resolveStorageUidOption(InputInterface $input): ?int
    {
        $storageOption = $input->getOption('storage');

        if (null === $storageOption) {
            return null;
        }

        if (1 !== preg_match('/^[1-9]\d*$/', (string) $storageOption)) {
            throw new InvalidArgumentException(sprintf('Invalid --storage value "%s", expected a positive integer.', (string) $storageOption), 1287528355);
        }

        return (int) $storageOption;
    }

    private function resolveFolderOption(InputInterface $input): ?string
    {
        $folderOption = $input->getOption('folder');

        return is_string($folderOption) && '' !== $folderOption ? $folderOption : null;
    }

    /**
     * Compress files based on the retry flag.
     *
     * @return array{original: array{total: int, success: int, skipped: int, errors: int}, processed: array{total: int, success: int, skipped: int, errors: int}}
     *
     * @throws FileDoesNotExistException
     * @throws Exception
     */
    private function compressFiles(SymfonyStyle $io, int $limit, bool $includeProcessed, bool $retryErrors, ?int $storageUid, ?string $folder): array
    {
        $this->aborted = false;
        $stats = [
            'original' => ['total' => 0, 'success' => 0, 'skipped' => 0, 'errors' => 0],
            'processed' => ['total' => 0, 'success' => 0, 'skipped' => 0, 'errors' => 0],
        ];

        if ($limit > 0) {
            $stats['original'] = $this->compressOriginalFiles($io, $limit, $retryErrors, $storageUid, $folder);
            $limit -= $stats['original']['total'];
        }

        if ($includeProcessed && $limit > 0 && !$this->aborted) {
            $excludeFolders = $this->extensionConfiguration->getExcludeFolders();
            $filesProcessed = $retryErrors
                ? $this->fileProcessedRepository->findAllWithErrors($limit, excludeFolders: $excludeFolders, storageUid: $storageUid, folder: $folder)
                : $this->fileProcessedRepository->findAllNonCompressed($limit, excludeFolders: $excludeFolders, storageUid: $storageUid, folder: $folder);

            if ([] !== $filesProcessed) {
                $stats['processed'] = $this->compressProcessedFilesWithStats($io, $filesProcessed);
            }
        }

        return $stats;
    }

    /**
     * Compress original files.
     *
     * @return array{total: int, success: int, skipped: int, errors: int}
     *
     * @throws FileDoesNotExistException
     * @throws Exception
     *
     * @phpstan-impure sets $this->aborted when a provider signals a run-wide abort
     */
    private function compressOriginalFiles(SymfonyStyle $io, int $limit, bool $retryErrors, ?int $storageUid, ?string $folder): array
    {
        $stats = ['total' => 0, 'success' => 0, 'skipped' => 0, 'errors' => 0];
        $remaining = $limit;
        $mimeTypes = $this->resolveSelectableMimeTypes($io);

        $excludeFolders = $this->extensionConfiguration->getExcludeFolders();

        foreach ($this->resolveStorages($storageUid) as $fileStorage) {
            if ($remaining <= 0 || $this->aborted || [] === $mimeTypes) {
                break;
            }

            $storageExcludeFolders = ExcludeFolder::prefixesForStorage($excludeFolders, (int) $fileStorage->getUid());
            $files = $retryErrors
                ? $this->fileRepository->findAllWithErrorsInStorageWithLimit($fileStorage, $remaining, $storageExcludeFolders, $mimeTypes, $folder)
                : $this->fileRepository->findAllNonCompressedInStorageWithLimit($fileStorage, $remaining, $storageExcludeFolders, $mimeTypes, $folder);

            if ($files->count() > 0) {
                $fileStats = $this->compressImagesWithStats($io, $files);
                $stats['total'] += $fileStats['total'];
                $stats['success'] += $fileStats['success'];
                $stats['skipped'] += $fileStats['skipped'];
                $stats['errors'] += $fileStats['errors'];
                $remaining -= $fileStats['total'];
            }
        }

        return $stats;
    }

    /**
     * @param QueryResultInterface<int, File> $files
     *
     * @return array{total: int, success: int, skipped: int, errors: int}
     *
     * @throws FileDoesNotExistException
     * @throws Exception
     *
     * @phpstan-impure sets $this->aborted when a provider signals a run-wide abort
     */
    private function compressImagesWithStats(SymfonyStyle $io, QueryResultInterface $files): array
    {
        $fileDeletionAspect = GeneralUtility::makeInstance(FileDeletionAspect::class);
        $stats = ['total' => 0, 'success' => 0, 'skipped' => 0, 'errors' => 0];

        $progressBar = $io->createProgressBar($files->count());
        $progressBar->start();

        foreach ($files as $file) {
            if ($this->aborted) {
                break;
            }

            $uid = $file->getUid();
            if (null === $uid) {
                continue;
            }

            ++$stats['total'];
            $resourceFile = $this->resourceFactory->getFileObject($uid);

            try {
                $outcome = $this->compressor->compress($resourceFile);
            } catch (CompressionAbortedException) {
                $this->aborted = true;

                break;
            } catch (Throwable) {
                $outcome = CompressionOutcome::Failed;
            }

            match ($outcome) {
                CompressionOutcome::Compressed => ++$stats['success'],
                CompressionOutcome::Skipped => ++$stats['skipped'],
                CompressionOutcome::Failed => ++$stats['errors'],
            };

            if (CompressionOutcome::Compressed === $outcome) {
                $fileDeletionAspect->cleanupProcessedFilesPostFileReplace(
                    new AfterFileReplacedEvent($resourceFile, ''),
                );
            } else {
                $this->fileRepository->recordAttempt($uid);
            }

            $progressBar->advance();
        }

        $progressBar->finish();
        $io->newLine(2);

        return $stats;
    }

    /**
     * @param array<int, array<string, mixed>> $files
     *
     * @return array{total: int, success: int, skipped: int, errors: int}
     *
     * @phpstan-impure sets $this->aborted when a provider signals a run-wide abort
     */
    private function compressProcessedFilesWithStats(SymfonyStyle $io, array $files): array
    {
        $stats = ['total' => 0, 'success' => 0, 'skipped' => 0, 'errors' => 0];

        $progressBar = $io->createProgressBar(count($files));
        $progressBar->start();

        foreach ($files as $file) {
            if ($this->aborted) {
                break;
            }

            ++$stats['total'];
            $uid = (int) ($file['uid'] ?? 0);

            try {
                $this->compressor->compressProcessedFiles([$file]);
                $outcome = $this->fileProcessedRepository->classifyOutcome($uid);
            } catch (CompressionAbortedException) {
                $this->aborted = true;

                break;
            } catch (Throwable) {
                $outcome = 'errors';
            }

            ++$stats[$outcome];

            if ('success' !== $outcome) {
                $this->fileProcessedRepository->recordAttempt($uid);
            }

            $progressBar->advance();
        }

        $progressBar->finish();
        $io->newLine(2);

        return $stats;
    }

    /**
     * Lists the files that would be processed, without compressing anything.
     *
     * @throws FileDoesNotExistException
     * @throws Exception
     */
    private function previewFiles(SymfonyStyle $io, int $limit, bool $includeProcessed, bool $retryErrors, ?int $storageUid, ?string $folder): void
    {
        /** @var array<string, array{count: int, size: int}> $byMimeType */
        $byMimeType = [];
        $totalCount = 0;
        $totalSize = 0;
        $remaining = $limit;

        $preview = $this->previewOriginalFiles($io, $byMimeType, $remaining, $retryErrors, $storageUid, $folder);
        $byMimeType = $preview['byMimeType'];
        $totalCount += $preview['count'];
        $totalSize += $preview['size'];
        $remaining -= $preview['count'];

        if ($includeProcessed && $remaining > 0) {
            $preview = $this->previewProcessedFiles($byMimeType, $remaining, $retryErrors, $preview['uids'], $storageUid, $folder);
            $byMimeType = $preview['byMimeType'];
            $totalCount += $preview['count'];
            $totalSize += $preview['size'];
        }

        $this->outputPreview($io, $byMimeType, $totalCount, $totalSize);
    }

    /**
     * @param array<string, array{count: int, size: int}> $byMimeType
     * @param list<int>                                   $originalUids Originals the run compresses first, which deletes their processed files
     *
     * @return array{byMimeType: array<string, array{count: int, size: int}>, count: int, size: int}
     */
    private function previewProcessedFiles(array $byMimeType, int $limit, bool $retryErrors, array $originalUids, ?int $storageUid, ?string $folder): array
    {
        $excludeFolders = $this->extensionConfiguration->getExcludeFolders();
        $files = $retryErrors
            ? $this->fileProcessedRepository->findAllWithErrors($limit, $originalUids, $excludeFolders, $storageUid, $folder)
            : $this->fileProcessedRepository->findAllNonCompressed($limit, $originalUids, $excludeFolders, $storageUid, $folder);

        $size = 0;
        foreach ($files as $file) {
            $fileSize = (int) ($file['size'] ?? 0);
            $byMimeType = $this->tallyPreview($byMimeType, (string) ($file['mime_type'] ?? 'unknown'), $fileSize);
            $size += $fileSize;
        }

        return ['byMimeType' => $byMimeType, 'count' => count($files), 'size' => $size];
    }

    /**
     * @param array<string, array{count: int, size: int}> $byMimeType
     *
     * @return array{byMimeType: array<string, array{count: int, size: int}>, count: int, size: int, uids: list<int>}
     *
     * @throws FileDoesNotExistException
     * @throws Exception
     */
    private function previewOriginalFiles(SymfonyStyle $io, array $byMimeType, int $limit, bool $retryErrors, ?int $storageUid, ?string $folder): array
    {
        $totalCount = 0;
        $totalSize = 0;
        $uids = [];
        $remaining = $limit;
        $excludeFolders = $this->extensionConfiguration->getExcludeFolders();
        $mimeTypes = $this->resolveSelectableMimeTypes($io);

        foreach ($this->resolveStorages($storageUid) as $fileStorage) {
            if ($remaining <= 0 || [] === $mimeTypes) {
                break;
            }

            $storageExcludeFolders = ExcludeFolder::prefixesForStorage($excludeFolders, (int) $fileStorage->getUid());
            $files = $retryErrors
                ? $this->fileRepository->findAllWithErrorsInStorageWithLimit($fileStorage, $remaining, $storageExcludeFolders, $mimeTypes, $folder)
                : $this->fileRepository->findAllNonCompressedInStorageWithLimit($fileStorage, $remaining, $storageExcludeFolders, $mimeTypes, $folder);
            $storageCount = 0;

            foreach ($files as $file) {
                $uid = $file->getUid();
                if (null === $uid) {
                    continue;
                }

                $uids[] = $uid;
                $resourceFile = $this->resourceFactory->getFileObject($uid);
                $fileSize = (int) $resourceFile->getSize();
                $byMimeType = $this->tallyPreview($byMimeType, strtolower($resourceFile->getMimeType()), $fileSize);
                ++$storageCount;
                $totalSize += $fileSize;
            }

            $totalCount += $storageCount;
            $remaining -= $storageCount;
        }

        return ['byMimeType' => $byMimeType, 'count' => $totalCount, 'size' => $totalSize, 'uids' => $uids];
    }

    /**
     * @param array<string, array{count: int, size: int}> $byMimeType
     *
     * @return array<string, array{count: int, size: int}>
     */
    private function tallyPreview(array $byMimeType, string $mimeType, int $size): array
    {
        $entry = $byMimeType[$mimeType] ?? ['count' => 0, 'size' => 0];
        $byMimeType[$mimeType] = [
            'count' => $entry['count'] + 1,
            'size' => $entry['size'] + $size,
        ];

        return $byMimeType;
    }

    /**
     * @param array<string, array{count: int, size: int}> $byMimeType
     */
    private function outputPreview(SymfonyStyle $io, array $byMimeType, int $totalCount, int $totalSize): void
    {
        if (0 === $totalCount) {
            $io->writeln('<info>No files to compress.</info>');

            return;
        }

        $rows = [];
        foreach ($byMimeType as $mimeType => $data) {
            $rows[] = [$mimeType, $data['count'], FileSizeFormatter::format($data['size'])];
        }

        $io->newLine();
        $io->writeln('<info>Dry run: nothing was written.</info>');
        $io->table(['MIME type', 'Files', 'Total size'], $rows);
        $io->writeln(sprintf(
            '<info>%d files, %s total</info>',
            $totalCount,
            FileSizeFormatter::format($totalSize),
        ));
    }

    /**
     * The configured MIME types the active provider can handle. Selecting
     * anything else would pick the same files on every run and starve the
     * rest once they fill the limit.
     *
     * @return string[]
     */
    private function resolveSelectableMimeTypes(SymfonyStyle $io): array
    {
        $configured = $this->compressor instanceof MimeTypeAwareInterface
            ? $this->compressor->getSupportedMimeTypes()
            : $this->extensionConfiguration->getMimeTypes();
        $selectable = array_values(array_filter($configured, $this->compressor->supports(...)));

        if ([] === $selectable) {
            $io->warning('The active provider supports none of the configured MIME types, so no files are selected.');
        }

        return $selectable;
    }

    /**
     * @return iterable<FileStorage>
     */
    private function resolveStorages(?int $storageUid): iterable
    {
        if (null === $storageUid) {
            return $this->fileStorageRepository->findAll();
        }

        $storage = $this->fileStorageRepository->findByUid($storageUid);

        return null !== $storage ? [$storage] : [];
    }

    /**
     * @throws NoSuchCacheGroupException
     */
    private function clearPageCache(): void
    {
        $cacheManager = GeneralUtility::makeInstance(CacheManager::class);
        $cacheManager->flushCachesInGroup('pages');
    }
}
