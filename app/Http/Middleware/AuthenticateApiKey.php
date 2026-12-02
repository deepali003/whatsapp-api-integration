<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiKey
{
    /**
     * Protect internal API endpoints using a configured Bearer token or X-API-Key header.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $configuredToken = (string) config('services.whatsapp.api_access_token', '');
        if (trim($configuredToken) === '') {
            return response()->json([
                'success' => false,
                'error' => [
                    'category' => 'configuration_error',
                    'message' => 'API access protection is not configured. Set WHATSAPP_API_ACCESS_TOKEN in .env.',
                ],
            ], 503);
        }

        $providedToken = $request->bearerToken() ?: (string) $request->header('X-API-Key', '');

        if ($providedToken === '' || ! hash_equals($configuredToken, $providedToken)) {
            return response()->json([
                'success' => false,
                'error' => [
                    'category' => 'unauthorized',
                    'message' => 'Unauthorized. Provide a valid Bearer token or X-API-Key header.',
                ],
            ], 401);
        }

        return $next($request);
    }
}
