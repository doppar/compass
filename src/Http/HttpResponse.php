<?php

namespace Doppar\Compass\Http;

final readonly class HttpResponse
{
    /**
     * @param int $status
     * @param string $body
     */
    public function __construct(public int $status, public string $body = '') {}

    /**
     * Determine if the request succeeded.
     *
     * @return bool
     */
    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * Decode the JSON body, or return an empty array when there is none.
     *
     * @return array<mixed>
     */
    public function json(): array
    {
        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : [];
    }
}
