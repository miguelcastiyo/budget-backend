<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\AuthService;
use App\Auth\PasskeyService;
use App\Http\Request;
use App\Http\Response;

final class PasskeyController
{
    public function __construct(private readonly AuthService $auth, private readonly PasskeyService $service)
    {
    }

    public function signInOptions(Request $request): Response
    {
        return Response::json($this->service->signInOptions())->withHeader('Cache-Control', 'no-store');
    }

    public function signIn(Request $request): Response
    {
        return $this->service->signIn($request, $request->json());
    }

    public function list(Request $request): Response
    {
        return Response::json($this->service->list($this->auth->requireAuth($request)));
    }

    public function registrationOptions(Request $request): Response
    {
        return Response::json($this->service->registrationOptions($this->auth->requireAuth($request)))->withHeader('Cache-Control', 'no-store');
    }

    public function registrationComplete(Request $request): Response
    {
        $ctx = $this->auth->requireAuth($request);
        return Response::json($this->service->registrationComplete($ctx, $request, $request->json()), 201);
    }

    public function reauthOptions(Request $request): Response
    {
        return Response::json($this->service->reauthOptions($this->auth->requireAuth($request)))->withHeader('Cache-Control', 'no-store');
    }

    public function delete(Request $request, array $params): Response
    {
        $this->service->delete($this->auth->requireAuth($request), $request, (string) $params['passkey_id']);
        return Response::noContent();
    }
}
