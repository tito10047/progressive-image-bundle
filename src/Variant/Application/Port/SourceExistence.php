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

namespace Tito10047\ProgressiveImageBundle\Variant\Application\Port;

use Tito10047\ProgressiveImageBundle\Variant\Domain\Model\SourcePath;

/**
 * Whether a source exists at all — asked before a variant is queued, so a page referencing
 * a missing image does not queue generations that can only fail. Must be cheap (it runs on
 * renders) and must not read the image itself; when existence cannot be told cheaply (a
 * remote source), answer true and let generation find out.
 */
interface SourceExistence
{
    public function exists(SourcePath $source): bool;
}
