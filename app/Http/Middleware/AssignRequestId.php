<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $incoming = (string) $request->header('X-Request-Id');
        $id = Str::isUuid($incoming) ? $incoming : (string) Str::uuid();

        // Context is added to every log line and carried into queued jobs.
        Context::add('request_id', $id);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $id);

        if ($response->getStatusCode() === 429) {
            Log::channel('security')->warning('Rate limit hit', [
                'route' => $request->route()?->uri(),
                'user_id' => Auth::hasUser() ? Auth::id() : null,
                'ip' => $request->ip(),
            ]);
        }

        return $response;
    }
}
