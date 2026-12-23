<?php

namespace Doppar\Compass\Drivers\Database;

use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Search\Terms;
use Phaseolies\Database\Entity\Builder;

/**
 * Searches an FTS5 table that triggers keep in step with the model's table, so
 * bulk queries and raw SQL are covered as well.
 */
class SqliteEngine extends TextEngine
{
    /**
     * Create the full-text indexes that the model's searches need.
     *
     * @param SearchIndex $index
     * @return void
     * @throws CompassException
     */
    public function prepare(SearchIndex $index): void
    {
        $statements = $this->statements($index);

        if ($this->existing($index) === $statements) {
            return;
        }

        $name = $this->quote($this->tableName($index));
        $nested = $this->pdo->inTransaction();

        $nested ?: $this->pdo->beginTransaction();

        try {
            foreach (array_keys($statements) as $object) {
                if ($object !== $this->tableName($index)) {
                    $this->pdo->exec('DROP TRIGGER IF EXISTS ' . $this->quote($object));
                }
            }

            $this->pdo->exec("DROP TABLE IF EXISTS {$name}");

            foreach ($statements as $sql) {
                $this->pdo->exec($sql);
            }

            $this->pdo->exec("INSERT INTO {$name}({$name}) VALUES ('rebuild')");

            $nested ?: $this->pdo->commit();
        } catch (\Throwable $failure) {
            $nested ?: $this->pdo->rollBack();

            throw new CompassException(
                "Could not create the full-text index of [{$index->model->getTable()}]: {$failure->getMessage()}",
                0,
                $failure
            );
        }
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

        $name = $this->tableName($index);

        $this->prepare($index);

        $query->join($name, $index->model->getTable() . '.rowid', '=', "{$name}.rowid");
        $query->whereRaw("{$this->quote($name)} MATCH ?", [$expression]);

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
        $weights = implode(', ', array_map(
            static fn(string $column): string => (string) $index->fields[$column]->weight,
            $this->columns($index)
        ));

        $query->orderByRaw("bm25({$this->quote($this->tableName($index))}, {$weights})");
    }

    /**
     * Get the name of the FTS5 table.
     *
     * @param SearchIndex $index
     * @return string
     */
    protected function tableName(SearchIndex $index): string
    {
        return $this->indexName($index, 'fts');
    }

    /**
     * Build an FTS5 expression in which the last word matches as a prefix.
     *
     * @param string $term
     * @return string
     */
    protected function expression(string $term): string
    {
        $words = array_map(static fn(string $word): string => '"' . $word . '"', Terms::words($term));

        return $words === [] ? '' : implode(' ', $words) . ' *';
    }

    /**
     * Get the statements that create the FTS5 table and its triggers.
     *
     * @param SearchIndex $index
     * @return array<string, string>
     */
    protected function statements(SearchIndex $index): array
    {
        $table = $index->model->getTable();
        $name = $this->tableName($index);
        $columns = array_map($this->quote(...), $this->columns($index));
        $list = implode(', ', $columns);
        $fts = $this->quote($name);
        $source = $this->quote($table);
        $tokenizer = $this->pdo->quote((string) ($this->config['tokenizer'] ?? 'porter unicode61 remove_diacritics 2'));

        $row = static fn(string $alias): string => implode(', ', array_map(
            static fn(string $column): string => "{$alias}.{$column}",
            $columns
        ));

        $add = "INSERT INTO {$fts}(rowid, {$list}) VALUES (new.rowid, {$row('new')});";
        $remove = "INSERT INTO {$fts}({$fts}, rowid, {$list}) VALUES ('delete', old.rowid, {$row('old')});";

        return [
            $name => "CREATE VIRTUAL TABLE {$fts} USING fts5({$list}, content={$this->pdo->quote($table)}, content_rowid='rowid', tokenize={$tokenizer})",
            "{$name}_ai" => "CREATE TRIGGER {$this->quote("{$name}_ai")} AFTER INSERT ON {$source} BEGIN {$add} END",
            "{$name}_ad" => "CREATE TRIGGER {$this->quote("{$name}_ad")} AFTER DELETE ON {$source} BEGIN {$remove} END",
            "{$name}_au" => "CREATE TRIGGER {$this->quote("{$name}_au")} AFTER UPDATE ON {$source} BEGIN {$remove} {$add} END",
        ];
    }

    /**
     * Get the statements that created the current table and triggers.
     *
     * @param SearchIndex $index
     * @return array<string, string>
     */
    protected function existing(SearchIndex $index): array
    {
        $names = array_keys($this->statements($index));
        $statement = $this->pdo->prepare('SELECT sql FROM sqlite_master WHERE name = ?');
        $existing = [];

        foreach ($names as $name) {
            $statement->execute([$name]);
            $sql = $statement->fetchColumn();

            if (is_string($sql)) {
                $existing[$name] = $sql;
            }
        }

        return $existing;
    }
}
