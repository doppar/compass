<?php

namespace Doppar\Compass\Search;

use Doppar\Compass\CompassManager;
use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Indexing\Field;
use Doppar\Compass\Indexing\SearchIndex;
use Phaseolies\Database\Entity\Model;
use Phaseolies\Support\Collection;
use Phaseolies\Support\Facades\URL;

class Locator
{
    /**
     * The longest term sent to a driver, in characters.
     */
    public const MAX_TERM = 500;

    /**
     * @var list<Filter>
     */
    protected array $filters = [];

    /**
     * @var array<string, string>
     */
    protected array $sorts = [];

    /**
     * @var int|null
     */
    protected ?int $limit = null;

    /**
     * @var array<string, mixed>
     */
    protected array $options = [];

    /**
     * @var \Closure|null
     */
    protected ?\Closure $constraint = null;

    /**
     * @var string|null
     */
    protected ?string $driver = null;

    /**
     * @param CompassManager $compass
     * @param SearchIndex $index
     * @param string $term
     */
    public function __construct(
        protected CompassManager $compass,
        protected SearchIndex $index,
        protected string $term = '',
    ) {}

    /**
     * Keep only records whose field matches a value.
     *
     * @param string $field
     * @param mixed $operator
     * @param mixed $value
     * @return static
     * @throws CompassException
     */
    public function where(string $field, mixed $operator, mixed $value = null): static
    {
        if (func_num_args() === 2) {
            [$operator, $value] = ['=', $operator];
        }

        if (!is_string($operator) || !in_array($operator, Filter::COMPARISONS, true)) {
            throw new CompassException(
                'A search filter supports only these operators: ' . implode(', ', Filter::COMPARISONS) . '.'
            );
        }

        $this->filters[] = new Filter($this->filterable($field), $operator, $this->filterValue($field, $value));

        return $this;
    }

    /**
     * Keep only records whose field is one of the given values.
     *
     * @param string $field
     * @param array<mixed> $values
     * @return static
     * @throws CompassException
     */
    public function whereIn(string $field, array $values): static
    {
        return $this->addList($field, Filter::IN, $values);
    }

    /**
     * Drop records whose field is one of the given values.
     *
     * @param string $field
     * @param array<mixed> $values
     * @return static
     * @throws CompassException
     */
    public function whereNotIn(string $field, array $values): static
    {
        return $this->addList($field, Filter::NOT_IN, $values);
    }

    /**
     * Order the results by a field instead of by relevance.
     *
     * @param string $field
     * @param string $direction
     * @return static
     * @throws CompassException
     */
    public function orderBy(string $field, string $direction = 'asc'): static
    {
        $direction = strtolower($direction);

        if (!in_array($direction, ['asc', 'desc'], true)) {
            throw new CompassException('The sort direction must be "asc" or "desc".');
        }

        if (!$this->field($field)->sortable) {
            throw new CompassException("[{$field}] is not sortable. Declare it with #[Indexed(sortable: true)].");
        }

        $this->sorts[$field] = $direction;

        return $this;
    }

    /**
     * Set the maximum number of results.
     *
     * @param int $limit
     * @return static
     * @throws CompassException
     */
    public function limit(int $limit): static
    {
        if ($limit < 1) {
            throw new CompassException('The search limit must be 1 or more.');
        }

        $this->limit = $limit;

        return $this;
    }

    /**
     * Pass extra parameters to the search engine's own request.
     *
     * @param array<string, mixed> $options
     * @return static
     */
    public function options(array $options): static
    {
        $this->options = array_merge($this->options, $options);

        return $this;
    }

    /**
     * Adjust the database query that loads the matching models.
     *
     * @param callable $callback
     * @return static
     */
    public function query(callable $callback): static
    {
        $this->constraint = $callback(...);

        return $this;
    }

    /**
     * Search with a driver other than the default one.
     *
     * @param string $driver
     * @return static
     */
    public function using(string $driver): static
    {
        $this->driver = $driver;

        return $this;
    }

    /**
     * Get the matching models, best match first.
     *
     * @return Collection
     */
    public function get(): Collection
    {
        return $this->load($this->run($this->limit ?? $this->defaultLimit()));
    }

    /**
     * Get the best matching model.
     *
     * @return Model|null
     */
    public function first(): ?Model
    {
        return $this->load($this->run(1))->first();
    }

    /**
     * Get the keys of the matching records without loading them.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return $this->run($this->limit ?? $this->defaultLimit())->keys;
    }

    /**
     * Count the matching records.
     *
     * @return int
     */
    public function count(): int
    {
        return $this->run(1)->total;
    }

