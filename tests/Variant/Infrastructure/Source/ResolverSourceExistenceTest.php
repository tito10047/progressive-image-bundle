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

namespace Tito10047\ProgressiveImageBundle\Tests\Variant\Infrastructure\Source;

use PHPUnit\Framework\TestCase;
use Tito10047\ProgressiveImageBundle\Resolver\FileSystemResolver;
use Tito10047\ProgressiveImageBundle\Variant\Domain\Model\SourcePath;
use Tito10047\ProgressiveImageBundle\Variant\Infrastructure\Source\ResolverSourceExistence;

final class ResolverSourceExistenceTest extends TestCase
{
    private ResolverSourceExistence $existence;

    protected function setUp(): void
    {
        $this->existence = new ResolverSourceExistence(new FileSystemResolver([__DIR__.'/../../../Fixtures']));
    }

    public function testResolvableLocalSourceExists(): void
    {
        self::assertTrue($this->existence->exists(new SourcePath('test.png')));
    }

    public function testUnresolvableLocalSourceDoesNotExist(): void
    {
        self::assertFalse($this->existence->exists(new SourcePath('missing.png')));
    }

    public function testRemoteSourceIsAssumedToExist(): void
    {
        self::assertTrue($this->existence->exists(new SourcePath('https://images.example.com/missing.png')));
    }
}
