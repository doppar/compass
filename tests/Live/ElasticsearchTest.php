<?php

namespace Doppar\Compass\Tests\Live;

use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Tests\Contract\SearchContract;
use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\TestCase;

/**
 * Runs when COMPASS_TEST_ELASTICSEARCH_HOST points to a throwaway server.
 */
class ElasticsearchTest extends TestCase
{
    use SearchContract;

    protected function setUp(): void
    {
        getenv('COMPASS_TEST_ELASTICSEARCH_HOST') ?: $this->markTestSkipped('COMPASS_TEST_ELASTICSEARCH_HOST is not set.');
        parent::setUp();

        $this->compass->driver()->prepare(SearchIndex::for(Article::class));
        $this->compass->flush(Article::class);
        $this->ready();
    }

    protected function driverName(): string
    {
        return 'elasticsearch';
    }

    protected function drivers(): array
    {
        return ['elasticsearch' => [
            'host' => getenv('COMPASS_TEST_ELASTICSEARCH_HOST'),
            'key' => getenv('COMPASS_TEST_ELASTICSEARCH_KEY') ?: '',
            'timeout' => 30,
        ]];
    }
}
