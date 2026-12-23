<?php

namespace Doppar\Compass\Drivers;

use Doppar\Compass\Contracts\SearchDriver;
use Doppar\Compass\Drivers\Database\TextEngine;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Search\SearchRequest;
use Doppar\Compass\Search\SearchResult;

/**
 * Searches the model's own table with the database's full-text index.
 */
class DatabaseDriver implements SearchDriver
{
    /**
     * @var \WeakMap<\PDO, TextEngine>
     */
    protected \WeakMap $engines;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(protected array $config = [])
    {
        $this->engines = new \WeakMap();
    }

    /**
     * Determine if records must be sent to the driver when they change.
     *
     * @return bool
     */
    public function needsSync(): bool
    {
        return false;
    }

    /**
     * Create the index if it is missing and apply its settings.
     *
     * @param SearchIndex $index
     * @return void
     */
    public function prepare(SearchIndex $index): void
    {
        $this->engine($index)->prepare($index);
    }

    /**
     * Add or replace documents, keyed by model key.
     *
     * @param SearchIndex $index
     * @param array<int|string, array<string, mixed>> $documents
     * @return void
     */
    public function update(SearchIndex $index, array $documents): void {}

    /**
     * Remove documents by model key.
     *
     * @param SearchIndex $index
     * @param list<string> $keys
     * @return void
     */
    public function delete(SearchIndex $index, array $keys): void {}

    /**
     * Remove every document of the index.
     *
     * @param SearchIndex $index
     * @return void
     */
    public function flush(SearchIndex $index): void {}

    /**
     * Wait until earlier writes are searchable, and fail if any was rejected.
     *
     * @param SearchIndex $index
     * @return void
     */
    public function settle(SearchIndex $index): void {}

    /**
     * Find the keys of the matching records, best match first.
     *
     * @param SearchIndex $index
     * @param SearchRequest $request
     * @return SearchResult
     */
    public function search(SearchIndex $index, SearchRequest $request): SearchResult
    {
        $engine = $this->engine($index);
        $model = $index->model;
        $query = $model->newQuery();

        if ($request->term !== '' && !$engine->match($query, $index, $request->term)) {
            return new SearchResult();
        }

        foreach ($request->filters as $filter) {
            $engine->filter($query, $index, $filter);
        }

        if ($request->constraint !== null) {
            ($request->constraint)($query);
        }

        $total = (clone $query)->count();

        if ($total <= $request->offset) {
            return new SearchResult([], $total);
        }

        foreach ($request->sorts as $field => $direction) {
            $query->orderByRaw($engine->column($index, $field) . ' ' . strtoupper($direction));
        }

        if ($request->sorts === [] && $request->term !== '') {
            $engine->rank($query, $index, $request->term);
        }

        $key = $model->getKeyName();
        $rows = $query
            ->withoutEagerLoad()
            ->select($model->getTable() . '.' . $key)
            ->orderByRaw($engine->column($index, $key) . ' ASC')
            ->limit($request->limit)
            ->offset($request->offset)
            ->get();

        $keys = [];

        foreach ($rows as $row) {
            $keys[] = (string) $row->getKey();
        }

        return new SearchResult($keys, $total, ['keys' => $keys, 'total' => $total]);
    }

    /**
     * Get the text engine for the model's connection.
     *
     * @param SearchIndex $index
     * @return TextEngine
     */
    protected function engine(SearchIndex $index): TextEngine
    {
        $pdo = $index->model->getConnection();

        return $this->engines[$pdo] ??= TextEngine::for($pdo, $this->config);
    }
}
