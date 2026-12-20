<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Repository\CatalogRepository;

final class CatalogController
{
    public function __construct(private readonly CatalogRepository $catalog)
    {
    }

    public function index(Request $request): Response
    {
        $filters = [];
        foreach (['platform', 'topic', 'media_type'] as $key) {
            $filters[$key] = substr($request->query[$key] ?? '', 0, 40);
        }
        return Response::json($this->catalog->search($filters,
            $request->queryInt('page', 1, 1, 10_000), $request->queryInt('per_page', 20, 1, 100)));
    }

    /** @param array<string, int> $params */
    public function show(Request $request, array $params): Response
    {
        $post = $this->catalog->find($params['id']);
        return $post === null ? throw HttpException::make(404, 'Catalog post not found') : Response::json($post);
    }
}
