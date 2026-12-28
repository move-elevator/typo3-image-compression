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

namespace MoveElevator\Typo3ImageCompression\MessageHandler;

use MoveElevator\Typo3ImageCompression\Compression\{CompressionOutcome, CompressorInterface};
use MoveElevator\Typo3ImageCompression\Compression\Exception\CompressionAbortedException;
use MoveElevator\Typo3ImageCompression\Message\CompressImageMessage;
use MoveElevator\Typo3ImageCompression\Resource\FileResolver;
use Psr\Log\{LoggerAwareInterface, LoggerAwareTrait};
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Resource\Event\AfterFileReplacedEvent;
use TYPO3\CMS\Core\Resource\Exception\FileDoesNotExistException;
use TYPO3\CMS\Core\Resource\{File, ProcessedFileRepository};
use TYPO3\CMS\Core\Resource\Processing\FileDeletionAspect;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * CompressImageMessageHandler.
 *
 * Runs the actual compression for a dispatched {@see CompressImageMessage}.
 * With the default synchronous Messenger transport this executes immediately
 * after dispatch, in the same request; a project that routes the message to
 * an async transport moves it to a `messenger:consume` worker instead.
 *
 * Any processed file (thumbnail, crop) generated between the original event
 * and this handler running was built from the uncompressed original, so it is
 * deleted once the original was replaced. Its successor gets a new name, as
 * the name contains the original's modification time, so the page cache is
 * flushed as well: a cached page would still point to the deleted URL.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
final class CompressImageMessageHandler implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function __construct(
        private readonly FileResolver $fileResolver,
        private readonly CompressorInterface $compressor,
        private readonly ProcessedFileRepository $processedFileRepository,
        private readonly CacheManager $cacheManager,
    ) {}

    public function __invoke(CompressImageMessage $message): void
    {
        try {
            $file = $this->fileResolver->getFileObject($message->fileUid);
        } catch (FileDoesNotExistException) {
            $this->logger?->notice('Skipping compression: file no longer exists', [
                'fileUid' => $message->fileUid,
            ]);

            return;
        }

        if ($file->getStorage()->getUid() !== $message->storageUid) {
            $this->logger?->notice('Skipping compression: file storage changed since dispatch', [
                'fileUid' => $message->fileUid,
                'expectedStorageUid' => $message->storageUid,
                'actualStorageUid' => $file->getStorage()->getUid(),
            ]);

            return;
        }

        try {
            $outcome = $this->compressor->compress($file);
        } catch (CompressionAbortedException) {
            // A broken provider account (invalid key, exhausted quota) must
            // not fail the message dispatch itself: the compressor already
            // logged the failure and flashed a message, this handler only
            // prevents it from escaping to the message bus.
            return;
        }

        if (CompressionOutcome::Compressed !== $outcome || !$this->hasOwnVariants($file)) {
            return;
        }

        GeneralUtility::makeInstance(FileDeletionAspect::class)->cleanupProcessedFilesPostFileReplace(
            new AfterFileReplacedEvent($file, ''),
        );
        $this->cacheManager->flushCachesInGroup('pages');
    }

    /**
     * A variant that reuses the original's URL keeps working, only variants with their own file get a new URL.
     */
    private function hasOwnVariants(File $file): bool
    {
        foreach ($this->processedFileRepository->findAllByOriginalFile($file) as $processedFile) {
            if (!$processedFile->usesOriginalFile()) {
                return true;
            }
        }

        return false;
    }
}
