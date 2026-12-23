<?php

namespace Doppar\Compass\Tests\Live;

use Doppar\Compass\Tests\Contract\SearchContract;
use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\TestCase;

/**
 * Runs when COMPASS_TEST_PGSQL_DSN points to a throwaway database.
 */
class DatabasePostgresTest extends TestCase
{
    use SearchContract;

    protected function connect(): \PDO
    {
        $dsn = getenv('COMPASS_TEST_PGSQL_DSN') ?: $this->markTestSkipped('COMPASS_TEST_PGSQL_DSN is not set.');

        return new \PDO($dsn, getenv('COMPASS_TEST_PGSQL_USER') ?: 'postgres', getenv('COMPASS_TEST_PGSQL_PASSWORD') ?: '');
    }

    protected function driverName(): string
    {
        return 'database';
    }

    public function testStemmingWordsWithPunctuationAndStopWords(): void
    {
        Article::create(['title' => 'Running on doppar.com', 'body' => "It's state-of-the-art"]);

        foreach (['run', 'doppar.com', 'the running', 'state-of-the-art', "it's running", 'back\\slash running'] as $term) {
            $expected = str_contains($term, 'slash') ? 0 : 1;
            $this->assertSame($expected, Article::locate($term)->count(), $term);
        }
    }

    public function testSearchesUseTheIndexThatAMigrationCreates(): void
    {
        $grammar = new \Phaseolies\Database\Migration\Grammars\PostgreSQLGrammar();
        $sql = (new \ReflectionMethod($grammar, 'compileFullTextIndex'))->invoke($grammar, 'articles', 'mine', ['title', 'body']);
        $this->pdo->exec($sql);

        $this->assertStringContainsString("Bitmap Index Scan on {$this->indexUsedAfterAMigration()}", $this->explain());
    }

    protected function indexUsedAfterAMigration(): string
    {
        return 'mine';
    }

    public function testSearchesUseThePreparedIndex(): void
    {
        $this->compass->prepare(Article::class);
        $this->compass->prepare(Article::class);

        $this->assertStringContainsString('Bitmap Index Scan on compass_text_articles_', $this->explain());
    }

    public function testThePreparedTextFollowsEveryChange(): void
    {
        $article = Article::create(['title' => 'Zebra', 'body' => 'x', 'views' => 1]);
        $this->compass->prepare(Article::class);

        $this->assertSame(1, Article::locate('zebra')->count());

        $this->pdo->exec("INSERT INTO articles (title) VALUES ('Walrus')");
        $this->pdo->exec("UPDATE articles SET title = 'Quokka', id = 900 WHERE id = {$article->id}");
        $this->assertSame([0, ['900'], 1], [
            Article::locate('zebra')->count(),
            Article::locate('quokka')->keys(),
            Article::locate('walrus')->count(),
        ]);

        $this->pdo->exec('DELETE FROM articles WHERE id = 900');
        $this->assertSame(1, $this->storedRows());

        $this->pdo->exec('TRUNCATE articles');
        $this->assertSame(0, $this->storedRows());

        $this->pdo->exec('ALTER TABLE articles DROP COLUMN body');
        $this->pdo->exec("INSERT INTO articles (title) VALUES ('Still writable')");
        $this->assertSame(1, $this->storedRows());
    }

    public function testPreparingAgainRemovesOlderDefinitions(): void
    {
        $this->compass->prepare(Article::class);
        $first = $this->textTables();

        $this->compass->extend('database', fn() => new \Doppar\Compass\Drivers\DatabaseDriver(['language' => 'simple']));
        Article::create(['title' => 'Running']);
        $this->assertSame(1, Article::locate('running')->count());

        $this->compass->prepare(Article::class);

        $this->assertCount(1, $this->textTables());
        $this->assertNotSame($first, $this->textTables());
        $this->assertSame([1, 0], [Article::locate('running')->count(), Article::locate('ran running')->count()]);
    }

    public function testTheTextIsPreparedInsideATransaction(): void
    {
        Article::create(['title' => 'Doppar']);
        $this->pdo->beginTransaction();
        $this->compass->prepare(Article::class);
        $this->pdo->commit();

        $this->assertCount(1, $this->textTables());
        $this->assertSame(1, Article::locate('doppar')->count());
    }

    public function testAnotherDatabaseUserCanWriteAndSearch(): void
    {
        $this->pdo->exec("DO $$ BEGIN CREATE ROLE compass_app; EXCEPTION WHEN duplicate_object THEN NULL; END $$");
        $this->pdo->exec('GRANT SELECT, INSERT, UPDATE, DELETE ON articles TO compass_app');
        $this->pdo->exec('GRANT USAGE ON ALL SEQUENCES IN SCHEMA public TO compass_app');
        $this->compass->prepare(Article::class);

        try {
            $this->pdo->exec('SET ROLE compass_app');
            $article = Article::create(['title' => 'Zebra']);
            $article->update(['title' => 'Quokka']);

            $this->assertSame([0, 1], [Article::locate('zebra')->count(), Article::locate('quokka')->count()]);
        } finally {
            $this->pdo->exec('RESET ROLE');
        }
    }

    protected function createTables(): void
    {
        foreach ($this->textTables() as $table) {
            $this->pdo->exec("DROP TABLE {$table}");
        }

        parent::createTables();
    }

    private function storedRows(): int
    {
        return (int) $this->pdo->query('SELECT count(*) FROM ' . $this->textTables()[0])->fetchColumn();
    }

    /**
     * @return list<string>
     */
    private function textTables(): array
    {
        return $this->pdo->query("SELECT tablename FROM pg_tables WHERE tablename LIKE 'compass_text_%'")
            ->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function explain(): string
    {
        $this->pdo->exec("INSERT INTO articles (title, body) SELECT 'filler ' || i, 'text' FROM generate_series(1, 3000) i");
        $this->pdo->exec('ANALYZE articles');
        $this->pdo->exec('SET enable_seqscan = off');

        $engine = new \Doppar\Compass\Drivers\Database\PostgresEngine($this->pdo);
        $index = \Doppar\Compass\Indexing\SearchIndex::for(Article::class);
        $query = $index->model->newQuery();
        $engine->match($query, $index, 'filler');

        $statement = $this->pdo->prepare('EXPLAIN ' . $query->toSql());
        $statement->execute(["'filler':*"]);

        return implode("\n", $statement->fetchAll(\PDO::FETCH_COLUMN));
    }
}
