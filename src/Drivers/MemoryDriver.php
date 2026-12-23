<?php

namespace Doppar\Compass\Drivers;

use Doppar\Compass\Contracts\SearchDriver;
use Doppar\Compass\Indexing\Field;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Search\Filter;
use Doppar\Compass\Search\SearchRequest;
use Doppar\Compass\Search\SearchResult;
use Doppar\Compass\Search\Terms;

class MemoryDriver implements SearchDriver
{
    /**
     * @var array<string, array<int|string, array<string, mixed>>>
     */
    protected array $documents = [];

    /**
     * Determine if records must be sent to the driver when they change.
     *
     * @return bool
     */
    public function needsSync(): bool
    {
        return true;
    }

    /**
     * Create the index if it is missing and apply its settings.
     *
     * @param SearchIndex $index
     * @return void
     */
    public function prepare(SearchIndex $index): void
    {
        $this->documents[$index->name] ??= [];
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
        $this->documents[$index->name] = $documents + ($this->documents[$index->name] ?? []);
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
        foreach ($keys as $key) {
            unset($this->documents[$index->name][$key]);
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
        $this->documents[$index->name] = [];
    }

    /**
     * Wait until earlier writes are searchable, and fail if any was rejected.
     *
     * @param SearchIndex $index
     * @return void
     */
    public function settle(SearchIndex $index): void {}

    /**
     * Get the stored documents of an index.
     *
     * @param string $name
     * @return array<int|string, array<string, mixed>>
     */
    public function documents(string $name): array
    {
        return $this->documents[$name] ?? [];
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
        $words = Terms::words($request->term);
        $documents = $this->documents[$index->name] ?? [];
        $scores = [];

        foreach ($documents as $key => $document) {
            if (!$this->passes($document, $request->filters)) {
                continue;
            }

            $score = $this->score($document, $index->searchable(), $words);

            if ($score !== null) {
                $scores[$key] = $score;
            }
        }

        $keys = array_keys($scores);

        usort($keys, function (int|string $a, int|string $b) use ($scores, $documents, $request): int {
            foreach ($request->sorts as $field => $direction) {
                $order = ($documents[$a][$field] ?? null) <=> ($documents[$b][$field] ?? null);

                if ($order !== 0) {
                    return $direction === 'desc' ? -$order : $order;
                }
            }

            return [$scores[$b], $a] <=> [$scores[$a], $b];
        });

        return new SearchResult(
            array_map('strval', array_slice($keys, $request->offset, $request->limit)),
            count($keys),
            ['scores' => $scores],
        );
    }

    /**
     * Score a document, or return null when a word is missing.
     *
     * The last word also matches the start of a longer word.
     *
     * @param array<string, mixed> $document
     * @param list<Field> $fields
     * @param list<string> $words
     * @return int|null
     */
    protected function score(array $document, array $fields, array $words): ?int
    {
        $score = 0;
        $last = count($words) - 1;

        foreach ($words as $position => $word) {
            $hits = 0;

            foreach ($fields as $field) {
                $text = $document[$field->name] ?? '';

                foreach (Terms::words(is_array($text) ? implode(' ', $text) : (string) $text) as $candidate) {
                    if ($candidate === $word || ($position === $last && str_starts_with($candidate, $word))) {
                        $hits += $field->weight;
                    }
                }
            }

            if ($hits === 0) {
                return null;
            }

            $score += $hits;
        }

        return $score;
    }

    /**
     * Determine if a document passes every filter.
     *
     * @param array<string, mixed> $document
     * @param list<Filter> $filters
     * @return bool
     */
    protected function passes(array $document, array $filters): bool
    {
        foreach ($filters as $filter) {
            $actual = $document[$filter->field->name] ?? null;
            $expected = $filter->normalized();
            $values = $actual === null ? [] : (array) $actual;

            $passes = match ($filter->operator) {
                '=' => in_array($expected, $values, true),
                '!=' => !in_array($expected, $values, true),
                Filter::IN => array_intersect($values, (array) $expected) !== [],
                Filter::NOT_IN => array_intersect($values, (array) $expected) === [],
                '>' => $actual !== null && $actual > $expected,
                '>=' => $actual !== null && $actual >= $expected,
                '<' => $actual !== null && $actual < $expected,
                default => $actual !== null && $actual <= $expected,
            };

            if (!$passes) {
                return false;
            }
        }

        return true;
    }
}
