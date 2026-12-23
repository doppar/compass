<?php

namespace Doppar\Compass\Tests\Unit;

use Doppar\Compass\Drivers\AlgoliaDriver;
use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Exceptions\DriverException;
use Doppar\Compass\Http\HttpResponse;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Tests\Support\FakeTransport;
use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\TestCase;

class AlgoliaDriverTest extends TestCase
{
    public function testSettingsAndSortReplicasAreCreated(): void
    {
        $http = new FakeTransport(fn($method, $url) => str_contains($url, '/task/') ? ['status' => 'published'] : ['taskID' => 4]);
        $driver = $this->driver($http);
        $index = SearchIndex::for(Article::class);

        $driver->prepare($index);
        $driver->settle($index);

        $this->assertSame('PUT https://APP.algolia.net/1/indexes/articles/settings?forwardToReplicas=true', $http->calls()[0]);
        $settings = $http->json(0);
        $this->assertSame(['unordered(title)', 'unordered(body)'], $settings['searchableAttributes']);
        $this->assertSame(['filterOnly(status)'], $settings['attributesForFaceting']);
        $this->assertSame(
            ['articles_views_asc', 'articles_views_desc', 'articles_published_at_asc', 'articles_published_at_desc'],
            $settings['replicas']
        );
        $this->assertSame('asc(views)', $http->json(1)['ranking'][0]);
        $this->assertStringContainsString('/task/4', $http->calls()[5]);
        $this->assertSame('APP', $http->sent[0]['headers']['X-Algolia-Application-Id']);
    }

    public function testWritesAreSentInBatches(): void
    {
        $http = new FakeTransport(fn() => ['taskID' => 1]);
        $driver = $this->driver($http);
        $index = SearchIndex::for(Article::class);

        $driver->update($index, [1 => ['title' => 'A']]);
        $driver->delete($index, ['2']);

        $this->assertSame([['action' => 'updateObject', 'body' => ['objectID' => '1', 'title' => 'A']]], $http->json(1)['requests']);
        $this->assertSame([['action' => 'deleteObject', 'body' => ['objectID' => '2']]], $http->json(2)['requests']);
    }

    public function testASearchIsTranslated(): void
    {
        $http = new FakeTransport(fn() => ['nbHits' => 5000, 'hits' => [['objectID' => '6']]]);
        $this->compass->extend('memory', fn() => $this->driver($http));

        $keys = Article::locate('doppar')
            ->where('status', 'say "hi"')
            ->where('status', '!=', 'x')
            ->where('views', '>=', 3)
            ->whereIn('views', [1, 2])
            ->whereNotIn('status', ['a', 'b'])
            ->orderBy('views', 'desc')
            ->keys();

        $this->assertSame(['6'], $keys);
        $this->assertSame('POST https://APP-dsn.algolia.net/1/indexes/articles_views_desc/query', $http->calls()[0]);
        $this->assertSame(
            'status:"say \\"hi\\"" AND NOT status:"x" AND views >= 3 AND (views = 1 OR views = 2) AND NOT status:"a" AND NOT status:"b"',
            $http->json(0)['filters']
        );
        $page = Article::locate('doppar')->paginate(10);
        $this->assertSame([5000, 100], [$page['total'], $page['last_page']]);
    }

    public function testRepeatedSearchesAreNeverIdentical(): void
    {
        $http = new FakeTransport(fn() => ['nbHits' => 1, 'hits' => []]);
        $this->compass->extend('memory', fn() => $this->driver($http));

        Article::locate('doppar')->count();
        Article::locate('doppar')->count();

        $this->assertNotSame($http->sent[0]['body'], $http->sent[1]['body']);
    }

    public function testAnotherHostIsTriedWhenOneIsDown(): void
    {
        $http = new FakeTransport(fn($method, $url) => match (true) {
            str_contains($url, '-dsn') => throw new DriverException('down'),
            str_contains($url, '-1.') => new HttpResponse(503),
            default => ['nbHits' => 1, 'hits' => []],
        });
        $this->compass->extend('memory', fn() => $this->driver($http));

        $this->assertSame(1, Article::locate('a')->count());
        $this->assertCount(3, $http->sent);
    }

    public function testUnsupportedSearchesAreExplained(): void
    {
        $this->compass->extend('memory', fn() => $this->driver(new FakeTransport(fn() => [])));

        try {
            Article::locate('a')->where('status', '>', 'b')->get();
            $this->fail();
        } catch (CompassException $error) {
            $this->assertStringContainsString('only numbers and dates', $error->getMessage());
        }

        $this->expectExceptionMessage('one field only');
        Article::locate('a')->orderBy('views')->orderBy('published_at')->get();
    }

    private function driver(FakeTransport $http): AlgoliaDriver
    {
        return new AlgoliaDriver(['id' => 'APP', 'key' => 'secret'], $http);
    }
}
