<?php

namespace Doppar\Compass\Drivers;

use Doppar\Compass\Contracts\SearchDriver;
use Doppar\Compass\Drivers\Database\TextEngine;
use Doppar\Compass\Drivers\Tnt\WordTokenizer;
use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Exceptions\DriverException;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Search\SearchRequest;
use Doppar\Compass\Search\SearchResult;
use Doppar\Compass\Search\Terms;
use TeamTNT\TNTSearch\Engines\SqliteEngine;
use TeamTNT\TNTSearch\Stemmer\PorterStemmer;
use TeamTNT\TNTSearch\Stemmer\StemmerInterface;
use TeamTNT\TNTSearch\TNTSearch;

class TntDriver implements SearchDriver
{
    /**
     * The most times that a field's text is repeated to give it weight.
     */
    protected const MAX_WEIGHT = 10;

    /**
     * @param array<string, mixed> $config
     * @throws CompassException
     */
    public function __construct(protected array $config = [])
    {
        if (!class_exists(TNTSearch::class)) {
            throw new CompassException('The tnt driver needs a package. Run "composer require teamtnt/tntsearch".');
        }
    }

    /**
     * Determine if records must be sent to the driver when they change.
     *
     * @return bool
     */
    public function needsSync(): bool
    {
        return true;
    }

    /**
     * Create the index if it is missing and apply its settings.
     *
     * @param SearchIndex $index
     * @return void
     */
    public function prepare(SearchIndex $index): void
    {
        if (!is_file($this->path($index))) {
            $this->create($index);
        }
    }

    /**
     * Add or replace documents, keyed by model key.
     *
     * @param SearchIndex $index
     * @param array<int|string, array<string, mixed>> $documents
     * @return void
     */
    public function update(SearchIndex $index, array $documents): void
    {
        $this->write($index, function (SqliteEngine $engine) use ($index, $documents): void {
            $this->remove($engine, array_map('strval', array_keys($documents)));

            foreach ($documents as $key => $document) {
                $engine->insert(['id' => (string) $key] + $this->weigh($index, $document));
            }
        });
    }

    /**
     * Remove documents by model key.
     *
     * @param SearchIndex $index
     * @param list<string> $keys
     * @return void
     */
    public function delete(SearchIndex $index, array $keys): void
    {
        $this->write($index, fn(SqliteEngine $engine) => $this->remove($engine, $keys));
    }

