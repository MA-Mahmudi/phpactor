<?php

namespace Phpactor\Indexer\Model\IndexJob;

use Closure;
use Generator;
use Phpactor\Indexer\Adapter\Parallel\Worker;
use Phpactor\Indexer\Model\FileList;
use Phpactor\Indexer\Model\Index;
use Phpactor\Indexer\Model\IndexBuilder;
use Phpactor\Indexer\Model\IndexJob;
use Phpactor\Indexer\Model\Record;
use Phpactor\Indexer\Model\Record\ClassRecord;
use Phpactor\Indexer\Model\Record\FileRecord;
use Phpactor\Indexer\Model\Record\HasFileReferences;
use Phpactor\Indexer\Model\RecordFactory;
use Phpactor\Indexer\Model\RecordMerger;
use Phpactor\TextDocument\TextDocumentUri;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SplFileInfo;
use SplQueue;
use Throwable;

final class ParallelIndexJob implements IndexJob
{
    /**
     * How long to wait between polls when every worker is busy and none of
     * them has produced anything yet.
     */
    private const IDLE_POLL_MICROSECONDS = 500;

    private DocumentReader $reader;

    /**
     * @param list<string> $command command used to spawn a worker
     * @param ?Closure(string, ?int=): bool $accept
     * @param ?Closure(): array{list<string>, int} $takePriority
     */
    public function __construct(
        private Index $index,
        private IndexBuilder $builder,
        private RecordMerger $merger,
        private FileList $fileList,
        ?int $maxFileSizeToIndex,
        private array $command,
        private string $cwd,
        private int $workerCount,
        private int $chunkSize,
        private LoggerInterface $logger,
        private ?Closure $accept = null,
        private ?Closure $takePriority = null,
    ) {
        $this->reader = new DocumentReader($maxFileSizeToIndex);
    }

    public function generator(): Generator
    {
        $chunks = array_chunk($this->paths(), max(1, $this->chunkSize));
        $workers = $this->startWorkers(min($this->workerCount, count($chunks)));

        if ([] === $workers) {
            yield from $this->indexLocally(array_merge(...$chunks));
            $this->index->done();

            return;
        }

        /** @var SplQueue<array{list<string>, ?int}> $queue */
        $queue = new SplQueue();
        foreach ($chunks as $paths) {
            $queue->enqueue([$paths, null]);
        }
        unset($chunks);
        /** @var SplQueue<array{list<string>, ?int}> $priority */
        $priority = new SplQueue();
        $revisions = [];

        try {
            while (true) {
                $busy = false;
                $progress = false;
                foreach ($workers as $key => $worker) {
                    $running = $worker->isRunning();

                    if ($running && $worker->isIdle()) {
                        if ($priority->isEmpty() && $this->takePriority !== null) {
                            [$paths, $revision] = ($this->takePriority)();
                            foreach (array_chunk($paths, max(1, $this->chunkSize)) as $paths) {
                                $priority->enqueue([$paths, $revision]);
                            }
                        }

                        if (!$priority->isEmpty() || !$queue->isEmpty()) {
                            [$paths, $revisions[$key]] = ($priority->isEmpty() ? $queue : $priority)->dequeue();
                            $worker->assign($paths);
                        }
                    }

                    $revision = $revisions[$key] ?? null;
                    foreach ($worker->poll() as [$path, $payload]) {
                        $progress = true;
                        if ($payload !== '' && ($this->accept === null || ($this->accept)($path, $revision))) {
                            $this->mergeRecords($path, $payload);
                        }
                        yield $revision === null ? $path : null;
                    }
                    $this->logWorkerErrors($worker);

                    if (false === $running) {
                        unset($workers[$key], $revisions[$key]);
                        $abandoned = $worker->takeAbandonedChunk();
                        $this->logger->warning(sprintf(
                            'Index worker exited unexpectedly, requeuing its %d remaining files',
                            count($abandoned),
                        ));
                        if ([] !== $abandoned) {
                            ($revision === null ? $queue : $priority)->unshift([$abandoned, $revision]);
                        }

                        continue;
                    }

                    $busy = $busy || false === $worker->isIdle();
                }

                if ([] === $workers) {
                    while (!$priority->isEmpty() || !$queue->isEmpty()) {
                        [$paths, $revision] = ($priority->isEmpty() ? $queue : $priority)->dequeue();
                        yield from $this->indexLocally($paths, $revision);
                    }

                    break;
                }

                if (!$busy && $queue->isEmpty() && $priority->isEmpty()) {
                    break;
                }

                if (!$progress) {
                    if ($this->accept === null) {
                        usleep(self::IDLE_POLL_MICROSECONDS);
                    }
                    yield null;
                }
            }
        } finally {
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }

        $this->index->done();
    }

