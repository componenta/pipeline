<?php

declare(strict_types=1);

namespace Componenta\Http\Middleware\Benchmarks;

use ArrayObject;
use Componenta\Http\Middleware\Pipeline;
use Componenta\Http\Middleware\PipelineInterface;
use LogicException;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PhpBench\Attributes as Bench;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Bench\BeforeMethods('setUp')]
#[Bench\ParamProviders('provideSizes')]
#[Bench\Revs(1000)]
#[Bench\Iterations(5)]
final class PipelineBench
{
    /** @var list<MiddlewareInterface> */
    private array $middlewares;
    private RequestHandlerInterface $terminal;
    private RequestHandlerInterface $processTerminal;
    private ServerRequestInterface $request;
    private Pipeline $warm;

    /** @return iterable<string, array{size: int}> */
    public function provideSizes(): iterable
    {
        foreach ([0, 1, 10, 50] as $size) {
            yield (string) $size => ['size' => $size];
        }
    }

    /** @param array{size: int} $params */
    public function setUp(array $params): void
    {
        $size = $params['size'];
        $this->request = new ServerRequest('GET', '/');
        $this->verifyWorkload($size);

        $middleware = new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request);
            }
        };
        $this->middlewares = array_fill(0, $size, $middleware);
        $this->warm = new Pipeline($this->middlewares, $this->terminal);
        $this->warm->handle($this->request);
    }

    public function benchConstruct(): Pipeline
    {
        return new Pipeline($this->middlewares, $this->terminal);
    }

    public function benchColdHandle(): ResponseInterface
    {
        return (new Pipeline($this->middlewares, $this->terminal))->handle($this->request);
    }

    public function benchWarmHandle(): ResponseInterface
    {
        return $this->warm->handle($this->request);
    }

    public function benchProcess(): ResponseInterface
    {
        return $this->warm->process($this->request, $this->processTerminal);
    }

    public function benchPipeBatch(): PipelineInterface
    {
        return $this->warm->pipe($this->middlewares);
    }

    private function verifyWorkload(int $size): void
    {
        /** @var ArrayObject<int, int> $trace */
        $trace = new ArrayObject();
        $fallback = new Response(204);
        $processResult = new Response(205);
        $terminal = new class($fallback, $trace) implements RequestHandlerInterface {
            public function __construct(private ResponseInterface $response, public ?ArrayObject $trace) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->trace?->append($this->response->getStatusCode());

                return $this->response;
            }
        };
        $processTerminal = new $terminal($processResult, $trace);
        $this->terminal = $terminal;
        $this->processTerminal = $processTerminal;

        $expectedOrder = [];
        $this->middlewares = [];
        for ($position = 0; $position < $size; ++$position) {
            $expectedOrder[] = $position;
            $this->middlewares[] = new class($position, $trace) implements MiddlewareInterface {
                public function __construct(private int $position, private ArrayObject $trace) {}

                public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
                {
                    $this->trace->append($this->position);

                    return $handler->handle($request);
                }
            };
        }
        $this->warm = new Pipeline($this->middlewares, $this->terminal);

        $verify = static function (callable $run, ResponseInterface $response, array $order) use ($trace): void {
            $trace->exchangeArray([]);
            if ($run() !== $response || $trace->getArrayCopy() !== [...$order, $response->getStatusCode()]) {
                throw new LogicException('Unexpected response or middleware execution order.');
            }
        };
        $verify(fn () => $this->benchConstruct()->handle($this->request), $fallback, $expectedOrder);
        $verify($this->benchColdHandle(...), $fallback, $expectedOrder);
        $verify($this->benchWarmHandle(...), $fallback, $expectedOrder);
        $verify($this->benchProcess(...), $processResult, $expectedOrder);
        $copy = $this->benchPipeBatch();
        if ($copy === $this->warm) {
            throw new LogicException('Piping must return a new pipeline.');
        }
        $verify(fn () => $copy->handle($this->request), $fallback, [...$expectedOrder, ...$expectedOrder]);
        $verify($this->benchWarmHandle(...), $fallback, $expectedOrder);
        $terminal->trace = $processTerminal->trace = null;
    }
}
