<?php declare(strict_types=1);

namespace Amp\Http\Client\GuzzleAdapter;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Dns\DnsException;
use Amp\Dns\DnsRecord;
use Amp\Dns\DnsResolver;
use Amp\Http\Client\ApplicationInterceptor;
use Amp\Http\Client\SocketException;
use Amp\Socket\DnsSocketConnector;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use function Amp\async;
use function Amp\delay;
use function Amp\Dns\dnsResolver;
use function Amp\Socket\listen;

/**
 * @covers \Amp\Http\Client\Psr7\GuzzleHandlerAdapter
 */
class GuzzleHandlerAdapterTest extends TestCase
{
    public function testRequest(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new GuzzleHandlerAdapter())]);
        $this->assertNotEmpty((string) $client->get('https://example.com/')->getBody());
    }

    public function testRequestDelay(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new GuzzleHandlerAdapter())]);
        $future = async($client->get(...), 'https://example.com/', ['delay' => 1000]);
        $this->assertFalse($future->isComplete());
        delay(1);
        $t = \microtime(true);
        $this->assertNotEmpty((string) $future->await()->getBody());
        $this->assertTrue(\microtime(true)-$t < 1);
    }

    /* leproxy/leproxy is out of date and was preventing upgraing psr/http-message, so skipping this for now.
    public function testRequestProxies(): void
    {
        $proxy = new LeProxyServer(Loop::get());
        $socket = $proxy->listen('127.0.0.1:0', false);

        $client = new Client(['handler' => HandlerStack::create(new GuzzleHandlerAdapter())]);
        foreach (['socks5://', 'http://'] as $scheme) {
            $uri = \str_replace('tcp://', $scheme, $socket->getAddress());

            $result = $client->get('https://example.com/', [RequestOptions::PROXY => [
                'https' => $uri
            ]]);
            $this->assertStringContainsString('Example Domain', (string) $result->getBody());
        }
    }
    */

    public function testRequestDelayGuzzleAsync(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new GuzzleHandlerAdapter())]);
        $promise = $client->getAsync('https://example.com/', ['delay' => 1000]);
        $this->assertEquals($promise->getState(), PromiseInterface::PENDING);
        delay(1);
        $t = \microtime(true);
        $this->assertNotEmpty((string) $promise->wait()->getBody());
        $this->assertTrue(\microtime(true)-$t < 1);
    }

    public function testRequestCancel(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new GuzzleHandlerAdapter())]);
        $promise = $client->getAsync('https://example.com/', ['delay' => 2000]);
        $promise->cancel();
        $this->assertEquals($promise->getState(), PromiseInterface::REJECTED);
    }

    public function testRequest404(): void
    {
        $this->expectExceptionMessageMatches('/404 Not Found/');
        $client = new Client(['handler' => HandlerStack::create(new GuzzleHandlerAdapter())]);
        $client->get('https://example.com/test');
    }

    public static function provideForceIpResolve(): iterable
    {
        yield 'v4' => ['v4', DnsRecord::A];
        yield 'v6' => ['v6', DnsRecord::AAAA];
    }

    #[DataProvider('provideForceIpResolve')]
    public function testForceIpResolve(string $forceIpResolve, int $dnsRecordType): void
    {
        // Records the requested record type and resolves to the local server below whatever the type.
        $resolver = new class implements DnsResolver {
            /** @var list<int|null> */
            public array $typeRestrictions = [];

            public function resolve(string $name, ?int $typeRestriction = null, ?Cancellation $cancellation = null): array
            {
                $this->typeRestrictions[] = $typeRestriction;
                return [new DnsRecord('127.0.0.1', DnsRecord::A)];
            }

            public function query(string $name, int $type, ?Cancellation $cancellation = null): array
            {
                throw new DnsException('Not implemented');
            }
        };

        $server = listen('127.0.0.1:0');
        $port = $server->getAddress()->getPort();
        async(function () use ($server): void {
            $socket = $server->accept();
            $socket->write("HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nOK");
            $socket->end();
        })->ignore();

        $previousResolver = dnsResolver();
        dnsResolver($resolver);

        try {
            $client = new Client(['handler' => HandlerStack::create(new GuzzleHandlerAdapter())]);
            $response = $client->get("http://force-ip-resolve.test:$port/", [
                RequestOptions::FORCE_IP_RESOLVE => $forceIpResolve,
            ]);
        } finally {
            dnsResolver($previousResolver);
            $server->close();
        }

        self::assertSame('OK', (string) $response->getBody());
        self::assertSame([$dnsRecordType], $resolver->typeRestrictions);
    }

    public function testRefusedConnectionIsConnectException(): void
    {
        $server = listen('127.0.0.1:0');
        $server->close();
        $client = new Client(['handler' => new GuzzleHandlerAdapter(new DnsSocketConnector()), 'proxy' => null]);
        $this->expectException(ConnectException::class);
        $client->get("http://{$server->getAddress()}");
    }

    public function testDisconnectAfterRequest(): void
    {
        $address = $this->startServer(''); // Closes the connection without an answer.
        $client = new Client(['handler' => new GuzzleHandlerAdapter(), 'proxy' => null]);
        $class = $client->getAsync("http://$address")->otherwise(\get_class(...))->wait(); // expectException() accepts subclasses.
        $this->assertSame($this->isGuzzle8() ? Exception\NetworkException::class : ConnectException::class, $class);
    }

    public function testTransferTimeout(): void
    {
        $server = listen('127.0.0.1:0'); // Never answers.
        $client = new Client(['handler' => new GuzzleHandlerAdapter(), 'proxy' => null]);
        $this->expectException($this->isGuzzle8() ? Exception\NetworkTimeoutException::class : ConnectException::class);
        $client->get("http://{$server->getAddress()}", ['timeout' => 0.1]);
    }

    #[RequiresOperatingSystemFamily('Linux')] // Others do not let a connection time out when the queue is full.
    public function testConnectTimeout(): void
    {
        $server = \stream_socket_server('tcp://127.0.0.1:0', context: \stream_context_create(['socket' => ['backlog' => 0]]));
        $address = \stream_socket_get_name($server, false);
        $queued = \stream_socket_client("tcp://$address"); // Fills the queue.
        $client = new Client(['handler' => new GuzzleHandlerAdapter(new DnsSocketConnector()), 'proxy' => null]);
        $this->expectException($this->isGuzzle8() ? Exception\ConnectTimeoutException::class : ConnectException::class);
        $client->get("http://$address", ['connect_timeout' => 0.1]);
    }

    public function testTlsHandshakeFailureIsConnectException(): void
    {
        $address = $this->startServer(''); // Closes the connection during the TLS handshake.
        $client = new Client(['handler' => new GuzzleHandlerAdapter(), 'proxy' => null]);
        $this->expectException(ConnectException::class);
        $client->get("https://$address");
    }

    #[TestWith(["HTTP/1.1 999 Status out of range\r\n\r\n", SocketException::class])]
    #[TestWith(["HTTP/1.1 200 Invalid\nreason\r\nContent-Length: 0\r\n\r\n", \InvalidArgumentException::class])]
    public function testUnusableResponseIsRequestException(string $response, string $expectedPrevious): void
    {
        $address = $this->startServer($response);
        $client = new Client(['handler' => new GuzzleHandlerAdapter(), 'proxy' => null]);
        try {
            $client->get("http://$address");
            $this->fail('Expected a RequestException');
        } catch (RequestException $exception) {
            $this->assertInstanceOf($expectedPrevious, $exception->getPrevious());
        }
    }

    public function testUnwritableSinkIsRequestExceptionWithResponse(): void
    {
        $address = $this->startServer("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nOK");
        $client = new Client(['handler' => new GuzzleHandlerAdapter(), 'proxy' => null]);
        try {
            $client->get("http://$address", ['sink' => __DIR__]);
            $this->fail('Expected a RequestException');
        } catch (RequestException $exception) {
            $this->assertSame($this->isGuzzle8() ? ResponseException::class : RequestException::class, $exception::class);
            $this->assertStringContainsString(__DIR__, $exception->getMessage());
            $this->assertSame(200, $exception->getResponse()?->getStatusCode());
            $this->assertSame('', (string) $exception->getResponse()->getBody());
        }
    }

    public function testBrokenResponseDuringSinkWrite(): void
    {
        $address = $this->startServer("HTTP/1.1 200 OK\r\nContent-Length: 9\r\n\r\nOK");
        $client = new Client(['handler' => new GuzzleHandlerAdapter(), 'proxy' => null]);
        $exception = $client->getAsync("http://$address", ['sink' => \stream_get_meta_data($file = \tmpfile())['uri']])->otherwise(fn (\Throwable $reason) => $reason)->wait();
        $this->assertInstanceOf($this->isGuzzle8() ? Exception\ResponseTransferException::class : RequestException::class, $exception);
        $this->assertSame(200, $exception->getResponse()?->getStatusCode());
    }

    public function testUnsupportedProtocolVersionIsRejectedBeforeRequest(): void
    {
        $handler = new GuzzleHandlerAdapter();
        $request = new Request('GET', 'http://example.com', version: '3');
        $this->expectException($this->isGuzzle8() ? RequestException::class : ConnectException::class);
        $handler($request, []); // No wait(): the call itself has to throw, before anything is sent.
    }

    public function testDisallowedProtocolIsRejectedBeforeRequest(): void
    {
        $handler = new GuzzleHandlerAdapter();
        $request = new Request('GET', 'http://example.com');
        $this->expectException(RequestException::class);
        $handler($request, ['protocols' => ['https']]); // No wait(): the call itself has to throw, before anything is sent.
    }

    #[TestWith([['http', 'other']])]
    #[TestWith([[]])]
    #[TestWith(['http'])]
    public function testInvalidProtocolsOptionIsRejected(array|string $protocols): void
    {
        $handler = new GuzzleHandlerAdapter();
        $this->expectException(Exception\InvalidArgumentException::class);
        $handler(new Request('GET', 'http://example.com'), ['protocols' => $protocols]); // The Guzzle 8 client would reject it itself.
    }

    public function testProxyAuthorizationIsNotSentToDestination(): void
    {
        $server = listen('127.0.0.1:0');
        $client = new Client(['handler' => new GuzzleHandlerAdapter(), 'proxy' => null]);
        $promise = $client->getAsync("http://{$server->getAddress()}", ['headers' => ['Proxy-Authorization' => 'Basic secret']]);
        $this->assertStringNotContainsString('secret', $server->accept()->read());
        $promise->cancel();
    }

    public function testNoListBypassesProxy(): void
    {
        $address = $this->startServer("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nOK");
        $proxy = ['http' => 'ftp://example.com', 'no' => ['127.0.0.1']]; // Using this proxy would fail.
        $client = new Client(['handler' => new GuzzleHandlerAdapter(), 'proxy' => $proxy]);
        $this->assertSame(200, $client->get("http://$address")->getStatusCode());
    }

    public function testProxyIsUsedOutsideNoList(): void
    {
        $client = new Client(['handler' => new GuzzleHandlerAdapter(), 'proxy' => ['http' => 'ftp://example.com', 'no' => ['example.org']]]);
        $this->expectException($this->isGuzzle8() ? Exception\InvalidArgumentException::class : ConnectException::class);
        $client->get('http://' . $this->startServer("HTTP/1.1 200 OK\r\n\r\n")); // The server answers if the proxy is ignored.
    }

    public function testHeadersOfDecodedResponse(): void
    {
        $body = \gzencode('content');
        $address = $this->startServer("HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: " . \strlen($body) . "\r\n\r\n$body");
        $client = new Client(['handler' => new GuzzleHandlerAdapter(), 'proxy' => null]);
        $response = $client->get("http://$address");
        $this->assertSame('content', (string) $response->getBody());
        $this->assertFalse($response->hasHeader('Content-Length'));
        $this->assertSame('gzip', $response->getHeaderLine('x-encoded-content-encoding'));
        $this->assertSame((string) \strlen($body), $response->getHeaderLine('x-encoded-content-length'));
    }

    public function testMissingSinkDirectoryIsRejectedBeforeRequest(): void
    {
        $directory = __DIR__ . '/missing';
        $handler = new GuzzleHandlerAdapter();
        $request = new Request('GET', 'http://example.com');
        $this->expectException($this->isGuzzle8() ? RequestException::class : \RuntimeException::class);
        $handler($request, ['sink' => "$directory/file"]); // No wait(): the call itself has to throw, before anything is sent.
    }

    public function testClientCancellationIsRequestException(): void
    {
        $cancelledException = new CancelledException();
        $interceptor = $this->createStub(ApplicationInterceptor::class);
        $interceptor->method('request')->willThrowException($cancelledException);
        $client = new Client(['handler' => new GuzzleHandlerAdapter(interceptors: [$interceptor]), 'proxy' => null]);
        try {
            $client->get('http://example.com');
            $this->fail('Expected a RequestException');
        } catch (RequestException $exception) {
            $this->assertSame($cancelledException, $exception->getPrevious());
        }
    }

    /**
     * Starts a local server that reads one request, sends the given response and closes the connection.
     */
    private function startServer(string $response): string
    {
        $server = listen('127.0.0.1:0');
        async(function () use ($server, $response): void {
            $socket = $server->accept();
            $socket->read();
            $socket->write($response);
            $socket->end();
        })->ignore();
        return (string) $server->getAddress();
    }

    private function isGuzzle8(): bool
    {
        return ClientInterface::MAJOR_VERSION === 8;
    }
}
