<?php

namespace Descope\Tests;

use PHPUnit\Framework\TestCase;
use Descope\SDK\Cache\CacheInterface;
use Descope\SDK\Configuration\SDKConfig;
use Descope\SDK\Exception\TokenException;
use Descope\SDK\Token\Extractor;

final class SigningAlgorithmsTest extends TestCase
{
    private const EC_CURVES = ['P-256' => ['name' => 'prime256v1', 'hash' => 'sha256', 'size' => 32],
        'P-384' => ['name' => 'secp384r1', 'hash' => 'sha384', 'size' => 48]];

    public function testRs256ValidatesWithRsaAndEcKeysInJwks()
    {
        $rsaKey = $this->rsaKey();
        $token = $this->tokenSignedWithRsa($rsaKey, 'RS256', 'rsa-key');
        $jwks = [$this->ecJwk($this->ecKey('P-256'), 'P-256', 'ec-key'), $this->rsaJwk($rsaKey, 'rsa-key')];

        $this->assertSame('user-1', $this->extractorFor($jwks)->getClaims($token)['sub']);
    }

    /**
     * @dataProvider ecCurves
     */
    public function testEcTokenValidatesAgainstEcKey(string $algorithm, string $curve)
    {
        $ecKey = $this->ecKey($curve);
        $token = $this->tokenSignedWithEc($ecKey, $algorithm, $curve, 'ec-key');

        $claims = $this->extractorFor([$this->ecJwk($ecKey, $curve, 'ec-key')])->getClaims($token);

        $this->assertSame('user-1', $claims['sub']);
    }

    public function ecCurves(): array
    {
        return ['ES256' => ['ES256', 'P-256'], 'ES384' => ['ES384', 'P-384']];
    }

    public function testPs256ValidatesAgainstRsaKey()
    {
        $rsaKey = $this->rsaKey();
        $token = $this->tokenSignedWithRsa($rsaKey, 'PS256', 'rsa-key');

        $claims = $this->extractorFor([$this->rsaJwk($rsaKey, 'rsa-key')])->getClaims($token);

        $this->assertSame('user-1', $claims['sub']);
    }

    public function testPs256TamperedPayloadIsRejected()
    {
        $rsaKey = $this->rsaKey();
        [$header, , $signature] = explode('.', $this->tokenSignedWithRsa($rsaKey, 'PS256', 'rsa-key'));
        $tamperedPayload = $this->base64UrlEncode(json_encode($this->claims(['sub' => 'attacker'])));

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Invalid signature');
        $this->extractorFor([$this->rsaJwk($rsaKey, 'rsa-key')])->getClaims("$header.$tamperedPayload.$signature");
    }

    public function testEs256TokenIsRejectedForRsaKeyWithSameKid()
    {
        $ecKey = $this->ecKey('P-256');
        $token = $this->tokenSignedWithEc($ecKey, 'ES256', 'P-256', 'shared-kid');

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Key type does not match the token algorithm.');
        $this->extractorFor([$this->rsaJwk($this->rsaKey(), 'shared-kid')])->getClaims($token);
    }

    public function testRs256TokenIsRejectedForEcKeyWithSameKid()
    {
        $token = $this->tokenSignedWithRsa($this->rsaKey(), 'RS256', 'shared-kid');

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Key type does not match the token algorithm.');
        $this->extractorFor([$this->ecJwk($this->ecKey('P-256'), 'P-256', 'shared-kid')])->getClaims($token);
    }

    public function testHeaderAlgorithmDifferingFromJwkAlgorithmIsRejected()
    {
        $rsaKey = $this->rsaKey();
        $token = $this->tokenSignedWithRsa($rsaKey, 'RS384', 'rsa-key');
        $jwk = $this->rsaJwk($rsaKey, 'rsa-key') + ['alg' => 'RS256'];

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Key algorithm does not match the token algorithm.');
        $this->extractorFor([$jwk])->getClaims($token);
    }