    /**
     * Get the search engine's own response.
     *
     * @return array<mixed>
     */
    public function raw(): array
    {
        return $this->run($this->limit ?? $this->defaultLimit())->raw;
    }

    /**
     * Paginate the results, in the same shape as the query builder's paginate().
     *
     * @param int|null $perPage
     * @return array<string, mixed>
     */
    public function paginate(?int $perPage = null): array
    {
        $perPage = $perPage !== null && $perPage > 0 ? $perPage : $this->defaultLimit();
        $page = filter_var(request()->page, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
        $page = min($page, intdiv(PHP_INT_MAX, $perPage));
        $offset = ($page - 1) * $perPage;

        $result = $this->run($perPage, $offset);
        $models = $this->load($result)->all();
        $reachable = min($result->total, $result->window ?? $result->total);
        $lastPage = max((int) ceil($reachable / $perPage), 1);
        $path = URL::current();

        return [
            'data' => $models,
            'first_page_url' => "{$path}?page=1",
            'last_page_url' => "{$path}?page={$lastPage}",
            'next_page_url' => $page < $lastPage ? "{$path}?page=" . ($page + 1) : null,
            'previous_page_url' => $page > 1 ? "{$path}?page=" . ($page - 1) : null,
            'path' => $path,
            'from' => $models === [] ? 0 : $offset + 1,
            'to' => $models === [] ? 0 : $offset + count($models),
            'total' => $result->total,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => $lastPage,
        ];
    }

    /**
     * Run the search on the driver.
     *
     * @param int $limit
     * @param int $offset
     * @return SearchResult
     */
    protected function run(int $limit, int $offset = 0): SearchResult
    {
        $term = trim(mb_substr($this->term, 0, self::MAX_TERM));

        if ($term !== '' && Terms::words($term) === []) {
            return new SearchResult();
        }

        return $this->compass->driver($this->driver)->search($this->index, new SearchRequest(
            $term,
            $this->filters,
            $this->sorts,
            $limit,
            $offset,
            $this->options,
            $this->constraint,
        ));
    }

    /**
     * Load the models of a result in the order the driver ranked them.
     *
     * @param SearchResult $result
     * @return Collection
     */
    protected function load(SearchResult $result): Collection
    {
        $model = $this->index->model;
        $found = [];

        foreach (array_chunk($result->keys, 500) as $keys) {
            $query = $model->newQuery()->whereIn($model->getKeyName(), $keys);

            if ($this->constraint !== null) {
                ($this->constraint)($query);
            }

            foreach ($query->get() as $item) {
                $found[(string) $item->getKey()] = $item;
            }
        }

        $ordered = [];

        foreach ($result->keys as $key) {
            if (isset($found[$key])) {
                $ordered[] = $found[$key];
            }
        }

        return new Collection($model::class, $ordered);
    }

    /**
     * Get the page size of the model.
     *
     * @return int
     */
    protected function defaultLimit(): int
    {
        $size = (fn(): int => $this->pageSize)->call($this->index->model);

        return $size > 0 ? $size : 15;
    }

    /**
     * Add an "in" or "not in" filter.
     *
     * @param string $field
     * @param string $operator
     * @param array<mixed> $values
     * @return static
     * @throws CompassException
     */
    protected function addList(string $field, string $operator, array $values): static
    {
        $this->filters[] = new Filter(
            $this->filterable($field),
            $operator,
            array_map(fn(mixed $value): mixed => $this->filterValue($field, $value), array_values($values)),
        );

        return $this;
    }

    /**
     * Reject filter values that search engines cannot compare.
     *
     * @param string $field
     * @param mixed $value
     * @return mixed
     * @throws CompassException
     */
    protected function filterValue(string $field, mixed $value): mixed
    {
        if ($value === null || is_array($value)) {
            throw new CompassException("The filter on [{$field}] needs a single value that is not null.");
        }

        return $value;
    }

    /**
     * Get a field that may be filtered on.
     *
     * @param string $name
     * @return Field
     * @throws CompassException
     */
    protected function filterable(string $name): Field
    {
        $field = $this->field($name);

        if (!$field->filterable) {
            throw new CompassException("[{$name}] is not filterable. Declare it with #[Indexed(filterable: true)].");
        }

        return $field;
    }

    /**
     * Get an indexed field by name.
     *
     * @param string $name
     * @return Field
     * @throws CompassException
     */
    protected function field(string $name): Field
    {
        return $this->index->fields[$name]
            ?? throw new CompassException("[{$name}] is not an #[Indexed] field of " . $this->index->model::class . '.');
    }
}
