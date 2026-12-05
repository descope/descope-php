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
        'ES256' => ['kty' => 'EC', 'hash' => 'sha256', 'crv' => 'P-256', 'coordinateLength' => 32],
        'ES384' => ['kty' => 'EC', 'hash' => 'sha384', 'crv' => 'P-384', 'coordinateLength' => 48],
        'ES512' => ['kty' => 'EC', 'hash' => 'sha512', 'crv' => 'P-521', 'coordinateLength' => 66],
        MLDSA::ALGORITHM => ['kty' => 'AKP'],
    ];

    private const EC_CURVE_OIDS = [
        'P-256' => '06082a8648ce3d030107',
        'P-384' => '06052b81040022',
        'P-521' => '06052b81040023',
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
            $signedData = $jwt['raw']['header'] . '.' . $jwt['raw']['payload'];
            if ($algorithm === MLDSA::ALGORITHM) {
                $signatureValid = $this->verifyMLDSASignature($signedData, $jwt['signature'], $matchingKey);
            } else {
                $publicKeyPEM = $this->convertJWKToPEM($matchingKey, $algorithm);
                $signatureValid = $this->verifySignature($signedData, $jwt['signature'], $publicKeyPEM, $algorithm);
            }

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

        if ($spec['kty'] === 'EC') {
            $signature = $this->ecdsaRawToDer($signature, $spec['coordinateLength']);
            if ($signature === null) {
                return false;
            }
        }

        return openssl_verify($signedData, $signature, $publicKey, $spec['hash']) === 1;
    }

    /**
     * Verify an ML-DSA-44 JWT signature. The JWK must be an ML-DSA-44 key (kty AKP, alg ML-DSA-44).
     */
    private function verifyMLDSASignature(string $signedData, string $signature, array $jwk): bool
    {
        if (($jwk['kty'] ?? null) !== 'AKP') {
            throw new TokenException('Key type does not match the token algorithm.');
        }
        if (($jwk['alg'] ?? null) !== MLDSA::ALGORITHM) {
            throw new TokenException('Key algorithm does not match the token algorithm.');
        }
        $publicKey = MLDSA::publicKey($jwk);
        if ($publicKey === null) {
            throw new TokenException('Invalid ML-DSA-44 key, or this runtime cannot verify ML-DSA-44.');
        }

        return openssl_verify($signedData, $signature, $publicKey, 0) === 1;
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
        // The JWK must name the algorithm so the token header alone never chooses it.
        if (($jwk['alg'] ?? null) !== $algorithm) {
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

        return $this->derToPem($der);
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

        return $this->derToPem($der);
    }

    private function derToPem(string $der): string
    {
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
