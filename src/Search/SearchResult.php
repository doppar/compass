<?php

namespace Doppar\Compass\Search;

final readonly class SearchResult
{
    /**
     * @param list<string> $keys
     * @param int $total
     * @param array<mixed> $raw
     * @param int|null $window The number of results that can be paged through, null for all
     */
    public function __construct(
        public array $keys = [],
        public int $total = 0,
        public array $raw = [],
        public ?int $window = null,
    ) {}
}
