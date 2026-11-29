<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RestrictMobileSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()->currentAccessToken();
        $restricted = ! $request->user()->isActive() || ($token?->can('safety-only') && ! $token->can('account'));
        abort_if($restricted && ! $request->routeIs('safety.*'), 403);

        return $next($request);
    }
}
