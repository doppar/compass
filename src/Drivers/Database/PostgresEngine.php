<?php

namespace Doppar\Compass\Drivers\Database;

use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Indexing\Field;
use Doppar\Compass\Indexing\SearchIndex;
use Phaseolies\Database\Entity\Builder;

class PostgresEngine extends TextEngine
{
    protected const BATCH = 5000;

    /** The text of one field that is parsed, which stays below the size limit of a tsvector. */
    protected const MAX_TEXT = 250000;

    /**
     * Whether the matched query reads the parsed text from its own table.
     *
     * @var bool
     */
    protected bool $stored = false;

    /**
     * Create the table that holds the parsed text, and the triggers that keep it current..
     *
     * @param SearchIndex $index
     * @return void
     */
    public function prepare(SearchIndex $index): void
    {
        $name = $this->textTable($index);

        $this->exclusively($name, function () use ($index, $name): void {
            if (!$this->isReady($index)) {
                $this->createTextTable($index, $name);
                $this->fillTextTable($index, $name);

                // Created last, because its presence marks the table as complete.
                $this->pdo->exec(sprintf(
                    'CREATE INDEX %s %s ON %s USING GIN (compass_vector)',
                    $this->pdo->inTransaction() ? '' : 'CONCURRENTLY',
                    $this->quote("{$name}_idx"),
                    $this->qualified($index, $name),
                ));
                $this->pdo->exec("ANALYZE {$this->qualified($index, $name)}");
            }

            $this->dropOutdated($index, $name);
        });
    }

