<?php

namespace Doppar\Compass;

use Doppar\Compass\Contracts\SearchDriver;
use Doppar\Compass\Drivers\AlgoliaDriver;
use Doppar\Compass\Drivers\DatabaseDriver;
use Doppar\Compass\Drivers\ElasticsearchDriver;
use Doppar\Compass\Drivers\MeilisearchDriver;
use Doppar\Compass\Drivers\MemoryDriver;
use Doppar\Compass\Drivers\NullDriver;
use Doppar\Compass\Drivers\TntDriver;
use Doppar\Compass\Drivers\TypesenseDriver;
use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Exceptions\DriverException;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Indexing\Synchronizer;
use Doppar\Compass\Jobs\SyncRecords;
use Doppar\Compass\Search\Locator;
use Doppar\Compass\Signals\RecordChanged;
use Doppar\Queue\Job;
use Phaseolies\Database\Entity\Builder;
use Phaseolies\Database\Entity\Model;
use Phaseolies\Signals\Contracts\SignalBusInterface;

class CompassManager
{
    /**
     * @var array<string, SearchDriver>
     */
    protected array $drivers = [];

    /**
     * @var array<string, callable(array<string, mixed>): SearchDriver>
     */
    protected array $creators = [];

    /**
     * @var int
     */
    protected int $paused = 0;

    /**
     * @param SignalBusInterface|null $signals
     */
    public function __construct(protected ?SignalBusInterface $signals = null)
    {
        $this->signals?->on(RecordChanged::class, $this->handle(...));
    }

    /**
     * Get a search driver.
     *
     * @param string|null $name
     * @return SearchDriver
     * @throws CompassException
     */
    public function driver(?string $name = null): SearchDriver
    {
        $name ??= $this->defaultDriver();

        return $this->drivers[$name] ??= $this->createDriver($name);
    }

    /**
     * Get the name of the default driver.
     *
     * @return string
     */
    public function defaultDriver(): string
    {
        return (string) config('compass.driver', 'database');
    }

    /**
     * Register a custom driver.
     *
     * @param string $name
     * @param callable(array<string, mixed>): SearchDriver $creator
     * @return static
     */
    public function extend(string $name, callable $creator): static
    {
        $this->creators[$name] = $creator;

        unset($this->drivers[$name]);

        return $this;
    }

    /**
     * Start a full-text search on a model.
     *
     * @param Model|class-string<Model> $model
     * @param string $term
     * @return Locator
     */
    public function locate(Model|string $model, string $term = ''): Locator
    {
        return new Locator($this, SearchIndex::for($model), $term);
    }

    /**
     * Send records to the index now, creating the index first.
     *
     * @param Builder|class-string<Model> $source
     * @param int $chunk
     * @param callable(int): void|null $progress
     * @return int
     */
    public function import(Builder|string $source, int $chunk = 500, ?callable $progress = null): int
    {
        $query = is_string($source) ? SearchIndex::for($source)->model->newQuery() : $source;

        return $this->synchronizer()->import($query, $chunk, $progress);
    }

    /**
     * Refresh the index for given models, such as rows changed by a bulk query.
     *
     * @param Model|iterable<Model> $models
     * @return void
     */
    public function sync(Model|iterable $models): void
    {
        $groups = [];

        foreach ($models instanceof Model ? [$models] : $models as $model) {
            $groups[$model::class . '|' . $model->getConnectionName()][] = $model;
        }

        foreach ($groups as $group) {
            $this->emit($group[0], array_map(static fn(Model $model): string => (string) $model->getKey(), $group));
        }
    }

    /**
     * Refresh the index for given keys of a model.
     *
     * @param class-string<Model> $model
     * @param array<int|string> $keys
     * @return void
     */
    public function syncKeys(string $model, array $keys): void
    {
        $this->emit(SearchIndex::for($model)->model, array_values(array_map('strval', $keys)));
    }

    /**
     * Remove every record of a model from the index.
     *
     * @param class-string<Model> $model
     * @return void
     */
    public function flush(string $model): void
    {
        $index = SearchIndex::for($model);

        $this->driver()->flush($index);
        $this->driver()->settle($index);
    }

