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
use MoveElevator\Typo3ImageCompression\Configuration\{ExcludeFolder, ExtensionConfiguration};
use MoveElevator\Typo3ImageCompression\Domain\Repository\FileRepository;
use MoveElevator\Typo3ImageCompression\Utility\FileSizeFormatter;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\{File, ResourceStorage};
use TYPO3\CMS\Core\Resource\Index\Indexer;
use TYPO3\CMS\Core\Utility\GeneralUtility;

use function sprintf;
use function strlen;

/**
 * CompressorTrait.
 *
 * @property ExtensionConfiguration        $extensionConfiguration
 * @property FileRepository                $fileRepository
 * @property BackupService                 $backupService
 * @property \Psr\Log\LoggerInterface|null $logger
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
trait CompressorTrait
{
    private const LOCAL_DRIVER_TYPE = 'Local';

    /**
     * Checks whether the storage uses TYPO3's Local driver.
     *
     * Compression reads and writes files directly on the filesystem, which
     * only works for storages backed by the Local driver. A non-local
     * storage (S3, Azure, ...) hands out a temporary copy for local
     * processing, so changes would never reach the stored file.
     */
    protected function isLocalStorage(ResourceStorage $storage): bool
    {
        return self::LOCAL_DRIVER_TYPE === $storage->getDriverType();
    }

    /**
     * Records a non-local storage as an unsupported, permanent skip.
     *
     * Persisted as an error (rather than left as compressed=false) so the
     * CLI batch command's non-compressed query excludes the file instead of
     * reselecting and reattempting it indefinitely.
     */
    protected function rejectUnsupportedStorage(File $file): void
    {
        $driver = $file->getStorage()->getDriverType();
        $this->logger?->info('Skipping compression: unsupported storage driver', [
            'file' => $file->getIdentifier(),
            'driver' => $driver,
        ]);

        $this->fileRepository->updateCompressionStatus(
            $file->getUid(),
            false,
            sprintf('skipped: unsupported storage driver (%s)', $driver),
        );
    }

    /**
     * Records a permanent failure on the file.
     *
     * Persisted as an error so the CLI batch command's non-compressed query
     * does not reselect the file on every run. `--retry-errors` selects it again.
     */
    protected function markFileAsFailed(File $file, string $reason): void
    {
        $this->fileRepository->updateCompressionStatus($file->getUid(), false, $reason);
        $this->dropBackupOfOtherContent($file);
    }

    /**
     * Whether the file exists and has content, recording the reason on the
     * file when it does not.
     */
    protected function isFileCompressibleOnDisk(File $file, string $filePath): bool
    {
        $reason = match (true) {
            !file_exists($filePath) => 'file not found',
            0 === (int) filesize($filePath) => 'filesize invalid',
            default => null,
        };

        if (null === $reason) {
            return true;
        }

        $this->markFileAsFailed($file, $reason);

        return false;
    }

    /**
     * Checks if the file is located in an excluded folder.
     *
     * Excluded folders are configured in the extension settings and
     * prevent compression of files within those directories.
     */
    protected function isFileInExcludeFolder(File $file): bool
    {
        return null !== $this->findExcludeFolder($file);
    }

    /**
     * Returns the excluded folder the file lies in, considering entries limited to another storage.
     */
    protected function findExcludeFolder(File $file): ?string
    {
        $identifier = $file->getIdentifier();

        foreach ($this->extensionConfiguration->getExcludeFolders() as $excludeFolder) {
            [$storageUid, $prefix] = ExcludeFolder::parse($excludeFolder);

            if (str_starts_with($identifier, $prefix) && (null === $storageUid || $storageUid === $file->getStorage()->getUid())) {
                return $excludeFolder;
            }
        }

        return null;
    }

    /**
     * Returns the absolute filesystem path to the file.
     *
     * The Local driver returns the file's own path for `false`, so compression
     * still modifies the original instead of a temporary copy.
     */
    protected function getAbsoluteFilePath(File $file): string
    {
        return $file->getForLocalProcessing(false);
    }

    /**
     * Marks the file as compressed in the database.
     *
     * Updates the sys_file record with structured compression results and
     * clears any previous compression errors.
     *
     * @param string $provider     Provider identifier (e.g. "tinify", "local-tools")
     * @param string $tool         Tool name (e.g. "jpegoptim", "ImageMagick"), empty when not applicable
     * @param int    $originalSize Original file size in bytes
     * @param int    $newSize      New file size in bytes
     * @param string $filePath     The file as it is after the compression, its hash is stored
     */
    protected function markFileAsCompressed(File $file, string $provider, string $tool, int $originalSize, int $newSize, string $filePath): void
    {
        $this->fileRepository->updateCompressionStatus($file->getUid(), true, '', $provider, $tool, $originalSize, $newSize, (string) hash_file('sha256', $filePath));
    }

    /**
     * Marks the file as already optimal: the compressed result did not meet
     * the configured minimum saving threshold, so the original was kept.
     */
    protected function markFileAsOptimal(File $file, string $compressInfo): void
    {
        $this->fileRepository->updateCompressionSkipped($file->getUid(), $compressInfo);
        $this->dropBackupOfOtherContent($file);
    }

    /**
     * Without a replacement no new backup is recorded, so an existing one may belong to earlier content.
     */
    protected function dropBackupOfOtherContent(File $file): void
    {
        $this->backupService->dropBackupOfOtherContent($file->getUid(), $this->getAbsoluteFilePath($file));
    }

    /**
     * Checks whether a compressed result is worth replacing the original with.
     *
     * Compares the saved percentage against the configured minimum saving
     * threshold, so a result that is technically smaller but only by a
     * negligible amount is not treated as a real improvement.
     */
    protected function meetsMinimumSaving(int $originalSize, int $newSize): bool
    {
        if ($originalSize <= 0 || $newSize <= 0) {
            return false;
        }

        return $this->calculateSavedPercent($originalSize, $newSize) >= $this->extensionConfiguration->getMinimumSavingPercent();
    }

    /**
     * Runs $optimize against a temporary copy of $filePath and only replaces
     * the original once the result respects the configured minimum saving
     * threshold.
     *
     * Needed because command-line tools (jpegoptim, ImageMagick, ...) write
     * their result to the same path they were given, overwriting the source
     * before its size could be compared. Operating on a copy first keeps the
     * original untouched until the result is known to be worth keeping.
     *
     * The temporary path keeps the original file's extension (inserting the
     * random token before it) instead of always appending a literal `.tmp`.
     * Tools that infer the output format from the filename, e.g. pngquant's
     * `--ext .png`, would otherwise write their result to a different,
     * never-checked sibling path and leave the temp file itself untouched.
     *
     * The backup is taken here, once the result is known to replace the original.
     *
     * @param callable(string $tempPath): bool $optimize Mutates the file at the given temp path in place, returns whether the tool succeeded
     *
     * @return array{originalSize: int, newSize: int, replaced: bool}|null Null when the optimize step itself failed or the temp file could not be created
     */
    protected function compressToTempAndReplace(File $file, string $filePath, callable $optimize): ?array
    {
        $originalSize = (int) filesize($filePath);
        $tempPath = $this->buildTempPath($filePath);

        if (!copy($filePath, $tempPath)) {
            return null;
        }

        try {
            if (!$optimize($tempPath)) {
                return null;
            }

            clearstatcache(true, $tempPath);
            $newSize = (int) filesize($tempPath);

            if (!$this->meetsMinimumSaving($originalSize, $newSize)) {
                return ['originalSize' => $originalSize, 'newSize' => $newSize, 'replaced' => false];
            }

            $backupPath = $this->createBackup($file, $filePath);

            if (!$this->replaceFile($tempPath, $filePath)) {
                return null;
            }

            $this->recordBackup($file, $backupPath);

            return ['originalSize' => $originalSize, 'newSize' => $newSize, 'replaced' => true];
        } finally {
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    /**
     * A sibling path for a work copy, so the final rename stays on one filesystem.
     *
     * Keeps the original's extension at the end (inserting the random token
     * before it), because tools infer the output format from it and a
     * leftover is still recognisable as an image.
     */
    protected function buildTempPath(string $filePath): string
    {
        $extension = pathinfo($filePath, \PATHINFO_EXTENSION);
        $suffix = '.compress-'.bin2hex(random_bytes(4));

        return '' !== $extension
            ? substr($filePath, 0, -(strlen($extension) + 1)).$suffix.'.'.$extension
            : $filePath.$suffix.'.tmp';
    }

    /**
     * Moves $tempPath over $filePath and gives the result the configured
     * `fileCreateMask`. A fresh rename keeps the process umask and owner
     * otherwise, which can lock out the web server when a cron job under
     * another user runs the compression.
     */
    protected function replaceFile(string $tempPath, string $filePath): bool
    {
        if (!rename($tempPath, $filePath)) {
            return false;
        }

        GeneralUtility::fixPermissions($filePath);

        return true;
    }

    /**
     * Builds the info string for a file that was compressed but kept
     * unchanged because the result did not meet the minimum saving
     * threshold.
     *
     * @param string      $provider Provider identifier (e.g. "tinify", "local-tools")
     * @param int         $size     Original (and kept) file size in bytes
     * @param string|null $tool     Optional tool name (e.g. "jpegoptim", "ImageMagick")
     */
    protected function buildSkippedInfo(string $provider, int $size, ?string $tool = null): string
    {
        $date = GeneralUtility::makeInstance(Context::class)->getAspect('date')->getDateTime()->format('d.m.Y');
        $formatted = $this->formatFileSize($size);

        if (null !== $tool && '' !== $tool) {
            return sprintf('%s (%s): %s already optimal, kept original - %s', $provider, $tool, $formatted, $date);
        }

        return sprintf('%s: %s already optimal, kept original - %s', $provider, $formatted, $date);
    }

    /**
     * Formats file size in human-readable format.
     */
    protected function formatFileSize(int $bytes): string
    {
        return FileSizeFormatter::format($bytes);
    }

    /**
     * Resolves the absolute filesystem path for a processed file.
     *
     * Returns null when the identifier contains directory traversal
     * sequences, preventing compression tools from writing to files
     * outside the storage's base path.
     */
    protected function resolveProcessedFilePath(ResourceStorage $storage, string $identifier): ?string
    {
        $configuration = $storage->getConfiguration();
        $basePath = (string) ($configuration['basePath'] ?? '');

        // Like the Local driver, anything but pathType "relative" is an absolute path.
        if ('' !== $basePath && 'relative' !== ($configuration['pathType'] ?? '')) {
            return $this->buildStoragePath('', ltrim($basePath, '/'), $identifier);
        }

        return $this->buildStoragePath(Environment::getPublicPath(), $basePath, $identifier);
    }

    /**
     * Assembles a storage-relative identifier into an absolute path.
     *
     * The identifier is a filesystem-relative path (not URL-encoded) and is
     * validated against traversal sequences before being joined. Returns null
     * for empty or unsafe identifiers.
     */
    protected function buildStoragePath(string $publicPath, string $basePath, string $identifier): ?string
    {
        if ('' === $identifier || !GeneralUtility::validPathStr($identifier)) {
            return null;
        }

        return rtrim($publicPath, '/').'/'.ltrim(rtrim($basePath, '/').'/'.ltrim($identifier, '/'), '/');
    }

    /**
     * Updates the FAL index entry for the file.
     *
     * Triggers re-indexing to update file metadata (size, hash, etc.)
     * after compression has modified the file on disk.
     */
    protected function updateFileInformation(File $file): void
    {
        $storage = $file->getStorage();
        $fileIndexer = GeneralUtility::makeInstance(Indexer::class, $storage);
        $fileIndexer->updateIndexEntry($file);
    }

    /**
     * Returns the backup the file should have after this compression: the
     * existing one when the file is still the result of the earlier
     * compression, otherwise a new backup of the current content, when backup
     * is enabled. Failures are non-fatal: compression proceeds either way,
     * it just isn't restorable afterwards.
     *
     * @return string|null The backup path to record after the replacement, null when there is none
     */
    protected function createBackup(File $file, string $filePath): ?string
    {
        $ownBackup = $this->findBackupOfOwnResult($file, $filePath);

        if (null !== $ownBackup) {
            return $ownBackup;
        }

        return $this->extensionConfiguration->isBackupEnabled() ? $this->backupService->backup($file, $filePath) : null;
    }

    /**
     * Stores the backup path once the file was really replaced, so a failed
     * replacement does not leave a restore action for an unchanged file. Without
     * a backup the reference is cleared: an older one belongs to content that
     * is no longer there, restoring it would bring back the wrong image.
     */
    protected function recordBackup(File $file, ?string $backupPath): void
    {
        $this->fileRepository->updateBackupPath($file->getUid(), $backupPath ?? '');
    }

    /**
     * Calculates the percentage of file size saved through compression.
     *
     * @param int $originalSize Original file size in bytes
     * @param int $newSize      Compressed file size in bytes
     *
     * @return int Percentage saved (0-100), or 0 if sizes are invalid
     */
    protected function calculateSavedPercent(int $originalSize, int $newSize): int
    {
        if ($originalSize <= 0 || $newSize <= 0) {
            return 0;
        }

        return (int) (100 - (($newSize / $originalSize) * 100));
    }

    /**
     * The existing backup, if the file is still what the last compression
     * wrote and that backup still exists. It stays then: a second compression
     * would otherwise replace it with a copy of the compressed result. Any
     * other content, such as a new upload, is not covered by it. Rows without
     * a stored hash count as foreign content.
     */
    private function findBackupOfOwnResult(File $file, string $filePath): ?string
    {
        $backupPath = $this->fileRepository->findBackupPathByUid($file->getUid());

        if (null === $backupPath || !$this->backupService->backupExists($backupPath)) {
            return null;
        }

        $stored = $this->fileRepository->findCompressHashByUid($file->getUid());

        return '' !== $stored && $stored === (string) hash_file('sha256', $filePath) ? $backupPath : null;
    }
}
