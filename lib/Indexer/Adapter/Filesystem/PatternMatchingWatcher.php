<?php

namespace Phpactor\Indexer\Adapter\Filesystem;

use Amp\Promise;
use Phpactor\AmpFsWatch\Watcher;
use Phpactor\AmpFsWatch\WatcherProcess;
use function Amp\call;

final class PatternMatchingWatcher implements Watcher
{
    /**
     * @param list<string> $includePatterns
     * @param list<string> $excludePatterns
     */
    public function __construct(
        private Watcher $watcher,
        private array $includePatterns,
        private array $excludePatterns,
    ) {
    }

    /** @return Promise<WatcherProcess> */
    public function watch(): Promise
    {
        return call(function () {
            /** @var WatcherProcess $process */
            $process = yield $this->watcher->watch();

            return new PatternMatchingWatcherProcess($process, $this->includePatterns, $this->excludePatterns);
        });
    }

    public function isSupported(): Promise
    {
        return $this->watcher->isSupported();
    }

    public function describe(): string
    {
        return sprintf('pattern matching %s', $this->watcher->describe());
    }
}
