<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Tests\Unit\Analyzer;

use PHPUnit\Framework\TestCase;
use Tito10047\ProgressiveImageBundle\Analyzer\GdImageAnalyzer;
use Tito10047\ProgressiveImageBundle\DTO\ImageMetadata;
use Tito10047\ProgressiveImageBundle\Exception\ImageProcessingException;
use Tito10047\ProgressiveImageBundle\Loader\LoaderInterface;

class GdImageAnalyzerTest extends TestCase
{
    public function testAnalyze(): void
    {
        $loader = $this->createMock(LoaderInterface::class);
        $path = 'tests/Fixtures/test.png';

        $stream = fopen($path, 'rb');
        $loader->expects($this->once())
            ->method('load')
            ->with($path)
            ->willReturn($stream);

        $analyzer = new GdImageAnalyzer();
        $metadata = $analyzer->analyze($loader, $path);

        $this->assertInstanceOf(ImageMetadata::class, $metadata);
        $this->assertSame(100, $metadata->width);
        $this->assertSame(100, $metadata->height);
        $this->assertIsString($metadata->originalHash);

        fclose($stream);
    }

    public function testAnalyzeThrowsWithDiagnosticGdMessageForCorruptData(): void
    {
        $loader = $this->createMock(LoaderInterface::class);
        $path = 'tests/Fixtures/corrupt.bin';

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'not an image at all, definitely garbage bytes');
        rewind($stream);
        $loader->expects($this->once())->method('load')->willReturn($stream);

        $analyzer = new GdImageAnalyzer();

