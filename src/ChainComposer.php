<?php

declare(strict_types=1);

namespace Componenta\Http\Middleware;

use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Folds a middleware list into a {@see RequestHandlerInterface} chain rooted
 * at the given terminal handler.
 *
 * Builds the chain right-to-left for FIFO execution. Pipeline::process()
 * skips the first middleware because it invokes it directly. If no layers
 * remain, the terminal is returned unchanged.
 *
 * @internal
 */
final class ChainComposer
{
    /**
     * @param list<MiddlewareInterface> $middlewares
     */
    public static function compose(
        array $middlewares,
        RequestHandlerInterface $terminal,
        bool $skipFirst = false,
    ): RequestHandlerInterface {
        $handler = $terminal;
        $first = $skipFirst ? 1 : 0;

        for ($i = count($middlewares) - 1; $i >= $first; $i--) {
            $handler = new MiddlewareHandler($middlewares[$i], $handler);
        }

        return $handler;
    }
}
