<?php

namespace Doppar\Compass\Contracts;

use Doppar\Compass\Exceptions\DriverException;
use Doppar\Compass\Http\HttpResponse;

interface HttpTransport
{
    /**
     * Send a request and return the response whatever its status is.
     *
     * @param string $method
     * @param string $url
     * @param array<string, string> $headers
     * @param string|null $body
     * @return HttpResponse
     * @throws DriverException When no response is received
     */
    public function send(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse;
}
