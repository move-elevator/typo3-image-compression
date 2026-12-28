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

namespace MoveElevator\Typo3ImageCompression\Backup;

use Doctrine\DBAL\Exception;
use FilesystemIterator;
use MoveElevator\Typo3ImageCompression\Domain\Repository\FileRepository;
use Psr\Log\{LoggerAwareInterface, LoggerAwareTrait};
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

use function count;
use function dirname;
use function ltrim;
use function sprintf;
use function strlen;
use function substr;

/**
 * BackupService.
 *
 * Keeps a copy of the original file outside FAL, so it is not indexed or
 * shown in the file list, before a compressor overwrites it in place.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
class BackupService implements LoggerAwareInterface, SingletonInterface
{
    use LoggerAwareTrait;

    private const BACKUP_DIR_NAME = 'image_compression/backup';

    private const PRUNE_BATCH_SIZE = 500;

    /**
     * The shape buildRelativeBackupPath() produces: storage uid, content hash, extension.
     */
    private const BACKUP_PATH_PATTERN = '#^\d+/[a-f0-9]{64}(\.[A-Za-z0-9]+)?\z#';

    public function __construct(
        private readonly FileRepository $fileRepository,
        private readonly Context $context = new Context(),
    ) {}

    /**
     * Copies the file at $absoluteFilePath into the backup directory.
     * Returns the backup path relative to the backup base directory (to be
     * stored on the sys_file record), or null if the copy failed.
     */
    public function backup(File $file, string $absoluteFilePath): ?string
    {
        if (!file_exists($absoluteFilePath)) {
            return null;
        }

        $relativePath = $this->buildRelativeBackupPath($file, $absoluteFilePath);
        $absoluteBackupPath = $this->getBackupBasePath().'/'.$relativePath;
        $backupDirectory = dirname($absoluteBackupPath);

        // mkdir_deep() itself throws on failure instead of returning false.
        try {
            GeneralUtility::mkdir_deep($backupDirectory);
        } catch (RuntimeException) {
            // handled below via the is_dir() check
        }

        if (!is_dir($backupDirectory)) {
            $this->logger?->warning('Could not create backup directory', ['path' => $backupDirectory]);

            return null;
        }

        if (!copy($absoluteFilePath, $absoluteBackupPath)) {
            $this->logger?->warning('Could not write backup file', ['source' => $absoluteFilePath, 'target' => $absoluteBackupPath]);

            return null;
        }

        return $relativePath;
    }

    /**
     * Restores the backup identified by $backupRelativePath onto $absoluteFilePath.
     */
    public function restore(string $backupRelativePath, string $absoluteFilePath): bool
    {
        $absoluteBackupPath = $this->resolveBackupFile($backupRelativePath);

        if (null === $absoluteBackupPath) {
            $this->logger?->warning('Backup file not found or not a valid backup path', ['path' => $backupRelativePath]);

            return false;
        }

        if (!copy($absoluteBackupPath, $absoluteFilePath)) {
            $this->logger?->warning('Could not restore backup file', ['source' => $absoluteBackupPath, 'target' => $absoluteFilePath]);

            return false;
        }

        // The content check stat'ed the target before, PHP 8.2 keeps that size after copy().
        clearstatcache(true, $absoluteFilePath);

        return true;
    }

    /**
     * Whether the backup file itself still exists. Lets callers distinguish
     * a genuinely missing backup (safe to forget the reference to) from a
     * failed restore where the backup is intact but the target couldn't be
     * written (a stale reference would make the backup unreachable).
     */
    public function backupExists(string $backupRelativePath): bool
    {
        return null !== $this->resolveBackupFile($backupRelativePath);
    }

    public function delete(string $backupRelativePath): void
    {
        $absoluteBackupPath = $this->resolveBackupFile($backupRelativePath);

        if (null !== $absoluteBackupPath && !unlink($absoluteBackupPath)) {
            $this->logger?->warning('Could not delete backup file', ['path' => $absoluteBackupPath]);
        }
    }

    /**
     * Forgets the backup of a file whose content is no longer what the last compression wrote, and deletes it
     * unless another file shares it: restoring it would bring back an older image. Rows without a stored hash predate it and
     * keep their backup, they cannot be checked.
     *
     * @throws Exception
     */
    public function dropBackupOfOtherContent(int $fileUid, string $absoluteFilePath): bool
    {
        return $this->dropBackupUnlessHashMatches($fileUid, $absoluteFilePath, false);
    }

    /**
     * An upload always replaced the content, so here a row without a stored hash loses its backup too.
     * Covers uploads the compression skips and the window until an async transport compresses them.
     *
     * @throws Exception
     */
    public function dropBackupAfterUpload(File $file): void
    {
        if ('Local' !== $file->getStorage()->getDriverType()) {
            return;
        }

        $this->dropBackupUnlessHashMatches($file->getUid(), $file->getForLocalProcessing(false), true);
    }

    /**
     * Deletes backup files older than $retentionDays. Returns the number of deleted files.
     */
    public function prune(int $retentionDays, bool $dryRun = false): int
    {
        $basePath = $this->getBackupBasePath();

        if (!is_dir($basePath)) {
            return 0;
        }

        $cutoff = $this->context->getAspect('date')->getDateTime()->getTimestamp() - ($retentionDays * 86400);
        $deleted = 0;
        $deletedPaths = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($basePath, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $fileInfo */
        foreach ($iterator as $fileInfo) {
            if (!$fileInfo->isFile() || $fileInfo->getMTime() >= $cutoff) {
                continue;
            }

            if (!$dryRun) {
                if (!unlink($fileInfo->getPathname())) {
                    $this->logger?->warning('Could not delete backup file during prune', ['path' => $fileInfo->getPathname()]);

                    continue;
                }

                $deletedPaths[] = ltrim(substr($fileInfo->getPathname(), strlen($basePath)), '/');

                // backup_path has no index, so each statement scans sys_file. Clear in batches, not per file.
                if (count($deletedPaths) >= self::PRUNE_BATCH_SIZE) {
                    $this->fileRepository->clearBackupPaths($deletedPaths);
                    $deletedPaths = [];
                }
            }

            ++$deleted;
        }

        if ([] !== $deletedPaths) {
            $this->fileRepository->clearBackupPaths($deletedPaths);
        }

        return $deleted;
    }

    /**
     * @throws Exception
     */
    private function dropBackupUnlessHashMatches(int $fileUid, string $absoluteFilePath, bool $dropUnchecked): bool
    {
        $backupPath = $this->fileRepository->findBackupPathByUid($fileUid);

        // An unreadable file, e.g. owned by another user, proves nothing about its content.
        if (null === $backupPath || !is_file($absoluteFilePath) || !is_readable($absoluteFilePath)) {
            return false;
        }

        $currentHash = hash_file('sha256', $absoluteFilePath);

        if (false === $currentHash) {
            return false;
        }

        $compressHash = $this->fileRepository->findCompressHashByUid($fileUid);

        if ($compressHash === $currentHash || ('' === $compressHash && !$dropUnchecked)) {
            return false;
        }

        $this->fileRepository->updateBackupPath($fileUid, '');

        // Without a reference, deleting the file later could no longer find this backup.
        if (!$this->fileRepository->isBackupPathUsedByAnotherFile($backupPath, $fileUid)) {
            $this->delete($backupPath);
        }

        return true;
    }

    /**
     * Resolves a stored backup path to an existing file inside the backup
     * directory. The value comes from the database, so it is not trusted: a
     * path with traversal or a symlink leaving the directory would let a
     * restore copy any readable file onto a public file.
     */
    private function resolveBackupFile(string $backupRelativePath): ?string
    {
        if (1 !== preg_match(self::BACKUP_PATH_PATTERN, $backupRelativePath)) {
            return null;
        }

        $basePath = realpath($this->getBackupBasePath());
        $absolutePath = realpath($this->getBackupBasePath().'/'.$backupRelativePath);

        if (false === $basePath || false === $absolutePath || !str_starts_with($absolutePath, $basePath.'/')) {
            return null;
        }

        return $absolutePath;
    }

    private function getBackupBasePath(): string
    {
        return rtrim(Environment::getVarPath(), '/').'/'.self::BACKUP_DIR_NAME;
    }

    private function buildRelativeBackupPath(File $file, string $absoluteFilePath): string
    {
        $storageUid = $file->getStorage()->getUid();
        $hash = hash_file('sha256', $absoluteFilePath) ?: hash('sha256', $absoluteFilePath.microtime());
        $extension = pathinfo($absoluteFilePath, \PATHINFO_EXTENSION);

        // A backup is restored by its content, so an extension the stored path
        // pattern would reject is left out instead of making it unrestorable.
        if (1 !== preg_match('/^[A-Za-z0-9]+$/', $extension)) {
            $extension = '';
        }

        return sprintf('%d/%s%s', $storageUid, $hash, '' !== $extension ? '.'.$extension : '');
    }
}
