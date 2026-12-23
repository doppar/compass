<?php

namespace Doppar\Compass\Tests\Feature;

use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\TestCase;
use Doppar\Queue\QueueManager;
use Phaseolies\Config\Config;
use Phaseolies\DI\Container;

class QueueTest extends TestCase
{
    private QueueManager $queue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->queue = new QueueManager([
            'default' => 'memory',
            'connections' => ['memory' => ['driver' => 'memory', 'lease' => 90]],
        ]);
        Container::getInstance()->singleton('queue.worker', fn() => $this->queue);
        Config::set('compass.queue', ['enabled' => true, 'connection' => null, 'name' => 'search']);
    }

    public function testChangesAreIndexedByTheWorker(): void
    {
        $article = Article::create(['title' => 'Queued']);
        $this->assertSame(1, $this->queue->size('search'));
        $this->assertSame(0, Article::locate('queued')->count());

        $this->work();
        $this->assertSame(1, Article::locate('queued')->count());

        $article->update(['title' => 'Changed']);
        $article->delete();
        $this->work();
        $this->assertSame(0, Article::locate('')->count());
    }

    public function testTheWorkerUsesTheLatestStateWhateverTheOrder(): void
    {
        $article = Article::create(['title' => 'First']);
        $article->update(['title' => 'Second']);

        $jobs = [$this->queue->pop('search'), $this->queue->pop('search')];

        foreach (array_reverse($jobs) as $job) {
            $this->queue->unserializeJob($job->payload)->handle();
        }

        $this->assertSame([0, 1], [Article::locate('first')->count(), Article::locate('second')->count()]);
    }

    public function testManyRecordsAreSplitIntoSeveralJobs(): void
    {
        $this->compass->syncKeys(Article::class, range(1, 1200));

        $this->assertSame(3, $this->queue->size('search'));
    }

    private function work(): void
    {
        while ($job = $this->queue->pop('search')) {
            $this->queue->unserializeJob($job->payload)->handle();
            $this->queue->delete($job);
        }
    }
}
