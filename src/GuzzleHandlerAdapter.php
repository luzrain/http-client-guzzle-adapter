<?php

declare(strict_types=1);

namespace Amp\Http\Client\GuzzleAdapter;

use Amp\ByteStream\StreamException;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Dns\DnsException;
use Amp\File\File;
use Amp\File\FilesystemException;
use Amp\Http\Client\ApplicationInterceptor;
use Amp\Http\Client\HttpException;
use Amp\Http\Client\Psr7\PsrAdapter;
use Amp\Http\Client\Response;
use Amp\Http\Client\SocketException;
use Amp\Http\Client\TimeoutException;
use Amp\Socket\SocketConnector;
use Amp\Socket\SocketException as ConnectionException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\InvalidArgumentException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\RequestFactoryInterface as PsrRequestFactory;
use Psr\Http\Message\RequestInterface as PsrRequest;
use Psr\Http\Message\ResponseFactoryInterface as PsrResponseFactory;
use Psr\Http\Message\ResponseInterface as PsrResponse;
use Psr\Http\Message\StreamInterface as PsrStream;
use function Amp\async;
use function Amp\ByteStream\pipe;
use function Amp\delay;
use function Amp\File\openFile;

/**
 * Handler for guzzle which uses amphp/http-client.
 */
final class GuzzleHandlerAdapter
{
    private readonly HttpClientBuilder $httpClientBuilder;

    /** @var \WeakMap<PsrStream, DeferredCancellation> */
    private \WeakMap $deferredCancellations;

    private PsrAdapter $psrAdapter;

    /**
     * @param array<ApplicationInterceptor> $interceptors
     */
    public function __construct(SocketConnector|null $connector = null, array $interceptors = [])
    {
        $this->httpClientBuilder = new HttpClientBuilder($connector, $interceptors);

        /** @var \WeakMap<PsrStream, DeferredCancellation> */
        $this->deferredCancellations = new \WeakMap();

        $this->psrAdapter = new PsrAdapter(
            new class implements PsrRequestFactory {
                #[\Override]
                public function createRequest(string $method, $uri): GuzzleRequest
                {
                    return new GuzzleRequest($method, $uri);
                }
            },
            new class implements PsrResponseFactory {
                #[\Override]
                public function createResponse(int $code = 200, string $reasonPhrase = ''): GuzzleResponse
                {
                    return new GuzzleResponse($code, reason: $reasonPhrase);
                }
            },
        );
    }

