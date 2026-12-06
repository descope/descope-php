<?php

namespace Descope\Tests;

use Descope\SDK\Cache\InMemoryCache;
use Descope\SDK\DescopeSDK;
use Descope\SDK\EndpointsV1;
use Descope\SDK\Exception\TokenException;
use Descope\SDK\Token\MLDSA;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class MLDSATest extends TestCase
{
    use JwtTestHelpers;

    private const PROJECT_ID = 'test_project_id';

    protected function tearDown(): void
    {
        InMemoryCache::clear();
    }

    public function testMldsaTokenValidates()
    {
        $this->requireMldsaSupport();
        $key = $this->mldsaPrivateKey();
        $token = $this->tokenSignedWithMldsa($key, 'pq-key');

        $claims = $this->extractorFor([$this->mldsaJwk($key, 'pq-key')])->getClaims($token);

        $this->assertSame('user-1', $claims['sub']);
    }

    public function testMldsaTokenWithTamperedSignatureIsRejected()
    {
        $this->requireMldsaSupport();
        $key = $this->mldsaPrivateKey();
        [$header, $payload, $signature] = explode('.', $this->tokenSignedWithMldsa($key, 'pq-key'));
        $signature = base64_decode(strtr($signature, '-_', '+/'));
        $signature[10] = chr(ord($signature[10]) ^ 0x01);

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Invalid signature');
        $this->extractorFor([$this->mldsaJwk($key, 'pq-key')])
            ->getClaims("$header.$payload." . $this->base64UrlEncode($signature));
    }

    public function testMldsaTokenIsRejectedForRsaKeyWithSameKid()
    {
        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Key type does not match the token algorithm.');
        $this->extractorFor([$this->jwkFromPrivateKey($this->privateKey(), 'shared-kid')])
            ->getClaims($this->signingInput('ML-DSA-44', 'shared-kid') . '.AAAA');
    }

    public function testMldsaTokenIsRejectedForAkpKeyWithOtherAlg()
    {
        $jwk = ['kid' => 'pq-key', 'kty' => 'AKP', 'alg' => 'ML-DSA-65', 'pub' => $this->randomPub()];

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Key algorithm does not match the token algorithm.');
        $this->extractorFor([$jwk])->getClaims($this->signingInput('ML-DSA-44', 'pq-key') . '.AAAA');
    }

    public function testRs256TokenIsRejectedForMldsaKeyWithSameKid()
    {
        $rsaKey = $this->privateKey();
        $jwk = ['kid' => 'shared-kid', 'kty' => 'AKP', 'alg' => 'ML-DSA-44', 'pub' => $this->randomPub()];

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Key type does not match the token algorithm.');
        $this->extractorFor([$jwk])->getClaims($this->tokenSignedWithRsa($rsaKey, 'shared-kid'));
    }

    public function testRuntimeWithoutMldsaRejectsMldsaTokensAndStillVerifiesRs256()
    {
        if ($this->mldsaSupported()) {
            $this->markTestSkipped('This runtime verifies ML-DSA-44.');
        }
        $rsaKey = $this->privateKey();
        $extractor = $this->extractorFor([
            ['kid' => 'pq-key', 'kty' => 'AKP', 'alg' => 'ML-DSA-44', 'pub' => $this->randomPub()],
            $this->jwkFromPrivateKey($rsaKey, 'rsa-key'),
        ]);

        $this->assertSame('user-1', $extractor->getClaims($this->tokenSignedWithRsa($rsaKey, 'rsa-key'))['sub']);
        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('this runtime cannot verify ML-DSA-44');
        $extractor->getClaims($this->signingInput('ML-DSA-44', 'pq-key') . '.AAAA');
    }

    /**
     * @dataProvider v3WithoutKeySetProvider
     */
    public function testKeysFallBackToV2WhenV3DoesNotServeAKeySet(Response $v3Response)
    {
        $rsaKey = $this->privateKey();
        $requests = [];
        $sdk = $this->sdk([$v3Response, $this->keySetResponse([$this->jwkFromPrivateKey($rsaKey, 'rsa-key')])], $requests);

        $this->assertTrue($sdk->verify($this->tokenSignedWithRsa($rsaKey, 'rsa-key')));
        $this->assertSame([
            'https://api.descope.com/v3/keys/' . self::PROJECT_ID,
            'https://api.descope.com/v2/keys/' . self::PROJECT_ID,
        ], $this->uris($requests));
    }

    public static function v3WithoutKeySetProvider(): array
    {
        return [
            '404' => [new Response(404, [], '{"errorCode":"E011004"}')],
            'HTML page' => [new Response(200, ['Content-Type' => 'text/html'], '<html><body>Not here</body></html>')],
            'JSON without keys' => [new Response(200, [], '{"ok":true}')],
        ];
    }

    /**
     * @dataProvider v3FailureProvider
     */
    public function testV3FailureDoesNotFallBackToV2(Response $v3Response)
    {
        $rsaKey = $this->privateKey();
        $requests = [];
        $sdk = $this->sdk([$v3Response, $this->keySetResponse([$this->jwkFromPrivateKey($rsaKey, 'rsa-key')])], $requests);

        $thrown = false;
        try {
            $sdk->verify($this->tokenSignedWithRsa($rsaKey, 'rsa-key'));
        } catch (\Exception $e) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'expected the key fetch to fail');
        $this->assertSame(['https://api.descope.com/v3/keys/' . self::PROJECT_ID], $this->uris($requests));
    }

    public static function v3FailureProvider(): array
    {
        return ['500' => [new Response(500)], 'empty keys' => [new Response(200, [], '{"keys":[]}')]];
    }

    public function testProtocolHeaderIsSentOnlyWhileAnMldsaKeyIsCached()
    {
        $rsaKey = $this->privateKey();
        $mldsaJwk = ['kid' => 'pq-key', 'kty' => 'AKP', 'alg' => 'ML-DSA-44', 'pub' => $this->randomPub()];
        $requests = [];
        $sdk = $this->sdk([
            new Response(200, [], '{}'),
            $this->keySetResponse([$this->jwkFromPrivateKey($rsaKey, 'rsa-key'), $mldsaJwk]),
            new Response(200, [], '{}'),
        ], $requests);

        $sdk->api->doPost(EndpointsV1::$SIGN_IN_PASSWORD_PATH, [], false);
        $sdk->verify($this->tokenSignedWithRsa($rsaKey, 'rsa-key'));
        $sdk->api->doPost(EndpointsV1::$SIGN_IN_PASSWORD_PATH, [], false);

        $this->assertFalse($requests[0]['request']->hasHeader('x-descope-protocol-version'));
        $this->assertFalse($requests[1]['request']->hasHeader('x-descope-protocol-version'));
        if ($this->mldsaSupported()) {
            $this->assertSame('2', $requests[2]['request']->getHeaderLine('x-descope-protocol-version'));
        } else {
            $this->assertFalse($requests[2]['request']->hasHeader('x-descope-protocol-version'));
        }
    }

    public function testProtocolHeaderIsNotSentWithClassicalKeysOnly()
    {
        $rsaKey = $this->privateKey();
        $requests = [];
        $sdk = $this->sdk([
            $this->keySetResponse([$this->jwkFromPrivateKey($rsaKey, 'rsa-key')]),
            new Response(200, [], '{}'),
        ], $requests);

        $sdk->verify($this->tokenSignedWithRsa($rsaKey, 'rsa-key'));
        $sdk->api->doPost(EndpointsV1::$SIGN_IN_PASSWORD_PATH, [], false);

        $this->assertFalse($requests[1]['request']->hasHeader('x-descope-protocol-version'));
    }

    private function sdk(array $responses, array &$requests): DescopeSDK
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($requests));

        return new DescopeSDK([
            'projectId' => self::PROJECT_ID,
            'baseUrl' => 'https://api.descope.com',
            'httpClient' => new Client(['handler' => $stack]),
        ]);
    }

    private function keySetResponse(array $keys): Response
    {
        return new Response(200, [], json_encode(['keys' => $keys]));
    }

    private function uris(array $requests): array
    {
        return array_map(function ($transaction) {
            return (string) $transaction['request']->getUri();
        }, $requests);
    }

    private function mldsaSupported(): bool
    {
        return MLDSA::publicKey(['kty' => 'AKP', 'alg' => 'ML-DSA-44', 'pub' => $this->randomPub()]) !== null;
    }

    private function requireMldsaSupport(): void
    {
        if (!$this->mldsaSupported()) {
            $this->markTestSkipped('ML-DSA-44 needs PHP 8.4+ with OpenSSL 3.5+.');
        }
    }

    private function randomPub(): string
    {
        return $this->base64UrlEncode(random_bytes(1312));
    }

    /**
     * Generates an ML-DSA-44 key from a random seed (PKCS#8 seed-only form, RFC 9881).
     */
    private function mldsaPrivateKey()
    {
        $body = "\x02\x01\x00\x30\x0b\x06\x09\x60\x86\x48\x01\x65\x03\x04\x03\x11\x04\x22\x80\x20" . random_bytes(32);
        $der = "\x30" . chr(strlen($body)) . $body;

        $label = 'PRIVATE KEY';

        return openssl_pkey_get_private(
            "-----BEGIN $label-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END $label-----\n"
        );
    }

    private function mldsaJwk($privateKey, string $kid): array
    {
        $spki = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($privateKey)['key']));

        return ['kid' => $kid, 'kty' => 'AKP', 'alg' => 'ML-DSA-44', 'pub' => $this->base64UrlEncode(substr($spki, -1312))];
    }

    private function signingInput(string $algorithm, string $kid): string
    {
        $claims = ['sub' => 'user-1', 'iss' => 'https://api.descope.com/' . self::PROJECT_ID, 'exp' => time() + 300, 'drn' => 'DS'];

        return $this->base64UrlEncode(json_encode(['alg' => $algorithm, 'kid' => $kid, 'typ' => 'JWT'])) . '.' .
            $this->base64UrlEncode(json_encode($claims));
    }

    private function tokenSignedWithMldsa($privateKey, string $kid): string
    {
        $signingInput = $this->signingInput('ML-DSA-44', $kid);
        openssl_sign($signingInput, $signature, $privateKey, 0);

        return $signingInput . '.' . $this->base64UrlEncode($signature);
    }

    private function tokenSignedWithRsa($rsaKey, string $kid): string
    {
        $signingInput = $this->signingInput('RS256', $kid);
        openssl_sign($signingInput, $signature, $rsaKey, 'sha256');

        return $signingInput . '.' . $this->base64UrlEncode($signature);
    }
}
