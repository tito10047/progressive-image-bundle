<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Tests\Unit\Metadata;

use PHPUnit\Framework\TestCase;
use Tito10047\ProgressiveImageBundle\Metadata\MetadataCacheEntry;
use Tito10047\ProgressiveImageBundle\Metadata\MetadataRegistry;

final class MetadataRegistryTest extends TestCase
{
    public function testHoldsWhatWasSetUntilReset(): void
    {
        $registry = new MetadataRegistry();
        $entry = MetadataCacheEntry::unresolvable();

        $registry->set('a', $entry);
        $this->assertTrue($registry->has('a'));
        $this->assertSame($entry, $registry->get('a'));
        $this->assertNull($registry->get('b'));

        $registry->reset();
        $this->assertFalse($registry->has('a'));
        $this->assertSame(0, $registry->count());
    }

    public function testForgetDropsASingleEntry(): void
    {
        $registry = new MetadataRegistry();
        $registry->set('a', MetadataCacheEntry::unresolvable());
        $registry->set('b', MetadataCacheEntry::unresolvable());

        $registry->forget('a');

        $this->assertFalse($registry->has('a'));
        $this->assertTrue($registry->has('b'));
    }

    public function testDropsTheLeastRecentlySetEntryBeyondItsCapacity(): void
    {
        $registry = new MetadataRegistry(capacity: 2);
        $registry->set('a', MetadataCacheEntry::unresolvable());
        $registry->set('b', MetadataCacheEntry::unresolvable());
        $registry->set('a', MetadataCacheEntry::unresolvable());

        $registry->set('c', MetadataCacheEntry::unresolvable());

        $this->assertSame(2, $registry->count());
        $this->assertFalse($registry->has('b'));
        $this->assertTrue($registry->has('a'));
        $this->assertTrue($registry->has('c'));
    }
}
