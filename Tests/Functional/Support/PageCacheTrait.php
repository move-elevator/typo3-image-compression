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

namespace MoveElevator\Typo3ImageCompression\Tests\Functional\Support;

use TYPO3\CMS\Core\Cache\CacheManager;

/**
 * PageCacheTrait.
 *
 * The test class must move the `pages` cache to a persistent backend, the testing framework's NullBackend keeps nothing.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
trait PageCacheTrait
{
    private function cachePage(): void
    {
        $this->get(CacheManager::class)->getCache('pages')->set('page_1', 'rendered page');
    }

    private function isPageCached(): bool
    {
        return $this->get(CacheManager::class)->getCache('pages')->has('page_1');
    }
}