    /**
     * Remove records together. TNTSearch itself reads its whole word list for each one.
     *
     * @param SqliteEngine $engine
     * @param list<string> $keys
     * @return void
     */
    protected function remove(SqliteEngine $engine, array $keys): void
    {
        foreach (array_chunk($keys, 500) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $run = function (string $sql) use ($engine, $chunk): \PDOStatement {
                $statement = $engine->index->prepare($sql);
                $statement->execute($chunk);

                return $statement;
            };

            $found = (int) $run("SELECT COUNT(DISTINCT doc_id) FROM doclist WHERE doc_id IN ({$marks})")->fetchColumn();

            if ($found === 0) {
                continue;
            }

            $run("UPDATE wordlist SET num_docs = num_docs - gone.docs, num_hits = num_hits - gone.hits
                  FROM (SELECT term_id, COUNT(*) AS docs, SUM(hit_count) AS hits
                        FROM doclist WHERE doc_id IN ({$marks}) GROUP BY term_id) AS gone
                  WHERE wordlist.id = gone.term_id");
            $run("DELETE FROM wordlist WHERE num_hits <= 0
                  AND id IN (SELECT term_id FROM doclist WHERE doc_id IN ({$marks}))");
            $run("DELETE FROM doclist WHERE doc_id IN ({$marks})");

            $engine->updateInfoTable('total_documents', max(0, (int) $engine->totalDocumentsInCollection() - $found));
        }
    }

    /**
     * Remove every document of the index.
     *
     * @param SearchIndex $index
     * @return void
     */
    public function flush(SearchIndex $index): void
    {
        $this->create($index);
    }

    /**
     * Wait until earlier writes are searchable, and fail if any was rejected.
     *
     * @param SearchIndex $index
     * @return void
     */
    public function settle(SearchIndex $index): void {}

    /**
     * Find the keys of the matching records, best match first.
     *
     * @param SearchIndex $index
     * @param SearchRequest $request
     * @return SearchResult
     */
    public function search(SearchIndex $index, SearchRequest $request): SearchResult
    {
        if (!is_file($this->path($index))) {
            throw new CompassException(sprintf(
                'The TNTSearch index [%s] does not exist. Run "php pool compass:import" for %s.',
                $index->name,
                $index->model::class,
            ));
        }

        $scores = $this->score($this->open($index), $request->term);

        if ($request->filters !== [] || $request->sorts !== [] || $request->constraint !== null) {
            $scores = $this->narrow($index, $request, $scores);
        }

        $keys = array_map('strval', array_keys($scores));

        return new SearchResult(
            array_slice($keys, $request->offset, $request->limit),
            count($keys),
            ['scores' => $scores],
        );
    }

    /**
     * Score every document that holds all words of a term, best first.
     *
     * @param TNTSearch $tnt
     * @param string $term
     * @return array<int|string, float>
     */
    protected function score(TNTSearch $tnt, string $term): array
    {
        $words = Terms::words($term);
        $pdo = $this->engine($tnt)->index;

        if ($words === []) {
            $statement = $pdo->query('SELECT DISTINCT doc_id FROM doclist ORDER BY doc_id');

            return array_fill_keys($statement ? $statement->fetchAll(\PDO::FETCH_COLUMN) : [], 0.0);
        }

        $total = max(1, (int) $tnt->totalDocumentsInCollection());
        $last = count($words) - 1;
        $scores = null;

        foreach ($words as $position => $word) {
            $word = $this->stem($tnt, $word);
            $prefix = $position === $last;

            $statement = $pdo->prepare(
                'SELECT doc_id, SUM(hit_count) FROM doclist WHERE term_id IN (SELECT id FROM wordlist WHERE '
                    . ($prefix ? "term LIKE ? ESCAPE '\\'" : 'term = ?') . ') GROUP BY doc_id'
            );
            $statement->execute([$prefix ? addcslashes($word, '\\%_') . '%' : $word]);

            /** @var array<int|string, int> $hits */
            $hits = $statement->fetchAll(\PDO::FETCH_KEY_PAIR);
            $rarity = log(1 + $total / max(1, count($hits)));
            $current = array_map(static fn(int|string $count): float => $rarity * 2 * $count / (1 + $count), $hits);

            if ($scores === null) {
                $scores = $current;

                continue;
            }

            foreach ($scores as $key => $score) {
                if (isset($current[$key])) {
                    $scores[$key] = $score + $current[$key];
                } else {
                    unset($scores[$key]);
                }
            }
        }

        arsort($scores);

        return $scores;
    }

    /**
     * Apply filters and sorting with the model's table.
     *
     * @param SearchIndex $index
     * @param SearchRequest $request
     * @param array<int|string, float> $scores
     * @return array<int|string, float>
     */
    protected function narrow(SearchIndex $index, SearchRequest $request, array $scores): array
    {
        $model = $index->model;
        $engine = TextEngine::for($model->getConnection());
        $key = $model->getKeyName();
        $rows = [];

        foreach (array_chunk(array_keys($scores), 1000) as $chunk) {
            $query = $model->newQuery()->whereIn($key, $chunk);

            foreach ($request->filters as $filter) {
                $engine->filter($query, $index, $filter);
            }

            if ($request->constraint !== null) {
                ($request->constraint)($query);
            }

            foreach ($query->withoutEagerLoad()->select([$key, ...array_keys($request->sorts)])->get() as $row) {
                $rows[(string) $row->getKey()] = $row->getAttributes();
            }
        }

        $kept = array_intersect_key($scores, $rows);

        if ($request->sorts !== []) {
            uksort($kept, static function (int|string $a, int|string $b) use ($rows, $request): int {
                foreach ($request->sorts as $field => $direction) {
                    $order = $rows[$a][$field] <=> $rows[$b][$field];

                    if ($order !== 0) {
                        return $direction === 'desc' ? -$order : $order;
                    }
                }

                return 0;
            });
        }

        return $kept;
    }

    /**
     * Repeat the text of heavier fields, which is how TNTSearch can weigh them.
     *
     * @param SearchIndex $index
     * @param array<string, mixed> $document
     * @return array<string, string>
     */
    protected function weigh(SearchIndex $index, array $document): array
    {
        $columns = [];

        foreach ($index->searchable() as $field) {
            $value = $document[$field->name] ?? '';
            $text = is_array($value) ? implode(' ', $value) : (string) $value;

            for ($copy = 0; $copy < min($field->weight, self::MAX_WEIGHT); $copy++) {
                $columns["{$field->name}_{$copy}"] = $text;
            }
        }

        return $columns;
    }

    /**
     * Change the index in one transaction.
     *
     * @param SearchIndex $index
     * @param callable(SqliteEngine): void $callback
     * @return void
     */
    protected function write(SearchIndex $index, callable $callback): void
    {
        $this->prepare($index);

        $tnt = $this->open($index);
        $tnt->getIndex()->setPrimaryKey('id');
        $engine = $this->engine($tnt);

        // A write lock from the start, because upgrading a read lock fails at
        // once when another process is writing, whatever the busy timeout is.
        try {
            $engine->index->exec('BEGIN IMMEDIATE');
        } catch (\PDOException $busy) {
            throw new DriverException("The TNTSearch index is busy: {$busy->getMessage()}", 503, $busy);
        }

        try {
            $callback($engine);
            $engine->index->exec('COMMIT');
        } catch (\Throwable $failure) {
            $engine->index->exec('ROLLBACK');

            throw new DriverException("Could not write the TNTSearch index: {$failure->getMessage()}", 500, $failure);
        }
    }

    /**
     * Create an empty index file, replacing any earlier one.
     *
     * @param SearchIndex $index
     * @return void
     */
    protected function create(SearchIndex $index): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            if (is_file($this->path($index) . $suffix)) {
                unlink($this->path($index) . $suffix);
            }
        }

        $tnt = $this->tnt();
        $tnt->setDatabaseHandle(new \PDO('sqlite::memory:'));
        $tnt->createIndex(basename($this->path($index)), true);
    }

