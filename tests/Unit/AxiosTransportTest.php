<?php

namespace Doppar\Compass\Tests\Unit;

use Doppar\Compass\Exceptions\DriverException;
use Doppar\Compass\Http\AxiosTransport;
use PHPUnit\Framework\TestCase;

class AxiosTransportTest extends TestCase
{
    /**
     * @var resource
     */
    private static $server;

    private static int $port;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/../Support/echo-server.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes
        );

        for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', self::$port); $try++) {
            usleep(20_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
    }

    public function testRequestsAreSentAndHeadersDoNotLeakIntoTheNextOne(): void
    {
        $transport = new AxiosTransport();

        $first = $transport->send('POST', $this->url(200), ['X-Key' => 'secret', 'Content-Type' => 'application/json'], '{"a":[]}');
        $second = $transport->send('GET', $this->url(200));

        $this->assertSame(['POST', 'secret', '{"a":[]}'], array_values($first->json()));
        $this->assertSame(['GET', null, ''], array_values($second->json()));
    }

    public function testErrorResponsesAreReturnedWithTheirBody(): void
    {
        $transport = new AxiosTransport();

        foreach ([400, 404] as $status) {
            $response = $transport->send('GET', $this->url($status));
            $this->assertSame($status, $response->status);
            $this->assertSame('GET', $response->json()['method']);
        }

        $this->assertSame(503, $transport->send('GET', $this->url(503))->status);
    }

    public function testAnUnreachableServerFails(): void
    {
        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('No response from 127.0.0.1');

        (new AxiosTransport(1))->send('GET', 'http://127.0.0.1:1/');
    }

    private function url(int $status): string
    {
        return 'http://127.0.0.1:' . self::$port . '/?status=' . $status;
    }
}
