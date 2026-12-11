<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Utils\Request;
use App\Utils\Response;
use InvalidArgumentException;

/**
 * Executes a FIFO chain of MiddlewareInterface instances around a target handler.
 */
final class MiddlewarePipeline
{
    /** @var MiddlewareInterface[] */
    private array $middlewares = [];

    /**
     * @param MiddlewareInterface[] $middlewares
     */
    public function __construct(array $middlewares = [])
    {
        foreach ($middlewares as $middleware) {
            $this->add($middleware);
        }
    }

    public function add(MiddlewareInterface $middleware): self
    {
        $this->middlewares[] = $middleware;
        return $this;
    }

    /**
     * @return MiddlewareInterface[]
     */
    public function all(): array
    {
        return $this->middlewares;
    }

    /**
     * Validate an external list of middleware instances before execution.
     *
     * @param array<int, mixed> $middlewares
     * @return MiddlewareInterface[]
     */
    public static function validateList(array $middlewares): array
    {
        $validated = [];
        foreach ($middlewares as $middleware) {
            if (!$middleware instanceof MiddlewareInterface) {
                throw new InvalidArgumentException('Every middleware item must implement MiddlewareInterface.');
            }
            $validated[] = $middleware;
        }

        return $validated;
    }

    /**
     * Run the pipeline and pass the forwarded request to $destination.
     *
     * @param callable(Request): Response $destination
     */
    public function process(Request $request, callable $destination): Response
    {
        $pipeline = array_reduce(
            array_reverse($this->middlewares),
            static function (callable $next, MiddlewareInterface $middleware): callable {
                return static fn (Request $currentRequest): Response => $middleware->handle($currentRequest, $next);
            },
            $destination
        );

        return $pipeline($request);
    }
}
