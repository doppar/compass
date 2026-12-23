<?php

namespace Doppar\Compass\Search;

use Doppar\Compass\Indexing\Field;

final readonly class Filter
{
    public const COMPARISONS = ['=', '!=', '>', '>=', '<', '<='];

    public const IN = 'in';

    public const NOT_IN = 'not in';

    /**
     * @param Field $field
     * @param string $operator
     * @param mixed $value
     */
    public function __construct(
        public Field $field,
        public string $operator,
        public mixed $value,
    ) {}

    /**
     * Get the value in the form stored in a search index.
     *
     * @return mixed
     */
    public function normalized(): mixed
    {
        if (is_array($this->value)) {
            return array_map($this->normalize(...), $this->value);
        }

        return $this->normalize($this->value);
    }

    /**
     * Convert one value to the field's type.
     *
     * @param mixed $value
     * @return mixed
     */
    private function normalize(mixed $value): mixed
    {
        $value = $this->field->type->normalize($value);

        return is_array($value) ? ($value[0] ?? '') : $value;
    }
}
