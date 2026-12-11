<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\AuthService;
use App\Http\Request;
use App\Http\Response;
use App\Privacy\UnlockGraceService;

final class UnlockGraceController
{
    public function __construct(private readonly AuthService $auth, private readonly UnlockGraceService $service)
    {
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireAuth($request);
        return Response::json($this->service->create($ctx, $request), 201)->withHeader('Cache-Control', 'no-store');
    }

    public function redeem(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireAuth($request);
        return Response::json($this->service->redeem($ctx, $request, (string) $params['grace_id']))->withHeader('Cache-Control', 'no-store');
    }

    public function activity(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireAuth($request);
        $this->service->activity($ctx, (string) $params['grace_id']);
        return Response::noContent();
    }

    public function revoke(Request $request): Response
    {
        $ctx = $this->auth->requireAuth($request);
        $this->service->revoke($ctx, $request);
        return Response::noContent();
    }
}
