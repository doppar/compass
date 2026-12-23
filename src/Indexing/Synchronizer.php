<?php

namespace Doppar\Compass\Indexing;

use Doppar\Compass\Contracts\SearchDriver;
use Doppar\Compass\Exceptions\DriverException;
use Phaseolies\Database\Entity\Builder;
use Phaseolies\Database\Entity\Model;

class Synchronizer
{
    public const CHUNK = 500;

    protected const ROUNDS = 5;

    /**
     * @param SearchDriver $driver
     * @param list<int|float> $pauses Seconds to wait before an import tries again
     */
    public function __construct(protected SearchDriver $driver, protected array $pauses = [1, 2, 4, 8, 15]) {}

    /**
     * Make the index match the database for the given keys.
     *
     * @param class-string<Model> $class
     * @param string|null $connection
     * @param list<string> $keys
     * @return void
     */
    public function sync(string $class, ?string $connection, array $keys): void
    {
        $model = self::model($class, $connection);
        $index = SearchIndex::for($model);

        foreach (array_chunk(array_values(array_unique($keys)), self::CHUNK) as $chunk) {
            $this->push($index, $this->read($index, $chunk));
        }
    }

    /**
     * Send every record of a query to the index.
     *
     * @param Builder $query
     * @param int $chunk
     * @param callable(int): void|null $progress
     * @return int
     */
    public function import(Builder $query, int $chunk = self::CHUNK, ?callable $progress = null): int
    {
        $model = $query->getModel();
        $index = SearchIndex::for($model);
        $imported = 0;

        $this->driver->prepare($index);

        if (!$this->driver->needsSync()) {
            return 0;
        }

        /** @var Builder $query */
        $query = $model->searchIndexQuery($query);

        $query->chunkById($chunk, function (iterable $models) use ($index, $progress, &$imported): void {
            $state = $this->state($index, $models);

            $imported += $this->patiently(fn(): int => $this->push($index, $state));

            if ($progress !== null) {
                $progress($imported);
            }
        });

        $this->driver->settle($index);

        return $imported;
    }

    /**
     * Send records to the index until it holds what the database holds.
     *
     * @param SearchIndex $index
     * @param array<int|string, array<string, mixed>|null> $state
     * @return int
     */
    protected function push(SearchIndex $index, array $state): int
    {
        $keys = array_map('strval', array_keys($state));

        for ($round = 1; $state !== []; $round++) {
            $documents = array_filter($state, static fn(?array $document): bool => $document !== null);
            $removed = array_map('strval', array_keys(array_diff_key($state, $documents)));

            if ($documents !== []) {
                $this->driver->update($index, $documents);
            }

            if ($removed !== []) {
                $this->driver->delete($index, $removed);
            }

            $current = $this->read($index, $keys);

            if ($current === $state || $round === self::ROUNDS) {
                return count(array_filter($current, static fn(?array $document): bool => $document !== null));
            }

            $state = $current;
        }

        return 0;
    }

    /**
     * Read what the index should hold for the given keys.
     *
     * @param SearchIndex $index
     * @param list<string> $keys
     * @return array<int|string, array<string, mixed>|null>
     */
    protected function read(SearchIndex $index, array $keys): array
    {
        $query = $index->model->newQuery()->whereIn($index->model->getKeyName(), $keys);

        /** @var Builder $query */
        $query = $index->model->searchIndexQuery($query);

        return $this->state($index, $query->get(), $keys);
    }

    /**
     * Map every key to its document, or to null when it does not belong in the index.
     *
     * @param SearchIndex $index
     * @param iterable<Model> $models
     * @param list<string> $keys
     * @return array<int|string, array<string, mixed>|null>
     */
    protected function state(SearchIndex $index, iterable $models, array $keys = []): array
    {
        $state = array_fill_keys($keys, null);

        foreach ($models as $model) {
            $state[(string) $model->getKey()] = $model->shouldBeSearchable() ? $index->document($model) : null;
        }

        ksort($state);

        return $state;
    }

    /**
     * Repeat a step of an import while the search engine is briefly unavailable.
     *
     * @param callable(): int $step
     * @return int
     */
    protected function patiently(callable $step): int
    {
        foreach ($this->pauses as $seconds) {
            try {
                return $step();
            } catch (DriverException $failure) {
                if (!in_array($failure->status, [0, 429, 502, 503, 504], true)) {
                    throw $failure;
                }

                usleep((int) ($seconds * 1_000_000));
            }
        }

        return $step();
    }

    /**
     * Create a model bound to a connection.
     *
     * @param class-string<Model> $class
     * @param string|null $connection
     * @return Model
     */
    public static function model(string $class, ?string $connection): Model
    {
        $model = new $class();

        if ($connection !== null) {
            $model->setConnectionName($connection);
        }

        return $model;
    }
}
