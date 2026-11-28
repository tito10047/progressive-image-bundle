<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Metadata;

use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Tito10047\ProgressiveImageBundle\Exception\ImageProcessingException;
use Tito10047\ProgressiveImageBundle\Exception\PathResolutionException;
use Tito10047\ProgressiveImageBundle\Service\MetadataReaderInterface;

final class ComputeImageMetadataHandler
{
    public function __construct(
        private readonly MetadataReaderInterface $reader,
    ) {
    }

    public function __invoke(ComputeImageMetadata $message): void
    {
        try {
            $this->reader->warm($message->src);
        } catch (PathResolutionException|ImageProcessingException $e) {
            // A missing or undecodable file will not heal by retrying the message; the next
            // render defers the source again once its provisional entry expires.
            throw new UnrecoverableMessageHandlingException(sprintf('Metadata of "%s" cannot be computed: %s', $message->src, $e->getMessage()), 0, $e);
        }
    }
}
