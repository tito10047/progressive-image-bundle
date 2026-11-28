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
use Tito10047\ProgressiveImageBundle\Analyzer\ImagickAnalyzer;
use Tito10047\ProgressiveImageBundle\DTO\ImageMetadata;
use Tito10047\ProgressiveImageBundle\Exception\ImageProcessingException;
use Tito10047\ProgressiveImageBundle\Loader\LoaderInterface;

class ImagickAnalyzerTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick extension is not available.');
        }
    }

    public function testAnalyze(): void
    {
        $loader = $this->createMock(LoaderInterface::class);
        $path = 'tests/Fixtures/test.png';

        $stream = fopen($path, 'rb');
        $loader->expects($this->once())
            ->method('load')
            ->with($path)
            ->willReturn($stream);

        $analyzer = new ImagickAnalyzer();
        $metadata = $analyzer->analyze($loader, $path);

        $this->assertInstanceOf(ImageMetadata::class, $metadata);
        $this->assertGreaterThanOrEqual(60, $metadata->width);
        $this->assertGreaterThanOrEqual(60, $metadata->height);
        $this->assertIsString($metadata->originalHash);

        fclose($stream);
    }

    public function testAnalyzeWrapsNonImagickThrowablesIntoImageProcessingException(): void
    {
        $loader = $this->createMock(LoaderInterface::class);
        $path = 'tests/Fixtures/test.png';

        // A closed resource makes Imagick::readImageFile() raise a \TypeError,
        // not an \ImagickException — this must still be wrapped.
        $stream = fopen($path, 'rb');
        fclose($stream);
        $loader->expects($this->once())->method('load')->willReturn($stream);

        $analyzer = new ImagickAnalyzer();

        $this->expectException(ImageProcessingException::class);
        $analyzer->analyze($loader, $path);
    }

    public function testAssertValidDimensionsThrowsForZeroWidth(): void
    {
        $this->expectException(ImageProcessingException::class);

        $method = new \ReflectionMethod(ImagickAnalyzer::class, 'assertValidDimensions');
        $method->invoke(null, 0, 10);
    }

    public function testAssertValidDimensionsThrowsForZeroHeight(): void
    {
        $this->expectException(ImageProcessingException::class);

        $method = new \ReflectionMethod(ImagickAnalyzer::class, 'assertValidDimensions');
        $method->invoke(null, 10, 0);
    }

    public function testAnalyzeReportsOriginalJpegDimensionsDespiteReducedDecoding(): void
    {
        $image = imagecreatetruecolor(4000, 2500);
        imagefilledrectangle($image, 0, 0, 1999, 2499, (int) imagecolorallocate($image, 200, 30, 30));
        ob_start();
        imagejpeg($image, null, 85);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, (string) ob_get_clean());
        rewind($stream);
        $loader = $this->createStub(LoaderInterface::class);
        $loader->method('load')->willReturn($stream);

        $metadata = (new ImagickAnalyzer())->analyze($loader, 'large.jpg');
        fclose($stream);

        $this->assertSame([4000, 2500], [$metadata->width, $metadata->height]);
        // The left half is red: the decoded placeholder must still show it there.
        $pixel = \kornrunner\Blurhash\Blurhash::decode($metadata->originalHash, 8, 5)[2][0];
        $this->assertGreaterThan($pixel[1] + 100, $pixel[0]);
    }

    public function testAnalyzeReportsExactDimensionsOfKnownJpeg(): void
    {
        $path = 'tests/Fixtures/otuzovanie_prve.jpeg';
        $loader = $this->createStub(LoaderInterface::class);
        $loader->method('load')->willReturnCallback(static fn () => fopen($path, 'rb'));

        $metadata = (new ImagickAnalyzer())->analyze($loader, $path);

        $this->assertSame([976, 1734], [$metadata->width, $metadata->height]);
    }
}
