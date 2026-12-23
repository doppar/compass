<?php

namespace Doppar\Compass\Drivers;

use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Exceptions\DriverException;
use Doppar\Compass\Indexing\Field;
use Doppar\Compass\Indexing\FieldType;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Search\Filter;
use Doppar\Compass\Search\SearchRequest;
use Doppar\Compass\Search\SearchResult;

class AlgoliaDriver extends HttpDriver
{
    /**
     * Tasks that Algolia accepted but has not published, with their index.
     *
     * @var array<string, array<int|string, string>>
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
        $replicas = [];

        foreach ($index->sortable() as $field) {
            foreach (['asc', 'desc'] as $direction) {
                $replicas[$this->replica($index, $field->name, $direction)] = "{$direction}({$field->name})";
            }
        }

        $settings = [
            'searchableAttributes' => array_map(
                static fn(Field $field): string => "unordered({$field->name})",
                $index->searchable()
            ),
            'attributesForFaceting' => $this->facets($index),
            'paginationLimitedTo' => $this->window(),
        ];

        $this->enqueue($index, 'PUT', $index->name, '/settings?forwardToReplicas=true', array_replace(
            $settings,
            (array) ($this->config['settings'] ?? []),
            ['replicas' => array_keys($replicas)],
        ));

        foreach ($replicas as $name => $rule) {
            $this->enqueue($index, 'PUT', $name, '/settings', [
                'ranking' => [$rule, 'typo', 'geo', 'words', 'filters', 'proximity', 'attribute', 'exact', 'custom'],
            ]);
        }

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
            $requests = [];

            foreach ($batch as $key => $document) {
                $requests[] = ['action' => 'updateObject', 'body' => ['objectID' => (string) $key] + $document];
            }

            $this->enqueue($index, 'POST', $index->name, '/batch', ['requests' => $requests]);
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
        $this->enqueue($index, 'POST', $index->name, '/batch', ['requests' => array_map(
            static fn(string $key): array => ['action' => 'deleteObject', 'body' => ['objectID' => $key]],
            $keys
        )]);
    }

    /**
     * Remove every document of the index.
     *
     * @param SearchIndex $index
     * @return void
     */
    public function flush(SearchIndex $index): void
    {
        $this->enqueue($index, 'POST', $index->name, '/clear');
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

        foreach ($tasks as $task => $name) {
            $pause = 100_000;

            while (($this->call('GET', $this->path($name) . "/task/{$task}")->json()['status'] ?? null) !== 'published') {
                if (microtime(true) > $deadline) {
                    throw new DriverException("Algolia did not publish task {$task} in time.");
                }

                usleep($pause);
                $pause = min($pause * 2, 2_000_000);
            }
        }
    }

    /**
     * Find the keys of the matching records, best match first.
     *
     * @param SearchIndex $index
     * @param SearchRequest $request
     * @return SearchResult
     * @throws CompassException
     */
    public function search(SearchIndex $index, SearchRequest $request): SearchResult
    {
        if (count($request->sorts) > 1) {
            throw new CompassException('Algolia can order results by one field only.');
        }

        $name = $index->name;

        foreach ($request->sorts as $field => $direction) {
            $name = $this->replica($index, $field, $direction);
        }

        $window = $this->window();
        $offset = min($request->offset, $window);

        // Algolia repeats its answer to an identical query for about two minutes,
        // even after the index changed. An unused field name makes each one unique.
        $payload = [
            'query' => $request->term,
            'offset' => $offset,
            'length' => min($request->limit, 1000, $window - $offset),
            'attributesToRetrieve' => ['objectID', 'compass_' . bin2hex(random_bytes(6))],
            'attributesToHighlight' => [],
            'attributesToSnippet' => [],
        ];

        $filters = [];

        foreach ($request->filters as $filter) {
            if ($filter->operator === Filter::IN && $filter->value === []) {
                return new SearchResult();
            }

            $filters[] = $this->filter($filter);
        }

        if ($filters = array_filter($filters)) {
            $payload['filters'] = implode(' AND ', $filters);
        }

        $response = $this->call('POST', $this->path($name) . '/query', array_replace($payload, $request->options), [404]);

        if ($response->status === 404) {
            throw $this->missing($index);
        }

        $body = $response->json();

        return new SearchResult(
            array_map('strval', array_column($body['hits'] ?? [], 'objectID')),
            (int) ($body['nbHits'] ?? 0),
            $body,
            $window
        );
    }

