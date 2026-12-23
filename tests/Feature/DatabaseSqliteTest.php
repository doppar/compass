<?php

namespace Doppar\Compass\Tests\Feature;

use Doppar\Compass\Tests\Contract\SearchContract;
use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\TestCase;

class DatabaseSqliteTest extends TestCase
{
    use SearchContract;

    protected function driverName(): string
    {
        return 'database';
    }

    public function testBulkWritesAreCoveredByTriggers(): void
    {
        $this->seed();
        Article::locate('doppar')->count();

        Article::saveMany([['title' => 'Bulk giraffe'], ['title' => 'Bulk zebra']]);
        $this->assertSame(1, Article::locate('giraffe')->count());

        Article::query()->where('title', 'Bulk giraffe')->update(['title' => 'Bulk lion']);
        $this->assertSame([0, 1], [Article::locate('giraffe')->count(), Article::locate('lion')->count()]);

        $this->pdo->exec("DELETE FROM articles WHERE title = 'Bulk zebra'");
        $this->assertSame(0, Article::locate('zebra')->count());
    }

    public function testTheIndexIsRebuiltWhenItsDefinitionChanges(): void
    {
        $this->seed();
        Article::locate('doppar')->count();
        $this->pdo->exec('DROP TRIGGER compass_articles_fts_ai');
        Article::saveMany([['title' => 'Missed otter']]);

        $this->compass->prepare(Article::class);

        $this->assertSame(1, Article::locate('otter')->count());
    }

    public function testARecreatedTableIsIndexedAgain(): void
    {
        $this->seed();
        $this->assertSame(2, Article::locate('doppar')->count());

        $this->createTables();
        Article::create(['title' => 'Doppar again']);

        $this->assertSame(1, Article::locate('doppar')->count());
    }

    public function testRolledBackRowsAreNotFound(): void
    {
        $this->seed();
        Article::locate('doppar')->count();

        $this->pdo->beginTransaction();
        Article::create(['title' => 'Phantom']);
        $this->pdo->rollBack();

        $this->assertSame(0, Article::locate('phantom')->count());
    }

    public function testStemmingAndDiacritics(): void
    {
        Article::create(['title' => 'Running cafés']);

        $this->assertSame(1, Article::locate('run cafe')->count());
    }

    public function testTheLoadingQueryAlsoLimitsTheTotal(): void
    {
        $this->seed();

        $page = Article::locate('framework')->query(fn($query) => $query->where('views', '>', 20))->paginate(1);

        $this->assertSame(2, $page['total']);
        $this->assertCount(1, $page['data']);
    }
}
