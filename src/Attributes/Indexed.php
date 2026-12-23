<?php

namespace Doppar\Compass\Attributes;

/**
 * Marks a model field as part of the search index.
 *
 * On a property the field name is the property name:
 *
 *   #[Indexed(weight: 3)]
 *   protected $title;
 *
 * On the class the field is named explicitly, which also suits values that
 * are not columns:
 *
 *   #[Indexed('status', searchable: false, filterable: true)]
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
class Indexed
{
    /**
     * @param string|null $field
     * @param int $weight
     * @param string|null $type string, string[], integer, float, boolean or datetime
     * @param bool $searchable
     * @param bool $filterable
     * @param bool $sortable
     */
    public function __construct(
        public readonly ?string $field = null,
        public readonly int $weight = 1,
        public readonly ?string $type = null,
        public readonly bool $searchable = true,
        public readonly bool $filterable = false,
        public readonly bool $sortable = false,
    ) {}
}
