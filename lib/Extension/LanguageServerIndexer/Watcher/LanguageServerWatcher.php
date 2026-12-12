<?php

namespace Phpactor\Extension\LanguageServerIndexer\Watcher;

use Amp\Deferred;
use Amp\Promise;
use Amp\Success;
use Phpactor\AmpFsWatch\ModifiedFileBuilder;
use Phpactor\AmpFsWatch\Watcher;
use Phpactor\AmpFsWatch\WatcherProcess;
use Phpactor\LanguageServerProtocol\ClientCapabilities;
use Phpactor\LanguageServerProtocol\FileEvent;
use Phpactor\LanguageServer\Event\FilesChanged;
use Phpactor\TextDocument\TextDocumentUri;
use Psr\EventDispatcher\ListenerProviderInterface;
use SplQueue;
use function Amp\call;

class LanguageServerWatcher implements Watcher, WatcherProcess, ListenerProviderInterface
{
    /**
     * @var ?Deferred<bool>
     */
    private ?Deferred $deferred = null;

    /**
     * @var SplQueue<FileEvent>
     */
    private SplQueue $queue;

    public function __construct(private ?ClientCapabilities $clientCapabilities)
    {
        $this->queue = new SplQueue();
    }


    public function watch(): Promise
    {
        return new Success($this);
    }


    public function isSupported(): Promise
    {
        if (!$this->clientCapabilities) {
            return new Success(false);
        }

        return new Success(
            (bool)($this->clientCapabilities?->workspace?->didChangeWatchedFiles ?? false)
        );
    }


    public function describe(): string
    {
        return 'LSP file events';
    }


    public function getListenersForEvent(object $event): iterable
    {
        if ($event instanceof FilesChanged) {
            return  [$this->enqueue(...)];
        }

        return [];
    }

    public function enqueue(FilesChanged $filesChanged): void
    {
        foreach ($filesChanged->events() as $changedFile) {
            $this->queue->enqueue($changedFile);
        }

        $this->wake(true);
    }

    public function stop(): void
    {
        $this->wake(false);
    }


    public function wait(): Promise
    {
        return call(function () {
            while ($this->queue->isEmpty()) {
                $this->deferred = new Deferred();
                if (false === yield $this->deferred->promise()) {
                    return null;
                }
            }

            $event = $this->queue->dequeue();

            return ModifiedFileBuilder::fromPath(
                TextDocumentUri::fromString($event->uri)->path(),
            )->asFile()->build();
        });
    }

    private function wake(bool $continue): void
    {
        $waiting = $this->deferred;
        $this->deferred = null;
        $waiting?->resolve($continue);
    }
}
