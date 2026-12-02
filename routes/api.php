<?php

use App\Http\Controllers\Api\WhatsAppMessageController;
use App\Http\Controllers\Api\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('whatsapp')->group(function () {
    // Meta Webhook endpoints (verified via hub.verify_token on GET and X-Hub-Signature-256 on POST)
    Route::middleware('throttle:whatsapp-webhook')->group(function () {
        Route::get('/webhook', [WhatsAppWebhookController::class, 'verify']);
        Route::post('/webhook', [WhatsAppWebhookController::class, 'handle'])
            ->middleware('whatsapp.signature');
    });

    // Protected API endpoints for sending messages and querying stored history
    Route::middleware('whatsapp.api_key')->group(function () {
        Route::middleware('throttle:whatsapp-send')->group(function () {
            Route::post('/send', [WhatsAppMessageController::class, 'send']);
            Route::post('/send-template', [WhatsAppMessageController::class, 'sendTemplate']);
        });

        Route::middleware('throttle:whatsapp-read')->group(function () {
            Route::get('/messages', [WhatsAppMessageController::class, 'index']);
            Route::get('/messages/{id}', [WhatsAppMessageController::class, 'show']);
        });
    });
});
