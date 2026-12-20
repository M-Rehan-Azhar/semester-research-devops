<?php

declare(strict_types=1);

namespace App\Controller;

use App\Auth\AuthService;
use App\Http\Request;
use App\Http\Response;

final class AuthController
{
    public function __construct(private readonly AuthService $auth)
    {
    }

    public function register(Request $request): Response
    {
        return Response::json($this->auth->register($request->jsonObject()), 201);
    }

    public function login(Request $request): Response
    {
        return Response::json($this->auth->login($request->jsonObject()));
    }

    public function me(Request $request): Response
    {
        return Response::json(['user' => $this->auth->requireUser($request)]);
    }

    public function logout(Request $request): Response
    {
        $this->auth->requireUser($request);
        $this->auth->logout($request);
        return Response::noContent();
    }
}
