<?php

namespace Descope\SDK;

use Descope\SDK\API;
use Descope\SDK\Token\Extractor;
use Descope\SDK\Token\Verifier;
use Descope\SDK\Configuration\SDKConfig;
use Descope\SDK\Auth\Password;
use Descope\SDK\Auth\SSO;
use Descope\SDK\Auth\OAuth;
use Descope\SDK\Auth\OTP;
use Descope\SDK\Auth\MagicLink;
use Descope\SDK\Management\Management;
use Descope\SDK\Auth\Management\User;
use Descope\SDK\Auth\Management\Audit;
use Descope\SDK\EndpointsV1;
use Descope\SDK\EndpointsV2;
use Descope\SDK\Exception\AuthException;
use Descope\SDK\Exception\RateLimitException;
use Descope\SDK\Exception\TokenException;
use Descope\SDK\Exception\ValidationException;

use Descope\SDK\Management\MgmtV1;
use GuzzleHttp\ClientInterface;

class DescopeSDK
{
    private SDKConfig $config;
    public Password $password;
    public SSO $sso;
    public OAuth $oauth;
    public OTP $otp;
    public MagicLink $magicLink;
    public Management $management;
    public API $api;
    private Verifier $verifier;

    /**
     * Constructor for DescopeSDK class.
     *
     * @param array $config Base configuration options for the SDK.
     */
    public function __construct(array $config)
    {
        if (!isset($config['projectId'])) {
            throw new \InvalidArgumentException('Please add a Descope Project ID to your .ENV file.');
        }

        $requestTimeout = $this->resolveRequestTimeout($config);

        $httpClient = $config['httpClient'] ?? null;
        if ($httpClient !== null && !$httpClient instanceof ClientInterface) {
            throw new \InvalidArgumentException('httpClient must implement GuzzleHttp\ClientInterface.');
        }

        // Set baseUrl for all endpoint classes - use manual baseUrl if provided, otherwise derive from projectId
        if (isset($config['baseUrl']) && !empty($config['baseUrl'])) {
            EndpointsV1::setBaseUrlFromString($config['baseUrl']);
            EndpointsV2::setBaseUrlFromString($config['baseUrl']);
        } else {
            EndpointsV1::setBaseUrl($config['projectId']);
            EndpointsV2::setBaseUrl($config['projectId']);
        }

        $this->config = new SDKConfig($config, null, $requestTimeout, $httpClient);

        // Determine debug flag from config or environment variable
        $debug = $config['debug'] ?? null;
        $this->api = new API(
            $config['projectId'],
            $config['managementKey'] ?? '',
            $debug,
            $config['baseUrl'] ?? null,
            $requestTimeout,
            $httpClient,
            $config['authManagementKey'] ?? '',
            [$this->config, 'holdsMLDSAKey']
        );
        // If OPTIONAL management key was provided in $config
        if (!empty($config['managementKey'])) {
            $this->management = new Management($this->api);
            if (isset($config['baseUrl']) && !empty($config['baseUrl'])) {
                MgmtV1::setBaseUrlFromString($config['baseUrl']);
            } else {
                MgmtV1::setBaseUrl($config['projectId']);
            }
        }

        $this->verifier = new Verifier($this->config, $this->api);

        $this->password = new Password($this->api);
        $this->sso = new SSO($this->api);
        $this->oauth = new OAuth($this->api);
        $this->otp = new OTP($this->api);
        $this->magicLink = new MagicLink($this->api);
    }

    /**
     * Resolves the optional 'requestTimeout' config value into a positive number
     * of seconds, falling back to the SDK default when it is not supplied.
     *
     * @param  array $config The SDK configuration array.
     * @return float The request timeout in seconds.
     * @throws \InvalidArgumentException If provided but not a positive number.
     */
    private function resolveRequestTimeout(array $config): float
    {
        if (!isset($config['requestTimeout'])) {
            return API::DEFAULT_REQUEST_TIMEOUT_SECONDS;
        }

        $value = $config['requestTimeout'];
        if (is_string($value) && is_numeric($value)) {
            $value = (float) $value;
        }

        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value <= 0) {
            throw new \InvalidArgumentException('requestTimeout must be a positive number of seconds.');
        }

