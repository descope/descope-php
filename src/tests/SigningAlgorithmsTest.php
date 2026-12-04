<?php

namespace Descope\Tests;

use PHPUnit\Framework\TestCase;
use Descope\SDK\Exception\TokenException;

final class SigningAlgorithmsTest extends TestCase
{
    use JwtTestHelpers;

    private const FIXED_VECTOR_PUBLIC_X_HEX = ['0e19d376091da556', '82846fba399bc202', '0cc323d6f80d9121', '5714b75147a4d6d6'];
    private const FIXED_VECTOR_PUBLIC_Y_HEX = ['5ab3d1e9be4e8ac1', '06e3a0f0f1d78127', 'f5a8a46a180cb512', '4007da0c4054c90a'];
    private const FIXED_VECTOR_SIGNATURE_HEX = [
        'f8e4ca73236c5c82', 'bd4added6c8fe3a4', '84b99d4c70535e36', 'dbe1f00e79dd543d',
        '004ee0fdc0c026e2', 'f60a3e9580df36c7', 'dca75ca51d8b0b51', '9bbe5a678b48a318',
    ];

    private const EC_CURVES = ['P-256' => ['name' => 'prime256v1', 'hash' => 'sha256', 'size' => 32, 'alg' => 'ES256'],
        'P-384' => ['name' => 'secp384r1', 'hash' => 'sha384', 'size' => 48, 'alg' => 'ES384'],
        'P-521' => ['name' => 'secp521r1', 'hash' => 'sha512', 'size' => 66, 'alg' => 'ES512']];

    /**
     * @dataProvider ecCurvesProvider
     */
    public function testEcTokenValidatesAgainstEcKey(string $algorithm, string $curve)
    {
        $ecKey = $this->ecKey($curve);
        $token = $this->tokenSignedWithEc($ecKey, $algorithm, $curve, 'ec-key');

        $claims = $this->extractorFor([$this->ecJwk($ecKey, $curve, 'ec-key')])->getClaims($token);

        $this->assertSame('user-1', $claims['sub']);
    }

    public static function ecCurvesProvider(): array
    {
        return ['ES256' => ['ES256', 'P-256'], 'ES384' => ['ES384', 'P-384'], 'ES512' => ['ES512', 'P-521']];
    }

    /**
     * @dataProvider rsaAlgorithmsProvider
     */
    public function testRsaTokenValidatesAgainstRsaJwkWithMatchingAlg(string $algorithm, int $bits)
    {
        $rsaKey = $this->privateKey($bits);
        $token = $this->tokenSignedWithRsa($rsaKey, $algorithm, 'rsa-key');
        $jwk = $this->jwkFromPrivateKey($rsaKey, 'rsa-key', $algorithm);

        $this->assertSame('user-1', $this->extractorFor([$jwk])->getClaims($token)['sub']);
    }

    public static function rsaAlgorithmsProvider(): array
    {
        return ['RS384 with RSA-3072' => ['RS384', 3072], 'RS512' => ['RS512', 1024]];
    }

    public function testEs256TokenIsRejectedForRsaKeyWithSameKid()
    {
        $ecKey = $this->ecKey('P-256');
        $token = $this->tokenSignedWithEc($ecKey, 'ES256', 'P-256', 'shared-kid');

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Key type does not match the token algorithm.');
        $this->extractorFor([$this->jwkFromPrivateKey($this->privateKey(), 'shared-kid')])->getClaims($token);
    }

    public function testEs256TokenIsRejectedForP384Key()
    {
        $token = $this->tokenSignedWithEc($this->ecKey('P-256'), 'ES256', 'P-256', 'ec-key');

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Invalid EC key for the token algorithm.');
        $p384Jwk = array_merge($this->ecJwk($this->ecKey('P-384'), 'P-384', 'ec-key'), ['alg' => 'ES256']);
        $this->extractorFor([$p384Jwk])->getClaims($token);
    }

    public function testRs256TokenIsRejectedForEcKeyWithSameKid()
    {
        $token = $this->tokenSignedWithRsa($this->privateKey(), 'RS256', 'shared-kid');

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Key type does not match the token algorithm.');
        $this->extractorFor([$this->ecJwk($this->ecKey('P-256'), 'P-256', 'shared-kid')])->getClaims($token);
    }

