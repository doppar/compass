<?php

namespace Doppar\Compass\Indexing;

use Doppar\Compass\Attributes\Indexed;
use Doppar\Compass\Concerns\Searchable;
use Doppar\Compass\Exceptions\CompassException;
use Phaseolies\Database\Entity\Model;

/**
 * Describes how one model is indexed: its index name, key and fields.
 */
final class SearchIndex
{
    /**
     * Fields already read from a model class.
     *
     * @var array<class-string, array<string, Field>>
     */
    private static array $resolved = [];

    /**
     * @param string $name
     * @param Model $model
     * @param array<string, Field> $fields
     */
    public function __construct(
        public readonly string $name,
        public readonly Model $model,
        public readonly array $fields,
    ) {}

    /**
     * Describe the index of a model.
     *
     * @param Model|string $model
     * @return self
     * @throws CompassException
     */
    public static function for(Model|string $model): self
    {
        if (is_string($model)) {
            if (!is_subclass_of($model, Model::class)) {
                throw new CompassException("[{$model}] is not a model class.");
            }

            $model = new $model();
        }

        $class = $model::class;

        if (!self::isSearchable($class)) {
            throw new CompassException("[{$class}] does not use the " . Searchable::class . ' trait.');
        }

        self::$resolved[$class] ??= self::readFields($model);

        $name = $model->searchIndexName();

        return new self($name, $model, self::$resolved[$class]);
    }

    /**
     * Determine if a class uses the Searchable trait, directly or through a parent.
     *
     * @param string $class
     * @return bool
     */
    public static function isSearchable(string $class): bool
    {
        for ($current = $class; $current; $current = get_parent_class($current)) {
            if (in_array(Searchable::class, class_uses($current) ?: [], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the fields that hold searchable text, heaviest first.
     *
     * @return list<Field>
     */
    public function searchable(): array
    {
        $fields = array_values(array_filter($this->fields, static fn(Field $field): bool => $field->searchable));

        usort($fields, static fn(Field $a, Field $b): int => $b->weight <=> $a->weight);

        return $fields;
    }

    /**
     * Get the fields that can be used in a filter.
     *
     * @return list<Field>
     */
    public function filterable(): array
    {
        return array_values(array_filter($this->fields, static fn(Field $field): bool => $field->filterable));
    }

    /**
     * Get the fields that results can be ordered by.
     *
     * @return list<Field>
     */
    public function sortable(): array
    {
        return array_values(array_filter($this->fields, static fn(Field $field): bool => $field->sortable));
    }

    /**
     * Build the document stored for a model, without its empty values.
     *
     * @param Model $model
     * @return array<string, mixed>
     * @throws CompassException
     */
    public function document(Model $model): array
    {
        $document = [];

        /** @var array<string, mixed> $values */
        $values = $model->toSearchDocument();

        foreach ($values as $name => $value) {
            if (!isset($this->fields[$name])) {
                throw new CompassException(
                    "[{$name}] is in the search document of " . $model::class . ' but is not declared with #[Indexed].'
                );
            }

            $value = $this->fields[$name]->type->normalize($value);

            if ($value !== null) {
                $document[$name] = $value;
            }
        }

        return $document;
    }

    /**
     * Read the #[Indexed] attributes of a model class.
     *
     * @param Model $model
     * @return array<string, Field>
     * @throws CompassException
     */
    private static function readFields(Model $model): array
    {
        $class = new \ReflectionClass($model);
        $declared = [];

        for ($current = $class; $current; $current = $current->getParentClass()) {
            foreach ($current->getAttributes(Indexed::class) as $attribute) {
                $indexed = $attribute->newInstance();

                if ($indexed->field === null) {
                    throw new CompassException("#[Indexed] on the class {$current->getName()} needs a field name.");
                }

                $declared[$indexed->field] ??= $indexed;
            }
        }

        foreach ($class->getProperties() as $property) {
            foreach ($property->getAttributes(Indexed::class) as $attribute) {
                $indexed = $attribute->newInstance();
                $declared[$indexed->field ?? $property->getName()] ??= $indexed;
            }
        }

        $fields = [];

        foreach ($declared as $name => $indexed) {
            $fields[$name] = self::makeField($model, $name, $indexed);
        }

        if (!array_filter($fields, static fn(Field $field): bool => $field->searchable)) {
            throw new CompassException("[{$class->getName()}] has no searchable #[Indexed] field.");
        }

        return $fields;
    }

    /**
     * Turn an #[Indexed] attribute into a field.
     *
     * @param Model $model
     * @param string $name
     * @param Indexed $indexed
     * @return Field
     * @throws CompassException
     */
    private static function makeField(Model $model, string $name, Indexed $indexed): Field
    {
        $class = $model::class;

        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new CompassException("[{$name}] on {$class} is not a valid index field name.");
        }

        if ($name === $model->getKeyName()) {
            throw new CompassException("The primary key [{$name}] of {$class} is indexed automatically.");
        }

        if ($indexed->weight < 1) {
            throw new CompassException("The weight of [{$name}] on {$class} must be 1 or more.");
        }

        $type = $indexed->type === null
            ? FieldType::fromCast($model->getCastType($name))
            : FieldType::tryFrom($indexed->type);

        if ($type === null) {
            throw new CompassException("[{$indexed->type}] is not a valid type for [{$name}] on {$class}.");
        }

        return new Field(
            $name,
            $type,
            $indexed->weight,
            $indexed->searchable && $type->isText(),
            $indexed->filterable,
            $indexed->sortable,
        );
    }
}
