<?php

namespace Doppar\Compass\Drivers\Database;

use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Indexing\Field;
use Doppar\Compass\Indexing\FieldType;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Search\Filter;
use Phaseolies\Database\Entity\Builder;

/**
 * Full-text search of one database system.
 */
abstract class TextEngine
{
    /**
     * @param \PDO $pdo
     * @param array<string, mixed> $config
     */
    public function __construct(protected \PDO $pdo, protected array $config = []) {}

    /**
     * Create the full-text indexes that the model's searches need.
     *
     * @param SearchIndex $index
     * @return void
     */
    abstract public function prepare(SearchIndex $index): void;

    /**
     * Limit a query to the rows that match a term.
     *
     * @param Builder $query
     * @param SearchIndex $index
     * @param string $term
     * @return bool False when the term holds nothing that can be searched
     */
    abstract public function match(Builder $query, SearchIndex $index, string $term): bool;

    /**
     * Order a matched query by relevance.
     *
     * @param Builder $query
     * @param SearchIndex $index
     * @param string $term
     * @return void
     */
    abstract public function rank(Builder $query, SearchIndex $index, string $term): void;

    /**
     * Get the text engine for a database connection.
     *
     * @param \PDO $pdo
     * @param array<string, mixed> $config
     * @return self
     * @throws CompassException
     */
    public static function for(\PDO $pdo, array $config = []): self
    {
        $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);

        return match ($driver) {
            'mysql' => new MySqlEngine($pdo, $config),
            'pgsql' => new PostgresEngine($pdo, $config),
            'sqlite' => new SqliteEngine($pdo, $config),
            default => throw new CompassException("Compass does not support searching a [{$driver}] database."),
        };
    }

    /**
     * Add a search filter to the query.
     *
     * @param Builder $query
     * @param SearchIndex $index
     * @param Filter $filter
     * @return void
     */
    public function filter(Builder $query, SearchIndex $index, Filter $filter): void
    {
        $column = $this->column($index, $filter->field->name);
        $values = array_map(
            fn(mixed $value): mixed => $this->bindable($filter, $value),
            is_array($filter->value) ? $filter->value : [$filter->value]
        );

        if ($values === []) {
            $query->whereRaw($filter->operator === Filter::IN ? '1 = 0' : '1 = 1');

            return;
        }

        $marks = implode(', ', array_fill(0, count($values), '?'));

        $sql = match ($filter->operator) {
            '!=' => "({$column} <> ? OR {$column} IS NULL)",
            Filter::IN => "{$column} IN ({$marks})",
            Filter::NOT_IN => "({$column} NOT IN ({$marks}) OR {$column} IS NULL)",
            default => "{$column} {$filter->operator} ?",
        };

        $query->whereRaw($sql, $values);
    }

    /**
     * Convert a filter value to the form the database stores.
     *
     * @param Filter $filter
     * @param mixed $value
     * @return mixed
     */
    protected function bindable(Filter $filter, mixed $value): mixed
    {
        if ($filter->field->type !== FieldType::DateTime) {
            return $filter->field->type->normalize($value);
        }

        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
    }

    /**
     * Quote a table or column name.
     *
     * @param string $name
     * @return string
     */
    public function quote(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /**
     * Get the quoted name of a column with its table.
     *
     * @param SearchIndex $index
     * @param string $column
     * @return string
     */
    public function column(SearchIndex $index, string $column): string
    {
        return $this->quote($index->model->getTable()) . '.' . $this->quote($column);
    }

    /**
     * Get the names of the searchable columns, in a stable order.
     *
     * @param SearchIndex $index
     * @return list<string>
     */
    protected function columns(SearchIndex $index): array
    {
        $names = array_map(static fn(Field $field): string => $field->name, $index->searchable());
        sort($names);

        return $names;
    }

    /**
     * Build an index name that fits every database's length limit.
     *
     * @param SearchIndex $index
     * @param string $suffix
     * @return string
     */
    protected function indexName(SearchIndex $index, string $suffix): string
    {
        $name = 'compass_' . $index->model->getTable() . '_' . $suffix;

        return strlen($name) <= 60 ? $name : 'compass_' . md5($name);
    }
}
