<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Analyzer;

use kornrunner\Blurhash\Blurhash;
use Tito10047\ProgressiveImageBundle\DTO\ImageMetadata;
use Tito10047\ProgressiveImageBundle\Exception\ImageProcessingException;
use Tito10047\ProgressiveImageBundle\Loader\LoaderInterface;

final class ImagickAnalyzer implements ImageAnalyzerInterface
{
    /**
     * Longest side of the pixel grid the Blurhash is computed over — see GdImageAnalyzer.
     */
    private const SAMPLE_SIZE = 32;

    /**
     * Lower bound for libjpeg's DCT scaling ("jpeg:size"): JPEGs are decoded directly at
     * the smallest 1/2, 1/4 or 1/8 scale that still covers this size, instead of
     * materialising every pixel of a multi-megapixel photo only to throw them away.
     */
    private const JPEG_DECODE_HINT = 4 * self::SAMPLE_SIZE;

    public function __construct(
        private readonly int $componentsX = 4,
        private readonly int $componentsY = 3,
    ) {
    }

    public function analyze(LoaderInterface $loader, string $path): ImageMetadata
    {
        $image = new \Imagick();

        try {
            $data = stream_get_contents($loader->load($path));
            if (false === $data) {
                throw new ImageProcessingException('Failed to load data from loader for path: '.$path);
            }

            // With the decode hint applied Imagick only ever sees the reduced image, so the
            // original dimensions have to come from the JPEG header instead.
            $header = getimagesizefromstring($data);
            $isJpeg = false !== $header && IMAGETYPE_JPEG === $header[2];
            if ($isJpeg) {
                $image->setOption('jpeg:size', sprintf('%1$dx%1$d', self::JPEG_DECODE_HINT));
            }

            $image->readImageBlob($data);
            $orgWidth = $isJpeg ? $header[0] : $image->getImageWidth();
            $orgHeight = $isJpeg ? $header[1] : $image->getImageHeight();
            $image->thumbnailImage(self::SAMPLE_SIZE, self::SAMPLE_SIZE, true);
            $width = $image->getImageWidth();
            $height = $image->getImageHeight();

            self::assertValidDimensions($width, $height);

            $pixels = $image->exportImagePixels(0, 0, $width, $height, 'RGB', \Imagick::PIXEL_CHAR);

            $formattedPixels = [];
            for ($y = 0; $y < $height; ++$y) {
                $row = [];
                for ($x = 0; $x < $width; ++$x) {
                    $offset = ($y * $width + $x) * 3;
                    $row[] = [
                        $pixels[$offset],
                        $pixels[$offset + 1],
                        $pixels[$offset + 2],
                    ];
                }
                $formattedPixels[] = $row;
            }
        } catch (ImageProcessingException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ImageProcessingException('Imagick could not load data from stream: '.$e->getMessage());
        } finally {
            $image->clear();
        }

        $hash = Blurhash::encode($formattedPixels, $this->componentsX, $this->componentsY);

        return new ImageMetadata(
            $hash,
            $orgWidth,
            $orgHeight
        );
    }

    private static function assertValidDimensions(int $width, int $height): void
    {
        if ($width < 1 || $height < 1) {
            throw new ImageProcessingException(sprintf('Cannot compute pixel data for a degenerate image (width=%d, height=%d).', $width, $height));
        }
    }
}