        return (float) $value;
    }

     /**
      * Verify if the JWT is valid and not expired.
      *
      * @param  string|null $sessionToken The session token to verify.
      * @param  string|null $audience     Optional expected audience. When set, the token's
      *                                   `aud` claim must contain this value.
      * @return bool True if the token is valid.
      * @throws ValidationException If no session token is available.
      * @throws TokenException If the token fails validation.
      */
    public function verify($sessionToken = null, ?string $audience = null): bool
    {
        $sessionToken = $sessionToken ?? $_COOKIE[EndpointsV1::$SESSION_COOKIE_NAME] ?? null;

        if (!$sessionToken) {
            throw ValidationException::forMissingSessionToken();
        }

        return $this->verifier->verify($sessionToken, $audience);
    }

    /**
     * Refresh session token using the refresh token.
     *
     * @param  string|null $refreshToken The refresh token to use.
     * @return array The new session information.
     * @throws AuthException|RateLimitException
     */
    public function refreshSession(?string $refreshToken = null): array
    {
        $refreshToken = $refreshToken ?? $_COOKIE[EndpointsV1::$REFRESH_COOKIE_NAME] ?? null;

        if (empty($refreshToken)) {
            throw ValidationException::forMissingRefreshToken();
        }

        return $this->api->doPost(
            EndpointsV1::$REFRESH_TOKEN_PATH,
            [],
            false,
            $refreshToken
        );
    }

    /**
     * Verify and refresh the session using session and refresh tokens.
     *
     * @param  string|null $sessionToken The session token.
     * @param  string|null $refreshToken The refresh token.
     * @param  string|null $audience     Optional expected audience. If the session token fails
     *                                   verification, the refreshed session token is checked instead.
     * @return array The refreshed session information.
     * @throws AuthException|RateLimitException|TokenException
     */
    public function verifyAndRefreshSession(
        ?string $sessionToken = null,
        ?string $refreshToken = null,
        ?string $audience = null
    ): array {
        $sessionToken = $sessionToken ?? $_COOKIE[EndpointsV1::$SESSION_COOKIE_NAME] ?? null;
        $refreshToken = $refreshToken ?? $_COOKIE[EndpointsV1::$REFRESH_COOKIE_NAME] ?? null;

        if (empty($sessionToken) || empty($refreshToken)) {
            throw new ValidationException('Session or refresh token cannot be null or empty.');
        }
        
        $sessionVerified = true;
        try {
            $this->verify($sessionToken, $audience);
        } catch (TokenException | AuthException $e) {
            // An expired or invalid session token is replaced by the refresh below.
            $sessionVerified = false;
        }

        $response = $this->refreshSession($refreshToken);
        if (!$sessionVerified && $audience !== null) {
            $this->verify($response['sessionJwt'] ?? '', $audience);
        }

        return $response;
    }

    /**
     * Get the JWT claims if the token is valid.
     * It does not check the token kind, so it also returns the claims of a refresh token. Use verify() to authorize a session.
     *
     * @param  string|null $token The token to extract claims from.
     * @return array The JWT claims.
     * @throws AuthException
     */
    public function getClaims($token = null): array
    {
        $token = $token ?? $_COOKIE[EndpointsV1::$SESSION_COOKIE_NAME] ?? null;

        if (!$token) {
            throw ValidationException::forMissingSessionToken();
        }

        $extractor = new Extractor($this->config);
        return $extractor->getClaims($token);
    }

    /**
     * Retrieve user details using the refresh token.
     *
     * @param  string|null $refreshToken The refresh token of the user.
     * @return array The user details.
     * @throws AuthException|RateLimitException
     */
    public function getUserDetails(?string $refreshToken = null): array
    {
        $refreshToken = $refreshToken ?? $_COOKIE[EndpointsV1::$REFRESH_COOKIE_NAME] ?? null;

        if (!$refreshToken) {
            throw ValidationException::forMissingRefreshToken();
        }

        return $this->api->doGet(
            EndpointsV1::$ME_PATH,
            false,
            $refreshToken
        );
    }

    /**
     * Logout a user using the refresh token.
     *
     * @param  string|null $refreshToken The refresh token of the user.
     * @return void
     * @throws AuthException|RateLimitException
     */
    public function logout(?string $refreshToken = null): void
    {
        $refreshToken = $refreshToken ?? $_COOKIE[EndpointsV1::$REFRESH_COOKIE_NAME] ?? null;

        if (!$refreshToken) {
            throw ValidationException::forMissingRefreshToken();
        }

        $this->api->doPost(
            EndpointsV1::$LOGOUT_PATH,
            [],
            false,
            $refreshToken
        );
    }

    /**
     * Logout a user from all devices using the refresh token.
     *
     * @param  string|null $refreshToken The refresh token of the user.
     * @return void
     * @throws AuthException|RateLimitException
     */
    public function logoutAll(?string $refreshToken = null): void
    {
        $refreshToken = $refreshToken ?? $_COOKIE[EndpointsV1::$REFRESH_COOKIE_NAME] ?? null;

        if (!$refreshToken) {
            throw ValidationException::forMissingRefreshToken();
        }

        $this->api->doPost(
            EndpointsV1::$LOGOUT_ALL_PATH,
            [],
            false,
            $refreshToken
        );
    }

    /**
     * Select a tenant for the current session, returning a new set of tokens
     * scoped to that tenant.
     *
     * @param  string      $tenantId     The tenant to select.
     * @param  string|null $refreshToken The refresh token of the current session.
     * @return array The new session information.
     * @throws AuthException|RateLimitException
     */
    public function selectTenant(string $tenantId, ?string $refreshToken = null): array
    {
        if (empty($tenantId)) {
            throw new ValidationException('Tenant ID cannot be null or empty.');
        }

        $refreshToken = $refreshToken ?? $_COOKIE[EndpointsV1::$REFRESH_COOKIE_NAME] ?? null;

        if (empty($refreshToken)) {
            throw ValidationException::forMissingRefreshToken();
        }

        $response = $this->api->doPost(
            EndpointsV1::$SELECT_TENANT_PATH,
            ['tenant' => $tenantId],
            false,
            $refreshToken
        );

        return $this->api->generateJwtResponse($response, $response['refreshJwt'] ?? null, null);
    }

    /**
     * Exchange an access key for a session JWT.
     *
     * @param  string     $accessKey    The access key to exchange.
     * @param  array|null $loginOptions Optional login options (e.g. customClaims).
     * @return array The API response containing the session JWT.
     * @throws AuthException|RateLimitException
     */
    public function exchangeAccessKey(string $accessKey, ?array $loginOptions = null): array
    {
        if (empty($accessKey)) {
            throw new ValidationException('Access key cannot be null or empty.');
        }

        $body = [];
        if ($loginOptions !== null) {
            $body['loginOptions'] = $loginOptions;
        }

        return $this->api->doPost(
            EndpointsV1::$EXCHANGE_AUTH_ACCESS_KEY_PATH,
            $body,
            false,
            $accessKey
        );
    }

    /**
     * Retrieve the current user's authentication history.
     *
     * @param  string|null $refreshToken The refresh token of the user.
     * @return array The list of authentication history entries.
     * @throws AuthException|RateLimitException
     */
    public function history(?string $refreshToken = null): array
    {
        $refreshToken = $refreshToken ?? $_COOKIE[EndpointsV1::$REFRESH_COOKIE_NAME] ?? null;

        if (!$refreshToken) {
            throw ValidationException::forMissingRefreshToken();
        }

        return $this->api->doGet(
            EndpointsV1::$HISTORY_PATH,
            false,
            $refreshToken
        );
    }

    /**
     * Get the Password component.
     *
     * @return Password The Password instance.
     */
    public function password(): Password
    {
        return $this->password;
    }

    /**
     * Get the SSO component.
     *
     * @return SSO The SSO instance.
     */
    public function sso(): SSO
    {
        return $this->sso;
    }

    /**
     * Get the OAuth component.
     *
     * @return OAuth The OAuth instance.
     */
    public function oauth(): OAuth
    {
        return $this->oauth;
    }

    /**
     * Get the OTP component.
     *
     * @return OTP The OTP instance.
     */
    public function otp(): OTP
    {
        return $this->otp;
    }

    /**
     * Get the MagicLink component.
     *
     * @return MagicLink The MagicLink instance.
     */
    public function magicLink(): MagicLink
    {
        return $this->magicLink;
    }

    /**
     * Get the Management component.
     *
     * @return Management The Management instance.
     */
    public function management(): Management
    {
        return $this->management;
    }
}
