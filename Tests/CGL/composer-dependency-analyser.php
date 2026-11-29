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

use Composer\Autoload;
use ShipMonk\ComposerDependencyAnalyser;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

$rootPath = dirname(__DIR__, 2);

/** @var Autoload\ClassLoader $loader */
$loader = require $rootPath.'/vendor/autoload.php';
$loader->register();

$configuration = new ComposerDependencyAnalyser\Config\Configuration();
$configuration
    ->addPathToScan($rootPath.'/Configuration', false)
    ->addPathsToExclude([
        $rootPath.'/Tests/CGL',
    ])
    // Required at runtime by TYPO3 DI: cms-core's PageTypeLinkResolver autowires LinkFactory from cms-frontend
    ->ignoreErrorsOnPackage('typo3/cms-frontend', [ErrorType::UNUSED_DEPENDENCY])
    // Only used behind version checks for TYPO3 v13/v14, while the lock file pins v12.4
    ->ignoreUnknownClasses([
        'TYPO3\\CMS\\Backend\\Template\\Components\\ComponentGroup',
        'TYPO3\\CMS\\Backend\\Toolbar\\InformationStatus',
        'TYPO3\\CMS\\Core\\View\\ViewFactoryData',
        'TYPO3\\CMS\\Core\\View\\ViewFactoryInterface',
    ])
;

return $configuration;
