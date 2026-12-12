<?php

namespace Phpactor\Extension\LanguageServerIndexer\Handler;

use function Amp\call;
use Amp\CancellationToken;
use Amp\CancelledException;
use Amp\Delayed;
use Amp\Promise;
use Generator;
use Phpactor\AmpFsWatch\Exception\WatcherDied;
use Phpactor\AmpFsWatch\ModifiedFile;
use Phpactor\AmpFsWatch\Watcher;
use Phpactor\AmpFsWatch\WatcherProcess;
use Phpactor\Extension\LanguageServerIndexer\Event\IndexReset;
use Phpactor\Extension\LanguageServerIndexer\Model\PendingFileChanges;
use Phpactor\Indexer\Model\IndexJob;
use Phpactor\Indexer\Model\MemoryUsage;
use Phpactor\LanguageServer\Core\Handler\Handler;
use Phpactor\LanguageServer\Core\Server\ClientApi;
use Phpactor\Indexer\Model\Indexer;
use Phpactor\LanguageServer\Core\Service\ServiceProvider;
use Phpactor\LanguageServer\WorkDoneProgress\ProgressNotifier;
use Phpactor\LanguageServer\WorkDoneProgress\WorkDoneToken;
use Phpactor\TextDocument\TextDocumentUri;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use function Amp\asyncCall;
use function Amp\delay;

class IndexerHandler implements Handler, ServiceProvider
{
    public const SERVICE_INDEXER = 'indexer';
    public const SERVICE_OPTIMISER = 'optimiser';

    public function __construct(
        private Indexer $indexer,
        private Watcher $watcher,
        private ClientApi $clientApi,
        private LoggerInterface $logger,
        private EventDispatcherInterface $eventDispatcher,
        private ProgressNotifier $progressNotifier,
        private ?int $reindexTimeout = null,
        private int $optimiserTimeout = 3600,
    ) {
    }

    /**
     * @return array<string>
     */
    public function methods(): array
    {
        return [
            'phpactor/indexer/reindex' => 'reindex',
            'phpactor/indexer/optimise' => 'optimise',
        ];
    }

    /**
     * @return array<string>
     */
    public function services(): array
    {
        return [
            self::SERVICE_INDEXER,
            self::SERVICE_OPTIMISER,
        ];
    }

    /**
     * @return Promise<mixed>
     */
    public function indexer(CancellationToken $cancel): Promise
    {
        return call(function () use ($cancel) {
            $pending = new PendingFileChanges();
            $job = $this->indexer->getJob(cooperative: true, takePriority: $pending->take(...));
            $token = WorkDoneToken::generate();

            yield $this->progressNotifier->create($token);
            if ($cancel->isRequested()) {
                return;
            }
            $this->progressNotifier->begin($token, 'Indexing workspace', sprintf('%d PHP files', $job->size()), 0);
            /** @var WatcherProcess $process */
            $process = yield $this->watcher->watch();
            try {
                $cancel->throwIfRequested();
            } catch (CancelledException) {
                $process->stop();
                $this->progressNotifier->end($token, 'Indexing cancelled');
                return;
            }
            return yield from $this->watch($process, $cancel, $pending, $job, $token);
        });
    }

    /**
     * @return Promise<void>
     */
    public function reindex(bool $soft = false): Promise
    {
        return call(function () use ($soft): void {
            if (false === $soft) {
                $this->indexer->reset();
            }

            $this->eventDispatcher->dispatch(new IndexReset());
        });
    }

    /**
     * @return Promise<mixed>
     */
    public function optimiser(CancellationToken $cancel): Promise
    {
        return call(function () use ($cancel) {
            while (true) {
                yield delay($this->optimiserTimeout);

                if ($cancel->isRequested()) {
                    break;
                }

                yield $this->optimise($cancel);
            }
        });
    }

