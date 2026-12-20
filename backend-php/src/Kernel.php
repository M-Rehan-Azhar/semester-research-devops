<?php

declare(strict_types=1);

namespace App;

use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use JsonException;
use Throwable;

/** Turns a Request into a Response: CORS, routing, JSON error handling. */
final class Kernel
{
    /** @param list<string> $corsOrigins */
    public function __construct(private readonly Router $router, private readonly array $corsOrigins)
    {
    }

    public function handle(Request $request): Response
    {
        if ($request->method === 'OPTIONS') {
            return $this->cors($request, Response::noContent());
        }
        try {
            $response = $this->router->dispatch($request);
        } catch (HttpException $e) {
            $response = Response::json($e->body, $e->status);
        } catch (JsonException) {
            $response = Response::json(['error' => 'Invalid JSON'], 400);
        } catch (Throwable $e) {
            error_log(sprintf('[backend-php] %s: %s in %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
            $response = Response::json(['error' => 'Internal server error'], 500);
        }
        return $this->cors($request, $response);
    }

    private function cors(Request $request, Response $response): Response
    {
        $origin = $request->header('origin');
        if ($origin !== null && in_array($origin, $this->corsOrigins, true)) {
            $response->withHeader('Access-Control-Allow-Origin', $origin)
                ->withHeader('Vary', 'Origin')
                ->withHeader('Access-Control-Allow-Methods', 'GET, POST, DELETE, OPTIONS')
                ->withHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization')
                ->withHeader('Access-Control-Max-Age', '600');
        }
        return $response->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
