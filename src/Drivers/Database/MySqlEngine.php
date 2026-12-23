<?php

namespace Doppar\Compass\Drivers\Database;

use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Search\Terms;
use Phaseolies\Database\Entity\Builder;

class MySqlEngine extends TextEngine
{
    /**
     * The words InnoDB leaves out of a full-text index by default.
     */
    protected const STOPWORDS = [
        'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is',
        'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will',
        'with', 'und', 'www',
    ];

    /**
     * @var array<string, list<list<string>>>
     */
    protected array $indexes = [];

    /**
     * @var int|null
     */
    protected ?int $minimumLength = null;

    /**
     * Create the full-text indexes that the model's searches need.
     *
     * @param SearchIndex $index
     * @return void
     */
    public function prepare(SearchIndex $index): void
    {
        $this->indexes = [];

        $wanted = [$this->columns($index)];

        if ($this->isWeighted($index)) {
            foreach ($index->searchable() as $field) {
                $wanted[] = [$field->name];
            }
        }

        foreach ($wanted as $columns) {
            if ($this->findIndex($index, $columns) !== null) {
                continue;
            }

            $this->pdo->exec(sprintf(
                'CREATE FULLTEXT INDEX %s ON %s (%s)',
                $this->quote($this->indexName($index, implode('_', $columns))),
                $this->quote($index->model->getTable()),
                implode(', ', array_map($this->quote(...), $columns)),
            ));
        }

        $this->indexes = [];
    }

    /**
     * Limit a query to the rows that match a term.
     *
     * @param Builder $query
     * @param SearchIndex $index
     * @param string $term
     * @return bool
     * @throws CompassException
     */
    public function match(Builder $query, SearchIndex $index, string $term): bool
    {
        $expression = $this->expression($term);

        if ($expression === '') {
            return false;
        }

        $columns = $this->findIndex($index, $this->columns($index));

        if ($columns === null) {
            throw new CompassException(sprintf(
                'The table [%s] has no full-text index on (%s). Run "php pool compass:index", or add it in a migration with fullText().',
                $index->model->getTable(),
                implode(', ', $this->columns($index)),
            ));
        }

        $query->whereRaw($this->against($index, $columns), [$expression]);

        return true;
    }

    /**
     * Order a matched query by relevance.
     *
     * Field weights need one index per field; without them every field counts the same.
     *
     * @param Builder $query
     * @param SearchIndex $index
     * @param string $term
     * @return void
     */
    public function rank(Builder $query, SearchIndex $index, string $term): void
    {
        $expression = $this->expression($term, false);
        $scores = [];

        if ($this->isWeighted($index)) {
            foreach ($index->searchable() as $field) {
                if ($this->findIndex($index, [$field->name]) === null) {
                    $scores = [];
                    break;
                }

                $scores[] = $this->against($index, [$field->name]) . ' * ' . $field->weight;
            }
        }

        if ($scores === []) {
            $scores[] = $this->against($index, $this->findIndex($index, $this->columns($index)) ?? $this->columns($index));
        }

        $query->orderByRaw('(' . implode(' + ', $scores) . ') DESC', array_fill(0, count($scores), $expression));
    }

    /**
     * Quote a table or column name.
     *
     * @param string $name
     * @return string
     */
    public function quote(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * Build the MATCH expression for a set of columns.
     *
     * @param SearchIndex $index
     * @param list<string> $columns
     * @return string
     */
    protected function against(SearchIndex $index, array $columns): string
    {
        $columns = array_map(fn(string $column): string => $this->column($index, $column), $columns);

        return 'MATCH (' . implode(', ', $columns) . ') AGAINST (? IN BOOLEAN MODE)';
    }

    /**
     * Build a boolean mode expression in which the last word matches as a prefix.
     *
     * Words that InnoDB never indexes are dropped, because requiring one of
     * them would make every search empty.
     *
     * @param string $term
     * @param bool $required
     * @return string
     */
    protected function expression(string $term, bool $required = true): string
    {
        $words = Terms::words($term);
        $last = array_pop($words);

        if ($last === null) {
            return '';
        }

        $words = array_filter(
            $words,
            fn(string $word): bool => mb_strlen($word) >= $this->minimumLength() && !in_array($word, self::STOPWORDS, true),
        );

        $sign = $required ? '+' : '';

        return implode(' ', [
            ...array_map(static fn(string $word): string => $sign . $word, $words),
            $sign . $last . '*',
        ]);
    }

    /**
     * Get the shortest word that InnoDB indexes.
     *
     * @return int
     */
    protected function minimumLength(): int
    {
        if ($this->minimumLength === null) {
            $statement = $this->pdo->query('SELECT @@innodb_ft_min_token_size');
            $this->minimumLength = $statement ? (int) $statement->fetchColumn() : 3;
        }

        return $this->minimumLength;
    }

    /**
     * Find a full-text index over exactly the given columns, in any order.
     *
     * @param SearchIndex $index
     * @param list<string> $columns
     * @return list<string>|null
     */
    protected function findIndex(SearchIndex $index, array $columns): ?array
    {
        $table = $index->model->getTable();

        if (!isset($this->indexes[$table])) {
            $statement = $this->pdo->prepare(
                "SELECT INDEX_NAME AS name, COLUMN_NAME AS col FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_TYPE = 'FULLTEXT'
                 ORDER BY INDEX_NAME, SEQ_IN_INDEX"
            );
            $statement->execute([$table]);

            $found = [];

            foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $found[$row['name']][] = $row['col'];
            }

            $this->indexes[$table] = array_values($found);
        }

        sort($columns);

        foreach ($this->indexes[$table] as $existing) {
            $sorted = $existing;
            sort($sorted);

            if ($sorted === $columns) {
                return $existing;
            }
        }

        return null;
    }

    /**
     * Determine if any field weighs more than another.
     *
     * @param SearchIndex $index
     * @return bool
     */
    protected function isWeighted(SearchIndex $index): bool
    {
        return count(array_unique(array_column($index->searchable(), 'weight'))) > 1;
    }
}