    public function testUnknownKeyTypesAndKeysWithoutKidDoNotBreakRs256()
    {
        $rsaKey = $this->rsaKey();
        $token = $this->tokenSignedWithRsa($rsaKey, 'RS256', 'rsa-key');
        $jwks = [
            ['kid' => 'oct-key', 'kty' => 'oct', 'k' => 'AAAA'],
            ['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => 'AAAA'],
            $this->rsaJwk($rsaKey, 'rsa-key'),
        ];

        $this->assertSame('user-1', $this->extractorFor($jwks)->getClaims($token)['sub']);
    }

    public function testUnsupportedAlgorithmIsRejected()
    {
        $token = $this->base64UrlEncode(json_encode(['alg' => 'none', 'kid' => 'k'])) . '.' .
            $this->base64UrlEncode(json_encode($this->claims())) . '.';

        $this->expectException(TokenException::class);
        $this->expectExceptionMessage('Unsupported algorithm.');
        $this->extractorFor([])->getClaims($token);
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
        $hash = ['RS256' => 'sha256', 'RS384' => 'sha384', 'PS256' => 'sha256'][$algorithm];
        $signature = $algorithm === 'PS256'
            ? $this->pssSign($signingInput, $rsaKey, $hash)
            : $this->opensslSign($signingInput, $rsaKey, $hash);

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
        $offset = 2;
        $raw = '';
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $integer = substr($der, $offset + 2, $length);
            $raw .= str_pad(ltrim($integer, "\x00"), $size, "\x00", STR_PAD_LEFT);
            $offset += 2 + $length;
        }
        return $raw;
    }

    private function pssSign(string $data, $privateKey, string $hash): string
    {
        $modulus = openssl_pkey_get_details($privateKey)['rsa']['n'];
        $encodedMessageBits = (strlen($modulus) - 1) * 8 + strlen(decbin(ord($modulus[0]))) - 1;
        $encodedMessageLength = (int) ceil($encodedMessageBits / 8);
        $hashLength = strlen(hash($hash, '', true));
        $salt = random_bytes($hashLength);
        $messageHash = hash($hash, str_repeat("\x00", 8) . hash($hash, $data, true) . $salt, true);
        $padding = str_repeat("\x00", $encodedMessageLength - 2 * $hashLength - 2) . "\x01";
        $dataBlock = $padding . $salt;
        $mask = '';
        for ($counter = 0; strlen($mask) < strlen($dataBlock); $counter++) {
            $mask .= hash($hash, $messageHash . pack('N', $counter), true);
        }
        $maskedDataBlock = $dataBlock ^ substr($mask, 0, strlen($dataBlock));
        $unusedBits = 8 * $encodedMessageLength - $encodedMessageBits;
        $maskedDataBlock[0] = chr(ord($maskedDataBlock[0]) & (0xFF >> $unusedBits));
        $encodedMessage = $maskedDataBlock . $messageHash . "\xbc";
        openssl_private_encrypt(
            str_pad($encodedMessage, strlen($modulus), "\x00", STR_PAD_LEFT),
            $signature,
            $privateKey,
            OPENSSL_NO_PADDING
        );
        return $signature;
    }

    private function rsaKey()
    {
        return openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    }

    private function ecKey(string $curve)
    {
        return openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => self::EC_CURVES[$curve]['name'],
        ]);
    }

    private function rsaJwk($rsaKey, string $kid): array
    {
        $details = openssl_pkey_get_details($rsaKey)['rsa'];
        return [
            'kid' => $kid,
            'kty' => 'RSA',
            'n' => $this->base64UrlEncode($details['n']),
            'e' => $this->base64UrlEncode($details['e']),
        ];
    }

    private function ecJwk($ecKey, string $curve, string $kid): array
    {
        $details = openssl_pkey_get_details($ecKey)['ec'];
        return [
            'kid' => $kid,
            'kty' => 'EC',
            'crv' => $curve,
            'x' => $this->base64UrlEncode(str_pad($details['x'], self::EC_CURVES[$curve]['size'], "\x00", STR_PAD_LEFT)),
            'y' => $this->base64UrlEncode(str_pad($details['y'], self::EC_CURVES[$curve]['size'], "\x00", STR_PAD_LEFT)),
        ];
    }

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

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