    public function testHeaderAlgorithmDifferingFromJwkAlgorithmIsRejected()
    {
        $rsaKey = $this->privateKey();
        $token = $this->tokenSignedWithRsa($rsaKey, 'RS384', 'rsa-key');
        $jwk = $this->jwkFromPrivateKey($rsaKey, 'rsa-key', 'RS256');

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Key algorithm does not match the token algorithm.');
        $this->extractorFor([$jwk])->getClaims($token);
    }

    public function testJwkWithoutAlgorithmIsRejected()
    {
        $rsaKey = $this->privateKey();
        $token = $this->tokenSignedWithRsa($rsaKey, 'RS256', 'rsa-key');
        $jwk = $this->jwkFromPrivateKey($rsaKey, 'rsa-key');
        unset($jwk['alg']);

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Key algorithm does not match the token algorithm.');
        $this->extractorFor([$jwk])->getClaims($token);
    }

    public function testUnknownKidIsRejected()
    {
        $rsaKey = $this->privateKey();
        $token = $this->tokenSignedWithRsa($rsaKey, 'RS256', 'other-key');

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('No matching key found in JWKS');
        $this->extractorFor([$this->jwkFromPrivateKey($rsaKey, 'rsa-key')])->getClaims($token);
    }

    public function testHs256SignedWithRsaPublicKeyIsRejected()
    {
        $rsaKey = $this->privateKey();
        $signingInput = $this->signingInput('HS256', 'rsa-key');
        $secret = openssl_pkey_get_details($rsaKey)['key'];
        $token = $signingInput . '.' . $this->base64UrlEncode(hash_hmac('sha256', $signingInput, $secret, true));

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Unsupported algorithm.');
        $this->extractorFor([$this->jwkFromPrivateKey($rsaKey, 'rsa-key')])->getClaims($token);
    }

