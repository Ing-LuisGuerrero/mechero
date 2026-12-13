<?php

namespace App\Http\Responses;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

enum AreaRequestError: int
{
    case HttpsRequired = 400;
    case OriginMismatch = 403;
    case TokenMismatch = 419;

    public function toResponse(Request $request): Response
    {
        if (! $request->inertia() && $request->expectsJson()) {
            $response = response()->json(['message' => match ($this) {
                self::HttpsRequired => 'Area authentication requires HTTPS.',
                self::OriginMismatch => 'A same-origin request is required.',
                self::TokenMismatch => 'CSRF token mismatch.',
            }], $this->value);
        } else {
            // These checks run before normal Inertia sharing and restaurant resolution.
            Inertia::flushShared();
            Inertia::pullFlashed($request);
            $secureUrl = null;
            if ($this === self::HttpsRequired) {
                $secureUrl = $request->isMethod('GET') ? (string) $request->uri()->withScheme('https') : secure_url('/');
            }
            $response = Inertia::render('auth/request-blocked', [
                'name' => config('app.name'), 'secureUrl' => $secureUrl, 'errors' => ['request' => 'Request blocked.'],
            ])->toResponse($request)->setStatusCode($this->value);
        }

        $response->setVary(['X-Inertia', 'Accept']);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
