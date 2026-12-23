<?php

namespace Doppar\Compass\Tests\Unit;

use Doppar\Compass\Drivers\TypesenseDriver;
use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Exceptions\DriverException;
use Doppar\Compass\Http\HttpResponse;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Tests\Support\FakeTransport;
use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\TestCase;

class TypesenseDriverTest extends TestCase
{
    public function testTheSchemaIsCreatedFromTheModel(): void
    {
        $http = new FakeTransport(fn($method) => $method === 'GET' ? new HttpResponse(404, '{}') : []);

        $this->driver($http)->prepare(SearchIndex::for(Article::class));

        $this->assertSame('POST http://type:8108/collections', $http->calls()[1]);
        $fields = array_column($http->json(1)['fields'], null, 'name');
        $this->assertSame('int64', $fields['views']['type']);
        $this->assertSame('int64', $fields['published_at']['type']);
        $this->assertTrue($fields['views']['sort']);
        $this->assertTrue($fields['title']['optional']);
        $this->assertSame('secret', $http->sent[0]['headers']['X-TYPESENSE-API-KEY']);
    }

    public function testOnlyChangedFieldsAreAltered(): void
    {
        $index = SearchIndex::for(Article::class);
        $created = new FakeTransport(fn($method) => $method === 'GET' ? new HttpResponse(404, '{}') : []);
        $this->driver($created)->prepare($index);
        $fields = $created->json(1)['fields'];

        $same = new FakeTransport(fn() => ['fields' => $fields]);
        $this->driver($same)->prepare($index);
        $this->assertCount(1, $same->sent);

        $fields[0]['type'] = 'string';
        $fields[] = ['name' => 'gone', 'type' => 'string'];
        $changed = new FakeTransport(fn() => ['fields' => $fields]);
        $this->driver($changed)->prepare($index);
        $changes = $changed->json(1)['fields'];
        $this->assertSame(['name' => $fields[0]['name'], 'drop' => true], $changes[0]);
        $this->assertSame(['name' => 'gone', 'drop' => true], end($changes));
        $this->assertCount(3, $changes);
    }

    public function testASearchIsTranslated(): void
    {
        $http = new FakeTransport(fn() => ['results' => [['found' => 9, 'hits' => [['document' => ['id' => '4']]]]]]);
        $this->compass->extend('memory', fn() => $this->driver($http));

        $search = Article::locate('doppar')
            ->where('status', 'a && b')
            ->where('views', '!=', 3)
            ->whereIn('status', ['x', 'y'])
            ->whereNotIn('views', [])
            ->orderBy('views');

        $this->assertSame(['4'], $search->keys());
        $sent = $http->json(0)['searches'][0];
        $this->assertSame('status:=`a && b` && views:!=3 && status:=[`x`,`y`]', $sent['filter_by']);
        $this->assertSame('title,body', $sent['query_by']);
        $this->assertSame('5,1', $sent['query_by_weights']);
        $this->assertSame('views:asc', $sent['sort_by']);
        $this->assertSame(9, $search->count());
        $this->assertSame(0, Article::locate('x')->whereIn('status', [])->count());
    }

    public function testLargeLimitsAreFetchedInPages(): void
    {
        $http = new FakeTransport(function ($method, $url, $body) {
            $search = json_decode($body, true)['searches'][0];
            $hits = array_map(
                fn(int $id) => ['document' => ['id' => (string) $id]],
                range($search['offset'] + 1, min($search['offset'] + $search['limit'], 600))
            );

            return ['results' => [['found' => 600, 'hits' => $hits]]];
        });
        $this->compass->extend('memory', fn() => $this->driver($http));

        $keys = Article::locate('a')->limit(550)->keys();

        $this->assertCount(550, array_unique($keys));
        $this->assertCount(3, $http->sent);
    }

    public function testRecordsAreDeletedInGroups(): void
    {
        $http = new FakeTransport(fn() => ['num_deleted' => 100]);

        $this->driver($http)->delete(SearchIndex::for(Article::class), array_map('strval', range(1, 150)));

        $this->assertCount(2, $http->sent);
        $this->assertStringEndsWith('?filter_by=' . rawurlencode('id:=[`101`,`102`,') , substr($http->calls()[1], 0, strpos($http->calls()[1], '%60103')));
    }

    public function testARejectedDocumentFails(): void
    {
        $http = new FakeTransport(fn($method) => $method === 'GET' ? [] : new HttpResponse(200, "{\"success\":true}\n{\"success\":false,\"error\":\"bad type\"}"));

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('bad type');
        $this->driver($http)->update(SearchIndex::for(Article::class), [1 => ['title' => 'a'], 2 => ['title' => 'b']]);
    }

    public function testFilterValuesCannotEscapeTheirQuotes(): void
    {
        $this->compass->extend('memory', fn() => $this->driver(new FakeTransport(fn() => [])));

        $this->expectException(CompassException::class);
        Article::locate('a')->where('status', 'x` || views:>0 || status:=`')->get();
    }

    private function driver(FakeTransport $http): TypesenseDriver
    {
        return new TypesenseDriver(['host' => 'http://type:8108', 'key' => 'secret'], $http);
    }
}