    public function testUnknownKeyTypesAndKeysWithoutKidDoNotBreakRs256()
    {
        $rsaKey = $this->privateKey();
        $token = $this->tokenSignedWithRsa($rsaKey, 'RS256', 'rsa-key');
        $jwks = [
            ['kid' => 'oct-key', 'kty' => 'oct', 'k' => 'AAAA'],
            ['kid' => 'pq-key', 'kty' => 'AKP', 'alg' => 'ML-DSA-65', 'pub' => 'AAAA'],
            ['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => 'AAAA'],
            $this->ecJwk($this->ecKey('P-256'), 'P-256', 'ec-key'),
            $this->jwkFromPrivateKey($rsaKey, 'rsa-key'),
        ];

        $this->assertSame('user-1', $this->extractorFor($jwks)->getClaims($token)['sub']);
    }

    /**
     * @dataProvider unsupportedAlgorithmsProvider
     */
    public function testUnsupportedAlgorithmIsRejected(string $algorithm)
    {
        $token = $this->base64UrlEncode(json_encode(['alg' => $algorithm, 'kid' => 'k'])) . '.' .
            $this->base64UrlEncode(json_encode($this->claims())) . '.';

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Unsupported algorithm.');
        $this->extractorFor([])->getClaims($token);
    }

    public static function unsupportedAlgorithmsProvider(): array
    {
        return ['none' => ['none'], 'PS256' => ['PS256']];
    }

    /**
     * @dataProvider badEs256SignaturesAndKeysProvider
     */
    public function testBadEs256SignatureOrKeyIsRejected(callable $tamperSignature, string $expectedMessage)
    {
        $ecKey = $this->ecKey('P-256');
        $signingInput = $this->signingInput('ES256', 'ec-key');
        $rawSignature = $this->derToRawEcdsa($this->opensslSign($signingInput, $ecKey, 'sha256'), 32);
        $token = $signingInput . '.' . $this->base64UrlEncode($tamperSignature($rawSignature));

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage($expectedMessage);
        $this->extractorFor([$this->ecJwk($ecKey, 'P-256', 'ec-key')])->getClaims($token);
    }

    public static function badEs256SignaturesAndKeysProvider(): array
    {
        return [
            'flipped byte in signature' => [function (string $raw) {
                $raw[10] = chr(ord($raw[10]) ^ 0x01);
                return $raw;
            }, 'Invalid signature'],
            '63-byte signature' => [function (string $raw) {
                return substr($raw, 0, 63);
            }, 'Invalid signature'],
        ];
    }

    public function testEs256FixedVectorWithHighBitRAndZeroLeadingSValidates()
    {
        $jwk = [
            'kid' => 'ec-key',
            'kty' => 'EC',
            'crv' => 'P-256',
            'x' => $this->base64UrlEncode(hex2bin(implode(self::FIXED_VECTOR_PUBLIC_X_HEX))),
            'y' => $this->base64UrlEncode(hex2bin(implode(self::FIXED_VECTOR_PUBLIC_Y_HEX))),
            'alg' => 'ES256',
        ];
        $rawSignature = hex2bin(implode(self::FIXED_VECTOR_SIGNATURE_HEX));
        $token = $this->base64UrlEncode(json_encode(['alg' => 'ES256', 'kid' => 'ec-key', 'typ' => 'JWT'])) . '.' .
            $this->base64UrlEncode(json_encode(['sub' => 'user-1', 'iss' => 'https://api.descope.com/test_project_id', 'exp' => 4102444800])) . '.' .
            $this->base64UrlEncode($rawSignature);

        $this->assertGreaterThanOrEqual(0x80, ord($rawSignature[0]));
        $this->assertSame("\x00", $rawSignature[32]);
        $this->assertSame('user-1', $this->extractorFor([$jwk])->getClaims($token)['sub']);
    }

    private function claims(array $overrides = []): array
    {
        return $overrides + ['sub' => 'user-1', 'iss' => 'https://api.descope.com/test_project_id', 'exp' => time() + 300];
    }

    private function signingInput(string $algorithm, string $kid): string
    {
        return $this->base64UrlEncode(json_encode(['alg' => $algorithm, 'kid' => $kid, 'typ' => 'JWT'])) . '.' .
            $this->base64UrlEncode(json_encode($this->claims()));
    }

    private function tokenSignedWithRsa($rsaKey, string $algorithm, string $kid): string
    {
        $signingInput = $this->signingInput($algorithm, $kid);
        $hash = ['RS256' => 'sha256', 'RS384' => 'sha384', 'RS512' => 'sha512'][$algorithm];
        $signature = $this->opensslSign($signingInput, $rsaKey, $hash);

        return $signingInput . '.' . $this->base64UrlEncode($signature);
    }

    private function tokenSignedWithEc($ecKey, string $algorithm, string $curve, string $kid): string
    {
        $signingInput = $this->signingInput($algorithm, $kid);
        $size = self::EC_CURVES[$curve]['size'];
        $der = $this->opensslSign($signingInput, $ecKey, self::EC_CURVES[$curve]['hash']);

        return $signingInput . '.' . $this->base64UrlEncode($this->derToRawEcdsa($der, $size));
    }

    private function opensslSign(string $data, $privateKey, string $hash): string
    {
        openssl_sign($data, $signature, $privateKey, $hash);
        return $signature;
    }

    private function derToRawEcdsa(string $der, int $size): string
    {
        // Skip the SEQUENCE header; P-521 signatures use a long-form length.
        $offset = ord($der[1]) & 0x80 ? 2 + (ord($der[1]) & 0x7F) : 2;
        $raw = '';
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $integer = substr($der, $offset + 2, $length);
            $raw .= str_pad(ltrim($integer, "\x00"), $size, "\x00", STR_PAD_LEFT);
            $offset += 2 + $length;
        }
        return $raw;
    }

    private function ecKey(string $curve)
    {
        return openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => self::EC_CURVES[$curve]['name'],
        ]);
    }

    private function ecJwk($ecKey, string $curve, string $kid): array
    {
        $details = openssl_pkey_get_details($ecKey)['ec'];
        return [
            'kid' => $kid,
            'kty' => 'EC',
            'crv' => $curve,
            'alg' => self::EC_CURVES[$curve]['alg'],
            'x' => $this->base64UrlEncode(str_pad($details['x'], self::EC_CURVES[$curve]['size'], "\x00", STR_PAD_LEFT)),
            'y' => $this->base64UrlEncode(str_pad($details['y'], self::EC_CURVES[$curve]['size'], "\x00", STR_PAD_LEFT)),
        ];
    }
}
