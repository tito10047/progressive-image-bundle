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

final class GdImageAnalyzer implements ImageAnalyzerInterface
{
    /**
     * Longest side of the pixel grid the Blurhash is computed over. A 4x3-component hash
     * only captures very low frequencies, so sampling more pixels just multiplies the
     * encoder's cost (it is O(pixels x components)) without changing the placeholder.
     */
    private const SAMPLE_SIZE = 32;

    /**
     * Longest side of the cheap intermediate downscale. imagecopyresampled() visits every
     * source pixel, which dominates the analysis of large photos (~100 ms for a 6000 px
     * JPEG, more than decoding it); a nearest-neighbour pass down to this size first
     * bounds that work, while the final area-averaged resample still averages 8x8
     * samples per output pixel, so the placeholder stays alias-free.
     */
    private const PRESCALE_SIZE = 256;

    public function __construct(
        private readonly int $componentsX = 4,
        private readonly int $componentsY = 3,
    ) {
    }

    public function analyze(LoaderInterface $loader, string $path): ImageMetadata
    {
        $stream = $loader->load($path);
        $data = stream_get_contents($stream);

        if (false === $data) {
            throw new ImageProcessingException('Failed to load data from loader for path: '.$path);
        }

        $gdWarning = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$gdWarning): bool {
            $gdWarning = $errstr;

            return true;
        });
        try {
            $image = imagecreatefromstring($data);
        } finally {
            restore_error_handler();
        }
        if (false === $image) {
            throw new ImageProcessingException(sprintf('GD could not load image from data for path: %s%s', $path, null !== $gdWarning ? ' ('.$gdWarning.')' : ''));
        }

        $width = imagesx($image);
        $height = imagesy($image);

        [$targetWidth, $targetHeight] = self::calculateTargetDimensions($width, $height, self::SAMPLE_SIZE);
        $resizedImage = self::downscale(self::prescale($image, $width, $height), $targetWidth, $targetHeight);

        $pixels = [];
        for ($y = 0; $y < $targetHeight; ++$y) {
            $row = [];
            for ($x = 0; $x < $targetWidth; ++$x) {
                $rgba = imagecolorat($resizedImage, $x, $y);
                if (false === $rgba) {
                    throw new ImageProcessingException(sprintf('GD could not read pixel %d,%d of the %dx%d sample for path: %s', $x, $y, $targetWidth, $targetHeight, $path));
                }
                $row[] = self::blendAlpha($rgba);
            }
            $pixels[] = $row;
        }

        $hash = Blurhash::encode($pixels, $this->componentsX, $this->componentsY);

        return new ImageMetadata(
            $hash,
            $width,
            $height
        );
    }

    /**
     * Cheaply shrinks a large image to at most PRESCALE_SIZE on its longest side; smaller
     * images are returned untouched.
     */
    private static function prescale(\GdImage $image, int $width, int $height): \GdImage
    {
        if (max($width, $height) <= self::PRESCALE_SIZE) {
            return $image;
        }

        // imagescale() on a palette image (GIF, 8-bit PNG) would resample palette indexes
        // rather than colors; promoting it first also turns its transparent index into a
        // real alpha channel.
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);

        [$prescaledWidth, $prescaledHeight] = self::calculateTargetDimensions($width, $height, self::PRESCALE_SIZE);
        // Nearest-neighbour on purpose: GD's IMG_BILINEAR_FIXED both darkens colors through
        // its fixed-point rounding and drops the alpha of pixels matching a transparent
        // color, while the averaging that matters already happens in downscale().
        $prescaled = imagescale($image, $prescaledWidth, $prescaledHeight, IMG_NEAREST_NEIGHBOUR);
        if (false === $prescaled) {
            throw new ImageProcessingException(sprintf('GD could not downscale a %dx%d image to %dx%d.', $width, $height, $prescaledWidth, $prescaledHeight));
        }

        return $prescaled;
    }

    /**
     * @param int<1, max> $targetWidth
     * @param int<1, max> $targetHeight
     */
    private static function downscale(\GdImage $image, int $targetWidth, int $targetHeight): \GdImage
    {
        $resized = imagecreatetruecolor($targetWidth, $targetHeight);
        // Preserve the alpha channel through the resample step instead of
        // compositing transparent areas onto an opaque black canvas.
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, imagesx($image), imagesy($image));

        return $resized;
    }

    /**
     * Fits $width x $height into a $longestSide square, preserving the aspect ratio.
     *
     * @param int<1, max> $longestSide
     *
     * @return array{0: int<1, max>, 1: int<1, max>}
     */
    private static function calculateTargetDimensions(int $width, int $height, int $longestSide): array
    {
        if ($width < 1 || $height < 1) {
            throw new ImageProcessingException(sprintf('Cannot compute thumbnail dimensions for a degenerate image (width=%d, height=%d).', $width, $height));
        }

        if ($width > $height) {
            return [$longestSide, max(1, (int) round($height * ($longestSide / $width)))];
        }

        return [max(1, (int) round($width * ($longestSide / $height))), $longestSide];
    }

    /**
     * Blends a GD truecolor+alpha pixel onto a neutral white background so that
     * transparent/semi-transparent areas contribute a neutral color to the
     * Blurhash instead of a dark halo from the discarded alpha channel.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private static function blendAlpha(int $rgba): array
    {
        $alpha = ($rgba >> 24) & 0x7F;
        $r = ($rgba >> 16) & 0xFF;
        $g = ($rgba >> 8) & 0xFF;
        $b = $rgba & 0xFF;

        if (0 === $alpha) {
            return [$r, $g, $b];
        }

        $opacity = 1 - ($alpha / 127);

        return [
            (int) round($r * $opacity + 255 * (1 - $opacity)),
            (int) round($g * $opacity + 255 * (1 - $opacity)),
            (int) round($b * $opacity + 255 * (1 - $opacity)),
        ];
    }
}
