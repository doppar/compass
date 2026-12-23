<?php

namespace Doppar\Compass\Tests\Contract;

use Doppar\Compass\Tests\Support\Models\Article;

/**
 * Behaviour that every driver must share, so that switching drivers is only a
 * configuration change.
 */
trait SearchContract
{
    protected function seed(): void
    {
        foreach (
            [
                ['title' => 'Doppar framework guide', 'body' => 'Routing and models', 'status' => 'published', 'views' => 50, 'published_at' => '2026-01-01 10:00:00'],
                ['title' => 'Cooking rice', 'body' => 'Nothing about the doppar framework', 'status' => 'published', 'views' => 90, 'published_at' => '2026-03-01 10:00:00'],
                ['title' => 'Framework comparison', 'body' => 'Several tools side by side', 'status' => 'draft', 'views' => 10, 'published_at' => '2026-02-01 10:00:00'],
                ['title' => 'Gardening notes', 'body' => "Quotes ' and \" and % and * survive", 'status' => 'archived', 'views' => 5],
            ] as $row
        ) {
            Article::create($row);
        }

        $this->ready();
    }

    protected function ready(): void
    {
        $this->compass->driver()->settle(\Doppar\Compass\Indexing\SearchIndex::for(Article::class));
    }

    public function testEveryWordMustMatchAndHeavierFieldsRankFirst(): void
    {
        $this->seed();

        $this->assertSame(
            ['Doppar framework guide', 'Cooking rice'],
            $this->titles(Article::locate('doppar framework')->get()),
        );
        $this->assertSame([], $this->titles(Article::locate('doppar zebra')->get()));
    }

    public function testTheLastWordMatchesAsAPrefix(): void
    {
        $this->seed();

        $this->assertSame(['Gardening notes'], $this->titles(Article::locate('garden')->get()));
        $this->assertSame(3, Article::locate('framew')->count());
    }

    public function testNoMatchIsLeftOutOfALargeResult(): void
    {
        $this->compass->withoutSyncing(function (): void {
            for ($number = 0; $number < 1100; $number++) {
                $letters = chr(97 + $number % 26) . chr(97 + intdiv($number, 26) % 26);
                Article::create(['title' => "zeb{$letters}x", 'views' => $number]);
            }
        });
        $this->compass->import(Article::class);
        $this->ready();

        $this->assertSame(1100, Article::locate('zeb')->count());
        $this->assertSame(1100, Article::locate('')->count());

        $this->visitPage(11);
        $page = Article::locate('')->orderBy('views')->paginate(100);
        $this->assertSame([1100, 11, 1000], [$page['total'], $page['last_page'], $page['data'][0]->views]);
    }

    public function testFilters(): void
    {
        $this->seed();
        $search = fn() => Article::locate('framework');

        $this->assertSame(2, $search()->where('status', 'published')->count());
        $this->assertSame(['Framework comparison'], $this->titles($search()->where('status', '!=', 'published')->get()));
        $this->assertSame(1, $search()->where('views', '>', 50)->count());
        $this->assertSame(2, $search()->where('views', '>=', 50)->count());
        $this->assertSame(1, $search()->where('views', '<', 50)->count());
        $this->assertSame(2, $search()->where('views', '<=', 50)->count());
        $this->assertSame(3, $search()->whereIn('status', ['draft', 'published'])->count());
        $this->assertSame(0, $search()->whereIn('status', [])->count());
        $this->assertSame(3, $search()->whereNotIn('status', [])->count());
        $this->assertSame(1, $search()->whereNotIn('status', ['published'])->count());
        $this->assertSame(2, $search()->where('published_at', '>=', '2026-02-01 10:00:00')->count());
        $this->assertSame(1, $search()->where('published_at', '<', '2026-02-01 10:00:00')->count());
        $this->assertSame(1, $search()->where('published_at', '2026-02-01 10:00:00')->count());
        $this->assertSame(1, $search()->where('status', 'published')->where('views', '<', 60)->count());
    }

    public function testNegativeFiltersKeepRecordsWithoutAValue(): void
    {
        $this->seed();

        $this->assertSame(1, Article::locate('gardening')->where('published_at', '!=', '2026-01-01 10:00:00')->count());
        $this->assertSame(1, Article::locate('gardening')->whereNotIn('published_at', ['2026-01-01 10:00:00'])->count());
    }

    public function testSortingReplacesRelevance(): void
    {
        $this->seed();

        $this->assertSame(
            ['Framework comparison', 'Doppar framework guide', 'Cooking rice'],
            $this->titles(Article::locate('framework')->orderBy('views')->get()),
        );
        $this->assertSame(
            ['Cooking rice', 'Framework comparison', 'Doppar framework guide'],
            $this->titles(Article::locate('framework')->orderBy('published_at', 'desc')->get()),
        );
    }

    public function testAnEmptyTermReturnsEverything(): void
    {
        $this->seed();

        $this->assertSame(4, Article::locate('')->count());
        $this->assertSame(2, Article::locate()->where('status', 'published')->count());
    }

    public function testATermWithoutWordsMatchesNothing(): void
    {
        $this->seed();

        $this->assertSame(0, Article::locate('"* ( & | !')->count());
    }

    public function testQuerySyntaxInTheTermIsHarmless(): void
    {
        $this->seed();

        foreach (["doppar' OR 1=1 --", 'doppar" AND', 'doppar*', '+doppar -framework', '(doppar', 'title:doppar', 'doppar & !guide', '~doppar <-> @'] as $term) {
            $this->assertGreaterThanOrEqual(0, Article::locate($term)->count(), $term);
        }

        $this->assertSame(2, Article::locate('(doppar)')->count());
    }

    public function testLimitAndPagination(): void
    {
        $this->seed();

        $this->assertCount(2, Article::locate('framework')->limit(2)->get());

        $page = Article::locate('framework')->orderBy('views')->paginate(2);
        $this->assertSame([3, 2, 1, 1, 2], [$page['total'], $page['last_page'], $page['current_page'], $page['from'], $page['to']]);
        $this->assertSame('http://localhost/search?page=2', $page['next_page_url']);

        $this->visitPage(2);
        $page = Article::locate('framework')->orderBy('views')->paginate(2);
        $this->assertSame(['Cooking rice'], $this->titles($page['data']));
        $this->assertNull($page['next_page_url']);

        $this->visitPage(9);
        $page = Article::locate('framework')->paginate(2);
        $this->assertSame([[], 3], [$page['data'], $page['total']]);
    }

    public function testDeletedRecordsLeaveTheResults(): void
    {
        $this->seed();
        $article = Article::find(1);

        $article->delete();
        $this->ready();
        $this->assertSame(['Cooking rice'], $this->titles(Article::locate('doppar')->get()));

        $article->restore();
        $this->ready();
        $this->assertSame(2, Article::locate('doppar')->count());

        $article->update(['title' => 'Renamed entirely', 'body' => 'x']);
        $this->ready();
        $this->assertSame(1, Article::locate('doppar')->count());
        $this->assertSame('Renamed entirely', Article::locate('renamed')->first()->title);
    }
}
