<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyWhatsAppWebhookSignature
{
    /**
     * Verify Meta's X-Hub-Signature-256 HMAC SHA-256 header against the raw request body.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $appSecret = (string) config('services.whatsapp.app_secret', '');
        if (trim($appSecret) === '') {
            Log::channel('whatsapp')->error('Webhook rejected: WHATSAPP_APP_SECRET is not configured.');

            return response()->json([
                'success' => false,
                'error' => [
                    'category' => 'configuration_error',
                    'message' => 'Webhook signature verification is not configured (WHATSAPP_APP_SECRET missing).',
                ],
            ], 503);
        }

        $signatureHeader = (string) $request->header('X-Hub-Signature-256', '');
        if ($signatureHeader === '' || ! str_starts_with($signatureHeader, 'sha256=')) {
            Log::channel('whatsapp')->warning('Webhook rejected: missing or malformed X-Hub-Signature-256 header.', [
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'success' => false,
                'error' => [
                    'category' => 'invalid_webhook_signature',
                    'message' => 'Missing or malformed X-Hub-Signature-256 header.',
                ],
            ], 403);
        }

        $expectedSignature = 'sha256=' . hash_hmac('sha256', $request->getContent(), $appSecret);

        if (! hash_equals($expectedSignature, $signatureHeader)) {
            Log::channel('whatsapp')->warning('Webhook rejected: invalid X-Hub-Signature-256 signature.', [
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'success' => false,
                'error' => [
                    'category' => 'invalid_webhook_signature',
                    'message' => 'Invalid webhook signature.',
                ],
            ], 403);
        }

        return $next($request);
    }
}