    /**
     * @return Promise<void>
     */
    public function optimise(?CancellationToken $cancel = null): Promise
    {
        return call(function () use ($cancel) {
            $token = WorkDoneToken::generate();
            $this->clientApi->workDoneProgress()->create($token);
            $this->clientApi->workDoneProgress()->begin(
                $token,
                'optimising index',
            );
            $optimised = 0;
            foreach ($this->indexer->optimise(false) as $tick) {
                if ($tick !== null) {
                    $optimised++;
                }
                if ($cancel && $cancel->isRequested()) {
                    break;
                }
                yield new Delayed(0);
            }
            $this->clientApi->workDoneProgress()->end($token, sprintf(
                '%d files optimised',
                $optimised
            ));
        });
    }

    /**
     * @return Generator<mixed>
     */
    private function watch(
        WatcherProcess $process,
        CancellationToken $cancel,
        PendingFileChanges $pending,
        IndexJob $job,
        WorkDoneToken $token,
    ): Generator {
        $subscription = $cancel->subscribe(static function () use ($process, $pending): void {
            $process->stop();
            $pending->close();
        });

        asyncCall(function () use ($process, $cancel, $pending): Generator {
            try {
                while (true) {
                    $cancel->throwIfRequested();
                    /** @var ?ModifiedFile $file */
                    $file = yield $process->wait();
                    $cancel->throwIfRequested();
                    if ($file === null) {
                        return;
                    }
                    $path = $file->path();
                    $this->indexer->invalidate(TextDocumentUri::fromString($path));
                    $pending->add($path);
                }
            } catch (CancelledException) {
                return;
            } catch (WatcherDied $watcherDied) {
                $pending->close($watcherDied);
            } finally {
                $pending->close();
            }
        });

        try {
            try {
                yield from $this->buildIndex($job, $cancel, $token);
            } catch (CancelledException $cancelled) {
                $this->progressNotifier->end($token, 'Indexing cancelled');
                throw $cancelled;
            }
            $this->scheduleReindex($cancel);

            while (true) {
                yield $pending->wait();
                $cancel->throwIfRequested();
                if ($pending->isDrained()) {
                    if (null !== $error = $pending->error()) {
                        $this->clientApi->window()->showMessage()->error(sprintf('File watcher died: %s', $error->getMessage()));
                        $this->logger->error($error->getMessage());
                    }
                    return;
                }
                // Give a burst of changes (for example a checkout) time to accumulate.
                yield new Delayed(20);
                $cancel->throwIfRequested();

                $job = $this->indexer->getChangedFilesJob($pending->take(), $pending->take(...));
                foreach ($job->generator() as $file) {
                    yield new Delayed($file === null ? 1 : 0);
                    $cancel->throwIfRequested();
                }
            }
        } catch (CancelledException) {
            return;
        } finally {
            $cancel->unsubscribe($subscription);
            if (!$cancel->isRequested()) {
                $process->stop();
            }
        }
    }

    /** @return Generator<mixed> */
    private function buildIndex(IndexJob $job, CancellationToken $cancel, WorkDoneToken $token): Generator
    {
        $start = microtime(true);
        $size = $job->size();
        $index = 0;
        $cancel->throwIfRequested();
        foreach ($job->generator() as $file) {
            if ($file !== null && ++$index % 500 === 0) {
                $this->progressNotifier->report(
                    $token,
                    sprintf(
                        '%s/%s (%s%%, %s)',
                        $index,
                        $size,
                        number_format($index / $size * 100, 2),
                        MemoryUsage::create()->memoryUsageFormatted(),
                    ),
                    (int)round($index / $size * 100)
                );
            }

            yield new Delayed($file === null ? 1 : 0);
            $cancel->throwIfRequested();
        }

        $this->progressNotifier->end($token, sprintf(
            'Done indexing (%ss, %s), watching with %s',
            number_format(microtime(true) - $start, 2),
            MemoryUsage::create()->memoryUsageFormatted(),
            $this->watcher->describe()
        ));
    }

    private function scheduleReindex(CancellationToken $cancel): void
    {
        $timeout = $this->reindexTimeout;
        if ($timeout === null) {
            return;
        }

        asyncCall(function () use ($cancel, $timeout) {
            yield delay($timeout);
            if (!$cancel->isRequested()) {
                yield $this->reindex(true);
            }
        });
    }
}
