<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\Request;
use App\Http\Response;
use App\Model\Features;
use App\Model\InputValidator;
use App\Model\ScoringClient;
use App\Model\ViralityService;
use Throwable;

/** Health, schema, model card, prediction and posting-planner endpoints. */
final class ApiController
{
    public function __construct(
        private readonly ViralityService $service,
        private readonly InputValidator $validator,
        private readonly ScoringClient $models,
    ) {
    }

    public function health(): Response
    {
        try {
            $ml = $this->models->health();
            $mlStatus = ['status' => $ml['status'] ?? 'unknown', 'model_version' => $ml['model_version'] ?? null];
        } catch (Throwable) {
            $mlStatus = ['status' => 'unreachable'];
        }
        $card = $this->service->card();
        return Response::json([
            'status' => $mlStatus['status'] === 'ok' ? 'ok' : 'degraded',
            'service' => 'backend-php',
            'php' => PHP_VERSION,
            'model_version' => $card->version(),
            'heads' => $card->headNames(),
            'features' => count(Features::INPUT),
            'ml_service' => $mlStatus,
        ]);
    }

    public function schema(): Response
    {
        $card = $this->service->card();
        $thresholds = [];
        foreach ($card->headNames() as $head) {
            $thresholds[$head] = $card->threshold($head);
        }
        return Response::json(['features' => Features::INPUT, 'schema' => $card->schema(), 'thresholds' => $thresholds]);
    }

    public function modelCard(): Response
    {
        return Response::json($this->service->card()->publicCard());
    }

    public function predict(Request $request): Response
    {
        $record = $this->validator->validate($request->jsonObject());
        return Response::json($this->service->predict($record));
    }

    public function plan(Request $request): Response
    {
        $record = $this->validator->validate($request->jsonObject());
        return Response::json($this->service->plan($record));
    }
}
