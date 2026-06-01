<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Support\Facades\Config;
use App\Services\BilldeskService;
use App\Models\BilldeskToken;

class BilldeskSandboxSimulatedWebhookTest extends TestCase
{
    public function test_simulated_webhook_with_provided_keys_creates_token()
    {
        // Provided sandbox credentials
        $clientId = 'shakuniyasj';
        $keyId = 'l6SVGjSf5Gun';
        $sharedKey = '17mAMIqwOBvS9YIQEzeP7VStbgvXUuWK'; // base64url-like raw 32 bytes
        $signingK = 'z1XIAONLs2YecHz1CYiVlysiJzVzT6h8'; // base64url HMAC key

        Config::set('payments.billdesk', [
            'client_id' => $clientId,
            'key_id' => $keyId,
            'shared_key' => $sharedKey,
            'signing_key' => $signingK,
            'merchant_id' => 'MID_SANDBOX',
            'environment' => 'sandbox',
        ]);

        // Ensure no previous token
        BilldeskToken::where('customer_id', 'cust_abc')->delete();

        $svc = new BilldeskService(Config::get('payments.billdesk'));

        $payload = [
            'event_type' => 'token_created',
            'token' => 'tok_12345_sim',
            'customer_id' => 'cust_abc',
            'event_id' => 'evt_sim_1',
        ];

        $jws = $svc->debugCreateSignedJwsForPayload($payload);

        $res = $this->call('POST', '/api/billdesk/webhook', [], [], [], [], $jws);

        $res->assertStatus(200);
        $res->assertJson(['ok' => true]);

        $this->assertDatabaseHas('billdesk_tokens', [
            'customer_id' => 'cust_abc',
            // token is encrypted column; assert record exists
        ]);
    }
}
