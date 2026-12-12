<?php

namespace Phpactor\Extension\LanguageServerIndexer\Model;

use Amp\Deferred;
use Amp\Promise;
use Amp\Success;
use Phpactor\AmpFsWatch\Exception\WatcherDied;

final class PendingFileChanges
{
    /** @var array<string, string> */
    private array $paths = [];

    /** @var ?Deferred<null> */
    private ?Deferred $waiting = null;

    private bool $closed = false;

    private ?WatcherDied $error = null;

    public function add(string $path): void
    {
        $this->paths[$path] = $path;
        $this->wake();
    }

    /** @return Promise<null> */
    public function wait(): Promise
    {
        if ($this->paths !== [] || $this->closed) {
            return new Success();
        }

        $this->waiting = new Deferred();

        return $this->waiting->promise();
    }

    /** @return list<string> */
    public function take(): array
    {
        $paths = array_values($this->paths);
        $this->paths = [];

        return $paths;
    }

    public function close(?WatcherDied $error = null): void
    {
        $this->error ??= $error;
        $this->closed = true;
        $this->wake();
    }

    public function isDrained(): bool
    {
        return $this->closed && $this->paths === [];
    }

    public function error(): ?WatcherDied
    {
        return $this->error;
    }

    private function wake(): void
    {
        $waiting = $this->waiting;
        $this->waiting = null;
        $waiting?->resolve();
    }
}
