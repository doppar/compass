<?php

namespace Doppar\Compass\Drivers;

use Doppar\Compass\Contracts\SearchDriver;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Search\SearchRequest;
use Doppar\Compass\Search\SearchResult;

class NullDriver implements SearchDriver
{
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
    public function prepare(SearchIndex $index): void {}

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
        return new SearchResult();
    }
}