    /**
     * Create a model's index and apply its settings.
     *
     * @param class-string<Model> $model
     * @return void
     */
    public function prepare(string $model): void
    {
        $index = SearchIndex::for($model);

        $this->driver()->prepare($index);
        $this->driver()->settle($index);
    }

    /**
     * Run a callback without updating any index.
     *
     * @param callable $callback
     * @return mixed
     */
    public function withoutSyncing(callable $callback): mixed
    {
        $this->paused++;

        try {
            return $callback();
        } finally {
            $this->paused--;
        }
    }

    /**
     * Record that a model was written.
     *
     * @param Model $model
     * @return void
     */
    public function touch(Model $model): void
    {
        $keys = [
            $model->getKey(),
            $model->getOriginalAttributes()[$model->getKeyName()] ?? null,
        ];

        $keys = array_filter($keys, static fn(mixed $key): bool => $key !== null);

        try {
            $this->emit($model, array_values(array_unique(array_map('strval', $keys))));
        } catch (DriverException $failure) {
            // The record is already saved, so the request must not fail with it.
            $this->report($model, $keys, $failure);
        }
    }

    /**
     * Get the synchronizer of the default driver.
     *
     * @return Synchronizer
     */
    public function synchronizer(): Synchronizer
    {
        return new Synchronizer($this->driver());
    }

    /**
     * Update the index for a change that is final.
     *
     * @param RecordChanged $change
     * @return void
     */
    public function handle(RecordChanged $change): void
    {
        if (!config('compass.queue.enabled', false)) {
            $this->synchronizer()->sync($change->model, $change->connection, $change->keys);

            return;
        }

        if (!class_exists(Job::class)) {
            throw new CompassException('Queued indexing needs the doppar/queue package.');
        }

        foreach (array_chunk($change->keys, Synchronizer::CHUNK) as $keys) {
            $job = new SyncRecords($change->model, $change->connection, $keys);
            $job->onQueue((string) config('compass.queue.name', 'default'));

            if ($connection = config('compass.queue.connection')) {
                $job->onConnection((string) $connection);
            }

            try {
                $job->forceQueue();
            } catch (\Throwable $failure) {
                throw new DriverException("Could not queue the index update: {$failure->getMessage()}", 0, $failure);
            }
        }
    }

    /**
     * Log an index update that failed after its record was saved.
     *
     * @param Model $model
     * @param array<int|string> $keys
     * @param DriverException $failure
     * @return void
     */
    protected function report(Model $model, array $keys, DriverException $failure): void
    {
        $message = sprintf(
            'Compass could not update the search index for [%s] %s: %s',
            $model::class,
            implode(', ', array_unique($keys)),
            $failure->getMessage(),
        );

        try {
            app('log')->error($message, ['exception' => $failure]);
        } catch (\Throwable) {
            error_log($message);
        }
    }

    /**
     * Announce changed keys once the surrounding transaction commits.
     *
     * @param Model $model
     * @param list<string> $keys
     * @return void
     */
    protected function emit(Model $model, array $keys): void
    {
        if ($this->paused > 0 || $keys === [] || !$this->driver()->needsSync()) {
            return;
        }

        $change = new RecordChanged($model::class, $model->getConnectionName(), $keys);

        if ($this->signals === null) {
            $this->handle($change);

            return;
        }

        $this->signals->emitOnSettle($change, $change->connection);
    }

    /**
     * Create a driver from its configuration.
     *
     * @param string $name
     * @return SearchDriver
     * @throws CompassException
     */
    protected function createDriver(string $name): SearchDriver
    {
        /** @var array<string, mixed> $config */
        $config = config("compass.drivers.{$name}", []) ?? [];

        if (isset($this->creators[$name])) {
            return ($this->creators[$name])($config);
        }

        return match ($name) {
            'database' => new DatabaseDriver($config),
            'meilisearch' => new MeilisearchDriver($config),
            'typesense' => new TypesenseDriver($config),
            'elasticsearch' => new ElasticsearchDriver($config),
            'algolia' => new AlgoliaDriver($config),
            'tnt' => new TntDriver($config),
            'memory' => new MemoryDriver(),
            'null' => new NullDriver(),
            default => throw new CompassException("Unknown search driver [{$name}]."),
        };
    }
}
