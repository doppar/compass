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

        $this->assertStringContainsString('Bitmap Index Scan on mine', $this->explain());
    }

    public function testSearchesUseThePreparedIndex(): void
    {
        $this->compass->prepare(Article::class);
        $this->compass->prepare(Article::class);

        $this->assertStringContainsString('Bitmap Index Scan on compass_articles_', $this->explain());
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
