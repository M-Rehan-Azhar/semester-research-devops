<?php

declare(strict_types=1);

namespace App;

use App\Auth\AuthService;
use App\Controller\ApiController;
use App\Controller\AuthController;
use App\Controller\CatalogController;
use App\Controller\RecordController;
use App\Database\Database;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Model\InputValidator;
use App\Model\MlServiceClient;
use App\Model\ModelCard;
use App\Model\ScoringClient;
use App\Model\ViralityService;
use App\Repository\CatalogRepository;
use App\Repository\RecordRepository;

/** Wires configuration, services and routes together. */
final class Bootstrap
{
    public static function kernel(?Config $config = null, ?ScoringClient $models = null): Kernel
    {
        // Round-trip-exact floats in JSON regardless of the local php.ini.
        ini_set('serialize_precision', '-1');
        $config ??= Config::load();
        $models ??= new MlServiceClient($config->get('ML_SERVICE_URL'), $config->get('ML_SERVICE_TOKEN'),
            (float) $config->int('ML_SERVICE_TIMEOUT'));
        $card = ModelCard::fromFile($config->path('MODEL_CARD_PATH'));
        $db = new Database($config->path('DB_PATH'));
        $service = new ViralityService($card, $models);
        $validator = new InputValidator($card);
        $auth = new AuthService($db, max(1, $config->int('TOKEN_TTL_HOURS')));
        $catalog = new CatalogRepository($config->path('CATALOG_PATH'));

        $api = new ApiController($service, $validator, $models);
        $authC = new AuthController($auth);
        $records = new RecordController($auth, new RecordRepository($db), $catalog, $validator, $service);
        $catalogC = new CatalogController($catalog);

        $r = new Router();
        $r->add('GET', '/health', fn (): Response => $api->health());
        $r->add('GET', '/api/health', fn (): Response => $api->health());
        $r->add('GET', '/api/schema', fn (): Response => $api->schema());
        $r->add('GET', '/api/model-card', fn (): Response => $api->modelCard());
        $r->add('POST', '/api/predict', fn (Request $q): Response => $api->predict($q));
        $r->add('POST', '/api/plan', fn (Request $q): Response => $api->plan($q));
        $r->add('POST', '/api/auth/register', fn (Request $q): Response => $authC->register($q));
        $r->add('POST', '/api/auth/login', fn (Request $q): Response => $authC->login($q));
        $r->add('GET', '/api/auth/me', fn (Request $q): Response => $authC->me($q));
        $r->add('POST', '/api/auth/logout', fn (Request $q): Response => $authC->logout($q));
        $r->add('GET', '/api/catalog', fn (Request $q): Response => $catalogC->index($q));
        $r->add('GET', '/api/catalog/{id}', fn (Request $q, array $p): Response => $catalogC->show($q, $p));
        $r->add('GET', '/api/records', fn (Request $q): Response => $records->index($q));
        $r->add('POST', '/api/records', fn (Request $q): Response => $records->store($q));
        $r->add('GET', '/api/records/{id}', fn (Request $q, array $p): Response => $records->show($q, $p));
        $r->add('DELETE', '/api/records/{id}', fn (Request $q, array $p): Response => $records->destroy($q, $p));

        return new Kernel($r, $config->list('CORS_ORIGINS'));
    }
}
