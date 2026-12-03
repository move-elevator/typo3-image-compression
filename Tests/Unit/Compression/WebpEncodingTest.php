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

use MoveElevator\Typo3ImageCompression\Compression\WebpEncoding;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

use function chr;
use function strlen;

/**
 * WebpEncodingTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @author Ronny Hauptvogel <rh@move-elevator.de>
 * @license GPL-2.0-or-later
 */
#[CoversClass(WebpEncoding::class)]
final class WebpEncodingTest extends TestCase
{
    /**
     * @var string[]
     */
    private array $tmpFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $tmpFile) {
            if (file_exists($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    /**
     * @return array<string, array{string, WebpEncoding}>
     */
    public static function bitstreamProvider(): array
    {
        $vp8x = static fn (int $flags): string => self::chunk('VP8X', chr($flags)."\0\0\0".str_repeat("\0", 6));

        return [
            'simple lossy' => [self::riff(self::chunk('VP8 ', 'lossy-data')), WebpEncoding::Lossy],
            'simple lossless' => [self::riff(self::chunk('VP8L', 'lossless-data')), WebpEncoding::Lossless],
            'extended lossy with alpha chunk first' => [self::riff($vp8x(0x10).self::chunk('ALPH', 'abc').self::chunk('VP8 ', 'lossy-data')), WebpEncoding::Lossy],
            'extended lossless behind an odd sized chunk' => [self::riff($vp8x(0x10).self::chunk('ICCP', 'odd').self::chunk('VP8L', 'x')), WebpEncoding::Lossless],
            'animated by flag' => [self::riff($vp8x(0x02).self::chunk('ANIM', "\0\0\0\0\0\0").self::chunk('ANMF', str_repeat("\0", 16))), WebpEncoding::Animated],
            'animated flag wins over a bitstream chunk' => [self::riff($vp8x(0x12).self::chunk('VP8L', 'x')), WebpEncoding::Animated],
            'not a riff container' => ['GIF89a'.str_repeat("\0", 40), WebpEncoding::Unknown],
            'riff but not webp' => ['RIFF'.pack('V', 12).'WAVE'.self::chunk('fmt ', 'data'), WebpEncoding::Unknown],
            'no bitstream chunk' => [self::riff(self::chunk('EXIF', 'only-metadata')), WebpEncoding::Unknown],
            'truncated inside a chunk header' => ['RIFF'.pack('V', 12).'WEBPVP8', WebpEncoding::Unknown],
            'empty file' => ['', WebpEncoding::Unknown],
        ];
    }

    #[Test]
    #[DataProvider('bitstreamProvider')]
    public function fromFileDetectsTheEncodingFromTheContainer(string $bytes, WebpEncoding $expected): void
    {
        self::assertSame($expected, WebpEncoding::fromFile($this->createTmpFile($bytes)));
    }

    #[Test]
    public function fromFileReturnsUnknownForAMissingFile(): void
    {
        self::assertSame(WebpEncoding::Unknown, WebpEncoding::fromFile(sys_get_temp_dir().'/does-not-exist-'.bin2hex(random_bytes(8)).'.webp'));
    }

    #[Test]
    public function fromFileRecognisesRealFilesWrittenByGd(): void
    {
        $image = imagecreatetruecolor(8, 8);
        $lossy = sys_get_temp_dir().'/we_'.bin2hex(random_bytes(8)).'.webp';
        $lossless = sys_get_temp_dir().'/we_'.bin2hex(random_bytes(8)).'.webp';
        $this->tmpFiles = [$lossy, $lossless];
        imagewebp($image, $lossy, 80);
        imagewebp($image, $lossless, \IMG_WEBP_LOSSLESS);

        self::assertSame(WebpEncoding::Lossy, WebpEncoding::fromFile($lossy));
        self::assertSame(WebpEncoding::Lossless, WebpEncoding::fromFile($lossless));
    }

    private static function chunk(string $fourCc, string $data): string
    {
        return $fourCc.pack('V', strlen($data)).$data.(1 === strlen($data) % 2 ? "\0" : '');
    }

    private static function riff(string $chunks): string
    {
        return 'RIFF'.pack('V', 4 + strlen($chunks)).'WEBP'.$chunks;
    }

    private function createTmpFile(string $content): string
    {
        $tmpFile = sys_get_temp_dir().'/we_'.bin2hex(random_bytes(8)).'.webp';
        file_put_contents($tmpFile, $content);
        $this->tmpFiles[] = $tmpFile;

        return $tmpFile;
    }
}
