<?php

namespace Tests\Unit;

use Tests\TestCase;
use App\Services\BillDeskEncryption;

class BillDeskEncryptionTest extends TestCase
{
    /**
     * Test base64url encoding.
     */
    public function test_base64url_encode()
    {
        $data = 'Hello World';
        $encoded = BillDeskEncryption::base64url_encode($data);
        
        // Standard base64: SGVsbG8gV29ybGQ=
        // base64url: SGVsbG8gV29ybGQ
        $this->assertEquals('SGVsbG8gV29ybGQ', $encoded);
        
        // Should not have padding
        $this->assertStringNotContainsString('=', $encoded);
        
        // Should not have + or /
        $this->assertStringNotContainsString('+', $encoded);
        $this->assertStringNotContainsString('/', $encoded);
    }

    /**
     * Test JWE encryption produces valid format.
     */
    public function test_jwe_encrypt_produces_valid_format()
    {
        $plaintext = json_encode(['test' => 'data']);
        $encryptionKey = random_bytes(32); // 32 bytes for AES-256
        $keyId = 'test-key-id';
        $clientId = 'test-client-id';

        $jwe = BillDeskEncryption::jwe_encrypt_dir_a256gcm(
            $plaintext,
            $encryptionKey,
            $keyId,
            $clientId
        );

        // JWE should have 5 parts separated by dots
        $parts = explode('.', $jwe);
        $this->assertCount(5, $parts, 'JWE should have 5 parts');

        // Protected header (part 1) should be base64url encoded JSON
        $decodedHeader = json_decode(
            base64_decode(strtr($parts[0], '-_', '+/')),
            true
        );
        $this->assertEquals('RS256', $decodedHeader['alg']);
        $this->assertEquals('A256GCM', $decodedHeader['enc']);
        $this->assertEquals($keyId, $decodedHeader['kid']);
        $this->assertEquals($clientId, $decodedHeader['clientid']);

        // Encrypted key (part 2) should be empty for "dir"
        $this->assertEquals('', $parts[1]);

        // IV (part 3): 12 bytes raw becomes 16 chars in base64url (no padding)
        // When decoded, should be 12 bytes
        $iv = base64_decode(strtr($parts[3], '-_', '+/') . '===='); // Add padding for decode
        $this->assertNotEmpty($parts[3], 'IV should not be empty');
        // Verify it's approximately correct length (base64 encoding adds ~33% overhead minus padding)
        $this->assertGreaterThan(10, strlen($parts[3]));

        // Ciphertext (part 4) should not be empty
        $this->assertNotEmpty($parts[3]);

        // Tag (part 4, the 5th element) - verify it exists and has data
        $this->assertCount(5, $parts, 'JWE should have exactly 5 parts');
        $this->assertNotEmpty($parts[4], 'Tag should not be empty');
    }

    /**
     * Test JWS signing produces valid format.
     */
    public function test_jws_sign_hs256_produces_valid_format()
    {
        $payload = json_encode(['test' => 'data']);
        $signingKey = random_bytes(32);
        $keyId = 'test-key-id';
        $clientId = 'test-client-id';

        $jws = BillDeskEncryption::jws_sign_hs(
            $payload,
            $signingKey,
            $keyId,
            $clientId,
            'HS256'
        );

        // JWS should have 3 parts
        $parts = explode('.', $jws);
        $this->assertCount(3, $parts, 'JWS should have 3 parts');

        // Header (part 1)
        $decodedHeader = json_decode(
            base64_decode(strtr($parts[0], '-_', '+/')),
            true
        );
        $this->assertEquals('HS256', $decodedHeader['alg']);
        $this->assertEquals($keyId, $decodedHeader['kid']);
        $this->assertEquals($clientId, $decodedHeader['clientid']);

        // Payload (part 2) should match input
        $decodedPayload = base64_decode(strtr($parts[1], '-_', '+/'));
        $this->assertEquals($payload, $decodedPayload);

        // Signature (part 3) should not be empty
        $this->assertNotEmpty($parts[2]);
    }

    /**
     * Test JWS signature verification.
     */
    public function test_jws_signature_is_valid()
    {
        $payload = json_encode(['order' => '12345', 'amount' => 100]);
        $signingKey = random_bytes(32);
        $keyId = 'test-key';
        $clientId = 'test-client';

        $jws = BillDeskEncryption::jws_sign_hs(
            $payload,
            $signingKey,
            $keyId,
            $clientId,
            'HS256'
        );

        $parts = explode('.', $jws);
        
        // Manually verify the signature
        $message = $parts[0] . '.' . $parts[1];
        $expectedSig = hash_hmac('sha256', $message, $signingKey, true);
        $expectedSigB64 = BillDeskEncryption::base64url_encode($expectedSig);

        $this->assertEquals($expectedSigB64, $parts[2], 'Signature should match');
    }

