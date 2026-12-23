<?php

namespace Doppar\Compass\Tests\Support;

use Doppar\Compass\Contracts\HttpTransport;
use Doppar\Compass\Http\HttpResponse;

class FakeTransport implements HttpTransport
{
    /**
     * @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}>
     */
    public array $sent = [];

    /**
     * @param \Closure(string, string, ?string): (HttpResponse|array<mixed>|null) $answer
     */
    public function __construct(private \Closure $answer) {}

    public function send(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        $this->sent[] = compact('method', 'url', 'headers', 'body');
        $answer = ($this->answer)($method, $url, $body);

        return $answer instanceof HttpResponse ? $answer : new HttpResponse(200, json_encode($answer ?? new \stdClass()));
    }

    public function json(int $position): array
    {
        return json_decode($this->sent[$position]['body'], true);
    }

    /**
     * @return list<string>
     */
    public function calls(): array
    {
        return array_map(fn(array $call): string => $call['method'] . ' ' . $call['url'], $this->sent);
    }
}
