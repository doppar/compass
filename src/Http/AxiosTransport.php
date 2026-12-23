<?php

namespace Doppar\Compass\Http;

use Doppar\Axios\Http\SymfonyHttpClient;
use Doppar\Compass\Contracts\HttpTransport;
use Doppar\Compass\Exceptions\DriverException;
use Symfony\Component\HttpClient\Exception\ServerException;
use Symfony\Contracts\HttpClient\ResponseInterface;

class AxiosTransport implements HttpTransport
{
    /**
     * @var SymfonyHttpClient
     */
    protected SymfonyHttpClient $client;

    /**
     * @param float $timeout
     */
    public function __construct(protected float $timeout = 5.0)
    {
        $this->client = new SymfonyHttpClient();
    }

    /**
     * Send a request and return the response whatever its status is.
     *
     * The client is cloned because it keeps its headers, and so the API key,
     * between requests. The static Axios proxy would share them app-wide.
     *
     * @param string $method
     * @param string $url
     * @param array<string, string> $headers
     * @param string|null $body
     * @return HttpResponse
     * @throws DriverException
     */
    public function send(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        $request = (clone $this->client)
            ->withHeaders($headers)
            ->timeout($this->timeout)
            ->withMethod($method)
            ->to($url);

        if ($body !== null) {
            $request->withBody($body);
        }

        try {
            $response = $request->send();

            if (!$response->failed()) {
                return new HttpResponse($response->status(), $response->body());
            }

            $content = '';

            $response->catch(function (ResponseInterface $failed) use (&$content): void {
                $content = $failed->getContent(false);
            });

            return new HttpResponse($response->status(), $content);
        } catch (\Throwable $failure) {
            $cause = $failure->getPrevious();

            if ($cause instanceof ServerException) {
                return new HttpResponse($cause->getResponse()->getStatusCode(), $this->read($cause));
            }

            throw new DriverException(
                'No response from ' . parse_url($url, PHP_URL_HOST) . ': ' . ($cause ?? $failure)->getMessage(),
                0,
                $failure
            );
        }
    }

    /**
     * Read the body of a server error, which may have been consumed already.
     *
     * @param ServerException $error
     * @return string
     */
    protected function read(ServerException $error): string
    {
        try {
            return $error->getResponse()->getContent(false);
        } catch (\Throwable) {
            return (string) json_encode(['message' => $error->getMessage()]);
        }
    }
}
