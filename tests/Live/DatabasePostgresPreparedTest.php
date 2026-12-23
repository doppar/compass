<?php

namespace Doppar\Compass\Tests\Live;

use Doppar\Compass\Tests\Support\Models\Article;

/**
 * Runs the same checks on an index that compass:index prepared.
 */
class DatabasePostgresPreparedTest extends DatabasePostgresTest
{
    protected function createTables(): void
    {
        parent::createTables();

        $this->compass->prepare(Article::class);
    }

    public function testSearchesUseTheIndexThatAMigrationCreates(): void
    {
        $this->markTestSkipped('A prepared index is preferred.');
    }
}
