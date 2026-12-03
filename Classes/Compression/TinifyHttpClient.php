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

use ReflectionException;
use ReflectionProperty;
use Tinify\Client;

use function explode;
use function is_array;
use function is_string;
use function ltrim;
use function min;
use function parse_url;
use function str_ends_with;
use function strtolower;
use function trim;

/**
 * TinifyHttpClient.
 *
 * The SDK client sets no cURL timeout, so an unresponsive API blocks the
 * request that started it without an upper bound. The SDK has no setting for
 * it and keeps its cURL options private, hence the reflection: one place that
 * depends on the SDK's internals (tinify/tinify ^1.7). Its own proxy setting
 * only reaches the client the SDK builds itself, which this class replaces, so
 * TYPO3's HTTP proxy is handed to the constructor here instead.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
final class TinifyHttpClient extends Client
{
    private const MAX_CONNECT_TIMEOUT = 10;
    private const API_HOST = 'api.tinify.com';

    public static function create(string $apiKey, int $timeoutSeconds): self
    {
        $proxy = self::resolveProxy();
        $client = new self($apiKey, null, $proxy);

        try {
            $options = new ReflectionProperty(Client::class, 'options');
            /** @var array<int, mixed> $current */
            $current = $options->getValue($client);
            // `+`, not a spread: the integer keys are cURL option constants and must survive.
            // The SDK constructor takes host and port of a proxy but always sets the HTTP proxy type.
            $proxyType = null === $proxy ? null : self::proxyType($proxy);
            $options->setValue($client, (null === $proxyType ? [] : [\CURLOPT_PROXYTYPE => $proxyType]) + $current + [
                \CURLOPT_TIMEOUT => $timeoutSeconds,
                \CURLOPT_CONNECTTIMEOUT => min(self::MAX_CONNECT_TIMEOUT, $timeoutSeconds),
            ]);
        } catch (ReflectionException) {
            // A later SDK release changed its internals: keep working, without the timeouts.
        }

        return $client;
    }

    private static function resolveProxy(): ?string
    {
        $proxy = $GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy'] ?? null;

        // An array is keyed by the scheme of the request, and the API is reached over https.
        if (is_array($proxy)) {
            return self::isExcludedFromProxy($proxy['no'] ?? []) ? null : self::asProxyUrl($proxy['https'] ?? null);
        }

        return self::asProxyUrl($proxy);
    }

    private static function proxyType(string $proxy): ?int
    {
        return match (strtolower((string) parse_url($proxy, \PHP_URL_SCHEME))) {
            'https' => \CURLPROXY_HTTPS,
            'socks4' => \CURLPROXY_SOCKS4,
            'socks4a' => \CURLPROXY_SOCKS4A,
            'socks5' => \CURLPROXY_SOCKS5,
            'socks5h' => \CURLPROXY_SOCKS5_HOSTNAME,
            default => null,
        };
    }

    private static function asProxyUrl(mixed $proxy): ?string
    {
        return is_string($proxy) && '' !== $proxy ? $proxy : null;
    }

    /**
     * Same rules as Guzzle's `no` list, which TYPO3 hands it: `*` excludes
     * everything, a host entry matches the host and its subdomains.
     */
    private static function isExcludedFromProxy(mixed $noProxy): bool
    {
        $entries = is_string($noProxy) ? explode(',', $noProxy) : (is_array($noProxy) ? $noProxy : []);

        foreach ($entries as $entry) {
            $entry = ltrim(trim((string) $entry), '.');

            if ('*' === $entry || (self::API_HOST === $entry || str_ends_with(self::API_HOST, '.'.$entry)) && '' !== $entry) {
                return true;
            }
        }

        return false;
    }
}