        try {
            $analyzer->analyze($loader, $path);
            $this->fail('Expected ImageProcessingException to be thrown.');
        } catch (ImageProcessingException $e) {
            $this->assertStringContainsString($path, $e->getMessage());
            $this->assertStringContainsString('recognized format', $e->getMessage());
        } finally {
            fclose($stream);
        }
    }

    public function testCalculateTargetDimensionsThrowsForZeroHeight(): void
    {
        $this->expectException(ImageProcessingException::class);

        $method = new \ReflectionMethod(GdImageAnalyzer::class, 'calculateTargetDimensions');
        $method->invoke(null, 100, 0, 32);
    }

    public function testCalculateTargetDimensionsThrowsForZeroWidth(): void
    {
        $this->expectException(ImageProcessingException::class);

        $method = new \ReflectionMethod(GdImageAnalyzer::class, 'calculateTargetDimensions');
        $method->invoke(null, 0, 100, 32);
    }

    public function testCalculateTargetDimensionsPreservesAspectRatioForWideImage(): void
    {
        $method = new \ReflectionMethod(GdImageAnalyzer::class, 'calculateTargetDimensions');

        [$width, $height] = $method->invoke(null, 200, 100, 32);

        $this->assertSame(32, $width);
        $this->assertSame(16, $height);
    }

    public function testCalculateTargetDimensionsPreservesAspectRatioForTallImage(): void
    {
        $method = new \ReflectionMethod(GdImageAnalyzer::class, 'calculateTargetDimensions');

        [$width, $height] = $method->invoke(null, 100, 200, 32);

        $this->assertSame(16, $width);
        $this->assertSame(32, $height);
    }

    public function testCalculateTargetDimensionsNeverCollapsesTheShortSideToZero(): void
    {
        $method = new \ReflectionMethod(GdImageAnalyzer::class, 'calculateTargetDimensions');

        [$width, $height] = $method->invoke(null, 6000, 10, 32);

        $this->assertSame(32, $width);
        $this->assertSame(1, $height);
    }

    public function testBlendAlphaLeavesOpaquePixelUnchanged(): void
    {
        $rgba = self::gdColorAt(10, 20, 30, 0);

        $method = new \ReflectionMethod(GdImageAnalyzer::class, 'blendAlpha');
        [$r, $g, $b] = $method->invoke(null, $rgba);

        $this->assertSame([10, 20, 30], [$r, $g, $b]);
    }

    public function testBlendAlphaBlendsFullyTransparentPixelToWhite(): void
    {
        $rgba = self::gdColorAt(10, 20, 30, 127);

        $method = new \ReflectionMethod(GdImageAnalyzer::class, 'blendAlpha');
        [$r, $g, $b] = $method->invoke(null, $rgba);

        $this->assertSame([255, 255, 255], [$r, $g, $b]);
    }

    public function testBlendAlphaBlendsSemiTransparentPixelTowardWhite(): void
    {
        $rgba = self::gdColorAt(0, 0, 0, 64);

        $method = new \ReflectionMethod(GdImageAnalyzer::class, 'blendAlpha');
        [$r, $g, $b] = $method->invoke(null, $rgba);

        $this->assertSame([129, 129, 129], [$r, $g, $b]);
    }

    public function testAnalyzePreservesTransparencyThroughResizeInsteadOfBlackHalo(): void
    {
        $src = imagecreatetruecolor(20, 20);
        imagesavealpha($src, true);
        imagealphablending($src, false);
        $transparent = imagecolorallocatealpha($src, 200, 200, 200, 127);
        imagefill($src, 0, 0, $transparent);
        ob_start();
        imagepng($src);
        $data = ob_get_clean();

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $data);
        rewind($stream);

        $loader = $this->createMock(LoaderInterface::class);
        $loader->expects($this->once())->method('load')->willReturn($stream);

        $analyzer = new GdImageAnalyzer();
        $metadata = $analyzer->analyze($loader, 'tests/Fixtures/transparent.png');
        fclose($stream);

        // A fully transparent source should blend to white, never to black.
        $decoded = \kornrunner\Blurhash\Blurhash::decode($metadata->originalHash, 4, 4);
        $pixel = $decoded[0][0];
        $this->assertGreaterThan(200, $pixel[0]);
        $this->assertGreaterThan(200, $pixel[1]);
        $this->assertGreaterThan(200, $pixel[2]);
    }

    public function testAnalyzeReturnsExactDimensionsAndStableHashForKnownImage(): void
    {
        $path = 'tests/Fixtures/otuzovanie_prve.jpeg';

        $first = (new GdImageAnalyzer())->analyze(self::loaderFor($path), $path);
        $second = (new GdImageAnalyzer())->analyze(self::loaderFor($path), $path);

        $this->assertSame([976, 1734], [$first->width, $first->height]);
        $this->assertSame('LITSUA~qof~q-;ofj[j[j[fQayj[', $first->originalHash);
        $this->assertSame($first->originalHash, $second->originalHash);
    }

    public function testAnalyzeOfLargePhotoIsDominatedByDecodingNotResampling(): void
    {
        $data = self::largeJpeg(6000, 3400);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $data);
        rewind($stream);
        $loader = $this->createStub(LoaderInterface::class);
        $loader->method('load')->willReturn($stream);

        $decodeStart = hrtime(true);
        imagecreatefromstring($data);
        $decodeNs = hrtime(true) - $decodeStart;

        $analyzeStart = hrtime(true);
        $metadata = (new GdImageAnalyzer())->analyze($loader, 'large.jpg');
        $analyzeNs = hrtime(true) - $analyzeStart;
        fclose($stream);

        $this->assertSame([6000, 3400], [$metadata->width, $metadata->height]);
        // Measured against this machine's own decode time so the bound holds on slow CI
        // runners too. Resampling straight from full resolution cost 2-3x the decode on
        // its own; the bounded pipeline adds only a few milliseconds on top of it.
        $this->assertLessThan(
            2 * $decodeNs + 50_000_000,
            $analyzeNs,
            sprintf('analyze() took %.1f ms for a decode of %.1f ms.', $analyzeNs / 1e6, $decodeNs / 1e6),
        );
    }

    public function testAnalyzeKeepsTransparencyOfLargePaletteImage(): void
    {
        $src = imagecreate(600, 400);
        $transparent = imagecolorallocate($src, 0, 0, 0);
        imagecolortransparent($src, $transparent);
        imagefill($src, 0, 0, $transparent);
        ob_start();
        imagegif($src);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, (string) ob_get_clean());
        rewind($stream);
        $loader = $this->createStub(LoaderInterface::class);
        $loader->method('load')->willReturn($stream);

        $metadata = (new GdImageAnalyzer())->analyze($loader, 'transparent.gif');
        fclose($stream);

        $this->assertSame([600, 400], [$metadata->width, $metadata->height]);
        // The transparent palette entry is black: it must blend to white, not leak through.
        $pixel = \kornrunner\Blurhash\Blurhash::decode($metadata->originalHash, 4, 4)[0][0];
        $this->assertGreaterThan(200, min($pixel));
    }

    private static function loaderFor(string $path): LoaderInterface
    {
        return new class($path) implements LoaderInterface {
            public function __construct(private readonly string $path)
            {
            }

            public function load(string $path)
            {
                $stream = fopen($this->path, 'rb');
                \assert(false !== $stream);

                return $stream;
            }
        };
    }

    private static function largeJpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        mt_srand(42);
        for ($i = 0; $i < 200; ++$i) {
            $color = imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
            imagefilledellipse($image, mt_rand(0, $width), mt_rand(0, $height), mt_rand(50, 1500), mt_rand(50, 1500), $color);
        }
        ob_start();
        imagejpeg($image, null, 85);

        return (string) ob_get_clean();
    }

    private static function gdColorAt(int $r, int $g, int $b, int $alpha): int
    {
        $im = imagecreatetruecolor(1, 1);
        imagesavealpha($im, true);
        imagealphablending($im, false);
        $color = imagecolorallocatealpha($im, $r, $g, $b, $alpha);
        imagesetpixel($im, 0, 0, $color);

        return imagecolorat($im, 0, 0);
    }
}
