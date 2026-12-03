<?php

namespace Descope\SDK\Token;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use Descope\SDK\Exception\TokenException;
use Descope\SDK\Configuration\SDKConfig;

final class Extractor
{
    private const ALGORITHMS = [
        'RS256' => ['kty' => 'RSA', 'hash' => 'sha256'],
        'RS384' => ['kty' => 'RSA', 'hash' => 'sha384'],
        'RS512' => ['kty' => 'RSA', 'hash' => 'sha512'],
        'PS256' => ['kty' => 'RSA', 'hash' => 'sha256', 'pss' => true],
        'ES256' => ['kty' => 'EC', 'hash' => 'sha256', 'crv' => 'P-256', 'coordinateLength' => 32],
        'ES384' => ['kty' => 'EC', 'hash' => 'sha384', 'crv' => 'P-384', 'coordinateLength' => 48],
    ];

    private const EC_CURVE_OIDS = [
        'P-256' => '06082a8648ce3d030107',
        'P-384' => '06052b81040022',
    ];

    private SDKConfig $config;

    /**
     * Constructor for Verifier class.
     *
     * @param SDKConfig $config Base configuration options for the SDK.
     */
    public function __construct($config)
    {
        $this->config = $config;
    }

    /**
     * Return an array representing the validated Token's claims.
     *
     * @return array<string,mixed>
     */
    public function getClaims(string $sessionToken): array
    {
        return $this->validateJWT($sessionToken);
    }

    /**
     * Parse the JWT token structure.
     *
     * @throws TokenException if validation fails.
     */
    private function parseToken(string $sessionToken): array
    {
        $parts = explode('.', $sessionToken);
        if (count($parts) !== 3) {
            throw new TokenException('Invalid JWT format');
        }

        $header = $this->decodeJWTPart($parts[0]);
        $payload = $this->decodeJWTPart($parts[1]);
        $signature = $this->base64UrlDecode($parts[2]);

        if (!isset($header['alg']) || !is_string($header['alg']) || !isset(self::ALGORITHMS[$header['alg']])) {
            throw new TokenException('Unsupported algorithm.');
        }

        return [
            'raw' => [
                'header' => $parts[0],
                'payload' => $parts[1],
                'signature' => $parts[2]
            ],
            'header' => $header,
            'payload' => $payload,
            'signature' => $signature
        ];
    }

    /**
     * Validate a JWT using the provided JWK Set.
     */
    public function validateJWT(string $sessionToken): array
    {
        $jwt = $this->parseToken($sessionToken);

        if (!isset($jwt['header']['kid'])) {
            throw new TokenException('Missing key ID in JWT header');
        }

        $useRefreshedKey = false;
        do {
            $jwkSet = $this->config->getJWKSets($useRefreshedKey);

            $matchingKey = null;
            foreach ($jwkSet['keys'] as $key) {
                if (($key['kid'] ?? null) === $jwt['header']['kid']) {
                    $matchingKey = $key;
                    break;
                }
            }

            if (!$matchingKey) {
                if ($useRefreshedKey) {
                    throw new TokenException('JWT validation failed after retry: No matching key found in JWKS');
                }
                $useRefreshedKey = true;
                continue;
            }

            $algorithm = $jwt['header']['alg'];
            $publicKeyPEM = $this->convertJWKToPEM($matchingKey, $algorithm);
            $signatureValid = $this->verifySignature(
                $jwt['raw']['header'] . '.' . $jwt['raw']['payload'],
                $jwt['signature'],
                $publicKeyPEM,
                $algorithm
            );

            if (!$signatureValid) {
                throw new TokenException('Invalid signature');
            }

            if (isset($jwt['payload']['exp']) && time() > $jwt['payload']['exp']) {
                throw new TokenException('Token has expired');
            }

            $this->assertIssuerMatchesProject($jwt['payload']);

            return $jwt['payload'];
        } while ($useRefreshedKey);

        throw new TokenException('JWT validation failed');
    }

    /**
     * Ensures the token issuer belongs to the configured project.
     *
     * @throws TokenException if the issuer does not match the configured project ID.
     */
    private function assertIssuerMatchesProject(array $payload): void
    {
        $projectId = $this->config->projectId;
        if (empty($projectId)) {
            return;
        }

        $issuer = $payload['iss'] ?? '';
        if (!is_string($issuer) || $issuer === '') {
            throw new TokenException('Token is missing issuer claim');
        }

        if (!self::issuerMatchesProject($issuer, $projectId)) {
            throw new TokenException('Token issuer does not match the configured project ID');
        }
    }

