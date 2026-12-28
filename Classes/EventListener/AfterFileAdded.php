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
use MoveElevator\Typo3ImageCompression\Message\CompressImageMessage;
use Psr\Log\{LoggerAwareInterface, LoggerAwareTrait};
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;
use TYPO3\CMS\Core\Resource\Event\AfterFileAddedEvent;
use TYPO3\CMS\Core\Resource\File;

/**
 * AfterFileAdded.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
final class AfterFileAdded implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly BackupService $backupService,
    ) {}

    public function __invoke(AfterFileAddedEvent $event): AfterFileAddedEvent
    {
        $file = $event->getFile();

        if ($file instanceof File) {
            // Before dispatching: an async worker could otherwise record the new backup in between and lose it to the drop.
            try {
                $this->backupService->dropBackupAfterUpload($file);
            } catch (Throwable $exception) {
                $this->logger?->warning('Could not drop the backup of earlier content', ['file' => $file->getUid(), 'exception' => $exception]);
            }

            $this->messageBus->dispatch(new CompressImageMessage($file->getUid(), $file->getStorage()->getUid()));
        }

        return $event;
    }
}