    /**
     * Build a filter expression.
     *
     * @param Filter $filter
     * @return string|null
     */
    protected function filter(Filter $filter): ?string
    {
        $value = $filter->normalized();

        if (is_array($value)) {
            $negative = $filter->operator === Filter::NOT_IN;
            $parts = array_map(fn(mixed $item): string => $this->equals($filter->field, $item, $negative), $value);

            return match (true) {
                $parts === [] => null,
                $negative => implode(' AND ', $parts),
                default => '(' . implode(' OR ', $parts) . ')',
            };
        }

        if ($filter->operator === '=' || $filter->operator === '!=') {
            return $this->equals($filter->field, $value, $filter->operator === '!=');
        }

        if (!is_int($value) && !is_float($value)) {
            throw new CompassException("Algolia can compare only numbers and dates, and [{$filter->field->name}] holds text.");
        }

        return "{$filter->field->name} {$filter->operator} " . json_encode($value);
    }

    /**
     * Build an equality test.
     *
     * @param Field $field
     * @param mixed $value
     * @param bool $negative
     * @return string
     */
    protected function equals(Field $field, mixed $value, bool $negative): string
    {
        if (is_int($value) || is_float($value)) {
            return "{$field->name} " . ($negative ? '!=' : '=') . ' ' . json_encode($value);
        }

        $literal = is_bool($value)
            ? ($value ? 'true' : 'false')
            : '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $value) . '"';

        return ($negative ? 'NOT ' : '') . "{$field->name}:{$literal}";
    }

    /**
     * Get the facets that text and boolean filters need.
     *
     * @param SearchIndex $index
     * @return list<string>
     */
    protected function facets(SearchIndex $index): array
    {
        $fields = array_filter(
            $index->filterable(),
            static fn(Field $field): bool => $field->type->isText() || $field->type === FieldType::Boolean
        );

        return array_values(array_map(static fn(Field $field): string => "filterOnly({$field->name})", $fields));
    }

    /**
     * Get the number of results that can be paged through.
     *
     * @return int
     */
    protected function window(): int
    {
        return (int) ($this->config['window'] ?? 1000);
    }

    /**
     * Get the name of the replica that sorts by a field.
     *
     * @param SearchIndex $index
     * @param string $field
     * @param string $direction
     * @return string
     */
    protected function replica(SearchIndex $index, string $field, string $direction): string
    {
        return "{$index->name}_{$field}_{$direction}";
    }

    /**
     * Send a write and remember its task.
     *
     * @param SearchIndex $index
     * @param string $method
     * @param string $name
     * @param string $path
     * @param array<mixed>|null $payload
     * @return void
     */
    protected function enqueue(SearchIndex $index, string $method, string $name, string $path, ?array $payload = null): void
    {
        $task = $this->call($method, $this->path($name) . $path, $payload)->json()['taskID'] ?? null;

        if (is_int($task)) {
            $this->tasks[$index->name] = array_slice($this->tasks[$index->name] ?? [], -999, null, true) + [$task => $name];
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
        return $this->call('GET', $this->path($index->name) . '/settings', null, [404])->successful();
    }

    /**
     * Get the path of an index.
     *
     * @param string $name
     * @return string
     */
    protected function path(string $name): string
    {
        return '/1/indexes/' . rawurlencode($name);
    }

    /**
     * Get the base URLs to try in turn until one answers.
     *
     * @param string $method
     * @param string $path
     * @return non-empty-list<string>
     */
    protected function hosts(string $method, string $path): array
    {
        if (!empty($this->config['host'])) {
            return parent::hosts($method, $path);
        }

        $app = $this->setting('id');
        $reads = $method === 'GET' || str_ends_with($path, '/query');

        return [
            'https://' . $app . ($reads ? '-dsn' : '') . '.algolia.net',
            "https://{$app}-1.algolianet.com",
            "https://{$app}-2.algolianet.com",
            "https://{$app}-3.algolianet.com",
        ];
    }

    /**
     * Get the headers that authenticate a request.
     *
     * @return array<string, string>
     */
    protected function headers(): array
    {
        return [
            'X-Algolia-Application-Id' => $this->setting('id'),
            'X-Algolia-API-Key' => $this->setting('key'),
        ];
    }

    /**
     * Get the name of the search engine for error messages.
     *
     * @return string
     */
    protected function engine(): string
    {
        return 'Algolia';
    }
}
