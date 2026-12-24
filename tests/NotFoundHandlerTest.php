<?php

declare(strict_types=1);

use Componenta\Http\Middleware\NotFoundHandler;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamInterface;

describe('NotFoundHandler::handle()', function () {
    it('returns a 404 response with a JSON body describing the error', function () {
        $handler = new NotFoundHandler(new Psr17Factory());

        $response = $handler->handle(new ServerRequest('GET', '/missing'));

        expect($response->getStatusCode())->toBe(404)
            ->and($response->getHeaderLine('Content-Type'))->toBe('application/json')
            ->and(json_decode((string) $response->getBody(), associative: true))
            ->toBe(['status' => 404, 'message' => 'Not Found']);
    });

    it('completes the JSON response when the stream accepts only a few bytes at a time', function (): void {
        $body = '';
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('isWritable')->willReturn(true);
        $stream->method('write')->willReturnCallback(static function (string $bytes) use (&$body): int {
            $chunk = substr($bytes, 0, 6);
            $body .= $chunk;

            return strlen($chunk);
        });
        $factory = $this->createStub(ResponseFactoryInterface::class);
        $factory->method('createResponse')->willReturnCallback(
            static fn (int $code) => (new Psr17Factory())->createResponse($code)->withBody($stream),
        );

        $response = (new NotFoundHandler($factory))->handle(new ServerRequest('GET', '/missing'));

        expect($response->getStatusCode())->toBe(404)
            ->and($response->getHeaderLine('Content-Type'))->toBe('application/json')
            ->and($body)->toBe('{"status":404,"message":"Not Found"}');
    });

    it('does not publish an empty response when the stream makes no progress', function (): void {
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('isWritable')->willReturn(true);
        $stream->method('write')->willReturn(0);
        $factory = $this->createStub(ResponseFactoryInterface::class);
        $factory->method('createResponse')->willReturn((new Psr17Factory())->createResponse(404)->withBody($stream));

        (new NotFoundHandler($factory))->handle(new ServerRequest('GET', '/missing'));
    })->throws(RuntimeException::class);
});
