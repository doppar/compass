<?php

namespace Doppar\Compass\Concerns;

use Doppar\Compass\CompassManager;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Search\Locator;
use Phaseolies\Database\Entity\Attributes\Hook;
use Phaseolies\Database\Entity\Builder;

/**
 * Makes a model searchable and keeps its #[Indexed] fields in the search index.
 */
trait Searchable
{
    /**
     * Start a full-text search.
     *
     * @param string|null $term
     * @return Locator
     */
    public static function locate(?string $term = ''): Locator
    {
        return app(CompassManager::class)->locate(static::class, (string) $term);
    }

    /**
     * Get the name of the model's search index.
     *
     * @return string
     */
    public function searchIndexName(): string
    {
        return config('compass.prefix', '') . $this->getTable();
    }

    /**
     * Get the values stored in the search index.
     *
     * @return array<string, mixed>
     */
    public function toSearchDocument(): array
    {
        return $this->indexedAttributes();
    }

    /**
     * Determine if the record belongs in the search index.
     *
     * @return bool
     */
    public function shouldBeSearchable(): bool
    {
        return true;
    }

    /**
     * Adjust the query that loads records for indexing, for example to embed relations.
     *
     * @param Builder $query
     * @return Builder
     */
    public function searchIndexQuery(Builder $query): Builder
    {
        return $query;
    }

    /**
     * Get the current value of every #[Indexed] field that the model holds.
     *
     * @return array<string, mixed>
     */
    protected function indexedAttributes(): array
    {
        $values = $this->getCastAttributes();

        return array_intersect_key($values, SearchIndex::for($this)->fields);
    }

    /**
     * Tell Compass that the record changed.
     *
     * @return void
     */
    #[Hook('after_created')]
    #[Hook('after_deleted')]
    #[Hook('after_restored')]
    public function syncSearchIndex(): void
    {
        app(CompassManager::class)->touch($this);
    }

    /**
     * Tell Compass that the record was updated, unless nothing it indexes changed.
     *
     * @return void
     */
    #[Hook('after_updated')]
    public function syncSearchIndexOnUpdate(): void
    {
        if ($this->searchIndexIsAffected()) {
            $this->syncSearchIndex();
        }
    }

    /**
     * Determine if the pending changes can alter the search document.
     *
     * A model that customizes its document may depend on any column, so it is
     * always treated as affected.
     *
     * @return bool
     */
    protected function searchIndexIsAffected(): bool
    {
        foreach (['toSearchDocument', 'shouldBeSearchable', 'searchIndexQuery'] as $method) {
            if ((new \ReflectionMethod($this, $method))->getFileName() !== __FILE__) {
                return true;
            }
        }

        $watched = SearchIndex::for($this)->fields + [$this->getKeyName() => true];

        return array_intersect_key($this->getDirtyAttributes(), $watched) !== [];
    }
}
