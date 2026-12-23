<?php

namespace Doppar\Compass\Tests\Feature;

use Doppar\Compass\Drivers\MemoryDriver;
use Doppar\Compass\Exceptions\DriverException;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Indexing\Synchronizer;
use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\Support\Models\Note;
use Doppar\Compass\Tests\TestCase;
use Phaseolies\Config\Config;
use Phaseolies\Database\Database;
use Phaseolies\DI\Container;

class SyncTest extends TestCase
{
    public function testFlushWaitsForTheEngineToFinish(): void
    {
        $driver = new class extends MemoryDriver {
            /** @var list<string> */
            public array $calls = [];

            public function flush(SearchIndex $index): void
            {
                $this->calls[] = 'flush';
            }

            public function settle(SearchIndex $index): void
            {
                $this->calls[] = 'settle';
            }
        };

        $this->useDriver($driver);
        $this->compass->flush(Article::class);

        $this->assertSame(['flush', 'settle'], $driver->calls);
    }

    public function testASaveSurvivesASearchEngineThatIsDown(): void
    {
        $log = new class {
            /** @var list<string> */
            public array $errors = [];

            public function error(string $message): void
            {
                $this->errors[] = $message;
            }
        };
        Container::getInstance()->singleton('log', fn() => $log);
        $this->useDriver(new class extends MemoryDriver {
            public function update(SearchIndex $index, array $documents): void
            {
                throw new DriverException('No response');
            }
        });

        $article = Article::create(['title' => 'Kept']);

        $this->assertSame('Kept', Article::find($article->id)->title);
        $this->assertCount(1, $log->errors);
        $this->assertStringContainsString("[" . Article::class . "] {$article->id}: No response", $log->errors[0]);

        $this->expectException(DriverException::class);
        $this->compass->sync($article);
    }

    public function testAnOlderVersionNeverReplacesANewerOne(): void
    {
        $article = Article::create(['title' => 'First']);
        $driver = new class($this->pdo) extends MemoryDriver {
            private bool $interrupted = false;

            public function __construct(private \PDO $pdo) {}

            public function update(SearchIndex $index, array $documents): void
            {
                if (!$this->interrupted) {
                    $this->interrupted = true;
                    $this->pdo->exec("UPDATE articles SET title = 'Second'");
                }

                parent::update($index, $documents);
            }
        };
        $this->useDriver($driver);

        $this->compass->sync($article);
        $this->assertSame('Second', $driver->documents('articles')[$article->id]['title']);

        $this->useDriver($driver = new $driver($this->pdo));
        $this->pdo->exec("UPDATE articles SET title = 'First'");
        $this->compass->import(Article::class);
        $this->assertSame('Second', $driver->documents('articles')[$article->id]['title']);
    }

    public function testAnImportWaitsForAnEngineThatIsBusy(): void
    {
        $this->compass->withoutSyncing(fn() => Article::create(['title' => 'Doppar']));
        $driver = new class extends MemoryDriver {
            public int $tries = 0;

            public int $status = 503;

            public function update(SearchIndex $index, array $documents): void
            {
                if (++$this->tries < 3) {
                    throw new DriverException('Busy', $this->status);
                }

                parent::update($index, $documents);
            }
        };
        $synchronizer = new Synchronizer($driver, [0, 0]);

        $this->assertSame(1, $synchronizer->import(Article::query()));
        $this->assertSame(3, $driver->tries);

        $driver->tries = 0;
        $driver->status = 400;

        try {
            $synchronizer->import(Article::query());
            $this->fail('A rejected document must not be sent again.');
        } catch (DriverException) {
            $this->assertSame(1, $driver->tries);
        }
    }

    private function useDriver(MemoryDriver $driver): void
    {
        $this->compass->extend('spy', fn() => $driver);
        Config::set('compass.driver', 'spy');
    }

