<?php

namespace Phpactor\Indexer\Adapter\Filesystem;

use Amp\Promise;
use Phpactor\AmpFsWatch\ModifiedFile;
use Phpactor\AmpFsWatch\WatcherProcess;
use Webmozart\Glob\Glob;
use function Amp\call;

final class PatternMatchingWatcherProcess implements WatcherProcess
{
    /**
     * @param list<string> $includePatterns
     * @param list<string> $excludePatterns
     */
    public function __construct(
        private WatcherProcess $process,
        private array $includePatterns,
        private array $excludePatterns,
    ) {
    }

    public function stop(): void
    {
        $this->process->stop();
    }

    /** @return Promise<?ModifiedFile> */
    public function wait(): Promise
    {
        return call(function () {
            while (true) {
                /** @var ?ModifiedFile $file */
                $file = yield $this->process->wait();
                if ($file === null) {
                    return null;
                }
                $path = $file->path();
                if ($this->matchesAny($path, $this->excludePatterns)) {
                    continue;
                }
                if ($this->includePatterns === [] || $this->matchesAny($path, $this->includePatterns)) {
                    return $file;
                }
            }
        });
    }

    /** @param list<string> $patterns */
    private function matchesAny(string $path, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (Glob::match($path, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
