<?php

namespace Doppar\Compass\Tests\Live;

use Doppar\Compass\Http\AxiosTransport;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Tests\Contract\SearchContract;
use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\TestCase;
use Phaseolies\Config\Config;
use PHPUnit\Framework\Attributes\Group;

/**
 * Runs when COMPASS_TEST_ALGOLIA_ID and COMPASS_TEST_ALGOLIA_KEY are set. Its
 * indexes have a random prefix and are deleted afterwards.
 */
#[Group('algolia')]
class AlgoliaTest extends TestCase
{
    use SearchContract;

    private static ?string $prefix = null;

    protected function setUp(): void
    {
        if (!getenv('COMPASS_TEST_ALGOLIA_ID') || !getenv('COMPASS_TEST_ALGOLIA_KEY')) {
            $this->markTestSkipped('COMPASS_TEST_ALGOLIA_ID and COMPASS_TEST_ALGOLIA_KEY are not set.');
        }

        parent::setUp();

        self::$prefix ??= 'compass_test_' . bin2hex(random_bytes(4)) . '_';
        Config::set('compass.prefix', self::$prefix);

        $this->compass->driver()->prepare(SearchIndex::for(Article::class));
        $this->compass->flush(Article::class);
        $this->ready();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$prefix === null) {
            return;
        }

        $index = self::$prefix . 'articles';
        $task = self::request('DELETE', "/{$index}")['taskID'] ?? null;

        for ($try = 0; $task !== null && $try < 100; $try++) {
            if ((self::request('GET', "/{$index}/task/{$task}")['status'] ?? null) === 'published') {
                break;
            }

            usleep(200_000);
        }

        foreach (['views', 'published_at'] as $field) {
            foreach (['asc', 'desc'] as $direction) {
                self::request('DELETE', "/{$index}_{$field}_{$direction}");
            }
        }

        self::$prefix = null;
    }

    protected function driverName(): string
    {
        return 'algolia';
    }

    protected function drivers(): array
    {
        return ['algolia' => [
            'id' => getenv('COMPASS_TEST_ALGOLIA_ID'),
            'key' => getenv('COMPASS_TEST_ALGOLIA_KEY'),
            'window' => 2000,
            'timeout' => 30,
        ]];
    }

    /**
     * @return array<mixed>
     */
    private static function request(string $method, string $path): array
    {
        $id = getenv('COMPASS_TEST_ALGOLIA_ID');
        $response = new AxiosTransport(30)->send($method, "https://{$id}.algolia.net/1/indexes{$path}", [
            'X-Algolia-Application-Id' => $id,
            'X-Algolia-API-Key' => getenv('COMPASS_TEST_ALGOLIA_KEY'),
        ]);

        if (!$response->successful()) {
            fwrite(STDERR, "Algolia cleanup of {$path} answered {$response->status}: {$response->body}\n");
        }

        return $response->json();
    }
}
