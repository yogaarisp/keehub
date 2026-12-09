<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyAgentApiKey
{
    /**
     * Validate Authorization Bearer token or X-API-Key header against configured agent API key.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $configuredKey = trim((string) config('services.keehub_agent.api_key', ''));
        $providedKey = trim((string) ($request->bearerToken() ?: $request->header('X-API-Key', '')));

        if ($configuredKey === '' || $providedKey === '' || ! hash_equals($configuredKey, $providedKey)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Invalid or missing Agent API key.',
                'data' => null,
                'meta' => (object) [],
            ], 401);
        }

        return $next($request);
    }
}
