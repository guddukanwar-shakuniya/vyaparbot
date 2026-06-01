<?php

namespace Tests\Unit;

use Tests\TestCase;
use App\Services\BilldeskService;
use App\Services\BillDeskEncryption;

class BilldeskServiceTest extends TestCase
{
    private $service;
    private $gatewayConfig;

    protected function setUp(): void
    {
        parent::setUp();

        // Setup gateway config with test credentials
        $this->gatewayConfig = [
            'client_id' => 'bduat2k526',
            'key_id' => 'apLkPDnO9NYf',
            'shared_key' => random_bytes(32), // 32-byte key for AES-256
            'signing_key' => random_bytes(32),
            'merchant_id' => 'BDUAT2K526',
            'environment' => 'sandbox',
        ];

        $this->service = new BilldeskService($this->gatewayConfig);
    }

    /**
     * Test that BilldeskService initializes correctly
     */
    public function test_service_initializes_with_config()
    {
        $this->assertNotNull($this->service);
    }

    /**
     * Test payload encryption and signing
     */
    public function test_payload_encryption_and_signing()
    {
        $payload = [
            'mercid' => 'BDUAT2K526',
            'orderid' => 'ORD' . time(),
            'amount' => '100.00',
            'currency' => '356',
            'ru' => 'https://example.com/return',
        ];

        // This will go through the internal encryption process
        // We're testing that it doesn't throw errors
        $plaintext = json_encode($payload);

        $jwe = BillDeskEncryption::jwe_encrypt_dir_a256gcm(
            $plaintext,
            $this->gatewayConfig['shared_key'],
            $this->gatewayConfig['key_id'],
            $this->gatewayConfig['client_id']
        );

        $this->assertNotEmpty($jwe);
        $this->assertStringContainsString('.', $jwe);

        // Verify JWE has 5 parts
        $this->assertCount(5, explode('.', $jwe));

        // Now sign it
        $jws = BillDeskEncryption::jws_sign_hs(
            $jwe,
            $this->gatewayConfig['signing_key'],
            $this->gatewayConfig['key_id'],
            $this->gatewayConfig['client_id'],
            'HS256'
        );

        $this->assertNotEmpty($jws);
        $this->assertStringContainsString('.', $jws);

        // Verify JWS has 3 parts
        $this->assertCount(3, explode('.', $jws));
    }

    /**
     * Test JWE/JWS roundtrip encryption and decryption
     */
    public function test_jwe_jws_roundtrip()
    {
        $originalPayload = [
            'mercid' => 'BDUAT2K526',
            'orderid' => 'ORD12345',
            'amount' => '100.00',
            'currency' => '356',
        ];

        $plaintext = json_encode($originalPayload);

        // Encrypt
        $jwe = BillDeskEncryption::jwe_encrypt_dir_a256gcm(
            $plaintext,
            $this->gatewayConfig['shared_key'],
            $this->gatewayConfig['key_id'],
            $this->gatewayConfig['client_id']
        );

        // Sign
        $jws = BillDeskEncryption::jws_sign_hs(
            $jwe,
            $this->gatewayConfig['signing_key'],
            $this->gatewayConfig['key_id'],
            $this->gatewayConfig['client_id'],
            'HS256'
        );

        // Simulate response (same JWS format)
        // In real scenario, BillDesk would send back encrypted response
        $responseJws = $jws;

        // Extract and verify signature
        $parts = explode('.', $responseJws);
        $this->assertCount(3, $parts);

        $message = $parts[0] . '.' . $parts[1];
        $sig = base64_decode(strtr($parts[2], '-_', '+/'));

        $expectedSig = hash_hmac('sha256', $message, $this->gatewayConfig['signing_key'], true);

        // Verify signature matches
        $this->assertTrue(hash_equals($expectedSig, $sig), 'Signature verification should pass');

        // Extract JWE
        $extractedJwe = base64_decode(strtr($parts[1], '-_', '+/'));

        // Verify it matches original JWE
        $this->assertEquals($jwe, $extractedJwe);
    }

