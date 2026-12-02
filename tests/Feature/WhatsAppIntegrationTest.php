<?php

namespace Tests\Feature;

use App\Models\WhatsAppMessage;
use App\Models\WhatsAppWebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private string $apiToken = 'test-local-api-token';
    private string $appSecret = 'test-meta-app-secret';
    private string $verifyToken = 'test-meta-verify-token';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.token' => 'test-meta-bearer-token',
            'services.whatsapp.phone_number_id' => '123456789012345',
            'services.whatsapp.business_account_id' => '987654321098765',
            'services.whatsapp.verify_token' => $this->verifyToken,
            'services.whatsapp.app_secret' => $this->appSecret,
            'services.whatsapp.api_version' => 'v26.0',
            'services.whatsapp.base_url' => 'https://graph.facebook.com',
            'services.whatsapp.api_access_token' => $this->apiToken,
        ]);
    }

    public function test_api_endpoints_require_valid_api_access_token(): void
    {
        $this->postJson('/api/whatsapp/send', [
            'to' => '15551234567',
            'message' => 'Hello',
        ])->assertStatus(401);

        $this->withToken('wrong-token')
            ->getJson('/api/whatsapp/messages')
            ->assertStatus(401);
    }

    public function test_send_text_message_validates_input(): void
    {
        $this->withToken($this->apiToken)
            ->postJson('/api/whatsapp/send', [
                'to' => 'invalid-phone',
                'message' => '',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.category', 'validation_error');
    }

    public function test_send_text_message_calls_meta_graph_api_and_persists_message(): void
    {
        Http::fake([
            'https://graph.facebook.com/v26.0/123456789012345/messages' => Http::response([
                'messaging_product' => 'whatsapp',
                'contacts' => [['input' => '15551234567', 'wa_id' => '15551234567']],
                'messages' => [['id' => 'wamid.HBgLMTU1NTEyMzQ1NjcVAgARGBI1', 'message_status' => 'accepted']],
            ], 200),
        ]);

        $response = $this->withToken($this->apiToken)
            ->postJson('/api/whatsapp/send', [
                'to' => '+15551234567',
                'message' => 'Hello from WhatsApp Cloud API',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.wamid', 'wamid.HBgLMTU1NTEyMzQ1NjcVAgARGBI1')
            ->assertJsonPath('data.status', 'accepted');

        $this->assertDatabaseHas('whatsapp_messages', [
            'message_id' => 'wamid.HBgLMTU1NTEyMzQ1NjcVAgARGBI1',
            'recipient_phone' => '15551234567',
            'message_type' => 'text',
            'direction' => 'outgoing',
            'status' => 'accepted',
        ]);
    }

    public function test_send_template_message_with_parameters(): void
    {
        Http::fake([
            'https://graph.facebook.com/v26.0/123456789012345/messages' => Http::response([
                'messaging_product' => 'whatsapp',
                'contacts' => [['input' => '15551234567', 'wa_id' => '15551234567']],
                'messages' => [['id' => 'wamid.TEMPLATE123']],
            ], 200),
        ]);

        $response = $this->withToken($this->apiToken)
            ->postJson('/api/whatsapp/send-template', [
                'to' => '15551234567',
                'template_name' => 'hello_world',
                'language' => 'en_US',
                'parameters' => ['Candidate'],
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.wamid', 'wamid.TEMPLATE123')
            ->assertJsonPath('data.template_name', 'hello_world');

        Http::assertSent(function ($request) {
            $data = $request->data();

            return $data['type'] === 'template'
                && $data['template']['name'] === 'hello_world'
                && $data['template']['language']['code'] === 'en_US'
                && $data['template']['components'][0]['type'] === 'body'
                && $data['template']['components'][0]['parameters'][0]['text'] === 'Candidate';
        });
    }

    public function test_meta_api_errors_and_timeouts_are_mapped_cleanly(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'error' => [
                    'message' => 'Re-engagement message',
                    'type' => 'OAuthException',
                    'code' => 131047,
                    'fbtrace_id' => 'trace-123',
                ],
            ], 400),
        ]);

        $this->withToken($this->apiToken)
            ->postJson('/api/whatsapp/send', [
                'to' => '15551234567',
                'message' => 'Outside 24h window',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.category', 'messaging_window_expired')
            ->assertJsonPath('error.meta_code', 131047);

        $this->assertDatabaseHas('whatsapp_messages', [
            'recipient_phone' => '15551234567',
            'status' => 'failed',
        ]);

        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->withToken($this->apiToken)
            ->postJson('/api/whatsapp/send', [
                'to' => '15551234567',
                'message' => 'Timeout test',
            ])
            ->assertStatus(504)
            ->assertJsonPath('error.category', 'network_timeout');
    }

    public function test_webhook_verification_returns_challenge_or_403(): void
    {
        $response = $this->get('/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=' . $this->verifyToken . '&hub.challenge=challenge_999');
        $response->assertStatus(200)
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $this->assertSame('challenge_999', $response->getContent());

        $this->get('/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=challenge_999')
            ->assertStatus(403);
    }

    public function test_webhook_rejects_invalid_signature(): void
    {
        $payload = json_encode(['object' => 'whatsapp_business_account', 'entry' => []]);

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=invalidsignature',
        ], $payload)->assertStatus(403)
            ->assertJsonPath('error.category', 'invalid_webhook_signature');
    }

    public function test_webhook_processes_incoming_messages_deduplicates_and_updates_statuses(): void
    {
        $outgoing = WhatsAppMessage::create([
            'message_id' => 'wamid.OUTBOUND1',
            'recipient_phone' => '15551234567',
            'sender_phone' => '123456789012345',
            'message_type' => 'template',
            'message_content' => '[template:hello_world:en_US]',
            'direction' => WhatsAppMessage::DIRECTION_OUTGOING,
            'status' => WhatsAppMessage::STATUS_ACCEPTED,
        ]);

        $incomingPayload = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => '987654321098765',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['display_phone_number' => '15550001111'],
                        'messages' => [[
                            'from' => '15551234567',
                            'id' => 'wamid.INCOMING1',
                            'timestamp' => '1732980000',
                            'type' => 'text',
                            'text' => ['body' => 'Hi there!'],
                        ]],
                        'statuses' => [[
                            'id' => 'wamid.OUTBOUND1',
                            'status' => 'delivered',
                            'timestamp' => '1732980010',
                            'recipient_id' => '15551234567',
                        ]],
                    ],
                ]],
            ]],
        ]);

        $sig = 'sha256=' . hash_hmac('sha256', $incomingPayload, $this->appSecret);

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $incomingPayload)->assertStatus(200)
            ->assertJsonPath('summary.messages_processed', 1)
            ->assertJsonPath('summary.statuses_processed', 1);

        // Send duplicate event -> incoming message must be deduplicated
        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $incomingPayload)->assertStatus(200)
            ->assertJsonPath('summary.messages_deduplicated', 1);

        $this->assertEquals(1, WhatsAppMessage::where('message_id', 'wamid.INCOMING1')->count());
        $this->assertEquals('delivered', $outgoing->fresh()->status);
        $this->assertEquals(2, WhatsAppWebhookEvent::count());

        // Pagination and single message lookup
        $this->withToken($this->apiToken)
            ->getJson('/api/whatsapp/messages?per_page=10')
            ->assertStatus(200)
            ->assertJsonPath('pagination.total', 2);

        $this->withToken($this->apiToken)
            ->getJson('/api/whatsapp/messages/' . $outgoing->id)
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'delivered');
    }
}
