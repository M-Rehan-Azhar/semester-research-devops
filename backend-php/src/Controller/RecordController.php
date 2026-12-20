<?php

declare(strict_types=1);

namespace App\Controller;

use App\Auth\AuthService;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Model\InputValidator;
use App\Model\ViralityService;
use App\Repository\CatalogRepository;
use App\Repository\RecordRepository;

/**
 * Saved predictions. The server always re-runs the model on the submitted
 * inputs; a client can never store a result it computed itself.
 */
final class RecordController
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly RecordRepository $records,
        private readonly CatalogRepository $catalog,
        private readonly InputValidator $validator,
        private readonly ViralityService $service,
    ) {
    }

    public function index(Request $request): Response
    {
        $user = $this->auth->requireUser($request);
        return Response::json(['items' => $this->records->listFor($user['id'])]);
    }

    public function store(Request $request): Response
    {
        $user = $this->auth->requireUser($request);
        $body = $request->jsonObject();
        if ($body === null) {
            throw HttpException::make(400, 'Expected a JSON object');
        }
        $input = $body['input'] ?? null;
        $record = $this->validator->validate(is_array($input) && !array_is_list($input) ? $input : null);
        $postId = $body['catalog_post_id'] ?? null;
        if ($postId !== null && (!is_int($postId) || $this->catalog->find($postId) === null)) {
            throw new HttpException(422, ['error' => 'Unknown catalog post', 'fields' => ['catalog_post_id' => 'not found']]);
        }
        $title = is_string($body['title'] ?? null) ? trim($body['title']) : '';
        if (mb_strlen($title) > 120) {
            throw new HttpException(422, ['error' => 'Title too long', 'fields' => ['title' => 'at most 120 characters']]);
        }
        if ($title === '') {
            $title = sprintf('%s %s post', $record['platform'], $record['topic']);
        }
        $result = $this->service->predict($record);
        if ($postId !== null) {
            $result['actual_outcome'] = $this->catalog->find($postId)['outcome'] ?? null;
        }
        $saved = $this->records->create($user['id'], $title, $postId, $record, $result, $this->service->card()->version());
        return Response::json($saved, 201);
    }

    /** @param array<string, int> $params */
    public function show(Request $request, array $params): Response
    {
        $user = $this->auth->requireUser($request);
        $record = $this->records->find($user['id'], $params['id']);
        return $record === null ? throw HttpException::make(404, 'Record not found') : Response::json($record);
    }

    /** @param array<string, int> $params */
    public function destroy(Request $request, array $params): Response
    {
        $user = $this->auth->requireUser($request);
        if (!$this->records->delete($user['id'], $params['id'])) {
            throw HttpException::make(404, 'Record not found');
        }
        return Response::noContent();
    }
}
