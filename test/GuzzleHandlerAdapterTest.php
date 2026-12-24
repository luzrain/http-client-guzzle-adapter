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
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testDisconnectAfterRequestIsConnectException(): void
    {
        $address = $this->startServer(''); // Closes the connection without an answer.
        $client = new Client(['handler' => new GuzzleHandlerAdapter(), 'proxy' => null]);
        $this->expectException(ConnectException::class);
        $client->get("http://$address");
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
            $this->assertStringContainsString(__DIR__, $exception->getMessage());
            $this->assertSame(200, $exception->getResponse()?->getStatusCode());
            $this->assertSame('', (string) $exception->getResponse()->getBody());
        }
    }

    public function testInvalidForceIpResolveIsPlainException(): void
    {
        $client = new Client(['handler' => new GuzzleHandlerAdapter(), 'proxy' => null]);
        $this->expectException(\ValueError::class);
        $client->get('http://example.com', ['force_ip_resolve' => 'v5']);
    }

    public function testInvalidSinkIsPlainException(): void
    {
        $address = $this->startServer("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nOK");
        $client = new Client(['handler' => new GuzzleHandlerAdapter(), 'proxy' => null]);
        $this->expectException(\InvalidArgumentException::class);
        $client->get("http://$address", ['sink' => 123]);
    }

    public function testUnsupportedProxySchemeIsConnectException(): void
    {
        $client = new Client(['handler' => new GuzzleHandlerAdapter(), 'proxy' => 'ftp://example.com']);
        $this->expectException(ConnectException::class);
        $client->get('http://example.com');
    }

    public function testMissingSinkDirectoryIsPlainExceptionBeforeRequest(): void
    {
        $directory = __DIR__ . '/missing';
        $handler = new GuzzleHandlerAdapter();
        $request = new Request('GET', 'http://example.com');
        $this->expectException(\RuntimeException::class);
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
}