    /**
     * Open an index file.
     *
     * @param SearchIndex $index
     * @return TNTSearch
     */
    protected function open(SearchIndex $index): TNTSearch
    {
        $tnt = $this->tnt();
        $tnt->selectIndex(basename($this->path($index)));
        $this->engine($tnt)->index->exec('PRAGMA busy_timeout = 5000; PRAGMA cache_size = -65536');

        return $tnt;
    }

    /**
     * Create a configured TNTSearch instance.
     *
     * @return TNTSearch
     */
    protected function tnt(): TNTSearch
    {
        $tnt = new TNTSearch();

        $tnt->loadConfig([
            'storage' => $this->storage(),
            'driver' => 'sqlite',
            'database' => ':memory:',
            'stemmer' => $this->config['stemmer'] ?? PorterStemmer::class,
            'tokenizer' => WordTokenizer::class,
        ]);

        return $tnt;
    }

    /**
     * Get the storage engine of a TNTSearch instance.
     *
     * @param TNTSearch $tnt
     * @return SqliteEngine
     * @throws CompassException
     */
    protected function engine(TNTSearch $tnt): SqliteEngine
    {
        return $tnt->engine instanceof SqliteEngine
            ? $tnt->engine
            : throw new CompassException('The tnt driver supports only the SQLite engine of TNTSearch.');
    }

    /**
     * Reduce a word to its stem.
     *
     * @param TNTSearch $tnt
     * @param string $word
     * @return string
     */
    protected function stem(TNTSearch $tnt, string $word): string
    {
        return $tnt->stemmer instanceof StemmerInterface ? (string) $tnt->stemmer->stem($word) : $word;
    }

    /**
     * Get the directory that holds the index files.
     *
     * @return string
     */
    protected function storage(): string
    {
        return rtrim((string) ($this->config['storage'] ?? storage_path('compass')), '/');
    }

    /**
     * Get the path of an index file.
     *
     * @param SearchIndex $index
     * @return string
     */
    protected function path(SearchIndex $index): string
    {
        return $this->storage() . '/' . preg_replace('/[^A-Za-z0-9_\-]/', '_', $index->name) . '.index';
    }
}
