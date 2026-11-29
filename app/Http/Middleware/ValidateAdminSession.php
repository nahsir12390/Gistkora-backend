<?php

namespace App\Http\Middleware;

use App\Models\Administrator;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class ValidateAdminSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('admin');
        $actor = $guard->user();
        $fingerprint = $request->session()->get('admin.fingerprint');
        if (! $actor instanceof Administrator || ! is_string($fingerprint) || ! hash_equals($actor->sessionFingerprint(), $fingerprint)) {
            $guard->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            abort(403);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