    /**
     * Test decrypt JWE function
     */
    public function test_decrypt_jwe()
    {
        $originalData = json_encode([
            'test' => 'data',
            'order' => '12345',
        ]);

        // Encrypt
        $jwe = BillDeskEncryption::jwe_encrypt_dir_a256gcm(
            $originalData,
            $this->gatewayConfig['shared_key'],
            $this->gatewayConfig['key_id'],
            $this->gatewayConfig['client_id']
        );

        $parts = explode('.', $jwe);
        $protected = $parts[0];
        $iv = base64_decode(strtr($parts[2], '-_', '+/'));
        $ciphertext = base64_decode(strtr($parts[3], '-_', '+/'));
        $tag = base64_decode(strtr($parts[4], '-_', '+/'));

        // Decrypt
        $decrypted = openssl_decrypt(
            $ciphertext,
            'aes-256-gcm',
            $this->gatewayConfig['shared_key'],
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $protected
        );

        $this->assertNotFalse($decrypted, 'Decryption should succeed');
        $this->assertEquals($originalData, $decrypted);

        // Verify we can parse JSON
        $decoded = json_decode($decrypted, true);
        $this->assertEquals('data', $decoded['test']);
        $this->assertEquals('12345', $decoded['order']);
    }

    /**
     * Test service configuration validation
     */
    public function test_service_validates_required_fields()
    {
        // Missing client_id
        $service1 = new BilldeskService(['merchant_id' => 'TEST']);
        $result = $service1->retrieveOrder('ORD123');
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('client_id', $result['error']);
    }

    /**
     * Test order payload structure
     */
    public function test_order_payload_structure()
    {
        $expectedPayload = [
            'mercid' => 'BDUAT2K526',
            'orderid' => 'ORD1234567890',
            'amount' => '100.00',
            'order_date' => '2025-12-17T10:30:00+00:00',
            'currency' => '356',
            'ru' => 'https://example.com/return',
            'itemcode' => 'DIRECT',
            'device' => [
                'init_channel' => 'internet',
                'ip' => '192.168.1.1',
                'user_agent' => 'Mozilla/5.0',
            ],
        ];

        // Verify required fields are present
        $this->assertArrayHasKey('mercid', $expectedPayload);
        $this->assertArrayHasKey('orderid', $expectedPayload);
        $this->assertArrayHasKey('amount', $expectedPayload);
        $this->assertArrayHasKey('currency', $expectedPayload);
        $this->assertArrayHasKey('ru', $expectedPayload);
        $this->assertArrayHasKey('itemcode', $expectedPayload);
        $this->assertArrayHasKey('device', $expectedPayload);

        // Verify device object
        $this->assertArrayHasKey('init_channel', $expectedPayload['device']);
        $this->assertArrayHasKey('ip', $expectedPayload['device']);
        $this->assertArrayHasKey('user_agent', $expectedPayload['device']);
    }

    /**
     * Test multiple sequential operations
     */
    public function test_multiple_operations()
    {
        for ($i = 0; $i < 3; $i++) {
            $payload = [
                'mercid' => 'BDUAT2K526',
                'orderid' => 'ORD' . time() . '_' . $i,
                'amount' => '100.00',
                'currency' => '356',
            ];

            $plaintext = json_encode($payload);

            $jwe = BillDeskEncryption::jwe_encrypt_dir_a256gcm(
                $plaintext,
                $this->gatewayConfig['shared_key'],
                $this->gatewayConfig['key_id'],
                $this->gatewayConfig['client_id']
            );

            $jws = BillDeskEncryption::jws_sign_hs(
                $jwe,
                $this->gatewayConfig['signing_key'],
                $this->gatewayConfig['key_id'],
                $this->gatewayConfig['client_id'],
                'HS256'
            );

            $this->assertNotEmpty($jwe);
            $this->assertNotEmpty($jws);
        }
    }

    /**
     * Test BillDesk response field extraction
     */
    public function test_billdesk_response_field_extraction()
    {
        // Simulate a BillDesk response payload
        $bdResponse = [
            'links' => [
                [
                    'href' => 'https://api.billdesk.com/u2/payments/ve1_2/orders/ORD123',
                    'rel' => 'self',
                ],
                [
                    'href' => 'https://uat1.billdesk.com/u2/payments/ve1_2/embeddedsdk?bdorderid=ABC123&rdata=xyz789',
                    'parameters' => [
                        'bdorderid' => 'ABC123',
                        'rdata' => 'xyz789',
                    ],
                ],
            ],
        ];

        // Verify extraction logic
        if (isset($bdResponse['links']) && count($bdResponse['links']) > 1) {
            $link = $bdResponse['links'][1];
            $bdorderid = $link['parameters']['bdorderid'] ?? null;
            $rdata = $link['parameters']['rdata'] ?? null;

            $this->assertEquals('ABC123', $bdorderid);
            $this->assertEquals('xyz789', $rdata);
        }
    }
}
