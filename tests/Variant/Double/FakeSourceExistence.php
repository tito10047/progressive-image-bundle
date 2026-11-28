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

namespace Tito10047\ProgressiveImageBundle\Tests\Variant\Double;

use Tito10047\ProgressiveImageBundle\Variant\Application\Port\SourceExistence;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Model\SourcePath;

final class FakeSourceExistence implements SourceExistence
{
    /** @var array<string, true> */
    private array $missing = [];
    private int $lookups = 0;

    public function markMissing(string $source): void
    {
        $this->missing[$source] = true;
    }

    public function exists(SourcePath $source): bool
    {
        ++$this->lookups;

        return !isset($this->missing[$source->value]);
    }

    public function lookups(): int
    {
        return $this->lookups;
    }
}
