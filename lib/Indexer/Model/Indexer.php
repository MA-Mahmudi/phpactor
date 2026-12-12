<?php

namespace Phpactor\Indexer\Model;

use Closure;
use Generator;
use Phpactor\Indexer\Adapter\Parallel\ParallelIndexJobFactory;
use Phpactor\Indexer\Model\DirtyDocumentTracker\NullDirtyDocumentTracker;
use Phpactor\Indexer\Model\IndexJob\SerialIndexJob;
use Phpactor\TextDocument\TextDocument;
use Phpactor\TextDocument\TextDocumentUri;
use SplFileInfo;

class Indexer
{
    private int $revision = 0;

    /** @var array<string, int> */
    private array $changed = [];

    public function __construct(
        private IndexBuilder $builder,
        private Index $index,
        private FileListProvider $provider,
        private ?int $maxFileSizeToIndex,
        private DirtyDocumentTracker $dirtyDocumentTracker = new NullDirtyDocumentTracker(),
        private ?ParallelIndexJobFactory $parallelJobFactory = null,
    ) {
    }

    /** @param ?Closure(): list<string> $takePriority */
    public function getJob(?string $subPath = null, bool $cooperative = false, ?Closure $takePriority = null): IndexJob
    {
        return $this->createJob($this->provider->provideFileList($this->index, $subPath), $cooperative, $takePriority);
    }

    /**
     * @param list<string> $paths
     * @param ?Closure(): list<string> $takePriority
     */
    public function getChangedFilesJob(array $paths, ?Closure $takePriority = null): IndexJob
    {
        return $this->createJob(new FileList(array_map(
            static fn (string $path): SplFileInfo => new SplFileInfo($path),
            $paths,
        )), true, $takePriority, true);
    }

    /** @param ?Closure(): list<string> $takePriority */
    private function createJob(FileList $fileList, bool $cooperative, ?Closure $takePriority, bool $incremental = false): IndexJob
    {
        $revision = $this->revision;
        $accept = $cooperative ? function (string $path, ?int $priorityRevision = null) use ($revision): bool {
            clearstatcache(true, $path);

            return ($this->changed[(string) TextDocumentUri::fromString($path)] ?? 0) <= ($priorityRevision ?? $revision)
                && is_file($path);
        } : null;

        if ($this->parallelJobFactory && $this->parallelJobFactory->supports($fileList, $incremental)) {
            return $this->parallelJobFactory->create(
                $fileList,
                $accept,
                $incremental,
                $takePriority === null ? null : fn (): array => [$takePriority(), $this->revision],
            );
        }

        return new SerialIndexJob(
            $this->builder,
            $fileList,
            $this->maxFileSizeToIndex,
            $accept,
        );
    }
    /**
     * @return Generator<string|null>
     */
    public function optimise(bool $dryRun): Generator
    {
        yield from $this->index->optimise($dryRun);
    }

    public function index(TextDocument $textDocument): void
    {
        if ($textDocument->uri() !== null) {
            $this->invalidate($textDocument->uri());
        }
        $this->builder->index($textDocument);
    }

    public function invalidate(TextDocumentUri $uri): void
    {
        $this->changed[(string) $uri] = ++$this->revision;
    }

    /**
     * Index a file but mark it as dirty so that it will be reloaded from disk on the next indexing run.
     */
    public function indexDirty(TextDocument $textDocument): void
    {
        if (null === $textDocument->uri()) {
            return;
        }

        $this->dirtyDocumentTracker->markDirty($textDocument->uri());
        $this->index($textDocument);
    }

    public function reset(): void
    {
        $this->index->reset();
    }

    public function flush(): void
    {
        $this->index->done();
    }
}
