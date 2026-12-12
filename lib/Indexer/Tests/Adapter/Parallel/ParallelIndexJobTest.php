<?php

namespace Phpactor\Indexer\Tests\Adapter\Parallel;

use Phpactor\Indexer\Adapter\Php\Serialized\FileRepository;
use Phpactor\Indexer\IndexAgentBuilder;
use Phpactor\Indexer\Model\IndexJob\ParallelIndexJob;
use Phpactor\Indexer\Model\Indexer;
use Phpactor\Indexer\Model\IndexJob\SerialIndexJob;
use Phpactor\Indexer\Model\Record;
use Phpactor\Indexer\Model\RecordSerializer\PhpSerializer;
use Phpactor\Indexer\Tests\IntegrationTestCase;
use Phpactor\TextDocument\TextDocumentBuilder;
use ReflectionObject;

class ParallelIndexJobTest extends IntegrationTestCase
{
    private const FILE_COUNT = 40;

    protected function setUp(): void
    {
        $this->workspace()->reset();
        $this->writeProject();
    }

    public function testOnlyIndexesInParallelWhenThereAreEnoughFiles(): void
    {
        self::assertInstanceOf(SerialIndexJob::class, $this->indexer(4, 'serial', 1000)->getJob());
        self::assertInstanceOf(ParallelIndexJob::class, $this->indexer(4, 'parallel', 1)->getJob());
    }

    public function testBuildsTheSameIndexAsIndexingInProcess(): void
    {
        $this->indexer(1, 'serial')->getJob()->run();
        $this->indexer(4, 'parallel')->getJob()->run();

        self::assertEquals($this->records('serial'), $this->records('parallel'));
    }

    public function testSkipsSupersededAndDeletedFilesInAnIncrementalBatch(): void
    {
        $indexer = $this->indexer(4, 'parallel', 1000);
        $updated = $this->workspace()->path('project/src/Klass0.php');
        $deleted = $this->workspace()->path('project/src/Klass1.php');
        $unchanged = $this->workspace()->path('project/src/Klass2.php');
        $job = $indexer->getChangedFilesJob([$updated, $deleted, $unchanged]);
        self::assertInstanceOf(ParallelIndexJob::class, $job);

        $indexer->index(TextDocumentBuilder::create('<?php namespace Acme; class NewVersion {}')->uri($updated)->build());
        unlink($deleted);
        $job->run();

        $records = $this->records('parallel');
        self::assertArrayHasKey('class|Acme\\NewVersion', $records);
        self::assertArrayNotHasKey('class|Acme\\Klass0', $records);
        self::assertArrayNotHasKey('class|Acme\\Klass1', $records);
        self::assertArrayHasKey('class|Acme\\Klass2', $records);
    }

    public function testPublishesChangesSubmittedToAnActiveJob(): void
    {
        $indexer = $this->indexer(4, 'parallel');
        $pending = [];
        $job = $indexer->getJob(cooperative: true, takePriority: static function () use (&$pending): array {
            $paths = $pending;
            $pending = [];

            return $paths;
        });

        $results = $job->generator();
        $results->rewind();
        $this->workspace()->put('project/src/JustAdded.php', '<?php namespace Acme; class JustAdded {}');
        $pending[] = $this->workspace()->path('project/src/JustAdded.php');
        while ($results->valid()) {
            $results->next();
        }

        self::assertArrayHasKey('class|Acme\\JustAdded', $this->records('parallel'));
    }

    public function testFallsBackToIndexingRemainingFilesWhenWorkersExit(): void
    {
        $this->indexer(1, 'serial')->getJob()->run();
        $this->indexer(4, 'parallel', command: [PHP_BINARY, '-r', 'exit(1);'])->getJob()->run();

        self::assertEquals($this->records('serial'), $this->records('parallel'));
    }

    /** @param ?list<string> $command */
    private function indexer(int $workers, string $indexPath, int $minimumFiles = 1, ?array $command = null): Indexer
    {
        return IndexAgentBuilder::create(
            $this->workspace()->path($indexPath),
            $this->workspace()->path('project'),
        )
            ->setWorkerCommand($command ?? [PHP_BINARY, __DIR__ . '/../../bin/console', 'index:worker'])
            ->setParallelWorkers($workers)
            ->setParallelMinimumFiles($minimumFiles)
            ->buildTestAgent()
            ->indexer();
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    private function records(string $indexPath): array
    {
        $repository = new FileRepository($this->workspace()->path($indexPath), new PhpSerializer());

        $records = [];
        foreach ($repository->iterator() as $record) {
            $records[$record->recordType() . '|' . $record->identifier()] = $this->normalise($record);
        }

        self::assertNotEmpty($records, 'index is empty');
        ksort($records);

        return $records;
    }

    /**
     * Records collect references and implementations in whatever order files
     * happen to be indexed in, which parallel indexing deliberately does not
     * preserve - compare them as sets.
     *
     * @return array<string,mixed>
     */
    private function normalise(Record $record): array
    {
        $data = [];

        foreach ((new ReflectionObject($record))->getProperties() as $property) {
            $value = $property->isInitialized($record) ? $property->getValue($record) : null;

            if (is_array($value)) {
                ksort($value);
            }

            $data[$property->getName()] = $value;
        }

        return $data;
    }

    private function writeProject(): void
    {
        $this->workspace()->put('project/src/Iface.php', <<<'PHP'
            <?php
            namespace Acme;
            interface Iface
            {
                public const IFACE_CONST = 1;
                public function run(): void;
            }
            PHP);

        $this->workspace()->put('project/src/BaseClass.php', <<<'PHP'
            <?php
            namespace Acme;
            abstract class BaseClass implements Iface
            {
                public function helper(): void
                {
                }
            }
            PHP);

        $this->workspace()->put('project/src/functions.php', <<<'PHP'
            <?php
            namespace Acme;
            function acme_helper(): void
            {
            }
            const ACME_VERSION = 1;
            PHP);

        $klass = <<<'PHP'
            <?php
            namespace Acme;
            class Klass%1$d extends BaseClass
            {
                public function run(): void
                {
                    $this->helper();
                    acme_helper();
                    echo Iface::IFACE_CONST . ACME_VERSION;
                    new Klass%2$d();
                }
            }
            PHP;

        for ($index = 0; $index < self::FILE_COUNT; $index++) {
            $this->workspace()->put(
                sprintf('project/src/Klass%d.php', $index),
                sprintf($klass, $index, ($index + 1) % self::FILE_COUNT)
            );
        }
    }
}
