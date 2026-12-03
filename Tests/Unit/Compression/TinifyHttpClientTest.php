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

namespace MoveElevator\Typo3ImageCompression\Tests\Unit\Compression;

use MoveElevator\Typo3ImageCompression\Compression\TinifyHttpClient;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Tinify\{Client, ConnectionException};

/**
 * TinifyHttpClientTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(TinifyHttpClient::class)]
final class TinifyHttpClientTest extends TestCase
{
    private mixed $previousProxy;

    protected function setUp(): void
    {
        $this->previousProxy = $GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy'] ?? null;
        unset($GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy']);
    }

    protected function tearDown(): void
    {
        if (null === $this->previousProxy) {
            unset($GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy']);
        } else {
            $GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy'] = $this->previousProxy;
        }
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function timeoutProvider(): array
    {
        return [
            'default command timeout' => [60, 10],
            'short timeout caps the connect timeout' => [7, 7],
        ];
    }

    #[Test]
    #[DataProvider('timeoutProvider')]
    public function itSetsATotalAndAConnectTimeout(int $timeout, int $expectedConnectTimeout): void
    {
        $options = $this->optionsOf(TinifyHttpClient::create('key', $timeout));

        self::assertSame($timeout, $options[\CURLOPT_TIMEOUT]);
        self::assertSame($expectedConnectTimeout, $options[\CURLOPT_CONNECTTIMEOUT]);
    }

    #[Test]
    public function itPassesOnTheTypo3ProxyGivenAsAString(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy'] = 'http://proxy.example:8080';

        $options = $this->optionsOf(TinifyHttpClient::create('key', 30));

        self::assertSame('proxy.example', $options[\CURLOPT_PROXY]);
        self::assertSame(8080, $options[\CURLOPT_PROXYPORT]);
    }

    #[Test]
    public function itUsesTheHttpsEntryOfAProxyArray(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy'] = ['http' => 'http://plain.example:3128', 'https' => 'http://secure.example:3129'];

        $options = $this->optionsOf(TinifyHttpClient::create('key', 30));

        self::assertSame('secure.example', $options[\CURLOPT_PROXY]);
    }

    #[Test]
    public function itDoesNotSendHttpsTrafficThroughAnHttpOnlyProxy(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy'] = ['http' => 'http://plain.example:3128'];

        self::assertArrayNotHasKey(\CURLOPT_PROXY, $this->optionsOf(TinifyHttpClient::create('key', 30)));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function proxySchemeProvider(): array
    {
        return [
            'https proxy' => ['https://proxy.example:8443', \CURLPROXY_HTTPS],
            'socks5' => ['socks5://proxy.example:1080', \CURLPROXY_SOCKS5],
            'socks5h' => ['socks5h://proxy.example:1080', \CURLPROXY_SOCKS5_HOSTNAME],
            'socks4' => ['socks4://proxy.example:1080', \CURLPROXY_SOCKS4],
        ];
    }

    #[Test]
    #[DataProvider('proxySchemeProvider')]
    public function itKeepsTheTransportOfTheProxyScheme(string $proxy, int $expectedType): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy'] = $proxy;

        self::assertSame($expectedType, $this->optionsOf(TinifyHttpClient::create('key', 30))[\CURLOPT_PROXYTYPE]);
    }

    #[Test]
    public function aPlainHttpProxyKeepsTheSdkDefaultType(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy'] = 'http://proxy.example:8080';

        self::assertSame(\CURLPROXY_HTTP, $this->optionsOf(TinifyHttpClient::create('key', 30))[\CURLOPT_PROXYTYPE]);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function noProxyProvider(): array
    {
        return [
            'the api host itself' => [['api.tinify.com']],
            'its domain with a leading dot' => [['.tinify.com']],
            'its domain without a dot' => [['tinify.com']],
            'a comma separated string' => ['localhost, tinify.com'],
            'everything' => [['*']],
        ];
    }

    #[Test]
    #[DataProvider('noProxyProvider')]
    public function itSkipsTheProxyForHostsOnTheNoProxyList(mixed $noProxy): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy'] = ['https' => 'http://secure.example:3129', 'no' => $noProxy];

        self::assertArrayNotHasKey(\CURLOPT_PROXY, $this->optionsOf(TinifyHttpClient::create('key', 30)));
    }

    #[Test]
    public function itKeepsTheProxyWhenTheNoProxyListNamesOtherHosts(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy'] = ['https' => 'http://secure.example:3129', 'no' => ['localhost', 'example.com', 'notinify.com']];

        self::assertSame('secure.example', $this->optionsOf(TinifyHttpClient::create('key', 30))[\CURLOPT_PROXY]);
    }

    #[Test]
    public function itUsesNoProxyWhenTypo3HasNone(): void
    {
        $options = $this->optionsOf(TinifyHttpClient::create('key', 30));

        self::assertArrayNotHasKey(\CURLOPT_PROXY, $options);
    }

    #[Test]
    public function aServerThatNeverAnswersFailsWithinTheTimeoutAsAConnectionError(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertNotFalse($server);
        $port = parse_url((string) stream_socket_get_name($server, false), \PHP_URL_PORT);
        $client = TinifyHttpClient::create('key', 1);
        $start = microtime(true);

        try {
            $client->request('post', 'https://127.0.0.1:'.$port.'/shrink');
            self::fail('The request must not succeed.');
        } catch (ConnectionException) {
            self::assertLessThan(6.0, microtime(true) - $start);
        } finally {
            fclose($server);
        }
    }

    /**
     * @return array<int, mixed>
     */
    private function optionsOf(Client $client): array
    {
        /** @var array<int, mixed> $options */
        $options = (new ReflectionProperty(Client::class, 'options'))->getValue($client);

        return $options;
    }
}
