<?php

namespace Descope\Tests;

use Descope\SDK\Cache\CacheInterface;
use Descope\SDK\Configuration\SDKConfig;
use Descope\SDK\Token\Extractor;

trait JwtTestHelpers
{
    private function extractorFor(array $jwks): Extractor
    {
        $cache = new class(['keys' => $jwks, 'fetchedAt' => time()]) implements CacheInterface {
            private $entry;

            public function __construct(array $entry)
            {
                $this->entry = $entry;
            }

            public function get(string $key)
            {
                return $this->entry;
            }

            public function set(string $key, $value, int $ttl = 3600): bool
            {
                return true;
            }

            public function delete(string $key): bool
            {
                return true;
            }
        };

        return new Extractor(new SDKConfig(['projectId' => 'test_project_id'], $cache));
    }

    private function privateKey(int $bits = 1024)
    {
        return openssl_pkey_new([
            'private_key_bits' => $bits,
            'private_key_type' => OPENSSL_KEYTYPE_RSA
        ]);
    }

    private function jwkFromPrivateKey($privateKey, string $kid = 'legit-key', string $alg = 'RS256'): array
    {
        $details = openssl_pkey_get_details($privateKey);
        return [
            'kid' => $kid,
            'kty' => 'RSA',
            'alg' => $alg,
            'n' => $this->base64UrlEncode($details['rsa']['n']),
            'e' => $this->base64UrlEncode($details['rsa']['e'])
        ];
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
