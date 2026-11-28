<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Tests\Functional\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Tito10047\ProgressiveImageBundle\Service\MetadataReaderInterface;
use Tito10047\ProgressiveImageBundle\Tests\Integration\PGITestCase;

final class MetadataWarmCommandTest extends PGITestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/pgi_metadata_warm_'.bin2hex(random_bytes(6));
        $fs = new Filesystem();
        $fs->copy(__DIR__.'/../Fixtures/images/test.png', $this->root.'/public/uploads/a.png');
        $fs->copy(__DIR__.'/../Fixtures/images/test.png', $this->root.'/public/uploads/nested/b.PNG');
        $fs->dumpFile($this->root.'/public/uploads/readme.txt', 'not an image');

        self::bootKernel([
            'progressive_image' => [
                'resolvers' => ['default' => ['type' => 'filesystem', 'roots' => [$this->root.'/public']]],
                'metadata' => ['strategy' => 'manual'],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
        parent::tearDown();
    }

    public function testWarmsScannedDirectoriesAndSkipsUpToDateSourcesOnTheNextRun(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--dir' => [$this->root.'/public/uploads'], '--base-dir' => $this->root.'/public']));
        $this->assertStringContainsString('2 source(s): 2 computed, 0 already up to date, 0 failed.', $this->display($tester));

        $reader = self::getContainer()->get(MetadataReaderInterface::class);
        $this->assertInstanceOf(MetadataReaderInterface::class, $reader);
        $this->assertTrue($reader->getMetadata('/uploads/a.png')->hasPlaceholder());
        $this->assertTrue($reader->getMetadata('uploads/nested/b.PNG')->hasPlaceholder());

        $tester->execute(['--dir' => [$this->root.'/public/uploads'], '--base-dir' => $this->root.'/public']);
        $this->assertStringContainsString('2 source(s): 0 computed, 2 already up to date, 0 failed.', $this->display($tester));

        $tester->execute(['sources' => ['/uploads/a.png'], '--force' => true]);
        $this->assertStringContainsString('1 source(s): 1 computed, 0 already up to date, 0 failed.', $this->display($tester));
    }

    public function testReportsUnresolvableSourcesAndFails(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['sources' => ['/uploads/a.png', '/uploads/missing.png']]));
        $display = $this->display($tester);
        $this->assertStringContainsString('/uploads/missing.png', $display);
        $this->assertStringContainsString('2 source(s): 1 computed, 0 already up to date, 1 failed.', $display);
    }

    public function testRejectsADirectoryOutsideTheBaseDirectory(): void
    {
        $this->expectExceptionMessage('is not inside the base directory');

        $this->tester()->execute(['--dir' => [$this->root.'/public/uploads'], '--base-dir' => $this->root.'/elsewhere']);
    }

    private function tester(): CommandTester
    {
        $kernel = self::$kernel;
        $this->assertNotNull($kernel);

        return new CommandTester((new Application($kernel))->find('progressive-image:metadata:warm'));
    }

    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }
}
