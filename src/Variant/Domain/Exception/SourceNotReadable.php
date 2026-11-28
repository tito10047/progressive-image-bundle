<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Tito10047\ProgressiveImageBundle\Variant\Domain\Exception;

/**
 * The source of a variant could not be read. Its subclasses are the failures that do not
 * go away by trying again (SourceNotFound, InvalidSourceImage); a plain SourceNotReadable
 * may well be transient (a timeout, an HTTP 5xx).
 */
class SourceNotReadable extends VariantDomainException
{
}
