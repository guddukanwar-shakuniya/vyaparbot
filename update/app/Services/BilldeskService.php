<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BilldeskService
{
    protected $clientId;
    protected $keyId;
    protected $sharedKey;
    protected $signingKey;
    protected $merchantId;
    protected $env;
    protected $createOrderUrl;
    protected $retrieveOrderUrl;
    protected $paymentFormUrl;

    public function __construct(array $gatewayValues)
    {
        $this->env = strtolower($gatewayValues['environment'] ?? 'sandbox');
        $prefix = ($this->env === 'production') ? 'production_' : 'sandbox_';

        // Normalize incoming config to avoid whitespace/nulls causing auth errors
        $this->clientId = isset($gatewayValues[$prefix . 'client_id']) ? trim($gatewayValues[$prefix . 'client_id']) : null;
        $this->keyId = isset($gatewayValues[$prefix . 'key_id']) ? trim($gatewayValues[$prefix . 'key_id']) : null;

        // Handle both base64-encoded and raw binary keys
        $sharedKeyValue = isset($gatewayValues[$prefix . 'shared_key']) ? $this->sanitizeKey($gatewayValues[$prefix . 'shared_key']) : null;
        $signingKeyValue = isset($gatewayValues[$prefix . 'signing_key']) ? $this->sanitizeKey($gatewayValues[$prefix . 'signing_key']) : null;

        // Debug logging
        if (empty($sharedKeyValue)) {
            Log::error("BillDesk Service: Shared Key is empty for prefix '$prefix'. Available keys: " . implode(', ', array_keys($gatewayValues)));
        } else {
            // Log key details for debugging (masked)
            $keyLen = strlen($sharedKeyValue);
            $keyStart = substr($sharedKeyValue, 0, 4);
            $keyEnd = substr($sharedKeyValue, -4);
            Log::info("BillDesk Service: Loaded Shared Key. Length: $keyLen. Start: $keyStart. End: $keyEnd. Prefix: $prefix");
        }

        // Decode keys if needed
        $this->sharedKey = $sharedKeyValue ? $this->decodeKeyIfNeeded($sharedKeyValue) : null;
        $this->signingKey = $signingKeyValue ? $this->decodeKeyIfNeeded($signingKeyValue) : null;

        // Log final key lengths
        $finalSharedLen = $this->sharedKey ? strlen($this->sharedKey) : 0;
        $finalSigningLen = $this->signingKey ? strlen($this->signingKey) : 0;
        Log::info("BillDesk Service: Final Key Lengths - Shared: $finalSharedLen bytes, Signing: $finalSigningLen bytes");

        // BillDesk expects mercid; fallback to clientId if a dedicated merchant_id is not set
        $this->merchantId = isset($gatewayValues[$prefix . 'merchant_id']) && $gatewayValues[$prefix . 'merchant_id'] !== ''
            ? trim($gatewayValues[$prefix . 'merchant_id'])
            : $this->clientId;

        if ($this->env === 'production') {
            // Production Environment
            $this->createOrderUrl = 'https://api.billdesk.com/payments/ve1_2/orders/create';
            $this->paymentFormUrl = 'https://api.billdesk.com/web/v1_2/embeddedsdk';
            $this->retrieveOrderUrl = 'https://api.billdesk.com/payments/ve1_2/transactions/get';
        } else {
            // UAT (Test) Environment
            $this->createOrderUrl = 'https://uat1.billdesk.com/u2/payments/ve1_2/orders/create';
            $this->paymentFormUrl = 'https://uat1.billdesk.com/u2/web/v1_2/embeddedsdk';
            $this->retrieveOrderUrl = 'https://uat1.billdesk.com/u2/payments/ve1_2/transactions/get';
        }
    }

    /**
     * Get the payment form URL for the current environment
     */
    public function getPaymentFormUrl(): string
    {
        return $this->paymentFormUrl;
    }

    /**
     * Get the merchant ID
     */
    public function getMerchantId(): ?string
    {
        return $this->merchantId;
    }

    /**
     * Sanitize key string by removing invisible characters
     */
    private function sanitizeKey($key)
    {
        if (empty($key)) return null;
        // Remove any non-printable characters and whitespace
        return preg_replace('/[\x00-\x1F\x7F\s]/', '', $key);
    }

    /**
     * Decode a key if it's base64-encoded or Hex-encoded; otherwise return as-is.
     */
    private function decodeKeyIfNeeded(string $key): string
    {
        // 1. If it's a 64-character Hex string, convert to binary (32 bytes)
        if (strlen($key) === 64 && ctype_xdigit($key)) {
            return hex2bin($key);
        }

        // 2. If key appears to be base64-encoded (printable ASCII except +/=)
        // and decoding to 32 bytes, use decoded version
        if (preg_match('/^[A-Za-z0-9+\/]+=*$/', $key)) {
            try {
                $decoded = base64_decode($key, true);
                // If decoded is 32 bytes, treat as decoded key
                if ($decoded !== false && strlen($decoded) === 32) {
                    return $decoded;
                }
            } catch (\Throwable $e) {
                // Fall through to use raw key
            }
        }

        // 3. If already 32 bytes, use as-is
        if (strlen($key) === 32) {
            return $key;
        }

        // 4. Otherwise try to decode as base64 anyway (fallback)
        $decoded = base64_decode($key, true);
        if ($decoded !== false && strlen($decoded) === 32) {
            return $decoded;
        }

        // Fall back to original (might be invalid, will error during encryption)
        return $key;
    }

    /**
     * Create an order with BillDesk using JWE + JWS encryption.
     *
     * @param array $payload The order payload
     * @return array Response with success flag, bdorderid, rdata, etc.
     */
    public function createOrder(array $payload): array
    {
        if (empty($this->clientId)) {
            return ['success' => false, 'error' => 'client_id not configured for BillDesk'];
        }
        if (empty($this->merchantId)) {
            return ['success' => false, 'error' => 'merchant_id not configured for BillDesk'];
        }
        if (empty($this->sharedKey)) {
            return ['success' => false, 'error' => 'shared_key not configured for BillDesk'];
        }
        if (empty($this->signingKey)) {
            return ['success' => false, 'error' => 'signing_key not configured for BillDesk'];
        }

        $payload['mercid'] = $this->merchantId;
        // $payload['ts'] = date('c'); // Removed to match reference implementation

        try {
            // Step 1: Encrypt the payload with JWE (AES-256-GCM)
            $plaintext = json_encode($payload);
            $jwe = BillDeskEncryption::jwe_encrypt_dir_a256gcm(
                $plaintext,
                $this->sharedKey,
                $this->keyId,
                $this->clientId
            );

            // Step 2: Sign the JWE with JWS (HMAC-SHA256)
            $jws = BillDeskEncryption::jws_sign_hs(
                $jwe,
                $this->signingKey,
                $this->keyId,
                $this->clientId,
                'HS256'
            );

            // Step 3: Make the HTTP request to BillDesk
            $traceId = bin2hex(random_bytes(16));
            $timestamp = time();

            $response = Http::withHeaders([
                'Content-Type' => 'application/jose',
                'Accept' => 'application/jose',
                'BD-Traceid' => $traceId,
                'BD-Timestamp' => (string)$timestamp,
            ])->post($this->createOrderUrl, $jws);

            if (!$response->successful()) {
                return [
                    'success' => false,
                    'http_status' => $response->status(),
                    'body' => $response->body(),
                    'error' => [
                        'success' => false,
                        'http_status' => $response->status(),
                        'body' => $response->body(),
                    ],
                    'client_id' => $this->clientId,
                    'merchant_id' => $this->merchantId,
                    'key_id' => $this->keyId,
                    'environment' => $this->env,
                    'order_url' => $this->createOrderUrl,
                ];
            }

            // Step 4: Decrypt the response (JWS -> JWE -> plaintext)
            $decryptedResponse = $this->decryptResponse($response->body());
            if (!$decryptedResponse['success']) {
                return array_merge($decryptedResponse, [
                    'client_id' => $this->clientId,
                    'merchant_id' => $this->merchantId,
                    'key_id' => $this->keyId,
                    'environment' => $this->env,
                ]);
            }

            $payload = $decryptedResponse['payload'];

            // Extract BillDesk-specific response fields
            $bdorderid = null;
            $rdata = null;
            $redirectUrl = null;

            // Try to extract from links array (BillDesk standard response format)
            if (isset($payload['links']) && is_array($payload['links']) && count($payload['links']) > 1) {
                $link = $payload['links'][1];
                if (isset($link['parameters'])) {
                    $bdorderid = $link['parameters']['bdorderid'] ?? null;
                    $rdata = $link['parameters']['rdata'] ?? null;
                    $redirectUrl = $link['href'] ?? null;
                }
            }

            // Fallback to direct fields
            $bdorderid = $bdorderid ?? $payload['bdorderid'] ?? $payload['order_id'] ?? null;
            $rdata = $rdata ?? $payload['rdata'] ?? null;
            $redirectUrl = $redirectUrl ?? $payload['redirect_url'] ?? $payload['url'] ?? null;

            return [
                'success' => true,
                'payload' => $payload,
                'bdorderid' => $bdorderid,
                'rdata' => $rdata,
                'redirect_url' => $redirectUrl,
                'bd_order_id' => $bdorderid,
                'token' => $payload['token'] ?? null,
                'client_id' => $this->clientId,
                'merchant_id' => $this->merchantId,
                'key_id' => $this->keyId,
                'environment' => $this->env,
                'order_url' => $this->createOrderUrl,
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'client_id' => $this->clientId,
                'merchant_id' => $this->merchantId,
                'key_id' => $this->keyId,
                'environment' => $this->env,
            ];
        }
    }

    /**
     * Decrypt a JWS response from BillDesk.
     *
     * Format: JWS(JWE(plaintext))
     * - First verify and extract the JWE from the JWS
     * - Then decrypt the JWE to get the plaintext
     *
     * @param string $jws The JWS compact serialization
     * @return array ['success' => bool, 'payload' => array, 'error' => string]
     */
    public function decryptResponse(string $jws): array
    {
        try {
            $parts = explode('.', $jws);
            if (count($parts) !== 3) {
                return ['success' => false, 'error' => 'Invalid JWS format (expected 3 parts)'];
            }

            list($hB64, $pB64, $sB64) = $parts;

            // Step 1: Verify the JWS signature
            $message = $hB64 . '.' . $pB64;
            $sig = base64_decode(strtr($sB64, '-_', '+/'));

            // Verify using HMAC-SHA256
            $calcsig = hash_hmac('sha256', $message, $this->signingKey, true);
            if (!hash_equals($calcsig, $sig)) {
                return ['success' => false, 'error' => 'JWS signature verification failed'];
            }

            // Step 2: Extract the JWE from the JWS payload
            $jwe = base64_decode(strtr($pB64, '-_', '+/'));

            // Step 3: Decrypt the JWE
            $plaintext = $this->decryptJwe($jwe);
            if ($plaintext === null) {
                return ['success' => false, 'error' => 'JWE decryption failed'];
            }

            // Step 4: Parse the plaintext as JSON
            $payload = json_decode($plaintext, true);
            if ($payload === null) {
                return ['success' => false, 'error' => 'Invalid JSON in decrypted payload'];
            }

            return ['success' => true, 'payload' => $payload];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => 'Decryption error: ' . $e->getMessage()];
        }
    }

    /**
     * Decrypt a JWE compact serialization (AES-256-GCM).
     *
     * @param string $jwe The JWE compact serialization
     * @return string|null The plaintext, or null if decryption failed
     */
    private function decryptJwe(string $jwe): ?string
    {
        try {
            $parts = explode('.', $jwe);
            if (count($parts) !== 5) {
                return null;
            }

            list($hB64, $empty, $ivB64, $ciphertextB64, $tagB64) = $parts;

            // Decode all base64url parts
            $protected = $hB64; // This is the Additional Authenticated Data (AAD)
            $iv = base64_decode(strtr($ivB64, '-_', '+/'));
            $ciphertext = base64_decode(strtr($ciphertextB64, '-_', '+/'));
            $tag = base64_decode(strtr($tagB64, '-_', '+/'));

            // Decrypt using AES-256-GCM
            $plaintext = openssl_decrypt(
                $ciphertext,
                'aes-256-gcm',
                $this->sharedKey,
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                $protected
            );

            return $plaintext ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Retrieve order status from BillDesk.
     *
     * @param string $orderId The order ID
     * @return array Response with success flag and order details
     */
    public function retrieveOrder(string $orderId): array
    {
        if (empty($this->clientId)) {
            return ['success' => false, 'error' => 'client_id not configured'];
        }

        try {
            $payload = [
                'mercid' => $this->merchantId,
                'orderid' => $orderId,
                'ts' => date('c'),
            ];

            $plaintext = json_encode($payload);
            $jwe = BillDeskEncryption::jwe_encrypt_dir_a256gcm(
                $plaintext,
                $this->sharedKey,
                $this->keyId,
                $this->clientId
            );

            $jws = BillDeskEncryption::jws_sign_hs(
                $jwe,
                $this->signingKey,
                $this->keyId,
                $this->clientId,
                'HS256'
            );

            $traceId = bin2hex(random_bytes(16));
            $timestamp = time();

            $response = Http::withHeaders([
                'Content-Type' => 'application/jose',
                'Accept' => 'application/jose',
                'BD-Traceid' => $traceId,
                'BD-Timestamp' => (string)$timestamp,
            ])->post($this->retrieveOrderUrl, $jws);

            if (!$response->successful()) {
                return [
                    'success' => false,
                    'error' => 'HTTP ' . $response->status(),
                ];
            }

            $decrypted = $this->decryptResponse($response->body());
            return $decrypted;
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }
}
