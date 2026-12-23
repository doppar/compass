<?php

namespace Doppar\Compass\Tests\Feature;

use Doppar\Compass\Console\FlushCommand;
use Doppar\Compass\Console\ImportCommand;
use Doppar\Compass\Console\IndexCommand;
use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\Support\Models\Note;
use Doppar\Compass\Tests\TestCase;
use Phaseolies\Config\Config;
use Symfony\Component\Console\Tester\CommandTester;

class CommandsTest extends TestCase
{
    public function testImportFlushAndFreshImport(): void
    {
        Article::saveMany([['title' => 'One'], ['title' => 'Two'], ['title' => 'Three']]);
        Note::query()->insert(['text' => 'note']);

        $import = new CommandTester(new ImportCommand());
        $this->assertSame(0, $import->execute(['model' => [Article::class, str_replace('\\', '/', Note::class)], '--chunk' => '2']));
        $this->assertStringContainsString('3 record(s)', $import->getDisplay());
        $this->assertStringContainsString('1 record(s)', $import->getDisplay());
        $this->assertSame(1, Article::locate('two')->count());

        (new CommandTester(new FlushCommand()))->execute(['model' => [Article::class]]);
        $this->assertSame(0, Article::locate('')->count());
        $this->assertSame(1, Note::locate('')->count());

        $this->compass->driver()->update(\Doppar\Compass\Indexing\SearchIndex::for(Article::class), [99 => ['title' => 'stale']]);
        $import->execute(['model' => [Article::class], '--fresh' => true]);
        $this->assertSame(3, Article::locate('')->count());
    }

    public function testTheDatabaseDriverNeedsNoImport(): void
    {
        Config::set('compass.driver', 'database');

        $import = new CommandTester(new ImportCommand());
        $import->execute(['model' => [Article::class]]);
        $this->assertStringContainsString('does not need an import', $import->getDisplay());

        $index = new CommandTester(new IndexCommand());
        $this->assertSame(0, $index->execute(['model' => [Article::class]]));
    }

    public function testBadInputIsRejected(): void
    {
        $import = new CommandTester(new ImportCommand());
        $this->assertSame(1, $import->execute(['model' => [Article::class], '--chunk' => 'x']));

        $this->expectExceptionMessage('[Nope] is not a model class');
        $import->execute(['model' => ['Nope']]);
    }
}
