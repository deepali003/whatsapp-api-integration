<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

class WhatsAppApiException extends Exception
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 502,
        public readonly ?int $metaErrorCode = null,
        public readonly ?int $metaSubcode = null,
        public readonly ?string $metaErrorType = null,
        public readonly ?string $fbTraceId = null,
        public readonly ?array $metaResponse = null,
        public readonly ?string $errorCategory = null,
    ) {
        parent::__construct($message, $metaErrorCode ?? 0);
    }

    /**
     * Build a structured exception from an unsuccessful Meta Graph API response.
     */
    public static function fromMetaResponse(int $responseStatus, array $payload): self
    {
        $error = $payload['error'] ?? [];
        $code = isset($error['code']) ? (int) $error['code'] : null;
        $subcode = isset($error['error_subcode']) ? (int) $error['error_subcode'] : null;
        $type = $error['type'] ?? null;
        $fbTraceId = $error['fbtrace_id'] ?? null;
        $rawMessage = $error['message'] ?? 'WhatsApp Cloud API request failed.';
        $details = $error['error_data']['details'] ?? null;

        [$httpStatus, $category, $friendlyMessage] = self::classifyMetaError(
            $responseStatus,
            $code,
            $subcode,
            $rawMessage,
            $details
        );

        return new self(
            message: $friendlyMessage,
            httpStatus: $httpStatus,
            metaErrorCode: $code,
            metaSubcode: $subcode,
            metaErrorType: $type,
            fbTraceId: $fbTraceId,
            metaResponse: $payload,
            errorCategory: $category,
        );
    }

    /**
     * Create an exception for network timeouts or unreachable Meta endpoints.
     */
    public static function networkTimeout(string $reason): self
    {
        return new self(
            message: 'Unable to reach Meta WhatsApp Cloud API before timeout. Please verify network connectivity and retry.',
            httpStatus: 504,
            metaResponse: ['detail' => $reason],
            errorCategory: 'network_timeout',
        );
    }

    /**
     * Create an exception when required WhatsApp environment variables are missing.
     */
    public static function missingConfiguration(string $missingKey): self
    {
        return new self(
            message: "WhatsApp Cloud API is not configured properly. Missing configuration: {$missingKey}.",
            httpStatus: 503,
            errorCategory: 'configuration_error',
        );
    }

    /**
     * Render a consistent JSON error payload without exposing secrets.
     */
    public function render(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => [
                'category' => $this->errorCategory ?? 'whatsapp_api_error',
                'message' => $this->getMessage(),
                'meta_code' => $this->metaErrorCode,
                'meta_subcode' => $this->metaSubcode,
                'meta_type' => $this->metaErrorType,
                'fbtrace_id' => $this->fbTraceId,
                'details' => $this->metaResponse['error']['error_data']['details'] ?? null,
            ],
            'meta_response' => $this->metaResponse,
        ], $this->httpStatus);
    }

    /**
     * Map Meta Graph API error codes to HTTP status codes, categories, and clear explanations.
     *
     * @return array{0:int, 1:string, 2:string}
     */
    private static function classifyMetaError(
        int $responseStatus,
        ?int $code,
        ?int $subcode,
        string $rawMessage,
        ?string $details
    ): array {
        if ($code === 190 || $responseStatus === 401) {
            return [
                401,
                'invalid_access_token',
                'Invalid or expired Meta WhatsApp access token. Generate a valid token in Meta Developer Dashboard and update WHATSAPP_TOKEN.',
            ];
        }

        if ($code === 100 && $subcode === 33) {
            return [
                404,
                'invalid_phone_number_id',
                'Invalid WhatsApp Phone Number ID or missing Graph API permissions for this asset.',
            ];
        }

        if ($code === 131030) {
            return [
                422,
                'recipient_not_allowed',
                'Recipient phone number is not in the Meta test allowed recipients list. Add and verify the number in Meta Developer Dashboard.',
            ];
        }

        if ($code === 131026) {
            return [
                422,
                'recipient_undeliverable',
                'Message undeliverable. The recipient phone number may not be registered on WhatsApp or cannot receive this message.',
            ];
        }

        if ($code === 131047) {
            return [
                422,
                'messaging_window_expired',
                '24-hour customer service window has expired for this recipient. Send an approved template message via POST /api/whatsapp/send-template instead.',
            ];
        }

        if (in_array($code, [132000, 132001, 132005, 132007, 132012, 132015, 132016], true)) {
            $suffix = $details ? " ({$details})" : '';

            return [
                422,
                'template_error',
                "WhatsApp template error: {$rawMessage}{$suffix}",
            ];
        }

        if (in_array($code, [4, 80007, 130429, 131048, 131056], true) || $responseStatus === 429) {
            return [
                429,
                'rate_limit_exceeded',
                'Meta WhatsApp Cloud API rate limit exceeded. Wait before retrying.',
            ];
        }

        if ($code === 100 || $code === 131009) {
            $suffix = $details ? " ({$details})" : '';

            return [
                422,
                'invalid_parameter',
                "Invalid request parameter or phone number: {$rawMessage}{$suffix}",
            ];
        }

        $safeStatus = ($responseStatus >= 400 && $responseStatus < 600) ? $responseStatus : 502;

        return [
            $safeStatus,
            'meta_api_error',
            $details ? "{$rawMessage} ({$details})" : $rawMessage,
        ];
    }
}
