<?php

namespace Doppar\Compass\Drivers\Database;

use Doppar\Compass\Indexing\Field;
use Doppar\Compass\Indexing\SearchIndex;
use Phaseolies\Database\Entity\Builder;

class PostgresEngine extends TextEngine
{
    /**
     * Create the full-text indexes that the model's searches need.
     *
     * @param SearchIndex $index
     * @return void
     */
    public function prepare(SearchIndex $index): void
    {
        $vector = $this->vector($this->names($index), fn(string $column): string => $this->quote($column));
        $table = $index->model->getTable();
        $name = $this->indexName($index, substr(md5($vector), 0, 8));

        $this->pdo->exec("CREATE INDEX IF NOT EXISTS {$this->quote($name)} ON {$this->quote($table)} USING GIN ({$vector})");
    }

    /**
     * Limit a query to the rows that match a term.
     *
     * @param Builder $query
     * @param SearchIndex $index
     * @param string $term
     * @return bool
     */
    public function match(Builder $query, SearchIndex $index, string $term): bool
    {
        $expression = $this->expression($term);

        if ($expression === '') {
            return false;
        }

        $vector = $this->vector($this->names($index), fn(string $column): string => $this->column($index, $column));

        $query->whereRaw("{$vector} @@ {$this->tsquery()}", [$expression]);

        return true;
    }

    /**
     * Order a matched query by relevance.
     *
     * @param Builder $query
     * @param SearchIndex $index
     * @param string $term
     * @return void
     */
    public function rank(Builder $query, SearchIndex $index, string $term): void
    {
        $expression = $this->expression($term);
        $scores = [];

        foreach ($index->searchable() as $field) {
            $vector = $this->vector([$field->name], fn(string $column): string => $this->column($index, $column));
            $scores[] = "ts_rank({$vector}, {$this->tsquery()}) * {$field->weight}";
        }

        $query->orderByRaw('(' . implode(' + ', $scores) . ') DESC', array_fill(0, count($scores), $expression));
    }

    /**
     * Quote a name the way the ORM addresses it, which is always in lowercase.
     *
     * @param string $name
     * @return string
     */
    public function quote(string $name): string
    {
        return parent::quote(strtolower($name));
    }

    /**
     * Get the searchable columns in the order the model declares them.
     *
     * The order is part of the indexed expression, so a migration's
     * fullText(['title', 'body']) is used when the model declares title first.
     *
     * @param SearchIndex $index
     * @return list<string>
     */
    protected function names(SearchIndex $index): array
    {
        $fields = array_filter($index->fields, static fn(Field $field): bool => $field->searchable);

        return array_values(array_map(static fn(Field $field): string => $field->name, $fields));
    }

    /**
     * Build the same expression that fullText() indexes in a migration.
     *
     * @param list<string> $columns
     * @param callable(string): string $quote
     * @return string
     */
    protected function vector(array $columns, callable $quote): string
    {
        $text = implode(" || ' ' || ", array_map(
            static fn(string $column): string => "coalesce({$quote($column)}, '')",
            $columns
        ));

        return "to_tsvector({$this->language()}, {$text})";
    }

    /**
     * Get the tsquery expression with its placeholder.
     *
     * @return string
     */
    protected function tsquery(): string
    {
        return "to_tsquery({$this->language()}, ?)";
    }

    /**
     * Get the text search configuration as an SQL literal.
     *
     * @return string
     */
    protected function language(): string
    {
        return $this->pdo->quote((string) ($this->config['language'] ?? 'english'));
    }

    /**
     * Build a tsquery in which the last word matches as a prefix.
     *
     * Each word is passed as a quoted lexeme, so PostgreSQL splits it with the
     * same parser that built the index.
     *
     * @param string $term
     * @return string
     */
    protected function expression(string $term): string
    {
        $words = preg_split('/\s+/u', $term, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_filter($words, static fn(string $word): bool => preg_match('/[\p{L}\p{N}]/u', $word) === 1);

        if ($words === []) {
            return '';
        }

        $words = array_map(
            static fn(string $word): string => "'" . str_replace(['\\', "'"], ['\\\\', "''"], $word) . "'",
            $words
        );

        return implode(' & ', $words) . ':*';
    }
}