    public function run(): void
    {
        foreach ($this->generator() as $_) {
        }
    }

    public function size(): int
    {
        return $this->fileList->count();
    }

    public function describe(): string
    {
        return sprintf(
            'with %d worker processes, %d files at a time',
            $this->workerCount,
            max(1, $this->chunkSize),
        );
    }

    /**
     * @return list<Worker>
     */
    private function startWorkers(int $count): array
    {
        $workers = [];

        for ($index = 0; $index < $count; $index++) {
            $worker = new Worker($this->command, $this->cwd);

            try {
                $worker->start();
            } catch (Throwable $couldNotStart) {
                $this->logger->warning(sprintf(
                    'Could not start index worker, falling back to indexing in process: %s',
                    $couldNotStart->getMessage()
                ));

                foreach ($workers as $started) {
                    $started->stop();
                }

                return [];
            }

            $workers[] = $worker;
        }

        return $workers;
    }

    /**
     * @return list<string>
     */
    private function paths(): array
    {
        $paths = [];

        foreach ($this->fileList as $fileInfo) {
            $paths[] = $fileInfo->getPathname();
        }

        return $paths;
    }

    /**
     * @param list<string> $paths
     * @return Generator<string|null>
     */
    private function indexLocally(array $paths, ?int $revision = null): Generator
    {
        foreach ($paths as $path) {
            if ($this->accept !== null && !($this->accept)($path, $revision)) {
                yield $revision === null ? $path : null;
                continue;
            }
            $document = $this->reader->read(new SplFileInfo($path));

            if (null !== $document) {
                $this->builder->index($document);
            }

            yield $revision === null ? $path : null;
        }
    }

    private function mergeRecords(string $path, string $payload): void
    {
        $records = unserialize($payload);

        if (!is_array($records)) {
            $this->logger->warning('Could not deserialize records from index worker');

            return;
        }

        // Even a file with no new references must retract its previous ones.
        $fileRecord = FileRecord::fromPath((string) TextDocumentUri::fromString($path));
        if ($this->index->has($fileRecord)) {
            $this->removeStaleReferences($fileRecord);
            $this->index->write($fileRecord);
        }

        foreach ($records as $record) {
            if ($record instanceof ClassRecord && null !== $record->filePath()) {
                $this->removeStaleImplementations($record);
            }
        }

        foreach ($records as $record) {
            if (!$record instanceof Record) {
                continue;
            }

            $this->merger->merge($this->index, $record);
        }
    }

    private function removeStaleReferences(FileRecord $incoming): void
    {
        $existing = $this->index->get(FileRecord::fromPath($incoming->identifier()));

        foreach ($existing->references() as $reference) {
            try {
                $target = RecordFactory::create($reference->type(), $reference->identifier());
            } catch (RuntimeException) {
                continue;
            }

            $target = $this->index->get($target);

            if (!$target instanceof HasFileReferences) {
                continue;
            }

            $target->removeReference($existing->identifier());
            $this->index->write($target);
        }
    }

    /**
     * The counterpart of `AbstractClassLikeIndexer::removeImplementations()`:
     * a class which is being re-declared no longer implements whatever the
     * index thinks it does.
     */
    private function removeStaleImplementations(ClassRecord $incoming): void
    {
        $existing = $this->index->get(ClassRecord::fromName((string) $incoming->fqn()));

        foreach ($existing->implements() as $implemented) {
            $implementedRecord = $this->index->get(ClassRecord::fromName($implemented));

            if (false === $implementedRecord->removeImplementation($existing->fqn())) {
                continue;
            }

            $this->index->write($implementedRecord);
        }
    }

    private function logWorkerErrors(Worker $worker): void
    {
        $error = trim($worker->errorOutput());

        if ('' === $error) {
            return;
        }

        $this->logger->warning(sprintf('Index worker: %s', $error));
    }
}
