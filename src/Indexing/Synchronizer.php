<?php

namespace Doppar\Compass\Indexing;

use Doppar\Compass\Contracts\SearchDriver;
use Phaseolies\Database\Entity\Builder;
use Phaseolies\Database\Entity\Model;

class Synchronizer
{
    /**
     * @param SearchDriver $driver
     */
    public function __construct(protected SearchDriver $driver) {}

    /**
     * Make the index match the database for the given keys.
     *
     * Records are read again rather than taken from the caller, so the index
     * also gets column defaults and never keeps a row that no longer exists.
     *
     * @param class-string<Model> $class
     * @param string|null $connection
     * @param list<string> $keys
     * @return void
     */
    public function sync(string $class, ?string $connection, array $keys): void
    {
        $model = self::model($class, $connection);

        foreach (array_chunk(array_values(array_unique($keys)), 500) as $chunk) {
            $query = $model->newQuery()->whereIn($model->getKeyName(), $chunk);

            /** @var Builder $query */
            $query = $model->searchIndexQuery($query);

            $this->push(SearchIndex::for($model), $query->get(), $chunk);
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
    public function import(Builder $query, int $chunk = 500, ?callable $progress = null): int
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
            $imported += $this->push($index, $models);

            if ($progress !== null) {
                $progress($imported);
            }
        });

        $this->driver->settle($index);

        return $imported;
    }

    /**
     * Index the searchable models and remove every other expected key.
     *
     * @param SearchIndex $index
     * @param iterable<Model> $models
     * @param list<string> $expected
     * @return int
     */
    protected function push(SearchIndex $index, iterable $models, array $expected = []): int
    {
        $documents = [];
        $removed = array_fill_keys($expected, true);

        foreach ($models as $model) {
            $key = (string) $model->getKey();

            if ($model->shouldBeSearchable()) {
                $documents[$key] = $index->document($model);
                unset($removed[$key]);
            } else {
                $removed[$key] = true;
            }
        }

        if ($documents !== []) {
            $this->driver->update($index, $documents);
        }

        if ($removed !== []) {
            $this->driver->delete($index, array_map('strval', array_keys($removed)));
        }

        return count($documents);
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