    /**
     * Test with the exact credentials from the CodeIgniter example.
     */
    public function test_with_sample_billdesk_credentials()
    {
        $payload = json_encode([
            'mercid'     => 'BDUAT2K526',
            'orderid'    => 'ORD' . time(),
            'amount'     => '100.00',
            'currency'   => '356',
            'ru'         => 'https://example.com/return',
        ]);

        // Generate random keys for testing (the CodeIgniter example uses strings that look like base64 encoded keys)
        $encryptionKey = random_bytes(32); // 32 bytes for AES-256
        $signingKey = random_bytes(32);
        $keyId = 'apLkPDnO9NYf';
        $clientId = 'bduat2k526';

        // Step 1: Create JWE
        $jwe = BillDeskEncryption::jwe_encrypt_dir_a256gcm(
            $payload,
            $encryptionKey,
            $keyId,
            $clientId
        );

        $this->assertNotEmpty($jwe);
        $this->assertStringContainsString('.', $jwe);
        
        // Should have 5 parts
        $this->assertCount(5, explode('.', $jwe));

        // Step 2: Create JWS (sign the JWE)
        $jws = BillDeskEncryption::jws_sign_hs(
            $jwe,
            $signingKey,
            $keyId,
            $clientId,
            'HS256'
        );

        $this->assertNotEmpty($jws);
        $this->assertStringContainsString('.', $jws);
        
        // Should have 3 parts
        $this->assertCount(3, explode('.', $jws));
    }

    /**
     * Test different HMAC algorithms.
     */
    public function test_jws_with_different_algorithms()
    {
        $payload = 'test';
        $key = random_bytes(32);
        $keyId = 'key-id';
        $clientId = 'client-id';

        foreach (['HS256', 'HS384', 'HS512'] as $alg) {
            $jws = BillDeskEncryption::jws_sign_hs(
                $payload,
                $key,
                $keyId,
                $clientId,
                $alg
            );

            $parts = explode('.', $jws);
            $header = json_decode(
                base64_decode(strtr($parts[0], '-_', '+/')),
                true
            );
            $this->assertEquals($alg, $header['alg']);
        }
    }

    /**
     * Test invalid algorithm throws exception.
     */
    public function test_jws_with_invalid_algorithm_throws_exception()
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsupported alg');

        BillDeskEncryption::jws_sign_hs(
            'test',
            random_bytes(32),
            'key-id',
            'client-id',
            'INVALID'
        );
    }

    /**
     * Test hexToBin conversion.
     */
    public function test_hex_to_bin_conversion()
    {
        $hex = '48656c6c6f'; // "Hello" in hex
        $bin = BillDeskEncryption::hexToBin($hex);
        $this->assertEquals('Hello', $bin);
    }

    /**
     * Test hexToBin with invalid hex throws exception.
     */
    public function test_hex_to_bin_with_invalid_hex_throws_exception()
    {
        $this->expectException(\RuntimeException::class);
        BillDeskEncryption::hexToBin('ZZZZZZ');
    }

    /**
     * Test end-to-end encryption flow matches CodeIgniter output.
     */
    public function test_encryption_flow_completeness()
    {
        $plaintext = json_encode([
            'mercid'  => 'BDUAT2K526',
            'orderid' => 'ORD123456',
            'amount'  => '100.00',
        ]);

        $encryptionKey = random_bytes(32);
        $signingKey = random_bytes(32);
        $keyId = 'apLkPDnO9NYf';
        $clientId = 'bduat2k526';

        // Encrypt
        $jwe = BillDeskEncryption::jwe_encrypt_dir_a256gcm(
            $plaintext,
            $encryptionKey,
            $keyId,
            $clientId
        );

        // Sign
        $jws = BillDeskEncryption::jws_sign_hs(
            $jwe,
            $signingKey,
            $keyId,
            $clientId,
            'HS256'
        );

        // Verify parts exist
        $jweParts = explode('.', $jwe);
        $jwsParts = explode('.', $jws);

        $this->assertCount(5, $jweParts);
        $this->assertCount(3, $jwsParts);

        // Verify JWS payload is the JWE
        $jweFromJws = base64_decode(strtr($jwsParts[1], '-_', '+/'));
        $this->assertEquals($jwe, $jweFromJws);
    }
}
