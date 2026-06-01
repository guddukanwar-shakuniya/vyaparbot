<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Support\Facades\Config;

class BilldeskWebhookTest extends TestCase
{
    public function test_check_endpoint_returns_jose()
    {
        // Make sure config is set so the service can be constructed
        Config::set('payments.billdesk', [
            'client_id' => 'test-client',
            'key_id' => 'test-key',
            'shared_key' => base64_encode('verysecretkey1234567890123456'),
            // use HS256 signing key in tests
            'signing_key' => base64_encode(random_bytes(32)),
            'merchant_id' => 'MID123',
            'environment' => 'sandbox',
        ]);

        $res = $this->getJson('/api/billdesk/check');

        $res->assertStatus(200);
        $res->assertHeader('Content-Type', 'application/jose');
        $this->assertNotEmpty($res->getContent());
    }

    public function test_webhook_accepts_signed_payload()
    {
        Config::set('payments.billdesk', [
            'client_id' => 'test-client',
            'key_id' => 'test-key',
            'shared_key' => base64_encode('verysecretkey1234567890123456'),
            // use HS256 signing key in tests
            'signing_key' => base64_encode(random_bytes(32)),
            'merchant_id' => 'MID123',
            'environment' => 'sandbox',
        ]);

        $check = $this->getJson('/api/billdesk/check');
        $jws = $check->getContent();

        $res = $this->call('POST', '/api/billdesk/webhook', [], [], [], [], $jws);

        if (! $res->isOk()) {
            $this->fail('webhook returned ' . $res->getStatusCode() . ' body: ' . $res->getContent());
        }

        $res->assertJson(['ok' => true]);
    }
}
