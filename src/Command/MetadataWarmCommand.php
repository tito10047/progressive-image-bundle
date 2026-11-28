<?php

/*
 * This file is part of the Progressive Image Bundle.
 *
 * (c) Jozef Môstka <https://github.com/tito10047/progressive-image-bundle>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tito10047\ProgressiveImageBundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Path;
use Tito10047\ProgressiveImageBundle\Exception\ImageProcessingException;
use Tito10047\ProgressiveImageBundle\Exception\PathResolutionException;
use Tito10047\ProgressiveImageBundle\Service\MetadataReaderInterface;

/**
 * Computes the metadata (dimensions + Blurhash) of known images ahead of the first request
 * that renders them — from a deploy script, after a bulk import, or as the only computation
 * path under metadata.strategy: manual. Sources whose cached metadata is still up to date
 * are skipped, so running it on every deploy only costs what actually changed.
 */
#[AsCommand(
    name: 'progressive-image:metadata:warm',
    description: 'Computes and caches the dimensions and Blurhash of source images.',
)]
final class MetadataWarmCommand extends Command
{
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];

    public function __construct(
        private readonly MetadataReaderInterface $reader,
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('sources', InputArgument::IS_ARRAY, 'Sources to warm, written as in the src of <twig:pgi:Image> (e.g. /uploads/hero.jpg).')
            ->addOption('dir', 'd', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Directory to scan recursively for images. Repeatable. Relative paths are relative to the project directory.')
            ->addOption('base-dir', null, InputOption::VALUE_REQUIRED, 'Directory the src of a scanned file is relative to, i.e. the web root.', 'public')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Recompute even sources whose cached metadata is up to date.')
            ->setHelp(<<<'HELP'
                The <info>%command.name%</info> command analyzes images so that no request has to:

                  <info>php %command.full_name% /uploads/hero.jpg /uploads/team.png</info>

                Scan whole directories; each file's src is its path relative to <comment>--base-dir</comment>:

                  <info>php %command.full_name% --dir=public/uploads --dir=public/images</info>

                Up-to-date metadata is kept unless <comment>--force</comment> is given.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $sources = self::stringList($input->getArgument('sources'));
        $dirs = self::stringList($input->getOption('dir'));
        $baseDirOption = $input->getOption('base-dir');
        if (!\is_string($baseDirOption) || '' === $baseDirOption) {
            throw new InvalidArgumentException('The --base-dir option must be a directory path.');
        }
        $baseDir = Path::makeAbsolute($baseDirOption, $this->projectDir);
        foreach ($dirs as $dir) {
            array_push($sources, ...$this->scan(Path::makeAbsolute($dir, $this->projectDir), $baseDir));
        }
        $sources = array_values(array_unique($sources));

        if ([] === $sources) {
            $io->warning('Nothing to warm: pass sources as arguments or directories with --dir.');

            return Command::SUCCESS;
        }

        $force = (bool) $input->getOption('force');
        $computed = 0;
        $upToDate = 0;
        $failures = [];

        foreach ($io->progressIterate($sources) as $src) {
            try {
                if ($this->reader->warm($src, $force)) {
                    ++$computed;
                } else {
                    ++$upToDate;
                }
            } catch (PathResolutionException|ImageProcessingException $e) {
                $failures[] = [$src, $e->getMessage()];
            }
        }

        if ([] !== $failures) {
            $io->table(['Source', 'Error'], $failures);
        }

        $summary = sprintf('%d source(s): %d computed, %d already up to date, %d failed.', \count($sources), $computed, $upToDate, \count($failures));
        if ([] !== $failures) {
            $io->error($summary);

            return Command::FAILURE;
        }

        $io->success($summary);

        return Command::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $values): array
    {
        if (!\is_array($values)) {
            throw new InvalidArgumentException(sprintf('Expected a list of strings, got %s.', get_debug_type($values)));
        }

        return array_values(array_map(static fn (mixed $value): string => \is_string($value) ? $value : throw new InvalidArgumentException(sprintf('Expected a string, got %s.', get_debug_type($value))), $values));
    }

    /**
     * @return list<string> the src of every image below $dir, relative to $baseDir
     */
    private function scan(string $dir, string $baseDir): array
    {
        if (!is_dir($dir)) {
            throw new InvalidArgumentException(sprintf('The directory "%s" does not exist.', $dir));
        }
        if (!Path::isBasePath($baseDir, $dir)) {
            throw new InvalidArgumentException(sprintf('The directory "%s" is not inside the base directory "%s", so its files have no src. Adjust --base-dir.', $dir, $baseDir));
        }

        $sources = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && \in_array(strtolower($file->getExtension()), self::IMAGE_EXTENSIONS, true)) {
                $sources[] = '/'.Path::makeRelative($file->getPathname(), $baseDir);
            }
        }
        sort($sources);

        return $sources;
    }
}
