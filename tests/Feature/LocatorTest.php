<?php

namespace Doppar\Compass\Tests\Feature;

use Doppar\Compass\Drivers\MemoryDriver;
use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class LocatorTest extends TestCase
{
    #[DataProvider('mistakes')]
    public function testMistakesAreExplained(\Closure $call, string $message): void
    {
        $this->expectException(CompassException::class);
        $this->expectExceptionMessage($message);

        $call();
    }

    public static function mistakes(): array
    {
        return [
            [fn() => Article::locate('a')->where('nope', 1), 'is not an #[Indexed] field'],
            [fn() => Article::locate('a')->where('title', 'x'), 'is not filterable'],
            [fn() => Article::locate('a')->where('views', 'LIKE', 1), 'supports only these operators'],
            [fn() => Article::locate('a')->where('views', null), 'not null'],
            [fn() => Article::locate('a')->orderBy('title'), 'is not sortable'],
            [fn() => Article::locate('a')->orderBy('views', 'sideways'), 'sort direction'],
            [fn() => Article::locate('a')->limit(0), '1 or more'],
            [fn() => Article::locate('a')->using('ghost')->get(), 'Unknown search driver'],
        ];
    }

    public function testKeysRawAndFirst(): void
    {
        $article = Article::create(['title' => 'Only one']);

        $this->assertSame([(string) $article->id], Article::locate('only')->keys());
        $this->assertArrayHasKey('scores', Article::locate('only')->raw());
        $this->assertSame('Only one', Article::locate('only')->first()->title);
        $this->assertNull(Article::locate('missing')->first());
    }

    public function testTheLoadingQueryCanBeAdjusted(): void
    {
        Article::create(['title' => 'Same word', 'views' => 1]);
        Article::create(['title' => 'Same word', 'views' => 2]);

        $results = Article::locate('same')->query(fn($query) => $query->where('views', 2))->get();

        $this->assertCount(1, $results);
    }

    public function testRowsMissingFromTheDatabaseAreDropped(): void
    {
        $article = Article::create(['title' => 'Stale']);
        Article::query()->purge($article->id);

        $this->assertCount(0, Article::locate('stale')->get());
    }

    public function testTheNullDriverFindsNothing(): void
    {
        Article::create(['title' => 'Here']);

        $this->assertSame(0, Article::locate('here')->using('null')->count());
        $this->assertSame(1, Article::locate('here')->count());
    }

    public function testACustomDriverCanBeRegistered(): void
    {
        $this->compass->extend('mine', fn(array $config) => new MemoryDriver());

        $this->assertInstanceOf(MemoryDriver::class, $this->compass->driver('mine'));
        $this->assertSame(0, Article::locate('x')->using('mine')->count());
    }
}
