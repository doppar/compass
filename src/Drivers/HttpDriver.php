<?php

namespace Doppar\Compass\Drivers;

use Doppar\Compass\Contracts\HttpTransport;
use Doppar\Compass\Contracts\SearchDriver;
use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Exceptions\DriverException;
use Doppar\Compass\Http\AxiosTransport;
use Doppar\Compass\Http\HttpResponse;
use Doppar\Compass\Indexing\SearchIndex;

abstract class HttpDriver implements SearchDriver
{
    protected const MAX_REQUEST = 8_000_000;

    /**
     * @var HttpTransport
     */
    protected HttpTransport $transport;

    /**
     * Indexes known to exist, so that a write checks only once per process.
     *
     * @var array<string, true>
     */
    protected array $known = [];

    /**
     * @param array<string, mixed> $config
     * @param HttpTransport|null $transport
     */
    public function __construct(protected array $config = [], ?HttpTransport $transport = null)
    {
        $this->transport = $transport ?? new AxiosTransport((float) ($config['timeout'] ?? 5));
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
     * Get the name of the search engine for error messages.
     *
     * @return string
     */
    abstract protected function engine(): string;

    /**
     * Get the headers that authenticate a request.
     *
     * @return array<string, string>
     */
    abstract protected function headers(): array;

    /**
     * Call the search engine.
     *
     * @param string $method
     * @param string $path
     * @param array<mixed>|string|null $payload
     * @param list<int> $accept Error statuses that the caller handles
     * @return HttpResponse
     * @throws DriverException
     */
    protected function call(string $method, string $path, array|string|null $payload = null, array $accept = []): HttpResponse
    {
        $headers = $this->headers();

        if ($payload !== null) {
            $headers['Content-Type'] = is_string($payload) ? 'application/x-ndjson' : 'application/json';
        }

        $body = is_array($payload) ? $this->encode($payload) : $payload;
        $hosts = $this->hosts($method, $path);
        $last = array_pop($hosts);
        $response = null;

        foreach ($hosts as $host) {
            try {
                $response = $this->transport->send($method, $host . $path, $headers, $body);
            } catch (DriverException) {
                continue;
            }

            if ($response->status < 500) {
                break;
            }

            $response = null;
        }

        $response ??= $this->transport->send($method, $last . $path, $headers, $body);

        if ($response->successful() || in_array($response->status, $accept, true)) {
            return $response;
        }

        throw $this->failure($response);
    }

    /**
     * Split documents into requests that a search engine accepts.
     *
     * @param array<int|string, array<string, mixed>> $documents
     * @return iterable<array<int|string, array<string, mixed>>>
     */
    protected function batches(array $documents): iterable
    {
        $batch = [];
        $size = 0;

        foreach ($documents as $key => $document) {
            $length = strlen($this->encode($document));

            if ($batch !== [] && $size + $length > self::MAX_REQUEST) {
                yield $batch;

                $batch = [];
                $size = 0;
            }

            $batch[$key] = $document;
            $size += $length;
        }

        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * Build the exception for a failed response.
     *
     * @param HttpResponse $response
     * @return DriverException
     */
    protected function failure(HttpResponse $response): DriverException
    {
        $error = $response->json();
        $message = $error['message'] ?? $error['error']['reason'] ?? $error['error'] ?? $response->body;

        if (!is_string($message)) {
            $message = (string) json_encode($message);
        }

        return new DriverException(
            "{$this->engine()} answered {$response->status}: " . mb_strimwidth(trim($message), 0, 500, '...'),
            $response->status
        );
    }

    /**
     * Get the base URLs to try in turn until one answers.
     *
     * @param string $method
     * @param string $path
     * @return non-empty-list<string>
     */
    protected function hosts(string $method, string $path): array
    {
        return [rtrim($this->setting('host'), '/')];
    }

    /**
     * Encode a value as JSON.
     *
     * @param mixed $value
     * @return string
     */
    protected function encode(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    /**
     * Create the index before the first write of the process.
     *
     * @param SearchIndex $index
     * @return void
     */
    protected function ensure(SearchIndex $index): void
    {
        if (!isset($this->known[$index->name])) {
            if (!$this->exists($index)) {
                $this->prepare($index);
            }

            $this->known[$index->name] = true;
        }
    }

    /**
     * Determine if the index exists on the search engine.
     *
     * @param SearchIndex $index
     * @return bool
     */
    abstract protected function exists(SearchIndex $index): bool;

    /**
     * Explain how to create an index that is missing.
     *
     * @param SearchIndex $index
     * @return CompassException
     */
    protected function missing(SearchIndex $index): CompassException
    {
        return new CompassException(sprintf(
            'The %s index [%s] does not exist. Run "php pool compass:import" for %s.',
            $this->engine(),
            $index->name,
            $index->model::class,
        ));
    }

    /**
     * Get a required setting of the driver.
     *
     * @param string $key
     * @return string
     * @throws CompassException
     */
    protected function setting(string $key): string
    {
        $value = (string) ($this->config[$key] ?? '');

        if ($value === '') {
            throw new CompassException("The {$this->engine()} driver needs a \"{$key}\" setting in runtime/config/compass.php.");
        }

        return $value;
    }
}
