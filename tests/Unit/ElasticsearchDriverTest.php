<?php

namespace Doppar\Compass\Tests\Unit;

use Doppar\Compass\Drivers\ElasticsearchDriver;
use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Exceptions\DriverException;
use Doppar\Compass\Http\HttpResponse;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Tests\Support\FakeTransport;
use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\TestCase;

class ElasticsearchDriverTest extends TestCase
{
    public function testTheMappingIsCreatedFromTheModel(): void
    {
        $http = new FakeTransport(fn($method) => $method === 'GET' ? new HttpResponse(404, '{}') : []);

        $this->driver($http)->prepare(SearchIndex::for(Article::class));

        $this->assertSame('PUT http://es:9200/articles', $http->calls()[1]);
        $mapping = $http->json(1)['mappings'];
        $this->assertFalse($mapping['dynamic']);
        $this->assertSame(['type' => 'text', 'analyzer' => 'standard'], $mapping['properties']['title']);
        $this->assertSame('keyword', $mapping['properties']['status']['type']);
        $this->assertSame(['type' => 'long'], $mapping['properties']['published_at']);
        $this->assertSame('ApiKey secret', $http->sent[0]['headers']['Authorization']);
    }

    public function testAFieldThatCannotChangeIsExplained(): void
    {
        $http = new FakeTransport(fn($method) => $method === 'GET' ? [] : new HttpResponse(400, '{"error":{"reason":"mapper conflict"}}'));

        $this->expectException(CompassException::class);
        $this->expectExceptionMessageMatches('/--fresh.*mapper conflict/');
        $this->driver($http)->prepare(SearchIndex::for(Article::class));
    }

    public function testWritesAreSentInBulk(): void
    {
        $http = new FakeTransport(fn() => ['errors' => false]);
        $driver = $this->driver($http);
        $index = SearchIndex::for(Article::class);

        $driver->update($index, [1 => ['title' => 'A'], 2 => []]);
        $driver->delete($index, ['3']);

        $this->assertSame("{\"index\":{\"_id\":\"1\"}}\n{\"title\":\"A\"}\n{\"index\":{\"_id\":\"2\"}}\n{}\n", $http->sent[1]['body']);
        $this->assertSame('application/x-ndjson', $http->sent[1]['headers']['Content-Type']);
        $this->assertSame("{\"delete\":{\"_id\":\"3\"}}\n", $http->sent[2]['body']);
    }

    public function testARejectedDocumentFails(): void
    {
        $http = new FakeTransport(fn() => ['errors' => true, 'items' => [
            ['index' => ['_id' => '1', 'status' => 201]],
            ['index' => ['_id' => '2', 'status' => 400, 'error' => ['reason' => 'failed to parse']]],
        ]]);

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('document [2]: failed to parse');
        $this->driver($http)->update(SearchIndex::for(Article::class), [1 => [], 2 => []]);
    }

    public function testASearchIsTranslated(): void
    {
        $http = new FakeTransport(fn() => ['hits' => ['total' => ['value' => 20000], 'hits' => [['_id' => '8']]]]);
        $this->compass->extend('memory', fn() => $this->driver($http));

        $search = Article::locate('doppar & fram')
            ->where('status', 'published')
            ->where('views', '>', 5)
            ->whereNotIn('status', ['a'])
            ->orderBy('views', 'desc');

        $this->assertSame(['8'], $search->keys());
        $sent = $http->json(0);
        $this->assertCount(2, $sent['query']['bool']['must']);
        $this->assertSame(['title^5', 'body^1'], $sent['query']['bool']['must'][0]['multi_match']['fields']);
        $this->assertSame('bool_prefix', $sent['query']['bool']['must'][1]['bool']['should'][1]['multi_match']['type']);
        $this->assertSame([['term' => ['status' => 'published']], ['range' => ['views' => ['gt' => 5]]]], $sent['query']['bool']['filter']);
        $this->assertSame([['terms' => ['status' => ['a']]]], $sent['query']['bool']['must_not']);
        $this->assertSame([['views' => ['order' => 'desc']]], $sent['sort']);

        $this->visitPage(5000);
        $page = Article::locate('')->paginate(10);
        $this->assertSame([20000, 1000], [$page['total'], $page['last_page']]);
        $this->assertSame([10000, 0], [$http->json(1)['from'], $http->json(1)['size']]);
        $this->assertStringContainsString('"match_all":{}', $http->sent[1]['body']);
    }

    public function testLargeDocumentsAreSentInSeveralRequests(): void
    {
        $http = new FakeTransport(fn() => []);
        $documents = array_fill(1, 5, ['title' => str_repeat('a', 3_000_000)]);

        $this->driver($http)->update(SearchIndex::for(Article::class), $documents);

        $sizes = array_map('strlen', array_filter(array_column($http->sent, 'body')));
        $this->assertCount(3, $sizes);
        $this->assertLessThan(8_100_000, max($sizes));
    }

    private function driver(FakeTransport $http): ElasticsearchDriver
    {
        return new ElasticsearchDriver(['host' => 'http://es:9200', 'key' => 'secret'], $http);
    }
}
