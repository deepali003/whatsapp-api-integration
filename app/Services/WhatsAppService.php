<?php

namespace App\Services;

use App\Exceptions\WhatsAppApiException;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppWebhookEvent;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppService
{
    private string $token;
    private string $phoneNumberId;
    private string $apiVersion;
    private string $baseUrl;
    private int $timeout;

    public function __construct()
    {
        $config = config('services.whatsapp');

        $this->token = (string) ($config['token'] ?? '');
        $this->phoneNumberId = (string) ($config['phone_number_id'] ?? '');
        $this->apiVersion = (string) ($config['api_version'] ?? 'v26.0');
        $this->baseUrl = rtrim((string) ($config['base_url'] ?? 'https://graph.facebook.com'), '/');
        $this->timeout = (int) ($config['timeout'] ?? 15);
    }

    /**
     * Send a free-form text message via Meta WhatsApp Cloud API.
     * Note: Meta allows free-form text only within an active 24-hour customer service window.
     */
    public function sendTextMessage(string $recipientPhone, string $messageBody, bool $previewUrl = false): array
    {
        $normalizedPhone = $this->normalizePhoneNumber($recipientPhone);
        $hasWindow = WhatsAppMessage::hasActiveCustomerServiceWindow($normalizedPhone);

        if (! $hasWindow) {
            Log::channel('whatsapp')->warning('Sending free-form text without a locally recorded incoming message in the last 24 hours.', [
                'recipient_phone' => $this->maskPhone($normalizedPhone),
            ]);
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $normalizedPhone,
            'type' => 'text',
            'text' => [
                'preview_url' => $previewUrl,
                'body' => $messageBody,
            ],
        ];

        return $this->dispatchMessage(
            recipientPhone: $normalizedPhone,
            messageType: 'text',
            messageContent: $messageBody,
            payload: $payload,
            hasLocalWindow: $hasWindow,
        );
    }

    /**
     * Send an approved WhatsApp template message via Meta WhatsApp Cloud API.
     */
    public function sendTemplateMessage(
        string $recipientPhone,
        string $templateName,
        string $languageCode = 'en_US',
        ?array $components = null,
        ?array $bodyParameters = null
    ): array {
        $normalizedPhone = $this->normalizePhoneNumber($recipientPhone);

        $template = [
            'name' => $templateName,
            'language' => [
                'code' => $languageCode,
            ],
        ];

        $resolvedComponents = $this->resolveTemplateComponents($components, $bodyParameters);
        if (! empty($resolvedComponents)) {
            $template['components'] = $resolvedComponents;
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $normalizedPhone,
            'type' => 'template',
            'template' => $template,
        ];

        return $this->dispatchMessage(
            recipientPhone: $normalizedPhone,
            messageType: 'template',
            messageContent: $this->formatTemplateSummary($templateName, $languageCode, $resolvedComponents),
            payload: $payload,
            templateName: $templateName,
            templateLanguage: $languageCode,
        );
    }

    /**
     * Process a verified Meta webhook payload (incoming messages and delivery status updates).
     *
     * @return array{messages_processed:int, messages_deduplicated:int, statuses_processed:int}
     */
    public function processWebhookPayload(array $payload): array
    {
        $stats = [
            'messages_processed' => 0,
            'messages_deduplicated' => 0,
            'statuses_processed' => 0,
        ];

        $entries = $payload['entry'] ?? [];
        if (! is_array($entries)) {
            return $stats;
        }

        foreach ($entries as $entry) {
            $changes = $entry['changes'] ?? [];
            if (! is_array($changes)) {
                continue;
            }

            foreach ($changes as $change) {
                if (($change['field'] ?? null) !== 'messages') {
                    continue;
                }

                $value = $change['value'] ?? [];
                $metadata = $value['metadata'] ?? [];
                $businessPhone = $this->normalizePhoneNumber((string) ($metadata['display_phone_number'] ?? $this->phoneNumberId));

                if (! empty($value['messages']) && is_array($value['messages'])) {
                    foreach ($value['messages'] as $incomingMessage) {
                        $handled = $this->handleIncomingMessage($incomingMessage, $businessPhone, $value);
                        if ($handled === 'processed') {
                            $stats['messages_processed']++;
                        } elseif ($handled === 'deduplicated') {
                            $stats['messages_deduplicated']++;
                        }
                    }
                }

                if (! empty($value['statuses']) && is_array($value['statuses'])) {
                    foreach ($value['statuses'] as $statusUpdate) {
                        if ($this->handleStatusUpdate($statusUpdate, $value)) {
                            $stats['statuses_processed']++;
                        }
                    }
                }
            }
        }

        return $stats;
    }

    /**
     * Send the prepared message payload to Meta's Cloud API and persist the outcome.
     *
     * @throws WhatsAppApiException
     */
    private function dispatchMessage(
        string $recipientPhone,
        string $messageType,
        string $messageContent,
        array $payload,
        ?string $templateName = null,
        ?string $templateLanguage = null,
        ?bool $hasLocalWindow = null
    ): array {
        $this->ensureSendConfiguration();

        $endpoint = "{$this->baseUrl}/{$this->apiVersion}/{$this->phoneNumberId}/messages";

        Log::channel('whatsapp')->info('Dispatching WhatsApp Cloud API message.', [
            'endpoint' => $endpoint,
            'message_type' => $messageType,
            'recipient_phone' => $this->maskPhone($recipientPhone),
            'template_name' => $templateName,
            'template_language' => $templateLanguage,
        ]);

        try {
            /** @var Response $response */
            $response = Http::withToken($this->token)
                ->acceptJson()
                ->asJson()
                ->timeout($this->timeout)
                ->connectTimeout(min(5, $this->timeout))
                ->post($endpoint, $payload);
        } catch (ConnectionException $e) {
            Log::channel('whatsapp')->error('Meta WhatsApp Cloud API network timeout or connection failure.', [
                'message_type' => $messageType,
                'recipient_phone' => $this->maskPhone($recipientPhone),
                'exception' => $e->getMessage(),
            ]);

            $this->storeFailedAttempt(
                recipientPhone: $recipientPhone,
                messageType: $messageType,
                messageContent: $messageContent,
                templateName: $templateName,
                templateLanguage: $templateLanguage,
                errorDetails: ['category' => 'network_timeout', 'message' => $e->getMessage()],
                rawPayload: $payload,
            );

            throw WhatsAppApiException::networkTimeout($e->getMessage());
        }

        $responseData = $response->json() ?? [];

        if (! $response->successful()) {
            Log::channel('whatsapp')->warning('Meta WhatsApp Cloud API returned an error response.', [
                'http_status' => $response->status(),
                'message_type' => $messageType,
                'recipient_phone' => $this->maskPhone($recipientPhone),
                'error' => $responseData['error'] ?? $response->body(),
            ]);

            $this->storeFailedAttempt(
                recipientPhone: $recipientPhone,
                messageType: $messageType,
                messageContent: $messageContent,
                templateName: $templateName,
                templateLanguage: $templateLanguage,
                errorDetails: $responseData['error'] ?? ['http_status' => $response->status()],
                rawPayload: $responseData,
            );

            throw WhatsAppApiException::fromMetaResponse($response->status(), $responseData);
        }

        $wamid = $responseData['messages'][0]['id'] ?? null;
        $initialStatus = $responseData['messages'][0]['message_status'] ?? WhatsAppMessage::STATUS_ACCEPTED;

        $record = WhatsAppMessage::create([
            'message_id' => $wamid,
            'recipient_phone' => $recipientPhone,
            'sender_phone' => $this->phoneNumberId,
            'message_type' => $messageType,
            'message_content' => $messageContent,
            'template_name' => $templateName,
            'template_language' => $templateLanguage,
            'direction' => WhatsAppMessage::DIRECTION_OUTGOING,
            'status' => $initialStatus,
            'status_updated_at' => now(),
            'raw_payload' => $responseData,
        ]);

        Log::channel('whatsapp')->info('Meta WhatsApp Cloud API accepted message.', [
            'record_id' => $record->id,
            'wamid' => $wamid,
            'initial_status' => $initialStatus,
            'recipient_phone' => $this->maskPhone($recipientPhone),
        ]);

        $result = [
            'record' => $record,
            'wamid' => $wamid,
            'meta_response' => $responseData,
        ];

        if ($hasLocalWindow === false) {
            $result['customer_service_window_warning'] = 'No incoming message from this recipient was logged locally in the past 24 hours. Delivery depends on whether a 24-hour window is open on Meta; use /api/whatsapp/send-template for business-initiated messages.';
        }

        return $result;
    }

    /**
     * Persist an incoming WhatsApp message idempotently by Meta wamid.
     */
    private function handleIncomingMessage(array $incomingMessage, string $businessPhone, array $changeValue): string
    {
        $wamid = $incomingMessage['id'] ?? null;
        $senderPhone = $this->normalizePhoneNumber((string) ($incomingMessage['from'] ?? ''));
        $messageType = (string) ($incomingMessage['type'] ?? 'unknown');
        $content = $this->extractIncomingContent($incomingMessage, $messageType);
        $timestamp = isset($incomingMessage['timestamp'])
            ? Carbon::createFromTimestamp((int) $incomingMessage['timestamp'])
            : now();

        $eventHash = hash('sha256', 'message:' . ($wamid ?: json_encode($incomingMessage)));

        return DB::transaction(function () use (
            $eventHash,
            $wamid,
            $senderPhone,
            $businessPhone,
            $messageType,
            $content,
            $timestamp,
            $incomingMessage,
            $changeValue
        ): string {
            $event = WhatsAppWebhookEvent::firstOrCreate(
                ['event_hash' => $eventHash],
                [
                    'event_type' => 'message',
                    'message_id' => $wamid,
                    'status' => WhatsAppMessage::STATUS_RECEIVED,
                    'payload' => [
                        'message' => $incomingMessage,
                        'contacts' => $changeValue['contacts'] ?? [],
                    ],
                    'processed' => false,
                ]
            );

            if (! $event->wasRecentlyCreated && $event->processed) {
                Log::channel('whatsapp')->info('Duplicate incoming webhook event ignored.', [
                    'wamid' => $wamid,
                ]);

                return 'deduplicated';
            }

            if ($wamid && WhatsAppMessage::where('message_id', $wamid)->exists()) {
                $event->update([
                    'processed' => true,
                    'processed_at' => now(),
                ]);

                Log::channel('whatsapp')->info('Duplicate incoming wamid skipped.', [
                    'wamid' => $wamid,
                ]);

                return 'deduplicated';
            }

            $record = WhatsAppMessage::create([
                'message_id' => $wamid,
                'recipient_phone' => $businessPhone,
                'sender_phone' => $senderPhone,
                'message_type' => $messageType,
                'message_content' => $content,
                'direction' => WhatsAppMessage::DIRECTION_INCOMING,
                'status' => WhatsAppMessage::STATUS_RECEIVED,
                'status_updated_at' => $timestamp,
                'raw_payload' => $incomingMessage,
            ]);

            $event->update([
                'processed' => true,
                'processed_at' => now(),
            ]);

            Log::channel('whatsapp')->info('Incoming WhatsApp message stored.', [
                'record_id' => $record->id,
                'wamid' => $wamid,
                'message_type' => $messageType,
                'sender_phone' => $this->maskPhone($senderPhone),
            ]);

            return 'processed';
        });
    }

    /**
     * Process a delivery status webhook event (sent, delivered, read, failed).
     */
    private function handleStatusUpdate(array $statusUpdate, array $changeValue): bool
    {
        $wamid = $statusUpdate['id'] ?? null;
        $status = strtolower((string) ($statusUpdate['status'] ?? ''));

        if (! $wamid || ! in_array($status, [
            WhatsAppMessage::STATUS_SENT,
            WhatsAppMessage::STATUS_DELIVERED,
            WhatsAppMessage::STATUS_READ,
            WhatsAppMessage::STATUS_FAILED,
        ], true)) {
            return false;
        }

        $occurredAt = isset($statusUpdate['timestamp'])
            ? Carbon::createFromTimestamp((int) $statusUpdate['timestamp'])
            : now();
        $errors = $statusUpdate['errors'] ?? null;

        $eventHash = hash('sha256', "status:{$wamid}:{$status}:" . ($statusUpdate['timestamp'] ?? ''));

        return DB::transaction(function () use (
            $eventHash,
            $wamid,
            $status,
            $occurredAt,
            $errors,
            $statusUpdate,
            $changeValue
        ): bool {
            $event = WhatsAppWebhookEvent::firstOrCreate(
                ['event_hash' => $eventHash],
                [
                    'event_type' => 'status',
                    'message_id' => $wamid,
                    'status' => $status,
                    'payload' => [
                        'status' => $statusUpdate,
                        'metadata' => $changeValue['metadata'] ?? [],
                    ],
                    'processed' => false,
                ]
            );

            if (! $event->wasRecentlyCreated && $event->processed) {
                return false;
            }

            $message = WhatsAppMessage::where('message_id', $wamid)->first();
            if ($message) {
                $message->applyStatusUpdate($status, $errors, $occurredAt);
            } else {
                Log::channel('whatsapp')->warning('Received status webhook for unknown local wamid.', [
                    'wamid' => $wamid,
                    'status' => $status,
                ]);
            }

            $event->update([
                'processed' => true,
                'processed_at' => now(),
            ]);

            Log::channel('whatsapp')->info('Processed WhatsApp status webhook.', [
                'wamid' => $wamid,
                'status' => $status,
                'matched_local_record' => (bool) $message,
            ]);

            return true;
        });
    }

    /**
     * Extract human-readable content across supported WhatsApp incoming message types.
     */
    private function extractIncomingContent(array $message, string $type): string
    {
        return match ($type) {
            'text' => (string) ($message['text']['body'] ?? ''),
            'button' => (string) ($message['button']['text'] ?? $message['button']['payload'] ?? '[button]'),
            'interactive' => (string) (
                $message['interactive']['button_reply']['title']
                ?? $message['interactive']['list_reply']['title']
                ?? '[interactive]'
            ),
            'reaction' => sprintf(
                'Reaction %s to %s',
                $message['reaction']['emoji'] ?? '',
                $message['reaction']['message_id'] ?? ''
            ),
            'image', 'video', 'audio', 'document', 'sticker' => trim(sprintf(
                '[%s] %s',
                $type,
                $message[$type]['caption'] ?? $message[$type]['filename'] ?? $message[$type]['id'] ?? ''
            )),
            'location' => sprintf(
                '[location] %s, %s %s',
                $message['location']['latitude'] ?? '',
                $message['location']['longitude'] ?? '',
                $message['location']['name'] ?? ''
            ),
            'contacts' => '[contacts] ' . count($message['contacts'] ?? []) . ' contact(s)',
            default => "[{$type}]",
        };
    }

    /**
     * Persist failed outbound API attempts for auditability without storing secrets.
     */
    private function storeFailedAttempt(
        string $recipientPhone,
        string $messageType,
        string $messageContent,
        ?string $templateName,
        ?string $templateLanguage,
        array $errorDetails,
        array $rawPayload
    ): void {
        try {
            WhatsAppMessage::create([
                'message_id' => null,
                'recipient_phone' => $recipientPhone,
                'sender_phone' => $this->phoneNumberId ?: 'unconfigured',
                'message_type' => $messageType,
                'message_content' => $messageContent,
                'template_name' => $templateName,
                'template_language' => $templateLanguage,
                'direction' => WhatsAppMessage::DIRECTION_OUTGOING,
                'status' => WhatsAppMessage::STATUS_FAILED,
                'status_updated_at' => now(),
                'error_details' => $errorDetails,
                'raw_payload' => $rawPayload,
            ]);
        } catch (\Throwable $e) {
            Log::channel('whatsapp')->error('Failed to persist failed WhatsApp message attempt.', [
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Ensure mandatory Meta credentials are present before making API calls.
     *
     * @throws WhatsAppApiException
     */
    private function ensureSendConfiguration(): void
    {
        if (trim($this->token) === '') {
            throw WhatsAppApiException::missingConfiguration('WHATSAPP_TOKEN');
        }

        if (trim($this->phoneNumberId) === '') {
            throw WhatsAppApiException::missingConfiguration('WHATSAPP_PHONE_NUMBER_ID');
        }
    }

    /**
     * Normalize phone numbers to Meta's digits-only E.164 format.
     */
    public function normalizePhoneNumber(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone) ?? $phone;
    }

    /**
     * Build Meta template components from either full components or shorthand body parameters.
     */
    private function resolveTemplateComponents(?array $components, ?array $bodyParameters): array
    {
        if (! empty($components)) {
            return $components;
        }

        if (empty($bodyParameters)) {
            return [];
        }

        $mapped = array_map(
            static fn ($param): array => is_array($param)
                ? $param
                : ['type' => 'text', 'text' => (string) $param],
            array_values($bodyParameters)
        );

        return [
            [
                'type' => 'body',
                'parameters' => $mapped,
            ],
        ];
    }

    private function formatTemplateSummary(string $name, string $language, array $components): string
    {
        if (empty($components)) {
            return "[template:{$name}:{$language}]";
        }

        return "[template:{$name}:{$language}] " . json_encode($components, JSON_UNESCAPED_UNICODE);
    }

    private function maskPhone(string $phone): string
    {
        $len = strlen($phone);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return str_repeat('*', $len - 4) . substr($phone, -4);
    }
}
