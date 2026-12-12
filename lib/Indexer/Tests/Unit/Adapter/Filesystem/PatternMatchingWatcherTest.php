<?php

namespace Phpactor\Indexer\Tests\Unit\Adapter\Filesystem;

use Phpactor\AmpFsWatch\ModifiedFileBuilder;
use Phpactor\AmpFsWatch\ModifiedFile;
use Phpactor\AmpFsWatch\ModifiedFileQueue;
use Phpactor\AmpFsWatch\Watcher\TestWatcher\TestWatcher;
use Phpactor\Indexer\Adapter\Filesystem\PatternMatchingWatcher;
use PHPUnit\Framework\TestCase;
use function Amp\Promise\wait;

final class PatternMatchingWatcherTest extends TestCase
{
    public function testIncludesEitherExtensionAndStillHonoursExclusions(): void
    {
        $files = ['/project/a.php', '/project/a.phar', '/project/vendor/a.php', '/project/a.txt'];
        $queue = new ModifiedFileQueue();
        foreach ($files as $path) {
            $queue->enqueue(ModifiedFileBuilder::fromPath($path)->asFile()->build());
        }

        $watcher = new PatternMatchingWatcher(
            new TestWatcher($queue),
            ['/project/**/*.php', '/project/**/*.phar'],
            ['/project/vendor/**/*'],
        );

        $process = wait($watcher->watch());
        $php = wait($process->wait());
        $phar = wait($process->wait());
        self::assertInstanceOf(ModifiedFile::class, $php);
        self::assertInstanceOf(ModifiedFile::class, $phar);
        self::assertSame('/project/a.php', $php->path());
        self::assertSame('/project/a.phar', $phar->path());
        self::assertNull(wait($process->wait()));
    }
}
