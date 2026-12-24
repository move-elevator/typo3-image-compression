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

namespace MoveElevator\Typo3ImageCompression\EventListener;

use MoveElevator\Typo3ImageCompression\Backup\BackupService;
use MoveElevator\Typo3ImageCompression\Domain\Repository\FileRepository;
use Psr\Log\{LoggerAwareInterface, LoggerAwareTrait};
use Throwable;
use TYPO3\CMS\Core\Resource\Event\AfterFileDeletedEvent;
use TYPO3\CMS\Core\Resource\File;

/**
 * Removes the backup of a deleted file, so the original does not outlive the file until the next prune.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
final class AfterFileDeleted implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function __construct(
        private readonly BackupService $backupService,
        private readonly FileRepository $fileRepository,
    ) {}

    public function __invoke(AfterFileDeletedEvent $event): AfterFileDeletedEvent
    {
        $file = $event->getFile();

        // Also for a move to a recycler folder: the core removes the sys_file row and its backup_path in both cases.
        if (!$file instanceof File) {
            return $event;
        }

        // This runs before the core cleanup of the sys_file row, which must not be blocked by a failing backup.
        try {
            $backupPath = $this->fileRepository->findBackupPathByUid($file->getUid());

            if (null !== $backupPath && !$this->fileRepository->isBackupPathUsedByAnotherFile($backupPath, $file->getUid())) {
                $this->backupService->delete($backupPath);
            }
        } catch (Throwable $exception) {
            $this->logger?->warning('Could not delete the backup of a deleted file', ['file' => $file->getUid(), 'exception' => $exception]);
        }

        return $event;
    }
}
