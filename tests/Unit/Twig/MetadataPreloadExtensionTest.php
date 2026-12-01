<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Tests\Unit\Twig;

use PHPUnit\Framework\TestCase;
use Tito10047\ProgressiveImageBundle\Service\MetadataPreloaderInterface;
use Tito10047\ProgressiveImageBundle\Twig\MetadataPreloadExtension;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class MetadataPreloadExtensionTest extends TestCase
{
    public function testPassesTheSourcesToThePreloaderAndPrintsNothing(): void
    {
        $preloader = new class implements MetadataPreloaderInterface {
            /** @var list<list<string|\Stringable|null>> */
            public array $batches = [];

            public function preload(iterable $sources): void
            {
                $this->batches[] = [...$sources];
            }
        };
        $twig = new Environment(new ArrayLoader([
            'list.html.twig' => '[{{ pgi_preload_metadata(cards|map(card => card.image)) }}]',
        ]));
        $twig->addExtension(new MetadataPreloadExtension($preloader));

        $html = $twig->render('list.html.twig', ['cards' => [['image' => 'a.png'], ['image' => null]]]);

        $this->assertSame('[]', $html);
        $this->assertSame([['a.png', null]], $preloader->batches);
    }
}
