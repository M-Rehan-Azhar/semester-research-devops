<?php

declare(strict_types=1);

namespace App\Model;

use App\Http\HttpException;

/** HTTP client for the internal ml-service (PHP streams; no extra extensions needed). */
final class MlServiceClient implements ScoringClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $token = '',
        private readonly float $timeout = 30.0,
    ) {
    }

    public function score(array $heads, array $rows): array
    {
        $body = $this->request('POST', '/v1/score', ['heads' => $heads, 'features' => Features::MODEL, 'rows' => $rows]);
        /** @var array<string, list<float>> $scores */
        $scores = $body['scores'] ?? throw $this->bad('missing scores');
        return $scores;
    }

    public function shap(array $heads, array $row): array
    {
        $body = $this->request('POST', '/v1/shap', ['heads' => $heads, 'features' => Features::MODEL, 'row' => $row]);
        $out = [];
        /** @var array<string, array{contributions: list<float>}> $shap */
        $shap = $body['shap'] ?? throw $this->bad('missing shap');
        foreach ($shap as $head => $values) {
            $out[$head] = $values['contributions'];
        }
        return $out;
    }

    public function health(): array
    {
        return $this->request('GET', '/health');
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload = null): array
    {
        $headers = ['Accept: application/json'];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($this->token !== '') {
            $headers[] = 'X-Internal-Token: ' . $this->token;
        }
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $payload === null ? '' : json_encode($payload, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
            'timeout' => $this->timeout,
            'ignore_errors' => true,
        ]]);
        $raw = @file_get_contents(rtrim($this->baseUrl, '/') . $path, false, $context);
        if ($raw === false) {
            throw new HttpException(503, ['error' => 'Model service unavailable']);
        }
        $status = 0;
        $responseHeaders = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])   // PHP >= 8.4
            : $http_response_header;
        foreach ($responseHeaders as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        $decoded = json_decode($raw, true);
        if ($status !== 200 || !is_array($decoded)) {
            throw $this->bad('HTTP ' . $status . ' ' . substr($raw, 0, 200));
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function bad(string $detail): HttpException
    {
        error_log('ml-service error: ' . $detail);
        return new HttpException(502, ['error' => 'Model service returned an invalid response']);
    }
}
