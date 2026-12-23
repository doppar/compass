<?php

namespace Doppar\Compass\Drivers;

use Doppar\Compass\Exceptions\DriverException;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Search\Filter;
use Doppar\Compass\Search\SearchRequest;
use Doppar\Compass\Search\SearchResult;

class MeilisearchDriver extends HttpDriver
{
    /**
     * The document attribute that holds the model key.
     */
    protected const KEY = 'compass_key';

    /**
     * Tasks that Meilisearch accepted but has not confirmed.
     *
     * @var array<string, list<int>>
     */
    protected array $tasks = [];

    /**
     * Create the index if it is missing and apply its settings.
     *
     * @param SearchIndex $index
     * @return void
     */
    public function prepare(SearchIndex $index): void
    {
        if (!$this->exists($index)) {
            $this->enqueue($index, 'POST', '/indexes', ['uid' => $index->name, 'primaryKey' => self::KEY]);
        }

        $this->enqueue($index, 'PATCH', $this->path($index) . '/settings', array_replace([
            'searchableAttributes' => array_column($index->searchable(), 'name'),
            'filterableAttributes' => array_column($index->filterable(), 'name'),
            'sortableAttributes' => array_column($index->sortable(), 'name'),
            'rankingRules' => ['sort', 'words', 'typo', 'proximity', 'attribute', 'exactness'],
            'pagination' => ['maxTotalHits' => 10_000_000],
        ], (array) ($this->config['settings'] ?? [])));

        $this->known[$index->name] = true;
    }

    /**
     * Add or replace documents, keyed by model key.
     *
     * @param SearchIndex $index
     * @param array<int|string, array<string, mixed>> $documents
     * @return void
     */
    public function update(SearchIndex $index, array $documents): void
    {
        $this->ensure($index);

        foreach ($this->batches($documents) as $batch) {
            $rows = [];

            foreach ($batch as $key => $document) {
                $rows[] = [self::KEY => (string) $key] + $document;
            }

            $this->enqueue($index, 'POST', $this->path($index) . '/documents?primaryKey=' . self::KEY, $rows);
        }
    }

    /**
     * Remove documents by model key.
     *
     * @param SearchIndex $index
     * @param list<string> $keys
     * @return void
     */
    public function delete(SearchIndex $index, array $keys): void
    {
        $this->enqueue($index, 'POST', $this->path($index) . '/documents/delete-batch', $keys);
    }

    /**
     * Remove every document of the index.
     *
     * @param SearchIndex $index
     * @return void
     */
    public function flush(SearchIndex $index): void
    {
        $this->enqueue($index, 'DELETE', $this->path($index) . '/documents');
    }

    /**
     * Wait until earlier writes are searchable, and fail if any was rejected.
     *
     * @param SearchIndex $index
     * @return void
     * @throws DriverException
     */
    public function settle(SearchIndex $index): void
    {
        $tasks = $this->tasks[$index->name] ?? [];
        unset($this->tasks[$index->name]);

        $deadline = microtime(true) + (float) ($this->config['wait'] ?? 300);

        foreach ($tasks as $task) {
            $pause = 20_000;

            while (true) {
                $state = $this->call('GET', "/tasks/{$task}")->json();
                $status = $state['status'] ?? 'unknown';

                if (in_array($status, ['succeeded', 'failed', 'canceled'], true)) {
                    break;
                }

                if (microtime(true) > $deadline) {
                    throw new DriverException("Meilisearch did not finish task {$task} in time.");
                }

                usleep($pause);
                $pause = min($pause * 2, 500_000);
            }

            $code = $state['error']['code'] ?? null;

            if ($status !== 'succeeded' && !in_array($code, ['index_not_found', 'index_already_exists'], true)) {
                throw new DriverException(
                    "Meilisearch rejected task {$task}: " . ($state['error']['message'] ?? $status)
                );
            }
        }
    }

    /**
     * Find the keys of the matching records, best match first.
     *
     * @param SearchIndex $index
     * @param SearchRequest $request
     * @return SearchResult
     */
    public function search(SearchIndex $index, SearchRequest $request): SearchResult
    {
        $payload = [
            'q' => $request->term,
            'page' => intdiv($request->offset, $request->limit) + 1,
            'hitsPerPage' => $request->limit,
            'attributesToRetrieve' => [self::KEY],
            'matchingStrategy' => 'all',
        ];

        if ($request->filters !== []) {
            $payload['filter'] = array_map($this->filter(...), $request->filters);
        }

        foreach ($request->sorts as $field => $direction) {
            $payload['sort'][] = "{$field}:{$direction}";
        }

        $response = $this->call(
            'POST',
            $this->path($index) . '/search',
            array_replace($payload, $request->options),
            [404]
        );

        if ($response->status === 404) {
            throw $this->missing($index);
        }

        $body = $response->json();

        return new SearchResult(
            array_map('strval', array_column($body['hits'] ?? [], self::KEY)),
            (int) ($body['totalHits'] ?? $body['estimatedTotalHits'] ?? 0),
            $body
        );
    }

    /**
     * Build a filter expression.
     *
     * @param Filter $filter
     * @return string
     */
    protected function filter(Filter $filter): string
    {
        $field = $filter->field->name;
        $value = $filter->normalized();

        if (is_array($value)) {
            $list = '[' . implode(', ', array_map($this->literal(...), $value)) . ']';

            return $filter->operator === Filter::IN ? "{$field} IN {$list}" : "{$field} NOT IN {$list}";
        }

        return "{$field} {$filter->operator} {$this->literal($value)}";
    }

    /**
     * Quote a filter value.
     *
     * @param mixed $value
     * @return string
     */
    protected function literal(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string) json_encode($value),
            default => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $value) . '"',
        };
    }

    /**
     * Send a write and remember its task.
     *
     * @param SearchIndex $index
     * @param string $method
     * @param string $path
     * @param array<mixed>|null $payload
     * @return void
     */
    protected function enqueue(SearchIndex $index, string $method, string $path, ?array $payload = null): void
    {
        $task = $this->call($method, $path, $payload)->json()['taskUid'] ?? null;

        if (is_int($task)) {
            $this->tasks[$index->name] = [...array_slice($this->tasks[$index->name] ?? [], -999), $task];
        }
    }

    /**
     * Determine if the index exists on the search engine.
     *
     * @param SearchIndex $index
     * @return bool
     */
    protected function exists(SearchIndex $index): bool
    {
        return $this->call('GET', $this->path($index), null, [404])->successful();
    }

    /**
     * Get the path of an index.
     *
     * @param SearchIndex $index
     * @return string
     */
    protected function path(SearchIndex $index): string
    {
        return '/indexes/' . rawurlencode($index->name);
    }

    /**
     * Get the headers that authenticate a request.
     *
     * @return array<string, string>
     */
    protected function headers(): array
    {
        $key = (string) ($this->config['key'] ?? '');

        return $key === '' ? [] : ['Authorization' => "Bearer {$key}"];
    }

    /**
     * Get the name of the search engine for error messages.
     *
     * @return string
     */
    protected function engine(): string
    {
        return 'Meilisearch';
    }
}
