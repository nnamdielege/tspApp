<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The driver app API is for drivers only; admins use the web app. */
class EnsureDriver
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->isDriver()) {
            return response()->json(['code' => 'drivers_only', 'message' => 'This app is for drivers only.'], 403);
        }

        return $next($request);
    }
}