    public function __invoke(PsrRequest $request, array $options): PromiseInterface
    {
        if (!\in_array($request->getProtocolVersion(), ['1.0', '1.1', '2', '2.0'], true)) {
            $message = \sprintf('HTTP/%s is not supported by the AMPHP handler.', $request->getProtocolVersion());
            throw \class_exists(ResponseException::class) ? new RequestException($message, $request) : new ConnectException($message, $request);
        }

        $protocols = $options[RequestOptions::PROTOCOLS] ?? ['http', 'https'];
        if (!\is_array($protocols) || $protocols === [] || \array_any($protocols, fn ($protocol) => !\in_array($protocol, ['http', 'https'], true))) {
            throw new InvalidArgumentException('protocols must be a non-empty array of "http" and/or "https"');
        }
        if (!\in_array($request->getUri()->getScheme(), $protocols, true)) {
            throw new RequestException(\sprintf('The scheme "%s" is not allowed by the protocols request option', $request->getUri()->getScheme()), $request);
        }

        if (isset($options['curl']) && !empty($options['curl'])) {
            throw new \RuntimeException('Cannot provide curl options when using AMP backend!');
        }

        $sink = $options[RequestOptions::SINK] ?? null;
        if (\is_string($sink) && !\is_dir(\dirname($sink))) {
            $message = \sprintf('Directory %s does not exist for sink value of %s', \dirname($sink), $sink);
            throw \class_exists(ResponseException::class) ? new RequestException($message, $request) : new \RuntimeException($message); // Guzzle 8 or 7
        }

        $deferredCancellation = new DeferredCancellation();
        $cancellation = $deferredCancellation->getCancellation();
        $future = async(function () use ($request, $options, $cancellation): PsrResponse {
            if (isset($options[RequestOptions::DELAY])) {
                delay($options[RequestOptions::DELAY] * 0.001, cancellation: $cancellation);
            }

            $ampRequest = $this->psrAdapter->fromPsrRequest($request);
            $ampRequest->removeHeader('Proxy-Authorization'); // Meant for a proxy, the destination must not see it
            $ampRequest->setTransferTimeout((float) ($options[RequestOptions::TIMEOUT] ?? 0));
            $ampRequest->setInactivityTimeout((float) ($options[RequestOptions::TIMEOUT] ?? 0));
            $ampRequest->setTcpConnectTimeout((float) ($options[RequestOptions::CONNECT_TIMEOUT] ?? 60));

            if (null !== $ampProtocols = $options['amp']['protocols'] ?? null) {
                $ampRequest->setProtocolVersions($ampProtocols);
            }

            if (null !== $ampBodySizeLimit = $options['amp']['body_size_limit'] ?? null) {
                $ampRequest->setBodySizeLimit($ampBodySizeLimit);
            }

            if (null !== $ampHeaderSizeLimit = $options['amp']['header_size_limit'] ?? null) {
                $ampRequest->setHeaderSizeLimit($ampHeaderSizeLimit);
            }

            $client = $this->httpClientBuilder->getClient($ampRequest, $options);
            $response = $client->request($ampRequest, $cancellation);

            if (isset($options[RequestOptions::SINK])) {
                $file = $options[RequestOptions::SINK];
                if (!\is_string($file)) {
                    throw new \InvalidArgumentException('Only a file name can be provided as sink!');
                }

                try {
                    $fileStream = $this->pipeResponseToFile($response, $file, $cancellation);
                } catch (FilesystemException|StreamException $exception) {
                    $response->setBody(''); // The rejection cancels the request, the original body cannot be read then
                    $exceptionClass = \class_exists(ResponseException::class) ? ResponseException::class : RequestException::class; // Guzzle 8 or 7
                    if ($exception->getPrevious() instanceof HttpException && \class_exists(ResponseTransferException::class)) {
                        $exceptionClass = ResponseTransferException::class; // The response broke off, the file is fine
                    }
                    throw new $exceptionClass(
                        message: \sprintf('Failed streaming body to file "%s": %s', $file, $exception->getMessage()),
                        request: $request,
                        response: $this->psrAdapter->toPsrResponse($response),
                        previous: $exception,
                    );
                }

                $response->setBody($fileStream);
            }

            try {
                return $this->psrAdapter->toPsrResponse($response);
            } catch (\InvalidArgumentException $exception) { // The server sent a header that Guzzle does not accept
                throw new RequestException(message: $exception->getMessage(), request: $request, previous: $exception);
            }
        });

        $future->ignore();

        /** @psalm-suppress UndefinedVariable Using $promise reference in definition expression. */
        $promise = new Promise(
            function () use (&$promise, $future, $cancellation, $deferredCancellation, $request): void {
                if ($deferredCancellation->isCancelled()) {
                    return;
                }

                try {
                    $response = $future->await();

                    // Prevent destruction of the DeferredCancellation until the response body is destroyed
                    $this->deferredCancellations[$response->getBody()] = $deferredCancellation;

                    $promise->resolve($response);
                } catch (CancelledException $e) {
                    if (!$cancellation->isRequested()) {
                        $promise->reject(new RequestException(message: $e->getMessage(), request: $request, previous: $e));
                    }
                } catch (\Error|\LogicException|RequestException $e) {
                    $promise->reject($e);
                } catch (\Throwable $e) {
                    if ($e instanceof TimeoutException) {
                        $class = \class_exists(NetworkTimeoutException::class) ? NetworkTimeoutException::class : ConnectException::class;
                        $e = new $class($e->getMessage(), $request, $e);
                    } elseif ($e->getPrevious()?->getPrevious() instanceof DnsException) {
                        // Wrap DNS resolution exception to ConnectException
                        $e = new ConnectException($e->getPrevious()?->getMessage() ?? '', $request, $e);
                    } elseif ($e instanceof SocketException && ($e->getPrevious() === null || $e->getPrevious() instanceof StreamException)) {
                        // Any other cause means that the server did answer, but not with a usable response
                        $class = match (true) { // The first two exist in Guzzle 8 only
                            !$e->getPrevious() instanceof ConnectionException && \class_exists(NetworkException::class) => NetworkException::class,
                            // The retrying connector keeps the reason only in its message
                            \str_contains($e->getPrevious()?->getMessage() ?? '', 'timeout exceeded') && \class_exists(ConnectTimeoutException::class) => ConnectTimeoutException::class,
                            default => ConnectException::class,
                        };
                        $e = new $class($e->getMessage(), $request, $e);
                    } elseif ($e instanceof \RuntimeException && $e->getCode() === 0x70726F78) {
                        // Thrown by HttpClientBuilder for an unsupported proxy scheme
                        $e = \class_exists(ResponseException::class) ? new InvalidArgumentException($e->getMessage(), previous: $e) : new ConnectException($e->getMessage(), $request, $e);
                    } else {
                        $e = new RequestException(message: $e->getMessage(), request: $request, previous: $e);
                    }

                    $promise->reject($e);
                }
            },
            $deferredCancellation->cancel(...),
        );

        return $promise;
    }

    private function pipeResponseToFile(Response $response, string $filename, Cancellation $cancellation): File
    {
        if (!\interface_exists(File::class)) {
            throw new \RuntimeException('Please require amphp/file to use the sink option!');
        }

        $file = openFile($filename, 'w');
        pipe($response->getBody(), $file, $cancellation);
        $file->seek(0);

        return $file;
    }
}
