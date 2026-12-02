<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SendTemplateMessageRequest;
use App\Http\Requests\SendTextMessageRequest;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WhatsAppMessageController extends Controller
{
    public function __construct(
        private readonly WhatsAppService $whatsAppService
    ) {
    }

    /**
     * POST /api/whatsapp/send
     */
    public function send(SendTextMessageRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $result = $this->whatsAppService->sendTextMessage(
            recipientPhone: $validated['to'],
            messageBody: $validated['message'],
            previewUrl: (bool) ($validated['preview_url'] ?? false),
        );

        return response()->json([
            'success' => true,
            'message' => 'Message accepted by Meta WhatsApp Cloud API. Final delivery status arrives asynchronously via webhook.',
            'data' => [
                'id' => $result['record']->id,
                'wamid' => $result['wamid'],
                'status' => $result['record']->status,
                'recipient_phone' => $result['record']->recipient_phone,
                'customer_service_window_warning' => $result['customer_service_window_warning'] ?? null,
            ],
            'meta_response' => $result['meta_response'],
        ], 200);
    }

    /**
     * POST /api/whatsapp/send-template
     */
    public function sendTemplate(SendTemplateMessageRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $result = $this->whatsAppService->sendTemplateMessage(
            recipientPhone: $validated['to'],
            templateName: $validated['template_name'],
            languageCode: $validated['language'],
            components: $validated['components'] ?? null,
            bodyParameters: $validated['parameters'] ?? null,
        );

        return response()->json([
            'success' => true,
            'message' => 'Template message accepted by Meta WhatsApp Cloud API. Final delivery status arrives asynchronously via webhook.',
            'data' => [
                'id' => $result['record']->id,
                'wamid' => $result['wamid'],
                'status' => $result['record']->status,
                'template_name' => $result['record']->template_name,
                'language' => $result['record']->template_language,
                'recipient_phone' => $result['record']->recipient_phone,
            ],
            'meta_response' => $result['meta_response'],
        ], 200);
    }

    /**
     * GET /api/whatsapp/messages
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $query = WhatsAppMessage::query()->latest('id');

        if ($direction = $request->query('direction')) {
            $query->where('direction', $direction);
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($type = $request->query('message_type')) {
            $query->where('message_type', $type);
        }

        if ($phone = $request->query('phone')) {
            $query->forPhone($this->whatsAppService->normalizePhoneNumber((string) $phone));
        }

        $messages = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $messages->items(),
            'pagination' => [
                'current_page' => $messages->currentPage(),
                'last_page' => $messages->lastPage(),
                'per_page' => $messages->perPage(),
                'total' => $messages->total(),
            ],
        ]);
    }

    /**
     * GET /api/whatsapp/messages/{id}
     */
    public function show(string $id): JsonResponse
    {
        $message = ctype_digit($id)
            ? WhatsAppMessage::find((int) $id)
            : WhatsAppMessage::where('message_id', $id)->first();

        if (! $message) {
            return response()->json([
                'success' => false,
                'error' => [
                    'category' => 'not_found',
                    'message' => 'WhatsApp message record not found.',
                ],
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $message,
        ]);
    }
}