    /**
     * Run a callback while no other process prepares the same index.
     *
     * @param string $name
     * @param callable(): void $callback
     * @return void
     */
    protected function exclusively(string $name, callable $callback): void
    {
        $lock = $this->pdo->prepare('SELECT CASE WHEN pg_try_advisory_lock(hashtext(?)) THEN 1 ELSE 0 END');

        // Waiting inside PostgreSQL would block the concurrent index build of the other process.
        while ($lock->execute([$name]) && (int) $lock->fetchColumn() !== 1) {
            usleep(200_000);
        }

        try {
            $callback();
        } finally {
            $this->pdo->prepare('SELECT pg_advisory_unlock(hashtext(?))')->execute([$name]);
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

        $this->stored = $this->isReady($index);

        if ($this->stored) {
            $name = $this->textTable($index);
            $model = $index->model;

            $query->join($name, "{$model->getTable()}.{$model->getKeyName()}", '=', "{$name}.compass_key");
            $vector = $this->storedVector($index);
        } else {
            $vector = $this->vector($this->names($index), fn(string $column): string => $this->column($index, $column));
        }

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

        if ($this->stored) {
            $query->orderByRaw(
                "ts_rank({$this->rankWeights($index)}, {$this->storedVector($index)}, {$this->tsquery()}) DESC",
                [$expression]
            );

            return;
        }

        $scores = [];

        foreach ($index->searchable() as $field) {
            $vector = $this->vector([$field->name], fn(string $column): string => $this->column($index, $column));
            $scores[] = "ts_rank({$vector}, {$this->tsquery()}) * {$field->weight}";
        }

        $query->orderByRaw('(' . implode(' + ', $scores) . ') DESC', array_fill(0, count($scores), $expression));
    }

    /**
     * Create the empty text table with its triggers.
     *
     * @param SearchIndex $index
     * @param string $name
     * @return void
     */
    protected function createTextTable(SearchIndex $index, string $name): void
    {
        $source = $this->quote($index->model->getTable());
        $target = $this->qualified($index, $name);
        $function = $this->qualified($index, "{$name}_sync");
        $trigger = $this->quote($name);
        $key = $this->quote($index->model->getKeyName());

        // Reading the row as JSON keeps writes working after a searched column is dropped.
        $text = fn(string $row): callable => fn(string $column): string => "to_jsonb({$row})->>"
            . $this->pdo->quote(strtolower($column));
        $values = fn(string $row): string => implode(', ', array_map($text($row), $this->names($index)));

        $this->atomically(<<<SQL
            DROP TABLE IF EXISTS {$target};
            CREATE TABLE {$target} (compass_key {$this->keyType($index)} PRIMARY KEY, compass_vector tsvector NOT NULL);
            GRANT SELECT ON {$target} TO {$this->readers($index)};

            CREATE OR REPLACE FUNCTION {$function}() RETURNS trigger LANGUAGE plpgsql
            SECURITY DEFINER SET search_path FROM CURRENT AS \$compass\$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    DELETE FROM {$target};
                    RETURN NULL;
                END IF;

                IF TG_OP = 'UPDATE' AND NEW.{$key} = OLD.{$key}
                    AND ({$values('NEW')}) IS NOT DISTINCT FROM ({$values('OLD')}) THEN
                    RETURN NULL;
                END IF;

                IF TG_OP = 'DELETE' OR (TG_OP = 'UPDATE' AND NEW.{$key} <> OLD.{$key}) THEN
                    DELETE FROM {$target} WHERE compass_key = OLD.{$key};
                END IF;

                IF TG_OP <> 'DELETE' THEN
                    INSERT INTO {$target} VALUES (NEW.{$key}, {$this->weightedVector($index, $text('NEW'))})
                    ON CONFLICT (compass_key) DO UPDATE SET compass_vector = EXCLUDED.compass_vector;
                END IF;

                RETURN NULL;
            END
            \$compass\$;

            DROP TRIGGER IF EXISTS {$trigger} ON {$source};
            CREATE TRIGGER {$trigger} AFTER INSERT OR UPDATE OR DELETE ON {$source}
                FOR EACH ROW EXECUTE FUNCTION {$function}();
            DROP TRIGGER IF EXISTS {$this->quote("{$name}_all")} ON {$source};
            CREATE TRIGGER {$this->quote("{$name}_all")} AFTER TRUNCATE ON {$source}
                FOR EACH STATEMENT EXECUTE FUNCTION {$function}();
            SQL);
    }

    /**
     * Add the existing rows in small steps. Rows that a trigger already added are kept.
     *
     * @param SearchIndex $index
     * @param string $name
     * @return void
     */
    protected function fillTextTable(SearchIndex $index, string $name): void
    {
        $key = $this->quote($index->model->getKeyName());
        $source = $this->quote($index->model->getTable());
        $target = $this->qualified($index, $name);
        $vector = $this->weightedVector($index, fn(string $column): string => $this->quote($column) . '::text');
        $size = self::BATCH;
        $last = null;

        do {
            $after = $last === null ? '' : "WHERE {$key} > ?";
            $statement = $this->pdo->prepare(<<<SQL
                WITH batch AS MATERIALIZED (
                    SELECT {$key} AS compass_key, {$vector} AS compass_vector
                    FROM {$source} {$after} ORDER BY {$key} LIMIT {$size}
                ), added AS (
                    INSERT INTO {$target} SELECT * FROM batch ON CONFLICT (compass_key) DO NOTHING
                )
                SELECT compass_key::text FROM batch ORDER BY compass_key DESC LIMIT 1
                SQL);
            $statement->execute($last === null ? [] : [$last]);
            $last = $statement->fetchColumn();
        } while (is_string($last));

        // A row deleted while its batch was being added leaves its text behind.
        $this->pdo->exec("DELETE FROM {$target} t WHERE NOT EXISTS (SELECT 1 FROM {$source} s WHERE s.{$key} = t.compass_key)");
    }

    /**
     * Remove what earlier settings of the model left behind.
     *
     * @param SearchIndex $index
     * @param string $current
     * @return void
     */
    protected function dropOutdated(SearchIndex $index, string $current): void
    {
        $source = $this->quote($index->model->getTable());
        $triggers = $this->pdo->prepare(
            'SELECT tgname FROM pg_trigger WHERE tgrelid = to_regclass(?) AND NOT tgisinternal'
        );
        $triggers->execute([$source]);

        foreach ($triggers->fetchAll(\PDO::FETCH_COLUMN) as $name) {
            if (preg_match('/^compass_text_.*_[0-9a-f]{8}$/s', $name) !== 1 || $name === $current) {
                continue;
            }

            $this->atomically(<<<SQL
                DROP TRIGGER IF EXISTS {$this->quote("{$name}_all")} ON {$source};
                DROP TRIGGER {$this->quote($name)} ON {$source};
                DROP FUNCTION IF EXISTS {$this->qualified($index, "{$name}_sync")}();
                DROP TABLE IF EXISTS {$this->qualified($index, $name)};
                SQL);
        }

        $vector = $this->vector($this->names($index), fn(string $column): string => $this->quote($column));
        $old = $this->qualified($index, $this->indexName($index, substr(md5($vector), 0, 8)));
        $concurrently = $this->pdo->inTransaction() ? '' : 'CONCURRENTLY';

        $this->pdo->exec("DROP INDEX {$concurrently} IF EXISTS {$old}");
    }

    /**
     * Determine if the text table is complete and kept current.
     *
     * @param SearchIndex $index
     * @return bool
     */
    protected function isReady(SearchIndex $index): bool
    {
        $name = $this->textTable($index);
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM pg_index i, pg_trigger t
             WHERE i.indexrelid = to_regclass(?) AND i.indisvalid AND t.tgrelid = to_regclass(?) AND t.tgname = ?
             AND has_table_privilege(i.indrelid, \'SELECT\')'
        );
        $statement->execute([$this->quote("{$name}_idx"), $this->quote($index->model->getTable()), $name]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * Get the name of the text table, which changes with the fields and the language.
     *
     * @param SearchIndex $index
     * @return string
     */
    protected function textTable(SearchIndex $index): string
    {
        $table = strtolower($index->model->getTable());
        $vector = $this->weightedVector($index, static fn(string $column): string => $column);

        return 'compass_text_' . mb_strcut($table, 0, 32) . '_' . substr(md5("{$table} {$vector}"), 0, 8);
    }

    /**
     * Qualify a name with the schema of the model's table.
     *
     * @param SearchIndex $index
     * @param string $name
     * @return string
     */
    protected function qualified(SearchIndex $index, string $name): string
    {
        $statement = $this->pdo->prepare(
            'SELECT n.nspname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.oid = to_regclass(?)'
        );
        $statement->execute([$this->quote($index->model->getTable())]);
        $schema = $statement->fetchColumn();

        if (!is_string($schema)) {
            throw new CompassException("The table [{$index->model->getTable()}] does not exist.");
        }

        return parent::quote($schema) . '.' . $this->quote($name);
    }

    /**
     * Get the database type of the model's primary key.
     *
     * @param SearchIndex $index
     * @return string
     */
    protected function keyType(SearchIndex $index): string
    {
        $statement = $this->pdo->prepare(
            'SELECT format_type(atttypid, atttypmod) FROM pg_attribute WHERE attrelid = to_regclass(?) AND attname = ?'
        );
        $statement->execute([$this->quote($index->model->getTable()), strtolower($index->model->getKeyName())]);

        return (string) $statement->fetchColumn();
    }

    /**
     * Get the database users that may read the model's table, as an SQL list.
     *
     * @param SearchIndex $index
     * @return string
     */
    protected function readers(SearchIndex $index): string
    {
        $statement = $this->pdo->prepare(
            "SELECT string_agg(DISTINCT CASE WHEN reader = 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(reader)) END, ', ')
             FROM (
                 SELECT relowner AS reader FROM pg_class WHERE oid = to_regclass(:table)
                 UNION ALL
                 SELECT acl.grantee FROM pg_class c, aclexplode(c.relacl) acl
                 WHERE c.oid = to_regclass(:same) AND acl.privilege_type = 'SELECT'
             ) readers"
        );
        $source = $this->quote($index->model->getTable());
        $statement->execute(['table' => $source, 'same' => $source]);

        return (string) $statement->fetchColumn();
    }

    /**
     * Run statements that belong together.
     *
     * @param string $sql
     * @return void
     */
    protected function atomically(string $sql): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->exec($sql);

            return;
        }

        $this->pdo->beginTransaction();

        try {
            $this->pdo->exec($sql);
            $this->pdo->commit();
        } catch (\Throwable $failure) {
            $this->pdo->rollBack();

            throw $failure;
        }
    }

    /**
     * Get the column that holds the parsed text.
     *
     * @param SearchIndex $index
     * @return string
     */
    protected function storedVector(SearchIndex $index): string
    {
        return $this->quote($this->textTable($index)) . '.compass_vector';
    }

    /**
     * Build the parsed text of a row, in which every field is labelled with its weight.
     *
     * @param SearchIndex $index
     * @param callable(string): string $text
     * @return string
     */
    protected function weightedVector(SearchIndex $index, callable $text): string
    {
        $labels = $this->labels($index);
        $limit = self::MAX_TEXT;

        return implode(' || ', array_map(
            fn(string $name): string => "setweight(to_tsvector({$this->language()}, "
                . "left(coalesce({$text($name)}, ''), {$limit})), '{$labels[$index->fields[$name]->weight]}')",
            $this->names($index)
        ));
    }

    /**
     * Get the weights for ts_rank(), which takes them from D to A and between 0 and 1.
     *
     * @param SearchIndex $index
     * @return string
     */
    protected function rankWeights(SearchIndex $index): string
    {
        $labels = $this->labels($index);
        $highest = $index->searchable()[0]->weight;
        $weights = ['D' => 0.0, 'C' => 0.0, 'B' => 0.0, 'A' => 0.0];

        foreach ($labels as $weight => $label) {
            $weights[$label] = max($weights[$label], round($weight / $highest, 6));
        }

        return "'{" . implode(',', array_map(json_encode(...), $weights)) . "}'::float4[]";
    }

    /**
     * Give every weight a label. PostgreSQL has four, so the lowest weights may share one.
     *
     * @param SearchIndex $index
     * @return array<int, string>
     */
    protected function labels(SearchIndex $index): array
    {
        $labels = [];

        foreach ($index->searchable() as $field) {
            $labels[$field->weight] ??= ['A', 'B', 'C', 'D'][min(count($labels), 3)];
        }

        return $labels;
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
