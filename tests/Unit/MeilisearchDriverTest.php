<?php

namespace Doppar\Compass\Tests\Unit;

use Doppar\Compass\Drivers\MeilisearchDriver;
use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Exceptions\DriverException;
use Doppar\Compass\Http\HttpResponse;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Tests\Support\FakeTransport;
use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\TestCase;

class MeilisearchDriverTest extends TestCase
{
    public function testAnIndexIsCreatedOnceBeforeTheFirstWrite(): void
    {
        $http = new FakeTransport(fn($method, $url) => $method === 'GET' ? new HttpResponse(404, '{}') : ['taskUid' => 1]);
        $driver = $this->driver($http);
        $index = SearchIndex::for(Article::class);

        $driver->update($index, [7 => ['title' => 'A']]);
        $driver->update($index, [8 => ['title' => 'B']]);

        $this->assertSame([
            'GET http://meili:7700/indexes/articles',
            'GET http://meili:7700/indexes/articles',
            'POST http://meili:7700/indexes',
            'PATCH http://meili:7700/indexes/articles/settings',
            'POST http://meili:7700/indexes/articles/documents?primaryKey=compass_key',
            'POST http://meili:7700/indexes/articles/documents?primaryKey=compass_key',
        ], $http->calls());
        $this->assertSame(['title', 'body'], $http->json(3)['searchableAttributes']);
        $this->assertSame(['views', 'published_at'], $http->json(3)['sortableAttributes']);
        $this->assertSame([['compass_key' => '7', 'title' => 'A']], $http->json(4));
        $this->assertSame('Bearer secret', $http->sent[0]['headers']['Authorization']);
    }

    public function testASearchIsTranslated(): void
    {
        $http = new FakeTransport(fn() => ['hits' => [['compass_key' => '3'], ['compass_key' => '1']], 'totalHits' => 12]);
        $this->compass->extend('memory', fn() => $this->driver($http));

        $search = Article::locate(' doppar ')
            ->where('status', 'it\'s "x" \\')
            ->where('views', '>=', '5')
            ->whereNotIn('status', ['a', 'b'])
            ->where('published_at', '<', '1970-01-01 00:01:00')
            ->orderBy('views', 'desc')
            ->options(['showRankingScore' => true])
            ->limit(2);

        $this->assertSame(['3', '1'], $search->keys());
        $this->assertSame([
            'q' => 'doppar',
            'page' => 1,
            'hitsPerPage' => 2,
            'attributesToRetrieve' => ['compass_key'],
            'matchingStrategy' => 'all',
            'filter' => ['status = "it\'s \\"x\\" \\\\"', 'views >= 5', 'status NOT IN ["a", "b"]', 'published_at < 60'],
            'sort' => ['views:desc'],
            'showRankingScore' => true,
        ], $http->json(0));
        $this->assertSame(12, $search->count());
    }

    public function testARejectedTaskFailsWhenSettling(): void
    {
        $http = new FakeTransport(fn($method, $url) => match (true) {
            str_contains($url, '/tasks/') => ['status' => 'failed', 'error' => ['code' => 'invalid_document_id', 'message' => 'bad id']],
            default => ['taskUid' => 5],
        });
        $driver = $this->driver($http);
        $index = SearchIndex::for(Article::class);
        $driver->update($index, ['a b' => ['title' => 'A']]);

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('bad id');
        $driver->settle($index);
    }

    public function testErrorsAreReadable(): void
    {
        $index = SearchIndex::for(Article::class);
        $request = new \Doppar\Compass\Search\SearchRequest('x');

        try {
            $this->driver(new FakeTransport(fn() => new HttpResponse(403, '{"message":"The provided API key is invalid."}')))->search($index, $request);
            $this->fail();
        } catch (DriverException $error) {
            $this->assertSame('Meilisearch answered 403: The provided API key is invalid.', $error->getMessage());
            $this->assertSame(403, $error->status);
        }

        $this->expectException(CompassException::class);
        $this->expectExceptionMessage('compass:import');
        $this->driver(new FakeTransport(fn() => new HttpResponse(404, '{}')))->search($index, $request);
    }

    public function testAMissingHostIsExplained(): void
    {
        $this->expectExceptionMessage('needs a "host" setting');

        (new MeilisearchDriver([]))->flush(SearchIndex::for(Article::class));
    }

    private function driver(FakeTransport $http): MeilisearchDriver
    {
        return new MeilisearchDriver(['host' => 'http://meili:7700/', 'key' => 'secret'], $http);
    }
}
