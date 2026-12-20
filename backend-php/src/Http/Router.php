<?php

declare(strict_types=1);

namespace App\Http;

use Closure;

/** Minimal method + path router with {param} placeholders (integers only). */
final class Router
{
    /** @var list<array{string, string, Closure(Request, array<string, int>): Response}> */
    private array $routes = [];

    /** @param Closure(Request, array<string, int>): Response $handler */
    public function add(string $method, string $pattern, Closure $handler): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>\d+)', $pattern) . '$#';
        $this->routes[] = [$method, $regex, $handler];
    }

    public function dispatch(Request $request): Response
    {
        $allowed = [];
        foreach ($this->routes as [$method, $regex, $handler]) {
            if (preg_match($regex, rtrim($request->path, '/') ?: '/', $m) !== 1) {
                continue;
            }
            if ($method !== $request->method) {
                $allowed[] = $method;
                continue;
            }
            $params = [];
            foreach ($m as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = (int) $value;
                }
            }
            return $handler($request, $params);
        }
        if ($allowed !== []) {
            throw new HttpException(405, ['error' => 'Method not allowed', 'allowed' => $allowed]);
        }
        throw HttpException::make(404, 'Not found');
    }
}