    /**
     * Accepts {projectId} or {projectId}/{appId} as the end of the issuer path.
     */
    private static function issuerMatchesProject(string $issuer, string $projectId): bool
    {
        if ($issuer === $projectId) {
            return true;
        }

        // Ignore the host so it can't stand in for the project ID.
        $path = $issuer;
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $issuer)) {
            $path = (string) parse_url($issuer, PHP_URL_PATH);
        }

        $segments = array_values(array_filter(
            explode('/', $path),
            static function (string $segment): bool {
                return $segment !== '';
            }
        ));
        $count = count($segments);

        return ($count >= 1 && $segments[$count - 1] === $projectId)
            || ($count >= 2 && $segments[$count - 2] === $projectId);
    }

    /**
     * Verify JWT signature.
     */
    private function verifySignature(
        string $signedData,
        string $signature,
        string $publicKeyPEM,
        string $algorithm
    ): bool {
        $publicKey = openssl_pkey_get_public($publicKeyPEM);
        if (!$publicKey) {
            throw new TokenException('Invalid public key');
        }

        $spec = self::ALGORITHMS[$algorithm];

        if (!empty($spec['pss'])) {
            return $this->verifyPssSignature($signedData, $signature, $publicKey, $spec['hash']);
        }

        if ($spec['kty'] === 'EC') {
            $signature = $this->ecdsaRawToDer($signature, $spec['coordinateLength']);
            if ($signature === null) {
                return false;
            }
        }

        return openssl_verify($signedData, $signature, $publicKey, $spec['hash']) === 1;
    }

    /**
     * RSASSA-PSS verification (RFC 8017 section 9.1.2) with salt length equal to the hash length, as JWA requires.
     * PHP's openssl_verify has no PSS mode, so the padding is checked here on the raw RSA public operation.
     */
    private function verifyPssSignature(string $signedData, string $signature, $publicKey, string $hashAlgorithm): bool
    {
        $details = openssl_pkey_get_details($publicKey);
        if (!isset($details['rsa']['n']) || strlen($signature) !== strlen($details['rsa']['n'])) {
            return false;
        }
        if (!openssl_public_decrypt($signature, $decrypted, $publicKey, OPENSSL_NO_PADDING)) {
            return false;
        }

        $modulus = $details['rsa']['n'];
        $encodedMessageBits = (strlen($modulus) - 1) * 8 + (strlen(decbin(ord($modulus[0]))) - 1);
        $encodedMessage = substr($decrypted, -(int) ceil($encodedMessageBits / 8));
        $encodedMessageLength = strlen($encodedMessage);
        $hashLength = strlen(hash($hashAlgorithm, '', true));
        $saltLength = $hashLength;

        if ($encodedMessageLength < $hashLength + $saltLength + 2 || $encodedMessage[$encodedMessageLength - 1] !== "\xbc") {
            return false;
        }

        $maskedDataBlock = substr($encodedMessage, 0, $encodedMessageLength - $hashLength - 1);
        $expectedHash = substr($encodedMessage, $encodedMessageLength - $hashLength - 1, $hashLength);
        $unusedBits = 8 * $encodedMessageLength - $encodedMessageBits;
        $topByteMask = chr((0xFF << (8 - $unusedBits)) & 0xFF);
        if ((ord($maskedDataBlock[0]) & ord($topByteMask)) !== 0) {
            return false;
        }

        $dataBlock = $maskedDataBlock ^ $this->mgf1($expectedHash, strlen($maskedDataBlock), $hashAlgorithm);
        $dataBlock[0] = chr(ord($dataBlock[0]) & ~ord($topByteMask) & 0xFF);

        $paddingLength = strlen($dataBlock) - $saltLength - 1;
        if (substr($dataBlock, 0, $paddingLength) !== str_repeat("\x00", $paddingLength)
            || $dataBlock[$paddingLength] !== "\x01") {
            return false;
        }

        $salt = substr($dataBlock, -$saltLength);
        $messageHash = hash($hashAlgorithm, $signedData, true);
        $recomputedHash = hash($hashAlgorithm, str_repeat("\x00", 8) . $messageHash . $salt, true);

        return hash_equals($expectedHash, $recomputedHash);
    }

    private function mgf1(string $seed, int $length, string $hashAlgorithm): string
    {
        $mask = '';
        for ($counter = 0; strlen($mask) < $length; $counter++) {
            $mask .= hash($hashAlgorithm, $seed . pack('N', $counter), true);
        }
        return substr($mask, 0, $length);
    }

    /**
     * Converts a JWS ECDSA signature (r || s) to the DER SEQUENCE openssl_verify expects.
     */
    private function ecdsaRawToDer(string $signature, int $coordinateLength): ?string
    {
        if (strlen($signature) !== 2 * $coordinateLength) {
            return null;
        }

        $integers = '';
        foreach (str_split($signature, $coordinateLength) as $coordinate) {
            $coordinate = ltrim($coordinate, "\x00");
            if ($coordinate === '' || ord($coordinate[0]) > 0x7F) {
                $coordinate = "\x00" . $coordinate;
            }
            $integers .= "\x02" . $this->encodeLength(strlen($coordinate)) . $coordinate;
        }

        return "\x30" . $this->encodeLength(strlen($integers)) . $integers;
    }

    /**
     * Convert JWK to PEM format.
     */
    private function convertJWKToPEM(array $jwk, string $algorithm): string
    {
        $spec = self::ALGORITHMS[$algorithm];

        if (!isset($jwk['kty']) || $jwk['kty'] !== $spec['kty']) {
            throw new TokenException('Key type does not match the token algorithm.');
        }
        if (isset($jwk['alg']) && $jwk['alg'] !== $algorithm) {
            throw new TokenException('Key algorithm does not match the token algorithm.');
        }
        if ($spec['kty'] === 'EC') {
            return $this->convertECJWKToPEM($jwk, $spec);
        }

        $modulus = $this->base64UrlDecode($jwk['n']);
        $exponent = $this->base64UrlDecode($jwk['e']);

        // Remove leading null bytes from modulus
        $modulus = ltrim($modulus, "\x00");

        // Construct RSA public key in ASN.1 format
        $modulus = pack('Ca*a*', 0x02, $this->encodeLength(strlen($modulus)), $modulus);
        $exponent = pack('Ca*a*', 0x02, $this->encodeLength(strlen($exponent)), $exponent);
        
        $rsaPublicKey = pack('Ca*a*', 0x30, $this->encodeLength(strlen($modulus . $exponent)), $modulus . $exponent);

        // Add RSA public key algorithm identifier
        $algorithmIdentifier = pack('H*', '300d06092a864886f70d0101010500');
        $bitString = pack('Ca*', 0x03, $this->encodeLength(strlen($rsaPublicKey) + 1) . "\x00" . $rsaPublicKey);
        
        $der = pack(
            'Ca*a*',
            0x30,
            $this->encodeLength(strlen($algorithmIdentifier . $bitString)),
            $algorithmIdentifier . $bitString
        );

        return sprintf(
            "-----BEGIN PUBLIC KEY-----\n%s-----END PUBLIC KEY-----\n",
            chunk_split(base64_encode($der), 64, "\n")
        );
    }

    private function convertECJWKToPEM(array $jwk, array $spec): string
    {
        if (($jwk['crv'] ?? null) !== $spec['crv'] || !isset($jwk['x'], $jwk['y'])) {
            throw new TokenException('Invalid EC key for the token algorithm.');
        }

        $x = $this->base64UrlDecode($jwk['x']);
        $y = $this->base64UrlDecode($jwk['y']);
        if (strlen($x) !== $spec['coordinateLength'] || strlen($y) !== $spec['coordinateLength']) {
            throw new TokenException('Invalid EC key coordinates.');
        }

        $algorithmIdentifier = pack('H*', '06072a8648ce3d0201' . self::EC_CURVE_OIDS[$spec['crv']]);
        $algorithmIdentifier = "\x30" . $this->encodeLength(strlen($algorithmIdentifier)) . $algorithmIdentifier;
        $point = "\x00\x04" . $x . $y;
        $bitString = "\x03" . $this->encodeLength(strlen($point)) . $point;
        $der = "\x30" . $this->encodeLength(strlen($algorithmIdentifier . $bitString)) . $algorithmIdentifier . $bitString;

        return sprintf(
            "-----BEGIN PUBLIC KEY-----\n%s-----END PUBLIC KEY-----\n",
            chunk_split(base64_encode($der), 64, "\n")
        );
    }

    /**
     * Helper to encode the length in DER format.
     */
    private function encodeLength(int $length): string
    {
        if ($length < 128) {
            return chr($length);
        }

        $temp = $length;
        $bytes = '';
        while ($temp > 0) {
            $bytes = chr($temp & 0xFF) . $bytes;
            $temp >>= 8;
        }
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    /**
     * Decodes a Base64Url-encoded string.
     */
    private function base64UrlDecode(string $data): string
    {
        $padded = str_pad(
            strtr($data, '-_', '+/'),
            strlen($data) + (4 - strlen($data) % 4) % 4,
            '='
        );
        
        $decoded = base64_decode($padded, true);
        if ($decoded === false) {
            throw new TokenException('Invalid base64url encoding');
        }
        
        return $decoded;
    }

    private function decodeJWTPart(string $data): array
    {
        $decoded = $this->base64UrlDecode($data);
        $result = json_decode($decoded, true);
        
        if (JSON_ERROR_NONE !== json_last_error()) {
            throw new TokenException('Invalid JWT part encoding');
        }
        
        return $result;
    }
}
