<?php

namespace App\Services;

use RuntimeException;

class BillDeskEncryption
{
    /**
     * Base64URL encode.
     */
    public static function base64url_encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Create a JWE Compact Serialization with direct AES-256-GCM.
     *
     * @param string $plaintext      The JSON (or plain) payload to encrypt.
     * @param string $encryptionKey  32-byte raw key.
     * @param string $keyId          BillDesk encryption key ID.
     * @param string $clientId       BillDesk client ID.
     * @return string                JWE Compact (5 parts, dot-separated).
     */
    public static function jwe_encrypt_dir_a256gcm(
        string $plaintext,
        string $encryptionKey,
        string $keyId,
        string $clientId
    ): string {
        // 1) Build protected header
        $hdr = [
            'alg'      => 'dir',
            'enc'      => 'A256GCM',
            'kid'      => $keyId,
            'clientid' => $clientId
        ];
        $protected = self::base64url_encode(json_encode($hdr));

        // 2) Generate a 96-bit IV
        $iv = random_bytes(12);

        // 3) Encrypt with AES-256-GCM, passing the protected header as AAD
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            $encryptionKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $protected,
            16   // 128-bit tag
        );

        if ($ciphertext === false) {
            throw new RuntimeException('AES-256-GCM encryption failed');
        }

        // 4) Assemble the five-part compact JWE: [protected].[encryptedKey].[iv].[ciphertext].[tag]
        //    For "dir" encryptedKey is empty
        return implode('.', [
            $protected,
            '',
            self::base64url_encode($iv),
            self::base64url_encode($ciphertext),
            self::base64url_encode($tag)
        ]);
    }

    /**
     * Create a JWS Compact Serialization (HMAC).
     *
     * @param string $payload     The JSON (or plain) payload to sign.
     * @param string $signingKey  Raw HMAC key.
     * @param string $keyId       BillDesk signing key ID.
     * @param string $clientId    BillDesk client ID.
     * @param string $alg         One of "HS256","HS384","HS512".
     * @return string             JWS Compact (3 parts).
     */
    public static function jws_sign_hs(
        string $payload,
        string $signingKey,
        string $keyId,
        string $clientId,
        string $alg = 'HS256'
    ): string {
        // map alg → hash algorithm
        $hashes = ['HS256'=>'sha256','HS384'=>'sha384','HS512'=>'sha512'];
        if (!isset($hashes[$alg])) {
            throw new RuntimeException("Unsupported alg $alg");
        }

        // 1) Header
        $hdr = [
            'alg'      => $alg,
            'kid'      => $keyId,
            'clientid' => $clientId
        ];
        $protected = self::base64url_encode(json_encode($hdr));

        // 2) Message to sign
        $message = $protected . '.' . self::base64url_encode($payload);

        // 3) Compute HMAC
        $sig = hash_hmac($hashes[$alg], $message, $signingKey, true);

        // 4) Compact serialization: [protected].[payload].[signature]
        return $message . '.' . self::base64url_encode($sig);
    }

    /**
     * Convert hex string to binary.
     */
    public static function hexToBin(string $hex): string
    {
        if (!ctype_xdigit($hex)) {
            throw new RuntimeException('Invalid hex string');
        }
        return hex2bin($hex);
    }
}
