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

class ElasticsearchDriver extends HttpDriver
{
    /**
     * Create the index if it is missing and apply its settings.
     *
     * @param SearchIndex $index
     * @return void
     * @throws CompassException
     */
    public function prepare(SearchIndex $index): void
    {
        $mapping = ['dynamic' => false, 'properties' => array_map($this->property(...), $index->fields)];

        if ($this->exists($index)) {
            $response = $this->call('PUT', $this->path($index) . '/_mapping', $mapping, [400]);

            if (!$response->successful()) {
                throw new CompassException(
                    "The fields of [{$index->name}] changed in a way that Elasticsearch cannot apply to an existing index. "
                        . 'Run "php pool compass:import --fresh". ' . $this->failure($response)->getMessage()
                );
            }
        } else {
            $body = ['mappings' => $mapping];

            if ($settings = (array) ($this->config['settings'] ?? [])) {
                $body['settings'] = $settings;
            }

            $response = $this->call('PUT', $this->path($index), $body, [400]);

            $reason = $response->json()['error']['type'] ?? null;

            if (!$response->successful() && $reason !== 'resource_already_exists_exception') {
                throw $this->failure($response);
            }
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
        $lines = [];

        foreach ($documents as $key => $document) {
            $lines[] = $this->encode(['index' => ['_id' => (string) $key]]);
            $lines[] = $this->encode((object) $document);
        }

        $this->bulk($index, $lines);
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
        $this->bulk($index, array_map(
            fn(string $key): string => $this->encode(['delete' => ['_id' => $key]]),
            $keys
        ));
    }

    /**
     * Remove every document of the index.
     *
     * The index is dropped, so its next version takes the model's current fields.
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
    public function settle(SearchIndex $index): void
    {
        $this->call('POST', $this->path($index) . '/_refresh', null, [404]);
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
        $window = (int) ($this->config['window'] ?? 10000);
        $from = min($request->offset, $window);

        $payload = [
            'from' => $from,
            'size' => min($request->limit, $window - $from),
            '_source' => false,
            'track_total_hits' => true,
            'query' => ['bool' => $this->query($index, $request)],
        ];

        foreach ($request->sorts as $field => $direction) {
            $payload['sort'][] = [$this->exactName($index->fields[$field]) => ['order' => $direction]];
        }

        $response = $this->call(
            'POST',
            $this->path($index) . '/_search',
            array_replace($payload, $request->options),
            [404]
        );

        if ($response->status === 404) {
            throw $this->missing($index);
        }

        $body = $response->json();

        return new SearchResult(
            array_map('strval', array_column($body['hits']['hits'] ?? [], '_id')),
            (int) ($body['hits']['total']['value'] ?? 0),
            $body,
            $window
        );
    }

    /**
     * Build the bool query of a search.
     *
     * Each word is a clause of its own, so the words of a term may be spread
     * over several fields.
     *
     * @param SearchIndex $index
     * @param SearchRequest $request
     * @return array<string, mixed>
     */
    protected function query(SearchIndex $index, SearchRequest $request): array
    {
        $fields = array_map(static fn(Field $field): string => "{$field->name}^{$field->weight}", $index->searchable());
        $words = preg_split('/\s+/u', $request->term, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_values(array_filter($words, static fn(string $word): bool => preg_match('/[\p{L}\p{N}]/u', $word) === 1));
        $last = count($words) - 1;
        $query = [];

        foreach ($words as $position => $word) {
            $match = ['query' => $word, 'fields' => $fields, 'operator' => 'and', 'zero_terms_query' => 'all'];

            if (!empty($this->config['fuzziness'])) {
                $match['fuzziness'] = $this->config['fuzziness'];
            }

            $clause = ['multi_match' => $match];

            if ($position === $last) {
                $clause = ['bool' => ['should' => [
                    $clause,
                    ['multi_match' => ['query' => $word, 'fields' => $fields, 'type' => 'phrase_prefix']],
                ], 'minimum_should_match' => 1]];
            }

            $query['must'][] = $clause;
        }

        foreach ($request->filters as $filter) {
            [$group, $clause] = $this->filter($filter);
            $query[$group][] = $clause;
        }

        return $query === [] ? ['must' => [['match_all' => new \stdClass()]]] : $query;
    }

    /**
     * Build a filter clause and name the bool group it belongs to.
     *
     * @param Filter $filter
     * @return array{string, array<string, mixed>}
     */
    protected function filter(Filter $filter): array
    {
        $name = $this->exactName($filter->field);
        $value = $filter->normalized();

        return match ($filter->operator) {
            '=' => ['filter', ['term' => [$name => $value]]],
            '!=' => ['must_not', ['term' => [$name => $value]]],
            Filter::IN => ['filter', ['terms' => [$name => $value]]],
            Filter::NOT_IN => ['must_not', ['terms' => [$name => $value]]],
            '>' => ['filter', ['range' => [$name => ['gt' => $value]]]],
            '>=' => ['filter', ['range' => [$name => ['gte' => $value]]]],
            '<' => ['filter', ['range' => [$name => ['lt' => $value]]]],
            default => ['filter', ['range' => [$name => ['lte' => $value]]]],
        };
    }

    /**
     * Describe a field for the index mapping.
     *
     * @param Field $field
     * @return array<string, mixed>
     */
    protected function property(Field $field): array
    {
        $keyword = ['type' => 'keyword', 'ignore_above' => 8191];

        if ($field->searchable) {
            $text = ['type' => 'text', 'analyzer' => (string) ($this->config['analyzer'] ?? 'standard')];

            return $field->filterable || $field->sortable ? $text + ['fields' => ['raw' => $keyword]] : $text;
        }

        return match ($field->type) {
            FieldType::Integer => ['type' => 'long'],
            FieldType::Float => ['type' => 'double'],
            FieldType::Boolean => ['type' => 'boolean'],
            FieldType::DateTime => ['type' => 'date', 'format' => 'epoch_second'],
            default => $keyword,
        };
    }

    /**
     * Get the name under which a field holds its exact value.
     *
     * @param Field $field
     * @return string
     */
    protected function exactName(Field $field): string
    {
        return $field->searchable ? "{$field->name}.raw" : $field->name;
    }

    /**
     * Send bulk operations.
     *
     * @param SearchIndex $index
     * @param list<string> $lines
     * @return void
     * @throws DriverException
     */
    protected function bulk(SearchIndex $index, array $lines): void
    {
        if ($lines === []) {
            return;
        }

        $this->ensure($index);

        $result = $this->call('POST', $this->path($index) . '/_bulk', implode("\n", $lines) . "\n")->json();

        if (empty($result['errors'])) {
            return;
        }

        foreach ($result['items'] ?? [] as $item) {
            $operation = is_array($item) ? reset($item) : null;

            if (isset($operation['error'])) {
                throw new DriverException(
                    "Elasticsearch rejected document [{$operation['_id']}]: "
                        . ($operation['error']['reason'] ?? 'unknown error'),
                    (int) ($operation['status'] ?? 0)
                );
            }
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
        return $this->call('GET', $this->path($index) . '/_mapping', null, [404])->successful();
    }

    /**
     * Get the path of an index.
     *
     * @param SearchIndex $index
     * @return string
     */
    protected function path(SearchIndex $index): string
    {
        return '/' . rawurlencode(strtolower($index->name));
    }

    /**
     * Get the headers that authenticate a request.
     *
     * @return array<string, string>
     */
    protected function headers(): array
    {
        $key = (string) ($this->config['key'] ?? '');
        $user = (string) ($this->config['username'] ?? '');

        return match (true) {
            $key !== '' => ['Authorization' => "ApiKey {$key}"],
            $user !== '' => ['Authorization' => 'Basic ' . base64_encode($user . ':' . ($this->config['password'] ?? ''))],
            default => [],
        };
    }

    /**
     * Get the name of the search engine for error messages.
     *
     * @return string
     */
    protected function engine(): string
    {
        return 'Elasticsearch';
    }
}
