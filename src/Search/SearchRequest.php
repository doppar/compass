<?php

namespace Doppar\Compass\Search;

final readonly class SearchRequest
{
    /**
     * @param string $term
     * @param list<Filter> $filters
     * @param array<string, string> $sorts
     * @param int $limit
     * @param int $offset
     * @param array<string, mixed> $options
     * @param \Closure|null $constraint
     */
    public function __construct(
        public string $term,
        public array $filters = [],
        public array $sorts = [],
        public int $limit = 15,
        public int $offset = 0,
        public array $options = [],
        public ?\Closure $constraint = null,
    ) {}
}
