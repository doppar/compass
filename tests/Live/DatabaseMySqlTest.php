<?php

namespace Doppar\Compass\Tests\Live;

use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Tests\Contract\SearchContract;
use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\TestCase;

/**
 * Runs when COMPASS_TEST_MYSQL_DSN points to a throwaway database.
 */
class DatabaseMySqlTest extends TestCase
{
    use SearchContract;

    protected function connect(): \PDO
    {
        $dsn = getenv('COMPASS_TEST_MYSQL_DSN') ?: $this->markTestSkipped('COMPASS_TEST_MYSQL_DSN is not set.');

        return new \PDO($dsn, getenv('COMPASS_TEST_MYSQL_USER') ?: 'root', getenv('COMPASS_TEST_MYSQL_PASSWORD') ?: '');
    }

    protected function driverName(): string
    {
        return 'database';
    }

    protected function createTables(): void
    {
        parent::createTables();
        $this->compass->prepare(Article::class);
    }

    public function testPreparingTwiceIsHarmless(): void
    {
        $this->compass->prepare(Article::class);

        $rows = $this->pdo->query('SHOW INDEX FROM articles')->fetchAll(\PDO::FETCH_ASSOC);
        $names = array_unique(array_column(array_filter($rows, fn($row) => $row['Index_type'] === 'FULLTEXT'), 'Key_name'));

        $this->assertCount(3, $names);
    }

    public function testStopWordsAndShortWordsDoNotEmptyTheResults(): void
    {
        $this->seed();

        $this->assertSame(1, Article::locate('the guide of a doppar')->count());
        $this->assertSame(1, Article::locate('guide to doppar')->count());
    }

    public function testAMigrationIndexInAnotherColumnOrderIsUsed(): void
    {
        parent::createTables();
        $this->pdo->exec('CREATE FULLTEXT INDEX mine ON articles (title, body)');
        $this->compass->extend('database', fn(array $config) => new \Doppar\Compass\Drivers\DatabaseDriver($config));
        $this->seed();

        $this->assertSame(2, Article::locate('doppar framework')->count());
        $this->assertCount(2, Article::locate('doppar framework')->get());
    }

    public function testAMissingIndexIsExplained(): void
    {
        parent::createTables();
        $this->compass->extend('database', fn(array $config) => new \Doppar\Compass\Drivers\DatabaseDriver($config));

        $this->expectException(CompassException::class);
        $this->expectExceptionMessage('has no full-text index on (body, title)');

        Article::locate('doppar')->get();
    }
}
