<?php

namespace Doppar\Compass\Tests;

use Doppar\Compass\CompassManager;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Tests\Support\TestContainer;
use Phaseolies\Config\Config;
use Phaseolies\Database\Database;
use Phaseolies\Database\Entity\Hooks\HookHandler;
use Phaseolies\DI\Container;
use Phaseolies\Http\Request;
use Phaseolies\Signals\Contracts\SignalBusInterface;
use Phaseolies\Signals\SignalBus;
use Phaseolies\Support\LoggerService;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected \PDO $pdo;

    protected CompassManager $compass;

    protected function setUp(): void
    {
        $container = new TestContainer();
        Container::setInstance($container);

        $container->bind('request', fn() => new Request());
        $container->singleton('url', fn() => new class {
            public function current(): string
            {
                return 'http://localhost/search';
            }
        });
        $container->singleton('log', LoggerService::class);
        $container->singleton(SignalBusInterface::class, SignalBus::class);
        $container->singleton('db', fn() => new Database());

        $this->pdo = $this->connect();
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->setStatic(Database::class, 'connections', ['default' => $this->pdo]);
        $this->setStatic(Database::class, 'transactions', []);

        Config::set('database.default', 'default');
        Config::set('compass', ['driver' => $this->driverName(), 'prefix' => '', 'drivers' => $this->drivers()]);
        Config::set('compass.queue', ['enabled' => false]);

        $this->compass = new CompassManager($container->get(SignalBusInterface::class));
        $container->singleton(CompassManager::class, fn() => $this->compass);
        $container->singleton('compass', fn() => $this->compass);

        $this->createTables();
    }

    protected function tearDown(): void
    {
        $this->setStatic(Database::class, 'connections', []);
        $this->setStatic(Database::class, 'transactions', []);
    }

    protected function visitPage(int $page): void
    {
        Container::getInstance()->bind('request', fn() => new class($page) {
            public function __construct(public int $page) {}
        });
    }

    protected function connect(): \PDO
    {
        return new \PDO('sqlite::memory:');
    }

    protected function driverName(): string
    {
        return 'memory';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function drivers(): array
    {
        return [];
    }

    protected function createTables(): void
    {
        $id = match ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)) {
            'mysql' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
            'pgsql' => 'BIGSERIAL PRIMARY KEY',
            default => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        };
        $time = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'pgsql' ? 'TIMESTAMP' : 'DATETIME';

        $this->pdo->exec('DROP TABLE IF EXISTS articles');
        $this->pdo->exec('DROP TABLE IF EXISTS notes');
        $this->pdo->exec("CREATE TABLE articles (id {$id}, title VARCHAR(255), body TEXT, status VARCHAR(20) DEFAULT 'draft',
            views INTEGER DEFAULT 0, published_at {$time} NULL, secret VARCHAR(50) NULL, deleted_at {$time} NULL,
            created_at {$time} NULL, updated_at {$time} NULL)");
        $this->pdo->exec("CREATE TABLE notes (id {$id}, text TEXT, hidden INTEGER DEFAULT 0)");
    }

    protected function setStatic(string $class, string $property, mixed $value): void
    {
        (new \ReflectionProperty($class, $property))->setValue(null, $value);
    }

    /**
     * @param iterable<mixed> $models
     * @return list<string>
     */
    protected function titles(iterable $models): array
    {
        $titles = [];

        foreach ($models as $model) {
            $titles[] = $model->title;
        }

        return $titles;
    }
}
