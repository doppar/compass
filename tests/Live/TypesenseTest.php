<?php

namespace Doppar\Compass\Tests\Live;

use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Tests\Contract\SearchContract;
use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\TestCase;

/**
 * Runs when COMPASS_TEST_TYPESENSE_HOST points to a throwaway server.
 */
class TypesenseTest extends TestCase
{
    use SearchContract;

    protected function setUp(): void
    {
        getenv('COMPASS_TEST_TYPESENSE_HOST') ?: $this->markTestSkipped('COMPASS_TEST_TYPESENSE_HOST is not set.');
        parent::setUp();

        $this->compass->driver()->prepare(SearchIndex::for(Article::class));
        $this->compass->flush(Article::class);
        $this->ready();
    }

    protected function driverName(): string
    {
        return 'typesense';
    }

    protected function drivers(): array
    {
        return ['typesense' => [
            'host' => getenv('COMPASS_TEST_TYPESENSE_HOST'),
            'key' => getenv('COMPASS_TEST_TYPESENSE_KEY') ?: '',
            'timeout' => 30,
        ]];
    }
}