    public function testCreatedRecordsAreIndexedWithTheirDatabaseDefaults(): void
    {
        $article = Article::create(['title' => 'Doppar', 'body' => 'A framework', 'secret' => 'hidden']);

        $this->assertSame(
            [$article->id => ['views' => 0, 'title' => 'Doppar', 'body' => 'A framework', 'status' => 'draft']],
            $this->sorted($this->documents('articles')),
        );
    }

    public function testUpdatesDeletesAndRestoresReachTheIndex(): void
    {
        $article = Article::create(['title' => 'Old']);

        $article->update(['title' => 'New']);
        $this->assertSame('New', $this->documents('articles')[$article->id]['title']);

        $article->delete();
        $this->assertSame([], $this->documents('articles'));

        $article->restore();
        $this->assertCount(1, $this->documents('articles'));

        $article->forceDelete();
        $this->assertSame([], $this->documents('articles'));
    }

    public function testAnUpdateOfUnindexedColumnsIsSkipped(): void
    {
        $article = Article::create(['title' => 'Same']);
        $driver = $this->spy();

        $article->update(['secret' => 'changed']);
        $this->assertSame(0, $driver->updates);

        $article->update(['views' => 9]);
        $this->assertSame(1, $driver->updates);
    }

    public function testARolledBackRecordNeverReachesTheIndex(): void
    {
        $database = new Database();

        $database->beginTransaction();
        Article::create(['title' => 'Ghost']);
        $this->assertSame([], $this->documents('articles'));
        $database->rollBack();
        $this->assertSame([], $this->documents('articles'));

        $database->transaction(fn() => Article::create(['title' => 'Real']));
        $this->assertCount(1, $this->documents('articles'));
    }

    public function testACustomDocumentAndConditionAreRespected(): void
    {
        $note = Note::create(['text' => 'hello', 'hidden' => 0]);
        $this->assertSame(['text' => 'hello', 'shout' => 'HELLO'], $this->documents('notes')[$note->id]);

        $note->update(['hidden' => 1]);
        $this->assertSame([], $this->documents('notes'));
    }

    public function testBulkWritesCanBeSyncedByHand(): void
    {
        Article::saveMany([['title' => 'One'], ['title' => 'Two']]);
        $this->assertSame([], $this->documents('articles'));

        $this->compass->sync(Article::all());
        $this->assertCount(2, $this->documents('articles'));

        Article::query()->purge(1);
        $this->compass->syncKeys(Article::class, [1]);
        $this->assertSame([2], array_keys($this->documents('articles')));
    }

    public function testSyncingCanBePaused(): void
    {
        $this->compass->withoutSyncing(fn() => Article::create(['title' => 'Quiet']));
        $this->assertSame([], $this->documents('articles'));

        Article::create(['title' => 'Loud']);
        $this->assertCount(1, $this->documents('articles'));
    }

    public function testImportAndFlush(): void
    {
        Article::saveMany(array_map(fn(int $i): array => ['title' => "Post {$i}"], range(1, 25)));
        Article::find(3)->withoutHook()->delete();

        $progress = [];
        $count = $this->compass->import(Article::class, 10, function (int $done) use (&$progress): void {
            $progress[] = $done;
        });

        $this->assertSame(24, $count);
        $this->assertSame([10, 20, 24], $progress);
        $this->assertCount(24, $this->documents('articles'));

        $this->compass->flush(Article::class);
        $this->assertSame([], $this->documents('articles'));
    }

    private function documents(string $name): array
    {
        return $this->compass->driver('memory')->documents($name);
    }

    private function sorted(array $documents): array
    {
        $order = ['views' => 0, 'title' => 1, 'body' => 2, 'status' => 3];

        return array_map(function (array $document) use ($order): array {
            uksort($document, fn($a, $b) => $order[$a] <=> $order[$b]);

            return $document;
        }, $documents);
    }

    private function spy(): MemoryDriver
    {
        $spy = new class extends MemoryDriver {
            public int $updates = 0;

            public function update(\Doppar\Compass\Indexing\SearchIndex $index, array $documents): void
            {
                $this->updates++;
                parent::update($index, $documents);
            }
        };

        $this->compass->extend('memory', fn() => $spy);

        return $spy;
    }
}
