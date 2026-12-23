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

class TypesenseDriver extends HttpDriver
{
    /**
     * The largest page that Typesense returns.
     */
    protected const PAGE = 250;

    /**
     * Create the index if it is missing and apply its settings.
     *
     * @param SearchIndex $index
     * @return void
     * @throws CompassException
     */
    public function prepare(SearchIndex $index): void
    {
        $fields = array_map($this->schema(...), array_values($index->fields));
        $response = $this->call('GET', $this->path($index), null, [404]);

        if ($response->status === 404) {
            $this->call('POST', '/collections', [
                'name' => $index->name,
                'fields' => $fields,
            ] + (array) ($this->config['settings'] ?? []), [409]);
        } else {
            $this->change($index, $fields, $response->json()['fields'] ?? []);
        }

        $this->known[$index->name] = true;
    }

    /**
     * Add or replace documents, keyed by model key.
     *
     * @param SearchIndex $index
     * @param array<int|string, array<string, mixed>> $documents
     * @return void
     * @throws DriverException
     */
    public function update(SearchIndex $index, array $documents): void
    {
        $this->ensure($index);

        foreach ($this->batches($documents) as $batch) {
            $lines = [];

            foreach ($batch as $key => $document) {
                $lines[] = $this->encode(['id' => (string) $key] + $document);
            }

            $response = $this->call('POST', $this->path($index) . '/documents/import?action=upsert', implode("\n", $lines));

            foreach (explode("\n", trim($response->body)) as $line) {
                $result = json_decode($line, true);

                if (is_array($result) && ($result['success'] ?? null) === false) {
                    throw new DriverException(
                        'Typesense rejected a document: ' . ($result['error'] ?? 'unknown error'),
                        (int) ($result['code'] ?? 400)
                    );
                }
            }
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
        foreach (array_chunk($keys, 100) as $chunk) {
            $filter = 'id:=[' . implode(',', array_map($this->literal(...), $chunk)) . ']';

            $this->call('DELETE', $this->path($index) . '/documents?filter_by=' . rawurlencode($filter), null, [404]);
        }
    }

    /**
     * Remove every document of the index.
     *
     * @param SearchIndex $index
     * @return void
     */
    public function flush(SearchIndex $index): void
    {
        $this->call('DELETE', $this->path($index), null, [404]);
        unset($this->known[$index->name]);
        $this->prepare($index);
    }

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
        foreach ($request->filters as $filter) {
            if ($filter->operator === Filter::IN && $filter->value === []) {
                return new SearchResult();
            }
        }

        $keys = [];
        $offset = $request->offset;
        $end = $request->offset + $request->limit;

        do {
            $body = $this->page($index, $request, $offset, min(self::PAGE, $end - $offset));
            $hits = $body['hits'] ?? [];

            foreach ($hits as $hit) {
                $keys[] = (string) $hit['document']['id'];
            }

            $offset += self::PAGE;
        } while (count($hits) === self::PAGE && $offset < $end);

        return new SearchResult($keys, (int) ($body['found'] ?? 0), $body);
    }

    /**
     * Fetch one page of hits.
     *
     * @param SearchIndex $index
     * @param SearchRequest $request
     * @param int $offset
     * @param int $limit
     * @return array<mixed>
     * @throws DriverException
     */
    protected function page(SearchIndex $index, SearchRequest $request, int $offset, int $limit): array
    {
        $searchable = $index->searchable();

        $search = [
            'collection' => $index->name,
            'q' => $request->term === '' ? '*' : $request->term,
            'query_by' => implode(',', array_column($searchable, 'name')),
            'query_by_weights' => implode(',', array_map(
                static fn(Field $field): int => min($field->weight, 127),
                $searchable
            )),
            'include_fields' => 'id',
            'drop_tokens_threshold' => 0,
            // Typesense tries only 4 words per prefix by default, which hides matches.
            'max_candidates' => 1000,
            'offset' => $offset,
            'limit' => $limit,
        ];

        $filters = array_filter(array_map($this->filter(...), $request->filters));

        if ($filters !== []) {
            $search['filter_by'] = implode(' && ', $filters);
        }

        if ($request->sorts !== []) {
            $search['sort_by'] = implode(',', array_map(
                static fn(string $field, string $direction): string => "{$field}:{$direction}",
                array_keys($request->sorts),
                $request->sorts
            ));
        }

        $response = $this->call('POST', '/multi_search', ['searches' => [array_replace($search, $request->options)]]);
        $body = $response->json()['results'][0] ?? [];

        if (($body['code'] ?? null) === 404 && !$this->exists($index)) {
            throw $this->missing($index);
        }

        if (isset($body['error'])) {
            throw new DriverException('Typesense answered ' . ($body['code'] ?? 400) . ": {$body['error']}", (int) ($body['code'] ?? 400));
        }

        return $body;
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

        if ($value === []) {
            return null;
        }

        $value = is_array($value)
            ? '[' . implode(',', array_map($this->literal(...), $value)) . ']'
            : $this->literal($value);

        $operator = match ($filter->operator) {
            '=', Filter::IN => '=',
            '!=', Filter::NOT_IN => '!=',
            default => $filter->operator,
        };

        return "{$filter->field->name}:{$operator}{$value}";
    }

    /**
     * Quote a filter value.
     *
     * @param mixed $value
     * @return string
     * @throws CompassException
     */
    protected function literal(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) json_encode($value);
        }

        $value = (string) $value;

        if (str_contains($value, '`')) {
            throw new CompassException('Typesense cannot filter on a value that contains a backtick.');
        }

        return "`{$value}`";
    }

    /**
     * Describe a field for the collection schema.
     *
     * @param Field $field
     * @return array<string, mixed>
     */
    protected function schema(Field $field): array
    {
        return [
            'name' => $field->name,
            'type' => match ($field->type) {
                FieldType::Integer, FieldType::DateTime => 'int64',
                FieldType::Float => 'float',
                FieldType::Boolean => 'bool',
                FieldType::Strings => 'string[]',
                FieldType::String => 'string',
            },
            'optional' => true,
            'facet' => $field->filterable,
            'sort' => $field->sortable,
        ];
    }

    /**
     * Bring the fields of an existing collection up to date.
     *
     * @param SearchIndex $index
     * @param list<array<string, mixed>> $wanted
     * @param array<mixed> $existing
     * @return void
     */
    protected function change(SearchIndex $index, array $wanted, array $existing): void
    {
        $current = array_column($existing, null, 'name');
        $changes = [];

        foreach ($wanted as $field) {
            $found = $current[$field['name']] ?? null;

            if ($found !== null) {
                if (array_intersect_key($found, $field) == $field) {
                    continue;
                }

                $changes[] = ['name' => $field['name'], 'drop' => true];
            }

            $changes[] = $field;
        }

        foreach (array_diff(array_keys($current), array_column($wanted, 'name')) as $name) {
            $changes[] = ['name' => $name, 'drop' => true];
        }

        if ($changes !== []) {
            $this->call('PATCH', $this->path($index), ['fields' => $changes]);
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
     * Get the path of a collection.
     *
     * @param SearchIndex $index
     * @return string
     */
    protected function path(SearchIndex $index): string
    {
        return '/collections/' . rawurlencode($index->name);
    }

    /**
     * Get the headers that authenticate a request.
     *
     * @return array<string, string>
     */
    protected function headers(): array
    {
        return ['X-TYPESENSE-API-KEY' => $this->setting('key')];
    }

    /**
     * Get the name of the search engine for error messages.
     *
     * @return string
     */
    protected function engine(): string
    {
        return 'Typesense';
    }
}
