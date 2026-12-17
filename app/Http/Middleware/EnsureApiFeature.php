<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureApiFeature
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if (! config("api.features.$feature")) {
            return ApiResponse::error('feature_disabled', 'This feature is not enabled.', 403);
        }

        return $next($request);
    }
}