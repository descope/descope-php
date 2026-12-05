<?php

namespace Descope\SDK\Token;

/**
 * ML-DSA-44 (FIPS 204) public keys in JWK form (kty AKP, RFC 9964), verified through ext/openssl.
 * Verification needs PHP 8.4+ linked against OpenSSL 3.5+; on older runtimes no key loads.
 */
final class MLDSA
{
    public const ALGORITHM = 'ML-DSA-44';

    private const PUBLIC_KEY_LENGTH = 1312;

    // SubjectPublicKeyInfo DER prefix for id-ml-dsa-44 (2.16.840.1.101.3.4.3.17), followed by the raw public key.
    private const SPKI_PREFIX = '30820532300b06096086480165030403110382052100';

    /**
     * Loads the public key of an ML-DSA-44 JWK. Returns null if the JWK isn't a public ML-DSA-44 key
     * or this runtime can't verify ML-DSA-44 signatures.
     *
     * @return resource|\OpenSSLAsymmetricKey|null
     */
    public static function publicKey(array $jwk)
    {
        if (($jwk['kty'] ?? null) !== 'AKP' || ($jwk['alg'] ?? null) !== self::ALGORITHM
            || isset($jwk['priv']) || !is_string($jwk['pub'] ?? null)) {
            return null;
        }

        $pub = base64_decode(strtr($jwk['pub'], '-_', '+/'), true);
        if ($pub === false || strlen($pub) !== self::PUBLIC_KEY_LENGTH) {
            return null;
        }

        $der = hex2bin(self::SPKI_PREFIX) . $pub;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = @openssl_pkey_get_public($pem);
        // OpenSSL before 3.5 can't load the key. PHP before 8.4 can't verify without a digest and returns false.
        if ($key === false || @openssl_verify('', '', $key, 0) === false) {
            return null;
        }
        return $key;
    }
}
