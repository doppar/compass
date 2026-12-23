<?php

namespace Doppar\Compass\Tests\Feature;

use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Tests\Contract\SearchContract;
use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\Support\Models\Note;
use Doppar\Compass\Tests\TestCase;

class TntDriverTest extends TestCase
{
    use SearchContract;

    private string $storage;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/compass_tnt_' . bin2hex(random_bytes(4));
        parent::setUp();
        $this->compass->prepare(Article::class);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->storage . '/*') ?: []);
        is_dir($this->storage) && rmdir($this->storage);
        parent::tearDown();
    }

    protected function driverName(): string
    {
        return 'tnt';
    }

    protected function drivers(): array
    {
        return ['tnt' => ['storage' => $this->storage]];
    }

    public function testAMissingIndexIsExplained(): void
    {
        $this->expectException(CompassException::class);
        $this->expectExceptionMessage('compass:import');

        Note::locate('a')->get();
    }

    public function testStemmingAndCombiningMarks(): void
    {
        Article::create(['title' => 'Running fast', 'body' => 'বাংলা ভাষা']);

        $this->assertSame(1, Article::locate('run fast')->count());
        $this->assertSame(1, Article::locate('বাংলা ভাষা')->count());
        $this->assertSame(0, Article::locate('বাংল ভাষা')->count());
    }

    public function testUpdatingARecordDoesNotDuplicateIt(): void
    {
        $article = Article::create(['title' => 'Stable']);

        foreach (range(1, 5) as $views) {
            $article->update(['views' => $views]);
        }

        $this->assertSame([(string) $article->id], Article::locate('stable')->keys());

        $pdo = new \PDO('sqlite:' . $this->storage . '/articles.index');
        $this->assertSame('1', (string) $pdo->query("SELECT value FROM info WHERE key = 'total_documents'")->fetchColumn());
        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM doclist')->fetchColumn());
    }

    public function testParallelWritersDoNotLoseRecords(): void
    {
        $script = <<<'PHP'
            require $argv[1];
            $driver = new Doppar\Compass\Drivers\TntDriver(['storage' => $argv[2]]);
            $index = new Doppar\Compass\Indexing\SearchIndex('articles', new class extends Phaseolies\Database\Entity\Model {}, [
                'title' => new Doppar\Compass\Indexing\Field('title'),
            ]);
            for ($i = 1; $i <= 20; $i++) {
                $driver->update($index, [$argv[3] * 100 + $i => ['title' => 'shared word' . $argv[3]]]);
            }
            PHP;
        $workers = [];

        foreach (range(1, 4) as $worker) {
            $workers[] = proc_open(
                [PHP_BINARY, '-r', $script, dirname(__DIR__, 2) . '/vendor/autoload.php', $this->storage, (string) $worker],
                [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes[$worker]
            );
        }

        foreach ($workers as $position => $process) {
            $output = stream_get_contents($pipes[$position + 1][1]);
            $this->assertSame(0, proc_close($process), (string) $output);
        }

        $this->assertSame(80, Article::locate('shared')->count());
    }
}
