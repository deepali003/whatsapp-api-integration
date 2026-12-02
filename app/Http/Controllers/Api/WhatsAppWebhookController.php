<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WhatsAppService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class WhatsAppWebhookController extends Controller
{
    public function __construct(
        private readonly WhatsAppService $whatsAppService
    ) {
    }

    /**
     * GET /api/whatsapp/webhook
     * Verify Meta webhook subscription challenge.
     * Note: PHP converts query parameter dots (hub.mode) to underscores (hub_mode).
     */
    public function verify(Request $request): Response|JsonResponse
    {
        $mode = (string) ($request->query('hub_mode') ?? $request->query('hub.mode', ''));
        $verifyToken = (string) ($request->query('hub_verify_token') ?? $request->query('hub.verify_token', ''));
        $challenge = (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge', ''));

        $configuredToken = (string) config('services.whatsapp.verify_token', '');

        if (
            trim($configuredToken) === ''
            || $mode !== 'subscribe'
            || $verifyToken === ''
            || ! hash_equals($configuredToken, $verifyToken)
        ) {
            Log::channel('whatsapp')->warning('Meta webhook verification failed.', [
                'mode' => $mode,
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'success' => false,
                'error' => [
                    'category' => 'webhook_verification_failed',
                    'message' => 'Webhook verification failed.',
                ],
            ], 403);
        }

        Log::channel('whatsapp')->info('Meta webhook verified successfully.');

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    /**
     * POST /api/whatsapp/webhook
     * Receive incoming WhatsApp messages and delivery status updates.
     */
    public function handle(Request $request): JsonResponse
    {
        $payload = $request->json()->all();

        if (($payload['object'] ?? null) !== 'whatsapp_business_account') {
            Log::channel('whatsapp')->info('Ignored non-WhatsApp webhook payload.', [
                'object' => $payload['object'] ?? null,
            ]);

            return response()->json([
                'success' => true,
                'status' => 'ignored',
            ], 200);
        }

        $summary = $this->whatsAppService->processWebhookPayload($payload);

        Log::channel('whatsapp')->info('Verified WhatsApp webhook event received.', [
            'object' => $payload['object'],
            'entry_count' => is_array($payload['entry'] ?? null) ? count($payload['entry']) : 0,
            'summary' => $summary,
        ]);

        return response()->json([
            'success' => true,
            'status' => 'received',
            'summary' => $summary,
        ], 200);
    }
}
