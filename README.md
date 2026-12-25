# amphp/http-client-guzzle-adapter

![PHP 8.4 or later](https://img.shields.io/badge/PHP-%3E%3D8.4-777bb3.svg)
[![MIT license](https://img.shields.io/badge/License-MIT-374151.svg)](LICENSE)

AMPHP is a collection of event-driven libraries for PHP designed with fibers and concurrency in mind.
This package provides an adapter for Guzzle 7 to allow using [`amphp/http-client`](https://github.com/amphp/http-client) as the underlying HTTP transport, providing interoperability between libraries requiring Guzzle and libraries or applications built with AMPHP.

> [!NOTE]
> Differences from the original [amphp/http-client-guzzle-adapter](https://github.com/amphp/http-client-guzzle-adapter):
> - The GuzzleHandlerAdapter constructor now accepts a SocketConnector instead of a DelegateHttpClient. The underlying HTTP client is now built internally. This change addresses an issue in the original design, where passing a preconfigured DelegateHttpClient was misleading: if additional Guzzle options were specified in a request, a completely new internal client would be created anyway, effectively ignoring the preconfigured one.
> - Added `amp.body_size_limit` and `amp.header_size_limit` options.
> - Implemented the `decode_content` guzzle option which is active by default.
> - Implemented the `protocols` guzzle option.
> - All Amp\Http\Client exceptions are now wrapped in GuzzleException to ensure compatibility with Guzzle clients that expect Guzzle exception handling

## Usage

Set the Guzzle handler as shown below to use AMPHP's HTTP Client as the request handler for Guzzle HTTP requests. This allows libraries relying on a Guzzle HTTP client to be used within an async application built upon AMPHP.

```php
<?php

use Amp\Http\Client\GuzzleAdapter\GuzzleHandlerAdapter;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;

$client = new Client([
    'handler' => HandlerStack::create(new GuzzleHandlerAdapter()),
]);
```

## Examples

More extensive code examples reside in the [`examples`](./examples) directory.

## Security

If you discover any security related issues, please use the private security issue reporter instead of using the public issue tracker.

## License

The MIT License (MIT). Please see [`LICENSE`](./LICENSE) for more information.
