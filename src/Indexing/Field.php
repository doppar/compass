<?php

namespace Doppar\Compass\Indexing;

final readonly class Field
{
    /**
     * @param string $name
     * @param FieldType $type
     * @param int $weight
     * @param bool $searchable
     * @param bool $filterable
     * @param bool $sortable
     */
    public function __construct(
        public string $name,
        public FieldType $type = FieldType::String,
        public int $weight = 1,
        public bool $searchable = true,
        public bool $filterable = false,
        public bool $sortable = false,
    ) {}
}
